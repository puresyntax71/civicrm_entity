<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\Country;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Civi\Api4\StateProvince;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests what an unconfigured record type shows and offers (punch list J3).
 *
 * A record type is an entity type of its own, so until a site builder
 * configures it, its page and its form are built from its base fields'
 * display options. References, Money and Float fields had none, so neither
 * showed them, and a required reference could not be entered; a boolean had
 * no formatter; strings and integers hid their labels; Radio and CheckBox
 * fields got a select; and the record list showed stored values, such as an
 * option's ID.
 *
 * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::applyRecordDisplayOptions()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordDisplayTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type under test.
   */
  private const string TYPE = 'civicrm_cv_cetestterms';

  /**
   * The formatter and widget each field of the group gets.
   *
   * In CiviCRM's order: the record list shows the first three.
   */
  private const array EXPECTED = [
    'level' => ['list_default', 'options_select'],
    'member' => ['entity_reference_label', 'entity_reference_autocomplete'],
    'stipend' => ['number_decimal', 'number'],
    'endorsers' => ['entity_reference_label', 'entity_reference_autocomplete'],
    'activity' => ['entity_reference_label', 'entity_reference_autocomplete'],
    'gpa' => ['number_decimal', 'number'],
    'active' => ['boolean', 'options_buttons'],
    'country' => ['list_default', 'options_select'],
    'state' => ['list_default', 'options_select'],
    'title' => ['string', 'string_textfield'],
    'tier' => ['list_default', 'options_buttons'],
    'honors' => ['list_default', 'options_buttons'],
    'verified' => ['boolean', 'boolean_checkbox'],
  ];

  /**
   * The group's fields as `custom_N`, keyed by CiviCRM name.
   *
   * @var array<string, string>
   */
  private array $fields = [];

  /**
   * The single-record group's fields on the parent, keyed by CiviCRM name.
   *
   * @var array<string, string>
   */
  private array $parentFields = [];

  /**
   * Contact IDs: the parent, two members and an endorser.
   *
   * @var array<string, int>
   */
  private array $contacts = [];

  /**
   * Activity IDs, keyed by subject.
   *
   * @var array<string, int>
   */
  private array $activities = [];

  /**
   * Country and state IDs: Canada, Ontario, the United States, California.
   *
   * @var array<string, int>
   */
  private array $places = [];

  /**
   * The record under test.
   */
  private int $recordId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->set('enabled_entity_types', ['civicrm_contact', 'civicrm_activity'])
      ->set('enable_links_per_type', [])
      ->save();

    foreach (['parent' => 'Parent', 'alpha' => 'Alpha', 'bravo' => 'Bravo', 'charlie' => 'Charlie'] as $key => $first) {
      $this->contacts[$key] = (int) Contact::create(FALSE)
        ->addValue('contact_type', 'Individual')
        ->addValue('first_name', $first)
        ->addValue('last_name', 'Termholder')
        ->execute()
        ->first()['id'];
    }
    foreach (['Kickoff meeting', 'Annual review'] as $subject) {
      $this->activities[$subject] = (int) Activity::create(FALSE)
        ->addValue('activity_type_id:name', 'Meeting')
        ->addValue('subject', $subject)
        ->addValue('source_contact_id', $this->contacts['parent'])
        ->execute()
        ->first()['id'];
    }
    foreach (['CA' => 'canada', 'US' => 'us'] as $iso => $key) {
      $this->places[$key] = (int) Country::get(FALSE)->addWhere('iso_code', '=', $iso)->execute()->first()['id'];
    }
    foreach (['ON' => ['canada', 'ontario'], 'CA' => ['us', 'california']] as $abbreviation => [$country, $key]) {
      $this->places[$key] = (int) StateProvince::get(FALSE)
        ->addWhere('abbreviation', '=', $abbreviation)
        ->addWhere('country_id', '=', $this->places[$country])
        ->execute()
        ->first()['id'];
    }

    $groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestTerms')
      ->addValue('title', 'CE Test Terms')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first()['id'];
    $definitions = [
      'level' => ['data_type' => 'Int', 'html_type' => 'Select', 'option_values' => [1 => 'Bronze', 2 => 'Silver']],
      'member' => ['data_type' => 'ContactReference', 'html_type' => 'Autocomplete-Select', 'is_required' => TRUE],
      'stipend' => ['data_type' => 'Money', 'html_type' => 'Text'],
      'endorsers' => ['data_type' => 'ContactReference', 'html_type' => 'Autocomplete-Select', 'serialize' => 1],
      'activity' => ['data_type' => 'EntityReference', 'html_type' => 'Autocomplete-Select', 'fk_entity' => 'Activity'],
      'gpa' => ['data_type' => 'Float', 'html_type' => 'Text'],
      'active' => ['data_type' => 'Boolean', 'html_type' => 'Radio'],
      'country' => ['data_type' => 'Country', 'html_type' => 'Select'],
      'state' => ['data_type' => 'StateProvince', 'html_type' => 'Select'],
      'title' => ['data_type' => 'String', 'html_type' => 'Text'],
      'tier' => [
        'data_type' => 'String',
        'html_type' => 'Radio',
        'option_values' => ['gold' => 'Gold', 'silver' => 'Silver'],
      ],
      'honors' => [
        'data_type' => 'String',
        'html_type' => 'CheckBox',
        'serialize' => 1,
        'option_values' => ['cum' => 'Cum Laude', 'magna' => 'Magna Cum Laude', 'summa' => 'Summa Cum Laude'],
      ],
      'verified' => ['data_type' => 'Boolean', 'html_type' => 'Toggle'],
    ];
    foreach ($definitions as $name => $values) {
      $this->fields[$name] = $this->createField($groupId, $name, $values);
    }

    // The same kinds of field on the parent, in a single-record group.
    $profileId = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestProfile')
      ->addValue('title', 'CE Test Profile')
      ->addValue('extends', 'Individual')
      ->execute()
      ->first()['id'];
    $parentDefinitions = [
      'fee' => $definitions['stipend'],
      'referee' => ['data_type' => 'ContactReference', 'html_type' => 'Autocomplete-Select'],
      'flag' => $definitions['active'],
      'nickname' => $definitions['title'],
    ];
    foreach ($parentDefinitions as $name => $values) {
      $this->parentFields[$name] = $this->createField($profileId, $name, $values);
    }

    $this->recordId = (int) CustomValue::create('CeTestTerms', FALSE)
      ->setValues([
        'entity_id' => $this->contacts['parent'],
        'level' => 2,
        'member' => $this->contacts['alpha'],
        'stipend' => '1234.5',
        'endorsers' => [$this->contacts['bravo'], $this->contacts['charlie']],
        'activity' => $this->activities['Kickoff meeting'],
        'gpa' => 3.5,
        'active' => TRUE,
        'country' => $this->places['canada'],
        'state' => $this->places['ontario'],
        'title' => 'Treasurer',
        'tier' => 'gold',
        'honors' => ['cum', 'summa'],
        'verified' => TRUE,
      ])
      ->execute()
      ->first()['id'];

    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser([
      'view all contacts',
      'edit all contacts',
      'access all custom data',
      'view all activities',
    ]));
  }

  /**
   * Each field gets a formatter and a widget; the parent's fields do not.
   */
  #[DataProvider('modeProvider')]
  public function testDefaultDisplays(string $mode): void {
    $this->switchMode($mode);
    $repository = $this->container->get('entity_display.repository');
    $view = $repository->getViewDisplay(self::TYPE, self::TYPE);
    $form = $repository->getFormDisplay(self::TYPE, self::TYPE);
    $this->assertTrue($view->isNew() && $form->isNew(), 'Nothing is saved: these are the defaults.');

    foreach (self::EXPECTED as $name => [$formatter, $widget]) {
      $this->assertSame($formatter, $view->getComponent($this->fields[$name])['type'] ?? NULL, "$name formatter");
      $this->assertSame('above', $view->getComponent($this->fields[$name])['label'] ?? NULL, "$name label");
      $this->assertSame($widget, $form->getComponent($this->fields[$name])['type'] ?? NULL, "$name widget");
    }
    $active = $this->container->get('entity_field.manager')->getBaseFieldDefinitions(self::TYPE)[$this->fields['active']];
    $this->assertSame('Yes', (string) $active->getSetting('on_label'));
    $this->assertSame('No', (string) $active->getSetting('off_label'));

    // A parent type's fields keep 4.0.x's options: new ones would add them to
    // every display saved without them.
    $view = $repository->getViewDisplay('civicrm_contact', 'civicrm_contact');
    $form = $repository->getFormDisplay('civicrm_contact', 'civicrm_contact');
    foreach (['fee', 'referee', 'flag'] as $name) {
      $this->assertNull($view->getComponent($this->parentFields[$name]), "parent $name formatter");
    }
    foreach (['fee', 'referee'] as $name) {
      $this->assertNull($form->getComponent($this->parentFields[$name]), "parent $name widget");
    }
    // A Boolean Radio field gets radios on every type (punch list J38).
    $this->assertSame('options_buttons', $form->getComponent($this->parentFields['flag'])['type'] ?? NULL, 'parent flag widget');
    $this->assertSame('hidden', $view->getComponent($this->parentFields['nickname'])['label'] ?? NULL, 'parent nickname label');
    $flag = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('civicrm_contact')[$this->parentFields['flag']];
    $this->assertSame('On', (string) $flag->getSetting('on_label'));
  }

  /**
   * The record's page shows each value as CiviCRM does; so does its list.
   */
  #[DataProvider('modeProvider')]
  public function testRecordShowsValues(string $mode): void {
    $this->switchMode($mode);
    $record = $this->loadRecord();
    $build = EntityViewDisplay::collectRenderDisplay($record, 'full')->build($record);
    $expected = [
      'level' => ['Silver'],
      'member' => ['Alpha Termholder'],
      'stipend' => ['1234.50'],
      'endorsers' => ['Bravo Termholder', 'Charlie Termholder'],
      'activity' => ['Kickoff meeting'],
      'gpa' => ['3.50'],
      'active' => ['Yes'],
      'country' => ['Canada'],
      'state' => ['Ontario'],
      'title' => ['Treasurer'],
      'tier' => ['Gold'],
      'honors' => ['Cum Laude', 'Summa Cum Laude'],
      'verified' => ['Yes'],
    ];
    foreach ($expected as $name => $texts) {
      $this->assertArrayHasKey($this->fields[$name], $build, "$name is shown");
      $html = $this->renderText($build[$this->fields[$name]]);
      $this->assertStringStartsWith(ucfirst($name) . ' ', $html, "$name shows its label");
      foreach ($texts as $text) {
        $this->assertStringContainsString($text, $html, $name);
      }
    }
    $this->assertStringContainsString('/civicrm-contact/' . $this->contacts['alpha'], (string) $this->container->get('renderer')->renderInIsolation($build[$this->fields['member']]), 'The member links to the contact.');

    $builder = $this->container->get('entity_type.manager')->getListBuilder(self::TYPE);
    $row = $builder->buildRow($record);
    foreach (array_slice($expected, 0, 3) as $name => $texts) {
      $cell = $row[$this->fields[$name]];
      $this->assertSame($texts[0], is_array($cell) ? $this->renderText($cell['data']) : (string) $cell, "list: $name");
    }
  }

  /**
   * The edit form holds each value, saves it unchanged, and saves edits.
   */
  #[DataProvider('modeProvider')]
  public function testFormSavesValues(string $mode): void {
    $this->switchMode($mode);
    $form = $this->container->get('entity.form_builder')->getForm($this->loadRecord(), 'edit');
    $reference = static function (array $element): ?int {
      $default = $element['target_id']['#default_value'] ?? NULL;
      $default = is_array($default) ? reset($default) : $default;
      return $default instanceof EntityInterface ? (int) $default->id() : NULL;
    };
    foreach (self::EXPECTED as $name => $_) {
      $this->assertArrayHasKey('widget', $form[$this->fields[$name]] ?? [], "$name has a widget");
    }
    $this->assertSame($this->contacts['alpha'], $reference($form[$this->fields['member']]['widget'][0]));
    $this->assertTrue($form[$this->fields['member']]['widget'][0]['target_id']['#required']);
    $this->assertSame($this->contacts['bravo'], $reference($form[$this->fields['endorsers']]['widget'][0]));
    $this->assertSame($this->contacts['charlie'], $reference($form[$this->fields['endorsers']]['widget'][1]));
    $this->assertSame($this->activities['Kickoff meeting'], $reference($form[$this->fields['activity']]['widget'][0]));
    $this->assertEquals(1234.5, $form[$this->fields['stipend']]['widget'][0]['value']['#default_value']);
    $this->assertEquals(3.5, $form[$this->fields['gpa']]['widget'][0]['value']['#default_value']);
    $this->assertSame('radios', $form[$this->fields['active']]['widget']['#type']);
    $this->assertEquals(1, $form[$this->fields['active']]['widget']['#default_value']);
    $this->assertArrayHasKey('_none', $form[$this->fields['active']]['widget']['#options'], 'An optional boolean offers N/A.');
    $this->assertSame('radios', $form[$this->fields['tier']]['widget']['#type']);
    $this->assertSame('gold', $form[$this->fields['tier']]['widget']['#default_value']);
    $this->assertSame('checkboxes', $form[$this->fields['honors']]['widget']['#type']);
    $this->assertEqualsCanonicalizing(['cum', 'summa'], $form[$this->fields['honors']]['widget']['#default_value']);
    $this->assertSame('checkbox', $form[$this->fields['verified']]['widget']['value']['#type']);

    $before = $this->storedRecord();
    $state = $this->submit([]);
    $this->assertSame([], $state->getErrors(), 'An unchanged form saves.');
    $this->assertSame($before, $this->storedRecord(), 'An unchanged save changes nothing.');

    $state = $this->submit([$this->fields['member'] => [['target_id' => '']]]);
    $this->assertArrayHasKey($this->fields['member'] . '][0][target_id', $state->getErrors(), 'The member is required.');
    $this->assertSame($before, $this->storedRecord());

    $state = $this->submit([
      $this->fields['level'] => '1',
      $this->fields['member'] => [['target_id' => $this->autocompleteInput('civicrm_contact', $this->contacts['bravo'])]],
      $this->fields['stipend'] => [['value' => '99.95']],
      $this->fields['endorsers'] => [
        ['target_id' => $this->autocompleteInput('civicrm_contact', $this->contacts['alpha'])],
        ['target_id' => ''],
      ],
      $this->fields['activity'] => [['target_id' => $this->autocompleteInput('civicrm_activity', $this->activities['Annual review'])]],
      $this->fields['gpa'] => [['value' => '2.25']],
      $this->fields['active'] => '0',
      $this->fields['country'] => (string) $this->places['us'],
      $this->fields['state'] => (string) $this->places['california'],
      $this->fields['tier'] => 'silver',
      $this->fields['honors'] => ['magna' => 'magna'],
      // An unchecked box submits nothing; 0 would be read as checked.
      $this->fields['verified'] => ['value' => NULL],
    ]);
    $this->assertSame([], $state->getErrors());
    $this->assertSame([
      'level' => 1,
      'member' => $this->contacts['bravo'],
      'stipend' => 99.95,
      'endorsers' => [$this->contacts['alpha']],
      'activity' => $this->activities['Annual review'],
      'gpa' => 2.25,
      'active' => FALSE,
      'country' => $this->places['us'],
      'state' => $this->places['california'],
      'title' => 'Treasurer',
      'tier' => 'silver',
      'honors' => ['magna'],
      'verified' => FALSE,
    ], $this->storedRecord());
  }

  /**
   * A Boolean Radio field left empty stays empty when the form is saved.
   *
   * Its radios offer N/A. A checkbox could only send No, so every save of a
   * record stored No over an empty value.
   */
  #[DataProvider('modeProvider')]
  public function testEmptyBooleanRadioStaysEmpty(string $mode): void {
    CustomValue::update('CeTestTerms', FALSE)->addWhere('id', '=', $this->recordId)->addValue('active', NULL)->execute();
    $this->switchMode($mode);
    $form = $this->container->get('entity.form_builder')->getForm($this->loadRecord(), 'edit');
    $this->assertNull($form[$this->fields['active']]['widget']['#default_value']);

    // What a browser sends with N/A chosen.
    $state = $this->submit([$this->fields['active'] => '_none']);
    $this->assertSame([], $state->getErrors());
    $this->assertNull($this->storedRecord()['active']);
  }

  /**
   * Provides the modes that have record types.
   */
  public static function modeProvider(): array {
    return [
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * Selects a backend mode and forgets the definitions the last one built.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Creates a field of a custom group, returning its name as `custom_N`.
   */
  private function createField(int $groupId, string $name, array $values): string {
    return 'custom_' . CustomField::create(FALSE)
      ->setValues($values + [
        'custom_group_id' => $groupId,
        'name' => $name,
        'label' => ucfirst($name),
      ])
      ->execute()
      ->first()['id'];
  }

  /**
   * Loads the record under test afresh.
   */
  private function loadRecord(): EntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage(self::TYPE);
    $storage->resetCache();
    return $storage->load($this->recordId);
  }

  /**
   * The record as CiviCRM holds it, typed for comparison.
   */
  private function storedRecord(): array {
    $record = CustomValue::get('CeTestTerms', FALSE)
      ->addWhere('id', '=', $this->recordId)
      ->execute()
      ->first();
    return [
      'level' => (int) $record['level'],
      'member' => (int) $record['member'],
      'stipend' => (float) $record['stipend'],
      'endorsers' => array_map('intval', (array) $record['endorsers']),
      'activity' => (int) $record['activity'],
      'gpa' => (float) $record['gpa'],
      'active' => isset($record['active']) ? (bool) $record['active'] : NULL,
      'country' => (int) $record['country'],
      'state' => (int) $record['state'],
      'title' => $record['title'],
      'tier' => $record['tier'],
      'honors' => array_values((array) $record['honors']),
      'verified' => (bool) $record['verified'],
    ];
  }

  /**
   * An entity as typed into its autocomplete: label and ID.
   */
  private function autocompleteInput(string $entityTypeId, int $id): string {
    $entity = $this->container->get('entity_type.manager')->getStorage($entityTypeId)->load($id);
    return sprintf('%s (%d)', $entity->label(), $id);
  }

  /**
   * Submits the record's edit form programmatically.
   *
   * A value left out keeps the form's default, as a browser would send it.
   */
  private function submit(array $values): FormStateInterface {
    $form_object = $this->container->get('entity_type.manager')->getFormObject(self::TYPE, 'edit');
    $form_object->setEntity($this->loadRecord());
    $form_state = (new FormState())->setValues($values + ['op' => 'Save']);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    return $form_state;
  }

  /**
   * Renders an element and returns its text.
   */
  private function renderText(array $element): string {
    return trim(preg_replace('/\s+/', ' ', strip_tags((string) $this->container->get('renderer')->renderInIsolation($element))));
  }

}
