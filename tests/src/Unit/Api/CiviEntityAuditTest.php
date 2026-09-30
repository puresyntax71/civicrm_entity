<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm_entity\Api\Api3EntityClient;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\CiviEntityAudit;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\civicrm_entity\Schema\CiviEntityReviewedSchema;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\KeyValueStore\KeyValueMemoryFactory;
use Drupal\views\ViewsData;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests detection of configuration referencing fields CE does not define.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\CiviEntityAudit
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class CiviEntityAuditTest extends TestCase {

  /**
   * An explicitly empty acceptance selection cannot create a blank baseline.
   *
   * Treating an empty list as all entities would mutate every reviewed schema.
   *
   * @covers ::acceptReviewedSchema
   */
  public function testExplicitlyEmptySchemaAcceptanceIsRejected(): void {
    $factory = new KeyValueMemoryFactory();
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinitions')->willReturn(['contact' => []]);
    $entityType = $this->createStub(EntityTypeInterface::class);
    $entityType->method('getProvider')->willReturn('civicrm_entity');
    $manager = $this->createStub(EntityTypeManagerInterface::class);
    $manager->method('hasDefinition')->willReturn(TRUE);
    $manager->method('getDefinition')->willReturn($entityType);
    $audit = new CiviEntityAudit(
      $registry,
      $this->createStub(Api3EntityClient::class),
      $this->createStub(Api4EntityClient::class),
      $manager,
      $this->createStub(ConfigFactoryInterface::class),
      new CiviEntitySchemaManifest(),
      $this->createStub(EntityFieldManagerInterface::class),
      new Api4WriteAdapterCollection([]),
      new CiviEntityReviewedSchema($factory),
    );

    $this->assertSame(['accepted' => [], 'invalid' => ['']], $audit->acceptReviewedSchema([]));
    $this->assertFalse($factory->get('civicrm_entity.reviewed_schema')->has('base_fields'));
  }

  /**
   * A configured field absent from the manifest is reported.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testUnknownConfiguredFieldIsReported(): void {
    $audit = $this->audit([
      'core.entity_view_display.civicrm_activity.default' => [
        'targetEntityType' => 'civicrm_activity',
        'content' => ['subject' => [], 'no_such_field' => []],
      ],
    ]);

    $unknown = $audit->getUnknownConfigurationFields();

    $this->assertArrayHasKey('activity', $unknown);
    $this->assertContains(
      'core.entity_view_display.civicrm_activity.default:no_such_field',
      $unknown['activity'],
    );
  }

  /**
   * A historical alias in configuration is not drift.
   *
   * Assignee_id is no longer a base field, but sites have long referenced it
   * in displays and Views. Reporting it as drift would force every such site
   * onto API3 for Activity.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testHistoricalAliasesAreNotReportedAsDrift(): void {
    $audit = $this->audit([
      'core.entity_view_display.civicrm_activity.default' => [
        'targetEntityType' => 'civicrm_activity',
        'content' => [
          'assignee_id' => [],
          'target_id' => [],
          'assignee_contact_id' => [],
        ],
      ],
    ]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * Module-provided and custom fields are always admitted.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testModuleAndCustomFieldsAreAdmitted(): void {
    $audit = $this->audit([
      'core.entity_form_display.civicrm_activity.default' => [
        'targetEntityType' => 'civicrm_activity',
        'content' => [
          'path' => [],
          'bundle' => [],
          'activity_end_datetime' => [],
          'custom_17' => [],
        ],
        'hidden' => ['custom_18' => TRUE],
      ],
    ]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * Hidden fields are checked as well as visible ones.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testHiddenFieldsAreChecked(): void {
    $audit = $this->audit([
      'core.entity_form_display.civicrm_activity.default' => [
        'targetEntityType' => 'civicrm_activity',
        'content' => [],
        'hidden' => ['ghost_field' => TRUE],
      ],
    ]);

    $unknown = $audit->getUnknownConfigurationFields();

    $this->assertContains(
      'core.entity_form_display.civicrm_activity.default:ghost_field',
      $unknown['activity'],
    );
  }

  /**
   * Configuration for non-CiviCRM entities is ignored.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testNonCivicrmDisplaysAreIgnored(): void {
    $audit = $this->audit([
      'core.entity_view_display.node.article.default' => [
        'targetEntityType' => 'node',
        'content' => ['whatever' => []],
      ],
    ]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * An extra field a module declares for the display is not drift.
   *
   * Search API puts `search_api_excerpt` on every view display of an indexed
   * entity type. It is a render element, not a claim about CiviCRM's schema,
   * and on the 4.0.8 upgrade test it alone reported every display as drifting.
   *
   * @covers ::getUnknownConfigurationFields
   * @covers ::displayFieldNames
   */
  public function testExtraFieldsAreNotReportedAsDrift(): void {
    $audit = $this->audit([
      'core.entity_view_display.civicrm_activity.default' => [
        'targetEntityType' => 'civicrm_activity',
        'bundle' => 'civicrm_activity',
        'content' => ['subject' => [], 'search_api_excerpt' => []],
      ],
    ], [], [
      'extra_fields' => [
        'civicrm_activity' => ['display' => ['search_api_excerpt' => []]],
      ],
    ]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * An extra field is only admitted on the display context that declares it.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testExtraFieldsAreScopedToTheirDisplayContext(): void {
    $options = [
      'extra_fields' => [
        'civicrm_activity' => ['form' => ['some_form_element' => []]],
      ],
    ];
    $display = [
      'targetEntityType' => 'civicrm_activity',
      'bundle' => 'civicrm_activity',
      'content' => ['some_form_element' => []],
    ];

    $unknown = $this->audit(
      ['core.entity_view_display.civicrm_activity.default' => $display],
      [],
      $options,
    )->getUnknownConfigurationFields();

    $this->assertSame(
      ['core.entity_view_display.civicrm_activity.default:some_form_element'],
      $unknown['activity'],
    );
  }

  /**
   * A configurable Drupal field on the type or a bundle is not drift.
   *
   * @covers ::getUnknownConfigurationFields
   * @covers ::displayFieldNames
   */
  public function testConfigurableFieldsAreNotReportedAsDrift(): void {
    $audit = $this->audit([
      'core.entity_view_display.civicrm_activity.meeting.default' => [
        'targetEntityType' => 'civicrm_activity',
        'bundle' => 'meeting',
        'content' => ['subject' => [], 'field_ce_meeting_note' => []],
      ],
    ], [], [
      'fields' => [
        'civicrm_activity' => ['subject', 'field_ce_meeting_note'],
      ],
    ]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * Views relationships name relationships, not fields of the base table.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testViewsRelationshipsAreSkipped(): void {
    $audit = $this->audit([], [
      'ce_activity' => [
        'base_table' => 'civicrm_activity',
        'display' => [
          'default' => [
            'display_options' => [
              'relationships' => ['contact' => ['table' => 'civicrm_activity', 'field' => 'contact']],
            ],
          ],
        ],
      ],
    ], ['entity_types' => ['civicrm_activity' => 'civicrm_entity']]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * A Views table that is not a CE entity type is not examined.
   *
   * Custom value tables share the `civicrm_` prefix without being entity
   * types; treating the prefix as proof invented entity types such as
   * `value_ce_sample_mul_4` and reported every handler on them.
   *
   * @covers ::getUnknownConfigurationFields
   * @covers ::isCiviEntityTable
   */
  public function testNonEntityTablesAreSkipped(): void {
    $audit = $this->audit([], [
      'ce_contact_custom' => [
        'base_table' => 'civicrm_contact',
        'display' => [
          'default' => [
            'display_options' => [
              'fields' => [
                'label_7' => ['table' => 'civicrm_value_ce_sample_mul_4', 'field' => 'label_7'],
              ],
            ],
          ],
        ],
      ],
    ], [
      'entity_types' => ['civicrm_contact' => 'civicrm_entity'],
      'views_data' => [],
    ]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * A Views handler the data does not back with a field names no field.
   *
   * `operations` is on every listing, `proximity` and `distance` on every
   * address one; each is computed by its plugin rather than read from a
   * column, and the Views data says so by omitting `entity field`.
   *
   * @covers ::getUnknownConfigurationFields
   * @covers ::viewsHandlerField
   */
  public function testViewsHandlersWithoutAnEntityFieldAreSkipped(): void {
    $audit = $this->audit([], [
      'ce_address' => [
        'base_table' => 'civicrm_address',
        'display' => [
          'default' => [
            'display_options' => [
              'fields' => ['operations' => ['table' => 'civicrm_address', 'field' => 'operations']],
              'filters' => ['proximity' => ['table' => 'civicrm_address', 'field' => 'proximity']],
              'sorts' => ['street_address' => ['table' => 'civicrm_address', 'field' => 'street_address']],
            ],
          ],
        ],
      ],
    ], [
      'entity_types' => ['civicrm_address' => 'civicrm_entity'],
      'views_data' => [
        'civicrm_address' => [
          'operations' => ['title' => 'Operations links'],
          'proximity' => ['filter' => ['id' => 'civicrm_entity_civicrm_address_proximity']],
          'street_address' => ['entity field' => 'street_address'],
        ],
      ],
    ]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * A column suffix addresses a property of a field, not another field.
   *
   * `details__value` is the `value` column of `details`. A name Views data has
   * never heard of is still reported, so the fallback does not swallow drift.
   *
   * @covers ::getUnknownConfigurationFields
   * @covers ::viewsHandlerField
   */
  public function testColumnSuffixesAreStrippedFromViewsHandlers(): void {
    $audit = $this->audit([], [
      'ce_activity' => [
        'base_table' => 'civicrm_activity',
        'display' => [
          'default' => [
            'display_options' => [
              'fields' => [
                'details__value' => ['table' => 'civicrm_activity', 'field' => 'details__value'],
                'ghost__value' => ['table' => 'civicrm_activity', 'field' => 'ghost__value'],
              ],
            ],
          ],
        ],
      ],
    ], [
      'entity_types' => ['civicrm_activity' => 'civicrm_entity'],
      'views_data' => ['civicrm_activity' => []],
    ]);

    $this->assertSame(['ce_activity:ghost'], $audit->getUnknownConfigurationFields()['activity']);
  }

  /**
   * The handler's own `entity_field` is used when Views data cannot answer.
   *
   * @covers ::viewsHandlerField
   */
  public function testHandlerEntityFieldIsUsedWithoutViewsData(): void {
    $audit = $this->audit([], [
      'ce_activity' => [
        'base_table' => 'civicrm_activity',
        'display' => [
          'default' => [
            'display_options' => [
              'fields' => [
                'details__value' => [
                  'table' => 'civicrm_activity',
                  'field' => 'details__value',
                  'entity_field' => 'details',
                ],
              ],
            ],
          ],
        ],
      ],
    ], ['entity_types' => ['civicrm_activity' => 'civicrm_entity']]);

    $this->assertSame([], $audit->getUnknownConfigurationFields());
  }

  /**
   * A View naming a field the entity does not have is still reported.
   *
   * @covers ::getUnknownConfigurationFields
   */
  public function testUnknownViewsFieldIsStillReported(): void {
    $audit = $this->audit([], [
      'ce_activity' => [
        'base_table' => 'civicrm_activity',
        'display' => [
          'default' => [
            'display_options' => [
              'fields' => ['no_such_field' => ['table' => 'civicrm_activity', 'field' => 'no_such_field']],
            ],
          ],
        ],
      ],
    ], [
      'entity_types' => ['civicrm_activity' => 'civicrm_entity'],
      'views_data' => ['civicrm_activity' => ['subject' => ['entity field' => 'subject']]],
    ]);

    $this->assertSame(['ce_activity:no_such_field'], $audit->getUnknownConfigurationFields()['activity']);
  }

  /**
   * Builds an audit over the given displays, Views and service answers.
   *
   * @param array $displays
   *   Display configuration keyed by configuration object ID.
   * @param array $views
   *   View configuration keyed by View ID. Views are only examined when at
   *   least one is given, which keeps the display-only tests honest.
   * @param array $options
   *   Optional service answers: `fields` and `extra_fields` for the entity
   *   field manager, `views_data` keyed by table, and `entity_types` mapping a
   *   Views table to the module that provides it.
   */
  private function audit(array $displays, array $views = [], array $options = []): CiviEntityAudit {
    // Each display object is returned by its own storage, the way the real
    // ones are: a form display's extra fields are not a view display's.
    $storages = [];
    foreach (['entity_view_display', 'entity_form_display'] as $type) {
      $storage = $this->createStub(EntityStorageInterface::class);
      $storage->method('loadMultiple')->willReturn($this->stubs(array_filter(
        $displays,
        static fn(string $id): bool => str_contains($id, '.' . $type . '.'),
        ARRAY_FILTER_USE_KEY,
      )));
      $storages[$type] = $storage;
    }
    $viewStorage = $this->createStub(EntityStorageInterface::class);
    $viewStorage->method('loadMultiple')->willReturn($this->stubs($views));
    $storages['view'] = $viewStorage;

    $entityTypes = $options['entity_types'] ?? [];
    $entityTypeManager = $this->createStub(EntityTypeManagerInterface::class);
    $entityTypeManager->method('hasDefinition')->willReturnCallback(
      static fn(string $type): bool => in_array($type, [
        'entity_view_display',
        'entity_form_display',
      ], TRUE)
      || ($type === 'view' && $views !== [])
      || isset($entityTypes[$type]),
    );
    $entityTypeManager->method('getStorage')->willReturnCallback(
      static fn(string $type): EntityStorageInterface => $storages[$type],
    );
    $entityTypeManager->method('getDefinition')->willReturnCallback(
      function (string $type) use ($entityTypes): ?EntityTypeInterface {
        if (!isset($entityTypes[$type])) {
          return NULL;
        }
        $definition = $this->createStub(EntityTypeInterface::class);
        $definition->method('getProvider')->willReturn($entityTypes[$type]);
        return $definition;
      },
    );

    $fieldManager = $this->createStub(EntityFieldManagerInterface::class);
    $fieldManager->method('getFieldDefinitions')->willReturnCallback(
      static fn(string $entityType): array => array_fill_keys($options['fields'][$entityType] ?? [], NULL),
    );
    $fieldManager->method('getExtraFields')->willReturnCallback(
      static fn(string $entityType): array => $options['extra_fields'][$entityType] ?? [],
    );

    $viewsData = NULL;
    if (isset($options['views_data'])) {
      $viewsData = $this->createStub(ViewsData::class);
      $viewsData->method('get')->willReturnCallback(
        static fn(?string $table = NULL): array => $options['views_data'][$table] ?? [],
      );
    }

    return new CiviEntityAudit(
      $this->createStub(CiviEntityCapabilityRegistryInterface::class),
      $this->createStub(Api3EntityClient::class),
      $this->createStub(Api4EntityClient::class),
      $entityTypeManager,
      $this->createStub(ConfigFactoryInterface::class),
      new CiviEntitySchemaManifest(),
      $fieldManager,
      new Api4WriteAdapterCollection([]),
      NULL,
      $viewsData,
    );
  }

  /**
   * Wraps configuration arrays in objects that answer id() and toArray().
   */
  private function stubs(array $configurations): array {
    $stubs = [];
    foreach ($configurations as $id => $configuration) {
      $stubs[$id] = new AuditConfigEntityStub((string) $id, $configuration);
    }
    return $stubs;
  }

}

/**
 * Minimal display-config double exposing an ID and an array form.
 */
final class AuditConfigEntityStub {

  public function __construct(
    private readonly string $id,
    private readonly array $configuration,
  ) {
  }

  /**
   * Returns the configuration object ID.
   */
  public function id(): string {
    return $this->id;
  }

  /**
   * Returns the configuration as an array.
   */
  public function toArray(): array {
    return $this->configuration;
  }

}
