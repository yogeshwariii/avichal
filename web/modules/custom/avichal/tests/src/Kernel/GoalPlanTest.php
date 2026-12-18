<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Ai\GoalPlanJob;
use Drupal\avichal\Enum\AiError;
use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Service\GoalPlanService;
use Drupal\avichal\Service\GoalService;
use Drupal\Component\Serialization\Json;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests what is sent for a plan, how answers are checked, and saving.
 */
#[CoversClass(GoalPlanJob::class)]
#[CoversClass(GoalPlanService::class)]
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class GoalPlanTest extends PlanTestBase {

  /**
   * The goal service.
   */
  protected GoalService $goals;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->goals = $this->container->get(GoalService::class);
    $this->config('avichal.settings')->set('ai_enabled', TRUE)->save();
  }

  /**
   * Tests that only the needed information is sent.
   */
  public function testPrompt(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $this->goals->updateGoal($goal, $uid, ['motivation' => 'Private reason', 'target_date' => '2026-04-01']);
    $this->goals->createMilestone($goal, $uid, ['title' => 'Basics', 'status' => 'completed']);
    $job = $this->container->get(GoalPlanJob::class);

    $prompt = $job->buildPrompt($uid, $goal);
    $this->assertSame([
      'goal' => 'Learn Python',
      'what_success_looks_like' => NULL,
      'level_today' => 'beginner',
      'minutes_per_week' => 180,
      'minutes_on_a_weekday' => 60,
      // From today, 4 March, and not from the start date in January.
      'weeks_available' => 4,
      'existing_milestones' => [['title' => 'Basics', 'status' => 'completed']],
    ], $prompt->data);
    $this->assertNull($job->buildPrompt($this->createMember(), $goal));
  }

  /**
   * Tests that wrong values from AI are corrected or refused.
   */
  public function testAnswerIsChecked(): void {
    $uid = $this->createMember();
    $goal = $this->createGoal($uid);
    $this->goals->updateGoal($goal, $uid, ['target_date' => '2026-04-01']);
    $job = $this->container->get(GoalPlanJob::class);
    $milestone = fn (string $title, int $weeks): array => [
      'title' => $title,
      'description' => '',
      'success_criteria' => 'I can do it',
      'weeks' => $weeks,
    ];
    $task = ['title' => 'Read', 'instructions' => 'One page', 'task_type' => 'dance', 'estimated_minutes' => 9999];

    $draft = $job->prepareResult([
      'milestones' => [
        $milestone("A\n" . str_repeat('x', 400), 2),
        $milestone(' ', 1),
        $milestone('B', 500),
        $milestone('C', -3),
      ],
      'first_tasks' => array_fill(0, 9, $task),
      'note' => 'Good luck',
    ], $uid, $goal);
    $this->assertSame(255, mb_strlen($draft['milestones'][0]['title']));
    $this->assertStringNotContainsString("\n", $draft['milestones'][0]['title']);
    $this->assertSame(['2026-03-18', '2026-04-01', '2026-04-01'], array_column($draft['milestones'], 'target_date'));
    $this->assertCount(5, $draft['tasks']);
    $this->assertSame(['other', 240], [$draft['tasks'][0]['task_type'], $draft['tasks'][0]['estimated_minutes']]);

    $this->assertNull($job->prepareResult(['milestones' => [], 'first_tasks' => [$task], 'note' => ''], $uid, $goal));
  }

  /**
   * Tests that a draft is saved once, only by its owner and for its goal.
   */
  public function testSave(): void {
    $plans = $this->container->get(GoalPlanService::class);
    $uid = $this->createMember();
    $other = $this->createMember();
    $goal = $this->createGoal($uid);
    $second = $this->createGoal($uid);
    $this->assertSame(AiError::SubjectMissing, $plans->request($goal, $other));
    $this->goals->changeGoalStatus($second, $uid, GoalStatus::Paused);
    $this->assertSame(AiError::SubjectMissing, $plans->request($second, $uid));

    $id = $plans->request($goal, $uid);
    $this->container->get('database')->update('avichal_ai_requests')
      ->fields(['status' => 'ready', 'result' => Json::encode(['milestones' => []])])
      ->execute();
    // Waiting for a decision changes nothing.
    $this->assertSame([], $this->goals->getMilestones($goal, $uid));

    $milestones = [1 => ['title' => 'B', 'target_date' => NULL], 2 => ['title' => 'C', 'target_date' => '2026-05-01']];
    $tasks = [['title' => 'Read', 'instructions' => NULL, 'task_type' => 'learn', 'estimated_minutes' => 20]];
    $this->assertFalse($plans->save($id, $goal, $other, $milestones, $tasks, NULL));
    $this->assertFalse($plans->save($id, $second, $uid, $milestones, $tasks, NULL));
    $this->assertTrue($plans->save($id, $goal, $uid, $milestones, $tasks, 1));
    $this->assertFalse($plans->save($id, $goal, $uid, $milestones, $tasks, 1));

    $saved = $this->goals->getMilestones($goal, $uid);
    $this->assertSame(['B', 'C'], array_column($saved, 'title'));
    $saved_tasks = array_values($this->tasks->getGoalTasks($goal, $uid));
    $this->assertCount(1, $saved_tasks);
    $this->assertSame(['B', NULL], [$saved_tasks[0]->milestone_title, $saved_tasks[0]->scheduled_date]);
  }

}
