<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Plugin\Validation\Constraint;

use Civi\Api4\Utils\CoreUtil;
use Drupal\civicrm\Civicrm;
use Drupal\civicrm_entity\Api\CiviEntityApiGatewayInterface;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Entity\CivicrmCustomRecord;
use Drupal\Core\DependencyInjection\ContainerInjectionInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Validator\Constraint;
use Symfony\Component\Validator\ConstraintValidator;

/**
 * Validates a record of a multi-record custom group against its group.
 *
 * - A record's parent must be one the group extends: of the contact type, and
 *   of a sub-type or other grouping the group names, by the rules API4 uses
 *   to decide which custom groups apply to a record (decision 8).
 * - A new record must not take its parent past the group's `max_multiple`.
 *   API4 enforces that only when it checks permissions, which this module
 *   does not by default.
 * - A record stays with the parent it was created for.
 *
 * @see \Civi\Api4\Service\Spec\SpecGatherer::getCustomGroupFilters()
 * @see \Civi\Api4\Event\Subscriber\CustomValueAccessSubscriber
 * @see docs/multi-record-phase-2-plan.md
 */
final class CustomRecordConstraintValidator extends ConstraintValidator implements ContainerInjectionInterface {

  public function __construct(
    private readonly Civicrm $civicrm,
    private readonly CiviEntityApiGatewayInterface $gateway,
    private readonly CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    private readonly EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('civicrm'),
      $container->get('civicrm_entity.gateway'),
      $container->get('civicrm_entity.capability_registry'),
      $container->get('entity_type.manager'),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function validate(mixed $value, Constraint $constraint): void {
    if (!$value instanceof CivicrmCustomRecord || !$constraint instanceof CustomRecordConstraint) {
      return;
    }
    $group = $value->getEntityType()->get('civicrm_custom_record');
    $parentId = $value->get('entity_id')->target_id;
    // A missing parent is the required constraint's to report, and one that
    // does not exist the reference's.
    if (!$group || $parentId === NULL || $parentId === '') {
      return;
    }
    $arguments = [
      '%group' => $group['title'],
      '%parent' => $value->get('entity_id')->entity?->label() ?? $parentId,
    ];

    if (!$value->isNew()) {
      $original = $this->entityTypeManager->getStorage($value->getEntityTypeId())->loadUnchanged($value->id());
      if ($original && (string) $original->get('entity_id')->target_id !== (string) $parentId) {
        $this->context->buildViolation($constraint->parentChanged, $arguments)
          ->atPath('entity_id')
          ->addViolation();
      }
      return;
    }

    if (!$this->parentMatches($group, (int) $parentId)) {
      $this->context->buildViolation($constraint->parentMismatch, $arguments)
        ->atPath('entity_id')
        ->addViolation();
      return;
    }

    $max = $group['max_multiple'] ?? NULL;
    if ($max && $this->gateway->getCount($group['api4'], ['entity_id' => $parentId]) >= $max) {
      $this->context->buildViolation($constraint->limitReached, $arguments + ['%max' => $max])
        ->atPath('entity_id')
        ->addViolation();
    }
  }

  /**
   * Whether the group applies to a parent record.
   *
   * @param array $group
   *   The record type's group, as CustomRecordTypeRegistry describes it.
   * @param int $parentId
   *   The parent's ID.
   */
  private function parentMatches(array $group, int $parentId): bool {
    $this->civicrm->initialize();
    $entityName = $this->capabilityRegistry->getDefinition($group['parent'])['api4'] ?? NULL;
    if (!$entityName) {
      return TRUE;
    }
    // A contact is described by its contact type, as API4 does.
    if ($entityName === 'Contact') {
      $entityName = $this->parentValues('Contact', $parentId, ['contact_type'])['contact_type'] ?? 'Contact';
    }
    $extends = CoreUtil::getCustomGroupExtends($entityName);
    if ($extends === NULL) {
      return TRUE;
    }
    if (!in_array($group['extends'], $extends['extends'], TRUE)) {
      return FALSE;
    }

    $grouping = CoreUtil::isContact($entityName) ? 'contact_sub_type' : $extends['grouping'];
    $columnValues = array_filter((array) ($group['extends_entity_column_value'] ?? []), static fn($v): bool => $v !== NULL && $v !== '');
    $columnId = $group['extends_entity_column_id'] ?? NULL;
    if (!$columnValues && !$columnId) {
      return TRUE;
    }

    $api4Name = CoreUtil::isContact($entityName) ? 'Contact' : $entityName;
    // A single grouping, such as an activity's type or a contact's sub-type.
    if (is_string($grouping)) {
      $values = (array) ($this->parentValues($api4Name, $parentId, [$grouping])[$grouping] ?? []);
      return !$columnValues || (bool) array_intersect(array_map('strval', $values), array_map('strval', $columnValues));
    }
    // Several, keyed by column ID, such as a participant's role, event or
    // event type.
    if (is_array($grouping)) {
      $parent = $this->parentValues($api4Name, $parentId, array_values($grouping));
      foreach ($grouping as $id => $field) {
        if ((string) $id !== (string) $columnId || !array_key_exists($field, $parent)) {
          continue;
        }
        if (!$columnValues) {
          return TRUE;
        }
        if (array_intersect(array_map('strval', (array) $parent[$field]), array_map('strval', $columnValues))) {
          return TRUE;
        }
      }
      return FALSE;
    }
    return TRUE;
  }

  /**
   * Reads some fields of a parent record, without permission checks.
   *
   * The parent's access is the access handler's concern; this only reads the
   * fields that decide which groups apply.
   */
  private function parentValues(string $entityName, int $id, array $fields): array {
    try {
      return civicrm_api4($entityName, 'get', [
        'select' => $fields,
        'where' => [['id', '=', $id]],
        'checkPermissions' => FALSE,
      ])->first() ?? [];
    }
    catch (\Throwable) {
      return [];
    }
  }

}
