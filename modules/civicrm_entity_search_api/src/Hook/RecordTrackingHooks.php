<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity_search_api\Hook;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\search_api\IndexInterface;
use Drupal\search_api\Plugin\search_api\datasource\ContentEntityTrackingManager;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Queues a record's parent for reindexing when the record changes.
 *
 * A parent's multi-record custom fields are computed lists of its records'
 * values. Search API takes a record's change as the record's alone, so an
 * index would keep the parent's old lists until the parent itself changed.
 *
 * A record written in CiviCRM reaches these hooks through the forwarding of
 * Drupal's entity hooks.
 *
 * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordHookSubscriber
 */
final class RecordTrackingHooks {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
    #[Autowire(service: 'search_api.entity_datasource.tracking_manager')]
    private readonly ContentEntityTrackingManager $trackingManager,
  ) {
  }

  /**
   * Implements hook_entity_insert().
   */
  #[Hook('entity_insert')]
  public function entityInsert(EntityInterface $entity): void {
    $this->trackParents($entity);
  }

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function entityUpdate(EntityInterface $entity): void {
    $this->trackParents($entity, $entity->getOriginal());
  }

  /**
   * Implements hook_entity_delete().
   */
  #[Hook('entity_delete')]
  public function entityDelete(EntityInterface $entity): void {
    $this->trackParents($entity);
  }

  /**
   * Queues the parent of a record, and its former parent, if it had another.
   */
  private function trackParents(EntityInterface $record, ?EntityInterface $original = NULL): void {
    $parent_type = $record->getEntityType()->get('civicrm_custom_record')['parent'] ?? NULL;
    if (!$parent_type || !empty($record->search_api_skip_tracking)) {
      return;
    }
    // Loading a parent asks CiviCRM, so first see whether an index has any.
    $datasource_id = 'entity:' . $parent_type;
    $indexes = $this->entityTypeManager->getStorage('search_api_index')->loadMultiple();
    if (!array_filter($indexes, static fn(IndexInterface $index) => $index->status() && $index->isValidDatasource($datasource_id))) {
      return;
    }
    $ids = [];
    foreach ([$record, $original] as $entity) {
      if ($entity instanceof ContentEntityInterface && ($id = $entity->get('entity_id')->target_id)) {
        $ids[$id] = $id;
      }
    }
    foreach ($this->entityTypeManager->getStorage($parent_type)->loadMultiple($ids) as $parent) {
      if ($parent instanceof ContentEntityInterface) {
        $this->trackingManager->trackEntityChange($parent);
      }
    }
  }

}
