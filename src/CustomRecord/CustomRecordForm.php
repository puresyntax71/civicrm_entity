<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\CustomRecord;

use Drupal\civicrm_entity\Form\CivicrmEntityForm;
use Drupal\Core\Entity\EntityInterface;
use Drupal\Core\Form\FormStateInterface;

/**
 * Adds and edits a record of a multi-record custom group.
 *
 * A record belongs to one parent. The add form takes it from `?entity_id=`,
 * as the "Add" action on the parent's page passes it, and then fixes it; an
 * existing record's parent is always fixed. Saving returns to the parent.
 *
 * @see \Drupal\civicrm_entity\Plugin\Validation\Constraint\CustomRecordConstraintValidator
 */
class CustomRecordForm extends CivicrmEntityForm {

  /**
   * {@inheritdoc}
   */
  public function form(array $form, FormStateInterface $form_state) {
    $fixed = !$this->entity->isNew();
    $requested = $this->getRequest()->query->get('entity_id');
    if (!$fixed && $this->entity->get('entity_id')->isEmpty() && is_scalar($requested) && ctype_digit((string) $requested)) {
      $this->entity->set('entity_id', (int) $requested);
      $fixed = TRUE;
    }

    $form = parent::form($form, $form_state);
    if ($fixed && isset($form['entity_id']['widget'])) {
      $form['entity_id']['#disabled'] = TRUE;
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   *
   * Create access is decided without a parent, by the group alone; the
   * parent chosen here must allow the account to update it.
   *
   * @see \Drupal\civicrm_entity\CustomRecord\CustomRecordAccessHandler::checkCreateAccess()
   */
  public function validateForm(array &$form, FormStateInterface $form_state) {
    $entity = parent::validateForm($form, $form_state);
    $parent = $entity->get('entity_id')->entity;
    if ($parent instanceof EntityInterface && !$parent->access('update')) {
      $form_state->setErrorByName('entity_id', $this->t('You may not change the records of %parent.', [
        '%parent' => $parent->label(),
      ]));
    }
    return $entity;
  }

  /**
   * {@inheritdoc}
   */
  public function save(array $form, FormStateInterface $form_state): int {
    $result = parent::save($form, $form_state);
    $parent = $this->entity->get('entity_id')->entity;
    if ($parent instanceof EntityInterface && $parent->hasLinkTemplate('canonical')) {
      $form_state->setRedirectUrl($parent->toUrl());
    }
    return $result;
  }

}
