<?php

namespace Drupal\civicrm_entity\Drush\Commands;

use Drupal\civicrm_entity\Api\Api3EntityClient;
use Drupal\civicrm_entity\Api\CiviEntityCapabilityRegistryInterface;
use Drupal\civicrm_entity\Schema\CiviEntitySchemaManifest;
use Drupal\civicrm_entity\SupportedEntities;
use Drush\Commands\AutowireTrait;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Regenerates the frozen CE base-field manifest from live API3 metadata.
 *
 * The manifest supplies fallback fields when no live API can describe an
 * entity, plus API3-era names for aliases and configuration auditing. Generate
 * it when coverage detects drift so disabling a component preserves its base
 * fields.
 */
#[AsCommand(
  name: 'civicrm-entity:generate-manifest',
  description: 'Regenerate the frozen CiviCRM Entity base-field manifest.',
  aliases: ['ce-gen-manifest'],
)]
final class CiviEntityGenerateManifestCommand extends Command {

  use AutowireTrait;

  public function __construct(
    protected readonly CiviEntityCapabilityRegistryInterface $capabilityRegistry,
    protected readonly Api3EntityClient $api3Client,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this->addOption('output', NULL, InputOption::VALUE_REQUIRED, 'Write the generated PHP array to this file instead of stdout.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $this->api3Client->initialize();
    $lines = [];
    $errors = [];
    foreach (array_keys($this->capabilityRegistry->getDefinitions()) as $entity) {
      try {
        $fields = $this->api3Client->getFields($entity, 'create');
      }
      catch (\Throwable $throwable) {
        $errors[] = sprintf('%s: %s', $entity, $throwable->getMessage());
        continue;
      }
      // CiviCRM Entity overrides some field metadata before base fields are
      // built; the manifest must record the effective result, not the raw
      // API3 answer.
      // @see \Drupal\civicrm_entity\Entity\CivicrmEntity::baseFieldDefinitions()
      $overrides = SupportedEntities::getInfo()['civicrm_' . $entity]['fields'] ?? [];
      $signatures = [];
      foreach ($fields as $key => $field) {
        if (!empty($overrides[$key])) {
          $field = $overrides[$key] + $field;
        }
        $name = $field['name'] ?? (string) $key;
        if (preg_match('/^custom_\d+$/', $name)) {
          // Custom fields stay site-defined and are admitted by identity.
          continue;
        }
        $signatures[$key] = $this->signature($name, $field);
      }
      $lines[] = $this->renderEntity($entity, $signatures);
    }

    $php = "  private const array FIELDS = [\n" . implode('', $lines) . "  ];\n";
    if ($path = $input->getOption('output')) {
      file_put_contents($path, $php);
      $output->writeln(sprintf('Wrote %d entities to %s.', count($lines), $path));
    }
    else {
      $output->write($php);
    }
    foreach ($errors as $error) {
      $output->writeln('<error>' . $error . '</error>');
    }
    $output->writeln(sprintf(
      '<info>Manifest version %s; %d entities; %d errors.</info>',
      CiviEntitySchemaManifest::VERSION,
      count($lines),
      count($errors),
    ));
    return $errors ? Command::FAILURE : Command::SUCCESS;
  }

  /**
   * Extracts the keys which determine the derived Drupal base field.
   *
   * Deliberately excluded: api.required (CivicrmEntity::baseFieldDefinitions()
   * overrides it from SupportedEntities), and title/description, which are
   * display metadata rather than schema identity.
   *
   * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::getBaseFieldDefinition()
   */
  private function signature(string $name, array $field): array {
    $signature = ['type' => (int) ($field['type'] ?? 0)];
    if (!empty($field['FKClassName'])) {
      $signature['FKClassName'] = $field['FKClassName'];
    }
    elseif ($name === 'contact_id' && ($field['title'] ?? '') === 'Case Client') {
      // The field definition provider infers this FK from the API3 title.
      // Record the effective reference so it does not depend on a label.
      $signature['FKClassName'] = 'CRM_Contact_DAO_Contact';
    }
    if (!empty($field['pseudoconstant'])) {
      $signature['pseudoconstant'] = TRUE;
    }
    if (($field['data_type'] ?? NULL) === 'ContactReference') {
      $signature['data_type'] = 'ContactReference';
      if (!empty($field['serialize'])) {
        $signature['serialize'] = TRUE;
      }
    }
    // CheckBox only changes the derived field on the T_STRING branch, where
    // it makes the field multi-valued with custom storage.
    $htmlType = $field['html_type'] ?? $field['html']['type'] ?? NULL;
    if ($htmlType === 'CheckBox' && $signature['type'] === \CRM_Utils_Type::T_STRING) {
      $signature['html_type'] = 'CheckBox';
    }
    if (in_array($signature['type'], [
      \CRM_Utils_Type::T_TEXT,
      \CRM_Utils_Type::T_LONGTEXT,
      \CRM_Utils_Type::T_BLOB,
    ], TRUE)) {
      $signature['civicrm_entity_text_format'] = $this->isRichText($name, $field) ? 'rich' : 'plain';
      if (isset($field['rows']) && (int) $field['rows'] !== 5) {
        $signature['rows'] = (int) $field['rows'];
      }
    }
    return $signature;
  }

  /**
   * Resolves the historical rich-text heuristic once, at generation time.
   */
  private function isRichText(string $name, array $field): bool {
    if (($field['html']['type'] ?? NULL) === 'RichTextEditor'
      || ($field['html_type'] ?? NULL) === 'RichTextEditor') {
      return TRUE;
    }
    if (!empty($field['description']) && str_contains($field['description'], 'Text and html allowed.')) {
      return TRUE;
    }
    return $name === 'details' && ($field['entity'] ?? '') === 'Case';
  }

  /**
   * Renders one entity block as PHP source.
   */
  private function renderEntity(string $entity, array $signatures): string {
    $php = sprintf("    '%s' => [\n", $entity);
    foreach ($signatures as $key => $signature) {
      $line = sprintf("      '%s' => %s,", $key, $this->renderSignature($signature));
      // Drupal's coding standard caps array declarations at 120 columns.
      $php .= (strlen($line) <= 120 ? $line : $this->renderWrapped($key, $signature)) . "\n";
    }
    return $php . "    ],\n";
  }

  /**
   * Renders a signature across several lines when it is too long.
   */
  private function renderWrapped(string $key, array $signature): string {
    $php = sprintf("      '%s' => [\n", $key);
    foreach ($signature as $name => $value) {
      $php .= sprintf(
        "        '%s' => %s,\n",
        $name,
        match (TRUE) {
          is_bool($value) => $value ? 'TRUE' : 'FALSE',
          is_int($value) => (string) $value,
          default => "'" . $value . "'",
        },
      );
    }
    return $php . '      ],';
  }

  /**
   * Renders one field signature, collapsing type-only fields to a scalar.
   */
  private function renderSignature(array $signature): string {
    if (count($signature) === 1) {
      return (string) $signature['type'];
    }
    $parts = [];
    foreach ($signature as $key => $value) {
      $parts[] = sprintf(
        "'%s' => %s",
        $key,
        match (TRUE) {
          is_bool($value) => $value ? 'TRUE' : 'FALSE',
          is_int($value) => (string) $value,
          default => "'" . $value . "'",
        },
      );
    }
    return '[' . implode(', ', $parts) . ']';
  }

}
