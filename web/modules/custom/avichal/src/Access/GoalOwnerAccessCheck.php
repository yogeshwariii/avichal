<?php

declare(strict_types=1);

namespace Drupal\avichal\Access;

use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\LearningService;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Allows a route only for the owner of the goal in the URL.
 *
 * If the URL also has a milestone or resource, it must belong to that goal.
 * Missing and foreign items give the same result, so nobody can find out which
 * IDs exist.
 */
class GoalOwnerAccessCheck implements AccessInterface {

  public function __construct(
    private readonly GoalService $goalService,
    private readonly LearningService $learningService,
  ) {}

  /**
   * Checks ownership.
   */
  public function access(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $goal_id = (int) $route_match->getRawParameter('goal');
    $milestone_id = $route_match->getRawParameter('milestone');
    $resource_id = $route_match->getRawParameter('resource');
    $uid = (int) $account->id();

    $is_owner = $this->goalService->getGoal($goal_id, $uid) !== NULL
      && ($milestone_id === NULL || $this->goalService->getMilestone((int) $milestone_id, $goal_id, $uid) !== NULL)
      && ($resource_id === NULL || $this->learningService->getResource((int) $resource_id, $goal_id, $uid) !== NULL);

    return ($is_owner ? AccessResult::allowed() : AccessResult::forbidden())
      ->cachePerUser()
      ->addCacheTags(["avichal_goal:$goal_id"]);
  }

}
