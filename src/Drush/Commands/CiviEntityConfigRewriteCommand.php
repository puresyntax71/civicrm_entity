<?php

namespace Drupal\civicrm_entity\Drush\Commands;

use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Api\CiviEntityConfigRewriter;
use Drupal\civicrm_entity\Api\CiviEntityConfigSnapshotManagerInterface;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Helper\Table;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Question\ConfirmationQuestion;

/**
 * Rewrites configuration when a base field name changes underneath it.
 *
 * Two jobs, because they are the same traversal. Without `--static` it rewrites
 * for a change of `api_backend`, which needs `--from` and `--to`. With
 * `--static` it applies the fixed 4.0.x -> 5.0.x Views-data renames, which no
 * mode comparison can find and which need no CiviCRM metadata.
 *
 * Reports by default and writes only with --apply, because it edits site
 * configuration and there is no undo beyond a configuration import.
 *
 * @see docs/api4-native-mode.md
 * @see docs/drush-commands.md
 */
#[AsCommand(
  name: 'civicrm-entity:config-rewrite',
  description: 'Rewrite displays, Views, overrides and indexes for a renamed base field.',
  aliases: ['ce-config-rewrite'],
)]
final class CiviEntityConfigRewriteCommand extends Command {

  use AutowireTrait;

  public function __construct(
    protected readonly CiviEntityConfigRewriter $rewriter,
    protected readonly CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected readonly CiviEntityConfigSnapshotManagerInterface $snapshots,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $modes = implode(', ', CiviEntityCapabilityRegistryInterface::MODES);
    $this
      ->addOption('from', NULL, InputOption::VALUE_REQUIRED, 'The backend the configuration was authored under: ' . $modes . '.')
      ->addOption('to', NULL, InputOption::VALUE_REQUIRED, 'The backend to rewrite it for. Defaults to the configured one.')
      ->addOption('static', NULL, InputOption::VALUE_NONE, 'Apply the fixed 4.0.x to 5.0.x Views renames instead. Needs neither --from, --to nor a working CiviCRM.')
      ->addOption('apply', NULL, InputOption::VALUE_NONE, 'Write the changes. Without this the command only reports.')
      ->addOption('entity', NULL, InputOption::VALUE_REQUIRED, 'Limit to one Drupal entity type, for example civicrm_contribution.')
      ->addOption('restore-snapshot', NULL, InputOption::VALUE_REQUIRED, 'Restore a configuration snapshot created by a previous applied rewrite.')
      ->addOption('format', NULL, InputOption::VALUE_REQUIRED, 'Output format: table or json.', 'table')
      ->addOption('force', NULL, InputOption::VALUE_NONE, 'Run even though --to is not the configured backend.');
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
    $restore = $input->getOption('restore-snapshot');
    if ($restore !== NULL) {
      return $this->restoreSnapshot($input, $output, $format, (string) $restore);
    }
    $only = $input->getOption('entity');
    $only = $only === NULL ? NULL : (string) $only;
    $apply = (bool) $input->getOption('apply');

    if ($input->getOption('static')) {
      return $this->report(
        $input,
        $output,
        $format,
        $apply,
        '4.0.x',
        '5.0.x',
        fn(): array => $this->rewriter->planStatic(NULL, $only),
        fn(): array => $this->rewriter->applyStatic(NULL, $only),
      );
    }

    $configured = $this->capabilityRegistry->getMode();
    $from = $this->mode($input->getOption('from'));
    $to = $this->mode($input->getOption('to') ?? $configured);

    if ($from === NULL) {
      $output->writeln(sprintf(
        '<error>--from is required. Name the backend the configuration was authored under: %s.</error>',
        implode(', ', CiviEntityCapabilityRegistryInterface::MODES),
      ));
      $output->writeln('<comment>For the fixed 4.0.x to 5.0.x Views renames, which are not a backend change, use --static instead.</comment>');
      return Command::INVALID;
    }
    if ($to === NULL) {
      $output->writeln('<error>--to must name a backend: ' . implode(', ', CiviEntityCapabilityRegistryInterface::MODES) . '.</error>');
      return Command::INVALID;
    }
    if ($from === $to) {
      $output->writeln('<info>--from and --to name the same backend; nothing to rewrite.</info>');
      return Command::SUCCESS;
    }
    if ($to !== $configured && !$input->getOption('force')) {
      $output->writeln($this->wrongModeMessage($to, $configured));
      return Command::FAILURE;
    }

    return $this->report(
      $input,
      $output,
      $format,
      $apply,
      $from,
      $to,
      fn(): array => $this->rewriter->plan($from, $to, $only),
      fn(): array => $this->rewriter->apply($from, $to, $only),
    );
  }

