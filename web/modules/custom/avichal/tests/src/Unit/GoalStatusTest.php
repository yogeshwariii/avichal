<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Unit;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the allowed goal status changes.
 */
#[CoversClass(GoalStatus::class)]
#[Group('avichal')]
class GoalStatusTest extends UnitTestCase {

  /**
   * Tests important allowed and blocked changes.
   */
  public function testNextStatuses(): void {
    $this->assertContains(GoalStatus::Active, GoalStatus::Draft->nextStatuses());
    $this->assertContains(GoalStatus::Completed, GoalStatus::Active->nextStatuses());
    $this->assertNotContains(GoalStatus::Completed, GoalStatus::Draft->nextStatuses());
    $this->assertNotContains(GoalStatus::Completed, GoalStatus::Paused->nextStatuses());
  }

  /**
   * Tests that no status is a dead end or leads to itself.
   */
  public function testEveryStatusHasAnExit(): void {
    foreach (GoalStatus::cases() as $status) {
      $this->assertNotEmpty($status->nextStatuses());
      $this->assertNotContains($status, $status->nextStatuses());
    }
  }

}
