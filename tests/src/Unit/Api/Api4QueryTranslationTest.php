<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

use Civi\Api4\Generic\AbstractQueryAction;
use Civi\Api4\Generic\Result;
use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\Api4MetadataNormalizer;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection;
use Drupal\Tests\civicrm_entity\Unit\Traits\CivicrmClassLoaderTrait;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Tests translation of API3 query parameters onto API4 actions.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Api\Api4EntityClient
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class Api4QueryTranslationTest extends TestCase {

  use CivicrmClassLoaderTrait;

  /**
   * {@inheritdoc}
   */
  public static function setUpBeforeClass(): void {
    parent::setUpBeforeClass();
    self::registerCivicrmClassLoader();
  }

  /**
   * API3 applies a default row limit of 25; API4 applies none.
   *
   * Without this, an entity query with no range became a full table scan.
   *
   * @covers ::get
   */
  #[DataProvider('limitProvider')]
  public function testApi3DefaultRowLimitIsPreserved(array $params, ?int $expected): void {
    [$client, $action] = $this->client('contact', 'Contact');
    $client->get('contact', $params);
    $this->assertSame($expected, $action->getLimit());
  }

  /**
   * Provides limit inputs and the API4 limit they must produce.
   */
  public static function limitProvider(): array {
    return [
      'no options uses the API3 default' => [[], 25],
      'explicit zero means unlimited' => [['options' => ['limit' => 0]], 0],
      'explicit limit is honoured' => [['options' => ['limit' => 5]], 5],
    ];
  }

  /**
   * Counting must not inherit the default row limit.
   *
   * @covers ::getCount
   */
  public function testCountIgnoresTheDefaultRowLimit(): void {
    [$client, $action] = $this->client('contact', 'Contact', [['id' => 1], ['id' => 2]]);
    $count = $client->getCount('contact', []);
    $this->assertTrue($action->rowCountSelected, 'getCount must select a row count.');
    // 0 is API4's "no limit"; 25 would silently cap the reported total.
    $this->assertSame(0, $action->getLimit(), 'A count must not be capped at 25.');
    $this->assertSame(2, $count);
  }

  /**
   * API3 operator syntax becomes API4 where clauses.
   *
   * @covers ::get
   */
  public function testApi3OperatorsBecomeWhereClauses(): void {
    [$client, $action] = $this->client('contact', 'Contact');
    $client->get('contact', [
      'id' => ['IN' => [1, 2, 3]],
      'first_name' => 'Alice',
      'birth_date' => ['BETWEEN' => ['2000-01-01', '2001-01-01']],
      'options' => ['limit' => 0],
    ]);
    $where = $action->getWhere();
    $this->assertContains(['id', 'IN', [1, 2, 3]], $where);
    $this->assertContains(['first_name', '=', 'Alice'], $where);
    $this->assertContains(['birth_date', 'BETWEEN', ['2000-01-01', '2001-01-01']], $where);
  }

  /**
   * API3 sort strings become API4 orderBy entries.
   *
   * @covers ::get
   */
  public function testSortAndOffsetAreTranslated(): void {
    [$client, $action] = $this->client('contact', 'Contact');
    $client->get('contact', [
      'options' => ['sort' => 'sort_name DESC, id', 'offset' => 30, 'limit' => 10],
    ]);
    $this->assertSame(['sort_name' => 'DESC', 'id' => 'ASC'], $action->getOrderBy());
    $this->assertSame(30, $action->getOffset());
    $this->assertSame(10, $action->getLimit());
  }

  /**
   * API3 read defaults must survive the move to API4.
   *
   * API4 has no notion of "exclude deleted contacts" or "exclude test
   * contributions", so leaving these out silently changes result sets.
   *
   * @covers ::get
   */
  #[DataProvider('readDefaultProvider')]
  public function testApi3ReadDefaultsAreApplied(string $entity, string $api4, array $expected): void {
    [$client, $action] = $this->client($entity, $api4);
    $client->get($entity, ['options' => ['limit' => 0]]);
    foreach ($expected as $clause) {
      $this->assertContains($clause, $action->getWhere(), $entity);
    }
  }

  /**
   * Provides the API3 read defaults CE must reproduce.
   */
  public static function readDefaultProvider(): array {
    return [
      'contact excludes deleted' => ['contact', 'Contact', [['is_deleted', '=', FALSE]]],
      'contribution excludes test and templates' => [
        'contribution',
        'Contribution',
        [['is_test', '=', FALSE], ['is_template', '=', FALSE]],
      ],
      'participant excludes test' => ['participant', 'Participant', [['is_test', '=', FALSE]]],
      'pledge excludes test' => ['pledge', 'Pledge', [['is_test', '=', FALSE]]],
      'group contact defaults to Added' => ['group_contact', 'GroupContact', [['status', '=', 'Added']]],
      'entity tag defaults to contacts' => ['entity_tag', 'EntityTag', [['entity_table', '=', 'civicrm_contact']]],
      'note defaults to contacts' => ['note', 'Note', [['entity_table', '=', 'civicrm_contact']]],
    ];
  }

  /**
   * An explicit value must override the API3 default, including a falsy one.
   *
   * @covers ::get
   */
  public function testExplicitValueOverridesReadDefault(): void {
    [$client, $action] = $this->client('contact', 'Contact');
    $client->get('contact', ['is_deleted' => TRUE, 'options' => ['limit' => 0]]);
    $this->assertContains(['is_deleted', '=', TRUE], $action->getWhere());
    $this->assertNotContains(['is_deleted', '=', FALSE], $action->getWhere());
  }

  /**
   * Results are keyed by ID unless the caller asked for a sequential list.
   *
   * @covers ::get
   */
  public function testResultKeyingMatchesApi3(): void {
    [$client] = $this->client('contact', 'Contact', [['id' => 7], ['id' => 9]]);
    $keyed = $client->get('contact', ['options' => ['limit' => 0]]);
    $this->assertSame([7, 9], array_keys($keyed));

    [$sequentialClient] = $this->client('contact', 'Contact', [['id' => 7], ['id' => 9]]);
    $sequential = $sequentialClient->get('contact', ['sequential' => 1, 'options' => ['limit' => 0]]);
    $this->assertSame([0, 1], array_keys($sequential));
  }

  /**
   * GetSingle returns one record, or nothing when the match is ambiguous.
   *
   * @covers ::getSingle
   */
  public function testGetSingleRequiresExactlyOneMatch(): void {
    [$one] = $this->client('contact', 'Contact', [['id' => 7]]);
    $this->assertSame(['id' => 7], $one->getSingle('contact', ['id' => 7]));

    [$many] = $this->client('contact', 'Contact', [['id' => 7], ['id' => 9]]);
    $this->assertSame([], $many->getSingle('contact', []));

    [$none] = $this->client('contact', 'Contact', []);
    $this->assertSame([], $none->getSingle('contact', ['id' => 404]));
  }

  /**
   * Zero and FALSE must survive value extraction as themselves.
   *
   * @covers ::getValue
   */
  public function testGetValuePreservesFalsyValues(): void {
    [$client] = $this->client('contact', 'Contact', [['id' => 7, 'do_not_email' => 0]]);
    $this->assertSame(0, $client->getValue('contact', ['id' => 7, 'return' => 'do_not_email']));
  }

  /**
   * Builds a client whose createAction() returns an inspectable double.
   *
   * @return array
   *   The client, then the action double.
   */
  private function client(string $api3, string $api4, array $records = [['id' => 1]]): array {
    $registry = $this->createStub(CiviEntityCapabilityRegistryInterface::class);
    $registry->method('getDefinition')->willReturn(['api3' => $api3, 'api4' => $api4]);
    $action = new QueryActionDouble($api4, 'get', $records);
    $client = $this->getMockBuilder(Api4EntityClient::class)
      ->setConstructorArgs([
        $this->createStub(Civicrm::class),
        $registry,
        new CiviEntityFieldMapper($this->createStub(Civicrm::class), $registry),
        $this->createStub(Api4MetadataNormalizer::class),
        new Api4WriteAdapterCollection([]),
      ])
      ->onlyMethods(['createAction'])
      ->getMock();
    $client->method('createAction')->willReturn($action);
    return [$client, $action];
  }

}

