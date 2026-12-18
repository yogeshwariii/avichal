<?php

declare(strict_types=1);

namespace Drupal\avichal\Plugin\QueueWorker;

use Drupal\avichal\Service\LearningService;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Downloads the text of learning resources.
 */
#[QueueWorker(
  id: LearningService::QUEUE,
  title: new TranslatableMarkup('Learning resources'),
  cron: ['time' => 60],
)]
final class ResourceWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected LearningService $learningService,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get(LearningService::class));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $this->learningService->retrieve((int) $data);
  }

}
