<?php

namespace Drupal\civicrm_entity\Api;

use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Core\Config\ConfigFactoryInterface;

/**
 * Compares what each backend mode returns for the same reads and writes.
 *
 * The audit command answers "which backend would run this operation". This
 * answers the question after it: "and does it come back the same". The two are
 * separate because routing can be correct while the payload is not, which is
 * how the manifest once dropped 166 read fields without the audit noticing.
 *
 * Three passes: reads, rolled-back writes, and CustomValue. Each switches
 * `api_backend` in configuration, because that is the only input to
 * CiviEntityCapabilityRegistry::getMode(). The original value is always
 * restored, including on failure.
 *
 * @see docs/parity-fixture-and-harness.md
 * @see docs/outstanding-punch-list.md A2, A3, A4
 */
class CiviEntityParity {

  /**
   * Fields whose value is expected to differ between two reads of one record.
   *
   * Not parity failures: a modified timestamp moves because the write moved
   * it, and a hash or checksum is generated per call.
   */
  private const VOLATILE_FIELDS = [
    'modified_date',
    'last_modified_date',
    'hash',
    'checksum',
    'cache_date',
    'refresh_date',
    'cache_fill_took',
    'invoice_id',
    'invoice_number',
  ];

  /**
   * Fields CiviCRM stamps from the clock on create.
   *
   * Excluded from the write comparison only. Each mode's cycle runs a moment
   * after the last one's, so these move by a second or two between them.
   * Deliberately short: every date the payloads set explicitly stays in the
   * comparison, because a backend that stored one differently is exactly what
   * this pass is for.
   */
  private const WRITE_VOLATILE_FIELDS = [
    'created_date',
    'note_date',
  ];

  /**
   * Read differences the `api3` backend cannot help, by entity and field.
   *
   * Each entry was measured against the seeded fixture and traced to API3
   * itself rather than to this module: a column API3 omits or answers from a
   * join even when asked for by its unique spelling, or a serialization shape
   * API3 is inconsistent about between entities. They are applied whenever one
   * side of a comparison *executed on* API3 -- which includes `auto` routing
   * that entity to API3, not only the mode named `api3` -- and a difference
   * listed here is reported in the output as "known" rather than counted, so
   * the gate can stay green while still showing every one of them on every
   * run.
   *
   * @see self::knownDifferences()
   *
   * One entry is not API3's fault and is marked as an open defect. Remove an
   * entry when it stops reproducing; a new difference outside this list is a
   * regression and fails the run.
   *
   * @see docs/fable-51-review.md
   */
  private const KNOWN_API3_READ_DIFFERENCES = [
    'address' => [
      'world_region' => [
        'predicate' => 'missing',
        'reason' => 'API3 never computes world_region on read; auto derives it through the API4 country/region join.',
      ],
    ],
    'contact' => [
      'preferred_mail_format' => [
        'predicate' => 'missing',
        'reason' => 'API3 omits this deprecated column even when asked.',
      ],
      'email_greeting_display' => [
        'predicate' => 'missing',
        'reason' => 'API3 omits the *_display greeting columns even when asked.',
      ],
      'postal_greeting_display' => [
        'predicate' => 'missing',
        'reason' => 'API3 omits the *_display greeting columns even when asked.',
      ],
      'addressee_display' => [
        'predicate' => 'missing',
        'reason' => 'API3 omits the *_display greeting columns even when asked.',
      ],
    ],
    'contribution' => [
      'financial_type_id' => [
        'predicate' => 'empty',
        'reason' => 'API3 Contribution.get returns an empty string for financial_type_id whenever it is requested explicitly (CiviCRM 6.19.alpha1); the default read returns it.',
      ],
    ],
    'mailing' => [
      'template_options' => [
        'predicate' => 'serialized_shape',
        'api3_shape' => 'array',
        'reason' => 'API3 Mailing unserializes this JSON column where API3 PaymentProcessor does not; documented residual (serialized-fields.md).',
      ],
    ],
    'membership_type' => [
      'relationship_type_id' => [
        'predicate' => 'serialized_shape',
        'api3_shape' => 'array',
        'reason' => 'API3 MembershipType unserializes a separator column holding no separator; documented residual (serialized-fields.md).',
      ],
      'relationship_direction' => [
        'predicate' => 'serialized_shape',
        'api3_shape' => 'array',
        'reason' => 'API3 MembershipType unserializes a separator column holding no separator; documented residual (serialized-fields.md).',
      ],
    ],
    'participant' => [
      'fee_level' => [
        'predicate' => 'missing',
        'reason' => 'The storage sends Participant no return list and API3 default read omits fee_level.',
      ],
      'created_date' => [
        'predicate' => 'missing',
        'reason' => 'The storage sends Participant no return list and API3 default read omits created_date.',
      ],
      'role_id' => [
        'predicate' => 'missing',
        'reason' => 'The storage sends Participant no return list and API3 default read omits role_id; measured 2026-09-03 against api4_native, which returns it as a list.',
      ],
    ],
    'pledge' => [
      'currency' => [
        'predicate' => 'fixture_currency',
        'api3_value' => '',
        'other_value' => 'USD',
        'reason' => 'On the seeded fixture, API3 reads no joined contribution currency while API4 reads the Pledge currency (USD).',
      ],
      'initial_reminder_day' => [
        'predicate' => 'missing',
        'reason' => 'API3 Pledge.get omits initial_reminder_day even when asked.',
      ],
      'additional_reminder_day' => [
        'predicate' => 'missing',
        'reason' => 'API3 Pledge.get omits additional_reminder_day even when asked.',
      ],
      'status_id' => [
        'predicate' => 'missing',
        'reason' => 'API3 Pledge.get omits pledge_status_id for some pledges (fixture id 2).',
      ],
    ],
    'price_set' => [
      'extends' => [
        'predicate' => 'serialized_shape',
        'api3_shape' => 'scalar',
        'reason' => 'Non-canonical stored bytes in CiviCRM sample data (row 5); documented residual (serialized-fields.md).',
      ],
    ],
  ];

  public function __construct(
    protected readonly CiviEntityApiGatewayInterface $gateway,
    protected readonly CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected readonly ConfigFactoryInterface $configFactory,
  ) {
  }

