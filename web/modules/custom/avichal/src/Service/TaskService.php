<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Enum\TaskStatus;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Reads and changes tasks and focus sessions.
 *
 * As in GoalService, methods that take a user ID only touch that user's data.
 */
class TaskService {

  /**
   * The focus time when the user does not choose one.
   */
  public const int DEFAULT_FOCUS_MINUTES = 25;

  /**
   * Sessions running longer than this were almost certainly forgotten.
   */
  private const int MAX_SESSION_SECONDS = 4 * 3600;

  /**
   * Task columns a form may set.
   */
  private const array TASK_FIELDS = [
    'goal_id',
    'milestone_id',
    'title',
    'instructions',
    'task_type',
    'scheduled_date',
    'scheduled_time',
    'estimated_minutes',
    'priority',
    'evidence_required',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly UserPreferencesService $preferences,
    private readonly EvidenceFiles $evidenceFiles,
    #[Autowire(service: 'lock')]
    private readonly LockBackendInterface $lock,
  ) {}

  /**
   * Loads one task with the titles of its goal and milestone.
   *
   * @return object|null
   *   The task row, or NULL if it does not exist or belongs to someone else.
   */
  public function getTask(int $task_id, int $uid): ?object {
    return $this->taskQuery($uid)
      ->condition('t.id', $task_id)
      ->execute()
      ->fetchObject() ?: NULL;
  }

