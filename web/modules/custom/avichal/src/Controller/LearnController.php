<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\Enum\ResourceStatus;
use Drupal\avichal\Form\ResourceRetryForm;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\LearningService;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Shows learning resources.
 */
class LearnController extends ControllerBase {

  use ResourcePresenterTrait;

  public function __construct(
    private readonly GoalService $goalService,
    private readonly LearningService $learningService,
  ) {}

  /**
   * All resources of the user, grouped by goal.
   */
  public function list(): array {
    $uid = (int) $this->currentUser()->id();
    $goals = [];
    $tags = ["avichal_goal_list:$uid"];
    foreach ($this->goalService->getGoals($uid) as $id => $goal) {
      $goals[$id] = ['id' => $id, 'title' => $goal->title, 'resources' => []];
      $tags[] = "avichal_goal:$id";
    }
    foreach ($this->learningService->getResources($uid) as $resource) {
      $goals[$resource->goal_id]['resources'][] = $this->prepareResource($resource);
    }
    return $this->page('avichal_learn', ['#goals' => $goals], $tags);
  }

  /**
   * One resource with its text.
   */
  public function view(int $goal, int $resource): array {
    $uid = (int) $this->currentUser()->id();
    $row = $this->learningService->getResource($resource, $goal, $uid) ?? throw new NotFoundHttpException();
    $milestone = $row->milestone_id ? $this->goalService->getMilestone((int) $row->milestone_id, $goal, $uid) : NULL;
    return $this->page('avichal_resource', [
      '#resource' => $this->prepareResource($row),
      '#content' => $row->content,
      '#is_shortened' => mb_strlen((string) $row->content) >= LearningService::MAX_CHARACTERS,
      '#goal_title' => $this->goalService->getGoal($goal, $uid)?->title,
      '#milestone_title' => $milestone?->title,
      '#retry_form' => $row->status === ResourceStatus::Failed->value
        ? $this->formBuilder()->getForm(ResourceRetryForm::class, $goal, $resource)
        : NULL,
    ], ["avichal_goal:$goal"]);
  }

  /**
   * Title callback for a resource page.
   */
  public function title(int $goal, int $resource): string {
    return $this->learningService->getResource($resource, $goal, (int) $this->currentUser()->id())->title ?? '';
  }

  /**
   * Builds a page with styling and caching.
   */
  private function page(string $theme, array $variables, array $cache_tags): array {
    return $variables + [
      '#theme' => $theme,
      '#attached' => ['library' => ['avichal/base']],
      '#cache' => [
        'contexts' => ['user', 'user.permissions'],
        'tags' => $cache_tags,
      ],
    ];
  }

}
