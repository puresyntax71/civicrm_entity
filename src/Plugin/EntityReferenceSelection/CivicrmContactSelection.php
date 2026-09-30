<?php

namespace Drupal\civicrm_entity\Plugin\EntityReferenceSelection;

use Drupal\Core\Entity\Attribute\EntityReferenceSelection;
use Drupal\Core\Entity\Plugin\EntityReferenceSelection\DefaultSelection;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Contact selection for entity reference fields.
 *
 * This class used to force every match to the `=` operator, because API3
 * treated `display_name = 'foo'` as a wildcard search while rejecting LIKE on
 * that field. API4 does not: `=` is an exact match there, so the override
 * turned every contact autocomplete into a field that offered no suggestions
 * and rejected anything but a contact's exact full name. It affected every
 * entity reference to a contact, not only custom fields.
 *
 * Earlier CiviCRM 6.19 measurements showed `CONTAINS` works in the three
 * retained backend modes and
 * `=` only works in `api3`, so the operator the caller asked for is simply
 * passed through.
 *
 * The class remains, with no behaviour of its own, so that the plugin ID keeps
 * resolving: `default:civicrm_contact` is the ID core derives for an
 * entity-type-specific default handler, and a site can have it written into an
 * exported `field.field.*` as `handler: default:civicrm_contact`. Removing the
 * plugin would break that configuration on update.
 *
 * @see \Drupal\Core\Entity\Plugin\EntityReferenceSelection\DefaultSelection
 */
#[EntityReferenceSelection(
  id: "default:civicrm_contact",
  label: new TranslatableMarkup("CiviCRM Contact selection"),
  entity_types: ["civicrm_contact"],
  group: "default",
  weight: 1
)]
class CivicrmContactSelection extends DefaultSelection {

}
