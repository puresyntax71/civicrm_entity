<?php

namespace Drupal\Tests\civicrm_entity\Unit\Api;

/**
 * A stand-in for a configuration entity the config rewriter reads and writes.
 *
 * Views, entity displays and base field overrides are all reached through the
 * same handful of accessors, so one double serves all three and each test
 * supplies only the values its own surface reads. Not a mock: the traversal
 * mutates these objects and then the assertions read what it left behind, which
 * is easier to state against a real array than against recorded calls.
 *
 * Deliberately implements no interface. The rewriter takes these as `object`
 * precisely so it does not care whether a View, a display and an override share
 * an ancestor, and a double that had to satisfy ConfigEntityInterface would be
 * an order of magnitude larger for no more coverage.
 */
class ConfigObjectDouble {

  /**
   * Whether save() has been called and did not throw.
   */
  public bool $saved = FALSE;

  /**
   * Whether delete() has been called.
   */
  public bool $deleted = FALSE;

  /**
   * Constructs a configuration object double.
   *
   * @param string $name
   *   The configuration object name, as getConfigDependencyName() returns it.
   * @param array $values
   *   The stored values. Public so a test can assert on what was written.
   * @param \Throwable|null $throwOnSave
   *   Makes save() fail, which is how an unsaveable object is simulated.
   * @param \Closure|null $onSave
   *   Simulates a save-time mutation made by a config entity or plugin.
   */
  public function __construct(
    private readonly string $name,
    public array $values,
    private readonly ?\Throwable $throwOnSave = NULL,
    private readonly ?\Closure $onSave = NULL,
  ) {
  }

  /**
   * Returns a stored value.
   */
  public function get(string $key): mixed {
    return $this->values[$key] ?? NULL;
  }

  /**
   * Stores a value.
   */
  public function set(string $key, mixed $value): static {
    $this->values[$key] = $value;
    return $this;
  }

  /**
   * Removes a stored value.
   */
  public function __unset(string $key): void {
    unset($this->values[$key]);
  }

  /**
   * Records the save, or fails if the test asked it to.
   */
  public function save(): void {
    if ($this->onSave !== NULL) {
      ($this->onSave)($this);
    }
    if ($this->throwOnSave !== NULL) {
      throw $this->throwOnSave;
    }
    $this->saved = TRUE;
  }

  /**
   * Records the delete.
   */
  public function delete(): void {
    $this->deleted = TRUE;
  }

  /**
   * Returns the configuration entity ID.
   */
  public function id(): string {
    return $this->values['id'] ?? $this->name;
  }

  /**
   * Returns the stored values, as a config entity's export would.
   */
  public function toArray(): array {
    return $this->values;
  }

  /**
   * Returns the configuration object name.
   */
  public function getConfigDependencyName(): string {
    return $this->name;
  }

  /**
   * Returns the entity type a display or override targets.
   */
  public function getTargetEntityTypeId(): string {
    return $this->values['targetEntityType'] ?? '';
  }

  /**
   * Returns the bundle a display or override targets.
   */
  public function getTargetBundle(): string {
    return $this->values['bundle'] ?? '';
  }

  /**
   * Returns the field name an override targets.
   */
  public function getName(): string {
    return $this->values['field_name'] ?? '';
  }

}
