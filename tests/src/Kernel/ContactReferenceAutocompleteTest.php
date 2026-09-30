<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Contact;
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
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ContactReferenceAutocompleteTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Partial matches resolve in every backend mode.
   *
   * The modes are looped inside one test rather than parameterised, because
   * each kernel test installs a complete CiviCRM and the setting is the only
   * thing that has to change between them.
   */
  public function testPartialNameMatchesInEveryBackendMode(): void {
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
   * Runs the selection handler the autocomplete widget uses.
   *
   * @return array<int|string, mixed>
   *   Referenceable entity labels keyed by ID, flattened across bundles.
   */
  private function match(string $input): array {
    $handler = $this->container->get('plugin.manager.entity_reference_selection')
      ->getInstance(['target_type' => 'civicrm_contact', 'handler' => 'default']);
    $labels = [];
    foreach ($handler->getReferenceableEntities($input, 'CONTAINS', 10) as $bundle) {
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
