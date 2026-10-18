<?php

namespace Drupal\Tests\civicrm_entity\Unit\Drush\Commands;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityParity;
use Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand;
use PHPUnit\Framework\Attributes\AllowMockObjectsWithoutExpectations;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Tests the opt-in release coverage contract for the parity command.
 */
#[Group('civicrm_entity')]
#[AllowMockObjectsWithoutExpectations]
class CiviEntityParityCommandTest extends TestCase {

  /**
   * Rejects every malformed contract before a parity pass can start.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::loadRequiredCoverage
   */
  #[DataProvider('invalidCoverageProvider')]
  public function testMalformedCoverageContractIsRejected(string $contents, string $expected): void {
    $path = $this->fixture($contents);
    try {
      $result = $this->invoke($this->command(), 'loadRequiredCoverage', $path);
      $this->assertIsString($result);
      $this->assertStringContainsString($expected, $result);
    }
    finally {
      unlink($path);
    }
  }

  /**
   * A missing contract is rejected before calls to the parity service.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::loadRequiredCoverage
   */
  public function testMissingCoverageFixtureIsRejected(): void {
    $result = $this->invoke($this->command(), 'loadRequiredCoverage', '/tmp/not-a-parity-contract.json');

    $this->assertSame('coverage fixture is missing or unreadable.', $result);
  }

  /**
   * Required mode rejects duplicate command-line modes before remote work.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::execute
   */
  public function testRequiredCoverageRejectsDuplicateModes(): void {
    $path = $this->fixture(json_encode(self::coverage()));
    $parity = $this->createMock(CiviEntityParity::class);
    $parity->expects($this->never())->method('missingWritePayloads');
    $command = $this->command($parity);
    $output = new BufferedOutput();
    try {
      $status = $command->run(new ArrayInput([
        '--required-coverage' => $path,
        '--modes' => 'auto,auto',
        '--writes' => TRUE,
      ]), $output);
      $this->assertSame(Command::INVALID, $status);
      $this->assertStringContainsString('duplicate modes', $output->fetch());
    }
    finally {
      unlink($path);
    }
  }

  /**
   * Required coverage rejects a missing write payload before a parity pass.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::execute
   */
  public function testRequiredCoverageRejectsMissingWritePayloadBeforeParity(): void {
    $path = $this->fixture(json_encode(self::coverage()));
    $parity = $this->createMock(CiviEntityParity::class);
    $parity->expects($this->once())->method('missingWritePayloads')->with(['civicrm_contact'])->willReturn(['civicrm_contact']);
    $parity->expects($this->never())->method('readParity');
    $command = $this->command($parity);
    $output = new BufferedOutput();
    try {
      $status = $command->run(new ArrayInput([
        '--required-coverage' => $path,
        '--writes' => TRUE,
      ]), $output);
      $this->assertSame(Command::INVALID, $status);
      $this->assertStringContainsString('no payload', $output->fetch());
    }
    finally {
      unlink($path);
    }
  }

  /**
   * Zero successful samples, absent rows or inventory drift fail required mode.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::requiredStatus
   */
  #[DataProvider('requiredFailureProvider')]
  public function testRequiredCoverageRejectsIncompleteResults(array $result, string $expected): void {
    $output = new BufferedOutput();
    $status = $this->invoke($this->command(), 'requiredStatus', $result, self::coverage(), $output);

    $this->assertSame(Command::FAILURE, $status);
    $this->assertStringContainsString($expected, $output->fetch());
  }

  /**
   * A complete result with the exact declared unsupported inventory succeeds.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::requiredStatus
   */
  public function testRequiredCoverageAcceptsCompleteContractResult(): void {
    $coverage = self::coverage();
    $coverage['unsupported'] = [
      ['pass' => 'write', 'entity_type' => 'civicrm_contact', 'mode' => 'api4_native', 'stage' => 'delete'],
    ];
    $result = self::parityResult(1, 'unsupported');
    $output = new BufferedOutput();

    $this->assertSame(Command::SUCCESS, $this->invoke($this->command(), 'requiredStatus', $result, $coverage, $output));
  }

  /**
   * A declared unsupported outcome must still occur.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::requiredStatus
   */
  public function testRequiredCoverageRejectsMissingDeclaredUnsupportedResult(): void {
    $coverage = self::coverage();
    $coverage['unsupported'] = [
      ['pass' => 'write', 'entity_type' => 'civicrm_contact', 'mode' => 'api4_native', 'stage' => 'delete'],
    ];
    $output = new BufferedOutput();

    $this->assertSame(Command::FAILURE, $this->invoke($this->command(), 'requiredStatus', self::parityResult(1), $coverage, $output));
    $this->assertStringContainsString('inventory does not match', $output->fetch());
  }

