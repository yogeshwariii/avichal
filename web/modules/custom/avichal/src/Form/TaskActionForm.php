<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Enum\TaskStatus;
use Drupal\avichal\Service\TaskService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * The check-in buttons of one task.
 *
 * A page can show many of these forms, so the form ID contains the task ID.
 * Call setTask() before building the form.
 */
class TaskActionForm extends FormBase {

  /**
   * The task.
   */
  protected object $task;

  /**
   * Whether the user can choose the length of the focus session.
   */
  protected bool $chooseMinutes = FALSE;

  public function __construct(
    protected TaskService $taskService,
  ) {}

  /**
   * Sets the task this form is for.
   */
  public function setTask(object $task, bool $choose_minutes = FALSE): void {
    $this->task = $task;
    $this->chooseMinutes = $choose_minutes;
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_task_action_form_' . $this->task->id;
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $running = $this->taskService->getRunningSession((int) $this->currentUser()->id());
    $is_running = $running && $running->task_id === $this->task->id;
    $status = TaskStatus::from($this->task->status);

    $buttons = [];
    if ($is_running) {
      $buttons['pause'] = $this->t('Pause');
    }
    elseif ($status->isOpen()) {
      $buttons['start'] = $status === TaskStatus::InProgress ? $this->t('Resume') : $this->t('Start');
    }
    if ($status->isOpen()) {
      $buttons['complete'] = $this->t('Mark as done');
    }
    if ($status === TaskStatus::Missed) {
      $buttons['today'] = $this->t('Plan for today');
    }
    if ($status->isOpen() && !$is_running) {
      $buttons['skip'] = $this->t('Skip');
    }
    if (!$status->isOpen()) {
      $buttons['today'] = $this->t('Reopen for today');
    }

    if ($this->chooseMinutes && isset($buttons['start'])) {
      $form['minutes'] = [
        '#type' => 'select',
        '#title' => $this->t('Focus time'),
        '#options' => [
          15 => $this->t('15 minutes'),
          25 => $this->t('25 minutes'),
          45 => $this->t('45 minutes'),
          60 => $this->t('60 minutes'),
        ],
        '#default_value' => TaskService::DEFAULT_FOCUS_MINUTES,
      ];
    }
    $form['actions'] = ['#type' => 'actions'];
    foreach ($buttons as $action => $label) {
      $form['actions'][$action] = [
        '#type' => 'submit',
        '#name' => $action,
        '#value' => $label,
        '#avichal_action' => $action,
        // Screen readers hear which task the button belongs to.
        '#attributes' => ['aria-label' => "$label: " . $this->task->title],
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $id = (int) $this->task->id;
    $action = $form_state->getTriggeringElement()['#avichal_action'];
    // If the clicked button no longer exists, because the page was old, Drupal
    // falls back to the first button. Do nothing instead of the wrong thing.
    if (!isset($form_state->getUserInput()[$action])) {
      $this->messenger()->addWarning($this->t('This task has changed in the meantime. Please check it and try again.'));
      return;
    }
    switch ($action) {
      case 'start':
        $minutes = (int) ($form_state->getValue('minutes') ?: TaskService::DEFAULT_FOCUS_MINUTES);
        if ($this->taskService->startTask($id, $uid, $minutes)) {
          $form_state->setRedirect('avichal.task', ['task' => $id]);
        }
        break;

      case 'pause':
        if ($this->taskService->pauseTask($id, $uid)) {
          $this->messenger()->addStatus($this->t('Paused. Your time is saved.'));
        }
        break;

      case 'complete':
        $task = $this->taskService->getTask($id, $uid);
        if ($task && $this->taskService->needsEvidence($task)) {
          $this->messenger()->addStatus($this->t('You asked to add evidence for this task. Write what you did, then it is done.'));
          $form_state->setRedirect('avichal.report_add', ['task' => $id]);
        }
        elseif ($this->taskService->completeTask($id, $uid)) {
          $this->messenger()->addStatus($this->t('Done: %title. Good work.', ['%title' => $this->task->title]));
          $form_state->setRedirect('avichal.today');
        }
        break;

      case 'skip':
        if ($this->taskService->skipTask($id, $uid)) {
          $this->messenger()->addStatus($this->t('Skipped: %title.', ['%title' => $this->task->title]));
        }
        break;

      case 'today':
        if ($this->taskService->planForToday($id, $uid)) {
          $this->messenger()->addStatus($this->t('%title is planned for today.', ['%title' => $this->task->title]));
        }
        break;
    }
  }

}
