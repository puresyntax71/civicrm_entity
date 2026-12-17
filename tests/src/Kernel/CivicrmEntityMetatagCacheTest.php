<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\metatag\MetatagManagerInterface;
use Drupal\Tests\civicrm_entity\Traits\CivicrmEntityTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that caching a loaded entity does not compute its meta tags.
 *
 * Meta tag tokens such as [current-page:url] run the router, whose parameter
 * converter loads the same entity again, so computing them while a load is
 * cached loops until PHP runs out of memory.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class CivicrmEntityMetatagCacheTest extends KernelTestBase {

  use CivicrmEntityTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system',
    'user',
    'civicrm',
    'civicrm_entity',
    'civicrm_entity_bundles',
    'field',
    'filter',
    'text',
    'options',
    'link',
    'datetime',
    'token',
    'metatag',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->setUpCivicrm();
    $this->config('civicrm_entity.settings')
      ->set('api_backend', CiviEntityCapabilityRegistryInterface::MODE_API3)
      ->set('enabled_entity_types', ['civicrm_contact'])
      ->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
  }

  /**
   * {@inheritdoc}
   */
  protected function bootEnvironment(): void {
    parent::bootEnvironment();
    $this->bootEnvironmentCivicrm();
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    $this->tearDownCivicrm();
    parent::tearDown();
  }

  /**
   * Tests that meta tags are computed on demand, not when a load is cached.
   */
  public function testCachingLoadedEntityDoesNotComputeMetaTags(): void {
    $id = (int) $this->container->get('civicrm_entity.api')->save('Contact', [
      'contact_type' => 'Individual',
      'first_name' => 'Anne',
      'last_name' => 'Test',
    ])['id'];

    $computed = 0;
    $manager = $this->createMock(MetatagManagerInterface::class);
    $manager->method('tagsFromEntityWithDefaults')
      ->willReturnCallback(function () use (&$computed): array {
        $computed++;
        return [];
      });
    $this->container->set('metatag.manager', $manager);

    $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_contact');
    $definitions = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('civicrm_contact');
    $this->assertSame('metatag_computed', $definitions['metatag']->getType());

    $entity = $storage->load($id);
    $this->assertNotFalse($this->container->get('cache.civicrm_entity')->get('values:civicrm_contact:' . $id));
    $this->assertSame(0, $computed, 'Caching the load did not compute meta tags.');

    $entity->get('metatag')->getValue();
    $this->assertSame(1, $computed, 'Meta tags are still computed when read.');
  }

}
