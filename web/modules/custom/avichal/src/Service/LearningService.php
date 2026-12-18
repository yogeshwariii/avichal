<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\avichal\Enum\ResourceStatus;
use Drupal\avichal\Enum\ResourceType;
use Drupal\avichal\HtmlText;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;
use Drupal\Core\Queue\QueueFactory;

/**
 * Stores learning resources and retrieves their text.
 *
 * As in GoalService, every method that takes a user ID only touches that
 * user's data.
 */
class LearningService {

  /**
   * The queue that downloads web pages.
   */
  public const string QUEUE = 'avichal_resource';

  /**
   * The longest text that is stored, in characters.
   */
  public const int MAX_CHARACTERS = 100000;

  /**
   * Columns for lists. The long texts are left out.
   */
  private const array LIST_FIELDS = [
    'id',
    'goal_id',
    'milestone_id',
    'title',
    'source_type',
    'url',
    'status',
    'created',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly QueueFactory $queueFactory,
    private readonly LoggerChannelFactoryInterface $loggerFactory,
    private readonly GoalService $goalService,
    private readonly PageFetcher $pageFetcher,
  ) {}

  /**
   * Loads one resource with its text.
   *
   * @return object|null
   *   The row, or NULL if it is not part of this goal or not the user's.
   */
  public function getResource(int $resource_id, int $goal_id, int $uid): ?object {
    return $this->query($uid)
      ->fields('r')
      ->condition('r.id', $resource_id)
      ->condition('r.goal_id', $goal_id)
      ->execute()
      ->fetchObject() ?: NULL;
  }

  /**
   * Loads a user's resources, without their texts, newest first.
   *
   * @return object[]
   *   Resource rows keyed by ID.
   */
  public function getResources(int $uid, ?int $goal_id = NULL, ?int $milestone_id = NULL): array {
    $query = $this->query($uid)->fields('r', self::LIST_FIELDS);
    if ($goal_id !== NULL) {
      $query->condition('r.goal_id', $goal_id);
    }
    if ($milestone_id !== NULL) {
      $query->condition('r.milestone_id', $milestone_id);
    }
    return $query->orderBy('r.id', 'DESC')->execute()->fetchAllAssoc('id');
  }

  /**
   * Adds a web page. Its text is downloaded by cron.
   *
   * @return int|null
   *   The new ID, or NULL if the goal, milestone or address is not valid.
   */
  public function addUrl(int $goal_id, int $uid, string $title, string $url, ?int $milestone_id = NULL): ?int {
    if (!PageFetcher::isAllowedUrl($url)) {
      return NULL;
    }
    $id = $this->insert($goal_id, $uid, $milestone_id, [
      'title' => $title,
      'source_type' => ResourceType::Url->value,
      'url' => $url,
      'status' => ResourceStatus::Pending->value,
    ]);
    if ($id) {
      $this->queueFactory->get(self::QUEUE)->createItem($id);
    }
    return $id;
  }

  /**
   * Adds pasted text.
   *
   * @return int|null
   *   The new ID, or NULL if the goal, milestone or text is not valid.
   */
  public function addText(int $goal_id, int $uid, string $title, string $text, ?int $milestone_id = NULL): ?int {
    $text = $this->limit(HtmlText::clean($text));
    if ($text === '') {
      return NULL;
    }
    return $this->insert($goal_id, $uid, $milestone_id, [
      'title' => $title,
      'source_type' => ResourceType::Text->value,
      'content' => $text,
      'status' => ResourceStatus::Ready->value,
      'retrieved' => $this->time->getRequestTime(),
    ]);
  }

  /**
   * Changes the title and milestone, and the text if it was pasted.
   *
   * @return bool
   *   FALSE if the resource is not the user's or a value is not valid.
   */
  public function updateResource(int $resource_id, int $goal_id, int $uid, string $title, ?int $milestone_id, ?string $text = NULL): bool {
    $resource = $this->getResource($resource_id, $goal_id, $uid);
    if (!$resource || !$this->isValidMilestone($milestone_id, $goal_id, $uid)) {
      return FALSE;
    }
    $fields = ['title' => $title, 'milestone_id' => $milestone_id];
    if ($text !== NULL && $resource->source_type === ResourceType::Text->value) {
      $fields['content'] = $this->limit(HtmlText::clean($text));
      if ($fields['content'] === '') {
        return FALSE;
      }
      // An explanation of the old text would be wrong.
      if ($fields['content'] !== $resource->content) {
        $fields['explanation'] = NULL;
      }
    }
    $this->database->update('avichal_learning_resources')
      ->fields($fields)
      ->condition('id', $resource_id)
      ->execute();
    $this->invalidate($goal_id);
    return TRUE;
  }

