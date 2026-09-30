<?php

namespace Drupal\Tests\civicrm_entity\Kernel;

use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\Entity\CivicrmEntity;
use Drupal\Core\Entity\EntityStorageException;
use Drupal\datetime\Plugin\Field\FieldType\DateTimeItemInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;

/**
 * Tests the storage.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class CivicrmStorageGetTest extends CivicrmEntityTestBase {

  /**
   * The CiviCRM API failure configured for a test.
   *
   * @var \Throwable|null
   */
  private ?\Throwable $storageFailure = NULL;

  /**
   * Configures failures for storage error tests.
   *
   * @param \Prophecy\Prophecy\ObjectProphecy $civicrm_api_mock
   *   The CiviCRM API mock.
   */
  protected function configureCiviCrmApiMock($civicrm_api_mock): void {
    $failure = $this->storageFailure();
    switch ($this->name()) {
      case 'testLoadMultipleThrowsForIdEnumerationFailure':
        // @phpstan-ignore-next-line
        $civicrm_api_mock->get('event', [
          'return' => ['id'],
          'options' => ['limit' => 0],
        ])->willThrow($failure);
        break;

      case 'testLoadMultipleThrowsForFieldMetadataFailure':
        // @phpstan-ignore-next-line
        $civicrm_api_mock->getFields('event')->willThrow($failure);
        break;

      case 'testLoadMultipleThrowsForRecordFailure':
        // @phpstan-ignore-next-line
        $civicrm_api_mock->get('event', [
          'id' => [
            'IN' => [1],
          ],
          'return' => array_keys($this->sampleEventsGetFields()),
          'options' => ['limit' => 0],
        ])->willThrow($failure);
        break;
    }
  }

  /**
   * Tests that an empty response represents no entities.
   */
  public function testLoadMultipleReturnsEmptyArrayForEmptyResponse(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_event');

    $this->assertSame([], $storage->loadMultiple());
  }

  /**
   * Tests that ID enumeration failures are exposed.
   */
  public function testLoadMultipleThrowsForIdEnumerationFailure(): void {
    $this->assertStorageFailure('civicrm_event', NULL);
  }

  /**
   * Tests that field metadata failures are exposed.
   */
  public function testLoadMultipleThrowsForFieldMetadataFailure(): void {
    $this->assertStorageFailure('civicrm_event', [1]);
  }

  /**
   * Tests that record failures are exposed.
   */
  public function testLoadMultipleThrowsForRecordFailure(): void {
    $this->assertStorageFailure('civicrm_event', [1]);
  }

  /**
   * Asserts that a storage load retains the configured API failure.
   *
   * @param string $entity_type_id
   *   The Drupal entity type ID.
   * @param array|null $ids
   *   The IDs to load, or NULL to enumerate all IDs.
   */
  private function assertStorageFailure(string $entity_type_id, ?array $ids): void {
    $storage = $this->container->get('entity_type.manager')->getStorage($entity_type_id);

    try {
      $storage->loadMultiple($ids);
      $this->fail('Expected the CiviCRM API failure to be exposed.');
    }
    catch (EntityStorageException $exception) {
      $this->assertSame($this->storageFailure(), $exception->getPrevious());
    }
  }

  /**
   * Gets the failure shared by the mock setup and assertion.
   */
  private function storageFailure(): \Throwable {
    return $this->storageFailure ??= new \Error('CiviCRM API unavailable.');
  }

  /**
   * Tests getting a single entity.
   */
  public function testGet() {
    $result = $this->container->get('civicrm_entity.api')->get('event', [
      'id' => [
        'IN' => [1],
      ],
      'return' => array_keys($this->sampleEventsGetFields()),
      'options' => ['limit' => 0],
    ]);
    $this->assertEquals('Fall Fundraiser Dinner', $result[0]['title']);

    $result = $this->container->get('civicrm_entity.api')->get('contact', [
      'id' => [
        'IN' => [10],
      ],
      'return' => array_keys($this->sampleContactGetFields()),
      'options' => ['limit' => 0],
    ]);
    $this->assertEquals('Emma Neal', $result[0]['display_name']);
  }

  /**
   * Tests loading an entity through storage.
   */
  public function testLoadEvent() {
    $storage = $this->container->get('entity_type.manager')
      ->getStorage('civicrm_event');
    /** @var \Drupal\civicrm_entity\Entity\CivicrmEntity $entity */
    $entity = $storage->load(1);
    $this->assertInstanceOf(CivicrmEntity::class, $entity);
    $this->assertEquals($entity->id(), 1);
    $this->assertEquals($entity->get('title')->value, 'Fall Fundraiser Dinner');
    $this->assertEquals('2018-05-02T07:00:00', $entity->get('start_date')->value);
    // @phpstan-ignore property.notFound
    $this->assertEquals('2018/05/02', $entity->get('start_date')->date->format('Y/m/d'));
    // @phpstan-ignore property.notFound
    $this->assertTrue((bool) $entity->get('is_public')->first()->value);
  }

  /**
   * Tests loading a contact.
   */
  public function testLoadContact() {
    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
    /** @var \Drupal\civicrm_entity\Entity\CivicrmEntity $entity */
    $entity = $storage->load(10);
    $this->assertInstanceOf(CivicrmEntity::class, $entity);
    $this->assertEquals($entity->id(), 10);
    // @phpstan-ignore property.notFound
    $this->assertEquals($entity->get('display_name')->value, 'Emma Neal');
    // @phpstan-ignore property.notFound
    $this->assertEquals('1982/06/28', $entity->get('birth_date')->date->format('Y/m/d'));
  }

  /**
   * Tests datetime fields and timezone conversions.
   *
   * CiviCRM stores times in the user's timezone. However Drupal assumes all
   * times are in UTC. When loading a date time, CiviEntityStorage converts
   * the time into UTC so that Drupal handles the timezone correctly.
   *
   * @param array $original_datetimes
   *   Original datetimes.
   * @param array $expected_utc_datetime
   *   Expected datetimes.
   * @param string $timezone
   *   The timezone.
   *
   * @throws \Drupal\Component\Plugin\Exception\InvalidPluginDefinitionException
   * @throws \Drupal\Component\Plugin\Exception\PluginNotFoundException
   */
  #[DataProvider('datetimeTimezoneDataProvider')]
  public function testDatetimeTimezone(array $original_datetimes, array $expected_utc_datetime, $timezone) {
    date_default_timezone_set($timezone);
    $civicrm_api_mock = $this->prophesize(CiviCrmApiInterface::class);
    // @phpstan-ignore-next-line
    $civicrm_api_mock->get('event', [
      'id' => 1,
      'return' => array_keys($this->sampleEventsGetFields()),
    ])->willReturn([$original_datetimes]);

    $storage = $this->container->get('entity_type.manager')
      ->getStorage('civicrm_event');
    /** @var \Drupal\civicrm_entity\Entity\CivicrmEntity $entity */
    $entity = $storage->load(1);
    foreach ($expected_utc_datetime as $field_name => $field_data) {
      $this->assertEquals(
        $field_data,
        // @phpstan-ignore property.notFound
        $entity->get($field_name)->date->format(DateTimeItemInterface::DATETIME_STORAGE_FORMAT)
      );
    }
  }

  /**
   * Provides datetime and timezone test data.
   */
  public static function datetimeTimezoneDataProvider() {
    yield [
      [
        'start_date' => '2018-05-02 17:00:00',
        'end_date' => '2018-05-04 17:00:00',
      ],
      // America/Chicago is UTC-5.
      [
        'start_date' => '2018-05-02T22:00:00',
        'end_date' => '2018-05-04T22:00:00',
      ],
      'America/Chicago',
    ];
    yield [
      [
        'start_date' => '2018-05-02 17:00:00',
        'end_date' => '2018-05-04 17:00:00',
      ],
      [
        'start_date' => '2018-05-02T17:00:00',
        'end_date' => '2018-05-04T17:00:00',
      ],
      'UTC',
    ];
    yield [
      [
        'start_date' => '2018-05-02 17:00:00',
        'end_date' => '2018-05-04 17:00:00',
      ],
      // Europe/Berlin if UTC-2.
      [
        'start_date' => '2018-05-02T15:00:00',
        'end_date' => '2018-05-04T15:00:00',
      ],
      'Europe/Berlin',
    ];
  }

}
