<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Cache;

/**
 * Cache tags owned by this module.
 */
final class CacheTags {

  /**
   * Everything derived from CiviCRM's field, option and custom field metadata.
   */
  public const METADATA = 'civicrm_entity_metadata';

  /**
   * The API backend setting, which shapes CiviCRM's field metadata.
   */
  public const BACKEND = 'config:civicrm_entity.settings';

  /**
   * The API gateway's metadata tag, which the civicrm module drops on a flush.
   */
  public const CIVICRM = 'civicrm';

  /**
   * Cached option lists, dropped on every CiviCRM write.
   */
  public const OPTIONS = 'civicrm_entity_options';

  private function __construct() {}

}
