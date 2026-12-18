<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Service\NotificationService;
use Drupal\Core\Http\ClientFactory;
use Drupal\user\Entity\User;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Minishlink\WebPush\VAPID;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests reminders with a fake push service.
 */
#[CoversClass(NotificationService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class NotificationServiceTest extends PlanTestBase {

  /**
   * Requests sent to the fake push service.
   */
  protected array $requests = [];

  /**
   * Answers of the fake push service.
   */
  protected MockHandler $answers;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setSetting('avichal_vapid', ['subject' => 'https://example.com'] + VAPID::createVapidKeys());
    $this->answers = new MockHandler();
    $stack = HandlerStack::create($this->answers);
    $stack->push(Middleware::history($this->requests));
    $this->container->set('http_client_factory', new ClientFactory($stack));
    // Rebuild the service with the fake client.
    $this->container->set(NotificationService::class, NULL);
  }

  /**
   * Registers a browser.
   */
  protected function subscribe(int $uid, string $name = 'a', string $host = 'https://fcm.googleapis.com'): bool {
    $auth = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
    return $this->notifications()->subscribe($uid, "$host/send/$name", VAPID::createVapidKeys()['publicKey'], $auth);
  }

  /**
   * Returns the service under test.
   */
  protected function notifications(): NotificationService {
    return $this->container->get(NotificationService::class);
  }

  /**
   * Creates a task at 18:00 today with a reminder 30 minutes before.
   */
  protected function createReminderTask(int $uid): int {
    return $this->tasks->createTask($uid, $this->taskValues($this->createGoal($uid), [
      'scheduled_time' => '18:00',
      'reminder_lead' => 30,
    ]));
  }

  /**
   * Counts rows in the subscription table.
   */
  protected function countSubscriptions(): int {
    return (int) $this->container->get('database')->select('avichal_push_subscriptions')->countQuery()->execute()->fetchField();
  }

  /**
   * Tests that a reminder is sent once, at the right time.
   */
  public function testReminderIsSentOnce(): void {
    $uid = $this->createMember();
    $this->subscribe($uid);
    $this->createReminderTask($uid);

    $this->setTime('2026-03-04 17:29');
    $this->container->get('cron')->run();
    $this->assertCount(0, $this->requests);

    $this->answers->append(new Response(201));
    $this->setTime('2026-03-04 17:31');
    $this->container->get('cron')->run();
    $this->assertCount(1, $this->requests);
    $request = $this->requests[0]['request'];
    $this->assertSame('https://fcm.googleapis.com/send/a', (string) $request->getUri());
    $this->assertSame('aes128gcm', $request->getHeaderLine('Content-Encoding'));
    $this->assertStringStartsWith('vapid ', $request->getHeaderLine('Authorization'));
    // The text is encrypted.
    $this->assertStringNotContainsString('Read a chapter', (string) $request->getBody());

    $this->setTime('2026-03-04 17:36');
    $this->container->get('cron')->run();
    $this->assertCount(1, $this->requests);
  }

  /**
   * Tests the cases in which no reminder may be sent.
   */
  public function testReminderIsNotSent(): void {
    $quiet = $this->createMember('UTC', ['quiet_start' => '17:00', 'quiet_end' => '07:00']);
    $started = $this->createMember();
    $this->subscribe($quiet, 'quiet');
    $this->subscribe($started, 'started');
    $this->createReminderTask($quiet);
    $this->tasks->startTask($this->createReminderTask($started), $started);
    $this->setTime('2026-03-04 17:31');
    $this->container->get('cron')->run();
    $this->assertCount(0, $this->requests);

    // Quiet hours are over, but the reminder must not arrive hours late.
    $this->setTime('2026-03-05 07:30');
    $this->container->get('cron')->run();
    $this->assertCount(0, $this->requests);

    // Cron did not run for a long time.
    $late = $this->createMember();
    $this->subscribe($late, 'late');
    $this->tasks->createTask($late, $this->taskValues($this->createGoal($late), [
      'scheduled_date' => '2026-03-05',
      'scheduled_time' => '09:00',
      'reminder_lead' => 0,
    ]));
    $this->setTime('2026-03-05 13:00');
    $this->container->get('cron')->run();
    $this->assertCount(0, $this->requests);
  }

  /**
   * Tests expired subscriptions and temporary problems.
   */
  public function testPushServiceErrors(): void {
    $uid = $this->createMember();
    $task = $this->createReminderTask($uid);
    $this->subscribe($uid);
    $id = (int) $this->container->get('database')->query('SELECT MAX([id]) FROM {avichal_push_subscriptions}')->fetchField();
    $this->setTime('2026-03-04 17:31');
    $item = [
      'task_id' => $task,
      'uid' => $uid,
      'subscription_id' => $id,
      'due' => (int) strtotime('2026-03-04 17:30 UTC'),
    ];

    $this->answers->append(new Response(503));
    try {
      $this->notifications()->sendReminder($item);
      $this->fail('A temporary problem must reach the queue, so it tries again.');
    }
    catch (\RuntimeException) {
      $this->assertSame(1, $this->countSubscriptions());
    }

    $this->answers->append(new Response(410));
    $this->notifications()->sendReminder($item);
    $this->assertSame(0, $this->countSubscriptions());
  }

  /**
   * Tests which subscriptions are accepted, and who owns them.
   */
  public function testSubscriptions(): void {
    $first = $this->createMember();
    $second = $this->createMember();
    $this->assertFalse($this->subscribe($first, 'a', 'http://fcm.googleapis.com'));
    $this->assertFalse($this->subscribe($first, 'a', 'https://127.0.0.1'));
    $this->assertFalse($this->subscribe($first, 'a', 'https://evilfcm.googleapis.com.example.com'));
    $this->assertFalse($this->subscribe($first, 'a', 'https://notpush.apple.com'));
    $this->assertFalse($this->subscribe($first, 'a', 'https://fcm.googleapis.com:8080'));
    $this->assertFalse($this->notifications()->subscribe($first, 'https://fcm.googleapis.com/x', 'bad', 'bad'));
    $this->assertTrue($this->subscribe($first, 'b', 'https://web.push.apple.com'));
    $this->assertTrue($this->subscribe($first));

    // Another user cannot remove it, but takes it over in the same browser.
    $this->notifications()->unsubscribe($second, 'https://fcm.googleapis.com/send/a');
    $this->assertSame(2, $this->countSubscriptions());
    $this->subscribe($second);
    $this->assertSame(2, $this->countSubscriptions());
    $this->assertTrue($this->notifications()->hasSubscription($second));

    User::load($second)->delete();
    $this->assertSame(1, $this->countSubscriptions());

    for ($i = 0; $i < 12; $i++) {
      $this->subscribe($first, "many-$i");
    }
    $this->assertSame(10, $this->countSubscriptions());
  }

}
