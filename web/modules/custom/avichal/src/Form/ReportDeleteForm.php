<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Service\AccountabilityService;
use Drupal\Core\Form\ConfirmFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Url;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Deletes one report after confirmation.
 */
class ReportDeleteForm extends ConfirmFormBase {

  /**
   * The report.
   */
  protected object $report;

  public function __construct(
    protected AccountabilityService $accountabilityService,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_report_delete_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $task = NULL, ?int $report = NULL): array {
    $this->report = $this->accountabilityService->getReport((int) $report, (int) $task, (int) $this->currentUser()->id())
      ?? throw new NotFoundHttpException();
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function getQuestion(): TranslatableMarkup {
    return $this->t('Delete this report?');
  }

  /**
   * {@inheritdoc}
   */
  public function getDescription(): TranslatableMarkup {
    return $this->t('Its text, link and file will be deleted. This cannot be undone.');
  }

  /**
   * {@inheritdoc}
   */
  public function getConfirmText(): TranslatableMarkup {
    return $this->t('Delete report');
  }

  /**
   * {@inheritdoc}
   */
  public function getCancelUrl(): Url {
    return Url::fromRoute('avichal.task', ['task' => $this->report->task_id]);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($this->accountabilityService->deleteReport((int) $this->report->id, (int) $this->report->task_id, (int) $this->currentUser()->id())) {
      $this->messenger()->addStatus($this->t('The report is deleted.'));
    }
    $form_state->setRedirectUrl($this->getCancelUrl());
  }

}
