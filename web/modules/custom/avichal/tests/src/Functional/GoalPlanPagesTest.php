<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Functional;

use Drupal\avichal\Service\AIService;
use Drupal\avichal\Service\GoalService;
use Drupal\Component\Serialization\Json;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the AI plan page. The answers are written directly to the database.
 */
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class GoalPlanPagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['avichal'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Changes the newest AI request, as the queue worker would.
   */
  protected function finish(array $fields): void {
    $database = \Drupal::database();
    $id = $database->query('SELECT MAX([id]) FROM {avichal_ai_requests}')->fetchField();
    $database->update('avichal_ai_requests')->fields($fields)->condition('id', $id)->execute();
  }

  /**
   * Tests every state of the page, and privacy.
   */
  public function testPlan(): void {
    $assert = $this->assertSession();
    $owner = $this->drupalCreateUser();
    $goal = \Drupal::service(GoalService::class)->createGoal((int) $owner->id(), [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
      'target_date' => '2099-12-31',
    ]);
    $this->drupalLogin($owner);

    // Without AI there is no link, and the page explains why.
    $this->drupalGet("goals/$goal");
    $assert->linkNotExists('Get a suggestion from the AI mentor');
    $this->drupalGet("goals/$goal/plan");
    $assert->pageTextContains('The AI mentor is turned off on this site.');
    $assert->buttonNotExists('Suggest a plan');

    $this->config('avichal.settings')->set('ai_enabled', TRUE)->set('ai_daily_limit', 3)->save();
    $this->drupalGet("goals/$goal");
    $this->clickLink('Get a suggestion from the AI mentor');
    $assert->pageTextContains('You have 3 AI requests left today.');
    $assert->pageTextContains('your reason for this goal are not sent');
    $this->submitForm([], 'Suggest a plan');
    $assert->pageTextContains('Your mentor is preparing a plan.');
    $this->assertSame(1, \Drupal::queue(AIService::QUEUE)->numberOfItems());
    $this->drupalGet('avichal/ai/1/status');
    $this->assertSame(['status' => 'queued'], Json::decode($this->getSession()->getPage()->getContent()));

    // A failure is explained and can be repeated.
    $this->finish(['status' => 'failed', 'error_code' => 'busy']);
    $this->drupalGet("goals/$goal/plan");
    $assert->pageTextContains('The AI mentor is very busy right now.');
    $this->submitForm([], 'Suggest a plan');
    $milestone = ['description' => 'D', 'success_criteria' => 'S', 'target_date' => '2099-01-01'];
    $task = ['instructions' => 'I', 'task_type' => 'practice', 'estimated_minutes' => 20];
    $draft = [
      'note' => 'A <em>good</em> start',
      'milestones' => [['title' => 'First <b>step</b>'] + $milestone, ['title' => 'Unwanted'] + $milestone],
      'tasks' => [['title' => 'Print your name'] + $task, ['title' => 'Boring'] + $task],
    ];
    $this->finish(['status' => 'ready', 'result' => Json::encode($draft)]);

    // The draft is escaped and can be changed. It is not part of the goal yet.
    $this->drupalGet("goals/$goal/plan");
    $assert->pageTextContains('A <em>good</em> start');
    $assert->fieldValueEquals('milestones[0][title]', 'First <b>step</b>');
    $this->drupalGet("goals/$goal");
    $assert->pageTextNotContains('Print your name');

    $this->drupalGet("goals/$goal/plan");
    $edit = [
      'milestones[0][title]' => '',
      'milestones[1][keep]' => FALSE,
      'tasks[0][estimated_minutes]' => 15,
      'tasks[1][keep]' => FALSE,
    ];
    $this->submitForm($edit, 'Add to my goal');
    $assert->pageTextContains('Enter a title, or remove the check mark.');
    $this->submitForm(['milestones[0][title]' => 'My step', 'milestones[0][target_date]' => '2100-01-01'], 'Add to my goal');
    $assert->pageTextContains('This is after the target date of your goal (31 Dec 2099).');
    $this->submitForm(['milestones[0][target_date]' => '2099-02-01'], 'Add to my goal');
    $assert->pageTextContains('Your plan is saved.');
    $assert->pageTextContains('My step');
    $assert->pageTextContains('Print your name');
    $assert->pageTextContains('15 min');
    $assert->pageTextNotContains('Unwanted');
    $assert->pageTextNotContains('Boring');

    // Removing a suggestion changes nothing, even when fields are wrong.
    $this->drupalGet("goals/$goal/plan");
    $this->submitForm([], 'Suggest a plan');
    $this->finish(['status' => 'ready', 'result' => Json::encode($draft)]);
    $this->drupalGet("goals/$goal/plan");
    $this->submitForm(['milestones[0][title]' => ''], 'Remove suggestion');
    $assert->pageTextContains('Your goal has not changed.');
    $assert->buttonExists('Suggest a plan');

    // The daily limit.
    $this->submitForm([], 'Suggest a plan');
    $this->finish(['status' => 'accepted']);
    $this->drupalGet("goals/$goal/plan");
    $assert->pageTextContains('You have 0 AI requests left today.');
    $assert->buttonNotExists('Suggest a plan');

    // Other users are refused.
    $this->drupalLogin($this->drupalCreateUser(['administer avichal']));
    $this->drupalGet("goals/$goal/plan");
    $assert->statusCodeEquals(403);
    $this->drupalGet('avichal/ai/1/status');
    $assert->statusCodeEquals(404);
  }

  /**
   * Tests that an old page cannot save a newer draft.
   */
  public function testOldPage(): void {
    $owner = $this->drupalCreateUser();
    $goal = \Drupal::service(GoalService::class)->createGoal((int) $owner->id(), [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);
    $this->config('avichal.settings')->set('ai_enabled', TRUE)->save();
    $this->drupalLogin($owner);
    $row = [
      'uid' => $owner->id(),
      'purpose' => 'goal_plan',
      'subject_id' => $goal,
      'status' => 'ready',
      'created' => \Drupal::time()->getRequestTime(),
    ];
    $milestone = ['title' => 'Old', 'description' => '', 'success_criteria' => '', 'target_date' => '2099-01-01'];
    $draft = ['note' => '', 'milestones' => [$milestone], 'tasks' => []];
    $database = \Drupal::database();
    $database->insert('avichal_ai_requests')->fields($row + ['result' => Json::encode($draft)])->execute();
    $this->drupalGet("goals/$goal/plan");
    $draft['milestones'][0]['title'] = 'New';
    $database->insert('avichal_ai_requests')->fields($row + ['result' => Json::encode($draft)])->execute();
    $this->submitForm([], 'Add to my goal');
    $this->assertSession()->pageTextContains('This page has changed in the meantime.');
    $this->assertSame([], \Drupal::service(GoalService::class)->getMilestones($goal, (int) $owner->id()));
  }

}
