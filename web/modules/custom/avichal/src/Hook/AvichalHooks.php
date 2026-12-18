<?php

declare(strict_types=1);

namespace Drupal\avichal\Hook;

use Drupal\avichal\Enum\AiError;
use Drupal\avichal\Service\AIService;
use Drupal\avichal\Service\EvidenceFiles;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\NotificationService;
use Drupal\avichal\Service\TaskService;
use Drupal\Core\Extension\Requirement\RequirementSeverity;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\user\UserInterface;

/**
 * Hook implementations for Avichal AI.
 */
class AvichalHooks {

  use StringTranslationTrait;

  public function __construct(
    private readonly GoalService $goalService,
    private readonly TaskService $taskService,
    private readonly NotificationService $notificationService,
    private readonly AIService $aiService,
  ) {}

  /**
   * Implements hook_cron().
   */
  #[Hook('cron')]
  public function cron(): void {
    $this->taskService->closeAbandonedSessions();
    $this->taskService->markMissed();
    $this->notificationService->queueDueReminders();
    $this->aiService->cleanUp();
  }

  /**
   * Implements hook_runtime_requirements().
   */
  #[Hook('runtime_requirements')]
  public function runtimeRequirements(): array {
    $is_ready = $this->notificationService->getPublicKey() !== NULL;
    $is_ai_on = $this->aiService->isEnabled();
    $problem = $is_ai_on ? $this->aiService->getSetupProblem() : NULL;
    return [
      'avichal_push' => [
        'title' => $this->t('Avichal reminders'),
        'value' => $is_ready ? $this->t('Set up') : $this->t('Not set up'),
        'description' => $is_ready ? '' : $this->t('Add the VAPID keys to settings.php to send browser notifications.'),
        'severity' => $is_ready ? RequirementSeverity::OK : RequirementSeverity::Warning,
      ],
      'avichal_ai' => [
        'title' => $this->t('Avichal AI mentor'),
        'value' => $is_ai_on ? $this->t('On') : $this->t('Off'),
        'description' => match ($problem) {
          NULL => '',
          AiError::Interrupted => $this->t('The last request was not finished. Check that the crontab line for the AI queue is running.'),
          default => $problem->adminMessage(),
        },
        'severity' => $problem ? RequirementSeverity::Warning : RequirementSeverity::OK,
      ],
    ];
  }

  /**
   * Implements hook_theme().
   */
  #[Hook('theme')]
  public function theme(): array {
    return [
      'avichal_home' => [
        'variables' => ['is_anonymous' => FALSE],
      ],
      'avichal_goal_list' => [
        'variables' => ['groups' => []],
      ],
      'avichal_goal' => [
        'variables' => [
          'goal' => [],
          'tasks' => [],
          'resources' => [],
          'can_plan' => FALSE,
          'status_form' => NULL,
          'milestones_form' => NULL,
        ],
      ],
      'avichal_today' => [
        'variables' => [
          'date' => '',
          'today' => '',
          'open' => [],
          'closed' => [],
          'missed' => [],
          'running' => NULL,
          'workload' => [],
          'has_goals' => FALSE,
          'offer_recovery' => FALSE,
          'offer_reminders' => FALSE,
        ],
      ],
      'avichal_week' => [
        'variables' => [
          'days' => [],
          'unscheduled' => [],
          'previous' => '',
          'next' => '',
          'month' => '',
        ],
      ],
      'avichal_month' => [
        'variables' => [
          'label' => '',
          'days' => [],
          'previous' => '',
          'next' => '',
          'week' => '',
        ],
      ],
      'avichal_task' => [
        'variables' => [
          'task' => [],
          'timer' => NULL,
          'recorded_minutes' => 0,
          'reports' => [],
          'resources' => [],
        ],
      ],
      'avichal_learn' => [
        'variables' => ['goals' => []],
      ],
      'avichal_resource' => [
        'variables' => [
          'resource' => [],
          'content' => NULL,
          'is_shortened' => FALSE,
          'goal_title' => '',
          'milestone_title' => NULL,
          'retry_form' => NULL,
        ],
      ],
      'avichal_push' => [
        'variables' => [],
      ],
    ];
  }

  /**
   * Implements hook_file_download().
   *
   * Evidence is sent only by its own page, which checks the owner. Drupal's
   * general address for private files is refused for everyone.
   */
  #[Hook('file_download')]
  public function fileDownload(string $uri): ?int {
    return str_starts_with($uri, EvidenceFiles::DIRECTORY . '/') ? -1 : NULL;
  }

  /**
   * Implements hook_ENTITY_TYPE_predelete() for user entities.
   *
   * Goals are personal, so they are deleted even when the administrator chooses
   * to reassign the user's other content to Anonymous.
   */
  #[Hook('user_predelete')]
  public function userPredelete(UserInterface $account): void {
    $this->goalService->deleteAllForUser((int) $account->id());
    $this->notificationService->deleteAllForUser((int) $account->id());
  }

}
