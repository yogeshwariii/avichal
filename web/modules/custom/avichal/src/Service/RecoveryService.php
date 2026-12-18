<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\avichal\Enum\RecoveryAction;
use Drupal\Core\Database\Connection;

/**
 * Suggests a smaller plan after missed tasks, and applies it when accepted.
 *
 * The rules are simple on purpose, so that every suggestion can be explained.
 * No AI is involved.
 */
class RecoveryService {

  /**
   * A plan is offered from this many missed tasks in seven days.
   */
  public const int MIN_MISSED = 3;

  /**
   * Longer tasks are cut in half.
   */
  private const int SMALL_TASK_MINUTES = 30;

  /**
   * A task that was moved this often may not be needed.
   */
  private const int MANY_POSTPONEMENTS = 3;

  public function __construct(
    private readonly Connection $database,
    private readonly TaskService $taskService,
    private readonly PlanningService $planningService,
    private readonly UserPreferencesService $preferences,
  ) {}

  /**
   * Suggests what to do with each task missed in the last seven days.
   *
   * @return array
   *   Suggestions keyed by task ID, the most important first. Each has:
   *   - task: The task row.
   *   - action: A RecoveryAction.
   *   - date: The suggested day. If the action is not Plan, it is tomorrow.
   *   - minutes: The suggested length.
   *   - reason: unimportant, postponed, no_room, smaller or fits.
   */
  public function suggest(int $uid): array {
    $missed = $this->taskService->getRecentlyMissed($uid);
    uasort($missed, fn (object $a, object $b): int =>
      [$a->priority, $a->scheduled_date, $a->id] <=> [$b->priority, $b->scheduled_date, $b->id]
    );
    // Start tomorrow, so that today does not become harder.
    $tomorrow = (new \DateTimeImmutable($this->preferences->getToday($uid)))->modify('+1 day')->format('Y-m-d');
    $room = $this->planningService->getRoom($uid, $tomorrow, 7);

    $suggestions = [];
    foreach ($missed as $id => $task) {
      $minutes = $this->getSmallerMinutes((int) $task->estimated_minutes);
      $date = array_find_key($room, fn (int $free): bool => $free >= $minutes);
      $priority = (int) $task->priority;
      [$action, $reason] = match (TRUE) {
        $priority === 3 => [RecoveryAction::Drop, 'unimportant'],
        $priority !== 1 && $task->postponed_count >= self::MANY_POSTPONEMENTS => [RecoveryAction::Drop, 'postponed'],
        $date === NULL => [RecoveryAction::Later, 'no_room'],
        $minutes < $task->estimated_minutes => [RecoveryAction::Plan, 'smaller'],
        default => [RecoveryAction::Plan, 'fits'],
      };
      if ($action === RecoveryAction::Plan) {
        $room[$date] -= $minutes;
      }
      $suggestions[$id] = [
        'task' => $task,
        'action' => $action,
        'date' => $action === RecoveryAction::Plan ? $date : $tomorrow,
        'minutes' => $minutes,
        'reason' => $reason,
      ];
    }
    return $suggestions;
  }

  /**
   * Finds days that would have more work than the user has time for.
   *
   * @param int $uid
   *   The user ID.
   * @param array $choices
   *   See apply().
   *
   * @return array
   *   Days keyed by date, each with planned and available minutes.
   */
  public function getOverfullDays(int $uid, array $choices): array {
    $added = [];
    foreach ($choices as $choice) {
      if ($choice['action'] === RecoveryAction::Plan) {
        $added[$choice['date']] = ($added[$choice['date']] ?? 0) + $choice['minutes'];
      }
    }
    $overfull = [];
    foreach ($added as $date => $minutes) {
      $workload = $this->planningService->getWorkload($uid, $date);
      $planned = $workload['planned'] + $minutes;
      if ($planned > $workload['available']) {
        $overfull[$date] = ['planned' => $planned, 'available' => $workload['available']];
      }
    }
    return $overfull;
  }

  /**
   * Applies the plan the user accepted.
   *
   * @param int $uid
   *   The user ID.
   * @param array<int, array{action: \Drupal\avichal\Enum\RecoveryAction, date: string, minutes: int}> $choices
   *   Keyed by task ID. The date and minutes matter only for the action Plan.
   *
   * @return int
   *   How many tasks changed. Tasks that are no longer missed are left alone.
   */
  public function apply(int $uid, array $choices): int {
    $changed = 0;
    $transaction = $this->database->startTransaction();
    try {
      foreach ($choices as $task_id => $choice) {
        $changed += (int) match ($choice['action']) {
          RecoveryAction::Plan => $this->taskService->replanMissed($task_id, $uid, $choice['date'], $choice['minutes']),
          RecoveryAction::Later => $this->taskService->replanMissed($task_id, $uid),
          RecoveryAction::Drop => $this->taskService->skipMissed($task_id, $uid),
        };
      }
      $transaction->commitOrRelease();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    return $changed;
  }

  /**
   * Halves long tasks, rounded up to five minutes.
   */
  private function getSmallerMinutes(int $minutes): int {
    return $minutes > self::SMALL_TASK_MINUTES ? (int) ceil($minutes / 10) * 5 : $minutes;
  }

}
