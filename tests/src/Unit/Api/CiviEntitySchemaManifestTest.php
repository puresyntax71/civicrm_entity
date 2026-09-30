<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * @coversDefaultClass \Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest
 */
#[Group('civicrm_entity')]
class CiviEntitySchemaManifestTest extends TestCase {

  /**
   * The fallback shape includes every frozen field with its structural type.
   *
   * @covers ::fallbackFields
   * @covers ::getFieldNames
   */
  #[DataProvider('entityProvider')]
  public function testFallbackShapeCarriesEveryFrozenField(string $entity): void {
    $manifest = new CiviEntitySchemaManifest();
    $fields = $manifest->fallbackFields($entity);

    $this->assertSame($manifest->getFieldNames($entity), array_keys($fields), $entity);
    foreach ($fields as $name => $field) {
      $this->assertArrayHasKey('type', $field, "$entity.$name");
    }
  }

  /**
   * The Activity contact spellings must not become duplicate base fields.
   *
   * Assignee_contact_id and target_contact_id are the historical CE base
   * fields and are contact references. assignee_id and target_id are accepted
   * as input and populated on read, but adding them as base fields would both
   * duplicate the activity form and retype the originals to plain strings.
   *
   * @covers ::getFieldNames
   * @covers ::getKnownNames
   * @covers ::getAliasMap
   */
  public function testActivityAliasesAreNotBaseFields(): void {
    $manifest = new CiviEntitySchemaManifest();
    $names = $manifest->getFieldNames('civicrm_activity');

    $this->assertContains('assignee_contact_id', $names);
    $this->assertContains('target_contact_id', $names);
    $this->assertNotContains('assignee_id', $names);
    $this->assertNotContains('target_id', $names);

    $known = $manifest->getKnownNames('activity');
    $this->assertContains('assignee_id', $known);
    $this->assertContains('target_id', $known);

    $this->assertSame([
      'assignee_id' => 'assignee_contact_id',
      'target_id' => 'target_contact_id',
    ], CiviEntitySchemaManifest::getAliasMap('activity'));

    // Both must survive as contact references, not plain strings.
    $fields = $manifest->fallbackFields('activity');
    foreach (['assignee_contact_id', 'target_contact_id', 'source_contact_id'] as $name) {
      $this->assertSame(\CRM_Utils_Type::T_INT, $fields[$name]['type'], $name);
      $this->assertSame('CRM_Contact_DAO_Contact', $fields[$name]['FKClassName'], $name);
    }
  }

  /**
   * Ensures the checked-in matrix stays complete.
   *
   * @covers ::getFieldNames
   */
  public function testEntityCount(): void {
    $manifest = new CiviEntitySchemaManifest();
    $this->assertCount(53, self::entityProvider());
    foreach (self::entityProvider() as [$entity]) {
      $this->assertNotEmpty($manifest->getFieldNames($entity), $entity);
    }
  }

  /**
   * Loads the structural type constants used by the frozen metadata.
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    if (!class_exists('CRM_Utils_Type')) {
      require_once dirname(DRUPAL_ROOT) . '/vendor/civicrm/civicrm-core/CRM/Utils/Type.php';
    }
  }

  /**
   * Provides every entity declared by the manifest.
   */
  public static function entityProvider(): array {
    $reflection = new \ReflectionClass(CiviEntitySchemaManifest::class);
    $fields = $reflection->getConstant('FIELDS');
    return array_map(static fn(string $entity): array => [$entity], array_combine(
      array_keys($fields),
      array_keys($fields),
    ));
  }

}
