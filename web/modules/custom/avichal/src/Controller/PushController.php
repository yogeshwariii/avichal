<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\Service\NotificationService;
use Drupal\Component\Serialization\Json;
use Drupal\Core\Controller\ControllerBase;
use Drupal\Core\Flood\FloodInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/**
 * Endpoints the reminder buttons call from JavaScript.
 */
class PushController extends ControllerBase {

  public function __construct(
    private readonly NotificationService $notificationService,
    private readonly FloodInterface $flood,
  ) {}

  /**
   * Saves the browser's subscription.
   */
  public function subscribe(Request $request): JsonResponse {
    $data = $this->readJson($request);
    $keys = is_array($data['keys'] ?? NULL) ? $data['keys'] : [];
    $values = [$data['endpoint'] ?? NULL, $keys['p256dh'] ?? NULL, $keys['auth'] ?? NULL];
    if (array_filter($values, is_string(...)) !== $values
      || !$this->notificationService->subscribe((int) $this->currentUser()->id(), ...$values)) {
      return new JsonResponse(['ok' => FALSE], 400);
    }
    return new JsonResponse(['ok' => TRUE]);
  }

  /**
   * Removes the browser's subscription.
   */
  public function unsubscribe(Request $request): JsonResponse {
    $endpoint = $this->readJson($request)['endpoint'] ?? NULL;
    if (!is_string($endpoint)) {
      return new JsonResponse(['ok' => FALSE], 400);
    }
    $this->notificationService->unsubscribe((int) $this->currentUser()->id(), $endpoint);
    return new JsonResponse(['ok' => TRUE]);
  }

  /**
   * Sends a test message, at most ten times an hour.
   */
  public function test(): JsonResponse {
    $uid = (int) $this->currentUser()->id();
    if (!$this->flood->isAllowed('avichal.push_test', 10, 3600, (string) $uid)) {
      return new JsonResponse(['ok' => FALSE], 429);
    }
    $this->flood->register('avichal.push_test', 3600, (string) $uid);
    return new JsonResponse(['ok' => $this->notificationService->sendTest($uid) > 0]);
  }

  /**
   * Reads a JSON request body.
   */
  private function readJson(Request $request): array {
    $data = Json::decode($request->getContent());
    return is_array($data) ? $data : [];
  }

}
