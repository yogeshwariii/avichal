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
 * Asks for confirmation before deleting a goal.
 */
class GoalDeleteForm extends ConfirmFormBase {

  /**
   * The goal being deleted.
   */
  protected object $goal;

  public function __construct(
    protected GoalService $goalService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_goal_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL): array {
    $this->goal = $this->goalService->getGoal((int) $goal, (int) $this->currentUser()->id()) ?? throw new NotFoundHttpException();
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete the goal %title?', ['%title' => $this->goal->title]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Its milestones, tasks, reports and recorded focus time will be deleted too. This cannot be undone. To keep the history, archive the goal instead.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete goal');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('avichal.goal', ['goal' => $this->goal->id]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->goalService->deleteGoal((int) $this->goal->id, (int) $this->currentUser()->id())) {
      $this->messenger()->addStatus($this->t('The goal %title is deleted.', ['%title' => $this->goal->title]));
    }
    $form_state->setRedirect('avichal.goals');
  }

}
