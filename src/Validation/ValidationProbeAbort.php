<?php

namespace Drupal\civicrm_entity\Validation;

/**
 * Internal sentinel which stops an API4 write after validation events.
 */
final class ValidationProbeAbort extends \RuntimeException {
}
