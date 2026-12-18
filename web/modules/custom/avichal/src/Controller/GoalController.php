<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Enum\SkillLevel;
use Drupal\avichal\Form\GoalStatusForm;
use Drupal\avichal\Form\MilestoneOrderForm;
use Drupal\avichal\Service\AIService;
use Drupal\avichal\Service\GoalPlanService;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\LearningService;
use Drupal\avichal\Service\TaskService;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows the home page, the goal list and single goals.
 */
class GoalController extends ControllerBase {

  use ResourcePresenterTrait;
  use TaskPresenterTrait;

  public function __construct(
    private readonly GoalService $goalService,
    private readonly TaskService $taskService,
    private readonly LearningService $learningService,
    private readonly AIService $aiService,
  ) {}

  /**
   * The home page: an introduction for visitors. Members go to Today.
   */
  public function home(): array|RedirectResponse {
    $is_anonymous = $this->currentUser()->isAnonymous();
    if (!$is_anonymous && $this->currentUser()->hasPermission('use avichal')) {
      return $this->redirect('avichal.today');
    }
    return [
      '#theme' => 'avichal_home',
      '#is_anonymous' => $is_anonymous,
    ] + $this->pageDefaults([]);
  }

  /**
   * The list of the user's goals, grouped by status.
   */
  public function list(): array {
    $uid = (int) $this->currentUser()->id();
    $goals = $this->goalService->getGoals($uid);
    $order = [
      GoalStatus::Active,
      GoalStatus::Draft,
      GoalStatus::Paused,
      GoalStatus::Completed,
      GoalStatus::Archived,
    ];
    $groups = [];
    foreach ($order as $status) {
      $matching = array_filter($goals, fn (object $goal): bool => $goal->status === $status->value);
      if ($matching) {
        $groups[] = [
          'label' => $status->label(),
          'goals' => array_map($this->prepareGoal(...), $matching),
        ];
      }
    }
    return [
      '#theme' => 'avichal_goal_list',
      '#groups' => $groups,
    ] + $this->pageDefaults(["avichal_goal_list:$uid"]);
  }

  /**
   * One goal with its milestones.
   */
  public function view(int $goal): array {
    $uid = (int) $this->currentUser()->id();
    $row = $this->goalService->getGoal($goal, $uid) ?? throw new NotFoundHttpException();
    $milestones = $this->goalService->getMilestones($goal, $uid);

    $counted = array_filter($milestones, fn (object $m): bool => $m->status !== 'skipped');
    $row->milestones_total = count($counted);
    $row->milestones_done = count(array_filter($counted, fn (object $m): bool => $m->status === 'completed'));

    return [
      '#theme' => 'avichal_goal',
      '#goal' => $this->prepareGoal($row),
      '#tasks' => array_map($this->prepareTask(...), $this->taskService->getGoalTasks($goal, $uid)),
      '#resources' => array_map($this->prepareResource(...), $this->learningService->getResources($uid, $goal)),
      '#can_plan' => $this->aiService->isEnabled() && GoalPlanService::canPlan($row),
      '#status_form' => $this->formBuilder()->getForm(GoalStatusForm::class, $goal),
      '#milestones_form' => $milestones ? $this->formBuilder()->getForm(MilestoneOrderForm::class, $goal) : NULL,
    ] + $this->pageDefaults(["avichal_goal:$goal", 'config:avichal.settings']);
  }

  /**
   * Title callback for a goal page.
   */
  public function title(int $goal): string {
    return $this->goalService->getGoal($goal, (int) $this->currentUser()->id())->title ?? '';
  }

  /**
   * Turns a goal row into values for the templates. Twig escapes the text.
   */
  private function prepareGoal(object $goal): array {
    return [
      'id' => $goal->id,
      'title' => $goal->title,
      'description' => $goal->description,
      'motivation' => $goal->motivation,
      'level' => SkillLevel::from($goal->current_level)->label(),
      'weekly_minutes' => $goal->weekly_minutes,
      'start_date' => CalendarDate::display($goal->start_date),
      'target_date' => CalendarDate::display($goal->target_date),
      'status' => $goal->status,
      'status_label' => GoalStatus::from($goal->status)->label(),
      'milestones_done' => $goal->milestones_done,
      'milestones_total' => $goal->milestones_total,
    ];
  }

  /**
   * Returns styling and caching shared by all pages.
   */
  private function pageDefaults(array $cache_tags): array {
    return [
      '#attached' => ['library' => ['avichal/base']],
      '#cache' => [
        'contexts' => ['user', 'user.permissions'],
        'tags' => $cache_tags,
      ],
    ];
  }

}
