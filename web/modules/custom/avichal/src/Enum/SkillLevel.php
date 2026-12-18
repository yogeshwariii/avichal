<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The user's level when a goal starts.
 */
enum SkillLevel: string {

  case Beginner = 'beginner';
  case Intermediate = 'intermediate';
  case Advanced = 'advanced';

  /**
   * Returns the name shown to users.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Beginner => new TranslatableMarkup('Beginner'),
      self::Intermediate => new TranslatableMarkup('Intermediate'),
      self::Advanced => new TranslatableMarkup('Advanced'),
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
