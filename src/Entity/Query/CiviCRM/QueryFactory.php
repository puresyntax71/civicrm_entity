<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Entity\Query\CiviCRM;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\Component\Transliteration\TransliterationInterface;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Entity\EntityTypeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\Query\QueryAggregateInterface;
use Drupal\Core\Entity\Query\QueryBase;
use Drupal\Core\Entity\Query\QueryException;
use Drupal\Core\Entity\Query\QueryFactoryInterface;
use Drupal\Core\Entity\Query\QueryInterface;
use Drupal\Core\Session\AccountProxyInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Factory class creating entity query objects in CiviCRM.
 *
 * @see \Drupal\civicrm_entity\Entity\Query\CiviCRM\Query
 */
class QueryFactory implements QueryFactoryInterface {

  /**
   * The namespace of this class, the parent class etc.
   *
   * @var string[]
   */
  protected array $namespaces;

  public function __construct(
    protected CiviCrmApiInterface $civicrmApi,
    protected CacheBackendInterface $cache,
    protected EntityTypeManagerInterface $entityTypeManager,
    protected AccountProxyInterface $currentUser,
    protected CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    #[Autowire(service: 'transliteration')]
    protected TransliterationInterface $transliteration,
  ) {
    $this->namespaces = QueryBase::getNamespaces($this);
  }

  /**
   * {@inheritdoc}
   */
  public function get(EntityTypeInterface $entity_type, $conjunction): QueryInterface {
    if ($conjunction === 'OR') {
      throw new QueryException('CiviCRM entity queries do not support OR conditions.');
    }

    $class = QueryBase::getClass($this->namespaces, 'Query');

    return new $class($entity_type, $conjunction, $this->namespaces, $this->civicrmApi, $this->cache, $this->entityTypeManager, $this->currentUser, $this->capabilityRegistry, $this->transliteration);
  }

  /**
   * {@inheritdoc}
   */
  public function getAggregate(EntityTypeInterface $entity_type, $conjunction): QueryAggregateInterface {
    throw new QueryException('CiviCRM entity queries do not support aggregate queries.');
  }

}
