<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\Core\Render\RenderContext;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests Views of the records of a multi-record custom group.
 *
 * A record type has a Views table of its own, named after the entity type and
 * mapped to the group's table when the query is built. The group's table keeps
 * the description its parent gives it, which Views built on 4.0.x rely on:
 * Views gives a handler the entity type of the handler's own table.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordViewsTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'views',
  ];

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type under test.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The group's table.
   */
  private string $table;

  /**
   * Each field's `custom_N` and column, keyed by name within the group.
   *
   * @var array<string, array{name: string, column: string}>
   */
  private array $fields = [];

  /**
   * Contact IDs, keyed by first name.
   *
   * @var array<string, int>
   */
  private array $contacts = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['views']);
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();
    // A custom field's column shows only to whom its group is open (punch
    // list J10); CiviCRM's install grants all custom data to every visitor.
    $this->installEntitySchema('user');
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser(['view all contacts', 'access all custom data']));

    $group = CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestHonours')
      ->addValue('title', 'CE Test Honours')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->addValue('style', 'Tab')
      ->execute()
      ->first();
    $this->table = $group['table_name'];
    foreach ([
      'title' => ['data_type' => 'String', 'html_type' => 'Text'],
      'level' => [
        'data_type' => 'String',
        'html_type' => 'Select',
        'option_values' => ['gold' => 'Gold', 'silver' => 'Silver'],
      ],
      'ribbons' => [
        'data_type' => 'String',
        'html_type' => 'CheckBox',
        'serialize' => 1,
        'option_values' => ['red' => 'Red', 'blue' => 'Blue'],
      ],
    ] as $name => $values) {
      $field = CustomField::create(FALSE)
        ->setValues($values + ['custom_group_id' => $group['id'], 'name' => $name, 'label' => ucfirst($name)])
        ->execute()
        ->first();
      $this->fields[$name] = ['name' => 'custom_' . $field['id'], 'column' => $field['column_name']];
    }

    foreach (['Ada', 'Bea'] as $firstName) {
      $this->contacts[$firstName] = (int) Contact::create(FALSE)
        ->addValue('contact_type', 'Individual')
        ->addValue('first_name', $firstName)
        ->addValue('last_name', 'Honoured')
        ->execute()
        ->first()['id'];
    }
    // API4 stores the Cup's empty list of ribbons as separators alone.
    foreach ([
      ['Ada', 'Medal', 'gold', ['red', 'blue']],
      ['Ada', 'Ribbon', 'silver', ['blue']],
      ['Bea', 'Cup', 'gold', []],
    ] as [$firstName, $title, $level, $ribbons]) {
      CustomValue::create('CeTestHonours', FALSE)
        ->setValues([
          'entity_id' => $this->contacts[$firstName],
          'title' => $title,
          'level' => $level,
          'ribbons' => $ribbons,
        ])
        ->execute();
    }
  }

  /**
   * The modes that have record types.
   */
  public static function modeProvider(): array {
    return [
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * The record table and the group's table each describe their own entity.
   */
  #[DataProvider('modeProvider')]
  public function testViewsData(string $mode): void {
    $this->switchMode($mode);
    $viewsData = $this->container->get('views.views_data');

    $records = $viewsData->get(self::TYPE);
    $this->assertSame(self::TYPE, $records['table']['entity type']);
    $this->assertSame('id', $records['table']['base']['field']);
    $title = $records[$this->fields['title']['column']];
    $this->assertSame($this->fields['title']['name'], $title['entity field']);
    $this->assertSame('civicrm_contact', $records['entity_id']['relationship']['base']);

    // The group's table is as 4.0.x left it: the parent's.
    $groupTable = $viewsData->get($this->table);
    $this->assertSame('civicrm_contact', $groupTable['table']['entity type']);
    $this->assertArrayNotHasKey('base', $groupTable['table']);
    $this->assertSame('civicrm_entity_custom_field', $groupTable[$this->fields['title']['column']]['field']['id']);

    $reverse = $viewsData->get('civicrm_contact')['reverse__' . self::TYPE . '__entity_id']['relationship'];
    $this->assertSame(self::TYPE, $reverse['base']);
  }

  /**
   * A View of records filters and sorts on its columns and reaches its parent.
   */
  #[DataProvider('modeProvider')]
  public function testRecordView(string $mode): void {
    $this->switchMode($mode);
    $view = $this->buildView(self::TYPE, [
      'relationships' => [
        'entity_id' => ['id' => 'entity_id', 'table' => self::TYPE, 'field' => 'entity_id', 'plugin_id' => 'standard'],
      ],
      'fields' => [
        'title' => [
          'id' => 'title',
          'table' => self::TYPE,
          'field' => $this->fields['title']['column'],
          'plugin_id' => 'field',
        ],
        'first_name' => [
          'id' => 'first_name',
          'table' => 'civicrm_contact',
          'field' => 'first_name',
          'relationship' => 'entity_id',
          'plugin_id' => 'field',
        ],
      ],
      'filters' => [
        'level' => [
          'id' => 'level',
          'table' => self::TYPE,
          'field' => $this->fields['level']['column'],
          'operator' => 'or',
          'value' => ['gold' => 'gold'],
          'plugin_id' => 'list_field',
        ],
      ],
      'sorts' => [
        'title' => [
          'id' => 'title',
          'table' => self::TYPE,
          'field' => $this->fields['title']['column'],
          'order' => 'ASC',
          'plugin_id' => 'standard',
        ],
      ],
    ]);
    $this->executeView($view);

    $this->assertSame([['Cup', 'Bea'], ['Medal', 'Ada']], $this->renderedRows($view, ['title', 'first_name']));
    $this->assertSame(self::TYPE, $view->getBaseEntityType()->id());
  }

  /**
   * A record View shows, filters and contextually filters a list column.
   *
   * A CheckBox field is a multi-value field with custom storage on a record
   * type, which core's Views data skips (punch list J2).
   */
  #[DataProvider('modeProvider')]
  public function testListColumn(string $mode): void {
    $this->switchMode($mode);
    $column = $this->fields['ribbons']['column'];
    $data = $this->container->get('views.views_data')->get(self::TYPE)[$column];
    $this->assertSame($this->fields['ribbons']['name'], $data['entity field']);
    $this->assertSame('civicrm_entity_list_field', $data['field']['id']);
    $this->assertSame('civicrm_entity_in_operator', $data['filter']['id']);
    $this->assertTrue($data['filter']['multi']);
    $this->assertSame(1, $data['filter']['serialize']);
    $this->assertSame('civicrm_entity_list', $data['argument']['id']);

    $handler = fn (string $plugin, array $options = []) => $options + [
      'id' => 'ribbons',
      'table' => self::TYPE,
      'field' => $column,
      'plugin_id' => $plugin,
    ];
    $filter = fn (string $operator, array $values = []) => [
      'ribbons' => $handler('civicrm_entity_in_operator', [
        'operator' => $operator,
        'value' => array_combine($values, $values),
      ]),
    ];
    $argument = fn (bool $not = FALSE) => [
      'ribbons' => $handler('civicrm_entity_list', ['default_action' => 'ignore', 'not' => $not]),
    ];
    $rows = function (array $filters = [], array $arguments = [], array $args = []) use ($handler): array {
      $view = $this->buildView(self::TYPE, [
        'fields' => [
          'title' => [
            'id' => 'title',
            'table' => self::TYPE,
            'field' => $this->fields['title']['column'],
            'plugin_id' => 'field',
          ],
          'ribbons' => $handler('civicrm_entity_list_field'),
        ],
        'filters' => $filters,
        'arguments' => $arguments,
      ]);
      $view->setArguments($args);
      $this->executeView($view);
      return $this->sortRows($this->renderedRows($view, ['title', 'ribbons']));
    };

    $cup = ['Cup', ''];
    $medal = ['Medal', 'Red, Blue'];
    $ribbon = ['Ribbon', 'Blue'];
    $this->assertSame([$cup, $medal, $ribbon], $rows(), 'Every ribbon in its record\'s row.');
    $this->assertSame([$medal, $ribbon], $rows($filter('in', ['blue'])));
    $this->assertSame([$medal], $rows($filter('and', ['red', 'blue'])));
    $this->assertSame([$cup, $ribbon], $rows($filter('not in', ['red'])));
    $this->assertSame([$cup], $rows($filter('empty')), 'The Cup holds separators alone.');
    $this->assertSame([$medal, $ribbon], $rows($filter('not empty')));
    $this->assertSame([$medal], $rows([], $argument(), ['red']));
    $this->assertSame([$cup], $rows([], $argument(TRUE), ['blue']), 'Excluding blue leaves the record with no ribbons.');
  }

  /**
   * A contact View on the group's table still renders the contact's values.
   */
  #[DataProvider('modeProvider')]
  public function testContactViewOfTheGroupTable(string $mode): void {
    $this->switchMode($mode);
    $view = $this->buildView('civicrm_contact', [
      'fields' => [
        'first_name' => [
          'id' => 'first_name',
          'table' => 'civicrm_contact',
          'field' => 'first_name',
          'plugin_id' => 'field',
        ],
        'title' => [
          'id' => 'title',
          'table' => $this->table,
          'field' => $this->fields['title']['column'],
          'plugin_id' => 'civicrm_entity_custom_field',
          'group_rows' => TRUE,
          'delta_limit' => 0,
          'multi_type' => 'separator',
          'separator' => ', ',
        ],
      ],
      'filters' => [
        'first_name' => [
          'id' => 'first_name',
          'table' => 'civicrm_contact',
          'field' => 'first_name',
          'value' => 'Ada',
          'plugin_id' => 'string',
        ],
      ],
    ]);
    $this->executeView($view);

    $this->assertSame('civicrm_contact', $view->getBaseEntityType()->id());
    $rows = $this->renderedRows($view, ['first_name', 'title']);
    $this->assertNotEmpty($rows);
    $this->assertSame('Ada', $rows[0][0]);
    $this->assertStringContainsString('Medal', $rows[0][1]);
    $this->assertStringContainsString('Ribbon', $rows[0][1]);
  }

  /**
   * A contact View reaches its records through the reverse relationship.
   */
  public function testReverseRelationship(): void {
    $this->switchMode('api4_native');
    $view = $this->buildView('civicrm_contact', [
      'relationships' => [
        'records' => [
          'id' => 'records',
          'table' => 'civicrm_contact',
          'field' => 'reverse__' . self::TYPE . '__entity_id',
          'plugin_id' => 'civicrm_entity_reverse',
          'required' => TRUE,
        ],
      ],
      'fields' => [
        'first_name' => [
          'id' => 'first_name',
          'table' => 'civicrm_contact',
          'field' => 'first_name',
          'plugin_id' => 'field',
        ],
        'title' => [
          'id' => 'title',
          'table' => self::TYPE,
          'field' => $this->fields['title']['column'],
          'relationship' => 'records',
          'plugin_id' => 'field',
        ],
      ],
      'sorts' => [
        'title' => [
          'id' => 'title',
          'table' => self::TYPE,
          'field' => $this->fields['title']['column'],
          'relationship' => 'records',
          'order' => 'ASC',
          'plugin_id' => 'standard',
        ],
      ],
    ]);
    $this->executeView($view);

    $rows = $this->sortRows($this->renderedRows($view, ['first_name', 'title']));
    $this->assertSame([['Ada', 'Medal'], ['Ada', 'Ribbon'], ['Bea', 'Cup']], $rows);
  }

  /**
   * Builds an unsaved View with one default display.
   */
  private function buildView(string $baseTable, array $displayOptions): ViewExecutable {
    $view = View::create([
      'id' => 'ce_test_records_' . substr(md5($baseTable . serialize($displayOptions)), 0, 8),
      'label' => 'Records',
      'base_table' => $baseTable,
      'display' => [
        'default' => [
          'display_plugin' => 'default',
          'id' => 'default',
          'display_title' => 'Default',
          'position' => 0,
          'display_options' => $displayOptions + [
            'pager' => ['type' => 'none'],
            'style' => ['type' => 'default'],
            'row' => ['type' => 'fields'],
          ],
        ],
      ],
    ]);
    return Views::executableFactory()->get($view);
  }

  /**
   * Executes a View on its default display.
   */
  private function executeView(ViewExecutable $view): void {
    $view->setDisplay('default');
    $this->assertTrue($view->execute(), 'The View executes.');
  }

  /**
   * A record View leaves out the columns of a group the user may not see.
   *
   * Views lists the rows without asking the records' access (punch list
   * J24); it asks each column's field access, which follows the group's rule
   * (J10).
   */
  public function testColumnsFollowTheGroupRule(): void {
    $this->switchMode('api4_native');
    $this->setCurrentUser($this->createUser(['view all contacts']));
    $view = $this->buildView(self::TYPE, [
      'relationships' => [
        'entity_id' => ['id' => 'entity_id', 'table' => self::TYPE, 'field' => 'entity_id', 'plugin_id' => 'standard'],
      ],
      'fields' => [
        'title' => [
          'id' => 'title',
          'table' => self::TYPE,
          'field' => $this->fields['title']['column'],
          'plugin_id' => 'field',
        ],
        'first_name' => [
          'id' => 'first_name',
          'table' => 'civicrm_contact',
          'field' => 'first_name',
          'relationship' => 'entity_id',
          'plugin_id' => 'field',
        ],
      ],
    ]);
    $this->executeView($view);

    $this->assertArrayNotHasKey('title', $view->field, "The group's column is left out.");
    $this->assertArrayHasKey('first_name', $view->field, "The contact's own column stays.");
    $this->assertCount(3, $view->result);
  }

  /**
   * Each row's rendered fields, as plain text.
   *
   * @return string[][]
   *   One list of field texts per row.
   */
  private function renderedRows(ViewExecutable $view, array $fieldIds): array {
    $renderer = $this->container->get('renderer');
    return $renderer->executeInRenderContext(new RenderContext(), function () use ($view, $fieldIds): array {
      $rows = [];
      foreach ($view->result as $row) {
        $values = [];
        foreach ($fieldIds as $fieldId) {
          $values[] = trim(strip_tags((string) $view->field[$fieldId]->advancedRender($row)));
        }
        $rows[] = $values;
      }
      return $rows;
    });
  }

  /**
   * Sorts rows for a comparison that does not depend on the database order.
   */
  private function sortRows(array $rows): array {
    usort($rows, static fn(array $a, array $b): int => $a <=> $b);
    return $rows;
  }

  /**
   * Selects a backend mode and forgets what the previous one built.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('views.views_data')->clear();
    $this->container->get('entity.memory_cache')->deleteAll();
  }

}
