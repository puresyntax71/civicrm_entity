<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Plugin\Validation\Constraint;

use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\Core\Validation\Attribute\Constraint;
use Symfony\Component\Validator\Constraint as SymfonyConstraint;

/**
 * A record of a multi-record custom group belongs where its group says.
 *
 * @see \Drupal\civicrm_entity\Plugin\Validation\Constraint\CustomRecordConstraintValidator
 */
#[Constraint(
  id: 'CivicrmCustomRecord',
  label: new TranslatableMarkup('CiviCRM custom record', [], ['context' => 'Validation']),
  type: 'entity',
)]
class CustomRecordConstraint extends SymfonyConstraint {

  /**
   * The parent is not one the group extends.
   */
  public string $parentMismatch = '%group does not apply to %parent.';

  /**
   * The parent already has as many records as the group allows.
   */
  public string $limitReached = '%parent already has %max %group records, the most the group allows.';

  /**
   * An existing record was given another parent.
   */
  public string $parentChanged = 'A %group record cannot be moved to another record.';

}