  /**
   * Reads the same records through every mode and diffs the results.
   *
   * @param string[] $modes
   *   Backend modes to compare, baseline first.
   * @param string[]|null $entities
   *   CE entity type IDs to limit to, or NULL for all of them.
   * @param int $limit
   *   How many records per entity type to compare.
   *
   * @return array[]
   *   One row per entity type.
   */
  public function readParity(array $modes, ?array $entities, int $limit): array {
    // CRM_Core_Transaction and the DAO helpers below need CiviCRM booted, and
    // nothing in this class has gone through the gateway yet.
    $this->gateway->initialize();
    $baseline = $modes[0];
    $rows = [];
    $restore = $this->capabilityRegistry->getMode();
    try {
      foreach ($this->entityNames($entities) as $ceType => $civiEntity) {
        // The comparison is only meaningful over the same records, so the
        // baseline picks the sample and every other mode is asked for exactly
        // those IDs.
        $this->setMode($baseline);
        // Asked while the baseline mode is the configured one: the registry
        // answers for whatever `api_backend` currently says.
        $baselineBackend = $this->currentBackend($civiEntity);
        $baselineFields = $this->baseFieldNames($civiEntity);
        $sample = $this->read($civiEntity, $this->returnList($civiEntity) + [
          'options' => ['limit' => $limit, 'sort' => 'id ASC'],
        ]);
        $row = [
          'entity_type' => $ceType,
          'civicrm_entity' => $civiEntity,
          'sampled' => is_array($sample['records'] ?? NULL) ? count($sample['records']) : 0,
          'baseline_status' => $sample['status'],
          'baseline_error' => $sample['error'],
          'modes' => [],
        ];
        $ids = array_keys($sample['records'] ?? []);

        foreach ($modes as $mode) {
          if ($mode === $baseline) {
            $row['modes'][$mode] = [
              'status' => $sample['status'],
              'error' => $sample['error'],
              'backend' => $baselineBackend,
              'count' => count($sample['records'] ?? []),
              'missing_records' => 0,
              'extra_records' => 0,
              'value_diffs' => [],
              'serialized_shape_diffs' => [],
              'key_only_in_baseline' => [],
              'key_only_in_mode' => [],
              'known_diffs' => [],
            ];
            continue;
          }
          $this->setMode($mode);
          $modeBackend = $this->currentBackend($civiEntity);
          $return = $this->returnList($civiEntity);
          $result = $ids
            ? $this->read($civiEntity, $return + ['id' => ['IN' => $ids], 'options' => ['limit' => 0]])
            : $this->read($civiEntity, $return + ['options' => ['limit' => $limit, 'sort' => 'id ASC']]);
          $row['modes'][$mode] = $this->diff(
            $sample['records'] ?? [],
            $result['records'] ?? [],
            [],
            $this->contractsDifferOnSerializedShape($baseline, $mode),
            $baselineFields,
            $this->baseFieldNames($civiEntity),
            $this->knownDifferences($civiEntity, $baselineBackend, $modeBackend),
          ) + [
            'status' => $result['status'],
            'error' => $result['error'],
            'backend' => $modeBackend,
            'count' => count($result['records'] ?? []),
          ];
        }
        $rows[$ceType] = $row;
      }
    }
    finally {
      $this->setMode($restore);
    }
    return $rows;
  }

  /**
   * Runs create, update and delete in each mode and diffs what comes back.
   *
   * Every mode's writes happen inside a CiviCRM transaction that is rolled
   * back, so the fixture is unchanged when the pass finishes. The transaction
   * wraps CiviCRM's own database connection, which is the one both clients
   * write through.
   *
   * @param string[] $modes
   *   Backend modes to compare, baseline first.
   * @param string[]|null $entities
   *   CE entity type IDs to limit to, or NULL for every type with a payload.
   *
   * @return array[]
   *   One row per entity type.
   */
  public function writeParity(array $modes, ?array $entities): array {
    // CRM_Core_Transaction and the DAO helpers below need CiviCRM booted, and
    // nothing in this class has gone through the gateway yet.
    $this->gateway->initialize();
    $baseline = $modes[0];
    $rows = [];
    $restore = $this->capabilityRegistry->getMode();
    // Foreign keys are resolved once, outside the mode loop, so that every
    // mode is handed a byte-identical payload.
    $payloads = $this->payloads();
    try {
      foreach ($this->entityNames($entities) as $ceType => $civiEntity) {
        if (!isset($payloads[$civiEntity])) {
          continue;
        }
        $row = [
          'entity_type' => $ceType,
          'civicrm_entity' => $civiEntity,
          'modes' => [],
        ];
        foreach ($modes as $mode) {
          $this->setMode($mode);
          $row['modes'][$mode] = $this->writeCycle($civiEntity, $payloads[$civiEntity]);
        }
        // Diff each mode's post-create record against the baseline's.
        foreach ($modes as $mode) {
          if ($mode === $baseline) {
            $row['modes'][$mode] += [
              'value_diffs' => [],
              'serialized_shape_diffs' => [],
              'key_only_in_baseline' => [],
              'key_only_in_mode' => [],
              'known_diffs' => [],
            ];
            continue;
          }
          // Each mode's cycle is rolled back, so every mode creates its own
          // record under its own ID. The ID and every alias echoing it are
          // identity, not behaviour, and comparing them would report a
          // difference on every entity type.
          $row['modes'][$mode] += $this->diff(
            [1 => $this->withoutIdentity($row['modes'][$baseline]['created_record'] ?? [], $row['modes'][$baseline]['created_id'] ?? NULL)],
            [1 => $this->withoutIdentity($row['modes'][$mode]['created_record'] ?? [], $row['modes'][$mode]['created_id'] ?? NULL)],
            // Each mode's record is created a moment after the last one's.
            self::WRITE_VOLATILE_FIELDS,
            $this->contractsDifferOnSerializedShape($baseline, $mode),
          );
        }
        $rows[$ceType] = $row;
      }
      // CustomValue is not one of the 53 registered entity types, so the loop
      // above never reaches it, and its write path is the one B11 added. Give
      // it a row of its own rather than leave the only caller of
      // Api4EntityClient::saveCustomValues() unexercised -- one row per group
      // kind, because the two take different API4 paths (F14).
      if ($entities === NULL) {
        $customTargets = [
          'CustomValue (multi-record)' => $this->customFieldTarget(TRUE),
          'CustomValue (single-record)' => $this->customFieldTarget(FALSE),
        ];
        foreach (array_filter($customTargets) as $label => $target) {
          $row = ['entity_type' => $label, 'civicrm_entity' => 'custom_value', 'modes' => []];
          foreach ($modes as $mode) {
            $this->setMode($mode);
            $row['modes'][$mode] = $this->customValueWriteCycle($target) + [
              'value_diffs' => [],
              'serialized_shape_diffs' => [],
              'key_only_in_baseline' => [],
              'key_only_in_mode' => [],
              'known_diffs' => [],
            ];
          }
          $rows[$label] = $row;
        }
      }
    }
    finally {
      $this->setMode($restore);
    }
    return $rows;
  }

