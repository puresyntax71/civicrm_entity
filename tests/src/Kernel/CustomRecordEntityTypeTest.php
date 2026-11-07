<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Drupal\civicrm_entity\Entity\CivicrmCustomRecord;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\DependencyInjection\ContainerBuilder;
use Drupal\Core\Field\FieldStorageDefinitionInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the entity types of multi-record custom groups.
 *
 * Each active multi-record group extending a registered type has an entity
 * type for its records in `auto` and `api4_native`, named after the group and
 * following the type it extends.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CustomRecordEntityTypeTest extends CivicrmEntityTestBase {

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
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type of the group under test.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The group's table.
   */
  private string $table;

  /**
   * Custom field IDs, keyed by field name within the group.
   *
   * @var array<string, int>
   */
  private array $fieldIds = [];

  /**
   * {@inheritdoc}
   */
  public function alter(ContainerBuilder $container) {
    parent::alter($container);
    // CiviCRM 6.20 runs Drupal's outbound path processors for its URLs, also
    // while it is installed, before this test can create the path_alias table.
    // On Drupal 11 the alias lookup then fails, and CiviCRM's URL builder
    // returns an array. This test needs the path field, not aliased URLs.
    $container->removeDefinition('path_alias.path_processor');
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', FALSE)
      ->save();

    $group = $this->createGroup('CeTestHonours', 'Individual');
    $this->table = $group['table_name'];
    $fields = [
      'title' => ['data_type' => 'String', 'html_type' => 'Text'],
      'amount' => ['data_type' => 'Money', 'html_type' => 'Text'],
      'awarded_on' => ['data_type' => 'Date', 'html_type' => 'Select Date', 'date_format' => 'yy-mm-dd'],
      'level' => [
        'data_type' => 'String',
        'html_type' => 'Select',
        'option_values' => ['gold' => 'Gold', 'silver' => 'Silver'],
      ],
    ];
    foreach ($fields as $name => $values) {
      $this->fieldIds[$name] = $this->createField($group['id'], $name, $values);
    }

    // None of these gets a record type: disabled, without fields, and
    // extending OpenID, which CiviCRM Entity does not register.
    $retired = $this->createGroup('CeTestRetired', 'Contact');
    $this->createField($retired['id'], 'note', ['data_type' => 'String', 'html_type' => 'Text']);
    CustomGroup::update(FALSE)->addWhere('id', '=', $retired['id'])->addValue('is_active', FALSE)->execute();
    $this->createGroup('CeTestEmpty', 'Contact');
    $openId = $this->createGroup('CeTestOpenId', 'OpenID');
    $this->createField($openId['id'], 'note', ['data_type' => 'String', 'html_type' => 'Text']);

    $this->switchMode('auto');
  }

  /**
   * Record types exist in `auto` and `api4_native`, and only for usable groups.
   */
  public function testTypesFollowTheMode(): void {
    foreach (['api3', 'auto', 'api4_native', 'api3'] as $mode) {
      $this->switchMode($mode);
      $definitions = $this->container->get('entity_type.manager')->getDefinitions();
      $records = array_keys(array_filter($definitions, static fn($definition): bool => (bool) $definition->get('civicrm_custom_record')));

      if ($mode === 'api3') {
        $this->assertSame([], $records, $mode);
        $this->assertFalse(SupportedEntities::getEntityType('Custom_CeTestHonours'), $mode);
        continue;
      }
      $this->assertSame([self::TYPE], $records, $mode);
      $definition = $definitions[self::TYPE];
      $this->assertSame(CivicrmCustomRecord::class, $definition->getClass(), $mode);
      // Its base table is its Views table; the rows are in the group's.
      $this->assertSame(self::TYPE, $definition->getBaseTable(), $mode);
      $this->assertSame($this->table, $definition->get('civicrm_custom_record')['table_name'], $mode);
      $this->assertSame('Custom_CeTestHonours', $definition->get('civicrm_entity'), $mode);
      $this->assertSame('civicrm_contact', $definition->get('civicrm_custom_record')['parent'], $mode);
      $this->assertSame(self::TYPE, SupportedEntities::getEntityType('Custom_CeTestHonours'), $mode);
    }
  }

  /**
   * A record's fields hold one value each, under the names the parent uses.
   */
  #[DataProvider('modeProvider')]
  public function testBaseFields(string $mode): void {
    // Enabled, the parent gets a URL alias field; its records do not.
    $this->config('civicrm_entity.settings')->set('enabled_entity_types', ['civicrm_contact'])->save();
    $this->switchMode($mode);
    $fieldManager = $this->container->get('entity_field.manager');
    $fields = $fieldManager->getBaseFieldDefinitions(self::TYPE);
    $parentFields = $fieldManager->getBaseFieldDefinitions('civicrm_contact');

    $customNames = array_map(static fn(int $id): string => 'custom_' . $id, array_values($this->fieldIds));
    $expected = ['id', 'entity_id', ...$customNames];
    sort($expected);
    $actual = array_keys($fields);
    sort($actual);
    $this->assertSame($expected, $actual);
    $this->assertArrayHasKey('path', $parentFields);

    $this->assertSame('entity_reference', $fields['entity_id']->getType());
    $this->assertSame('civicrm_contact', $fields['entity_id']->getSetting('target_type'));
    $this->assertTrue($fields['entity_id']->isRequired());

    foreach ($customNames as $name) {
      $field = $fields[$name];
      $this->assertFalse($field->isComputed(), $name);
      $this->assertFalse($field->isReadOnly(), $name);
      $this->assertSame(1, $field->getCardinality(), $name);
      $this->assertNull($field->getSetting('civicrm_entity_multi_record_group'), $name);
      $this->assertSame((int) substr($name, 7), (int) $field->getSetting('civicrm_entity_field_metadata')['id'], $name);
      // The parent's list of the same column is the same kind of field.
      $this->assertSame($parentFields[$name]->getType(), $field->getType(), $name);
      $this->assertSame(FieldStorageDefinitionInterface::CARDINALITY_UNLIMITED, $parentFields[$name]->getCardinality(), $name);
    }
  }

  /**
   * A record type is enabled, and offers pages, as the type it extends does.
   */
  public function testEnabledStateFollowsTheParent(): void {
    // The test base enables contacts; start from another type alone.
    $this->config('civicrm_entity.settings')->set('enabled_entity_types', ['civicrm_event'])->save();
    $this->switchMode('auto');
    $definition = $this->container->get('entity_type.manager')->getDefinition(self::TYPE);
    $this->assertFalse($definition->get('civicrm_entity_ui_exposed'));
    $this->assertFalse($definition->hasRouteProviders());
    $this->assertSame([], $definition->getLinkTemplates());

    $this->config('civicrm_entity.settings')
      ->set('enabled_entity_types', ['civicrm_contact'])
      ->set('enable_links_per_type', [
        'civicrm_contact' => ['values' => ['view' => 'view', 'edit' => 'edit', 'add' => 0, 'delete' => 0]],
      ])
      ->save();
    $this->switchMode('auto');
    $definition = $this->container->get('entity_type.manager')->getDefinition(self::TYPE);

    $this->assertTrue($definition->get('civicrm_entity_ui_exposed'));
    $this->assertTrue($definition->hasRouteProviders());
    $this->assertTrue($definition->hasFormClasses());
    $links = array_keys($definition->getLinkTemplates());
    sort($links);
    $this->assertSame(['canonical', 'collection', 'edit-form'], $links);
  }

  /**
   * A record is labelled with its group's title and its number.
   */
  public function testLabel(): void {
    $storage = $this->container->get('entity_type.manager')->getStorage(self::TYPE);
    $this->assertSame('CE Test Honours #5', (string) $storage->create(['id' => 5])->label());
    $this->assertSame('CE Test Honours', (string) $storage->create([])->label());
  }

  /**
   * The modes that have record types.
   */
  public static function modeProvider(): array {
    return [
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * Selects a backend mode and forgets the definitions the last one built.
   *
   * SupportedEntities is deliberately not reset: its information is kept per
   * mode, and must not carry one mode's record types into another.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity.memory_cache')->deleteAll();
  }

  /**
   * Creates a multi-record custom group.
   */
  private function createGroup(string $name, string $extends): array {
    return CustomGroup::create(FALSE)
      ->addValue('name', $name)
      ->addValue('title', preg_replace('/(?<=[a-z])(?=[A-Z])/', ' ', str_replace('CeTest', 'CE Test ', $name)))
      ->addValue('extends', $extends)
      ->addValue('is_multiple', TRUE)
      ->addValue('style', 'Tab')
      ->execute()
      ->first();
  }

  /**
   * Creates a field of a custom group.
   */
  private function createField(int $groupId, string $name, array $values): int {
    return (int) CustomField::create(FALSE)
      ->setValues($values + [
        'custom_group_id' => $groupId,
        'name' => $name,
        'label' => ucfirst(str_replace('_', ' ', $name)),
      ])
      ->execute()
      ->first()['id'];
  }

}
