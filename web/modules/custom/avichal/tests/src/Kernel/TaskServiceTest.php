<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\TaskService;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests tasks, focus sessions and missed tasks.
 */
#[CoversClass(TaskService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class TaskServiceTest extends PlanTestBase {

  /**
   * Tests that a user cannot read or change another user's tasks.
   */
  public function testOwnership(): void {
    $owner = $this->createMember();
    $other = $this->createMember();
    $goal = $this->createGoal($owner);
    $other_goal = $this->createGoal($other);
    $task = $this->tasks->createTask($owner, $this->taskValues($goal));

    $this->assertNull($this->tasks->getTask($task, $other));
    $this->assertSame([], $this->tasks->getTodayTasks($other));
    $this->assertFalse($this->tasks->updateTask($task, $other, $this->taskValues($other_goal)));
    $this->assertFalse($this->tasks->startTask($task, $other));
    $this->assertFalse($this->tasks->completeTask($task, $other));
    $this->assertFalse($this->tasks->planForToday($task, $other));
    $this->assertFalse($this->tasks->deleteTask($task, $other));

    // A task cannot be placed in someone else's goal or milestone.
    $this->assertNull($this->tasks->createTask($other, $this->taskValues($goal)));
    $this->assertFalse($this->tasks->updateTask($task, $owner, $this->taskValues($other_goal)));
    $milestone = $this->container->get(GoalService::class)->createMilestone($other_goal, $other, ['title' => 'A']);
    $this->assertNull($this->tasks->createTask($owner, $this->taskValues($goal, ['milestone_id' => $milestone])));
  }

  /**
   * Tests that focus time is measured by the server and never counted twice.
   */
  public function testFocusSessions(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $first = $this->tasks->createTask($uid, $this->taskValues($goal));
    $second = $this->tasks->createTask($uid, $this->taskValues($goal));

    $this->assertTrue($this->tasks->startTask($first, $uid, 25));
    // A second click does not restart the session.
    $this->setTime('2026-03-04 10:05');
    $this->assertTrue($this->tasks->startTask($first, $uid, 25));
    $this->assertSame((int) strtotime('2026-03-04 10:00 UTC'), (int) $this->tasks->getRunningSession($uid)->started);

    // Starting another task pauses the first one.
    $this->setTime('2026-03-04 10:10');
    $this->tasks->startTask($second, $uid, 25);
    $this->assertSame($second, (int) $this->tasks->getRunningSession($uid)->task_id);
    $this->assertSame(600, $this->tasks->getRecordedSeconds($first, $uid));
    $this->assertFalse($this->tasks->pauseTask($first, $uid));

    $this->setTime('2026-03-04 10:30');
    $this->assertTrue($this->tasks->completeTask($second, $uid));
    $this->assertNull($this->tasks->getRunningSession($uid));
    $this->assertSame(1200, $this->tasks->getRecordedSeconds($second, $uid));
    $this->assertSame('completed', $this->tasks->getTask($second, $uid)->status);
    $this->assertFalse($this->tasks->startTask($second, $uid));
  }

  /**
   * Tests that a forgotten session counts only the planned minutes.
   */
  public function testAbandonedSession(): void {
    $uid = $this->createMember();
    $task = $this->tasks->createTask($uid, $this->taskValues($this->createGoal($uid)));
    $this->tasks->startTask($task, $uid, 25);
    $this->setTime('2026-03-04 13:00');
    $this->tasks->closeAbandonedSessions();
    $this->assertNotNull($this->tasks->getRunningSession($uid));
    $this->setTime('2026-03-04 15:00');
    $this->tasks->closeAbandonedSessions();
    $this->assertNull($this->tasks->getRunningSession($uid));
    $this->assertSame(1500, $this->tasks->getRecordedSeconds($task, $uid));
  }

  /**
   * Tests that the day changes at midnight of each user.
   */
  public function testTodayAndMissedInTwoTimezones(): void {
    $india = $this->createMember('Asia/Kolkata');
    $new_york = $this->createMember('America/New_York');
    $task_india = $this->tasks->createTask($india, $this->taskValues($this->createGoal($india)));
    $task_new_york = $this->tasks->createTask($new_york, $this->taskValues($this->createGoal($new_york)));

    // 01:00 on 5 March in India, 14:30 on 4 March in New York.
    $this->setTime('2026-03-04 19:30');
    $this->assertSame([], $this->tasks->getTodayTasks($india));
    $this->assertSame([$task_new_york], array_keys($this->tasks->getTodayTasks($new_york)));

    $this->tasks->markMissed();
    $this->assertSame('missed', $this->tasks->getTask($task_india, $india)->status);
    $this->assertSame('planned', $this->tasks->getTask($task_new_york, $new_york)->status);

    // Bringing it back plans it for the user's own new day.
    $this->assertTrue($this->tasks->planForToday($task_india, $india));
    $task = $this->tasks->getTask($task_india, $india);
    $this->assertSame(['2026-03-05', 'planned', 1], [$task->scheduled_date, $task->status, (int) $task->postponed_count]);
  }

  /**
   * Tests that a break does not end with a list of missed tasks.
   */
  public function testPausedGoal(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $task = $this->tasks->createTask($uid, $this->taskValues($goal));
    $this->container->get(GoalService::class)->changeGoalStatus($goal, $uid, GoalStatus::Paused);
    $this->assertSame([], $this->tasks->getTodayTasks($uid));

    $this->setTime('2026-03-20 10:00');
    $this->tasks->markMissed();
    $this->container->get(GoalService::class)->changeGoalStatus($goal, $uid, GoalStatus::Active);
    $this->tasks->markMissed();
    $this->assertSame('planned', $this->tasks->getTask($task, $uid)->status);
    $this->assertSame([$task], array_keys($this->tasks->getUnscheduled($uid)));
  }

  /**
   * Tests reminder times, also across a timezone change.
   */
  public function testReminderTimes(): void {
    $uid = $this->createMember('Asia/Kolkata');
    $values = $this->taskValues($this->createGoal($uid), [
      'scheduled_date' => '2026-03-05',
      'scheduled_time' => '18:00',
      'reminder_lead' => 30,
    ]);
    $id = $this->tasks->createTask($uid, $values);
    $task = $this->tasks->getTask($id, $uid);
    $this->assertSame('2026-03-05 12:00', gmdate('Y-m-d H:i', (int) $task->reminder_at));
    $this->assertSame(30, $this->tasks->getReminderLead($task, $uid));

    // Moving to London keeps the reminder at 17:30 local time.
    $this->tasks->shiftReminders($uid, new \DateTimeZone('Asia/Kolkata'), new \DateTimeZone('Europe/London'));
    User::load($uid)->set('timezone', 'Europe/London')->save();
    $task = $this->tasks->getTask($id, $uid);
    $this->assertSame('2026-03-05 17:30', gmdate('Y-m-d H:i', (int) $task->reminder_at));
    $this->assertSame(30, $this->tasks->getReminderLead($task, $uid));
  }

  /**
   * Tests that deleting parents leaves no orphan rows.
   */
  public function testDeletion(): void {
    $uid = $this->createMember();
    $goals = $this->container->get(GoalService::class);
    $goal = $this->createGoal($uid);
    $milestone = $goals->createMilestone($goal, $uid, ['title' => 'A']);
    $first = $this->tasks->createTask($uid, $this->taskValues($goal, ['milestone_id' => $milestone]));
    $second = $this->tasks->createTask($uid, $this->taskValues($goal));
    $this->tasks->startTask($first, $uid);
    $this->tasks->startTask($second, $uid);

    $goals->deleteMilestone($milestone, $goal, $uid);
    $this->assertNull($this->tasks->getTask($first, $uid)->milestone_id);
    $this->tasks->deleteTask($first, $uid);
    $this->assertSame([1, 1], $this->countTasksAndSessions());
    $goals->deleteGoal($goal, $uid);
    $this->assertSame([0, 0], $this->countTasksAndSessions());
  }

  /**
   * Counts the rows in both task tables.
   */
  private function countTasksAndSessions(): array {
    $database = $this->container->get('database');
    return array_map(
      fn (string $table): int => (int) $database->select($table)->countQuery()->execute()->fetchField(),
      ['avichal_tasks', 'avichal_task_sessions'],
    );
  }

}