/**
 * A real API4 query action which records what CE applied to it.
 */
class QueryActionDouble extends AbstractQueryAction {

  /**
   * Fields passed to setSelect().
   */
  public array $selected = [];

  /**
   * Records execute() should return.
   */
  private array $records;

  public function __construct(string $entityName, string $actionName, array $records = []) {
    parent::__construct($entityName, $actionName);
    $this->records = $records;
  }

  /**
   * {@inheritdoc}
   */
  // phpcs:ignore Drupal.NamingConventions.ValidFunctionName.ScopeNotCamelCaps, PSR2.Methods.MethodDeclaration.Underscore
  public function _run(Result $result) {
    $result->exchangeArray($this->records);
  }

  /**
   * Captures the API4 select list.
   */
  public function setSelect(array $select): static {
    $this->selected = $select;
    return $this;
  }

  /**
   * Whether getCount() asked for a row count.
   */
  public bool $rowCountSelected = FALSE;

  /**
   * Mirrors the row-count selection used by getCount().
   */
  public function selectRowCount(): static {
    $this->rowCountSelected = TRUE;
    return $this;
  }

  /**
   * Returns the canned result without dispatching through the kernel.
   */
  public function execute(): Result {
    $result = new Result();
    $result->exchangeArray($this->records);
    if ($this->rowCountSelected) {
      $result->setCountMatched(count($this->records));
    }
    return $result;
  }

}
