<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\Api4MetadataNormalizer;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use Drupal\Tests\civicrm_entity\Unit\Traits\WriteAdapterCollectionTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

/**
 * Tests the API3-compatibility write adapters through the API4 client.
 *
 * The adapters live in src/Api/Write, one class per entity, and are called
 * here through Api4EntityClient::prepareSaveAction() so the lookup, the field
 * mapping and each adapter's phases are exercised together.
 *
 * These adapters exist to reproduce API3 behaviour that generic API4 CRUD does
 * not, so a mistake here silently changes what gets written. Covered below are
 * the branches that do not reach a static CiviCRM BAO; the BAO-dependent
 * derivations (Pledge installment amounts, PledgePayment matching, Case client
 * merge, Contribution tax, Membership dates, Activity type resolution) cannot
 * be mocked and are covered by the kernel AdapterBehaviourTest instead.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\Api4EntityClient
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class Api4AdapterTest extends TestCase {

  use CivicrmClassLoaderTrait;
  use WriteAdapterCollectionTrait;

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * LocBlock requires at least one primary location record, as API3 does.
   *
   * @covers ::prepareSaveAction
   */
  public function testLocBlockRequiresOneLocationRecord(): void {
    [$client] = $this->client('loc_block', 'LocBlock');

    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('At least one of address_id, phone_id, im_id or email_id is required.');
    $client->prepareSaveAction('LocBlock', ['name' => 'nothing'], 'create');
  }

  /**
   * Any one of the four location IDs satisfies the requirement.
   *
   * @covers ::prepareSaveAction
   */
  public function testLocBlockAcceptsAnySingleLocationRecord(): void {
    foreach (['address_id', 'phone_id', 'im_id', 'email_id'] as $field) {
      [$client, $action] = $this->client('loc_block', 'LocBlock');
      $client->prepareSaveAction('LocBlock', [$field => 7], 'create');
      $this->assertSame([$field => 7], $action->values, $field);
    }
  }

  /**
   * CustomField multi-value HTML types become serialized fields.
   *
   * @covers ::prepareSaveAction
   */
  public function testCustomFieldSerializesMultiValueHtmlTypes(): void {
    [$client, $action] = $this->client('custom_field', 'CustomField');
    $client->prepareSaveAction('CustomField', [
      'label' => 'Colours',
      'html_type' => 'CheckBox',
      'data_type' => 'String',
    ], 'create');

    $this->assertSame(1, $action->values['serialize']);
    $this->assertSame('CheckBox', $action->values['html_type']);
  }

  /**
   * API3's Multi-Select spellings collapse to API4's Select.
   *
   * @covers ::prepareSaveAction
   */
  public function testCustomFieldNormalizesLegacyHtmlTypes(): void {
    // Only CheckBox and the Multi- prefixed types are multi-valued; the
    // single-select Country and State/Province spellings must not become
    // serialized fields just because their name is being rewritten.
    foreach ([
      'Multi-Select' => ['Select', TRUE],
      'Select Country' => ['Select', FALSE],
      'Select State/Province' => ['Select', FALSE],
    ] as $legacy => [$expected, $serialized]) {
      [$client, $action] = $this->client('custom_field', 'CustomField');
      $client->prepareSaveAction('CustomField', [
        'label' => 'X',
        'html_type' => $legacy,
        'data_type' => 'String',
      ], 'create');
      $this->assertSame($expected, $action->values['html_type'], $legacy);
      $this->assertSame(
        $serialized ? 1 : NULL,
        $action->values['serialize'] ?? NULL,
        $legacy,
      );
    }
  }

  /**
   * A scalar option list is expanded to API3's option-record shape.
   *
   * @covers ::prepareSaveAction
   */
  public function testCustomFieldExpandsScalarOptionValues(): void {
    [$client, $action] = $this->client('custom_field', 'CustomField');
    $client->prepareSaveAction('CustomField', [
      'label' => 'X',
      'html_type' => 'Radio',
      'data_type' => 'String',
      'option_values' => ['Red', 'Green'],
    ], 'create');

    $options = $action->values['option_values'];
    $this->assertSame('Red', $options[0]['label']);
    $this->assertSame(1, $options[0]['is_active']);
    $this->assertSame(0, $options[0]['weight']);
    $this->assertSame(1, $options[1]['weight']);
  }

  /**
   * Case rejects a creator change on update, as API3 does.
   *
   * @covers ::prepareSaveAction
   */
  public function testCaseRejectsCreatorChangeOnUpdate(): void {
    [$client] = $this->client('case', 'CiviCase');

    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('You cannot update creator id');
    $client->prepareSaveAction('Case', ['id' => 3, 'creator_id' => 9], 'update');
  }

  /**
   * A scalar Case client is normalised to API3's array form.
   *
   * @covers ::prepareSaveAction
   */
  public function testCaseClientIsNormalisedToAnArray(): void {
    [$client, $action] = $this->client('case', 'CiviCase');
    $client->prepareSaveAction('Case', ['subject' => 'S', 'contact_id' => 4], 'create');

    $this->assertSame([4], $action->values['contact_id']);
  }

  /**
   * Pledge reproduces API3's mandatory-field checks before API4 sees them.
   *
   * @covers ::prepareSaveAction
   */
  public function testPledgeRequiresApi3MandatoryFields(): void {
    [$client] = $this->client('pledge', 'Pledge');

    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('Mandatory values missing from Pledge: contact_id');
    $client->prepareSaveAction('Pledge', ['amount' => 100], 'create');
  }

  /**
   * The pledge total is recalculated from the installment amount.
   *
   * @covers ::prepareSaveAction
   */
  public function testPledgeRecalculatesTotalFromInstallments(): void {
    [$client, $action] = $this->client('pledge', 'Pledge');
    $client->prepareSaveAction('Pledge', [
      'contact_id' => 1,
      'amount' => 100,
      'installments' => 4,
      'start_date' => '2030-01-01',
      'financial_type_id' => 1,
      'original_installment_amount' => 30,
      'status_id' => 2,
    ], 'create');

    $this->assertSame(120.0, $action->values['amount']);
    $this->assertSame(30, $action->values['original_installment_amount']);
  }

  /**
   * Option.create_new is a control, not a stored value.
   *
   * @covers ::prepareSaveAction
   */
  public function testPledgePaymentCreateNewIsControlOnly(): void {
    [$client, $action] = $this->client('pledge_payment', 'PledgePayment');
    $client->prepareSaveAction('PledgePayment', [
      'pledge_id' => 5,
      'scheduled_amount' => 25,
      'option.create_new' => 1,
    ], 'create');

    $this->assertArrayNotHasKey('option.create_new', $action->values);
    $this->assertSame(5, $action->values['pledge_id']);
  }

  /**
   * Membership keeps API3's update default of skipping status recalculation.
   *
   * @covers ::prepareSaveAction
   */
  public function testMembershipUpdateSkipsStatusCalculationByDefault(): void {
    [$client, $action] = $this->client('membership', 'Membership');
    $client->prepareSaveAction('Membership', ['id' => 3, 'source' => 'x'], 'update');

    $this->assertSame(1, $action->values['skipStatusCal']);
  }

  /**
   * An explicit skipStatusCal is respected.
   *
   * @covers ::prepareSaveAction
   */
  public function testMembershipHonoursExplicitStatusCalculation(): void {
    [$client, $action] = $this->client('membership', 'Membership');
    $client->prepareSaveAction('Membership', [
      'id' => 3,
      'source' => 'x',
      'skipStatusCal' => 0,
    ], 'update');

    $this->assertSame(0, $action->values['skipStatusCal']);
  }

  /**
   * Contribution always tells the BAO money was already cleaned.
   *
   * @covers ::prepareSaveAction
   */
  public function testContributionMarksMoneyAsCleaned(): void {
    [$client, $action] = $this->client('contribution', 'Contribution');
    $client->prepareSaveAction('Contribution', [
      'contact_id' => 1,
      'total_amount' => 10,
      'skipCleanMoney' => 1,
    ], 'create');

    $this->assertTrue($action->values['skipCleanMoney']);
  }

  /**
   * A deprecated relationship_type input is dropped once resolved.
   *
   * @covers ::prepareSaveAction
   */
  public function testRelationshipDropsDeprecatedTypeInput(): void {
    [$client, $action] = $this->client('relationship', 'Relationship');
    $client->prepareSaveAction('Relationship', [
      'contact_id_a' => 1,
      'contact_id_b' => 2,
      'relationship_type_id' => 4,
      'relationship_type' => 'Employee of',
    ], 'create');

    $this->assertArrayNotHasKey('relationship_type', $action->values);
    $this->assertSame(4, $action->values['relationship_type_id']);
  }

  /**
   * An explicit financial account is left alone on PaymentProcessor create.
   *
   * @covers ::prepareSaveAction
   */
  public function testPaymentProcessorKeepsExplicitFinancialAccount(): void {
    [$client, $action] = $this->client('payment_processor', 'PaymentProcessor');
    $client->prepareSaveAction('PaymentProcessor', [
      'name' => 'Test',
      'financial_account_id' => 12,
    ], 'create');

    $this->assertSame(12, $action->values['financial_account_id']);
  }

  /**
   * A current employer may only be set on an Individual.
   *
   * @covers ::prepareSaveAction
   */
  public function testEmployerIsRejectedForNonIndividuals(): void {
    [$client] = $this->client('contact', 'Contact');

    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('Current employer can only be set for an Individual contact.');
    $client->prepareSaveAction('Contact', [
      'contact_type' => 'Organization',
      'organization_name' => 'Acme',
      'current_employer' => 'Other Co',
    ], 'create');
  }

  /**
   * Clearing the employer name clears the employer reference.
   *
   * @covers ::prepareSaveAction
   */
  public function testEmptyEmployerClearsTheReference(): void {
    [$client, $action] = $this->client('contact', 'Contact');
    $client->prepareSaveAction('Contact', [
      'id' => 11,
      'contact_type' => 'Individual',
      'last_name' => 'X',
      'current_employer' => '',
    ], 'update');

    $this->assertNull($action->values['employer_id']);
    $this->assertArrayNotHasKey('current_employer', $action->values);
  }

  /**
   * Participant create without an event does not consult the Event DAO.
   *
   * @covers ::prepareSaveAction
   */
  public function testParticipantWithoutEventIsPassedThrough(): void {
    [$client, $action] = $this->client('participant', 'Participant');
    $client->prepareSaveAction('Participant', ['contact_id' => 1], 'create');

    $this->assertSame(['contact_id' => 1], $action->values);
  }

  /**
   * Builds a client whose createAction() returns an inspectable double.
   *
   * @return array
   *   The client, then the action double.
   */

  /**
   * A stale Mailing update is refused, as API3's optimistic lock refuses it.
   *
   * CiviCRM's mailing editor sends the modified_date it loaded with. If the
   * record has moved on since, the caller is about to overwrite someone else's
   * edit with stale content, and API3 rejects it rather than accepting the
   * write.
   *
   * @covers ::prepareSaveAction
   */
  public function testMailingRefusesStaleUpdate(): void {
    [$client, $action] = $this->client('mailing', 'Mailing');
    $action->record = ['modified_date' => '2026-05-01 12:00:00'];

    try {
      $client->prepareSaveAction('Mailing', [
        'id' => 7,
        'subject' => 'Overwriting someone else',
        'modified_date' => '2026-05-01 11:00:00',
      ], 'update');
      $this->fail('A stale modified_date should have been refused.');
    }
    catch (\CRM_Core_Exception $exception) {
      $this->assertStringContainsString('Content maybe out of date', $exception->getMessage());
      $this->assertSame('stale_record', $exception->getErrorCode());
      $this->assertSame(['modified_date'], $exception->getErrorData()['fields']);
    }
  }

  /**
   * A current Mailing update proceeds, and does not write modified_date.
   *
   * The timestamp is the lock token, not a value to store: passing it through
   * would let the caller pin modified_date to whatever it last read.
   *
   * @covers ::prepareSaveAction
   */
  public function testMailingKeepsCurrentUpdateAndDropsLockToken(): void {
    [$client, $action] = $this->client('mailing', 'Mailing');
    $action->record = ['modified_date' => '2026-05-01 12:00:00'];

    $client->prepareSaveAction('Mailing', [
      'id' => 7,
      'subject' => 'Still current',
      'modified_date' => '2026-05-01 12:00:00',
    ], 'update');

    $this->assertSame(['subject' => 'Still current'], $action->values);
    $this->assertArrayNotHasKey('modified_date', $action->values);
  }

  /**
   * An equal timestamp is current, not stale.
   *
   * The comparison is strictly greater-than, so the common case -- nobody else
   * has touched the record -- must pass.
   *
   * @covers ::prepareSaveAction
   */
  public function testMailingTreatsAnEqualTimestampAsCurrent(): void {
    [$client, $action] = $this->client('mailing', 'Mailing');
    $action->record = ['modified_date' => '2026-05-01 12:00:00'];

    $client->prepareSaveAction('Mailing', [
      'id' => 7,
      'modified_date' => '2026-05-01 12:00:00',
    ], 'update');

    $this->assertSame([], $action->values);
  }

  /**
   * With no stored record there is nothing to be stale against.
   *
   * @covers ::prepareSaveAction
   */
  public function testMailingSkipsTheLockWhenNoRecordIsFound(): void {
    [$client, $action] = $this->client('mailing', 'Mailing');
    $action->record = NULL;

    $client->prepareSaveAction('Mailing', [
      'id' => 7,
      'subject' => 'No stored record',
      'modified_date' => '2020-01-01 00:00:00',
    ], 'update');

    $this->assertSame(['subject' => 'No stored record'], $action->values);
  }

  /**
   * Without a modified_date the caller is not holding a lock token.
   *
   * @covers ::prepareSaveAction
   */
  public function testMailingSkipsTheLockWhenNoTimestampIsSupplied(): void {
    [$client, $action] = $this->client('mailing', 'Mailing');
    $action->record = ['modified_date' => '2026-05-01 12:00:00'];

    $client->prepareSaveAction('Mailing', ['id' => 7, 'subject' => 'No token'], 'update');

    $this->assertSame(['subject' => 'No token'], $action->values);
    $this->assertSame([], $action->select, 'No lock check means no read.');
  }

  /**
   * Create is never a stale write, so modified_date passes through untouched.
   *
   * @covers ::prepareSaveAction
   */
  public function testMailingLeavesCreateAlone(): void {
    [$client, $action] = $this->client('mailing', 'Mailing');
    $action->record = ['modified_date' => '2026-05-01 12:00:00'];

    $client->prepareSaveAction('Mailing', [
      'name' => 'New mailing',
      'modified_date' => '2020-01-01 00:00:00',
    ], 'create');

    $this->assertSame('2020-01-01 00:00:00', $action->values['modified_date']);
  }

  /**
   * Builds a client whose createAction() returns a capturing double.
   */
  private function client(string $api3, string $api4): array {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn(['api3' => $api3, 'api4' => $api4]);
    $mapper = $this->createStub(CiviEntityFieldMapper::class);
    $mapper->method('valuesToApi4')->willReturnArgument(1);
    $action = new AdapterActionStub();
    $client = $this->getMockBuilder(Api4EntityClient::class)
      ->setConstructorArgs([
        $this->createStub(Civicrm::class),
        $registry,
        $mapper,
        $this->createStub(Api4MetadataNormalizer::class),
        self::writeAdapters($mapper),
      ])
      ->onlyMethods(['createAction'])
      ->getMock();
    $client->method('createAction')->willReturn($action);
    return [$client, $action];
  }

}

/**
 * Minimal API4 action double capturing values and conditions.
 *
 * Also stands in for a query action, because prepareMailingValues() reads the
 * stored record back through createAction('Mailing', 'get') before it decides
 * whether the caller's copy is stale, and the client mock returns one double
 * for every createAction() call.
 */
final class AdapterActionStub {

  /**
   * Captured record values.
   */
  public array $values = [];

  /**
   * Captured update conditions.
   */
  public array $where = [];

  /**
   * Captured select expressions.
   */
  public array $select = [];

  /**
   * The record a query action returns, or NULL for no match.
   */
  public ?array $record = NULL;

  /**
   * Captures a select expression.
   */
  public function addSelect(string $field): self {
    $this->select[] = $field;
    return $this;
  }

  /**
   * Accepts a row limit.
   */
  public function setLimit(int $limit): self {
    return $this;
  }

  /**
   * Returns itself as its own result set.
   */
  public function execute(): self {
    return $this;
  }

  /**
   * Returns the stored record, in the shape Result::first() gives.
   */
  public function first(): ?array {
    return $this->record;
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
