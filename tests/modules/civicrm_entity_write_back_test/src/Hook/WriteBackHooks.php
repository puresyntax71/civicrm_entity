<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity_write_back_test\Hook;

use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Entity\FieldableEntityInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Sets fields in presave from a source field, and logs the save hooks.
 *
 * For each entity type named in the TARGETS state, presave sets the Drupal
 * field FIELD, a CiviCRM base field and, if named, a custom field, each from
 * the source field's value. Every presave, insert and update logs that value
 * and the original's.
 */
class WriteBackHooks {

  /**
   * The state key holding the log.
   */
  public const string LOG = 'civicrm_entity_write_back_test.log';

  /**
   * The state key holding the fields to set, by entity type ID.
   *
   * Each target names its `source` field, its `base` field and, optionally,
   * a `custom` field.
   */
  public const string TARGETS = 'civicrm_entity_write_back_test.targets';

  /**
   * The state key holding the values of `start_date` presave saw, by entity.
   */
  public const string DATES = 'civicrm_entity_write_back_test.dates';

  /**
   * The Drupal field set in presave.
   */
  public const string FIELD = 'field_write_back';

  public function __construct(
    protected StateInterface $state,
  ) {
  }

  /**
   * Implements hook_entity_presave().
   */
  #[Hook('entity_presave')]
  public function presave(EntityInterface $entity): void {
    $target = $this->target($entity);
    if ($target === NULL) {
      return;
    }
    $this->log('presave', $entity, $target);
    $source = (string) $entity->get($target['source'])->value;
    if ($entity->hasField(self::FIELD)) {
      $entity->set(self::FIELD, 'Drupal: ' . $source);
    }
    $entity->set($target['base'], 'Base: ' . $source);
    if (!empty($target['custom']) && $entity->hasField($target['custom'])) {
      $entity->set($target['custom'], 'Custom: ' . $source);
    }
    if ($entity->hasField('start_date')) {
      $dates = $this->state->get(self::DATES, []);
      $dates[$entity->id() ?? 'new'] = $entity->get('start_date')->value;
      $this->state->set(self::DATES, $dates);
    }
  }

  /**
   * Implements hook_entity_insert().
   */
  #[Hook('entity_insert')]
  public function insert(EntityInterface $entity): void {
    if ($target = $this->target($entity)) {
      $this->log('insert', $entity, $target);
    }
  }

  /**
   * Implements hook_entity_update().
   */
  #[Hook('entity_update')]
  public function update(EntityInterface $entity): void {
    if ($target = $this->target($entity)) {
      $this->log('update', $entity, $target);
    }
  }

  /**
   * The target settings for an entity, if its type is one.
   */
  private function target(EntityInterface $entity): ?array {
    $target = $this->state->get(self::TARGETS, [])[$entity->getEntityTypeId()] ?? NULL;
    return $target && $entity instanceof FieldableEntityInterface ? $target : NULL;
  }

  /**
   * Logs a hook as "hook:id[source]", or "hook:id[source<original]".
   */
  private function log(string $hook, FieldableEntityInterface $entity, array $target): void {
    $entry = $hook . ':' . ($entity->id() ?? 'new') . '[' . $entity->get($target['source'])->value;
    if ($original = $entity->getOriginal()) {
      $entry .= '<' . $original->get($target['source'])->value;
    }
    $log = $this->state->get(self::LOG, []);
    $log[] = $entry . ']';
    $this->state->set(self::LOG, $log);
  }

}
