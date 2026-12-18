<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Service\GoalService;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests goals and milestones against a real database.
 */
#[CoversClass(GoalService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class GoalServiceTest extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'avichal'];

  /**
   * The service under test.
   */
  protected GoalService $goals;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('file');
    $this->installSchema('file', ['file_usage']);
    $this->installSchema('user', ['users_data']);
    $this->installSchema('avichal', [
      'avichal_goals',
      'avichal_milestones',
      'avichal_tasks',
      'avichal_task_sessions',
      'avichal_task_reports',
      'avichal_push_subscriptions',
      'avichal_learning_resources',
      'avichal_assessments',
      'avichal_assessment_attempts',
      'avichal_ai_requests',
    ]);
    $this->goals = $this->container->get(GoalService::class);
  }

  /**
   * Creates a goal with sensible values.
   */
  protected function createGoal(int $uid, array $values = []): int {
    return $this->goals->createGoal($uid, $values + [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);
  }

  /**
   * Counts all rows in a table.
   */
  protected function countRows(string $table): int {
    return (int) $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
  }

  /**
   * Tests that values which are not form fields cannot be set.
   */
  public function testProtectedColumnsAreIgnored(): void {
    $id = $this->createGoal(1);
    $this->assertTrue($this->goals->updateGoal($id, 1, ['title' => 'New', 'uid' => 2, 'status' => 'completed']));
    $goal = $this->goals->getGoal($id, 1);
    $this->assertSame('New', $goal->title);
    $this->assertSame('active', $goal->status);
  }

  /**
   * Tests status changes and the completion time.
   */
  public function testStatusChanges(): void {
    $id = $this->createGoal(1);
    $this->assertFalse($this->goals->changeGoalStatus($id, 1, GoalStatus::Draft));
    $this->assertTrue($this->goals->changeGoalStatus($id, 1, GoalStatus::Completed));
    $this->assertNotNull($this->goals->getGoal($id, 1)->completed);
    $this->assertTrue($this->goals->changeGoalStatus($id, 1, GoalStatus::Active));
    $this->assertNull($this->goals->getGoal($id, 1)->completed);
  }

  /**
   * Tests that a user cannot read or change another user's data.
   */
  public function testOwnership(): void {
    $goal = $this->createGoal(1);
    $milestone = $this->goals->createMilestone($goal, 1, ['title' => 'Basics']);

    $this->assertNull($this->goals->getGoal($goal, 2));
    $this->assertSame([], $this->goals->getGoals(2));
    $this->assertFalse($this->goals->updateGoal($goal, 2, ['title' => 'Stolen']));
    $this->assertFalse($this->goals->changeGoalStatus($goal, 2, GoalStatus::Paused));
    $this->assertFalse($this->goals->deleteGoal($goal, 2));
    $this->assertNull($this->goals->createMilestone($goal, 2, ['title' => 'Extra']));
    $this->assertSame([], $this->goals->getMilestones($goal, 2));
    $this->assertFalse($this->goals->updateMilestone($milestone, $goal, 2, ['title' => 'Stolen']));
    $this->assertFalse($this->goals->deleteMilestone($milestone, $goal, 2));

    // A milestone cannot be reached through a different goal either.
    $other_goal = $this->createGoal(1);
    $this->assertNull($this->goals->getMilestone($milestone, $other_goal, 1));

    $this->assertSame('Learn Python', $this->goals->getGoal($goal, 1)->title);
    $this->assertSame('Basics', $this->goals->getMilestone($milestone, $goal, 1)->title);
  }

  /**
   * Tests the order, counts and completion time of milestones.
   */
  public function testMilestones(): void {
    $goal = $this->createGoal(1);
    $a = $this->goals->createMilestone($goal, 1, ['title' => 'A']);
    $b = $this->goals->createMilestone($goal, 1, ['title' => 'B']);
    $c = $this->goals->createMilestone($goal, 1, ['title' => 'C', 'status' => 'skipped']);
    $this->assertSame([$a, $b, $c], array_keys($this->goals->getMilestones($goal, 1)));

    // Another user's order is ignored, and so are unknown IDs.
    $this->goals->reorderMilestones($goal, 2, [$a => 9, $b => 0, $c => 1]);
    $this->assertSame([$a, $b, $c], array_keys($this->goals->getMilestones($goal, 1)));
    $this->goals->reorderMilestones($goal, 1, [$a => 9, $b => 0, $c => 1, 999 => 2]);
    $this->assertSame([$b, $c, $a], array_keys($this->goals->getMilestones($goal, 1)));

    $this->goals->updateMilestone($a, $goal, 1, ['status' => 'completed']);
    $this->assertNotNull($this->goals->getMilestone($a, $goal, 1)->completed);

    // Skipped milestones do not count towards progress.
    $row = $this->goals->getGoals(1)[$goal];
    $this->assertSame([1, 2], [$row->milestones_done, $row->milestones_total]);
  }

  /**
   * Tests that editing a completed milestone keeps its completion time.
   */
  public function testCompletionTimeIsKept(): void {
    $goal = $this->createGoal(1);
    $id = $this->goals->createMilestone($goal, 1, ['title' => 'A', 'status' => 'completed']);
    $this->container->get('database')->update('avichal_milestones')->fields(['completed' => 1000])->execute();
    $this->goals->updateMilestone($id, $goal, 1, ['title' => 'A2', 'status' => 'completed']);
    $this->assertSame(1000, (int) $this->goals->getMilestone($id, $goal, 1)->completed);
    $this->goals->updateMilestone($id, $goal, 1, ['status' => 'active']);
    $this->assertNull($this->goals->getMilestone($id, $goal, 1)->completed);
  }

  /**
   * Tests that deleting goals and accounts leaves no orphan rows.
   */
  public function testDeletion(): void {
    $user = $this->createUser();
    $other = $this->createUser();
    $uid = (int) $user->id();
    $other_uid = (int) $other->id();

    $first = $this->createGoal($uid);
    $this->goals->createMilestone($first, $uid, ['title' => 'A']);
    $second = $this->createGoal($uid);
    $this->goals->createMilestone($second, $uid, ['title' => 'B']);
    $kept = $this->createGoal($other_uid);
    $this->goals->createMilestone($kept, $other_uid, ['title' => 'C']);

    $this->assertTrue($this->goals->deleteGoal($first, $uid));
    $this->assertSame(2, $this->countRows('avichal_goals'));
    $this->assertSame(2, $this->countRows('avichal_milestones'));

    $user->delete();
    $this->assertSame([$kept], array_keys($this->goals->getGoals($other_uid)));
    $this->assertSame(1, $this->countRows('avichal_goals'));
    $this->assertSame(1, $this->countRows('avichal_milestones'));
  }

}
