<?php

namespace Drupal\civicrm_entity\Api;

use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\civicrm\Civicrm;

/**
 * Isolates all compatibility-release API3 execution.
 */
class Api3EntityClient implements CiviEntityClientInterface {

  /**
   * API3's unique field spellings keyed by field name, per entity.
   *
   * Only the names whose unique spelling differs (`amount` => `pledge_amount`)
   * are recorded. Memoised for the request: these are core column aliases and
   * do not change while a page is built.
   *
   * @var array<string, array<string, string>>
   */
  private array $uniqueNames = [];

  public function __construct(protected Civicrm $civicrm) {
  }

  /**
   * {@inheritdoc}
   */
  public function get(string $entity, array $params = []): array {
    $this->initialize();
    $unique = $this->translateReturn($entity, $params);
    if (strtolower($entity) === 'contribution' && isset($params['return'])) {
      if (in_array('source', $params['return'], TRUE) || in_array('contribution_source', $params['return'], TRUE)) {
        $params['return'][] = 'contribution_source';
        $params['return'] = array_values(array_unique(array_diff($params['return'], ['source'])));
      }
    }
    $result = civicrm_api3($entity, 'get', $params);
    $records = [];
    foreach ($result['values'] ?? [] as $key => $record) {
      $records[$key] = is_array($record) ? $this->normalizeCaseClients($entity, $this->mapUniqueNames($record, $unique)) : $record;
    }
    return $this->addStableAliases($entity, $records);
  }

  /**
   * Re-keys API3's Case client list to a plain list.
   *
   * API3 returns a Case's clients as `contact_id => [1 => id, 2 => id]`,
   * numbered from 1. A Drupal field list takes numeric keys as deltas, so
   * that left the field's first delta empty and the client invisible to a
   * single-cardinality widget. The API4 client attaches the same clients as a
   * list from 0; this makes API3 agree with it.
   */
  private function normalizeCaseClients(string $entity, array $record): array {
    if (strtolower($entity) === 'case' && isset($record['contact_id']) && is_array($record['contact_id'])) {
      $record['contact_id'] = array_values($record['contact_id']);
    }
    return $record;
  }

  /**
   * Rewrites a `return` list into the spellings API3 reliably answers to.
   *
   * API3 keys the read specification of several entities -- Pledge,
   * Participant, Contact, Case, Contribution -- by a prefixed "unique" name
   * (`pledge_amount`, `contact_source`) while naming the field plainly inside
   * the entry. CiviCRM Entity keys that specification by the plain name, so
   * callers send plain names, and API3's query object answers a plain name
   * inconsistently: some it ignores (`amount`, `source`, `address_name`), and
   * some it resolves to a *joined* column -- `created_date` on a Contribution
   * read is the contact's, not the contribution's. The 4.0.x storage sent the
   * unique spellings and never saw either. Restoring that here covers every
   * caller, and mapUniqueNames() puts the answer back under the plain name.
   *
   * Recorded as F21 in docs/fable-51-review.md.
   *
   * @return array<string, string>
   *   Plain name => unique spelling, for the names that differ; empty when no
   *   `return` list was given.
   */
  private function translateReturn(string $entity, array &$params): array {
    if (!isset($params['return'])) {
      return [];
    }
    $params['return'] = is_array($params['return']) ? $params['return'] : preg_split('/\s*,\s*/', (string) $params['return']);
    $unique = $this->getUniqueNames($entity);
    $return = [];
    foreach ($params['return'] as $name) {
      $return[] = $unique[$name] ?? $name;
    }
    // API3's own Pledge.get and Participant.get key their rows by
    // `$dao->pledge_id` / `$dao->participant_id` but select that column only
    // when asked for, so an explicit return list without it raises an
    // "Undefined property" warning per row. Every keyed load sends such a
    // list. Ask for it; it costs one column.
    $rowKey = ['pledge' => 'pledge_id', 'participant' => 'participant_id'][strtolower($entity)] ?? NULL;
    if ($rowKey && !in_array($rowKey, $return, TRUE)) {
      $return[] = $rowKey;
    }
    $params['return'] = array_values(array_unique($return));
    return $unique;
  }

  /**
   * Copies unique-spelled values onto their plain field names.
   *
   * The unique spelling wins when both are present: it is the entity's own
   * column by construction, which is what the spelling exists to guarantee.
   */
  private function mapUniqueNames(array $record, array $unique): array {
    foreach ($unique as $name => $uniqueName) {
      if (array_key_exists($uniqueName, $record)) {
        $record[$name] = $record[$uniqueName];
      }
    }
    return $record;
  }

