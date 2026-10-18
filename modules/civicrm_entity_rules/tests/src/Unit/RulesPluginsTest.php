<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity_rules\Unit;

use Drupal\civicrm_entity_rules\Plugin\TypedDataFilter\FirstDotLastFilter;
use Drupal\civicrm_entity_rules\Plugin\TypedDataFilter\FirstLastFilter;
use Drupal\civicrm_entity_rules\Plugin\TypedDataFilter\InitialDotLastFilter;
use Drupal\Core\Entity\TypedData\EntityDataDefinition;
use Drupal\Core\TypedData\DataDefinition;
use Drupal\rules\Core\Attribute\RulesAction;
use Drupal\typed_data\DataFilterBase;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RequiresMethod;
use PHPUnit\Framework\TestCase;

/**
 * Tests civicrm_entity_rules' plugin definitions.
 *
 * Rules and Typed Data are optional and, at the time of writing, have no
 * Drupal 12 release; the run skips without them.
 */
#[Group('civicrm_entity')]
#[RequiresMethod(RulesAction::class, '__construct')]
#[RequiresMethod(DataFilterBase::class, 'canFilter')]
final class RulesPluginsTest extends TestCase {

  /**
   * The username filters apply to contacts, and only to contacts (J21).
   */
  #[DataProvider('filterProvider')]
  public function testUsernameFiltersApplyToContacts(string $class): void {
    $filter = new $class([], 'test', []);
    $this->assertTrue($filter->canFilter((new EntityDataDefinition())->setEntityTypeId('civicrm_contact')));
    $this->assertFalse($filter->canFilter((new EntityDataDefinition())->setEntityTypeId('user')));
    $this->assertFalse($filter->canFilter(DataDefinition::create('string')));
  }

  /**
   * The username filters.
   */
  public static function filterProvider(): array {
    return [
      'FirstLast' => [FirstLastFilter::class],
      'FirstDotLast' => [FirstDotLastFilter::class],
      'InitialDotLast' => [InitialDotLastFilter::class],
    ];
  }

  /**
   * Each action provides only the values its definition declares (J20).
   *
   * Rules throws a ContextException for any other, after the action has done
   * its work.
   */
  public function testActionsProvideWhatTheyDeclare(): void {
    $directory = dirname(__DIR__, 3) . '/src/Plugin/RulesAction';
    $files = glob($directory . '/*.php');
    $this->assertNotEmpty($files);
    foreach ($files as $file) {
      $class = 'Drupal\civicrm_entity_rules\Plugin\RulesAction\\' . basename($file, '.php');
      $attributes = (new \ReflectionClass($class))->getAttributes(RulesAction::class);
      $this->assertCount(1, $attributes, $class);
      $declared = array_keys($attributes[0]->getArguments()['provides'] ?? []);
      preg_match_all("/setProvidedValue\\('([a-z_]+)'/", file_get_contents($file), $matches);
      foreach ($matches[1] as $provided) {
        $this->assertContains($provided, $declared, "$class provides $provided");
      }
    }
  }

}
