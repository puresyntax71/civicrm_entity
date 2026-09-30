<?php

namespace Drupal\civicrm_entity\EventSubscriber;

use Drupal\civicrm_entity\Api\CiviEntityConfigSnapshotManager;
use Drupal\Core\Config\ConfigEvents;
use Drupal\Core\Config\ConfigImporterEvent;
use Drupal\Core\Config\StorageInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Retains configuration-rewrite snapshots across all config imports.
 */
final class CiviEntityConfigSnapshotSubscriber implements EventSubscriberInterface {

  /**
   * Snapshot records retained before core refreshes snapshot storage.
   *
   * @var array<string, array>
   */
  private array $records = [];

  public function __construct(
    private readonly StorageInterface $snapshotStorage,
  ) {
  }

  /**
   * Saves rewrite records before core's ConfigSnapshotSubscriber runs.
   */
  public function preserve(ConfigImporterEvent $event): void {
    $storage = $this->collection();
    $this->records = $storage->readMultiple($storage->listAll());
  }

  /**
   * Restores rewrite records after core's ConfigSnapshotSubscriber runs.
   */
  public function restore(ConfigImporterEvent $event): void {
    foreach ($this->records as $name => $data) {
      $this->collection()->write($name, $data);
    }
    $this->records = [];
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      ConfigEvents::IMPORT => [
        ['preserve', 41],
        // Core's ConfigSnapshotSubscriber runs at priority 40.
        ['restore', 39],
      ],
    ];
  }

  /**
   * Gets the fixed collection holding rewrite snapshot records.
   */
  private function collection(): StorageInterface {
    return $this->snapshotStorage->createCollection(CiviEntityConfigSnapshotManager::COLLECTION);
  }

}
