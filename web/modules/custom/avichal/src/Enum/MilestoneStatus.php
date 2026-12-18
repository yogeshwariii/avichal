<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The status of a milestone.
 */
enum MilestoneStatus: string {

  case Pending = 'pending';
  case Active = 'active';
  case Completed = 'completed';
  case Skipped = 'skipped';

  /**
   * Returns the name shown to users.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Pending => new TranslatableMarkup('Not started'),
      self::Active => new TranslatableMarkup('In progress'),
      self::Completed => new TranslatableMarkup('Completed'),
      self::Skipped => new TranslatableMarkup('Skipped'),
    };
  }

  /**
   * Returns all labels keyed by value, for select lists.
   */
  public static function options(): array {
    $options = [];
    foreach (self::cases() as $case) {
      $options[$case->value] = $case->label();
    }
    return $options;
  }

}
