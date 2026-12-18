<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The status of a task.
 */
enum TaskStatus: string {

  case Planned = 'planned';
  case InProgress = 'in_progress';
  case Completed = 'completed';
  case Missed = 'missed';
  case Skipped = 'skipped';

  /**
   * Returns the name shown to users.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Planned => new TranslatableMarkup('Planned'),
      self::InProgress => new TranslatableMarkup('In progress'),
      self::Completed => new TranslatableMarkup('Completed'),
      self::Missed => new TranslatableMarkup('Not done'),
      self::Skipped => new TranslatableMarkup('Skipped'),
    };
  }

  /**
   * Whether the user can still work on the task.
   */
  public function isOpen(): bool {
    return in_array($this, [self::Planned, self::InProgress, self::Missed], TRUE);
  }

}
