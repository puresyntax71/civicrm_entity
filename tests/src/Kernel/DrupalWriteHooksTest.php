<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\Event;
use Civi\Core\Event\PostEvent;
use Drupal\civicrm_entity_record_hooks_test\Hook\RecordHooks;
use Drupal\civicrm_entity_record_hooks_test\LoadCountingStorage;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a write Drupal makes fires each entity hook once (punch list I11).
 *
 * CiviCRM reports every write through its pre and post hooks, and those are
 * forwarded as Drupal's entity hooks. Drupal fires the hooks for its own
 * writes itself, so CiviCRM's report of them must not be forwarded again;
 * writes CiviCRM makes, inside Drupal's or on their own, still are.
 *
 * @see \Drupal\civicrm_entity\CiviEntityStorage::$drupalWrites
 * @see docs/hook-forwarding-i10-i11.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class DrupalWriteHooksTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'civicrm_entity_record_hooks_test',
  ];

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The event values every test event is created with.
   */
  private const array EVENT = [
    'title' => 'Lecture',
    'event_type_id' => 1,
    'start_date' => '2026-11-01T10:00:00',
  ];

  /**
   * The backends.
   */
  public static function modes(): array {
    return [
      'api4_native' => ['api4_native'],
      'api3' => ['api3'],
    ];
  }

  /**
   * Creates, updates and deletes of a contact each fire their hooks once.
   */
  #[DataProvider('modes')]
  public function testContactWrites(string $mode): void {
    $storage = $this->useMode($mode, 'civicrm_contact');

    $contact = $storage->create(['contact_type' => 'Individual', 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $contact->save();
    $id = $contact->id();
    $this->assertLog(['presave:new', "insert:$id"]);

    // The static cache no longer holds the entity once it has been saved.
    $contact->set('last_name', 'Byron');
    $contact->save();
    $this->assertLog(["presave:$id", "update:$id"]);

    // Core's loadUnchanged() replaces the entity in the static cache.
    $storage->resetCache();
    $loaded = $storage->load($id);
    $loaded->set('first_name', 'Augusta');
    $loaded->save();
    $this->assertLog(["presave:$id", "update:$id"]);

    // CiviCRM moves the contact to the trash, an edit on the way.
    $loaded->delete();
    $this->assertLog(["predelete:$id", "delete:$id"]);
  }

  /**
   * Deletes of an event fire their hooks once, whatever the request did.
   */
  #[DataProvider('modes')]
  public function testEventWrites(string $mode): void {
    $storage = $this->useMode($mode, 'civicrm_event');

    $saved = $storage->create(self::EVENT);
    $saved->save();
    $id = $saved->id();
    $this->assertLog(['presave:new', "insert:$id"]);
    $saved->delete();
    $this->assertLog(["predelete:$id", "delete:$id"]);

    $other = (int) Event::create(FALSE)->setValues(self::EVENT)->execute()->first()['id'];
    $this->resetLog();
    $storage->resetCache();
    $storage->load($other)->delete();
    $this->assertLog(["predelete:$other", "delete:$other"]);
  }

  /**
   * A Drupal write loads nothing for CiviCRM's report of it.
   *
   * Only core's own read of the unchanged entity before an update remains.
   */
  #[DataProvider('modes')]
  public function testDrupalWritesLoadNothingMore(string $mode): void {
    $storage = $this->useMode($mode, 'civicrm_contact');
    $this->assertInstanceOf(LoadCountingStorage::class, $storage);
    LoadCountingStorage::$loads = [];

    $contact = $storage->create(['contact_type' => 'Individual', 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $contact->save();
    $id = $contact->id();
    $this->assertLoads([]);

    $contact->set('last_name', 'Byron');
    $contact->save();
    $this->assertLoads(["loadUnchanged:$id"]);

    $contact->delete();
    $this->assertLoads([]);
    $this->assertLog(['presave:new', "insert:$id", "presave:$id", "update:$id", "predelete:$id", "delete:$id"]);
  }

  /**
   * The hooks of a Drupal save see the values CiviCRM computed.
   */
  public function testHooksSeeCiviCrmValues(): void {
    $storage = $this->useMode('api4_native', 'civicrm_contact');
    $this->container->get('state')->set(RecordHooks::FIELD, 'display_name');

    $contact = $storage->create(['contact_type' => 'Individual', 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $contact->save();
    $id = $contact->id();
    $this->assertLog(['presave:new[]', "insert:{$id}[Ada Lovelace]"]);

    $contact->set('last_name', 'Byron');
    $contact->save();
    $this->assertLog(["presave:{$id}[Ada Lovelace]", "update:{$id}[Ada Byron]"]);
  }

  /**
   * A contact CiviCRM creates inside Drupal's create still fires its hooks.
   *
   * CiviCRM creates an individual's current employer as an organization
   * within the individual's save; a listener stands in for that here.
   */
  public function testNestedCreateIsForwarded(): void {
    $storage = $this->useMode('api4_native', 'civicrm_contact');
    $organization = $this->createOrganizationInside();

    $contact = $storage->create(['contact_type' => 'Individual', 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    $contact->save();

    $this->assertNotNull($organization->id);
    $this->assertLog(['presave:new', 'presave:new', "insert:$organization->id", "insert:{$contact->id()}"]);
  }

  /**
   * A create that fails forwards nothing for what CiviCRM rolled back.
   *
   * The organization's post hook is held until the individual's ID is known,
   * which a failed write never returns. CiviCRM rolls back both, so the held
   * organization must not reach hook_entity_insert.
   */
  public function testFailedCreate(): void {
    $storage = $this->useMode('api4_native', 'civicrm_contact');
    $organization = $this->createOrganizationInside(TRUE);

    $contact = $storage->create(['contact_type' => 'Individual', 'first_name' => 'Ada', 'last_name' => 'Lovelace']);
    try {
      $contact->save();
      $this->fail('The save did not fail.');
    }
    catch (\Exception $exception) {
      $this->assertStringContainsString('After the organization', $exception->getMessage() . ($exception->getPrevious()?->getMessage() ?? ''));
    }

    $this->assertNotNull($organization->id);
    $this->assertCount(0, Contact::get(FALSE)->addWhere('id', '=', $organization->id)->execute());
    $this->assertCount(0, Contact::get(FALSE)->addWhere('first_name', '=', 'Ada')->execute());
    $this->assertLog(['presave:new', 'presave:new']);
  }

  /**
   * Writes CiviCRM makes on its own are forwarded once.
   */
  #[DataProvider('modes')]
  public function testCiviCrmWritesAreForwarded(string $mode): void {
    $this->useMode($mode, 'civicrm_event');

    $id = (int) Event::create(FALSE)->setValues(self::EVENT)->execute()->first()['id'];
    Event::update(FALSE)->addWhere('id', '=', $id)->addValue('title', 'Seminar')->execute();
    Event::delete(FALSE)->addWhere('id', '=', $id)->execute();

    $this->assertLog(['presave:new', "insert:$id", "presave:$id", "update:$id", "predelete:$id", "delete:$id"]);
  }

  /**
   * Selects the backend and the entity type whose hooks are logged.
   *
   * @return \Drupal\Core\Entity\EntityStorageInterface
   *   The entity type's storage.
   */
  private function useMode(string $mode, string $entity_type_id) {
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->set('api_backend', $mode)
      ->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('state')->set(RecordHooks::PREFIX, $entity_type_id);
    $this->resetLog();
    return $this->container->get('entity_type.manager')->getStorage($entity_type_id);
  }

  /**
   * Has CiviCRM create an organization inside the next individual's create.
   *
   * @param bool $fail
   *   Whether the individual's create then fails.
   *
   * @return object
   *   Its `id` is the organization's, once created.
   */
  private function createOrganizationInside(bool $fail = FALSE): object {
    $organization = (object) ['id' => NULL];
    // Before CiviCrmEventSubscriber, so inside the individual's write.
    \Civi::dispatcher()->addListener('hook_civicrm_post', function (PostEvent $event) use ($organization, $fail): void {
      if ($event->action !== 'create' || $event->entity !== 'Individual' || $organization->id) {
        return;
      }
      $organization->id = (int) Contact::create(FALSE)
        ->addValue('contact_type', 'Organization')
        ->addValue('organization_name', 'Analytical Engines')
        ->execute()
        ->first()['id'];
      if ($fail) {
        throw new \RuntimeException('After the organization, the individual fails.');
      }
    }, 100);
    return $organization;
  }

  /**
   * Asserts the hooks fired since the last check, and starts a new log.
   *
   * @param string[] $expected
   *   Each hook and entity ID, in order.
   */
  private function assertLog(array $expected): void {
    $this->assertSame($expected, $this->container->get('state')->get(RecordHooks::LOG, []));
    $this->resetLog();
  }

  /**
   * Asserts the storage loads since the last check, and starts a new count.
   *
   * @param string[] $expected
   *   Each load as "method:id", in order.
   */
  private function assertLoads(array $expected): void {
    $this->assertSame($expected, LoadCountingStorage::$loads);
    LoadCountingStorage::$loads = [];
  }

  /**
   * Empties the hook log.
   */
  private function resetLog(): void {
    $this->container->get('state')->set(RecordHooks::LOG, []);
  }

}
