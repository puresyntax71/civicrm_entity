<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the write adapters whose behaviour depends on CiviCRM BAOs.
 *
 * The adapters under src/Api/Write reproduce API3 behaviour that generic API4
 * CRUD does not. Most of their guard clauses are unit tested, but the parts
 * that derive values through static CiviCRM BAOs cannot be mocked and are
 * exercised here against a real CiviCRM.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class AdapterBehaviourTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')
      ->set('api_backend', 'auto')
      ->set('check_permissions', FALSE)
      ->save();
    $this->container->get('cache.default')->deleteAll();
  }

  /**
   * An option name is accepted in a pseudoconstant field, as API3 allows.
   *
   * The adapter used to assume activity_type_id always held an ID and threw
   * "Invalid Activity Type ID" for a name, which is stricter than API3 and
   * stricter than API4, both of which resolve the name themselves.
   */
  public function testActivityTypeAcceptsNameLabelAndId(): void {
    $contactId = $this->createContact();
    $api = $this->container->get('civicrm_entity.api');

    foreach (['Meeting', 1] as $activityType) {
      $result = $api->save('Activity', [
        'activity_type_id' => $activityType,
        'subject' => 'Type as ' . var_export($activityType, TRUE),
        'source_contact_id' => $contactId,
      ]);
      $this->assertNotEmpty($result['id'], var_export($activityType, TRUE));
    }
  }

  /**
   * A genuinely invalid activity type is still rejected.
   */
  public function testInvalidActivityTypeIsRejected(): void {
    $this->expectExceptionMessage('Invalid Activity Type ID');
    $this->container->get('civicrm_entity.api')->save('Activity', [
      'activity_type_id' => 'NotARealActivityType',
      'subject' => 'nope',
      'source_contact_id' => $this->createContact(),
    ]);
  }

  /**
   * Activity_name resolves to the matching type, as API3 does.
   */
  public function testActivityNameResolvesToType(): void {
    $result = $this->container->get('civicrm_entity.api')->save('Activity', [
      'activity_name' => 'Meeting',
      'subject' => 'Resolved by name',
      'source_contact_id' => $this->createContact(),
    ]);

    $saved = $this->container->get('civicrm_entity.api')
      ->getSingle('Activity', ['id' => $result['id']]);
    $this->assertNotEmpty($saved['activity_type_id']);
    $this->assertArrayNotHasKey('activity_name', $saved);
  }

  /**
   * Duration_minutes is written rather than validated and discarded.
   */
  public function testDurationMinutesIsWritten(): void {
    $api = $this->container->get('civicrm_entity.api');
    $result = $api->save('Activity', [
      'activity_type_id' => 1,
      'subject' => 'Timed',
      'source_contact_id' => $this->createContact(),
      'duration_minutes' => 45,
    ]);

    $saved = $api->getSingle('Activity', ['id' => $result['id']]);
    $this->assertEquals(45, $saved['duration']);
  }

  /**
   * Pledge supplies API3's derived values before API4 sees the record.
   */
  public function testPledgeDerivesApi3Defaults(): void {
    $this->skipUnlessProviderAvailable('pledge');
    $api = $this->container->get('civicrm_entity.api');
    $result = $api->save('Pledge', [
      'contact_id' => $this->createContact(),
      'amount' => 100,
      'installments' => 4,
      'start_date' => '2030-01-01',
      'financial_type_id' => 1,
    ]);

    $saved = $api->getSingle('Pledge', ['id' => $result['id']]);
    $this->assertNotEmpty($saved['create_date'], 'create_date must be derived');
    $this->assertNotEmpty($saved['status_id'], 'status_id must default to Pending');
    $this->assertEquals(25, $saved['original_installment_amount']);
  }

  /**
   * A Membership create derives its dates from the membership type.
   */
  public function testMembershipDerivesDatesFromType(): void {
    $api = $this->container->get('civicrm_entity.api');
    $typeId = $this->createMembershipType();

    $result = $api->save('Membership', [
      'contact_id' => $this->createContact(),
      'membership_type_id' => $typeId,
    ]);
    $saved = $api->getSingle('Membership', ['id' => $result['id']]);

    $this->assertNotEmpty($saved['start_date'], 'start_date must be derived');
    $this->assertNotEmpty($saved['end_date'], 'end_date must be derived');
  }

  /**
   * API4 field metadata resolves a foreign key to its DAO class.
   *
   * This branch cannot be unit tested: CoreUtil::getInfoItem() reaches a bare
   * die() without a configured DSN rather than throwing.
   */
  public function testForeignKeyMetadataResolvesToDao(): void {
    // Email.contact_id is a core foreign key present in every install; a
    // component-provided field such as campaign_id would make this test
    // depend on which CiviCRM components happen to be enabled.
    $fields = $this->container->get('civicrm_entity.api4_client')
      ->getFields('email', 'create');

    $this->assertArrayHasKey('contact_id', $fields);
    $this->assertSame('Contact', $fields['contact_id']['FKApiName']);
    $this->assertSame(
      'CRM_Contact_DAO_Contact',
      $fields['contact_id']['FKClassName'] ?? NULL,
    );
  }

  /**
   * Skips unless the entity's CiviCRM component or extension is enabled.
   */
  private function skipUnlessProviderAvailable(string $entity): void {
    if (!$this->container->get('civicrm_entity.capability_registry')->isProviderAvailable($entity)) {
      $this->markTestSkipped(sprintf('The provider for %s is not enabled.', $entity));
    }
  }

  /**
   * Creates a contact through the public service.
   */
  private function createContact(): int {
    return (int) $this->container->get('civicrm_entity.api')->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Adapter',
      'last_name' => 'Fixture',
    ])['id'];
  }

  /**
   * Creates a minimal membership type with a fixed duration.
   */
  private function createMembershipType(): int {
    $organisationId = (int) $this->container->get('civicrm_entity.api')->save('Contact', [
      'contact_type' => 'Organization',
      'organization_name' => 'Adapter Test Org',
    ])['id'];

    return (int) $this->container->get('civicrm_entity.api')->save('MembershipType', [
      'name' => 'Adapter Test Type',
      'member_of_contact_id' => $organisationId,
      'financial_type_id' => 1,
      'duration_unit' => 'year',
      'duration_interval' => 1,
      'period_type' => 'rolling',
      'domain_id' => 1,
    ])['id'];
  }

}
