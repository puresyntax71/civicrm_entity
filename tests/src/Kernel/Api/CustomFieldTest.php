<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\Contact;
use Civi\Api4\CustomValue;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the custom-field path against real CiviCRM custom groups.
 *
 * This path changed materially during the API3-to-API4 migration:
 * getCustomFieldMetadata() previously always returned FALSE, because the old
 * implementation checked is_int() on a value that explode() always produces as
 * a string. It now resolves, which newly applies civicrm_entity_field_metadata
 * and setRequired() to custom base fields, and the custom_N <-> Group.Field
 * mapping became load-bearing for every API4 read and write.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomFieldTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Single-value custom group name.
   */
  private string $singleGroup = 'CeTestSingle';

  /**
   * Multi-record custom group name.
   */
  private string $multiGroup = 'CeTestMulti';

  /**
   * Custom field ID in the single-value group.
   */
  private int $singleFieldId;

  /**
   * Custom field ID in the multi-record group.
   */
  private int $multiFieldId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // `auto` is the default for the mapping and value assertions. The field
    // identity assertions override it and run in every mode; see
    // inEveryBackendMode(). check_permissions keeps the historical API3
    // behaviour, so these are about field mapping rather than about who the
    // test user is.
    $this->config('civicrm_entity.settings')
      ->set('api_backend', 'auto')
      ->set('check_permissions', FALSE)
      ->save();

    $singleGroupId = CustomGroup::create(FALSE)
      ->addValue('name', $this->singleGroup)
      ->addValue('title', 'CE Test Single')
      ->addValue('extends', 'Contact')
      ->execute()
      ->first()['id'];
    $this->singleFieldId = (int) CustomField::create(FALSE)
      ->addValue('custom_group_id', $singleGroupId)
      ->addValue('name', 'favourite_colour')
      ->addValue('label', 'Favourite Colour')
      ->addValue('html_type', 'Text')
      ->addValue('data_type', 'String')
      ->addValue('is_required', TRUE)
      ->execute()
      ->first()['id'];

    $multiGroupId = CustomGroup::create(FALSE)
      ->addValue('name', $this->multiGroup)
      ->addValue('title', 'CE Test Multi')
      ->addValue('extends', 'Contact')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first()['id'];
    $this->multiFieldId = (int) CustomField::create(FALSE)
      ->addValue('custom_group_id', $multiGroupId)
      ->addValue('name', 'award')
      ->addValue('label', 'Award')
      ->addValue('html_type', 'Text')
      ->addValue('data_type', 'String')
      ->execute()
      ->first()['id'];

    // Custom fields become base fields, so both Drupal's definition caches and
    // the gateway's field cache have to be dropped.
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
  }

  /**
   * Metadata for a legacy custom_N name resolves.
   *
   * The old implementation could never return anything here.
   */
  public function testCustomFieldMetadataResolves(): void {
    $metadata = $this->container->get('civicrm_entity.api')
      ->getCustomFieldMetadata('custom_' . $this->singleFieldId);

    $this->assertIsArray($metadata);
    $this->assertSame('favourite_colour', $metadata['name']);
    $this->assertSame($this->singleGroup, $metadata['custom_group_id.name']);
    $this->assertFalse($metadata['is_multiple']);
    $this->assertSame('CE Test Single', $metadata['title']);

    $multi = $this->container->get('civicrm_entity.api')
      ->getCustomFieldMetadata('custom_' . $this->multiFieldId);
    $this->assertTrue($multi['is_multiple']);
  }

  /**
   * A non-custom field name must not be mistaken for a custom field.
   */
  public function testNonCustomNamesAreRejected(): void {
    $api = $this->container->get('civicrm_entity.api');
    $this->assertFalse($api->getCustomFieldMetadata('first_name'));
    $this->assertFalse($api->getCustomFieldMetadata('custom_not_a_number'));
    $this->assertFalse($api->getCustomFieldMetadata('custom_999999'));
  }

  /**
   * Custom_N maps to the API4 Group.Field expression and back again.
   */
  public function testCustomNameMapsBothDirections(): void {
    $mapper = $this->container->get('civicrm_entity.field_mapper');
    $legacy = 'custom_' . $this->singleFieldId;
    $api4Name = $this->singleGroup . '.favourite_colour';

    $this->assertSame($api4Name, $mapper->toApi4('contact', $legacy));

    $record = $mapper->recordFromApi4('contact', [$api4Name => 'blue']);
    $this->assertSame(['custom_' . $this->singleFieldId => 'blue'], $record);
  }

  /**
   * The reverse mapping works without a prior metadata call.
   *
   * The mapper used to learn custom-field names only as a side effect of
   * getFields(), so a read issued first left them unmapped.
   */
  public function testReverseMappingWorksOnColdMapper(): void {
    $cold = new CiviEntityFieldMapper(
      $this->container->get('civicrm'),
      $this->container->get('civicrm_entity.capability_registry'),
    );
    $api4Name = $this->singleGroup . '.favourite_colour';

    $record = $cold->recordFromApi4('contact', [$api4Name => 'green']);

    $this->assertSame(
      ['custom_' . $this->singleFieldId => 'green'],
      $record,
      'A cold mapper must resolve Group.Field back to custom_N.',
    );
  }

  /**
   * The custom field becomes a Drupal base field carrying its metadata.
   *
   * Runs in every backend mode. Pinning this to `auto` is what hid the defect:
   * the since-removed api4_strict rejected CustomFieldSpec::$type and dropped
   * every custom field on the site, and no assertion here ever looked.
   *
   * The is_required assertion checks that API4 native metadata preserves
   * requiredness without a separate structural overlay.
   *
   * @see docs/remove-manifest-auto-api3-fields.md
   * @see docs/api4-native-mode.md
   */
  public function testCustomFieldBecomesBaseField(): void {
    $this->inEveryBackendMode(function (string $mode): void {
      $definitions = $this->container->get('entity_field.manager')
        ->getBaseFieldDefinitions('civicrm_contact');
      $name = 'custom_' . $this->singleFieldId;

      $this->assertArrayHasKey($name, $definitions, $mode);
      $definition = $definitions[$name];
      $this->assertSame('string', $definition->getType(), $mode);
      $this->assertTrue(
        $definition->isRequired(),
        'is_required on the CiviCRM custom field must reach the base field in ' . $mode,
      );
      $this->assertNotEmpty($definition->getSetting('civicrm_entity_field_metadata'), $mode);
    });
  }

  /**
   * A site-defined custom field is never filtered out of field metadata.
   *
   * Site-defined custom fields are absent from the frozen fallback shape.
   * Every mode must report the live field under its custom_N name, including
   * api4_native, which otherwise uses API4 field names.
   */
  public function testCustomFieldsAreAdmittedInEveryMode(): void {
    $this->inEveryBackendMode(function (string $mode): void {
      $fields = $this->container->get('civicrm_entity.gateway')
        ->getFields('contact', 'create');

      $this->assertArrayHasKey('custom_' . $this->singleFieldId, $fields, $mode);
    });
  }

  /**
   * Runs an assertion once per backend mode, with caches dropped between.
   *
   * `api4_native` is included deliberately. It is the one mode that renames
   * fields, and custom fields are the one thing it must not rename: API4
   * spells them GroupName.FieldName, and a dot cannot be a Drupal field name.
   *
   * @see docs/api4-native-mode.md
   */
  private function inEveryBackendMode(callable $assertions): void {
    foreach (['api3', 'auto', 'api4_native'] as $mode) {
      $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
      // Base fields and gateway metadata are both cached per mode.
      $this->container->get('cache.default')->deleteAll();
      $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
      $assertions($mode);
    }
  }

  /**
   * A multi-record group reads back in the legacy CustomValue shape.
   */
  public function testMultiRecordCustomValues(): void {
    $contactId = $this->createContact();
    foreach (['First', 'Second'] as $value) {
      CustomValue::create($this->multiGroup, FALSE)
        ->addValue('entity_id', $contactId)
        ->addValue('award', $value)
        ->execute();
    }

    $values = $this->container->get('civicrm_entity.api')->get('CustomValue', [
      'entity_id' => $contactId,
      'return' => ['custom_' . $this->multiFieldId],
    ]);

    $this->assertArrayHasKey($this->multiFieldId, $values);
    $row = $values[$this->multiFieldId];
    $this->assertSame($this->multiFieldId, $row['id']);
    $this->assertSame(['First', 'Second'], [$row[0], $row[1]]);
  }

  /**
   * A single-record group reads back through CustomValue in every mode.
   *
   * API4 has no CustomValue entity for a single-record group -- the field hangs
   * off the entity the group extends -- so the adapter refused it in
   * api4_native and the since-removed api4_strict, leaving it to API3 in auto.
   * It now reads
   * Group.Field from the extended entity and presents API3's shape.
   *
   * @see docs/fable-51-review.md
   */
  public function testSingleRecordCustomValuesInEveryMode(): void {
    $contactId = $this->createContact();
    Contact::update(FALSE)
      ->addWhere('id', '=', $contactId)
      ->addValue($this->singleGroup . '.favourite_colour', 'blue')
      ->execute();

    $this->inEveryBackendMode(function (string $mode) use ($contactId): void {
      $values = $this->container->get('civicrm_entity.api')->get('CustomValue', [
        'entity_id' => $contactId,
        'return' => ['custom_' . $this->singleFieldId],
      ]);

      $this->assertArrayHasKey($this->singleFieldId, $values, $mode);
      // API3 spells the field ID as a string; the value is what matters.
      $this->assertEquals($this->singleFieldId, $values[$this->singleFieldId]['id'], $mode);
      $this->assertSame('blue', $values[$this->singleFieldId][0], $mode);
    });
  }

  /**
   * A single-record group is written through CustomValue in every mode.
   *
   * @see docs/fable-51-review.md
   */
  public function testSingleRecordCustomValueWritesInEveryMode(): void {
    $contactId = $this->createContact();
    $name = 'custom_' . $this->singleFieldId;
    $api4Field = $this->singleGroup . '.favourite_colour';

    $this->inEveryBackendMode(function (string $mode) use ($contactId, $name, $api4Field): void {
      $this->container->get('civicrm_entity.api')->save('CustomValue', [
        'entity_id' => $contactId,
        $name => 'written in ' . $mode,
      ]);

      $stored = Contact::get(FALSE)
        ->addSelect($api4Field)
        ->addWhere('id', '=', $contactId)
        ->execute()
        ->first();
      $this->assertSame('written in ' . $mode, $stored[$api4Field], $mode);
    });
  }

  /**
   * A custom field created in CiviCRM reaches the gateway on the next call.
   *
   * The gateway caches field metadata persistently. Until 2026-09-02 nothing
   * on an unpatched site invalidated that cache when CiviCRM's own schema
   * changed, so a custom field added in CiviCRM's UI reached the validator only
   * after a Drupal cache rebuild (punch list C5). hook_civicrm_post() now drops
   * the metadata tag for CustomGroup and CustomField changes. Recorded as F18
   * in docs/fable-51-review.md.
   */
  public function testCustomFieldCreationInvalidatesFieldMetadata(): void {
    $api = $this->container->get('civicrm_entity.api');
    // Warm the persistent cache.
    $before = $api->getFields('contact', 'create');
    $this->assertArrayHasKey('custom_' . $this->singleFieldId, $before);

    $newFieldId = (int) CustomField::create(FALSE)
      ->addValue('custom_group_id.name', $this->singleGroup)
      ->addValue('name', 'shoe_size')
      ->addValue('label', 'Shoe Size')
      ->addValue('html_type', 'Text')
      ->addValue('data_type', 'Int')
      ->execute()
      ->first()['id'];

    // No cache clear: CiviCRM's post hook is expected to have done it.
    $after = $api->getFields('contact', 'create');
    $this->assertArrayHasKey('custom_' . $newFieldId, $after, 'A field created in CiviCRM should reach the cached metadata without a manual cache rebuild.');
  }

  /**
   * A custom value survives a save and load through the Drupal entity.
   */
  public function testCustomValueRoundTrip(): void {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('civicrm_contact');
    $name = 'custom_' . $this->singleFieldId;

    $contact = $storage->create([
      'contact_type' => 'Individual',
      'first_name' => 'Custom',
      'last_name' => 'Roundtrip',
      $name => 'violet',
    ]);
    $contact->save();
    $id = $contact->id();
    $this->assertNotEmpty($id);

    $storage->resetCache();
    $reloaded = $storage->load($id);
    $this->assertSame('violet', $reloaded->get($name)->value);
  }

  /**
   * Creates a contact directly through API4.
   */
  private function createContact(): int {
    return (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Multi')
      ->addValue('last_name', 'Record')
      ->execute()
      ->first()['id'];
  }

}
