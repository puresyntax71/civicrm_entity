<?php

namespace Drupal\civicrm_entity\Api;

use Civi\Api4\Utils\CoreUtil;
use Civi\Api4\Entity;
use Drupal\civicrm\Civicrm;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\State\StateInterface;

/**
 * Checked-in API3/API4 compatibility and operation registry.
 */
class CiviEntityCapabilityRegistry implements CiviEntityCapabilityRegistryInterface {

  /**
   * Non-entity-type names used by the legacy public API service.
   */
  private const array AUXILIARY_MAP = [
    'custom_value' => NULL,
    'domain' => 'Domain',
    'uf_match' => 'UFMatch',
  ];

  /**
   * API name map for all entity types exposed by CiviCRM Entity.
   */
  private const array ENTITY_MAP = [
    'action_schedule' => 'ActionSchedule',
    'activity' => 'Activity',
    'address' => 'Address',
    'campaign' => 'Campaign',
    'case' => 'Case',
    'case_type' => 'CaseType',
    'contact' => 'Contact',
    'contribution' => 'Contribution',
    'contribution_recur' => 'ContributionRecur',
    'contribution_page' => 'ContributionPage',
    'country' => 'Country',
    'email' => 'Email',
    'entity_tag' => 'EntityTag',
    'entity_financial_trxn' => 'EntityFinancialTrxn',
    'financial_account' => 'FinancialAccount',
    'financial_trxn' => 'FinancialTrxn',
    'financial_type' => 'FinancialType',
    'event' => 'Event',
    'group' => 'Group',
    'group_contact' => 'GroupContact',
    'grant' => 'Grant',
    'im' => 'IM',
    'line_item' => 'LineItem',
    'loc_block' => 'LocBlock',
    'membership' => 'Membership',
    'membership_payment' => NULL,
    'membership_type' => 'MembershipType',
    'note' => 'Note',
    'participant' => 'Participant',
    'participant_status_type' => 'ParticipantStatusType',
    'participant_payment' => NULL,
    'payment_processor' => 'PaymentProcessor',
    'payment_processor_type' => 'PaymentProcessorType',
    'phone' => 'Phone',
    'pledge' => 'Pledge',
    'pledge_payment' => 'PledgePayment',
    'price_set' => 'PriceSet',
    'price_field' => 'PriceField',
    'price_field_value' => 'PriceFieldValue',
    'recurring_entity' => NULL,
    'relationship' => 'Relationship',
    'relationship_type' => 'RelationshipType',
    'survey' => 'Survey',
    'state_province' => 'StateProvince',
    'tag' => 'Tag',
    'custom_field' => 'CustomField',
    'custom_group' => 'CustomGroup',
    'website' => 'Website',
    'mailing' => 'Mailing',
    'mailing_job' => 'MailingJob',
    'option_value' => 'OptionValue',
    'contribution_soft' => 'ContributionSoft',
    'pcp' => 'PCP',
  ];

  private const array API4_READ_ONLY = [
    'entity_financial_trxn',
    'financial_trxn',
    'line_item',
    'mailing_job',
  ];

  /**
   * Actions whose public API4 action is not API3-semantically equivalent.
   *
   * These are deliberately operation-specific. The entities still use API4
   * for every other action. Most of the delete exceptions invoke legacy Core
   * domain cleanup which the generic DAODeleteAction does not perform.
   */
  private const array API3_OPERATIONS = [
    'activity' => ['delete'],
    'entity_tag' => ['create', 'update', 'delete'],
    'group' => ['delete'],
    'participant' => ['delete'],
    'participant_status_type' => ['delete'],
    'payment_processor_type' => ['delete'],
    'pledge' => ['delete'],
  ];

  /**
   * API3 workflows which Core API4 deliberately does not perform.
   *
   * These keys are evaluated only for create/update requests. They do not
   * prevent ordinary Drupal entity writes for the same entity from using
   * API4. Values are documented here so the compatibility boundary is
   * checked-in and auditable rather than inferred from a failed write.
   */
  private const array API3_REQUEST_FIELDS = [
    'mailing' => [
      'groups',
      'mailings',
      'group_id',
      'search_id',
    ],
    'membership' => [
      'line_item',
      'contribution_id',
      'skipLineItem',
      'total_amount',
      'fee_amount',
      'financial_type_id',
    ],
    'loc_block' => [
      'address',
      'address_2',
      'email',
      'email_2',
      'phone',
      'phone_2',
      'im',
      'im_2',
    ],
  ];

