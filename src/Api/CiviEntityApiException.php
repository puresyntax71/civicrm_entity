<?php

namespace Drupal\civicrm_entity\Api;

/**
 * Normalized exception for CiviCRM Entity API operations.
 */
class CiviEntityApiException extends \RuntimeException {

  /**
   * Original numeric or symbolic CiviCRM error code.
   */
  protected readonly int|string $errorCode;

  /**
   * Constructs a normalized API exception.
   */
  public function __construct(
    string $message,
    protected readonly string $backend,
    protected readonly string $entity,
    protected readonly string $action,
    protected readonly array $fieldErrors = [],
    int|string $code = 0,
    ?\Throwable $previous = NULL,
  ) {
    $this->errorCode = $code;
    parent::__construct($message, is_int($code) ? $code : 0, $previous);
  }

  /**
   * Gets the backend which produced the failure.
   */
  public function getBackend(): string {
    return $this->backend;
  }

  /**
   * Gets the requested CiviCRM entity.
   */
  public function getEntity(): string {
    return $this->entity;
  }

  /**
   * Gets the normalized action name.
   */
  public function getAction(): string {
    return $this->action;
  }

  /**
   * Gets validation errors keyed by stable field name.
   */
  public function getFieldErrors(): array {
    return $this->fieldErrors;
  }

  /**
   * Gets the original numeric or symbolic CiviCRM error code.
   */
  public function getErrorCode(): int|string {
    return $this->errorCode;
  }

}
