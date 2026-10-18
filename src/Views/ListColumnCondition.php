<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Views;

use Drupal\Core\Database\Connection;

/**
 * Builds SQL conditions on a column holding a CiviCRM list.
 *
 * CiviCRM keeps a list in one column, in one of three forms:
 * `\x01a\x01b\x01` (bookend), `a\x01b` (trimmed) or `a,b` (comma). The value
 * tables' `utf8mb4_unicode_ci` collation gives `\x01` no weight, so a plain
 * comparison matches only a row holding the value alone (punch list J31).
 * These conditions wrap the column in its separator and compare in binary
 * with `LIKE`, the value escaped, so each item is matched whole.
 *
 * @see \CRM_Core_DAO::serializeField()
 * @see docs/list-fields-in-views-plan.md
 */
final class ListColumnCondition {

  /**
   * The bookend form, \CRM_Core_DAO::SERIALIZE_SEPARATOR_BOOKEND.
   */
  public const BOOKEND = 1;

  /**
   * The trimmed form, \CRM_Core_DAO::SERIALIZE_SEPARATOR_TRIMMED.
   */
  public const TRIMMED = 2;

  /**
   * The comma form, \CRM_Core_DAO::SERIALIZE_COMMA.
   */
  public const COMMA = 5;

  /**
   * Whether a `serialize` value is one of the list forms.
   */
  public static function isList(mixed $serialize): bool {
    return in_array((int) $serialize, [self::BOOKEND, self::TRIMMED, self::COMMA], TRUE);
  }

  /**
   * Returns SQL true when the column holds the values.
   *
   * @param \Drupal\Core\Database\Connection $connection
   *   The connection, for escaping the values.
   * @param string $column
   *   The column, qualified by its table alias.
   * @param array $values
   *   The values, at least one; their keys are ignored.
   * @param bool $all
   *   TRUE for every value, FALSE for any of them.
   * @param bool $negate
   *   TRUE for the opposite. A column with no items then matches, NULL
   *   included, as it does for a multi-value Drupal field.
   * @param int $serialize
   *   The list form.
   * @param callable $placeholder
   *   Returns a new placeholder name each call.
   *
   * @return array{0: string, 1: array<string, string>}
   *   The SQL snippet and its arguments.
   */
  public static function holds(Connection $connection, string $column, array $values, bool $all, bool $negate, int $serialize, callable $placeholder): array {
    assert($values !== [], 'A list condition needs a value.');
    $separator = self::separator($serialize);
    $wrapped = 'CAST(CONCAT(' . self::separatorSql($serialize) . ", $column, " . self::separatorSql($serialize) . ') AS BINARY)';
    $parts = [];
    $arguments = [];
    foreach ($values as $value) {
      $name = $placeholder();
      $parts[] = "$wrapped LIKE CAST($name AS BINARY)";
      $arguments[$name] = '%' . $separator . $connection->escapeLike((string) $value) . $separator . '%';
    }
    $snippet = '(' . implode($all ? ' AND ' : ' OR ', $parts) . ')';
    return [$negate ? "($column IS NULL OR NOT $snippet)" : $snippet, $arguments];
  }

  /**
   * Returns SQL true when the column holds no item.
   *
   * NULL, an empty string and a list of separators alone (`\x01\x01`, which
   * API4 stores for an empty list) all hold none.
   *
   * @param string $column
   *   The column, qualified by its table alias.
   * @param int $serialize
   *   The list form.
   * @param bool $negate
   *   TRUE for "holds at least one item".
   *
   * @return string
   *   The SQL snippet.
   */
  public static function isEmpty(string $column, int $serialize, bool $negate = FALSE): string {
    $empty = "($column IS NULL OR CAST(REPLACE($column, " . self::separatorSql($serialize) . ", '') AS BINARY) = '')";
    return $negate ? "NOT $empty" : $empty;
  }

  /**
   * The separator of a list form.
   */
  private static function separator(int $serialize): string {
    return $serialize === self::COMMA ? ',' : "\x01";
  }

  /**
   * The separator of a list form, as SQL.
   */
  private static function separatorSql(int $serialize): string {
    return $serialize === self::COMMA ? "','" : 'CHAR(1)';
  }

}
