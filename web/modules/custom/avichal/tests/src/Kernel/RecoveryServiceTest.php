<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Enum\RecoveryAction;
use Drupal\avichal\Service\RecoveryService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the smaller plan after missed tasks.
 */
#[CoversClass(RecoveryService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class RecoveryServiceTest extends PlanTestBase {

  /**
   * Tests every rule, and that the suggestions fit the available time.
   */
  public function testSuggestions(): void {
    $uid = $this->createMember('UTC', ['weekday_minutes' => 100, 'weekend_minutes' => 0]);
    $goal = $this->createGoal($uid);
    $create = fn (int $minutes, int $priority): int => $this->tasks->createTask($uid, $this->taskValues($goal, [
      'scheduled_date' => '2026-03-02',
      'estimated_minutes' => $minutes,
      'priority' => $priority,
    ]));
    $fits = $create(20, 2);
    $unimportant = $create(20, 3);
    $postponed = $create(20, 2);
    $huge = $create(480, 2);
    $important = $create(55, 1);
    $this->container->get('database')->update('avichal_tasks')
      ->fields(['postponed_count' => 3])
      ->condition('id', [$postponed, $important], 'IN')
      ->execute();
    $this->tasks->markMissed();
    // After five missed tasks, 60 of the 100 minutes are comfortable. On
    // Thursday, 40 of them are taken.
    $this->tasks->createTask($uid, $this->taskValues($goal, [
      'scheduled_date' => '2026-03-05',
      'estimated_minutes' => 40,
    ]));

    $recovery = $this->container->get(RecoveryService::class);
    $suggestions = $recovery->suggest($uid);
    $this->assertSame($important, array_key_first($suggestions));
    $summary = array_map(
      fn (array $item): array => [$item['action'], $item['date'], $item['minutes'], $item['reason']],
      $suggestions,
    );
    ksort($summary);
    $this->assertSame([
      $fits => [RecoveryAction::Plan, '2026-03-05', 20, 'fits'],
      $unimportant => [RecoveryAction::Drop, '2026-03-05', 20, 'unimportant'],
      $postponed => [RecoveryAction::Drop, '2026-03-05', 20, 'postponed'],
      $huge => [RecoveryAction::Later, '2026-03-05', 240, 'no_room'],
      $important => [RecoveryAction::Plan, '2026-03-06', 30, 'smaller'],
    ], $summary);
    $this->assertSame([], $recovery->getOverfullDays($uid, $suggestions));

    // Asking for a plan changes nothing.
    $this->assertCount(5, $this->tasks->getRecentlyMissed($uid));
    $this->assertSame([], $recovery->suggest($this->createMember()));
  }

  /**
   * Tests applying a plan, only for the user's own missed tasks.
   */
  public function testApply(): void {
    $uid = $this->createMember('UTC', ['weekday_minutes' => 100]);
    $goal = $this->createGoal($uid);
    $ids = [];
    for ($i = 0; $i < 4; $i++) {
      $ids[] = $this->tasks->createTask($uid, $this->taskValues($goal, [
        'scheduled_date' => '2026-03-03',
        'scheduled_time' => '18:00',
        'reminder_lead' => 10,
        'estimated_minutes' => 60,
      ]));
    }
    $this->tasks->markMissed();
    $this->tasks->completeTask($ids[3], $uid);
    $choices = [
      $ids[0] => ['action' => RecoveryAction::Plan, 'date' => '2026-03-06', 'minutes' => 30],
      $ids[1] => ['action' => RecoveryAction::Later, 'date' => '', 'minutes' => 30],
      $ids[2] => ['action' => RecoveryAction::Drop, 'date' => '', 'minutes' => 30],
      // Finished in another tab while the plan was open.
      $ids[3] => ['action' => RecoveryAction::Drop, 'date' => '', 'minutes' => 30],
    ];
    $recovery = $this->container->get(RecoveryService::class);
    $this->assertSame(0, $recovery->apply($this->createMember(), $choices));
    $this->assertSame(3, $recovery->apply($uid, $choices));
    $this->assertSame(0, $recovery->apply($uid, $choices));

    $tasks = array_map(fn (int $id): object => $this->tasks->getTask($id, $uid), $ids);
    $this->assertSame(['planned', 'planned', 'skipped', 'completed'], array_column($tasks, 'status'));
    $this->assertSame(['2026-03-06', NULL], [$tasks[0]->scheduled_date, $tasks[1]->scheduled_date]);
    $this->assertEquals([30, 60], [$tasks[0]->estimated_minutes, $tasks[1]->estimated_minutes]);
    $this->assertEquals(strtotime('2026-03-06 17:50 UTC'), $tasks[0]->reminder_at);
    $this->assertNull($tasks[1]->reminder_at);

    $this->assertSame(
      ['2026-03-06' => ['planned' => 110, 'available' => 100]],
      $recovery->getOverfullDays($uid, [['action' => RecoveryAction::Plan, 'date' => '2026-03-06', 'minutes' => 80]]),
    );
  }

}
