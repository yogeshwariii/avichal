<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Functional;

use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\LearningService;
use Drupal\avichal\Service\TaskService;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the learning pages as an owner and another user.
 */
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class LearnPagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['avichal'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests adding, reading, changing and deleting resources, and privacy.
   */
  public function testResources(): void {
    $assert = $this->assertSession();
    $this->drupalGet('learn');
    $assert->statusCodeEquals(403);

    $owner = $this->drupalCreateUser();
    $uid = (int) $owner->id();
    $this->drupalLogin($owner);
    $this->drupalGet('learn');
    $assert->pageTextContains('Add a goal first.');
    $goals = \Drupal::service(GoalService::class);
    $goal = $goals->createGoal($uid, [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);
    $milestone = $goals->createMilestone($goal, $uid, ['title' => 'Basics']);
    $this->drupalGet('learn');
    $assert->pageTextContains('No resources yet.');

    // Pasted text.
    $this->clickLink('Add a resource: Learn Python');
    $this->submitForm(['title' => 'Notes', 'source_type' => 'text'], 'Save');
    $assert->pageTextContains('Paste the text you want to learn from.');
    $this->submitForm(['text' => 'Lists <b>keep</b> order.', 'milestone_id' => $milestone], 'Save');
    $assert->pageTextContains('The resource is saved.');
    $assert->pageTextContains('Lists <b>keep</b> order.');
    $assert->responseNotContains('<b>keep</b>');

    // Links.
    $this->drupalGet("goals/$goal/resources/add");
    $this->submitForm(['title' => 'Router', 'url' => 'http://192.168.1.1/'], 'Save');
    $assert->pageTextContains('Enter the link of a public web page');
    $this->submitForm(['title' => 'Loops', 'url' => 'https://example.com/loops'], 'Save');
    $assert->pageTextContains('Waiting to be read');
    $assert->linkByHrefExists('https://example.com/loops');

    // A failed download can be repeated, and cached pages follow the status.
    \Drupal::database()->update('avichal_learning_resources')->fields(['status' => 'failed'])->condition('id', 2)->execute();
    \Drupal::service('cache_tags.invalidator')->invalidateTags(["avichal_goal:$goal"]);
    $this->drupalGet('learn');
    $assert->pageTextContains('Could not be read');
    $this->clickLink('Loops');
    $this->submitForm([], 'Try again');
    $assert->pageTextContains('Waiting to be read');
    $this->assertSame(2, \Drupal::queue(LearningService::QUEUE)->numberOfItems());

    // The goal shows all its resources, a task only those of its milestone.
    $this->drupalGet("goals/$goal");
    $assert->linkExists('Notes');
    $assert->linkExists('Loops');
    $task = \Drupal::service(TaskService::class)->createTask($uid, [
      'goal_id' => $goal,
      'milestone_id' => $milestone,
      'title' => 'Read',
      'instructions' => NULL,
      'task_type' => 'learn',
      'scheduled_date' => NULL,
      'scheduled_time' => NULL,
      'estimated_minutes' => 30,
      'priority' => 2,
      'reminder_lead' => NULL,
    ]);
    $this->drupalGet("tasks/$task");
    $assert->linkExists('Notes');
    $assert->linkNotExists('Loops');

    $this->drupalGet("goals/$goal/resources/1/edit");
    $this->submitForm(['title' => 'My notes', 'text' => 'Sets do not.'], 'Save');
    $assert->pageTextContains('Sets do not.');

    // Another user is refused, also through a goal of their own.
    $other = $this->drupalCreateUser(['administer avichal']);
    $other_goal = $goals->createGoal((int) $other->id(), [
      'title' => 'Other',
      'current_level' => 'beginner',
      'weekly_minutes' => 60,
      'start_date' => '2026-01-01',
    ]);
    $this->drupalLogin($other);
    $paths = ["goals/$goal/resources/add"];
    foreach ([$goal, $other_goal] as $id) {
      array_push($paths, "goals/$id/resources/1", "goals/$id/resources/1/edit", "goals/$id/resources/1/delete");
    }
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $this->drupalGet('learn');
    $assert->pageTextNotContains('My notes');

    $this->drupalLogin($owner);
    $this->drupalGet("goals/$goal/resources/1/delete");
    $this->submitForm([], 'Delete resource');
    $assert->addressEquals('learn');
    $assert->linkNotExists('My notes');
  }

}