  /**
   * Tries again to download a page that could not be read.
   *
   * @return bool
   *   FALSE if the resource is not the user's or has not failed.
   */
  public function retry(int $resource_id, int $goal_id, int $uid): bool {
    if (!$this->getResource($resource_id, $goal_id, $uid)) {
      return FALSE;
    }
    // The status condition stops two clicks from adding two downloads.
    $changed = $this->database->update('avichal_learning_resources')
      ->fields(['status' => ResourceStatus::Pending->value])
      ->condition('id', $resource_id)
      ->condition('status', ResourceStatus::Failed->value)
      ->execute();
    if (!$changed) {
      return FALSE;
    }
    $this->queueFactory->get(self::QUEUE)->createItem($resource_id);
    $this->invalidate($goal_id);
    return TRUE;
  }

  /**
   * Deletes a resource.
   *
   * @return bool
   *   FALSE if the resource is not part of this goal or not the user's.
   */
  public function deleteResource(int $resource_id, int $goal_id, int $uid): bool {
    if (!$this->getResource($resource_id, $goal_id, $uid)) {
      return FALSE;
    }
    $this->database->delete('avichal_learning_resources')
      ->condition('id', $resource_id)
      ->execute();
    $this->invalidate($goal_id);
    return TRUE;
  }

  /**
   * Downloads the text of a waiting resource. Called by the queue worker.
   */
  public function retrieve(int $resource_id): void {
    $resource = $this->database->select('avichal_learning_resources', 'r')
      ->fields('r', ['goal_id', 'url'])
      ->condition('r.id', $resource_id)
      ->condition('r.status', ResourceStatus::Pending->value)
      ->execute()
      ->fetchObject();
    // The user may have deleted it in the meantime.
    if (!$resource) {
      return;
    }
    try {
      $fields = [
        'content' => $this->limit($this->pageFetcher->fetch((string) $resource->url)),
        'status' => ResourceStatus::Ready->value,
        'retrieved' => $this->time->getCurrentTime(),
      ];
    }
    catch (\RuntimeException $e) {
      // The address is private to the user, so it is not logged.
      $this->loggerFactory->get('avichal')->notice('Learning resource @id could not be read: @reason', [
        '@id' => $resource_id,
        '@reason' => $e->getMessage(),
      ]);
      $fields = ['status' => ResourceStatus::Failed->value];
    }
    $this->database->update('avichal_learning_resources')
      ->fields($fields)
      ->condition('id', $resource_id)
      ->execute();
    $this->invalidate((int) $resource->goal_id);
  }

  /**
   * Starts a query that only finds resources of one user.
   */
  private function query(int $uid): SelectInterface {
    $query = $this->database->select('avichal_learning_resources', 'r');
    $query->join('avichal_goals', 'g', '[g].[id] = [r].[goal_id]');
    $query->condition('g.uid', $uid);
    return $query;
  }

  /**
   * Saves a new resource after checking its goal and milestone.
   */
  private function insert(int $goal_id, int $uid, ?int $milestone_id, array $fields): ?int {
    if (!$this->goalService->getGoal($goal_id, $uid) || !$this->isValidMilestone($milestone_id, $goal_id, $uid)) {
      return NULL;
    }
    $id = (int) $this->database->insert('avichal_learning_resources')
      ->fields($fields + [
        'goal_id' => $goal_id,
        'milestone_id' => $milestone_id,
        'created' => $this->time->getRequestTime(),
      ])
      ->execute();
    $this->invalidate($goal_id);
    return $id;
  }

  /**
   * Checks that an optional milestone belongs to the goal.
   */
  private function isValidMilestone(?int $milestone_id, int $goal_id, int $uid): bool {
    return $milestone_id === NULL || $this->goalService->getMilestone($milestone_id, $goal_id, $uid) !== NULL;
  }

  /**
   * Cuts a text to the longest length that is stored.
   */
  private function limit(string $text): string {
    return mb_substr($text, 0, self::MAX_CHARACTERS);
  }

  /**
   * Clears cached pages that show the resources of this goal.
   */
  private function invalidate(int $goal_id): void {
    $this->cacheTagsInvalidator->invalidateTags(["avichal_goal:$goal_id"]);
  }

}
