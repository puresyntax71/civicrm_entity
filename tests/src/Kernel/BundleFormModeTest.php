<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Drupal\Core\Entity\Entity\EntityFormDisplay;
use Drupal\Core\Entity\Entity\EntityFormMode;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a bundled type's form follows its form mode (punch list J22).
 *
 * With civicrm_entity_bundles, every bundle of an event or an activity takes
 * the root bundle's form display, as it takes the root's view display. The
 * form took the root's default display whatever its form mode, so a form
 * mode configured for edit forms was ignored.
 *
 * @see \Drupal\civicrm_entity\Form\CivicrmEntityForm::setFormDisplay()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class BundleFormModeTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->set('api_backend', 'api4_native')
      ->set('enabled_entity_types', ['civicrm_activity'])
      ->set('enable_links_per_type', [])
      ->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('router.builder')->rebuild();

    $this->createFormDisplay('default', ['subject', 'location']);
    EntityFormMode::create([
      'id' => 'civicrm_activity.edit',
      'label' => 'Edit',
      'targetEntityType' => 'civicrm_activity',
    ])->save();
    $this->createFormDisplay('edit', ['subject']);
  }

  /**
   * The edit form follows the root's edit display; the add form its default.
   */
  public function testFormModeOfTheRootBundle(): void {
    $contactId = (int) Contact::create(FALSE)
      ->setValues(['contact_type' => 'Individual', 'first_name' => 'Busy'])
      ->execute()
      ->first()['id'];
    $id = (int) Activity::create(FALSE)
      ->setValues(['activity_type_id:name' => 'Meeting', 'source_contact_id' => $contactId, 'subject' => 'Plans'])
      ->execute()
      ->first()['id'];
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_activity');
    $activity = $storage->load($id);
    $this->assertSame('meeting', $activity->bundle());
    $formBuilder = $this->container->get('entity.form_builder');

    $edit = $formBuilder->getForm($activity, 'edit');
    $this->assertArrayHasKey('subject', $edit);
    $this->assertArrayNotHasKey('location', $edit, 'The edit form uses the edit display.');

    // No add display: the default one, as core falls back.
    $add = $formBuilder->getForm($storage->create(['bundle' => 'meeting']), 'add');
    $this->assertArrayHasKey('subject', $add);
    $this->assertArrayHasKey('location', $add, 'The add form falls back to the default display.');

    // Disabled, the edit display gives way to the default one.
    EntityFormDisplay::load('civicrm_activity.civicrm_activity.edit')->setStatus(FALSE)->save();
    $edit = $formBuilder->getForm($storage->load($id), 'edit');
    $this->assertArrayHasKey('location', $edit, 'A disabled edit display falls back to the default one.');
  }

  /**
   * Creates a root form display holding the given text fields and no others.
   */
  private function createFormDisplay(string $mode, array $fields): void {
    $display = EntityFormDisplay::create([
      'targetEntityType' => 'civicrm_activity',
      'bundle' => 'civicrm_activity',
      'mode' => $mode,
      'status' => TRUE,
    ]);
    foreach (array_keys($display->getComponents()) as $name) {
      $display->removeComponent($name);
    }
    foreach ($fields as $name) {
      $display->setComponent($name, ['type' => 'string_textfield']);
    }
    $display->save();
  }

}
