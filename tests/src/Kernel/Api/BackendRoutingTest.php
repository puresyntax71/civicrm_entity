<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Drupal\civicrm_entity\Api\Api3EntityClient;
use Drupal\civicrm_entity\Api\CiviEntityApiException;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Proves which backend actually executes, not merely which was selected.
 *
 * The capability registry's decisions are unit tested. What that cannot show
 * is whether the gateway really dispatches to the backend it chose, and --
 * more importantly -- that a failed API4 write is never quietly retried
 * through API3, which would double-write on any partially applied operation.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class BackendRoutingTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    parent::alter($container);
    // Swap the API3 client for one that records what reaches it.
    $container->getDefinition('civicrm_entity.api3_client')
      ->setClass(RecordingApi3Client::class);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    RecordingApi3Client::$calls = [];
  }

  /**
   * In api3 mode every record operation goes through the API3 client.
   *
   * Metadata still comes through API4 and the DAO in this mode -- custom-field
   * lookups, settings, serialized-shape conversion -- as the settings form
   * says. This pins the record path, which is what the mode promises.
   */
  public function testApi3ModeRoutesEverythingThroughApi3(): void {
    $this->setMode('api3');

    $this->container->get('civicrm_entity.api')->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Api3',
      'last_name' => 'Routed',
    ]);

    $this->assertContains('save:Contact', RecordingApi3Client::$calls);
  }

  /**
   * In auto mode a certified API4 write never reaches the API3 client.
   */
  public function testAutoModeUsesApi4ForCertifiedWrites(): void {
    $this->setMode('auto');

    $result = $this->container->get('civicrm_entity.api')->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Api4',
      'last_name' => 'Routed',
    ]);

    $this->assertNotEmpty($result['id']);
    $this->assertSame(
      [],
      array_filter(RecordingApi3Client::$calls, static fn(string $c): bool => str_starts_with($c, 'save:')),
      'Contact.create is API4-certified and must not touch the API3 client.',
    );
  }

  /**
   * An operation-specific API3 route really executes through API3.
   *
   * Activity delete stays on API3 because API3 removes tags and files through
   * the Activity domain deletion workflow, which generic API4 delete skips.
   */
  public function testOperationSpecificApi3RouteExecutesThroughApi3(): void {
    $this->setMode('auto');
    $api = $this->container->get('civicrm_entity.api');

    $contactId = $api->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Activity',
      'last_name' => 'Owner',
    ])['id'];
    $activityId = $api->save('Activity', [
      'activity_type_id' => 1,
      'subject' => 'Routed delete',
      'source_contact_id' => $contactId,
    ])['id'];

    RecordingApi3Client::$calls = [];
    $api->delete('Activity', ['id' => $activityId]);

    $this->assertContains('delete:Activity', RecordingApi3Client::$calls);
  }

  /**
   * A failed API4 write must never be retried through API3.
   */
  public function testFailedApi4WriteIsNotRetriedThroughApi3(): void {
    $this->setMode('auto');
    RecordingApi3Client::$calls = [];

    try {
      // A dangling foreign key fails inside API4 itself. Neither a missing
      // contact_type nor a bogus one works here: API4 defaults the former and
      // the BAO's treatment of the latter is not something to depend on.
      $this->container->get('civicrm_entity.api')->save('Email', [
        'contact_id' => 999999,
        'email' => 'nobody@example.com',
      ]);
      $this->fail('An email for a non-existent contact should not save.');
    }
    catch (CiviEntityApiException $exception) {
      $this->assertSame('api4', $exception->getBackend());
      // The exception reports the entity as the caller named it, not
      // normalised, which is what makes it useful in a log.
      $this->assertSame('Email', $exception->getEntity());
    }

    $this->assertSame(
      [],
      array_filter(RecordingApi3Client::$calls, static fn(string $c): bool => str_starts_with($c, 'save:')),
      'A failed API4 write must not fall back to API3.',
    );
  }

  /**
   * Native mode routes to API4 even where `auto` pins an operation to API3.
   *
   * Activity delete and EntityTag writes are the two clearest cases: both are
   * in the checked-in API3 operation list, so `auto` sends them to API3 for
   * domain behaviour API4 does not reproduce. Native mode does not promise
   * that behaviour, and must reach API4 rather than quietly borrowing API3's.
   */
  public function testNativeModeNeverRoutesToApi3(): void {
    $this->setMode('api4_native');
    $api = $this->container->get('civicrm_entity.api');

    $contactId = $api->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Native',
      'last_name' => 'Routed',
    ])['id'];
    $activityId = $api->save('Activity', [
      'activity_type_id' => 1,
      'subject' => 'Native delete',
      'source_contact_id' => $contactId,
    ])['id'];
    $tagId = $api->save('Tag', [
      'name' => 'native-routing-' . $activityId,
      'used_for' => 'civicrm_contact',
    ])['id'];

    RecordingApi3Client::$calls = [];

    // API3_OPERATIONS pins both of these away from API4 in `auto`.
    $api->save('EntityTag', [
      'entity_table' => 'civicrm_contact',
      'entity_id' => $contactId,
      'tag_id' => $tagId,
    ]);
    $api->delete('Activity', ['id' => $activityId]);

    $this->assertSame(
      [],
      RecordingApi3Client::$calls,
      'api4_native must not reach the API3 client at all.',
    );
  }

  /**
   * Native mode reports an entity API4 does not implement as unsupported.
   */
  public function testNativeModeReportsUnsupportedRatherThanFallingBack(): void {
    $this->setMode('api4_native');
    RecordingApi3Client::$calls = [];

    $this->expectException(CiviEntityApiException::class);
    try {
      $this->container->get('civicrm_entity.api')->save('MembershipPayment', [
        'membership_id' => 1,
        'contribution_id' => 1,
      ]);
    }
    finally {
      $this->assertSame([], RecordingApi3Client::$calls);
    }
  }

  /**
   * A single-record read that finds nothing is empty in every mode.
   *
   * API3 reports "Expected one Contact but found 0" as an error; the API4
   * client returns []. Left alone, a Rules or VBO action calling getSingle()
   * on a missing contact threw in `api3` mode and got an empty array in the
   * other modes -- and `api3` logged an error for an ordinary miss.
   */
  public function testMissedSingleReadIsEmptyInEveryMode(): void {
    foreach (['api3', 'auto', 'api4_native'] as $mode) {
      $this->setMode($mode);
      $api = $this->container->get('civicrm_entity.api');

      $this->assertSame([], $api->getSingle('Contact', ['id' => 999999999]), "$mode: getSingle on a missing record");
      $this->assertNull($api->getValue('Contact', ['id' => 999999999, 'return' => 'display_name']), "$mode: getValue on a missing record");
    }
  }

  /**
   * Sets the backend mode and clears everything keyed on it.
   */
  private function setMode(string $mode): void {
    $this->config('civicrm_entity.settings')
      ->set('api_backend', $mode)
      // Pin permission enforcement so routing assertions do not depend on
      // whether the test user happens to have a CiviCRM contact.
      ->set('check_permissions', FALSE)
      ->save();
    $this->container->get('cache.default')->deleteAll();
  }

}

/**
 * An API3 client which records the operations that reach it.
 */
class RecordingApi3Client extends Api3EntityClient {

  /**
   * Recorded "operation:Entity" strings.
   */
  public static array $calls = [];

  /**
   * {@inheritdoc}
   */
  public function get(string $entity, array $params = []): array {
    self::$calls[] = 'get:' . $entity;
    return parent::get($entity, $params);
  }

  /**
   * {@inheritdoc}
   */
  public function save(string $entity, array $params, string $operation): array {
    self::$calls[] = 'save:' . $entity;
    return parent::save($entity, $params, $operation);
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $entity, array $params): array {
    self::$calls[] = 'delete:' . $entity;
    return parent::delete($entity, $params);
  }

}
