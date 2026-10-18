<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\civicrm_entity_record_hooks_test\Hook\RecordHooks;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that record writes fire Drupal's entity hooks once (decision 7).
 *
 * A record written in CiviCRM -- through API4, API3 or its own screens --
 * fires Drupal's hooks through CiviCRM's custom-data hooks; one written in
 * Drupal fires them itself, and must not fire them a second time when CiviCRM
 * reports the write.
 *
 * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordHookSubscriber
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordHooksTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'civicrm_entity_record_hooks_test',
  ];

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
   * The group's field, as `custom_N`.
   */
  private string $title;

  /**
   * The parent of the records.
   */
  private int $contactId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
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
    $this->title = 'custom_' . CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $this->groupId,
        'name' => 'title',
        'label' => 'Title',
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute()
      ->first()['id'];
    $this->contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Honoured')
      ->execute()
      ->first()['id'];
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->resetLog();
  }

  /**
   * API4 creates, edits and deletes each fire their hooks once.
   */
  public function testApi4Writes(): void {
    $id = (int) CustomValue::create('CeTestHonours', FALSE)
      ->setValues(['entity_id' => $this->contactId, 'title' => 'Medal'])
      ->execute()
      ->first()['id'];
    $this->assertLog(['presave:new', "insert:$id"]);

    CustomValue::update('CeTestHonours', FALSE)->addWhere('id', '=', $id)->addValue('title', 'Gold')->execute();
    $this->assertLog(["presave:$id", "update:$id"]);

    CustomValue::delete('CeTestHonours', FALSE)->addWhere('id', '=', $id)->execute();
    $this->assertLog(["predelete:$id", "delete:$id"]);
  }

  /**
   * API3 and CiviCRM's own screens fire their hooks once too.
   */
  public function testApi3AndScreenWrites(): void {
    civicrm_api3('CustomValue', 'create', [
      'entity_id' => $this->contactId,
      $this->title . ':-1' => 'Ribbon',
    ]);
    $id = (int) CustomValue::get('CeTestHonours', FALSE)->addSelect('id')->execute()->first()['id'];
    $this->assertLog(['presave:new', "insert:$id"]);

    // The screens delete after the row is gone, naming only the record:
    // there is no predelete.
    \CRM_Core_BAO_CustomValue::deleteCustomValue($id, $this->groupId);
    $this->assertLog(["delete:$id"]);
  }

  /**
   * A record Drupal writes fires each hook once, not again from CiviCRM.
   */
  public function testDrupalWrites(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage(self::TYPE);
    $record = $storage->create(['entity_id' => $this->contactId, $this->title => 'Cup']);
    $record->save();
    $id = (int) $record->id();
    $this->assertLog(['presave:new', "insert:$id"]);

    $record->set($this->title, 'Silver cup');
    $record->save();
    $this->assertLog(["presave:$id", "update:$id"]);

    $record->delete();
    $this->assertLog(["predelete:$id", "delete:$id"]);
  }

  /**
   * The disable switches stop forwarding; a record follows its parent's.
   */
  public function testDisableSwitches(): void {
    $this->config('civicrm_entity.settings')->set('disable_hooks', TRUE)->save();
    CustomValue::create('CeTestHonours', FALSE)->setValues(['entity_id' => $this->contactId, 'title' => 'Muted'])->execute();
    $this->assertLog([]);

    $this->config('civicrm_entity.settings')
      ->set('disable_hooks', FALSE)
      ->set('disable_hooks_per_type', ['civicrm_contact' => 1])
      ->save();
    CustomValue::create('CeTestHonours', FALSE)->setValues(['entity_id' => $this->contactId, 'title' => 'Muted too'])->execute();
    $this->assertLog([]);
  }

  /**
   * Asserts the hooks fired since the last check, and starts a new log.
   *
   * @param string[] $expected
   *   Each hook and record ID, in order.
   */
  private function assertLog(array $expected): void {
    $this->assertSame($expected, $this->container->get('state')->get(RecordHooks::LOG, []));
    $this->resetLog();
  }

  /**
   * Empties the hook log.
   */
  private function resetLog(): void {
    $this->container->get('state')->set(RecordHooks::LOG, []);
  }

}
