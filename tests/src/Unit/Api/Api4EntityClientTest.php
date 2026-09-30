<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\Api4MetadataNormalizer;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\Tests\civicrm_entity\Unit\Traits\WriteAdapterCollectionTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests API4 write preparation for CE compatibility fields.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\Api4EntityClient
 */
#[Group('civicrm_entity')]
class Api4EntityClientTest extends TestCase {

  use WriteAdapterCollectionTrait;

  /**
   * Tests that Address compatibility controls do not become record values.
   *
   * @covers ::prepareSaveAction
   */
  public function testAddressControlsConfigureAction(): void {
    $civicrm = $this->createMock(Civicrm::class);
    $civicrm->expects($this->once())->method('initialize');
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn([
      'api3' => 'address',
      'api4' => 'Address',
    ]);
    $mapper = $this->createMock(CiviEntityFieldMapper::class);
    $mapper->expects($this->once())
      ->method('valuesToApi4')
      ->with('address', [
        'contact_id' => 10,
        'location_type_id' => 1,
        'street_address' => '123 Main Street',
      ])
      ->willReturnArgument(1);
    $action = new PreparedActionStub();
    $client = $this->getMockBuilder(Api4EntityClient::class)
      ->setConstructorArgs([
        $civicrm,
        $registry,
        $mapper,
        $this->createStub(Api4MetadataNormalizer::class),
        self::writeAdapters($mapper),
      ])
      ->onlyMethods(['createAction'])
      ->getMock();
    $client->expects($this->once())
      ->method('createAction')
      ->with('Address', 'create')
      ->willReturn($action);

    $prepared = $client->prepareSaveAction('Address', [
      'contact_id' => 10,
      'location_type_id' => 1,
      'street_address' => '123 Main Street',
      'street_parsing' => 1,
      'skip_geocode' => 1,
      'fix_address' => 0,
      'world_region' => 'ignored',
    ], 'create');

    $this->assertSame($action, $prepared);
    $this->assertSame([
      'street_parsing' => TRUE,
      'skip_geocode' => TRUE,
      'fix_address' => FALSE,
    ], $action->controls);
    $this->assertSame([
      'contact_id' => 10,
      'location_type_id' => 1,
      'street_address' => '123 Main Street',
    ], $action->values);
  }

  /**
   * Tests that greeting suppression reaches the API4 Contact BAO values.
   *
   * @covers ::prepareSaveAction
   */
  public function testContactGreetingControlRemainsInValues(): void {
    $civicrm = $this->createMock(Civicrm::class);
    $civicrm->expects($this->once())->method('initialize');
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn([
      'api3' => 'contact',
      'api4' => 'Contact',
    ]);
    $values = [
      'contact_type' => 'Individual',
      'last_name' => 'Example',
      'skip_greeting_processing' => 1,
    ];
    $mapper = $this->createMock(CiviEntityFieldMapper::class);
    $mapper->expects($this->once())
      ->method('valuesToApi4')
      ->with('contact', $values)
      ->willReturnArgument(1);
    $action = new PreparedActionStub();
    $client = $this->getMockBuilder(Api4EntityClient::class)
      ->setConstructorArgs([
        $civicrm,
        $registry,
        $mapper,
        $this->createStub(Api4MetadataNormalizer::class),
        self::writeAdapters($mapper),
      ])
      ->onlyMethods(['createAction'])
      ->getMock();
    $client->expects($this->once())
      ->method('createAction')
      ->with('Contact', 'create')
      ->willReturn($action);

    $client->prepareSaveAction('Contact', $values, 'create');

    $this->assertSame($values, $action->values);
  }

