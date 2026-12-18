<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Base64Url\Base64Url;
use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Enum\TaskStatus;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Component\Serialization\Json;
use Drupal\Component\Utility\Unicode;
use Drupal\Core\Database\Connection;
use Drupal\Core\Http\ClientFactory;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;
use Drupal\Core\Site\Settings;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use GuzzleHttp\Psr7\HttpFactory;
use Minishlink\WebPush\ContentEncoding;
use Minishlink\WebPush\Subscription;
use Minishlink\WebPush\WebPush;

/**
 * Stores push subscriptions, finds due reminders and sends them.
 */
class NotificationService {

  use StringTranslationTrait;

  /**
   * The queue that sends reminders.
   */
  public const string QUEUE = 'avichal_notification';

  /**
   * A reminder later than this is no longer useful and is dropped.
   */
  private const int MAX_DELAY = 2 * 3600;

  /**
   * The most browsers one user can register.
   */
  private const int MAX_SUBSCRIPTIONS = 10;

  /**
   * Push services of Chrome and Edge, Firefox, Windows and Safari.
   *
   * The browser tells us where to send messages. Without this list, a user
   * could make the server send requests to any address.
   */
  private const array PUSH_HOSTS = [
    'fcm.googleapis.com',
    'push.services.mozilla.com',
    'notify.windows.com',
    'push.apple.com',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly ClientFactory $httpClientFactory,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly QueueFactory $queueFactory,
    private readonly UserPreferencesService $preferences,
    private readonly TaskService $taskService,
  ) {}

  /**
   * Returns the public key browsers need, or NULL if push is not set up.
   */
  public function getPublicKey(): ?string {
    $vapid = Settings::get('avichal_vapid', []);
    return !empty($vapid['privateKey']) && !empty($vapid['subject']) ? $vapid['publicKey'] ?? NULL : NULL;
  }

  /**
   * Saves a browser's subscription.
   *
   * @return bool
   *   FALSE if the data is not a valid subscription.
   */
  public function subscribe(int $uid, string $endpoint, string $p256dh, string $auth): bool {
    if (!$this->isPushService($endpoint)
      || strlen($this->decode($p256dh)) !== 65
      || strlen($this->decode($auth)) !== 16) {
      return FALSE;
    }
    // A browser has one subscription. If another account used it before, it
    // now belongs to this user.
    $this->database->merge('avichal_push_subscriptions')
      ->key('endpoint_hash', hash('sha256', $endpoint))
      ->fields([
        'uid' => $uid,
        'endpoint' => $endpoint,
        'p256dh' => $p256dh,
        'auth' => $auth,
        'created' => $this->time->getRequestTime(),
      ])
      ->execute();

    $extra = array_slice(array_keys($this->getSubscriptions($uid)), self::MAX_SUBSCRIPTIONS);
    if ($extra) {
      $this->database->delete('avichal_push_subscriptions')->condition('id', $extra, 'IN')->execute();
    }
    return TRUE;
  }

  /**
   * Removes one browser of a user.
   */
  public function unsubscribe(int $uid, string $endpoint): void {
    $this->database->delete('avichal_push_subscriptions')
      ->condition('uid', $uid)
      ->condition('endpoint_hash', hash('sha256', $endpoint))
      ->execute();
  }

  /**
   * Whether the user has a browser that can receive reminders.
   */
  public function hasSubscription(int $uid): bool {
    return (bool) $this->getSubscriptions($uid);
  }

  /**
   * Removes all browsers of a user. Used when an account is deleted.
   */
  public function deleteAllForUser(int $uid): void {
    $this->database->delete('avichal_push_subscriptions')->condition('uid', $uid)->execute();
  }

  /**
   * Puts due reminders in the queue. Runs on cron.
   */
  public function queueDueReminders(): void {
    $now = $this->time->getRequestTime();
    $query = $this->database->select('avichal_tasks', 't');
    $query->join('avichal_goals', 'g', '[g].[id] = [t].[goal_id]');
    $tasks = $query->fields('t', ['id', 'reminder_at'])
      ->fields('g', ['uid'])
      ->isNull('t.reminder_sent')
      ->condition('t.reminder_at', $now, '<=')
      ->condition('t.status', TaskStatus::Planned->value)
      ->condition('g.status', GoalStatus::Active->value)
      ->execute()
      ->fetchAll();

    foreach ($tasks as $task) {
      // Claim the reminder first, so it can never be queued twice.
      $claimed = $this->database->update('avichal_tasks')
        ->fields(['reminder_sent' => $now])
        ->condition('id', $task->id)
        ->isNull('reminder_sent')
        ->execute();
      $uid = (int) $task->uid;
      if (!$claimed || $this->isTooLate((int) $task->reminder_at) || $this->preferences->isQuietTime($uid, $now)) {
        continue;
      }
      // One item per browser: if one fails, only that one is tried again.
      foreach (array_keys($this->getSubscriptions($uid)) as $subscription_id) {
        $this->queueFactory->get(self::QUEUE)->createItem([
          'task_id' => (int) $task->id,
          'uid' => $uid,
          'subscription_id' => $subscription_id,
          'due' => (int) $task->reminder_at,
        ]);
      }
    }
  }

