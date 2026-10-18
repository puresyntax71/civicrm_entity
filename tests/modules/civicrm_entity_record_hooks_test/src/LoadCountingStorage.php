<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity_record_hooks_test;

use Drupal\civicrm_entity\CiviEntityStorage;

/**
 * Counts the loads asked of a CiviCRM entity storage.
 *
 * Only the outermost call is counted: loadUnchanged() can load in turn.
 */
class LoadCountingStorage extends CiviEntityStorage {

  /**
   * The loads asked of every such storage, each as "method:id".
   *
   * @var string[]
   */
  public static array $loads = [];

  /**
   * How deep the current load is nested inside counted ones.
   */
  protected int $depth = 0;

  /**
   * {@inheritdoc}
   */
  public function load($id) {
    return $this->count('load', $id, fn () => parent::load($id));
  }

  /**
   * {@inheritdoc}
   */
  public function loadUnchanged($id) {
    return $this->count('loadUnchanged', $id, fn () => parent::loadUnchanged($id));
  }

  /**
   * Records a load unless another counted load asked for it.
   */
  protected function count(string $method, int|string $id, callable $load): mixed {
    if ($this->depth === 0) {
      static::$loads[] = $method . ':' . $id;
    }
    $this->depth++;
    try {
      return $load();
    }
    finally {
      $this->depth--;
    }
  }

}
