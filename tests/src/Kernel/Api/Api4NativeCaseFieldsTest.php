<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Covers the CiviCase-provided `Extra` fields in api4_native.
 *
 * Separate from Api4NativeFieldNamesTest, and it installs the component rather
 * than skipping when it is absent.
 *
 * A fresh CiviCRM enables CiviEvent, CiviContribute, CiviMember, CiviMail,
 * CiviReport and CiviPledge, so Case and Activity's `case_id` are not there by
 * default. Asserting them conditionally would have made this a permanent skip
 * on every machine that runs the suite the way it ships, and a skipped test
 * proves nothing -- the same shape as the since-removed `api4_strict` hiding
 * defects behind a setUp() pinned to another mode.
 *
 * The cost is one extension install, which is why this is its own class: the
 * eight tests in Api4NativeFieldNamesTest do not need CiviCase and should not
 * pay for it on every setUp().
 *
 * @see \Drupal\Tests\civicrm_entity\Kernel\Api\Api4NativeFieldNamesTest
 * @see docs/api4-native-mode.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class Api4NativeCaseFieldsTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Before anything asks CiviCRM Entity for metadata. The capability
    // registry memoises API4 entity discovery on first use, so enabling the
    // component afterwards would leave it answering from a CiviCRM that had no
    // Case entity.
    $this->enableCiviCase();

    $this->config('civicrm_entity.settings')
      ->set('api_backend', 'api4_native')
      // Pin permission enforcement so this is about field metadata rather than
      // about whether the test user has a CiviCRM contact.
      ->set('check_permissions', FALSE)
      ->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
  }

  /**
   * Case's bridge-backed fields survive into api4_native.
   *
   * API4 reports `contact_id`, `creator_id` and `medium_id` on Case, and
   * `case_id` on Activity, as `type: Extra` with `readonly: false`. They were
   * base fields in every compatibility mode, and rejecting `Extra` wholesale
   * removed them here with nothing to restore them from.
   */
  public function testCaseExtraFieldsAreAdmitted(): void {
    $case = $this->baseFieldNames('civicrm_case');
    foreach (['contact_id', 'creator_id', 'medium_id'] as $field) {
      $this->assertContains($field, $case, 'Case must keep ' . $field);
    }

    $this->assertContains(
      'case_id',
      $this->baseFieldNames('civicrm_activity'),
      'Activity must keep case_id when CiviCase is enabled.',
    );
  }

  /**
   * An option lookup on a bridge-backed Case field must not throw.
   *
   * `medium_id` reaches the base fields through API4's `create` field list,
   * where the writable `Extra` fields live; the gateway's membership check
   * consulted the `get` list alone, so building the Case form in api4_native
   * on CiviCRM 6.16.5 threw "Field \"medium_id\" has no API4 option metadata"
   * (upgrade-test finding F-UT24). The list may be empty when API4 carries no
   * options for the field; it must be a list.
   */
  public function testCaseExtraFieldOptionsDoNotThrow(): void {
    $options = $this->container->get('civicrm_entity.api')->getOptions('case', 'medium_id');
    $this->assertIsArray($options);
  }

  /**
   * Returns the base field names of an entity type in the current mode.
   */
  private function baseFieldNames(string $entityTypeId): array {
    return array_keys(
      $this->container->get('entity_field.manager')->getBaseFieldDefinitions($entityTypeId),
    );
  }

}
