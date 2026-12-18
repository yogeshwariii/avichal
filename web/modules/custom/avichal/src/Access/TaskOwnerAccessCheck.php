<?php

declare(strict_types=1);

namespace Drupal\avichal\Access;

use Drupal\avichal\Service\AccountabilityService;
use Drupal\avichal\Service\TaskService;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * Allows a route only for the owner of the task in the URL.
 *
 * If the URL also has a report, it must belong to that task.
 */
class TaskOwnerAccessCheck implements AccessInterface {

  public function __construct(
    private readonly TaskService $taskService,
    private readonly AccountabilityService $accountabilityService,
  ) {}

  /**
   * Checks ownership.
   */
  public function access(RouteMatchInterface $route_match, AccountInterface $account): AccessResultInterface {
    $task_id = (int) $route_match->getRawParameter('task');
    $report_id = $route_match->getRawParameter('report');
    $uid = (int) $account->id();
    $is_owner = $this->taskService->getTask($task_id, $uid) !== NULL
      && ($report_id === NULL || $this->accountabilityService->getReport((int) $report_id, $task_id, $uid) !== NULL);
    // Tasks change often and the check is one fast query, so it is not cached.
    return ($is_owner ? AccessResult::allowed() : AccessResult::forbidden())->setCacheMaxAge(0);
  }

}