  /**
   * Loads tasks between two days, including both. Paused goals are left out.
   *
   * @return object[]
   *   Task rows keyed by ID, in the order they should be done.
   */
  public function getTasksBetween(int $uid, string $from, string $to): array {
    return $this->taskQuery($uid)
      ->condition('t.scheduled_date', [$from, $to], 'BETWEEN')
      ->condition('g.status', [GoalStatus::Active->value, GoalStatus::Completed->value], 'IN')
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Loads tasks for the Today page: today's, and unfinished ones already begun.
   *
   * @return object[]
   *   Task rows keyed by ID.
   */
  public function getTodayTasks(int $uid): array {
    $query = $this->taskQuery($uid);
    $query->condition('g.status', [GoalStatus::Active->value, GoalStatus::Completed->value], 'IN')
      ->condition($query->orConditionGroup()
        ->condition('t.scheduled_date', $this->preferences->getToday($uid))
        ->condition('t.status', TaskStatus::InProgress->value)
      );
    return $query->execute()->fetchAllAssoc('id');
  }

  /**
   * Loads tasks missed in the last seven days.
   *
   * @return object[]
   *   Task rows keyed by ID.
   */
  public function getRecentlyMissed(int $uid): array {
    $week_ago = (new \DateTimeImmutable($this->preferences->getToday($uid)))->modify('-7 days')->format('Y-m-d');
    return $this->taskQuery($uid)
      ->condition('g.status', GoalStatus::Active->value)
      ->condition('t.status', TaskStatus::Missed->value)
      ->condition('t.scheduled_date', $week_ago, '>=')
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Loads open tasks of active goals that have no day yet.
   *
   * @return object[]
   *   Task rows keyed by ID.
   */
  public function getUnscheduled(int $uid): array {
    return $this->taskQuery($uid)
      ->condition('g.status', GoalStatus::Active->value)
      ->condition('t.status', TaskStatus::Planned->value)
      ->isNull('t.scheduled_date')
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Loads all tasks of a goal.
   *
   * @return object[]
   *   Task rows keyed by ID.
   */
  public function getGoalTasks(int $goal_id, int $uid): array {
    return $this->taskQuery($uid)
      ->condition('t.goal_id', $goal_id)
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Creates a task.
   *
   * @param int $uid
   *   The owner's user ID.
   * @param array $values
   *   Column values, plus reminder_lead: minutes before the start time, or NULL
   *   for no reminder.
   *
   * @return int|null
   *   The task ID, or NULL if the goal or milestone is not the user's.
   */
  public function createTask(int $uid, array $values): ?int {
    if (!$this->isValidParent($uid, $values)) {
      return NULL;
    }
    $now = $this->time->getRequestTime();
    $id = (int) $this->database->insert('avichal_tasks')
      ->fields([
        'status' => TaskStatus::Planned->value,
        'reminder_at' => $this->reminderTime($uid, $values),
        'created' => $now,
        'changed' => $now,
      ] + array_intersect_key($values, array_flip(self::TASK_FIELDS)))
      ->execute();
    $this->invalidate((int) $values['goal_id']);
    return $id;
  }

  /**
   * Updates a task. Takes the same complete set of values as createTask().
   *
   * @return bool
   *   FALSE if the task, goal or milestone is not the user's.
   */
  public function updateTask(int $task_id, int $uid, array $values): bool {
    $task = $this->getTask($task_id, $uid);
    if (!$task || !$this->isValidParent($uid, $values)) {
      return FALSE;
    }
    $fields = array_intersect_key($values, array_flip(self::TASK_FIELDS));
    $fields['changed'] = $this->time->getRequestTime();
    $fields['reminder_at'] = $this->reminderTime($uid, $values);
    if ($fields['reminder_at'] !== $this->toInt($task->reminder_at)) {
      $fields['reminder_sent'] = NULL;
    }

    $new_date = $values['scheduled_date'] ?? NULL;
    if ($task->scheduled_date && (!$new_date || $new_date > $task->scheduled_date)) {
      $fields['postponed_count'] = $task->postponed_count + 1;
    }
    // Giving a missed task a new day puts it back in the plan.
    if ($task->status === TaskStatus::Missed->value && (!$new_date || $new_date >= $this->preferences->getToday($uid))) {
      $fields['status'] = TaskStatus::Planned->value;
    }
    $this->saveTask($task_id, $fields);
    $this->invalidate((int) $task->goal_id, (int) $values['goal_id']);
    return TRUE;
  }

  /**
   * Deletes a task with its sessions and reports.
   */
  public function deleteTask(int $task_id, int $uid): bool {
    $task = $this->getTask($task_id, $uid);
    if (!$task) {
      return FALSE;
    }
    $fids = $this->database->select('avichal_task_reports', 'r')
      ->fields('r', ['evidence_fid'])
      ->condition('r.task_id', $task_id)
      ->isNotNull('r.evidence_fid')
      ->execute()
      ->fetchCol();
    $transaction = $this->database->startTransaction();
    try {
      $this->database->delete('avichal_task_reports')->condition('task_id', $task_id)->execute();
      $this->database->delete('avichal_task_sessions')->condition('task_id', $task_id)->execute();
      $this->database->delete('avichal_tasks')->condition('id', $task_id)->execute();
      $transaction->commitOrRelease();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->evidenceFiles->delete($fids);
    $this->invalidate((int) $task->goal_id);
    return TRUE;
  }

  /**
   * Starts or resumes work. A session on another task is paused first.
   *
   * @return bool
   *   FALSE if the task is not the user's or is already closed.
   */
  public function startTask(int $task_id, int $uid, int $minutes = self::DEFAULT_FOCUS_MINUTES): bool {
    // The lock stops a double click from starting two sessions.
    $lock_name = "avichal_session:$uid";
    if (!$this->lock->acquire($lock_name)) {
      return FALSE;
    }
    try {
      $task = $this->getTask($task_id, $uid);
      if (!$task || !TaskStatus::from($task->status)->isOpen()) {
        return FALSE;
      }
      $running = $this->getRunningSession($uid);
      if ($running && (int) $running->task_id === $task_id) {
        return TRUE;
      }
      if ($running) {
        $this->endSession($running, 'paused');
      }
      $this->database->insert('avichal_task_sessions')
        ->fields([
          'task_id' => $task_id,
          'planned_minutes' => $minutes,
          'started' => $this->time->getRequestTime(),
        ])
        ->execute();
      $this->saveTask($task_id, ['status' => TaskStatus::InProgress->value]);
      $this->invalidate((int) $task->goal_id);
      return TRUE;
    }
    finally {
      $this->lock->release($lock_name);
    }
  }

  /**
   * Pauses the running session of a task.
   */
  public function pauseTask(int $task_id, int $uid): bool {
    $running = $this->getRunningSession($uid);
    if (!$running || (int) $running->task_id !== $task_id) {
      return FALSE;
    }
    $this->endSession($running, 'paused');
    return TRUE;
  }

  /**
   * Whether a task still needs a report before it can be completed.
   */
  public function needsEvidence(object $task): bool {
    return $task->evidence_required && !$this->database->select('avichal_task_reports', 'r')
      ->condition('r.task_id', $task->id)
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Marks a task as completed.
   *
   * @return bool
   *   FALSE if the task is not the user's, is closed or still needs evidence.
   */
  public function completeTask(int $task_id, int $uid): bool {
    $task = $this->getTask($task_id, $uid);
    return $task && !$this->needsEvidence($task) && $this->closeTask($task_id, $uid, TaskStatus::Completed);
  }

  /**
   * Skips a task the user decided not to do.
   */
  public function skipTask(int $task_id, int $uid): bool {
    return $this->closeTask($task_id, $uid, TaskStatus::Skipped);
  }

  /**
   * Plans a task for today: reopens a closed one or brings back a missed one.
   */
  public function planForToday(int $task_id, int $uid): bool {
    $task = $this->getTask($task_id, $uid);
    if (!$task || $task->status === TaskStatus::InProgress->value) {
      return FALSE;
    }
    $today = $this->preferences->getToday($uid);
    $fields = [
      'status' => TaskStatus::Planned->value,
      'scheduled_date' => $today,
      'completed' => NULL,
    ];
    if ($task->scheduled_date !== $today) {
      $lead = $this->getReminderLead($task, $uid);
      $reminder = $this->reminderTime($uid, [
        'scheduled_date' => $today,
        'scheduled_time' => $task->scheduled_time,
        'reminder_lead' => $lead,
      ]);
      // A reminder for a time that has already passed helps nobody.
      $fields['reminder_at'] = $reminder > $this->time->getRequestTime() ? $reminder : NULL;
      $fields['reminder_sent'] = NULL;
      if ($task->status === TaskStatus::Missed->value) {
        $fields['postponed_count'] = $task->postponed_count + 1;
      }
    }
    $this->saveTask($task_id, $fields);
    $this->invalidate((int) $task->goal_id);
    return TRUE;
  }

  /**
   * Puts a missed task back in the plan.
   *
   * @param int $task_id
   *   The task.
   * @param int $uid
   *   The owner's user ID.
   * @param string|null $date
   *   The new day, or NULL to choose one later.
   * @param int|null $minutes
   *   The new length, or NULL to keep it.
   *
   * @return bool
   *   FALSE if the task is not the user's or is not missed any more.
   */
  public function replanMissed(int $task_id, int $uid, ?string $date = NULL, ?int $minutes = NULL): bool {
    $task = $this->getTask($task_id, $uid);
    if ($task?->status !== TaskStatus::Missed->value) {
      return FALSE;
    }
    $values = [
      'goal_id' => $task->goal_id,
      'milestone_id' => $task->milestone_id,
      'scheduled_date' => $date,
      'scheduled_time' => $task->scheduled_time,
      'estimated_minutes' => $minutes ?? $task->estimated_minutes,
      'reminder_lead' => $this->getReminderLead($task, $uid),
    ];
    if ($this->reminderTime($uid, $values) <= $this->time->getRequestTime()) {
      $values['reminder_lead'] = NULL;
    }
    return $this->updateTask($task_id, $uid, $values);
  }

  /**
   * Skips a task only if it is still missed.
   */
  public function skipMissed(int $task_id, int $uid): bool {
    return $this->getTask($task_id, $uid)?->status === TaskStatus::Missed->value
      && $this->skipTask($task_id, $uid);
  }

  /**
   * Returns the user's running session, if any.
   *
   * @return object|null
   *   The session row with the task title added.
   */
  public function getRunningSession(int $uid): ?object {
    $query = $this->database->select('avichal_task_sessions', 's');
    $query->join('avichal_tasks', 't', '[t].[id] = [s].[task_id]');
    $query->join('avichal_goals', 'g', '[g].[id] = [t].[goal_id]');
    $query->fields('s');
    $query->addField('t', 'title', 'task_title');
    return $query->condition('g.uid', $uid)
      ->isNull('s.ended')
      ->execute()
      ->fetchObject() ?: NULL;
  }

  /**
   * Returns the recorded seconds of a task, without a running session.
   */
  public function getRecordedSeconds(int $task_id, int $uid): int {
    $query = $this->database->select('avichal_task_sessions', 's');
    $query->join('avichal_tasks', 't', '[t].[id] = [s].[task_id]');
    $query->join('avichal_goals', 'g', '[g].[id] = [t].[goal_id]');
    $query->addExpression('SUM([s].[ended] - [s].[started])');
    return (int) $query->condition('s.task_id', $task_id)
      ->condition('g.uid', $uid)
      ->isNotNull('s.ended')
      ->execute()
      ->fetchField();
  }

  /**
   * Returns how many minutes before the start a task reminds the user.
   *
   * @return int|null
   *   The minutes, or NULL if there is no reminder.
   */
  public function getReminderLead(object $task, int $uid): ?int {
    if ($task->reminder_at === NULL || !$task->scheduled_date || !$task->scheduled_time) {
      return NULL;
    }
    $start = $this->preferences->toTimestamp($uid, $task->scheduled_date, $task->scheduled_time);
    return intdiv($start - (int) $task->reminder_at, 60);
  }

  /**
   * Calculates the moment of a reminder, or NULL if there is none.
   */
  public function reminderTime(int $uid, array $values): ?int {
    if (!isset($values['reminder_lead'], $values['scheduled_date'], $values['scheduled_time'])) {
      return NULL;
    }
    return $this->preferences->toTimestamp($uid, $values['scheduled_date'], $values['scheduled_time'])
      - $values['reminder_lead'] * 60;
  }

  /**
   * Keeps reminders at the same local time after a timezone change.
   */
  public function shiftReminders(int $uid, \DateTimeZone $old, \DateTimeZone $new): void {
    $tasks = $this->taskQuery($uid)
      ->condition('t.reminder_at', $this->time->getRequestTime(), '>')
      ->isNull('t.reminder_sent')
      ->execute()
      ->fetchAllAssoc('id');
    foreach ($tasks as $task) {
      $local = (new \DateTimeImmutable("@$task->reminder_at"))->setTimezone($old)->format('Y-m-d H:i');
      $this->saveTask((int) $task->id, [
        'reminder_at' => (new \DateTimeImmutable($local, $new))->getTimestamp(),
      ]);
    }
  }

  /**
   * Marks planned tasks from earlier days as missed. Runs on cron.
   *
   * The day ends at a different moment for each user, so "today" is worked out
   * per user.
   */
  public function markMissed(): void {
    // No timezone is more than 14 hours ahead of UTC.
    $latest_today = gmdate('Y-m-d', $this->time->getRequestTime() + 14 * 3600);
    $query = $this->database->select('avichal_tasks', 't');
    $query->join('avichal_goals', 'g', '[g].[id] = [t].[goal_id]');
    $rows = $query->fields('t', ['id', 'goal_id', 'scheduled_date'])
      ->fields('g', ['uid'])
      ->condition('t.status', TaskStatus::Planned->value)
      ->condition('t.scheduled_date', $latest_today, '<')
      ->condition('g.status', GoalStatus::Active->value)
      ->execute();
    $today = [];
    foreach ($rows as $row) {
      $today[$row->uid] ??= $this->preferences->getToday((int) $row->uid);
      if ($row->scheduled_date < $today[$row->uid]) {
        $this->saveTask((int) $row->id, ['status' => TaskStatus::Missed->value]);
        $this->invalidate((int) $row->goal_id);
      }
    }
  }

  /**
   * Ends sessions the user forgot to stop. Runs on cron.
   */
  public function closeAbandonedSessions(): void {
    $sessions = $this->database->select('avichal_task_sessions', 's')
      ->fields('s')
      ->isNull('s.ended')
      ->condition('s.started', $this->time->getRequestTime() - self::MAX_SESSION_SECONDS, '<')
      ->execute();
    foreach ($sessions as $session) {
      $this->endSession($session, 'abandoned');
    }
  }

  /**
   * Starts a query for the user's tasks, ordered by day, time and priority.
   */
  private function taskQuery(int $uid): SelectInterface {
    $query = $this->database->select('avichal_tasks', 't');
    $query->join('avichal_goals', 'g', '[g].[id] = [t].[goal_id]');
    $query->leftJoin('avichal_milestones', 'm', '[m].[id] = [t].[milestone_id]');
    $query->fields('t');
    $query->addField('g', 'title', 'goal_title');
    $query->addField('g', 'status', 'goal_status');
    $query->addField('m', 'title', 'milestone_title');
    // Tasks without a time come after tasks with one.
    $query->addExpression("COALESCE([t].[scheduled_time], '99:99')", 'sort_time');
    return $query->condition('g.uid', $uid)
      ->orderBy('t.scheduled_date')
      ->orderBy('sort_time')
      ->orderBy('t.priority')
      ->orderBy('t.id');
  }

  /**
   * Completes or skips an open task and ends its session.
   */
  private function closeTask(int $task_id, int $uid, TaskStatus $status): bool {
    $task = $this->getTask($task_id, $uid);
    if (!$task || !TaskStatus::from($task->status)->isOpen()) {
      return FALSE;
    }
    $running = $this->getRunningSession($uid);
    if ($running && (int) $running->task_id === $task_id) {
      $this->endSession($running, 'finished');
    }
    $done = $status === TaskStatus::Completed;
    $this->saveTask($task_id, [
      'status' => $status->value,
      'completed' => $done ? $this->time->getRequestTime() : NULL,
    ]);
    $this->invalidate((int) $task->goal_id);
    return TRUE;
  }

  /**
   * Ends a session. Forgotten sessions count only the planned minutes.
   */
  private function endSession(object $session, string $reason): void {
    $ended = $this->time->getRequestTime();
    if ($ended - $session->started > self::MAX_SESSION_SECONDS) {
      $ended = $session->started + $session->planned_minutes * 60;
      $reason = 'abandoned';
    }
    $this->database->update('avichal_task_sessions')
      ->fields(['ended' => $ended, 'end_reason' => $reason])
      ->condition('id', $session->id)
      ->isNull('ended')
      ->execute();
  }

  /**
   * Checks that the goal is the user's and the milestone is part of the goal.
   */
  private function isValidParent(int $uid, array $values): bool {
    $query = $this->database->select('avichal_goals', 'g')
      ->condition('g.id', $values['goal_id'])
      ->condition('g.uid', $uid);
    if (!empty($values['milestone_id'])) {
      $query->join('avichal_milestones', 'm', '[m].[goal_id] = [g].[id]');
      $query->condition('m.id', $values['milestone_id']);
    }
    return (bool) $query->countQuery()->execute()->fetchField();
  }

  /**
   * Writes task columns. Callers have already checked ownership.
   */
  private function saveTask(int $task_id, array $fields): void {
    $this->database->update('avichal_tasks')
      ->fields($fields + ['changed' => $this->time->getRequestTime()])
      ->condition('id', $task_id)
      ->execute();
  }

  /**
   * Converts a nullable database number to an integer.
   */
  private function toInt(mixed $value): ?int {
    return $value === NULL ? NULL : (int) $value;
  }

  /**
   * Clears cached goal pages, which list the tasks.
   */
  private function invalidate(int ...$goal_ids): void {
    $this->cacheTagsInvalidator->invalidateTags(array_map(
      fn (int $id): string => "avichal_goal:$id",
      $goal_ids,
    ));
  }

}
