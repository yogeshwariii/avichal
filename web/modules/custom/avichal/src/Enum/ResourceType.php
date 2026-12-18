<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Where the text of a learning resource comes from.
 */
enum ResourceType: string {

  case Url = 'url';
  case Text = 'text';

  /**
   * Returns the name shown to users.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Url => new TranslatableMarkup('Web page'),
      self::Text => new TranslatableMarkup('Pasted text'),
    };
  }

}
