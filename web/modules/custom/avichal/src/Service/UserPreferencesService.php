<?php

declare(strict_types=1);

namespace Drupal\avichal\Service;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\user\UserInterface;

/**
 * Answers questions about a user's time: today, free minutes, quiet hours.
 *
 * Cron works for many users at once, so nothing here uses the current user.
 */
class UserPreferencesService {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly ConfigFactoryInterface $configFactory,
    private readonly TimeInterface $time,
  ) {}

  /**
   * Returns the user's timezone, or the site default.
   */
  public function getTimezone(int $uid): \DateTimeZone {
    $name = $this->loadUser($uid)?->getTimeZone()
      ?: $this->configFactory->get('system.date')->get('timezone.default')
      ?: 'UTC';
    return new \DateTimeZone($name);
  }

  /**
   * Returns the current day for the user as YYYY-MM-DD.
   */
  public function getToday(int $uid): string {
    return $this->localTime($uid, $this->time->getRequestTime())->format('Y-m-d');
  }

  /**
   * Returns how many minutes the user has on a day.
   */
  public function getAvailableMinutes(int $uid, string $date): int {
    // ISO weekdays: 6 is Saturday and 7 is Sunday.
    $kind = (int) (new \DateTimeImmutable($date))->format('N') >= 6 ? 'weekend' : 'weekday';
    $saved = $this->getValue($uid, "field_avichal_{$kind}_minutes");
    return (int) ($saved ?? $this->configFactory->get('avichal.settings')->get("default_{$kind}_minutes"));
  }

  /**
   * Whether a moment is inside the user's quiet hours.
   */
  public function isQuietTime(int $uid, int $timestamp): bool {
    $start = $this->getValue($uid, 'field_avichal_quiet_start');
    $end = $this->getValue($uid, 'field_avichal_quiet_end');
    if (!$start || !$end) {
      return FALSE;
    }
    $now = $this->localTime($uid, $timestamp)->format('H:i');
    // From 22:00 until 06:00 passes midnight, so it is two ranges in one day.
    return $start < $end
      ? $now >= $start && $now < $end
      : $now >= $start || $now < $end;
  }

  /**
   * Converts a local day and time to a UTC timestamp.
   */
  public function toTimestamp(int $uid, string $date, string $time): int {
    return (new \DateTimeImmutable("$date $time", $this->getTimezone($uid)))->getTimestamp();
  }

  /**
   * Converts a timestamp to the user's local time.
   */
  private function localTime(int $uid, int $timestamp): \DateTimeImmutable {
    return (new \DateTimeImmutable("@$timestamp"))->setTimezone($this->getTimezone($uid));
  }

  /**
   * Reads one preference field.
   */
  private function getValue(int $uid, string $field): ?string {
    $value = $this->loadUser($uid)?->get($field)->value;
    return $value === NULL ? NULL : (string) $value;
  }

  /**
   * Loads an account.
   */
  private function loadUser(int $uid): ?UserInterface {
    $user = $this->entityTypeManager->getStorage('user')->load($uid);
    return $user instanceof UserInterface ? $user : NULL;
  }

}
