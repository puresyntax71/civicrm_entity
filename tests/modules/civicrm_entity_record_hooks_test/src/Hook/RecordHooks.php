<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity_record_hooks_test\Hook;

use Drupal\civicrm_entity\CiviEntityStorage;
use Drupal\civicrm_entity_record_hooks_test\LoadCountingStorage;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Logs the entity hooks fired for CiviCRM Entity types.
 *
 * Records of multi-record custom groups unless a test names other types. The
 * storages' loads are counted too.
 *
 * @see \Drupal\civicrm_entity_record_hooks_test\LoadCountingStorage
 */
class RecordHooks {

  /**
   * The state key holding the log.
   */
  public const string LOG = 'civicrm_entity_record_hooks_test.log';

  /**
   * The state key holding the entity type ID prefix to log.
   */
  public const string PREFIX = 'civicrm_entity_record_hooks_test.prefix';

  /**
   * The state key naming a field whose value is logged with each hook.
   */
  public const string FIELD = 'civicrm_entity_record_hooks_test.field';

  public function __construct(
    protected StateInterface $state,
  ) {
  }

  /**
   * Implements hook_entity_type_alter().
   *
   * Counts the loads of every CiviCRM entity type's storage.
   */
  #[Hook('entity_type_alter')]
  public function entityTypeAlter(array &$entity_types): void {
    foreach ($entity_types as $entity_type) {
      if ($entity_type->getStorageClass() === CiviEntityStorage::class) {
        $entity_type->setStorageClass(LoadCountingStorage::class);
      }
    }
  }

  /**
   * Implements hook_entity_presave().
   */
  #[Hook('entity_presave')]
  public function presave(EntityInterface $entity): void {
    $this->log('presave', $entity);
  }

  /**
   * Implements hook_entity_insert().
   */
  #[Hook('entity_insert')]
  public function insert(EntityInterface $entity): void {
    $this->log('insert', $entity);
  }

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function update(EntityInterface $entity): void {
    $this->log('update', $entity);
  }

  /**
   * Implements hook_entity_predelete().
   */
  #[Hook('entity_predelete')]
  public function predelete(EntityInterface $entity): void {
    $this->log('predelete', $entity);
  }

  /**
   * Implements hook_entity_delete().
   */
  #[Hook('entity_delete')]
  public function delete(EntityInterface $entity): void {
    $this->log('delete', $entity);
  }

  /**
   * Appends one hook to the log, for the entity types under test only.
   */
  private function log(string $hook, EntityInterface $entity): void {
    if (!str_starts_with($entity->getEntityTypeId(), $this->state->get(self::PREFIX, 'civicrm_cv_'))) {
      return;
    }
    $entry = $hook . ':' . ($entity->id() ?? 'new');
    $field = $this->state->get(self::FIELD);
    if ($field && $entity instanceof FieldableEntityInterface && $entity->hasField($field)) {
      $entry .= '[' . $entity->get($field)->value . ']';
    }
    $log = $this->state->get(self::LOG, []);
    $log[] = $entry;
    $this->state->set(self::LOG, $log);
  }

}
