<?php

/**
 * @file
 * Provides a civicrm_api3() double for unit tests.
 *
 * CiviCRM's procedural API is not autoloadable, so Api3EntityClientTest
 * supplies canned responses through this shim rather than booting CiviCRM.
 */

use Drupal\Tests\civicrm_entity\Unit\Api\Api3EntityClientTest;

if (!function_exists('civicrm_api3')) {

  /**
   * Returns the response registered for "$entity.$action".
   */
  function civicrm_api3(string $entity, string $action, array $params = []) {
    // CiviCRM Entity passes entity names through in whatever case the caller
    // used, so match responses case-insensitively.
    $key = strtolower($entity . '.' . $action);
    Api3EntityClientTest::$requests[] = [$entity, $action, $params];
    foreach (Api3EntityClientTest::$responses as $registered => $response) {
      if (strtolower($registered) === $key) {
        // civicrm_api3() throws on any API3 error; a registered exception
        // reproduces that.
        if ($response instanceof \Throwable) {
          throw $response;
        }
        return $response;
      }
    }
    throw new \RuntimeException('No civicrm_api3 test response registered for ' . $key);
  }

}
