<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm_entity\Api\Api3EntityClient;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityConfigRewriter;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\Core\Config\Config;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\Entity\ConfigEntityInterface;
use Drupal\Core\Entity\EntityStorageInterface;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the rename map and the traversal that applies it.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\CiviEntityConfigRewriter
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class CiviEntityConfigRewriterTest extends TestCase {

  /**
   * Field names the API3-spelled modes present for contribution.
   */
  private const array COMPAT_NAMES = ['id', 'contribution_source', 'is_test', 'batch_id'];

  /**
   * Field names api4_native presents for the same entity.
   */
  private const array NATIVE_NAMES = ['id', 'source', 'is_test', 'version'];

  /**
   * Values captured from every storage create() during a traversal.
   *
   * @var array[]
   */
  private array $created = [];

  /**
   * Names of configuration objects removed through the config factory.
   *
   * @var string[]
   */
  private array $deletedConfig = [];

  /**
   * Moving to native renames what changed and reports what is gone.
   *
   * @covers ::getRenameMap
   */
  public function testMapToNative(): void {
    $map = $this->rewriter()->getRenameMap('api3', 'api4_native');

    $this->assertSame([
      'contribution_source' => 'source',
      'batch_id' => NULL,
    ], $map['civicrm_contribution']);
  }

  /**
   * Moving back off native is the inverse, not a re-reading of the table.
   *
   * `is_test` is the case that matters. The translation table maps API3's
   * `contribution_test` search filter onto it, and reading that backwards would
   * turn a field both modes have into `contribution_test`, which is not a base
   * field anywhere -- reporting a perfectly good field as dropped. A name valid
   * in both modes is the same field and has to be left alone.
   *
   * @covers ::getRenameMap
   */
  public function testMapFromNativeKeepsSharedNames(): void {
    $map = $this->rewriter()->getRenameMap('api4_native', 'api3');

    $this->assertSame([
      'source' => 'contribution_source',
      'version' => NULL,
    ], $map['civicrm_contribution']);
    $this->assertArrayNotHasKey('is_test', $map['civicrm_contribution']);
    $this->assertArrayNotHasKey('id', $map['civicrm_contribution']);
  }

  /**
   * A move within the API3-spelled group renames nothing.
   *
   * The two compatibility modes share their live API3 field names.
   *
   * @covers ::getRenameMap
   */
  public function testMapWithinTheApi3SpelledGroup(): void {
    $rewriter = $this->rewriter();

    $this->assertSame([], $rewriter->getRenameMap('api3', 'auto'));
    $this->assertSame([], $rewriter->getRenameMap('auto', 'api3'));
  }

  /**
   * Naming the same mode twice asks for nothing.
   *
   * @covers ::getRenameMap
   */
  public function testMapForTheSameModeIsEmpty(): void {
    $this->assertSame([], $this->rewriter()->getRenameMap('api3', 'api3'));
  }

  /**
   * The 4.0.x Activity filter is renamed everywhere the View names it.
   *
   * The handler key, its `field`, its `entity_field` and the two exposed
   * identifiers all carry the old name, and a rewrite that stops at `field`
   * leaves an exposed filter whose URL parameter still says `assignee_id`.
   *
   * @covers ::applyStatic
   * @covers ::rewriteHandlerReferences
   */
  public function testStaticRenameFollowsEveryReference(): void {
    $view = $this->configEntity('views.view.activities', [
      'base_table' => 'civicrm_activity',
      'display' => [
        'default' => [
          'display_options' => [
            'filters' => [
              'assignee_id' => [
                'id' => 'assignee_id',
                'table' => 'civicrm_activity',
                'field' => 'assignee_id',
                'entity_type' => 'civicrm_activity',
                'entity_field' => 'assignee_id',
                'plugin_id' => 'civicrm_entity_civicrm_activity_contact_record',
                'expose' => [
                  'identifier' => 'assignee_id',
                  'operator_id' => 'assignee_id_op',
                ],
              ],
              // Same spelling, different table: nothing to do with Activity.
              'assignee_id_1' => [
                'table' => 'node_field_data',
                'field' => 'assignee_id',
              ],
            ],
          ],
        ],
      ],
    ]);
    $rewriter = $this->rewriter($this->entityTypeManager(['view' => [$view]]));

    $rows = $rewriter->applyStatic();

    $filters = $view->values['display']['default']['display_options']['filters'];
    $this->assertArrayHasKey('assignee_contact_id', $filters);
    $this->assertArrayNotHasKey('assignee_id', $filters);
    $this->assertSame('assignee_contact_id', $filters['assignee_contact_id']['field']);
    $this->assertSame('assignee_contact_id', $filters['assignee_contact_id']['entity_field']);
    $this->assertSame('assignee_contact_id', $filters['assignee_contact_id']['expose']['identifier']);
    $this->assertSame('assignee_contact_id_op', $filters['assignee_contact_id']['expose']['operator_id']);
    $this->assertSame(['table' => 'node_field_data', 'field' => 'assignee_id'], $filters['assignee_id_1']);
    $this->assertTrue($view->saved);
    $this->assertSame([
      'default.filters',
      'default.filters.entity_field',
      'default.filters.expose.identifier',
      'default.filters.expose.operator_id',
    ], array_column($rows, 'location'));
    $this->assertSame([], $rewriter->getErrors());
  }

  /**
   * The static path needs no CiviCRM metadata at all.
   *
   * `updb` runs it on sites whose CiviCRM is mid-upgrade, so a client that
   * cannot answer must not stop the rename. Nothing here should ever reach one.
   *
   * @covers ::planStatic
   */
  public function testStaticPlanRunsWithoutCivicrm(): void {
    $view = $this->configEntity('views.view.activities', [
      'base_table' => 'civicrm_activity',
      'display' => [
        'default' => [
          'display_options' => [
            'sorts' => [
              'target_id' => ['table' => 'civicrm_activity', 'field' => 'target_id'],
            ],
          ],
        ],
      ],
    ]);
    $api3 = $this->createStub(Api3EntityClient::class);
    $api3->method('getFields')->willThrowException(new \RuntimeException('CiviCRM is not available'));
    $api4 = $this->createStub(Api4EntityClient::class);
    $api4->method('getNativeFieldNames')->willThrowException(new \RuntimeException('CiviCRM is not available'));

    $rows = $this->rewriter($this->entityTypeManager(['view' => [$view]]), $api3, $api4)->planStatic();

    $this->assertSame([['from' => 'target_id', 'to' => 'target_contact_id']], array_map(
      static fn(array $row): array => ['from' => $row['from'], 'to' => $row['to']],
      $rows,
    ));
    // A plan writes nothing, whatever it found.
    $this->assertFalse($view->saved);
  }

  /**
   * The table style's four field references follow the handler key.
   *
   * Views renders a table from `style.options.columns`, not from the field
   * handlers, so a rename that stops at the handlers produces an empty table
   * rather than an error.
   *
   * @covers ::rewriteStyleOptions
   */
  public function testStyleOptionsFollowTheFieldKey(): void {
    $view = $this->configEntity('views.view.activities', [
      'base_table' => 'civicrm_activity',
      'display' => [
        'default' => [
          'display_options' => [
            'fields' => [
              'assignee_id' => [
                'table' => 'civicrm_activity',
                'field' => 'assignee_id',
                'entity_field' => 'assignee_id',
              ],
              'subject' => ['table' => 'civicrm_activity', 'field' => 'subject'],
            ],
            'style' => [
              'type' => 'table',
              'options' => [
                'columns' => [
                  'assignee_id' => 'assignee_id',
                  'subject' => 'assignee_id',
                ],
                'info' => [
                  'assignee_id' => ['sortable' => TRUE],
                  'subject' => ['sortable' => FALSE],
                ],
                'default' => 'assignee_id',
                'grouping' => [['field' => 'assignee_id']],
              ],
            ],
          ],
        ],
      ],
    ]);
    $rewriter = $this->rewriter($this->entityTypeManager(['view' => [$view]]));

    $rows = $rewriter->applyStatic();

    $options = $view->values['display']['default']['display_options']['style']['options'];
    $this->assertSame([
      'assignee_contact_id' => 'assignee_contact_id',
      'subject' => 'assignee_contact_id',
    ], $options['columns']);
    $this->assertSame(['assignee_contact_id', 'subject'], array_keys($options['info']));
    $this->assertSame('assignee_contact_id', $options['default']);
    $this->assertSame('assignee_contact_id', $options['grouping'][0]['field']);
    $this->assertSame([
      'default.fields',
      'default.fields.entity_field',
      'default.style.columns',
      'default.style.columns',
      'default.style.info',
      'default.style.default',
      'default.style.grouping',
    ], array_column($rows, 'location'));
  }

  /**
   * A property suffix survives the rename of the field it hangs off.
   *
   * Views spells a column of a multi-property field `name__value`. Renaming the
   * whole string would produce a field that does not exist; only the part
   * before the double underscore is the field.
   *
   * @covers ::matchRename
   */
  public function testSuffixedFieldKeepsItsProperty(): void {
    $view = $this->configEntity('views.view.contacts', [
      'base_table' => 'civicrm_contact',
      'display' => [
        'default' => [
          'display_options' => [
            'fields' => [
              'name__value' => [
                'table' => 'civicrm_contact',
                'field' => 'name__value',
                'entity_field' => 'name',
              ],
            ],
          ],
        ],
      ],
    ]);
    $rewriter = $this->rewriter($this->entityTypeManager(['view' => [$view]]));

    $rows = $rewriter->applyStatic(['civicrm_contact' => ['name' => 'display_name']]);

    $fields = $view->values['display']['default']['display_options']['fields'];
    $this->assertArrayHasKey('display_name__value', $fields);
    $this->assertSame('display_name__value', $fields['display_name__value']['field']);
    $this->assertSame('display_name', $fields['display_name__value']['entity_field']);
    $this->assertSame([
      ['from' => 'name__value', 'to' => 'display_name__value'],
      ['from' => 'name', 'to' => 'display_name'],
    ], array_map(
      static fn(array $row): array => ['from' => $row['from'], 'to' => $row['to']],
      $rows,
    ));
  }

  /**
   * An override is recreated under the new name and the old one removed.
   *
   * Both the ID and `field_name` of a base field override name the field and
   * both are immutable, so moving one is a create followed by a delete.
   *
   * @covers ::rewriteOverrides
   */
  public function testBaseFieldOverrideMovesToTheNewField(): void {
    $override = $this->configEntity('core.base_field_override.civicrm_contribution.civicrm_contribution.contribution_source', [
      'id' => 'civicrm_contribution.civicrm_contribution.contribution_source',
      'field_name' => 'contribution_source',
      'targetEntityType' => 'civicrm_contribution',
      'bundle' => 'civicrm_contribution',
      'label' => 'Where it came from',
      'required' => TRUE,
      'uuid' => 'discard-me',
    ]);
    $orphan = $this->configEntity('core.base_field_override.civicrm_contribution.civicrm_contribution.batch_id', [
      'id' => 'civicrm_contribution.civicrm_contribution.batch_id',
      'field_name' => 'batch_id',
      'targetEntityType' => 'civicrm_contribution',
      'bundle' => 'civicrm_contribution',
    ]);
    // civicrm_contribution has no storage here; it is listed so that the
    // rename map, which skips entity types Drupal does not know, builds at all.
    $manager = $this->entityTypeManager([
      'base_field_override' => [$override, $orphan],
      'civicrm_contribution' => [],
    ]);

    $rows = $this->rewriter($manager)->apply('api3', 'api4_native');

    $this->assertCount(1, $this->created);
    $this->assertSame('civicrm_contribution.civicrm_contribution.source', $this->created[0]['id']);
    $this->assertSame('source', $this->created[0]['field_name']);
    $this->assertSame('Where it came from', $this->created[0]['label']);
    $this->assertArrayNotHasKey('uuid', $this->created[0]);
    // The old override is removed as raw configuration: its base field no
    // longer exists, and the entity delete hook would notify the storage about
    // a NULL definition.
    $this->assertSame(['core.base_field_override.civicrm_contribution.civicrm_contribution.contribution_source'], $this->deletedConfig);
    $this->assertFalse($override->deleted);
    // No counterpart: reported, never removed.
    $this->assertFalse($orphan->deleted);
    $this->assertSame([
      ['location' => 'override', 'from' => 'contribution_source', 'to' => 'source'],
      ['location' => 'override', 'from' => 'batch_id', 'to' => NULL],
    ], array_map(
      static fn(array $row): array => [
        'location' => $row['location'],
        'from' => $row['from'],
        'to' => $row['to'],
      ],
      $rows,
    ));
  }

  /**
   * One object that will not save does not abandon the rest.
   *
   * The whole point of finishing the traversal: an index or a View that refuses
   * to save is reported, and everything after it is still rewritten. Stopping
   * at the first failure is what left the measured upgrade with rewritten
   * displays and no rewritten Views.
   *
   * @covers ::getErrors
   * @covers ::recordError
   */
  public function testFailedSaveDoesNotAbandonTheRest(): void {
    $broken = $this->configEntity('views.view.broken', [
      'base_table' => 'civicrm_activity',
      'display' => [
        'default' => [
          'display_options' => [
            'filters' => [
              'assignee_id' => ['table' => 'civicrm_activity', 'field' => 'assignee_id'],
            ],
          ],
        ],
      ],
    ], new \RuntimeException("Could not retrieve data definition for field 'Contribution Source'"));
    $healthy = $this->configEntity('views.view.healthy', [
      'base_table' => 'civicrm_activity',
      'display' => [
        'default' => [
          'display_options' => [
            'filters' => [
              'target_id' => ['table' => 'civicrm_activity', 'field' => 'target_id'],
            ],
          ],
        ],
      ],
    ]);
    $rewriter = $this->rewriter($this->entityTypeManager(['view' => [$broken, $healthy]]));

    $rows = $rewriter->applyStatic();

    $this->assertTrue($healthy->saved);
    $errors = $rewriter->getErrors();
    $this->assertCount(1, $errors);
    $this->assertSame('views.view.broken', $errors[0]['config']);
    $this->assertStringContainsString('Contribution Source', $errors[0]['error']);
    // The error travels in the rows too, so a caller that only reads the
    // return value still sees it.
    $this->assertContains('error', array_column($rows, 'location'));
    // The failed object contributes its error row and nothing else: the save
    // did not happen, so reporting its rename as done would be a lie.
    $this->assertSame(
      ['views.view.broken', 'views.view.healthy'],
      array_column($rows, 'config'),
    );
    // Errors belong to the last traversal. A plan writes nothing, so nothing
    // can fail, and the previous run's failures do not linger.
    $rewriter->planStatic();
    $this->assertSame([], $rewriter->getErrors());
  }

  /**
   * Reports complete projected and saved configuration for a changed object.
   *
   * @covers ::planStatic
   * @covers ::applyStatic
   */
  public function testChangedRowReportsTheWholeConfigurationBeforeAndAfter(): void {
    $before = [
      'base_table' => 'civicrm_activity',
      'display' => [
        'default' => [
          'display_options' => [
            'filters' => [
              'target_id' => [
                'table' => 'civicrm_activity',
                'field' => 'target_id',
              ],
            ],
          ],
        ],
      ],
    ];
    $projected = [
      'base_table' => 'civicrm_activity',
      'display' => [
        'default' => [
          'display_options' => [
            'filters' => [
              'target_contact_id' => [
                'table' => 'civicrm_activity',
                'field' => 'target_contact_id',
              ],
            ],
          ],
        ],
      ],
    ];
    $view = $this->configEntity(
      'views.view.activities',
      $before,
      NULL,
      static function (ConfigObjectDouble $object): void {
        $object->set('save_side_effect', 'stored');
      },
    );
    $rewriter = $this->rewriter($this->entityTypeManager(['view' => [$view]]));

    $plan = $rewriter->planStatic();
    $this->assertSame($before, $plan[0]['object_before']);
    $this->assertSame($projected, $plan[0]['object_after']);

    $apply = $rewriter->applyStatic();
    $this->assertSame($before, $apply[0]['object_before']);
    $this->assertSame($projected + ['save_side_effect' => 'stored'], $apply[0]['object_after']);
  }

  /**
   * Reports complete Search API index state for a plan and a saved rewrite.
   *
   * @covers ::plan
   * @covers ::apply
   */
  public function testChangedIndexRowReportsTheWholeConfigurationBeforeAndAfter(): void {
    $before = [
      'datasource_settings' => ['entity:civicrm_contribution' => []],
      'field_settings' => [
        'source' => [
          'datasource_id' => 'entity:civicrm_contribution',
          'property_path' => 'contribution_source:label',
        ],
      ],
      'label' => 'Contributions',
    ];
    $projected = [
      'datasource_settings' => ['entity:civicrm_contribution' => []],
      'field_settings' => [
        'source' => [
          'datasource_id' => 'entity:civicrm_contribution',
          'property_path' => 'source:label',
        ],
      ],
      'label' => 'Contributions',
    ];
    $index = $this->configEntity(
      'search_api.index.contributions',
      $before,
      NULL,
      static function (ConfigObjectDouble $object): void {
        $object->set('save_side_effect', 'stored');
      },
    );
    $rewriter = $this->rewriter($this->entityTypeManager([
      'search_api_index' => [$index],
      'civicrm_contribution' => [],
    ]));

    $plan = $rewriter->plan('api3', 'api4_native');
    $this->assertSame($before, $plan[0]['object_before']);
    $this->assertSame($projected, $plan[0]['object_after']);

    $apply = $rewriter->apply('api3', 'api4_native');
    $this->assertSame($before, $apply[0]['object_before']);
    $this->assertSame($projected + ['save_side_effect' => 'stored'], $apply[0]['object_after']);
  }

  /**
   * Reports complete entity display state for a plan and a saved rewrite.
   *
   * @covers ::plan
   * @covers ::apply
   */
  public function testChangedDisplayRowReportsTheWholeConfigurationBeforeAndAfter(): void {
    $before = [
      'targetEntityType' => 'civicrm_contribution',
      'content' => ['contribution_source' => ['weight' => 1]],
      'hidden' => [],
    ];
    $projected = [
      'targetEntityType' => 'civicrm_contribution',
      'content' => ['source' => ['weight' => 1]],
      'hidden' => [],
    ];
    $display = $this->configEntity(
      'core.entity_view_display.civicrm_contribution.default',
      $before,
      NULL,
      static function (ConfigObjectDouble $object): void {
        $object->set('save_side_effect', 'stored');
      },
    );
    $rewriter = $this->rewriter($this->entityTypeManager([
      'entity_view_display' => [$display],
      'civicrm_contribution' => [],
    ]));

    $plan = $rewriter->plan('api3', 'api4_native');
    $this->assertSame($before, $plan[0]['object_before']);
    $this->assertSame($projected, $plan[0]['object_after']);

    $apply = $rewriter->apply('api3', 'api4_native');
    $this->assertSame($before, $apply[0]['object_before']);
    $this->assertSame($projected + ['save_side_effect' => 'stored'], $apply[0]['object_after']);
  }

  /**
   * A failed save restores every mutable configuration surface's loaded state.
   *
   * @covers ::apply
   */
  public function testFailedSavesRestoreIndexDisplayAndViewValues(): void {
    $indexValues = [
      'datasource_settings' => ['entity:civicrm_contribution' => []],
      'field_settings' => [
        'source' => [
          'datasource_id' => 'entity:civicrm_contribution',
          'property_path' => 'contribution_source:label',
        ],
      ],
      'empty_plugin_settings' => [],
      'label' => 'Original index',
    ];
    $displayValues = [
      'targetEntityType' => 'civicrm_contribution',
      'content' => ['contribution_source' => ['weight' => 1]],
    ];
    $viewValues = [
      'base_table' => 'civicrm_contribution',
      'display' => [
        'default' => [
          'display_options' => [
            'fields' => [
              'contribution_source' => [
                'table' => 'civicrm_contribution',
                'field' => 'contribution_source',
              ],
            ],
          ],
        ],
      ],
    ];
    $failure = new \RuntimeException('Save failed.');
    $onSave = static function (ConfigObjectDouble $object): void {
      $object->set('save_side_effect', 'dirty');
      $object->set('empty_plugin_settings', ['dirty']);
      $object->set('label', 'Changed index');
    };
    $index = $this->configEntity('search_api.index.contributions', $indexValues, $failure, $onSave);
    $display = $this->configEntity('core.entity_view_display.civicrm_contribution.default', $displayValues, $failure, $onSave);
    $view = $this->configEntity('views.view.contributions', $viewValues, $failure, $onSave);
    $rewriter = $this->rewriter($this->entityTypeManager([
      'search_api_index' => [$index],
      'entity_view_display' => [$display],
      'view' => [$view],
      'civicrm_contribution' => [],
    ]));

    $rewriter->apply('api3', 'api4_native');

    $this->assertSame($indexValues, $index->values);
    $this->assertArrayNotHasKey('save_side_effect', $index->values);
    $this->assertSame([], $index->values['empty_plugin_settings']);
    $this->assertSame('Original index', $index->values['label']);
    $this->assertSame($displayValues, $display->values);
    $this->assertSame($viewValues, $view->values);
  }

  /**
   * A save that writes active configuration before throwing is compensated.
   *
   * @covers ::apply
   */
  public function testWriteThenThrowRestoresActiveIndexDisplayAndViewConfiguration(): void {
    $indexValues = [
      'datasource_settings' => ['entity:civicrm_contribution' => []],
      'field_settings' => [
        'source' => ['datasource_id' => 'entity:civicrm_contribution', 'property_path' => 'contribution_source'],
      ],
    ];
    $displayValues = [
      'targetEntityType' => 'civicrm_contribution',
      'content' => ['contribution_source' => ['weight' => 1]],
    ];
    $viewValues = [
      'base_table' => 'civicrm_contribution',
      'display' => [
        'default' => [
          'display_options' => [
            'fields' => ['contribution_source' => ['table' => 'civicrm_contribution', 'field' => 'contribution_source']],
          ],
        ],
      ],
    ];
    $active = [
      'search_api.index.contributions' => $indexValues,
      'core.entity_view_display.civicrm_contribution.default' => $displayValues,
      'views.view.contributions' => $viewValues,
    ];
    $failure = new \RuntimeException('Persisted then failed.');
    $persistThenThrow = static function (ConfigObjectDouble $object) use (&$active, $failure): void {
      $active[$object->getConfigDependencyName()] = $object->toArray();
      throw $failure;
    };
    $index = $this->configEntity('search_api.index.contributions', $indexValues, NULL, $persistThenThrow);
    $display = $this->configEntity('core.entity_view_display.civicrm_contribution.default', $displayValues, NULL, $persistThenThrow);
    $view = $this->configEntity('views.view.contributions', $viewValues, NULL, $persistThenThrow);
    $rewriter = $this->rewriter($this->entityTypeManager([
      'search_api_index' => [$index],
      'entity_view_display' => [$display],
      'view' => [$view],
      'civicrm_contribution' => [],
    ]), NULL, NULL, $this->activeConfigFactory($active));

    $rewriter->apply('api3', 'api4_native');

    $this->assertSame($indexValues, $active['search_api.index.contributions']);
    $this->assertSame($displayValues, $active['core.entity_view_display.civicrm_contribution.default']);
    $this->assertSame($viewValues, $active['views.view.contributions']);
  }

  /**
   * A newly persisted override is removed when its create save then throws.
   *
   * @covers ::apply
   */
  public function testWriteThenThrowRemovesNewOverrideFromActiveConfiguration(): void {
    $sourceName = 'core.base_field_override.civicrm_contribution.default.contribution_source';
    $destinationName = 'core.base_field_override.civicrm_contribution.default.source';
    $sourceValues = [
      'id' => 'civicrm_contribution.default.contribution_source',
      'field_name' => 'contribution_source',
      'targetEntityType' => 'civicrm_contribution',
      'bundle' => 'default',
    ];
    $active = [$sourceName => $sourceValues];
    $source = $this->configEntity($sourceName, $sourceValues);
    $destination = $this->createMock(ConfigEntityInterface::class);
    $destination->method('getConfigDependencyName')->willReturn($destinationName);
    $destination->method('save')->willReturnCallback(function () use (&$active, $destinationName): int {
      $active[$destinationName] = ['id' => 'civicrm_contribution.default.source'];
      throw new \RuntimeException('Persisted then failed.');
    });
    $storage = $this->createMock(EntityStorageInterface::class);
    $storage->method('loadMultiple')->willReturn([$source]);
    $storage->method('create')->willReturn($destination);
    $manager = $this->createStub(EntityTypeManagerInterface::class);
    $manager->method('hasDefinition')->willReturnCallback(
      static fn(string $type): bool => in_array($type, ['base_field_override', 'civicrm_contribution'], TRUE),
    );
    $manager->method('getStorage')->willReturn($storage);
    $rewriter = $this->rewriter($manager, NULL, NULL, $this->activeConfigFactory($active));

    $rewriter->apply('api3', 'api4_native');

    $this->assertSame([$sourceName => $sourceValues], $active);
    $this->assertSame('error', $rewriter->getErrors()[0]['location']);
  }

  /**
   * Only a Search API property path's first segment names a field.
   *
   * Exercised directly because search_api is not installable here, and a rule
   * this specific should not be the one part of the class with no test.
   *
   * @covers ::rewritePropertyPath
   */
  public function testRewritePropertyPath(): void {
    $renames = ['contribution_source' => 'source', 'batch_id' => NULL];

    $this->assertSame(
      ['contribution_source', 'source'],
      CiviEntityConfigRewriter::rewritePropertyPath('contribution_source', $renames),
    );
    // Nested: the first segment moves, the rest is the property inside it.
    $this->assertSame(
      ['contribution_source', 'source:entity:title'],
      CiviEntityConfigRewriter::rewritePropertyPath('contribution_source:entity:title', $renames),
    );
    // No counterpart: reported with a NULL path, never rewritten.
    $this->assertSame(
      ['batch_id', NULL],
      CiviEntityConfigRewriter::rewritePropertyPath('batch_id:label', $renames),
    );
    // A later segment that happens to collide is not a field of this entity.
    $this->assertNull(CiviEntityConfigRewriter::rewritePropertyPath('total_amount:contribution_source', $renames));
    $this->assertNull(CiviEntityConfigRewriter::rewritePropertyPath('is_test', $renames));
  }

  /**
   * A conflicting destination leaves every kind of configuration untouched.
   *
   * @covers ::plan
   * @covers ::apply
   * @covers ::planStatic
   * @covers ::applyStatic
   */
  #[DataProvider('collisionCases')]
  public function testConflictingDestinationsAreOrderIndependent(string $surface, bool $destinationFirst): void {
    $source = ['weight' => 1];
    $destination = ['weight' => 2];
    $entityType = 'civicrm_contribution';

    if (str_starts_with($surface, 'display')) {
      $components = $destinationFirst
        ? ['source' => $destination, 'contribution_source' => $source]
        : ['contribution_source' => $source, 'source' => $destination];
      $object = $this->configEntity('core.entity_view_display.civicrm_contribution.default', [
        'targetEntityType' => $entityType,
        'content' => match ($surface) {
          'display_content' => $components,
          'display_source_visible' => ['contribution_source' => $source],
          'display_source_hidden' => ['source' => $destination],
          default => [],
        },
        'hidden' => match ($surface) {
          'display_hidden' => $components,
          'display_source_visible' => ['source' => $destination],
          'display_source_hidden' => ['contribution_source' => $source],
          default => [],
        },
      ]);
      $manager = $this->entityTypeManager([
        'entity_view_display' => [$object],
        $entityType => [],
      ]);
      $rewriter = $this->rewriter($manager);
      $originalValues = $object->values;
      $plan = $rewriter->plan('api3', 'api4_native');
      $apply = $rewriter->apply('api3', 'api4_native');
    }
    elseif ($surface === 'index') {
      $fields = $destinationFirst
        ? [
          'destination' => [
            'datasource_id' => 'entity:civicrm_contribution',
            'property_path' => 'source',
            'label' => 'Destination',
          ],
          'source' => [
            'datasource_id' => 'entity:civicrm_contribution',
            'property_path' => 'contribution_source',
            'label' => 'Source',
          ],
        ]
        : [
          'source' => [
            'datasource_id' => 'entity:civicrm_contribution',
            'property_path' => 'contribution_source',
            'label' => 'Source',
          ],
          'destination' => [
            'datasource_id' => 'entity:civicrm_contribution',
            'property_path' => 'source',
            'label' => 'Destination',
          ],
        ];
      $object = $this->configEntity('search_api.index.contributions', [
        'datasource_settings' => ['entity:civicrm_contribution' => []],
        'field_settings' => $fields,
      ]);
      $manager = $this->entityTypeManager(['search_api_index' => [$object], $entityType => []]);
      $rewriter = $this->rewriter($manager);
      $originalValues = $object->values;
      $plan = $rewriter->plan('api3', 'api4_native');
      $apply = $rewriter->apply('api3', 'api4_native');
    }
    elseif ($surface === 'override') {
      $sourceOverride = $this->configEntity('core.base_field_override.civicrm_contribution.default.contribution_source', [
        'id' => 'civicrm_contribution.default.contribution_source',
        'field_name' => 'contribution_source',
        'targetEntityType' => $entityType,
        'bundle' => 'default',
        'label' => 'Source',
      ]);
      $destinationOverride = $this->configEntity('core.base_field_override.civicrm_contribution.default.source', [
        'id' => 'civicrm_contribution.default.source',
        'field_name' => 'source',
        'targetEntityType' => $entityType,
        'bundle' => 'default',
        'label' => 'Destination',
      ]);
      $overrides = $destinationFirst ? [$destinationOverride, $sourceOverride] : [$sourceOverride, $destinationOverride];
      $object = $sourceOverride;
      $manager = $this->entityTypeManager(['base_field_override' => $overrides, $entityType => []]);
      $rewriter = $this->rewriter($manager);
      $originalValues = $object->values;
      $plan = $rewriter->plan('api3', 'api4_native');
      $apply = $rewriter->apply('api3', 'api4_native');
      $this->assertSame([], $this->created);
      $this->assertSame([], $this->deletedConfig);
    }
    else {
      $fields = $destinationFirst
        ? [
          'source' => ['table' => $entityType, 'field' => 'source', 'label' => 'Destination'],
          'contribution_source' => ['table' => $entityType, 'field' => 'contribution_source', 'label' => 'Source'],
        ]
        : [
          'contribution_source' => ['table' => $entityType, 'field' => 'contribution_source', 'label' => 'Source'],
          'source' => ['table' => $entityType, 'field' => 'source', 'label' => 'Destination'],
        ];
      if ($surface === 'view_style') {
        $fields = ['contribution_source' => ['table' => $entityType, 'field' => 'contribution_source']];
      }
      $object = $this->configEntity('views.view.contributions', [
        'base_table' => $entityType,
        'display' => [
          'default' => [
            'display_options' => [
              'fields' => $fields,
              'style' => $surface === 'view_style' ? [
                'options' => [
                  'info' => $destinationFirst
                    ? ['source' => ['sortable' => FALSE], 'contribution_source' => ['sortable' => TRUE]]
                    : ['contribution_source' => ['sortable' => TRUE], 'source' => ['sortable' => FALSE]],
                ],
              ] : [],
            ],
          ],
        ],
      ]);
      $manager = $this->entityTypeManager(['view' => [$object], $entityType => []]);
      $rewriter = $this->rewriter($manager);
      $originalValues = $object->values;
      $plan = $rewriter->plan('api3', 'api4_native');
      $apply = $rewriter->apply('api3', 'api4_native');
    }

    $this->assertSame($plan, $apply);
    $this->assertCount(1, $apply);
    $this->assertSame('error', $apply[0]['location']);
    $this->assertStringContainsString('collision', $apply[0]['error']);
    $this->assertFalse($object->saved);
    $this->assertSame($originalValues, $object->values);
    // A second invocation sees the same conflict instead of losing one side.
    $this->assertSame($apply, $rewriter->apply('api3', 'api4_native'));
  }

  /**
   * Collision cases cover every rewritten configuration surface and order.
   */
  public static function collisionCases(): array {
    return [
      'display content old first' => ['display_content', FALSE],
      'display content destination first' => ['display_content', TRUE],
      'display hidden old first' => ['display_hidden', FALSE],
      'display hidden destination first' => ['display_hidden', TRUE],
      'display source visible and destination hidden' => ['display_source_visible', FALSE],
      'display source hidden and destination visible' => ['display_source_hidden', FALSE],
      'index old first' => ['index', FALSE],
      'index destination first' => ['index', TRUE],
      'override old first' => ['override', FALSE],
      'override destination first' => ['override', TRUE],
      'view fields old first' => ['view_fields', FALSE],
      'view fields destination first' => ['view_fields', TRUE],
      'view style old first' => ['view_style', FALSE],
      'view style destination first' => ['view_style', TRUE],
    ];
  }

  /**
   * An identical destination can collapse without losing configuration data.
   */
  public function testIdenticalDisplayComponentsCanCollapse(): void {
    $component = ['weight' => 1];
    $display = $this->configEntity('core.entity_view_display.civicrm_contribution.default', [
      'targetEntityType' => 'civicrm_contribution',
      'content' => ['contribution_source' => $component, 'source' => $component],
    ]);
    $rewriter = $this->rewriter($this->entityTypeManager([
      'entity_view_display' => [$display],
      'civicrm_contribution' => [],
    ]));

    $rows = $rewriter->apply('api3', 'api4_native');

    $this->assertSame(['source' => $component], $display->values['content']);
    $this->assertTrue($display->saved);
    $this->assertSame([], $rewriter->getErrors());
    $this->assertCount(1, $rows);
  }

  /**
   * A collision on one object does not stop later objects being rewritten.
   */
  public function testCollisionDoesNotAbandonLaterObjects(): void {
    $broken = $this->configEntity('core.entity_view_display.civicrm_contribution.broken', [
      'targetEntityType' => 'civicrm_contribution',
      'content' => ['contribution_source' => ['weight' => 1], 'source' => ['weight' => 2]],
    ]);
    $healthy = $this->configEntity('core.entity_view_display.civicrm_contribution.healthy', [
      'targetEntityType' => 'civicrm_contribution',
      'content' => ['contribution_source' => ['weight' => 1]],
    ]);
    $rewriter = $this->rewriter($this->entityTypeManager([
      'entity_view_display' => [$broken, $healthy],
      'civicrm_contribution' => [],
    ]));

    $rows = $rewriter->apply('api3', 'api4_native');

    $this->assertFalse($broken->saved);
    $this->assertTrue($healthy->saved);
    $this->assertSame(['source' => ['weight' => 1]], $healthy->values['content']);
    $this->assertSame(['error', 'content'], array_column($rows, 'location'));
  }

  /**
   * Builds a rewriter over one entity with a known field set per mode.
   */
  private function rewriter(?EntityTypeManagerInterface $entityTypeManager = NULL, ?Api3EntityClient $api3 = NULL, ?Api4EntityClient $api4 = NULL, ?ConfigFactoryInterface $configFactory = NULL): CiviEntityConfigRewriter {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinitions')->willReturn([
      'contribution' => ['api3' => 'contribution', 'api4' => 'Contribution'],
    ]);

    if ($entityTypeManager === NULL) {
      $entityTypeManager = $this->createStub(EntityTypeManagerInterface::class);
      $entityTypeManager->method('hasDefinition')->willReturn(TRUE);
      $entityTypeManager->method('getStorage')->willThrowException(new \RuntimeException('not traversed here'));
    }

    $mapper = $this->createStub(CiviEntityFieldMapper::class);
    $mapper->method('getLegacyRenames')->willReturn([
      'contribution_source' => 'source',
      // An API3 search filter, never a base field. Present in the table, so
      // the reverse direction has to decline to use it.
      'contribution_test' => 'is_test',
    ]);

    if ($api3 === NULL) {
      $api3 = $this->createStub(Api3EntityClient::class);
      $api3->method('getFields')->willReturn(array_fill_keys(self::COMPAT_NAMES, []));
    }
    if ($api4 === NULL) {
      $api4 = $this->createStub(Api4EntityClient::class);
      $api4->method('getNativeFieldNames')->willReturn(self::NATIVE_NAMES);
    }

    // Orphaned overrides are removed as raw configuration; record the names.
    if ($configFactory === NULL) {
      $configFactory = $this->createStub(ConfigFactoryInterface::class);
      $configFactory->method('getEditable')->willReturnCallback(function (string $name): Config {
        $config = $this->createStub(Config::class);
        $config->method('delete')->willReturnCallback(function () use ($name, $config): Config {
          $this->deletedConfig[] = $name;
          return $config;
        });
        return $config;
      });
    }

    return new CiviEntityConfigRewriter(
      $entityTypeManager,
      $registry,
      $mapper,
      $api3,
      $api4,
      $configFactory,
      $this->createStub(EntityFieldManagerInterface::class),
    );
  }

  /**
   * Builds an active-config double whose writes are visible to the test.
   */
  private function activeConfigFactory(array &$active): ConfigFactoryInterface {
    $factory = $this->createStub(ConfigFactoryInterface::class);
    $factory->method('getEditable')->willReturnCallback(function (string $name) use (&$active): Config {
      $config = $this->createMock(Config::class);
      $data = [];
      $config->method('isNew')->willReturnCallback(static fn(): bool => !array_key_exists($name, $active));
      $config->method('getRawData')->willReturnCallback(static fn(): array => $active[$name] ?? []);
      $config->method('setData')->willReturnCallback(function (array $values) use (&$data, $config): Config {
        $data = $values;
        return $config;
      });
      $config->method('save')->willReturnCallback(function () use (&$active, &$data, $name, $config): Config {
        $active[$name] = $data;
        return $config;
      });
      $config->method('delete')->willReturnCallback(function () use (&$active, $name, $config): Config {
        unset($active[$name]);
        return $config;
      });
      return $config;
    });
    return $factory;
  }

  /**
   * Builds an entity type manager backed by fixed lists of config entities.
   *
   * A type absent from $storages has no definition, which is how the traversal
   * is told that Search API or base field overrides are not in play.
   *
   * @param array<string, object[]> $storages
   *   Entity type ID => the objects its storage returns.
   */
  private function entityTypeManager(array $storages): EntityTypeManagerInterface {
    $manager = $this->createStub(EntityTypeManagerInterface::class);
    $manager->method('hasDefinition')->willReturnCallback(
      static fn(string $type): bool => isset($storages[$type]),
    );
    $manager->method('getStorage')->willReturnCallback(function (string $type) use ($storages): EntityStorageInterface {
      $storage = $this->createMock(EntityStorageInterface::class);
      $storage->method('loadMultiple')->willReturn($storages[$type] ?? []);
      $storage->method('create')->willReturnCallback(function (array $values): ConfigEntityInterface {
        $this->created[] = $values;
        $entity = $this->createMock(ConfigEntityInterface::class);
        $entity->method('getConfigDependencyName')->willReturn('core.base_field_override.' . $values['id']);
        return $entity;
      });
      return $storage;
    });
    return $manager;
  }

  /**
   * Builds a configuration object double for the traversal to walk.
   *
   * @param string $name
   *   The configuration object name.
   * @param array $values
   *   The values the object starts with.
   * @param \Throwable|null $throwOnSave
   *   Makes save() fail, which is how an unsaveable object is simulated.
   * @param \Closure|null $onSave
   *   Simulates a save-time mutation made by a config entity or plugin.
   */
  private function configEntity(string $name, array $values, ?\Throwable $throwOnSave = NULL, ?\Closure $onSave = NULL): ConfigObjectDouble {
    return new ConfigObjectDouble($name, $values, $throwOnSave, $onSave);
  }

}
