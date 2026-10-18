<?php

namespace Drupal\civicrm_entity\Routing;

use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Routing\AdminHtmlRouteProvider;
use Symfony\Component\Routing\Route;
use Symfony\Component\Routing\RouteCollection;

/**
 * Provides routing for CiviCRM entities.
 */
class CiviCrmEntityRouteProvider extends AdminHtmlRouteProvider {

  /**
   * The route option naming the entity type a route belongs to.
   *
   * @see \Drupal\civicrm_entity\Routing\MissingRecordTypeRouteEnhancer
   */
  public const string ENTITY_TYPE_OPTION = '_civicrm_entity_type';

  /**
   * {@inheritdoc}
   */
  public function getRoutes(EntityTypeInterface $entity_type): RouteCollection|array {
    // A type CiviCRM no longer describes is skipped: a record type whose group
    // went without CiviCRM's API, while the entity type definitions cached
    // before still hold it. Its fields cannot be built, and an exception from
    // here leaves core's route builder refusing every later rebuild in the
    // request as recursive.
    // @see \Drupal\Core\Routing\RouteBuilder::rebuild()
    if (!$entity_type->get('civicrm_entity_ui_exposed') || !isset(SupportedEntities::getInfo()[$entity_type->id()])) {
      return new RouteCollection();
    }

    $routes = parent::getRoutes($entity_type);
    foreach ($routes as $route) {
      $route->setOption(self::ENTITY_TYPE_OPTION, $entity_type->id());
    }
    return $routes;
  }

  /**
   * {@inheritdoc}
   */
  protected function getAddFormRoute(EntityTypeInterface $entity_type): ?Route {
    $has_bundles = $entity_type->hasKey('bundle');
    $entity_add_form_route = parent::getAddFormRoute($entity_type);
    if ($has_bundles && $entity_add_form_route) {
      // This ensures the form receives a default bundle from the
      // CivicrmEntity::preCreate method, avoiding the need for the `add_page`
      // route for selecting a bundle.
      assert($entity_add_form_route !== NULL);
      $entity_add_form_route->setDefault('bundle', $entity_type->id());
    }
    return $entity_add_form_route;
  }

}
