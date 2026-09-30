<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\Entity\EntityViewDisplay;
use Drupal\KernelTests\KernelTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that root-bundle field groups survive entity view alteration.
 */
#[Group('civicrm_entity')]
#[RunTestsInSeparateProcesses]
final class FieldGroupHookOrderTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'field',
    'entity_test',
    // Match the site's default ordering: the integration precedes Field Group.
    'civicrm_entity_field_group',
    'field_group',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    $field_group_info = DRUPAL_ROOT . '/modules/contrib/field_group/field_group.info.yml';
    if (!is_file($field_group_info)) {
      $this->markTestSkipped('The field_group module is not available.');
    }
    parent::setUp();
  }

  /**
   * Tests the combined hooks with groups stored on the root bundle only.
   */
  public function testRootBundleGroupsSurvive(): void {
    // Use a test entity type to exercise the integration without a CiviCRM DB.
    $entity_type = $this->container->get('entity_type.manager')->getDefinition('entity_test');
    $entity_type->set('civicrm_entity', TRUE);

    EntityViewDisplay::create([
      'targetEntityType' => 'entity_test',
      'bundle' => 'entity_test',
      'mode' => 'default',
      'status' => TRUE,
    ])->setThirdPartySetting('field_group', 'group_test', [
      'children' => ['name'],
      'label' => 'Test',
      'parent_name' => '',
      'region' => 'content',
      'weight' => 0,
      'format_type' => 'details',
      'format_settings' => ['open' => FALSE],
    ])->save();

    $entity = $this->createStub(EntityInterface::class);
    $entity->method('getEntityType')->willReturn($entity_type);
    $entity->method('bundle')->willReturn('fundraiser');
    $display = EntityViewDisplay::create([
      'targetEntityType' => 'entity_test',
      'bundle' => 'fundraiser',
      'mode' => 'default',
      'status' => TRUE,
    ]);

    $build = ['#theme' => 'civicrm_entity'];
    $this->container->get('module_handler')->alter('entity_view', $build, $entity, $display);

    $this->assertArrayHasKey('group_test', $build['#fieldgroups']);
    $this->assertSame(['name' => 'group_test'], $build['#group_children']);
  }

}
