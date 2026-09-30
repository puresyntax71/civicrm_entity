<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Kernel\Api;

use Civi\Api4\CaseType;
use Civi\Api4\CiviCase;
use Civi\Api4\Contact;
use Drupal\Tests\civicrm_entity\Kernel\CivicrmEntityTestBase;
use PHPUnit\Framework\Attributes\Group;

/**
 * A Case loads its client in every backend mode.
 *
 * A Case has no client column: the clients are CaseContact rows. API3 joins
 * them in as `contact_id`; API4 declares `contact_id` on Case as a writable
 * `Extra` field but does not admit it in a select, so every mode but `api3`
 * loaded a case with no client until Api4EntityClient learnt to read
 * CaseContact. API3's own shape numbered the clients from 1, which a Drupal
 * field list reads as deltas, leaving the first delta -- the one a
 * single-cardinality widget shows -- empty even in `api3`.
 *
 * In `api4_native` the field was also a plain string, because API4 types the
 * `Extra` field as `Array`; the normalizer now reads a bridge-backed foreign
 * key list as a multi-valued integer reference.
 *
 * @see docs/fable-51-review.md
 */
#[Group('civicrm_entity')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class CaseClientTest extends CivicrmEntityTestBase {

  /**
   * {@inheritdoc}
   */
  protected bool $mockCivicrmApi = FALSE;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    // Before anything asks for metadata; discovery is memoised on first use.
    $this->enableCiviCase();
    $this->config('civicrm_entity.settings')->set('check_permissions', FALSE)->save();
  }

  /**
   * The client is read, and is the field's first delta, in every mode.
   */
  public function testCaseClientLoadsInEveryMode(): void {
    $contactId = (int) Contact::create(FALSE)
      ->addValue('contact_type', 'Individual')
      ->addValue('first_name', 'Case')
      ->addValue('last_name', 'Client')
      ->execute()
      ->first()['id'];
    $caseTypeId = (int) CaseType::get(FALSE)
      ->addSelect('id')
      ->addWhere('is_active', '=', TRUE)
      ->setLimit(1)
      ->execute()
      ->first()['id'];
    $caseId = (int) CiviCase::create(FALSE)
      ->addValue('contact_id', [$contactId])
      ->addValue('creator_id', $contactId)
      ->addValue('case_type_id', $caseTypeId)
      ->addValue('subject', 'Client read')
      ->execute()
      ->first()['id'];

    foreach (['api3', 'auto', 'api4_native'] as $mode) {
      $this->config('civicrm_entity.settings')->set('api_backend', $mode)->save();
      $this->container->get('cache.default')->deleteAll();
      $this->container->get('entity_field.manager')->clearCachedFieldDefinitions();
      $this->container->get('civicrm_entity.capability_registry')->resetDiscovery();

      // Through the API service: a plain list of client IDs.
      $records = $this->container->get('civicrm_entity.api')->get('Case', [
        'id' => $caseId,
        'return' => ['id', 'contact_id'],
      ]);
      $record = (array) reset($records);
      $this->assertArrayHasKey('contact_id', $record, "$mode: the read carries the client");
      $this->assertEquals([$contactId], array_values((array) $record['contact_id']), "$mode: the client list");

      // Through the entity: the client is an entity reference at delta 0.
      $storage = $this->container->get('entity_type.manager')->getStorage('civicrm_case');
      $storage->resetCache([$caseId]);
      $case = $storage->load($caseId);
      $this->assertNotNull($case, "$mode: the case loads");
      $this->assertSame('entity_reference', $case->getFieldDefinition('contact_id')->getType(), "$mode: the client field is a reference");
      $this->assertEquals($contactId, $case->get('contact_id')->target_id, "$mode: the client is the first delta");
    }
  }

}
