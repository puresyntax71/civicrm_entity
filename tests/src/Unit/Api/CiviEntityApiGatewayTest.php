<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm_entity\Api\Api3EntityClient;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\CiviEntityApiGateway;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\Core\Cache\MemoryBackend;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Drupal\Component\Datetime\Time;
use Psr\Log\NullLogger;

/**
 * @coversDefaultClass \Drupal\civicrm_entity\Api\CiviEntityApiGateway
 */
#[Group('civicrm_entity')]
class CiviEntityApiGatewayTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * Registers CiviCRM's loader for the legacy structural type constants.
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * The API3-backed modes hand back live metadata untouched.
   *
   * Both modes read their metadata from API3. A previous manifest overlay
   * reverted CiviCRM's own schema changes silently: a retyped field, a new
   * foreign key, or a multi-value field came back with its frozen shape.
   * The checked-in manifest now answers only when live metadata cannot.
   *
   * The hostile field below carries a manifest-certified name with a structure
   * the manifest disagrees with, which is exactly the shape of a CiviCRM
   * upgrade. It has to survive.
   *
   * @covers ::getFields
   */
  #[DataProvider('api3BackedModeProvider')]
  public function testCompatibilityModesReturnLiveApi3Metadata(string $mode): void {
    $live = [
      'id' => ['name' => 'id', 'type' => 1],
      // 'title' is certified for campaign as a plain string. Pretend a newer
      // CiviCRM made it an entity reference.
      'title' => [
        'name' => 'title',
        'type' => \CRM_Utils_Type::T_INT,
        'FKClassName' => 'CRM_Contact_DAO_Contact',
        'serialize' => TRUE,
      ],
      'brand_new_field' => ['name' => 'brand_new_field', 'type' => 2],
    ];
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getMode')->willReturn($mode);
    $registry->method('getBackend')->willReturn(CiviEntityCapabilityRegistryInterface::API3);
    $registry->method('isProviderAvailable')->willReturn(TRUE);
    $registry->method('getDefinition')->willReturn(['api3' => 'campaign', 'api4' => 'Campaign']);
    // A stub, not a mock: this asserts what comes back, not how many times the
    // client was asked.
    $api3 = $this->createStub(Api3EntityClient::class);
    $api3->method('getFields')->willReturn($live);
    $gateway = new CiviEntityApiGateway(
      $registry,
      $api3,
      $this->createStub(Api4EntityClient::class),
      $this->createStub(CiviEntityFieldMapper::class),
      new CiviEntitySchemaManifest(),
      new NullLogger(),
      new MemoryBackend(new Time()),
    );

    $fields = $gateway->getFields('campaign', 'create');

    $this->assertSame($live, $fields, 'Live API3 metadata must reach Drupal unmodified in ' . $mode);
    $this->assertSame(
      \CRM_Utils_Type::T_INT,
      $fields['title']['type'],
      'A CiviCRM retype must not be reverted in ' . $mode,
    );
    $this->assertArrayHasKey('brand_new_field', $fields, $mode);
  }

  /**
   * Provides the modes whose metadata comes from API3.
   */
  public static function api3BackedModeProvider(): array {
    return [
      'api3' => ['api3'],
      'auto' => ['auto'],
    ];
  }

  /**
   * Proves an attempted API4 operation is never retried through API3.
   *
   * @covers ::get
   */
  public function testApi4FailureDoesNotRetryApi3(): void {
    $registry = $this->createMock(CiviEntityCapabilityRegistryInterface::class);
    // Every entity's provider is enabled; the provider gate is not under test.
    $registry->method('isProviderAvailable')->willReturn(TRUE);
    $registry->expects($this->once())
      ->method('getBackend')
      ->with('campaign', 'get')
      ->willReturn(CiviEntityCapabilityRegistryInterface::API4);
    $registry->method('getMode')->willReturn('auto');

    $api3 = $this->createMock(Api3EntityClient::class);
    $api3->expects($this->never())->method('get');
    $api4 = $this->createMock(Api4EntityClient::class);
    $api4->expects($this->once())
      ->method('get')
      ->willThrowException(new \RuntimeException('API4 failed after dispatch'));

    $gateway = new CiviEntityApiGateway(
      $registry,
      $api3,
      $api4,
      $this->createStub(CiviEntityFieldMapper::class),
      new CiviEntitySchemaManifest(),
      new NullLogger(),
      new MemoryBackend(new Time()),
    );

    $this->expectExceptionMessage('API4 failed after dispatch');
    $gateway->get('campaign');
  }

  /**
   * Proves a legacy contact_id is normalized and dispatched as API4 update.
   *
   * @covers ::save
   */
  public function testExistingContactDispatchesApi4Update(): void {
    $registry = $this->createMock(CiviEntityCapabilityRegistryInterface::class);
    // Every entity's provider is enabled; the provider gate is not under test.
    $registry->method('isProviderAvailable')->willReturn(TRUE);
    $registry->method('getDefinition')->with('contact')->willReturn([
      'api3' => 'contact',
      'api4' => 'Contact',
    ]);
    $registry->expects($this->once())
      ->method('getBackendForRequest')
      ->with('contact', 'update', ['last_name' => 'Updated', 'id' => 42])
      ->willReturn(CiviEntityCapabilityRegistryInterface::API4);
    $api3 = $this->createMock(Api3EntityClient::class);
    $api3->expects($this->never())->method('save');
    $api4 = $this->createMock(Api4EntityClient::class);
    $api4->expects($this->once())
      ->method('save')
      ->with('contact', ['last_name' => 'Updated', 'id' => 42], 'update')
      ->willReturn(['id' => 42, 'values' => [42 => ['id' => 42]]]);
    $gateway = new CiviEntityApiGateway(
      $registry,
      $api3,
      $api4,
      $this->createStub(CiviEntityFieldMapper::class),
      new CiviEntitySchemaManifest(),
      new NullLogger(),
      new MemoryBackend(new Time()),
    );

    $result = $gateway->save('contact', ['last_name' => 'Updated', 'contact_id' => 42]);

    $this->assertSame(42, $result['id']);
  }

}