  /**
   * Sends one queued reminder.
   *
   * @throws \RuntimeException
   *   If the push service has a temporary problem, so the queue tries again.
   */
  public function sendReminder(array $item): void {
    $task = $this->taskService->getTask($item['task_id'], $item['uid']);
    $subscription = $this->getSubscriptions($item['uid'])[$item['subscription_id']] ?? NULL;
    // The task may have been started, finished or deleted in the meantime.
    if (!$task || !$subscription || $task->status !== TaskStatus::Planned->value || $this->isTooLate($item['due'])) {
      return;
    }
    $this->send($subscription, [
      'title' => Unicode::truncate($task->title, 100, TRUE, TRUE),
      'body' => (string) $this->t('Planned for @time. Open it when you are ready.', ['@time' => $task->scheduled_time]),
      'url' => Url::fromRoute('avichal.task', ['task' => $task->id])->toString(),
      'tag' => "task-$task->id",
    ]);
  }

  /**
   * Sends a test message to all browsers of a user.
   *
   * @return int
   *   The number of browsers that were reached.
   */
  public function sendTest(int $uid): int {
    $sent = 0;
    foreach ($this->getSubscriptions($uid) as $subscription) {
      try {
        $sent += (int) $this->send($subscription, [
          'title' => (string) $this->t('Reminders are working'),
          'body' => (string) $this->t('You will see your task reminders here.'),
          'url' => Url::fromRoute('avichal.today')->toString(),
          'tag' => 'test',
        ]);
      }
      catch (\RuntimeException) {
        // Already logged. The caller tells the user how many were sent.
      }
    }
    return $sent;
  }

  /**
   * Encrypts and sends a message to one browser.
   *
   * @return bool
   *   Whether the push service accepted the message.
   */
  private function send(object $subscription, array $message): bool {
    $logger = $this->loggerFactory->get('avichal');
    if (!$this->getPublicKey()) {
      $logger->warning('A reminder was not sent because the VAPID keys are missing from settings.php.');
      return FALSE;
    }
    $factory = new HttpFactory();
    $web_push = new WebPush(
      ['VAPID' => Settings::get('avichal_vapid')],
      ['TTL' => self::MAX_DELAY, 'urgency' => 'high', 'topic' => $message['tag']],
      $this->httpClientFactory->fromOptions(['timeout' => 10, 'allow_redirects' => FALSE]),
      $factory,
      $factory,
    );
    $report = $web_push->sendOneNotification(
      new Subscription($subscription->endpoint, $subscription->p256dh, $subscription->auth, ContentEncoding::aes128gcm),
      Json::encode($message),
    );

    if ($report->isSuccess()) {
      $this->database->update('avichal_push_subscriptions')
        ->fields(['last_success' => $this->time->getRequestTime()])
        ->condition('id', $subscription->id)
        ->execute();
      return TRUE;
    }
    if ($report->isSubscriptionExpired()) {
      $this->database->delete('avichal_push_subscriptions')->condition('id', $subscription->id)->execute();
      return FALSE;
    }
    // The endpoint is secret, so only the status code is logged.
    $code = $report->getResponse()?->getStatusCode() ?? 0;
    $logger->warning('The push service did not accept a message for subscription @id (status @code).', [
      '@id' => $subscription->id,
      '@code' => $code,
    ]);
    if ($code === 0 || $code === 429 || $code >= 500) {
      throw new \RuntimeException("Temporary push service problem (status $code).");
    }
    return FALSE;
  }

  /**
   * Loads the subscriptions of a user, newest first.
   *
   * @return object[]
   *   Rows keyed by ID.
   */
  private function getSubscriptions(int $uid): array {
    return $this->database->select('avichal_push_subscriptions', 's')
      ->fields('s')
      ->condition('s.uid', $uid)
      ->orderBy('s.id', 'DESC')
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Checks that an address belongs to a known push service.
   */
  private function isPushService(string $endpoint): bool {
    $parts = parse_url($endpoint);
    if (($parts['scheme'] ?? '') !== 'https' || isset($parts['port']) || isset($parts['user']) || strlen($endpoint) > 2048) {
      return FALSE;
    }
    $host = strtolower($parts['host'] ?? '');
    foreach (self::PUSH_HOSTS as $allowed) {
      if ($host === $allowed || str_ends_with($host, ".$allowed")) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Decodes a browser key, or returns an empty string if it is not valid.
   */
  private function decode(string $key): string {
    try {
      return Base64Url::decode($key);
    }
    catch (\InvalidArgumentException) {
      return '';
    }
  }

  /**
   * Whether a reminder is too old to be useful.
   */
  private function isTooLate(int $due): bool {
    return $this->time->getCurrentTime() - $due > self::MAX_DELAY;
  }

}
