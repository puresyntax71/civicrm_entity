<?php

declare(strict_types=1);

namespace Drupal\Tests\civicrm_entity\Unit\Drush\Commands;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityConfigRewriter;
use Drupal\civicrm_entity\Api\CiviEntityConfigSnapshotManagerInterface;
use Drupal\civicrm_entity\Drush\Commands\CiviEntityConfigRewriteCommand;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\HelperSet;
use Symfony\Component\Console\Helper\QuestionHelper;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests snapshot handling around configuration rewrites.
 *
 * @coversDefaultClass \Drupal\civicrm_entity\Drush\Commands\CiviEntityConfigRewriteCommand
 */
#[Group('civicrm_entity')]
final class CiviEntityConfigRewriteCommandTest extends TestCase {

  /**
   * A confirmed apply snapshots immediately before making the rewrite.
   *
   * @covers ::execute
   */
  public function testApplyReportsSnapshotId(): void {
    $events = [];
    $rewriter = $this->createMock(CiviEntityConfigRewriter::class);
    $rewriter->expects($this->once())
      ->method('planStatic')
      ->willReturn([
        [
          'config' => 'views.view.example',
          'entity_type' => 'civicrm_activity',
          'location' => 'default.filters',
          'from' => 'assignee_id',
          'to' => 'assignee_contact_id',
        ],
      ],
    );
    $rewriter->expects($this->once())
      ->method('applyStatic')
      ->willReturnCallback(static function () use (&$events): array {
        $events[] = 'apply';
        return [];
      });
    $snapshots = $this->createMock(CiviEntityConfigSnapshotManagerInterface::class);
    $snapshots->expects($this->once())
      ->method('create')
      ->willReturnCallback(static function () use (&$events): string {
        $events[] = 'snapshot';
        return 'snapshot-id';
      });

    $tester = new CommandTester(new CiviEntityConfigRewriteCommand(
      $rewriter,
      $this->createStub(CiviEntityCapabilityRegistryInterface::class),
      $snapshots,
    ));

    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--static' => TRUE,
      '--apply' => TRUE,
      '--format' => 'json',
    ], ['interactive' => FALSE]));
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('snapshot-id', $report['applied']['snapshot_id']);
    $this->assertSame('completed', $report['applied']['status']);
    $this->assertArrayHasKey('plan', $report);
    $this->assertSame(['snapshot', 'apply'], $events);
  }

  /**
   * A declined JSON apply remains one machine-readable report.
   *
   * @covers ::execute
   */
  public function testDeclinedJsonApplyIsOneDocument(): void {
    $rewriter = $this->createMock(CiviEntityConfigRewriter::class);
    $rewriter->expects($this->once())->method('planStatic')->willReturn([
      [
        'config' => 'views.view.example',
        'entity_type' => 'civicrm_activity',
        'location' => 'default.filters',
        'from' => 'assignee_id',
        'to' => 'assignee_contact_id',
      ],
    ]);
    $rewriter->expects($this->never())->method('applyStatic');
    $snapshots = $this->createMock(CiviEntityConfigSnapshotManagerInterface::class);
    $snapshots->expects($this->never())->method('create');
    $command = new CiviEntityConfigRewriteCommand(
      $rewriter,
      $this->createStub(CiviEntityCapabilityRegistryInterface::class),
      $snapshots,
    );
    $command->setHelperSet(new HelperSet([new QuestionHelper()]));
    $tester = new CommandTester($command);
    $tester->setInputs(['no']);

    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--static' => TRUE,
      '--apply' => TRUE,
      '--format' => 'json',
    ], ['capture_stderr_separately' => TRUE]));
    $report = json_decode(trim($tester->getDisplay()), TRUE, 512, JSON_THROW_ON_ERROR);
    $this->assertSame('declined', $report['applied']['status']);
    $this->assertCount(1, $report['plan']['rows']);
    $this->assertStringContainsString('Rewrite 1 field reference', $tester->getErrorOutput());
  }

  /**
   * Restore runs before normal rewrite option validation.
   *
   * @covers ::execute
   */
  public function testRestoreRestoresKnownSnapshot(): void {
    $snapshots = $this->createMock(CiviEntityConfigSnapshotManagerInterface::class);
    $snapshots->expects($this->once())->method('exists')->with('snapshot-id')->willReturn(TRUE);
    $snapshots->expects($this->once())->method('restore')->with('snapshot-id');
    $rewriter = $this->createMock(CiviEntityConfigRewriter::class);
    $rewriter->expects($this->never())->method('plan');

    $tester = new CommandTester(new CiviEntityConfigRewriteCommand(
      $rewriter,
      $this->createStub(CiviEntityCapabilityRegistryInterface::class),
      $snapshots,
    ));

    $this->assertSame(Command::SUCCESS, $tester->execute([
      '--restore-snapshot' => 'snapshot-id',
      '--format' => 'json',
    ], ['interactive' => FALSE]));
    $this->assertSame(['restored_snapshot' => 'snapshot-id'], json_decode(trim($tester->getDisplay()), TRUE));
  }

  /**
   * A dry run and an empty plan leave no recovery record behind.
   *
   * @covers ::execute
   */
  public function testNoSnapshotCreatedWithoutWrite(): void {
    $rewriter = $this->createMock(CiviEntityConfigRewriter::class);
    $rewriter->expects($this->exactly(2))->method('planStatic')->willReturnOnConsecutiveCalls([
      [
        'config' => 'views.view.example',
        'entity_type' => 'civicrm_activity',
        'location' => 'default.filters',
        'from' => 'assignee_id',
        'to' => 'assignee_contact_id',
      ],
    ], []);
    $snapshots = $this->createMock(CiviEntityConfigSnapshotManagerInterface::class);
    $snapshots->expects($this->never())->method('create');
    $command = new CiviEntityConfigRewriteCommand(
      $rewriter,
      $this->createStub(CiviEntityCapabilityRegistryInterface::class),
      $snapshots,
    );

    $this->assertSame(Command::SUCCESS, (new CommandTester($command))->execute([
      '--static' => TRUE,
    ], ['interactive' => FALSE]));
    $this->assertSame(Command::SUCCESS, (new CommandTester($command))->execute([
      '--static' => TRUE,
      '--apply' => TRUE,
    ], ['interactive' => FALSE]));
  }

}
