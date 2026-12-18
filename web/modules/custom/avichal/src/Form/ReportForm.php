<?php

declare(strict_types=1);

namespace Drupal\avichal\Form;

use Drupal\avichal\Enum\Difficulty;
use Drupal\avichal\Enum\TaskStatus;
use Drupal\avichal\Service\AccountabilityService;
use Drupal\avichal\Service\EvidenceFiles;
use Drupal\avichal\Service\TaskService;
use Drupal\Component\Utility\Environment;
use Drupal\Core\File\FileSystemInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\StringTranslation\ByteSizeMarkup;
use Drupal\Core\Url;
use Drupal\file\FileInterface;
use Drupal\file\Upload\FormFileUploader;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Records what the user did for a task: words, a link or a file.
 */
class ReportForm extends FormBase {

  /**
   * File types that cannot run as code.
   */
  private const string EXTENSIONS = 'pdf png jpg jpeg webp gif heic txt md csv doc docx odt xls xlsx ods ppt pptx odp zip';

  /**
   * The largest file, if the server allows that much.
   */
  private const int MAX_BYTES = 10 * 1024 * 1024;

  public function __construct(
    protected TaskService $taskService,
    protected AccountabilityService $accountabilityService,
    protected FormFileUploader $fileUploader,
    protected FileSystemInterface $fileSystem,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'avichal_report_form';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?int $task = NULL): array {
    $row = $this->taskService->getTask((int) $task, (int) $this->currentUser()->id()) ?? throw new NotFoundHttpException();
    $form_state->set('task_id', (int) $task);

    $form['task'] = [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => ['class' => ['avichal-lead']],
      'text' => ['#plain_text' => $row->title],
    ];
    $form['summary'] = [
      '#type' => 'textarea',
      '#title' => $this->t('What did you do?'),
      '#description' => $this->t('In your own words. One or two sentences are enough.'),
      '#rows' => 4,
      '#maxlength' => 5000,
      '#required' => TRUE,
    ];
    $form['evidence_url'] = [
      '#type' => 'url',
      '#title' => $this->t('Link'),
      '#description' => $this->t('Optional. For example your code or a document online.'),
      '#maxlength' => 2048,
    ];
    $form['evidence_file'] = [
      '#type' => 'file',
      '#title' => $this->t('File'),
      '#description' => $this->t('Optional. A photo, screenshot or document, up to @size. Only you can open it. Allowed types: @types.', [
        '@size' => ByteSizeMarkup::create($this->getMaxBytes()),
        '@types' => str_replace(' ', ', ', self::EXTENSIONS),
      ]),
    ];
    $form['difficulty'] = [
      '#type' => 'select',
      '#title' => $this->t('How did it feel?'),
      '#options' => Difficulty::options(),
      '#empty_option' => $this->t('- No answer -'),
      '#empty_value' => '',
    ];
    $form['actions'] = ['#type' => 'actions'];
    if (TaskStatus::from($row->status)->isOpen()) {
      $form['actions']['done'] = [
        '#type' => 'submit',
        '#name' => 'done',
        '#value' => $this->t('Save and mark as done'),
        '#button_type' => 'primary',
      ];
    }
    $form['actions']['save'] = [
      '#type' => 'submit',
      '#name' => 'save',
      '#value' => $this->t('Save only'),
    ];
    $form['actions']['cancel'] = [
      '#type' => 'link',
      '#title' => $this->t('Cancel'),
      '#url' => Url::fromRoute('avichal.task', ['task' => $task]),
    ];
    $form['#attributes']['class'][] = 'avichal-form';
    $form['#attached']['library'][] = 'avichal/base';
    $form['#cache']['max-age'] = 0;
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $url = (string) $form_state->getValue('evidence_url');
    if ($url !== '' && !preg_match('#^https?://#i', $url)) {
      $form_state->setErrorByName('evidence_url', $this->t('The link must start with http:// or https://.'));
    }
    // The file is last, so that it is not stored when something else is wrong.
    if ($form_state->hasAnyErrors()) {
      return;
    }
    $directory = EvidenceFiles::DIRECTORY;
    $this->fileSystem->prepareDirectory($directory, FileSystemInterface::CREATE_DIRECTORY | FileSystemInterface::MODIFY_PERMISSIONS);
    $file = $this->fileUploader->saveFormUploadedFiles('evidence_file', [
      'FileExtension' => ['extensions' => self::EXTENSIONS],
      'FileSizeLimit' => ['fileLimit' => $this->getMaxBytes()],
    ], $directory, 0);
    if ($file === FALSE) {
      $form_state->setErrorByName('evidence_file', $this->t('Nothing is saved yet. Choose another file, or continue without one.'));
    }
    $form_state->set('file', $file ?: NULL);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $uid = (int) $this->currentUser()->id();
    $task_id = $form_state->get('task_id');
    $file = $form_state->get('file');
    $report_id = $this->accountabilityService->createReport($task_id, $uid, [
      'summary' => trim($form_state->getValue('summary')),
      'difficulty' => (int) $form_state->getValue('difficulty') ?: NULL,
      'evidence_url' => $form_state->getValue('evidence_url') ?: NULL,
    ], $file instanceof FileInterface ? $file : NULL);
    if ($report_id === NULL) {
      $this->messenger()->addError($this->t('The report could not be saved. Please try again.'));
      return;
    }
    if (($form_state->getTriggeringElement()['#name'] ?? '') === 'done' && $this->taskService->completeTask($task_id, $uid)) {
      $this->messenger()->addStatus($this->t('Your report is saved and the task is done. Good work.'));
      $form_state->setRedirect('avichal.today');
      return;
    }
    $this->messenger()->addStatus($this->t('Your report is saved.'));
    $form_state->setRedirect('avichal.task', ['task' => $task_id]);
  }

  /**
   * Returns the largest file size that this server accepts.
   */
  protected function getMaxBytes(): int {
    return (int) min(self::MAX_BYTES, Environment::getUploadMaxSize() ?: self::MAX_BYTES);
  }

}
