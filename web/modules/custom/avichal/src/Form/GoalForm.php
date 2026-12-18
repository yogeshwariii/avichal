<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Enum\SkillLevel;
use Drupal\avichal\Service\GoalService;
use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Adds or edits a goal.
 */
class GoalForm extends FormBase {

  use DateInputTrait;

  public function __construct(
    protected GoalService $goalService,
    protected DateFormatterInterface $dateFormatter,
    protected TimeInterface $time,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_goal_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL): array {
    $row = NULL;
    if ($goal !== NULL) {
      $row = $this->goalService->getGoal($goal, (int) $this->currentUser()->id()) ?? throw new NotFoundHttpException();
    }
    $form_state->set('goal_id', $goal);

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('What do you want to achieve?'),
      '#description' => $this->t('For example: Learn Python well enough to build a small web app.'),
      '#default_value' => $row->title ?? '',
      '#maxlength' => 255,
      '#required' => TRUE,
    ];
    $form['description'] = [
      '#type' => 'textarea',
      '#title' => $this->t('What does success look like?'),
      '#default_value' => $row->description ?? '',
      '#rows' => 3,
      '#maxlength' => 5000,
    ];
    $form['motivation'] = [
      '#type' => 'textarea',
      '#title' => $this->t('Why does this matter to you?'),
      '#description' => $this->t('You will see this again on days when it is hard to continue.'),
      '#default_value' => $row->motivation ?? '',
      '#rows' => 3,
      '#maxlength' => 5000,
    ];
    $form['current_level'] = [
      '#type' => 'select',
      '#title' => $this->t('Your level today'),
      '#options' => SkillLevel::options(),
      '#default_value' => $row->current_level ?? SkillLevel::Beginner->value,
      '#required' => TRUE,
    ];
    $form['weekly_minutes'] = [
      '#type' => 'number',
      '#title' => $this->t('Minutes per week for this goal'),
      '#description' => $this->t('A small amount you can keep up is better than a large amount you cannot.'),
      '#default_value' => $row->weekly_minutes ?? 180,
      '#min' => 10,
      '#max' => 6000,
      '#required' => TRUE,
    ];
    $form['start_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Start date'),
      // Drupal formats dates in the timezone of the current user.
      '#default_value' => $row->start_date ?? $this->dateFormatter->format($this->time->getRequestTime(), 'custom', 'Y-m-d'),
      '#required' => TRUE,
    ];
    $form['target_date'] = [
      '#type' => 'date',
      '#title' => $this->t('Target date'),
      '#description' => $this->t('Optional. You can change it later.'),
      '#default_value' => $row->target_date ?? '',
    ];

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $row ? $this->t('Save') : $this->t('Save and start'),
      '#button_type' => 'primary',
    ];
    if (!$row) {
      $form['actions']['draft'] = [
        '#type' => 'submit',
        '#value' => $this->t('Save as draft'),
        '#avichal_draft' => TRUE,
      ];
    }
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => $row ? Url::fromRoute('avichal.goal', ['goal' => $goal]) : Url::fromRoute('avichal.goals'),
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
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $goal_id = $form_state->get('goal_id');
    $values = $this->cleanValues($form_state, [
      'title',
      'description',
      'motivation',
      'current_level',
      'weekly_minutes',
      'start_date',
      'target_date',
    ]);

    if ($goal_id === NULL) {
      $is_draft = !empty($form_state->getTriggeringElement()['#avichal_draft']);
      $goal_id = $this->goalService->createGoal($uid, $values, $is_draft ? GoalStatus::Draft : GoalStatus::Active);
      $this->messenger()->addStatus($this->t('Your goal is saved. Next, break it into a few milestones.'));
    }
    elseif ($this->goalService->updateGoal($goal_id, $uid, $values)) {
      $this->messenger()->addStatus($this->t('Your changes are saved.'));
    }
    $form_state->setRedirect('avichal.goal', ['goal' => $goal_id]);
  }

}
