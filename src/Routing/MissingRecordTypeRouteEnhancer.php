<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Routing;

use Drupal\civicrm_entity\CustomRecord\CustomRecordTypeRegistry;
use Drupal\Core\Cache\CacheableMetadata;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Routing\EnhancerInterface;
use Drupal\Core\Routing\RouteObjectInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Makes the routes of a record type that is no longer defined not found.
 *
 * A record type goes with its group: disabled, deleted, left without fields,
 * or changed in CiviCRM's tables directly. Its definition goes at once, but
 * its routes and Field UI's stay until the router is next rebuilt, and core
 * fails on them with the missing type. The router is not rebuilt for this:
 * CiviCRM dispatches civi.core.clearcache, which clears the definitions, on
 * every contact group save, and almost never with a type gone (punch list
 * J29). A type that comes back is installed and routed at the next cache
 * rebuild, as decided.
 *
 * Runs before parameter conversion, which would load the record through the
 * missing type's storage.
 *
 * @see \Drupal\Core\Entity\Enhancer\EntityBundleRouteEnhancer::enhance()
 * @see \Drupal\Core\ParamConverter\EntityConverter::convert()
 */
final class MissingRecordTypeRouteEnhancer implements EnhancerInterface {

  public function __construct(
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function enhance(array $defaults, Request $request): array {
    $route = $defaults[RouteObjectInterface::ROUTE_OBJECT] ?? NULL;
    $entity_type_id = $route instanceof Route ? self::recordTypeId($route, $defaults) : NULL;
    if ($entity_type_id !== NULL && !$this->entityTypeManager->hasDefinition($entity_type_id)) {
      // Clearing the definitions, as the type's return does, finds it again.
      throw new CacheableNotFoundHttpException((new CacheableMetadata())->addCacheTags(['entity_types']));
    }
    return $defaults;
  }

  /**
   * The record type a route belongs to, if it belongs to one.
   *
   * The routes of CiviCRM Entity's route provider name their type in an
   * option, Field UI's in the `entity_type_id` default.
   */
  private static function recordTypeId(Route $route, array $defaults): ?string {
    $entity_type_id = $route->getOption(CiviCrmEntityRouteProvider::ENTITY_TYPE_OPTION) ?? $defaults['entity_type_id'] ?? NULL;
    return is_string($entity_type_id) && str_starts_with($entity_type_id, CustomRecordTypeRegistry::PREFIX) ? $entity_type_id : NULL;
  }

}
