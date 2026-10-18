<?php

namespace Drupal\civicrm_entity\Drush\Commands;

use Drupal\civicrm_entity\Api\CiviEntityAudit;
use Drupal\civicrm_entity\Update\CiviEntityTypeInstaller;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Reports API3/API4 availability, certification, routing, and schema drift.
 */
#[AsCommand(
  name: 'civicrm-entity:api-audit',
  description: 'Audit CiviCRM Entity API3/API4 compatibility and routing.',
  aliases: ['ce-api-audit'],
)]
final class CiviEntityApiAuditCommand extends Command {

  use AutowireTrait;

  public function __construct(
    protected readonly CiviEntityAudit $audit,
    protected readonly CiviEntityTypeInstaller $entityTypeInstaller,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption('fields', NULL, InputOption::VALUE_NEGATABLE, 'Include API3/API4 field drift.', TRUE)
      ->addOption('accept-reviewed-schema', NULL, InputOption::VALUE_NONE, 'Accept the current base-field schema for the selected CiviCRM Entity types.')
      ->addOption('install-missing', NULL, InputOption::VALUE_NONE, 'Install CiviCRM Entity types missing from Drupal\'s recorded definitions.')
      ->addOption('entity-types', NULL, InputOption::VALUE_REQUIRED, 'Comma-separated CiviCRM Entity IDs to accept.')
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
    $acceptance = NULL;
    if ($input->getOption('accept-reviewed-schema')) {
      $entityTypes = $input->getOption('entity-types');
      if (!$this->confirmAcceptance($input, $output)) {
        if ($format === 'table') {
          $output->writeln('<comment>Aborted. Nothing was written.</comment>');
        }
        else {
          $acceptance = ['status' => 'declined'];
        }
      }
      else {
        $acceptance = $this->audit->acceptReviewedSchema($entityTypes === NULL
          ? NULL
          : array_map('trim', explode(',', $entityTypes)));
        if ($acceptance['invalid']) {
          $message = 'Unknown or non-CiviCRM Entity type IDs: ' . implode(', ', $acceptance['invalid']) . '.';
          if ($format === 'json') {
            $output->writeln(json_encode(['error' => $message], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
          }
          else {
            $output->writeln('<error>' . $message . '</error>');
          }
          return Command::INVALID;
        }
      }
    }
    $installation = NULL;
    if ($input->getOption('install-missing')) {
      $installation = $this->confirmInstallation($input, $output)
        ? $this->entityTypeInstaller->installMissing()
        : ['status' => 'declined'];
    }
    $rows = $this->audit->getRows((bool) $input->getOption('fields'));
    $recordRows = $this->audit->getCustomRecordRows();
    if ($format === 'json') {
      $report = [
        'summary' => $this->summarize($rows),
        'entities' => $rows,
        'custom_record_types' => $recordRows,
        'reviewed_schema_acceptance' => $acceptance,
      ];
      if ($installation !== NULL) {
        $report['missing_entity_installation'] = $installation;
      }
      $output->writeln(json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
      return $this->installationStatus($installation);
    }
    $tableRows = [];
    foreach ($rows as $row) {
      $tableRows[] = [
        $row['status'],
        $row['reviewed_schema_status'] ?? 'unreviewed',
        $row['entity_type'],
        $row['api4'],
        implode(',', $row['api4_types']),
        $row['provider'] . ':' . $row['provider_status'],
        $row['registered'] ? 'yes' : 'no',
        $row['backends']['get'],
        $row['backends']['create'],
        $row['backends']['update'],
        $row['backends']['delete'],
        implode(',', $row['unknown_configuration_fields']),
        implode(',', $row['missing_from_manifest'] ?? []),
        $this->formatReviewedSchemaChanges($row['reviewed_schema_changes'] ?? []),
        implode(',', $row['missing_from_api4']),
        implode(',', $row['api4_adapter_fields']),
        implode(',', $row['unadapted_missing_from_api4']),
        implode(',', $row['api4_extras']),
      ];
    }
    (new Table($output))
      ->setHeaders([
        'Status', 'Reviewed schema', 'Drupal entity', 'API4', 'API4 types', 'Provider',
        'Registered', 'Get', 'Create', 'Update', 'Delete',
        'Config drift', 'Missing in manifest', 'Field type drift',
        'Missing in API4', 'CE adapters',
        'Unadapted missing', 'API4 extras',
      ])
      ->setRows($tableRows)
      ->render();
    if ($recordRows) {
      (new Table($output))
        ->setHeaders(['Record type', 'Group', 'Parent', 'Table', 'Fields', 'Installed', 'Pages'])
        ->setRows(array_map(static fn(array $row): array => [
          $row['entity_type'],
          $row['group'],
          $row['parent'],
          $row['table'],
          $row['fields'],
          match ($row['installed']) {
            TRUE => 'yes',
            FALSE => 'no',
            default => 'unknown',
          },
          $row['pages'] ? 'yes' : 'no',
        ], $recordRows))
        ->render();
      $output->writeln(sprintf('%d record types of multi-record custom groups. A cache rebuild installs the new ones.', count($recordRows)));
    }
    $summary = $this->summarize($rows);
    if ($acceptance !== NULL) {
      $output->writeln('Accepted reviewed schema for: ' . implode(', ', $acceptance['accepted']) . '.');
    }
    $output->writeln(sprintf(
      '%d entities; %d API4; %d API3-only; %d unregistered; '
      . '%d metadata errors; %d configuration drift; %d incomplete manifest; '
      . '%d field-type drift; %d unreviewed schema; %d reviewed-schema drift.',
      $summary['entities'],
      $summary['api4_entities'],
      $summary['api3_only_entities'],
      $summary['unregistered_entities'],
      $summary['metadata_errors'],
      $summary['configuration_drift_entities'],
      $summary['manifest_incomplete_entities'],
      $summary['field_type_drift_entities'],
      $summary['unreviewed_schema_entities'],
      $summary['reviewed_schema_drift_entities'],
    ));
    $this->renderInstallation($output, $installation);
    return $this->installationStatus($installation);
  }

  /**
   * Asks before advancing a reviewed schema baseline.
   */
  private function confirmAcceptance(InputInterface $input, OutputInterface $output): bool {
    if (!$input->isInteractive()) {
      return TRUE;
    }
    return (bool) $this->getHelper('question')->ask($input, $output, new ConfirmationQuestion(
      'Accept the current reviewed schema baseline? [y/N] ',
      FALSE,
    ));
  }

  /**
   * Asks before installing entity type definitions.
   */
  private function confirmInstallation(InputInterface $input, OutputInterface $output): bool {
    if (!$input->isInteractive()) {
      return TRUE;
    }
    return (bool) $this->getHelper('question')->ask($input, $output, new ConfirmationQuestion(
      'Install missing CiviCRM Entity types? [y/N] ',
      FALSE,
    ));
  }

  /**
   * Renders an explicit missing-entity installation result.
   */
  private function renderInstallation(OutputInterface $output, ?array $installation): void {
    if ($installation === NULL) {
      return;
    }
    if (($installation['status'] ?? NULL) === 'declined') {
      $output->writeln('Missing CiviCRM Entity type installation declined.');
      return;
    }
    $rows = [];
    foreach ($installation['installed'] as $entityTypeId) {
      $rows[] = [$entityTypeId, 'installed', ''];
    }
    foreach ($installation['failed'] as $entityTypeId => $error) {
      $rows[] = [$entityTypeId, 'failed', $error];
    }
    (new Table($output))
      ->setHeaders(['Drupal entity', 'Installation', 'Error'])
      ->setRows($rows)
      ->render();
  }

  /**
   * Returns failure only after an explicit installation report was rendered.
   */
  private function installationStatus(?array $installation): int {
    return $installation !== NULL && !empty($installation['failed'])
      ? Command::FAILURE
      : Command::SUCCESS;
  }

  /**
   * Builds concise audit totals from entity rows.
   */
  private function summarize(array $rows): array {
    return [
      'entities' => count($rows),
      'api4_entities' => count(array_filter($rows, static fn(array $row): bool => $row['api4_available'])),
      'api3_only_entities' => count(array_filter($rows, static fn(array $row): bool => !$row['api4_available'])),
      'unregistered_entities' => count(array_filter($rows, static fn(array $row): bool => !$row['registered'])),
      'metadata_errors' => count(array_filter($rows, static fn(array $row): bool => (bool) $row['field_error'])),
      'configuration_drift_entities' => count(array_filter($rows, static fn(array $row): bool => (bool) $row['unknown_configuration_fields'])),
      'manifest_incomplete_entities' => count(array_filter($rows, static fn(array $row): bool => (bool) ($row['missing_from_manifest'] ?? []))),
      'field_type_drift_entities' => count(array_filter($rows, static fn(array $row): bool => (bool) ($row['field_type_drift'] ?? []))),
      'unreviewed_schema_entities' => count(array_filter($rows, static fn(array $row): bool => ($row['reviewed_schema_status'] ?? '') === 'unreviewed')),
      'reviewed_schema_drift_entities' => count(array_filter($rows, static fn(array $row): bool => ($row['reviewed_schema_status'] ?? '') === 'drift')),
    ];
  }

  /**
   * Formats reviewed-schema changes for the human-readable table.
   */
  private function formatReviewedSchemaChanges(array $changes): string {
    $formatted = [];
    foreach ($changes['added'] ?? [] as $field) {
      $formatted[] = $field . ' added';
    }
    foreach ($changes['removed'] ?? [] as $field) {
      $formatted[] = $field . ' removed';
    }
    foreach ($changes['changed'] ?? [] as $field => $dimensions) {
      foreach ($dimensions as $dimension => $values) {
        $formatted[] = $field . ' ' . $dimension . ' ' . $values['before'] . ' => ' . $values['after'];
      }
    }
    return implode(', ', $formatted);
  }

}
