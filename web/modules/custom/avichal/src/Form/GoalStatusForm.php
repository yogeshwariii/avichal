<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Enum\GoalStatus;
use Drupal\avichal\Service\GoalService;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Buttons that start, pause, complete, archive or restore a goal.
 */
class GoalStatusForm extends FormBase {

  public function __construct(
    protected GoalService $goalService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_goal_status_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $goal = NULL): array {
    $row = $this->goalService->getGoal((int) $goal, (int) $this->currentUser()->id()) ?? throw new NotFoundHttpException();
    $form_state->set('goal_id', $goal);
    $status = GoalStatus::from($row->status);

    $form['actions'] = ['#type' => 'actions'];
    foreach ($status->nextStatuses() as $next) {
      $form['actions'][$next->value] = [
        '#type' => 'submit',
        '#name' => $next->value,
        '#value' => $status->actionLabel($next),
        '#avichal_status' => $next->value,
      ];
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $next = GoalStatus::from($form_state->getTriggeringElement()['#avichal_status']);
    // An old page can send a button that no longer exists. Drupal then falls
    // back to the first button, which would be the wrong action.
    if (!isset($form_state->getUserInput()[$next->value])) {
      $this->messenger()->addWarning($this->t('This goal has changed in the meantime. Please check it and try again.'));
      return;
    }
    $goal_id = (int) $form_state->get('goal_id');
    if ($this->goalService->changeGoalStatus($goal_id, (int) $this->currentUser()->id(), $next)) {
      $this->messenger()->addStatus(match ($next) {
        GoalStatus::Completed => $this->t('Well done. You completed this goal.'),
        GoalStatus::Paused => $this->t('This goal is paused. You can resume it whenever you are ready.'),
        GoalStatus::Archived => $this->t('This goal is archived. You can restore it later.'),
        default => $this->t('This goal is active.'),
      });
    }
  }

}
