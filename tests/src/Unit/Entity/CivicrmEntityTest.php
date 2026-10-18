<?php

namespace Drupal\Tests\civicrm_entity\Unit\Entity;

use Drupal\civicrm_entity\Entity\CivicrmEntity;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Field\Plugin\Field\FieldType\BooleanItem;
use Drupal\Core\Field\Plugin\Field\FieldType\EntityReferenceItem;
use Drupal\options\Plugin\Field\FieldType\ListStringItem;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Drupal\civicrm_entity\Entity\CivicrmEntity
 */
#[Group('civicrm_entity')]
class CivicrmEntityTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * Serialized Drupal scalars are decoded, including intentional empties.
   *
   * Removing the serialized-field exception from civicrmApiNormalize() makes
   * each empty case disappear from an API4 update, so a user cannot clear the
   * corresponding CiviCRM structure.
   *
   * @covers ::civicrmApiNormalize
   */
  #[DataProvider('serializedValueProvider')]
  public function testNormalizeKeepsSerializedValues(int $serializeType, array $values, mixed $expected): void {
    $entity = $this->entityWithFieldValues($serializeType, $values);

    $this->assertSame(['structured' => $expected], $entity->civicrmApiNormalize());
  }

  /**
   * Provides non-empty and empty structures in CiviCRM's scalar formats.
   */
  public static function serializedValueProvider(): array {
    self::registerCivicrmClassLoader();
    return [
      'JSON map' => [\CRM_Core_DAO::SERIALIZE_JSON, [['value' => '{"visa":"Visa"}']], ['visa' => 'Visa']],
      'empty JSON map' => [\CRM_Core_DAO::SERIALIZE_JSON, [['value' => '[]']], []],
      'PHP map' => [\CRM_Core_DAO::SERIALIZE_PHP, [['value' => 'a:1:{s:4:"card";s:4:"Visa";}']], ['card' => 'Visa']],
      'empty PHP map' => [\CRM_Core_DAO::SERIALIZE_PHP, [['value' => 'a:0:{}']], []],
      'comma-key-value map' => [
        \CRM_Core_DAO::SERIALIZE_COMMA_KEY_VALUE,
        [['value' => 'card=Visa']],
        ['card' => 'Visa'],
      ],
      'empty comma-key-value map' => [\CRM_Core_DAO::SERIALIZE_COMMA_KEY_VALUE, [['value' => '']], []],
      // FieldItemList::setValue(NULL) clears its item list entirely.
      'NULL clear' => [\CRM_Core_DAO::SERIALIZE_JSON, [], NULL],
    ];
  }

  /**
   * List serializations still filter their blank deltas before API4 writes.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeFiltersBlankListSerializationDeltas(): void {
    $entity = $this->entityWithFieldValues(
      \CRM_Core_DAO::SERIALIZE_COMMA,
      [['value' => 'tag'], ['value' => '']],
      2,
    );

    $this->assertSame(['structured' => ['tag']], $entity->civicrmApiNormalize());
  }

  /**
   * Ordinary empty values retain CiviCRM Entity's historical omission rule.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeOmitsOrdinaryEmptyValues(): void {
    $entity = $this->entityWithFieldValues(NULL, [['value' => '']]);

    $this->assertSame([], $entity->civicrmApiNormalize());
  }

  /**
   * A field emptied since the entity was loaded is sent as a clear (J13).
   *
   * @covers ::civicrmApiNormalize
   */
  #[DataProvider('clearProvider')]
  public function testNormalizeClearsFieldEmptiedSinceLoad(?int $serializeType, int $cardinality, array $before): void {
    $entity = $this->entityWithFieldValues($serializeType, [], $cardinality);
    $entity->markLoadedFromCivicrm();
    $entity->setOriginal($this->entityWithFieldValues($serializeType, $before, $cardinality));

    $this->assertSame(['structured' => ''], $entity->civicrmApiNormalize());
  }

  /**
   * A scalar and a list field, each with a value before the save.
   */
  public static function clearProvider(): array {
    self::registerCivicrmClassLoader();
    return [
      'scalar' => [NULL, 1, [['value' => 'Old']]],
      'list' => [\CRM_Core_DAO::SERIALIZE_SEPARATOR_BOOKEND, -1, [['value' => 'a'], ['value' => 'b']]],
    ];
  }

  /**
   * A value its widget could not have shown is not cleared.
   *
   * A form submits such a field empty although nobody emptied it: a
   * reference to an entity that does not load, an option no longer offered.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeLeavesOutValuesNoFormCouldShow(): void {
    foreach ([
      'an unloaded reference' => $this->referenceItem(NULL),
      'an option not offered' => $this->optionItem('retired', ['current']),
    ] as $label => $item) {
      $entity = $this->entityWithFieldValues(NULL, []);
      $entity->markLoadedFromCivicrm();
      $entity->setOriginal($this->entityWithItems([$item]));
      $this->assertSame([], $entity->civicrmApiNormalize(), $label);
    }

    foreach ([
      'a reference whose entity loads' => $this->referenceItem($this->createStub(EntityInterface::class)),
      'an option offered' => $this->optionItem('current', ['current']),
    ] as $label => $item) {
      $entity = $this->entityWithFieldValues(NULL, []);
      $entity->markLoadedFromCivicrm();
      $entity->setOriginal($this->entityWithItems([$item]));
      $this->assertSame(['structured' => ''], $entity->civicrmApiNormalize(), $label);
    }
  }

  /**
   * A boolean goes to CiviCRM as 0 or 1 (J38).
   *
   * API3 stores FALSE as NULL, and an unticked box submitted programmatically,
   * or set through the entity API, is FALSE: a stored No became empty.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeSendsBooleansAsIntegers(): void {
    $this->assertSame(['structured' => 0], $this->entityWithFieldValues(NULL, [['value' => FALSE]])->civicrmApiNormalize());
    $this->assertSame(['structured' => 1], $this->entityWithFieldValues(NULL, [['value' => TRUE]])->civicrmApiNormalize());
  }

  /**
   * A boolean API3 read as '' held nothing, so it is not cleared (J38).
   *
   * API3 reads an empty value as '', which BooleanItem does not count as
   * empty. Sent as a clear, CiviCRM added a row to the group's table.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeLeavesOutBooleanReadAsEmptyString(): void {
    $entity = $this->entityWithFieldValues(NULL, []);
    $entity->markLoadedFromCivicrm();
    $entity->setOriginal($this->entityWithItems([$this->booleanItem('')]));
    $this->assertSame([], $entity->civicrmApiNormalize());

    $entity->setOriginal($this->entityWithItems([$this->booleanItem('0')]));
    $this->assertSame(['structured' => ''], $entity->civicrmApiNormalize(), 'A stored No is cleared.');
  }

  /**
   * Builds a boolean item holding the given value, empty only when NULL.
   */
  private function booleanItem(?string $value): BooleanItem {
    return new class($value) extends BooleanItem {

      public function __construct(protected ?string $stored) {
      }

      /**
       * {@inheritdoc}
       */
      public function isEmpty() {
        return $this->stored === NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function __get($name) {
        return $name === 'value' ? $this->stored : NULL;
      }

    };
  }

  /**
   * Builds a reference item whose target is the given entity, or none.
   */
  private function referenceItem(?EntityInterface $target): EntityReferenceItem {
    return new class($target) extends EntityReferenceItem {

      public function __construct(protected ?EntityInterface $target) {
      }

      /**
       * {@inheritdoc}
       */
      public function isEmpty() {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function __get($name) {
        return $name === 'entity' ? $this->target : NULL;
      }

    };
  }

  /**
   * Builds a list item holding a value, with the values its field offers.
   */
  private function optionItem(string $value, array $offered): ListStringItem {
    return new class($value, $offered) extends ListStringItem {

      public function __construct(protected string $stored, protected array $offered) {
      }

      /**
       * {@inheritdoc}
       */
      public function isEmpty() {
        return FALSE;
      }

      /**
       * {@inheritdoc}
       */
      public function __get($name) {
        return $name === 'value' ? $this->stored : NULL;
      }

      /**
       * {@inheritdoc}
       */
      public function getSettableValues($account = NULL) {
        return $this->offered;
      }

    };
  }

  /**
   * A field that was empty before the save stays out of the request.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeLeavesOutFieldEmptyBefore(): void {
    $entity = $this->entityWithFieldValues(NULL, [['value' => '']]);
    $entity->markLoadedFromCivicrm();
    $entity->setOriginal($this->entityWithFieldValues(NULL, [['value' => '']]));

    $this->assertSame([], $entity->civicrmApiNormalize());
  }

  /**
   * An entity not read from CiviCRM updates only the fields it holds.
   *
   * Built with an existing ID and saved as an update, it is a partial one, as
   * in 4.0.x: its empty fields are what its caller did not set.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeLeavesOutEmptyFieldsOfPartialEntity(): void {
    $entity = $this->entityWithFieldValues(NULL, []);
    $entity->setOriginal($this->entityWithFieldValues(NULL, [['value' => 'Old']]));

    $this->assertSame([], $entity->civicrmApiNormalize());
  }

  /**
   * A multi-record custom field is never sent with the entity.
   *
   * It lists every record's value. Sent back as plain custom_N, CiviCRM would
   * store the list as one new record.
   *
   * @covers ::civicrmApiNormalize
   */
  public function testNormalizeSkipsMultiRecordCustomFields(): void {
    $entity = $this->entityWithFieldValues(
      NULL,
      [['value' => 'First'], ['value' => 'Second']],
      -1,
      ['civicrm_entity_multi_record_group' => 'Awards'],
    );

    $this->assertSame([], $entity->civicrmApiNormalize());
  }

  /**
   * Builds an entity whose one field holds the given items.
   */
  private function entityWithItems(array $items): CivicrmEntity {
    return $this->entityWithFieldValues(NULL, [], 1, [], $items);
  }

  /**
   * Builds an entity with one scalar field and no Drupal container.
   */
  private function entityWithFieldValues(?int $serializeType, array $values, int $cardinality = 1, array $settings = [], ?array $fieldItems = NULL): CivicrmEntity {
    $storage = new class($serializeType, $cardinality, $settings) {

      public function __construct(private ?int $serializeType, private int $cardinality, private array $settings) {
      }

      /**
       * Reports the field as a base field.
       */
      public function isBaseField(): bool {
        return TRUE;
      }

      /**
       * Reports the field type.
       */
      public function getType(): string {
        return 'string_long';
      }

      /**
       * Names the main property.
       */
      public function getMainPropertyName(): string {
        return 'value';
      }

      /**
       * Returns the cardinality the test asked for.
       */
      public function getCardinality(): int {
        return $this->cardinality;
      }

      /**
       * Returns the serialization type or another test-supplied setting.
       */
      public function getSetting(string $name): mixed {
        return $name === 'civicrm_entity_serialize' ? $this->serializeType : $this->settings[$name] ?? NULL;
      }

    };
    $definition = new class($storage) {

      public function __construct(private object $storage) {
      }

      /**
       * Returns the storage definition double.
       */
      public function getFieldStorageDefinition(): object {
        return $this->storage;
      }

    };
    $items = new class($definition, $values) implements \IteratorAggregate {

      public function __construct(private object $definition, private array $values) {
      }

      /**
       * Drops the items holding NULL or an empty string.
       */
      public function filterEmptyItems(): void {
        $this->values = array_values(array_filter(
          $this->values,
          static fn(array $item): bool => $item['value'] !== NULL && $item['value'] !== '',
        ));
      }

      /**
       * Whether no item holds a value.
       */
      public function isEmpty(): bool {
        return $this->values === [] || !array_filter(
          $this->values,
          static fn(array $item): bool => $item['value'] !== NULL && $item['value'] !== '',
        );
      }

      /**
       * Returns the raw item values.
       */
      public function getValue(): array {
        return $this->values;
      }

      /**
       * Returns the field definition double.
       */
      public function getFieldDefinition(): object {
        return $this->definition;
      }

      /**
       * Yields one item double per value.
       */
      public function getIterator(): \Traversable {
        foreach ($this->values as $itemValue) {
          yield new class($itemValue['value']) {

            public function __construct(private mixed $value) {
            }

            /**
             * Whether the item holds NULL or an empty string.
             */
            public function isEmpty(): bool {
              return $this->value === NULL || $this->value === '';
            }

            /**
             * Returns a double for the named property.
             */
            public function get(string $property): object {
              return new class($this->value) {

                public function __construct(private mixed $value) {
                }

                /**
                 * Returns the property value.
                 */
                public function getValue(): mixed {
                  return $this->value;
                }

              };
            }

          };
        }
      }

    };

    // One class for every entity built here: getOriginal() returns static.
    return new class(['structured' => $fieldItems ?? $items]) extends CivicrmEntity {

      public function __construct(private array $testFields) {
      }

      /**
       * {@inheritdoc}
       */
      public function getFields($include_computed = TRUE) {
        return $this->testFields;
      }

      /**
       * {@inheritdoc}
       */
      public function hasField($field_name) {
        return isset($this->testFields[$field_name]);
      }

      /**
       * {@inheritdoc}
       */
      public function get($field_name) {
        return $this->testFields[$field_name];
      }

    };
  }

}
