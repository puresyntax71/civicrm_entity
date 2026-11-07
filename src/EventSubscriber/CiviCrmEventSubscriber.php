<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\EventSubscriber;

use Civi\Core\Event\GenericHookEvent;
use Civi\Core\Event\PostEvent;
use Civi\Core\Event\PreEvent;
use Drupal\civicrm_entity\Cache\CacheInvalidatorInterface;
use Drupal\civicrm_entity\CiviEntityStorage;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Cache\CacheTagsInvalidatorInterface;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityBase;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Responds to events dispatched by CiviCRM's Symfony event dispatcher.
 */
final class CiviCrmEventSubscriber implements EventSubscriberInterface {

  /**
   * Entities stashed before deletion, keyed by CiviCRM entity name and ID.
   *
   * @var array<string, array<int|string, \Drupal\Core\Entity\EntityInterface>>
   */
  private array $stashedEntities = [];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly CacheInvalidatorInterface $cacheInvalidator,
    private readonly CacheTagsInvalidatorInterface $cacheTagsInvalidator,
    private readonly LoggerInterface $logger,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents(): array {
    return [
      'hook_civicrm_pre' => 'onPre',
      'hook_civicrm_post' => 'onPost',
      'hook_civicrm_merge' => 'onMerge',
      'hook_civicrm_custom' => 'onCustom',
      'civi.core.clearcache' => 'onClearCache',
    ];
  }

  /**
   * Responds before a CiviCRM entity is written.
   */
  public function onPre(PreEvent $event): void {
    $this->cacheInvalidator->capture($event->entity, $event->id);

    if ($this->hooksDisabled()) {
      return;
    }

    $operation = $event->action;
    if (!in_array($operation, ['create', 'edit', 'delete', 'restore'], TRUE)) {
      return;
    }

    $entity_type_id = SupportedEntities::getEntityType($event->entity);
    if (!$entity_type_id || $this->hooksDisabledFor($entity_type_id)) {
      return;
    }

    $storage = $this->currentEntityTypeManager()->getStorage($entity_type_id);
    if (!$storage instanceof CiviEntityStorage) {
      return;
    }

    $entity_id = $event->id;
    if ($operation === 'create') {
      $entity = $storage->create($event->params);
    }
    elseif (empty($entity_id)) {
      // CiviCRM sometimes invokes the delete hook without an ID.
      return;
    }
    else {
      if ($event->entity === 'EntityTag') {
        $params = $event->params;
        if (isset($params['entity_id'], $params['entity_table'])) {
          $entity_id = $storage->getEntityTagEntityId($params['entity_id'], $params['entity_table']);
        }
        elseif (isset($params[0][0], $params[1])) {
          $entity_id = $storage->getEntityTagEntityId($params[0][0], $params[1]);
        }
        else {
          $entity_id = $params['id'];
        }
      }
      // Drupal fires the hooks of its own update or delete. Loading the entity
      // for them would also replace the unchanged copy Drupal holds.
      if ($storage->isDrupalWritingId($entity_id)) {
        return;
      }
      $entity = $storage->load($entity_id);
    }

    if (!$entity) {
      return;
    }
    if ($entity->id()) {
      $entity->setOriginal($storage->loadUnchanged($entity->id()));
    }

    if ($operation === 'delete') {
      $storage->civiPreDelete($entity);
      $this->stashedEntities[$event->entity][$entity_id] = $entity;
    }
    elseif ($this->writesBack($event)) {
      $storage->civiPreSave($entity, $event->params);
    }
    else {
      $storage->civiPreSave($entity);
    }
  }

