<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

/**
 * The stage of an AI request.
 */
enum AiStatus: string {

  case Queued = 'queued';
  case Running = 'running';
  case Ready = 'ready';
  case Accepted = 'accepted';
  case Discarded = 'discarded';
  case Failed = 'failed';

}
