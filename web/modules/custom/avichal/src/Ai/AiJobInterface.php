<?php

declare(strict_types=1);

namespace Drupal\avichal\Ai;

use Drupal\avichal\Enum\AiPurpose;

/**
 * One kind of work for the AI mentor.
 *
 * Register a job as a service with the tag "avichal.ai_job". It keeps AIService
 * independent of goals, resources and tests.
 */
interface AiJobInterface {

  /**
   * Returns the purpose this job handles.
   */
  public function getPurpose(): AiPurpose;

  /**
   * Builds the prompt.
   *
   * @return \Drupal\avichal\Ai\AiPrompt|null
   *   The prompt, or NULL if the subject no longer exists or belongs to
   *   someone else.
   */
  public function buildPrompt(int $uid, ?int $subject_id): ?AiPrompt;

  /**
   * Checks the answer and prepares it for saving as a draft.
   *
   * The shape is correct, but the values come from AI and can be wrong.
   *
   * @return array|null
   *   The draft, or NULL if the answer cannot be used.
   */
  public function prepareResult(array $result, int $uid, ?int $subject_id): ?array;

}
