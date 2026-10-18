<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests that building base fields boots CiviCRM before reading its metadata.
 *
 * The definitions are built with CiviCRM's classes, and the field metadata may
 * come from Drupal's cache, which boots nothing. A process that had not booted
 * CiviCRM then failed with "Class CRM_Core_DAO not found". This process has
 * booted it, so the test checks the order of the calls instead.
 *
 * @see \Drupal\civicrm_entity\Entity\CivicrmEntity::baseFieldDefinitions()
 * @see docs/outstanding-punch-list.md (I8)
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class BaseFieldDefinitionsBootTest extends CivicrmEntityTestBase {

  /**
   * The calls to civicrmInitialize() and getFields(), in order.
   *
   * @var string[]
   */
  public static array $calls = [];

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
        BaseFieldDefinitionsBootTest::$calls[] = 'getFields';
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
        BaseFieldDefinitionsBootTest::$calls[] = 'civicrmInitialize';
        return $this->inner->civicrmInitialize();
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
   * CiviCRM is booted before the field metadata is read.
   */
  public function testBootsBeforeReadingMetadata(): void {
    SupportedEntities::getInfo();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    static::$calls = [];

    $this->container->get('entity_field.manager')->getBaseFieldDefinitions('civicrm_event');

    $this->assertContains('getFields', static::$calls);
    $this->assertSame('civicrmInitialize', static::$calls[0]);
  }

}
