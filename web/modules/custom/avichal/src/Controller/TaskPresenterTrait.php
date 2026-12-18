<?php

declare(strict_types=1);

namespace Drupal\avichal\Controller;

use Drupal\avichal\CalendarDate;
use Drupal\avichal\Enum\TaskStatus;
use Drupal\avichal\Enum\TaskType;

/**
 * Turns task rows into values for the templates.
 */
trait TaskPresenterTrait {

  /**
   * Prepares one task. Twig escapes the text.
   */
  protected function prepareTask(object $task): array {
    return [
      'id' => $task->id,
      'title' => $task->title,
      'instructions' => $task->instructions,
      'type' => TaskType::from($task->task_type)->label(),
      'minutes' => $task->estimated_minutes,
      'date' => CalendarDate::display($task->scheduled_date),
      'time' => $task->scheduled_time,
      'is_important' => (int) $task->priority === 1,
      'has_reminder' => $task->reminder_at !== NULL && $task->reminder_sent === NULL,
      'evidence_required' => (bool) $task->evidence_required,
      'status' => $task->status,
      'status_label' => TaskStatus::from($task->status)->label(),
      'is_open' => TaskStatus::from($task->status)->isOpen(),
      'goal_id' => $task->goal_id,
      'goal_title' => $task->goal_title,
      'milestone_title' => $task->milestone_title,
      'actions' => NULL,
    ];
  }

}
