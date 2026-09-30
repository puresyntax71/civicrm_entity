<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Drupal\civicrm_entity\Api\CiviEntityApiException;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A unique-constraint violation names the field it was about.
 *
 * CiviCRM's `civi.api4.validate` event does not check database constraints, so
 * a duplicate is not a validation failure -- it is a save that fails, and it
 * used to fail saying only "DB Error: already exists", attributed to nothing.
 * On a form that is a page-level error sitting next to the field that caused
 * it, with no indication of which field that was.
 *
 * The gateway now reads the driver's error code and the index name out of the
 * exception and resolves the index back to its columns through the DAO. This
 * asserts the mapping end to end, because every part of it -- the MySQL error
 * code, the message format, the DAO's index metadata -- belongs to something
 * outside this module and could change under it.
 *
 * Recorded as B3 in docs/outstanding-punch-list.md.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class DuplicateKeyErrorTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * A duplicate name reports against `name`, not against the record.
   */
  public function testDuplicateUniqueKeyIsAttributedToItsField(): void {
    // Campaign has the unique key this probes (civicrm_campaign.UI_name), and
    // a fresh kernel install has CiviCampaign off; since F23 the gateway
    // refuses to write an entity whose component is disabled, in every mode.
    $this->enableComponent('CiviCampaign', 'campaign', 'Campaign');
    $gateway = $this->container->get('civicrm_entity.gateway');
    $values = [
      'title' => 'Duplicate key probe',
      'name' => 'duplicate_key_probe',
      'campaign_type_id' => 1,
    ];
    $gateway->save('campaign', $values);

    try {
      // civicrm_campaign.UI_name is unique, so this is the same row again.
      $gateway->save('campaign', $values);
      $this->fail('A duplicate campaign name should not have saved.');
    }
    catch (CiviEntityApiException $exception) {
      $this->assertSame('already_exists', $exception->getErrorCode());
      $this->assertSame(
        ['name'],
        array_keys($exception->getFieldErrors()),
        'The violation must name the column the unique index covers.',
      );
      $this->assertSame(
        'already_exists',
        $exception->getFieldErrors()['name']['code'],
      );
    }
  }

  /**
   * A failure that is not a duplicate key is left alone.
   *
   * The mapping is keyed on MySQL's 1062; anything else has to keep whatever
   * error data CiviCRM gave it, including none.
   */
  public function testUnrelatedFailuresAreNotAttributed(): void {
    $gateway = $this->container->get('civicrm_entity.gateway');

    try {
      // A contact_id that does not exist: a foreign key failure, not 1062.
      $gateway->save('address', [
        'contact_id' => 99999999,
        'location_type_id' => 1,
        'street_address' => '1 Nowhere',
      ]);
      $this->fail('An address referencing no contact should not have saved.');
    }
    catch (CiviEntityApiException $exception) {
      $this->assertNotSame('already_exists', $exception->getErrorCode());
    }
  }

}
