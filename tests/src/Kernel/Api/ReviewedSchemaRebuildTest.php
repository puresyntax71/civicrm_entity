<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Drupal\civicrm_entity\Hook\EntityHooks;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Ensures cache rebuild schema synchronization never advances review records.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ReviewedSchemaRebuildTest extends CivicrmEntityTestBase {

  /**
   * Rebuild leaves the reviewed-schema key-value record byte-for-byte intact.
   */
  public function testRebuildLeavesReviewedSchemaBaselineUnchanged(): void {
    $store = $this->container->get('keyvalue')->get('civicrm_entity.reviewed_schema');
    $baseline = [
      'version' => 1,
      'reviewed_at' => 1234,
      'entities' => [
        'civicrm_contact' => [
          'id' => [
            'type' => 'integer',
            'target_type' => '',
            'datetime_type' => '',
            'cardinality' => 1,
            'custom_storage' => FALSE,
            'allowed_values_function' => '',
          ],
        ],
      ],
    ];
    $store->set('base_fields', $baseline);
    $before = serialize($store->get('base_fields'));

    $this->container->get(EntityHooks::class)->rebuild();

    $this->assertSame($before, serialize($store->get('base_fields')));
  }

}
