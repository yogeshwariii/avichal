<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\AiError;
use Drupal\avichal\Enum\AiStatus;
use Drupal\avichal\Enum\TaskType;
use Drupal\avichal\Service\AIService;
use Drupal\avichal\Service\GoalPlanService;
use Drupal\avichal\Service\GoalService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Asks the AI mentor for a plan and shows the draft for editing.
 *
 * The page has four states: ask, wait, problem and draft.
 */
class GoalPlanForm extends FormBase {

  public function __construct(
    protected GoalService $goalService,
    protected GoalPlanService $goalPlanService,
    protected AIService $aiService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_goal_plan_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL): array {
    $uid = (int) $this->currentUser()->id();
    $row = $this->goalService->getGoal((int) $goal, $uid) ?? throw new NotFoundHttpException();
    $form_state->set('goal_id', (int) $goal);
    $form['#attributes']['class'] = ['avichal', 'avichal-form'];
    $form['#attached']['library'][] = 'avichal/base';
    $form['#cache']['max-age'] = 0;
    $form['goal'] = $this->paragraph($this->t('Goal: @title', ['@title' => $row->title]), 'avichal-lead');

    $request = $this->goalPlanService->getLatest((int) $goal, $uid);
    $status = $request ? AiStatus::from($request->status) : NULL;
    if (!GoalPlanService::canPlan($row)) {
      $form['message'] = $this->paragraph($this->t('Resume this goal first. Then you can ask for a plan.'), 'avichal-notice');
    }
    elseif ($status === AiStatus::Ready) {
      // A finished draft can still be used after AI was turned off.
      $this->buildDraft($form, $request);
    }
    elseif (!$this->aiService->isEnabled()) {
      $form['message'] = $this->paragraph(AiError::Disabled->message(), 'avichal-notice');
    }
    elseif ($status === AiStatus::Queued || $status === AiStatus::Running) {
      $this->buildWaiting($form, $request);
    }
    else {
      if ($status === AiStatus::Failed) {
        $error = AiError::tryFrom((string) $request->error_code) ?? AiError::InvalidResult;
        $form['message'] = $this->paragraph($error->message(), 'avichal-notice');
      }
      $this->buildAsk($form, $uid);
    }
    $form['actions']['#type'] = 'actions';
    $form['actions']['back'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to the goal'),
      '#url' => Url::fromRoute('avichal.goal', ['goal' => $goal]),
      '#weight' => 10,
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if (($form_state->getTriggeringElement()['#name'] ?? '') !== 'save' || !isset($form['milestones'])) {
      return;
    }
    $goal = $this->goalService->getGoal($form_state->get('goal_id'), (int) $this->currentUser()->id());
    foreach (['milestones', 'tasks'] as $group) {
      foreach ($this->kept($form_state, $group) as $key => $item) {
        if (trim((string) $item['title']) === '') {
          $form_state->setErrorByName("$group][$key][title", $this->t('Enter a title, or remove the check mark.'));
        }
        $date = (string) ($item['target_date'] ?? '');
        if ($date !== '' && !CalendarDate::isValid($date)) {
          $form_state->setErrorByName("$group][$key][target_date", $this->t('Enter a valid date.'));
        }
        elseif ($goal?->target_date && $date > $goal->target_date) {
          $form_state->setErrorByName("$group][$key][target_date", $this->t('This is after the target date of your goal (@date).', [
            '@date' => CalendarDate::display($goal->target_date),
          ]));
        }
      }
    }
    if (!$this->kept($form_state, 'milestones') && !$this->kept($form_state, 'tasks')) {
      $form_state->setErrorByName('milestones', $this->t('Choose at least one milestone or task.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $goal_id = $form_state->get('goal_id');
    $action = $form_state->getTriggeringElement()['#name'] ?? '';
    // On an old page, the clicked button may no longer exist, and Drupal falls
    // back to the first one. The draft may also be a different one by now.
    $input = $form_state->getUserInput();
    $latest = $this->goalPlanService->getLatest($goal_id, $uid);
    if (!isset($input[$action]) || (int) ($input['request_id'] ?? 0) !== (int) ($latest->id ?? 0)) {
      $this->messenger()->addWarning($this->t('This page has changed in the meantime. Please check it and try again.'));
      return;
    }

    if ($action === 'ask') {
      $result = $this->goalPlanService->request($goal_id, $uid);
      if ($result instanceof AiError) {
        $this->messenger()->addWarning($result->message());
      }
    }
    elseif ($action === 'discard') {
      $this->aiService->discard((int) $latest->id, $uid);
      $this->messenger()->addStatus($this->t('The suggestion is removed. Your goal has not changed.'));
    }
    elseif ($action === 'save') {
      $this->saveDraft($form_state, (int) $latest->id, $goal_id, $uid);
    }
  }

  /**
   * Adds the button that asks for a plan.
   */
  protected function buildAsk(array &$form, int $uid): void {
    $remaining = $this->aiService->getRemaining($uid);
    $form['intro'] = $this->paragraph($this->t('The AI mentor can suggest milestones and the first small tasks. You can change everything, and nothing is added until you accept it.'));
    $form['privacy'] = $this->paragraph($this->t('Sent to the AI service: the goal, what success looks like, your level, your available time and the titles of your milestones. Your name, email address and your reason for this goal are not sent.'), 'avichal-meta');
    $form['remaining'] = $this->paragraph($this->formatPlural($remaining, 'You have 1 AI request left today.', 'You have @count AI requests left today.'), 'avichal-meta');
    $form['request_id'] = [
      '#type' => 'hidden',
      '#default_value' => $this->goalPlanService->getLatest((int) $this->getRouteMatch()->getRawParameter('goal'), $uid)->id ?? 0,
    ];
    if ($remaining) {
      $form['actions']['ask'] = [
        '#type' => 'submit',
        '#name' => 'ask',
        '#value' => $this->t('Suggest a plan'),
        '#button_type' => 'primary',
      ];
    }
  }

  /**
   * Adds the message for a request that is not finished.
   */
  protected function buildWaiting(array &$form, object $request): void {
    $form['waiting'] = [
      '#type' => 'container',
      '#attributes' => [
        'class' => ['avichal-notice'],
        'role' => 'status',
        'data-avichal-ai-status' => Url::fromRoute('avichal.ai_status', ['request_id' => $request->id])->toString(),
      ],
      'text' => $this->paragraph($this->t('Your mentor is preparing a plan. This usually takes one to three minutes. The page updates by itself, and you can also come back later.')),
    ];
    $form['#attached']['library'][] = 'avichal/ai';
  }

  /**
   * Adds the draft as editable fields.
   */
  protected function buildDraft(array &$form, object $request): void {
    $draft = $request->result;
    $form['#tree'] = TRUE;
    $form['request_id'] = ['#type' => 'hidden', '#default_value' => $request->id];
    $form['intro'] = $this->paragraph($this->t('This is a suggestion from AI and can contain mistakes. Change what you like and remove the check mark from what you do not need.'), 'avichal-notice');
    if ($draft['note'] !== '') {
      $form['note'] = $this->paragraph($draft['note'], 'avichal-text');
    }

    $form['milestones'] = $this->group($this->t('Milestones'));
    foreach ($draft['milestones'] as $key => $milestone) {
      $form['milestones'][$key] = $this->item($this->t('Milestone @number', ['@number' => $key + 1]), $milestone['title']) + [
        'description' => $this->textarea($this->t('Details'), $milestone['description']),
        'success_criteria' => $this->textarea($this->t('How will you know it is done?'), $milestone['success_criteria']),
        'target_date' => [
          '#type' => 'date',
          '#title' => $this->t('Target date'),
          '#default_value' => $milestone['target_date'],
        ],
      ];
    }
    if ($draft['tasks']) {
      $form['tasks'] = $this->group($this->t('First tasks'));
      $form['tasks']['help'] = $this->paragraph($this->t('These belong to the first milestone. They have no day yet, so you can plan them when it suits you.'));
      foreach ($draft['tasks'] as $key => $task) {
        $form['tasks'][$key] = $this->item($this->t('Task @number', ['@number' => $key + 1]), $task['title']) + [
          'instructions' => $this->textarea($this->t('Notes'), $task['instructions']),
          'estimated_minutes' => [
            '#type' => 'number',
            '#title' => $this->t('Minutes'),
            '#default_value' => $task['estimated_minutes'],
            '#min' => 5,
            '#max' => 480,
            '#required' => TRUE,
          ],
          'task_type' => [
            '#type' => 'select',
            '#title' => $this->t('Kind of task'),
            '#options' => TaskType::options(),
            '#default_value' => $task['task_type'],
            '#required' => TRUE,
          ],
        ];
      }
    }
    $form['actions']['save'] = [
      '#type' => 'submit',
      '#name' => 'save',
      '#value' => $this->t('Add to my goal'),
      '#button_type' => 'primary',
    ];
    $form['actions']['discard'] = [
      '#type' => 'submit',
      '#name' => 'discard',
      '#value' => $this->t('Remove suggestion'),
      '#limit_validation_errors' => [['request_id']],
      '#submit' => ['::submitForm'],
    ];
  }

  /**
   * Saves the parts the user kept.
   */
  protected function saveDraft(FormStateInterface $form_state, int $request_id, int $goal_id, int $uid): void {
    $optional = fn (mixed $value): ?string => trim((string) $value) ?: NULL;
    $milestones = array_map(fn (array $item): array => [
      'title' => trim($item['title']),
      'description' => $optional($item['description']),
      'success_criteria' => $optional($item['success_criteria']),
      'target_date' => $optional($item['target_date']),
    ], $this->kept($form_state, 'milestones'));
    $tasks = array_map(fn (array $item): array => [
      'title' => trim($item['title']),
      'instructions' => $optional($item['instructions']),
      'task_type' => $item['task_type'],
      'estimated_minutes' => (int) $item['estimated_minutes'],
    ], $this->kept($form_state, 'tasks'));

    if (!$this->goalPlanService->save($request_id, $goal_id, $uid, $milestones, $tasks, isset($milestones[0]) ? 0 : NULL)) {
      $this->messenger()->addWarning($this->t('This suggestion was already used or removed.'));
      return;
    }
    $this->messenger()->addStatus($this->t('Your plan is saved. Choose a day for the first task when you are ready.'));
    $form_state->setRedirect('avichal.goal', ['goal' => $goal_id]);
  }

  /**
   * Returns the submitted milestones or tasks with a check mark.
   */
  protected function kept(FormStateInterface $form_state, string $group): array {
    return array_filter(
      (array) $form_state->getValue($group),
      fn (mixed $item): bool => is_array($item) && !empty($item['keep']),
    );
  }

  /**
   * Builds a titled group of items.
   */
  protected function group(TranslatableMarkup $title): array {
    return [
      '#type' => 'container',
      '#attributes' => ['class' => ['avichal-section']],
      'title' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $title],
    ];
  }

  /**
   * Builds one item with its check mark and title.
   */
  protected function item(TranslatableMarkup $label, string $title): array {
    return [
      '#type' => 'fieldset',
      '#title' => $label,
      'keep' => [
        '#type' => 'checkbox',
        '#title' => $this->t('Add this'),
        '#default_value' => TRUE,
      ],
      'title' => [
        '#type' => 'textfield',
        '#title' => $this->t('Title'),
        '#default_value' => $title,
        '#maxlength' => 255,
      ],
    ];
  }

  /**
   * Builds a text field with several lines.
   */
  protected function textarea(TranslatableMarkup $title, string $value): array {
    return [
      '#type' => 'textarea',
      '#title' => $title,
      '#default_value' => $value,
      '#rows' => 2,
      '#maxlength' => 5000,
    ];
  }

  /**
   * Builds a paragraph. Plain strings are escaped.
   */
  protected function paragraph(string|TranslatableMarkup $text, string $class = ''): array {
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => $class ? ['class' => [$class]] : [],
      'text' => ['#plain_text' => $text],
    ];
  }

}
