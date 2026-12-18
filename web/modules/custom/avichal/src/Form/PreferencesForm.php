<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Service\NotificationService;
use Drupal\avichal\Service\TaskService;
use Drupal\avichal\Service\UserPreferencesService;
use Drupal\Core\Datetime\TimeZoneFormHelper;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleExtensionList;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\user\UserInterface;

/**
 * Lets a user set when and how much they can work.
 */
class PreferencesForm extends FormBase {

  use TimeOptionsTrait;

  public function __construct(
    protected EntityTypeManagerInterface $entityTypeManager,
    protected TaskService $taskService,
    protected NotificationService $notificationService,
    protected UserPreferencesService $preferences,
    protected ModuleExtensionList $moduleList,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_preferences_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $user = $this->loadUser();
    $defaults = $this->config('avichal.settings');

    $form['timezone'] = [
      '#type' => 'select',
      '#title' => $this->t('Timezone'),
      '#options' => TimeZoneFormHelper::getOptionsListByRegion(),
      '#default_value' => $user->getTimeZone() ?: date_default_timezone_get(),
      '#required' => TRUE,
    ];
    $form['weekday_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Minutes available on a weekday'),
      '#default_value' => $user->get('field_avichal_weekday_minutes')->value ?? $defaults->get('default_weekday_minutes'),
      '#min' => 0,
      '#max' => 960,
      '#required' => TRUE,
    ];
    $form['weekend_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Minutes available on a weekend day'),
      '#default_value' => $user->get('field_avichal_weekend_minutes')->value ?? $defaults->get('default_weekend_minutes'),
      '#min' => 0,
      '#max' => 960,
      '#required' => TRUE,
    ];
    $form['start_time'] = $this->timeSelect($this->t('Preferred start time'), $user, 'field_avichal_start_time');

    $form['quiet'] = [
      '#type' => 'fieldset',
      '#title' => $this->t('Quiet hours'),
      '#description' => $this->t('You will not receive reminders between these times. They may pass midnight.'),
    ];
    $form['quiet']['quiet_start'] = $this->timeSelect($this->t('From'), $user, 'field_avichal_quiet_start');
    $form['quiet']['quiet_end'] = $this->timeSelect($this->t('Until'), $user, 'field_avichal_quiet_end');

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save preferences'),
      '#button_type' => 'primary',
    ];
    $form['push'] = $this->buildPushSection();
    $form['#attributes']['class'][] = 'avichal-form';
    $form['#attached']['library'][] = 'avichal/base';
    // The form shows values from the account, so it must follow its changes.
    $form['#cache'] = [
      'contexts' => ['user'],
      'tags' => array_merge($user->getCacheTags(), $defaults->getCacheTags()),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $start = $form_state->getValue('quiet_start');
    $end = $form_state->getValue('quiet_end');
    if (($start === '') !== ($end === '')) {
      $form_state->setErrorByName($start === '' ? 'quiet_start' : 'quiet_end', $this->t('Choose both quiet hours, or neither.'));
    }
    elseif ($start !== '' && $start === $end) {
      $form_state->setErrorByName('quiet_end', $this->t('Quiet hours must start and end at different times.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $user = $this->loadUser();
    $uid = (int) $user->id();
    $old_timezone = $this->preferences->getTimezone($uid);
    $user->set('timezone', $form_state->getValue('timezone'));
    foreach (['weekday_minutes', 'weekend_minutes', 'start_time', 'quiet_start', 'quiet_end'] as $key) {
      $value = $form_state->getValue($key);
      $user->set("field_avichal_$key", $value === '' ? NULL : $value);
    }
    $user->save();
    $new_timezone = $this->preferences->getTimezone($uid);
    if ($new_timezone->getName() !== $old_timezone->getName()) {
      $this->taskService->shiftReminders($uid, $old_timezone, $new_timezone);
    }
    $this->messenger()->addStatus($this->t('Your preferences are saved.'));
  }

  /**
   * Builds the buttons that turn on reminders in this browser.
   *
   * JavaScript shows the buttons that fit the state of the browser.
   */
  protected function buildPushSection(): array {
    $section = [
      '#type' => 'fieldset',
      '#title' => $this->t('Reminders in this browser'),
    ];
    $public_key = $this->notificationService->getPublicKey();
    if (!$public_key) {
      $section['text'] = ['#markup' => '<p>' . $this->t('Reminders are not set up on this site yet.') . '</p>'];
      return $section;
    }
    $section['content'] = [
      '#theme' => 'avichal_push',
      '#attached' => [
        'library' => ['avichal/push'],
        'drupalSettings' => [
          'avichalPush' => [
            'publicKey' => $public_key,
            'worker' => base_path() . $this->moduleList->getPath('avichal') . '/js/avichal-sw.js',
            'tokenUrl' => Url::fromRoute('system.csrftoken')->toString(),
            'subscribeUrl' => Url::fromRoute('avichal.push_subscribe')->toString(),
            'unsubscribeUrl' => Url::fromRoute('avichal.push_unsubscribe')->toString(),
            'testUrl' => Url::fromRoute('avichal.push_test')->toString(),
          ],
        ],
      ],
    ];
    return $section;
  }

  /**
   * Loads the account of the current user.
   */
  protected function loadUser(): UserInterface {
    $user = $this->entityTypeManager->getStorage('user')->load($this->currentUser()->id());
    assert($user instanceof UserInterface);
    return $user;
  }

  /**
   * Builds an optional select list of times in half-hour steps.
   */
  protected function timeSelect(string|\Stringable $title, UserInterface $user, string $field): array {
    return [
      '#type' => 'select',
      '#title' => $title,
      '#options' => $this->timeOptions(30),
      '#empty_option' => $this->t('- Not set -'),
      '#empty_value' => '',
      '#default_value' => $user->get($field)->value ?? '',
    ];
  }

}
