<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\PaymentProcessor;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins the base-field names api4_native presents.
 *
 * Every other mode is covered by BaseFieldParityTest, which asserts that the
 * api_backend setting cannot change a base field. This mode is the deliberate
 * exception, and an exception nobody asserts is indistinguishable from a bug:
 * the renames below are the whole reason it exists, and the custom_N names are
 * the one thing it must *not* rename.
 *
 * @see \Drupal\Tests\civicrm_entity\Kernel\Api\BaseFieldParityTest
 * @see docs/api4-native-mode.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class Api4NativeFieldNamesTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Custom group name for the custom-field assertions.
   */
  private string $customGroup = 'CeNativeGroup';

  /**
   * Custom field ID created in that group.
   */
  private int $customFieldId;

  /**
   * Multi-value contact reference custom field ID.
   */
  private int $multiReferenceFieldId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $groupId = CustomGroup::create(FALSE)
      ->addValue('name', $this->customGroup)
      ->addValue('title', 'CE Native Group')
      ->addValue('extends', 'Contact')
      ->execute()
      ->first()['id'];
    $this->customFieldId = (int) CustomField::create(FALSE)
      ->addValue('custom_group_id', $groupId)
      ->addValue('name', 'preferred_sport')
      ->addValue('label', 'Preferred Sport')
      ->addValue('html_type', 'Text')
      ->addValue('data_type', 'String')
      ->execute()
      ->first()['id'];
    $this->multiReferenceFieldId = (int) CustomField::create(FALSE)
      ->addValue('custom_group_id', $groupId)
      ->addValue('name', 'known_contacts')
      ->addValue('label', 'Known Contacts')
      ->addValue('html_type', 'Autocomplete-Select')
      ->addValue('data_type', 'ContactReference')
      ->addValue('serialize', 1)
      ->execute()
      ->first()['id'];

    $this->setNativeMode();
  }

  /**
   * Every registered entity type still builds its base fields.
   *
   * The regression test for the defect that made this mode unusable: Drupal
   * builds base fields for every registered entity type on every cache
   * rebuild, and metadata for an entity API4 cannot describe raised rather
   * than returning something. One such entity aborted the whole rebuild, so a
   * site could switch to this mode and then be unable to clear its caches.
   *
   * Three entities have no API4 equivalent at all -- membership_payment,
   * participant_payment, recurring_entity -- and every entity of a disabled
   * component is equally undescribable, which on a default CiviCRM means Case,
   * CaseType, Campaign, Survey and Grant as well. Asserting one entity would
   * not have caught it; the sweep is the point.
   *
   * @see \Drupal\civicrm_entity\Api\CiviEntityApiGateway::doGetFields()
   */
  public function testEveryRegisteredEntityTypeBuildsBaseFields(): void {
    $manager = $this->container->get('entity_field.manager');
    $checked = 0;
    foreach (array_keys($this->container->get('entity_type.manager')->getDefinitions()) as $entityTypeId) {
      if (!str_starts_with($entityTypeId, 'civicrm_')) {
        continue;
      }
      $checked++;
      try {
        $fields = $manager->getBaseFieldDefinitions($entityTypeId);
      }
      catch (\Throwable $throwable) {
        $this->fail(sprintf(
          '%s could not build base fields in api4_native: %s',
          $entityTypeId,
          $throwable->getMessage(),
        ));
      }
      // An entity type without an id field is broken in a way that surfaces
      // a long way from here, so it is not enough that nothing was raised.
      $this->assertArrayHasKey('id', $fields, $entityTypeId . ' has no id base field');
    }
    $this->assertGreaterThan(40, $checked, 'The sweep did not reach the registered entity types.');
  }

  /**
   * The one base field API4 spells differently.
   *
   * Measured, not assumed: switching a CiviCRM 6.19 instance between api3 and
   * api4_native and diffing the derived base fields turns up exactly one
   * rename. An earlier version of this test also asserted client_id,
   * contact_is_deleted and the *_test fields, none of which were ever base
   * fields in any mode -- so those assertions passed without testing anything.
   */
  public function testContributionSourceUsesTheApi4Spelling(): void {
    $names = $this->baseFieldNames('civicrm_contribution');

    $this->assertContains('source', $names);
    $this->assertNotContains('contribution_source', $names);
  }

  /**
   * API3-only fields are not present.
   *
   * These are the losses that matter operationally: they were real base
   * fields, configuration can refer to them, and API4 has no equivalent. The
   * Contact and Address entries are CiviCRM Entity's own adapter fields; the
   * Contribution ones are API3 pseudo-fields and BAO control parameters.
   */

  /**
   * The entity label key follows the renamed field.
   *
   * Contribution's label key is `contribution_source`, which native spells
   * `source`. Left untranslated, ContentEntityBase::label() fatalled on the
   * missing field definition wherever a contribution's label was rendered
   * (upgrade-test finding F-UT29).
   */
  public function testContributionLabelKeyUsesTheApi4Spelling(): void {
    $definition = $this->container->get('entity_type.manager')->getDefinition('civicrm_contribution');
    $this->assertSame('source', $definition->getKey('label'));
    $contribution = $this->container->get('entity_type.manager')->getStorage('civicrm_contribution')->create(['source' => 'Gala 2026']);
    $this->assertSame('Gala 2026', $contribution->label());
  }

  /**
   *
   */
  public function testApi3OnlyFieldsAreAbsent(): void {
    $expected = [
      'civicrm_contribution' => [
        'batch_id',
        'honor_contact_id',
        'note',
        'payment_processor',
        'soft_credit_to',
        'skipLineItem',
      ],
      'civicrm_address' => ['world_region', 'street_parsing', 'skip_geocode', 'fix_address'],
      'civicrm_contact' => ['current_employer', 'dupe_check', 'skip_greeting_processing'],
    ];

    foreach ($expected as $entityTypeId => $absent) {
      $names = $this->baseFieldNames($entityTypeId);
      foreach ($absent as $field) {
        $this->assertNotContains($field, $names, sprintf('%s must not expose %s', $entityTypeId, $field));
      }
    }
  }

  /**
   * Writable API4 `Extra` fields become base fields here.
   *
   * Activity's contact fields go through the ActivityContact bridge in API4,
   * which reports them as `type: Extra`. The normalizer rejected that type
   * wholesale -- right where the manifest restores the field, a silent removal
   * here. Activity must derive the same field set in native as in the
   * compatibility modes.
   *
   * Activity's `case_id` is the same mechanism but needs CiviCase, which a
   * fresh CiviCRM does not enable. It is covered by Api4NativeCaseFieldsTest,
   * which installs the component rather than skipping.
   *
   * @see \Drupal\Tests\civicrm_entity\Kernel\Api\Api4NativeCaseFieldsTest
   */
  public function testWritableExtraFieldsAreAdmitted(): void {
    $activity = $this->baseFieldNames('civicrm_activity');
    foreach (['source_contact_id', 'assignee_contact_id', 'target_contact_id'] as $field) {
      $this->assertContains($field, $activity, 'Activity must keep ' . $field);
    }
  }

  /**
   * Fields API4 exposes and CiviCRM Entity never has.
   *
   * The counterpart to the losses above. Native mode is not simply a smaller
   * field set, and these appearing is as much a part of the schema change as
   * the removals.
   */
  public function testApi4OnlyFieldsAppear(): void {
    $this->assertContains('version', $this->baseFieldNames('civicrm_membership'));
    $this->assertContains('template_id', $this->baseFieldNames('civicrm_event'));

    $contact = $this->baseFieldNames('civicrm_contact');
    foreach (['address_primary', 'email_primary', 'phone_primary'] as $field) {
      $this->assertContains($field, $contact);
    }
  }

  /**
   * Activity contact fields keep their canonical names and gain no aliases.
   *
   * Neither assignee_id nor target_id was ever a base field: they are API3
   * input spellings the mapper populates on read. Native mode does not
   * populate them, and must not start reporting them as fields either.
   */
  public function testActivityAliasesAreNotFields(): void {
    $names = $this->baseFieldNames('civicrm_activity');

    $this->assertContains('assignee_contact_id', $names);
    $this->assertContains('target_contact_id', $names);
    $this->assertNotContains('assignee_id', $names);
    $this->assertNotContains('target_id', $names);
  }

  /**
   * Custom fields keep custom_N, because API4's spelling is not a legal name.
   *
   * API4 names a custom field GroupName.FieldName. A dot cannot be a Drupal
   * base-field name -- Views identifiers are table.field and entity-query
   * property paths split on it -- so this is the one place native mode keeps
   * the API3 spelling, and it has to keep it in the field list, in the entity
   * query, and on the round trip.
   */
  public function testCustomFieldsKeepTheirLegacyNames(): void {
    $name = 'custom_' . $this->customFieldId;
    $names = $this->baseFieldNames('civicrm_contact');

    $this->assertContains($name, $names);
    $this->assertNotContains($this->customGroup . '.preferred_sport', $names);

    $storage = $this->container->get('entity_type.manager')
      ->getStorage('civicrm_contact');
    $contact = $storage->create([
      'contact_type' => 'Individual',
      'first_name' => 'Native',
      'last_name' => 'Custom',
      $name => 'curling',
    ]);
    $contact->save();

    $storage->resetCache();
    $this->assertSame('curling', $storage->load($contact->id())->get($name)->value);
  }

  /**
   * A multi-value contact reference keeps its cardinality.
   *
   * This is the one difference in this mode that would have lost data rather
   * than merely renamed a field. API4 reports a ContactReference custom field
   * as Integer with fk_entity Contact, so it reaches the foreign-key branch
   * of FieldDefinitionProvider rather than the ContactReference branch where
   * multi-value support used to live exclusively. At cardinality 1 a contact
   * with three referenced contacts would load one and save one back.
   *
   * @see \Civi\Api4\Service\Spec\CustomFieldSpec::setDataType()
   * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider
   */
  public function testSerializedContactReferenceStaysMultiValue(): void {
    $definitions = $this->container->get('entity_field.manager')
      ->getBaseFieldDefinitions('civicrm_contact');
    $name = 'custom_' . $this->multiReferenceFieldId;

    $this->assertArrayHasKey($name, $definitions);
    $definition = $definitions[$name];
    $this->assertSame('entity_reference', $definition->getType());
    $this->assertSame('civicrm_contact', $definition->getSetting('target_type'));
    $this->assertSame(
      FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED,
      $definition->getCardinality(),
      'A serialized ContactReference must not collapse to a single value.',
    );
    $this->assertTrue($definition->hasCustomStorage());
  }

  /**
   * Associative JSON values round-trip through a single Drupal scalar.
   *
   * Replacing the native read serialization with API4's array causes the
   * string field boundary to reject the record. Replacing the entity-save
   * decode with the stored scalar makes API4 double-encode the value.
   */
  public function testPaymentProcessorAcceptedCreditCardsRoundTrip(): void {
    $definitions = $this->container->get('entity_field.manager')
      ->getBaseFieldDefinitions('civicrm_payment_processor');
    $definition = $definitions['accepted_credit_cards'];
    $cards = ['visa' => 'Visa', 'mastercard' => 'Mastercard'];

    $this->assertSame('string_long', $definition->getType());
    $this->assertSame(\CRM_Core_DAO::SERIALIZE_JSON, $definition->getSetting('civicrm_entity_serialize'));

    $id = PaymentProcessor::create(FALSE)
      ->addValue('name', 'CE native structured cards')
      ->addValue('payment_processor_type_id', 1)
      ->addValue('accepted_credit_cards', $cards)
      ->execute()
      ->first()['id'];

    $storage = $this->container->get('entity_type.manager')
      ->getStorage('civicrm_payment_processor');
    $processor = $storage->load($id);
    $this->assertSame('{"visa":"Visa","mastercard":"Mastercard"}', $processor->get('accepted_credit_cards')->value);

    $processor->save();

    $this->assertSame(
      $cards,
      PaymentProcessor::get(FALSE)
        ->addSelect('accepted_credit_cards')
        ->addWhere('id', '=', $id)
        ->execute()
        ->single()['accepted_credit_cards'],
    );
  }

  /**
   * A record round-trips under the API4 field name.
   *
   * The name assertions above read metadata. This one proves the rename
   * reaches storage: a value written as `source` has to come back as
   * `source`, not silently as `contribution_source`.
   */
  public function testRecordsRoundTripUnderApi4Names(): void {
    $api = $this->container->get('civicrm_entity.api');
    $contactId = $api->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Native',
      'last_name' => 'Contributor',
    ])['id'];

    $id = $api->save('Contribution', [
      'contact_id' => $contactId,
      'financial_type_id' => 1,
      'total_amount' => 10,
      'source' => 'Native round trip',
    ])['id'];

    $record = $api->getSingle('Contribution', ['id' => $id]);

    $this->assertSame('Native round trip', $record['source']);
    $this->assertArrayNotHasKey('contribution_source', $record);
  }

  /**
   * Returns the base field names of an entity type in the current mode.
   */
  private function baseFieldNames(string $entityTypeId): array {
    return array_keys(
      $this->container->get('entity_field.manager')->getBaseFieldDefinitions($entityTypeId),
    );
  }

  /**
   * Switches to api4_native and drops everything keyed on the mode.
   */
  private function setNativeMode(): void {
    $this->config('civicrm_entity.settings')
      ->set('api_backend', 'api4_native')
      // Pin permission enforcement so these assertions are about field names
      // rather than about whether the test user has a CiviCRM contact.
      ->set('check_permissions', FALSE)
      ->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
  }

}
