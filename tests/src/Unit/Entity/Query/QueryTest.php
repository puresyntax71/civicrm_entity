<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Entity\Query;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\Entity\Query\CiviCRM\Query;
use Drupal\Component\Transliteration\PhpTransliteration;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the API parameters an entity query asks CiviCRM with.
 */
#[Group('civicrm_entity')]
final class QueryTest extends TestCase {

  /**
   * Conditions on a reference's target ID name the reference field.
   *
   * Search API finds the items indexing a changed entity this way (punch list
   * J18).
   */
  #[DataProvider('referenceProvider')]
  public function testConditionOnReferencedEntity(string $field, string $expected): void {
    $params = $this->execute(fn(Query $query) => $query->condition($field, 28));
    $this->assertSame([$expected => 28], array_diff_key($params, ['options' => TRUE]));
  }

  /**
   * Condition fields, and the API field each names.
   */
  public static function referenceProvider(): array {
    return [
      'field' => ['entity_id', 'entity_id'],
      'target_id' => ['entity_id.target_id', 'entity_id'],
      'entity' => ['entity_id.entity', 'entity_id'],
      'typed entity' => ['source_contact_id.entity:civicrm_contact', 'source_contact_id'],
      'a property of the referenced entity is left alone' => [
        'entity_id.entity.display_name',
        'entity_id.entity.display_name',
      ],
    ];
  }

  /**
   * Operators keep their shape on a reference's target ID.
   */
  public function testOperatorOnReferencedEntity(): void {
    $params = $this->execute(fn(Query $query) => $query->condition('entity_id.entity', [28, 29], 'IN'));
    $this->assertSame(['IN' => [28, 29]], $params['entity_id']);
  }

  /**
   * Runs a query without access checks and returns what it asked the API.
   */
  private function execute(callable $build): array {
    $entity_type = $this->createStub(EntityTypeInterface::class);
    $entity_type->method('id')->willReturn('civicrm_cv_test');
    $entity_type->method('get')->willReturnMap([['civicrm_entity', 'Custom_Test']]);

    $asked = NULL;
    $api = $this->createMock(CiviCrmApiInterface::class);
    $api->expects($this->once())
      ->method('get')
      ->willReturnCallback(function (string $entity, array $params) use (&$asked): array {
        $asked = $params;
        return [];
      });
    // While CiviCRM checks permissions, nothing is cached.
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('checkPermissions')->willReturn(TRUE);

    $query = new Query(
      $entity_type,
      'AND',
      ['Drupal\civicrm_entity\Entity\Query\CiviCRM', 'Drupal\Core\Entity\Query'],
      $api,
      $this->createStub(CacheBackendInterface::class),
      $this->createStub(EntityTypeManagerInterface::class),
      $this->createStub(AccountInterface::class),
      $registry,
      new PhpTransliteration(),
    );
    $build($query->accessCheck(FALSE));
    $query->execute();
    return $asked;
  }

}
