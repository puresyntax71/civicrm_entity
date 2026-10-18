<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm\Civicrm;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\ImmutableConfig;
use Drupal\Core\State\StateInterface;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistry;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Yaml\Yaml;

/**
 * Tests deterministic backend selection.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistry
 */
#[Group('civicrm_entity')]
class CiviEntityCapabilityRegistryTest extends UnitTestCase {

  /**
   * Tests every CRUD action for every checked-in entity in each mode.
   *
   * @covers ::getBackend
   * @covers ::supportsApi4
   */
  #[AllowMockObjectsWithoutExpectations]
  #[DataProvider('backendModeProvider')]
  public function testAllEntityActionBackends(string $mode): void {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn($mode);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturn([]);

    $registry = $this->getMockBuilder(CiviEntityCapabilityRegistry::class)
      ->setConstructorArgs([
        $this->createStub(Civicrm::class),
        $configFactory,
        $state,
      ])
      ->onlyMethods(['hasApi4Action', 'isApi4EntityAvailable'])
      ->getMock();
    $registry->expects($this->any())->method('hasApi4Action')->willReturn(TRUE);
    $registry->expects($this->any())->method('isApi4EntityAvailable')->willReturn(TRUE);

    $api3Only = ['membership_payment', 'participant_payment', 'recurring_entity'];
    $readOnly = ['entity_financial_trxn', 'financial_trxn', 'line_item', 'mailing_job'];
    $api3Operations = [
      'activity' => ['delete'],
      'entity_tag' => ['create', 'update', 'delete'],
      'group' => ['delete'],
      'participant' => ['delete'],
      'participant_status_type' => ['delete'],
      'payment_processor_type' => ['delete'],
      'pledge' => ['delete'],
    ];
    foreach ($registry->getDefinitions() as $entity => $definition) {
      foreach (['get', 'create', 'update', 'delete'] as $operation) {
        $api4Only = $mode === 'api4_native';
        $expected = match (TRUE) {
          $mode === 'api3' => 'api3',
          // No API4 entity exists at all, in any mode.
          in_array($entity, $api3Only, TRUE) => $api4Only ? 'unsupported' : 'api3',
          // The remaining three vetoes are certification policy, and
          // api4_native certifies nothing: with the action available it uses
          // API4 for every entity CiviCRM exposes one for.
          $mode === 'api4_native' => 'api4',
          $operation !== 'get' && in_array($entity, $readOnly, TRUE) => $api4Only ? 'unsupported' : 'api3',
          in_array($operation, $api3Operations[$entity] ?? [], TRUE) => $api4Only ? 'unsupported' : 'api3',
          default => 'api4',
        };
        $this->assertSame($expected, $registry->getBackend($entity, $operation), "$entity.$operation in $mode mode");
      }
    }
  }

  /**
   * Provides expected operation routing by backend mode.
   */
  public static function backendModeProvider(): array {
    return [
      'api3 compatibility' => ['api3'],
      'automatic' => ['auto'],
      'api4 native' => ['api4_native'],
    ];
  }

  /**
   * Tests that API3-only request shapes are selected before execution.
   *
   * @covers ::getApi4RequestFallbackReason
   * @covers ::getBackendForRequest
   */
  #[DataProvider('requestFallbackProvider')]
  #[AllowMockObjectsWithoutExpectations]
  public function testRequestAwareFallback(string $mode, string $entity, string $operation, array $params, string $expected): void {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn($mode);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturn([]);
    $registry = $this->getMockBuilder(CiviEntityCapabilityRegistry::class)
      ->setConstructorArgs([$this->createStub(Civicrm::class), $configFactory, $state])
      ->onlyMethods(['hasApi4Action', 'isApi4EntityAvailable'])
      ->getMock();
    $registry->method('hasApi4Action')->willReturn(TRUE);
    $registry->method('isApi4EntityAvailable')->willReturn(TRUE);

    $this->assertSame($expected, $registry->getBackendForRequest($entity, $operation, $params));
    $this->assertNotNull($registry->getApi4RequestFallbackReason($entity, $operation, $params));
  }

