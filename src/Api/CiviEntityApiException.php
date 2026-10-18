<?php

namespace Drupal\civicrm_entity\Api;

use Civi\API\Exception\UnauthorizedException;

/**
 * Normalized exception for CiviCRM Entity API operations.
 */
class CiviEntityApiException extends \RuntimeException {

  /**
   * CiviCRM's error code for a refused permission.
   *
   * @see \CRM_Core_Exception::UNAUTHORIZED
   */
  private const string UNAUTHORIZED = 'unauthorized';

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

  /**
   * Whether CiviCRM refused the operation for lack of permission.
   *
   * CiviCRM answers so only when CiviCRM Entity has it check permissions. A
   * read refused this way is what the current user may not see, not a fault.
   */
  public function isUnauthorized(): bool {
    return self::isUnauthorizedThrowable($this);
  }

  /**
   * Whether a failure, or one that caused it, is CiviCRM refusing permission.
   *
   * API4 throws `UnauthorizedException`; API3 reports the same refusal with
   * the error code `unauthorized`, which this exception keeps.
   */
  public static function isUnauthorizedThrowable(?\Throwable $throwable): bool {
    for (; $throwable; $throwable = $throwable->getPrevious()) {
      $code = match (TRUE) {
        $throwable instanceof self => $throwable->errorCode,
        method_exists($throwable, 'getErrorCode') => $throwable->getErrorCode(),
        default => NULL,
      };
      if ($throwable instanceof UnauthorizedException || $code === self::UNAUTHORIZED) {
        return TRUE;
      }
    }
    return FALSE;
  }

}
