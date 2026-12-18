<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\Service\AccountabilityService;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\ResponseHeaderBag;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Sends evidence files to their owner.
 */
class EvidenceController extends ControllerBase {

  public function __construct(
    private readonly AccountabilityService $accountabilityService,
  ) {}

  /**
   * Downloads the file of a report. The route has already checked the owner.
   */
  public function download(int $task, int $report): BinaryFileResponse {
    $file = $this->accountabilityService->getEvidenceFile($report, $task, (int) $this->currentUser()->id());
    if (!$file || !is_file($file->getFileUri())) {
      throw new NotFoundHttpException();
    }
    $name = $file->getFilename();
    $response = new BinaryFileResponse($file->getFileUri(), 200, ['Content-Type' => $file->getMimeType()], FALSE);
    // Always a download, so that a file never runs as a page of this site. The
    // second name is for old browsers, which only know plain letters.
    $response->setContentDisposition(
      ResponseHeaderBag::DISPOSITION_ATTACHMENT,
      $name,
      preg_replace('/[^\x20-\x7e]|%/u', '_', $name),
    );
    $response->headers->set('Cache-Control', 'private, no-store');
    return $response;
  }

}
