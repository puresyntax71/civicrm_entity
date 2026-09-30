<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Cache;

/**
 * A reference from one CiviCRM record to another.
 */
final readonly class EntityReference {

  private function __construct(
    public string $idField,
    public ?string $targetEntityTypeId,
    public ?string $tableField,
  ) {}

  /**
   * Creates a reference whose target entity type is known up front.
   */
  public static function fixed(string $id_field, string $target_entity_type_id): self {
    return new self($id_field, $target_entity_type_id, NULL);
  }

  /**
   * Creates a reference whose target entity type is named by a sibling field.
   */
  public static function polymorphic(string $id_field, string $table_field): self {
    return new self($id_field, NULL, $table_field);
  }

  /**
   * Resolves the reference to a [entity type ID, entity ID] pair.
   */
  public function resolve(array $values): ?array {
    $id = $values[$this->idField] ?? NULL;
    if ($id === NULL || $id === '' || !is_scalar($id)) {
      return NULL;
    }

    $target = $this->targetEntityTypeId ?? $values[$this->tableField] ?? NULL;
    if (!is_string($target) || $target === '') {
      return NULL;
    }

    return [$target, (string) $id];
  }

  /**
   * Returns the record fields this reference reads.
   */
  public function fields(): array {
    return $this->tableField === NULL
      ? [$this->idField]
      : [$this->idField, $this->tableField];
  }

}
