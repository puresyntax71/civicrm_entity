<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Drush\Commands;

use Drupal\civicrm_entity\Api\CiviEntityAudit;
use Drupal\civicrm_entity\Drush\Commands\CiviEntityApiAuditCommand;
use Drupal\civicrm_entity\Update\CiviEntityTypeInstaller;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests reviewed-schema acceptance from the API audit command.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Drush\Commands\CiviEntityApiAuditCommand
 */
#[Group('civicrm_entity')]
final class CiviEntityApiAuditCommandTest extends TestCase {

  /**
   * Explicit acceptance names the accepted type and reports its new state.
   *
   * Removing acceptance before the audit read would leave the row unreviewed.
   *
   * @covers ::execute
   */
  public function testAcceptReviewedSchemaReportsActionAndOkRow(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->once())->method('acceptReviewedSchema')
      ->with(['civicrm_contact'])
      ->willReturn(['accepted' => ['civicrm_contact'], 'invalid' => []]);
    $audit->expects($this->once())->method('getRows')->with(TRUE)->willReturn([
      'contact' => $this->row('ok'),
    ]);

    $tester = new CommandTester($this->command($audit));
    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--entity-types' => 'civicrm_contact',
      '--format' => 'json',
    ], ['interactive' => FALSE]));
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(['civicrm_contact'], $report['reviewed_schema_acceptance']['accepted']);
    $this->assertSame('ok', $report['entities']['contact']['reviewed_schema_status']);
  }

  /**
   * Rejecting a requested type does not run the audit or accept any schema.
   *
   * Allowing a partial write here would silently advance an unrequested type.
   *
   * @covers ::execute
   */
  public function testUnknownEntityTypeDoesNotWrite(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->once())->method('acceptReviewedSchema')
      ->with(['node'])
      ->willReturn(['accepted' => [], 'invalid' => ['node']]);
    $audit->expects($this->never())->method('getRows');

    $tester = new CommandTester($this->command($audit));
    $this->assertSame(Command::INVALID, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--entity-types' => 'node',
      '--format' => 'json',
    ], ['interactive' => FALSE]));
    $this->assertStringContainsString('Unknown or non-CiviCRM Entity type IDs: node.', $tester->getDisplay());
  }

  /**
   * A declined interactive acceptance never invokes the mutating audit call.
   *
   * Removing the confirmation gate would write a reviewed baseline here.
   *
   * @covers ::execute
   */
  public function testDeclinedAcceptanceDoesNotWrite(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->never())->method('acceptReviewedSchema');
    $audit->expects($this->once())->method('getRows')->with(TRUE)->willReturn([]);
    $command = $this->command($audit);
    $command->setHelperSet(new HelperSet([new QuestionHelper()]));
    $tester = new CommandTester($command);
    $tester->setInputs(['no']);

    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--format' => 'json',
    ], ['interactive' => TRUE, 'capture_stderr_separately' => TRUE]));
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('declined', $report['reviewed_schema_acceptance']['status']);
    $this->assertStringContainsString('Accept the current reviewed schema baseline?', $tester->getErrorOutput());
  }

  /**
   * An empty confirmation response keeps the default-no acceptance choice.
   *
   * Changing the confirmation default would allow a write on an empty reply.
   *
   * @covers ::execute
   */
  public function testEmptyAcceptanceConfirmationDoesNotWrite(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->never())->method('acceptReviewedSchema');
    $audit->expects($this->once())->method('getRows')->with(TRUE)->willReturn([]);
    $command = $this->command($audit);
    $command->setHelperSet(new HelperSet([new QuestionHelper()]));
    $tester = new CommandTester($command);
    $tester->setInputs(['']);

    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--format' => 'json',
    ], ['interactive' => TRUE, 'capture_stderr_separately' => TRUE]));
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('declined', $report['reviewed_schema_acceptance']['status']);
    $this->assertStringContainsString('Accept the current reviewed schema baseline?', $tester->getErrorOutput());
  }

  /**
   * Invalid output formats are rejected before acceptance can mutate state.
   *
   * Moving format validation below acceptance would cause a write here.
   *
   * @covers ::execute
   */
  public function testInvalidFormatDoesNotAcceptReviewedSchema(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->never())->method('acceptReviewedSchema');
    $audit->expects($this->never())->method('getRows');

    $tester = new CommandTester($this->command($audit));
    $this->assertSame(Command::INVALID, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--format' => 'bogus',
    ], ['interactive' => FALSE]));
  }

  /**
   * Explicit entity-type tokens are passed through intact for validation.
   *
   * Filtering empty tokens or the string zero would change what is accepted.
   *
   * @covers ::execute
   */
  public function testExplicitEntityTypeTokensAreNotSilentlyFiltered(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->once())->method('acceptReviewedSchema')
      ->with(['', '0', 'civicrm_contact', ''])
      ->willReturn(['accepted' => [], 'invalid' => ['', '0']]);
    $audit->expects($this->never())->method('getRows');

    $tester = new CommandTester($this->command($audit));
    $this->assertSame(Command::INVALID, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--entity-types' => ',0,civicrm_contact,',
      '--format' => 'json',
    ], ['interactive' => FALSE]));
  }

  /**
   * An explicitly supplied empty entity-type option is rejected, not broadened.
   *
   * Replacing the empty value with NULL would accept every registered entity.
   *
   * @covers ::execute
   */
  public function testEmptyEntityTypeOptionIsRejected(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->once())->method('acceptReviewedSchema')
      ->with([''])
      ->willReturn(['accepted' => [], 'invalid' => ['']]);
    $audit->expects($this->never())->method('getRows');

    $tester = new CommandTester($this->command($audit));
    $this->assertSame(Command::INVALID, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--entity-types' => '',
      '--format' => 'json',
    ], ['interactive' => FALSE]));
  }

  /**
   * A valid comma-separated list reaches the audit unchanged.
   *
   * Splitting only a single token would fail to advance one requested type.
   *
   * @covers ::execute
   */
  public function testValidCommaSeparatedEntityTypesAreAccepted(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->once())->method('acceptReviewedSchema')
      ->with(['civicrm_contact', 'civicrm_activity'])
      ->willReturn(['accepted' => ['civicrm_contact', 'civicrm_activity'], 'invalid' => []]);
    $audit->expects($this->once())->method('getRows')->with(TRUE)->willReturn([]);

    $tester = new CommandTester($this->command($audit));
    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--accept-reviewed-schema' => TRUE,
      '--entity-types' => 'civicrm_contact,civicrm_activity',
      '--format' => 'json',
    ], ['interactive' => FALSE]));
  }

  /**
   * An explicit noninteractive flag installs missing types and reports errors.
   *
   * Returning success before writing this report would hide a failed retry.
   *
   * @covers ::execute
   */
  public function testInstallMissingReportsFailuresAfterTheAudit(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->once())->method('getRows')->with(TRUE)->willReturn([]);
    $installer = $this->createMock(CiviEntityTypeInstaller::class);
    $installer->expects($this->once())->method('installMissing')->willReturn([
      'installed' => ['civicrm_contact'],
      'failed' => ['civicrm_event' => 'CiviCRM metadata is unavailable.'],
    ]);

    $tester = new CommandTester(new CiviEntityApiAuditCommand($audit, $installer));
    $this->assertSame(Command::FAILURE, $tester->execute([
      '--install-missing' => TRUE,
      '--format' => 'json',
    ], ['interactive' => FALSE]));
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame(['civicrm_contact'], $report['missing_entity_installation']['installed']);
    $this->assertSame(['civicrm_event' => 'CiviCRM metadata is unavailable.'], $report['missing_entity_installation']['failed']);
  }

  /**
   * An empty interactive confirmation keeps missing definitions untouched.
   *
   * Changing the confirmation default would install types without a yes.
   *
   * @covers ::execute
   */
  public function testEmptyInstallMissingConfirmationDoesNotInstall(): void {
    $audit = $this->createMock(CiviEntityAudit::class);
    $audit->expects($this->once())->method('getRows')->with(TRUE)->willReturn([]);
    $installer = $this->createMock(CiviEntityTypeInstaller::class);
    $installer->expects($this->never())->method('installMissing');
    $command = new CiviEntityApiAuditCommand($audit, $installer);
    $command->setHelperSet(new HelperSet([new QuestionHelper()]));
    $tester = new CommandTester($command);
    $tester->setInputs(['']);

    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--install-missing' => TRUE,
      '--format' => 'json',
    ], ['interactive' => TRUE, 'capture_stderr_separately' => TRUE]));
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('declined', $report['missing_entity_installation']['status']);
    $this->assertStringContainsString('Install missing CiviCRM Entity types?', $tester->getErrorOutput());
  }

  /**
   * Supplies the complete row shape used by the table and summary renderers.
   */
  private function row(string $reviewedSchemaStatus): array {
    return [
      'status' => 'ok',
      'reviewed_schema_status' => $reviewedSchemaStatus,
      'entity_type' => 'civicrm_contact',
      'api4' => 'Contact',
      'api4_types' => [],
      'provider' => 'core',
      'provider_status' => 'enabled',
      'registered' => TRUE,
      'backends' => ['get' => 'api4', 'create' => 'api4', 'update' => 'api4', 'delete' => 'api4'],
      'unknown_configuration_fields' => [],
      'missing_from_manifest' => [],
      'field_type_drift' => [],
      'missing_from_api4' => [],
      'api4_adapter_fields' => [],
      'unadapted_missing_from_api4' => [],
      'api4_extras' => [],
      'api4_available' => TRUE,
      'field_error' => '',
    ];
  }

  /**
   * The record types of multi-record custom groups are listed too.
   *
   * @covers ::execute
   */
  public function testListsCustomRecordTypes(): void {
    $record = [
      'entity_type' => 'civicrm_cv_awards',
      'group' => 'Awards',
      'title' => 'Awards',
      'parent' => 'civicrm_contact',
      'table' => 'civicrm_value_awards_4',
      'fields' => 3,
      'installed' => FALSE,
      'pages' => TRUE,
    ];
    $audit = $this->createStub(CiviEntityAudit::class);
    $audit->method('getRows')->willReturn([]);
    $audit->method('getCustomRecordRows')->willReturn([$record]);

    $tester = new CommandTester($this->command($audit));
    $this->assertSame(Command::SUCCESS, $tester->execute([]));
    $display = $tester->getDisplay();
    $this->assertStringContainsString('civicrm_cv_awards', $display);
    $this->assertStringContainsString('civicrm_value_awards_4', $display);
    $this->assertStringContainsString('1 record types of multi-record custom groups', $display);

    $tester = new CommandTester($this->command($audit));
    $tester->execute(['--format' => 'json']);
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame([$record], $report['custom_record_types']);
  }

  /**
   * Creates the command with an installer that must stay unused by defaults.
   */
  private function command(CiviEntityAudit $audit): CiviEntityApiAuditCommand {
    $installer = $this->createMock(CiviEntityTypeInstaller::class);
    $installer->expects($this->never())->method('installMissing');
    return new CiviEntityApiAuditCommand($audit, $installer);
  }

}
