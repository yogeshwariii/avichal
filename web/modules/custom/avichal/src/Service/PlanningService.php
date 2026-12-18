<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Enum\TaskStatus;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Database\Connection;

/**
 * Builds day, week and month plans and checks whether they are realistic.
 *
 * All rules are plain arithmetic. No AI is involved.
 */
class PlanningService {

  /**
   * Below this completion rate, the plan should get lighter.
   */
  private const float LOW_COMPLETION_RATE = 0.6;

  /**
   * Fewer recent tasks than this say nothing about the user's habits.
   */
  private const int MIN_TASKS_FOR_RATE = 5;

  /**
   * Results of needsLighterPlan() for this request, keyed by user ID.
   */
  private array $lighterPlan = [];

  public function __construct(
    private readonly TaskService $taskService,
    private readonly UserPreferencesService $preferences,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly Connection $database,
  ) {}

  /**
   * Checks the workload of one day.
   *
   * @return array
   *   See assess().
   */
  public function getWorkload(int $uid, string $date): array {
    // The following week is loaded too, to find a day with free time.
    $tasks = $this->groupByDay($this->taskService->getTasksBetween($uid, $date, $this->addDays($date, 7)));
    return $this->assess($uid, $date, $tasks);
  }

  /**
   * Returns seven days, starting with the week's first day.
   *
   * @return array
   *   Days keyed by date, each with tasks and workload.
   */
  public function getWeek(int $uid, string $date): array {
    $first_day = (int) $this->configFactory->get('system.date')->get('first_day');
    $offset = ((int) (new \DateTimeImmutable($date))->format('w') - $first_day + 7) % 7;
    $start = $this->addDays($date, -$offset);

    $tasks = $this->groupByDay($this->taskService->getTasksBetween($uid, $start, $this->addDays($start, 13)));
    $days = [];
    for ($i = 0; $i < 7; $i++) {
      $day = $this->addDays($start, $i);
      $days[$day] = [
        'tasks' => $tasks[$day] ?? [],
        'workload' => $this->assess($uid, $day, $tasks),
      ];
    }
    return $days;
  }

  /**
   * Returns totals for each day of a month and the milestones due in it.
   *
   * @param int $uid
   *   The user ID.
   * @param string $month
   *   The month as YYYY-MM.
   *
   * @return array
   *   Days keyed by date, each with count, done, minutes and milestones.
   */
  public function getMonth(int $uid, string $month): array {
    $first = "$month-01";
    $last = (new \DateTimeImmutable($first))->format('Y-m-t');
    $days = [];
    for ($day = $first; $day <= $last; $day = $this->addDays($day, 1)) {
      $days[$day] = ['count' => 0, 'done' => 0, 'minutes' => 0, 'milestones' => []];
    }
    foreach ($this->taskService->getTasksBetween($uid, $first, $last) as $task) {
      if ($task->status === TaskStatus::Skipped->value) {
        continue;
      }
      $days[$task->scheduled_date]['count']++;
      $days[$task->scheduled_date]['minutes'] += (int) $task->estimated_minutes;
      $days[$task->scheduled_date]['done'] += $task->status === TaskStatus::Completed->value ? 1 : 0;
    }

    $query = $this->database->select('avichal_milestones', 'm');
    $query->join('avichal_goals', 'g', '[g].[id] = [m].[goal_id]');
    $milestones = $query->fields('m', ['title', 'goal_id', 'target_date'])
      ->condition('g.uid', $uid)
      ->condition('g.status', GoalStatus::Active->value)
      ->condition('m.target_date', [$first, $last], 'BETWEEN')
      ->orderBy('m.weight')
      ->execute();
    foreach ($milestones as $milestone) {
      $days[$milestone->target_date]['milestones'][] = $milestone;
    }
    return $days;
  }

  /**
   * Returns how many more minutes fit comfortably on the coming days.
   *
   * @return int[]
   *   Minutes keyed by date. A full day has zero or less.
   */
  public function getRoom(int $uid, string $from, int $days): array {
    $tasks = $this->groupByDay($this->taskService->getTasksBetween($uid, $from, $this->addDays($from, $days - 1)));
    $room = [];
    for ($i = 0; $i < $days; $i++) {
      $day = $this->addDays($from, $i);
      $room[$day] = $this->getComfortableMinutes($uid, $day) - $this->sumMinutes($tasks[$day] ?? []);
    }
    return $room;
  }

