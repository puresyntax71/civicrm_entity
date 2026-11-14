<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm_entity\Api\CiviEntityApiException;
use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityParity;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests the comparison rules the parity passes report against.
 *
 * The passes themselves need a booted CiviCRM and a seeded fixture, so they
 * live in `drush civicrm-entity:parity`. What is unit-testable, and what
 * decides whether that command's output is trustworthy, is how it decides two
 * values are the same: too strict and every boolean on every entity reads as a
 * mismatch, too loose and a real divergence is reported as a match.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\CiviEntityParity
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class CiviEntityParityTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * Registers CiviCRM's loader for the DAO serialization constants.
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * Representational differences between the APIs are not mismatches.
   *
   * API3 returns scalars as strings and booleans as "0"/"1"; API4 returns PHP
   * types. Neither is a behavioural difference.
   *
   * @covers ::looselyEqual
   */
  #[DataProvider('equivalentValuesProvider')]
  public function testRepresentationalDifferencesAreEqual(mixed $a, mixed $b): void {
    $this->assertTrue($this->invoke('looselyEqual', $a, $b), 'expected equal');
    $this->assertTrue($this->invoke('looselyEqual', $b, $a), 'expected symmetric');
  }

  /**
   * Values that differ in substance are reported as different.
   *
   * The array-versus-scalar case is the one that matters most: a serialized
   * field read through API4 comes back as an array where API3 gives the raw
   * string, and that is exactly the divergence the read pass exists to catch.
   *
   * @covers ::looselyEqual
   */
  #[DataProvider('differingValuesProvider')]
  public function testSubstantiveDifferencesAreNotEqual(mixed $a, mixed $b): void {
    $this->assertFalse($this->invoke('looselyEqual', $a, $b), 'expected different');
    $this->assertFalse($this->invoke('looselyEqual', $b, $a), 'expected symmetric');
  }

  /**
   * A key missing on one side is only a difference if it carried a value.
   *
   * Both APIs omit a field rather than return it empty, and which fields are
   * empty varies per record. Counting every omission would bury the real
   * differences under a key-diff count in the hundreds.
   *
   * @covers ::diff
   */
  public function testAbsentEmptyKeysAreNotReportedAsDifferences(): void {
    $result = $this->invoke(
      'diff',
      [1 => ['id' => 1, 'first_name' => 'Ada', 'middle_name' => NULL, 'job_title' => 'Analyst']],
      [1 => ['id' => 1, 'first_name' => 'Ada']],
    );

    $this->assertSame([], $result['value_diffs']);
    // middle_name was NULL, job_title was not.
    $this->assertSame(['job_title'], $result['key_only_in_baseline']);
    $this->assertSame([], $result['key_only_in_mode']);
  }

  /**
   * A declared base field one mode drops is a mismatch, not a key diff.
   *
   * The manifest overlay in the since-removed api4_strict once caused 166 read
   * fields silently blank, reported by this pass as an informational key
   * difference. A key the lacking mode does not declare as a base field --
   * API3's joined location pseudo-fields on Contact -- stays informational.
   *
   * @covers ::diff
   */
  public function testDroppedDeclaredFieldCountsAsMismatch(): void {
    $baseline = [1 => ['id' => 1, 'subject' => 'Hello', 'email' => 'ada@example.com']];
    $other = [1 => ['id' => 1]];

    $result = $this->invoke('diff', $baseline, $other, [], FALSE, ['id', 'subject'], ['id', 'subject']);

    $this->assertSame(['subject'], array_keys($result['value_diffs']));
    $this->assertSame(['email'], $result['key_only_in_baseline']);

    // And symmetrically, for a field only the compared mode returned.
    $result = $this->invoke('diff', $other, $baseline, [], FALSE, ['id', 'subject'], ['id', 'subject']);

    $this->assertSame(['subject'], array_keys($result['value_diffs']));
    $this->assertSame(['email'], $result['key_only_in_mode']);
  }

  /**
   * A declared field returned under another spelling is not a mismatch.
   *
   * API3 returns Contribution.source as contribution_source and prefixes every
   * Participant field with participant_. The value is there, renamed.
   *
   * @covers ::diff
   */
  public function testRenamedDeclaredFieldDoesNotCountAsMismatch(): void {
    $baseline = [1 => ['id' => 1, 'status_id' => 2]];
    $other = [1 => ['id' => 1, 'participant_status_id' => '2']];

    $result = $this->invoke('diff', $baseline, $other, [], FALSE, ['id', 'status_id'], ['id', 'status_id']);

    $this->assertSame([], $result['value_diffs']);
    $this->assertSame(['participant_status_id'], $result['key_only_in_mode']);
  }

  /**
   * A documented API3 limitation is reported as known, not counted.
   *
   * The gate has to stay green on differences API3 cannot help, and still
   * fail on a new one, so the known list is applied per field and every hit
   * is still reported.
   *
   * @covers ::diff
   */
  public function testKnownDifferencesAreReportedNotCounted(): void {
    $baseline = [1 => ['id' => 1, 'financial_type_id' => 1, 'total_amount' => '10.00']];
    $other = [1 => ['id' => 1, 'financial_type_id' => '', 'total_amount' => '12.00']];

    $result = $this->invoke('diff', $baseline, $other, [], FALSE, [], [], [
      'financial_type_id' => [
        'predicate' => 'empty',
        'api3_side' => 'other',
        'reason' => 'API3 returns an empty string here.',
      ],
    ]);

    $this->assertSame(['financial_type_id'], $result['known_diffs']);
    $this->assertSame(['total_amount'], array_keys($result['value_diffs']));
  }

  /**
   * Volatile fields are excluded, and the caller can add more.
   *
   * A modified timestamp moves because the write moved it. The write pass adds
   * the fields CiviCRM stamps from the clock, because each mode's cycle runs a
   * moment after the last one's.
   *
   * @covers ::diff
   */
  public function testVolatileFieldsAreExcluded(): void {
    $baseline = [1 => ['id' => 1, 'modified_date' => '2026-01-01 00:00:00', 'created_date' => '2026-01-01 00:00:00']];
    $other = [1 => ['id' => 1, 'modified_date' => '2026-06-01 00:00:00', 'created_date' => '2026-06-01 00:00:00']];

    $withoutExtra = $this->invoke('diff', $baseline, $other);
    $this->assertSame(['created_date'], array_keys($withoutExtra['value_diffs']));

    $withExtra = $this->invoke('diff', $baseline, $other, ['created_date']);
    $this->assertSame([], $withExtra['value_diffs']);
  }

  /**
   * Records present on one side only are counted, not diffed.
   *
   * @covers ::diff
   */
  public function testRecordSetDifferencesAreCounted(): void {
    $result = $this->invoke(
      'diff',
      [1 => ['id' => 1], 2 => ['id' => 2]],
      [1 => ['id' => 1], 3 => ['id' => 3]],
    );

    $this->assertSame(1, $result['missing_records']);
    $this->assertSame(1, $result['extra_records']);
  }

  /**
   * The write pass drops the record ID and every alias echoing it.
   *
   * Each mode's cycle is rolled back, so every mode creates its own record
   * under its own ID. Comparing those would report a difference on every
   * entity type and hide the ones that mean something.
   *
   * @covers ::withoutIdentity
   */
  public function testIdentityIsStrippedFromWriteComparisons(): void {
    $stripped = $this->invoke(
      'withoutIdentity',
      ['id' => 42, 'contact_id' => '42', 'first_name' => 'Ada', 'employer_id' => 7],
      42,
    );

    $this->assertSame(['first_name' => 'Ada', 'employer_id' => 7], $stripped);
  }

  /**
   * An update is applied even when the read path renames the field.
   *
   * API3 returns Contribution.source as contribution_source and prefixes
   * every Participant field with participant_. A rename is not a failed
   * update, and reporting one as "not-applied" would be a false failure on
   * two entity types in two modes.
   *
   * @covers ::recordCarries
   */
  public function testRenamedFieldsStillCountAsApplied(): void {
    $record = ['id' => 1, 'contribution_source' => 'CE parity probe updated'];

    $this->assertTrue($this->invoke('recordCarries', $record, 'source', 'CE parity probe updated'));
    $this->assertFalse($this->invoke('recordCarries', $record, 'source', 'something else'));
  }

  /**
   * The known API3 list follows the backend, not the mode's name.
   *
   * `auto` routes an entity to API3 whenever API4 cannot certify it, and the
   * read then has exactly the API3 limitations the list documents. Keyed off
   * the mode name, an auto-versus-native run reported every one of them as a
   * fresh mismatch.
   *
   * @covers ::knownDifferences
   */
  public function testKnownDifferencesFollowTheBackendNotTheModeName(): void {
    $api3Routed = $this->invoke('knownDifferences', 'contribution', 'api4', 'api3');
    $this->assertArrayHasKey('financial_type_id', $api3Routed);

    // Either side can execute on API3, but the exception remains directional.
    $this->assertSame('other', $api3Routed['financial_type_id']['api3_side']);
    $this->assertSame('baseline', $this->invoke('knownDifferences', 'contribution', 'api3', 'api4')['financial_type_id']['api3_side']);

    // Two API4 reads have no API3 limitation to forgive.
    $this->assertSame([], $this->invoke('knownDifferences', 'contribution', 'api4', 'api4'));
    // And an entity with no documented difference is never forgiven anything.
    $this->assertSame([], $this->invoke('knownDifferences', 'tag', 'api3', 'api4'));
  }

  /**
   * A known field name alone does not forgive an unrelated divergence.
   *
   * @covers ::diff
   * @covers ::matchesKnownDifference
   */
  public function testKnownDifferenceRequiresItsDocumentedObservedShape(): void {
    $result = $this->invoke(
      'diff',
      [1 => ['id' => 1, 'financial_type_id' => 1]],
      [1 => ['id' => 1, 'financial_type_id' => 2]],
      [],
      FALSE,
      [],
      [],
      [
        'financial_type_id' => [
          'predicate' => 'empty',
          'api3_side' => 'other',
          'reason' => 'API3 returns an empty string here.',
        ],
      ],
    );

    $this->assertSame([], $result['known_diffs']);
    $this->assertSame(['financial_type_id'], array_keys($result['value_diffs']));
  }

  /**
   * Known differences only apply to the documented API3 side and value shape.
   *
   * @covers ::matchesKnownDifference
   */
  #[DataProvider('knownDifferencePredicateProvider')]
  public function testKnownDifferencePredicatesAreDirectional(array $known, mixed $baseline, mixed $other, ?string $missingSide, bool $expected): void {
    $this->assertSame($expected, $this->invoke('matchesKnownDifference', $known, $baseline, $other, $missingSide));
  }

  /**
   * Each bounded predicate has a positive, different-value and reversed case.
   */
  public static function knownDifferencePredicateProvider(): array {
    return [
      'missing on API3 side' => [['predicate' => 'missing', 'api3_side' => 'baseline'], NULL, 'USD', 'baseline', TRUE],
      'missing on API4 side' => [['predicate' => 'missing', 'api3_side' => 'baseline'], 'USD', NULL, 'other', FALSE],
      'missing with API3 side reversed' => [
        ['predicate' => 'missing', 'api3_side' => 'other'],
        NULL,
        'USD',
        'baseline',
        FALSE,
      ],
      'empty on API3 side' => [['predicate' => 'empty', 'api3_side' => 'baseline'], '', 'USD', NULL, TRUE],
      'empty on API4 side' => [['predicate' => 'empty', 'api3_side' => 'baseline'], 'USD', '', NULL, FALSE],
      'empty with API3 side reversed' => [['predicate' => 'empty', 'api3_side' => 'other'], '', 'USD', NULL, FALSE],
      'serialized shape on API3 side' => [
        ['predicate' => 'serialized_shape', 'api3_side' => 'baseline', 'api3_shape' => 'array'],
        ['a'],
        'a',
        NULL,
        TRUE,
      ],
      'different serialized shape' => [
        ['predicate' => 'serialized_shape', 'api3_side' => 'baseline', 'api3_shape' => 'array'],
        ['a'],
        ['a'],
        NULL,
        FALSE,
      ],
      'serialized shape with API3 side reversed' => [
        ['predicate' => 'serialized_shape', 'api3_side' => 'other', 'api3_shape' => 'array'],
        ['a'],
        'a',
        NULL,
        FALSE,
      ],
      'fixture currency relationship' => [
        ['predicate' => 'fixture_currency', 'api3_side' => 'baseline', 'api3_value' => '', 'other_value' => 'USD'],
        '',
        'USD',
        NULL,
        TRUE,
      ],
      'different fixture currency' => [
        ['predicate' => 'fixture_currency', 'api3_side' => 'baseline', 'api3_value' => '', 'other_value' => 'USD'],
        '',
        'CAD',
        NULL,
        FALSE,
      ],
      'fixture currency with API3 side reversed' => [
        ['predicate' => 'fixture_currency', 'api3_side' => 'other', 'api3_value' => '', 'other_value' => 'USD'],
        '',
        'USD',
        NULL,
        FALSE,
      ],
    ];
  }

  /**
   * The backend recorded for a mode is the one the registry routed to.
   *
   * @covers ::currentBackend
   */
  public function testCurrentBackendReportsTheRegistryAnswer(): void {
    $registry = $this->createMock(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getBackend')->willReturn('api3');
    $this->assertSame('api3', $this->invokeOn($this->parity(NULL, $registry), 'currentBackend', 'contribution'));

    $failing = $this->createMock(CiviEntityCapabilityRegistryInterface::class);
    $failing->method('getBackend')->willThrowException(new \RuntimeException('no CiviCRM'));
    $this->assertSame('unknown', $this->invokeOn($this->parity(NULL, $failing), 'currentBackend', 'contribution'));
  }

  /**
   * An entity whose CiviCRM component is off is unsupported, not an error.
   *
   * Asked of the registry before the read, so a site with CiviPledge switched
   * off does not fail every parity run on Pledge and Pledge Payment.
   *
   * @covers ::read
   * @covers ::providerUnavailableReason
   */
  public function testDisabledProviderIsUnsupportedRatherThanAnError(): void {
    $registry = $this->createMock(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('isProviderAvailable')->willReturn(FALSE);
    $registry->method('getDefinition')->willReturn(['provider' => 'CiviPledge']);
    $gateway = $this->createMock(CiviEntityApiGatewayInterface::class);
    // The point of asking first: the read is never attempted.
    $gateway->expects($this->never())->method('get');

    $result = $this->invokeOn($this->parity($gateway, $registry), 'read', 'pledge', []);

    $this->assertSame('unsupported', $result['status']);
    $this->assertSame('CiviPledge is not enabled in CiviCRM.', $result['error']);
    $this->assertSame([], $result['records']);
  }

  /**
   * A refusal that reaches the read as an exception is also unsupported.
   *
   * @covers ::read
   * @covers ::isUnsupported
   */
  public function testRefusalExceptionsAreUnsupportedAndOtherFailuresAreNot(): void {
    $cases = [
      'provider disabled' => ['pledge.get is unavailable: CiviPledge is not enabled in CiviCRM.', 'api3', 'unsupported'],
      'mode declines' => ['API4 native mode does not support pledge.get.', 'unsupported', 'unsupported'],
      'genuine failure' => ['DB Error: syntax error', 'api3', 'error'],
    ];
    foreach ($cases as $label => [$message, $backend, $expected]) {
      $registry = $this->createMock(CiviEntityCapabilityRegistryInterface::class);
      $registry->method('isProviderAvailable')->willReturn(TRUE);
      $gateway = $this->createMock(CiviEntityApiGatewayInterface::class);
      $gateway->method('get')->willThrowException(
        new CiviEntityApiException($message, $backend, 'pledge', 'get'),
      );

      $result = $this->invokeOn($this->parity($gateway, $registry), 'read', 'pledge', []);

      $this->assertSame($expected, $result['status'], $label);
      $this->assertSame($message, $result['error'], $label);
    }
  }

  /**
   * The read pass asks for what the storage asks for.
   *
   * API3's read specification for Contact lists the `group` and `tag`
   * filters, which the storage leaves out of its return list.
   *
   * @covers ::returnList
   */
  public function testReturnListLeavesOutContactGetFilters(): void {
    $gateway = $this->createMock(CiviEntityApiGatewayInterface::class);
    $gateway->method('getFields')->with('contact', 'get')->willReturn([
      'id' => ['name' => 'id'],
      'display_name' => ['name' => 'display_name'],
      'group' => ['name' => 'group'],
      'tag' => ['name' => 'tag'],
    ]);

    $this->assertSame(
      ['return' => ['id', 'display_name']],
      $this->invokeOn($this->parity($gateway), 'returnList', 'contact'),
    );
  }

  /**
   * Data provider: values the two APIs spell differently.
   */
  public static function equivalentValuesProvider(): array {
    return [
      'bool and API3 string' => [TRUE, '1'],
      'false and zero string' => [FALSE, '0'],
      'null and empty string' => [NULL, ''],
      'int and numeric string' => [25, '25'],
      'money trailing zeros' => ['25.00', 25],
      'midnight date' => ['2026-05-01 00:00:00', '2026-05-01'],
      'surrounding whitespace' => ['Ada', ' Ada '],
      'identical arrays' => [['a', 'b'], ['a', 'b']],
      'empty list and null' => [[], NULL],
      'empty list and empty string' => [[], ''],
      'array of mixed scalars' => [[1, 2], ['1', '2']],
    ];
  }

  /**
   * Data provider: values that genuinely differ.
   */
  public static function differingValuesProvider(): array {
    return [
      'serialized array versus raw string' => [['civicrm_contact'], 'civicrm_contact'],
      'multi-value array versus comma string' => [['a', 'b'], 'a,b'],
      'different scalars' => ['Ada', 'Grace'],
      'different numbers' => [25, 26],
      'null versus zero' => [NULL, 0],
      'array lengths' => [['a'], ['a', 'b']],
      'date with a real time' => ['2026-05-01 09:30:00', '2026-05-01'],
    ];
  }

  /**
   * Calls a private method on a parity service built from doubles.
   */
  private function invoke(string $method, mixed ...$arguments): mixed {
    return $this->invokeOn($this->parity(), $method, ...$arguments);
  }

  /**
   * Calls a private method on a parity service the caller has configured.
   */
  private function invokeOn(CiviEntityParity $parity, string $method, mixed ...$arguments): mixed {
    $reflection = new \ReflectionMethod($parity, $method);
    return $reflection->invokeArgs($parity, $arguments);
  }

  /**
   * Builds a parity service, with doubles for anything not passed.
   */
  private function parity(
    ?CiviEntityApiGatewayInterface $gateway = NULL,
    ?CiviEntityCapabilityRegistryInterface $registry = NULL,
  ): CiviEntityParity {
    return new CiviEntityParity(
      $gateway ?? $this->createMock(CiviEntityApiGatewayInterface::class),
      $registry ?? $this->createMock(CiviEntityCapabilityRegistryInterface::class),
      $this->createMock(ConfigFactoryInterface::class),
    );
  }

}
