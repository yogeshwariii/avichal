<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The kind of work a task contains.
 */
enum TaskType: string {

  case Learn = 'learn';
  case Practice = 'practice';
  case Review = 'review';
  case Test = 'test';
  case Other = 'other';

  /**
   * Returns the name shown to users.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Learn => new TranslatableMarkup('Learn'),
      self::Practice => new TranslatableMarkup('Practice'),
      self::Review => new TranslatableMarkup('Review'),
      self::Test => new TranslatableMarkup('Test'),
      self::Other => new TranslatableMarkup('Other'),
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
