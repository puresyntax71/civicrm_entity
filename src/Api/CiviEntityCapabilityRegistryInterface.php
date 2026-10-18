<?php

namespace Drupal\civicrm_entity\Api;

/**
 * Describes API names and certified operation backends.
 */
interface CiviEntityCapabilityRegistryInterface {

  public const string API3 = 'api3';

  public const string API4 = 'api4';

  public const string UNSUPPORTED = 'unsupported';

  /**
   * Routes each operation to API4 or API3 from the certification matrix.
   */
  public const string MODE_AUTO = 'auto';

  /**
   * Routes every operation through the API3 compatibility client.
   *
   * Deliberately the same string as self::API3. The value is both a configured
   * mode and a backend result, and separating the spellings would only invite
   * a comparison against the wrong one.
   */
  public const string MODE_API3 = self::API3;

  /**
   * Uses API4 on its own terms, with no API3 compatibility.
   *
   * Field names and types come from API4 getFields, routing comes from live
   * API4 discovery, and the frozen schema is not consulted. Changing into or
   * out of this mode changes Drupal base-field identity.
   *
   * New installations are configured with this mode; upgraded sites are not.
   *
   * @see docs/api4-native-mode.md
   */
  public const string MODE_API4_NATIVE = 'api4_native';

  /**
   * The mode a configuration object with no `api_backend` key runs in.
   *
   * Deliberately *not* the value config/install ships, which is
   * `api4_native`. A missing key means an object written before the key
   * existed -- an upgraded site -- and civicrm_entity_update_11001() pins
   * those to `api3`. A fresh install always has the key, so it never reaches
   * this constant. Resolving an absent key to the shipped default instead
   * would move an upgraded site onto a different set of base fields without
   * anyone choosing it, which is the one thing this value exists to prevent.
   *
   * Every place that reads the setting directly must fall back to this and
   * nothing else; it was `auto` until 2026-09-01, which let a lost key change
   * routing.
   */
  public const string MODE_FALLBACK = self::MODE_API3;

  /**
   * Every configured mode `api_backend` accepts.
   */
  public const array MODES = [
    self::MODE_AUTO,
    self::MODE_API3,
    self::MODE_API4_NATIVE,
  ];

  /**
   * Gets the normalized definition for an entity name.
   */
  public function getDefinition(string $entity): array;

  /**
   * The multi-record custom group an entity name stands for, if any.
   *
   * API4 serves each active multi-record custom group as an entity of its own,
   * `Custom_<Group>`. Only that spelling is recognised: the API3 spellings of
   * CustomField, CustomGroup and CustomValue are `custom_field` and so on, and
   * a group named Field must not be mistaken for them.
   *
   * @param string $entity
   *   An entity name, such as `Custom_Awards`.
   *
   * @return array|null
   *   NULL unless the name is `Custom_` and an active multi-record group's
   *   name. Otherwise `id`, `name`, `api4` (`Custom_<name>` as CiviCRM spells
   *   it), `title`, `table_name`, `extends`, `max_multiple`, and `fields`,
   *   which maps each active field's `custom_N` to its name within the group.
   *
   * @see docs/multi-record-phase-2-plan.md
   */
  public function getCustomRecordGroup(string $entity): ?array;

  /**
   * Selects a backend before an operation is executed.
   */
  public function getBackend(string $entity, string $operation): string;

  /**
   * Selects a backend after considering legacy request-only semantics.
   *
   * API4 may implement an entity action while intentionally omitting an API3
   * workflow activated by particular control fields. This method keeps that
   * decision ahead of execution so a write is never retried on another API.
   */
  public function getBackendForRequest(string $entity, string $operation, array $params): string;

  /**
   * Returns the reason a request shape cannot safely use API4, if any.
   */
  public function getApi4RequestFallbackReason(string $entity, string $operation, array $params): ?string;

  /**
   * Checks API4 availability and the certification governing auto routing.
   */
  public function supportsApi4(string $entity, string $operation): bool;

  /**
   * Returns every checked-in entity definition.
   */
  public function getDefinitions(): array;

  /**
   * Checks whether an API4 entity is present in live discovery.
   */
  public function isApi4EntityAvailable(string $entity): bool;

  /**
   * Forgets what live API4 discovery reported.
   *
   * Discovery is memoised per request, which is right for the usual case: the
   * set of API4 entities does not change while a page is being built, and
   * asking CiviCRM again for every field of every entity would be wasteful.
   *
   * It does change when a component or extension is enabled, and that happens
   * within a request -- an administrator toggling CiviCase, an installer, a
   * test building the fixture it needs. Without this the registry keeps
   * answering from the CiviCRM it saw first, and an entity that now exists
   * stays invisible for the rest of the request.
   *
   * Call it after CiviCRM's own caches have been rebuilt, not before.
   */
  public function resetDiscovery(): void;

  /**
   * Checks raw API4 class/action availability, without certification policy.
   */
  public function hasApi4Action(string $entity, string $operation): bool;

  /**
   * Gets API4 entity type flags such as ReadOnlyEntity or EntityBridge.
   */
  public function getApi4EntityTypes(string $entity): array;

  /**
   * Checks whether an entity's component or extension provider is enabled.
   */
  public function isProviderAvailable(string $entity): bool;

  /**
   * Returns the configured backend mode.
   */
  public function getMode(): string;

  /**
   * Whether the configured mode presents API4 field names and types directly.
   *
   * Native mode also refuses to fall back to API3.
   *
   * @see docs/api4-native-mode.md
   */
  public function isApi4Native(): bool;

  /**
   * Whether CiviCRM permission checking is enforced on API4 operations.
   *
   * API3 leaves check_permissions off unless a caller opts in, so enforcing it
   * changes behaviour for anonymous requests, cron, and any user without a
   * linked CiviCRM contact. CiviCRM Entity therefore defaults to off and gates
   * access through its own Drupal access handler, as it always has.
   */
  public function checkPermissions(): bool;

  /**
   * Runs a callback with CiviCRM's permission checks off.
   *
   * For what CiviCRM Entity reads for itself rather than for the user, such as
   * the cache invalidation a write sets off: it must see the same whoever
   * made the write. Nothing read this way may be shown to the user.
   *
   * @param callable $callback
   *   The callback.
   *
   * @return mixed
   *   What the callback returns.
   */
  public function withoutPermissionChecks(callable $callback): mixed;

}