  /**
   * Reads which of an entity's read-spec keys differ from the field name.
   */
  private function getUniqueNames(string $entity): array {
    $key = strtolower($entity);
    if (!array_key_exists($key, $this->uniqueNames)) {
      $this->uniqueNames[$key] = [];
      try {
        $result = civicrm_api3($entity, 'getfields', ['action' => 'get']);
        foreach ($result['values'] ?? [] as $uniqueName => $field) {
          $name = (string) ($field['name'] ?? $uniqueName);
          if ($name !== (string) $uniqueName) {
            $this->uniqueNames[$key][$name] = (string) $uniqueName;
          }
        }
      }
      catch (\Throwable) {
        // Without metadata the plain names are sent as given, which is what
        // happened before this translation existed.
      }
    }
    return $this->uniqueNames[$key];
  }

  /**
   * {@inheritdoc}
   */
  public function delete(string $entity, array $params): array {
    $this->initialize();
    $result = civicrm_api3($entity, 'delete', $params);
    $values = $result['values'] ?? [];
    if (is_array($values)) {
      return $values;
    }
    // API3 delete reports a count, not records, so returning it verbatim
    // violates the array contract every caller is typed against. Mirror the
    // API4 delete shape instead, so a caller sees the same thing whichever
    // backend ran.
    $records = [];
    foreach (array_filter((array) ($params['id'] ?? [])) as $id) {
      $records[(int) $id] = ['id' => (int) $id];
    }
    return $records;
  }

  /**
   * {@inheritdoc}
   */
  public function save(string $entity, array $params, string $operation): array {
    $this->initialize();
    // CE has historically validated a numeric current_employer as an
    // Organization ID. Normalize that stable contract before API3's legacy
    // name-based shim interprets a digit-only value as an organization name.
    if (strtolower($entity) === 'contact'
      && array_key_exists('current_employer', $params)
      && (is_int($params['current_employer'])
        || (is_string($params['current_employer']) && (bool) preg_match('/^\d+$/D', $params['current_employer'])))) {
      $employerId = (int) $params['current_employer'];
      if ($employerId < 1 || (!empty($params['employer_id']) && (int) $params['employer_id'] !== $employerId)) {
        throw new \CRM_Core_Exception('Employer name and Employer id Mismatch', 'employer_mismatch', [
          'error_code' => 'employer_mismatch',
          'fields' => ['current_employer', 'employer_id'],
        ]);
      }
      $params['employer_id'] = $employerId;
      unset($params['current_employer']);
    }
    // API3 has no value that clears a multi-value Country or StateProvince
    // custom field: '' stores CiviCRM's list [0], which API3 refuses on the
    // next save, and a list of one empty item it refuses at once. Such a
    // clear is left out, and the field keeps its value, as in 4.0.x.
    foreach ($params as $field => $value) {
      if ($value === '' && CiviEntityFieldMapper::isMultiValuePlaceField((string) $field)) {
        unset($params[$field]);
      }
    }
    return civicrm_api3($entity, 'create', $params);
  }

  /**
   * {@inheritdoc}
   */
  public function getFields(string $entity, string $action = 'create'): array {
    $this->initialize();
    $result = civicrm_api3($entity, 'getfields', ['action' => $action]);
    $fields = $result['values'];
    $isWriteSpec = $action === 'create' || $action === 'update';

    // API3 keys its read spec by legacy prefixed aliases -- activity_subject
    // for subject, contact_source for source -- while naming the field
    // properly inside the entry. Callers use the read spec to build a return
    // list, and the prefixed spelling is neither an API4 field nor a CiviCRM
    // Entity field name, so key it by the real name. The write spec keeps its
    // own keys, because base fields are built from them.
    if (!$isWriteSpec) {
      $byName = [];
      foreach ($fields as $key => $field) {
        $byName[$field['name'] ?? $key] = $field;
      }
      $fields = $byName;
    }

    // CiviCRM Entity has always exposed Contribution.source as
    // contribution_source. Applied after re-keying so the read spec does not
    // reintroduce the API3 spelling.
    if (strtolower($entity) === 'contribution' && isset($fields['source'])) {
      $fields['contribution_source'] = $fields['source'];
      $fields['contribution_source']['name'] = 'contribution_source';
      unset($fields['source']);
    }

    foreach (CiviEntitySchemaManifest::getAliasMap($entity) as $alias => $canonical) {
      $this->pinFieldKey($fields, $canonical, $alias);
    }

    if ($isWriteSpec) {
      // The key IS the public Drupal field name here, so normalise the name to
      // match rather than depending on which API3 version answered.
      foreach ($fields as $key => $field) {
        $fields[$key]['name'] = (string) $key;
      }
    }

    return $fields;
  }

