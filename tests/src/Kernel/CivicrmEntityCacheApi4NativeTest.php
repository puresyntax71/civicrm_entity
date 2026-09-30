<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests caching and invalidation with the API4 native backend.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class CivicrmEntityCacheApi4NativeTest extends CivicrmEntityCacheTest {

  /**
   * {@inheritdoc}
   */
  protected const string API_BACKEND = CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE;

}
