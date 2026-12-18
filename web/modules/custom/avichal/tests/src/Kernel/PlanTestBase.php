<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\TaskService;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\user\Traits\UserCreationTrait;

/**
 * Sets up a controllable clock, users and tasks.
 */
abstract class PlanTestBase extends KernelTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['system', 'user', 'field', 'file', 'avichal'];

  /**
   * The clock.
   */
  protected TestClock $clock;

  /**
   * The task service.
   */
  protected TaskService $tasks;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->clock = new TestClock();
    $this->container->set('datetime.time', $this->clock);
    // Wednesday, 10:00 in UTC.
    $this->setTime('2026-03-04 10:00');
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
    $this->installConfig(['system', 'avichal']);
    $this->tasks = $this->container->get(TaskService::class);
  }

  /**
   * Sets the clock that all services use.
   */
  protected function setTime(string $utc): void {
    $this->clock->now = (int) strtotime("$utc UTC");
  }

  /**
   * Creates a user with a timezone and preferences.
   */
  protected function createMember(string $timezone = 'UTC', array $preferences = []): int {
    $values = ['timezone' => $timezone];
    foreach ($preferences as $key => $value) {
      $values["field_avichal_$key"] = $value;
    }
    return (int) $this->createUser(values: $values)->id();
  }

  /**
   * Creates an active goal.
   */
  protected function createGoal(int $uid): int {
    return $this->container->get(GoalService::class)->createGoal($uid, [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);
  }

  /**
   * Returns complete task values.
   */
  protected function taskValues(int $goal_id, array $values = []): array {
    return $values + [
      'goal_id' => $goal_id,
      'milestone_id' => NULL,
      'title' => 'Read a chapter',
      'instructions' => NULL,
      'task_type' => 'learn',
      'scheduled_date' => '2026-03-04',
      'scheduled_time' => NULL,
      'estimated_minutes' => 30,
      'priority' => 2,
      'reminder_lead' => NULL,
    ];
  }

}
