<?php

namespace Drupal\civicrm_entity\Validation;

use Civi\Api4\Generic\AbstractCreateAction;
use Civi\Api4\Generic\AbstractUpdateAction;
use Drupal\civicrm_entity\Api\Api4EntityClient;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityFieldMapper;

/**
 * Runs the audited API4 validation pipeline and aborts before persistence.
 */
class Api4ValidationProbe {

  public function __construct(
    protected Api4EntityClient $api4Client,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected CiviEntityFieldMapper $fieldMapper,
  ) {
  }

  /**
   * Returns structured validation event errors.
   *
   * Exceptions raised before the validation event are intentionally propagated
   * so the CE validator can normalize their structured error data.
   */
  public function validate(string $entity, string $operation, array $values): array {
    if ($this->capabilityRegistry->getBackendForRequest($entity, $operation, $values)
      !== CiviEntityCapabilityRegistryInterface::API4
      || !in_array($operation, ['create', 'update'], TRUE)) {
      return [];
    }
    $definition = $this->capabilityRegistry->getDefinition($entity);
    $action = $this->api4Client->prepareSaveAction($entity, $values, $operation, TRUE);
    if (!$this->isAuditedAction($action)) {
      return [];
    }

    $captured = [];
    $listener = function ($event) use ($action, &$captured): void {
      if (!method_exists($event, 'getApiRequest') || $event->getApiRequest() !== $action) {
        return;
      }
      $captured = $event->errors ?? [];
      throw new ValidationProbeAbort('CiviCRM Entity API4 validation completed.');
    };
    $dispatcher = \Civi::dispatcher();
    $dispatcher->addListener('civi.api4.validate', $listener, PHP_INT_MIN);
    try {
      $action->execute();
      throw new \LogicException(sprintf('API4 %s.%s completed without reaching its validation event.', $definition['api4'], $operation));
    }
    catch (ValidationProbeAbort) {
      $errors = [];
      foreach ($captured as $error) {
        $fields = [];
        foreach ($error['fields'] ?? [] as $field) {
          $fields[] = $this->fieldMapper->fromApi4($definition['api3'], $field);
        }
        $errors[] = [
          'record' => $error['record'] ?? 0,
          'fields' => $fields,
          'name' => $error['name'] ?? 'invalid',
          'message' => $error['message'] ?? 'Invalid value.',
        ];
      }
      return $errors;
    }
    finally {
      $dispatcher->removeListener('civi.api4.validate', $listener);
    }
  }

  /**
   * Restricts probing to Core action flows audited to validate before writing.
   */
  private function isAuditedAction(object $action): bool {
    $run = new \ReflectionMethod($action, '_run');
    $declaringClass = $run->getDeclaringClass()->getName();
    if ($action instanceof AbstractCreateAction) {
      return in_array($declaringClass, [
        'Civi\\Api4\\Generic\\DAOCreateAction',
        'Civi\\Api4\\Generic\\BasicCreateAction',
      ], TRUE);
    }
    return $action instanceof AbstractUpdateAction
      && $declaringClass === 'Civi\\Api4\\Generic\\AbstractUpdateAction';
  }

}
