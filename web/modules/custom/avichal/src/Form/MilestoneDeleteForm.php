<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Service\GoalService;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Asks for confirmation before deleting a milestone.
 */
class MilestoneDeleteForm extends ConfirmFormBase {

  /**
   * The milestone being deleted.
   */
  protected object $milestone;

  public function __construct(
    protected GoalService $goalService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_milestone_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL, ?int $milestone = NULL): array {
    $this->milestone = $this->goalService->getMilestone((int) $milestone, (int) $goal, (int) $this->currentUser()->id()) ?? throw new NotFoundHttpException();
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete the milestone %title?', ['%title' => $this->milestone->title]);
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete milestone');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('avichal.goal', ['goal' => $this->milestone->goal_id]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->goalService->deleteMilestone((int) $this->milestone->id, (int) $this->milestone->goal_id, (int) $this->currentUser()->id())) {
      $this->messenger()->addStatus($this->t('The milestone is deleted.'));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
