<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Civi\Core\Event\GenericHookEvent;
use Drupal\civicrm_entity\CiviEntityStorage;
use Drupal\civicrm_entity\Entity\CivicrmCustomRecord;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

/**
 * Forwards CiviCRM's writes of custom records to Drupal's entity hooks.
 *
 * A record created or edited anywhere in CiviCRM -- API3, API4, its own
 * screens -- reaches no hook_civicrm_pre or hook_civicrm_post, only
 * hook_civicrm_customPre and hook_civicrm_custom, which name the group and
 * the parent. An edit's fields carry the record's ID; a create's do not, so
 * the new record is the parent's newest. A delete from CiviCRM's screens fires
 * hook_civicrm_custom alone, after the row is gone, naming the record. An API4
 * delete fires pre and post as Custom_<Group>, which CiviCrmEventSubscriber
 * forwards like any other entity's.
 *
 * Drupal fires the hooks itself for a record it writes, so those writes are
 * not forwarded again.
 *
 * @see \CRM_Core_BAO_CustomValueTable::create()
 * @see \CRM_Core_BAO_CustomValue::deleteCustomValue()
 * @see \Drupal\civicrm_entity\EventSubscriber\CiviCrmEventSubscriber
 * @see docs/multi-record-phase-2-plan.md
 */
final class CustomRecordHookSubscriber implements EventSubscriberInterface {

  /**
   * Records written in this request, between the pre and the post hook.
   *
   * @var array<string, array{entity: \Drupal\Core\Entity\EntityInterface, original: ?\Drupal\Core\Entity\EntityInterface}>
   */
  private array $pending = [];

  /**
   * Records about to be deleted from CiviCRM's screens, by record type and ID.
   *
   * @var array<string, \Drupal\Core\Entity\EntityInterface>
   */
  private array $deleting = [];

  public function __construct(
    private readonly ConfigFactoryInterface $configFactory,
    private readonly EntityTypeManagerInterface $entityTypeManager,
    private readonly LoggerInterface $logger,
  ) {
  }

  /**
   * {@inheritdoc}
   *
   * The post hook runs after CiviCrmEventSubscriber's, which discards the
   * cached record, so the record is read as saved; the screens' delete is
   * also seen before it, while the record may still be cached.
   */
  public static function getSubscribedEvents(): array {
    return [
      'hook_civicrm_customPre' => ['onCustomPre', 0],
      'hook_civicrm_custom' => [
        ['captureDeleted', 100],
        ['onCustom', -100],
      ],
    ];
  }

  /**
   * Responds before CiviCRM writes a record.
   */
  public function onCustomPre(GenericHookEvent $event): void {
    if (!in_array($event->op, ['create', 'edit'], TRUE) || !($target = $this->target((int) $event->groupID))) {
      return;
    }
    [$entity_type_id, $storage] = $target;
    try {
      $fields = is_array($event->params) ? $event->params : [];
      if ($event->op === 'edit') {
        $id = $this->recordId($fields);
        $entity = $id ? $storage->load($id) : NULL;
        $original = $id ? $storage->loadUnchanged($id) : NULL;
      }
      else {
        $entity = $storage->create($this->values($fields) + ['entity_id' => (int) $event->entityID]);
        $original = NULL;
      }
      if (!$entity instanceof EntityInterface) {
        return;
      }
      $entity->setOriginal($original);
      $storage->civiPreSave($entity);
      $this->pending[$this->key($entity_type_id, $event)] = ['entity' => $entity, 'original' => $original];
    }
    catch (\Throwable $throwable) {
      $this->logger->error('Could not forward the presave of a @type record: @message', [
        '@type' => $entity_type_id,
        '@message' => $throwable->getMessage(),
      ]);
    }
  }

  /**
   * Keeps a record deleted from CiviCRM's screens, while it may be cached.
   */
  public function captureDeleted(GenericHookEvent $event): void {
    if ($event->op !== 'delete' || !is_numeric($event->params) || !($target = $this->target((int) $event->groupID))) {
      return;
    }
    [$entity_type_id, $storage] = $target;
    $id = (int) $event->params;
    // The row is gone; only a cached copy is still whole.
    $entity = $storage->load($id) ?? $storage->create(['id' => $id, 'entity_id' => (int) $event->entityID]);
    $this->deleting[$entity_type_id . ':' . $id] = $entity;
  }

