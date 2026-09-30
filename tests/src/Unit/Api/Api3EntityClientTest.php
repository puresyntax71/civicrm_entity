<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\Api3EntityClient;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/civicrm_api3_shim.php';

/**
 * Tests the API3 client's stable field-name contract.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\Api3EntityClient
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class Api3EntityClientTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * Responses keyed by "Entity.action", consumed by the civicrm_api3 shim.
   */
  public static array $responses = [];

  /**
   * Every [entity, action, params] the shim received, in order.
   */
  public static array $requests = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // The miss tests below register real CRM_Core_Exception instances.
    $this->registerCivicrmClassLoader();
    self::$responses = [];
    self::$requests = [];
  }

  /**
   * A `return` list is sent in API3's unique spellings and mapped back.
   *
   * API3 ignores `amount` on a Pledge read and answers `pledge_amount`; on a
   * Contribution read `created_date` is the *contact's* created date while
   * `contribution_created_date` is the contribution's. The 4.0.x storage sent
   * the unique spellings; the re-keyed read specification made callers send
   * plain names, so pledges loaded without an amount in api3 mode.
   *
   * @covers ::get
   */
  public function testReturnListUsesUniqueSpellingsAndMapsBack(): void {
    self::$responses['Pledge.getfields'] = [
      'values' => [
        'id' => ['name' => 'id'],
        'pledge_amount' => ['name' => 'amount'],
        'pledge_start_date' => ['name' => 'start_date'],
        'currency' => ['name' => 'currency'],
      ],
    ];
    self::$responses['Pledge.get'] = [
      'values' => [
        1 => ['id' => 1, 'pledge_amount' => '500.00', 'pledge_start_date' => '2009-07-01 00:00:00', 'currency' => 'USD'],
      ],
    ];

    $records = $this->client()->get('Pledge', ['id' => 1, 'return' => ['id', 'amount', 'start_date', 'currency']]);

    $sent = end(self::$requests);
    $this->assertSame(['Pledge', 'get'], [$sent[0], $sent[1]]);
    // pledge_id is appended because API3's Pledge.get keys its rows by it and
    // warns on every row when it is not selected.
    $this->assertSame(['id', 'pledge_amount', 'pledge_start_date', 'currency', 'pledge_id'], $sent[2]['return']);
    $this->assertSame('500.00', $records[1]['amount']);
    $this->assertSame('2009-07-01 00:00:00', $records[1]['start_date']);
    // The unique spelling is left in place too; nothing downstream minds.
    $this->assertSame('500.00', $records[1]['pledge_amount']);
  }

  /**
   * When API3 answers both spellings, the unique one wins.
   *
   * @covers ::get
   */
  public function testUniqueSpellingWinsOverJoinedColumn(): void {
    self::$responses['Contribution.getfields'] = [
      'values' => [
        'id' => ['name' => 'id'],
        'contribution_created_date' => ['name' => 'created_date'],
      ],
    ];
    self::$responses['Contribution.get'] = [
      'values' => [
        1 => ['id' => 1, 'created_date' => '2026-08-04 07:49:26', 'contribution_created_date' => '2026-08-04 07:49:29'],
      ],
    ];

    $records = $this->client()->get('Contribution', ['id' => 1, 'return' => 'id,created_date']);

    $this->assertSame('2026-08-04 07:49:29', $records[1]['created_date']);
  }

  /**
   * A read with no `return` list is untouched, and metadata is not fetched.
   *
   * @covers ::get
   */
  public function testUnqualifiedReadSendsNoReturnList(): void {
    self::$responses['Pledge.get'] = ['values' => [1 => ['id' => 1, 'pledge_amount' => '500.00']]];

    $this->client()->get('Pledge', ['id' => 1]);

    $this->assertCount(1, self::$requests);
    $this->assertArrayNotHasKey('return', self::$requests[0][2]);
  }

  /**
   * The Activity contact fields keep their historical CE metadata keys.
   *
   * API3 returns these under the *_contact_id key while naming them *_id.
   * CiviCRM Entity builds base fields from the key, so the key is the public
   * field name. Emitting both spellings as separate metadata entries added
   * duplicate base fields and retyped the originals to plain strings.
   *
   * @covers ::getFields
   */
  public function testActivityContactFieldsKeepHistoricalKeys(): void {
    self::$responses['Activity.getfields'] = [
      'values' => [
        'assignee_contact_id' => [
          'name' => 'assignee_id',
          'type' => 1,
          'FKClassName' => 'CRM_Contact_DAO_Contact',
        ],
        'target_contact_id' => [
          'name' => 'target_id',
          'type' => 1,
          'FKClassName' => 'CRM_Contact_DAO_Contact',
        ],
        'subject' => ['name' => 'subject', 'type' => 2],
      ],
    ];

    $fields = $this->client()->getFields('activity', 'create');

    $this->assertArrayHasKey('assignee_contact_id', $fields);
    $this->assertArrayHasKey('target_contact_id', $fields);
    $this->assertArrayNotHasKey('assignee_id', $fields, 'The alias must not become a second base field.');
    $this->assertArrayNotHasKey('target_id', $fields, 'The alias must not become a second base field.');

    // The name must match the key, and the reference metadata must survive.
    $this->assertSame('assignee_contact_id', $fields['assignee_contact_id']['name']);
    $this->assertSame('CRM_Contact_DAO_Contact', $fields['assignee_contact_id']['FKClassName']);
    $this->assertSame(1, $fields['assignee_contact_id']['type']);
  }

  /**
   * A future API3 that returns the *_id spelling must still pin the key.
   *
   * @covers ::getFields
   */
  public function testAliasSpellingIsPinnedToTheHistoricalKey(): void {
    self::$responses['Activity.getfields'] = [
      'values' => [
        'assignee_id' => [
          'name' => 'assignee_id',
          'type' => 1,
          'FKClassName' => 'CRM_Contact_DAO_Contact',
        ],
      ],
    ];

    $fields = $this->client()->getFields('activity', 'create');

    $this->assertArrayHasKey('assignee_contact_id', $fields);
    $this->assertArrayNotHasKey('assignee_id', $fields);
    $this->assertSame('assignee_contact_id', $fields['assignee_contact_id']['name']);
  }

  /**
   * Every metadata entry's name matches its key, whatever API3 reported.
   *
   * @covers ::getFields
   */
  public function testFieldNamesAlwaysMatchTheirKeys(): void {
    self::$responses['Event.getfields'] = [
      'values' => [
        'event_title' => ['name' => 'title', 'type' => 2],
        'summary' => ['name' => 'summary', 'type' => 32],
      ],
    ];

    foreach ($this->client()->getFields('event', 'create') as $key => $field) {
      $this->assertSame($key, $field['name'], 'Metadata key and name must agree.');
    }
  }

  /**
   * Contribution's source field keeps its historical CE spelling.
   *
   * @covers ::getFields
   */
  public function testContributionSourceIsRenamed(): void {
    self::$responses['Contribution.getfields'] = [
      'values' => ['source' => ['name' => 'source', 'type' => 2]],
    ];

    $fields = $this->client()->getFields('contribution', 'create');

    $this->assertArrayHasKey('contribution_source', $fields);
    $this->assertArrayNotHasKey('source', $fields);
    $this->assertSame('contribution_source', $fields['contribution_source']['name']);
  }

  /**
   * Both spellings are populated on read so callers can use either.
   *
   * @covers ::get
   */
  public function testRecordsCarryBothSpellings(): void {
    self::$responses['Activity.get'] = [
      'values' => [
        5 => ['id' => 5, 'assignee_contact_id' => [2], 'target_contact_id' => [3]],
      ],
    ];

    $records = $this->client()->get('Activity', []);

    $this->assertSame([2], $records[5]['assignee_contact_id']);
    $this->assertSame([2], $records[5]['assignee_id']);
    $this->assertSame([3], $records[5]['target_contact_id']);
    $this->assertSame([3], $records[5]['target_id']);
  }

  /**
   * Getsingle returns one record, not a keyed list, and must still alias it.
   *
   * @covers ::getSingle
   */
  public function testGetSingleAliasesTheSingleRecord(): void {
    self::$responses['Activity.getsingle'] = [
      'id' => 5,
      'assignee_contact_id' => [2],
    ];

    $record = $this->client()->getSingle('Activity', ['id' => 5]);

    $this->assertSame([2], $record['assignee_contact_id']);
    $this->assertSame([2], $record['assignee_id']);
  }

  /**
   * API3 reports a delete count, not records; callers expect an array.
   *
   * Returning values verbatim raised a TypeError on every API3-routed delete,
   * which in api3 mode is every entity.
   *
   * @covers ::delete
   */
  public function testDeleteReturnsRecordsNotCount(): void {
    self::$responses['Contact.delete'] = [
      'is_error' => 0,
      'count' => 1,
      'values' => 1,
    ];

    $deleted = $this->client()->delete('Contact', ['id' => 42]);

    $this->assertSame([42 => ['id' => 42]], $deleted);
  }

  /**
   * A multi-id delete reports every requested record.
   *
   * @covers ::delete
   */
  public function testDeleteReportsEveryRequestedId(): void {
    self::$responses['Activity.delete'] = ['values' => 3];

    $this->assertSame(
      [7 => ['id' => 7], 8 => ['id' => 8]],
      $this->client()->delete('Activity', ['id' => [7, 8]]),
    );
  }

  /**
   * When API3 does return records, they are passed through unchanged.
   *
   * @covers ::delete
   */
  public function testDeletePassesThroughRealRecords(): void {
    self::$responses['Group.delete'] = ['values' => [5 => ['id' => 5]]];

    $this->assertSame([5 => ['id' => 5]], $this->client()->delete('Group', ['id' => 5]));
  }

  /**
   * A getsingle miss is an empty result, not an exception.
   *
   * API3 reports zero or several matches as an error and civicrm_api3() throws
   * it; the API4 client returns [] for the same case. The gateway contract is
   * the empty array, so both backends must agree, or `api3` mode logs an error
   * for every lookup of a record that is simply not there.
   *
   * @covers ::getSingle
   */
  public function testGetSingleReturnsEmptyWhenNoSingleMatch(): void {
    self::$responses['Contact.getsingle'] = new \CRM_Core_Exception('Expected one Contact but found 0', 'undefined', ['count' => 0]);
    $this->assertSame([], $this->client()->getSingle('Contact', ['id' => 999999]));

    self::$responses['Contact.getsingle'] = new \CRM_Core_Exception('Expected one Contact but found 2', 'undefined', ['count' => 2]);
    $this->assertSame([], $this->client()->getSingle('Contact', ['last_name' => 'Smith']));
  }

  /**
   * Every other getsingle failure still propagates.
   *
   * @covers ::getSingle
   */
  public function testGetSingleRethrowsOtherErrors(): void {
    self::$responses['Contact.getsingle'] = new \CRM_Core_Exception('Authorization failed', 'unauthorized');

    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('Authorization failed');
    $this->client()->getSingle('Contact', ['id' => 1]);
  }

  /**
   * A getvalue miss is NULL, mirroring the API4 client.
   *
   * @covers ::getValue
   */
  public function testGetValueReturnsNullWhenNoSingleMatch(): void {
    self::$responses['Contact.getvalue'] = new \CRM_Core_Exception('Expected one Contact but found 0', 'undefined', ['count' => 0]);

    $this->assertNull($this->client()->getValue('Contact', ['id' => 999999, 'return' => 'display_name']));
  }

  /**
   * Builds a client backed by the civicrm_api3 shim below.
   */
  private function client(): Api3EntityClient {
    return new Api3EntityClient($this->createStub(Civicrm::class));
  }

}
