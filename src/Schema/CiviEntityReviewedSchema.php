<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Schema;

use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;

/**
 * Stores explicitly reviewed CiviCRM Entity base-field schema snapshots.
 */
final class CiviEntityReviewedSchema {

  private const string COLLECTION = 'civicrm_entity.reviewed_schema';
  private const string KEY = 'base_fields';
  private const int VERSION = 1;

  public function __construct(private readonly KeyValueFactoryInterface $keyValueFactory) {
  }

  /**
   * Compares live base fields with the explicitly reviewed schema.
   *
   * @param string $entityType
   *   The CiviCRM Entity type ID.
   * @param array<string, object> $definitions
   *   Field definitions keyed by field name.
   *
   * @return array{status: string, changes: array}
   *   The reviewed state and additions, removals, and changed dimensions.
   */
  public function compare(string $entityType, array $definitions): array {
    $baseline = $this->baseline();
    if ($baseline === NULL || !isset($baseline['entities'][$entityType])) {
      return ['status' => 'unreviewed', 'changes' => []];
    }

    $reviewed = $baseline['entities'][$entityType];
    $live = $this->signatures($definitions);
    $changes = [
      'added' => array_values(array_diff(array_keys($live), array_keys($reviewed))),
      'removed' => array_values(array_diff(array_keys($reviewed), array_keys($live))),
      'changed' => [],
    ];
    foreach (array_intersect(array_keys($reviewed), array_keys($live)) as $name) {
      $dimensions = [];
      foreach (array_keys($this->emptySignature()) as $dimension) {
        if ($reviewed[$name][$dimension] !== $live[$name][$dimension]) {
          $dimensions[$dimension] = [
            'before' => $reviewed[$name][$dimension],
            'after' => $live[$name][$dimension],
          ];
        }
      }
      if ($dimensions) {
        $changes['changed'][$name] = $dimensions;
      }
    }
    return [
      'status' => $changes['added'] || $changes['removed'] || $changes['changed'] ? 'drift' : 'ok',
      'changes' => $changes,
    ];
  }

  /**
   * Replaces reviewed snapshots for the explicitly named entity types.
   *
   * @param array<string, array<string, object>> $entities
   *   Field definitions keyed by entity type and field name.
   * @param int|null $reviewedAt
   *   The acceptance timestamp, or NULL for the current time.
   */
  public function accept(array $entities, ?int $reviewedAt = NULL): void {
    $baseline = $this->baseline() ?? [
      'version' => self::VERSION,
      'reviewed_at' => 0,
      'entities' => [],
    ];
    foreach ($entities as $entityType => $definitions) {
      $baseline['entities'][$entityType] = $this->signatures($definitions);
    }
    ksort($baseline['entities']);
    $baseline['reviewed_at'] = $reviewedAt ?? time();
    $this->keyValueFactory->get(self::COLLECTION)->set(self::KEY, $baseline);
  }

  /**
   * Removes this module's reviewed schema record on uninstall.
   */
  public function delete(): void {
    $this->keyValueFactory->get(self::COLLECTION)->delete(self::KEY);
  }

  /**
   * Returns a valid reviewed schema, never attempting to repair stored data.
   */
  private function baseline(): ?array {
    $baseline = $this->keyValueFactory->get(self::COLLECTION)->get(self::KEY);
    if (!is_array($baseline) || array_keys($baseline) !== ['version', 'reviewed_at', 'entities']
      || ($baseline['version'] ?? NULL) !== self::VERSION
      || !is_int($baseline['reviewed_at'] ?? NULL) || !is_array($baseline['entities'] ?? NULL)) {
      return NULL;
    }
    foreach ($baseline['entities'] as $entityType => $fields) {
      if (!is_string($entityType) || !is_array($fields)) {
        return NULL;
      }
      foreach ($fields as $name => $signature) {
        if (!is_string($name) || !$this->isSignature($signature)) {
          return NULL;
        }
      }
    }
    return $baseline;
  }

  /**
   * Converts definitions to the portable scalar form used in the baseline.
   *
   * @param array<string, object> $definitions
   *   Field definitions keyed by field name.
   *
   * @return array<string, array<string, bool|int|string>>
   *   Sorted scalar field signatures keyed by field name.
   */
  private function signatures(array $definitions): array {
    $signatures = [];
    foreach ($definitions as $name => $definition) {
      $signatures[$name] = [
        'type' => (string) $definition->getType(),
        'target_type' => (string) ($definition->getSetting('target_type') ?? ''),
        'datetime_type' => (string) ($definition->getSetting('datetime_type') ?? ''),
        'cardinality' => (int) $definition->getCardinality(),
        'custom_storage' => (bool) $definition->hasCustomStorage(),
        'allowed_values_function' => (string) ($definition->getSetting('allowed_values_function') ?? ''),
      ];
    }
    ksort($signatures);
    return $signatures;
  }

  /**
   * Tests whether a stored field signature is complete and scalar.
   */
  private function isSignature(mixed $signature): bool {
    if (!is_array($signature) || array_keys($signature) !== array_keys($this->emptySignature())) {
      return FALSE;
    }
    return is_string($signature['type'])
      && is_string($signature['target_type'])
      && is_string($signature['datetime_type'])
      && is_int($signature['cardinality'])
      && is_bool($signature['custom_storage'])
      && is_string($signature['allowed_values_function']);
  }

  /**
   * Provides ordered signature keys for validation and comparison.
   */
  private function emptySignature(): array {
    return [
      'type' => '',
      'target_type' => '',
      'datetime_type' => '',
      'cardinality' => 0,
      'custom_storage' => FALSE,
      'allowed_values_function' => '',
    ];
  }

}
