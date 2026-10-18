<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Routing;

use Drupal\civicrm_entity\Routing\CiviCrmEntityRouteProvider;
use Drupal\civicrm_entity\Routing\MissingRecordTypeRouteEnhancer;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Http\Exception\CacheableNotFoundHttpException;
use Drupal\Core\Routing\RouteObjectInterface;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Route;

/**
 * Tests that the routes of a record type gone from Drupal are not found.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Routing\MissingRecordTypeRouteEnhancer
 */
#[Group('civicrm_entity')]
final class MissingRecordTypeRouteEnhancerTest extends UnitTestCase {

  /**
   * The defined entity types.
   */
  private const array DEFINED = ['civicrm_contact', 'civicrm_cv_honours'];

  /**
   * A route of a defined record type passes, its own or Field UI's.
   *
   * @covers ::enhance
   */
  public function testDefinedTypePasses(): void {
    foreach ([$this->ownRoute('civicrm_cv_honours'), $this->fieldUiRoute('civicrm_cv_honours')] as $defaults) {
      $this->assertSame($defaults, $this->enhancer()->enhance($defaults, new Request()));
    }
  }

  /**
   * A route of a record type that is not defined is not found.
   *
   * @covers ::enhance
   */
  public function testMissingTypeIsNotFound(): void {
    foreach ([$this->ownRoute('civicrm_cv_gone'), $this->fieldUiRoute('civicrm_cv_gone')] as $defaults) {
      try {
        $this->enhancer()->enhance($defaults, new Request());
        $this->fail('A route of a missing record type was let through.');
      }
      catch (CacheableNotFoundHttpException $e) {
        $this->assertSame(['entity_types'], $e->getCacheTags());
      }
    }
  }

  /**
   * Routes of other types, and of none, are left to core.
   *
   * @covers ::enhance
   */
  public function testOtherRoutesPass(): void {
    $defaults = [
      $this->fieldUiRoute('node_gone'),
      [RouteObjectInterface::ROUTE_OBJECT => new Route('/plain')],
      [],
    ];
    foreach ($defaults as $route_defaults) {
      $this->assertSame($route_defaults, $this->enhancer()->enhance($route_defaults, new Request()));
    }
  }

  /**
   * The enhancer, over the defined entity types.
   */
  private function enhancer(): MissingRecordTypeRouteEnhancer {
    $entity_type_manager = $this->createStub(EntityTypeManagerInterface::class);
    $entity_type_manager->method('hasDefinition')
      ->willReturnCallback(static fn(string $id): bool => in_array($id, self::DEFINED, TRUE));
    return new MissingRecordTypeRouteEnhancer($entity_type_manager);
  }

  /**
   * The defaults of a canonical route from CiviCRM Entity's route provider.
   */
  private function ownRoute(string $entity_type_id): array {
    $route = new Route("/$entity_type_id/{{$entity_type_id}}", ['_entity_view' => "$entity_type_id.full"]);
    $route->setOption(CiviCrmEntityRouteProvider::ENTITY_TYPE_OPTION, $entity_type_id);
    return [RouteObjectInterface::ROUTE_OBJECT => $route, '_entity_view' => "$entity_type_id.full"];
  }

  /**
   * The defaults of a Field UI route.
   */
  private function fieldUiRoute(string $entity_type_id): array {
    $route = new Route("/admin/$entity_type_id/fields", ['entity_type_id' => $entity_type_id], [], ['_field_ui' => TRUE]);
    return [
      RouteObjectInterface::ROUTE_OBJECT => $route,
      'entity_type_id' => $entity_type_id,
      'bundle' => $entity_type_id,
    ];
  }

}
