<?php

namespace Drupal\civicrm_entity;

use Drupal\civicrm_entity\Api\Write\Api4WriteAdapterInterface;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\DependencyInjection\ServiceModifierInterface;
use Drupal\Core\DependencyInjection\ServiceProviderInterface;

/**
 * Defines a service provider for the CiviCRM Entity module.
 */
final class CivicrmEntityServiceProvider implements ServiceProviderInterface, ServiceModifierInterface {

  /**
   * {@inheritdoc}
   */
  public function register(ContainerBuilder $container): void {
    // Any service implementing the write-adapter interface is collected,
    // whichever module declares it, as long as the service is autoconfigured.
    // The module's own adapters are tagged explicitly in the services file as
    // well, so the mechanism is visible there.
    $container->registerForAutoconfiguration(Api4WriteAdapterInterface::class)
      ->addTag('civicrm_entity.api4_write_adapter');
  }

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container): void {
    if ($container->hasDefinition('content_uninstall_validator')) {
      $definition = $container->getDefinition('content_uninstall_validator');
      $definition->setClass('Drupal\civicrm_entity\Entity\ContentUninstallValidator');
    }
  }

}