  /**
   * {@inheritdoc}
   */
  public function getOptions(string $entity, string $fieldName): array {
    $this->initialize();
    $result = civicrm_api3($entity, 'getoptions', ['field' => $fieldName]);
    return $result['values'] ?? [];
  }

  /**
   * {@inheritdoc}
   */
  public function getCount(string $entity, array $params = []): int {
    $this->initialize();
    $result = civicrm_api3($entity, 'getcount', $params);
    return is_int($result) ? $result : (int) $result['result'];
  }

  /**
   * {@inheritdoc}
   */
  public function getSingle(string $entity, array $params = []): array {
    $this->initialize();
    $unique = $this->translateReturn($entity, $params);
    try {
      $result = civicrm_api3($entity, 'getsingle', $params);
    }
    catch (\CRM_Core_Exception $exception) {
      if ($this->isNoSingleMatch($exception)) {
        return [];
      }
      throw $exception;
    }
    return $this->addStableAliases($entity, $this->normalizeCaseClients($entity, $this->mapUniqueNames($result, $unique)));
  }

  /**
   * {@inheritdoc}
   */
  public function getValue(string $entity, array $params = []): mixed {
    $this->initialize();
    // API3's getvalue takes one field and reads it back by the spelling it
    // was asked for, so translating the request is enough.
    $this->translateReturn($entity, $params);
    if (is_array($params['return'] ?? NULL)) {
      $params['return'] = reset($params['return']);
    }
    try {
      return civicrm_api3($entity, 'getvalue', $params);
    }
    catch (\CRM_Core_Exception $exception) {
      if ($this->isNoSingleMatch($exception)) {
        return NULL;
      }
      throw $exception;
    }
  }

  /**
   * Whether a getsingle or getvalue failure means "not exactly one record".
   *
   * Every API3 error is thrown by civicrm_api3(), and getsingle reports zero or
   * several matches as one ("Expected one Contact but found 0"). The gateway
   * contract, and the API4 client, return an empty result for that case: a
   * miss is an ordinary outcome, not a failure to log. Every other error -- an
   * unknown field, a permission failure -- still propagates.
   *
   * The `count` key is what API3's generic getsingle attaches to that error and
   * to nothing else; the message match is a fallback for older spellings.
   *
   * @see civicrm_api3_generic_getsingle()
   */
  private function isNoSingleMatch(\CRM_Core_Exception $exception): bool {
    $data = $exception->getErrorData();
    if (is_array($data) && array_key_exists('count', $data)) {
      return TRUE;
    }
    return (bool) preg_match('/^Expected one \S+ but found \d+$/', $exception->getMessage());
  }

  /**
   * {@inheritdoc}
   */
  public function initialize(): void {
    if (!function_exists('civicrm_api3')) {
      $this->civicrm->initialize();
    }
  }

  /**
   * Pins a field to its historical CE metadata key.
   *
   * API3 returns the Activity contact fields under the historical
   * `*_contact_id` keys while naming them `*_id`. CiviCRM Entity builds base
   * fields from the metadata key, so the key is the public Drupal field name
   * and must not follow whichever spelling the installed API3 happens to use.
   * The other spelling remains accepted on read and write through
   * \Drupal\civicrm_entity\Api\CiviEntityFieldMapper; it is deliberately not a
   * second base field.
   */
  private function pinFieldKey(array &$fields, string $canonical, string $alias): void {
    if (!isset($fields[$canonical]) && isset($fields[$alias])) {
      $fields[$canonical] = $fields[$alias];
    }
    unset($fields[$alias]);
    if (isset($fields[$canonical])) {
      $fields[$canonical]['name'] = $canonical;
    }
  }

  /**
   * Adds historical field spellings to API3 records.
   */
  private function addStableAliases(string $entity, array $records): array {
    $aliases = CiviEntitySchemaManifest::getAliasMap($entity);
    if (!$aliases) {
      return $records;
    }
    // Getsingle returns one record rather than a keyed list.
    if ($records && !is_array(reset($records))) {
      return $this->addRecordAliases($records, $aliases);
    }
    foreach ($records as $key => $record) {
      if (is_array($record)) {
        $records[$key] = $this->addRecordAliases($record, $aliases);
      }
    }
    return $records;
  }

  /**
   * Populates both spellings on a single record.
   */
  private function addRecordAliases(array $record, array $aliases): array {
    foreach ($aliases as $alias => $canonical) {
      if (array_key_exists($canonical, $record) && !array_key_exists($alias, $record)) {
        $record[$alias] = $record[$canonical];
      }
      elseif (array_key_exists($alias, $record) && !array_key_exists($canonical, $record)) {
        $record[$canonical] = $record[$alias];
      }
    }
    return $record;
  }

}
