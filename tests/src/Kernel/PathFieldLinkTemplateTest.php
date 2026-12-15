<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Drupal\Core\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Tests that only entity types with a page get the URL alias field.
 *
 * Computing an alias calls toUrl(), which throws for a type without a
 * canonical link template, so such a type must not carry the field.
 *
 * @see \Drupal\civicrm_entity\Entity\CivicrmEntity::baseFieldDefinitions()
 */
#[Group('civicrm_entity')]
#[RunTestsInSeparateProcesses]
final class PathFieldLinkTemplateTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'path',
    'path_alias',
  ];

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    parent::alter($container);
    // CiviCRM builds URLs through Drupal's path processors while installing,
    // before the path_alias table exists.
    $container->removeDefinition('path_alias.path_processor');
  }

  /**
   * The path field follows the type's "View" page setting.
   */
  public function testPathFieldNeedsCanonicalLink(): void {
    $this->assertFalse($this->hasPathField([]), 'No View page, no alias field.');
    $this->assertTrue($this->hasPathField(['view' => 'view']), 'View page, alias field.');
  }

  /**
   * Whether civicrm_event has a path field with the given pages enabled.
   *
   * @param array $enable_links
   *   The enabled pages, as the settings form saves them.
   *
   * @return bool
   *   TRUE if the path base field is defined.
   */
  private function hasPathField(array $enable_links): bool {
    $this->config('civicrm_entity.settings')
      ->set('enabled_entity_types', ['civicrm_event'])
      ->set('enable_links_per_type', ['civicrm_event' => ['values' => $enable_links]])
      ->save();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $fields = $this->container->get('entity_field.manager')->getBaseFieldDefinitions('civicrm_event');
    return isset($fields['path']);
  }

}
