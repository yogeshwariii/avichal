<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Service\LearningService;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Asks for confirmation before deleting a learning resource.
 */
class ResourceDeleteForm extends ConfirmFormBase {

  /**
   * The resource being deleted.
   */
  protected object $resource;

  public function __construct(
    protected LearningService $learningService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_resource_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL, ?int $resource = NULL): array {
    $this->resource = $this->learningService->getResource((int) $resource, (int) $goal, (int) $this->currentUser()->id()) ?? throw new NotFoundHttpException();
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete the resource %title?', ['%title' => $this->resource->title]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete resource');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('avichal.resource', [
      'goal' => $this->resource->goal_id,
      'resource' => $this->resource->id,
    ]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->learningService->deleteResource((int) $this->resource->id, (int) $this->resource->goal_id, (int) $this->currentUser()->id())) {
      $this->messenger()->addStatus($this->t('The resource is deleted.'));
    }
    $form_state->setRedirect('avichal.learn');
  }

}