  /**
   * Responds after CiviCRM writes or deletes a record.
   */
  public function onCustom(GenericHookEvent $event): void {
    if (!($target = $this->target((int) $event->groupID))) {
      return;
    }
    [$entity_type_id, $storage] = $target;
    try {
      if ($event->op === 'delete' && is_numeric($event->params)) {
        $key = $entity_type_id . ':' . (int) $event->params;
        $entity = $this->deleting[$key] ?? NULL;
        unset($this->deleting[$key]);
        if ($entity) {
          $storage->civiPostDelete($entity);
        }
        return;
      }
      if (!in_array($event->op, ['create', 'edit'], TRUE)) {
        return;
      }
      $key = $this->key($entity_type_id, $event);
      $pending = $this->pending[$key] ?? NULL;
      unset($this->pending[$key]);
      $id = $event->op === 'edit'
        ? $this->recordId(is_array($event->params) ? $event->params : [])
        : $this->newestRecordId($entity_type_id, (int) $event->entityID);
      if (!$id) {
        return;
      }
      $storage->resetCache([$id]);
      $entity = $storage->load($id);
      if (!$entity instanceof EntityInterface) {
        return;
      }
      $entity->setOriginal($pending['original'] ?? NULL);
      $storage->civiPostSave($entity, $event->op === 'edit');
    }
    catch (\Throwable $throwable) {
      $this->logger->error('Could not forward the save of a @type record: @message', [
        '@type' => $entity_type_id,
        '@message' => $throwable->getMessage(),
      ]);
    }
  }

  /**
   * The record type and storage of a group, when its writes are forwarded.
   *
   * @return array{0: string, 1: \Drupal\civicrm_entity\CiviEntityStorage}|null
   *   The record type ID and storage, or NULL.
   */
  private function target(int $groupId): ?array {
    // Drupal fires these hooks itself for a record it saves or deletes.
    if (CivicrmCustomRecord::isDrupalWriting()) {
      return NULL;
    }
    $settings = $this->configFactory->get('civicrm_entity.settings');
    if ($settings->get('disable_hooks')) {
      return NULL;
    }
    foreach (SupportedEntities::getInfo() as $entity_type_id => $info) {
      if ((int) ($info['custom record']['group_id'] ?? 0) !== $groupId) {
        continue;
      }
      // A record type has no switch of its own: it follows its parent's.
      $disabled = $settings->get('disable_hooks_per_type') ?: [];
      if (!empty($disabled[$entity_type_id]) || !empty($disabled[$info['custom record']['parent']])) {
        return NULL;
      }
      $entity_type_manager = $this->currentEntityTypeManager();
      if (!$entity_type_manager->hasDefinition($entity_type_id)) {
        return NULL;
      }
      $storage = $entity_type_manager->getStorage($entity_type_id);
      return $storage instanceof CiviEntityStorage ? [$entity_type_id, $storage] : NULL;
    }
    return NULL;
  }

  /**
   * The entity type manager of the active Drupal container.
   *
   * CiviCRM's dispatcher can outlive a rebuilt Drupal container, and with it
   * this subscriber, as CiviCrmEventSubscriber::currentEntityTypeManager()
   * explains.
   */
  private function currentEntityTypeManager(): EntityTypeManagerInterface {
    return \Drupal::hasService('entity_type.manager')
      ? \Drupal::entityTypeManager()
      : $this->entityTypeManager;
  }

  /**
   * The record an edit names.
   */
  private function recordId(array $fields): ?int {
    foreach ($fields as $field) {
      if (is_array($field) && !empty($field['id']) && (int) $field['id'] > 0) {
        return (int) $field['id'];
      }
    }
    return NULL;
  }

  /**
   * The parent's newest record, which a create has just inserted.
   */
  private function newestRecordId(string $entity_type_id, int $parentId): ?int {
    $ids = $this->currentEntityTypeManager()->getStorage($entity_type_id)->getQuery()
      ->accessCheck(FALSE)
      ->condition('entity_id', $parentId)
      ->sort('id', 'DESC')
      ->range(0, 1)
      ->execute();
    return $ids ? (int) reset($ids) : NULL;
  }

  /**
   * A create's field values, by `custom_N`.
   */
  private function values(array $fields): array {
    $values = [];
    foreach ($fields as $field) {
      if (is_array($field) && !empty($field['custom_field_id']) && array_key_exists('value', $field)) {
        $values['custom_' . $field['custom_field_id']] = $field['value'];
      }
    }
    return $values;
  }

  /**
   * Pairs a pre hook with its post hook.
   */
  private function key(string $entity_type_id, GenericHookEvent $event): string {
    $id = $event->op === 'edit' ? $this->recordId(is_array($event->params) ? $event->params : []) : 'new';
    return implode(':', [$entity_type_id, (int) $event->entityID, $id]);
  }

}
