<?php

namespace Drupal\civicrm_entity_bundles\Routing;

use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Routing\RouteSubscriberBase;
use Drupal\Core\Routing\RoutingEvents;
use Symfony\Component\Routing\RouteCollection;

/**
 * Alters generated routes for CiviCRM Entity entity definitions.
 */
final class RouteSubscriber extends RouteSubscriberBase {

  /**
   * The entity type manager.
   *
   * @var \Drupal\Core\Entity\EntityTypeManagerInterface
   */
  private $entityTypeManager;

  /**
   * The module handler.
   *
   * @var \Drupal\Core\Extension\ModuleHandlerInterface
   */
  protected $moduleHandler;

  /**
   * RouteSubscriber constructor.
   *
   * @param \Drupal\Core\Entity\EntityTypeManagerInterface $entity_type_manager
   *   The entity type manager.
   * @param \Drupal\Core\Extension\ModuleHandlerInterface $module_handler
   *   The module handler.
   */
  public function __construct(EntityTypeManagerInterface $entity_type_manager, ModuleHandlerInterface $module_handler) {
    $this->entityTypeManager = $entity_type_manager;
    $this->moduleHandler = $module_handler;
  }

  /**
   * {@inheritdoc}
   */
  protected function alterRoutes(RouteCollection $collection) {
    // Only run if Field UI is installed.
    if (!$this->moduleHandler->moduleExists('field_ui')) {
      return;
    }

    $has_layout_builder = $this->moduleHandler->moduleExists('layout_builder');
    foreach ($this->entityTypeManager->getDefinitions() as $entity_type_id => $entity_type) {
      if (!$entity_type->get('civicrm_entity_ui_exposed')) {
        continue;
      }
      if (!$entity_type->hasKey('bundle')) {
        continue;
      }

      // Discover Field UI routes by their marker so newly added core routes,
      // including the display overview, also receive the default bundle.
      // These entities have a bundle key but no bundle config entity type for
      // Field UI's access checks to resolve when the default is empty.
      $field_ui_routes = [];
      foreach ($collection as $route_name => $route) {
        if ($route->getOption('_field_ui') && $route->getDefault('entity_type_id') === $entity_type_id) {
          $field_ui_routes[$route_name] = ['bundle' => $entity_type_id];
        }
      }

      $field_ui_routes += [
        "entity.field_config.{$entity_type_id}_storage_edit_form" => [
          'bundle' => $entity_type_id,
        ],
      ];

      if ($has_layout_builder) {
        $field_ui_routes["layout_builder.defaults.$entity_type_id.view"] = [
          'bundle' => $entity_type_id,
        ];
        $field_ui_routes["layout_builder.overrides.$entity_type_id.view"] = [
          'bundle' => $entity_type_id,
        ];

        $field_ui_routes["layout_builder.defaults.$entity_type_id.discard_changes"] = [
          'bundle' => $entity_type_id,
        ];

        $field_ui_routes["layout_builder.defaults.$entity_type_id.disable"] = [
          'bundle' => $entity_type_id,
        ];
      }

      if ($this->moduleHandler->moduleExists('base_field_override_ui')) {
        $field_ui_routes["entity.base_field_override.{$entity_type_id}_base_field_override_add_form"] = [
          'bundle' => $entity_type_id,
        ];

        $field_ui_routes["entity.base_field_override.{$entity_type_id}_base_field_override_add_form"] = [
          'bundle' => $entity_type_id,
        ];

        $field_ui_routes["entity.base_field_override.{$entity_type_id}_base_field_override_edit_form"] = [
          'bundle' => $entity_type_id,
        ];

        $field_ui_routes["entity.base_field_override.{$entity_type_id}.base_field_override_ui_fields"] = [
          'bundle' => $entity_type_id,
        ];
      }

      foreach ($field_ui_routes as $route_name => $defaults) {
        $route = $collection->get($route_name);

        if ($route) {
          foreach ($defaults as $name => $default) {
            $route->setDefault($name, $default);
          }
        }
      }
    }
  }

  /**
   * {@inheritdoc}
   */
  public static function getSubscribedEvents() : array {
    $events = parent::getSubscribedEvents();
    // Field UI's route subscriber runs at -100.
    $events[RoutingEvents::ALTER] = ['onAlterRoutes', -250];
    return $events;
  }

}