  /**
   * Provides legacy request shapes which must not silently change behavior.
   */
  public static function requestFallbackProvider(): array {
    return [
      'auto scheduled mailing' => ['auto', 'mailing', 'create', ['scheduled_date' => '2030-01-01'], 'api3'],
      'participant fee line item' => ['auto', 'participant', 'create', ['fee_level' => 'General'], 'api3'],
      'membership financial workflow' => ['auto', 'membership', 'update', ['id' => 1, 'contribution_id' => 2], 'api3'],
      'bulk entity tag' => ['auto', 'entity_tag', 'create', ['entity_id' => [1, 2], 'tag_id' => 3], 'api3'],
      'bulk group contact' => ['auto', 'group_contact', 'create', ['contact_id.1' => 2, 'group_id' => 3], 'api3'],
      'contact restore' => ['auto', 'contact', 'delete', ['id' => 1, 'restore' => 1], 'api3'],
      'group contact hard delete' => ['auto', 'group_contact', 'delete', ['id' => 1, 'skip_undelete' => 1], 'api3'],
      'membership preserve contribution' => [
        'auto', 'membership', 'delete',
        ['id' => 1, 'preserve_contribution' => 1], 'api3',
      ],
      'custom field option update' => [
        'auto', 'custom_field', 'update',
        ['id' => 1, 'option_values' => ['Yes']], 'api3',
      ],
      'nested loc block write' => ['auto', 'loc_block', 'create', ['address' => ['street_address' => '1 Main']], 'api3'],
      'membership active query' => ['auto', 'membership', 'get', ['active_only' => 1], 'api3'],
      'relationship pseudo query' => ['auto', 'relationship', 'get', ['contact_id' => 1], 'api3'],
      'nested loc block return' => ['auto', 'loc_block', 'get', ['return' => ['address']], 'api3'],
      'keyed nested loc block return' => ['auto', 'loc_block', 'get', ['return' => ['address' => 1]], 'api3'],
      'case tag query' => ['auto', 'case', 'get', ['tag_id' => 1], 'api3'],
    ];
  }

  /**
   * Tests that recorded configuration drift is selected before API execution.
   *
   * @covers ::getBackend
   */
  public function testConfigurationDriftForcesApi3InAutoMode(): void {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn('auto');
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')
      ->willReturn($config);
    $state = $this->createStub(StateInterface::class);
    $state->method('get')
      ->willReturn(['campaign']);

    $registry = new CiviEntityCapabilityRegistry(
      $this->createStub(Civicrm::class),
      $configFactory,
      $state,
    );

    $this->assertCount(53, $registry->getDefinitions());
    $this->assertSame('Grant', $registry->getDefinition('grant')['api4']);
    $this->assertSame('civigrant', $registry->getDefinition('grant')['provider']);
    $this->assertSame(
      CiviEntityCapabilityRegistryInterface::API3,
      $registry->getBackend('Campaign', 'get'),
    );
  }

  /**
   * An entity outside the checked-in maps must keep working.
   *
   * Civicrm_entity.api is a public service and has always accepted any
   * CiviCRM entity name, so an undeclared entity must not throw. It uses API4
   * when Core exposes it, API3 otherwise, and because nothing certifies its
   * write semantics its writes stay on API3.
   *
   * @covers ::getDefinition
   * @covers ::supportsApi4
   * @covers ::getBackend
   */
  #[AllowMockObjectsWithoutExpectations]
  #[DataProvider('discoveredEntityProvider')]
  public function testUndeclaredEntitiesPassThrough(
    string $name,
    ?string $expectedApi4,
    string $expectedRead,
    string $expectedWrite,
  ): void {
    $registry = $this->registry('auto', ['OptionGroup', 'MessageTemplate']);

    $definition = $registry->getDefinition($name);
    $this->assertTrue($definition['discovered'], $name . ' should not be a checked-in entity');
    $this->assertSame($expectedApi4, $definition['api4']);
    $this->assertSame($expectedRead, $registry->getBackend($name, 'get'));
    $this->assertSame($expectedWrite, $registry->getBackend($name, 'create'));
    $this->assertSame($expectedWrite, $registry->getBackend($name, 'delete'));
  }

  /**
   * Provides undeclared entity names and their expected routing.
   */
  public static function discoveredEntityProvider(): array {
    return [
      'API4 name resolves directly' => ['OptionGroup', 'OptionGroup', 'api4', 'api3'],
      'snake case resolves to API4' => ['option_group', 'OptionGroup', 'api4', 'api3'],
      'drupal prefix is stripped' => ['civicrm_message_template', 'MessageTemplate', 'api4', 'api3'],
      'unknown to API4 stays on API3' => ['NotARealEntity', NULL, 'api3', 'api3'],
    ];
  }