  /**
   * Responds after a CiviCRM entity is written.
   */
  public function onPost(PostEvent $event): void {
    $this->invalidateMetadataOnChange($event->entity);
    $this->cacheInvalidator->invalidate($event->entity, $event->id, $event->object);

    if ($this->hooksDisabled()) {
      return;
    }

    $operation = $event->action;
    if (!in_array($operation, ['create', 'edit', 'delete', 'restore'], TRUE)) {
      return;
    }

    $entity_type_id = SupportedEntities::getEntityType($event->entity);
    if (!$entity_type_id || $this->hooksDisabledFor($entity_type_id)) {
      return;
    }

    $storage = $this->currentEntityTypeManager()->getStorage($entity_type_id);
    if (!$storage instanceof CiviEntityStorage) {
      return;
    }

    $object_id = $event->id;
    if (!$object_id) {
      if (!is_object($event->object) || empty($event->object->id)) {
        return;
      }
      $object_id = $event->object->id;
    }

    $entity = NULL;
    if ($operation === 'delete') {
      $entity = $this->stashedEntities[$event->entity][$object_id] ?? NULL;
    }
    elseif ($entity_type_id === 'civicrm_entity_tag' && is_array($event->object)) {
      foreach ($event->object[0] as $entity_tag) {
        $object = new \CRM_Core_BAO_EntityTag();
        $object->entity_id = $entity_tag;
        $object->entity_table = 'civicrm_contact';
        $object->tag_id = $object_id;
        if ($object->find(TRUE) && !$this->deferToDrupal($operation, $storage, $object->id)) {
          $entity = $storage->load($object->id);
          if ($entity) {
            $entity->setOriginal($storage->loadUnchanged($entity->id()));
            $this->invokePostOperation($operation, $storage, $entity);
          }
        }
      }
      return;
    }
    elseif ($this->deferToDrupal($operation, $storage, $object_id, $event->params)) {
      return;
    }
    else {
      $entity = in_array($operation, ['create', 'edit'], TRUE)
        ? $storage->claimCiviWrite($object_id, $operation === 'edit', $event->params)
        : NULL;
      if (!$entity) {
        $entity = $storage->load($object_id);
        if ($entity) {
          $entity->setOriginal($storage->loadUnchanged($entity->id()));
        }
      }
    }

    if ($entity) {
      $this->invokePostOperation($operation, $storage, $entity);
    }
    unset($this->stashedEntities[$event->entity][$object_id]);
  }

  /**
   * Updates Drupal entity references during a CiviCRM contact merge.
   */
  public function onMerge(GenericHookEvent $event): void {
    if (!empty($event->mainId) && !empty($event->otherId)) {
      $this->cacheInvalidator->invalidateMerge($event->mainId, $event->otherId);
    }
    if ($event->type !== 'sqls' || empty($event->mainId) || empty($event->otherId)) {
      return;
    }

    $entity_type_manager = $this->currentEntityTypeManager();
    $entity_reference_fields = $entity_type_manager->getStorage('field_storage_config')
      ->loadByProperties([
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'civicrm_contact'],
      ]);

    $fields_by_entity_type = [];
    foreach ($entity_reference_fields as $entity_reference_field) {
      $fields_by_entity_type[$entity_reference_field->getTargetEntityTypeId()][] = $entity_reference_field->getName();
    }

