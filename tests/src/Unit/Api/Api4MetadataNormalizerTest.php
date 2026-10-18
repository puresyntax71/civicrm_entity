<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm_entity\Api\Api4MetadataNormalizer;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests conversion of API4 field metadata to CE's legacy contract.
 *
 * Foreign-key resolution is deliberately not covered here. It goes through
 * CoreUtil::getInfoItem(), and CiviCRM aborts the process with a bare die()
 * when no DSN is configured rather than throwing, so the normalizer's
 * try/catch cannot contain it outside a booted CiviCRM. That branch belongs to
 * the kernel suite.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\Api4MetadataNormalizer
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class Api4MetadataNormalizerTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * Only stored fields become CE fields.
   *
   * API4 reports Extra and Filter pseudo-fields alongside real columns. Those
   * are computed and have no storage, so they must never reach a Drupal base
   * field. Custom is neither -- it is a real, stored, site-defined column, and
   * exposing those is most of what this module is for.
   *
   * @covers ::normalize
   */
  #[DataProvider('fieldTypeProvider')]
  public function testOnlyStoredFieldsAreNormalized(?string $type, bool $expected): void {
    $field = ['name' => 'subject', 'data_type' => 'String'];
    if ($type !== NULL) {
      $field['type'] = $type;
    }

    $normalized = $this->normalizer()->normalize('activity', $field);

    $this->assertSame($expected, $normalized !== NULL, (string) $type);
  }

  /**
   * A writable Extra field is a base field in api4_native and nowhere else.
   *
   * API4 marks a field Extra when it implements it through a bridge rather
   * than a column: Activity's source, target and assignee contacts through
   * ActivityContact. Compatibility modes obtain their schema from live API3
   * metadata; rejecting these fields in native mode would silently remove
   * real fields from its API4 schema.
   *
   * @covers ::normalize
   * @covers ::isNativeStoredField
   */
  #[DataProvider('extraFieldProvider')]
  public function testExtraFieldsAreAdmittedOnlyInNativeMode(bool $native, bool $readonly, bool $expected): void {
    $field = [
      'name' => 'assignee_contact_id',
      'type' => 'Extra',
      'data_type' => 'Integer',
      'readonly' => $readonly,
    ];

    $normalized = $this->normalizer($native)->normalize('activity', $field);

    $this->assertSame($expected, $normalized !== NULL);
  }

  /**
   * A bridge-backed foreign key is an integer, and a list of them multi-valued.
   *
   * Case's client arrives from API4 as `type: Extra`, `fk_entity: Contact`,
   * `data_type: Array`. Reading `Array` (or a missing type) as String made the
   * client a plain text base field in api4_native; a list of IDs is an integer
   * reference with unlimited cardinality, which `serialize` expresses.
   *
   * @covers ::normalize
   */
  #[DataProvider('foreignKeyListProvider')]
  public function testForeignKeyListIsMultiValuedInteger(array $field, bool $multiValued): void {
    $normalized = $this->normalizer(TRUE)->normalize('case', $field + [
      'name' => 'contact_id',
      'type' => 'Extra',
      'fk_entity' => 'Contact',
      'readonly' => FALSE,
    ]);

    $this->assertSame(\CRM_Utils_Type::T_INT, $normalized['type']);
    $this->assertSame('Integer', $normalized['data_type']);
    $this->assertSame('Contact', $normalized['FKApiName']);
    $this->assertSame($multiValued, !empty($normalized['serialize']));
  }

  /**
   * Provides the two spellings API4 uses for a bridge-backed foreign key.
   */
  public static function foreignKeyListProvider(): array {
    return [
      'typed as Array' => [['data_type' => 'Array'], TRUE],
      'untyped' => [[], FALSE],
    ];
  }

  /**
   * Provides Extra field cases: mode, readonly, and whether it is admitted.
   */
  public static function extraFieldProvider(): array {
    return [
      'writable in native' => [TRUE, FALSE, TRUE],
      'read-only in native' => [TRUE, TRUE, FALSE],
      'writable in a compatibility mode' => [FALSE, FALSE, FALSE],
      'read-only in a compatibility mode' => [FALSE, TRUE, FALSE],
    ];
  }

  /**
   * Provides API4 field types and whether they are admitted.
   */
  public static function fieldTypeProvider(): array {
    return [
      'real column' => ['Field', TRUE],
      'absent defaults to Field' => [NULL, TRUE],
      // Extra is admitted in api4_native only; see the dedicated test below.
      'bridge-backed extra' => ['Extra', FALSE],
      'filter pseudo-field' => ['Filter', FALSE],
      // CustomFieldSpec::$type. Rejecting this dropped every custom field on
      // the site in the since-removed api4_strict.
      'site-defined custom field' => ['Custom', TRUE],
      'unknown future type' => ['SomethingElse', FALSE],
    ];
  }

  /**
   * A custom field survives normalization under its legacy custom_N name.
   *
   * Native mode uses this normalized API4 metadata as its schema. The
   * compatibility modes obtain custom-field structure from live API3 metadata.
   *
   * @covers ::normalize
   */
  public function testCustomFieldsAreAdmitted(): void {
    $normalized = $this->normalizer()->normalize('contact', [
      'name' => 'CeTestSingle.favourite_colour',
      'type' => 'Custom',
      'data_type' => 'String',
      'label' => 'Favourite Colour',
      'custom_field_id' => 7,
    ]);

    $this->assertNotNull($normalized);
    $this->assertSame('Custom', $normalized['api4_type']);
  }

  /**
   * API4 data types map onto the legacy structural type codes.
   *
   * @covers ::normalize
   */
  #[DataProvider('dataTypeProvider')]
  public function testDataTypesMapToLegacyTypeCodes(string $dataType, int $expected): void {
    $normalized = $this->normalizer()->normalize('contact', [
      'name' => 'field',
      'type' => 'Field',
      'data_type' => $dataType,
    ]);

    $this->assertSame($expected, $normalized['type'], $dataType);
    $this->assertSame($dataType, $normalized['data_type']);
  }

  /**
   * Provides API4 data types and their legacy CRM_Utils_Type codes.
   */
  public static function dataTypeProvider(): array {
    // Data providers run before setUpBeforeClass(), so the loader has to be
    // registered here too for the type constants to resolve.
    self::registerCivicrmClassLoader();
    return [
      ['Integer', \CRM_Utils_Type::T_INT],
      ['Boolean', \CRM_Utils_Type::T_BOOLEAN],
      ['Money', \CRM_Utils_Type::T_MONEY],
      ['Float', \CRM_Utils_Type::T_FLOAT],
      ['Text', \CRM_Utils_Type::T_TEXT],
      ['Email', \CRM_Utils_Type::T_EMAIL],
      ['Url', \CRM_Utils_Type::T_URL],
      ['Date', \CRM_Utils_Type::T_DATE],
      ['Timestamp', \CRM_Utils_Type::T_TIMESTAMP],
      ['String', \CRM_Utils_Type::T_STRING],
      ['SomethingUnknown', \CRM_Utils_Type::T_STRING],
      ['EntityReference', \CRM_Utils_Type::T_INT],
      ['ContactReference', \CRM_Utils_Type::T_INT],
    ];
  }

  /**
   * A datetime is the combined date-and-time code, not a plain date.
   *
   * @covers ::normalize
   */
  public function testDatetimeIsDistinctFromDate(): void {
    $date = $this->normalizer()->normalize('event', [
      'name' => 'd',
      'type' => 'Field',
      'data_type' => 'Date',
    ]);
    $datetime = $this->normalizer()->normalize('event', [
      'name' => 'dt',
      'type' => 'Field',
      'data_type' => 'Timestamp',
    ]);

    $this->assertNotSame($date['type'], $datetime['type']);
  }

  /**
   * Required, options and defaults translate to the legacy keys.
   *
   * @covers ::normalize
   */
  public function testLegacyContractKeysArePopulated(): void {
    $normalized = $this->normalizer()->normalize('campaign', [
      'name' => 'status_id',
      'type' => 'Field',
      'data_type' => 'Integer',
      'title' => 'Status',
      'description' => 'Campaign status',
      'required' => TRUE,
      'options' => [1 => 'Planned'],
      'default_value' => 1,
      'input_type' => 'Select',
      'input_attrs' => ['maxlength' => 32],
    ]);

    $this->assertSame(1, $normalized['api.required']);
    $this->assertTrue($normalized['pseudoconstant']);
    $this->assertSame(1, $normalized['api.default']);
    $this->assertSame(32, $normalized['maxlength']);
    $this->assertSame('Select', $normalized['html_type']);
    $this->assertSame('Select', $normalized['html']['type']);
    $this->assertSame('Status', $normalized['title']);
    $this->assertSame('Campaign status', $normalized['description']);
  }

  /**
   * Serialized field metadata retains CiviCRM's numeric serialization type.
   *
   * FieldDefinitionProvider needs the exact type to distinguish a list from
   * an associative JSON, PHP, or comma-key-value structure.
   *
   * @covers ::normalize
   */
  #[DataProvider('serializationTypeProvider')]
  public function testSerializationTypeIsPreserved(int $serializeType): void {
    $normalized = $this->normalizer(TRUE)->normalize('payment_processor', [
      'name' => 'structured_value',
      'type' => 'Field',
      'data_type' => 'String',
      'serialize' => $serializeType,
    ]);

    $this->assertSame($serializeType, $normalized['serialize']);
  }

  /**
   * Provides CiviCRM's associative and list serialization types.
   */
  public static function serializationTypeProvider(): array {
    self::registerCivicrmClassLoader();
    return [
      'JSON map' => [\CRM_Core_DAO::SERIALIZE_JSON],
      'PHP map' => [\CRM_Core_DAO::SERIALIZE_PHP],
      'comma-key-value map' => [\CRM_Core_DAO::SERIALIZE_COMMA_KEY_VALUE],
      'comma list' => [\CRM_Core_DAO::SERIALIZE_COMMA],
    ];
  }

  /**
   * A field that is not required carries no api.required key.
   *
   * @covers ::normalize
   */
  public function testOptionalFieldsAreNotMarkedRequired(): void {
    $normalized = $this->normalizer()->normalize('campaign', [
      'name' => 'title',
      'type' => 'Field',
      'data_type' => 'String',
      'required' => FALSE,
    ]);

    $this->assertArrayNotHasKey('api.required', $normalized);
    $this->assertArrayNotHasKey('pseudoconstant', $normalized);
  }

  /**
   * A missing title falls back to a humanised field name.
   *
   * @covers ::normalize
   */
  public function testTitleFallsBackToTheFieldName(): void {
    $normalized = $this->normalizer()->normalize('contact', [
      'name' => 'legal_identifier',
      'type' => 'Field',
      'data_type' => 'String',
    ]);

    $this->assertSame('Legal Identifier', $normalized['title']);
    $this->assertSame('', $normalized['description']);
  }

  /**
   * A text area's row count is where API3 reports it, at the top level.
   *
   * FieldDefinitionProvider sizes the field's widget from it.
   *
   * @covers ::normalize
   */
  public function testTextAreaRowsArePopulated(): void {
    $normalized = $this->normalizer()->normalize('activity', [
      'name' => 'details',
      'type' => 'Field',
      'data_type' => 'Text',
      'input_type' => 'RichTextEditor',
      'input_attrs' => ['rows' => '8', 'cols' => 60],
    ]);
    $this->assertSame(8, $normalized['rows']);

    $normalized = $this->normalizer()->normalize('activity', [
      'name' => 'subject',
      'type' => 'Field',
      'data_type' => 'String',
      'input_type' => 'Text',
    ]);
    $this->assertArrayNotHasKey('rows', $normalized);
  }

  /**
   * Builds a normalizer whose mapper leaves names untouched.
   */
  private function normalizer(bool $native = FALSE): Api4MetadataNormalizer {
    $mapper = $this->createStub(CiviEntityFieldMapper::class);
    $mapper->method('recordFromApi4')->willReturnCallback(
      static fn(string $entity, array $record): array => $record,
    );
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('isApi4Native')->willReturn($native);
    return new Api4MetadataNormalizer($mapper, $registry);
  }

}