  /**
   * API4 native mode has no API3 to fall back to on a request shape.
   *
   * Every reason getApi4RequestFallbackReason() reports is an argument for
   * routing that request to API3. There is no such route here, and the mode
   * does not promise API3 semantics, so the shape of the request must not
   * change the answer.
   *
   * @covers ::getApi4RequestFallbackReason
   * @covers ::getBackendForRequest
   */
  #[AllowMockObjectsWithoutExpectations]
  public function testNativeModeIgnoresLegacyRequestShapes(): void {
    $registry = $this->registry('api4_native');
    $shapes = [
      ['mailing', 'create', ['scheduled_date' => '2030-01-01']],
      ['participant', 'create', ['fee_level' => 'General']],
      ['entity_tag', 'create', ['entity_id' => [1, 2], 'tag_id' => 3]],
      ['group_contact', 'create', ['contact_id.1' => 2, 'group_id' => 3]],
      ['contact', 'delete', ['id' => 1, 'restore' => 1]],
      ['membership', 'delete', ['id' => 1, 'preserve_contribution' => 1]],
      ['custom_field', 'update', ['id' => 1, 'option_values' => ['Yes']]],
      ['loc_block', 'create', ['address' => ['street_address' => '1 Main']]],
      ['membership', 'get', ['active_only' => 1]],
      ['loc_block', 'get', ['return' => ['address']]],
      ['case', 'get', ['tag_id' => 1]],
    ];
    foreach ($shapes as [$entity, $operation, $params]) {
      $this->assertNull(
        $registry->getApi4RequestFallbackReason($entity, $operation, $params),
        "$entity.$operation must not report an API3 fallback reason in api4_native",
      );
      $this->assertSame(
        'api4',
        $registry->getBackendForRequest($entity, $operation, $params),
        "$entity.$operation must stay on API4 in api4_native",
      );
    }
  }

  /**
   * Native mode writes an undeclared entity CiviCRM exposes an action for.
   *
   * `auto` routes writes to API3 when no checked-in entry certifies the
   * entity's write semantics. Native certifies nothing in the first place, so
   * live availability is the whole test.
   *
   * @covers ::getBackend
   * @covers ::supportsApi4
   */
  #[AllowMockObjectsWithoutExpectations]
  public function testNativeModeWritesUndeclaredEntities(): void {
    $registry = $this->registry('api4_native', ['OptionGroup']);
    $this->assertTrue($registry->getDefinition('OptionGroup')['discovered']);
    $this->assertSame('api4', $registry->getBackend('OptionGroup', 'get'));
    $this->assertSame('api4', $registry->getBackend('OptionGroup', 'create'));

    // Discovery still decides: an entity API4 does not expose is unsupported
    // rather than quietly routed to API3.
    $this->assertSame('unsupported', $registry->getBackend('NotARealEntity', 'get'));
    $this->assertSame('unsupported', $registry->getBackend('NotARealEntity', 'create'));
  }

  /**
   * A checked-in entity must never be treated as discovered.
   *
   * @covers ::getDefinition
   */
  #[AllowMockObjectsWithoutExpectations]
  public function testCheckedInEntitiesAreNotDiscovered(): void {
    $registry = $this->registry('auto', ['Contact']);
    $definition = $registry->getDefinition('Contact');
    $this->assertFalse($definition['discovered']);
    $this->assertSame('Contact', $definition['api4']);
  }

  /**
   * A missing or unrecognised setting runs as the fallback mode, api3.
   *
   * Install config ships api3 and civicrm_entity_update_11001() pins existing
   * sites to it, so a configuration object that has lost the key must not
   * change routing. Until 2026-09-01 the fallback was `auto`, which did.
   *
   * @covers ::getMode
   */
  #[DataProvider('fallbackModeProvider')]
  public function testMissingOrUnknownModeFallsBackToApi3(?string $configured): void {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn($configured);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $registry = new CiviEntityCapabilityRegistry(
      $this->createStub(Civicrm::class),
      $configFactory,
      $this->createStub(StateInterface::class),
    );

    $this->assertSame(CiviEntityCapabilityRegistryInterface::MODE_FALLBACK, $registry->getMode());
    $this->assertSame(CiviEntityCapabilityRegistryInterface::MODE_API3, $registry->getMode());
  }

  /**
   * A new installation is configured with api4_native, not with the fallback.
   *
   * These are two different values on purpose, and nothing else in the
   * codebase states it: a fresh site takes API4's own field names because it
   * has no configuration to keep compatible, while an object with no
   * `api_backend` key takes `api3` because a missing key means it was written
   * before the key existed -- an upgraded site. Asserting the inequality is
   * the point. An edit that makes the two agree has silently changed which
   * schema one of those two kinds of site runs, and no other test would
   * notice: the kernel and browser suites both pin their mode explicitly.
   *
   * Reads the shipped YAML rather than installing it, so the guard costs
   * nothing and lives in the fast suite.
   */
  public function testShippedInstallConfigurationIsApi4Native(): void {
    $settings = Yaml::parseFile(
      __DIR__ . '/../../../../config/install/civicrm_entity.settings.yml',
    );

    $this->assertSame(
      CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE,
      $settings['api_backend'],
      'config/install must ship api4_native for new installations.',
    );
    $this->assertContains(
      $settings['api_backend'],
      CiviEntityCapabilityRegistryInterface::MODES,
      'The shipped backend must be one the schema and registry accept.',
    );
    $this->assertNotSame(
      CiviEntityCapabilityRegistryInterface::MODE_FALLBACK,
      $settings['api_backend'],
      'The shipped default and the missing-key fallback are deliberately different; see MODE_FALLBACK.',
    );
  }

