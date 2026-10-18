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
 * Tests that custom fields follow their group's access rule (punch list J10).
 *
 * CiviCRM shows a custom group to whom may access all custom data, or whom
 * an ACL grants the group. A parent's custom fields, its single-record ones
 * and the lists of a multi-record group's values, follow that rule outside
 * `api3`, as the group's records already do. `api3` keeps 4.0.x.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomFieldAccessTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type of the multi-record group.
   */
  private const string RECORD_TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The contact the custom values belong to.
   */
  private int $contactId;

  /**
   * The custom groups' IDs, by name.
   *
   * @var array<string, int>
   */
  private array $groups = [];

  /**
   * The parent's list of the multi-record group's titles.
   */
  private string $titles;

  /**
   * The parent's single-record nickname.
   */
  private string $nickname;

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

    $this->titles = $this->createGroupWithField('CeTestHonours', TRUE, 'title');
    $this->nickname = $this->createGroupWithField('CeTestProfile', FALSE, 'nickname');
    $this->contactId = $this->createIndividual('Honoured');
    CustomValue::create('CeTestHonours', FALSE)
      ->setValues(['entity_id' => $this->contactId, 'title' => 'Medal'])
      ->execute();
    Contact::update(FALSE)
      ->addWhere('id', '=', $this->contactId)
      ->addValue('CeTestProfile.nickname', 'Ace')
      ->execute();

    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
    $this->clearDefinitions();
  }

  /**
   * A custom field shows, and takes a value, only for whom its group opens.
   */
  public function testCustomFieldsFollowTheGroupRule(): void {
    $viewer = $this->createUser(['view all contacts', 'edit all contacts']);
    $allCustom = $this->createUser(['view all contacts', 'access all custom data']);
    $profileReader = $this->createUser(['view all contacts']);
    $this->grantGroup($this->linkContact($profileReader, 'Reader'), 'CeTestProfile', 'View');
    $admin = $this->createUser(['view all contacts', 'administer civicrm entity']);

    $expected = [
      'contacts only' => [$viewer, ['titles' => FALSE, 'nickname' => FALSE, 'nickname edit' => FALSE]],
      'all custom data' => [$allCustom, ['titles' => TRUE, 'nickname' => TRUE, 'nickname edit' => TRUE]],
      'a view ACL on the profile' => [$profileReader, ['titles' => FALSE, 'nickname' => TRUE, 'nickname edit' => FALSE]],
      'administer civicrm entity' => [$admin, ['titles' => TRUE, 'nickname' => TRUE, 'nickname edit' => TRUE]],
    ];
    $contact = $this->container->get('entity_type.manager')->getStorage('civicrm_contact')->load($this->contactId);
    $this->assertSame(['Medal'], array_column($contact->get($this->titles)->getValue(), 'value'));
    foreach ($expected as $label => [$account, $access]) {
      $this->resetAccess();
      $this->assertSame($access['titles'], $contact->get($this->titles)->access('view', $account), "$label: the multi-record list");
      $this->assertSame($access['nickname'], $contact->get($this->nickname)->access('view', $account), "$label: the single-record field");
      $this->assertSame($access['nickname edit'], $contact->get($this->nickname)->access('edit', $account), "$label: editing the single-record field");
      $this->assertTrue($contact->get('first_name')->access('view', $account), "$label: a field of the contact's own");
      // Without an entity, as Views asks of a column.
      $this->assertSame($access['nickname'], $this->handler()->fieldAccess('view', $contact->getFieldDefinition($this->nickname), $account), "$label: the column");
      // A record's own field: Views lists records without asking the
      // record's access, so its column must follow the group too.
      $this->assertSame($access['titles'], $this->handler(self::RECORD_TYPE)->fieldAccess('view', $this->recordTitle(), $account), "$label: the record's column");
    }
  }

  /**
   * In `api3`, as in 4.0.x, a custom field is as visible as its entity.
   */
  public function testApi3KeepsFourZero(): void {
    $this->config('civicrm_entity.settings')->set('api_backend', 'api3')->save();
    $this->clearDefinitions();
    $viewer = $this->createUser(['view all contacts']);
    $contact = $this->container->get('entity_type.manager')->getStorage('civicrm_contact')->load($this->contactId);
    $this->assertTrue($contact->get($this->nickname)->access('view', $viewer));
    $this->assertTrue($contact->get($this->titles)->access('view', $viewer));
  }

  /**
   * An entity type's access handler, contacts' by default.
   */
  private function handler(string $entity_type_id = 'civicrm_contact'): object {
    return $this->container->get('entity_type.manager')->getAccessControlHandler($entity_type_id);
  }

  /**
   * The record type's own title field.
   */
  private function recordTitle(): object {
    return $this->container->get('entity_field.manager')->getBaseFieldDefinitions(self::RECORD_TYPE)[$this->titles];
  }

  /**
   * Empties the access handler's static cache and CiviCRM's ACL cache.
   */
  private function resetAccess(): void {
    $this->handler()->resetCache();
    $this->handler(self::RECORD_TYPE)->resetCache();
    \CRM_ACL_BAO_Cache::resetCache();
  }

  /**
   * Drops the definitions built before the custom groups existed.
   */
  private function clearDefinitions(): void {
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * Creates a custom group extending individuals, with one text field.
   *
   * @return string
   *   The field's `custom_N` name.
   */
  private function createGroupWithField(string $name, bool $multiple, string $field): string {
    $this->groups[$name] = (int) CustomGroup::create(FALSE)
      ->addValue('name', $name)
      ->addValue('title', $name)
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', $multiple)
      ->execute()
      ->first()['id'];
    return 'custom_' . CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $this->groups[$name],
        'name' => $field,
        'label' => ucfirst($field),
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute()
      ->first()['id'];
  }

  /**
   * Creates an individual.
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
   * Gives an account a contact, unless CiviCRM already matched one.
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
   * Grants a contact a custom group through a CiviCRM ACL.
   */
  private function grantGroup(int $contactId, string $groupName, string $operation): void {
    $role = OptionValue::create(FALSE)
      ->addValue('option_group_id:name', 'acl_role')
      ->addValue('label', "$groupName readers")
      ->addValue('name', strtolower($groupName) . '_readers')
      ->execute()
      ->first();
    $groupId = (int) CiviGroup::create(FALSE)
      ->addValue('title', "$groupName readers")
      ->addValue('name', strtolower($groupName) . '_readers')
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
      ->addValue('name', "$groupName readers see it")
      ->addValue('entity_table', 'civicrm_acl_role')
      ->addValue('entity_id', $role['value'])
      ->addValue('operation', $operation)
      ->addValue('object_table', 'civicrm_custom_group')
      ->addValue('object_id', $this->groups[$groupName])
      ->addValue('is_active', TRUE)
      ->execute();
    \CRM_ACL_BAO_Cache::resetCache();
    \Civi::$statics = array_diff_key(\Civi::$statics, array_flip(['CRM_ACL_API', 'CRM_ACL_BAO_ACL']));
  }

}