  /**
   * Reports a plan and, with --apply, performs it.
   *
   * Shared by the backend and the static paths, which differ only in which pair
   * of rewriter methods they call and what the two ends are called. Not called
   * run(): Symfony\Component\Console\Command\Command::run() is public and this
   * would override it.
   *
   * @param \Symfony\Component\Console\Input\InputInterface $input
   *   The command input, consulted for interactivity before writing.
   * @param \Symfony\Component\Console\Output\OutputInterface $output
   *   Where the report goes.
   * @param string $format
   *   Either table or json.
   * @param bool $apply
   *   TRUE to write after reporting.
   * @param string $from
   *   What the configuration was authored for, for the report.
   * @param string $to
   *   What it is being rewritten for, for the report.
   * @param callable(): array[] $plan
   *   Produces the plan rows.
   * @param callable(): array[] $write
   *   Performs the rewrite and returns the rows written.
   */
  private function report(InputInterface $input, OutputInterface $output, string $format, bool $apply, string $from, string $to, callable $plan, callable $write): int {
    $rows = $plan();
    $errors = $this->errorsIn($rows);
    $rows = $this->renamesIn($rows);
    if (!$rows && !$errors) {
      if ($format === 'json') {
        $output->writeln($this->json($from, $to, $rows, [], $errors, 'not_needed'));
        return Command::SUCCESS;
      }
      $output->writeln(sprintf('<info>No configuration is affected by %s -> %s.</info>', $from, $to));
      return Command::SUCCESS;
    }
    $orphans = array_values(array_filter($rows, static fn(array $r): bool => $r['to'] === NULL));

    if ($format === 'json') {
      if (!$apply) {
        $output->writeln($this->json($from, $to, $rows, $orphans, $errors, 'not_requested'));
        return $errors ? Command::FAILURE : Command::SUCCESS;
      }
    }
    else {
      $this->render($output, $rows);
      $output->writeln('');
      $output->writeln(sprintf(
        '%s -> %s: %d rename(s) across %d configuration object(s).',
        $from,
        $to,
        count($rows) - count($orphans),
        count(array_unique(array_column($rows, 'config'))),
      ));
      if ($orphans) {
        $output->writeln(sprintf(
          '<comment>%d entry/entries name a field %s does not have. These are reported but never removed: dropping a display component or a Views handler changes what the page shows, which is your call, not this command\'s.</comment>',
          count($orphans),
          $to,
        ));
      }
      $this->renderErrors($output, $errors);
    }

    if (!$apply) {
      $output->writeln('');
      $output->writeln('<comment>Nothing was written. Re-run with --apply to make these changes.</comment>');
      return $errors ? Command::FAILURE : Command::SUCCESS;
    }
    if (!$this->confirm($input, $output, count($rows) - count($orphans))) {
      if ($format === 'json') {
        $output->writeln($this->json($from, $to, $rows, $orphans, $errors, 'declined'));
      }
      else {
        $output->writeln('<comment>Aborted. Nothing was written.</comment>');
      }
      return Command::SUCCESS;
    }

    $snapshotId = $this->snapshots->create();
    $written = $write();
    $errors = $this->errorsIn($written);
    $written = $this->renamesIn($written);
    $writtenRenames = count(array_filter($written, static fn(array $r): bool => $r['to'] !== NULL));
    if ($format === 'json') {
      $output->writeln($this->json($from, $to, $rows, $orphans, $this->errorsIn($rows), 'completed', $written, $errors, $snapshotId));
    }
    else {
      $output->writeln(sprintf('<info>Rewrote %d field reference(s).</info>', $writtenRenames));
      $this->renderSnapshot($output, $snapshotId);
      $this->renderErrors($output, $errors);
    }
    return $errors ? Command::FAILURE : Command::SUCCESS;
  }

  /**
   * Separates the rows describing an object that could not be rewritten.
   *
   * @return array[]
   *   The error rows.
   */
  private function errorsIn(array $rows): array {
    return array_values(array_filter($rows, static fn(array $r): bool => ($r['location'] ?? '') === 'error'));
  }

  /**
   * Separates the rows describing a rename.
   *
   * @return array[]
   *   Everything that is not an error row.
   */
  private function renamesIn(array $rows): array {
    return array_values(array_filter($rows, static fn(array $r): bool => ($r['location'] ?? '') !== 'error'));
  }

