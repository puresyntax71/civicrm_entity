<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that saving an entity leaves its dates where they were.
 *
 * West of UTC, a date-only value was moved into the site's timezone on the
 * way to CiviCRM, which sent the day before: every Drupal save of a contact
 * moved its birth date back a day (punch list I4). A date and time is an
 * instant, and is still converted.
 *
 * @see \Drupal\civicrm_entity\Entity\CivicrmEntity::civicrmApiNormalize()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class DateSaveRoundTripTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Every backend mode.
   */
  public static function modeProvider(): array {
    return [
      'api3' => ['api3'],
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * Two saves leave a birth date and an activity's date and time alone.
   */
  #[DataProvider('modeProvider')]
  public function testSavesKeepDates(string $mode): void {
    date_default_timezone_set('America/Denver');
    $this->config('system.date')->set('timezone.default', 'America/Denver')->save();
    $this->config('civicrm_entity.settings')
      ->set('api_backend', $mode)
      ->set('check_permissions', FALSE)
      ->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Dated')
      ->addValue('birth_date', '1990-05-15')
      ->execute()
      ->first()['id'];
    $activityId = (int) Activity::create(FALSE)
      ->addValue('activity_type_id:name', 'Meeting')
      ->addValue('source_contact_id', $contactId)
      ->addValue('subject', 'Dated meeting')
      ->addValue('activity_date_time', '2026-03-01 09:30:00')
      ->execute()
      ->first()['id'];

    foreach ([1, 2] as $save) {
      $this->resave('civicrm_contact', $contactId);
      $this->resave('civicrm_activity', $activityId);
      $this->assertSame(
        '1990-05-15',
        Contact::get(FALSE)->addSelect('birth_date')->addWhere('id', '=', $contactId)->execute()->first()['birth_date'],
        "Birth date after save $save in $mode",
      );
      $this->assertSame(
        '2026-03-01 09:30:00',
        Activity::get(FALSE)->addSelect('activity_date_time')->addWhere('id', '=', $activityId)->execute()->first()['activity_date_time'],
        "Activity date and time after save $save in $mode",
      );
    }
  }

  /**
   * Loads an entity afresh from CiviCRM and saves it unchanged.
   */
  private function resave(string $entityTypeId, int $id): void {
    $storage = $this->container->get('entity_type.manager')->getStorage($entityTypeId);
    $storage->resetCache([$id]);
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $storage->load($id)->save();
  }

}
