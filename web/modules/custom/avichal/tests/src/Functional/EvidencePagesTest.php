<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Functional;

use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\TaskService;
use Drupal\file\Entity\File;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests adding evidence in the browser, and that files stay private.
 */
#[Group('avichal')]
#[RunTestsInSeparateProcesses]
class EvidencePagesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['avichal'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Creates a file on disk to upload.
   */
  protected function createLocalFile(string $name, string $content): string {
    $path = \Drupal::service('file_system')->realpath('temporary://') . "/$name";
    file_put_contents($path, $content);
    return $path;
  }

  /**
   * Tests the whole flow.
   */
  public function testEvidence(): void {
    $assert = $this->assertSession();
    $owner = $this->drupalCreateUser();
    $uid = (int) $owner->id();
    $goal = \Drupal::service(GoalService::class)->createGoal($uid, [
      'title' => 'Learn Python',
      'current_level' => 'beginner',
      'weekly_minutes' => 180,
      'start_date' => '2026-01-01',
    ]);
    $this->drupalLogin($owner);
    $this->drupalGet('tasks/add', ['query' => ['goal' => $goal]]);
    $this->submitForm(['title' => 'Write a loop', 'evidence_required' => TRUE], 'Save task');
    $assert->pageTextContains('Evidence needed');

    // "Mark as done" asks for evidence first.
    $this->submitForm([], 'Mark as done');
    $assert->addressEquals('tasks/1/report');
    $assert->pageTextContains('You asked to add evidence for this task.');
    $this->submitForm(['summary' => '   '], 'Save and mark as done');
    $assert->pageTextContains('What did you do? field is required.');
    $this->submitForm(['summary' => 'Done', 'evidence_url' => 'ftp://example.com/a'], 'Save only');
    $assert->pageTextContains('The link must start with http:// or https://.');

    // A script or a web page is refused, and nothing is stored.
    $bad_files = [
      'bad.php' => '<?php echo 1;',
      'bad.html' => '<script>1</script>',
      'bad.svg' => '<svg/>',
    ];
    foreach ($bad_files as $name => $content) {
      $this->drupalGet('tasks/1/report');
      $this->submitForm([
        'summary' => 'Done',
        'files[evidence_file]' => $this->createLocalFile($name, $content),
      ], 'Save and mark as done');
      $assert->pageTextContains('Nothing is saved yet.');
    }
    $this->assertCount(0, File::loadMultiple());
    $this->assertSame('planned', \Drupal::service(TaskService::class)->getTask(1, $uid)->status);

    $this->drupalGet('tasks/1/report');
    $this->submitForm([
      'summary' => 'I wrote a <b>loop</b>',
      'evidence_url' => 'https://example.com/code',
      'difficulty' => 4,
      'files[evidence_file]' => $this->createLocalFile('prüfung 100%.txt', 'my private proof'),
    ], 'Save and mark as done');
    $assert->pageTextContains('Your report is saved and the task is done.');
    $this->drupalGet('tasks/1');
    $assert->pageTextContains('I wrote a <b>loop</b>');
    $assert->pageTextContains('Hard');
    $assert->linkByHrefExists('https://example.com/code');

    // The owner downloads the file. It never opens as a page. The upload
    // replaces the percent sign in the name.
    $this->clickLink('Download prüfung 100_.txt');
    $assert->statusCodeEquals(200);
    $assert->responseContains('my private proof');
    $assert->responseHeaderContains('Content-Disposition', 'attachment');
    $assert->responseHeaderContains('Cache-Control', 'no-store');

    // Drupal's own address for private files is refused, even for the owner.
    $file = File::load(1);
    $this->assertNotNull($file);
    $this->assertStringStartsWith('private://avichal-evidence/', $file->getFileUri());
    $direct = $file->createFileUrl(FALSE);
    $this->assertStringContainsString('/system/files/avichal-evidence/', $direct);
    $this->drupalGet($direct);
    $assert->statusCodeEquals(403);

    // Others are refused everywhere, also an administrator of Avichal and the
    // public.
    $paths = ['tasks/1/report', 'tasks/1/reports/1/file', 'tasks/1/reports/1/delete', $direct];
    $this->drupalLogin($this->drupalCreateUser(['administer avichal']));
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }
    $this->drupalLogout();
    foreach ($paths as $path) {
      $this->drupalGet($path);
      $assert->statusCodeEquals(403);
    }

    // Deleting the report removes the file.
    $this->drupalLogin($owner);
    $this->drupalGet('tasks/1');
    $this->clickLink('Delete report');
    $this->submitForm([], 'Delete report');
    $assert->pageTextContains('The report is deleted.');
    $this->assertFileDoesNotExist($file->getFileUri());
    $this->drupalGet('tasks/1/reports/1/file');
    $assert->statusCodeEquals(403);
  }

}