  /**
   * Strict JSON failures keep stdout parseable and carry their diagnostics.
   *
   * @covers \Drupal\civicrm_entity\Drush\Commands\CiviEntityParityCommand::execute
   */
  public function testRequiredCoverageJsonFailureIsOneParseableDocument(): void {
    $path = $this->fixture((string) json_encode(self::coverage()));
    $result = self::parityResult(0);
    $parity = $this->createMock(CiviEntityParity::class);
    $parity->method('missingWritePayloads')->willReturn([]);
    $parity->method('readParity')->willReturn($result['read']);
    $parity->method('writeParity')->willReturn($result['write']);
    $tester = new CommandTester($this->command($parity));
    try {
      $status = $tester->execute([
        '--required-coverage' => $path,
        '--writes' => TRUE,
        '--format' => 'json',
      ]);
      $document = json_decode($tester->getDisplay(), TRUE, 512, JSON_THROW_ON_ERROR);

      $this->assertSame(Command::FAILURE, $status);
      $this->assertSame([
        'required read has insufficient successful samples: civicrm_contact / auto',
        'required read has insufficient successful samples: civicrm_contact / api3',
        'required read has insufficient successful samples: civicrm_contact / api4_native',
      ], $document['required_coverage']['violations']);
    }
    finally {
      unlink($path);
    }
  }

  /**
   * Invalid release contract examples.
   */
  public static function invalidCoverageProvider(): array {
    return [
      'invalid json' => ['{', 'not valid JSON'],
      'missing versioned section' => [json_encode(['version' => 1]), 'must contain only'],
      'duplicate modes' => [json_encode(self::coverage(['modes' => ['auto', 'auto']])), 'distinct supported'],
      'empty read coverage' => [
        json_encode(self::coverage(['read' => ['entities' => [], 'minimum_samples' => 1]])),
        'read entities',
      ],
      'zero samples' => [
        json_encode(self::coverage(['read' => ['entities' => ['civicrm_contact'], 'minimum_samples' => 0]])),
        'minimum_samples',
      ],
      'malformed unsupported row' => [
        json_encode(self::coverage([
          'unsupported' => [['pass' => 'write', 'entity_type' => 'civicrm_contact', 'mode' => 'auto']],
        ])),
        'unsupported entries',
      ],
    ];
  }

  /**
   * Required-result failures.
   */
  public static function requiredFailureProvider(): array {
    return [
      'missing row' => [['read' => [], 'write' => []], 'missing required read row'],
      'zero successful samples' => [self::parityResult(0), 'insufficient successful samples'],
      'unexpected unsupported result' => [self::parityResult(1, 'unsupported'), 'inventory does not match'],
    ];
  }

  /**
   * Builds a valid minimal coverage contract, with optional replacements.
   */
  private static function coverage(array $replace = []): array {
    return $replace + [
      'version' => 1,
      'modes' => ['auto', 'api3', 'api4_native'],
      'read' => ['entities' => ['civicrm_contact'], 'minimum_samples' => 1],
      'write' => ['entities' => ['civicrm_contact']],
      'unsupported' => [],
    ];
  }

  /**
   * Builds an otherwise successful parity result.
   */
  private static function parityResult(int $samples, ?string $delete = NULL): array {
    $modes = [];
    foreach (self::coverage()['modes'] as $mode) {
      $modes[$mode] = [
        'status' => 'ok',
        'count' => $samples,
        'missing_records' => 0,
        'extra_records' => 0,
        'value_diffs' => [],
        'create' => 'ok',
        'update' => 'ok',
        'delete' => $mode === 'api4_native' && $delete !== NULL ? $delete : 'ok',
      ];
    }
    return [
      'read' => ['civicrm_contact' => ['modes' => $modes]],
      'write' => ['civicrm_contact' => ['modes' => $modes]],
    ];
  }

  /**
   * Creates a temporary JSON fixture.
   */
  private function fixture(string $contents): string {
    $path = tempnam(sys_get_temp_dir(), 'ce-parity-');
    file_put_contents($path, $contents);
    return $path;
  }

  /**
   * Calls a private command method.
   */
  private function invoke(CiviEntityParityCommand $command, string $method, mixed ...$arguments): mixed {
    return (new \ReflectionMethod($command, $method))->invokeArgs($command, $arguments);
  }

  /**
   * Builds the command with narrow service doubles.
   */
  private function command(?CiviEntityParity $parity = NULL): CiviEntityParityCommand {
    return new CiviEntityParityCommand(
      $parity ?? $this->createMock(CiviEntityParity::class),
      $this->createMock(CiviEntityCapabilityRegistryInterface::class),
    );
  }

}
