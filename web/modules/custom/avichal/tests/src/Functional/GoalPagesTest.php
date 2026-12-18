<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Functional;

use Drupal\avichal\Service\GoalService;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests the pages as a visitor, an owner and another user.
 */
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class GoalPagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['avichal'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests the whole life of a goal, and that other users are kept out.
   */
  public function testGoalLifecycle(): void {
    $assert = $this->assertSession();

    // Visitors see the introduction but no member pages.
    $this->drupalGet('home');
    $assert->linkExists('Log in');
    $this->drupalGet('goals');
    $assert->statusCodeEquals(403);

    // Every account is a member, so no extra permission is needed.
    $owner = $this->drupalCreateUser();
    $this->drupalLogin($owner);
    $this->drupalGet('goals');
    $assert->pageTextContains('You have no goals yet');

    // Dates are checked on the server.
    $this->drupalGet('goals/add');
    $goal = [
      'title' => 'Learn <b>Python</b>',
      'weekly_minutes' => 120,
      'start_date' => '2026-03-10',
      'target_date' => '2026-03-01',
    ];
    $this->submitForm($goal, 'Save and start');
    $assert->pageTextContains('The target date must be on or after the start date.');
    $this->submitForm(['target_date' => '2026-02-31'], 'Save and start');
    $assert->pageTextContains('Enter a valid date.');
    $this->submitForm(['target_date' => '2026-06-30'], 'Save and start');
    $assert->pageTextContains('Your goal is saved.');
    $assert->pageTextContains('30 Jun 2026');
    // User text is escaped.
    $assert->responseNotContains('<b>Python</b>');

    // Milestones.
    $this->drupalGet('goals/1/milestones/add');
    $this->submitForm(['title' => 'Basics', 'target_date' => '2026-12-31'], 'Save');
    $assert->pageTextContains('This is after the target date of your goal (30 Jun 2026)');
    $this->submitForm(['target_date' => '2026-04-01'], 'Save');
    $this->drupalGet('goals/1/milestones/add');
    $this->submitForm(['title' => 'Small project'], 'Save');
    $assert->pageTextContains('0 of 2 milestones completed');
    $this->submitForm(['milestones[1][weight]' => 5, 'milestones[2][weight]' => 0], 'Save order');
    $assert->pageTextMatches('/Small project.*Basics/s');
    $this->drupalGet('goals/1/milestones/1/edit');
    $this->submitForm(['status' => 'completed'], 'Save');
    $assert->pageTextContains('1 of 2 milestones completed');

    // The cached list follows changes made on other pages.
    $this->drupalGet('goals');
    $assert->pageTextContains('1 of 2 milestones completed');
    $this->drupalGet('goals/1');
    $this->submitForm([], 'Pause');
    $assert->pageTextContains('This goal is paused.');
    $this->drupalGet('goals');
    $assert->pageTextContains('Paused');

    // Another user is refused, also for IDs that do not exist.
    $paths = [
      'goals/1',
      'goals/1/edit',
      'goals/1/delete',
      'goals/1/milestones/add',
      'goals/1/milestones/1/edit',
      'goals/1/milestones/1/delete',
      'goals/999',
    ];
    // Even an administrator of the module cannot open private goals.
    $this->drupalLogin($this->drupalCreateUser(['administer avichal']));
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $this->drupalGet('goals');
    $assert->pageTextNotContains('Python');

    // Deleting.
    $this->drupalLogin($owner);
    $this->drupalGet('goals/1/milestones/2/delete');
    $this->submitForm([], 'Delete milestone');
    $assert->pageTextNotContains('Small project');
    $this->drupalGet('goals/1/delete');
    $this->submitForm([], 'Delete goal');
    $assert->addressEquals('goals');
    $assert->pageTextContains('You have no goals yet');
  }

  /**
   * Tests user preferences and the site-wide defaults.
   */
  public function testPreferences(): void {
    $assert = $this->assertSession();
    $this->drupalLogin($this->drupalCreateUser(['administer avichal']));
    $this->drupalGet('admin/config/people/avichal');
    // The AI mentor costs money, so it must be off after installing.
    $assert->checkboxNotChecked('ai_enabled');
    $assert->fieldValueEquals('ai_model', 'claude-opus-5-5');
    $this->submitForm(['default_weekday_minutes' => 45, 'ai_enabled' => TRUE, 'ai_daily_limit' => 5], 'Save configuration');
    $assert->pageTextContains('The configuration options have been saved.');
    $assert->checkboxChecked('ai_enabled');

    $user = $this->drupalCreateUser();
    $this->drupalLogin($user);
    $this->drupalGet('admin/config/people/avichal');
    $assert->statusCodeEquals(403);
    $this->drupalGet('preferences');
    $assert->fieldValueEquals('weekday_minutes', '45');

    $this->submitForm(['quiet_start' => '22:00'], 'Save preferences');
    $assert->pageTextContains('Choose both quiet hours, or neither.');
    $this->submitForm([
      'timezone' => 'Asia/Kolkata',
      'weekday_minutes' => 0,
      'start_time' => '06:30',
      'quiet_start' => '22:00',
      'quiet_end' => '06:00',
    ], 'Save preferences');
    $assert->pageTextContains('Your preferences are saved.');
    $this->drupalGet('preferences');
    $assert->fieldValueEquals('weekday_minutes', '0');
    $assert->fieldValueEquals('quiet_end', '06:00');

    $saved = User::load($user->id());
    $this->assertSame('Asia/Kolkata', $saved->getTimeZone());
    $this->assertSame('06:30', $saved->get('field_avichal_start_time')->value);
  }

  /**
   * Tests that uninstalling removes tables and fields, and can be repeated.
   */
  public function testUninstall(): void {
    $installer = $this->container->get('module_installer');
    $this->assertTrue($installer->uninstall(['avichal']));
    $this->rebuildContainer();
    $schema = $this->container->get('database')->schema();
    $this->assertFalse($schema->tableExists('avichal_goals'));
    $this->assertFalse($schema->tableExists('avichal_milestones'));
    $this->assertFalse($schema->tableExists('avichal_tasks'));
    $this->assertNull(FieldStorageConfig::loadByName('user', 'field_avichal_start_time'));

    $this->container->get('module_installer')->install(['avichal']);
    $this->rebuildContainer();
    $this->assertTrue($this->container->get('database')->schema()->tableExists('avichal_goals'));
    $this->assertSame([], $this->container->get(GoalService::class)->getGoals(1));
  }

}
