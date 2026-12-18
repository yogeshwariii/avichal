<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\Difficulty;
use Drupal\avichal\Enum\TaskStatus;
use Drupal\avichal\Form\TaskActionForm;
use Drupal\avichal\Service\AccountabilityService;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\LearningService;
use Drupal\avichal\Service\NotificationService;
use Drupal\avichal\Service\PlanningService;
use Drupal\avichal\Service\RecoveryService;
use Drupal\avichal\Service\TaskService;
use Drupal\avichal\Service\UserPreferencesService;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Datetime\DrupalDateTime;
use Drupal\Core\DependencyInjection\ClassResolverInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows the Today, week, month and task pages.
 */
class PlanController extends ControllerBase {

  use ResourcePresenterTrait;
  use TaskPresenterTrait;

  public function __construct(
    private readonly TaskService $taskService,
    private readonly AccountabilityService $accountabilityService,
    private readonly PlanningService $planningService,
    private readonly GoalService $goalService,
    private readonly LearningService $learningService,
    private readonly NotificationService $notificationService,
    private readonly UserPreferencesService $preferences,
    private readonly ClassResolverInterface $classResolver,
    private readonly TimeInterface $time,
    private readonly DateFormatterInterface $dateFormatter,
  ) {}

  /**
   * What to do today.
   */
  public function today(): array {
    $uid = (int) $this->currentUser()->id();
    $today = $this->preferences->getToday($uid);
    $open = [];
    $closed = [];
    foreach ($this->taskService->getTodayTasks($uid) as $task) {
      $is_closed = in_array($task->status, [TaskStatus::Completed->value, TaskStatus::Skipped->value], TRUE);
      if ($is_closed) {
        $closed[] = $this->prepareTask($task);
      }
      else {
        $open[] = $this->withActions($task);
      }
    }
    $workload = $this->planningService->getWorkload($uid, $today);
    $missed = $this->taskService->getRecentlyMissed($uid);
    return $this->page('avichal_today', [
      '#date' => $this->formatDay($today),
      '#today' => $today,
      '#open' => $open,
      '#closed' => $closed,
      '#missed' => array_map($this->withActions(...), $missed),
      '#offer_recovery' => count($missed) >= RecoveryService::MIN_MISSED,
      '#running' => $this->taskService->getRunningSession($uid),
      '#workload' => $this->prepareWorkload($workload),
      '#has_goals' => (bool) $this->goalService->getGoals($uid),
      '#offer_reminders' => $this->notificationService->getPublicKey() && !$this->notificationService->hasSubscription($uid),
    ]);
  }

  /**
   * The plan for one week.
   */
  public function week(?string $date = NULL): array {
    $uid = (int) $this->currentUser()->id();
    $today = $this->preferences->getToday($uid);
    $date ??= $today;
    if (!CalendarDate::isValid($date)) {
      throw new NotFoundHttpException();
    }
    $days = [];
    foreach ($this->planningService->getWeek($uid, $date) as $day => $plan) {
      $days[] = [
        'date' => $day,
        'label' => $this->formatDay($day),
        'is_today' => $day === $today,
        'is_past' => $day < $today,
        'tasks' => array_map($this->prepareTask(...), $plan['tasks']),
        'workload' => $this->prepareWorkload($plan['workload']),
      ];
    }
    $start = new \DateTimeImmutable($days[0]['date']);
    return $this->page('avichal_week', [
      '#days' => $days,
      '#unscheduled' => array_map($this->prepareTask(...), $this->taskService->getUnscheduled($uid)),
      '#previous' => $start->modify('-7 days')->format('Y-m-d'),
      '#next' => $start->modify('+7 days')->format('Y-m-d'),
      '#month' => substr($date, 0, 7),
    ]);
  }