  /**
   * Compares planned work with the time the user has.
   *
   * @param int $uid
   *   The user ID.
   * @param string $date
   *   The day to check.
   * @param array $tasks_by_day
   *   Tasks grouped by date, for this day and the following week.
   *
   * @return array
   *   - planned: Planned minutes.
   *   - available: Minutes the user has.
   *   - level: ok, full or over.
   *   - is_light: Whether the limit is lower because of recent results.
   *   - suggestion: A task and a better date for it, or NULL.
   */
  private function assess(int $uid, string $date, array $tasks_by_day): array {
    $planned = $this->sumMinutes($tasks_by_day[$date] ?? []);
    $available = $this->preferences->getAvailableMinutes($uid, $date);
    $limit = $this->getComfortableMinutes($uid, $date);
    $level = match (TRUE) {
      $planned > $available => 'over',
      $planned > $limit => 'full',
      default => 'ok',
    };
    return [
      'planned' => $planned,
      'available' => $available,
      'level' => $level,
      'is_light' => $this->needsLighterPlan($uid),
      'suggestion' => $level === 'over' && $date >= $this->preferences->getToday($uid)
        ? $this->suggestMove($uid, $date, $tasks_by_day)
        : NULL,
    ];
  }

  /**
   * Finds a task to move and a day in the next week where it fits.
   */
  private function suggestMove(int $uid, string $date, array $tasks_by_day): ?array {
    $movable = array_filter(
      $tasks_by_day[$date] ?? [],
      fn (object $task): bool => $task->status === TaskStatus::Planned->value,
    );
    // The least important task first, and the longest of those.
    usort($movable, fn (object $a, object $b): int =>
      [$b->priority, $b->estimated_minutes] <=> [$a->priority, $a->estimated_minutes]
    );
    foreach ($movable as $task) {
      for ($i = 1; $i <= 7; $i++) {
        $day = $this->addDays($date, $i);
        $total = $this->sumMinutes($tasks_by_day[$day] ?? []) + $task->estimated_minutes;
        if ($total <= $this->getComfortableMinutes($uid, $day)) {
          return ['task' => $task, 'date' => $day];
        }
      }
    }
    return NULL;
  }

  /**
   * Returns how many minutes the user can plan and still have some room.
   */
  private function getComfortableMinutes(int $uid, string $date): int {
    $percent = (int) $this->configFactory->get('avichal.settings')->get('workload_percent');
    $minutes = $this->preferences->getAvailableMinutes($uid, $date) * $percent / 100;
    // After a difficult period, suggest a quarter less.
    return (int) floor($this->needsLighterPlan($uid) ? $minutes * 0.75 : $minutes);
  }

  /**
   * Whether the user finished few of their tasks in the last 14 days.
   */
  private function needsLighterPlan(int $uid): bool {
    return $this->lighterPlan[$uid] ??= $this->calculateNeedsLighterPlan($uid, $this->preferences->getToday($uid));
  }

  /**
   * Calculates the result of needsLighterPlan().
   */
  private function calculateNeedsLighterPlan(int $uid, string $today): bool {
    $recent = array_filter(
      $this->taskService->getTasksBetween($uid, $this->addDays($today, -14), $this->addDays($today, -1)),
      fn (object $task): bool => $task->status !== TaskStatus::Skipped->value,
    );
    $done = array_filter($recent, fn (object $task): bool => $task->status === TaskStatus::Completed->value);
    return count($recent) >= self::MIN_TASKS_FOR_RATE
      && count($done) / count($recent) < self::LOW_COMPLETION_RATE;
  }

  /**
   * Adds up the estimates of tasks that take time on their day.
   */
  private function sumMinutes(array $tasks): int {
    $counted = array_filter($tasks, fn (object $task): bool =>
      !in_array($task->status, [TaskStatus::Skipped->value, TaskStatus::Missed->value], TRUE)
    );
    return (int) array_sum(array_column($counted, 'estimated_minutes'));
  }

  /**
   * Groups tasks by their date.
   */
  private function groupByDay(array $tasks): array {
    $days = [];
    foreach ($tasks as $task) {
      $days[$task->scheduled_date][] = $task;
    }
    return $days;
  }

  /**
   * Moves a calendar day forwards or backwards.
   */
  private function addDays(string $date, int $days): string {
    return (new \DateTimeImmutable($date))->modify(sprintf('%+d days', $days))->format('Y-m-d');
  }

}
