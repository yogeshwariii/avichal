<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * How hard a task felt.
 */
enum Difficulty: int {

  case VeryEasy = 1;
  case Easy = 2;
  case Right = 3;
  case Hard = 4;
  case VeryHard = 5;

  /**
   * Returns the label.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::VeryEasy => new TranslatableMarkup('Very easy'),
      self::Easy => new TranslatableMarkup('Easy'),
      self::Right => new TranslatableMarkup('Just right'),
      self::Hard => new TranslatableMarkup('Hard'),
      self::VeryHard => new TranslatableMarkup('Very hard'),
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
