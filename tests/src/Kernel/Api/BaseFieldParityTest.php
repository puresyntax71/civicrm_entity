<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Guards the public Drupal base-field contract end to end.
 *
 * Two defects motivated this test. Both were invisible to the module's own
 * audit, which compared field names only:
 *
 * 1. The Activity contact fields were retyped from entity_reference to string
 *    and duplicated, because both historical spellings were emitted as base
 *    fields.
 * 2. Switching api_backend between auto and the since-removed api4_strict
 *    retyped 23 fields
 *    across 12 entities, because the manifest froze names and type codes but
 *    not the keys that actually decide the derived Drupal field.
 *
 * A third motivated the custom-field fixture: the since-removed api4_strict
 * dropped every
 * site-defined custom field, and this test could not see it because it ran
 * against a site with no custom groups.
 *
 * The checked-in baseline in testMatchesCheckedInBaseline() detects schema
 * drift. This runs the whole metadata chain from gateway and client through
 * FieldDefinitionProvider. The api3 and auto modes share live API3 metadata,
 * so comparing them with each other would not detect drift.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class BaseFieldParityTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Custom group holding the fixture.
   */
  private const string CUSTOM_GROUP = 'CeParityFixture';

  /**
   * The directory holding the base-field baselines.
   */
  private const string FIXTURES = __DIR__ . '/../../../fixtures';

  /**
   * Custom field name => custom field ID.
   *
   * @var array<string, int>
   */
  private array $customFieldIds = [];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->createCustomFieldFixture();
  }

  /**
   * The historical Activity spellings must not be duplicate base fields.
   */
  public function testActivityContactFieldsAreSingleReferences(): void {
    $fields = $this->signaturesForMode('auto')['civicrm_activity'];

    foreach (['assignee_contact_id', 'target_contact_id', 'source_contact_id'] as $name) {
      $this->assertArrayHasKey($name, $fields);
      $this->assertStringStartsWith(
        'entity_reference:civicrm_contact',
        $fields[$name],
        $name . ' must remain a contact reference',
      );
    }
    foreach (['assignee_id', 'target_id'] as $alias) {
      $this->assertArrayNotHasKey(
        $alias,
        $fields,
        $alias . ' is a historical spelling and must not be a base field',
      );
    }
  }

  /**
   * Fields that previously drifted between backends keep their type.
   */
  public function testPreviouslyDriftingFieldsAreStable(): void {
    $signatures = $this->signaturesForMode('auto');

    $this->assertStringStartsWith(
      'entity_reference:civicrm_contact',
      $signatures['civicrm_case']['contact_id'],
    );
    $this->assertStringStartsWith(
      'entity_reference:civicrm_contact',
      $signatures['civicrm_contribution']['soft_credit_to'],
    );
    foreach (['recipient', 'entity_value', 'entity_status', 'end_date'] as $name) {
      $this->assertStringStartsWith(
        'string',
        $signatures['civicrm_action_schedule'][$name],
        'action_schedule.' . $name . ' must not become a list field',
      );
    }
  }

  /**
   * Each custom field shape derives the Drupal field API3 always gave it.
   *
   * Agreement alone is not enough: the backends could agree on the wrong
   * answer. These are the shapes existing sites already have base fields for,
   * so the frozen answer has to be API3's.
   */
  public function testCustomFieldShapesKeepTheirHistoricalTypes(): void {
    $fields = $this->signaturesForMode('auto')['civicrm_contact'];
    $expected = [
      'text' => 'string/c1',
      'date' => 'datetime:date/c1',
      'datetime' => 'datetime:datetime/c1',
      'select' => 'list_string/c1/opts',
      'checkbox' => 'list_string/c-1/custom/opts',
      'contact_reference' => 'entity_reference:civicrm_contact/c1',
      'multi_contact_reference' => 'entity_reference:civicrm_contact/c-1/custom',
      'memo_plain' => 'string_long/c1',
      'memo_rich' => 'text_long/c1',
      'country' => 'list_integer/c1/opts',
      'file' => 'string/c1',
    ];

    foreach ($expected as $label => $signature) {
      $this->assertSame(
        $signature,
        $fields['custom_' . $this->customFieldIds[$label]] ?? NULL,
        $label . ' derives the wrong Drupal base field',
      );
    }
  }

  /**
   * Compares against a checked-in snapshot of the derived schema.
   *
   * Each snapshot records the CiviCRM version that produced it, because
   * CiviCRM legitimately adds and changes fields between releases. A run is
   * compared with the snapshot of its own version or, failing that, the
   * newest one before it: a release that changes no base field passes, and
   * one that changes any fails until it has a snapshot of its own. Failing on
   * the version alone would turn every CiviCRM release, patch releases
   * included, into a failure with nothing to review, which would train people
   * to regenerate the fixture without reading it. Write one deliberately when
   * the comparison fails:
   *
   * @code
   * CIVICRM_ENTITY_WRITE_BASELINE=1 ./run-tests.sh kernel \
   *   modules/contrib/civicrm_entity/tests/src/Kernel/Api/BaseFieldParityTest.php \
   *   --filter testMatchesCheckedInBaseline
   * @endcode
   *
   * Then read the diff before committing it. The fixture is the record of what
   * the schema was, so a change to it is a change to the public contract; that
   * is the whole reason it is compared rather than derived.
   *
   * Writing it here rather than from a script is not a convenience. The
   * signatures depend on which CiviCRM components and extensions are enabled,
   * and the kernel suite installs its own CiviCRM -- a generator run against a
   * development site would capture that site's extensions instead.
   */
  public function testMatchesCheckedInBaseline(): void {
    $version = \CRM_Utils_System::version();
    $baselines = $this->baselines();
    if (getenv('CIVICRM_ENTITY_WRITE_BASELINE') === '1') {
      $baselines[$version] ??= sprintf(
        '%s/base-field-baseline-%s.json',
        self::FIXTURES,
        preg_replace('/[^a-z0-9.-]+/i', '-', $version),
      );
      $this->writeBaseline($baselines[$version]);
    }
    $captured = NULL;
    foreach (array_keys($baselines) as $candidate) {
      if (version_compare($candidate, $version, '<=') && ($captured === NULL || version_compare($candidate, $captured, '>'))) {
        $captured = $candidate;
      }
    }
    // This used to skip. A skip is silent, and a CiviCRM upgrade is exactly
    // the event this baseline exists to catch, so the gate must not disarm
    // itself on it.
    if ($captured === NULL) {
      $this->fail(sprintf('No base-field baseline was captured on CiviCRM %s or earlier. Write one with CIVICRM_ENTITY_WRITE_BASELINE=1 and review it before committing.', $version));
    }
    $baseline = json_decode(file_get_contents($baselines[$captured]), TRUE);

    $this->assertSame(
      CiviEntitySchemaManifest::VERSION,
      $baseline['manifest_version'],
      'The manifest changed without the baseline being regenerated.',
    );
    $this->assertSame(
      $baseline['entities'],
      $this->signaturesForMode('auto'),
      $captured === $version ? '' : sprintf(
        'The base fields differ from the baseline captured on CiviCRM %s, the newest before %s. Write one for %s with CIVICRM_ENTITY_WRITE_BASELINE=1, read the diff for retyped or missing fields, and commit it with a release note.',
        $captured,
        $version,
        $version,
      ),
    );
  }

  /**
   * Finds the checked-in baselines.
   *
   * @return array<string, string>
   *   The CiviCRM version each was captured on => its path.
   */
  private function baselines(): array {
    $baselines = [];
    foreach (glob(self::FIXTURES . '/base-field-baseline*.json') as $path) {
      $captured = json_decode(file_get_contents($path), TRUE)['civicrm_version'] ?? NULL;
      if (is_string($captured)) {
        $baselines[$captured] = $path;
      }
    }
    return $baselines;
  }

  /**
   * Writes the baseline fixture from the running CiviCRM.
   *
   * The comparison below then runs against what was just written, so a
   * regeneration that produced something unusable fails here rather than on
   * somebody else's machine.
   */
  private function writeBaseline(string $path): void {
    $directory = dirname($path);
    if (!is_dir($directory)) {
      mkdir($directory, 0777, TRUE);
    }
    $baseline = [
      'civicrm_version' => \CRM_Utils_System::version(),
      'manifest_version' => CiviEntitySchemaManifest::VERSION,
      'entities' => $this->signaturesForMode('auto'),
    ];
    file_put_contents(
      $path,
      json_encode($baseline, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n",
    );
  }

  /**
   * Derives every registered entity's base-field signature under one mode.
   *
   * @return array
   *   Entity type ID => field name => signature string.
   */
  private function signaturesForMode(string $mode): array {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    // Base fields and gateway metadata are both cached.
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();

    $signatures = [];
    $manager = $this->container->get('entity_type.manager');
    foreach (array_keys($manager->getDefinitions()) as $entityTypeId) {
      if (!str_starts_with($entityTypeId, 'civicrm_')) {
        continue;
      }
      $fields = [];
      foreach ($this->container->get('entity_field.manager')->getBaseFieldDefinitions($entityTypeId) as $name => $definition) {
        $fields[$name] = implode(':', array_filter([
          $definition->getType(),
          $definition->getSetting('target_type') ?? '',
          // A date and a datetime are both the `datetime` field type and are
          // told apart only by this setting, which is exactly the distinction
          // a custom date field turns on.
          $definition->getSetting('datetime_type') ?? '',
        ])) . '/c' . $definition->getCardinality()
          . ($definition->hasCustomStorage() ? '/custom' : '')
          . ($definition->getSetting('allowed_values_function') ? '/opts' : '');
      }
      ksort($fields);
      $signatures[$entityTypeId] = $fields;
    }
    ksort($signatures);
    return $signatures;
  }

  /**
   * Creates one custom field per shape whose derivation is worth pinning.
   *
   * Extends Contact because that is the entity the parity assertions read.
   */
  private function createCustomFieldFixture(): void {
    $groupId = CustomGroup::create(FALSE)
      ->addValue('name', self::CUSTOM_GROUP)
      ->addValue('title', 'CE Parity Fixture')
      ->addValue('extends', 'Contact')
      ->execute()
      ->first()['id'];

    $shapes = [
      'text' => ['data_type' => 'String', 'html_type' => 'Text'],
      'date' => [
        'data_type' => 'Date',
        'html_type' => 'Select Date',
        'date_format' => 'mm/dd/yy',
        'time_format' => 0,
      ],
      'datetime' => [
        'data_type' => 'Date',
        'html_type' => 'Select Date',
        'date_format' => 'mm/dd/yy',
        'time_format' => 1,
      ],
      'select' => ['data_type' => 'String', 'html_type' => 'Select', 'option_values' => ['r' => 'Red', 'b' => 'Blue']],
      'checkbox' => ['data_type' => 'String', 'html_type' => 'CheckBox', 'option_values' => ['x' => 'X', 'y' => 'Y']],
      'contact_reference' => ['data_type' => 'ContactReference', 'html_type' => 'Autocomplete-Select'],
      // API4 reports this as Integer with fk_entity Contact rather than as a
      // ContactReference, so it reaches the foreign-key branch of
      // FieldDefinitionProvider. That branch now honours `serialize`; before
      // it did, this field lost its cardinality in api4_native.
      'multi_contact_reference' => [
        'data_type' => 'ContactReference',
        'html_type' => 'Autocomplete-Select',
        'serialize' => 1,
      ],
      'memo_plain' => ['data_type' => 'Memo', 'html_type' => 'TextArea'],
      'memo_rich' => ['data_type' => 'Memo', 'html_type' => 'RichTextEditor'],
      'country' => ['data_type' => 'Country', 'html_type' => 'Select'],
      // API3 calls this a string and API4 an integer.
      'file' => ['data_type' => 'File', 'html_type' => 'File'],
    ];

    foreach ($shapes as $label => $values) {
      $create = CustomField::create(FALSE)
        ->addValue('custom_group_id', $groupId)
        ->addValue('name', 'ce_' . $label)
        ->addValue('label', ucwords(str_replace('_', ' ', $label)));
      foreach ($values as $key => $value) {
        $create->addValue($key, $value);
      }
      $this->customFieldIds[$label] = (int) $create->execute()->first()['id'];
    }

    // Custom fields become base fields, so both Drupal's definition caches and
    // the gateway's field cache have to be dropped.
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
  }

}
