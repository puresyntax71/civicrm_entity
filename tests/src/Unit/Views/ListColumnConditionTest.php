<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Views;

use Drupal\civicrm_entity\Views\ListColumnCondition;
use Drupal\Core\Database\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests the SQL that matches the items of a CiviCRM list column.
 *
 * @see docs/list-fields-in-views-plan.md
 */
#[Group('civicrm_entity')]
final class ListColumnConditionTest extends TestCase {

  /**
   * Each list form: its `serialize` value, separator, and separator as SQL.
   */
  public static function formProvider(): array {
    return [
      'bookend' => [ListColumnCondition::BOOKEND, "\x01", 'CHAR(1)'],
      'trimmed' => [ListColumnCondition::TRIMMED, "\x01", 'CHAR(1)'],
      'comma' => [ListColumnCondition::COMMA, ',', "','"],
    ];
  }

  /**
   * Each value is one LIKE on the column wrapped in its separator.
   */
  #[DataProvider('formProvider')]
  public function testHoldsAny(int $serialize, string $separator, string $separatorSql): void {
    [$snippet, $arguments] = ListColumnCondition::holds($this->connection(), 't.c', ['x' => 'a', 'y' => 'b'], FALSE, FALSE, $serialize, $this->placeholders());

    $wrapped = "CAST(CONCAT($separatorSql, t.c, $separatorSql) AS BINARY)";
    $this->assertSame("($wrapped LIKE CAST(:p1 AS BINARY) OR $wrapped LIKE CAST(:p2 AS BINARY))", $snippet);
    $this->assertSame([
      ':p1' => "%{$separator}a{$separator}%",
      ':p2' => "%{$separator}b{$separator}%",
    ], $arguments);
  }

  /**
   * All of the values joins the LIKEs with AND.
   */
  public function testHoldsAll(): void {
    [$snippet] = ListColumnCondition::holds($this->connection(), 't.c', ['a', 'b'], TRUE, FALSE, ListColumnCondition::BOOKEND, $this->placeholders());
    $this->assertStringContainsString(' AND ', $snippet);
    $this->assertStringNotContainsString(' OR ', $snippet);
  }

  /**
   * The opposite lets a NULL column through, as an empty list.
   */
  public function testHoldsNone(): void {
    [$snippet] = ListColumnCondition::holds($this->connection(), 't.c', ['a'], FALSE, TRUE, ListColumnCondition::BOOKEND, $this->placeholders());
    $this->assertSame('(t.c IS NULL OR NOT (CAST(CONCAT(CHAR(1), t.c, CHAR(1)) AS BINARY) LIKE CAST(:p1 AS BINARY)))', $snippet);
  }

  /**
   * A value's LIKE wildcards and backslashes match themselves.
   */
  public function testValuesAreEscaped(): void {
    [, $arguments] = ListColumnCondition::holds($this->connection(), 't.c', ['50%_off\\'], FALSE, FALSE, ListColumnCondition::BOOKEND, $this->placeholders());
    $this->assertSame([':p1' => "%\x0150\\%\\_off\\\\\x01%"], $arguments);
  }

  /**
   * Empty is NULL, or nothing but separators.
   */
  #[DataProvider('formProvider')]
  public function testIsEmpty(int $serialize, string $separator, string $separatorSql): void {
    $empty = "(t.c IS NULL OR CAST(REPLACE(t.c, $separatorSql, '') AS BINARY) = '')";
    $this->assertSame($empty, ListColumnCondition::isEmpty('t.c', $serialize));
    $this->assertSame("NOT $empty", ListColumnCondition::isEmpty('t.c', $serialize, TRUE));
  }

  /**
   * Only the list forms are lists; JSON, PHP and key-value are not.
   */
  public function testIsList(): void {
    $this->assertTrue(ListColumnCondition::isList(1));
    $this->assertTrue(ListColumnCondition::isList('2'));
    $this->assertTrue(ListColumnCondition::isList(5));
    $this->assertFalse(ListColumnCondition::isList(3));
    $this->assertFalse(ListColumnCondition::isList(4));
    $this->assertFalse(ListColumnCondition::isList(6));
    $this->assertFalse(ListColumnCondition::isList(NULL));
  }

  /**
   * A connection escaping LIKE as Drupal's MySQL driver does.
   */
  private function connection(): Connection {
    $connection = $this->createStub(Connection::class);
    $connection->method('escapeLike')->willReturnCallback(static fn (string $value) => addcslashes($value, '\\%_'));
    return $connection;
  }

  /**
   * Returns placeholder names :p1, :p2, … in turn.
   */
  private function placeholders(): callable {
    $count = 0;
    return static function () use (&$count): string {
      return ':p' . ++$count;
    };
  }

}
