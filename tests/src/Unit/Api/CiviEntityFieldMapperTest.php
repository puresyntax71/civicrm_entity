<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Drupal\civicrm_entity\Api\CiviEntityFieldMapper
 */
#[Group('civicrm_entity')]
class CiviEntityFieldMapperTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * Mapper under test.
   */
  private CiviEntityFieldMapper $mapper;

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->mapper = $this->mapper();
  }

  /**
   * Builds a cold mapper running in the given backend mode.
   */
  private function mapper(string $mode = CiviEntityCapabilityRegistryInterface::MODE_AUTO): CiviEntityFieldMapper {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getMode')->willReturn($mode);
    $registry->method('isApi4Native')
      ->willReturn($mode === CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE);
    $registry->method('getDefinition')->willReturnCallback(
      static fn(string $entity): array => [
        'api4' => match ($entity) {
          'payment_processor' => 'PaymentProcessor',
          'report_instance' => 'ReportInstance',
          'product' => 'Product',
          default => '',
        },
      ],
    );
    $mapper = new CiviEntityFieldMapper($this->createStub(Civicrm::class), $registry);
    $serializedFields = new \ReflectionProperty($mapper, 'serializedFields');
    $serializedFields->setValue($mapper, [
      'payment_processor' => ['accepted_credit_cards' => \CRM_Core_DAO::SERIALIZE_JSON],
      'product' => ['options' => \CRM_Core_DAO::SERIALIZE_COMMA_KEY_VALUE],
      'report_instance' => ['form_values' => \CRM_Core_DAO::SERIALIZE_PHP],
      'tag' => ['used_for' => \CRM_Core_DAO::SERIALIZE_COMMA],
    ]);
    return $mapper;
  }

  /**
   * Associative serialized values cross the Drupal field boundary as scalars.
   *
   * An implementation that leaves API4's associative arrays intact makes a
   * single-value string field reject the read result before an entity can be
   * saved. This covers JSON, PHP, and comma-key-value serialization without
   * tying the behavior to PaymentProcessor alone.
   *
   * @covers ::recordFromApi4
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('associativeSerializationProvider')]
  public function testNativeRecordsSerializeAssociativeValues(string $entity, string $field, array $value, string $expected): void {
    $mapper = $this->mapper(CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE);

    $this->assertSame($expected, $mapper->recordFromApi4($entity, [$field => $value])[$field]);
  }

  /**
   * Provides literal associative structures and their stored CiviCRM shapes.
   */
  public static function associativeSerializationProvider(): array {
    self::registerCivicrmClassLoader();
    return [
      'non-empty JSON map' => [
        'payment_processor',
        'accepted_credit_cards',
        ['visa' => 'Visa', 'mc' => 'Mastercard'],
        '{"visa":"Visa","mc":"Mastercard"}',
      ],
      'empty JSON map' => [
        'payment_processor',
        'accepted_credit_cards',
        [],
        '[]',
      ],
      'PHP map' => [
        'report_instance',
        'form_values',
        ['filters' => ['status_id' => 1]],
        'a:1:{s:7:"filters";a:1:{s:9:"status_id";i:1;}}',
      ],
      'comma-key-value map' => [
        'product',
        'options',
        ['size' => 'large', 'colour' => 'blue'],
        "size=large,\ncolour=blue",
      ],
    ];
  }

  /**
   * List serializations retain API4's multi-value Drupal representation.
   *
   * @covers ::recordFromApi4
   */
  public function testNativeRecordsKeepListSerializationsAsLists(): void {
    $mapper = $this->mapper(CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE);

    $this->assertSame(['alpha', 'beta'], $mapper->recordFromApi4('tag', ['used_for' => ['alpha', 'beta']])['used_for']);
  }

  /**
   * Scalar and NULL API4 values are already valid Drupal scalar values.
   *
   * @covers ::recordFromApi4
   */
  #[\PHPUnit\Framework\Attributes\DataProvider('scalarValueProvider')]
  public function testNativeRecordsKeepScalarAndNullValues(mixed $value): void {
    $mapper = $this->mapper(CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE);

    $this->assertSame($value, $mapper->recordFromApi4('payment_processor', ['accepted_credit_cards' => $value])['accepted_credit_cards']);
  }

  /**
   * Provides literal scalar values that must not be serialized again.
   */
  public static function scalarValueProvider(): array {
    return [
      'scalar JSON' => ['{"visa":"Visa"}'],
      'empty scalar' => [''],
      'NULL' => [NULL],
    ];
  }

  /**
   * Direct gateway writes already speak API4 and keep structured arrays.
   *
   * @covers ::valuesToApi4
   */
  public function testDirectGatewayWritesKeepAssociativeApi4Arrays(): void {
    $cards = ['visa' => 'Visa'];

    $this->assertSame(
      ['accepted_credit_cards' => $cards],
      $this->mapper(CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE)
        ->valuesToApi4('payment_processor', ['accepted_credit_cards' => $cards]),
    );
  }

  /**
   * @covers ::toApi4
   * @covers ::recordFromApi4
   */
  public function testStableAliases(): void {
    $this->assertSame('source', $this->mapper->toApi4('contribution', 'contribution_source'));
    $this->assertSame('assignee_contact_id', $this->mapper->toApi4('activity', 'assignee_id'));
    $record = $this->mapper->recordFromApi4('activity', [
      'id' => 1,
      'assignee_contact_id' => [2],
      'target_contact_id' => [3],
    ]);
    $this->assertSame([2], $record['assignee_id']);
    $this->assertSame([3], $record['target_id']);
  }

  /**
   * @covers ::valuesToApi4
   */
  public function testConflictingAliasesAreRejected(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->mapper->valuesToApi4('activity', [
      'assignee_id' => [2],
      'assignee_contact_id' => [3],
    ]);
  }

  /**
   * Historical spellings resolve without depending on call order.
   *
   * The mapper used to learn aliases as a side effect of a prior getFields()
   * call, so the same lookup could resolve differently depending on what had
   * run first. Aliases now come from the frozen manifest.
   *
   * @covers ::toApi4
   * @covers ::recordFromApi4
   */
  public function testAliasesResolveWithoutPriorMetadataCall(): void {
    $fresh = $this->mapper();

    // First call on a cold mapper, with no getFields() beforehand.
    $this->assertSame('assignee_contact_id', $fresh->toApi4('activity', 'assignee_id'));
    $this->assertSame('target_contact_id', $fresh->toApi4('activity', 'target_id'));

    $record = $fresh->recordFromApi4('activity', ['assignee_contact_id' => [7]]);
    $this->assertSame([7], $record['assignee_contact_id']);
    $this->assertSame([7], $record['assignee_id']);
  }

  /**
   * The canonical spelling is the base field; the alias is not.
   *
   * @covers ::toApi4
   */
  public function testAliasDoesNotBecomeBaseField(): void {
    $manifest = new CiviEntitySchemaManifest();
    $names = $manifest->getFieldNames('activity');
    $this->assertContains('assignee_contact_id', $names);
    $this->assertContains('target_contact_id', $names);
    $this->assertNotContains('assignee_id', $names, 'assignee_id must remain an alias, not a base field.');
    $this->assertNotContains('target_id', $names, 'target_id must remain an alias, not a base field.');
    $this->assertContains('assignee_id', $manifest->getKnownNames('activity'));
    $this->assertContains('target_id', $manifest->getKnownNames('activity'));
  }

  /**
   * Tests derived compatibility fields without treating them as write fields.
   *
   * @covers ::getReadExpressions
   * @covers ::recordFromApi4
   * @covers ::toApi4
   * @covers ::valuesToApi4
   */
  public function testDerivedReadFieldsAreNotWriteAliases(): void {
    $this->assertSame(
      'employer_id.display_name',
      $this->mapper->toApi4('contact', 'current_employer'),
    );
    $this->assertSame(
      'country_id.region_id:label',
      $this->mapper->toApi4('address', 'world_region'),
    );
    $this->assertSame(
      ['current_employer' => 'Acme'],
      $this->mapper->valuesToApi4('contact', ['current_employer' => 'Acme']),
    );
    $this->assertSame(
      ['world_region' => 'Europe'],
      $this->mapper->valuesToApi4('address', ['world_region' => 'Europe']),
    );
    $this->assertSame(
      ['current_employer' => 'Acme'],
      $this->mapper->recordFromApi4('contact', ['employer_id.display_name' => 'Acme']),
    );
    $this->assertSame(
      ['world_region' => 'Europe'],
      $this->mapper->recordFromApi4('address', ['country_id.region_id:label' => 'Europe']),
    );
    $this->assertSame(
      ['employer_id.display_name', 'email_primary.email', 'phone_primary.phone'],
      $this->mapper->getReadExpressions('Contact'),
    );
  }

  /**
   * The primary email and phone joins API3 supplied by default are mapped.
   *
   * Neither is a base field. API3's Contact.get returned them unasked and
   * callers read `email` off a Contact; API4 dropped the unknown select
   * silently, so those callers got nothing in every API4-routed mode.
   *
   * @covers ::toApi4
   * @covers ::recordFromApi4
   * @covers ::valuesToApi4
   */
  public function testPrimaryLocationJoinsAreReadOnlyMappings(): void {
    $this->assertSame('email_primary.email', $this->mapper->toApi4('contact', 'email'));
    $this->assertSame('phone_primary.phone', $this->mapper->toApi4('contact', 'phone'));
    $this->assertSame(
      ['email' => 'ada@example.com', 'phone' => '555-0100'],
      $this->mapper->recordFromApi4('contact', [
        'email_primary.email' => 'ada@example.com',
        'phone_primary.phone' => '555-0100',
      ]),
    );
    // Read-only: a write leaves the names alone for the backend to reject.
    $this->assertSame(
      ['email' => 'ada@example.com'],
      $this->mapper->valuesToApi4('contact', ['email' => 'ada@example.com']),
    );
  }

  /**
   * API4 native mode applies none of the API3-era renames.
   *
   * @covers ::toApi4
   * @covers ::recordFromApi4
   */
  public function testNativeModeUsesApi4FieldNames(): void {
    $mapper = $this->mapper(CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE);

    // Left alone on the way in, because the caller already speaks API4.
    $this->assertSame('source', $mapper->toApi4('contribution', 'source'));
    $this->assertSame('is_deleted', $mapper->toApi4('contact', 'is_deleted'));
    $this->assertSame('is_test', $mapper->toApi4('contribution', 'is_test'));
    $this->assertSame('contact_id', $mapper->toApi4('case', 'contact_id'));
    $this->assertSame('entity_id', $mapper->toApi4('entity_tag', 'entity_id'));

    // And the API3 spellings are no longer translated for them: they are not
    // fields in this mode, so they pass through untouched rather than being
    // silently redirected onto a real API4 column.
    $this->assertSame('contribution_source', $mapper->toApi4('contribution', 'contribution_source'));
    $this->assertSame('client_id', $mapper->toApi4('case', 'client_id'));
    $this->assertSame('contact_is_deleted', $mapper->toApi4('contact', 'contact_is_deleted'));

    // Records keep API4's names, and no alias is populated beside them.
    $record = $mapper->recordFromApi4('contribution', ['id' => 1, 'source' => 'Web']);
    $this->assertSame(['id' => 1, 'source' => 'Web'], $record);
    $record = $mapper->recordFromApi4('activity', ['assignee_contact_id' => [7]]);
    $this->assertSame(['assignee_contact_id' => [7]], $record);
    $this->assertArrayNotHasKey('assignee_id', $record);
  }

  /**
   * Native mode neither derives read joins nor rejects alias conflicts.
   *
   * @covers ::getReadExpressions
   * @covers ::valuesToApi4
   */
  public function testNativeModeHasNoDerivedReadFieldsOrAliases(): void {
    $mapper = $this->mapper(CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE);

    $this->assertSame([], $mapper->getReadExpressions('Contact'));
    $this->assertSame([], $mapper->getReadExpressions('Address'));
    $this->assertSame('current_employer', $mapper->toApi4('contact', 'current_employer'));
    $this->assertSame('world_region', $mapper->toApi4('address', 'world_region'));

    // assignee_id is not an alias of anything here, so two unrelated keys are
    // simply two unrelated keys rather than a contradiction.
    $this->assertSame(
      ['assignee_id' => [2], 'assignee_contact_id' => [3]],
      $mapper->valuesToApi4('activity', [
        'assignee_id' => [2],
        'assignee_contact_id' => [3],
      ]),
    );
  }

  /**
   * A record's fields are renamed for the record entity alone.
   *
   * API4 names a record's fields without their group. The group here has a
   * field called `title`, which Event and others also have: renaming it
   * anywhere but on the record would turn their titles into `custom_5`.
   *
   * @covers ::toApi4
   * @covers ::valuesToApi4
   * @covers ::recordFromApi4
   * @covers ::getMultiRecordCustomGroups
   */
  public function testCustomRecordNamesStayWithTheRecord(): void {
    $mapper = $this->recordMapper();

    $this->assertSame('title', $mapper->toApi4('Custom_Awards', 'custom_5'));
    $this->assertSame('amount', $mapper->toApi4('Custom_Awards', 'custom_6'));
    $this->assertSame('entity_id', $mapper->toApi4('Custom_Awards', 'entity_id'));
    $this->assertSame('title', $mapper->toApi4('Custom_Awards', 'title'));

    $this->assertSame(
      ['entity_id' => 3, 'title' => 'Gold', 'amount' => 10.5],
      $mapper->valuesToApi4('Custom_Awards', ['entity_id' => 3, 'custom_5' => 'Gold', 'custom_6' => 10.5]),
    );
    // A record keeps API4's values: the list stays a list, in `auto` too.
    $this->assertSame(
      ['id' => 9, 'entity_id' => 3, 'custom_5' => 'Gold', 'custom_7' => ['a', 'b']],
      $mapper->recordFromApi4('Custom_Awards', ['id' => 9, 'entity_id' => 3, 'title' => 'Gold', 'levels' => ['a', 'b']]),
    );
    $this->assertSame([], $mapper->getMultiRecordCustomGroups('Custom_Awards'));

    // Other entities are untouched, before and after the record was mapped.
    $this->assertSame('title', $mapper->toApi4('event', 'title'));
    $this->assertSame(['title' => 'Gala'], $mapper->recordFromApi4('event', ['title' => 'Gala']));
    $this->assertSame(['title' => 'Gala'], $mapper->valuesToApi4('event', ['title' => 'Gala']));
  }

  /**
   * Two spellings of one record field must agree.
   *
   * @covers ::valuesToApi4
   */
  public function testCustomRecordRejectsConflictingSpellings(): void {
    $this->expectException(\InvalidArgumentException::class);
    $this->recordMapper()->valuesToApi4('Custom_Awards', ['custom_5' => 'Gold', 'title' => 'Silver']);
  }

  /**
   * Builds a mapper that knows one multi-record group, Awards.
   */
  private function recordMapper(): CiviEntityFieldMapper {
    $group = [
      'id' => 2,
      'name' => 'Awards',
      'api4' => 'Custom_Awards',
      'fields' => ['custom_5' => 'title', 'custom_6' => 'amount', 'custom_7' => 'levels'],
    ];
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getMode')->willReturn(CiviEntityCapabilityRegistryInterface::MODE_AUTO);
    $registry->method('isApi4Native')->willReturn(FALSE);
    $registry->method('getCustomRecordGroup')->willReturnCallback(
      static fn(string $entity): ?array => $entity === 'Custom_Awards' ? $group : NULL,
    );
    $registry->method('getDefinition')->willReturnCallback(
      static fn(string $entity): array => $entity === 'Custom_Awards'
        ? ['api3' => 'Custom_Awards', 'api4' => 'Custom_Awards', 'custom_record' => 'Awards']
        : ['api3' => $entity, 'api4' => ''],
    );
    $mapper = new CiviEntityFieldMapper($this->createStub(Civicrm::class), $registry);
    // No serialized columns to look up for Event; the lookup needs CiviCRM.
    (new \ReflectionProperty($mapper, 'serializedFields'))->setValue($mapper, ['event' => []]);
    return $mapper;
  }

}
