<?php

namespace Drupal\civicrm_entity\Entity;

/**
 * A record of a multi-record custom group.
 *
 * Each active multi-record group whose extended entity is a registered type
 * has an entity type of its own, in `auto` and `api4_native`. Its entity type
 * carries the group's description as `civicrm_custom_record`.
 *
 * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordTypeRegistry
 * @see docs/multi-record-phase-2-plan.md
 */
class CivicrmCustomRecord extends CivicrmEntity {

  /**
   * How many saves or deletes of records Drupal is in the middle of.
   *
   * Drupal fires the entity hooks itself for a record it writes. CiviCRM then
   * reports the write through its custom-data hooks, which name no record
   * Drupal could compare with the one being saved, so the forwarding asks
   * this instead.
   *
   * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordHookSubscriber
   */
  protected static int $drupalWrites = 0;

  /**
   * Whether Drupal is saving or deleting a record.
   */
  public static function isDrupalWriting(): bool {
    return self::$drupalWrites > 0;
  }

  /**
   * {@inheritdoc}
   */
  public function save(): int {
    self::$drupalWrites++;
    try {
      return parent::save();
    }
    finally {
      self::$drupalWrites--;
    }
  }

  /**
   * {@inheritdoc}
   */
  public function delete() {
    self::$drupalWrites++;
    try {
      parent::delete();
    }
    finally {
      self::$drupalWrites--;
    }
  }

  /**
   * {@inheritdoc}
   *
   * A record has no title of its own: it is the group's title and its number.
   */
  public function label() {
    $entity_type = $this->getEntityType();
    $title = $entity_type->get('civicrm_custom_record')['title'] ?? $entity_type->getLabel();
    $id = $this->id();
    return $id === NULL || $id === '' ? (string) $title : sprintf('%s #%s', $title, $id);
  }

}
