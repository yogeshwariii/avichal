<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Enum\ResourceType;
use Drupal\avichal\HtmlText;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\LearningService;
use Drupal\avichal\Service\PageFetcher;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Adds or edits a learning resource.
 */
class ResourceForm extends FormBase {

  public function __construct(
    protected GoalService $goalService,
    protected LearningService $learningService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_resource_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL, ?int $resource = NULL): array {
    $uid = (int) $this->currentUser()->id();
    $row = NULL;
    if ($resource !== NULL) {
      $row = $this->learningService->getResource($resource, (int) $goal, $uid) ?? throw new NotFoundHttpException();
    }
    $form_state->set('goal_id', $goal);
    $form_state->set('resource_id', $resource);

    $form['title'] = [
      '#type' => 'textfield',
      '#title' => $this->t('Title'),
      '#default_value' => $row->title ?? '',
      '#maxlength' => 255,
      '#required' => TRUE,
    ];
    // The source cannot change later. Adding a new resource is clearer.
    $form['source_type'] = $row ? ['#type' => 'value', '#value' => $row->source_type] : [
      '#type' => 'radios',
      '#title' => $this->t('What do you want to add?'),
      '#options' => [
        ResourceType::Url->value => $this->t('A link to a web page'),
        ResourceType::Text->value => $this->t('Text that I paste'),
      ],
      '#default_value' => ResourceType::Url->value,
      '#required' => TRUE,
    ];
    if (!$row) {
      $form['url'] = [
        '#type' => 'url',
        '#title' => $this->t('Link'),
        '#description' => $this->t('A public page that opens without logging in. Videos and PDF files cannot be read.'),
        '#maxlength' => 2048,
        '#states' => $this->statesFor(ResourceType::Url),
      ];
    }
    if (!$row || $row->source_type === ResourceType::Text->value) {
      $form['text'] = [
        '#type' => 'textarea',
        '#title' => $this->t('Text'),
        '#default_value' => $row->content ?? '',
        '#rows' => 12,
        '#maxlength' => LearningService::MAX_CHARACTERS,
        '#states' => $row ? [] : $this->statesFor(ResourceType::Text),
      ];
    }
    $milestones = array_map(fn (object $milestone): string => $milestone->title, $this->goalService->getMilestones((int) $goal, $uid));
    if ($milestones) {
      $form['milestone_id'] = [
        '#type' => 'select',
        '#title' => $this->t('Milestone'),
        '#description' => $this->t('Tasks of this milestone will show the resource.'),
        '#options' => $milestones,
        '#empty_option' => $this->t('- None -'),
        '#empty_value' => '',
        '#default_value' => $row->milestone_id ?? '',
      ];
    }

    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Save'),
      '#button_type' => 'primary',
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => $row
        ? Url::fromRoute('avichal.resource', ['goal' => $goal, 'resource' => $resource])
        : Url::fromRoute('avichal.learn'),
    ];
    $form['#attributes']['class'][] = 'avichal-form';
    $form['#attached']['library'][] = 'avichal/base';
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->getValue('source_type') === ResourceType::Text->value) {
      if (HtmlText::clean((string) $form_state->getValue('text')) === '') {
        $form_state->setErrorByName('text', $this->t('Paste the text you want to learn from.'));
      }
    }
    elseif ($form_state->get('resource_id') === NULL && !PageFetcher::isAllowedUrl((string) $form_state->getValue('url'))) {
      $form_state->setErrorByName('url', $this->t('Enter the link of a public web page, such as https://example.com/lesson.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $goal_id = (int) $form_state->get('goal_id');
    $resource_id = $form_state->get('resource_id');
    $title = trim((string) $form_state->getValue('title'));
    $milestone_id = (int) $form_state->getValue('milestone_id') ?: NULL;
    $is_text = $form_state->getValue('source_type') === ResourceType::Text->value;
    $text = (string) $form_state->getValue('text');

    if ($resource_id !== NULL) {
      $is_saved = $this->learningService->updateResource((int) $resource_id, $goal_id, $uid, $title, $milestone_id, $is_text ? $text : NULL);
    }
    else {
      $resource_id = $is_text
        ? $this->learningService->addText($goal_id, $uid, $title, $text, $milestone_id)
        : $this->learningService->addUrl($goal_id, $uid, $title, (string) $form_state->getValue('url'), $milestone_id);
      $is_saved = $resource_id !== NULL;
    }
    if (!$is_saved) {
      $this->messenger()->addError($this->t('The resource could not be saved. Please check it and try again.'));
      $form_state->setRebuild();
      return;
    }
    $this->messenger()->addStatus($this->t('The resource is saved.'));
    $form_state->setRedirect('avichal.resource', ['goal' => $goal_id, 'resource' => $resource_id]);
  }

  /**
   * Shows and requires a field only for one kind of source.
   */
  private function statesFor(ResourceType $type): array {
    $condition = [':input[name="source_type"]' => ['value' => $type->value]];
    return ['visible' => $condition, 'required' => $condition];
  }

}
