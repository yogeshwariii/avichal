<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\MilestoneStatus;
use Drupal\avichal\Service\GoalService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Adds or edits a milestone.
 */
class MilestoneForm extends FormBase {

  use DateInputTrait;

  public function __construct(
    protected GoalService $goalService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_milestone_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL, ?int $milestone = NULL): array {
    $uid = (int) $this->currentUser()->id();
    $row = NULL;
    if ($milestone !== NULL) {
      $row = $this->goalService->getMilestone($milestone, (int) $goal, $uid) ?? throw new NotFoundHttpException();
    }
    $form_state->set('goal_id', $goal);
    $form_state->set('milestone_id', $milestone);

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Milestone'),
      '#description' => $this->t('One clear step towards your goal.'),
      '#default_value' => $row->title ?? '',
      '#maxlength' => 255,
      '#required' => TRUE,
    ];
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Details'),
      '#default_value' => $row->description ?? '',
      '#rows' => 3,
      '#maxlength' => 5000,
    ];
    $form['success_criteria'] = [
      '#type' => 'textarea',
      '#title' => $this->t('How will you know it is done?'),
      '#default_value' => $row->success_criteria ?? '',
      '#rows' => 3,
      '#maxlength' => 5000,
    ];
    $form['start_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Start date'),
      '#default_value' => $row->start_date ?? '',
    ];
    $form['target_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Target date'),
      '#default_value' => $row->target_date ?? '',
    ];
    $form['status'] = [
      '#type' => 'select',
      '#title' => $this->t('Status'),
      '#options' => MilestoneStatus::options(),
      '#default_value' => $row->status ?? MilestoneStatus::Pending->value,
      '#required' => TRUE,
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('avichal.goal', ['goal' => $goal]),
    ];
    $form['#attributes']['class'][] = 'avichal-form';
    $form['#attached']['library'][] = 'avichal/base';
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $this->validateDates($form_state);
    $goal = $this->goalService->getGoal((int) $form_state->get('goal_id'), (int) $this->currentUser()->id());
    $target = (string) $form_state->getValue('target_date');
    if ($goal?->target_date && $target > $goal->target_date) {
      $form_state->setErrorByName('target_date', $this->t('This is after the target date of your goal (@date). Choose an earlier date, or change the goal first.', ['@date' => CalendarDate::display($goal->target_date)]));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $goal_id = (int) $form_state->get('goal_id');
    $milestone_id = $form_state->get('milestone_id');
    $values = $this->cleanValues($form_state, [
      'title',
      'description',
      'success_criteria',
      'start_date',
      'target_date',
      'status',
    ]);

    $saved = $milestone_id === NULL
      ? $this->goalService->createMilestone($goal_id, $uid, $values) !== NULL
      : $this->goalService->updateMilestone((int) $milestone_id, $goal_id, $uid, $values);
    if ($saved) {
      $this->messenger()->addStatus($this->t('The milestone is saved.'));
    }
    $form_state->setRedirect('avichal.goal', ['goal' => $goal_id]);
  }

}
