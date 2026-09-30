<?php

namespace Drupal\civicrm_entity\Api\Write;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * The write adapters, keyed by the API3 entity name each one serves.
 *
 * The container hands the tagged services over as a lazy iterator, so nothing
 * is instantiated until the first lookup; the index is built once, on that
 * lookup. Keying is the adapter's own business (getEntity()) rather than a
 * tag attribute, so a collection built from a plain array behaves the same
 * as one built by the container.
 */
final class Api4WriteAdapterCollection {

  /**
   * Adapters by API3 entity name, or NULL before the first lookup.
   *
   * @var \Drupal\civicrm_entity\Api\Write\Api4WriteAdapterInterface[]|null
   */
  private ?array $byEntity = NULL;

  /**
   * Constructs the collection.
   *
   * @param iterable<\Drupal\civicrm_entity\Api\Write\Api4WriteAdapterInterface> $adapters
   *   The adapters, in any order.
   */
  public function __construct(
    #[AutowireIterator(tag: 'civicrm_entity.api4_write_adapter')]
    private readonly iterable $adapters,
  ) {
  }

  /**
   * Returns the adapter for an API3 entity name, or NULL if there is none.
   */
  public function get(string $entity): ?Api4WriteAdapterInterface {
    return $this->index()[$entity] ?? NULL;
  }

  /**
   * Returns the stable fields an entity's adapter implements.
   *
   * @return string[]
   *   The adapter's declared fields, or an empty list without an adapter.
   */
  public function getAdapterFields(string $entity): array {
    return $this->get($entity)?->getAdapterFields() ?? [];
  }

  /**
   * Builds the index on first use.
   *
   * @return \Drupal\civicrm_entity\Api\Write\Api4WriteAdapterInterface[]
   *   Adapters keyed by API3 entity name.
   *
   * @throws \LogicException
   *   When two adapters claim the same entity.
   */
  private function index(): array {
    if ($this->byEntity !== NULL) {
      return $this->byEntity;
    }
    $byEntity = [];
    foreach ($this->adapters as $adapter) {
      $entity = $adapter->getEntity();
      if (isset($byEntity[$entity])) {
        throw new \LogicException(sprintf(
          'Two API4 write adapters claim the entity "%s": %s and %s.',
          $entity,
          $byEntity[$entity]::class,
          $adapter::class,
        ));
      }
      $byEntity[$entity] = $adapter;
    }
    return $this->byEntity = $byEntity;
  }

}
