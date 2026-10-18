<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\civicrm_entity\CustomRecord\CustomRecordListBuilder;
use Drupal\civicrm_entity\Form\CivicrmEntitySettings;
use Drupal\Core\Form\FormState;
use Drupal\Core\Routing\RouteMatch;
use Drupal\Core\Url;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;

/**
 * Tests the forms and pages of a multi-record custom group's records.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordFormTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type under test.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The group's field, as `custom_N`.
   */
  private string $title;

  /**
   * The parent of the records.
   */
  private int $contactId;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->set('api_backend', 'api4_native')
      ->set('enabled_entity_types', ['civicrm_contact'])
      ->set('enable_links_per_type', [])
      ->save();

    $groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestHonours')
      ->addValue('title', 'CE Test Honours')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first()['id'];
    $this->title = 'custom_' . CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $groupId,
        'name' => 'title',
        'label' => 'Title',
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute()
      ->first()['id'];
    $this->contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Honoured')
      ->addValue('last_name', 'Person')
      ->execute()
      ->first()['id'];

    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('router.builder')->rebuild();
    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
    $this->setCurrentUser($this->createUser(['view all contacts', 'edit all contacts', 'access all custom data']));
  }

  /**
   * The add link's parent is filled in and fixed; an existing record's too.
   */
  public function testParentIsFixed(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage(self::TYPE);
    $formBuilder = $this->container->get('entity.form_builder');

    $this->pushRequest(['entity_id' => $this->contactId]);
    $form = $formBuilder->getForm($storage->create(), 'add');
    $this->assertTrue($form['entity_id']['#disabled']);
    $default = $form['entity_id']['widget'][0]['target_id']['#default_value'];
    $default = is_array($default) ? reset($default) : $default;
    $this->assertSame($this->contactId, (int) $default->id());
    $this->container->get('request_stack')->pop();

    $this->pushRequest([]);
    $form = $formBuilder->getForm($storage->create(), 'add');
    $this->assertSame('entity_autocomplete', $form['entity_id']['widget'][0]['target_id']['#type']);
    $this->assertArrayNotHasKey('#disabled', $form['entity_id']);

    $record = $this->createRecord('Medal');
    $form = $formBuilder->getForm($record, 'edit');
    $this->assertTrue($form['entity_id']['#disabled']);
  }

  /**
   * Saving a record returns to its parent, and deleting one does too.
   */
  public function testSaveAndDeleteReturnToTheParent(): void {
    $this->pushRequest([]);
    $form_state = $this->submit('add', $this->container->get('entity_type.manager')->getStorage(self::TYPE)->create(), [
      'entity_id' => [['target_id' => $this->parentInput()]],
      $this->title => [['value' => 'Medal']],
    ]);
    $this->assertSame([], $form_state->getErrors());
    $id = (int) $form_state->getFormObject()->getEntity()->id();
    $this->assertSame('Medal', CustomValue::get('CeTestHonours', FALSE)->addWhere('id', '=', $id)->execute()->first()['title']);
    $this->assertParentRedirect($form_state);

    $record = $this->container->get('entity_type.manager')->getStorage(self::TYPE)->load($id);
    $form_state = $this->submit('delete', $record, []);
    $this->assertSame([], $form_state->getErrors());
    $this->assertNull(CustomValue::get('CeTestHonours', FALSE)->addWhere('id', '=', $id)->execute()->first());
    $this->assertParentRedirect($form_state);
  }

  /**
   * A record cannot be added to a parent the user may not update.
   */
  public function testParentUpdateAccessIsChecked(): void {
    $this->setCurrentUser($this->createUser(['view all contacts', 'access all custom data']));
    $this->pushRequest([]);
    $form_state = $this->submit('add', $this->container->get('entity_type.manager')->getStorage(self::TYPE)->create(), [
      'entity_id' => [['target_id' => $this->parentInput()]],
      $this->title => [['value' => 'Medal']],
    ]);
    $this->assertArrayHasKey('entity_id', $form_state->getErrors());
    $this->assertSame(0, (int) CustomValue::get('CeTestHonours', FALSE)->selectRowCount()->execute()->countMatched());
  }

  /**
   * The parent's page offers to add a record, passing itself along.
   */
  public function testParentPageOffersAdd(): void {
    $manager = $this->container->get('plugin.manager.menu.local_action');
    $parent = $this->container->get('entity_type.manager')->getStorage('civicrm_contact')->load($this->contactId);
    $id = 'civicrm_entity.entity_add:civicrm_entity_add_record_' . self::TYPE;
    $this->assertArrayHasKey($id, $manager->getDefinitions());

    $route = $this->container->get('router.route_provider')->getRouteByName('entity.civicrm_contact.canonical');
    $routeMatch = new RouteMatch('entity.civicrm_contact.canonical', $route, ['civicrm_contact' => $parent], ['civicrm_contact' => (string) $parent->id()]);
    $action = $manager->createInstance($id);
    $this->assertSame('entity.' . self::TYPE . '.add_form', $action->getRouteName());
    $this->assertSame((string) $this->contactId, (string) $action->getOptions($routeMatch)['query']['entity_id']);
  }

  /**
   * The list shows each record's parent and fields.
   */
  public function testListShowsParentAndFields(): void {
    $record = $this->createRecord('Medal');
    $builder = $this->container->get('entity_type.manager')->getListBuilder(self::TYPE);
    $this->assertInstanceOf(CustomRecordListBuilder::class, $builder);

    $this->assertSame(['id', 'entity_id', $this->title, 'operations'], array_keys($builder->buildHeader()));
    $row = $builder->buildRow($record);
    $this->assertSame('Medal', trim(strip_tags((string) $this->container->get('renderer')->renderInIsolation($row[$this->title]['data']))));
    $this->assertStringContainsString('Honoured', (string) $row['entity_id']->getText());
  }

  /**
   * The settings form names a parent's groups and lists no record type.
   */
  public function testSettingsFormNamesTheGroups(): void {
    $form = $this->container->get('form_builder')->getForm(CivicrmEntitySettings::class);
    $this->assertArrayNotHasKey(self::TYPE, $form['enabled_entity_types']);
    $this->assertStringContainsString('CE Test Honours', (string) $form['enabled_entity_types']['civicrm_contact']['enabled']['#description']);
  }

  /**
   * A record without a parent is refused on the form, not by CiviCRM.
   */
  public function testParentIsRequired(): void {
    $this->pushRequest([]);
    $form_state = $this->submit('add', $this->container->get('entity_type.manager')->getStorage(self::TYPE)->create(), [
      'entity_id' => [['target_id' => '']],
      $this->title => [['value' => 'Orphan']],
    ]);
    $this->assertArrayHasKey('entity_id][0][target_id', $form_state->getErrors());
  }

  /**
   * The parent as typed into its autocomplete: label and ID.
   */
  private function parentInput(): string {
    $parent = $this->container->get('entity_type.manager')->getStorage('civicrm_contact')->load($this->contactId);
    return sprintf('%s (%d)', $parent->label(), $this->contactId);
  }

  /**
   * Submits a record form programmatically.
   */
  private function submit(string $operation, object $entity, array $values): FormState {
    $form_object = $this->container->get('entity_type.manager')->getFormObject(self::TYPE, $operation);
    $form_object->setEntity($entity);
    $form_state = (new FormState())->setValues($values + ['op' => $operation === 'delete' ? 'Delete' : 'Save']);
    $this->container->get('form_builder')->submitForm($form_object, $form_state);
    return $form_state;
  }

  /**
   * Asserts a form redirects to the parent's page.
   */
  private function assertParentRedirect(FormState $form_state): void {
    // getRedirect() answers FALSE for every programmatic submission.
    $redirect = (new \ReflectionProperty(FormState::class, 'redirect'))->getValue($form_state);
    $this->assertInstanceOf(Url::class, $redirect);
    $this->assertSame('entity.civicrm_contact.canonical', $redirect->getRouteName());
    $this->assertSame((string) $this->contactId, (string) $redirect->getRouteParameters()['civicrm_contact']);
  }

  /**
   * Makes a request with the given query the current one.
   */
  private function pushRequest(array $query): void {
    $request = Request::create('/', 'GET', $query);
    $request->setSession($this->container->get('request_stack')->getCurrentRequest()->getSession());
    $this->container->get('request_stack')->push($request);
  }

  /**
   * Creates a record of the parent through API4 and loads it.
   */
  private function createRecord(string $title): object {
    $id = (int) CustomValue::create('CeTestHonours', FALSE)
      ->setValues(['entity_id' => $this->contactId, 'title' => $title])
      ->execute()
      ->first()['id'];
    return $this->container->get('entity_type.manager')->getStorage(self::TYPE)->load($id);
  }

}
