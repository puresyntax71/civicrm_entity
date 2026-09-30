<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api\Write;

use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\civicrm_entity\Api\Write\AddressWriteAdapter;
use Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection;
use Drupal\Tests\civicrm_entity\Unit\Traits\WriteAdapterCollectionTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests the write-adapter collection and what the module registers in it.
 *
 * An adapter the container does not know about is not an error: the client
 * finds no adapter for the entity and writes the record as API4 receives it,
 * silently, without the API3 behaviour the adapter exists to reproduce. So
 * beyond the lookup itself, this pins the registration: the services carrying
 * the tag are exactly the adapter classes on disk, and each adapter declares
 * the compatibility fields it declared when the list lived on the registry.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class Api4WriteAdapterCollectionTest extends TestCase {

  use WriteAdapterCollectionTrait;

  /**
   * The tag the container collects adapters by.
   */
  private const string TAG = 'civicrm_entity.api4_write_adapter';

  /**
   * Stable fields each adapter implements, as the registry once declared them.
   *
   * A verbatim copy of the CiviEntityCapabilityRegistry::API4_ADAPTER_FIELDS
   * constant that the adapters replaced. The audit reports these, so an
   * adapter that lost a name here would change the audit's answer.
   */
  private const array ADAPTER_FIELDS = [
    'action_schedule' => [
      'mapping_id',
    ],
    'activity' => [
      'assignee_contact_id',
      'target_contact_id',
      'source_contact_id',
      'case_id',
      'assignee_id',
      'target_id',
      'activity_name',
      'activity_label',
      'duration_minutes',
      'skipRecentView',
    ],
    'address' => [
      'street_parsing',
      'skip_geocode',
      'fix_address',
      'world_region',
    ],
    'contact' => [
      'current_employer',
      'dupe_check',
      'skip_greeting_processing',
    ],
    'case' => [
      'contact_id',
      'creator_id',
      'medium_id',
      'orig_contact_id',
      'case_type',
      'move_to_trash',
    ],
    'contribution' => [
      'payment_processor',
      'note',
      'soft_credit_to',
      'honor_contact_id',
      'honor_type_id',
      'skipRecentView',
      'skipLineItem',
      'batch_id',
      'refund_trxn_id',
      'card_type_id',
    ],
    'custom_field' => [
      'option_values',
    ],
    'membership' => [
      'skipStatusCal',
      'num_terms',
    ],
    'payment_processor' => [
      'financial_account_id',
    ],
    'pledge_payment' => [
      'option.create_new',
    ],
    'relationship' => [
      'is_current_employer',
      'relationship_type',
    ],
    'group_contact' => [
      'method',
      'tracking',
    ],
    // These four adapters validate or derive; they add no field of their own.
    'loc_block' => [],
    'mailing' => [],
    'participant' => [],
    'pledge' => [],
  ];

  /**
   * Adapters are found by the entity they name, and nothing else.
   *
   * @covers ::get
   * @covers ::getAdapterFields
   */
  public function testLooksUpByApi3EntityName(): void {
    $collection = new Api4WriteAdapterCollection([new AddressWriteAdapter()]);

    $this->assertInstanceOf(AddressWriteAdapter::class, $collection->get('address'));
    $this->assertNull($collection->get('Address'));
    $this->assertNull($collection->get('nothing'));
    $this->assertSame([], $collection->getAdapterFields('nothing'));
  }

  /**
   * The container's iterator is not consumed until something is looked up.
   *
   * The container hands the tagged services over lazily; consuming them in
   * the constructor would instantiate every adapter each time the API4 client
   * is built.
   *
   * @covers ::__construct
   * @covers ::get
   */
  public function testIndexesLazily(): void {
    $consumed = FALSE;
    $adapters = (function () use (&$consumed) {
      $consumed = TRUE;
      yield new AddressWriteAdapter();
    })();
    $collection = new Api4WriteAdapterCollection($adapters);

    $this->assertFalse($consumed);
    $this->assertNotNull($collection->get('address'));
    $this->assertTrue($consumed);
    // A second lookup reads the index, not the exhausted generator.
    $this->assertNotNull($collection->get('address'));
  }

  /**
   * Two adapters for one entity is a wiring mistake and says so.
   *
   * @covers ::get
   */
  public function testRejectsTwoAdaptersForOneEntity(): void {
    $collection = new Api4WriteAdapterCollection([new AddressWriteAdapter(), new AddressWriteAdapter()]);

    $this->expectException(\LogicException::class);
    $this->expectExceptionMessage('Two API4 write adapters claim the entity "address"');
    $collection->get('address');
  }

  /**
   * Every shipped adapter declares the fields the registry used to declare.
   *
   * @covers ::getAdapterFields
   */
  public function testShippedAdaptersDeclareTheirFields(): void {
    $collection = self::writeAdapters($this->createStub(CiviEntityFieldMapper::class));

    foreach (self::ADAPTER_FIELDS as $entity => $fields) {
      $this->assertNotNull($collection->get($entity), "$entity has an adapter");
      $this->assertSame($fields, $collection->getAdapterFields($entity), $entity);
    }
    $served = [];
    foreach (self::writeAdapterClasses() as $class) {
      $served[] = $collection->get(self::entityOf($collection, $class))::class;
    }
    $this->assertSame(self::writeAdapterClasses(), $served, 'every shipped adapter is reachable by its entity');
    $this->assertCount(count(self::writeAdapterClasses()), self::ADAPTER_FIELDS, 'ADAPTER_FIELDS lists every adapter');
  }

  /**
   * The services file registers exactly the adapter classes on disk.
   *
   * The two lists have to agree with each other and with the trait's list, so
   * an adapter added to src/Api/Write without a service entry -- or a service
   * pointing at a class that no longer exists -- fails here rather than
   * quietly writing records without compatibility.
   */
  public function testEveryAdapterOnDiskIsRegistered(): void {
    $module = dirname(__DIR__, 5);

    $tagged = [];
    foreach (Yaml::parseFile($module . '/civicrm_entity.services.yml')['services'] as $id => $definition) {
      foreach ($definition['tags'] ?? [] as $tag) {
        if (($tag['name'] ?? NULL) === self::TAG) {
          $tagged[$id] = $definition['class'];
        }
      }
    }
    $onDisk = array_map(
      static fn(string $path): string => 'Drupal\\civicrm_entity\\Api\\Write\\' . basename($path, '.php'),
      glob($module . '/src/Api/Write/*WriteAdapter.php'),
    );

    $expected = self::writeAdapterClasses();
    sort($expected);
    $registered = array_values($tagged);
    sort($registered);
    sort($onDisk);
    $this->assertSame($expected, $registered, 'services tagged ' . self::TAG);
    $this->assertSame($expected, $onDisk, 'adapter classes under src/Api/Write');
    foreach ($tagged as $id => $class) {
      $this->assertMatchesRegularExpression('/^civicrm_entity\.api4_write_adapter\.[a-z_]+$/', $id, $class);
    }
  }

  /**
   * Finds the entity name a shipped adapter class answers to.
   */
  private static function entityOf(Api4WriteAdapterCollection $collection, string $class): string {
    foreach (array_keys(self::ADAPTER_FIELDS) as $entity) {
      if ($collection->get($entity) instanceof $class) {
        return $entity;
      }
    }
    throw new \LogicException("$class serves no entity in ADAPTER_FIELDS.");
  }

}
