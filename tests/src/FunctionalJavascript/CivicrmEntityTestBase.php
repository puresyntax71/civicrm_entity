<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\FunctionalJavascript;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\Core\Url;
use Drupal\Tests\civicrm\FunctionalJavascript\CiviCrmTestBase;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Base class for CiviCRM Entity tests.
 *
 * @method JSWebAssert assertSession(?string $name = NULL)
 */
abstract class CivicrmEntityTestBase extends CiviCrmTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'civicrm_entity',
    'civicrm_entity_bundles',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function installModulesFromClassProperty(ContainerInterface $container) {
    // CiviCRM must finish its install hook and create civicrm.settings.php
    // before Drupal validates configuration for dependent modules. Drupal 12
    // performs that validation while enabling the full module list, which can
    // initialize CiviCRM before its install hook has run.
    $success = $container->get('module_installer')->install(['civicrm'], TRUE);
    $this->assertTrue($success, 'Enabled module: civicrm');

    // The module installer rebuilt the container. The parent then installs the
    // remaining modules from the class hierarchy; civicrm is already enabled.
    $this->container = \Drupal::getContainer();
    parent::installModulesFromClassProperty($this->container);
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    // Unlike the kernel suite, a browser test installs the module for real,
    // so config/install applies and this suite would otherwise run in
    // `api4_native` -- where base fields are renamed, retyped, and in some
    // cases unlimited-cardinality. These tests assert the API3-compatible
    // schema, and they are pinned to it rather than rewritten, because that
    // schema is what every upgraded site runs and it needs browser coverage.
    // Coverage of the shipped default belongs in its own test.
    //
    // This is the only suite the install default actually reaches, so it is
    // the only pin here that changes behaviour.
    $this->config('civicrm_entity.settings')
      ->set('api_backend', CiviEntityCapabilityRegistryInterface::MODE_API3)
      ->save();
  }

  /**
   * Enable CiviCRM Entity types.
   *
   * @param array $entity_types
   *   The entity type Ids.
   */
  protected function enableCivicrmEntityTypes(array $entity_types): void {
    $this->drupalGet(Url::fromRoute('civicrm_entity.settings'));
    $page = $this->getSession()->getPage();
    foreach ($entity_types as $entity_type) {
      $page->checkField("enabled_entity_types[$entity_type][enabled]");
    }
    $page->pressButton('Save configuration');
    $this->assertSession()->pageTextContains('The configuration options have been saved.');
  }

}