  /**
   * Finds required write entities that have no safe rolled-back payload.
   *
   * This intentionally resolves the payloads before the command starts any
   * parity pass. The SQL lookups are read-only; no remote API write or config
   * mode change has happened when a required-coverage run is rejected here.
   *
   * @param string[] $entities
   *   CE entity type IDs required by a coverage contract.
   *
   * @return string[]
   *   Entity type IDs with no create/update payload.
   */
  public function missingWritePayloads(array $entities): array {
    $this->gateway->initialize();
    $payloads = $this->payloads();
    $missing = [];
    $entityNames = $this->entityNames($entities);
    foreach ($entities as $entityType) {
      if (!isset($entityNames[$entityType])) {
        $missing[] = $entityType;
      }
    }
    foreach ($entityNames as $entityType => $civiEntity) {
      if (!isset($payloads[$civiEntity])) {
        $missing[] = $entityType;
      }
    }
    return $missing;
  }

  /**
   * Creates and updates one custom value, then rolls back.
   *
   * For a multi-record group the create returns a row and the update addresses
   * it by id. For a single-record group there is no row: the create and the
   * update are both writes to the extended entity, and the id the create
   * reports is the entity's.
   *
   * Delete is deliberately not attempted: the gateway routes a CustomValue
   * delete through the capability registry, which has no API4 mapping for it,
   * so the operation is unsupported in the API4-only modes by design.
   */
  private function customValueWriteCycle(array $target): array {
    $result = [
      'create' => 'skipped',
      'update' => 'skipped',
      'delete' => 'skipped',
      'error' => NULL,
      'created_id' => NULL,
      'created_record' => [],
      'updated_record' => [],
    ];
    $field = 'custom_' . $target['id'];
    $transaction = new \CRM_Core_Transaction();
    try {
      $created = $this->gateway->save('CustomValue', [
        'entity_id' => $target['entity_id'],
        $field => 'CE parity probe',
      ]);
      $id = $this->extractId($created);
      $result['create'] = 'ok';
      if (!$id) {
        // API3's CustomValue.create answers `values: true` rather than a
        // record, so it cannot report the row it wrote. The write happened;
        // there is just nothing to address for the update.
        $result['error'] = 'created, but this backend returns no row id';
        return $result;
      }
      $result['created_id'] = $id;
      $this->gateway->save('CustomValue', [
        'id' => $id,
        'entity_id' => $target['entity_id'],
        $field => 'CE parity probe updated',
      ]);
      $result['update'] = 'ok';
    }
    catch (\Throwable $throwable) {
      $stage = $result['create'] === 'skipped' ? 'create' : 'update';
      $result[$stage] = $this->isUnsupportedMessage($throwable->getMessage()) ? 'unsupported' : 'failed';
      $result['error'] = $throwable->getMessage();
    }
    finally {
      $transaction->rollback();
      unset($transaction);
    }
    return $result;
  }

  /**
   * Picks a populated custom field of one kind, or NULL if there is none.
   */
  private function customFieldTarget(bool $multiple): ?array {
    foreach ($this->customFieldTargets() as $target) {
      if ($target['multiple'] === $multiple) {
        return $target;
      }
    }
    return NULL;
  }

  /**
   * Compares CustomValue reads of every custom field across modes.
   *
   * Multi-record custom groups are the one place where the two APIs disagree
   * about shape rather than spelling: API3 returns every record of a group as
   * numbered keys under one field ID, while API4 gives a multi-record group
   * its own Custom_<name> entity with a row per record. CE presents the API3
   * shape in every mode but api4_native, and that translation had never run
   * against real records. Single-record groups took a different API4 path from
   * 2026-09-02 -- the field is read from the entity the group extends -- and
   * were refused in the API4-only modes before that.
   *
   * @param string[] $modes
   *   Backend modes to compare, baseline first.
   *
   * @return array[]
   *   One row per custom field examined.
   */
  public function customValueParity(array $modes): array {
    $this->gateway->initialize();
    $baseline = $modes[0];
    $rows = [];
    $restore = $this->capabilityRegistry->getMode();
    try {
      foreach ($this->customFieldTargets() as $target) {
        $row = [
          'field' => sprintf('%s.%s', $target['group'], $target['field']),
          'custom_id' => 'custom_' . $target['id'],
          'multiple' => $target['multiple'] ? 'yes' : 'no',
          'entity_id' => $target['entity_id'],
          'modes' => [],
        ];
        foreach ($modes as $mode) {
          $this->setMode($mode);
          $row['modes'][$mode] = $this->readCustomValue($target);
        }
        foreach ($modes as $mode) {
          // A mode that declined the read has no values to compare; reporting
          // "[] vs [x]" would dress a routing answer up as a value mismatch.
          if ($mode === $baseline
            || $row['modes'][$mode]['status'] !== 'ok'
            || $row['modes'][$baseline]['status'] !== 'ok') {
            $row['modes'][$mode]['diff'] = NULL;
            continue;
          }
          $row['modes'][$mode]['diff'] = $this->looselyEqual(
            $row['modes'][$baseline]['values'],
            $row['modes'][$mode]['values'],
          ) ? NULL : sprintf(
            '%s vs %s',
            json_encode($row['modes'][$baseline]['values']),
            json_encode($row['modes'][$mode]['values']),
          );
        }
        $rows[] = $row;
      }
    }
    finally {
      $this->setMode($restore);
    }
    return $rows;
  }

  /**
   * Reads one custom field through the CustomValue pseudo-entity.
   */
  private function readCustomValue(array $target): array {
    try {
      $result = $this->gateway->get('CustomValue', [
        'entity_id' => $target['entity_id'],
        'return' => ['custom_' . $target['id']],
      ]);
    }
    catch (CiviEntityApiException $exception) {
      $unsupported = $this->isUnsupported($exception)
        || str_contains($exception->getMessage(), 'requires a single custom_');
      return [
        'status' => $unsupported ? 'unsupported' : 'error',
        'error' => $exception->getMessage(),
        'values' => [],
      ];
    }
    catch (\Throwable $throwable) {
      return ['status' => 'error', 'error' => $throwable->getMessage(), 'values' => []];
    }
    // Both APIs answer with the field ID as the key and the records under
    // numeric offsets beside it; the ID itself is not one of the values. The
    // offsets are kept: for a multi-record group each is the record's id,
    // which the Views field handler relies on. Comparing the values alone
    // hid an adapter that numbered them from 0.
    $values = [];
    foreach ((array) $result as $record) {
      foreach ((array) $record as $key => $value) {
        if (is_int($key) || (is_string($key) && ctype_digit($key))) {
          $values[(int) $key] = $value;
        }
      }
    }
    return ['status' => 'ok', 'error' => NULL, 'values' => $values];
  }

