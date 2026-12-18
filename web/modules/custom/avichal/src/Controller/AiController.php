<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\Service\AIService;
use Drupal\Core\Controller\ControllerBase;
use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Tells a waiting page whether its AI request is finished.
 */
class AiController extends ControllerBase {

  public function __construct(
    private readonly AIService $aiService,
  ) {}

  /**
   * Returns the status of one of the user's own requests.
   */
  public function status(int $request_id): JsonResponse {
    $request = $this->aiService->getRequest($request_id, (int) $this->currentUser()->id());
    $response = $request
      ? new JsonResponse(['status' => $request->status])
      : new JsonResponse(['status' => NULL], 404);
    return $response->setPrivate()->setMaxAge(0);
  }

}
