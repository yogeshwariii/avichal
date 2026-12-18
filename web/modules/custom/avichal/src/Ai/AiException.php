<?php

declare(strict_types=1);

namespace Drupal\avichal\Ai;

use Drupal\avichal\Enum\AiError;

/**
 * Stops an AI request with a known reason.
 */
final class AiException extends \RuntimeException {

  public function __construct(
    public readonly AiError $error,
    string $details = '',
    ?\Throwable $previous = NULL,
  ) {
    parent::__construct($details, 0, $previous);
  }

}
