<?php

namespace Drupal\civicrm_entity\Api;

use Drupal\Component\Uuid\UuidInterface;
use Drupal\Core\Config\ConfigImporterFactory;
use Drupal\Core\Config\MemoryStorage;
use Drupal\Core\Config\StorageComparer;
use Drupal\Core\Config\StorageInterface;

/**
 * Stores full active-configuration snapshots for configuration rewrites.
 */
final class CiviEntityConfigSnapshotManager implements CiviEntityConfigSnapshotManagerInterface {

  /**
   * The fixed collection containing snapshot records.
   */
  public const string COLLECTION = 'civicrm_entity.config_rewrite_snapshot';

  public function __construct(
    private readonly StorageInterface $activeStorage,
    private readonly StorageInterface $snapshotStorage,
    private readonly UuidInterface $uuid,
    private readonly ConfigImporterFactory $configImporterFactory,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function create(): string {
    $id = $this->uuid->generate();
    $this->snapshotCollection()->write('snapshot.' . $id, [
      'collections' => $this->capture(),
    ]);
    return $id;
  }

  /**
   * {@inheritdoc}
   */
  public function exists(string $id): bool {
    return $this->snapshotCollection()->exists('snapshot.' . $id);
  }

  /**
   * {@inheritdoc}
   */
  public function restore(string $id): void {
    $snapshotStorage = $this->snapshotCollection();
    $record = $snapshotStorage->read('snapshot.' . $id);
    if ($record === FALSE) {
      return;
    }
    $source = new MemoryStorage();
    foreach ($record['collections'] as $collection => $configuration) {
      $storage = $collection === StorageInterface::DEFAULT_COLLECTION ? $source : $source->createCollection($collection);
      foreach ($configuration as $name => $data) {
        $storage->write($name, $data);
      }
    }
    $comparer = (new StorageComparer($source, $this->activeStorage))->createChangelist();
    $this->configImporterFactory->get($comparer)->import();
  }

  /**
   * Captures every active collection as raw configuration data.
   *
   * @return array<string, array<string, array>>
   *   Collection names keyed to configuration names and raw data.
   */
  private function capture(): array {
    $collections = [StorageInterface::DEFAULT_COLLECTION];
    array_push($collections, ...$this->activeStorage->getAllCollectionNames());
    $captured = [];
    foreach ($collections as $collection) {
      $storage = $collection === StorageInterface::DEFAULT_COLLECTION ? $this->activeStorage : $this->activeStorage->createCollection($collection);
      $captured[$collection] = $storage->readMultiple($storage->listAll());
    }
    return $captured;
  }

  /**
   * Gets the dedicated storage collection for snapshot records.
   */
  private function snapshotCollection(): StorageInterface {
    return $this->snapshotStorage->createCollection(self::COLLECTION);
  }

}
