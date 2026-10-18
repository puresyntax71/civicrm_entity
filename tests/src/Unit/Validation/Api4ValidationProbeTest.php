<?php

namespace Drupal\Tests\civicrm_entity\Unit\Validation;

use Civi\Api4\Generic\BasicCreateAction;
use Civi\Api4\Generic\DAOCreateAction;
use Civi\Api4\Generic\DAOUpdateAction;
use Civi\Api4\Generic\Result;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\civicrm_entity\Validation\Api4ValidationProbe;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the gate deciding which API4 actions are safe to probe.
 *
 * The probe validates by executing a real API4 write action and aborting on
 * the validation event. That is only safe for action flows which are known to
 * dispatch civi.api4.validate BEFORE persisting anything. An action which
 * overrides _run() may write first, so it must never be probed.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Validation\Api4ValidationProbe
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class Api4ValidationProbeTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * Only Core flows that validate before writing may be probed.
   *
   * @covers ::isAuditedAction
   */
  #[DataProvider('auditedActionProvider')]
  public function testOnlyPreWriteActionsAreProbed(string $class, bool $expected, string $why): void {
    $probe = new Api4ValidationProbe(
      $this->createStub(Api4EntityClient::class),
      $this->createStub(CiviEntityCapabilityRegistryInterface::class),
      $this->createStub(CiviEntityFieldMapper::class),
    );
    $method = new \ReflectionMethod($probe, 'isAuditedAction');
    $this->assertSame($expected, $method->invoke($probe, new $class('Contact', 'create')), $why);
  }

  /**
   * Provides action classes and whether the probe may execute them.
   */
  public static function auditedActionProvider(): array {
    return [
      'DAO create validates first' => [
        DAOCreateAction::class, TRUE,
        'DAOCreateAction::_run() calls validateValues() before writeObjects().',
      ],
      'basic create validates first' => [
        BasicCreateAction::class, TRUE,
        'BasicCreateAction::_run() calls validateValues() before writeRecord().',
      ],
      'DAO update validates first' => [
        DAOUpdateAction::class, TRUE,
        'DAOUpdateAction inherits AbstractUpdateAction::_run(), which validates first.',
      ],
      'an overridden create must not be probed' => [
        OverriddenCreateAction::class, FALSE,
        'An action which overrides _run() may persist before the validation event.',
      ],
      'an overridden update must not be probed' => [
        OverriddenUpdateAction::class, FALSE,
        'An action which overrides _run() may persist before the validation event.',
      ],
    ];
  }

  /**
   * A backend that is not API4 must not construct or execute anything.
   *
   * @covers ::validate
   */
  public function testNonApi4BackendIsNeverProbed(): void {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getBackendForRequest')
      ->willReturn(CiviEntityCapabilityRegistryInterface::API3);
    $client = $this->createMock(Api4EntityClient::class);
    $client->expects($this->never())->method('prepareSaveAction');

    $probe = new Api4ValidationProbe(
      $client,
      $registry,
      $this->createStub(CiviEntityFieldMapper::class),
    );

    $this->assertSame([], $probe->validate('contact', 'create', ['last_name' => 'X']));
  }

  /**
   * Only create and update are probed; delete must never execute.
   *
   * @covers ::validate
   */
  #[DataProvider('unprobedOperationProvider')]
  public function testOnlyWriteOperationsAreProbed(string $operation): void {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getBackendForRequest')
      ->willReturn(CiviEntityCapabilityRegistryInterface::API4);
    $client = $this->createMock(Api4EntityClient::class);
    $client->expects($this->never())->method('prepareSaveAction');

    $probe = new Api4ValidationProbe(
      $client,
      $registry,
      $this->createStub(CiviEntityFieldMapper::class),
    );

    $this->assertSame([], $probe->validate('contact', $operation, ['id' => 1]));
  }

  /**
   * Provides operations which must not reach the probe.
   */
  public static function unprobedOperationProvider(): array {
    return [['delete'], ['get'], ['count']];
  }

  /**
   * An unaudited action returns no errors and is never executed.
   *
   * @covers ::validate
   */
  public function testUnauditedActionIsNotExecuted(): void {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getBackendForRequest')
      ->willReturn(CiviEntityCapabilityRegistryInterface::API4);
    $registry->method('getDefinition')
      ->willReturn(['api3' => 'relationship', 'api4' => 'Relationship']);

    $action = new OverriddenCreateAction('Relationship', 'create');
    $client = $this->createMock(Api4EntityClient::class);
    $client->method('prepareSaveAction')->willReturn($action);

    $probe = new Api4ValidationProbe(
      $client,
      $registry,
      $this->createStub(CiviEntityFieldMapper::class),
    );

    $this->assertSame([], $probe->validate('relationship', 'create', ['contact_id_a' => 1]));
    $this->assertFalse($action->executed, 'An unaudited action must never be executed by the probe.');
  }

}

/**
 * A create action which overrides _run(), as several Core entities do.
 */
class OverriddenCreateAction extends DAOCreateAction {

  /**
   * Whether _run() was reached.
   */
  public bool $executed = FALSE;

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps, PSR2.Methods.MethodDeclaration.Underscore
  public function _run(Result $result) {
    $this->executed = TRUE;
  }

}

/**
 * An update action which overrides _run().
 */
class OverriddenUpdateAction extends DAOUpdateAction {

  /**
   * Whether _run() was reached.
   */
  public bool $executed = FALSE;

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps, PSR2.Methods.MethodDeclaration.Underscore
  public function _run(Result $result) {
    $this->executed = TRUE;
  }

}
