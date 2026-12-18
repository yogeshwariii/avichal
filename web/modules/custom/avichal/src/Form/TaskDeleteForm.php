<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Service\TaskService;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Asks for confirmation before deleting a task.
 */
class TaskDeleteForm extends ConfirmFormBase {

  /**
   * The task being deleted.
   */
  protected object $task;

  public function __construct(
    protected TaskService $taskService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_task_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $task = NULL): array {
    $this->task = $this->taskService->getTask((int) $task, (int) $this->currentUser()->id()) ?? throw new NotFoundHttpException();
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete the task %title?', ['%title' => $this->task->title]);
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Its recorded focus time and reports will be deleted too. This cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete task');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('avichal.task', ['task' => $this->task->id]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->taskService->deleteTask((int) $this->task->id, (int) $this->currentUser()->id())) {
      $this->messenger()->addStatus($this->t('The task is deleted.'));
    }
    $form_state->setRedirect('avichal.today');
  }

}
