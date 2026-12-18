<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Enum\TaskType;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\PlanningService;
use Drupal\avichal\Service\TaskService;
use Drupal\avichal\Service\UserPreferencesService;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Adds or edits a task.
 *
 * The optional ?goal= and ?date= in the URL fill in the form for a new task.
 */
class TaskForm extends FormBase {

  use TimeOptionsTrait;

  public function __construct(
    protected TaskService $taskService,
    protected GoalService $goalService,
    protected PlanningService $planningService,
    protected UserPreferencesService $preferences,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_task_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $task = NULL): array {
    $uid = (int) $this->currentUser()->id();
    $row = NULL;
    if ($task !== NULL) {
      $row = $this->taskService->getTask($task, $uid) ?? throw new NotFoundHttpException();
    }
    $form_state->set('task_id', $task);

    // Goals the user can plan for, and their milestones.
    $goals = [];
    $milestones = [];
    foreach ($this->goalService->getGoals($uid) as $id => $goal) {
      $is_open = in_array($goal->status, [GoalStatus::Active->value, GoalStatus::Draft->value], TRUE);
      if (!$is_open && $id !== ($row->goal_id ?? NULL)) {
        continue;
      }
      $goals[$id] = $goal->title;
      foreach ($this->goalService->getMilestones($id, $uid) as $milestone) {
        // The goal ID keeps two goals with the same title apart.
        $milestones["$goal->title ($id)"][$milestone->id] = $milestone->title;
      }
    }
    if (!$goals) {
      $form['empty'] = [
        '#markup' => '<p>' . $this->t('A task belongs to a goal. <a href=":url">Add a goal first.</a>', [
          ':url' => Url::fromRoute('avichal.goal_add')->toString(),
        ]) . '</p>',
      ];
      return $form;
    }

    $query = $this->getRequest()->query;
    $goal_default = $row->goal_id ?? (int) $query->getString('goal');
    $date_default = $query->getString('date');
    $date_default = CalendarDate::isValid($date_default) ? $date_default : $this->preferences->getToday($uid);

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('What will you do?'),
      '#description' => $this->t('One thing you can finish in a single sitting.'),
      '#default_value' => $row->title ?? '',
      '#maxlength' => 255,
      '#required' => TRUE,
    ];
    $form['goal_id'] = [
      '#type' => 'select',
      '#title' => $this->t('Goal'),
      '#options' => $goals,
      '#default_value' => isset($goals[$goal_default]) ? $goal_default : array_key_first($goals),
      '#required' => TRUE,
    ];
    if ($milestones) {
      $form['milestone_id'] = [
        '#type' => 'select',
        '#title' => $this->t('Milestone'),
        '#options' => $milestones,
        '#empty_option' => $this->t('- None -'),
        '#empty_value' => '',
        '#default_value' => $row->milestone_id ?? '',
      ];
    }
    $form['scheduled_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Day'),
      '#description' => $this->t('Leave empty to plan it later.'),
      '#default_value' => $row ? $row->scheduled_date ?? '' : $date_default,
    ];
    $form['scheduled_time'] = [
      '#type' => 'select',
      '#title' => $this->t('Start time'),
      '#options' => $this->timeOptions(15),
      '#empty_option' => $this->t('- Any time -'),
      '#empty_value' => '',
      '#default_value' => $row->scheduled_time ?? '',
    ];
    $form['reminder'] = [
      '#type' => 'select',
      '#title' => $this->t('Reminder'),
      '#options' => [
        0 => $this->t('At the start time'),
        10 => $this->t('10 minutes before'),
        30 => $this->t('30 minutes before'),
        60 => $this->t('1 hour before'),
      ],
      '#empty_option' => $this->t('- No reminder -'),
      '#empty_value' => '',
      '#default_value' => $row ? $this->taskService->getReminderLead($row, $uid) ?? '' : '',
    ];
    $form['estimated_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('How many minutes will it take?'),
      '#default_value' => $row->estimated_minutes ?? 30,
      '#min' => 5,
      '#max' => 480,
      '#required' => TRUE,
    ];
    $form['task_type'] = [
      '#type' => 'select',
      '#title' => $this->t('Kind of task'),
      '#options' => TaskType::options(),
      '#default_value' => $row->task_type ?? TaskType::Learn->value,
      '#required' => TRUE,
    ];
    $form['priority'] = [
      '#type' => 'select',
      '#title' => $this->t('Importance'),
      '#options' => [
        1 => $this->t('High'),
        2 => $this->t('Normal'),
        3 => $this->t('Low'),
      ],
      '#default_value' => $row->priority ?? 2,
      '#required' => TRUE,
    ];
    $form['evidence_required'] = [
      '#type' => 'checkbox',
      '#title' => $this->t('Ask me for evidence before this task is done'),
      '#description' => $this->t('You then write what you did. You can add a link or a file.'),
      '#default_value' => $row->evidence_required ?? 0,
    ];
    $form['instructions'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Notes'),
      '#default_value' => $row->instructions ?? '',
      '#rows' => 3,
      '#maxlength' => 5000,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save task'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => $row ? Url::fromRoute('avichal.task', ['task' => $task]) : Url::fromRoute('avichal.today'),
    ];
    $form['#attributes']['class'][] = 'avichal-form';
    $form['#attached']['library'][] = 'avichal/base';
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (!isset($form['title'])) {
      return;
    }
    $uid = (int) $this->currentUser()->id();
    $date = (string) $form_state->getValue('scheduled_date');
    if ($date !== '' && !CalendarDate::isValid($date)) {
      $form_state->setErrorByName('scheduled_date', $this->t('Enter a valid date.'));
      return;
    }

    $milestone_id = (int) $form_state->getValue('milestone_id');
    if ($milestone_id && !$this->goalService->getMilestone($milestone_id, (int) $form_state->getValue('goal_id'), $uid)) {
      $form_state->setErrorByName('milestone_id', $this->t('This milestone belongs to a different goal.'));
    }

    $values = $this->taskValues($form_state);
    if ($values['reminder_lead'] === NULL) {
      return;
    }
    if (!$values['scheduled_date'] || !$values['scheduled_time']) {
      $form_state->setErrorByName('reminder', $this->t('A reminder needs a day and a start time.'));
      return;
    }
    $task_id = $form_state->get('task_id');
    $old = $task_id ? $this->taskService->getTask($task_id, $uid)->reminder_at ?? NULL : NULL;
    $new = $this->taskService->reminderTime($uid, $values);
    // Other changes to a task stay possible after its reminder.
    if ($new <= $this->time->getRequestTime() && $new !== ($old === NULL ? NULL : (int) $old)) {
      $form_state->setErrorByName('reminder', $this->t('The time for this reminder has already passed.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $values = $this->taskValues($form_state);
    $task_id = $form_state->get('task_id');
    $saved = $task_id === NULL
      ? $this->taskService->createTask($uid, $values) !== NULL
      : $this->taskService->updateTask((int) $task_id, $uid, $values);
    if (!$saved) {
      $this->messenger()->addError($this->t('The task could not be saved. Please try again.'));
      return;
    }
    $this->messenger()->addStatus($this->t('The task is saved.'));

    $reminder = $this->taskService->reminderTime($uid, $values);
    if ($reminder !== NULL && $this->preferences->isQuietTime($uid, $reminder)) {
      $this->messenger()->addWarning($this->t('This reminder falls in your quiet hours, so it will not be sent.'));
    }
    $date = $values['scheduled_date'];
    if ($date !== NULL && $date >= $this->preferences->getToday($uid)) {
      $workload = $this->planningService->getWorkload($uid, $date);
      if ($workload['level'] === 'over') {
        $this->messenger()->addWarning($this->t('You have now planned @planned minutes on @date and have @available. Consider moving something to another day.', [
          '@planned' => $workload['planned'],
          '@available' => $workload['available'],
          '@date' => CalendarDate::display($date),
        ]));
      }
    }

    if ($date === $this->preferences->getToday($uid)) {
      $form_state->setRedirect('avichal.today');
    }
    else {
      $form_state->setRedirect('avichal.week', $date ? ['date' => $date] : []);
    }
  }

  /**
   * Turns submitted values into the values TaskService expects.
   */
  protected function taskValues(FormStateInterface $form_state): array {
    $optional = fn (string $key): ?string => trim((string) $form_state->getValue($key)) ?: NULL;
    // "0" means at the start time, so it must not be treated as empty.
    $reminder = (string) $form_state->getValue('reminder');
    return [
      'goal_id' => (int) $form_state->getValue('goal_id'),
      'milestone_id' => (int) $form_state->getValue('milestone_id') ?: NULL,
      'title' => trim((string) $form_state->getValue('title')),
      'instructions' => $optional('instructions'),
      'task_type' => $form_state->getValue('task_type'),
      'scheduled_date' => $optional('scheduled_date'),
      'scheduled_time' => $optional('scheduled_time'),
      'estimated_minutes' => (int) $form_state->getValue('estimated_minutes'),
      'priority' => (int) $form_state->getValue('priority'),
      'evidence_required' => (int) $form_state->getValue('evidence_required'),
      'reminder_lead' => $reminder === '' ? NULL : (int) $reminder,
    ];
  }

}
