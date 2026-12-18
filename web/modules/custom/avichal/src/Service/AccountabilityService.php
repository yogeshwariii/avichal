<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Database\Connection;
use Drupal\Core\Database\Query\SelectInterface;
use Drupal\file\FileInterface;

/**
 * Reads and saves reports: what the user did, with evidence.
 *
 * As in GoalService, methods that take a user ID only touch that user's data.
 */
class AccountabilityService {

  public function __construct(
    private readonly Connection $database,
    private readonly TimeInterface $time,
    private readonly TaskService $taskService,
    private readonly EvidenceFiles $evidenceFiles,
  ) {}

  /**
   * Loads the reports of a task, newest first.
   *
   * @return object[]
   *   Report rows keyed by ID, with the file name added.
   */
  public function getReports(int $task_id, int $uid): array {
    return $this->reportQuery($task_id, $uid)->execute()->fetchAllAssoc('id');
  }

  /**
   * Loads one report of a task.
   *
   * @return object|null
   *   The report row, or NULL if it does not exist or belongs to someone else.
   */
  public function getReport(int $report_id, int $task_id, int $uid): ?object {
    return $this->reportQuery($task_id, $uid)
      ->condition('r.id', $report_id)
      ->execute()
      ->fetchObject() ?: NULL;
  }

  /**
   * Saves a report.
   *
   * @param int $task_id
   *   The task.
   * @param int $uid
   *   The owner's user ID.
   * @param array $values
   *   The keys summary, difficulty and evidence_url.
   * @param \Drupal\file\FileInterface|null $file
   *   A file the user has just uploaded.
   *
   * @return int|null
   *   The report ID, or NULL if the task or file is not the user's.
   */
  public function createReport(int $task_id, int $uid, array $values, ?FileInterface $file = NULL): ?int {
    // A permanent file already belongs to something else.
    $is_own_file = !$file || ((int) $file->getOwnerId() === $uid && $file->isTemporary());
    if (!$is_own_file || !$this->taskService->getTask($task_id, $uid)) {
      return NULL;
    }
    $transaction = $this->database->startTransaction();
    try {
      $id = (int) $this->database->insert('avichal_task_reports')
        ->fields([
          'task_id' => $task_id,
          'summary' => $values['summary'],
          'difficulty' => $values['difficulty'] ?? NULL,
          'evidence_url' => $values['evidence_url'] ?? NULL,
          'evidence_fid' => $file?->id(),
          'review_status' => 'none',
          'created' => $this->time->getRequestTime(),
        ])
        ->execute();
      if ($file) {
        $this->evidenceFiles->keep($file, $id);
      }
      $transaction->commitOrRelease();
    }
    catch (\Exception $e) {
      $transaction->rollBack();
      throw $e;
    }
    return $id;
  }

  /**
   * Deletes a report and its file.
   */
  public function deleteReport(int $report_id, int $task_id, int $uid): bool {
    $report = $this->getReport($report_id, $task_id, $uid);
    if (!$report) {
      return FALSE;
    }
    $this->database->delete('avichal_task_reports')->condition('id', $report_id)->execute();
    $this->evidenceFiles->delete(array_filter([$report->evidence_fid]));
    return TRUE;
  }

  /**
   * Loads the file of a report.
   */
  public function getEvidenceFile(int $report_id, int $task_id, int $uid): ?FileInterface {
    $fid = $this->getReport($report_id, $task_id, $uid)?->evidence_fid;
    return $fid ? $this->evidenceFiles->load((int) $fid) : NULL;
  }

  /**
   * Starts a query for the reports of one of the user's tasks.
   */
  private function reportQuery(int $task_id, int $uid): SelectInterface {
    $query = $this->database->select('avichal_task_reports', 'r');
    $query->join('avichal_tasks', 't', '[t].[id] = [r].[task_id]');
    $query->join('avichal_goals', 'g', '[g].[id] = [t].[goal_id]');
    $query->leftJoin('file_managed', 'f', '[f].[fid] = [r].[evidence_fid]');
    $query->fields('r');
    $query->addField('f', 'filename', 'file_name');
    return $query->condition('r.task_id', $task_id)
      ->condition('g.uid', $uid)
      ->orderBy('r.id', 'DESC');
  }

}