  /**
   * Picks one populated entity per custom field, multi-record groups first.
   */
  private function customFieldTargets(): array {
    $targets = [];
    $fields = \CRM_Core_DAO::executeQuery(
      'SELECT cf.id, cf.name AS field_name, cf.column_name, cg.name AS group_name,
              cg.table_name, cg.is_multiple
       FROM civicrm_custom_field cf
       JOIN civicrm_custom_group cg ON cg.id = cf.custom_group_id
       WHERE cf.is_active = 1 AND cg.is_active = 1
       ORDER BY cg.is_multiple DESC, cf.id'
    );
    while ($fields->fetch()) {
      $entityId = \CRM_Core_DAO::singleValueQuery(sprintf(
        'SELECT entity_id FROM `%s` WHERE `%s` IS NOT NULL ORDER BY entity_id LIMIT 1',
        $fields->table_name,
        $fields->column_name,
      ));
      if ($entityId === NULL) {
        continue;
      }
      $targets[] = [
        'id' => (int) $fields->id,
        'field' => $fields->field_name,
        'group' => $fields->group_name,
        'multiple' => (bool) $fields->is_multiple,
        'entity_id' => (int) $entityId,
      ];
    }
    return $targets;
  }

  /**
   * Performs one rolled-back create/read/update/read/delete cycle.
   */
  private function writeCycle(string $civiEntity, array $payload): array {
    $result = [
      'create' => 'skipped',
      'update' => 'skipped',
      'delete' => 'skipped',
      'error' => NULL,
      'created_id' => NULL,
      'created_record' => [],
      'updated_record' => [],
    ];
    $transaction = new \CRM_Core_Transaction();
    try {
      $created = $this->gateway->save($civiEntity, $payload['create']);
      $id = $this->extractId($created);
      if (!$id) {
        $result['create'] = 'failed';
        $result['error'] = 'create returned no id';
        return $result;
      }
      $result['create'] = 'ok';
      $result['created_id'] = $id;
      $result['created_record'] = $this->readOne($civiEntity, $id);

      $this->gateway->save($civiEntity, ['id' => $id] + $payload['update']);
      $result['update'] = 'ok';
      $result['updated_record'] = $this->readOne($civiEntity, $id);
      // The update has to be visible, or "ok" means only "did not throw".
      foreach ($payload['update'] as $field => $expected) {
        if ($this->recordCarries($result['updated_record'], $field, $expected)) {
          continue;
        }
        $result['update'] = 'not-applied';
        $result['error'] = sprintf('%s stayed %s', $field, var_export($result['updated_record'][$field] ?? NULL, TRUE));
        break;
      }

      $this->gateway->delete($civiEntity, ['id' => $id]);
      $result['delete'] = 'ok';
    }
    catch (\Throwable $throwable) {
      $stage = $result['create'] === 'skipped' ? 'create' : ($result['update'] === 'skipped' ? 'update' : 'delete');
      // A mode declining an operation, or CiviCRM having the entity's
      // component switched off, is a designed routing answer -- the same one
      // the read pass reports as "unsupported" -- not a write failure.
      $result[$stage] = $this->isUnsupportedMessage($throwable->getMessage()) ? 'unsupported' : 'failed';
      $result['error'] = $throwable->getMessage();
    }
    finally {
      $transaction->rollback();
      unset($transaction);
    }
    return $result;
  }

  /**
   * Drops the record's own ID and every field echoing it.
   */
  private function withoutIdentity(array $record, ?int $id): array {
    if ($id === NULL) {
      return $record;
    }
    $stripped = [];
    foreach ($record as $key => $value) {
      if ($key === 'id' || (is_scalar($value) && (string) $value === (string) $id)) {
        continue;
      }
      $stripped[$key] = $value;
    }
    return $stripped;
  }

