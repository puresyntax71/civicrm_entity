<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\Event;
use Civi\Api4\Group;
use Civi\Api4\Participant;
use Drupal\Core\Render\RenderContext;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group as TestGroup;

/**
 * Tests Views of the list fields API4's shape makes multi-valued.
 *
 * In api4_native a field CiviCRM keeps as a list in one column is a
 * multi-value field with custom storage, which core's Views data skips, so
 * every one had no handler (punch list F-UT28, J2). Covered here, one per
 * list form: contacts' preferred communication methods (bookend), a
 * participant's roles (trimmed), a group's parents and children (comma), and
 * a participant's fee levels, which have no option list.
 *
 * @see docs/list-fields-in-views-plan.md
 */
#[TestGroup('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ListFieldViewsTest extends CivicrmEntityTestBase {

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
   * Contact IDs, keyed by first name.
   *
   * @var array<string, int>
   */
  private array $contacts = [];

  /**
   * Participant IDs, keyed by their contact's first name.
   *
   * @var array<string, int>
   */
  private array $participants = [];

  /**
   * Group IDs, keyed by name.
   *
   * @var array<string, int>
   */
  private array $groups = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['views']);
    $this->installEntitySchema('user');
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser(['administer civicrm entity']));
    $this->config('civicrm_entity.settings')
      ->set('api_backend', 'api4_native')
      ->set('check_permissions', FALSE)
      ->save();

    // Phone is 1, Email 2.
    foreach (['Ada' => [1, 2], 'Bea' => [2], 'Cy' => []] as $firstName => $methods) {
      $this->contacts[$firstName] = (int) Contact::create(FALSE)
        ->addValue('contact_type', 'Individual')
        ->addValue('first_name', $firstName)
        ->addValue('last_name', 'Listed')
        ->addValue('preferred_communication_method', $methods)
        ->execute()
        ->first()['id'];
    }

    // Attendee is 1, Volunteer 2, Host 3.
    $event = (int) Event::create(FALSE)
      ->addValue('title', 'Gala')
      ->addValue('event_type_id', 1)
      ->addValue('start_date', '2026-11-01 18:00:00')
      ->execute()
      ->first()['id'];
    foreach ([
      'Ada' => [[1, 2], ['Standard', 'VIP']],
      'Bea' => [[2], ['Standard']],
      'Cy' => [[3], []],
    ] as $firstName => [$roles, $feeLevels]) {
      $this->participants[$firstName] = (int) Participant::create(FALSE)
        ->addValue('contact_id', $this->contacts[$firstName])
        ->addValue('event_id', $event)
        ->addValue('status_id', 1)
        ->addValue('role_id', $roles)
        ->addValue('fee_level', $feeLevels)
        ->execute()
        ->first()['id'];
    }

    // Top has two children; Bottom has two parents.
    foreach (['Top' => [], 'Middle' => ['Top'], 'Bottom' => ['Top', 'Middle']] as $name => $parents) {
      $this->groups[$name] = (int) Group::create(FALSE)
        ->addValue('name', "ce_list_$name")
        ->addValue('title', "CE list $name")
        ->addValue('parents', array_map(fn ($parent) => $this->groups[$parent], $parents))
        ->execute()
        ->first()['id'];
    }

    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('views.views_data')->clear();
  }

  /**
   * Each list field has Views handlers that match it item by item.
   */
  public function testListFields(): void {
    $viewsData = $this->container->get('views.views_data');
    foreach ([
      ['civicrm_contact', 'preferred_communication_method', 1, TRUE],
      ['civicrm_participant', 'role_id', 2, TRUE],
      ['civicrm_group', 'parents', 5, TRUE],
      ['civicrm_group', 'children', 5, TRUE],
      ['civicrm_participant', 'fee_level', 1, FALSE],
    ] as [$table, $column, $serialize, $options]) {
      $data = $viewsData->get($table)[$column] ?? [];
      $this->assertSame('civicrm_entity_list_field', $data['field']['id'] ?? NULL, "$table.$column display");
      $this->assertSame('civicrm_entity_in_operator', $data['filter']['id'] ?? NULL, "$table.$column filter");
      $this->assertTrue($data['filter']['multi'] ?? FALSE, "$table.$column filter is multi-valued");
      $this->assertSame($serialize, $data['filter']['serialize'] ?? NULL, "$table.$column filter's list form");
      $this->assertSame($options, isset($data['filter']['options callback']), "$table.$column filter's option list");
      $this->assertSame(!$options, !empty($data['filter']['free values']), "$table.$column filter's typed values");
      $this->assertSame('civicrm_entity_list', $data['argument']['id'] ?? NULL, "$table.$column contextual filter");
      $this->assertSame($serialize, $data['argument']['serialize'] ?? NULL, "$table.$column contextual filter's list form");
    }
    // Activity's assignee and target lists are not columns; they keep the
    // filter of their own.
    $this->assertSame('civicrm_entity_civicrm_activity_contact_record', $viewsData->get('civicrm_activity')['target_contact_id']['filter']['id']);
    $this->assertArrayNotHasKey('field', $viewsData->get('civicrm_activity')['target_contact_id']);

    $c = $this->contacts;
    $everyone = $this->ids('civicrm_contact');
    $method = fn (string $operator, array $values = []) => $this->filter('civicrm_contact', 'preferred_communication_method', $operator, $values);
    $this->assertSame([$c['Ada'], $c['Bea']], $this->ids('civicrm_contact', $method('in', [2])));
    $this->assertSame([$c['Ada']], $this->ids('civicrm_contact', $method('and', [1, 2])));
    $this->assertSame(array_values(array_diff($everyone, [$c['Ada']])), $this->ids('civicrm_contact', $method('not in', [1])));
    $this->assertSame([$c['Ada'], $c['Bea']], $this->ids('civicrm_contact', $method('not empty')));
    $this->assertSame([$c['Ada']], $this->ids('civicrm_contact', [], $this->argument('civicrm_contact', 'preferred_communication_method', TRUE), ['1,2']));

    $p = $this->participants;
    $role = fn (string $operator, array|string $values = []) => $this->filter('civicrm_participant', 'role_id', $operator, $values);
    $this->assertSame([$p['Ada'], $p['Bea']], $this->ids('civicrm_participant', $role('in', [2])), 'A trimmed list matches its first and last items.');
    $this->assertSame([$p['Ada']], $this->ids('civicrm_participant', $role('in', [1])));
    $this->assertSame([$p['Ada']], $this->ids('civicrm_participant', $role('and', [1, 2])));
    $this->assertSame([$p['Bea'], $p['Cy']], $this->ids('civicrm_participant', $role('not in', [1])));
    $this->assertSame([$p['Ada'], $p['Cy']], $this->ids('civicrm_participant', $role('or', [1, 3])), 'Saved by core\'s list filter.');
    $this->assertSame([$p['Ada'], $p['Bea']], $this->ids('civicrm_participant', [], $this->argument('civicrm_participant', 'role_id', TRUE), ['1+2']));
    $this->assertSame([$p['Cy']], $this->ids('civicrm_participant', [], $this->argument('civicrm_participant', 'role_id', FALSE, TRUE), ['2']));

    $fee = fn (string $operator, array|string $values = []) => $this->filter('civicrm_participant', 'fee_level', $operator, $values);
    $this->assertSame([$p['Ada']], $this->ids('civicrm_participant', $fee('in', ['VIP'])));
    $this->assertSame([$p['Ada'], $p['Bea']], $this->ids('civicrm_participant', $fee('=', 'Standard')), 'Saved by core\'s string filter.');
    $this->assertSame([$p['Cy']], $this->ids('civicrm_participant', $fee('empty')));
    $this->assertSame([$p['Ada'], $p['Bea'], $p['Cy']], $this->ids('civicrm_participant', $fee('in', [''])), 'An empty typed value filters nothing.');

    $g = $this->groups;
    $groups = $this->ids('civicrm_group');
    $parents = fn (string $operator, array $values = []) => $this->filter('civicrm_group', 'parents', $operator, $values);
    $children = fn (string $operator, array $values = []) => $this->filter('civicrm_group', 'children', $operator, $values);
    $this->assertSame([$g['Middle'], $g['Bottom']], $this->ids('civicrm_group', $parents('in', [$g['Top']])), 'A comma list matches its first item.');
    $this->assertSame([$g['Bottom']], $this->ids('civicrm_group', $parents('in', [$g['Middle']])), 'A comma list matches its last item.');
    $this->assertSame([$g['Bottom']], $this->ids('civicrm_group', $parents('and', [$g['Top'], $g['Middle']])));
    $this->assertSame(array_values(array_diff($groups, [$g['Middle'], $g['Bottom']])), $this->ids('civicrm_group', $parents('empty')));
    $this->assertSame([$g['Top'], $g['Middle']], $this->ids('civicrm_group', $children('in', [$g['Bottom']])));
    $this->assertSame([$g['Top']], $this->ids('civicrm_group', [], $this->argument('civicrm_group', 'children', FALSE), [(string) $g['Middle']]));

    $this->assertSame('Attendee, Volunteer', $this->renderListField('civicrm_participant', 'role_id', $p['Ada']));
    $this->assertSame('Standard, VIP', $this->renderListField('civicrm_participant', 'fee_level', $p['Ada']));
    $this->assertSame('Phone, Email', $this->renderListField('civicrm_contact', 'preferred_communication_method', $c['Ada']));
  }

  /**
   * Returns a filter on a list column.
   */
  private function filter(string $table, string $column, string $operator, array|string $values = []): array {
    return [
      $column => [
        'id' => $column,
        'table' => $table,
        'field' => $column,
        'operator' => $operator,
        'value' => is_array($values) ? array_combine($values, $values) : $values,
        'plugin_id' => 'civicrm_entity_in_operator',
      ],
    ];
  }

  /**
   * Returns a contextual filter on a list column.
   */
  private function argument(string $table, string $column, bool $break, bool $not = FALSE): array {
    return [
      $column => [
        'id' => $column,
        'table' => $table,
        'field' => $column,
        'default_action' => 'ignore',
        'break_phrase' => $break,
        'not' => $not,
        'plugin_id' => 'civicrm_entity_list',
      ],
    ];
  }

  /**
   * Runs an unsaved View and returns the IDs it lists, sorted.
   *
   * @return int[]
   *   The IDs.
   */
  private function ids(string $baseTable, array $filters = [], array $arguments = [], array $args = []): array {
    $view = $this->buildView($baseTable, ['filters' => $filters, 'arguments' => $arguments]);
    $view->setArguments($args);
    $view->setDisplay('default');
    $this->assertTrue($view->execute(), 'The View executes.');
    $ids = array_map(fn ($row) => (int) $row->id, $view->result);
    sort($ids);
    return $ids;
  }

  /**
   * Renders a list field of one entity.
   */
  private function renderListField(string $baseTable, string $column, int $id): string {
    $view = $this->buildView($baseTable, [
      'fields' => [
        $column => [
          'id' => $column,
          'table' => $baseTable,
          'field' => $column,
          'plugin_id' => 'civicrm_entity_list_field',
        ],
      ],
      'filters' => [
        'id' => [
          'id' => 'id',
          'table' => $baseTable,
          'field' => 'id',
          'operator' => '=',
          'value' => ['value' => $id],
          'plugin_id' => 'numeric',
        ],
      ],
    ]);
    $view->setDisplay('default');
    $this->assertTrue($view->execute(), 'The View executes.');
    $this->assertCount(1, $view->result);
    return $this->container->get('renderer')->executeInRenderContext(new RenderContext(), fn () => trim(strip_tags((string) $view->field[$column]->advancedRender($view->result[0]))));
  }

  /**
   * Builds an unsaved View with one default display.
   */
  private function buildView(string $baseTable, array $displayOptions): ViewExecutable {
    $view = View::create([
      'id' => 'ce_test_lists_' . substr(md5($baseTable . serialize($displayOptions)), 0, 8),
      'label' => 'Lists',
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

}
