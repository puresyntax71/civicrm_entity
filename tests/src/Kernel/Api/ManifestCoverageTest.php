<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards the fallback shape against changes in the installed CiviCRM schema.
 *
 * New live fields reach Drupal in auto and api3. If the fallback shape lacks
 * them, disabling their component or extension changes the entity's base
 * fields. Conversely, a field CiviCRM dropped becomes a phantom base field
 * whenever the fallback path answers for that entity.
 *
 * The failure message is deliberately the regeneration instruction. Somebody
 * hitting this after a CiviCRM upgrade should not have to work out what to do.
 *
 * @see docs/remove-manifest-auto-api3-fields.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ManifestCoverageTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Entities that could not answer, and why.
   *
   * @var array<string, string>
   */
  private array $skipped = [];

  /**
   * Every live field is represented in the fallback shape or its alias map.
   */
  public function testManifestCoversTheInstalledCivicrm(): void {
    $manifest = new CiviEntitySchemaManifest();

    $uncertified = [];
    $checked = 0;
    foreach ($this->answeringEntities() as $entity => $live) {
      $known = $manifest->getKnownNames($entity);
      if (!$known) {
        // An entity the manifest never covered is not drifting from it.
        continue;
      }
      $checked++;
      foreach (array_keys($live) as $name) {
        // Custom fields are site-defined and admitted by identity, so they are
        // deliberately absent from the manifest.
        if (preg_match('/^custom_\d+$/', (string) $name)) {
          continue;
        }
        if ($this->isKnownVersionDifference($entity, (string) $name)) {
          continue;
        }
        if (!in_array((string) $name, $known, TRUE)) {
          $uncertified[$entity][] = (string) $name;
        }
      }
    }

    $this->assertGreaterThan(
      30,
      $checked,
      sprintf('Only %d entities answered, so this check proves nothing. %s', $checked, $this->skipReport()),
    );
    $this->assertSame([], $uncertified, $this->explain($uncertified));
  }

  /**
   * Whether a live field is a documented difference from the 6.19 manifest.
   */
  private function isKnownVersionDifference(string $entity, string $field): bool {
    return $entity === 'option_value'
      && $field === 'domain_id'
      && version_compare(\CRM_Utils_System::version(), '6.19', '<');
  }

  /**
   * Whether a manifest field was added after the installed CiviCRM release.
   */
  private function isKnownMissingVersionDifference(string $entity, string $field): bool {
    $fieldName = $entity . '.' . $field;
    if (version_compare(\CRM_Utils_System::version(), '6.18', '<')
      && in_array($fieldName, [
        'custom_field.control_field',
        'relationship_type.weight',
      ], TRUE)) {
      return TRUE;
    }

    return version_compare(\CRM_Utils_System::version(), '6.20', '<')
      && in_array($fieldName, [
        'contribution_page.thankyou_mode',
        'contribution_page.thankyou_redirect_url',
      ], TRUE);
  }

  /**
   * A field the manifest lists but CiviCRM no longer has is also drift.
   *
   * The fallbackFields() method would re-add a removed field when a component
   * is off,
   * creating a phantom base field on the fallback path.
   */
  public function testManifestDoesNotDeclareFieldsCivicrmDropped(): void {
    $manifest = new CiviEntitySchemaManifest();

    $phantom = [];
    foreach ($this->answeringEntities() as $entity => $live) {
      $missing = array_diff($manifest->getFieldNames($entity), array_keys($live));
      $missing = array_filter(
        $missing,
        fn (string $field): bool => !$this->isKnownMissingVersionDifference($entity, $field),
      );
      if ($missing) {
        $phantom[$entity] = array_values($missing);
      }
    }

    $this->assertSame(
      [],
      $phantom,
      "The manifest declares fields the installed CiviCRM no longer reports.\n"
      . "These become phantom base fields when the fallback shape is used.\n"
      . $this->format($phantom) . "\n\n" . $this->skipReport(),
    );
  }

  /**
   * Entities whose metadata CiviCRM can actually answer for.
   *
   * Three things make an entity unanswerable, and none of them is drift:
   *
   * - Its CiviCRM component or extension is not enabled here. CiviGrant is the
   *   one that bites: API3 answers a Grant.getfields with a degenerate spec
   *   rather than throwing, so an unguarded comparison reads "the extension is
   *   absent" as "CiviCRM dropped all fifteen fields". The suite already skips
   *   Pledge for the same reason.
   * - The metadata call throws, which is the drush audit's business to report;
   *   it has a metadata_errors column.
   * - The answer has no `id`, which no real create spec lacks. That is the
   *   general form of the first case, kept as a backstop for whatever else
   *   CiviCRM decides to answer with.
   *
   * @return \Generator<string, array>
   *   API3 entity name => its live create spec.
   */
  private function answeringEntities(): \Generator {
    $client = $this->container->get('civicrm_entity.api3_client');
    $registry = $this->container->get('civicrm_entity.capability_registry');

    foreach (array_keys($registry->getDefinitions()) as $entity) {
      if (!$registry->isProviderAvailable($entity)) {
        $this->skipped[$entity] = 'provider not available';
        continue;
      }
      try {
        $live = $client->getFields($entity, 'create');
      }
      catch (\Throwable $throwable) {
        $this->skipped[$entity] = 'metadata error: ' . $throwable->getMessage();
        continue;
      }
      if (!isset($live['id'])) {
        $this->skipped[$entity] = 'answered without an id field';
        continue;
      }
      yield $entity => $live;
    }
  }

  /**
   * Names what was skipped, so an absent component is never read as drift.
   */
  private function skipReport(): string {
    if (!$this->skipped) {
      return 'No entities were skipped.';
    }
    $lines = ['Skipped (not drift):'];
    foreach ($this->skipped as $entity => $reason) {
      $lines[] = sprintf('  %s: %s', $entity, $reason);
    }
    return implode("\n", $lines);
  }

  /**
   * Builds the message somebody hitting this failure needs.
   */
  private function explain(array $uncertified): string {
    if (!$uncertified) {
      return '';
    }
    $count = array_sum(array_map('count', $uncertified));
    return sprintf(
      "The installed CiviCRM (%s) reports %d field(s) that fallback manifest %s lacks.\n"
      . "Disabling their component changes the entity's base fields because the fallback shape lacks them.\n\n"
      . "%s\n"
      . "Regenerate with:\n"
      . "  drush civicrm-entity:generate-manifest --output=/tmp/fields.php\n"
      . "then splice the result into src/Schema/CiviEntitySchemaManifest.php and bump VERSION.\n"
      . "Read the diff before accepting it: a field whose type changed affects the fallback base-field schema.",
      \CRM_Utils_System::version(),
      $count,
      CiviEntitySchemaManifest::VERSION,
      $this->format($uncertified),
    );
  }

  /**
   * Renders an entity => field names map one entity per line.
   */
  private function format(array $byEntity): string {
    $lines = [];
    foreach ($byEntity as $entity => $fields) {
      $lines[] = sprintf('  %s: %s', $entity, implode(', ', $fields));
    }
    return implode("\n", $lines);
  }

}
