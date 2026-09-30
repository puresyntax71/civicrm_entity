<?php

namespace Drupal\civicrm_entity\Plugin\views\access;

use Drupal\civicrm_entity\Access\ContactChecksumCheckAccess;
use Drupal\Core\Cache\CacheableDependencyInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\user\Plugin\views\access\Role;
use Drupal\views\Attribute\ViewsAccess;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\Routing\Route;

/**
 * Access plugin that provides role-based access control.
 */
#[ViewsAccess(
  id: 'civicrm_entity_contact_checksum',
  title: new TranslatableMarkup('CiviCRM Entity: Contact Checksum'),
  help: new TranslatableMarkup('Access will be granted if the contact checksum validates against contact cid1'),
)]
class ContactChecksum extends Role implements CacheableDependencyInterface {

  /**
   * The checksum access check the route requirement also uses.
   *
   * @var \Drupal\civicrm_entity\Access\ContactChecksumCheckAccess
   */
  protected ContactChecksumCheckAccess $checksumAccess;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition): static {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->requestStack = $container->get('request_stack');
    $instance->checksumAccess = $container->get('civicrm_entity.contact_checksum_access_checker');

    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  public function access(AccountInterface $account): bool {
    // Check if logged in and has access.
    $logged_in_access = parent::access($account);

    if ($logged_in_access) {
      return TRUE;
    }
    $request = $this->requestStack->getCurrentRequest();
    $cid1 = filter_var($request->query->get('cid1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $checksum = (string) $request->query->get('cs');
    if (empty($cid1) || $checksum === '') {
      return FALSE;
    }
    // One implementation, shared with the route access check.
    return $this->checksumAccess->validateChecksum($cid1, $checksum);
  }

  /**
   * {@inheritdoc}
   */
  public function alterRouteDefinition(Route $route) {
    $route->setRequirement('_civicrm_entity_checksum_access_check', 'TRUE');
    $route->setRequirement('var_options', serialize($this->options));
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheMaxAge(): int {
    // Ideally we would expire based on the age of the checksum
    // however this might not work for anon users. So no caching.
    // https://www.drupal.org/docs/drupal-apis/cache-api/cache-max-age
    return 0;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheContexts(): array {
    $contexts = parent::getCacheContexts();
    $contexts[] = 'url.query_args:cid1';
    $contexts[] = 'url.query_args:cs';
    return $contexts;
  }

  /**
   * {@inheritdoc}
   */
  public function getCacheTags(): array {
    return [];
  }

}
