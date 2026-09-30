<?php

namespace Drupal\civicrm_entity\Access;

use Civi\Api4\Contact;
use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Routing\Access\AccessInterface;
use Drupal\Core\Session\AccountInterface;
use Psr\Log\LoggerAwareInterface;
use Psr\Log\LoggerAwareTrait;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Route;

/**
 * Checks access for displaying views using the ContactChecksum plugin.
 */
class ContactChecksumCheckAccess implements AccessInterface, LoggerAwareInterface {

  use LoggerAwareTrait;

  /**
   * The request stack.
   *
   * @var \Symfony\Component\HttpFoundation\RequestStack
   */
  protected $requestStack;

  /**
   * The CiviCRM API service.
   *
   * @var \Drupal\civicrm_entity\CiviCrmApiInterface
   */
  protected $civicrmApi;

  /**
   * Constructs a ContactChecksumCheckAccess object.
   *
   * @param \Symfony\Component\HttpFoundation\RequestStack $request_stack
   *   The request stack.
   * @param \Drupal\civicrm_entity\CiviCrmApiInterface $civicrm_api
   *   The CiviCRM API bridge.
   */
  public function __construct(RequestStack $request_stack, CiviCrmApiInterface $civicrm_api) {
    $this->requestStack = $request_stack;
    $this->civicrmApi = $civicrm_api;
  }

  /**
   * A custom access check.
   *
   * @param \Drupal\Core\Session\AccountInterface $account
   *   Run access checks for this account.
   * @param \Symfony\Component\Routing\Route $route
   *   The route for which an access check is being done.
   *
   * @return \Drupal\Core\Access\AccessResultInterface
   *   The access result.
   */
  public function access(AccountInterface $account, Route $route) {
    $cache_contexts = [
      'user.roles',
      'url.query_args:cid1',
      'url.query_args:cs',
    ];
    $options = unserialize($route->getRequirement('var_options'));

    $access_by_role = !empty(array_intersect(array_filter($options['role']), $account->getRoles()));
    if ($access_by_role) {
      $this->logger->info('Access by role');
      return AccessResult::allowed()->addCacheContexts($cache_contexts);
    }
    $request = $this->requestStack->getCurrentRequest();

    $cid1 = filter_var($request->query->get('cid1'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
    $checksum = $request->query->get('cs');

    if (empty($cid1) || empty($checksum)) {
      $this->logger->info('No cid1 or cs param');
      return AccessResult::forbidden()->addCacheContexts($cache_contexts);
    }

    return ($this->validateChecksum($cid1, (string) $checksum)
      ? AccessResult::allowed()
      : AccessResult::forbidden())
      ->addCacheContexts($cache_contexts);
  }

  /**
   * Whether a checksum is valid for a contact.
   *
   * Contact.validateChecksum is an API4-only action with no API3 counterpart
   * and no place in the gateway's record contract, so this is the one
   * deliberate direct API4 call outside src/Api/. The route access check and
   * the Views access plugin both come through here rather than each carrying
   * a copy.
   *
   * @see \Drupal\civicrm_entity\Plugin\views\access\ContactChecksum
   */
  public function validateChecksum(int $contactId, string $checksum): bool {
    $this->civicrmApi->civicrmInitialize();
    $results = Contact::validateChecksum(FALSE)
      ->setContactId($contactId)
      ->setChecksum($checksum)
      ->execute();
    return !empty($results[0]['valid']);
  }

}
