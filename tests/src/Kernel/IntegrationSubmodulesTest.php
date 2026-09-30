<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use PHPUnit\Framework\Attributes\Group;

/**
 * Tests optional integration submodule discovery on supported Drupal versions.
 *
 * The integration submodules depend on contributed modules which are optional
 * and, at the time of writing, Drupal 11-only. PHPUnit 12 no longer reads
 * `@requires module`, so availability is checked explicitly below rather than
 * through an annotation that silently does nothing.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class IntegrationSubmodulesTest extends CivicrmEntityTestBase {

  /**
   * Tests that integration classes load only after their modules are enabled.
   */
  public function testIntegrationSubmodules(): void {
    $this->skipUnlessIntegrationsAreInstallable();
    $integrations = [
      'civicrm_entity_vbo',
      'civicrm_entity_rules',
      'civicrm_entity_search_api',
      'civicrm_entity_field_group',
      'civicrm_entity_ds',
    ];

    $this->assertTrue(
      $this->container->get('module_installer')->install($integrations, TRUE)
    );
    foreach ($integrations as $integration) {
      $this->assertTrue($this->container->get('module_handler')->moduleExists($integration));
    }

    $definitions = $this->container->get('plugin.manager.action')->getDefinitions();
    $this->assertArrayHasKey('civicrm_contact_add_to_group', $definitions);
    $this->assertTrue($this->container->has('Drupal\\civicrm_entity_rules\\Hook\\RulesHooks'));
    $this->assertTrue($this->container->has('civicrm_entity_search_api.subscriber'));
    $this->assertTrue($this->container->has('Drupal\\civicrm_entity_field_group\\Hook\\BundleHooks'));
    $this->assertTrue($this->container->has('Drupal\\civicrm_entity_ds\\Hook\\BundleHooks'));
  }

  /**
   * Skips unless every contributed dependency is present and installable.
   */
  private function skipUnlessIntegrationsAreInstallable(): void {
    $extensions = $this->container->get('extension.list.module');
    $required = [
      'ds',
      'field_group',
      'rules',
      'search_api',
      'typed_data',
      'views_bulk_operations',
    ];
    foreach ($required as $module) {
      if (!$extensions->exists($module)) {
        $this->markTestSkipped(sprintf('The %s module is not available.', $module));
      }
    }
    // The integration submodules declare the same core range as civicrm_entity
    // (since 2026-09-02; they were Drupal 11-only before), but a dependency can
    // still make one incompatible with the running core, so a skip here is a
    // report rather than a failed install.
    foreach (array_keys($extensions->getList()) as $module) {
      if (str_starts_with($module, 'civicrm_entity_')
        && !empty($extensions->get($module)->info['core_incompatible'])) {
        $this->markTestSkipped(sprintf('%s is not compatible with this version of Drupal core.', $module));
      }
    }
  }

}
