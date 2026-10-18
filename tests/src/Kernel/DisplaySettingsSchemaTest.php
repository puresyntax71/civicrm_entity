<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityFormMode;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the settings of the module's widget and formatters (punch list J34).
 *
 * A long text field put CiviCRM's row count beside its widget's settings,
 * where no widget read it and no configuration schema allowed it, and neither
 * the text area widget nor the two formatters with settings had a schema for
 * them. The strict schema check of a kernel test rejected any form display
 * built from the field defaults.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class DisplaySettingsSchemaTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The custom fields on activities, by name.
   *
   * @var array<string, string>
   */
  private array $fields = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->set('enabled_entity_types', ['civicrm_activity', 'civicrm_contact'])
      ->save();
    $groupId = CustomGroup::create(FALSE)
      ->addValue('name', 'CeDisplays')
      ->addValue('title', 'CE Displays')
      ->addValue('extends', 'Activity')
      ->execute()
      ->first()['id'];
    $shapes = [
      'notes' => ['data_type' => 'Memo', 'html_type' => 'TextArea', 'note_rows' => 3],
      'colours' => [
        'data_type' => 'String',
        'html_type' => 'CheckBox',
        'option_values' => ['r' => 'Red', 'b' => 'Blue'],
      ],
      'buddy' => ['data_type' => 'ContactReference', 'html_type' => 'Autocomplete-Select'],
    ];
    foreach ($shapes as $name => $values) {
      $id = CustomField::create(FALSE)
        ->setValues(['custom_group_id' => $groupId, 'name' => $name, 'label' => ucfirst($name)] + $values)
        ->execute()
        ->first()['id'];
      $this->fields[$name] = 'custom_' . $id;
    }
  }

  /**
   * A form display built from the defaults carries CiviCRM's row counts.
   */
  #[DataProvider('modeProvider')]
  public function testDefaultFormDisplay(string $mode): void {
    $this->switchMode($mode);
    // Saving checks the defaults against the schema.
    $this->createDisplay(EntityFormDisplay::class)->save();
    $display = EntityFormDisplay::load('civicrm_activity.civicrm_activity.default');

    $details = $display->getComponent('details');
    $this->assertSame('civicrm_entity_textarea', $details['type']);
    $this->assertArrayNotHasKey('rows', $details);
    $this->assertSame(8, $details['settings']['rows']);

    $notes = $display->getComponent($this->fields['notes']);
    $this->assertSame('string_textarea', $notes['type']);
    // API3, which describes the fields in `auto` too, reports no row count for
    // a custom field.
    $this->assertSame($mode === 'api4_native' ? 3 : 5, $notes['settings']['rows']);
  }

  /**
   * The formatters' settings are saved, and checked against the schema.
   */
  public function testFormatterSettings(): void {
    $this->switchMode('api4_native');
    $this->createDisplay(EntityViewDisplay::class)
      ->setComponent($this->fields['colours'], [
        'type' => 'civicrm_entity_custom_multi_value',
        'settings' => ['separator' => ' | '],
      ])
      ->setComponent($this->fields['buddy'], [
        'type' => 'civicrm_entity_contact_reference',
        'settings' => ['link' => FALSE],
      ])
      ->save();
    $display = EntityViewDisplay::load('civicrm_activity.civicrm_activity.default');

    $this->assertSame(' | ', $display->getComponent($this->fields['colours'])['settings']['separator']);
    $this->assertFalse($display->getComponent($this->fields['buddy'])['settings']['link']);
  }

  /**
   * The post-update fixes text area settings as 4.0.x saved them.
   */
  public function testPostUpdate(): void {
    $this->switchMode('api4_native');
    EntityFormMode::create([
      'id' => 'civicrm_activity.edit',
      'label' => 'Edit',
      'targetEntityType' => 'civicrm_activity',
    ])->save();
    $this->createDisplay(EntityFormDisplay::class)->save();
    $this->createDisplay(EntityFormDisplay::class, 'edit')->save();
    $default = 'core.entity_form_display.civicrm_activity.civicrm_activity.default';
    $edit = 'core.entity_form_display.civicrm_activity.civicrm_activity.edit';
    $untouched = $this->config($edit)->getRawData();
    // Written past the schema check a save would make. The default display
    // holds the row count beside the widget settings; both hold the widget's
    // own as a string, as a display saved before it had a schema does.
    $storage = $this->container->get('config.storage');
    foreach ([$default, $edit] as $name) {
      $data = $storage->read($name);
      $data['content']['details']['settings']['rows'] = '5';
      if ($name === $default) {
        $data['content']['details']['rows'] = 8;
        $data['content'][$this->fields['notes']]['rows'] = 3;
      }
      $storage->write($name, $data);
      $this->container->get('config.factory')->reset($name);
    }

    $this->container->get('module_handler')->loadInclude('civicrm_entity', 'php', 'civicrm_entity.post_update');
    $this->assertSame(
      "Updated the text area settings of: $default, $edit.",
      civicrm_entity_post_update_5004_text_area_widget_settings(),
    );
    $content = $this->config($default)->get('content');
    $this->assertArrayNotHasKey('rows', $content['details']);
    $this->assertArrayNotHasKey('rows', $content[$this->fields['notes']]);
    $this->assertSame(5, $content['details']['settings']['rows'], 'The saved row count is kept, as an integer.');
    $this->assertSame(3, $content[$this->fields['notes']]['settings']['rows']);
    $untouched['content']['details']['settings']['rows'] = 5;
    $this->assertSame($untouched, $this->config($edit)->getRawData());
    $this->assertNull(civicrm_entity_post_update_5004_text_area_widget_settings());
  }

  /**
   * The API backend modes.
   */
  public static function modeProvider(): array {
    return [
      'api3' => ['api3'],
      'api4_native' => ['api4_native'],
      'auto' => ['auto'],
    ];
  }

  /**
   * Creates a new activity display, which starts from the field defaults.
   *
   * @param class-string<\Drupal\Core\Entity\Display\EntityDisplayInterface> $class
   *   The display class.
   * @param string $mode
   *   The display's mode.
   */
  private function createDisplay(string $class, string $mode = 'default'): EntityFormDisplay|EntityViewDisplay {
    return $class::create([
      'targetEntityType' => 'civicrm_activity',
      'bundle' => 'civicrm_activity',
      'mode' => $mode,
      'status' => TRUE,
    ]);
  }

  /**
   * Switches the API backend and drops what the old one cached.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity.memory_cache')->deleteAll();
  }

}
