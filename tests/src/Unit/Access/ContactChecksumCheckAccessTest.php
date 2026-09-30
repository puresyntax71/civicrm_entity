<?php

namespace Drupal\Tests\civicrm_entity\Unit\Access;

use Drupal\civicrm_entity\Access\ContactChecksumCheckAccess;
use Drupal\civicrm_entity\CiviCrmApiInterface;
use Drupal\Core\Cache\Context\CacheContextsManager;
use Drupal\Core\Session\AccountInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\Routing\Route;

/**
 * Tests checksum route access cacheability.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Access\ContactChecksumCheckAccess
 */
#[Group('civicrm_entity')]
class ContactChecksumCheckAccessTest extends TestCase {

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();

    $cache_contexts_manager = $this->createStub(CacheContextsManager::class);
    $cache_contexts_manager->method('assertValidTokens')->willReturn(TRUE);
    $container = new ContainerBuilder();
    $container->set('cache_contexts_manager', $cache_contexts_manager);
    \Drupal::setContainer($container);
  }

  /**
   * {@inheritdoc}
   */
  protected function tearDown(): void {
    \Drupal::unsetContainer();
    parent::tearDown();
  }

  #[DataProvider('accessResultProvider')]
  /**
   * Tests all access results vary by roles and checksum query arguments.
   *
   * @param array $roles
   *   The account roles.
   * @param array $query
   *   The request query arguments.
   * @param bool $checksum_valid
   *   Whether checksum validation succeeds.
   * @param bool $allowed
   *   Whether access should be allowed.
   *
   * @covers ::access
   */
  public function testAccessResultsHaveChecksumCacheContexts(array $roles, array $query, bool $checksum_valid, bool $allowed): void {
    $request_stack = new RequestStack();
    $request_stack->push(new Request($query));
    $checker = new TestableContactChecksumCheckAccess($request_stack, $this->createStub(CiviCrmApiInterface::class));
    $checker->checksumValid = $checksum_valid;
    $checker->setLogger(new NullLogger());
    $account = $this->createStub(AccountInterface::class);
    $account->method('getRoles')->willReturn($roles);
    $route = new Route('/checksum');
    $route->setRequirement('var_options', serialize(['role' => ['editor' => 'editor']]));

    $result = $checker->access($account, $route);

    $this->assertSame($allowed, $result->isAllowed());
    $this->assertSame([
      'user.roles',
      'url.query_args:cid1',
      'url.query_args:cs',
    ], $result->getCacheContexts());
  }

  /**
   * Provides route access scenarios.
   */
  public static function accessResultProvider(): array {
    return [
      'role-authorized' => [['editor'], [], FALSE, TRUE],
      'missing checksum arguments' => [[], [], FALSE, FALSE],
      'valid checksum' => [[], ['cid1' => '1', 'cs' => 'valid'], TRUE, TRUE],
      'invalid checksum' => [[], ['cid1' => '1', 'cs' => 'invalid'], FALSE, FALSE],
    ];
  }

}

/**
 * A checksum access check with controllable validation for unit tests.
 */
class TestableContactChecksumCheckAccess extends ContactChecksumCheckAccess {

  /**
   * Whether checksum validation succeeds.
   */
  public bool $checksumValid = FALSE;

  /**
   * {@inheritdoc}
   */
  public function validateChecksum(int $contactId, string $checksum): bool {
    return $this->checksumValid;
  }

}
