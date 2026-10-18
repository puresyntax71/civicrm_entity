<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Entity\Query\CiviCRM;

use Drupal\civicrm_entity\Api\CiviEntityApiException;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\civicrm_entity\CivicrmEntityAccessHandler;
use Drupal\civicrm_entity\SupportedEntities;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryBase;
use Drupal\Core\Entity\Query\QueryException;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountInterface;

/**
 * The CiviCRM entity query class.
 */
class Query extends QueryBase implements QueryInterface {

  public function __construct(
    EntityTypeInterface $entity_type,
    $conjunction,
    array $namespaces,
    protected CiviCrmApiInterface $civicrmApi,
    protected CacheBackendInterface $cache,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountInterface $currentUser,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected TransliterationInterface $transliteration,
  ) {
    parent::__construct($entity_type, $conjunction, $namespaces);
  }

  /**
   * {@inheritdoc}
   *
   * An access-checked query, the default, finds nothing for a user who may
   * not view entities of its type: entity reference selection, autocomplete
   * included, and listings rely on that.
   */
  public function execute(): int|array {
    if ($this->accessCheck && !$this->mayView()) {
      return $this->count ? 0 : [];
    }
    $this->initializePager();
    $params = $this->buildParameters();

    // While CiviCRM checks permissions, its answer is the current user's, and
    // the cache is everyone's.
    if ($this->capabilityRegistry->checkPermissions()) {
      return $this->doExecute($params);
    }

    $cid = $this->buildCacheId($params);

    $cached = $this->cache->get($cid);
    if ($cached !== FALSE) {
      return $cached->data;
    }

    $result = $this->doExecute($params);
    $this->cache->set($cid, $result, CacheBackendInterface::CACHE_PERMANENT, $this->entityType->getListCacheTags());

    return $result;
  }

  /**
   * Runs the query against CiviCRM.
   */
  protected function doExecute(array $params): array|int {
    $civicrm_entity_name = $this->entityType->get('civicrm_entity');

    try {
      if ($this->count) {
        return $this->civicrmApi->getCount($civicrm_entity_name, $params);
      }
      return array_keys($this->civicrmApi->get($civicrm_entity_name, $params));
    }
    catch (CiviEntityApiException $exception) {
      // CiviCRM, checking permissions, refused the user: nothing they may see.
      if ($exception->isUnauthorized()) {
        return $this->count ? 0 : [];
      }
      throw $exception;
    }
  }

  /**
   * Whether the current user may view entities of this type.
   *
   * A type whose access handler is not CiviCRM Entity's own is left to its
   * administrative permission: the query cannot ask a handler it does not
   * know about every entity.
   *
   * @see \Drupal\civicrm_entity\CivicrmEntityAccessHandler::typeAccess()
   */
  protected function mayView(): bool {
    $handler = $this->entityTypeManager->getAccessControlHandler($this->entityTypeId);
    if ($handler instanceof CivicrmEntityAccessHandler) {
      return $handler->typeAccess('view', $this->currentUser)->isAllowed();
    }
    $admin = $this->entityType->getAdminPermission();
    return $admin && $this->currentUser->hasPermission($admin);
  }

  /**
   * Translates the query conditions, sort and range into API parameters.
   */
  protected function buildParameters(): array {
    $params = [];

    foreach ($this->condition->conditions() as $condition) {
      // Conditions on configurable fields cannot be expressed in the CiviCRM
      // API, so make the whole query match nothing.
      // @see \Drupal\field_ui\Form\FieldStorageConfigEditForm::validateCardinality()
      if (str_starts_with($condition['field'], 'field_')) {
        return ['id' => '-1'];
      }

      $field = static::apiField($condition['field']);
      $operator = $condition['operator'] ?: '=';
      if ($field === $this->entityType->getKey('bundle') && $this->entityType->get('civicrm_bundle_property')) {
        $bundle = $this->bundleParameter($operator, (array) $condition['value']);
        // Only bundles the type does not have were asked for.
        if ($bundle === NULL) {
          return ['id' => '-1'];
        }
        if ($bundle) {
          $params[$this->entityType->get('civicrm_bundle_property')] = $bundle;
        }
        continue;
      }
      $params[$field] = match ($operator) {
        '=' => $condition['value'],
        'CONTAINS' => ['LIKE' => '%' . $condition['value'] . '%'],
        default => [$operator => $condition['value']],
      };
    }

    if (!$this->count) {
      $sort = [];
      foreach ($this->sort as $item) {
        $sort[] = $item['field'] . ' ' . $item['direction'];
      }
      $params['options']['sort'] = implode(',', $sort);
    }

    if ($this->range) {
      $params['options']['limit'] = $this->range['length'];
      $params['options']['offset'] = $this->range['start'];
    }

    return $params;
  }

  /**
   * The API field a condition's field names.
   *
   * A condition on a reference may name the referenced entity's ID the
   * entity query way: `entity_id.target_id`, `entity_id.entity`, or
   * `entity_id.entity:civicrm_contact`. Search API asks so to find the items
   * that index a changed entity. CiviCRM keeps that ID in the field itself.
   *
   * @see \Drupal\search_api\Plugin\search_api\datasource\ContentEntity::getAffectedItemsForEntityChange()
   */
  protected static function apiField(string $field): string {
    return preg_replace('/\.(?:target_id|entity(?::\w+)?)$/', '', $field);
  }

  /**
   * A condition on the bundle, as one on the CiviCRM field it comes from.
   *
   * With civicrm_entity_bundles, an event's or an activity's bundle is
   * computed: the machine name of its type's label. Core asks for bundles,
   * for example for an entity reference limited to some, and so does Search
   * API for a datasource limited to some (punch list J19).
   *
   * @param string $operator
   *   The condition's operator.
   * @param string[] $bundles
   *   The bundles' machine names.
   *
   * @return array|null
   *   The API parameter for the type field: empty when the condition holds
   *   for every entity, NULL when it holds for none.
   *
   * @see \Drupal\civicrm_entity_bundles\Plugin\Field\BundleFieldItemList
   */
  protected function bundleParameter(string $operator, array $bundles): ?array {
    $negated = match (strtoupper($operator)) {
      '=', 'IN' => FALSE,
      '<>', '!=', 'NOT IN' => TRUE,
      default => throw new QueryException(sprintf('CiviCRM entity queries do not support the %s operator on the bundle.', $operator)),
    };
    $options = $this->civicrmApi->getOptions($this->entityType->get('civicrm_entity'), $this->entityType->get('civicrm_bundle_property'));
    $keys = [];
    foreach ($options as $key => $label) {
      if (in_array(SupportedEntities::optionToMachineName($label, $this->transliteration), $bundles, TRUE)) {
        $keys[] = $key;
      }
    }
    if (!$keys) {
      return $negated ? [] : NULL;
    }
    return [$negated ? 'NOT IN' : 'IN' => $keys];
  }

  /**
   * Builds the cache ID for a set of API parameters.
   */
  protected function buildCacheId(array $params): string {
    return sprintf(
      'civicrm_entity:query:%s:%s:%s',
      $this->entityTypeId,
      $this->count ? 'count' : 'ids',
      hash('xxh128', serialize($params)),
    );
  }

}
