<?php

declare(strict_types=1);

namespace Drupal\avichal\Ai;

/**
 * What to ask Claude, and the shape of the answer.
 */
final readonly class AiPrompt {

  /**
   * Constructs a prompt.
   *
   * @param string $instructions
   *   What to do. Never put text from users or web pages here.
   * @param array $data
   *   The material to work with, by name. Never include a name, email address
   *   or user ID.
   * @param array $schema
   *   The JSON schema of the answer. Objects need 'additionalProperties' =>
   *   FALSE. Limits on length or number are not supported and must be checked
   *   in AiJobInterface::prepareResult().
   * @param int $maxTokens
   *   The output limit. It also limits the cost, and includes thinking.
   * @param string $effort
   *   How much to think: low, medium, high, xhigh or max.
   */
  public function __construct(
    public string $instructions,
    public array $data,
    public array $schema,
    public int $maxTokens = 16000,
    public string $effort = 'medium',
  ) {}

}
