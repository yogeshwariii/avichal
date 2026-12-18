<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\avichal\Enum\AiError;
use Drupal\avichal\Enum\AiPurpose;
use Drupal\avichal\Enum\GoalStatus;
use Drupal\Core\Database\Connection;

/**
 * Requests AI plans for goals and saves what the user accepts.
 */
class GoalPlanService {

  public function __construct(
    private readonly Connection $database,
    private readonly AIService $aiService,
    private readonly GoalService $goalService,
    private readonly TaskService $taskService,
  ) {}

  /**
   * Whether a goal can still be planned.
   */
  public static function canPlan(object $goal): bool {
    return in_array($goal->status, [GoalStatus::Active->value, GoalStatus::Draft->value], TRUE);
  }

  /**
   * Asks for a plan.
   *
   * @return int|\Drupal\avichal\Enum\AiError
   *   The request ID, or the reason why it is not possible.
   */
  public function request(int $goal_id, int $uid): int|AiError {
    $goal = $this->goalService->getGoal($goal_id, $uid);
    return $goal && self::canPlan($goal)
      ? $this->aiService->request($uid, AiPurpose::GoalPlan, $goal_id)
      : AiError::SubjectMissing;
  }

  /**
   * Loads the newest request for a goal, with its draft if it is ready.
   */
  public function getLatest(int $goal_id, int $uid): ?object {
    return $this->aiService->getLatest($uid, AiPurpose::GoalPlan, $goal_id);
  }

  /**
   * Saves the parts of a draft that the user kept, as the user edited them.
   *
   * @param int $request_id
   *   The request with the draft.
   * @param int $goal_id
   *   The goal.
   * @param int $uid
   *   The owner's user ID.
   * @param array $milestones
   *   Milestone values in order.
   * @param array $tasks
   *   Task values: title, instructions, task_type and estimated_minutes.
   * @param int|null $task_milestone
   *   The key in $milestones the tasks belong to, or NULL for none.
   *
   * @return bool
   *   FALSE if the draft was already used or is not for this goal.
   */
  public function save(int $request_id, int $goal_id, int $uid, array $milestones, array $tasks, ?int $task_milestone): bool {
    $latest = $this->getLatest($goal_id, $uid);
    if (!$latest || (int) $latest->id !== $request_id || !$this->goalService->getGoal($goal_id, $uid)) {
      return FALSE;
    }
    $transaction = $this->database->startTransaction();
    try {
      // First, so that two clicks cannot save the plan twice.
      $is_accepted = $this->aiService->accept($request_id, $uid);
      if ($is_accepted) {
        $ids = [];
        foreach ($milestones as $key => $milestone) {
          $ids[$key] = $this->goalService->createMilestone($goal_id, $uid, $milestone);
        }
        foreach ($tasks as $task) {
          $this->taskService->createTask($uid, $task + [
            'goal_id' => $goal_id,
            'milestone_id' => $ids[$task_milestone] ?? NULL,
            'scheduled_date' => NULL,
            'scheduled_time' => NULL,
            'priority' => 2,
            'reminder_lead' => NULL,
          ]);
        }
      }
      $transaction->commitOrRelease();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    return $is_accepted;
  }

}