    foreach ($fields_by_entity_type as $entity_type_id => $fields) {
      foreach ($fields as $field_name) {
        try {
          $storage = $entity_type_manager->getStorage($entity_type_id);
          $ids = $storage->getQuery()
            ->condition($field_name, $event->otherId, '=')
            ->accessCheck(FALSE)
            ->execute();
          foreach ($storage->loadMultiple($ids) as $entity) {
            if (!$entity instanceof ContentEntityBase) {
              continue;
            }
            try {
              $entity->set($field_name, $event->mainId);
              $entity->save();
            }
            catch (\Exception $exception) {
              $this->logger->error($exception->getMessage());
            }
          }
        }
        catch (\Exception $exception) {
          $this->logger->error($exception->getMessage());
        }
      }
    }
  }

  /**
   * Invalidates the entity affected by a CiviCRM custom-value write.
   */
  public function onCustom(GenericHookEvent $event): void {
    $this->cacheInvalidator->invalidateCustomValue($event->groupID, $event->entityID);
  }

  /**
   * Invalidates everything built from CiviCRM metadata after a cache clear.
   *
   * CiviCRM dispatches civi.core.clearcache from its system rebuild: "Cleanup
   * caches", installing or removing an extension, a CiviCRM upgrade. None of
   * those reaches hook_civicrm_post, so this is the only signal that fields or
   * options changed underneath Drupal, or that a multi-record group came or
   * went without CiviCRM's API: a database restore or import, a reinstall, an
   * SQL edit. The entity types, base field definitions and Views data are
   * derived from the same metadata, so they go too, as they do when a custom
   * group or field is written. The same rebuild then rebuilds Drupal's routes
   * from the entity types, which must not still hold a vanished group's.
   *
   * @see \Civi\Core\Rebuilder::execute()
   */
  public function onClearCache(): void {
    $this->cacheInvalidator->invalidateSchema();
  }

  /**
   * Returns whether all Drupal entity hook forwarding is disabled.
   */
  private function hooksDisabled(): bool {
    return (bool) $this->configFactory->get('civicrm_entity.settings')->get('disable_hooks');
  }

  /**
   * Returns the entity manager from the active Drupal container.
   *
   * CiviCRM owns its event dispatcher, which can outlive a rebuilt Drupal
   * container. Resolve the current manager when an event arrives so forwarded
   * entity operations do not retain storage handlers from the old container.
   */
  private function currentEntityTypeManager(): EntityTypeManagerInterface {
    return \Drupal::hasService('entity_type.manager')
      ? \Drupal::entityTypeManager()
      : $this->entityTypeManager;
  }

  /**
   * Returns whether hook forwarding is disabled for an entity type.
   */
  private function hooksDisabledFor(string $entity_type_id): bool {
    $disabled = $this->configFactory->get('civicrm_entity.settings')->get('disable_hooks_per_type');
    return !empty($disabled[$entity_type_id]);
  }

  /**
   * Invalidates metadata cache tags affected by schema-bearing records.
   */
  private function invalidateMetadataOnChange(string $entity_name): void {
    $tags = match ($entity_name) {
      'CustomGroup', 'CustomField' => ['civicrm', 'entity_field_info', 'views_data'],
      'OptionGroup', 'OptionValue' => ['civicrm'],
      default => [],
    };
    if ($tags) {
      $this->cacheTagsInvalidator->invalidateTags($tags);
    }
  }

  /**
   * Whether presave's changes go back into CiviCRM's params for this write.
   *
   * Only for a create or update whose params describe the one record. A
   * group's contacts and an entity's tags come as lists.
   *
   * @see \Drupal\civicrm_entity\CiviEntityStorage::civiPreSave()
   */
  private function writesBack(PreEvent $event): bool {
    return in_array($event->action, ['create', 'edit'], TRUE)
      && !in_array($event->entity, ['EntityTag', 'GroupContact'], TRUE)
      && is_array($event->params)
      && $event->params
      && !array_filter(array_keys($event->params), 'is_int');
  }

  /**
   * Leaves a post hook to the write Drupal is making, if it belongs to one.
   *
   * Drupal fires the hooks of its own update or delete. A new entity's hook
   * during Drupal's create is held by the storage, which forwards it once the
   * create returns, unless the entity is Drupal's own.
   *
   * @return bool
   *   TRUE if the hook is left to Drupal's write, and nothing is to be loaded.
   */
  private function deferToDrupal(string $operation, CiviEntityStorage $storage, int|string $id, mixed $params = NULL): bool {
    return $operation === 'create' ? $storage->holdCreatedId($id, $params) : $storage->isDrupalWritingId($id);
  }

  /**
   * Invokes Drupal post-save or post-delete hooks for a CiviCRM entity.
   */
  private function invokePostOperation(string $operation, CiviEntityStorage $storage, EntityInterface $entity): void {
    if ($operation === 'delete') {
      $storage->civiPostDelete($entity);
    }
    else {
      $storage->civiPostSave($entity, $operation !== 'create');
    }
  }

}
