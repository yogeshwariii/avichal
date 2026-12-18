<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * The status of a goal.
 */
enum GoalStatus: string {

  case Draft = 'draft';
  case Active = 'active';
  case Paused = 'paused';
  case Completed = 'completed';
  case Archived = 'archived';

  /**
   * Returns the name shown to users.
   */
  public function label(): TranslatableMarkup {
    return match ($this) {
      self::Draft => new TranslatableMarkup('Draft'),
      self::Active => new TranslatableMarkup('Active'),
      self::Paused => new TranslatableMarkup('Paused'),
      self::Completed => new TranslatableMarkup('Completed'),
      self::Archived => new TranslatableMarkup('Archived'),
    };
  }

  /**
   * Returns the allowed next statuses.
   *
   * @return self[]
   *   The statuses a user may move this goal to.
   */
  public function nextStatuses(): array {
    return match ($this) {
      self::Draft => [self::Active, self::Archived],
      self::Active => [self::Completed, self::Paused, self::Archived],
      self::Paused => [self::Active, self::Archived],
      self::Completed => [self::Active, self::Archived],
      self::Archived => [self::Paused],
    };
  }

  /**
   * Returns the button text for moving from this status to another.
   */
  public function actionLabel(self $next): TranslatableMarkup {
    return match (TRUE) {
      $this === self::Archived => new TranslatableMarkup('Restore'),
      $next === self::Completed => new TranslatableMarkup('Mark as completed'),
      $next === self::Paused => new TranslatableMarkup('Pause'),
      $next === self::Archived => new TranslatableMarkup('Archive'),
      $this === self::Draft => new TranslatableMarkup('Start goal'),
      $this === self::Paused => new TranslatableMarkup('Resume'),
      default => new TranslatableMarkup('Reopen'),
    };
  }

}
