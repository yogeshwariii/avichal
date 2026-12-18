<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\CalendarDate;
use Drupal\Core\Form\FormStateInterface;

/**
 * Validates date inputs, because browsers can be bypassed.
 */
trait DateInputTrait {

  /**
   * Checks that both dates are real and in the right order.
   */
  protected function validateDates(FormStateInterface $form_state): void {
    foreach (['start_date', 'target_date'] as $key) {
      $value = (string) $form_state->getValue($key);
      if ($value !== '' && !CalendarDate::isValid($value)) {
        $form_state->setErrorByName($key, $this->t('Enter a valid date.'));
        return;
      }
    }
    $start = (string) $form_state->getValue('start_date');
    $target = (string) $form_state->getValue('target_date');
    if ($start !== '' && $target !== '' && $target < $start) {
      $form_state->setErrorByName('target_date', $this->t('The target date must be on or after the start date.'));
    }
  }

  /**
   * Returns submitted values with empty optional fields as NULL.
   */
  protected function cleanValues(FormStateInterface $form_state, array $keys): array {
    $values = [];
    foreach ($keys as $key) {
      $value = $form_state->getValue($key);
      $value = is_string($value) ? trim($value) : $value;
      $values[$key] = $value === '' ? NULL : $value;
    }
    return $values;
  }

}
