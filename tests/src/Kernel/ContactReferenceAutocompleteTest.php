<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\Tests\user\Traits\UserCreationTrait;
use PHPUnit\Framework\Attributes\Group;

/**
 * Contact autocomplete must offer partial matches on every backend.
 *
 * CivicrmContactSelection forced every match to `=`, because API3 treated
 * `display_name = 'foo'` as a wildcard search. API4 does not -- `=` is exact --
 * so on API4 the autocomplete silently offered nothing and the widget rejected
 * anything but a contact's exact full name. It affected every entity reference
 * to a contact, not only the ContactReference custom fields where it was
 * noticed.
 *
 * It must also offer contacts only to whoever may view them (punch list J8):
 * the autocomplete route checks nothing but its selection key, which any form
 * with the widget hands out.
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ContactReferenceAutocompleteTest extends CivicrmEntityTestBase {

  use UserCreationTrait;

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    // User 1 is special; take it so no test account is.
    $this->createUser([], 'placeholder');
  }

  /**
   * Partial matches resolve in every backend mode.
   *
   * The modes are looped inside one test rather than parameterised, because
   * each kernel test installs a complete CiviCRM and the setting is the only
   * thing that has to change between them.
   */
  public function testPartialNameMatchesInEveryBackendMode(): void {
    $this->setCurrentUser($this->createUser(['view all contacts']));
    $wanted = $this->createContact('Zebediah', 'Quixotic');
    $other = $this->createContact('Ordinary', 'Person');

    foreach (['api3', 'auto', 'api4_native'] as $mode) {
      $this->setMode($mode);
      $labels = $this->match('Quixot');

      $this->assertArrayHasKey($wanted, $labels, 'A partial surname must match in ' . $mode);
      $this->assertArrayNotHasKey($other, $labels, 'An unrelated contact must not match in ' . $mode);

      // The exact full name has always worked, including with the `=` this
      // replaces, so it is the control: a regression here would mean the fix
      // broke what it was meant to preserve.
      $this->assertArrayHasKey(
        $wanted,
        $this->match('Zebediah Quixotic'),
        'An exact display name must still match in ' . $mode,
      );
    }
  }

  /**
   * Only a user who may view contacts finds them, or may reference them.
   *
   * The selection handler is the autocomplete's and the reference validator's
   * alike. Both run an access-checked entity query, which CiviCRM Entity's
   * query now honours with the type's view access.
   */
  public function testOnlyWhoMayViewContactsFindsThem(): void {
    $wanted = $this->createContact('Zebediah', 'Quixotic');
    $accounts = [
      'anonymous' => [new AnonymousUserSession(), FALSE],
      'no permission' => [$this->createUser([]), FALSE],
      // Entity access to view a contact asks for "view all contacts" alone.
      'edit all contacts only' => [$this->createUser(['edit all contacts']), FALSE],
      'view all contacts' => [$this->createUser(['view all contacts']), TRUE],
      'administer civicrm entity' => [$this->createUser(['administer civicrm entity']), TRUE],
    ];

    foreach (['api3', 'api4_native'] as $mode) {
      $this->setMode($mode);
      foreach ($accounts as $label => [$account, $may_view]) {
        $this->setCurrentUser($account);
        $this->assertSame($may_view, array_key_exists($wanted, $this->match('Quixot')), "Autocomplete for $label in $mode");
        $this->assertSame($may_view ? [$wanted] : [], array_values(array_map('intval', $this->handler()->validateReferenceableEntities([$wanted]))), "Reference validation for $label in $mode");
        $this->assertSame($may_view, $this->countContacts(TRUE) > 0, "Access-checked query for $label in $mode");
        $this->assertGreaterThan(0, $this->countContacts(FALSE), "A query that skips access finds the contacts for $label in $mode");
      }
    }
  }

  /**
   * Counts the contacts an entity query finds.
   */
  private function countContacts(bool $access_check): int {
    return (int) $this->container->get('entity_type.manager')->getStorage('civicrm_contact')->getQuery()
      ->accessCheck($access_check)
      ->count()
      ->execute();
  }

  /**
   * The selection handler a contact reference field uses.
   */
  private function handler(): object {
    return $this->container->get('plugin.manager.entity_reference_selection')
      ->getInstance(['target_type' => 'civicrm_contact', 'handler' => 'default']);
  }

  /**
   * Runs the selection handler the autocomplete widget uses.
   *
   * @return array<int|string, mixed>
   *   Referenceable entity labels keyed by ID, flattened across bundles.
   */
  private function match(string $input): array {
    $labels = [];
    foreach ($this->handler()->getReferenceableEntities($input, 'CONTAINS', 10) as $bundle) {
      $labels += $bundle;
    }
    return $labels;
  }

  /**
   * Points the module at one backend and drops everything keyed on it.
   */
  private function setMode(string $mode): void {
    $this->config('civicrm_entity.settings')
      ->set('api_backend', $mode)
      // So this is about name matching rather than about whether the test user
      // has a linked CiviCRM contact.
      ->set('check_permissions', FALSE)
      ->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
  }

  /**
   * Creates a contact directly through API4.
   */
  private function createContact(string $first, string $last): int {
    return (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', $first)
      ->addValue('last_name', $last)
      ->execute()
      ->first()['id'];
  }

}
