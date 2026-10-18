<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Civi\Api4\CustomField;
use Civi\Api4\CustomGroup;
use Civi\Api4\CustomValue;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\Core\Session\AccountInterface;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;
use Psr\Log\AbstractLogger;

/**
 * Tests reads while CiviCRM checks permissions (punch list J11 and J12).
 *
 * With `check_permissions` on, CiviCRM answers each read for the current
 * user. What it answered one user must not reach another through a cache, and
 * what it refuses is no entity, not an error.
 *
 * Each "request" here starts with the static caches emptied, as a new request
 * would; the persistent caches are left as they are.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CheckPermissionsTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * The record type of the multi-record group.
   */
  private const string TYPE = 'civicrm_cv_cetesthonours';

  /**
   * The contact the group's record belongs to.
   */
  private int $contactId;

  /**
   * The group's one record.
   */
  private int $recordId;

  /**
   * The parent's multi-record list of the record's title.
   */
  private string $titleField;

  /**
   * May read contacts and the group's records.
   */
  private AccountInterface $reader;

  /**
   * May read neither.
   */
  private AccountInterface $stranger;

  /**
   * May read contacts, but not the group's records.
   */
  private AccountInterface $contactsOnly;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->config('civicrm_entity.settings')
      ->set('check_permissions', TRUE)
      ->set('api_backend', 'api4_native')
      ->save();

    $groupId = (int) CustomGroup::create(FALSE)
      ->addValue('name', 'CeTestHonours')
      ->addValue('title', 'CE Test Honours')
      ->addValue('extends', 'Individual')
      ->addValue('is_multiple', TRUE)
      ->execute()
      ->first()['id'];
    $this->titleField = 'custom_' . CustomField::create(FALSE)
      ->setValues([
        'custom_group_id' => $groupId,
        'name' => 'title',
        'label' => 'Title',
        'data_type' => 'String',
        'html_type' => 'Text',
      ])
      ->execute()
      ->first()['id'];
    $this->contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Honoured')
      ->addValue('last_name', 'Tester')
      ->execute()
      ->first()['id'];
    $this->recordId = (int) CustomValue::create('CeTestHonours', FALSE)
      ->setValues(['entity_id' => $this->contactId, 'title' => 'Medal'])
      ->execute()
      ->first()['id'];

    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
    $this->reader = $this->createUser(['access CiviCRM', 'view all contacts', 'access all custom data']);
    $this->stranger = $this->createUser([]);
    $this->contactsOnly = $this->createUser(['access CiviCRM', 'view all contacts']);
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * An entity one user loaded is not served to another.
   */
  public function testLoadedEntitiesStayWithTheirUser(): void {
    $this->request($this->reader);
    $contact = $this->storage('civicrm_contact')->load($this->contactId);
    $this->assertNotNull($contact, 'The reader loads the contact.');
    $this->assertSame(['Medal'], array_column($contact->get($this->titleField)->getValue(), 'value'));
    $this->assertNotNull($this->storage(self::TYPE)->load($this->recordId), 'The reader loads the record.');

    $this->request($this->stranger);
    $this->assertNull($this->storage('civicrm_contact')->load($this->contactId), 'CiviCRM shows the stranger no contact.');
    $this->assertNull($this->storage(self::TYPE)->load($this->recordId), 'CiviCRM shows the stranger no record.');

    $this->request($this->contactsOnly);
    $contact = $this->storage('civicrm_contact')->load($this->contactId);
    $this->assertNotNull($contact);
    $this->assertSame([], $contact->get($this->titleField)->getValue(), "A user CiviCRM refuses the group gets none of the reader's values of it.");
  }

  /**
   * What an entity query found for one user is not served to another.
   */
  public function testQueryResultsStayWithTheirUser(): void {
    // Unchecked by Drupal, so CiviCRM alone decides.
    $find = fn(string $name) => array_map('intval', array_values($this->storage('civicrm_contact')->getQuery()
      ->accessCheck(FALSE)
      ->condition('last_name', $name)
      ->execute()));

    $this->request($this->reader);
    $this->assertSame([$this->contactId], $find('Tester'));
    $this->request($this->stranger);
    $this->assertSame([], $find('Tester'), "The stranger gets none of the reader's result.");

    // The other way round, on a query neither has run.
    Contact::update(FALSE)->addWhere('id', '=', $this->contactId)->addValue('last_name', 'Renamed')->execute();
    $this->request($this->stranger);
    $this->assertSame([], $find('Renamed'));
    $this->request($this->reader);
    $this->assertSame([$this->contactId], $find('Renamed'), "The reader is not given the stranger's empty result.");
  }

  /**
   * What is rendered from an entity varies by user while CiviCRM decides.
   */
  public function testRenderedEntitiesVaryByUser(): void {
    $this->request($this->reader);
    $contact = $this->storage('civicrm_contact')->load($this->contactId);
    $this->assertContains('user', $contact->getCacheContexts());

    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();
    $this->assertNotContains('user', $contact->getCacheContexts(), 'Without CiviCRM checking permissions, nothing an entity holds depends on the user.');
  }

  /**
   * A read CiviCRM refuses yields no entity, quietly.
   */
  public function testRefusedReadsYieldNothing(): void {
    $logged = $this->captureWarnings();

    $this->request($this->stranger);
    $storage = $this->storage(self::TYPE);
    $this->assertNull($storage->load($this->recordId));
    $this->assertSame([], $storage->loadMultiple([$this->recordId]));
    $this->assertSame([], $storage->loadMultiple());
    $this->assertSame([], $storage->getQuery()->accessCheck(FALSE)->execute());
    $this->assertSame(0, (int) $storage->getQuery()->accessCheck(FALSE)->count()->execute());

    $this->request($this->contactsOnly);
    $this->assertSame([], $this->storage('civicrm_contact')->load($this->contactId)->get($this->titleField)->getValue());

    $this->assertSame([], $logged->messages, 'A refused read logs nothing at warning or above.');

    // The control: CiviCRM gives the reader the record.
    $this->request($this->reader);
    $this->assertNotNull($this->storage(self::TYPE)->load($this->recordId));
  }

  /**
   * Starts a request as a user: the static caches are emptied.
   */
  private function request(AccountInterface $account): void {
    $this->container->get('entity.memory_cache')->deleteAll();
    $this->setCurrentUser($account);
  }

  /**
   * The storage of an entity type.
   */
  private function storage(string $entity_type_id): object {
    return $this->container->get('entity_type.manager')->getStorage($entity_type_id);
  }

  /**
   * Collects what is logged at warning level or above.
   */
  private function captureWarnings(): object {
    $logger = new class() extends AbstractLogger {

      /**
       * The messages logged.
       *
       * @var string[]
       */
      public array $messages = [];

      /**
       * {@inheritdoc}
       */
      public function log($level, string|\Stringable $message, array $context = []): void {
        if ($level <= RfcLogLevel::WARNING) {
          $this->messages[] = $message . ' ' . ($context['message'] ?? $context['@message'] ?? '');
        }
      }

    };
    $this->container->get('logger.factory')->addLogger($logger);
    return $logger;
  }

}
