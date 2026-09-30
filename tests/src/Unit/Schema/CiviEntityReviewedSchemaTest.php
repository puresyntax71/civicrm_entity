<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Schema;

use Drupal\civicrm_entity\Schema\CiviEntityReviewedSchema;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the explicitly reviewed CiviCRM Entity base-field schema.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Schema\CiviEntityReviewedSchema
 */
#[Group('civicrm_entity')]
final class CiviEntityReviewedSchemaTest extends TestCase {

  /**
   * A normal comparison leaves a missing baseline unreviewed and unwritten.
   *
   * Removing the explicit acceptance requirement would make this fail.
   *
   * @covers ::compare
   */
  public function testMissingBaselineIsUnreviewedWithoutWriting(): void {
    $factory = new KeyValueMemoryFactory();
    $schema = new CiviEntityReviewedSchema($factory);

    $result = $schema->compare('civicrm_contact', ['name' => $this->field()]);

    $this->assertSame('unreviewed', $result['status']);
    $this->assertSame([], $result['changes']);
    $this->assertFalse($factory->get('civicrm_entity.reviewed_schema')->has('base_fields'));
  }

  /**
   * Acceptance stores portable sorted scalar signatures for a later instance.
   *
   * Storing definition objects or skipping signature fields would make this
   * fail when the value is read by a new service instance.
   *
   * @covers ::accept
   * @covers ::compare
   */
  public function testAcceptanceStoresSortedScalarSignatures(): void {
    $factory = new KeyValueMemoryFactory();
    $schema = new CiviEntityReviewedSchema($factory);
    $fields = [
      'zebra' => $this->field('string', '', '', 1, FALSE, ''),
      'alpha' => $this->field('datetime', '', 'datetime', -1, TRUE, 'example_options'),
    ];

    $schema->accept(['civicrm_contact' => $fields], 1234);

    $stored = $factory->get('civicrm_entity.reviewed_schema')->get('base_fields');
    $this->assertSame([
      'version' => 1,
      'reviewed_at' => 1234,
      'entities' => [
        'civicrm_contact' => [
          'alpha' => [
            'type' => 'datetime',
            'target_type' => '',
            'datetime_type' => 'datetime',
            'cardinality' => -1,
            'custom_storage' => TRUE,
            'allowed_values_function' => 'example_options',
          ],
          'zebra' => [
            'type' => 'string',
            'target_type' => '',
            'datetime_type' => '',
            'cardinality' => 1,
            'custom_storage' => FALSE,
            'allowed_values_function' => '',
          ],
        ],
      ],
    ], $stored);
    $this->assertSame('ok', (new CiviEntityReviewedSchema($factory))->compare('civicrm_contact', $fields)['status']);
  }

  /**
   * Invalid or unrecognised stored records are unreviewed and are untouched.
   *
   * Accepting malformed data as a baseline would hide a schema change.
   *
   * @covers ::compare
   */
  public function testMalformedAndUnknownBaselinesAreUnreviewedWithoutWriting(): void {
    $factory = new KeyValueMemoryFactory();
    $store = $factory->get('civicrm_entity.reviewed_schema');
    $field = ['name' => $this->field()];

    foreach ([
      ['version' => 2, 'reviewed_at' => 1234, 'entities' => []],
      [
        'version' => 1,
        'reviewed_at' => 1234,
        'entities' => [
          'civicrm_contact' => [
            'name' => [
              'type' => 'string',
              'target_type' => '',
              'datetime_type' => '',
              'cardinality' => 1,
              'custom_storage' => FALSE,
              'allowed_values_function' => '',
            ],
          ],
        ],
        'unexpected' => TRUE,
      ],
      ['version' => 1, 'reviewed_at' => 1234, 'entities' => ['civicrm_contact' => ['name' => ['type' => 'string']]]],
    ] as $stored) {
      $store->set('base_fields', $stored);
      $this->assertSame('unreviewed', (new CiviEntityReviewedSchema($factory))->compare('civicrm_contact', $field)['status']);
      $this->assertSame($stored, $store->get('base_fields'));
    }
  }

  /**
   * Additions, removals, and each signature dimension are reviewed drift.
   *
   * Omitting any comparison dimension would let an incompatible field change
   * pass as reviewed.
   *
   * @covers ::compare
   */
  public function testSchemaChangesAreDriftUntilExplicitAcceptance(): void {
    $factory = new KeyValueMemoryFactory();
    $schema = new CiviEntityReviewedSchema($factory);
    $schema->accept([
      'civicrm_contact' => [
        'removed' => $this->field(),
        'changed' => $this->field(),
      ],
    ], 1234);
    $live = [
      'added' => $this->field(),
      'changed' => $this->field('entity_reference', 'civicrm_contact', 'date', -1, TRUE, 'options'),
    ];

    $result = $schema->compare('civicrm_contact', $live);

    $this->assertSame('drift', $result['status']);
    $this->assertSame(['added'], $result['changes']['added']);
    $this->assertSame(['removed'], $result['changes']['removed']);
    $this->assertSame([
      'type', 'target_type', 'datetime_type', 'cardinality', 'custom_storage', 'allowed_values_function',
    ], array_keys($result['changes']['changed']['changed']));
    $this->assertSame('drift', $schema->compare('civicrm_contact', $live)['status']);
    $schema->accept(['civicrm_contact' => $live], 5678);
    $this->assertSame('ok', $schema->compare('civicrm_contact', $live)['status']);
  }

  /**
   * Creates a field definition double with all schema-signature dimensions.
   */
  private function field(string $type = 'string', string $targetType = '', string $datetimeType = '', int $cardinality = 1, bool $customStorage = FALSE, string $allowedValuesFunction = ''): object {
    return new class($type, $targetType, $datetimeType, $cardinality, $customStorage, $allowedValuesFunction) {

      public function __construct(
        private readonly string $type,
        private readonly string $targetType,
        private readonly string $datetimeType,
        private readonly int $cardinality,
        private readonly bool $customStorage,
        private readonly string $allowedValuesFunction,
      ) {
      }

      /**
       * Returns the Drupal field type.
       */
      public function getType(): string {
        return $this->type;
      }

      /**
       * Returns one storage setting.
       */
      public function getSetting(string $name): string {
        return match ($name) {
          'target_type' => $this->targetType,
          'datetime_type' => $this->datetimeType,
          'allowed_values_function' => $this->allowedValuesFunction,
          default => '',
        };
      }

      /**
       * Returns the field cardinality.
       */
      public function getCardinality(): int {
        return $this->cardinality;
      }

      /**
       * Returns whether the field has custom storage.
       */
      public function hasCustomStorage(): bool {
        return $this->customStorage;
      }

    };
  }

}
