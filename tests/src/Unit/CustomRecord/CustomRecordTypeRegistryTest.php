<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\CustomRecord;

use Drupal\civicrm_entity\CustomRecord\CustomRecordTypeRegistry;
use Drupal\Tests\UnitTestCase;
use PHPUnit\Framework\Attributes\Group;

/**
 * Tests the entity type IDs of multi-record custom groups.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\CustomRecord\CustomRecordTypeRegistry
 */
#[Group('civicrm_entity')]
final class CustomRecordTypeRegistryTest extends UnitTestCase {

  /**
   * A name that fits is the lowercased name, as is.
   *
   * @covers ::typeIdForName
   */
  public function testShortNamesAreLowercased(): void {
    $this->assertSame('civicrm_cv_cesamplemulti', CustomRecordTypeRegistry::typeIdForName('CeSampleMulti'));
    $this->assertSame('civicrm_cv_volunteer_info', CustomRecordTypeRegistry::typeIdForName('Volunteer_Info'));
    // Group names are unique without regard to case, so two spellings are
    // one group.
    $this->assertSame(
      CustomRecordTypeRegistry::typeIdForName('Awards'),
      CustomRecordTypeRegistry::typeIdForName('AWARDS'),
    );
    // Snake-casing would have given these one ID.
    $this->assertNotSame(
      CustomRecordTypeRegistry::typeIdForName('CeSample'),
      CustomRecordTypeRegistry::typeIdForName('Ce_Sample'),
    );
  }

  /**
   * A name of exactly the room left is not shortened.
   *
   * @covers ::typeIdForName
   */
  public function testNameFillingTheLimitIsKept(): void {
    $name = str_repeat('a', 32 - strlen(CustomRecordTypeRegistry::PREFIX));
    $this->assertSame(CustomRecordTypeRegistry::PREFIX . $name, CustomRecordTypeRegistry::typeIdForName($name));
  }

  /**
   * A longer name is cut and hashed, the same way every time.
   *
   * @covers ::typeIdForName
   */
  public function testLongNamesAreCutAndHashed(): void {
    $first = CustomRecordTypeRegistry::typeIdForName('Volunteer_Assignment_History_2026');
    $second = CustomRecordTypeRegistry::typeIdForName('Volunteer_Assignment_History_2027');

    foreach ([$first, $second] as $id) {
      $this->assertSame(32, strlen($id));
      $this->assertMatchesRegularExpression('/^civicrm_cv_volunteer_assi_[0-9a-f]{6}$/', $id);
    }
    // The same start, told apart by the hash of the whole name.
    $this->assertNotSame($first, $second);
    $this->assertSame($first, CustomRecordTypeRegistry::typeIdForName('Volunteer_Assignment_History_2026'));
  }

}
