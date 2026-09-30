<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Hook;

use Drupal\civicrm_entity\Cache\CacheInvalidatorInterface;
use Drupal\Core\Hook\Attribute\Hook;

/**
 * Hook implementations for caching.
 */
final class CacheHooks {

  public function __construct(
    private readonly CacheInvalidatorInterface $cacheInvalidator,
  ) {}

  /**
   * Implements hook_cache_flush().
   */
  #[Hook('cache_flush')]
  public function cacheFlush(): void {
    $this->cacheInvalidator->invalidateMetadata();
  }

}