  /**
   * Whether a read-back record shows the value the update asked for.
   *
   * The field name is checked first, then every other key, because the read
   * path renames some fields per backend -- API3 returns Contribution.source
   * as contribution_source and prefixes every Participant field with
   * participant_ -- and a rename is not a failed update.
   */
  private function recordCarries(array $record, string $field, mixed $expected): bool {
    if (array_key_exists($field, $record) && $this->looselyEqual($expected, $record[$field])) {
      return TRUE;
    }
    foreach ($record as $value) {
      if ($this->looselyEqual($expected, $value)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * The `return` list CiviEntityStorage::doLoadMultiple() would send.
   *
   * The read pass mirrors how the module actually loads an entity -- every
   * field of the current mode's read specification, requested explicitly --
   * rather than each API's idea of a default read. Without that, API3's
   * default omits columns it would happily return when asked, and API4's
   * `*` omits the joins API3 returns unasked, so the comparison measures the
   * APIs' defaults rather than the module's behaviour.
   *
   * Participant is the storage's one exception: API3 mishandles a return list
   * for it, so the storage sends none, and neither does this.
   *
   * @return array{return?: string[]}
   *   A `return` element to merge into the read parameters, or nothing.
   */
  private function returnList(string $civiEntity): array {
    if ($civiEntity === 'participant') {
      return [];
    }
    try {
      $names = array_keys($this->gateway->getFields($civiEntity, 'get'));
    }
    catch (\Throwable) {
      return [];
    }
    return $names ? ['return' => $names] : [];
  }

  /**
   * The base-field names the current mode derives for an entity.
   *
   * Used by diff() to tell a field a mode declares and then fails to return --
   * a real regression -- from a key the other API volunteers and this mode has
   * never exposed, which is informational.
   *
   * @return string[]
   *   Field names, empty if the mode cannot describe the entity.
   */
  private function baseFieldNames(string $civiEntity): array {
    try {
      $names = array_keys($this->gateway->getFields($civiEntity, 'create'));
    }
    catch (\Throwable) {
      return [];
    }
    // A multi-record custom field has no single value for the record: API3
    // hands back whichever row it considers latest, and the entity read
    // leaves the field out in every other mode, where the storage fills it
    // from the records instead. The CustomValue comparison covers the values.
    // So they are not declared fields for this purpose.
    return array_values(array_filter($names, function (string $name): bool {
      if (!preg_match('/^custom_\d+$/', $name)) {
        return TRUE;
      }
      try {
        $metadata = $this->gateway->getCustomFieldMetadata($name);
      }
      catch (\Throwable) {
        return TRUE;
      }
      return empty($metadata['is_multiple']);
    }));
  }

  /**
   * The known API3 read differences that apply to a comparison, if any.
   *
   * Keyed off the backend each side *executed on*, not the mode it was asked
   * for. `auto` routes an entity to API3 whenever API4 cannot certify it --
   * because API4 lacks the entity, or because the upgrade audit forced it --
   * and the read then has exactly the API3 limitations this list documents. On
   * the mode name alone, an auto-versus-native run reported every one of them
   * as a fresh mismatch: Contribution's empty `financial_type_id`, Contact's
   * `*_display` greetings, Participant's `fee_level`, Mailing's
   * `template_options` (F-UT24).
   *
   * @param string $civiEntity
   *   The CiviCRM entity name.
   * @param string $baselineBackend
   *   The backend the baseline mode routed this entity's read to.
   * @param string $modeBackend
   *   The backend the compared mode routed this entity's read to.
   *
   * @return array<string, array{predicate: string, reason: string, api3_side: string}>
   *   Field name => bounded exception, empty unless a side executed on API3.
   *
   * @see docs/upgrade-test-d11-4x-to-5x.md
   */
  private function knownDifferences(string $civiEntity, string $baselineBackend, string $modeBackend): array {
    $api3 = CiviEntityCapabilityRegistryInterface::API3;
    if ($baselineBackend === $modeBackend || ($baselineBackend !== $api3 && $modeBackend !== $api3)) {
      return [];
    }
    $api3Side = $baselineBackend === $api3 ? 'baseline' : 'other';
    return array_map(
      static fn (array $difference): array => $difference + ['api3_side' => $api3Side],
      self::KNOWN_API3_READ_DIFFERENCES[$civiEntity] ?? [],
    );
  }

  /**
   * The backend the configured mode routes an entity's read to, right now.
   *
   * Must be called while the mode in question is the configured one: the
   * registry answers for whatever `api_backend` currently says, which is what
   * setMode() has just changed.
   *
   * @return string
   *   `api3`, `api4`, `unsupported`, or `unknown` if the registry cannot say.
   */
  private function currentBackend(string $civiEntity): string {
    try {
      return $this->capabilityRegistry->getBackend($civiEntity, 'get');
    }
    catch (\Throwable) {
      return 'unknown';
    }
  }

  /**
   * Why an entity's records cannot be read at all, or NULL if they can.
   *
   * A CiviCRM component or extension that is switched off takes its entities
   * with it, in every mode: the gateway refuses the operation rather than let
   * API3 degenerate into a contact query. That is a routing answer about the
   * site's CiviCRM, not a parity failure, so asking first keeps it out of the
   * error count and the exit code -- a site with CiviPledge off was failing
   * every parity run on Pledge and Pledge Payment (F-UT15).
   *
   * @see \Drupal\civicrm_entity\Api\CiviEntityApiGateway::requireBackend()
   * @see docs/upgrade-test-d11-4x-to-5x.md
   */
  private function providerUnavailableReason(string $civiEntity): ?string {
    try {
      if ($this->capabilityRegistry->isProviderAvailable($civiEntity)) {
        return NULL;
      }
      $provider = $this->capabilityRegistry->getDefinition($civiEntity)['provider'] ?? 'its CiviCRM component';
    }
    catch (\Throwable) {
      // An entity the registry does not know is not one it can call disabled.
      return NULL;
    }
    return sprintf('%s is not enabled in CiviCRM.', $provider);
  }

  /**
   * Whether a gateway failure is a designed refusal rather than an error.
   *
   * The gateway marks both refusals with the `unsupported` backend, so that is
   * the first thing asked. The message check is the fallback for an exception
   * that reached here from further down, and covers the two shapes the gateway
   * writes: a mode declining an operation, and a disabled provider.
   */
  private function isUnsupported(CiviEntityApiException $exception): bool {
    return $exception->getBackend() === CiviEntityCapabilityRegistryInterface::UNSUPPORTED
      || $this->isUnsupportedMessage($exception->getMessage());
  }

  /**
   * Whether a failure message is one of the gateway's designed refusals.
   *
   * Two shapes: a mode declining an operation, and an entity whose CiviCRM
   * component or extension is switched off. The write and CustomValue passes
   * catch \Throwable rather than the normalized exception, so the message is
   * all they have to go on.
   */
  private function isUnsupportedMessage(string $message): bool {
    return str_contains($message, 'does not support')
      || str_contains($message, 'is unavailable');
  }

  /**
   * Reads one record, returning an empty array rather than throwing.
   */
  private function readOne(string $civiEntity, int|string $id): array {
    try {
      $records = $this->gateway->get($civiEntity, ['id' => $id, 'options' => ['limit' => 1]]);
      return is_array($records) ? (array) reset($records) : [];
    }
    catch (\Throwable) {
      return [];
    }
  }

  /**
   * Reads a set of records, keyed by ID, capturing failure as a status.
   */
  private function read(string $civiEntity, array $params): array {
    if ($reason = $this->providerUnavailableReason($civiEntity)) {
      return ['status' => 'unsupported', 'error' => $reason, 'records' => []];
    }
    try {
      $records = $this->gateway->get($civiEntity, $params);
    }
    catch (CiviEntityApiException $exception) {
      return [
        'status' => $this->isUnsupported($exception) ? 'unsupported' : 'error',
        'error' => $exception->getMessage(),
        'records' => [],
      ];
    }
    catch (\Throwable $throwable) {
      return ['status' => 'error', 'error' => $throwable->getMessage(), 'records' => []];
    }
    $keyed = [];
    foreach ((array) $records as $record) {
      $record = (array) $record;
      $id = $record['id'] ?? NULL;
      if ($id === NULL) {
        continue;
      }
      $keyed[(string) $id] = $record;
    }
    return ['status' => 'ok', 'error' => NULL, 'records' => $keyed];
  }

  /**
   * Diffs two ID-keyed record sets.
   *
   * A key present with a value on one side and absent on the other is
   * ordinarily informational: the two APIs volunteer different extras. It
   * becomes a mismatch when the side that lacks it declares the key as one of
   * its own base fields and does not carry the value under another spelling.
   * That is the shape of the defect the frozen manifest once caused -- 166
   * read fields silently blank -- which this pass then reported as a match
   * with a key-difference footnote. Recorded as F4 in docs/fable-51-review.md.
   *
   * @param array $baseline
   *   Records from the baseline mode, keyed by ID.
   * @param array $other
   *   Records from the mode under comparison, keyed by ID.
   * @param string[] $alsoVolatile
   *   Additional fields to ignore.
   * @param bool $allowSerializedShape
   *   Whether a serialized-shape difference counts as a match.
   * @param string[] $baselineFields
   *   Base-field names the baseline mode declares for this entity.
   * @param string[] $otherFields
   *   Base-field names the compared mode declares for this entity.
   * @param array<string, array{predicate: string, reason: string, api3_side: string}> $known
   *   Fields whose precisely described difference is known and documented.
   */
  private function diff(array $baseline, array $other, array $alsoVolatile = [], bool $allowSerializedShape = FALSE, array $baselineFields = [], array $otherFields = [], array $known = []): array {
    $volatile = array_merge(self::VOLATILE_FIELDS, $alsoVolatile);
    $shapeDiffs = [];
    $knownDiffs = [];
    $valueDiffs = [];
    $recordDiff = function (string $key, string $example, mixed $baselineValue, mixed $otherValue, ?string $missingSide = NULL) use (&$valueDiffs, &$knownDiffs, $known): void {
      if (isset($known[$key]) && $this->matchesKnownDifference($known[$key], $baselineValue, $otherValue, $missingSide)) {
        $knownDiffs[$key] = TRUE;
        return;
      }
      $valueDiffs[$key] ??= ['count' => 0, 'example' => NULL];
      $valueDiffs[$key]['count']++;
      $valueDiffs[$key]['example'] ??= $example;
    };
    $onlyBaseline = [];
    $onlyOther = [];
    foreach ($baseline as $id => $record) {
      if (!isset($other[$id])) {
        continue;
      }
      $compare = (array) $other[$id];
      foreach ((array) $record as $key => $value) {
        if (in_array($key, $volatile, TRUE)) {
          continue;
        }
        if (!array_key_exists($key, $compare)) {
          // Both APIs omit a field rather than return it empty, and which
          // fields are empty varies by record. Only an absent key that
          // carried a value on the other side is a difference worth naming,
          // and only one this mode declares as a base field is a failure.
          if ($this->isEmpty($value)) {
            continue;
          }
          if (in_array($key, $otherFields, TRUE) && !$this->recordCarries($compare, $key, $value)) {
            $recordDiff($key, sprintf('id %s: %s vs (not returned)', $id, $this->render($value)), $value, NULL, 'other');
            continue;
          }
          $onlyBaseline[$key] = TRUE;
          continue;
        }
        if (!$this->looselyEqual($value, $compare[$key])) {
          if ($allowSerializedShape && $this->isSerializedShapeDifference($value, $compare[$key])) {
            $shapeDiffs[$key] = TRUE;
            continue;
          }
          $recordDiff($key, sprintf('id %s: %s vs %s', $id, $this->render($value), $this->render($compare[$key])), $value, $compare[$key]);
        }
      }
      foreach ($compare as $key => $value) {
        if (array_key_exists($key, (array) $record)
          || in_array($key, $volatile, TRUE)
          || $this->isEmpty($value)) {
          continue;
        }
        if (in_array($key, $baselineFields, TRUE) && !$this->recordCarries((array) $record, $key, $value)) {
          $recordDiff($key, sprintf('id %s: (not returned) vs %s', $id, $this->render($value)), NULL, $value, 'baseline');
          continue;
        }
        $onlyOther[$key] = TRUE;
      }
    }
    return [
      'missing_records' => count(array_diff_key($baseline, $other)),
      'extra_records' => count(array_diff_key($other, $baseline)),
      'value_diffs' => $valueDiffs,
      'serialized_shape_diffs' => array_keys($shapeDiffs),
      'known_diffs' => array_keys($knownDiffs),
      'key_only_in_baseline' => array_keys($onlyBaseline),
      'key_only_in_mode' => array_keys($onlyOther),
    ];
  }

  /**
   * Checks that a documented API3 exception has its documented shape.
   */
  private function matchesKnownDifference(array $known, mixed $baselineValue, mixed $otherValue, ?string $missingSide = NULL): bool {
    $api3Value = $known['api3_side'] === 'baseline' ? $baselineValue : $otherValue;
    $otherValue = $known['api3_side'] === 'baseline' ? $otherValue : $baselineValue;
    return match ($known['predicate']) {
      'missing' => $missingSide === $known['api3_side'],
      'empty' => $missingSide === NULL && $this->isEmpty($api3Value) && !$this->isEmpty($otherValue),
      'serialized_shape' => $missingSide === NULL
        && ($known['api3_shape'] === 'array' ? is_array($api3Value) : !is_array($api3Value))
        && ($known['api3_shape'] === 'array' ? !is_array($otherValue) : is_array($otherValue))
        && $this->isSerializedShapeDifference($api3Value, $otherValue),
      'fixture_currency' => $missingSide === NULL
        && $api3Value === $known['api3_value']
        && $otherValue === $known['other_value'],
      default => FALSE,
    };
  }

  /**
   * Whether two values are the same list in the two modes' agreed shapes.
   *
   * `api4_native` returns a serialized column as the list API4 gives, and its
   * base fields are multi-valued to match. The three compatibility modes
   * present API3's shape, which for most serializations is the stored string.
   * Both are correct for their own contract, so a difference that is only
   * that -- the same members, one side joined by a CiviCRM separator -- is
   * not a parity failure between those two contracts. It still is between two
   * compatibility modes, which is why the caller has to opt in.
   *
   * Recorded as B9 in docs/outstanding-punch-list.md.
   */
  private function isSerializedShapeDifference(mixed $a, mixed $b): bool {
    [$list, $scalar] = is_array($a) ? [$a, $b] : [$b, $a];
    if (!is_array($list) || is_array($scalar) || $scalar === NULL) {
      return FALSE;
    }
    $separator = \CRM_Core_DAO::VALUE_SEPARATOR;
    $joined = implode($separator, $list);
    $candidates = [
      $joined,
      $separator . $joined . $separator,
      implode(',', $list),
      // JSON-serialized columns hold an associative structure rather than a
      // list, so they keep single cardinality in native too -- but the same
      // contract difference applies to the value: the string on one side, the
      // decoded structure on the other.
      json_encode($list),
    ];
    return in_array((string) $scalar, $candidates, TRUE);
  }

  /**
   * Compares two API values across the representational gap between the APIs.
   *
   * API3 returns scalars as strings and booleans as "0"/"1"; API4 returns PHP
   * types. Comparing those raw reports every boolean on every entity as a
   * mismatch, which buries the differences that matter.
   */
  private function looselyEqual(mixed $a, mixed $b): bool {
    if ($a === $b) {
      return TRUE;
    }
    // NULL, '' and [] all say "nothing here". API3 spells an absent
    // multi-value as [] where API4 says NULL.
    if ($this->isEmpty($a) && $this->isEmpty($b)) {
      return TRUE;
    }
    if (is_array($a) || is_array($b)) {
      if (!is_array($a) || !is_array($b)) {
        return FALSE;
      }
      if (count($a) !== count($b)) {
        return FALSE;
      }
      foreach ($a as $key => $value) {
        if (!array_key_exists($key, $b) || !$this->looselyEqual($value, $b[$key])) {
          return FALSE;
        }
      }
      return TRUE;
    }
    $normalize = static function (mixed $value): string {
      if ($value === NULL) {
        return '';
      }
      if (is_bool($value)) {
        return $value ? '1' : '0';
      }
      if (is_numeric($value)) {
        // "1.00" and 1 are the same money value; "0" and false are the same
        // flag. Trailing zeros are not a backend difference.
        return rtrim(rtrim(sprintf('%.6F', (float) $value), '0'), '.') ?: '0';
      }
      $value = trim((string) $value);
      // API4 returns dates without the time when the time is midnight.
      if (preg_match('/^(\d{4}-\d{2}-\d{2})[ T]00:00:00$/', $value, $match)) {
        return $match[1];
      }
      return $value;
    };
    return $normalize($a) === $normalize($b);
  }

  /**
   * Whether these two modes are allowed to disagree about serialized shape.
   *
   * Only across the compatibility/native boundary. Two compatibility modes
   * disagreeing here is a regression, and so is two readings of native.
   */
  private function contractsDifferOnSerializedShape(string $baseline, string $mode): bool {
    $native = CiviEntityCapabilityRegistryInterface::MODE_API4_NATIVE;
    return ($baseline === $native) !== ($mode === $native);
  }

  /**
   * Whether a value carries no information, in either API's spelling.
   */
  private function isEmpty(mixed $value): bool {
    if ($value === NULL || $value === '' || $value === []) {
      return TRUE;
    }
    return is_string($value) && trim($value) === '';
  }

  /**
   * Renders a value for a one-line diff example.
   */
  private function render(mixed $value): string {
    if (is_array($value)) {
      return '[' . implode(',', array_map(fn($v) => is_scalar($v) ? (string) $v : gettype($v), $value)) . ']';
    }
    if ($value === NULL) {
      return 'NULL';
    }
    if (is_bool($value)) {
      return $value ? 'TRUE' : 'FALSE';
    }
    $string = (string) $value;
    return mb_strlen($string) > 40 ? mb_substr($string, 0, 37) . '...' : $string;
  }

  /**
   * Pulls the record ID out of a save result in either API's shape.
   */
  private function extractId(mixed $result): ?int {
    if (is_array($result)) {
      if (isset($result['id'])) {
        return (int) $result['id'];
      }
      $first = reset($result);
      if (is_array($first) && isset($first['id'])) {
        return (int) $first['id'];
      }
      if (is_numeric($first)) {
        return (int) $first;
      }
    }
    return is_numeric($result) ? (int) $result : NULL;
  }

  /**
   * Maps CE entity type IDs to CiviCRM entity names.
   */
  private function entityNames(?array $only): array {
    $names = [];
    foreach (SupportedEntities::getInfo() as $ceType => $info) {
      // A multi-record group's records exist in API4 alone: there is no API3
      // reading to compare.
      if (!empty($info['custom record'])) {
        continue;
      }
      if ($only !== NULL && !in_array($ceType, $only, TRUE) && !in_array($info['civicrm entity name'] ?? '', $only, TRUE)) {
        continue;
      }
      $names[$ceType] = $info['civicrm entity name'] ?? substr($ceType, strlen('civicrm_'));
    }
    ksort($names);
    return $names;
  }

  /**
   * Switches the configured backend mode.
   *
   * Saving the configuration invalidates config:civicrm_entity.settings, which
   * is the tag the gateway's field-metadata cache carries, so the next
   * getFields() for this mode is a real round trip rather than the previous
   * mode's answer.
   */
  private function setMode(string $mode): void {
    if ($this->capabilityRegistry->getMode() === $mode) {
      return;
    }
    $this->configFactory->getEditable('civicrm_entity.settings')
      ->set('api_backend', $mode)
      ->save();
    $this->capabilityRegistry->resetDiscovery();
  }

  /**
   * Builds create and update payloads with foreign keys already resolved.
   *
   * Entities that need DDL to create a record -- custom_group and
   * custom_field -- are deliberately absent. MySQL commits implicitly on DDL,
   * so a rolled-back write cycle would leave the table behind.
   */
  private function payloads(): array {
    $id = static fn(string $sql): ?int => ($v = \CRM_Core_DAO::singleValueQuery($sql)) === NULL ? NULL : (int) $v;
    // Individuals specifically: the lowest contact IDs are organisations, and
    // relationship types carry contact-type rules that reject them.
    $contact = $id("SELECT id FROM civicrm_contact WHERE is_deleted = 0 AND contact_type = 'Individual' ORDER BY id LIMIT 1");
    $otherContact = $id("SELECT id FROM civicrm_contact WHERE is_deleted = 0 AND contact_type = 'Individual' ORDER BY id LIMIT 1 OFFSET 1");
    $event = $id('SELECT id FROM civicrm_event ORDER BY id LIMIT 1');
    $relationshipType = $id("SELECT id FROM civicrm_relationship_type WHERE is_active = 1 AND contact_type_a = 'Individual' AND contact_type_b = 'Individual' AND contact_sub_type_a IS NULL AND contact_sub_type_b IS NULL ORDER BY id LIMIT 1");
    $financialType = $id('SELECT id FROM civicrm_financial_type ORDER BY id LIMIT 1');
    $grantType = $id("SELECT ov.value FROM civicrm_option_value ov JOIN civicrm_option_group og ON og.id = ov.option_group_id WHERE og.name = 'grant_type' ORDER BY ov.weight LIMIT 1");
    $grantStatus = $id("SELECT ov.value FROM civicrm_option_value ov JOIN civicrm_option_group og ON og.id = ov.option_group_id WHERE og.name = 'grant_status' ORDER BY ov.weight LIMIT 1");
    $campaignType = $id("SELECT ov.value FROM civicrm_option_value ov JOIN civicrm_option_group og ON og.id = ov.option_group_id WHERE og.name = 'campaign_type' ORDER BY ov.weight LIMIT 1");
    $surveyActivityType = $id("SELECT ov.value FROM civicrm_option_value ov JOIN civicrm_option_group og ON og.id = ov.option_group_id WHERE og.name = 'activity_type' AND ov.name = 'Survey' LIMIT 1");
    $caseType = $id('SELECT id FROM civicrm_case_type WHERE is_active = 1 ORDER BY id LIMIT 1');
    $caseStatus = $id("SELECT ov.value FROM civicrm_option_value ov JOIN civicrm_option_group og ON og.id = ov.option_group_id WHERE og.name = 'case_status' ORDER BY ov.weight LIMIT 1");
    $imProvider = $id("SELECT ov.value FROM civicrm_option_value ov JOIN civicrm_option_group og ON og.id = ov.option_group_id WHERE og.name = 'instant_messenger_service' ORDER BY ov.weight LIMIT 1");
    $optionGroup = $id("SELECT id FROM civicrm_option_group WHERE name = 'gender' LIMIT 1");
    // PriceSet.extends is a component ID, and the stored value is separator
    // wrapped, so it cannot be read back out of an existing price set.
    $priceSetExtends = $id("SELECT id FROM civicrm_component WHERE name = 'CiviContribute'") ?? 2;
    $memberOrg = $id("SELECT id FROM civicrm_contact WHERE contact_type = 'Organization' AND is_deleted = 0 ORDER BY id LIMIT 1");
    $marker = 'CE parity probe';

    return [
      'contact' => [
        'create' => [
          'contact_type' => 'Individual',
          'first_name' => 'Parity',
          'last_name' => 'Probe',
          'job_title' => $marker,
        ],
        'update' => ['job_title' => $marker . ' updated'],
      ],
      'address' => [
        'create' => [
          'contact_id' => $contact,
          'location_type_id' => 1,
          'street_address' => '1 Parity Way',
          'city' => 'Probeton',
          'postal_code' => '12345',
        ],
        'update' => ['city' => 'Probeville'],
      ],
      'email' => [
        'create' => [
          'contact_id' => $contact,
          'location_type_id' => 1,
          'email' => 'parity.probe@example.org',
          'is_primary' => FALSE,
        ],
        'update' => ['email' => 'parity.probe2@example.org'],
      ],
      'phone' => [
        'create' => [
          'contact_id' => $contact,
          'location_type_id' => 1,
          'phone' => '555-0100',
          'phone_type_id' => 1,
          'is_primary' => FALSE,
        ],
        'update' => ['phone' => '555-0101'],
      ],
      'im' => [
        'create' => [
          'contact_id' => $contact,
          'location_type_id' => 1,
          'name' => 'parity.probe',
          'provider_id' => $imProvider,
          'is_primary' => FALSE,
        ],
        'update' => ['name' => 'parity.probe.2'],
      ],
      'website' => [
        'create' => ['contact_id' => $contact, 'url' => 'https://example.org/parity', 'website_type_id' => 1],
        'update' => ['url' => 'https://example.org/parity2'],
      ],
      'note' => [
        'create' => [
          'entity_table' => 'civicrm_contact',
          'entity_id' => $contact,
          'subject' => $marker,
          'note' => 'Created by the parity harness.',
        ],
        'update' => ['subject' => $marker . ' updated'],
      ],
      'tag' => [
        'create' => ['name' => 'ce_parity_probe', 'description' => $marker, 'used_for' => 'civicrm_contact'],
        'update' => ['description' => $marker . ' updated'],
      ],
      'group' => [
        'create' => [
          'name' => 'ce_parity_probe_group',
          'title' => 'CE Parity Probe Group',
          'description' => $marker,
          'is_active' => TRUE,
        ],
        'update' => ['description' => $marker . ' updated'],
      ],
      'activity' => [
        'create' => [
          'activity_type_id' => 1,
          'subject' => $marker,
          'source_contact_id' => $contact,
          'activity_date_time' => '2026-05-01 10:00:00',
          'status_id' => 1,
        ],
        'update' => ['subject' => $marker . ' updated'],
      ],
      'campaign' => [
        'create' => [
          'title' => 'CE Parity Probe Campaign',
          'name' => 'ce_parity_probe_campaign',
          'campaign_type_id' => $campaignType,
          'description' => $marker,
        ],
        'update' => ['description' => $marker . ' updated'],
      ],
      'survey' => [
        'create' => [
          'title' => 'CE Parity Probe Survey',
          'activity_type_id' => $surveyActivityType,
          'instructions' => $marker,
        ],
        'update' => ['instructions' => $marker . ' updated'],
      ],
      'contribution' => [
        'create' => [
          'contact_id' => $contact,
          'financial_type_id' => $financialType,
          'total_amount' => 25,
          'receive_date' => '2026-05-01',
          'contribution_status_id' => 1,
          'source' => $marker,
        ],
        'update' => ['source' => $marker . ' updated'],
      ],
      'relationship' => [
        'create' => [
          'contact_id_a' => $contact,
          'contact_id_b' => $otherContact,
          'relationship_type_id' => $relationshipType,
          'is_active' => TRUE,
          'description' => $marker,
        ],
        'update' => ['description' => $marker . ' updated'],
      ],
      'grant' => [
        'create' => [
          'contact_id' => $contact,
          'grant_type_id' => $grantType,
          'status_id' => $grantStatus,
          'amount_total' => 500,
          'currency' => 'USD',
          'rationale' => $marker,
        ],
        'update' => ['rationale' => $marker . ' updated'],
      ],
      'case' => [
        'create' => [
          'case_type_id' => $caseType,
          'contact_id' => $contact,
          'creator_id' => $contact,
          'status_id' => $caseStatus,
          'subject' => $marker,
          'start_date' => '2026-05-01',
        ],
        'update' => ['subject' => $marker . ' updated'],
      ],
      'event' => [
        'create' => [
          'title' => 'CE Parity Probe Event',
          'event_type_id' => 1,
          'start_date' => '2026-05-01 09:00:00',
          'is_active' => TRUE,
          'summary' => $marker,
        ],
        'update' => ['summary' => $marker . ' updated'],
      ],
      'participant' => [
        'create' => [
          'contact_id' => $contact,
          'event_id' => $event,
          'status_id' => 1,
          'role_id' => 1,
          'source' => $marker,
        ],
        'update' => ['source' => $marker . ' updated'],
      ],
      'mailing' => [
        'create' => [
          'name' => 'CE Parity Probe Mailing',
          'subject' => $marker,
          'body_text' => 'Parity probe body.',
          'created_id' => $contact,
        ],
        'update' => ['subject' => $marker . ' updated'],
      ],
      'option_value' => [
        'create' => [
          'option_group_id' => $optionGroup,
          'label' => 'CE Parity Probe',
          'name' => 'ce_parity_probe',
          'value' => '9901',
          'description' => $marker,
        ],
        'update' => ['description' => $marker . ' updated'],
      ],
      'price_set' => [
        'create' => [
          'name' => 'ce_parity_probe_set',
          'title' => 'CE Parity Probe Set',
          'extends' => $priceSetExtends,
          'is_active' => TRUE,
          'help_pre' => $marker,
        ],
        'update' => ['help_pre' => $marker . ' updated'],
      ],
      'membership_type' => [
        'create' => [
          'name' => 'CE Parity Probe Type',
          'member_of_contact_id' => $memberOrg,
          'financial_type_id' => $financialType,
          'duration_unit' => 'year',
          'duration_interval' => 1,
          'period_type' => 'rolling',
          'minimum_fee' => 10,
          'description' => $marker,
        ],
        'update' => ['description' => $marker . ' updated'],
      ],
      'action_schedule' => [
        'create' => [
          'name' => 'ce_parity_probe_schedule',
          'title' => 'CE Parity Probe Schedule',
          'mapping_id' => 'activity_type',
          'entity_value' => 1,
          'start_action_offset' => 1,
          'start_action_unit' => 'day',
          'start_action_condition' => 'before',
          'start_action_date' => 'activity_date_time',
          'subject' => $marker,
        ],
        'update' => ['subject' => $marker . ' updated'],
      ],
    ];
  }

}
