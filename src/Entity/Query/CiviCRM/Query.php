<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Entity\Query\CiviCRM;

use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\Query\QueryBase;
use Drupal\Core\Entity\Query\QueryInterface;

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
  ) {
    parent::__construct($entity_type, $conjunction, $namespaces);
  }

  /**
   * {@inheritdoc}
   */
  public function execute(): int|array {
    $this->initializePager();
    $params = $this->buildParameters();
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

    if ($this->count) {
      return $this->civicrmApi->getCount($civicrm_entity_name, $params);
    }

    return array_keys($this->civicrmApi->get($civicrm_entity_name, $params));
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

      $operator = $condition['operator'] ?: '=';
      $params[$condition['field']] = match ($operator) {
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
