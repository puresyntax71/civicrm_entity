<?php

namespace Drupal\Tests\civicrm_entity\Unit\Entity;

use Drupal\civicrm_entity\Entity\CivicrmEntity;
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
      'comma-key-value map' => [\CRM_Core_DAO::SERIALIZE_COMMA_KEY_VALUE, [['value' => 'card=Visa']], ['card' => 'Visa']],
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
   * Builds an entity with one scalar field and no Drupal container.
   */
  private function entityWithFieldValues(?int $serializeType, array $values, int $cardinality = 1): CivicrmEntity {
    $storage = new class($serializeType, $cardinality) {

      public function __construct(private ?int $serializeType, private int $cardinality) {
      }

      public function isBaseField(): bool {
        return TRUE;
      }

      public function getType(): string {
        return 'string_long';
      }

      public function getMainPropertyName(): string {
        return 'value';
      }

      public function getCardinality(): int {
        return $this->cardinality;
      }

      public function getSetting(string $name): ?int {
        return $name === 'civicrm_entity_serialize' ? $this->serializeType : NULL;
      }

    };
    $definition = new class($storage) {

      public function __construct(private object $storage) {
      }

      public function getFieldStorageDefinition(): object {
        return $this->storage;
      }

    };
    $items = new class($definition, $values) implements \IteratorAggregate {

      public function __construct(private object $definition, private array $values) {
      }

      public function filterEmptyItems(): void {
        $this->values = array_values(array_filter(
          $this->values,
          static fn(array $item): bool => $item['value'] !== NULL && $item['value'] !== '',
        ));
      }

      public function isEmpty(): bool {
        return $this->values === [] || !array_filter(
          $this->values,
          static fn(array $item): bool => $item['value'] !== NULL && $item['value'] !== '',
        );
      }

      public function getValue(): array {
        return $this->values;
      }

      public function getFieldDefinition(): object {
        return $this->definition;
      }

      public function getIterator(): \Traversable {
        foreach ($this->values as $itemValue) {
          yield new class($itemValue['value']) {

            public function __construct(private mixed $value) {
            }

            public function get(string $property): object {
              return new class($this->value) {

                public function __construct(private mixed $value) {
                }

                public function getValue(): mixed {
                  return $this->value;
                }

              };
            }

          };
        }
      }

    };

    return new class(['structured' => $items]) extends CivicrmEntity {

      public function __construct(private array $testFields) {
      }

      public function getFields($include_computed = TRUE) {
        return $this->testFields;
      }

    };
  }

}
