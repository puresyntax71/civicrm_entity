<?php

namespace Drupal\civicrm_entity;

use Drupal\civicrm_entity\Access\CustomGroupAccess;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityAccessControlHandler;
use Drupal\Core\Entity\EntityHandlerInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Field\FieldDefinitionInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Entity access handler for CiviCRM entities.
 *
 * @phpstan-consistent-constructor
 */
class CivicrmEntityAccessHandler extends EntityAccessControlHandler implements EntityHandlerInterface {

  /**
   * The CiviCRM entity info.
   *
   * @var array
   */
  protected $civicrmEntityInfo;

  /**
   * Class constructor.
   *
   * @param \Drupal\Core\Entity\EntityTypeInterface $entity_type
   *   The entity type object.
   * @param \Drupal\civicrm_entity\Access\CustomGroupAccess $customGroupAccess
   *   CiviCRM's rule for custom groups.
   * @param \Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface $capabilityRegistry
   *   The backend settings.
   */
  public function __construct(
    EntityTypeInterface $entity_type,
    protected CustomGroupAccess $customGroupAccess,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
  ) {
    parent::__construct($entity_type);
    $this->civicrmEntityInfo = SupportedEntities::getInfo();
  }

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    return new static(
      $entity_type,
      $container->get('civicrm_entity.custom_group_access'),
      $container->get('civicrm_entity.capability_registry'),
    );
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $account = $this->prepareUser($account);
    /** @var \Drupal\Core\Access\AccessResult $result */
    $result = parent::checkAccess($entity, $operation, $account);

    if ($result->isNeutral()) {
      return $this->checkEntityPermissions($entity, $operation, $account);
    }

    return $result;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    $result = parent::checkCreateAccess($account, $context, $entity_bundle);
    if ($result->isNeutral()) {
      $permissions = $this->civicrmEntityInfo[$this->entityTypeId]['permissions']['create'];
      $result = AccessResult::allowedIfHasPermissions($account, $permissions, 'OR');
    }

    return $result;
  }

  /**
   * {@inheritdoc}
   *
   * A custom field shows, and takes a value, only for whom CiviCRM shows its
   * group: all custom data, or an ACL granting the group, as CiviCRM's own
   * screens and a record of a multi-record group have it. Refused, it is
   * forbidden, so no other module's grant reopens it. `api3` keeps 4.0.x,
   * where any custom field is as visible as its entity.
   *
   * A record's own fields too. The record's access asks the same of its
   * group, but Views lists records without asking it; Views does ask a
   * column's field access, and leaves the column out.
   *
   * @see \Drupal\civicrm_entity\Access\CustomGroupAccess
   */
  protected function checkFieldAccess($operation, FieldDefinitionInterface $field_definition, AccountInterface $account, ?FieldItemListInterface $items = NULL): AccessResultInterface {
    $result = parent::checkFieldAccess($operation, $field_definition, $account, $items);
    $group_id = $field_definition->getSetting('civicrm_entity_field_metadata')['custom_group_id'] ?? NULL;
    if ($group_id === NULL || $this->capabilityRegistry->getMode() === CiviEntityCapabilityRegistryInterface::MODE_API3) {
      return $result;
    }

    $admin = $this->entityType->getAdminPermission();
    if ($admin && $account->hasPermission($admin)) {
      return $result->andIf(AccessResult::allowed()->cachePerPermissions());
    }
    $group = $this->customGroupAccess->access($account, $group_id, $operation === 'edit');
    return $result->andIf($group->isAllowed()
      ? $group
      : AccessResult::forbidden('CiviCRM does not show this custom group to the account.')->addCacheableDependency($group));
  }

  /**
   * Checks whether an account may act on entities of this type at all.
   *
   * Access to a CiviCRM Entity type is decided by permission, whichever the
   * entity, so an access-checked entity query applies the view access to the
   * whole query, and a record's add form the update access of its parent
   * type. Like checkAccess(): the type's administrative permission, or one of
   * its permissions for the operation.
   *
   * @param string $operation
   *   The operation: 'view', 'update' or 'delete'.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   *
   * @see \Drupal\civicrm_entity\Entity\Query\CiviCRM\Query::execute()
   */
  public function typeAccess(string $operation, AccountInterface $account): AccessResultInterface {
    $account = $this->prepareUser($account);
    $admin = $this->entityType->getAdminPermission();
    if ($admin && $account->hasPermission($admin)) {
      return AccessResult::allowed()->cachePerPermissions();
    }
    return AccessResult::allowedIfHasPermissions($account, $this->civicrmEntityInfo[$this->entityTypeId]['permissions'][$operation] ?? [], 'OR');
  }

  /**
   * Checks the entity operation and bundle permissions.
   *
   * @param \Drupal\Core\Entity\EntityInterface $entity
   *   The entity for which to check access.
   * @param string $operation
   *   The entity operation. Usually one of 'view', 'view label', 'update' or
   *   'delete'.
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The user for which to check access.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  protected function checkEntityPermissions(EntityInterface $entity, $operation, AccountInterface $account) {
    $permissions = [];
    if (!empty($this->civicrmEntityInfo[$this->entityTypeId]['permissions'][$operation])) {
      $permissions = $this->civicrmEntityInfo[$this->entityTypeId]['permissions'][$operation];
    }
    return AccessResult::allowedIfHasPermissions($account, $permissions, 'OR');
  }

}
