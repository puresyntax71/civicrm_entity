<?php

namespace Drupal\Tests\civicrm_entity\Unit\Traits;

/**
 * Makes CiviCRM's runtime-loaded CRM_* classes available to unit tests.
 *
 * CiviCRM registers its own class loader rather than exposing CRM_* through
 * Composer's PSR-4 autoloader, so a unit test that touches API4 action classes
 * has to register it explicitly. Registering the loader does not connect to a
 * database or bootstrap CiviCRM.
 */
trait CivicrmClassLoaderTrait {

  /**
   * Registers CiviCRM's class loader once per process.
   */
  protected static function registerCivicrmClassLoader(): void {
    if (class_exists('CRM_Core_DAO', FALSE)) {
      return;
    }
    $loader = dirname(DRUPAL_ROOT) . '/vendor/civicrm/civicrm-core/CRM/Core/ClassLoader.php';
    if (!is_file($loader)) {
      throw new \RuntimeException('CiviCRM core is not available at ' . $loader);
    }
    require_once $loader;
    \CRM_Core_ClassLoader::singleton()->register();
  }

}
