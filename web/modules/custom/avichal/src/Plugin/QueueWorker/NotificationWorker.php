<?php

declare(strict_types=1);

namespace Drupal\avichal\Plugin\QueueWorker;

use Drupal\avichal\Service\NotificationService;
use Drupal\Core\Plugin\ContainerFactoryPluginInterface;
use Drupal\Core\Queue\Attribute\QueueWorker;
use Drupal\Core\Queue\QueueWorkerBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sends task reminders to browsers.
 */
#[QueueWorker(
  id: NotificationService::QUEUE,
  title: new TranslatableMarkup('Task reminders'),
  cron: ['time' => 60],
)]
final class NotificationWorker extends QueueWorkerBase implements ContainerFactoryPluginInterface {

  public function __construct(
    array $configuration,
    string $plugin_id,
    mixed $plugin_definition,
    protected NotificationService $notificationService,
  ) {
    parent::__construct($configuration, $plugin_id, $plugin_definition);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    return new static($configuration, $plugin_id, $plugin_definition, $container->get(NotificationService::class));
  }

  /**
   * {@inheritdoc}
   */
  public function processItem($data): void {
    $this->notificationService->sendReminder($data);
  }

}
