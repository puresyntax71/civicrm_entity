<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormState;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a form keeps an empty Boolean Radio field empty (punch list J38).
 *
 * CiviCRM shows a Boolean Radio custom field as Yes/No radios that can be
 * cleared, so an empty value stays empty. Its Drupal widget was a checkbox,
 * which submits 0 unticked: saving a form unchanged stored No over every
 * empty value, and added a row to the group's table for an entity with none.
 * The default widget is radios with N/A now, and a display saved with the
 * checkbox submits nothing for an unticked box over an empty value. A Toggle
 * keeps the checkbox's 0, as CiviCRM's own advcheckbox submits 0.
 *
 * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::getBaseFieldDefinition()
 * @see \Drupal\civicrm_entity\Hook\FieldWidgetHooks::booleanCheckboxFormAlter()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class BooleanRadioEmptyTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The Boolean Radio field, alone in its group, as `custom_N`.
   */
  private string $consent;

  /**
   * The Boolean Toggle field, alone in its group, as `custom_N`.
   */
  private string $subscribed;

  /**
   * The groups' tables, keyed by field name.
   *
   * @var array<string, string>
   */
  private array $tables = [];

  /**
   * Contacts: none holding a value, one holding Yes, one holding No.
   *
   * @var array<string, int>
   */
  private array $contacts = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    // The contact form's date widgets need the date formats.
    $this->installConfig(['system']);
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();

    foreach (['consent' => 'Radio', 'subscribed' => 'Toggle'] as $name => $htmlType) {
      $group = CustomGroup::create(FALSE)
        ->addValue('name', 'CeTest' . ucfirst($name))
        ->addValue('title', 'CE Test ' . ucfirst($name))
        ->addValue('extends', 'Individual')
        ->execute()
        ->first();
      $this->tables[$name] = $group['table_name'];
      $this->{$name} = 'custom_' . CustomField::create(FALSE)
        ->setValues([
          'custom_group_id' => $group['id'],
          'name' => $name,
          'label' => ucfirst($name),
          'data_type' => 'Boolean',
          'html_type' => $htmlType,
        ])
        ->execute()
        ->first()['id'];
    }
    foreach (['none' => NULL, 'yes' => TRUE, 'no' => FALSE] as $key => $consent) {
      $create = Contact::create(FALSE)
        ->addValue('contact_type', 'Individual')
        ->addValue('first_name', ucfirst($key))
        ->addValue('last_name', 'Consenter');
      if ($consent !== NULL) {
        $create->addValue('CeTestConsent.consent', $consent);
      }
      $this->contacts[$key] = (int) $create->execute()->first()['id'];
    }

    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser(['view all contacts', 'edit all contacts', 'access all custom data']));
  }

  /**
   * A Boolean Radio field gets radios; a Toggle and a core boolean, a box.
   */
  #[DataProvider('modeProvider')]
  public function testDefaultWidgets(string $mode): void {
    $this->switchMode($mode);
    $display = EntityFormDisplay::collectRenderDisplay($this->loadContact('none'), 'default');
    $this->assertTrue($display->isNew(), 'Nothing is saved: these are the defaults.');
    $this->assertSame('options_buttons', $display->getComponent($this->consent)['type'] ?? NULL);
    $this->assertSame('boolean_checkbox', $display->getComponent($this->subscribed)['type'] ?? NULL);
    $this->assertSame('boolean_checkbox', $display->getComponent('is_deceased')['type'] ?? NULL);

    $form = $this->container->get('entity.form_builder')->getForm($this->loadContact('none'), 'default');
    $this->assertSame('radios', $form[$this->consent]['widget']['#type']);
    $this->assertArrayHasKey('_none', $form[$this->consent]['widget']['#options'], 'An optional field offers N/A.');
    $this->assertNull($form[$this->consent]['widget']['#default_value']);
  }

  /**
   * Through the default form's radios: unchanged, empty stays empty.
   */
  #[DataProvider('modeProvider')]
  public function testRadiosKeepEmpty(string $mode): void {
    $this->switchMode($mode);
    // What a browser sends with N/A chosen.
    $this->submit('none', [$this->consent => '_none']);
    $this->assertSame([], $this->rows('consent', 'none'), 'No row is added for the empty Radio field.');
    $this->assertSame([0], $this->rows('subscribed', 'none'), 'The Toggle stores 0, as CiviCRM does.');

    $this->submit('none', [$this->consent => '1']);
    $this->assertSame([1], $this->rows('consent', 'none'));
    $this->submit('no', []);
    $this->assertSame([0], $this->rows('consent', 'no'), 'An unchanged No stays No.');
  }

  /**
   * Through a display saved with the checkbox: unticked, empty stays empty.
   *
   * As a site that configured the form on 4.0.x has it.
   */
  #[DataProvider('modeProvider')]
  public function testSavedCheckboxKeepsEmpty(string $mode): void {
    $this->switchMode($mode);
    EntityFormDisplay::collectRenderDisplay($this->loadContact('none'), 'default')
      ->setComponent($this->consent, ['type' => 'boolean_checkbox', 'settings' => ['display_label' => TRUE]])
      ->save();
    $form = $this->container->get('entity.form_builder')->getForm($this->loadContact('none'), 'default');
    $this->assertSame('checkbox', $form[$this->consent]['widget']['value']['#type']);

    $this->submit('none', []);
    $this->assertSame([], $this->rows('consent', 'none'), 'An unticked box adds no row.');

    // An unticked box submits nothing; 0 would be read as ticked.
    $this->submit('yes', [$this->consent => ['value' => NULL]]);
    $this->assertSame([0], $this->rows('consent', 'yes'), 'A stored Yes can still be unticked to No.');
    $this->submit('no', []);
    $this->assertSame([0], $this->rows('consent', 'no'), 'An unchanged No stays No.');
    $this->submit('none', [$this->consent => ['value' => 1]]);
    $this->assertSame([1], $this->rows('consent', 'none'), 'An empty value can be ticked.');
  }

  /**
   * Provides the backend modes.
   */
  public static function modeProvider(): array {
    return [
      'api3' => ['api3'],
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
  }

  /**
   * Loads a contact afresh.
   */
  private function loadContact(string $key): EntityInterface {
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
    $storage->resetCache();
    return $storage->load($this->contacts[$key]);
  }

  /**
   * Submits a contact's default form programmatically and expects no error.
   *
   * A value left out keeps the form's default, as a browser would send it.
   */
  private function submit(string $key, array $values): FormStateInterface {
    $form_object = $this->container->get('entity_type.manager')->getFormObject('civicrm_contact', 'default');
    $form_object->setEntity($this->loadContact($key));
    $form_state = (new FormState())->setValues($values + ['op' => 'Save']);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    $this->assertSame([], array_map('strval', $form_state->getErrors()), "The form saves for $key.");
    return $form_state;
  }

  /**
   * A field's stored values for a contact, one per row, NULL kept apart.
   */
  private function rows(string $field, string $key): array {
    $values = [];
    $result = \CRM_Core_DAO::executeQuery(sprintf(
      'SELECT %1$s IS NULL AS is_empty, %1$s AS value FROM %2$s WHERE entity_id = %3$d',
      CustomField::get(FALSE)->addWhere('name', '=', $field)->execute()->first()['column_name'],
      $this->tables[$field],
      $this->contacts[$key],
    ));
    while ($result->fetch()) {
      $values[] = $result->is_empty ? NULL : (int) $result->value;
    }
    return $values;
  }

}
