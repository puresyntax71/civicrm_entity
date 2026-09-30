<?php

namespace Drupal\Tests\civicrm_entity\Unit\Plugin\views\access;

use Drupal\civicrm_entity\Plugin\views\access\ContactChecksum;
use Drupal\user\RoleStorageInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Tests checksum Views access cacheability.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Plugin\views\access\ContactChecksum
 */
#[Group('civicrm_entity')]
class ContactChecksumTest extends TestCase {

  /**
   * Tests cache contexts include roles and the checksum route arguments.
   *
   * @covers ::getCacheContexts
   * @covers ::getCacheMaxAge
   */
  public function testCacheMetadataVariesByChecksumRouteArguments(): void {
    $plugin = new ContactChecksum(
      [],
      'civicrm_entity_contact_checksum',
      [],
      $this->createStub(RoleStorageInterface::class),
    );

    $this->assertSame([
      'user.roles',
      'url.query_args:cid1',
      'url.query_args:cs',
    ], $plugin->getCacheContexts());
    $this->assertSame(0, $plugin->getCacheMaxAge());
  }

}
