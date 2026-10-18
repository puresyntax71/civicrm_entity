<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Handler;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests filters on custom field columns, in a View without relationships.
 *
 * - Only ContactReference filters on a `civicrm_value_*` table allowed empty,
 *   so the others offered no "Is empty (NULL)", and an empty operator saved
 *   anyway added no condition: a filter for contacts with a value listed
 *   every contact (punch list J4). A relationship hid it, since
 *   FilterPluginBase::init() then allows empty on every filter.
 * - "Is one of" on a multi-select, multi-country or multi-state field, which
 *   CiviCRM stores as `Select` with `serialize`, compared the whole stored
 *   value, so it found only contacts holding that one value, and "is none
 *   of" kept contacts holding it among others (punch list J31). CheckBox
 *   fields were right.
 * - A multi-value filter now reads a list item by item in every respect
 *   (punch list J2): "is all of"; "is none of" passes a contact with no value;
 *   "is empty" includes a list of separators alone (`\x01\x01`, which API4
 *   stores for an empty list); operators saved by core's list and string
 *   filters are read; an operator it cannot read matches nothing.
 * - A contextual filter on a multi-value column compared the whole column
 *   too (punch list J32).
 *
 * One test per mode covers all of it, since each installs CiviCRM.
 *
 * @see \Drupal\civicrm_entity\CivicrmEntityViewsData::processViewsDataForCustomFields()
 * @see \Drupal\civicrm_entity\CivicrmEntityViewsData::getViewsFilterPlugin()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class FilterCustomFieldTest extends KernelHandlerTestBase {

  /**
   * {@inheritdoc}
   */
  public static $testViews = ['test_view'];

  /**
   * The tested fields: data type, HTML type, serialize, and filter plugin.
   */
  private const FIELDS = [
    'text' => ['String', 'Text', FALSE, 'string'],
    'memo' => ['Memo', 'TextArea', FALSE, 'string'],
    'number' => ['Int', 'Text', FALSE, 'numeric'],
    'amount' => ['Money', 'Text', FALSE, 'numeric'],
    'day' => ['Date', 'Select Date', FALSE, 'civicrm_entity_date'],
    'flag' => ['Boolean', 'Radio', FALSE, 'boolean'],
    'choice' => ['String', 'Select', FALSE, 'civicrm_entity_in_operator'],
    'choices' => ['String', 'CheckBox', TRUE, 'civicrm_entity_in_operator'],
    'picks' => ['String', 'Select', TRUE, 'civicrm_entity_in_operator'],
    'country' => ['Country', 'Select', FALSE, 'civicrm_entity_in_operator'],
    'countries' => ['Country', 'Select', TRUE, 'civicrm_entity_in_operator'],
    'states' => ['StateProvince', 'Select', TRUE, 'civicrm_entity_in_operator'],
    'person' => ['ContactReference', 'Autocomplete-Select', FALSE, 'civicrm_entity_contact_reference'],
  ];

  /**
   * The multi-value fields' two values.
   *
   * The filled contact holds both, the single contact only the second.
   */
  private const MULTI_VALUES = [
    'choices' => ['gold', 'silver'],
    'picks' => ['gold', 'silver'],
    'countries' => [1228, 1039],
    'states' => [1004, 1031],
  ];

  /**
   * The group's table.
   */
  private string $table;

  /**
   * Each tested field's column, keyed by field name.
   *
   * @var array<string, string>
   */
  private array $columns = [];

  /**
   * A contact with every tested field filled, multi-value fields with two.
   */
  private int $filled;

  /**
   * A contact with one value in each multi-value field, and nothing else.
   */
  private int $single;

  /**
   * A contact with a row in the group's table, but none of its fields filled.
   */
  private int $blank;

  /**
   * A contact with no row in the group's table.
   */
  private int $noRow;

  /**
   * A contact whose multi-value columns hold separators alone.
   */
  private int $hollow;

  /**
   * Every backend mode.
   */
  public static function modeProvider(): array {
    return [
      'api3' => ['api3'],
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * The filters' Views data, empty operators, and "is one of" / "is none of".
   */
  #[DataProvider('modeProvider')]
  public function testFilters(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $views_data = $this->container->get('views.views_data');
    $views_data->clear();

    $data = $views_data->get($this->table);
    foreach (self::FIELDS as $name => [, , $serialize, $plugin]) {
      $filter = $data[$this->columns[$name]]['filter'] ?? [];
      $this->assertSame($plugin, $filter['id'] ?? NULL, "The filter on $name in $mode");
      $this->assertTrue($filter['allow empty'] ?? FALSE, "The filter on $name allows empty in $mode");
      $this->assertSame($serialize, !empty($filter['multi']), "The filter on $name is multi-valued in $mode");
      $argument = $data[$this->columns[$name]]['argument']['id'] ?? NULL;
      $this->assertSame($serialize, $argument === 'civicrm_entity_list', "The contextual filter on $name is $argument in $mode");
    }

    $this->assertEmptyOperators($mode);
    $this->assertOneOfOperators($mode);
    $this->assertSavedOperators($mode);
    $this->assertContextualFilters($mode);
  }

  /**
   * Empty and not empty split the contacts by whether they hold a value.
   */
  private function assertEmptyOperators(string $mode): void {
    $everyone = $this->contactIds();
    $this->assertContains($this->blank, $everyone);
    $this->assertContains($this->noRow, $everyone);
    $this->assertContains($this->hollow, $everyone);
    foreach (array_keys(self::FIELDS) as $name) {
      $holders = isset(self::MULTI_VALUES[$name]) ? [$this->filled, $this->single] : [$this->filled];
      sort($holders);
      $column = $this->columns[$name];
      $this->assertSame($holders, $this->contactIds($column, 'not empty'), "$name is not empty in $mode");
      $this->assertSame(array_values(array_diff($everyone, $holders)), $this->contactIds($column, 'empty'), "$name is empty in $mode");
    }
  }

  /**
   * On multi-value fields, "is one of" and "is none of" see every value held.
   */
  private function assertOneOfOperators(string $mode): void {
    $both = [$this->filled, $this->single];
    sort($both);
    $everyone = $this->contactIds();
    foreach (self::MULTI_VALUES as $name => [$filled_only, $shared]) {
      $column = $this->columns[$name];
      $this->assertSame([$this->filled], $this->contactIds($column, 'in', [$filled_only]), "$name is one of $filled_only in $mode");
      $this->assertSame($both, $this->contactIds($column, 'in', [$shared]), "$name is one of $shared in $mode");
      $this->assertSame([$this->filled], $this->contactIds($column, 'and', [$filled_only, $shared]), "$name is all of $filled_only and $shared in $mode");
      $this->assertSame($both, $this->contactIds($column, 'and', [$shared]), "$name is all of $shared in $mode");
      // Every contact but the one holding it, with no value or none at all.
      $this->assertSame(array_values(array_diff($everyone, [$this->filled])), $this->contactIds($column, 'not in', [$filled_only]), "$name is none of $filled_only in $mode");
    }
  }

  /**
   * Operators saved by core's list and string filters are read.
   *
   * Views builds a saved handler from the current Views data, so a View saved
   * while these columns had core's filters reaches this one with theirs.
   */
  private function assertSavedOperators(string $mode): void {
    $everyone = $this->contactIds();
    foreach (self::MULTI_VALUES as $name => [$filled_only]) {
      $column = $this->columns[$name];
      $this->assertSame([$this->filled], $this->contactIds($column, 'or', [$filled_only]), "$name saved as or $filled_only in $mode");
      $this->assertSame(array_values(array_diff($everyone, [$this->filled])), $this->contactIds($column, 'not', [$filled_only]), "$name saved as not $filled_only in $mode");
      $this->assertSame([$this->filled], $this->contactIds($column, '=', (string) $filled_only), "$name saved as = $filled_only, a string, in $mode");
      $this->assertSame([], $this->contactIds($column, 'contains', [$filled_only]), "$name saved as contains matches nothing in $mode");
    }
  }

  /**
   * Contextual filters on a multi-value column match its items.
   */
  private function assertContextualFilters(string $mode): void {
    $both = [$this->filled, $this->single];
    sort($both);
    $everyone = $this->contactIds();
    foreach (self::MULTI_VALUES as $name => [$filled_only, $shared]) {
      $column = $this->columns[$name];
      $this->assertSame([$this->filled], $this->argumentIds($column, (string) $filled_only), "$name argument $filled_only in $mode");
      $this->assertSame($both, $this->argumentIds($column, (string) $shared), "$name argument $shared in $mode");
      $this->assertSame($both, $this->argumentIds($column, "$filled_only+$shared", TRUE), "$name argument $filled_only+$shared in $mode");
      $this->assertSame([$this->filled], $this->argumentIds($column, "$filled_only,$shared", TRUE), "$name argument $filled_only,$shared in $mode");
      $this->assertSame(array_values(array_diff($everyone, [$this->filled])), $this->argumentIds($column, (string) $filled_only, FALSE, TRUE), "$name argument $filled_only excluded in $mode");
    }
  }

  /**
   * {@inheritdoc}
   */
  protected function setUpFixtures() {
    $group = CustomGroup::create(FALSE)
      ->addValue('name', 'CeFilters')
      ->addValue('title', 'CE Filters')
      ->addValue('extends', 'Individual')
      ->execute()
      ->first();
    $this->table = $group['table_name'];

    // Gives the blank contact its row, with every tested field NULL.
    $this->createField($group['id'], 'note', 'String', 'Text', FALSE);
    foreach (self::FIELDS as $name => [$data_type, $html_type, $serialize]) {
      $this->columns[$name] = $this->createField($group['id'], $name, $data_type, $html_type, $serialize);
    }

    $this->noRow = $this->createIndividual('Norow', []);
    $this->blank = $this->createIndividual('Blank', ['note' => 'Only a note']);
    $this->filled = $this->createIndividual('Filled', [
      'note' => 'Everything',
      'text' => 'Words',
      'memo' => 'Lines',
      'number' => 7,
      'amount' => 12.5,
      'day' => '2026-01-15',
      'flag' => TRUE,
      'choice' => 'gold',
      'country' => 1228,
      'person' => $this->noRow,
    ] + self::MULTI_VALUES);
    $this->single = $this->createIndividual('Single', array_map(fn ($values) => [$values[1]], self::MULTI_VALUES));
    $this->hollow = $this->createIndividual('Hollow', ['note' => 'Empty lists']);
    foreach (array_keys(self::MULTI_VALUES) as $name) {
      \CRM_Core_DAO::executeQuery("UPDATE {$this->table} SET {$this->columns[$name]} = %1 WHERE entity_id = %2", [
        1 => [\CRM_Core_DAO::VALUE_SEPARATOR . \CRM_Core_DAO::VALUE_SEPARATOR, 'String'],
        2 => [$this->hollow, 'Integer'],
      ]);
    }
  }

  /**
   * Creates a field of the group.
   *
   * @return string
   *   The field's column.
   */
  private function createField(int $group_id, string $name, string $data_type, string $html_type, bool $serialize): string {
    $values = [
      'custom_group_id' => $group_id,
      'name' => $name,
      'label' => ucfirst($name),
      'data_type' => $data_type,
      'html_type' => $html_type,
      'serialize' => (int) $serialize,
    ];
    if (in_array($html_type, ['Select', 'CheckBox'], TRUE) && $data_type === 'String') {
      $values['option_values'] = ['gold' => 'Gold', 'silver' => 'Silver'];
    }
    return CustomField::create(FALSE)
      ->setValues($values)
      ->execute()
      ->first()['column_name'];
  }

  /**
   * Creates an individual with values for the group's fields.
   */
  private function createIndividual(string $last_name, array $values): int {
    $create = Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Filter')
      ->addValue('last_name', $last_name);
    foreach ($values as $name => $value) {
      $create->addValue("CeFilters.$name", $value);
    }
    return (int) $create->execute()->first()['id'];
  }

  /**
   * Runs the test view, optionally with one filter on a column of the group.
   *
   * @return int[]
   *   The IDs of the contacts listed, in ascending order.
   */
  private function contactIds(?string $column = NULL, string $operator = '', array|string $values = []): array {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $filters = [];
    if ($column) {
      $filters[$column] = [
        'id' => $column,
        'table' => $this->table,
        'field' => $column,
        'operator' => $operator,
      ];
      if ($values !== []) {
        $filters[$column]['value'] = is_array($values) ? array_combine($values, $values) : $values;
      }
    }
    $view->displayHandlers->get('default')->overrideOption('filters', $filters);
    $this->executeView($view);
    $ids = array_map(fn ($row) => (int) $row->id, $view->result);
    sort($ids);
    $view->destroy();
    return $ids;
  }

  /**
   * Runs the test view with a contextual filter on a column of the group.
   *
   * @return int[]
   *   The IDs of the contacts listed, in ascending order.
   */
  private function argumentIds(string $column, string $argument, bool $break = FALSE, bool $not = FALSE): array {
    $view = Views::getView('test_view');
    $view->setDisplay();
    $view->displayHandlers->get('default')->overrideOption('arguments', [
      $column => [
        'id' => $column,
        'table' => $this->table,
        'field' => $column,
        'default_action' => 'ignore',
        'break_phrase' => $break,
        'not' => $not,
      ],
    ]);
    $this->executeView($view, [$argument]);
    $ids = array_map(fn ($row) => (int) $row->id, $view->result);
    sort($ids);
    $view->destroy();
    return $ids;
  }

}
