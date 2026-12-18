<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\Enum\ResourceStatus;
use Drupal\avichal\Enum\ResourceType;

/**
 * Turns resource rows into values for the templates.
 */
trait ResourcePresenterTrait {

  /**
   * Prepares one resource. Twig escapes the text.
   */
  protected function prepareResource(object $resource): array {
    return [
      'id' => $resource->id,
      'goal_id' => $resource->goal_id,
      'title' => $resource->title,
      'type' => ResourceType::from($resource->source_type)->label(),
      'url' => $resource->url,
      'host' => $resource->url ? parse_url($resource->url, PHP_URL_HOST) : NULL,
      'status' => $resource->status,
      'status_label' => ResourceStatus::from($resource->status)->label(),
    ];
  }

}
