<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel;

use Civi\Api4\Activity;
use Civi\Api4\Contact;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests entity queries on the computed bundle (punch list J19).
 *
 * With civicrm_entity_bundles, an activity's bundle is the machine name of
 * its type's label, and no column holds it. A query naming the bundle reads
 * the type field instead. Before, API4 refused the field and API3 ignored the
 * condition, returning every activity.
 *
 * @see \Drupal\civicrm_entity\Entity\Query\CiviCRM\Query::bundleParameter()
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class BundleQueryTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * Activity IDs by bundle.
   *
   * @var array<string, int[]>
   */
  private array $activities = [];

  /**
   * Every backend mode.
   */
  public static function modeProvider(): array {
    return [
      'api3' => ['api3'],
      'auto' => ['auto'],
      'api4_native' => ['api4_native'],
    ];
  }

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();
    $contactId = (int) Contact::create(FALSE)
      ->setValues(['contact_type' => 'Individual', 'first_name' => 'Busy'])
      ->execute()
      ->first()['id'];
    foreach (['meeting' => 'Meeting', 'phone_call' => 'Phone Call'] as $bundle => $type) {
      foreach ($bundle === 'meeting' ? [1, 2] : [1] as $n) {
        $this->activities[$bundle][] = (int) Activity::create(FALSE)
          ->setValues([
            'activity_type_id:name' => $type,
            'source_contact_id' => $contactId,
            'subject' => "$type $n",
          ])
          ->execute()
          ->first()['id'];
      }
    }
  }

  /**
   * A bundle condition selects the activities of those types.
   */
  #[DataProvider('modeProvider')]
  public function testBundleConditions(string $mode): void {
    $this->switchMode($mode);
    $all = [...$this->activities['meeting'], ...$this->activities['phone_call']];
    $query = function (string|array $bundle, ?string $operator = NULL) use ($all): array {
      $ids = $this->container->get('entity_type.manager')->getStorage('civicrm_activity')->getQuery()
        ->accessCheck(FALSE)
        ->condition('id', $all, 'IN')
        ->condition('bundle', $bundle, $operator)
        ->execute();
      $ids = array_map('intval', array_values($ids));
      sort($ids);
      return $ids;
    };

    $this->assertSame($this->activities['meeting'], $query('meeting'), "= in $mode");
    $this->assertSame($all, $query(['meeting', 'phone_call'], 'IN'), "IN in $mode");
    $this->assertSame($this->activities['phone_call'], $query('meeting', '<>'), "<> in $mode");
    $this->assertSame($this->activities['phone_call'], $query(['meeting'], 'NOT IN'), "NOT IN in $mode");
    $this->assertSame([], $query('no_such_type'), "an unknown bundle in $mode");
    $this->assertSame($all, $query(['no_such_type'], 'NOT IN'), "NOT IN an unknown bundle in $mode");

    $loaded = $this->container->get('entity_type.manager')->getStorage('civicrm_activity')->loadByProperties(['bundle' => 'phone_call']);
    $this->assertSame($this->activities['phone_call'], array_map('intval', array_keys($loaded)), "loadByProperties() in $mode");
  }

  /**
   * Selects a backend mode and forgets what the previous one built.
   */
  private function switchMode(string $mode): void {
    $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
    $this->container->get('cache.default')->deleteAll();
    $this->container->get('cache.civicrm_entity')->deleteAll();
    $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
    $this->container->get('entity_type.manager')->clearCachedDefinitions();
    $this->container->get('entity.memory_cache')->deleteAll();
  }

}
