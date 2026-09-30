<?php

namespace Drupal\civicrm_entity\Api;

/**
 * Stores and restores full active-configuration snapshots for rewrites.
 */
interface CiviEntityConfigSnapshotManagerInterface {

  /**
   * Captures the current active configuration and returns its identifier.
   */
  public function create(): string;

  /**
   * Checks whether a snapshot is available.
   */
  public function exists(string $id): bool;

  /**
   * Restores a snapshot when it exists.
   */
  public function restore(string $id): void;

}
