<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\Email;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Calls every public read method on the API layer, in every mode.
 *
 * PHP enforces a return type only when the method actually returns, so a
 * wrong declaration survives inspection and static analysis alike:
 * Api3EntityClient::delete() declared `array` against an integer response and
 * broke every API3-routed delete without anything noticing. This test calls
 * each public read method on the gateway and both clients for every registered
 * entity type in every backend mode and fails on a return-value TypeError, or
 * on a returned value that does not satisfy the declaration.
 *
 * Write methods are exercised by `drush civicrm-entity:parity --writes`; the
 * test knows which methods those are and fails if a new public method appears
 * that neither it nor the parity pass covers.
 *
 * This replaces the project-level scripts/verify-return-types.php so that the
 * check runs with the suite rather than by hand against a seeded site.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ReturnTypeSweepTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Public methods this test does not call, and what covers them instead.
   */
  private const array COVERED_ELSEWHERE = [
    'gateway::save' => 'parity --writes',
    'gateway::delete' => 'parity --writes',
    'api3_client::save' => 'parity --writes',
    'api3_client::delete' => 'parity --writes',
    'api4_client::save' => 'parity --writes',
    'api4_client::delete' => 'parity --writes',
    'api4_client::saveCustomValues' => 'parity --writes, CustomValue rows',
    'api4_client::createAction' => 'called by every API4 read and write',
    'api4_client::prepareSaveAction' => 'called by api4_client::save',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();

    // A fresh CiviCRM has almost no rows, and getSingle()/getValue() only run
    // for an entity type that has one. Give the common types a record each,
    // and a single-record custom field so the custom-field probes have a
    // target.
    $contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Return')
      ->addValue('last_name', 'Type')
      ->execute()
      ->first()['id'];
    Email::create(FALSE)
      ->addValue('contact_id', $contactId)
      ->addValue('email', 'return.type@example.com')
      ->addValue('is_primary', TRUE)
      ->execute();
    Activity::create(FALSE)
      ->addValue('activity_type_id', 1)
      ->addValue('subject', 'Return type sweep')
      ->addValue('source_contact_id', $contactId)
      ->execute();
    $groupId = CustomGroup::create(FALSE)
      ->addValue('name', 'CeSweep')
      ->addValue('title', 'CE Sweep')
      ->addValue('extends', 'Contact')
      ->execute()
      ->first()['id'];
    CustomField::create(FALSE)
      ->addValue('custom_group_id', $groupId)
      ->addValue('name', 'swept')
      ->addValue('label', 'Swept')
      ->addValue('html_type', 'Text')
      ->addValue('data_type', 'String')
      ->execute();
    Contact::update(FALSE)
      ->addWhere('id', '=', $contactId)
      ->addValue('CeSweep.swept', 'yes')
      ->execute();
  }

  /**
   * Every public read method returns what it declares, in every mode.
   */
  public function testEveryPublicReadMethodHonoursItsReturnType(): void {
    $registry = $this->container->get('civicrm_entity.capability_registry');
    $subjects = [
      'gateway' => $this->container->get('civicrm_entity.gateway'),
      'api3_client' => $this->container->get('civicrm_entity.api3_client'),
      'api4_client' => $this->container->get('civicrm_entity.api4_client'),
    ];
    // Method => how to call it, given an entity name and a sample record ID.
    $calls = [
      'get' => fn(string $e, ?int $id): array => [$e, ['options' => ['limit' => 2]]],
      'getCount' => fn(string $e, ?int $id): array => [$e, []],
      'getFields' => fn(string $e, ?int $id): array => [$e, 'get'],
      'getSingle' => fn(string $e, ?int $id): ?array => $id ? [$e, ['id' => $id]] : NULL,
      'getValue' => fn(string $e, ?int $id): ?array => $id ? [$e, ['id' => $id, 'return' => 'id']] : NULL,
      'initialize' => fn(string $e, ?int $id): array => [],
      'getNativeFieldNames' => fn(string $e, ?int $id): array => [$e, 'get'],
    ];

    $subjects['gateway']->initialize();
    $entities = [];
    foreach (SupportedEntities::getInfo() as $ceType => $info) {
      $civi = $info['civicrm entity name'] ?? substr($ceType, strlen('civicrm_'));
      try {
        $entities[$civi] = (int) \CRM_Core_DAO::singleValueQuery(sprintf('SELECT MIN(id) FROM `%s`', $ceType)) ?: NULL;
      }
      catch (\Throwable) {
        // A table that does not exist: an extension that is not installed.
        $entities[$civi] = NULL;
      }
    }

    $violations = [];
    $exercised = [];
    $warnings = [];
    $record = function (string $key, string $context, ?\ReflectionNamedType $declared, callable $call) use (&$violations, &$exercised, &$warnings): void {
      // A PHP warning or deprecation raised inside a call is attributed to
      // that call, so a CiviCRM-side notice names the request shape that
      // provoked it instead of surfacing as an anonymous "test triggered a
      // warning". Everything else goes to the handler that was in place: a
      // masked handler would send it to PHP's default one, which prints.
      $previous = NULL;
      $previous = set_error_handler(static function (int $level, string $message, string $file, int $line) use (&$warnings, &$previous, $key, $context): bool {
        if ($level & (E_WARNING | E_NOTICE | E_USER_WARNING | E_USER_NOTICE | E_DEPRECATED | E_USER_DEPRECATED)) {
          $warnings[sprintf('%s(%s): %s at %s:%d', $key, $context, $message, basename($file), $line)] = TRUE;
          return TRUE;
        }
        return $previous ? (bool) $previous($level, $message, $file, $line) : FALSE;
      });
      try {
        $value = $call();
        $exercised[$key] = ($exercised[$key] ?? 0) + 1;
        if (!$this->satisfies($declared, $value)) {
          $violations[] = sprintf('%s(%s) declared %s, returned %s', $key, $context, $declared?->getName() ?? 'nothing', get_debug_type($value));
        }
      }
      catch (\TypeError $error) {
        // Only a return-value TypeError says anything about a declaration.
        // An argument TypeError means the call itself was out of contract,
        // which is a data or routing outcome here, not a declaration defect.
        if (str_contains($error->getMessage(), 'Return value')) {
          $violations[] = sprintf('%s(%s): %s', $key, $context, $error->getMessage());
        }
      }
      catch (\Throwable) {
        // Unsupported operation, missing provider, no data: not what this
        // test is about.
      }
      finally {
        restore_error_handler();
      }
    };

    foreach (CiviEntityCapabilityRegistryInterface::MODES as $mode) {
      $this->setMode($mode);
      $registry->resetDiscovery();

      // An option-bearing field per entity, from the gateway's own metadata.
      $optionFields = [];
      foreach (array_keys($entities) as $entity) {
        try {
          foreach ($subjects['gateway']->getFields($entity, 'get') as $name => $field) {
            if (!empty($field['options']) || !empty($field['pseudoconstant'])) {
              $optionFields[$entity] = (string) $name;
              break;
            }
          }
        }
        catch (\Throwable) {
          // No metadata, no option field to probe.
        }
      }

      foreach ($subjects as $label => $subject) {
        $reflection = new \ReflectionClass($subject);
        foreach ($calls as $method => $argsFor) {
          if (!$reflection->hasMethod($method)) {
            continue;
          }
          $declared = $reflection->getMethod($method)->getReturnType();
          $declared = $declared instanceof \ReflectionNamedType ? $declared : NULL;
          foreach ($entities as $entity => $sampleId) {
            // A client is only in contract for the entities its backend
            // serves; the gateway decides that. It never calls the API4 client
            // for an entity type with no API4 definition, and never calls
            // either client for a record operation on an entity whose CiviCRM
            // component is disabled (API3 does not fail cleanly there).
            if ($label !== 'gateway' && $method !== 'initialize') {
              if (!$registry->isProviderAvailable($entity)) {
                continue;
              }
              if ($label === 'api4_client' && empty($registry->getDefinition($entity)['api4'])) {
                continue;
              }
            }
            $args = $argsFor($entity, $sampleId);
            if ($args === NULL) {
              continue;
            }
            $record(
              sprintf('%s::%s', $label, $method),
              sprintf('%s, %s', $entity, $mode),
              $declared,
              fn() => $subject->{$method}(...$args),
            );
            if ($method === 'initialize') {
              break;
            }
          }
        }

        if ($reflection->hasMethod('getOptions')) {
          $declared = $reflection->getMethod('getOptions')->getReturnType();
          $declared = $declared instanceof \ReflectionNamedType ? $declared : NULL;
          foreach ($optionFields as $entity => $fieldName) {
            if ($label === 'api4_client' && empty($registry->getDefinition($entity)['api4'])) {
              continue;
            }
            $record(
              sprintf('%s::getOptions', $label),
              sprintf('%s.%s, %s', $entity, $fieldName, $mode),
              $declared,
              fn() => $subject->getOptions($entity, $fieldName),
            );
          }
        }
      }

      // Custom-field metadata and the CustomValue read adapter, over every
      // custom field present.
      $customFields = \CRM_Core_DAO::executeQuery(
        'SELECT cf.id, cg.table_name, cf.column_name
         FROM civicrm_custom_field cf JOIN civicrm_custom_group cg ON cg.id = cf.custom_group_id
         WHERE cf.is_active = 1 AND cg.is_active = 1'
      );
      while ($customFields->fetch()) {
        $name = 'custom_' . $customFields->id;
        $entityId = \CRM_Core_DAO::singleValueQuery(sprintf(
          'SELECT entity_id FROM `%s` WHERE `%s` IS NOT NULL LIMIT 1',
          $customFields->table_name,
          $customFields->column_name,
        ));
        $gatewayDeclared = (new \ReflectionClass($subjects['gateway']))->getMethod('getCustomFieldMetadata')->getReturnType();
        $record(
          'gateway::getCustomFieldMetadata',
          sprintf('%s, %s', $name, $mode),
          $gatewayDeclared instanceof \ReflectionNamedType ? $gatewayDeclared : NULL,
          fn() => $subjects['gateway']->getCustomFieldMetadata($name),
        );
        $clientDeclared = (new \ReflectionClass($subjects['api4_client']))->getMethod('getCustomValues')->getReturnType();
        $record(
          'api4_client::getCustomValues',
          sprintf('%s, %s', $name, $mode),
          $clientDeclared instanceof \ReflectionNamedType ? $clientDeclared : NULL,
          fn() => $subjects['api4_client']->getCustomValues(['entity_id' => $entityId, 'return' => [$name]]),
        );
      }
    }

    $this->assertSame([], $violations, "Return-type violations:\n" . implode("\n", $violations));
    // A warning from CiviCRM's own code is a request shape this module sends
    // that CiviCRM mishandles; the client should stop sending it. Fail with the
    // call named, which is what a bare PHPUnit warning report cannot do.
    $this->assertSame([], array_keys($warnings), "PHP warnings raised inside API calls:\n" . implode("\n", array_keys($warnings)));
    // The sweep has to have actually run.
    $mustRun = [
      'gateway::get',
      'gateway::getFields',
      'gateway::getOptions',
      'gateway::getSingle',
      'api3_client::get',
      'api4_client::get',
      'api4_client::getCustomValues',
    ];
    foreach ($mustRun as $key) {
      $this->assertGreaterThan(0, $exercised[$key] ?? 0, "$key was never called with a return.");
    }

    // A public method that nothing calls proves nothing about its
    // declaration. Every one this test skips must be covered elsewhere, and
    // a new method has to be added to one list or the other.
    $unexercised = [];
    foreach ($subjects as $label => $subject) {
      $class = new \ReflectionClass($subject);
      foreach ($class->getMethods(\ReflectionMethod::IS_PUBLIC) as $method) {
        if ($method->isConstructor() || $method->getDeclaringClass()->getName() !== $class->getName()) {
          continue;
        }
        $key = sprintf('%s::%s', $label, $method->getName());
        if (!isset($exercised[$key]) && !isset(self::COVERED_ELSEWHERE[$key])) {
          $unexercised[] = $key;
        }
      }
    }
    $this->assertSame([], $unexercised, 'Public methods neither this sweep nor the parity write pass exercises: ' . implode(', ', $unexercised));
  }

  /**
   * Whether a value satisfies a declared return type.
   */
  private function satisfies(?\ReflectionNamedType $type, mixed $value): bool {
    if ($type === NULL) {
      return TRUE;
    }
    $name = $type->getName();
    if ($value === NULL) {
      return $type->allowsNull() || $name === 'void' || $name === 'mixed';
    }
    return match ($name) {
      'mixed' => TRUE,
      'void' => FALSE,
      'array' => is_array($value),
      'int' => is_int($value),
      'string' => is_string($value),
      'bool' => is_bool($value),
      'float' => is_float($value),
      'object' => is_object($value),
      default => $value instanceof $name,
    };
  }

  /**
   * Sets the backend mode and clears everything keyed on it.
   */
  private function setMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
  }

}
