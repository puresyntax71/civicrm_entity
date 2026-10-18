<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Access;

use Drupal\civicrm\Civicrm;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * CiviCRM's rule for a custom group: all custom data, or an ACL granting it.
 *
 * CiviCRM shows a custom group, and lets its values be changed, to a contact
 * who may access all custom data or whom an ACL grants the group. The records
 * of a multi-record group follow it (CustomRecordAccessHandler), and so do
 * the custom fields of the entity a group extends (CivicrmEntityAccessHandler).
 *
 * @see \CRM_Core_Permission::customGroup()
 * @see docs/outstanding-punch-list.md J10
 */
final class CustomGroupAccess {

  /**
   * The CiviCRM permissions that open every custom group.
   *
   * @see \CRM_Core_Permission::customGroupAdmin()
   */
  private const array ALL_CUSTOM_DATA = ['access all custom data', 'administer CiviCRM data'];

  public function __construct(
    private readonly Civicrm $civicrm,
  ) {}

  /**
   * Checks an account's access to a custom group.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param int|string $group_id
   *   The custom group's ID.
   * @param bool $edit
   *   TRUE for edit rights, FALSE for view rights.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   Allowed, or neutral.
   */
  public function access(AccountInterface $account, int|string $group_id, bool $edit): AccessResultInterface {
    foreach (self::ALL_CUSTOM_DATA as $permission) {
      if ($account->hasPermission($permission)) {
        return AccessResult::allowed()->cachePerPermissions();
      }
    }
    // An ACL is granted to a contact. CiviCRM reads a missing contact as the
    // logged-in user, which is not the account asked about, so an account
    // with no contact gets no ACL.
    $contact_id = $this->contactId($account);
    if ($contact_id === NULL) {
      return AccessResult::neutral()->cachePerUser();
    }
    $type = $edit ? \CRM_Core_Permission::EDIT : \CRM_Core_Permission::VIEW;
    $groups = \CRM_Core_Permission::customGroup($type, FALSE, $contact_id);
    return AccessResult::allowedIf(in_array((int) $group_id, array_map('intval', $groups), TRUE))
      ->cachePerUser();
  }

  /**
   * The CiviCRM contact of a Drupal account, if it has one.
   */
  private function contactId(AccountInterface $account): ?int {
    if ($account->isAnonymous()) {
      return NULL;
    }
    $this->civicrm->initialize();
    $contact_id = \CRM_Core_BAO_UFMatch::getContactId($account->id());
    return $contact_id ? (int) $contact_id : NULL;
  }

}
