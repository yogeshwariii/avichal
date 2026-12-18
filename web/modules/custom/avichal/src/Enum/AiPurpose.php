<?php

declare(strict_types=1);

namespace Drupal\avichal\Enum;

/**
 * What an AI request is for.
 */
enum AiPurpose: string {

  case GoalPlan = 'goal_plan';
  case Explain = 'explain';
  case Quiz = 'quiz';
  case Grade = 'grade';
  case Progress = 'progress';
  case Recovery = 'recovery';

}