  /**
   * The plan for one month.
   */
  public function month(?string $month = NULL): array {
    $uid = (int) $this->currentUser()->id();
    $today = $this->preferences->getToday($uid);
    $month ??= substr($today, 0, 7);
    if (!CalendarDate::isValid("$month-01")) {
      throw new NotFoundHttpException();
    }
    $days = [];
    foreach ($this->planningService->getMonth($uid, $month) as $date => $totals) {
      $days[] = $totals + [
        'date' => $date,
        'label' => $this->formatDay($date),
        'is_today' => $date === $today,
      ];
    }
    $first = new \DateTimeImmutable("$month-01");
    return $this->page('avichal_month', [
      '#label' => (new DrupalDateTime("$month-01", 'UTC'))->format('F Y'),
      '#days' => $days,
      '#previous' => $first->modify('-1 month')->format('Y-m'),
      '#next' => $first->modify('+1 month')->format('Y-m'),
      '#week' => str_starts_with($today, $month) ? $today : "$month-01",
    ]);
  }

  /**
   * One task with its check-in buttons and focus timer.
   */
  public function task(int $task): array {
    $uid = (int) $this->currentUser()->id();
    $row = $this->taskService->getTask($task, $uid) ?? throw new NotFoundHttpException();
    $running = $this->taskService->getRunningSession($uid);
    $timer = NULL;
    if ($running && (int) $running->task_id === $task) {
      $timer = [
        // The server measures the time. The browser only counts on from here.
        'elapsed' => max(0, $this->time->getCurrentTime() - $running->started),
        'planned' => $running->planned_minutes,
      ];
    }
    $resources = $row->milestone_id
      ? $this->learningService->getResources($uid, (int) $row->goal_id, (int) $row->milestone_id)
      : [];
    $build = $this->page('avichal_task', [
      '#task' => $this->withActions($row, TRUE),
      '#timer' => $timer,
      '#recorded_minutes' => intdiv($this->taskService->getRecordedSeconds($task, $uid), 60),
      '#reports' => array_map($this->prepareReport(...), $this->accountabilityService->getReports($task, $uid)),
      '#resources' => array_map($this->prepareResource(...), $resources),
    ]);
    if ($timer) {
      $build['#attached']['library'][] = 'avichal/timer';
    }
    return $build;
  }

  /**
   * Title callback for a task page.
   */
  public function taskTitle(int $task): string {
    return $this->taskService->getTask($task, (int) $this->currentUser()->id())->title ?? '';
  }

  /**
   * Prepares a task together with its buttons.
   */
  private function withActions(object $task, bool $choose_minutes = FALSE): array {
    // Each task needs its own form object, because its ID is in the form ID.
    $form = $this->classResolver->getInstanceFromDefinition(TaskActionForm::class);
    $form->setTask($task, $choose_minutes);
    return ['actions' => $this->formBuilder()->getForm($form)] + $this->prepareTask($task);
  }

  /**
   * Prepares one report. Twig escapes the text.
   */
  private function prepareReport(object $report): array {
    return [
      'id' => $report->id,
      'task_id' => $report->task_id,
      // Drupal formats dates in the timezone of the current user.
      'date' => $this->dateFormatter->format((int) $report->created, 'custom', 'j M Y, H:i'),
      'summary' => $report->summary,
      'difficulty' => Difficulty::tryFrom((int) $report->difficulty)?->label(),
      'url' => $report->evidence_url,
      'file_name' => $report->file_name,
    ];
  }

  /**
   * Prepares the result of the workload check for the templates.
   */
  private function prepareWorkload(array $workload): array {
    if ($workload['suggestion']) {
      $workload['suggestion'] = [
        'task_id' => $workload['suggestion']['task']->id,
        'title' => $workload['suggestion']['task']->title,
        'day' => $this->formatDay($workload['suggestion']['date']),
      ];
    }
    return $workload;
  }

  /**
   * Formats a day with its weekday, such as "Wed, 16 Dec".
   */
  private function formatDay(string $date): string {
    return (new DrupalDateTime($date, 'UTC'))->format('D, j M');
  }

  /**
   * Builds a page. Plans depend on the time of day, so they are not cached.
   */
  private function page(string $theme, array $variables): array {
    return $variables + [
      '#theme' => $theme,
      '#attached' => ['library' => ['avichal/base']],
      '#cache' => ['max-age' => 0],
    ];
  }

}
