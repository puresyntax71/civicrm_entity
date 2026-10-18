<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\civicrm_entity\Cache\CacheInvalidatorInterface;
use Drupal\civicrm_entity\Hook\EntityHooks;
use Drupal\civicrm_entity\Hook\RequirementsHooks;
use Drupal\Core\Database\Database;
use Drupal\Core\Field\BaseFieldDefinition;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\views\Entity\View;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;

/**
 * Tests that record types follow their groups, and spare CiviCRM's tables.
 *
 * A record type is installed when its group appears and forgotten when it
 * goes, at the next cache rebuild. Neither creates, alters nor drops a
 * CiviCRM table, and configuration naming a vanished type is kept.
 *
 * @see docs/multi-record-phase-2-plan.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordLifecycleTest extends CivicrmEntityTestBase {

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
   * The record type of the group under test.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The group's ID.
   */
  private int $groupId;

  /**
   * The group's table.
   */
  private string $table;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->save();

    $group = CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestHonours')
      ->addValue('title', 'CE Test Honours')
      ->addValue('extends', 'Contact')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first();
    $this->groupId = (int) $group['id'];
    $this->table = $group['table_name'];
    CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $this->groupId,
        'name' => 'title',
        'label' => 'Title',
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute();
    $contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Honoured')
      ->execute()
      ->first()['id'];
    CustomValue::create('CeTestHonours', FALSE)
      ->setValues(['entity_id' => $contactId, 'title' => 'Kept'])
      ->execute();

    $this->switchMode('auto');
  }

  /**
   * A rebuild installs a new group's type and forgets a disabled one's.
   */
  public function testTypesFollowTheirGroup(): void {
    $this->assertNotInstalled();

    $this->rebuild();
    $this->assertInstalled();

    $this->setGroupActive(FALSE);
    $this->assertArrayNotHasKey(self::TYPE, $this->container->get('entity_type.manager')->getDefinitions(), 'A group write clears the entity type definitions.');
    $this->rebuild();
    $this->assertNotInstalled();
    $this->assertTableIntact();

    $this->setGroupActive(TRUE);
    $this->rebuild();
    $this->assertInstalled();
  }

  /**
   * Leaving `api3` installs the type, and returning to it forgets it.
   */
  public function testModeSwitchesInstallAndForget(): void {
    $this->rebuild();
    $this->assertInstalled();

    $this->switchMode('api3');
    $this->rebuild();
    $this->assertNotInstalled();
    $this->assertTableIntact();

    $this->switchMode('api4_native');
    $this->rebuild();
    $this->assertInstalled();
  }

  /**
   * Configuration naming a vanished type is kept, enabled, and reported.
   */
  public function testVanishedTypeConfigurationIsKept(): void {
    $this->rebuild();
    // Written as plain configuration, as the smallest a View can be.
    $display = 'core.entity_view_display.' . self::TYPE . '.' . self::TYPE . '.default';
    $this->config($display)->setData([
      'langcode' => 'en',
      'status' => TRUE,
      'id' => self::TYPE . '.' . self::TYPE . '.default',
      'targetEntityType' => self::TYPE,
      'bundle' => self::TYPE,
      'mode' => 'default',
      'content' => [],
      'hidden' => [],
    ])->save();
    $this->config('views.view.ce_test_honours')->setData([
      'langcode' => 'en',
      'status' => TRUE,
      'id' => 'ce_test_honours',
      'label' => 'Honours',
      'module' => 'views',
      'base_table' => self::TYPE,
      'base_field' => 'id',
      'display' => [],
    ])->save();
    $this->assertArrayNotHasKey('civicrm_entity_custom_record_orphans', $this->requirements());

    $this->setGroupActive(FALSE);
    $this->rebuild();

    // Uninstalling a type through core disables every View on its table.
    $this->assertTrue(View::load('ce_test_honours')->status());
    $requirements = $this->requirements();
    $this->assertArrayHasKey('civicrm_entity_custom_record_orphans', $requirements);
    $description = (string) $requirements['civicrm_entity_custom_record_orphans']['description'];
    $this->assertStringContainsString($display, $description);
    $this->assertStringContainsString('views.view.ce_test_honours', $description);

    $this->setGroupActive(TRUE);
    $this->rebuild();
    $this->assertArrayNotHasKey('civicrm_entity_custom_record_orphans', $this->requirements());
  }

  /**
   * A group gone and back without CiviCRM's API leaves the routes buildable.
   *
   * A database restore or import, a reinstall or an SQL edit changes
   * CiviCRM's tables without a hook (punch list J1). The entity type
   * definitions cached before still hold the gone group's type, whose fields
   * cannot be built; and once a route rebuild has thrown, core's route builder
   * refuses every later one in the request as recursive. CiviCRM's system
   * rebuild, which then rebuilds Drupal's routes, threw so.
   */
  public function testGroupGoneAndBackOutOfBand(): void {
    $this->config('civicrm_entity.settings')
      ->set('enabled_entity_types', ['civicrm_contact'])
      ->set('enable_links_per_type', [])
      ->save();
    $this->rebuild();
    $this->assertInstalled();
    $this->rebuildRoutes();
    $this->assertTrue($this->hasRoute());

    // A later request builds the field definitions afresh, and takes the
    // entity type definitions from the cache.
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->setGroupActiveOutOfBand(FALSE);

    // CiviCRM's cache of the group expires, and the entity information is
    // rebuilt without it while the definitions still hold its type.
    \Civi::cache('metadata')->clear();
    $this->container->get(CacheInvalidatorInterface::class)->invalidateMetadata();
    $this->assertArrayHasKey(self::TYPE, $this->container->get('entity_type.manager')->getDefinitions());
    $this->rebuildRoutes();
    $this->assertFalse($this->hasRoute());

    // CiviCRM's system rebuild flushes its caches and dispatches
    // civi.core.clearcache, before it rebuilds Drupal's routes.
    \Civi::rebuild(['system' => TRUE])->execute();
    $this->assertArrayNotHasKey(self::TYPE, $this->container->get('entity_type.manager')->getDefinitions());
    $this->rebuildRoutes();
    $this->rebuildRoutes();
    $this->assertFalse($this->hasRoute());
    $this->rebuild();
    $this->assertNotInstalled();
    $this->assertTableIntact();

    // Back the same way, while CiviCRM's cache still has the group inactive.
    $this->setGroupActiveOutOfBand(TRUE);
    $this->assertFalse(\CRM_Core_BAO_CustomGroup::getAll(['id' => $this->groupId])[$this->groupId]['is_active']);
    $this->rebuild();
    $this->assertInstalled();
    $this->rebuildRoutes();
    $this->assertTrue($this->hasRoute());
  }

  /**
   * A type gone with its group is not found at its routes, which stay.
   *
   * The definition goes with the group, the routes only at the next route
   * rebuild, and core failed on them with the missing type (punch list J29).
   * The parent's "Add" action, cached with the parent's page, carries the tag
   * that clearing the definitions invalidates.
   */
  public function testGoneTypeIsNotFound(): void {
    $this->config('civicrm_entity.settings')
      ->set('enabled_entity_types', ['civicrm_contact'])
      ->set('enable_links_per_type', [])
      ->save();
    $this->rebuild();
    $this->rebuildRoutes();
    $actions = $this->container->get('plugin.manager.menu.local_action')->getActionsForRoute('entity.civicrm_contact.canonical');
    $this->assertArrayHasKey('civicrm_entity.entity_add:civicrm_entity_add_record_' . self::TYPE, $actions);
    $this->assertContains('entity_types', $actions['#cache']['tags']);

    $id = Database::getConnection('default', 'civicrm_test')->select($this->table, 't')->fields('t', ['id'])->execute()->fetchField();
    $paths = ['/civicrm-cv-cetesthonours/' . $id, '/civicrm-cv-cetesthonours/add'];
    // Anonymous may open neither, which shows both are routed.
    foreach ($paths as $path) {
      $this->assertMatchThrows(AccessDeniedHttpException::class, $path);
    }

    $this->setGroupActive(FALSE);
    $this->assertTrue($this->hasRoute());
    foreach ($paths as $path) {
      $this->assertMatchThrows(CacheableNotFoundHttpException::class, $path);
    }

    $this->setGroupActive(TRUE);
    foreach ($paths as $path) {
      $this->assertMatchThrows(AccessDeniedHttpException::class, $path);
    }
  }

  /**
   * A base field installed through the update manager alters no table.
   *
   * The entity update manager hands a field storage change to the type's
   * storage schema, whose SQL parent adds the column to the base table: for
   * these types that is CiviCRM's own (upgrade-test finding F-UT13). This
   * test's Drupal connection is prefixed and CiviCRM's is not, so without the
   * guard the install throws on a missing prefixed table; on a site whose
   * CiviCRM shares Drupal's database it would alter CiviCRM's.
   */
  public function testBaseFieldInstallLeavesCiviCrmTablesAlone(): void {
    $this->rebuild();
    $schema = Database::getConnection('default', 'civicrm_test')->schema();
    $updateManager = $this->container->get('entity.definition_update_manager');

    foreach ([self::TYPE => $this->table, 'civicrm_contact' => 'civicrm_contact'] as $entity_type_id => $table) {
      $probe = BaseFieldDefinition::create('string')
        ->setName('ce_probe')
        ->setTargetEntityTypeId($entity_type_id)
        ->setLabel('Probe');
      $updateManager->installFieldStorageDefinition('ce_probe', $entity_type_id, 'civicrm_entity', $probe);
      $this->assertFalse($schema->fieldExists($table, 'ce_probe'), $table);
      $updateManager->uninstallFieldStorageDefinition($probe);
    }
  }

  /**
   * CiviCRM keeps a group's name, which is what the type ID rests on.
   */
  public function testGroupNameCannotChange(): void {
    CustomGroup::update(FALSE)
      ->addWhere('id', '=', $this->groupId)
      ->addValue('name', 'CeTestRenamed')
      ->addValue('title', 'Renamed')
      ->execute();
    $this->assertSame('CeTestHonours', CustomGroup::get(FALSE)->addWhere('id', '=', $this->groupId)->execute()->first()['name']);

    $this->switchMode('auto');
    $definitions = $this->container->get('entity_type.manager')->getDefinitions();
    $this->assertArrayHasKey(self::TYPE, $definitions);
    $this->assertSame('Renamed', $definitions[self::TYPE]->get('civicrm_custom_record')['title']);
  }

  /**
   * Runs this module's hook_rebuild().
   */
  private function rebuild(): void {
    $this->container->get(EntityHooks::class)->rebuild();
  }

  /**
   * This module's runtime status report entries.
   */
  private function requirements(): array {
    return $this->container->get(RequirementsHooks::class)->runtimeRequirements();
  }

  /**
   * Enables or disables the group, as an administrator would in CiviCRM.
   */
  private function setGroupActive(bool $active): void {
    CustomGroup::update(FALSE)
      ->addWhere('id', '=', $this->groupId)
      ->addValue('is_active', $active)
      ->execute();
  }

  /**
   * Enables or disables the group in its table, as no CiviCRM hook sees.
   */
  private function setGroupActiveOutOfBand(bool $active): void {
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_custom_group SET is_active = %1 WHERE id = %2', [
      1 => [(int) $active, 'Integer'],
      2 => [$this->groupId, 'Integer'],
    ]);
  }

  /**
   * Rebuilds Drupal's routes.
   */
  private function rebuildRoutes(): void {
    $this->container->get('router.builder')->rebuild();
  }

  /**
   * Asserts that matching a path, as the current user, throws an exception.
   */
  private function assertMatchThrows(string $exception, string $path): void {
    try {
      $this->container->get('router')->matchRequest(Request::create($path));
      $this->fail("$path was matched.");
    }
    catch (\Throwable $e) {
      $this->assertInstanceOf($exception, $e, $path . ': ' . $e->getMessage());
    }
  }

  /**
   * Whether the record type's page has a route.
   */
  private function hasRoute(): bool {
    return $this->container->get('router.route_provider')->getRoutesByNames(['entity.' . self::TYPE . '.canonical']) !== [];
  }

  /**
   * Asserts the record type is installed and no entity update is pending.
   */
  private function assertInstalled(): void {
    $this->assertNotNull($this->container->get('entity.last_installed_schema.repository')->getLastInstalledDefinition(self::TYPE));
    $this->assertArrayNotHasKey(self::TYPE, $this->container->get('entity.definition_update_manager')->getChangeList());
  }

  /**
   * Asserts the record type is not installed and no entity update is pending.
   */
  private function assertNotInstalled(): void {
    $this->assertNull($this->container->get('entity.last_installed_schema.repository')->getLastInstalledDefinition(self::TYPE));
    $changes = $this->container->get('entity.definition_update_manager')->getChangeList();
    // A defined type that is not installed yet is pending; a vanished one
    // must not be.
    if (!isset($this->container->get('entity_type.manager')->getDefinitions()[self::TYPE])) {
      $this->assertArrayNotHasKey(self::TYPE, $changes);
    }
  }

  /**
   * Asserts the group's table and its record are still there.
   */
  private function assertTableIntact(): void {
    $connection = Database::getConnection('default', 'civicrm_test');
    $this->assertTrue($connection->schema()->tableExists($this->table));
    $this->assertSame(1, (int) $connection->select($this->table)->countQuery()->execute()->fetchField());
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

}
