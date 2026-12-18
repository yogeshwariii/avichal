<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\file\FileInterface;
use Drupal\file\FileUsage\FileUsageInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Keeps and deletes the private files of task reports.
 *
 * It does not check ownership. The services that use it do.
 */
class EvidenceFiles {

  /**
   * Everything in here is served only by our own download page.
   */
  public const string DIRECTORY = 'private://avichal-evidence';

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'file.usage')]
    private readonly FileUsageInterface $fileUsage,
  ) {}

  /**
   * Loads a file.
   */
  public function load(int $fid): ?FileInterface {
    $file = $this->entityTypeManager->getStorage('file')->load($fid);
    return $file instanceof FileInterface ? $file : NULL;
  }

  /**
   * Makes an uploaded file permanent. Unused uploads are removed by Drupal.
   */
  public function keep(FileInterface $file, int $report_id): void {
    $this->fileUsage->add($file, 'avichal', 'avichal_task_report', (string) $report_id);
  }

  /**
   * Deletes files from the disk and the database.
   *
   * Call this after the database transaction, because a deleted file cannot be
   * brought back.
   *
   * @param array $fids
   *   File IDs.
   */
  public function delete(array $fids): void {
    if ($fids) {
      $storage = $this->entityTypeManager->getStorage('file');
      $storage->delete($storage->loadMultiple($fids));
    }
  }

}
