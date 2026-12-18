<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

/**
 * Builds select list options for times of day.
 */
trait TimeOptionsTrait {

  /**
   * Returns times from 00:00, keyed by HH:MM.
   */
  protected function timeOptions(int $step): array {
    $options = [];
    for ($minutes = 0; $minutes < 1440; $minutes += $step) {
      $time = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
      $options[$time] = $time;
    }
    return $options;
  }

}
