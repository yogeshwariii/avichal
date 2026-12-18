<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * Site-wide settings for Avichal AI.
 */
class SettingsForm extends ConfigFormBase {

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_settings_form';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['avichal.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $form['default_weekday_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Default minutes available on a weekday'),
      '#description' => $this->t('Used until a user saves their own preferences.'),
      '#config_target' => 'avichal.settings:default_weekday_minutes',
      '#min' => 0,
      '#max' => 960,
      '#required' => TRUE,
    ];
    $form['default_weekend_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Default minutes available on a weekend day'),
      '#config_target' => 'avichal.settings:default_weekend_minutes',
      '#min' => 0,
      '#max' => 960,
      '#required' => TRUE,
    ];
    $form['workload_percent'] = [
      '#type' => 'number',
      '#title' => $this->t('Comfortable workload'),
      '#description' => $this->t('A day is shown as full when more than this part of the available time is planned.'),
      '#field_suffix' => '%',
      '#config_target' => 'avichal.settings:workload_percent',
      '#min' => 10,
      '#max' => 100,
      '#required' => TRUE,
    ];
    $form['ai'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('AI mentor'),
    ];
    $form['ai']['ai_enabled'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Turn on the AI mentor'),
      '#description' => $this->t('Requests are sent to Anthropic, the company behind Claude, and cost money. They contain goals, tasks and learning texts, but never names, email addresses or user IDs. The API key must be set on the server first.'),
      '#config_target' => 'avichal.settings:ai_enabled',
    ];
    $form['ai']['ai_model'] = [
      '#type' => 'select',
      '#title' => $this->t('Claude model'),
      '#description' => $this->t('See the <a href=":url">current prices</a>.', [':url' => 'https://platform.claude.com/docs/en/about-claude/pricing']),
      '#options' => [
        'claude-opus-5-5' => $this->t('Claude Opus 5.5 (best answers)'),
        'claude-sonnet-5-5' => $this->t('Claude Sonnet 5.5 (cheaper)'),
        'claude-haiku-5-5' => $this->t('Claude Haiku 5.5 (cheapest, simpler answers)'),
      ],
      '#config_target' => 'avichal.settings:ai_model',
      '#required' => TRUE,
    ];
    $form['ai']['ai_daily_limit'] = [
      '#type' => 'number',
      '#title' => $this->t('Requests per user per day'),
      '#config_target' => 'avichal.settings:ai_daily_limit',
      '#min' => 1,
      '#max' => 200,
      '#required' => TRUE,
    ];
    return parent::buildForm($form, $form_state);
  }

}
