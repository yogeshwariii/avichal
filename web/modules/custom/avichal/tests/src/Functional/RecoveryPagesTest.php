<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Functional;

use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\TaskService;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the page with a smaller plan.
 */
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class RecoveryPagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['avichal'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests the offer, a plan that does not fit, accepting, and old pages.
   */
  public function testRecovery(): void {
    $assert = $this->assertSession();
    $this->drupalGet('recover');
    $assert->statusCodeEquals(403);
    $owner = $this->drupalCreateUser(values: [
      'timezone' => 'UTC',
      'field_avichal_weekday_minutes' => 100,
      'field_avichal_weekend_minutes' => 100,
    ]);
    $uid = (int) $owner->id();
    $goal = \Drupal::service(GoalService::class)->createGoal($uid, [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);
    $this->drupalLogin($owner);
    $this->drupalGet('recover');
    $assert->pageTextContains('There is nothing to sort out.');

    $tasks = \Drupal::service(TaskService::class);
    $day = fn (string $change): string => (new \DateTimeImmutable($change, new \DateTimeZone('UTC')))->format('Y-m-d');
    $add_missed = function (string $title) use ($tasks, $uid, $goal, $day): void {
      $tasks->createTask($uid, [
        'goal_id' => $goal,
        'title' => $title,
        'task_type' => 'learn',
        'scheduled_date' => $day('-2 days'),
        'estimated_minutes' => 60,
        'priority' => 2,
      ]);
      $tasks->markMissed();
    };
    $add_missed('One <b>bold</b>');
    $add_missed('Two');
    $this->drupalGet('today');
    $assert->linkNotExists('See a smaller plan');
    $add_missed('Three');
    $this->drupalGet('today');
    $this->clickLink('See a smaller plan');
    $assert->pageTextContains('3 tasks did not happen as planned');
    $assert->pageTextContains('One <b>bold</b>');
    $assert->pageTextContains('Suggested: do about half of it');
    $assert->fieldValueEquals('tasks[1][minutes]', '30');

    $add_missed('Four');
    $tomorrow = $day('+1 day');
    $edit = [
      'tasks[1][date]' => $day('-1 day'),
      'tasks[2][action]' => 'drop',
      'tasks[3][action]' => 'later',
      'obstacle' => 'forgot',
    ];
    $this->submitForm($edit, 'Accept this plan');
    $assert->pageTextContains('Choose today or a later day.');
    $this->drupalGet('recover');
    $this->submitForm([
      'tasks[1][date]' => $tomorrow,
      'tasks[1][minutes]' => 101,
      'tasks[2][action]' => 'drop',
      'tasks[3][action]' => 'drop',
      'tasks[4][action]' => 'drop',
    ], 'Accept this plan');
    $assert->pageTextContains('would have 101 minutes of work, and you have 100.');
    $this->assertCount(4, $tasks->getRecentlyMissed($uid));

    // A fifth task is missed while the page is open. It must stay as it is.
    $add_missed('Five');
    $this->submitForm(['tasks[1][minutes]' => 25, 'tasks[3][action]' => 'later'], 'Accept this plan');
    $assert->addressEquals('today');
    $assert->pageTextContains('Your new plan is ready.');
    $task = $tasks->getTask(1, $uid);
    $this->assertEquals(['planned', $tomorrow, 25], [$task->status, $task->scheduled_date, $task->estimated_minutes]);
    $this->assertSame('skipped', $tasks->getTask(2, $uid)->status);
    $this->assertNull($tasks->getTask(3, $uid)->scheduled_date);
    $this->assertSame('missed', $tasks->getTask(5, $uid)->status);

    // One answer gives one tip.
    $this->drupalGet('recover');
    $this->submitForm(['tasks[5][action]' => 'drop', 'obstacle' => 'forgot'], 'Accept this plan');
    $assert->pageTextContains('Tip: give the next task a start time and a reminder.');
  }

}
