<?php

declare(strict_types=1);

namespace Drupal\avichal\Ai;

use Drupal\avichal\Enum\AiPurpose;
use Drupal\avichal\Enum\SkillLevel;
use Drupal\avichal\Enum\TaskType;
use Drupal\avichal\HtmlText;
use Drupal\avichal\Service\GoalService;
use Drupal\avichal\Service\UserPreferencesService;

/**
 * Breaks a goal into milestones and first tasks.
 */
final class GoalPlanJob implements AiJobInterface {

  /**
   * The most milestones and tasks in one draft.
   */
  private const int MAX_MILESTONES = 6;
  private const int MAX_TASKS = 5;

  /**
   * What to do with the goal.
   */
  private const string INSTRUCTIONS = <<<'TEXT'
    Break the goal into three to six milestones, in the order they should be done. Each milestone is one clear result that the learner can check without help.
    - Fit the plan to "minutes_per_week" and "weeks_available". "weeks" is how long a milestone takes. If "weeks_available" is a number, the weeks of all milestones together must not be more. If the goal does not fit, choose a smaller realistic part of it and say so in "note".
    - Start from "level_today". Do not repeat what is in "existing_milestones". Continue after them.
    - "success_criteria" is one observable check, such as "I can write a loop without looking it up".
    - "first_tasks" are three to five small tasks for the first milestone only. Each one fits in a single sitting and within "minutes_on_a_weekday", and starts with a verb. "instructions" says exactly what to do and when to stop.
    - Do not invent links, book titles or course names.
    - "note" is one or two sentences to the learner about the plan.
    Write in the language of the goal title.
    TEXT;

  public function __construct(
    private readonly GoalService $goalService,
    private readonly UserPreferencesService $preferences,
  ) {}

  /**
   * {@inheritdoc}
   */
  public function getPurpose(): AiPurpose {
    return AiPurpose::GoalPlan;
  }

  /**
   * {@inheritdoc}
   */
  public function buildPrompt(int $uid, ?int $subject_id): ?AiPrompt {
    $goal = $this->goalService->getGoal((int) $subject_id, $uid);
    if (!$goal) {
      return NULL;
    }
    $milestones = [];
    foreach ($this->goalService->getMilestones((int) $goal->id, $uid) as $milestone) {
      $milestones[] = ['title' => $milestone->title, 'status' => $milestone->status];
    }
    // The motivation can be very personal and is not needed, so it stays here.
    return new AiPrompt(self::INSTRUCTIONS, [
      'goal' => $goal->title,
      'what_success_looks_like' => $goal->description,
      'level_today' => SkillLevel::from($goal->current_level)->value,
      'minutes_per_week' => (int) $goal->weekly_minutes,
      'minutes_on_a_weekday' => $this->getWeekdayMinutes($uid),
      'weeks_available' => $goal->target_date ? $this->getWeeks($this->getStart($goal, $uid), $goal->target_date) : NULL,
      'existing_milestones' => $milestones,
    ], self::getSchema());
  }

  /**
   * {@inheritdoc}
   */
  public function prepareResult(array $result, int $uid, ?int $subject_id): ?array {
    $goal = $this->goalService->getGoal((int) $subject_id, $uid);
    if (!$goal) {
      return NULL;
    }
    // PHP calculates the dates, because AI makes mistakes with calendars.
    $date = new \DateTimeImmutable($this->getStart($goal, $uid));
    $milestones = [];
    foreach (array_slice($result['milestones'] ?? [], 0, self::MAX_MILESTONES) as $milestone) {
      $title = $this->cleanLine($milestone['title']);
      if ($title === '') {
        continue;
      }
      $date = $date->modify(sprintf('+%d weeks', min(52, max(1, (int) $milestone['weeks']))));
      $target = $date->format('Y-m-d');
      $milestones[] = [
        'title' => $title,
        'description' => $this->cleanText($milestone['description']),
        'success_criteria' => $this->cleanText($milestone['success_criteria']),
        'target_date' => $goal->target_date ? min($target, $goal->target_date) : $target,
      ];
    }
    $tasks = [];
    foreach (array_slice($result['first_tasks'] ?? [], 0, self::MAX_TASKS) as $task) {
      $title = $this->cleanLine($task['title']);
      if ($title === '') {
        continue;
      }
      $tasks[] = [
        'title' => $title,
        'instructions' => $this->cleanText($task['instructions']),
        'task_type' => (TaskType::tryFrom($task['task_type']) ?? TaskType::Other)->value,
        'estimated_minutes' => min(240, max(5, (int) $task['estimated_minutes'])),
      ];
    }
    return $milestones ? [
      'note' => $this->cleanText($result['note'] ?? ''),
      'milestones' => $milestones,
      'tasks' => $tasks,
    ] : NULL;
  }

  /**
   * Returns the shape of the answer.
   */
  private static function getSchema(): array {
    $text = ['type' => 'string'];
    $number = ['type' => 'integer'];
    $object = fn (array $properties): array => [
      'type' => 'object',
      'properties' => $properties,
      'required' => array_keys($properties),
      'additionalProperties' => FALSE,
    ];
    return $object([
      'milestones' => [
        'type' => 'array',
        'items' => $object([
          'title' => $text,
          'description' => $text,
          'success_criteria' => $text,
          'weeks' => $number,
        ]),
      ],
      'first_tasks' => [
        'type' => 'array',
        'items' => $object([
          'title' => $text,
          'instructions' => $text,
          'task_type' => ['type' => 'string', 'enum' => array_column(TaskType::cases(), 'value')],
          'estimated_minutes' => $number,
        ]),
      ],
      'note' => $text,
    ]);
  }

  /**
   * Returns the day the plan starts: today, or later if the goal does.
   */
  private function getStart(object $goal, int $uid): string {
    return max($goal->start_date, $this->preferences->getToday($uid));
  }

  /**
   * Counts the weeks between two days, at least one.
   */
  private function getWeeks(string $from, string $to): int {
    $days = (int) (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->format('%r%a');
    return max(1, intdiv($days, 7));
  }

  /**
   * Returns the free minutes on a normal weekday. Any Monday will do.
   */
  private function getWeekdayMinutes(int $uid): int {
    return $this->preferences->getAvailableMinutes($uid, '2026-01-05');
  }

  /**
   * Cleans a title to one line that fits the database.
   */
  private function cleanLine(string $text): string {
    return mb_substr(trim(preg_replace('/\s+/u', ' ', HtmlText::clean($text))), 0, 255);
  }

  /**
   * Cleans a longer text.
   */
  private function cleanText(string $text): string {
    return mb_substr(HtmlText::clean($text), 0, 2000);
  }

}
