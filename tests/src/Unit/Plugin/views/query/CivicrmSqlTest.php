<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Plugin\views\query;

use Drupal\civicrm_entity\Plugin\views\query\CivicrmSql;
use Drupal\Core\Entity\EntityInterface;
use Drupal\views\ResultRow;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests how CivicrmSql gives each Views row its entities (punch list J27).
 */
#[Group('civicrm_entity')]
final class CivicrmSqlTest extends TestCase {

  /**
   * A related entity that did not load is left out rather than set to NULL.
   *
   * Core sets NULL, and Sql::getCacheTags() then calls a method on it. With
   * CiviCRM checking permissions, a row can relate to an entity CiviCRM will
   * not load for the current user.
   */
  public function testUnloadedRelatedEntitiesAreLeftOut(): void {
    // The method reads nothing the constructor sets.
    $query = (new \ReflectionClass(CivicrmSql::class))->newInstanceWithoutConstructor();
    $record = $this->createStub(EntityInterface::class);
    $parent = $this->createStub(EntityInterface::class);
    $rows = [new ResultRow(['index' => 0]), new ResultRow(['index' => 1])];
    // By row, then by relationship: the IDs Views looked for.
    $ids = [
      0 => ['none' => 5, 'parent' => 7],
      1 => ['none' => 6, 'parent' => 8],
    ];
    // Entity 8 did not load.
    $entities = [5 => $record, 6 => $record, 7 => $parent];

    $assign = new \ReflectionMethod(CivicrmSql::class, 'assignEntitiesToResult');
    $results = $assign->invoke($query, $ids, $entities, $rows);

    $this->assertSame(['parent' => $parent], $results[0]->_relationship_entities);
    $this->assertSame([], $results[1]->_relationship_entities);
    $this->assertSame($record, $results[1]->_entity, 'The row keeps its own entity.');
  }

}
