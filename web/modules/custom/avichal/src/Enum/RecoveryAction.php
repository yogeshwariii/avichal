<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * What to do with a missed task.
 */
enum RecoveryAction: string {

  case Plan = 'plan';
  case Later = 'later';
  case Drop = 'drop';

  /**
   * Returns the label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Plan => new TranslatableMarkup('Do it on another day'),
      self::Later => new TranslatableMarkup('Keep it, but choose a day later'),
      self::Drop => new TranslatableMarkup('Let it go'),
    };
  }

  /**
   * Returns all labels keyed by value, for radio buttons.
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $case) {
      $options[$case->value] = $case->label();
    }
    return $options;
  }

}
