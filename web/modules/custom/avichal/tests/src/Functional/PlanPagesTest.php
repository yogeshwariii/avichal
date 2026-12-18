<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Functional;

use Drupal\avichal\Service\GoalService;
use Drupal\Core\Url;
use Drupal\Tests\BrowserTestBase;
use GuzzleHttp\RequestOptions;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the planning pages as an owner and another user.
 */
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class PlanPagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['avichal'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests planning a day, working on a task and privacy.
   */
  public function testDailyPlan(): void {
    $assert = $this->assertSession();
    $owner = $this->drupalCreateUser();
    $this->drupalLogin($owner);

    // The home page leads members to Today.
    $this->drupalGet('home');
    $assert->addressEquals('today');
    $assert->pageTextContains('Start with one goal that matters to you.');
    $this->drupalGet('tasks/add');
    $assert->pageTextContains('Add a goal first.');

    $goal = \Drupal::service(GoalService::class)->createGoal((int) $owner->id(), [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);

    // The default is 60 or 120 free minutes, so this is too much on any day.
    $this->drupalGet('tasks/add');
    $this->submitForm(['title' => 'Read <i>one</i>', 'reminder' => '30'], 'Save task');
    $assert->pageTextContains('A reminder needs a day and a start time.');
    $this->submitForm(['reminder' => '', 'estimated_minutes' => 100], 'Save task');
    $assert->addressEquals('today');
    $assert->responseNotContains('<i>one</i>');
    $this->drupalGet('tasks/add');
    $this->submitForm(['title' => 'Practise', 'estimated_minutes' => 50, 'priority' => 3], 'Save task');
    $assert->pageTextContains('You have now planned 150 minutes');
    $assert->pageTextContains('This is more than you have time for.');
    $assert->pageTextContains('Try moving “Practise” to');

    // Each task has its own working buttons.
    $this->submitForm([], 'Start', 'avichal-task-action-form-2');
    $assert->addressEquals('tasks/2');
    $assert->elementExists('css', '[data-avichal-timer]');
    $assert->buttonExists('Pause');
    $this->drupalGet('today');
    $assert->pageTextContains('You are working on Practise');
    $this->drupalGet('tasks/2');
    $this->submitForm([], 'Pause');
    $assert->pageTextContains('Paused. Your time is saved.');
    $this->submitForm([], 'Mark as done');
    $assert->pageTextContains('Finished today');
    $this->drupalGet('today');
    $this->submitForm([], 'Skip', 'avichal-task-action-form-1');
    $assert->pageTextContains('Nothing left for today.');

    // The other pages show the tasks too.
    foreach (['plan', 'plan/month', "goals/$goal"] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(200);
    }
    $assert->pageTextContains('Practise');
    $this->drupalGet('plan/2026-02-31');
    $assert->statusCodeEquals(404);
    $this->drupalGet('plan/month/2026-13');
    $assert->statusCodeEquals(404);

    // Another user is refused.
    $this->drupalLogin($this->drupalCreateUser(['administer avichal']));
    foreach (['tasks/1', 'tasks/1/edit', 'tasks/1/delete', 'tasks/999'] as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $this->drupalGet("plan");
    $assert->pageTextNotContains('Practise');

    $this->drupalLogin($owner);
    $this->drupalGet('tasks/1/delete');
    $this->submitForm([], 'Delete task');
    $assert->pageTextContains('The task is deleted.');
  }

  /**
   * Tests that a button from an old page does not do something else.
   */
  public function testOldPage(): void {
    $owner = $this->drupalCreateUser();
    $this->drupalLogin($owner);
    $goals = \Drupal::service(GoalService::class);
    $goal = $goals->createGoal((int) $owner->id(), [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);
    $this->drupalGet("goals/$goal");
    // The goal is completed in another tab.
    \Drupal::database()->update('avichal_goals')->fields(['status' => 'completed'])->execute();
    $this->submitForm([], 'Pause');
    $this->assertSession()->pageTextContains('This goal has changed in the meantime.');
    $this->assertSame('completed', $goals->getGoal($goal, (int) $owner->id())->status);
  }

  /**
   * Tests that push endpoints need a login, a token and valid data.
   */
  public function testPushEndpoints(): void {
    $url = Url::fromRoute('avichal.push_subscribe')->setAbsolute()->toString();
    $send = fn (array $headers, string $body): int => $this->getHttpClient()->request('POST', $url, [
      RequestOptions::HEADERS => $headers,
      RequestOptions::BODY => $body,
      RequestOptions::COOKIES => $this->getSessionCookies(),
      RequestOptions::HTTP_ERRORS => FALSE,
    ])->getStatusCode();
    $this->assertSame(403, $send([], '{}'));

    $this->drupalLogin($this->drupalCreateUser());
    $this->assertSame(403, $send([], '{}'));
    $headers = ['X-CSRF-Token' => $this->drupalGet('session/token')];
    $this->assertSame(400, $send($headers, 'not json'));
    $this->assertSame(400, $send($headers, '{"endpoint":["a"],"keys":"b"}'));
    $this->assertSame(400, $send($headers, '{"endpoint":"https://127.0.0.1/","keys":{"p256dh":"a","auth":"b"}}'));

    // Without keys in settings.php, the page explains why.
    $this->drupalGet('preferences');
    $this->assertSession()->pageTextContains('Reminders are not set up on this site yet.');
  }

}
