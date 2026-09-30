<?php

namespace Drupal\Tests\civicrm_entity\Unit\Traits;

use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;
use Drupal\civicrm_entity\Api\Write\ActionScheduleWriteAdapter;
use Drupal\civicrm_entity\Api\Write\ActivityWriteAdapter;
use Drupal\civicrm_entity\Api\Write\AddressWriteAdapter;
use Drupal\civicrm_entity\Api\Write\Api4WriteAdapterCollection;
use Drupal\civicrm_entity\Api\Write\CaseWriteAdapter;
use Drupal\civicrm_entity\Api\Write\ContactWriteAdapter;
use Drupal\civicrm_entity\Api\Write\ContributionWriteAdapter;
use Drupal\civicrm_entity\Api\Write\CustomFieldWriteAdapter;
use Drupal\civicrm_entity\Api\Write\GroupContactWriteAdapter;
use Drupal\civicrm_entity\Api\Write\LocBlockWriteAdapter;
use Drupal\civicrm_entity\Api\Write\MailingWriteAdapter;
use Drupal\civicrm_entity\Api\Write\MembershipWriteAdapter;
use Drupal\civicrm_entity\Api\Write\ParticipantWriteAdapter;
use Drupal\civicrm_entity\Api\Write\PaymentProcessorWriteAdapter;
use Drupal\civicrm_entity\Api\Write\PledgePaymentWriteAdapter;
use Drupal\civicrm_entity\Api\Write\PledgeWriteAdapter;
use Drupal\civicrm_entity\Api\Write\RelationshipWriteAdapter;

/**
 * Builds the module's write adapters the way the container would.
 *
 * The container collects them by tag; unit tests have no container, so this
 * instantiates the same sixteen classes into a collection. Keeping the list
 * here, in one place, is what lets the collection test check it against the
 * services file and the classes on disk.
 */
trait WriteAdapterCollectionTrait {

  /**
   * Every write adapter the module ships.
   *
   * @return string[]
   *   Fully qualified class names.
   */
  protected static function writeAdapterClasses(): array {
    return [
      ActionScheduleWriteAdapter::class,
      ActivityWriteAdapter::class,
      AddressWriteAdapter::class,
      CaseWriteAdapter::class,
      ContactWriteAdapter::class,
      ContributionWriteAdapter::class,
      CustomFieldWriteAdapter::class,
      GroupContactWriteAdapter::class,
      LocBlockWriteAdapter::class,
      MailingWriteAdapter::class,
      MembershipWriteAdapter::class,
      ParticipantWriteAdapter::class,
      PaymentProcessorWriteAdapter::class,
      PledgePaymentWriteAdapter::class,
      PledgeWriteAdapter::class,
      RelationshipWriteAdapter::class,
    ];
  }

  /**
   * Builds a collection holding one instance of every shipped adapter.
   *
   * @param \Drupal\civicrm_entity\Api\CiviEntityFieldMapper $fieldMapper
   *   The field mapper the Contact adapter dedupes through.
   */
  protected static function writeAdapters(CiviEntityFieldMapper $fieldMapper): Api4WriteAdapterCollection {
    $adapters = [];
    foreach (self::writeAdapterClasses() as $class) {
      $adapters[] = $class === ContactWriteAdapter::class ? new $class($fieldMapper) : new $class();
    }
    return new Api4WriteAdapterCollection($adapters);
  }

}
