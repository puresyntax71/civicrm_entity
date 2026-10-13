<?php

namespace Drupal\Tests\civicrm_entity\Kernel;

use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that a nested entity type build does not call CiviCRM again.
 *
 * When the CiviCRM entity information is not cached, building the CiviCRM
 * entity types boots CiviCRM. While CiviCRM boots it reads Drupal config, and
 * a config override that looks up entity types rebuilds the entity type
 * definitions before the outer build has finished. The test simulates that by
 * rebuilding the definitions from inside the CiviCRM initialization that the
 * entity type build triggers.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
class CivicrmEntityTypeBuildReentrancyTest extends CivicrmEntityTestBase {

  /**
   * Whether initializing CiviCRM triggers a nested entity type build.
   *
   * @var bool
   */
  public static bool $triggerNestedBuild = FALSE;

  /**
   * The current nesting depth of the CiviCRM initialization.
   *
   * @var int
   */
  public static int $depth = 0;

  /**
   * The deepest nesting of the CiviCRM initialization that was seen.
   *
   * @var int
   */
  public static int $maxDepth = 0;

  /**
   * Whether the nested entity type build ran.
   *
   * @var bool
   */
  public static bool $nestedBuildDone = FALSE;

  /**
   * Whether initializing CiviCRM fails after the nested entity type build.
   *
   * @var bool
   */
  public static bool $failAfterNestedBuild = FALSE;

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    parent::alter($container);
    $container->set('civicrm_entity.api', new class($container->get('civicrm_entity.api')) implements CiviCrmApiInterface {

      /**
       * Constructs the decorator.
       *
       * Calls are passed on with the arguments they were made with, so that
       * they match the expectations of the mocked CiviCRM API.
       *
       * @param \Drupal\civicrm_entity\CiviCrmApiInterface $inner
       *   The mocked CiviCRM API.
       */
      public function __construct(protected CiviCrmApiInterface $inner) {
      }

      /**
       * {@inheritdoc}
       */
      public function get($entity, array $params = []) {
        return $this->inner->get(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function delete($entity, array $params) {
        return $this->inner->delete(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function save($entity, array $params) {
        return $this->inner->save(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function getFields($entity, $action = '') {
        return $this->inner->getFields(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function getOptions($entity, $field_name) {
        return $this->inner->getOptions(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function getCount($entity, array $params = []) {
        return $this->inner->getCount(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function getSingle($entity, array $params = []) {
        return $this->inner->getSingle(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function getValue($entity, array $params = []) {
        return $this->inner->getValue(...func_get_args());
      }

      /**
       * {@inheritdoc}
       */
      public function civicrmInitialize() {
        if (!CivicrmEntityTypeBuildReentrancyTest::$triggerNestedBuild) {
          return $this->inner->civicrmInitialize();
        }
        $depth = ++CivicrmEntityTypeBuildReentrancyTest::$depth;
        CivicrmEntityTypeBuildReentrancyTest::$maxDepth = max(CivicrmEntityTypeBuildReentrancyTest::$maxDepth, $depth);
        try {
          if ($depth === 1 && !CivicrmEntityTypeBuildReentrancyTest::$nestedBuildDone) {
            // Stands in for CiviCRM reading Drupal config while it boots,
            // where a config override looks up the entity types.
            \Drupal::entityTypeManager()->getDefinitions();
            CivicrmEntityTypeBuildReentrancyTest::$nestedBuildDone = TRUE;
            if (CivicrmEntityTypeBuildReentrancyTest::$failAfterNestedBuild) {
              throw new \RuntimeException('CiviCRM initialization failed.');
            }
          }
          return $this->inner->civicrmInitialize();
        }
        finally {
          CivicrmEntityTypeBuildReentrancyTest::$depth--;
        }
      }

      /**
       * {@inheritdoc}
       */
      public function getCustomFieldMetadata($field_name) {
        return $this->inner->getCustomFieldMetadata(...func_get_args());
      }

    });
  }

  /**
   * Tests that the nested build skips CiviCRM and the outer build completes.
   */
  public function testNestedBuildDoesNotCallCivicrmAgain(): void {
    $entity_type_manager = $this->container->get('entity_type.manager');
    $entity_type_manager->clearCachedDefinitions();
    // Without cached entity information, the build initializes CiviCRM.
    SupportedEntities::reset();

    static::$depth = 0;
    static::$maxDepth = 0;
    static::$nestedBuildDone = FALSE;
    static::$triggerNestedBuild = TRUE;
    try {
      $definitions = $entity_type_manager->getDefinitions();
    }
    finally {
      static::$triggerNestedBuild = FALSE;
    }

    $this->assertTrue(static::$nestedBuildDone, 'The nested entity type build ran.');
    $this->assertSame(1, static::$maxDepth, 'The nested entity type build did not call CiviCRM.');
    $this->assertArrayHasKey('civicrm_event', $definitions);
    $this->assertArrayHasKey('civicrm_contact', $definitions);
  }

  /**
   * Tests that a failed outer build leaves no incomplete definitions cached.
   *
   * The skipped nested build caches definitions without the CiviCRM entity
   * types. If the outer build then fails, those must not be used later.
   */
  public function testFailedOuterBuildClearsCachedDefinitions(): void {
    $entity_type_manager = $this->container->get('entity_type.manager');
    $entity_type_manager->clearCachedDefinitions();
    // Without cached entity information, the build initializes CiviCRM.
    SupportedEntities::reset();

    static::$depth = 0;
    static::$nestedBuildDone = FALSE;
    static::$triggerNestedBuild = TRUE;
    static::$failAfterNestedBuild = TRUE;
    try {
      $entity_type_manager->getDefinitions();
      $this->fail('The entity type build did not fail.');
    }
    catch (\RuntimeException $e) {
      $this->assertSame('CiviCRM initialization failed.', $e->getMessage());
    }
    finally {
      static::$triggerNestedBuild = FALSE;
      static::$failAfterNestedBuild = FALSE;
    }

    $this->assertTrue(static::$nestedBuildDone, 'The nested entity type build ran.');
    $this->assertFalse(\Drupal::cache('discovery')->get('entity_type'), 'No entity type definitions are cached.');
    $this->assertTrue($entity_type_manager->hasDefinition('civicrm_contact'), 'The next build adds the CiviCRM entity types.');
  }

}
