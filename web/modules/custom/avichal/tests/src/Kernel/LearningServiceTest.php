<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\LearningService;
use Drupal\avichal\Service\PageFetcher;
use Drupal\Core\Queue\QueueWorkerManagerInterface;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests learning resources with a fake downloader.
 */
#[CoversClass(LearningService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class LearningServiceTest extends PlanTestBase {

  /**
   * The service under test.
   */
  protected LearningService $learning;

  /**
   * The text the fake downloader returns, or NULL to fail.
   */
  protected ?string $page = 'Page text';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $fetcher = $this->createStub(PageFetcher::class);
    $fetcher->method('fetch')->willReturnCallback(fn (): string => $this->page ?? throw new \RuntimeException('No answer.'));
    $this->container->set(PageFetcher::class, $fetcher);
    $this->learning = $this->container->get(LearningService::class);
  }

  /**
   * Runs the download queue the way cron does, and returns the item count.
   */
  protected function runQueue(): int {
    $queue = $this->container->get('queue')->get(LearningService::QUEUE);
    $worker = $this->container->get(QueueWorkerManagerInterface::class)->createInstance(LearningService::QUEUE);
    $count = 0;
    while (is_object($item = $queue->claimItem())) {
      $worker->processItem($item->data);
      $queue->deleteItem($item);
      $count++;
    }
    return $count;
  }

  /**
   * Tests downloading, failing and trying again.
   */
  public function testUrl(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $this->assertNull($this->learning->addUrl($goal, $uid, 'Router', 'http://192.168.1.1/'));

    $this->page = NULL;
    $id = $this->learning->addUrl($goal, $uid, 'Loops', 'https://example.com/loops');
    $this->assertSame('pending', $this->learning->getResource($id, $goal, $uid)->status);
    $this->assertSame(1, $this->runQueue());
    $this->assertSame('failed', $this->learning->getResource($id, $goal, $uid)->status);

    $this->page = str_repeat('é', LearningService::MAX_CHARACTERS + 5);
    $this->assertTrue($this->learning->retry($id, $goal, $uid));
    $this->assertFalse($this->learning->retry($id, $goal, $uid));
    $this->assertSame(1, $this->runQueue());
    $resource = $this->learning->getResource($id, $goal, $uid);
    $this->assertSame('ready', $resource->status);
    $this->assertSame(LearningService::MAX_CHARACTERS, mb_strlen($resource->content));
    $this->assertNotNull($resource->retrieved);

    // A resource deleted while it waits is ignored.
    $id = $this->learning->addUrl($goal, $uid, 'Gone', 'https://example.com/gone');
    $this->assertTrue($this->learning->deleteResource($id, $goal, $uid));
    $this->assertSame(1, $this->runQueue());
    $this->assertCount(1, $this->learning->getResources($uid));
  }

  /**
   * Tests pasted text and its saved explanation.
   */
  public function testText(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $this->assertNull($this->learning->addText($goal, $uid, 'Empty', " \n "));
    $id = $this->learning->addText($goal, $uid, 'Notes', 'Lists keep order.');
    $this->assertSame(0, $this->runQueue());

    $this->container->get('database')->update('avichal_learning_resources')->fields(['explanation' => 'Saved'])->execute();
    $this->assertTrue($this->learning->updateResource($id, $goal, $uid, 'My notes', NULL, 'Lists keep order.'));
    $this->assertSame('Saved', $this->learning->getResource($id, $goal, $uid)->explanation);
    $this->assertTrue($this->learning->updateResource($id, $goal, $uid, 'My notes', NULL, 'Sets do not.'));
    $resource = $this->learning->getResource($id, $goal, $uid);
    $this->assertSame(['My notes', 'Sets do not.', NULL], [$resource->title, $resource->content, $resource->explanation]);
  }

  /**
   * Tests that a user cannot read or change another user's resources.
   */
  public function testOwnership(): void {
    $uid = $this->createMember();
    $other = $this->createMember();
    $goal = $this->createGoal($uid);
    $other_goal = $this->createGoal($other);
    $foreign_milestone = $this->container->get(GoalService::class)->createMilestone($other_goal, $other, ['title' => 'A']);
    $id = $this->learning->addText($goal, $uid, 'Notes', 'Private');

    $this->assertNull($this->learning->getResource($id, $goal, $other));
    $this->assertNull($this->learning->getResource($id, $other_goal, $other));
    $this->assertSame([], $this->learning->getResources($other, $goal));
    $this->assertNull($this->learning->addText($goal, $other, 'Extra', 'Text'));
    $this->assertNull($this->learning->addText($goal, $uid, 'Extra', 'Text', $foreign_milestone));
    $this->assertFalse($this->learning->updateResource($id, $goal, $other, 'Stolen', NULL));
    $this->assertFalse($this->learning->updateResource($id, $goal, $uid, 'Notes', $foreign_milestone));
    $this->assertFalse($this->learning->deleteResource($id, $goal, $other));
    $this->assertSame('Notes', $this->learning->getResource($id, $goal, $uid)->title);
  }

  /**
   * Tests that deleting milestones, goals and accounts leaves no orphans.
   */
  public function testDeletion(): void {
    $database = $this->container->get('database');
    $goals = $this->container->get(GoalService::class);
    $uid = $this->createMember();
    $other = $this->createMember();
    foreach ([$uid, $uid, $other] as $owner) {
      $goal = $this->createGoal($owner);
      $milestone = $goals->createMilestone($goal, $owner, ['title' => 'A']);
      $this->learning->addText($goal, $owner, 'Notes', 'Text', $milestone);
      $assessment = $database->insert('avichal_assessments')->fields([
        'goal_id' => $goal,
        'milestone_id' => $milestone,
        'title' => 'Quiz',
        'assessment_type' => 'quiz',
        'pass_score' => 70,
        'status' => 'ready',
        'created' => 1,
      ])->execute();
      $database->insert('avichal_assessment_attempts')
        ->fields(['assessment_id' => $assessment, 'status' => 'graded', 'started' => 1])
        ->execute();
      $database->insert('avichal_ai_requests')
        ->fields(['uid' => $owner, 'purpose' => 'quiz', 'status' => 'ready', 'created' => 1])
        ->execute();
    }
    $first = array_key_first($goals->getGoals($uid));
    $goals->deleteMilestone(array_key_first($goals->getMilestones($first, $uid)), $first, $uid);
    $resources = $this->learning->getResources($uid, $first);
    $this->assertSame([NULL], array_column($resources, 'milestone_id'));

    $goals->deleteGoal($first, $uid);
    $this->assertRowCounts(2, 3);
    User::load($uid)->delete();
    $this->assertRowCounts(1, 1);
    $this->assertCount(1, $this->learning->getResources($other));
  }

  /**
   * Checks the number of rows in the learning tables.
   */
  protected function assertRowCounts(int $learning, int $requests): void {
    $expected = [
      'avichal_learning_resources' => $learning,
      'avichal_assessments' => $learning,
      'avichal_assessment_attempts' => $learning,
      'avichal_ai_requests' => $requests,
    ];
    foreach ($expected as $table => $count) {
      $rows = $this->container->get('database')->select($table)->countQuery()->execute()->fetchField();
      $this->assertSame($count, (int) $rows, $table);
    }
  }

}
