<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\PlanningService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the workload check and the week and month plans.
 */
#[CoversClass(PlanningService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class PlanningServiceTest extends PlanTestBase {

  /**
   * Tests the three levels and the suggestion to move a task.
   */
  public function testWorkload(): void {
    $uid = $this->createMember('UTC', ['weekday_minutes' => 100, 'weekend_minutes' => 0]);
    $goal = $this->createGoal($uid);
    $planning = $this->container->get(PlanningService::class);

    $this->tasks->createTask($uid, $this->taskValues($goal, ['estimated_minutes' => 80, 'priority' => 1]));
    $workload = $planning->getWorkload($uid, '2026-03-04');
    $this->assertSame([80, 100, 'ok'], [$workload['planned'], $workload['available'], $workload['level']]);

    $this->tasks->createTask($uid, $this->taskValues($goal, ['estimated_minutes' => 10]));
    $this->assertSame('full', $planning->getWorkload($uid, '2026-03-04')['level']);

    $low = $this->tasks->createTask($uid, $this->taskValues($goal, ['estimated_minutes' => 40, 'priority' => 3]));
    // Thursday and Friday are busy and the weekend has no time, so the first
    // day with room is Monday.
    foreach (['2026-03-05', '2026-03-06'] as $date) {
      $this->tasks->createTask($uid, $this->taskValues($goal, ['scheduled_date' => $date, 'estimated_minutes' => 60]));
    }
    $workload = $planning->getWorkload($uid, '2026-03-04');
    $this->assertEquals('over', $workload['level']);
    $this->assertSame($low, (int) $workload['suggestion']['task']->id);
    $this->assertSame('2026-03-09', $workload['suggestion']['date']);

    // Skipped work takes no time.
    $this->tasks->skipTask($low, $uid);
    $this->assertSame(90, $planning->getWorkload($uid, '2026-03-04')['planned']);
  }

  /**
   * Tests that the limit is lower after a difficult period.
   */
  public function testLighterPlan(): void {
    $uid = $this->createMember('UTC', ['weekday_minutes' => 100]);
    $goal = $this->createGoal($uid);
    $this->tasks->createTask($uid, $this->taskValues($goal, ['estimated_minutes' => 70]));
    $this->assertSame('ok', $this->container->get(PlanningService::class)->getWorkload($uid, '2026-03-04')['level']);

    for ($i = 0; $i < 5; $i++) {
      $id = $this->tasks->createTask($uid, $this->taskValues($goal, ['scheduled_date' => '2026-03-02']));
      if ($i < 2) {
        $this->tasks->completeTask($id, $uid);
      }
    }
    // Rebuild the service, because it remembers the result for one request.
    $this->container->set(PlanningService::class, NULL);
    $workload = $this->container->get(PlanningService::class)->getWorkload($uid, '2026-03-04');
    $this->assertTrue($workload['is_light']);
    $this->assertSame('full', $workload['level']);
  }

  /**
   * Tests the days of a week and the totals of a month.
   */
  public function testWeekAndMonth(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $this->container->get(GoalService::class)->createMilestone($goal, $uid, [
      'title' => 'Basics',
      'target_date' => '2026-03-31',
    ]);
    $this->tasks->completeTask($this->tasks->createTask($uid, $this->taskValues($goal)), $uid);
    $this->tasks->createTask($uid, $this->taskValues($goal, ['estimated_minutes' => 20]));
    $planning = $this->container->get(PlanningService::class);

    $this->config('system.date')->set('first_day', 1)->save();
    $week = $planning->getWeek($uid, '2026-03-04');
    $this->assertSame(['2026-03-02', '2026-03-08'], [array_key_first($week), array_key_last($week)]);
    $this->assertCount(2, $week['2026-03-04']['tasks']);

    $month = $planning->getMonth($uid, '2026-03');
    $this->assertCount(31, $month);
    $day = $month['2026-03-04'];
    $this->assertSame([2, 1, 50], [$day['count'], $day['done'], $day['minutes']]);
    $this->assertSame('Basics', $month['2026-03-31']['milestones'][0]->title);
  }

}