  /**
   * Live API4 entity metadata keyed by API4 entity name.
   */
  private ?array $availableApi4Entities = NULL;

  /**
   * Definitions resolved for entity names outside the checked-in maps.
   */
  private array $discoveredDefinitions = [];

  /**
   * How many calls to withoutPermissionChecks() are under way.
   */
  private int $uncheckedDepth = 0;

  public function __construct(
    protected Civicrm $civicrm,
    protected ConfigFactoryInterface $configFactory,
    protected StateInterface $state,
  ) {
  }

  /**
   * {@inheritdoc}
   */
  public function getDefinition(string $entity): array {
    // Before the name is normalized: `Custom_Field` would otherwise compact to
    // `customfield` and resolve to CustomField.
    if ($group = $this->getCustomRecordGroup($entity)) {
      // A record of a multi-record custom group exists only in API4, so the
      // API4 name serves as the stable name too. Not discovered: its writes
      // are API4's CustomValue actions, which have no API3 alternative to
      // certify against.
      return [
        'api3' => $group['api4'],
        'api4' => $group['api4'],
        'api4_read_only' => FALSE,
        'provider' => NULL,
        'discovered' => FALSE,
        'custom_record' => $group['name'],
      ];
    }
    $api3 = $this->normalizeEntityName($entity);
    if (!array_key_exists($api3, self::ENTITY_MAP) && !array_key_exists($api3, self::AUXILIARY_MAP)) {
      return $this->getDiscoveredDefinition($entity, $api3);
    }
    return [
      'api3' => $api3,
      'api4' => array_key_exists($api3, self::ENTITY_MAP) ? self::ENTITY_MAP[$api3] : self::AUXILIARY_MAP[$api3],
      'api4_read_only' => in_array($api3, self::API4_READ_ONLY, TRUE),
      'provider' => match ($api3) {
        'grant' => 'civigrant',
        'campaign', 'survey' => 'CiviCampaign',
        'pledge', 'pledge_payment' => 'CiviPledge',
        'case', 'case_type' => 'CiviCase',
        default => NULL,
      },
      'discovered' => FALSE,
    ];
  }

  /**
   * {@inheritdoc}
   *
   * Deliberately not memoised, for the reason
   * CiviEntityFieldMapper::getCustomFieldMetadataMultiple() gives: a field
   * added to a group during the request must reach the record names that
   * follow. CiviCRM caches the groups itself and clears them when a group or
   * field changes, and only a `Custom_` name gets this far.
   */
  public function getCustomRecordGroup(string $entity): ?array {
    if (!str_starts_with($entity, 'Custom_') || strlen($entity) === strlen('Custom_')) {
      return NULL;
    }
    $name = substr($entity, strlen('Custom_'));
    $this->civicrm->initialize();
    try {
      $groups = \CRM_Core_BAO_CustomGroup::getAll();
    }
    catch (\Throwable) {
      return NULL;
    }
    foreach ($groups as $group) {
      // Names are unique without regard to case (`UI_name`).
      if (empty($group['is_multiple']) || empty($group['is_active']) || strcasecmp((string) $group['name'], $name) !== 0) {
        continue;
      }
      $fields = [];
      foreach ($group['fields'] ?? [] as $field) {
        if (!empty($field['is_active'])) {
          $fields['custom_' . $field['id']] = $field['name'];
        }
      }
      return [
        'id' => (int) $group['id'],
        'name' => $group['name'],
        'api4' => 'Custom_' . $group['name'],
        'title' => $group['title'] ?? $group['name'],
        'table_name' => $group['table_name'] ?? NULL,
        'extends' => $group['extends'] ?? NULL,
        // CiviCRM reads an empty or zero limit as no limit.
        'max_multiple' => !empty($group['max_multiple']) ? (int) $group['max_multiple'] : NULL,
        'fields' => $fields,
      ];
    }
    return NULL;
  }

