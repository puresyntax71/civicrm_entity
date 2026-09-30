<?php

namespace Drupal\Tests\civicrm_entity\Kernel\Handler;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\KernelTests\KernelTestBase;
use Drupal\Tests\civicrm_entity\Traits\CivicrmEntityTrait;
use Drupal\Tests\views\Kernel\ViewsKernelTestBase;
use Drupal\views\Tests\ViewTestData;

/**
 * Test base for views kernel test.
 */
abstract class KernelHandlerTestBase extends ViewsKernelTestBase {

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
    'civicrm_entity_test_views',
  ];

  /**
   * {@inheritdoc}
   *
   * @phpstan-ignore phpunit.callParent
   */
  protected function setUp($import_test_views = TRUE) : void {
    KernelTestBase::setUp();
    $this->setUpCivicrm();

    // Pinned for the same reason as
    // \Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase::setUp():
    // these Views handler tests assert the API3-compatible schema, and this
    // is a separate base class, so it does not inherit that pin. Set before
    // setUpFixtures(), which derives base fields.
    $this->config('civicrm_entity.settings')
      ->set('api_backend', CiviEntityCapabilityRegistryInterface::MODE_API3)
      ->save();

    $this->setUpFixtures();

    if ($import_test_views) {
      ViewTestData::createTestViews(static::class, ['civicrm_entity_test_views']);
    }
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
  protected function tearDown() : void {
    $this->tearDownCivicrm();
    parent::tearDown();
  }

}
