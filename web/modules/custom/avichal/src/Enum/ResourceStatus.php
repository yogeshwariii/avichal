<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Whether the text of a learning resource is available.
 */
enum ResourceStatus: string {

  case Pending = 'pending';
  case Ready = 'ready';
  case Failed = 'failed';

  /**
   * Returns the name shown to users.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Pending => new TranslatableMarkup('Waiting to be read'),
      self::Ready => new TranslatableMarkup('Ready'),
      self::Failed => new TranslatableMarkup('Could not be read'),
    };
  }

}