  /**
   * Resolves an entity name which is not in the checked-in capability maps.
   *
   * `civicrm_entity.api` is a public service and has always accepted any
   * CiviCRM entity, so an unknown name must keep working rather than throw.
   * The entity is routed to API4 when Core actually exposes it and to API3
   * otherwise. Because no capability entry certifies its write semantics,
   * only reads are certified for API4; writes fall back to API3 in `auto`.
   * `api4_native` uses live action discovery without certification, so a
   * discovered entity writes through API4 there like any other.
   */
  private function getDiscoveredDefinition(string $entity, string $api3): array {
    if (isset($this->discoveredDefinitions[$api3])) {
      return $this->discoveredDefinitions[$api3];
    }
    $api4 = $this->resolveApi4Name($entity, $api3);
    return $this->discoveredDefinitions[$api3] = [
      'api3' => $api3,
      'api4' => $api4,
      'api4_read_only' => FALSE,
      'provider' => NULL,
      'discovered' => TRUE,
    ];
  }

  /**
   * Finds the public API4 name for an undeclared entity, if Core exposes one.
   */
  private function resolveApi4Name(string $entity, string $api3): ?string {
    $candidates = [
      preg_replace('/^civicrm_/', '', $entity),
      str_replace(' ', '', ucwords(str_replace('_', ' ', $api3))),
    ];
    foreach (array_unique(array_filter($candidates)) as $candidate) {
      if ($this->isApi4EntityAvailable($candidate)) {
        return $candidate;
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function getBackend(string $entity, string $operation): string {
    $mode = $this->getMode();
    if ($mode === self::MODE_API3) {
      return self::API3;
    }
    $definition = $this->getDefinition($entity);
    $forcedApi3 = $this->state->get(
      'civicrm_entity.api4_forced_api3_entities',
      [],
    );
    // Upgrade drift pins an entity to API3 rather than applying a destructive
    // schema update. This compatibility mechanism does not apply to native
    // mode, which has no API3 and presents API4 metadata directly.
    if ($mode === self::MODE_AUTO
      && in_array($definition['api3'], $forcedApi3, TRUE)) {
      return self::API3;
    }
    if ($this->supportsApi4($entity, $operation)) {
      return self::API4;
    }
    return $this->isApi4Native() ? self::UNSUPPORTED : self::API3;
  }

  /**
   * {@inheritdoc}
   */
  public function getBackendForRequest(string $entity, string $operation, array $params): string {
    $backend = $this->getBackend($entity, $operation);
    if ($backend !== self::API4 || $this->getApi4RequestFallbackReason($entity, $operation, $params) === NULL) {
      return $backend;
    }
    return self::API3;
  }

  /**
   * {@inheritdoc}
   */
  public function getApi4RequestFallbackReason(string $entity, string $operation, array $params): ?string {
    // Every reason below names an API3 workflow API4 does not reproduce, so
    // each one is an argument for routing to API3. `api4_native` has no API3
    // to route to and does not promise API3 semantics, so the request shape
    // is irrelevant there: the operation runs on API4 or not at all.
    if ($this->isApi4Native()) {
      return NULL;
    }
    $api3 = $this->getDefinition($entity)['api3'];
    if (!in_array($operation, ['get', 'count', 'single', 'value', 'create', 'update', 'delete'], TRUE)) {
      return NULL;
    }

    if (in_array($operation, ['get', 'count', 'single', 'value'], TRUE)) {
      if ($api3 === 'membership'
        && (array_key_exists('active_only', $params)
          || isset($params['filters']['is_current']))) {
        return 'Membership active_only is an API3 relationship-aware query workflow.';
      }
      if ($api3 === 'relationship'
        && array_intersect(['contact_id', 'membership_type_id', 'status_id'], array_keys($params))) {
        return 'Relationship contact/status pseudo-filters use API3 orientation and status semantics.';
      }
      if ($api3 === 'loc_block' && $this->requestsNestedLocBlockRecords($params)) {
        return 'LocBlock nested return records use the API3 reverse-chaining response shape.';
      }
      if ($api3 === 'case'
        && array_intersect(['activity_id', 'tag_id'], array_keys($params))) {
        return 'Case activity/tag pseudo-filters use the API3 case search workflow.';
      }
      return NULL;
    }

    if ($operation === 'delete' && $api3 === 'contact' && !empty($params['restore'])) {
      return 'Contact restore is an API3 workflow, not an API4 delete action.';
    }
    if ($operation === 'delete'
      && $api3 === 'group_contact'
      && (array_key_exists('status', $params) || array_key_exists('skip_undelete', $params))) {
      return 'GroupContact status and skip_undelete controls use the legacy API3 subscription workflow.';
    }
    if ($operation === 'delete'
      && $api3 === 'membership'
      && array_key_exists('preserve_contribution', $params)) {
      return 'Membership preserve_contribution is an API3-only deletion control.';
    }
    if (in_array($operation, ['create', 'update'], TRUE)) {
      foreach (self::API3_REQUEST_FIELDS[$api3] ?? [] as $field) {
        if (array_key_exists($field, $params)) {
          return sprintf('%s.%s uses the API3-only "%s" workflow input.', $api3, $operation, $field);
        }
      }
      if ($api3 === 'mailing'
        && !empty($params['scheduled_date'])
        && $params['scheduled_date'] !== 'null') {
        return 'Mailing scheduled_date invokes API3 submit, recipient, and queue creation behavior.';
      }
      if ($api3 === 'participant'
        && $operation === 'create'
        && !empty($params['fee_level'])
        && empty($params['price_set_id'])) {
        return 'Participant fee_level invokes API3 legacy line-item creation.';
      }
      if ($api3 === 'custom_field'
        && $operation === 'update'
        && array_key_exists('option_values', $params)) {
        return 'CustomField option_values update uses API3 legacy option-array processing.';
      }
      if (in_array($api3, ['entity_tag', 'group_contact'], TRUE)
        && $this->isLegacyBulkBridgeRequest($params)) {
        return sprintf('%s uses API3 bulk bridge input.', $api3);
      }
    }
    return NULL;
  }

  /**
   * {@inheritdoc}
   */
  public function supportsApi4(string $entity, string $operation): bool {
    $definition = $this->getDefinition($entity);
    $api3 = $definition['api3'];
    $api4 = $definition['api4'];
    // A record definition exists only while its group is active, which is
    // exactly when API4 serves it. Asked live, so a group created during the
    // request is not hidden by the discovery cached at its start.
    $available = !empty($definition['custom_record']) || ($api4 && $this->isApi4EntityAvailable($api4));
    if (!$available) {
      return FALSE;
    }

    if (in_array($operation, ['get', 'count', 'single', 'value', 'fields', 'options'], TRUE)) {
      return TRUE;
    }
    if (!in_array($operation, ['create', 'update', 'delete'], TRUE)) {
      return FALSE;
    }

    // The three vetoes below are certification policy: they express which API4
    // writes CiviCRM Entity has checked are equivalent to their API3
    // counterparts. `api4_native` does not promise that equivalence, so the
    // only question left is whether CiviCRM exposes the action at all.
    if ($this->isApi4Native()) {
      return $this->hasApi4Action($api4, $operation);
    }

    if (!empty($definition['discovered'])) {
      // No checked-in entry certifies this entity's write semantics.
      return FALSE;
    }
    if (in_array($api3, self::API4_READ_ONLY, TRUE)) {
      return FALSE;
    }
    if (in_array($operation, self::API3_OPERATIONS[$api3] ?? [], TRUE)) {
      return FALSE;
    }
    return $this->hasApi4Action($api4, $operation);
  }

  /**
   * Detects API3 LocBlock requests which ask for nested location records.
   */
  private function requestsNestedLocBlockRecords(array $params): bool {
    if (!array_key_exists('return', $params)) {
      return FALSE;
    }
    if (is_array($params['return'])) {
      $return = array_is_list($params['return'])
        ? $params['return']
        : array_keys(array_filter($params['return']));
    }
    else {
      $return = preg_split('/\s*,\s*/', (string) $params['return']);
    }
    return (bool) array_intersect(
      ['all', 'address', 'address_2', 'email', 'email_2', 'phone', 'phone_2', 'im', 'im_2'],
      $return,
    );
  }

  /**
   * Detects array and suffixed inputs supported by legacy bridge APIs.
   */
  private function isLegacyBulkBridgeRequest(array $params): bool {
    foreach ($params as $field => $value) {
      if (is_array($value) && in_array($field, ['contact_id', 'entity_id', 'group_id', 'tag_id'], TRUE)) {
        return TRUE;
      }
      if (preg_match('/^(contact_id|entity_id|group_id|tag_id)\.\d+$/D', (string) $field)) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * {@inheritdoc}
   */
  public function getDefinitions(): array {
    $definitions = [];
    foreach (array_keys(self::ENTITY_MAP) as $entity) {
      $definitions[$entity] = $this->getDefinition($entity);
    }
    return $definitions;
  }

  /**
   * {@inheritdoc}
   */
  public function resetDiscovery(): void {
    $this->availableApi4Entities = NULL;
    // Definitions resolved for undeclared names are derived from discovery, so
    // they are just as stale.
    $this->discoveredDefinitions = [];
  }

  /**
   * {@inheritdoc}
   */
  public function getMode(): string {
    $mode = $this->configFactory->get('civicrm_entity.settings')->get('api_backend') ?: self::MODE_FALLBACK;
    return in_array($mode, self::MODES, TRUE) ? $mode : self::MODE_FALLBACK;
  }

  /**
   * {@inheritdoc}
   */
  public function isApi4Native(): bool {
    return $this->getMode() === self::MODE_API4_NATIVE;
  }

  /**
   * {@inheritdoc}
   */
  public function checkPermissions(): bool {
    return $this->uncheckedDepth === 0 && $this->configFactory
      ->get('civicrm_entity.settings')
      ->get('check_permissions');
  }

  /**
   * {@inheritdoc}
   */
  public function withoutPermissionChecks(callable $callback): mixed {
    $this->uncheckedDepth++;
    try {
      return $callback();
    }
    finally {
      $this->uncheckedDepth--;
    }
  }

  /**
   * Normalizes Drupal, API3, and API4 entity names to API3 snake case.
   */
  private function normalizeEntityName(string $entity): string {
    $candidate = strtolower(preg_replace('/^civicrm_/', '', $entity));
    if (array_key_exists($candidate, self::ENTITY_MAP)) {
      return $candidate;
    }
    $compact = preg_replace('/[^a-z0-9]/', '', $candidate);
    foreach (self::ENTITY_MAP as $api3 => $api4) {
      if ($compact === preg_replace('/[^a-z0-9]/', '', strtolower($api3)) || ($api4 && $compact === strtolower($api4))) {
        return $api3;
      }
    }
    foreach (self::AUXILIARY_MAP as $api3 => $api4) {
      if ($compact === preg_replace('/[^a-z0-9]/', '', strtolower($api3)) || ($api4 && $compact === strtolower($api4))) {
        return $api3;
      }
    }
    return $candidate;
  }

  /**
   * Checks live API4 entity discovery, not merely PHP class availability.
   */
  public function isApi4EntityAvailable(string $entity): bool {
    if ($this->availableApi4Entities === NULL) {
      $this->civicrm->initialize();
      $this->availableApi4Entities = [];
      try {
        foreach (Entity::get(FALSE)->addSelect('name', 'type')->execute() as $item) {
          $this->availableApi4Entities[$item['name']] = $item;
        }
      }
      catch (\Throwable) {
        // A failed discovery means API4 is unavailable for this request.
      }
    }
    return isset($this->availableApi4Entities[$entity]);
  }

  /**
   * {@inheritdoc}
   */
  public function getApi4EntityTypes(string $entity): array {
    $this->isApi4EntityAvailable($entity);
    return $this->availableApi4Entities[$entity]['type'] ?? [];
  }

  /**
   * {@inheritdoc}
   */
  public function isProviderAvailable(string $entity): bool {
    $provider = $this->getDefinition($entity)['provider'];
    if ($provider === NULL) {
      return TRUE;
    }
    $this->civicrm->initialize();
    if ($provider === 'civigrant') {
      try {
        return \CRM_Extension_System::singleton()->getManager()->getStatus($provider) === \CRM_Extension_Manager::STATUS_INSTALLED;
      }
      catch (\Throwable) {
        return FALSE;
      }
    }
    return in_array($provider, \Civi::settings()->get('enable_components') ?: [], TRUE);
  }

  /**
   * Checks whether the public API4 class exposes an action.
   */
  public function hasApi4Action(string $entity, string $operation): bool {
    try {
      $class = CoreUtil::getApiClass($entity);
      return $class && method_exists($class, $operation);
    }
    catch (\Throwable) {
      return FALSE;
    }
  }

}
