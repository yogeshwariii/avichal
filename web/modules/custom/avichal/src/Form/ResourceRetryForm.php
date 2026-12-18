<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Service\LearningService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;

/**
 * The button that tries to download a page again.
 */
class ResourceRetryForm extends FormBase {

  public function __construct(
    protected LearningService $learningService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_resource_retry_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL, ?int $resource = NULL): array {
    $form_state->set('goal_id', $goal);
    $form_state->set('resource_id', $resource);
    $form['actions'] = ['#type' => 'actions'];
    $form['actions']['submit'] = [
      '#type' => 'submit',
      '#value' => $this->t('Try again'),
    ];
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->learningService->retry((int) $form_state->get('resource_id'), (int) $form_state->get('goal_id'), (int) $this->currentUser()->id())) {
      $this->messenger()->addStatus($this->t('Avichal will try to read the page again.'));
    }
  }

}
