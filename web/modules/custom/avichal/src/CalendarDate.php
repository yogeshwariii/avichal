<?php

declare(strict_types=1);

namespace Drupal\avichal;

use Drupal\Core\Datetime\DrupalDateTime;

/**
 * Helpers for calendar days stored as YYYY-MM-DD.
 *
 * A calendar day has no time or timezone, so it must never shift between users.
 */
final class CalendarDate {

  /**
   * Checks that a value is a real day, so 2026-02-31 is refused.
   */
  public static function isValid(string $date): bool {
    $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
    return $parsed && $parsed->format('Y-m-d') === $date;
  }

  /**
   * Returns a day for display, such as "30 Jun 2026".
   */
  public static function display(?string $date): ?string {
    return $date ? (new DrupalDateTime($date, 'UTC'))->format('j M Y') : NULL;
  }

}
