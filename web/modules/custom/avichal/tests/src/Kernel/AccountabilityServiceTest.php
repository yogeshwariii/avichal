<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Service\AccountabilityService;
use Drupal\avichal\Service\GoalService;
use Drupal\file\Entity\File;
use Drupal\file\FileInterface;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests task reports, required evidence and file clean-up.
 */
#[CoversClass(AccountabilityService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class AccountabilityServiceTest extends PlanTestBase {

  /**
   * The service under test.
   */
  protected AccountabilityService $accountability;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->accountability = $this->container->get(AccountabilityService::class);
  }

  /**
   * Creates a file as an upload would: temporary until it is used.
   */
  protected function createUpload(int $uid, string $name): FileInterface {
    file_put_contents("public://$name", 'data');
    $file = File::create(['uri' => "public://$name", 'uid' => $uid]);
    $file->setTemporary();
    $file->save();
    return $file;
  }

  /**
   * Tests that a task which needs evidence stays open without it.
   */
  public function testEvidenceIsRequired(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $strict = $this->tasks->createTask($uid, $this->taskValues($goal, ['evidence_required' => 1]));
    $free = $this->tasks->createTask($uid, $this->taskValues($goal));

    $this->assertTrue($this->tasks->completeTask($free, $uid));
    $this->assertFalse($this->tasks->completeTask($strict, $uid));
    $this->assertSame('planned', $this->tasks->getTask($strict, $uid)->status);
    $this->accountability->createReport($strict, $uid, ['summary' => 'I read it']);
    $this->assertTrue($this->tasks->completeTask($strict, $uid));

    // Skipping is always possible.
    $other = $this->tasks->createTask($uid, $this->taskValues($goal, ['evidence_required' => 1]));
    $this->assertTrue($this->tasks->skipTask($other, $uid));
  }

  /**
   * Tests that reports and files stay with their owner.
   */
  public function testOwnership(): void {
    $uid = $this->createMember();
    $other = $this->createMember();
    $goal = $this->createGoal($uid);
    $task = $this->tasks->createTask($uid, $this->taskValues($goal));
    $second = $this->tasks->createTask($uid, $this->taskValues($goal));

    $this->assertNull($this->accountability->createReport($task, $other, ['summary' => 'A']));
    $foreign = $this->createUpload($other, 'foreign.txt');
    $this->assertNull($this->accountability->createReport($task, $uid, ['summary' => 'A'], $foreign));

    $file = $this->createUpload($uid, 'mine.txt');
    $report = $this->accountability->createReport($task, $uid, ['summary' => 'A', 'difficulty' => 3], $file);
    $this->assertTrue(File::load($file->id())->isPermanent());
    // The same file cannot be used twice.
    $this->assertNull($this->accountability->createReport($task, $uid, ['summary' => 'B'], File::load($file->id())));

    $this->assertSame('mine.txt', $this->accountability->getReport($report, $task, $uid)->file_name);
    $this->assertNull($this->accountability->getReport($report, $task, $other));
    $this->assertNull($this->accountability->getReport($report, $second, $uid));
    $this->assertNull($this->accountability->getEvidenceFile($report, $task, $other));
    $this->assertFalse($this->accountability->deleteReport($report, $task, $other));
    $this->assertCount(1, $this->accountability->getReports($task, $uid));
  }

  /**
   * Tests that files are deleted with the report, task, goal and account.
   */
  public function testFilesAreDeleted(): void {
    $uid = $this->createMember();
    $goals = $this->container->get(GoalService::class);
    $goal = $this->createGoal($uid);
    $second_goal = $this->createGoal($uid);
    $tasks = [];
    foreach ([$goal, $goal, $second_goal, $this->createGoal($uid)] as $key => $goal_id) {
      $tasks[$key] = $this->tasks->createTask($uid, $this->taskValues($goal_id));
      $report = $this->accountability->createReport($tasks[$key], $uid, ['summary' => 'A'], $this->createUpload($uid, "$key.txt"));
      $this->assertSame($key + 1, $report);
    }

    $this->accountability->deleteReport(1, $tasks[0], $uid);
    $this->assertFilesLeft([1, 2, 3]);
    $this->tasks->deleteTask($tasks[1], $uid);
    $this->assertFilesLeft([2, 3]);
    $goals->deleteGoal($second_goal, $uid);
    $this->assertFilesLeft([3]);
    $goals->deleteAllForUser($uid);
    $this->assertFilesLeft([]);
    $count = $this->container->get('database')->select('avichal_task_reports')->countQuery()->execute()->fetchField();
    $this->assertSame(0, (int) $count);
  }

  /**
   * Checks which of the numbered files still exist, on disk and in Drupal.
   */
  private function assertFilesLeft(array $keys): void {
    $names = array_map(fn (int $key): string => "$key.txt", $keys);
    $this->assertSame($names, array_values(array_filter(
      ['0.txt', '1.txt', '2.txt', '3.txt'],
      fn (string $name): bool => file_exists("public://$name"),
    )));
    $this->assertCount(count($keys), File::loadMultiple());
  }

}
