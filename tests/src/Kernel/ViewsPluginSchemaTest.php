<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Drupal\Component\Plugin\PluginManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Render\Element\Radio;
use Drupal\Tests\user\Traits\UserCreationTrait;
use Drupal\views\Entity\View;
use Drupal\views\Plugin\views\HandlerBase;
use Drupal\views\ViewExecutable;
use Drupal\views\Views;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the module's Views plugins against their schema (punch list J35).
 *
 * Several plugins had options their schema did not describe, so the strict
 * schema check of a kernel test, and `drush config:inspect`, rejected any View
 * using them. Every plugin is saved here with the options the Views UI saves:
 * its defaults. The test also fails for a plugin it cannot reach, so a new
 * one is checked as well.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ViewsPluginSchemaTest extends CivicrmEntityTestBase {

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
   * The number of Views saved so far, for unique IDs.
   */
  private int $views = 0;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installConfig(['views']);
    $this->installEntitySchema('user');
    // Core list fields have Views handlers of their own in `api4_native`.
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->set('api_backend', 'api4_native')
      ->save();
    $this->enableCiviCase();
    // A custom field's handler is built only for whom its group is open
    // (punch list J10). Created after CiviCase is enabled: a user created
    // before it did not have the permission here afterwards.
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser(['view all contacts', 'access all custom data']));

    // The custom field handlers, filters and contextual filters.
    $groupId = CustomGroup::create(FALSE)
      ->addValue('name', 'CeViewsSchema')
      ->addValue('title', 'CE Views Schema')
      ->addValue('extends', 'Contact')
      ->execute()
      ->first()['id'];
    $shapes = [
      'nickname' => ['data_type' => 'String', 'html_type' => 'Text'],
      'joined' => ['data_type' => 'Date', 'html_type' => 'Select Date', 'date_format' => 'yy-mm-dd'],
      'mentor' => ['data_type' => 'ContactReference', 'html_type' => 'Autocomplete-Select'],
      'portrait' => ['data_type' => 'File', 'html_type' => 'File'],
    ];
    foreach ($shapes as $name => $values) {
      CustomField::create(FALSE)
        ->setValues(['custom_group_id' => $groupId, 'name' => $name, 'label' => ucfirst($name)] + $values)
        ->execute();
    }
    // Custom fields become base fields: the gateway's metadata cache and
    // Drupal's definitions both have to be dropped.
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('views.views_data')->clear();
  }

  /**
   * Every plugin saves with its defaults, as the Views UI saves it.
   */
  public function testEveryPluginSavesWithItsDefaults(): void {
    $failures = [];
    $saved = [];

    foreach ($this->handlerUses() as $type => $plugins) {
      foreach ($plugins as $id => [$table, $field, $base]) {
        try {
          $view = $this->newView($base);
          $handlerId = $view->addHandler('default', $type, $table, $field);
          $view->build();
          $handler = $view->display_handler->getHandler($type, $handlerId);
          if (!$handler) {
            $failures[] = "$type $id on $table.$field: not built on $base.";
            continue;
          }
          $view->setHandler('default', $type, $handlerId, $handler->options);
          $view->storage->save();
          $saved[] = "$type:$id";
        }
        catch (\Throwable $e) {
          $failures[] = "$type $id on $table.$field: " . $e->getMessage();
        }
      }
    }

    foreach ($this->displayPlugins() as $type => $ids) {
      foreach ($ids as $id) {
        try {
          $view = $this->newView('civicrm_contact');
          $plugin = $this->manager($type)->createInstance($id);
          $none = [];
          $plugin->init($view, $view->display_handler, $none);
          $displayOptions = &$view->storage->getDisplay('default')['display_options'];
          if ($type === 'access' || $type === 'query') {
            $displayOptions[$type] = ['type' => $id, 'options' => $plugin->options];
          }
          else {
            $displayOptions['arguments']['id'] = [
              'id' => 'id',
              'table' => 'civicrm_contact',
              'field' => 'id',
              'plugin_id' => 'numeric',
            ] + ($type === 'argument_default' ? [
              'default_action' => 'default',
              'default_argument_type' => $id,
              'default_argument_options' => $plugin->options,
            ] : [
              'specify_validation' => TRUE,
              'validate' => ['type' => $id, 'fail' => 'not found'],
              'validate_options' => $plugin->options,
            ]);
          }
          unset($displayOptions);
          $view->storage->save();
          $saved[] = "$type:$id";
        }
        catch (\Throwable $e) {
          $failures[] = "$type $id: " . $e->getMessage();
        }
      }
    }

    $this->assertSame([], $failures);
    $this->assertEqualsCanonicalizing($this->modulePlugins(), $saved, 'Every plugin of the module was saved.');
  }

  /**
   * Options keep their meaning through the schema's casting.
   *
   * The types that could change a value: a location type is an ID or
   * `default`, a domain list can hold `_current_`, and an activity contact's
   * record type is one ID or a list.
   */
  public function testOptionsKeepTheirMeaning(): void {
    $view = $this->newView('civicrm_contact');
    $relationships = [
      'reverse__civicrm_address__contact_id' => ['location_type' => 'default', 'is_primary' => 1],
      'reverse__civicrm_phone__contact_id' => ['location_type' => '0', 'phone_type' => '2'],
      'user' => ['domain_id' => ['_current_' => '_current_']],
      'reverse__civicrm_relationship__contact_id_a' => ['relationship_type' => [5 => '5'], 'relationship_state' => 1],
    ];
    foreach ($relationships as $field => $options) {
      $view->addHandler('default', 'relationship', 'civicrm_contact', $field, $options);
    }
    $view->storage->save();
    $saved = $this->loadDisplayOptions($view)['relationships'];
    $this->assertSame('default', $saved['reverse__civicrm_address__contact_id']['location_type']);
    $this->assertTrue($saved['reverse__civicrm_address__contact_id']['is_primary']);
    $this->assertSame('0', $saved['reverse__civicrm_phone__contact_id']['location_type']);
    $this->assertSame(2, $saved['reverse__civicrm_phone__contact_id']['phone_type']);
    $this->assertSame(['_current_' => '_current_'], $saved['user']['domain_id']);
    $this->assertSame([5 => '5'], $saved['reverse__civicrm_relationship__contact_id_a']['relationship_type']);
    $this->assertTrue($saved['reverse__civicrm_relationship__contact_id_a']['relationship_state']);

    $view = $this->newView('civicrm_activity');
    $one = ['record_type_id' => '2'];
    $two = ['record_type_id' => [2 => '2', 3 => '3']];
    $view->addHandler('default', 'relationship', 'civicrm_activity', 'contact', $one, 'one');
    $view->addHandler('default', 'relationship', 'civicrm_activity', 'contact', $two, 'two');
    $view->storage->save();
    $saved = $this->loadDisplayOptions($view)['relationships'];
    $this->assertSame('2', $saved['one']['record_type_id']);
    $this->assertSame([2 => '2', 3 => '3'], $saved['two']['record_type_id']);
  }

  /**
   * The location relationships' forms show what was saved (punch list J37).
   *
   * The location type was cast to an integer for its radios, so `default`
   * was shown as 0, "Any", and applying the form unchanged saved that.
   */
  public function testLocationFormsShowTheSavedType(): void {
    $view = $this->newView('civicrm_contact');
    $saved = [
      'address' => ['reverse__civicrm_address__contact_id', ['location_type' => 'default']],
      'email' => ['reverse__civicrm_email__contact_id', ['location_type' => '2']],
      'phone' => ['reverse__civicrm_phone__contact_id', ['location_type' => '0', 'phone_type' => 2]],
    ];
    foreach ($saved as $id => [$field, $options]) {
      $view->addHandler('default', 'relationship', 'civicrm_contact', $field, $options, $id);
    }
    $view->storage->save();
    $view = Views::getView($view->storage->id());
    $view->setDisplay('default');
    $view->build();

    foreach ($saved as $id => [, $options]) {
      $handler = $view->display_handler->getHandler('relationship', $id);
      $form = $this->container->get('form_builder')->getForm($this->optionsForm($handler));
      foreach ($options as $option => $value) {
        $checked = array_keys(array_filter(
          array_intersect_key($form[$option], $form[$option]['#options']),
          static fn(array $radio): bool => isset(Radio::preRenderRadio($radio)['#attributes']['checked']),
        ));
        $this->assertSame([(string) $value], array_map('strval', $checked), "$id: $option shows what was saved.");
      }

      $formState = new FormState();
      $this->container->get('form_builder')->submitForm($this->optionsForm($handler), $formState);
      $this->assertSame([], $formState->getErrors());
      foreach ($options as $option => $value) {
        $this->assertSame((string) $value, (string) $formState->getValue($option), "$id: applied unchanged, $option is kept.");
      }
    }
  }

  /**
   * The post-update casts Views saved before the plugins had a schema.
   */
  public function testPostUpdate(): void {
    [$table, $field] = $this->handlerUses()['field']['civicrm_entity_custom_field'];
    $view = $this->newView('civicrm_contact');
    $view->addHandler('default', 'field', $table, $field, [], 'custom');
    $view->addHandler('default', 'relationship', 'civicrm_contact', 'reverse__civicrm_phone__contact_id', [], 'phone');
    $view->storage->save();
    $name = $view->storage->getConfigDependencyName();
    $plain = $this->newView('civicrm_contact');
    $plain->storage->save();
    $plainName = $plain->storage->getConfigDependencyName();

    // Written as a View saved without the schema holds its options: as the
    // form sent them.
    $storage = $this->container->get('config.storage');
    $data = $storage->read($name);
    $options = &$data['display']['default']['display_options'];
    $options['fields']['custom'] += ['group_rows' => 1, 'delta_limit' => '0'];
    $options['relationships']['phone'] += ['phone_type' => '2', 'is_primary' => 0];
    unset($options);
    $storage->write($name, $data);
    $plainData = $storage->read($plainName);
    $plainData['display']['default']['position'] = '0';
    $storage->write($plainName, $plainData);
    $this->container->get('config.factory')->reset();

    $this->container->get('module_handler')->loadInclude('civicrm_entity', 'php', 'civicrm_entity.post_update');
    $this->assertSame(
      "Cast the CiviCRM Entity plugin options of: $name.",
      civicrm_entity_post_update_5005_cast_views_plugin_options(),
    );
    $options = $this->config($name)->get('display.default.display_options');
    $this->assertTrue($options['fields']['custom']['group_rows']);
    $this->assertSame(0, $options['fields']['custom']['delta_limit']);
    $this->assertSame(2, $options['relationships']['phone']['phone_type']);
    $this->assertFalse($options['relationships']['phone']['is_primary']);
    $this->assertSame('0', $this->config($plainName)->get('display.default.position'), 'A View without the plugins is left alone.');
    $this->assertNull(civicrm_entity_post_update_5005_cast_views_plugin_options());
  }

  /**
   * Finds where Views data uses each of the module's handlers.
   *
   * @return array<string, array<string, array{string, string, string}>>
   *   By handler type and plugin ID: the table, the field, and a base table
   *   to build the View on.
   */
  private function handlerUses(): array {
    $viewsData = $this->container->get('views.views_data');
    $all = $viewsData->getAll();
    $uses = [];
    foreach ($all as $table => $data) {
      foreach ($data as $field => $info) {
        if ($field === 'table' || !is_array($info)) {
          continue;
        }
        foreach (['field', 'filter', 'sort', 'argument', 'relationship'] as $type) {
          $id = $info[$type]['id'] ?? NULL;
          if (!$id || isset($uses[$type][$id]) || !$this->isModulePlugin($type, $id)) {
            continue;
          }
          $base = isset($data['table']['base']) ? $table : NULL;
          foreach (array_keys($data['table']['join'] ?? []) as $joined) {
            $base ??= isset($all[$joined]['table']['base']) ? $joined : NULL;
          }
          if ($base) {
            $uses[$type][$id] = [$table, $field, $base];
          }
        }
      }
    }
    return $uses;
  }

  /**
   * The module's plugins of the types a display holds.
   *
   * @return array<string, string[]>
   *   Plugin IDs by plugin type.
   */
  private function displayPlugins(): array {
    $plugins = [];
    foreach (['access', 'query', 'argument_default', 'argument_validator'] as $type) {
      foreach ($this->manager($type)->getDefinitions() as $id => $definition) {
        if ($this->isModulePlugin($type, $id)) {
          $plugins[$type][] = $id;
        }
      }
    }
    return $plugins;
  }

  /**
   * Lists every Views plugin of the module that a View stores options for.
   *
   * @return string[]
   *   As type:id.
   */
  private function modulePlugins(): array {
    $plugins = [];
    foreach (['field', 'filter', 'sort', 'argument', 'relationship'] as $type) {
      foreach (array_keys($this->manager($type)->getDefinitions()) as $id) {
        if ($this->isModulePlugin($type, $id)) {
          $plugins[] = "$type:$id";
        }
      }
    }
    foreach ($this->displayPlugins() as $type => $ids) {
      foreach ($ids as $id) {
        $plugins[] = "$type:$id";
      }
    }
    return $plugins;
  }

  /**
   * Whether a Views plugin is the module's.
   *
   * The contact validator is core's entity validator, altered to the module's
   * class.
   */
  private function isModulePlugin(string $type, string $id): bool {
    $definition = $this->manager($type)->getDefinition($id, FALSE);
    return $definition && (($definition['provider'] ?? '') === 'civicrm_entity'
      || str_starts_with($definition['class'] ?? '', 'Drupal\civicrm_entity\\'));
  }

  /**
   * Returns the plugin manager of a Views plugin or handler type.
   */
  private function manager(string $type): PluginManagerInterface {
    return $this->container->get('views.plugin_managers')->get($type);
  }

  /**
   * Creates an unsaved View with a default display.
   */
  private function newView(string $baseTable): ViewExecutable {
    $storage = View::create([
      'id' => 'ce_schema_' . ++$this->views,
      'label' => 'CE schema',
      'base_table' => $baseTable,
    ]);
    $view = Views::executableFactory()->get($storage);
    $view->setDisplay('default');
    return $view;
  }

  /**
   * A form of a handler's options, as the Views UI builds them.
   */
  private function optionsForm(HandlerBase $handler): FormInterface {
    return new class($handler) extends FormBase {

      /**
       * Holds the handler whose options the form shows.
       */
      public function __construct(protected readonly HandlerBase $handler) {}

      /**
       * {@inheritdoc}
       */
      public function getFormId(): string {
        return 'civicrm_entity_test_handler_options';
      }

      /**
       * {@inheritdoc}
       */
      public function buildForm(array $form, FormStateInterface $form_state): array {
        $this->handler->buildOptionsForm($form, $form_state);
        return $form;
      }

      /**
       * {@inheritdoc}
       */
      public function submitForm(array &$form, FormStateInterface $form_state): void {}

    };
  }

  /**
   * Reads a saved View's default display options from its configuration.
   */
  private function loadDisplayOptions(ViewExecutable $view): array {
    return $this->config($view->storage->getConfigDependencyName())->get('display.default.display_options');
  }

}
