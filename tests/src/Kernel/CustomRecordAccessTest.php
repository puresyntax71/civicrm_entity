<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\ACL;
use Civi\Api4\ACLEntityRole;
use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Civi\Api4\Group as CiviGroup;
use Civi\Api4\GroupContact;
use Civi\Api4\OptionValue;
use Civi\Api4\UFMatch;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests access to the records of a multi-record custom group (decision 5).
 *
 * A record needs access to its parent and CiviCRM's rule for its group: all
 * custom data, or an ACL granting the group to the user's contact.
 *
 * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordAccessHandler
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordAccessTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type under test.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The group's ID.
   */
  private int $groupId;

  /**
   * A record of the group.
   */
  private int $recordId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->set('api_backend', 'api4_native')
      ->save();

    $this->groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestHonours')
      ->addValue('title', 'CE Test Honours')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first()['id'];
    CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $this->groupId,
        'name' => 'title',
        'label' => 'Title',
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute();
    $contactId = $this->createIndividual('Honoured');
    $this->recordId = (int) CustomValue::create('CeTestHonours', FALSE)
      ->setValues(['entity_id' => $contactId, 'title' => 'Medal'])
      ->execute()
      ->first()['id'];

    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
  }

  /**
   * Parent access and the group's rule must both allow.
   */
  public function testParentAccessAndAllCustomData(): void {
    $none = $this->createUser([]);
    $viewContacts = $this->createUser(['view all contacts']);
    $viewAll = $this->createUser(['view all contacts', 'access all custom data']);
    $editAll = $this->createUser(['view all contacts', 'edit all contacts', 'access all custom data']);
    $customOnly = $this->createUser(['access all custom data']);
    $admin = $this->createUser(['administer civicrm entity']);

    $this->assertAccess($none, ['view' => FALSE, 'update' => FALSE, 'delete' => FALSE]);
    // Seeing the contact is not seeing its custom data.
    $this->assertAccess($viewContacts, ['view' => FALSE, 'update' => FALSE, 'delete' => FALSE]);
    $this->assertAccess($viewAll, ['view' => TRUE, 'update' => FALSE, 'delete' => FALSE]);
    $this->assertAccess($editAll, ['view' => TRUE, 'update' => TRUE, 'delete' => TRUE]);
    // All custom data, but not the contact.
    $this->assertAccess($customOnly, ['view' => FALSE, 'update' => FALSE, 'delete' => FALSE]);
    $this->assertAccess($admin, ['view' => TRUE, 'update' => TRUE, 'delete' => TRUE]);
  }

  /**
   * A CiviCRM ACL granting the group opens it to that contact alone.
   */
  public function testAclGrantsTheGroup(): void {
    $granted = $this->createUser(['view all contacts']);
    $other = $this->createUser(['view all contacts']);
    $grantedContact = $this->linkContact($granted, 'Granted');
    $this->linkContact($other, 'Other');
    $this->grantGroup($grantedContact, 'View');

    $this->assertAccess($granted, ['view' => TRUE, 'update' => FALSE]);
    $this->assertAccess($other, ['view' => FALSE]);
  }

  /**
   * An access-checked query finds records only for who may view them.
   *
   * The same rule as each record's view access: the parent type's, then the
   * group's, by permission or ACL.
   */
  public function testQueryFollowsViewAccess(): void {
    $granted = $this->createUser(['view all contacts']);
    $this->grantGroup($this->linkContact($granted, 'Granted'), 'View');
    $expected = [
      'no permission' => [$this->createUser([]), FALSE],
      'the contacts only' => [$this->createUser(['view all contacts']), FALSE],
      'the custom data only' => [$this->createUser(['access all custom data']), FALSE],
      'both' => [$this->createUser(['view all contacts', 'access all custom data']), TRUE],
      'the contacts and the ACL' => [$granted, TRUE],
      'administer civicrm entity' => [$this->createUser(['administer civicrm entity']), TRUE],
    ];
    $storage = $this->container->get('entity_type.manager')->getStorage(self::TYPE);
    foreach ($expected as $label => [$account, $may_view]) {
      $this->setCurrentUser($account);
      $this->assertSame($may_view ? [$this->recordId] : [], array_map('intval', array_values($storage->getQuery()->accessCheck(TRUE)->execute())), $label);
      $this->assertSame([$this->recordId], array_map('intval', array_values($storage->getQuery()->accessCheck(FALSE)->execute())), "$label, unchecked");
    }
  }

  /**
   * Creating a record needs the group's edit rule, and the parent's update.
   *
   * Without a parent, as when the add form's route is checked, the update of
   * a parent of the type at all (punch list J9): CiviCRM's install grants
   * anonymous users all custom data, which alone opened every add form.
   */
  public function testCreateAccess(): void {
    $parentId = (int) $this->container->get('entity_type.manager')->getStorage(self::TYPE)->load($this->recordId)->get('entity_id')->target_id;
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler(self::TYPE);
    $customOnly = $this->createUser(['access all custom data']);
    $viewAll = $this->createUser(['view all contacts', 'access all custom data']);
    $editAll = $this->createUser(['view all contacts', 'edit all contacts', 'access all custom data']);
    $none = $this->createUser(['view all contacts', 'edit all contacts']);
    $admin = $this->createUser(['administer civicrm entity']);

    $this->assertFalse($handler->createAccess(NULL, $customOnly), 'The group alone does not open the add form.');
    $this->assertFalse($handler->createAccess(NULL, $viewAll), 'Nor with contacts that may only be viewed.');
    $this->assertTrue($handler->createAccess(NULL, $editAll), 'Contacts that may be updated, and the group.');
    $this->assertFalse($handler->createAccess(NULL, $none), 'No rule opens the group.');
    $this->assertTrue($handler->createAccess(NULL, $admin));

    $this->assertFalse($handler->createAccess(NULL, $viewAll, ['entity_id' => $parentId]), 'A parent it cannot update.');
    $this->assertTrue($handler->createAccess(NULL, $editAll, ['entity_id' => $parentId]));
    $this->assertFalse($handler->createAccess(NULL, $editAll, ['entity_id' => 999999]), 'A parent that does not exist.');
  }

  /**
   * Asserts an account's access to the record, operation by operation.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   The account.
   * @param array<string, bool> $expected
   *   Whether each operation is allowed.
   */
  private function assertAccess(AccountInterface $account, array $expected): void {
    $handler = $this->container->get('entity_type.manager')->getAccessControlHandler(self::TYPE);
    $handler->resetCache();
    $record = $this->container->get('entity_type.manager')->getStorage(self::TYPE)->load($this->recordId);
    foreach ($expected as $operation => $allowed) {
      $this->assertSame($allowed, $record->access($operation, $account), sprintf('%s for %s', $operation, implode(', ', $account->getRoles(TRUE)) ?: 'no role'));
    }
  }

  /**
   * Creates an Individual.
   */
  private function createIndividual(string $firstName): int {
    return (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', $firstName)
      ->addValue('last_name', 'Tester')
      ->execute()
      ->first()['id'];
  }

  /**
   * Gives a Drupal account a CiviCRM contact.
   *
   * On Drupal 11 the civicrm module's hook_user_insert() has already matched
   * the new account to a contact. Drupal 12 does not find that hook, which
   * lives in civicrm.user.inc, so there the account has none yet.
   */
  private function linkContact(AccountInterface $account, string $firstName): int {
    $matched = UFMatch::get(FALSE)
      ->addSelect('contact_id')
      ->addWhere('uf_id', '=', $account->id())
      ->execute()
      ->first();
    if ($matched) {
      return (int) $matched['contact_id'];
    }
    $contactId = $this->createIndividual($firstName);
    UFMatch::create(FALSE)
      ->addValue('uf_id', $account->id())
      ->addValue('uf_name', $account->getAccountName() . '@example.com')
      ->addValue('contact_id', $contactId)
      ->execute();
    return $contactId;
  }

  /**
   * Grants the custom group to one contact through a CiviCRM ACL.
   */
  private function grantGroup(int $contactId, string $operation): void {
    $role = OptionValue::create(FALSE)
      ->addValue('option_group_id:name', 'acl_role')
      ->addValue('label', 'Honours readers')
      ->addValue('name', 'honours_readers')
      ->execute()
      ->first();
    $groupId = (int) CiviGroup::create(FALSE)
      ->addValue('title', 'Honours readers')
      ->addValue('name', 'honours_readers')
      ->execute()
      ->first()['id'];
    GroupContact::create(FALSE)
      ->addValue('group_id', $groupId)
      ->addValue('contact_id', $contactId)
      ->addValue('status', 'Added')
      ->execute();
    ACLEntityRole::create(FALSE)
      ->addValue('acl_role_id', $role['value'])
      ->addValue('entity_table', 'civicrm_group')
      ->addValue('entity_id', $groupId)
      ->addValue('is_active', TRUE)
      ->execute();
    ACL::create(FALSE)
      ->addValue('name', 'Honours readers see honours')
      ->addValue('entity_table', 'civicrm_acl_role')
      ->addValue('entity_id', $role['value'])
      ->addValue('operation', $operation)
      ->addValue('object_table', 'civicrm_custom_group')
      ->addValue('object_id', $this->groupId)
      ->addValue('is_active', TRUE)
      ->execute();
    \CRM_ACL_BAO_Cache::resetCache();
    \Civi::$statics = array_diff_key(\Civi::$statics, array_flip(['CRM_ACL_API', 'CRM_ACL_BAO_ACL']));
  }

}
