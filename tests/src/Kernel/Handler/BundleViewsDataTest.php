<?php

namespace Drupal\Tests\civicrm_entity\Kernel\Handler;

use Drupal\civicrm_entity_bundles\Plugin\Field\BundleFieldItemList;
use PHPUnit\Framework\Attributes\Group;

/**
 * The bundle field of a bundled CiviCRM entity type is computed, not stored.
 *
 * The civicrm_entity_bundles submodule adds `bundle` to civicrm_activity and
 * civicrm_event; BundleFieldItemList derives it from activity_type_id /
 * event_type_id and no table holds it. Marking the definition computed is what
 * keeps it out of the field storage definitions: otherwise enabling the
 * submodule runs core's shared-table schema install against CiviCRM's own
 * table, and Views gets filter, sort and argument handlers on a column that
 * does not exist (upgrade-test finding F-UT13, corrected 2026-09-08; see
 * docs/bundle-field-computed.md in ce-docs). `bundle` is deliberately absent
 * from Views data; Views filter on the type property instead.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class BundleViewsDataTest extends KernelHandlerTestBase {

  /**
   * The bundled entity types and the stored property each bundle derives from.
   */
  private const BUNDLED = [
    'civicrm_activity' => 'activity_type_id',
    'civicrm_event' => 'event_type_id',
  ];

  /**
   * The bundle field is computed and has no storage of its own.
   */
  public function testBundleFieldIsComputed(): void {
    $field_manager = $this->container->get('entity_field.manager');
    foreach (self::BUNDLED as $entity_type_id => $property) {
      $definitions = $field_manager->getBaseFieldDefinitions($entity_type_id);
      $this->assertArrayHasKey('bundle', $definitions, "$entity_type_id must define its bundle key field.");
      $definition = $definitions['bundle'];
      $this->assertTrue($definition->isComputed(), "$entity_type_id.bundle is derived from $property and must be computed.");
      $this->assertTrue($definition->getFieldStorageDefinition()->hasCustomStorage(), "$entity_type_id.bundle must not claim shared table storage.");
      $this->assertSame(BundleFieldItemList::class, $definition->getClass());
      $this->assertArrayNotHasKey('bundle', $field_manager->getFieldStorageDefinitions($entity_type_id), "A computed $entity_type_id.bundle must stay out of the field storage definitions, or core installs a column for it.");
      $this->assertArrayHasKey($property, $definitions, "$entity_type_id must still expose $property, the stored property the bundle derives from.");
    }
  }

  /**
   * Views does not offer the bundle field: there is no column to query.
   */
  public function testBundleFieldHasNoViewsHandlers(): void {
    $views_data = $this->container->get('views.views_data');
    foreach (self::BUNDLED as $table => $property) {
      $data = $views_data->get($table);
      $this->assertArrayNotHasKey('bundle', $data, "$table.bundle has no column; Views must not offer handlers for it.");
      $this->assertArrayHasKey($property, $data, "$table.$property is the stored property Views filters on instead.");
      $this->assertArrayHasKey('filter', $data[$property], "$table.$property must keep its filter.");
    }
  }

}