  /**
   * Builds the machine-readable report.
   *
   * `errors` is always present, so a caller can test for it without having to
   * know whether this run was capable of producing one.
   */
  private function json(string $from, string $to, array $rows, array $orphans, array $errors, string $status, ?array $written = NULL, ?array $writeErrors = NULL, ?string $snapshotId = NULL): string {
    $plan = [
      'from' => $from,
      'to' => $to,
      'renames' => count($rows) - count($orphans),
      'without_counterpart' => count($orphans),
      'rows' => $rows,
      'errors' => $errors,
    ];
    $report = ['plan' => $plan, 'applied' => ['status' => $status]];
    if ($written !== NULL) {
      $report['applied']['rows'] = $written;
      $report['applied']['errors'] = $writeErrors ?? [];
    }
    if ($snapshotId !== NULL) {
      $report['applied']['snapshot_id'] = $snapshotId;
    }
    return json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);
  }

  /**
   * Restores a configuration snapshot without invoking rewrite validation.
   */
  private function restoreSnapshot(InputInterface $input, OutputInterface $output, string $format, string $id): int {
    foreach (['from', 'to', 'entity'] as $option) {
      if ($input->getOption($option) !== NULL) {
        $output->writeln('<error>--restore-snapshot cannot be combined with rewrite options.</error>');
        return Command::INVALID;
      }
    }
    foreach (['static', 'apply', 'force'] as $option) {
      if ($input->getOption($option)) {
        $output->writeln('<error>--restore-snapshot cannot be combined with rewrite options.</error>');
        return Command::INVALID;
      }
    }
    if (!$this->snapshots->exists($id)) {
      $output->writeln(sprintf('<error>Snapshot %s does not exist.</error>', $id));
      return Command::INVALID;
    }
    if (!$this->confirmRestore($input, $output, $id)) {
      $output->writeln('<comment>Aborted. Nothing was restored.</comment>');
      return Command::SUCCESS;
    }
    $this->snapshots->restore($id);
    if ($format === 'json') {
      $output->writeln(json_encode(['restored_snapshot' => $id], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
    }
    else {
      $table = new Table($output);
      $table->setHeaders(['Snapshot ID', 'Result']);
      $table->addRow([$id, 'Restored']);
      $table->render();
    }
    return Command::SUCCESS;
  }

  /**
   * Asks before restoring a snapshot, unless the caller is not interactive.
   */
  private function confirmRestore(InputInterface $input, OutputInterface $output, string $id): bool {
    if (!$input->isInteractive()) {
      return TRUE;
    }
    $output = $this->errorOutput($output);
    $output->writeln('');
    $output->writeln('<comment>This imports saved site configuration and removes later changes.</comment>');
    $helper = $this->getHelper('question');
    return (bool) $helper->ask($input, $output, new ConfirmationQuestion(
      sprintf('Restore snapshot %s? [y/N] ', $id),
      FALSE,
    ));
  }

  /**
   * Renders the snapshot ID created for an applied rewrite.
   */
  private function renderSnapshot(OutputInterface $output, string $id): void {
    $table = new Table($output);
    $table->setHeaders(['Snapshot ID']);
    $table->addRow([$id]);
    $table->render();
  }

  /**
   * Accepts a backend name, tolerating dashes for underscores.
   */
  private function mode(mixed $value): ?string {
    if ($value === NULL) {
      return NULL;
    }
    $value = str_replace('-', '_', strtolower((string) $value));
    return in_array($value, CiviEntityCapabilityRegistryInterface::MODES, TRUE) ? $value : NULL;
  }

  /**
   * Explains why --to has to be the configured backend.
   *
   * The order matters, and getting it wrong quietly undoes the work.
   * EntityDisplayBase::init() fills in a component for every configurable base
   * field missing from both `content` and `hidden`, so renaming a component
   * while the old name is still a base field makes Drupal add the old one back
   * beside the new one on the next load.
   */
  private function wrongModeMessage(string $to, string $configured): string {
    return sprintf('<error>--to is %s but the site is running %s.</error>', $to, $configured) . PHP_EOL
      . 'Switch api_backend first, then rewrite. Renaming a display component while the old name is still a base field makes Drupal re-add the old component beside the new one, because a configurable base field missing from both content and hidden gets a default put back. Displays will look wrong between the switch and this command; that is the right order.'
      . PHP_EOL . 'Pass --force to run anyway, or --static if you meant the fixed 4.0.x to 5.0.x Views renames, which are not a backend change.';
  }

  /**
   * Asks before writing, unless the caller is not interactive.
   */
  private function confirm(InputInterface $input, OutputInterface $output, int $count): bool {
    if (!$input->isInteractive()) {
      return TRUE;
    }
    $output = $this->errorOutput($output);
    $output->writeln('');
    $output->writeln('<comment>This edits site configuration and cannot be undone from here. Export your configuration first if you have not.</comment>');
    $helper = $this->getHelper('question');
    return (bool) $helper->ask($input, $output, new ConfirmationQuestion(
      sprintf('Rewrite %d field reference(s)? [y/N] ', $count),
      FALSE,
    ));
  }

  /**
   * Sends interactive output away from machine-readable command output.
   */
  private function errorOutput(OutputInterface $output): OutputInterface {
    return $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
  }

  /**
   * Renders the planned changes.
   */
  private function render(OutputInterface $output, array $rows): void {
    $table = new Table($output);
    $table->setHeaders(['Configuration', 'Entity type', 'Location', 'From', 'To']);
    foreach ($rows as $row) {
      $table->addRow([
        $row['config'],
        $row['entity_type'],
        $row['location'],
        $row['from'],
        $row['to'] ?? '(no counterpart)',
      ]);
    }
    $table->render();
  }

  /**
   * Renders the objects that could not be rewritten.
   *
   * Printed after the rest rather than instead of it: the traversal finishes
   * everything it can, so the report of what worked is still worth having.
   */
  private function renderErrors(OutputInterface $output, array $errors): void {
    if (!$errors) {
      return;
    }
    $output->writeln('');
    $output->writeln(sprintf('<error>%d configuration object(s) could not be rewritten.</error>', count($errors)));
    $table = new Table($output);
    $table->setHeaders(['Configuration', 'Error']);
    foreach ($errors as $error) {
      $table->addRow([$error['config'], $error['error'] ?? '']);
    }
    $table->render();
  }

}
