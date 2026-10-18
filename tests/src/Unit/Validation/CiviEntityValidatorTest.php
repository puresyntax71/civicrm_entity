<?php

namespace Drupal\Tests\civicrm_entity\Unit\Validation;

use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\civicrm_entity\Validation\Api4ValidationProbe;
use Drupal\civicrm_entity\Validation\CiviEntityValidator;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests CE-owned API4-compatible validation.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Validation\CiviEntityValidator
 */
#[Group('civicrm_entity')]
class CiviEntityValidatorTest extends TestCase {

  /**
   * Loads the legacy structural type constants used by frozen field metadata.
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    if (!class_exists('CRM_Utils_Type')) {
      require_once dirname(DRUPAL_ROOT)
        . '/vendor/civicrm/civicrm-core/CRM/Utils/Type.php';
    }
  }

  /**
   * Tests that unsupported writes are reported as validation errors.
   *
   * @covers ::validate
   */
  public function testUnsupportedWriteIsReportedAsValidationError(): void {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn([
      'api3' => 'membership_payment',
      'api4' => NULL,
    ]);
    $registry->method('getBackendForRequest')->willReturn(
      CiviEntityCapabilityRegistryInterface::UNSUPPORTED,
    );
    $registry->method('getApi4RequestFallbackReason')->willReturn(NULL);
    $validator = new CiviEntityValidator(
      $this->createStub(CiviEntityApiGatewayInterface::class),
      $registry,
      $this->createStub(CiviEntityFieldMapper::class),
      $this->createStub(Api4ValidationProbe::class),
    );

    $errors = $validator->validate('MembershipPayment', 'create', []);

    $this->assertSame(
      'unsupported',
      $errors['membership_payment_validation_error']['code'],
    );
  }

  /**
   * Tests validation using API4 option metadata without executing a write.
   *
   * @covers ::validate
   */
  public function testInvalidOptionIsRejectedBeforeProbe(): void {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn([
      'api3' => 'campaign',
      'api4' => 'Campaign',
    ]);
    $registry->method('getBackendForRequest')->willReturn(
      CiviEntityCapabilityRegistryInterface::API4,
    );
    $gateway = $this->createStub(CiviEntityApiGatewayInterface::class);
    $gateway->method('getFields')->willReturn([
      'title' => ['name' => 'title', 'type' => 0, 'api.required' => 1],
      'status_id' => ['name' => 'status_id', 'type' => 0, 'pseudoconstant' => TRUE],
    ]);
    $gateway->method('getOptions')->willReturn([1 => 'Planned']);
    $mapper = $this->createStub(CiviEntityFieldMapper::class);
    $mapper->method('valuesToApi4')->willReturnArgument(1);
    $probe = $this->createMock(Api4ValidationProbe::class);
    $probe->expects($this->never())->method('validate');
    $validator = new CiviEntityValidator(
      $gateway,
      $registry,
      $mapper,
      $probe,
    );

    $errors = $validator->validate('Campaign', 'create', [
      'title' => 'Campaign',
      'status_id' => 99,
    ]);

    $this->assertSame('invalid_option', $errors['status_id']['code']);
  }

  /**
   * Tests that a boolean is checked against its 0 and 1 options as such.
   *
   * (string) FALSE is '', so an unticked box, which a programmatic form
   * submission and the entity API give as FALSE, was not a valid option where
   * the field lists options, as API3 metadata does.
   *
   * @covers ::validate
   */
  public function testBooleanMatchesItsOptions(): void {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn([
      'api3' => 'contact',
      'api4' => 'Contact',
    ]);
    $registry->method('getBackendForRequest')->willReturn(
      CiviEntityCapabilityRegistryInterface::API4,
    );
    $gateway = $this->createStub(CiviEntityApiGatewayInterface::class);
    $gateway->method('getFields')->willReturn([
      'custom_1' => ['name' => 'custom_1', 'type' => \CRM_Utils_Type::T_BOOLEAN, 'pseudoconstant' => TRUE],
    ]);
    $gateway->method('getOptions')->willReturn([1 => 'Yes', 0 => 'No']);
    $mapper = $this->createStub(CiviEntityFieldMapper::class);
    $mapper->method('valuesToApi4')->willReturnArgument(1);
    $probe = $this->createStub(Api4ValidationProbe::class);
    $probe->method('validate')->willReturn([]);
    $validator = new CiviEntityValidator($gateway, $registry, $mapper, $probe);

    foreach ([FALSE, TRUE, 0, 1, '0', '1'] as $value) {
      $this->assertSame([], $validator->validate('Contact', 'update', ['id' => 1, 'custom_1' => $value]), var_export($value, TRUE));
    }
    $errors = $validator->validate('Contact', 'update', ['id' => 1, 'custom_1' => 2]);
    $this->assertSame('invalid_type', $errors['custom_1']['code']);
  }

}
