<?php

declare(strict_types=1);

namespace Drupal\Tests\avichal\Kernel;

use Drupal\Component\Datetime\Time;

/**
 * A clock that tests can set.
 */
class TestClock extends Time {

  /**
   * The current time as a Unix timestamp.
   */
  public int $now = 0;

  /**
   * {@inheritdoc}
   */
  public function getRequestTime() {
    return $this->now;
  }

  /**
   * {@inheritdoc}
   */
  public function getCurrentTime() {
    return $this->now;
  }

}
