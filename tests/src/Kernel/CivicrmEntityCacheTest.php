<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Core\Event\GenericHookEvent;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Cache\CacheTags;
use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Database\Database;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\civicrm_entity\Traits\CivicrmEntityTrait;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\AbstractLogger;

/**
 * Tests caching of CiviCRM entities and its invalidation.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class CivicrmEntityCacheTest extends KernelTestBase {

  use CivicrmEntityTrait;

  /**
   * The API backend the test runs against.
   */
  protected const string API_BACKEND = CiviEntityCapabilityRegistryInterface::MODE_API3;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'civicrm',
    'civicrm_entity',
    'civicrm_entity_bundles',
    'field',
    'filter',
    'text',
    'options',
    'link',
    'datetime',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpCivicrm();
    $this->config('civicrm_entity.settings')
      ->set('api_backend', static::API_BACKEND)
      ->set('enabled_entity_types', ['civicrm_contact', 'civicrm_relationship'])
      ->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->assertSame(static::API_BACKEND, $this->container->get('civicrm_entity.capability_registry')->getMode());
  }

  /**
   * {@inheritdoc}
   */
  protected function bootEnvironment(): void {
    parent::bootEnvironment();
    $this->bootEnvironmentCivicrm();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownCivicrm();
    parent::tearDown();
  }

  /**
   * Tests that references are read out of CiviCRM's own field metadata.
   */
  public function testReferencesComeFromCivicrmFieldMetadata(): void {
    $map = $this->container->get('civicrm_entity.entity_reference_map');

    $targets = [];
    foreach ($map->getReferences('Relationship') as $reference) {
      $targets[$reference->idField] = $reference->targetEntityTypeId;
    }
    $this->assertSame('civicrm_contact', $targets['contact_id_a'] ?? NULL);
    $this->assertSame('civicrm_contact', $targets['contact_id_b'] ?? NULL);

    $polymorphic = array_values(array_filter(
      $map->getReferences('EntityTag'),
      static fn ($reference) => $reference->targetEntityTypeId === NULL,
    ));
    $this->assertCount(1, $polymorphic);
    $this->assertSame(['entity_id', 'entity_table'], $polymorphic[0]->fields());
    $this->assertSame(
      ['civicrm_contact', '7'],
      $polymorphic[0]->resolve(['entity_id' => 7, 'entity_table' => 'civicrm_contact']),
    );
  }

  /**
   * Tests that writing a record invalidates the records it points at.
   */
  public function testRelationshipWriteInvalidatesBothContacts(): void {
    $a = $this->createContact('Anne');
    $b = $this->createContact('Ben');
    $unrelated = $this->createContact('Carla');
    $relationship = $this->createRelationship($a, $b);

    $this->primeProbe('a', ['civicrm_contact:' . $a]);
    $this->primeProbe('b', ['civicrm_contact:' . $b]);
    $this->primeProbe('unrelated', ['civicrm_contact:' . $unrelated]);
    $this->primeProbe('list', ['civicrm_relationship_list']);

    $this->api()->save('Relationship', ['id' => $relationship, 'description' => 'Updated']);

    $this->assertProbeInvalidated('a');
    $this->assertProbeInvalidated('b');
    $this->assertProbeInvalidated('list');
    $this->assertProbeValid('unrelated');
  }

  /**
   * Tests that moving a reference invalidates the record it pointed at before.
   */
  public function testRepointedReferenceInvalidatesTheOldTarget(): void {
    $a = $this->createContact('Anne');
    $b = $this->createContact('Ben');
    $c = $this->createContact('Carla');
    $relationship = $this->createRelationship($a, $b);

    $this->primeProbe('old', ['civicrm_contact:' . $a]);
    $this->primeProbe('new', ['civicrm_contact:' . $c]);

    $this->api()->save('Relationship', ['id' => $relationship, 'contact_id_a' => $c]);

    $this->assertProbeInvalidated('old');
    $this->assertProbeInvalidated('new');
  }

  /**
   * Tests that a contact write reads the contact's references without errors.
   *
   * CiviCRM's hooks name a contact by its type, for which API3 has no API, so
   * the references are read before the write through Contact instead.
   */
  public function testContactWriteReadsItsReferences(): void {
    $household = (int) $this->api()->save('Contact', [
      'contact_type' => 'Household',
      'household_name' => 'Test household',
    ])['id'];
    $logger = new class() extends AbstractLogger {

      /**
       * The errors logged, each with the entity and the message.
       *
       * @var string[]
       */
      public array $errors = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level <= RfcLogLevel::ERROR) {
          $this->errors[] = ($context['entity'] ?? '') . ': ' . ($context['message'] ?? $message);
        }
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);

    $this->api()->save('Contact', ['id' => $household, 'household_name' => 'Renamed household']);

    $this->assertSame([], $logger->errors);
  }

  /**
   * Tests that repointing a contact's reference invalidates its old target.
   */
  public function testRepointedContactReferenceInvalidatesTheOldTarget(): void {
    $a = $this->createContact('Anne');
    $b = $this->createContact('Ben');
    $household = (int) $this->api()->save('Contact', [
      'contact_type' => 'Household',
      'household_name' => 'Test household',
      'primary_contact_id' => $a,
    ])['id'];

    $this->primeProbe('old', ['civicrm_contact:' . $a]);
    $this->primeProbe('new', ['civicrm_contact:' . $b]);

    $this->api()->save('Contact', ['id' => $household, 'primary_contact_id' => $b]);

    // API3's Contact.get does not return primary_contact_id, so in api3 the
    // value before the write is never known.
    if (static::API_BACKEND === CiviEntityCapabilityRegistryInterface::MODE_API3) {
      $this->assertProbeValid('old');
    }
    else {
      $this->assertProbeInvalidated('old');
    }
    $this->assertProbeInvalidated('new');
  }

  /**
   * Tests that deleting a record invalidates the records it pointed at.
   */
  public function testDeletedRelationshipInvalidatesBothContacts(): void {
    $a = $this->createContact('Anne');
    $b = $this->createContact('Ben');
    $unrelated = $this->createContact('Carla');
    $relationship = $this->createRelationship($a, $b);

    $this->primeProbe('a', ['civicrm_contact:' . $a]);
    $this->primeProbe('b', ['civicrm_contact:' . $b]);
    $this->primeProbe('unrelated', ['civicrm_contact:' . $unrelated]);

    $this->api()->delete('Relationship', ['id' => $relationship]);

    $this->assertProbeInvalidated('a');
    $this->assertProbeInvalidated('b');
    $this->assertProbeValid('unrelated');
  }

  /**
   * Tests that tagging a contact invalidates the contact.
   */
  public function testContactTagWriteInvalidatesTheContact(): void {
    $contact = $this->createContact('Anne');
    $tag = $this->api()->save('Tag', ['name' => 'Probe', 'used_for' => 'civicrm_contact']);

    $this->primeProbe('contact', ['civicrm_contact:' . $contact]);

    $this->api()->save('EntityTag', [
      'entity_table' => 'civicrm_contact',
      'entity_id' => $contact,
      'tag_id' => $tag['id'],
    ]);

    $this->assertProbeInvalidated('contact');
  }

  /**
   * Tests that writing a custom field value invalidates the contact.
   */
  public function testCustomFieldValueWriteInvalidatesTheContact(): void {
    $contact = $this->createContact('Anne');
    $group = $this->api()->save('CustomGroup', [
      'title' => 'Cache probe',
      'extends' => 'Individual',
    ]);
    $field = $this->api()->save('CustomField', [
      'custom_group_id' => $group['id'],
      'label' => 'Probe',
      'data_type' => 'String',
      'html_type' => 'Text',
    ]);

    $this->primeProbe('contact', ['civicrm_contact:' . $contact]);

    $this->api()->save('Contact', [
      'id' => $contact,
      'custom_' . $field['id'] => 'probe value',
    ]);

    $this->assertProbeInvalidated('contact');
  }

  /**
   * Tests that a merge invalidates both sides.
   */
  public function testMergeInvalidatesBothContacts(): void {
    $main = $this->createContact('Anne');
    $other = $this->createContact('Anne');
    $unrelated = $this->createContact('Carla');

    $this->primeProbe('main', ['civicrm_contact:' . $main]);
    $this->primeProbe('other', ['civicrm_contact:' . $other]);
    $this->primeProbe('unrelated', ['civicrm_contact:' . $unrelated]);

    $sqls = [];
    \Civi::dispatcher()->dispatch('hook_civicrm_merge', GenericHookEvent::create([
      'type' => 'sqls',
      'data' => &$sqls,
      'mainId' => $main,
      'otherId' => $other,
      'tables' => NULL,
    ]));

    $this->assertProbeInvalidated('main');
    $this->assertProbeInvalidated('other');
    $this->assertProbeValid('unrelated');
  }

  /**
   * Tests that loaded entities are served from the cache bin, not the API.
   */
  public function testLoadedEntitiesAreServedFromTheCacheBin(): void {
    $id = $this->createContact('Anne', 'Archivist');
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');

    $this->assertSame('Archivist', $storage->load($id)->get('job_title')->value);
    $this->assertNotFalse($this->container->get('cache.civicrm_entity')->get('values:civicrm_contact:' . $id));

    // A change CiviCRM never hears about must not reach a cached entity.
    $this->writeJobTitleDirectly($id, 'Behind Drupals back');
    $this->clearStaticEntityCache();
    $this->assertSame('Archivist', $storage->load($id)->get('job_title')->value);

    // A change made through the API must.
    $this->api()->save('Contact', ['id' => $id, 'job_title' => 'Announced']);
    $this->clearStaticEntityCache();
    $this->assertSame('Announced', $storage->load($id)->get('job_title')->value);
  }

  /**
   * Tests that entity query results are cached and dropped on a write.
   */
  public function testEntityQueryResultsAreCachedAndInvalidated(): void {
    $id = $this->createContact('Anne', 'Archivist');
    $query = fn (): array => array_values($this->container
      ->get('entity_type.manager')
      ->getStorage('civicrm_contact')
      ->getQuery()
      ->accessCheck(FALSE)
      ->condition('job_title', 'Archivist')
      ->execute());

    $this->assertSame([$id], array_map('intval', $query()));

    $this->writeJobTitleDirectly($id, 'Behind Drupals back');
    $this->assertSame([$id], array_map('intval', $query()));

    $this->api()->save('Contact', ['id' => $id, 'job_title' => 'Announced']);
    $this->assertSame([], $query());
  }

  /**
   * Tests that a custom field write drops the metadata built from it.
   */
  public function testCustomFieldWriteDropsMetadataAndFieldDefinitions(): void {
    $this->primeProbe('metadata', [CacheTags::METADATA]);
    $this->primeProbe('field_info', ['entity_field_info']);
    $this->primeProbe('unrelated', ['civicrm_contact_list']);

    $this->container->get('civicrm_entity.cache_invalidator')->invalidate('CustomField', 1);

    $this->assertProbeInvalidated('metadata');
    $this->assertProbeInvalidated('field_info');
    $this->assertProbeValid('unrelated');
  }

  /**
   * Tests that the entity information survives a trip through the cache.
   */
  public function testEntityInfoIsCachedWithItsLabelsIntact(): void {
    SupportedEntities::reset();
    $built = SupportedEntities::getInfo();
    $this->assertNotFalse($this->container->get('cache.civicrm_entity_metadata')->get('civicrm_entity:entity_info'));

    // Drop the static so the next read has to come back through the cache.
    $reflection = new \ReflectionProperty(SupportedEntities::class, 'info');
    $reflection->setValue(NULL, NULL);
    $cached = SupportedEntities::getInfo();

    $this->assertSame(array_keys($built), array_keys($cached));
    $this->assertEquals(
      (string) $built['civicrm_contact']['civicrm entity label'],
      (string) $cached['civicrm_contact']['civicrm entity label'],
    );
    $this->assertSame('Contact', (string) $cached['civicrm_contact']['civicrm entity label']);
    $this->assertSame('display_name', $cached['civicrm_contact']['label property']);
  }

  /**
   * Tests that invalidating the metadata rebuilds the entity information.
   */
  public function testMetadataInvalidationDropsEntityInfo(): void {
    SupportedEntities::getInfo();
    $this->assertNotFalse($this->container->get('cache.civicrm_entity_metadata')->get('civicrm_entity:entity_info'));

    $this->container->get('civicrm_entity.cache_invalidator')->invalidateMetadata();

    $this->assertFalse($this->container->get('cache.civicrm_entity_metadata')->get('civicrm_entity:entity_info'));
    $this->assertNotEmpty(SupportedEntities::getInfo());
  }

  /**
   * Tests that an option list refreshes when an option value is written.
   */
  public function testOptionListsRefreshOnOptionWrites(): void {
    $this->assertNotContains('Probe gender', $this->api()->getOptions('Contact', 'gender_id'));

    $groups = $this->api()->get('OptionGroup', ['name' => 'gender', 'return' => ['id']]);
    $this->api()->save('OptionValue', [
      'option_group_id' => (int) reset($groups)['id'],
      'label' => 'Probe gender',
      'name' => 'probe_gender',
      'value' => 99,
    ]);

    $this->assertContains('Probe gender', $this->api()->getOptions('Contact', 'gender_id'));
  }

  /**
   * Tests that an option list fed by another entity refreshes with it.
   */
  public function testOptionListsRefreshWhenTheirSourceRecordsChange(): void {
    $this->assertNotContains('Probe group', $this->api()->getOptions('GroupContact', 'group_id'));

    $this->api()->save('Group', ['title' => 'Probe group', 'name' => 'probe_group']);

    $this->assertContains('Probe group', $this->api()->getOptions('GroupContact', 'group_id'));
  }

  /**
   * Tests that a CiviCRM cache clear drops the derived metadata.
   *
   * Runs CiviCRM's own system rebuild rather than dispatching an event by
   * name, so the test fails if the subscriber listens for an event CiviCRM
   * never dispatches.
   */
  public function testCivicrmCacheClearDropsDerivedMetadata(): void {
    $map = $this->container->get('civicrm_entity.entity_reference_map');
    $this->assertNotEmpty($map->getReferences('Relationship'));
    $this->assertNotFalse($this->container->get('cache.civicrm_entity_metadata')->get('civicrm_entity:references'));
    $this->primeProbe('field_info', ['entity_field_info']);
    $this->primeProbe('views_data', ['views_data']);
    $this->primeProbe('unrelated', ['civicrm_contact_list']);

    \Civi::rebuild(['system' => TRUE])->execute();

    $this->assertFalse($this->container->get('cache.civicrm_entity_metadata')->get('civicrm_entity:references'));
    $this->assertProbeInvalidated('field_info');
    $this->assertProbeInvalidated('views_data');
    $this->assertProbeValid('unrelated');
  }

  /**
   * Returns the CiviCRM API bridge.
   */
  private function api(): CiviCrmApiInterface {
    return $this->container->get('civicrm_entity.api');
  }

  /**
   * Creates an individual and returns its ID.
   */
  private function createContact(string $first_name, string $job_title = ''): int {
    $result = $this->api()->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => $first_name,
      'last_name' => 'Test',
      'job_title' => $job_title,
    ]);

    return (int) $result['id'];
  }

  /**
   * Creates a relationship between two contacts and returns its ID.
   */
  private function createRelationship(int $contact_a, int $contact_b): int {
    $types = $this->api()->get('RelationshipType', ['options' => ['limit' => 1]]);
    $type = reset($types);

    $result = $this->api()->save('Relationship', [
      'contact_id_a' => $contact_a,
      'contact_id_b' => $contact_b,
      'relationship_type_id' => $type['id'],
    ]);

    return (int) $result['id'];
  }

  /**
   * Writes to the CiviCRM database without going through its API.
   */
  private function writeJobTitleDirectly(int $contact_id, string $job_title): void {
    Database::getConnection('default', 'civicrm_test')
      ->update('civicrm_contact')
      ->fields(['job_title' => $job_title])
      ->condition('id', $contact_id)
      ->execute();
  }

  /**
   * Empties the static entity cache, leaving the persistent one in place.
   */
  private function clearStaticEntityCache(): void {
    $this->container->get('entity.memory_cache')->deleteAll();
  }

  /**
   * Stores a cache item that stands in for anything tagged the same way.
   */
  private function primeProbe(string $name, array $tags): void {
    $this->container->get('cache.default')
      ->set('probe:' . $name, TRUE, CacheBackendInterface::CACHE_PERMANENT, $tags);
  }

  /**
   * Asserts that a probe was invalidated.
   */
  private function assertProbeInvalidated(string $name): void {
    $this->assertFalse(
      $this->container->get('cache.default')->get('probe:' . $name),
      sprintf('The %s probe was invalidated.', $name),
    );
  }

  /**
   * Asserts that a probe was left alone.
   */
  private function assertProbeValid(string $name): void {
    $this->assertNotFalse(
      $this->container->get('cache.default')->get('probe:' . $name),
      sprintf('The %s probe was left alone.', $name),
    );
  }

}
