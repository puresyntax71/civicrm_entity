<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\Generic\AbstractCreateAction;
use Civi\Api4\Generic\AbstractUpdateAction;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Pins which API4 actions the validation probe is allowed to run against.
 *
 * `Api4ValidationProbe` aborts CiviCRM's own write inside the
 * `civi.api4.validate` event and reads the errors out. That is only safe for
 * actions audited to validate *before* they persist anything, so the probe
 * allowlists three `_run()` declaring classes and silently skips everything
 * else -- an action it does not recognise gets CE's own metadata and rule
 * checks, and no API4-native validation.
 *
 * Silently is the problem. Two things can change that set without anyone
 * noticing: CiviCRM giving an entity its own action class, or CiviCRM changing
 * where the validation event fires relative to the write. The first is what
 * excludes Relationship today. The second would be worse -- the probe would
 * keep running against actions that no longer validate before writing, and a
 * "validation" call would start persisting records.
 *
 * So this measures the set rather than trusting the note in the punch list.
 * A CiviCRM upgrade that moves an entity in or out of it fails here, with the
 * class that caused it named.
 *
 * Recorded as B2 and B4 in docs/outstanding-punch-list.md.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ValidationProbeCoverageTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Certified API4 writes that do not get API4-native validation.
   *
   * Relationship declares its own create and update actions, so neither is one
   * of the audited generic flows. Both still get CE's metadata and rule checks
   * on the way in; what they do not get is CiviCRM's own validation event
   * reported as field-level Drupal violations.
   */
  private const array EXPECTED_UNAUDITED = [
    'relationship.create',
    'relationship.update',
  ];

  /**
   * The probe's allowlist matches what CiviCRM actually ships.
   */
  public function testOnlyKnownActionsAreOutsideTheAuditedSet(): void {
    ['audited' => $audited, 'unaudited' => $unaudited, 'unbuildable' => $unbuildable] = $this->classifyActions();

    sort($unaudited);
    $expectedUnaudited = version_compare(\CRM_Utils_System::version(), '6.19', '<')
      ? []
      : self::EXPECTED_UNAUDITED;
    $this->assertSame(
      $expectedUnaudited,
      $unaudited,
      "The set of certified writes outside the probe's audited actions has changed. "
      . 'Re-audit where civi.api4.validate fires for the actions named above before updating this list.',
    );

    // A guard on the guard. If CiviCRM restructured its generic actions, every
    // entity would fall out of the audited set and the assertion above would
    // still pass for an empty diff only if the expectation were emptied too.
    // This fails first, and says why.
    $this->assertGreaterThan(
      30,
      count($audited),
      'Almost nothing is audited any more, which means the allowlist no longer '
      . 'matches CiviCRM\'s generic action classes rather than that CE changed.',
    );

    // Not an assertion, but the reason a name might be missing from either
    // list: CE's own adapters reject some payloads before an action exists.
    $this->assertLessThan(
      10,
      count($unbuildable),
      'Too many actions could not be built to trust this measurement: ' . implode(', ', $unbuildable),
    );
  }

  /**
   * Sorts every certified create and update by how the probe would treat it.
   *
   * @return array{audited: string[], unaudited: string[], unbuildable: string[]}
   *   Operation names, as `<api3 entity>.<operation>`.
   */
  private function classifyActions(): array {
    $registry = $this->container->get('civicrm_entity.capability_registry');
    assert($registry instanceof CiviEntityCapabilityRegistryInterface);
    $client = $this->container->get('civicrm_entity.api4_client');

    $result = ['audited' => [], 'unaudited' => [], 'unbuildable' => []];
    foreach ($registry->getDefinitions() as $api3 => $definition) {
      foreach (['create', 'update'] as $operation) {
        if (!$registry->supportsApi4($api3, $operation)) {
          continue;
        }
        $name = $api3 . '.' . $operation;
        try {
          // The same call the probe makes, in the same validation-only mode.
          $action = $client->prepareSaveAction(
            $definition['api4'],
            $operation === 'update' ? ['id' => 1] : [],
            $operation,
            TRUE,
          );
        }
        catch (\Throwable) {
          // A CE adapter refused the empty payload before building anything.
          $result['unbuildable'][] = $name;
          continue;
        }
        $result[$this->isAudited($action) ? 'audited' : 'unaudited'][] = $name;
      }
    }
    return $result;
  }

  /**
   * Mirrors Api4ValidationProbe::isAuditedAction().
   *
   * Deliberately a copy rather than a call: the probe's method is private, and
   * a test that reached into it through reflection would pass whatever the
   * probe did, including a broken allowlist. This states the rule
   * independently, so the two have to agree.
   */
  private function isAudited(object $action): bool {
    $declaringClass = (new \ReflectionMethod($action, '_run'))->getDeclaringClass()->getName();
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
