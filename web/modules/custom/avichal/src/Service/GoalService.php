<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Enum\MilestoneStatus;
use Drupal\avichal\Enum\TaskStatus;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Database\Connection;

/**
 * Reads and changes goals and milestones.
 *
 * Every method takes the user ID and only touches that user's data. This
 * protects the data even if a route is missing its access check.
 */
class GoalService {

  /**
   * Goal columns a form may set.
   */
  private const array GOAL_FIELDS = [
    'title',
    'description',
    'motivation',
    'current_level',
    'weekly_minutes',
    'start_date',
    'target_date',
  ];

  /**
   * Milestone columns a form may set.
   */
  private const array MILESTONE_FIELDS = [
    'title',
    'description',
    'success_criteria',
    'start_date',
    'target_date',
    'status',
  ];

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly UserPreferencesService $preferences,
    private readonly EvidenceFiles $evidenceFiles,
  ) {}

  /**
   * Loads one goal.
   *
   * @return object|null
   *   The goal row, or NULL if it does not exist or belongs to someone else.
   */
  public function getGoal(int $goal_id, int $uid): ?object {
    return $this->database->select('avichal_goals', 'g')
      ->fields('g')
      ->condition('g.id', $goal_id)
      ->condition('g.uid', $uid)
      ->execute()
      ->fetchObject() ?: NULL;
  }

  /**
   * Loads a user's goals with milestone counts, nearest target date first.
   *
   * @return object[]
   *   Goal rows keyed by ID, with milestones_done and milestones_total added.
   */
  public function getGoals(int $uid): array {
    $goals = $this->database->select('avichal_goals', 'g')
      ->fields('g')
      ->condition('g.uid', $uid)
      ->execute()
      ->fetchAllAssoc('id');

    foreach ($goals as $goal) {
      $goal->milestones_done = 0;
      $goal->milestones_total = 0;
    }

    $query = $this->database->select('avichal_milestones', 'm');
    $query->join('avichal_goals', 'g', '[g].[id] = [m].[goal_id]');
    $query->fields('m', ['goal_id', 'status']);
    $query->addExpression('COUNT([m].[id])', 'amount');
    $query->condition('g.uid', $uid)
      ->condition('m.status', MilestoneStatus::Skipped->value, '<>')
      ->groupBy('m.goal_id')
      ->groupBy('m.status');
    foreach ($query->execute() as $row) {
      $goals[$row->goal_id]->milestones_total += (int) $row->amount;
      if ($row->status === MilestoneStatus::Completed->value) {
        $goals[$row->goal_id]->milestones_done = (int) $row->amount;
      }
    }

    // Goals without a target date come last.
    uasort($goals, fn (object $a, object $b): int =>
      [$a->target_date ?? '9999', $a->id] <=> [$b->target_date ?? '9999', $b->id]
    );
    return $goals;
  }

  /**
   * Creates a goal.
   *
   * @return int
   *   The new goal ID.
   */
  public function createGoal(int $uid, array $values, GoalStatus $status = GoalStatus::Active): int {
    $now = $this->time->getRequestTime();
    $id = (int) $this->database->insert('avichal_goals')
      ->fields([
        'uid' => $uid,
        'status' => $status->value,
        'created' => $now,
        'changed' => $now,
      ] + array_intersect_key($values, array_flip(self::GOAL_FIELDS)))
      ->execute();
    $this->invalidate($id, $uid);
    return $id;
  }

  /**
   * Updates the details of a goal.
   *
   * @return bool
   *   FALSE if the user does not own the goal.
   */
  public function updateGoal(int $goal_id, int $uid, array $values): bool {
    if (!$this->getGoal($goal_id, $uid)) {
      return FALSE;
    }
    $this->database->update('avichal_goals')
      ->fields(['changed' => $this->time->getRequestTime()] + array_intersect_key($values, array_flip(self::GOAL_FIELDS)))
      ->condition('id', $goal_id)
      ->condition('uid', $uid)
      ->execute();
    $this->invalidate($goal_id, $uid);
    return TRUE;
  }

  /**
   * Moves a goal to another status.
   *
   * @return bool
   *   FALSE if the user does not own the goal or the change is not allowed.
   */
  public function changeGoalStatus(int $goal_id, int $uid, GoalStatus $next): bool {
    $goal = $this->getGoal($goal_id, $uid);
    if (!$goal || !in_array($next, GoalStatus::from($goal->status)->nextStatuses(), TRUE)) {
      return FALSE;
    }
    $now = $this->time->getRequestTime();
    $fields = ['status' => $next->value, 'changed' => $now];
    if ($next === GoalStatus::Completed) {
      $fields['completed'] = $now;
    }
    elseif ($next === GoalStatus::Active) {
      $fields['completed'] = NULL;
    }
    $this->database->update('avichal_goals')
      ->fields($fields)
      ->condition('id', $goal_id)
      ->condition('uid', $uid)
      ->execute();
    if ($next === GoalStatus::Active) {
      $this->unscheduleOldTasks($goal_id, $uid);
    }
    $this->invalidate($goal_id, $uid);
    return TRUE;
  }

  /**
   * Deletes a goal and everything that belongs to it.
   *
   * @return bool
   *   FALSE if the user does not own the goal.
   */
  public function deleteGoal(int $goal_id, int $uid): bool {
    if (!$this->getGoal($goal_id, $uid)) {
      return FALSE;
    }
    $this->deleteGoals([$goal_id]);
    $this->invalidate($goal_id, $uid);
    return TRUE;
  }

  /**
   * Deletes everything a user owns. Used when an account is deleted.
   */
  public function deleteAllForUser(int $uid): void {
    $this->database->delete('avichal_ai_requests')
      ->condition('uid', $uid)
      ->execute();
    $goal_ids = $this->database->select('avichal_goals', 'g')
      ->fields('g', ['id'])
      ->condition('g.uid', $uid)
      ->execute()
      ->fetchCol();
    if ($goal_ids) {
      $this->deleteGoals($goal_ids);
      foreach ($goal_ids as $goal_id) {
        $this->invalidate((int) $goal_id, $uid);
      }
    }
  }

  /**
   * Loads the milestones of a goal in display order.
   *
   * @return object[]
   *   Milestone rows keyed by ID. Empty if the user does not own the goal.
   */
  public function getMilestones(int $goal_id, int $uid): array {
    $query = $this->database->select('avichal_milestones', 'm');
    $query->join('avichal_goals', 'g', '[g].[id] = [m].[goal_id]');
    return $query->fields('m')
      ->condition('m.goal_id', $goal_id)
      ->condition('g.uid', $uid)
      ->orderBy('m.weight')
      ->orderBy('m.id')
      ->execute()
      ->fetchAllAssoc('id');
  }

  /**
   * Loads one milestone.
   *
   * @return object|null
   *   The row, or NULL if it is not part of this goal or not the user's.
   */
  public function getMilestone(int $milestone_id, int $goal_id, int $uid): ?object {
    $query = $this->database->select('avichal_milestones', 'm');
    $query->join('avichal_goals', 'g', '[g].[id] = [m].[goal_id]');
    return $query->fields('m')
      ->condition('m.id', $milestone_id)
      ->condition('m.goal_id', $goal_id)
      ->condition('g.uid', $uid)
      ->execute()
      ->fetchObject() ?: NULL;
  }

  /**
   * Adds a milestone to the end of a goal.
   *
   * @return int|null
   *   The new milestone ID, or NULL if the user does not own the goal.
   */
  public function createMilestone(int $goal_id, int $uid, array $values): ?int {
    if (!$this->getGoal($goal_id, $uid)) {
      return NULL;
    }
    $query = $this->database->select('avichal_milestones', 'm')
      ->condition('m.goal_id', $goal_id);
    $query->addExpression('MAX([m].[weight])');
    $last_weight = $query->execute()->fetchField();

    $now = $this->time->getRequestTime();
    $id = (int) $this->database->insert('avichal_milestones')
      ->fields([
        'goal_id' => $goal_id,
        'weight' => is_numeric($last_weight) ? (int) $last_weight + 1 : 0,
        'created' => $now,
        'changed' => $now,
      ] + $this->milestoneFields($values) + ['status' => MilestoneStatus::Pending->value])
      ->execute();
    $this->invalidate($goal_id, $uid);
    return $id;
  }

  /**
   * Updates a milestone.
   *
   * @return bool
   *   FALSE if the milestone is not part of this goal or not the user's.
   */
  public function updateMilestone(int $milestone_id, int $goal_id, int $uid, array $values): bool {
    $milestone = $this->getMilestone($milestone_id, $goal_id, $uid);
    if (!$milestone) {
      return FALSE;
    }
    $fields = $this->milestoneFields($values);
    // Editing a finished milestone must not change when it was completed.
    if (($fields['status'] ?? NULL) === $milestone->status) {
      unset($fields['completed']);
    }
    $this->database->update('avichal_milestones')
      ->fields(['changed' => $this->time->getRequestTime()] + $fields)
      ->condition('id', $milestone_id)
      ->execute();
    $this->invalidate($goal_id, $uid);
    return TRUE;
  }

  /**
   * Saves a new milestone order.
   *
   * @param int $goal_id
   *   The goal ID.
   * @param int $uid
   *   The owner's user ID.
   * @param array $weights
   *   Submitted weights keyed by milestone ID. Unknown IDs are ignored.
   */
  public function reorderMilestones(int $goal_id, int $uid, array $weights): void {
    $weights = array_intersect_key($weights, $this->getMilestones($goal_id, $uid));
    asort($weights);
    $transaction = $this->database->startTransaction();
    try {
      foreach (array_keys($weights) as $position => $milestone_id) {
        $this->database->update('avichal_milestones')
          ->fields(['weight' => $position])
          ->condition('id', $milestone_id)
          ->execute();
      }
      $transaction->commitOrRelease();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->invalidate($goal_id, $uid);
  }

  /**
   * Deletes a milestone.
   *
   * @return bool
   *   FALSE if the milestone is not part of this goal or not the user's.
   */
  public function deleteMilestone(int $milestone_id, int $goal_id, int $uid): bool {
    if (!$this->getMilestone($milestone_id, $goal_id, $uid)) {
      return FALSE;
    }
    $transaction = $this->database->startTransaction();
    try {
      // Its tasks, resources and tests stay in the goal, without a milestone.
      foreach (['avichal_tasks', 'avichal_learning_resources', 'avichal_assessments'] as $table) {
        $this->database->update($table)
          ->fields(['milestone_id' => NULL])
          ->condition('milestone_id', $milestone_id)
          ->execute();
      }
      $this->database->delete('avichal_milestones')
        ->condition('id', $milestone_id)
        ->execute();
      $transaction->commitOrRelease();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->invalidate($goal_id, $uid);
    return TRUE;
  }

  /**
   * Keeps allowed milestone values and sets the completion time.
   */
  private function milestoneFields(array $values): array {
    $fields = array_intersect_key($values, array_flip(self::MILESTONE_FIELDS));
    if (isset($fields['status'])) {
      $done = $fields['status'] === MilestoneStatus::Completed->value;
      $fields['completed'] = $done ? $this->time->getRequestTime() : NULL;
    }
    return $fields;
  }

  /**
   * Deletes goals and their children together, or not at all.
   *
   * MySQL does not enforce Drupal's foreign keys, so children are removed here.
   */
  private function deleteGoals(array $goal_ids): void {
    $reports = $this->database->select('avichal_task_reports', 'r');
    $reports->join('avichal_tasks', 't', '[t].[id] = [r].[task_id]');
    $fids = $reports->fields('r', ['evidence_fid'])
      ->condition('t.goal_id', $goal_ids, 'IN')
      ->isNotNull('r.evidence_fid')
      ->execute()
      ->fetchCol();
    $transaction = $this->database->startTransaction();
    try {
      $task_ids = $this->database->select('avichal_tasks', 't')
        ->fields('t', ['id'])
        ->condition('t.goal_id', $goal_ids, 'IN');
      $this->database->delete('avichal_task_reports')
        ->condition('task_id', $task_ids, 'IN')
        ->execute();
      $this->database->delete('avichal_task_sessions')
        ->condition('task_id', $task_ids, 'IN')
        ->execute();
      $this->database->delete('avichal_tasks')
        ->condition('goal_id', $goal_ids, 'IN')
        ->execute();
      $assessment_ids = $this->database->select('avichal_assessments', 'a')
        ->fields('a', ['id'])
        ->condition('a.goal_id', $goal_ids, 'IN');
      $this->database->delete('avichal_assessment_attempts')
        ->condition('assessment_id', $assessment_ids, 'IN')
        ->execute();
      foreach (['avichal_assessments', 'avichal_learning_resources', 'avichal_milestones'] as $table) {
        $this->database->delete($table)
          ->condition('goal_id', $goal_ids, 'IN')
          ->execute();
      }
      $this->database->delete('avichal_goals')
        ->condition('id', $goal_ids, 'IN')
        ->execute();
      $transaction->commitOrRelease();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    $this->evidenceFiles->delete($fids);
  }

  /**
   * Removes past days from planned tasks when a goal becomes active again.
   *
   * Otherwise a break would end with a list of missed tasks.
   */
  private function unscheduleOldTasks(int $goal_id, int $uid): void {
    $this->database->update('avichal_tasks')
      ->fields([
        'scheduled_date' => NULL,
        'reminder_at' => NULL,
        'changed' => $this->time->getRequestTime(),
      ])
      ->condition('goal_id', $goal_id)
      ->condition('status', TaskStatus::Planned->value)
      ->condition('scheduled_date', $this->preferences->getToday($uid), '<')
      ->execute();
  }

  /**
   * Clears cached pages that show this goal.
   */
  private function invalidate(int $goal_id, int $uid): void {
    $this->cacheTagsInvalidator->invalidateTags([
      "avichal_goal:$goal_id",
      "avichal_goal_list:$uid",
    ]);
  }

}
