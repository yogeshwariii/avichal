<?php

declare(strict_types=1);

namespace Drupal\avichal\Plugin\QueueWorker;

use Drupal\avichal\Service\AIService;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Calls Claude for waiting AI requests.
 *
 * It has no "cron" setting on purpose. Drupal cron would be blocked by a slow
 * answer, and reminders would be late. "drush queue:run" starts it instead.
 */
#[QueueWorker(
  id: AIService::QUEUE,
  title: new TranslatableMarkup('AI mentor'),
)]
final class AiWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected AIService $aiService,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get(AIService::class));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $this->aiService->process((int) $data);
  }

}
