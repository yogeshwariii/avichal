<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\RecoveryAction;
use Drupal\avichal\Service\RecoveryService;
use Drupal\avichal\Service\UserPreferencesService;
use Drupal\Component\Render\FormattableMarkup;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;

/**
 * Shows a smaller plan for missed tasks. Nothing changes until it is accepted.
 */
class RecoveryForm extends FormBase {

  public function __construct(
    protected RecoveryService $recoveryService,
    protected UserPreferencesService $preferences,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_recovery_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $suggestions = $this->recoveryService->suggest((int) $this->currentUser()->id());
    $form['#attributes']['class'] = ['avichal', 'avichal-form'];
    $form['#attached']['library'][] = 'avichal/base';
    $form['#cache']['max-age'] = 0;
    $back = [
      '#type' => 'link',
      '#title' => $this->t('Back to Today'),
      '#url' => Url::fromRoute('avichal.today'),
    ];
    if (!$suggestions) {
      $form['empty'] = ['#markup' => '<p>' . $this->t('There is nothing to sort out. No task was missed in the last seven days.') . '</p>'];
      $form['back'] = $back;
      return $form;
    }

    $form['intro'] = [
      '#markup' => '<p class="avichal-lead">' . $this->formatPlural(count($suggestions),
        '1 task did not happen as planned in the last seven days. Here is a smaller plan to start again.',
        '@count tasks did not happen as planned in the last seven days. Here is a smaller plan to start again.',
      ) . '</p><p>' . $this->t('Change anything you like. Nothing changes until you accept the plan.') . '</p>',
    ];
    $form['obstacle'] = [
      '#type' => 'select',
      '#title' => $this->t('What got in the way?'),
      '#description' => $this->t('Optional. You get one tip for it. Your answer is not saved.'),
      '#options' => [
        'too_much' => $this->t('I planned too much'),
        'too_hard' => $this->t('The tasks were too hard or unclear'),
        'forgot' => $this->t('I forgot'),
        'energy' => $this->t('I was tired or unwell'),
        'other' => $this->t('Something else came up'),
      ],
      '#empty_option' => $this->t('- No answer -'),
      '#empty_value' => '',
    ];
    $form['tasks'] = ['#tree' => TRUE];
    foreach ($suggestions as $id => $suggestion) {
      $form['tasks'][$id] = $this->buildTask((int) $id, $suggestion);
    }
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Accept this plan'),
      '#button_type' => 'primary',
    ];
    $form['actions']['back'] = $back;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $choices = $this->getChoices($form_state);
    $today = $this->preferences->getToday($uid);
    foreach ($choices as $id => $choice) {
      if ($choice['action'] === RecoveryAction::Plan && (!CalendarDate::isValid($choice['date']) || $choice['date'] < $today)) {
        $form_state->setErrorByName("tasks][$id][date", $this->t('Choose today or a later day.'));
      }
    }
    if ($form_state->hasAnyErrors()) {
      return;
    }
    $overfull = $this->recoveryService->getOverfullDays($uid, $choices);
    foreach ($choices as $id => $choice) {
      $day = $choice['action'] === RecoveryAction::Plan ? $overfull[$choice['date']] ?? NULL : NULL;
      if ($day) {
        $form_state->setErrorByName("tasks][$id][date", $this->t('@date would have @planned minutes of work, and you have @available. Choose another day or fewer minutes.', [
          '@date' => CalendarDate::display($choice['date']),
          '@planned' => $day['planned'],
          '@available' => $day['available'],
        ]));
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $choices = $this->getChoices($form_state);
    $changed = $this->recoveryService->apply((int) $this->currentUser()->id(), $choices);
    if ($changed < count($choices) || !$choices) {
      $this->messenger()->addWarning($this->t('Some tasks had changed in the meantime, so they stay as they are.'));
    }
    if ($changed) {
      $this->messenger()->addStatus($this->t('Your new plan is ready. One small step is enough to start again.'));
      $tip = $this->getTip((string) $form_state->getValue('obstacle'));
      if ($tip) {
        $this->messenger()->addStatus($tip);
      }
    }
    $form_state->setRedirect('avichal.today');
  }

  /**
   * Builds the choices for one task.
   */
  protected function buildTask(int $id, array $suggestion): array {
    $task = $suggestion['task'];
    // Day and length matter only when the task gets a new day.
    $is_plan = ['visible' => [":input[name=\"tasks[$id][action]\"]" => ['value' => RecoveryAction::Plan->value]]];
    return [
      '#type' => 'fieldset',
      // A fieldset would show HTML tags in a plain string as formatting.
      '#title' => new FormattableMarkup('@title', ['@title' => $task->title]),
      'facts' => [
        '#type' => 'html_tag',
        '#tag' => 'p',
        '#attributes' => ['class' => ['avichal-meta']],
        'text' => [
          '#plain_text' => $this->t('@goal · planned for @date · @count minutes', [
            '@goal' => $task->goal_title,
            '@date' => CalendarDate::display($task->scheduled_date),
            '@count' => $task->estimated_minutes,
          ]),
        ],
      ],
      'action' => [
        '#type' => 'radios',
        '#title' => $this->t('What now?'),
        '#description' => $this->getReason($suggestion),
        '#options' => RecoveryAction::options(),
        '#default_value' => $suggestion['action']->value,
        '#required' => TRUE,
      ],
      'date' => [
        '#type' => 'date',
        '#title' => $this->t('Day'),
        '#default_value' => $suggestion['date'],
        '#states' => $is_plan,
      ],
      'minutes' => [
        '#type' => 'number',
        '#title' => $this->t('Minutes'),
        '#default_value' => $suggestion['minutes'],
        '#min' => 5,
        '#max' => 480,
        '#required' => TRUE,
        '#states' => $is_plan,
      ],
    ];
  }

  /**
   * Explains a suggestion.
   */
  protected function getReason(array $suggestion): TranslatableMarkup {
    return match ($suggestion['reason']) {
      'unimportant' => $this->t('Suggested: let it go, because you marked it as less important.'),
      'postponed' => $this->t('Suggested: let it go for now, because it has already moved @count times.', [
        '@count' => $suggestion['task']->postponed_count,
      ]),
      'no_room' => $this->t('Suggested: choose a day later, because the next seven days have no room for it.'),
      'smaller' => $this->t('Suggested: do about half of it on a day with room. A smaller step is easier to start.'),
      default => $this->t('Suggested: do it on a day with room.'),
    };
  }

  /**
   * Returns one tip for what got in the way.
   */
  protected function getTip(string $obstacle): ?TranslatableMarkup {
    $preferences = [':url' => Url::fromRoute('avichal.preferences')->toString()];
    return match ($obstacle) {
      'too_much' => $this->t('Tip: check your free minutes in <a href=":url">Preferences</a>. A lower number gives you plans you can finish.', $preferences),
      'too_hard' => $this->t('Tip: rewrite the next task as one small action, such as “read one page”.'),
      'forgot' => $this->t('Tip: give the next task a start time and a reminder. You can turn on reminders in <a href=":url">Preferences</a>.', $preferences),
      'energy' => $this->t('Tip: rest counts too. Start with the shortest task when you feel better.'),
      'other' => $this->t('Tip: leave one day of the week free, so that surprises have a place.'),
      default => NULL,
    };
  }

  /**
   * Returns the submitted choices keyed by task ID.
   *
   * A task can become missed while the page is open. The user has not seen it
   * in the plan, so only tasks that the browser sent are included.
   */
  protected function getChoices(FormStateInterface $form_state): array {
    $sent = $form_state->getUserInput()['tasks'] ?? [];
    $choices = [];
    foreach ((array) $form_state->getValue('tasks') as $id => $values) {
      // Drupal adds an empty answer for every field the browser did not send.
      if (!isset($sent[$id]['action'])) {
        continue;
      }
      $choices[(int) $id] = [
        'action' => RecoveryAction::tryFrom((string) ($values['action'] ?? '')) ?? RecoveryAction::Later,
        'date' => (string) $values['date'],
        'minutes' => (int) $values['minutes'],
      ];
    }
    return $choices;
  }

}