  /**
   * Settings that must resolve to the fallback mode.
   */
  public static function fallbackModeProvider(): array {
    return [
      'absent' => [NULL],
      'empty' => [''],
      'unrecognised' => ['api5'],
    ];
  }

  /**
   * A multi-record group's records route to API4 in both API4 modes.
   *
   * The group is named Field on purpose: compacted, `Custom_Field` reads as
   * CustomField, and must still resolve to the group's records.
   *
   * @covers ::getDefinition
   * @covers ::getBackend
   */
  #[AllowMockObjectsWithoutExpectations]
  #[DataProvider('backendModeProvider')]
  public function testCustomRecordEntitiesRouteToApi4(string $mode): void {
    $registry = $this->registry($mode, NULL, ['getCustomRecordGroup']);
    $registry->method('getCustomRecordGroup')->willReturnCallback(
      static fn(string $entity): ?array => $entity === 'Custom_Field'
        ? ['name' => 'Field', 'api4' => 'Custom_Field', 'fields' => ['custom_5' => 'title']]
        : NULL,
    );

    $definition = $registry->getDefinition('Custom_Field');
    $this->assertSame('Custom_Field', $definition['api3']);
    $this->assertSame('Custom_Field', $definition['api4']);
    $this->assertSame('Field', $definition['custom_record']);
    $this->assertFalse($definition['discovered']);

    foreach (['get', 'create', 'update', 'delete'] as $operation) {
      $this->assertSame($mode === 'api3' ? 'api3' : 'api4', $registry->getBackend('Custom_Field', $operation), "Custom_Field.$operation in $mode mode");
    }
    // The core entities keep their own definitions.
    $this->assertSame('custom_field', $registry->getDefinition('CustomField')['api3']);
    $this->assertSame('custom_field', $registry->getDefinition('custom_field')['api3']);
    $this->assertArrayNotHasKey('custom_record', $registry->getDefinition('custom_field'));
  }

  /**
   * Only the `Custom_` spelling asks CiviCRM for a group.
   *
   * Every definition lookup passes through the check, so any other name must
   * be answered without booting CiviCRM.
   *
   * @covers ::getCustomRecordGroup
   */
  public function testOnlyCustomPrefixLooksUpGroups(): void {
    $civicrm = $this->createMock(Civicrm::class);
    $civicrm->expects($this->never())->method('initialize');
    $config = $this->createStub(ImmutableConfig::class);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $registry = new CiviEntityCapabilityRegistry($civicrm, $configFactory, $this->createStub(StateInterface::class));

    foreach (['Custom_', 'custom_field', 'CustomField', 'custom_value', 'contact', 'CUSTOM_awards'] as $entity) {
      $this->assertNull($registry->getCustomRecordGroup($entity), $entity);
    }
  }

  /**
   * Builds a registry whose API4 discovery is limited to the given names.
   *
   * Passing NULL means every API4 entity is available, which is what the
   * mode-routing tests want: they are asserting policy, not discovery.
   */
  private function registry(string $mode, ?array $availableApi4Entities = NULL, array $extraMockedMethods = []) {
    $config = $this->createStub(ImmutableConfig::class);
    $config->method('get')->willReturn($mode);
    $configFactory = $this->createStub(ConfigFactoryInterface::class);
    $configFactory->method('get')->willReturn($config);
    $state = $this->createStub(StateInterface::class);
    $state->method('get')->willReturn([]);

    $registry = $this->getMockBuilder(CiviEntityCapabilityRegistry::class)
      ->setConstructorArgs([$this->createStub(Civicrm::class), $configFactory, $state])
      ->onlyMethods(['hasApi4Action', 'isApi4EntityAvailable', ...$extraMockedMethods])
      ->getMock();
    $registry->method('hasApi4Action')->willReturn(TRUE);
    $registry->method('isApi4EntityAvailable')->willReturnCallback(
      static fn(string $entity): bool => $availableApi4Entities === NULL
        || in_array($entity, $availableApi4Entities, TRUE),
    );
    return $registry;
  }

}