  /**
   * Tests that an existing Contact uses API4 update, never create-with-id.
   *
   * @covers ::prepareSaveAction
   */
  public function testExistingContactUsesUpdateActionAndIdCondition(): void {
    $civicrm = $this->createMock(Civicrm::class);
    $civicrm->expects($this->once())->method('initialize');
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn([
      'api3' => 'contact',
      'api4' => 'Contact',
    ]);
    $mapper = $this->createMock(CiviEntityFieldMapper::class);
    $mapper->expects($this->once())
      ->method('valuesToApi4')
      ->with('contact', [
        'id' => 42,
        'contact_type' => 'Individual',
        'last_name' => 'Updated',
      ])
      ->willReturnArgument(1);
    $action = new PreparedActionStub();
    $client = $this->getMockBuilder(Api4EntityClient::class)
      ->setConstructorArgs([
        $civicrm,
        $registry,
        $mapper,
        $this->createStub(Api4MetadataNormalizer::class),
        self::writeAdapters($mapper),
      ])
      ->onlyMethods(['createAction'])
      ->getMock();
    $client->expects($this->once())
      ->method('createAction')
      ->with('Contact', 'update')
      ->willReturn($action);

    $client->prepareSaveAction('Contact', [
      'id' => 42,
      'contact_type' => 'Individual',
      'last_name' => 'Updated',
    ], 'update');

    $this->assertSame([['id', '=', 42]], $action->where);
    $this->assertSame([
      'contact_type' => 'Individual',
      'last_name' => 'Updated',
    ], $action->values);
  }

  /**
   * Tests that GroupContact history controls configure the action.
   *
   * @covers ::prepareSaveAction
   */
  public function testGroupContactControlsConfigureAction(): void {
    $civicrm = $this->createMock(Civicrm::class);
    $civicrm->expects($this->once())->method('initialize');
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn([
      'api3' => 'group_contact',
      'api4' => 'GroupContact',
    ]);
    $mapper = $this->createMock(CiviEntityFieldMapper::class);
    $mapper->expects($this->once())
      ->method('valuesToApi4')
      ->with('group_contact', ['group_id' => 3, 'contact_id' => 4])
      ->willReturnArgument(1);
    $action = new PreparedActionStub();
    $client = $this->getMockBuilder(Api4EntityClient::class)
      ->setConstructorArgs([
        $civicrm,
        $registry,
        $mapper,
        $this->createStub(Api4MetadataNormalizer::class),
        self::writeAdapters($mapper),
      ])
      ->onlyMethods(['createAction'])
      ->getMock();
    $client->expects($this->once())
      ->method('createAction')
      ->with('GroupContact', 'create')
      ->willReturn($action);

    $client->prepareSaveAction('GroupContact', [
      'group_id' => 3,
      'contact_id' => 4,
      'method' => 'Web',
      'tracking' => 'test',
    ], 'create');

    $this->assertSame(['method' => 'Web', 'tracking' => 'test'], $action->controls);
    $this->assertSame(['group_id' => 3, 'contact_id' => 4], $action->values);
  }

}

/**
 * Minimal API4 action double used by write-preparation tests.
 */
final class PreparedActionStub {

  /**
   * Captured Address action controls.
   */
  public array $controls = [];

  /**
   * Captured record values.
   */
  public array $values = [];

  /**
   * Captured update conditions.
   */
  public array $where = [];

  /**
   * Captures street-parsing configuration.
   */
  public function setStreetParsing(bool $value): self {
    $this->controls['street_parsing'] = $value;
    return $this;
  }

  /**
   * Captures skip-geocode configuration.
   */
  public function setSkipGeocode(bool $value): self {
    $this->controls['skip_geocode'] = $value;
    return $this;
  }

  /**
   * Captures address-fixing configuration.
   */
  public function setFixAddress(bool $value): self {
    $this->controls['fix_address'] = $value;
    return $this;
  }

  /**
   * Captures GroupContact subscription method.
   */
  public function setMethod(string $value): self {
    $this->controls['method'] = $value;
    return $this;
  }

  /**
   * Captures GroupContact tracking value.
   */
  public function setTracking(string $value): self {
    $this->controls['tracking'] = $value;
    return $this;
  }

  /**
   * Captures API4 record values.
   */
  public function setValues(array $values): self {
    $this->values = $values;
    return $this;
  }

  /**
   * Captures API4 update conditions.
   */
  public function addWhere(string $field, string $operator, mixed $value): self {
    $this->where[] = [$field, $operator, $value];
    return $this;
  }

}
