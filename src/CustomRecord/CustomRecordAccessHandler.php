<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\civicrm_entity\CivicrmEntityAccessHandler;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Access to the records of a multi-record custom group (decision 5).
 *
 * A record is part of its parent, so access to the parent comes first: view
 * access to view a record, update access to create, edit or delete one. Then
 * CiviCRM's own rule for the group: it shows a custom group to a contact who
 * may access all custom data, or whom an ACL grants the group. Both must
 * allow.
 *
 * @see \Drupal\civicrm_entity\Access\CustomGroupAccess
 * @see docs/multi-record-phase-2-plan.md
 */
final class CustomRecordAccessHandler extends CivicrmEntityAccessHandler {

  /**
   * The entity type manager, for the parent and its access.
   */
  protected EntityTypeManagerInterface $entityTypeManager;

  /**
   * {@inheritdoc}
   */
  public static function createInstance(ContainerInterface $container, EntityTypeInterface $entity_type): static {
    $instance = parent::createInstance($container, $entity_type);
    $instance->entityTypeManager = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkAccess(EntityInterface $entity, $operation, AccountInterface $account): AccessResultInterface {
    $account = $this->prepareUser($account);
    if ($operation === 'delete' && $entity->isNew()) {
      return AccessResult::forbidden()->addCacheableDependency($entity);
    }
    // The administrative permission, as for every CiviCRM Entity type. Not
    // the parent class's permission lists: those are the parent type's, and
    // would open a group to anyone who may view its parents.
    $admin = $this->entityType->getAdminPermission();
    if ($admin && $account->hasPermission($admin)) {
      return AccessResult::allowed()->cachePerPermissions();
    }

    $parent = $entity->get('entity_id')->entity;
    $edit = !in_array($operation, ['view', 'view label'], TRUE);
    if (!$parent instanceof EntityInterface) {
      return AccessResult::neutral()->addCacheableDependency($entity);
    }
    return $parent->access($edit ? 'update' : 'view', $account, TRUE)
      ->andIf($this->groupAccess($account, $edit))
      ->addCacheableDependency($entity);
  }

  /**
   * {@inheritdoc}
   *
   * The parent type's access, then the group's rule, as checkAccess() asks of
   * each record: neither depends on which record. Editing or deleting any
   * record needs the parent type's update access, as checkAccess() asks.
   */
  public function typeAccess(string $operation, AccountInterface $account): AccessResultInterface {
    $account = $this->prepareUser($account);
    $admin = $this->entityType->getAdminPermission();
    if ($admin && $account->hasPermission($admin)) {
      return AccessResult::allowed()->cachePerPermissions();
    }
    $edit = $operation !== 'view';
    return $this->parentTypeAccess($edit ? 'update' : 'view', $account)->andIf($this->groupAccess($account, $edit));
  }

  /**
   * {@inheritdoc}
   *
   * A parent passed as `entity_id` in the context must allow update. Without
   * one, as when the add form's route is checked, the account must be able to
   * update a parent of the type at all (punch list J9); the parent chosen on
   * the form is checked when it is submitted. Either way, the group's rule
   * for editing.
   */
  protected function checkCreateAccess(AccountInterface $account, array $context, $entity_bundle = NULL): AccessResultInterface {
    $admin = $this->entityType->getAdminPermission();
    if ($admin && $account->hasPermission($admin)) {
      return AccessResult::allowed()->cachePerPermissions();
    }
    $result = $this->groupAccess($account, TRUE);
    $parent_id = $context['entity_id'] ?? NULL;
    if ($parent_id === NULL || $parent_id === '') {
      return $this->parentTypeAccess('update', $account)->andIf($result);
    }
    $parent_type = $this->entityType->get('civicrm_custom_record')['parent'] ?? NULL;
    $parent = $parent_type ? $this->entityTypeManager->getStorage($parent_type)->load($parent_id) : NULL;
    return $parent
      ? $parent->access('update', $account, TRUE)->andIf($result)
      : AccessResult::neutral();
  }

  /**
   * The parent type's access for an operation, whichever the parent.
   */
  protected function parentTypeAccess(string $operation, AccountInterface $account): AccessResultInterface {
    $parent_type = $this->entityType->get('civicrm_custom_record')['parent'] ?? NULL;
    $parent_access = $parent_type ? $this->entityTypeManager->getAccessControlHandler($parent_type) : NULL;
    return $parent_access instanceof CivicrmEntityAccessHandler
      ? $parent_access->typeAccess($operation, $account)
      : AccessResult::neutral();
  }

  /**
   * CiviCRM's rule for the group: all custom data, or an ACL granting it.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param bool $edit
   *   TRUE for edit rights, FALSE for view rights.
   */
  protected function groupAccess(AccountInterface $account, bool $edit): AccessResultInterface {
    $group_id = $this->entityType->get('civicrm_custom_record')['group_id'] ?? NULL;
    return $group_id === NULL
      ? AccessResult::neutral()->cachePerUser()
      : $this->customGroupAccess->access($account, $group_id, $edit);
  }

}
