<?php

namespace Drupal\civicrm_entity\Drush\Commands;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityParity;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Compares reads and writes across backend modes on live data.
 *
 * Switches api_backend for the duration of the run and restores it, so it
 * changes site configuration while it works. It is a verification tool for a
 * fixture, not something to point at production.
 *
 * @see docs/outstanding-punch-list.md A2, A3, A4
 */
#[AsCommand(
  name: 'civicrm-entity:parity',
  description: 'Compare CiviCRM Entity reads and writes across backend modes.',
  aliases: ['ce-parity'],
)]
final class CiviEntityParityCommand extends Command {

  use AutowireTrait;

  public function __construct(
    protected readonly CiviEntityParity $parity,
    protected readonly CiviEntityCapabilityRegistryInterface $capabilityRegistry,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $modes = implode(',', CiviEntityCapabilityRegistryInterface::MODES);
    $this
      ->addOption('modes', NULL, InputOption::VALUE_REQUIRED, 'Comma-separated backend modes, baseline first. Available: ' . $modes . '.', $modes)
      ->addOption('entities', NULL, InputOption::VALUE_REQUIRED, 'Comma-separated CE entity type IDs to limit to.')
      ->addOption('limit', NULL, InputOption::VALUE_REQUIRED, 'Records compared per entity type.', '20')
      ->addOption('writes', NULL, InputOption::VALUE_NONE, 'Also run the rolled-back create/update/delete pass.')
      ->addOption('custom-values', NULL, InputOption::VALUE_NONE, 'Also compare CustomValue reads of single and multi-record groups.')
      ->addOption('reads', NULL, InputOption::VALUE_NEGATABLE, 'Run the read pass.', TRUE)
      ->addOption('required-coverage', NULL, InputOption::VALUE_REQUIRED, 'Versioned JSON release-coverage contract. Enables strict coverage checks.')
      ->addOption('format', NULL, InputOption::VALUE_REQUIRED, 'Output format: table or json.', 'table');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $format = (string) $input->getOption('format');
    if (!in_array($format, ['table', 'json'], TRUE)) {
      $output->writeln('<error>Supported formats are table and json.</error>');
      return Command::INVALID;
    }
    $modes = array_values(array_filter(array_map('trim', explode(',', (string) $input->getOption('modes')))));
    $requiredCoverage = $input->getOption('required-coverage');
    $coverage = NULL;
    if ($requiredCoverage !== NULL) {
      $coverage = $this->loadRequiredCoverage((string) $requiredCoverage);
      if (is_string($coverage)) {
        $output->writeln('<error>Invalid --required-coverage: ' . $coverage . '</error>');
        return Command::INVALID;
      }
    }
    foreach ($modes as $mode) {
      if (!in_array($mode, CiviEntityCapabilityRegistryInterface::MODES, TRUE)) {
        $output->writeln(sprintf('<error>%s is not a backend mode. Available: %s.</error>', $mode, implode(', ', CiviEntityCapabilityRegistryInterface::MODES)));
        return Command::INVALID;
      }
    }
    if (count($modes) < 2) {
      $output->writeln('<error>--modes needs at least two modes to compare.</error>');
      return Command::INVALID;
    }
    if ($coverage !== NULL && count($modes) !== count(array_unique($modes))) {
      $output->writeln('<error>--required-coverage does not allow duplicate modes.</error>');
      return Command::INVALID;
    }
    if ($coverage !== NULL && $modes !== $coverage['modes']) {
      $output->writeln('<error>--modes must exactly match the required coverage contract.</error>');
      return Command::INVALID;
    }
    if ($coverage !== NULL && (!$input->getOption('reads') || !$input->getOption('writes') || $input->getOption('custom-values'))) {
      $output->writeln('<error>--required-coverage requires reads and writes, and does not support --custom-values.</error>');
      return Command::INVALID;
    }
    $entities = $input->getOption('entities')
      ? array_values(array_filter(array_map('trim', explode(',', (string) $input->getOption('entities')))))
      : NULL;
    if ($coverage !== NULL && $entities !== NULL) {
      $output->writeln('<error>--entities is declared by the required coverage contract.</error>');
      return Command::INVALID;
    }
    $limit = max(1, (int) $input->getOption('limit'));
    if ($coverage !== NULL && $limit < $coverage['read']['minimum_samples']) {
      $output->writeln('<error>--limit is smaller than required read coverage.</error>');
      return Command::INVALID;
    }
    if ($coverage !== NULL) {
      $missingPayloads = $this->parity->missingWritePayloads($coverage['write']['entities']);
      if ($missingPayloads) {
        $output->writeln('<error>Required write entities have no payload: ' . implode(', ', $missingPayloads) . '.</error>');
        return Command::INVALID;
      }
    }

    $result = [];
    if ($input->getOption('reads')) {
      $result['read'] = $this->parity->readParity($modes, $coverage['read']['entities'] ?? $entities, $limit);
    }
    if ($input->getOption('writes')) {
      $result['write'] = $this->parity->writeParity($modes, $coverage['write']['entities'] ?? $entities);
    }
    if ($input->getOption('custom-values')) {
      $result['custom_value'] = $this->parity->customValueParity($modes);
    }
    if (!$result) {
      $output->writeln('<error>Nothing to do: --no-reads was given without --writes or --custom-values.</error>');
      return Command::INVALID;
    }
    $violations = $coverage === NULL ? [] : $this->requiredViolations($result, $coverage);
    $status = $coverage === NULL ? $this->status($result) : ($violations ? Command::FAILURE : $this->status($result));

    if ($format === 'json') {
      if ($coverage !== NULL) {
        $result['required_coverage'] = ['violations' => $violations];
      }
      $output->writeln(json_encode($result, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      return $status;
    }

    if (isset($result['read'])) {
      $this->renderRead($output, $modes, $result['read']);
    }
    if (isset($result['write'])) {
      $this->renderWrite($output, $modes, $result['write']);
    }
    if (isset($result['custom_value'])) {
      $this->renderCustomValues($output, $modes, $result['custom_value']);
    }
    if ($violations) {
      $this->renderRequiredViolations($output, $violations);
    }
    return $status;
  }

  /**
   * Loads and fully validates a versioned release coverage contract.
   */
  private function loadRequiredCoverage(string $path): array|string {
    if ($path === '' || !is_readable($path)) {
      return 'coverage fixture is missing or unreadable.';
    }
    try {
      $coverage = json_decode((string) file_get_contents($path), TRUE, 512, JSON_THROW_ON_ERROR);
    }
    catch (\JsonException) {
      return 'coverage fixture is not valid JSON.';
    }
    if (!is_array($coverage) || array_diff(array_keys($coverage), ['version', 'modes', 'read', 'write', 'unsupported']) || count($coverage) !== 5 || ($coverage['version'] ?? NULL) !== 1) {
      return 'coverage contract must contain only version 1, modes, read, write, and unsupported.';
    }
    if (!$this->stringList($coverage['modes'] ?? NULL, 2) || count($coverage['modes']) !== count(array_unique($coverage['modes'])) || array_diff($coverage['modes'], CiviEntityCapabilityRegistryInterface::MODES)) {
      return 'coverage contract modes must be distinct supported backend modes.';
    }
    foreach (['read', 'write'] as $pass) {
      $keys = $pass === 'read' ? ['entities', 'minimum_samples'] : ['entities'];
      if (!is_array($coverage[$pass]) || count($coverage[$pass]) !== count($keys) || array_diff(array_keys($coverage[$pass]), $keys) || !$this->stringList($coverage[$pass]['entities'] ?? NULL, 1)) {
        return sprintf('coverage contract %s entities must be a non-empty unique string list.', $pass);
      }
    }
    if (!is_int($coverage['read']['minimum_samples'] ?? NULL) || $coverage['read']['minimum_samples'] < 1) {
      return 'coverage contract read minimum_samples must be a positive integer.';
    }
    if (!is_array($coverage['unsupported']) || !array_is_list($coverage['unsupported'])) {
      return 'coverage contract unsupported must be a list.';
    }
    $seen = [];
    foreach ($coverage['unsupported'] as $entry) {
      if (!is_array($entry)
        || array_diff(array_keys($entry), ['pass', 'entity_type', 'mode', 'stage'])
        || !isset($entry['pass'], $entry['entity_type'], $entry['mode'])
        || !in_array($entry['pass'], ['read', 'write'], TRUE)
        || !is_string($entry['entity_type'])
        || !in_array($entry['entity_type'], $coverage[$entry['pass']]['entities'], TRUE)
        || !is_string($entry['mode'])
        || !in_array($entry['mode'], $coverage['modes'], TRUE)
        || (isset($entry['stage']) && (
          !is_string($entry['stage'])
          || $entry['pass'] !== 'write'
          || !in_array($entry['stage'], ['create', 'update', 'delete'], TRUE)
        ))
        || ($entry['pass'] === 'write' && !isset($entry['stage']))
      ) {
        return 'coverage contract unsupported entries must name a covered pass, entity type, mode, and write stage where applicable.';
      }
      $key = implode(':', [$entry['pass'], $entry['entity_type'], $entry['mode'], $entry['stage'] ?? '']);
      if (isset($seen[$key])) {
        return 'coverage contract has duplicate unsupported entries.';
      }
      $seen[$key] = TRUE;
    }
    return $coverage;
  }

  /**
   * Validates a non-empty unique list of strings.
   */
  private function stringList(mixed $value, int $minimum): bool {
    return is_array($value) && array_is_list($value) && count($value) >= $minimum && count($value) === count(array_unique($value)) && !array_filter($value, static fn ($item): bool => !is_string($item) || $item === '');
  }

  /**
   * Enforces release coverage after all required result rows are available.
   */
  private function requiredViolations(array $result, array $coverage): array {
    $errors = [];
    $actualUnsupported = [];
    foreach ($coverage['read']['entities'] as $entityType) {
      $row = $result['read'][$entityType] ?? NULL;
      if (!is_array($row)) {
        $errors[] = 'missing required read row: ' . $entityType;
        continue;
      }
      foreach ($coverage['modes'] as $mode) {
        $modeResult = $row['modes'][$mode] ?? NULL;
        if (!is_array($modeResult)) {
          $errors[] = sprintf('missing required read mode: %s / %s', $entityType, $mode);
          continue;
        }
        if (($modeResult['status'] ?? NULL) === 'unsupported') {
          $actualUnsupported[] = 'read:' . $entityType . ':' . $mode . ':';
        }
        elseif (($modeResult['status'] ?? NULL) !== 'ok' || ($modeResult['count'] ?? 0) < $coverage['read']['minimum_samples']) {
          $errors[] = sprintf('required read has insufficient successful samples: %s / %s', $entityType, $mode);
        }
      }
    }
    foreach ($coverage['write']['entities'] as $entityType) {
      $row = $result['write'][$entityType] ?? NULL;
      if (!is_array($row)) {
        $errors[] = 'missing required write row: ' . $entityType;
        continue;
      }
      foreach ($coverage['modes'] as $mode) {
        foreach (['create', 'update', 'delete'] as $stage) {
          $value = $row['modes'][$mode][$stage] ?? NULL;
          if ($value === 'unsupported') {
            $actualUnsupported[] = 'write:' . $entityType . ':' . $mode . ':' . $stage;
          }
          elseif ($value !== 'ok') {
            $errors[] = sprintf('required write did not succeed: %s / %s / %s', $entityType, $mode, $stage);
          }
        }
      }
    }
    $expectedUnsupported = array_map(static fn (array $entry): string => implode(':', [
      $entry['pass'],
      $entry['entity_type'],
      $entry['mode'],
      $entry['stage'] ?? '',
    ]), $coverage['unsupported']);
    sort($actualUnsupported);
    sort($expectedUnsupported);
    if ($actualUnsupported !== $expectedUnsupported) {
      $errors[] = 'unsupported result inventory does not match the coverage contract.';
    }
    return $errors;
  }

  /**
   * Renders strict coverage diagnostics for the table output only.
   */
  private function renderRequiredViolations(OutputInterface $output, array $violations): void {
    foreach ($violations as $violation) {
      $output->writeln('<error>Required coverage failed: ' . $violation . '</error>');
    }
  }

  /**
   * Retains a focused seam for unit tests of strict result status.
   */
  private function requiredStatus(array $result, array $coverage, OutputInterface $output): int {
    $violations = $this->requiredViolations($result, $coverage);
    if ($violations) {
      $this->renderRequiredViolations($output, $violations);
      return Command::FAILURE;
    }
    return $this->status($result);
  }

  /**
   * Renders the read pass.
   */
  private function renderRead(OutputInterface $output, array $modes, array $rows): void {
    $baseline = $modes[0];
    $output->writeln(sprintf("\n<info>Read parity</info> (baseline: %s)", $baseline));
    $table = new Table($output);
    $table->setHeaders(array_merge(['entity type', 'sampled'], array_slice($modes, 1)));
    $totals = array_fill_keys(array_slice($modes, 1), [
      'matched' => 0,
      'mismatched' => 0,
      'unsupported' => 0,
      'error' => 0,
    ]);
    foreach ($rows as $row) {
      $cells = [$row['entity_type'], $row['sampled']];
      foreach (array_slice($modes, 1) as $mode) {
        $mode_result = $row['modes'][$mode];
        $cells[] = $this->cell($mode_result, $totals[$mode]);
      }
      $table->addRow($cells);
    }
    $table->render();
    foreach ($totals as $mode => $counts) {
      $output->writeln(sprintf(
        '  %-14s %d matched, %d mismatched, %d unsupported, %d error',
        $mode,
        $counts['matched'],
        $counts['mismatched'],
        $counts['unsupported'],
        $counts['error'],
      ));
    }
    // The detail is what makes a mismatch actionable; the table only counts.
    foreach ($rows as $row) {
      foreach (array_slice($modes, 1) as $mode) {
        $diffs = $row['modes'][$mode]['value_diffs'] ?? [];
        if (!$diffs) {
          continue;
        }
        $output->writeln(sprintf("\n  <comment>%s / %s</comment>", $row['entity_type'], $mode));
        foreach ($diffs as $field => $detail) {
          $output->writeln(sprintf('    %-32s %d record(s)  %s', $field, $detail['count'], $detail['example']));
        }
      }
    }
  }

  /**
   * Formats one read cell and folds it into the running totals.
   */
  private function cell(array $result, array &$totals): string {
    if ($result['status'] === 'unsupported') {
      $totals['unsupported']++;
      return 'unsupported';
    }
    if ($result['status'] === 'error') {
      $totals['error']++;
      return 'ERROR: ' . mb_substr((string) $result['error'], 0, 44);
    }
    $problems = [];
    if ($result['missing_records']) {
      $problems[] = $result['missing_records'] . ' missing';
    }
    if ($result['extra_records']) {
      $problems[] = $result['extra_records'] . ' extra';
    }
    if ($result['value_diffs']) {
      $problems[] = count($result['value_diffs']) . ' field(s) differ';
    }
    if ($problems) {
      $totals['mismatched']++;
      return implode(', ', $problems);
    }
    $totals['matched']++;
    // Key-set differences are expected between API3 and API4 shapes, so they
    // are reported without counting as a mismatch. So are serialized fields
    // read across the compatibility/native boundary, where each contract
    // returns its own correct shape for the same list.
    $notes = [];
    if ($shape = count($result['serialized_shape_diffs'] ?? [])) {
      $notes[] = sprintf('%d serialized', $shape);
    }
    // Differences the parity service lists as known API3 limitations. Shown
    // on every run so they stay visible, never counted.
    if ($known = count($result['known_diffs'] ?? [])) {
      $notes[] = sprintf('%d known', $known);
    }
    if ($keys = count($result['key_only_in_baseline']) + count($result['key_only_in_mode'])) {
      $notes[] = sprintf('%d key diff', $keys);
    }
    return $notes ? sprintf('match (%s)', implode(', ', $notes)) : 'match';
  }

  /**
   * Renders the write pass.
   */
  private function renderWrite(OutputInterface $output, array $modes, array $rows): void {
    $output->writeln(sprintf("\n<info>Write parity</info> (baseline: %s, all writes rolled back)", $modes[0]));
    $table = new Table($output);
    $table->setHeaders(array_merge(['entity type'], $modes));
    foreach ($rows as $row) {
      $cells = [$row['entity_type']];
      foreach ($modes as $mode) {
        $r = $row['modes'][$mode];
        $summary = sprintf('c:%s u:%s d:%s', $this->flag($r['create']), $this->flag($r['update']), $this->flag($r['delete']));
        if (!empty($r['value_diffs'])) {
          $summary .= sprintf(' (%d differ)', count($r['value_diffs']));
        }
        $cells[] = $summary;
      }
      $table->addRow($cells);
    }
    $table->render();
    foreach ($rows as $row) {
      foreach ($modes as $mode) {
        if (!empty($row['modes'][$mode]['error'])) {
          $output->writeln(sprintf('  <comment>%s / %s</comment>: %s', $row['entity_type'], $mode, $row['modes'][$mode]['error']));
        }
        foreach ($row['modes'][$mode]['value_diffs'] ?? [] as $field => $detail) {
          $output->writeln(sprintf('  <comment>%s / %s</comment> %-28s %s', $row['entity_type'], $mode, $field, $detail['example']));
        }
      }
    }
  }

  /**
   * Renders the CustomValue pass.
   */
  private function renderCustomValues(OutputInterface $output, array $modes, array $rows): void {
    $output->writeln(sprintf("\n<info>CustomValue parity</info> (baseline: %s)", $modes[0]));
    $table = new Table($output);
    $table->setHeaders(array_merge(['custom field', 'id', 'multi', 'entity'], $modes));
    foreach ($rows as $row) {
      $cells = [$row['field'], $row['custom_id'], $row['multiple'], $row['entity_id']];
      foreach ($modes as $mode) {
        $r = $row['modes'][$mode];
        $cells[] = match (TRUE) {
          $r['status'] !== 'ok' => $r['status'],
          $r['diff'] !== NULL => 'DIFFERS',
          default => sprintf('%d value(s)', count($r['values'])),
        };
      }
      $table->addRow($cells);
    }
    $table->render();
    foreach ($rows as $row) {
      foreach ($modes as $mode) {
        if (!empty($row['modes'][$mode]['diff'])) {
          $output->writeln(sprintf('  <comment>%s / %s</comment>: %s', $row['field'], $mode, $row['modes'][$mode]['diff']));
        }
      }
    }
  }

  /**
   * Abbreviates a write stage outcome for the table.
   */
  private function flag(string $stage): string {
    return match ($stage) {
      'ok' => 'ok',
      'failed' => 'FAIL',
      'not-applied' => 'NOAPPLY',
      'unsupported' => 'n/a',
      default => '-',
    };
  }

  /**
   * Fails the command when any comparison did not match.
   *
   * An unsupported operation is a designed answer and does not fail; a
   * mismatch or an error does, so the command can gate a pipeline.
   */
  private function status(array $result): int {
    foreach ($result['read'] ?? [] as $row) {
      foreach ($row['modes'] as $mode_result) {
        if ($mode_result['status'] === 'error') {
          return Command::FAILURE;
        }
        // A mode that declines the entity type returned no records, so its
        // record count is not a comparison. Until 2026-09-01 this check came
        // first, and the three API3-only entity types failed every run in
        // which the removed strict backend or api4_native took part.
        if ($mode_result['status'] === 'unsupported') {
          continue;
        }
        if ($mode_result['missing_records'] || $mode_result['extra_records'] || $mode_result['value_diffs']) {
          return Command::FAILURE;
        }
      }
    }
    foreach ($result['custom_value'] ?? [] as $row) {
      foreach ($row['modes'] as $mode_result) {
        if ($mode_result['status'] === 'error' || !empty($mode_result['diff'])) {
          return Command::FAILURE;
        }
      }
    }
    foreach ($result['write'] ?? [] as $row) {
      foreach ($row['modes'] as $mode_result) {
        if (in_array('failed', [$mode_result['create'], $mode_result['update'], $mode_result['delete']], TRUE)) {
          return Command::FAILURE;
        }
        if ($mode_result['update'] === 'not-applied' || !empty($mode_result['value_diffs'])) {
          return Command::FAILURE;
        }
      }
    }
    return Command::SUCCESS;
  }

}
