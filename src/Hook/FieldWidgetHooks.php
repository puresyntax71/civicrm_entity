<?php

declare(strict_types=1);

namespace Drupal\civicrm_entity\Hook;

use Drupal\civicrm_entity\Entity\CivicrmEntity;
use Drupal\Component\Utility\Html;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\filter\FilterFormatRepositoryInterface;

/**
 * Hook implementations for field widgets.
 */
final class FieldWidgetHooks {

  use StringTranslationTrait;

  public function __construct(
    protected FilterFormatRepositoryInterface $filterFormatRepository,
    protected EntityTypeManagerInterface $entityTypeManager,
  ) {
  }

  /**
   * Implements hook_field_widget_single_element_WIDGET_TYPE_form_alter().
   *
   * Keeps an empty Boolean Radio custom field empty under a checkbox (punch
   * list J38). CiviCRM keeps such a value apart from No, but a checkbox
   * submits 0 unticked: saving a form unchanged stored No over every empty
   * value, and added a row to the group's table for an entity that had none.
   * The field's default widget is radios now, but a display saved before
   * keeps the checkbox. There, an unticked box over an empty value submits
   * nothing; a stored value can still be unticked to No.
   *
   * A Toggle keeps the checkbox's 0, as CiviCRM's own advcheckbox does.
   *
   * @see \Drupal\civicrm_entity\Entity\FieldDefinitionProvider::getBaseFieldDefinition()
   */
  #[Hook('field_widget_single_element_boolean_checkbox_form_alter')]
  public function booleanCheckboxFormAlter(array &$element, FormStateInterface $form_state, array $context): void {
    /** @var \Drupal\Core\Field\FieldItemListInterface $items */
    $items = $context['items'];
    $metadata = $items->getFieldDefinition()->getSetting('civicrm_entity_field_metadata');
    // API3 reads an empty value as '', which BooleanItem does not count as
    // empty.
    $value = $items->first()?->value;
    if (($metadata['data_type'] ?? NULL) === 'Boolean' && ($metadata['html_type'] ?? NULL) === 'Radio' && ($value === NULL || $value === '')) {
      $element['value']['#element_validate'][] = [self::class, 'keepEmpty'];
    }
  }

  /**
   * Submits nothing for an unticked box.
   */
  public static function keepEmpty(array &$element, FormStateInterface $form_state): void {
    if (empty($element['#value'])) {
      $form_state->setValueForElement($element, NULL);
    }
  }

  /**
   * Implements hook_field_widget_single_element_WIDGET_TYPE_form_alter().
   *
   * Edits as HTML a CiviCRM value holding markup its text editor would
   * remove (punch list J39). CiviCRM shows whatever HTML it holds, and an
   * editor drops what its format does not allow as it loads a value, so a
   * save removed that markup from CiviCRM. Through the module's widget, which
   * offers one format, that was so for a save unchanged too: core keeps an
   * unchanged value only where it offers a choice of formats.
   */
  #[Hook('field_widget_single_element_civicrm_entity_textarea_form_alter')]
  #[Hook('field_widget_single_element_text_textarea_form_alter')]
  public function textFormatFormAlter(array &$element, FormStateInterface $form_state, array $context): void {
    /** @var \Drupal\Core\Field\FieldItemListInterface $items */
    $items = $context['items'];
    $value = (string) $items->get($context['delta'])?->value;
    if ($value === '' || !$items->getEntity() instanceof CivicrmEntity) {
      return;
    }
    // The item's format is the module's setting; the module's widget allows
    // that alone.
    $format_id = $element['#format'] ?? NULL;
    $allowed = $element['#allowed_formats'] ?? [];
    if ($allowed && !in_array($format_id, $allowed, TRUE)) {
      $format_id = reset($allowed);
    }
    $format = $this->filterFormatRepository->getAllFormats()[(string) $format_id] ?? NULL;
    if (!$format || !$this->hasEditor($format->id()) || static::allowsMarkup($value, $format->getHtmlRestrictions())) {
      return;
    }
    $element['#editor'] = FALSE;
    $element['#description'] = [
      ['#markup' => $element['#description'] ?? ''],
      [
        '#prefix' => ' ',
        '#markup' => $this->t('Shown as HTML, as the %format editor would remove some of its markup.', ['%format' => $format->label()]),
      ],
    ];
  }

  /**
   * Whether a set of HTML restrictions allows all of a value's markup.
   *
   * What a format allows is what its editor keeps: Drupal requires that of
   * CKEditor 5.
   *
   * @param string $html
   *   The value.
   * @param array|false $restrictions
   *   As \Drupal\filter\FilterFormatInterface::getHtmlRestrictions() gives
   *   them: FALSE for none.
   *
   * @return bool
   *   TRUE if every element and attribute in the value is allowed.
   */
  public static function allowsMarkup(string $html, array|false $restrictions): bool {
    if ($restrictions === FALSE) {
      return TRUE;
    }
    $allowed = $restrictions['allowed'] ?? NULL;
    $global = $allowed['*'] ?? [];
    foreach ((new \DOMXPath(Html::load($html)))->query('//body//*') as $node) {
      $tag = $node->tagName;
      if (in_array($tag, $restrictions['forbidden_tags'] ?? [], TRUE) || ($allowed !== NULL && !array_key_exists($tag, $allowed))) {
        return FALSE;
      }
      foreach ($node->attributes as $attribute) {
        // `style` and `on*` are forbidden on every element.
        $everywhere = static::attributeRule($global, $attribute);
        if ($everywhere === FALSE) {
          return FALSE;
        }
        if ($allowed !== NULL && !$everywhere && !static::attributeRule($allowed[$tag], $attribute)) {
          return FALSE;
        }
      }
    }
    return TRUE;
  }

  /**
   * What an element's attribute rules say of an attribute.
   *
   * @param bool|array $rules
   *   TRUE for any attribute, FALSE for none, or rules by attribute name: TRUE
   *   for any value, FALSE for forbidden, or the values allowed.
   * @param \DOMAttr $attribute
   *   The attribute.
   *
   * @return bool|null
   *   Whether the rules allow it, or NULL if they do not name it.
   */
  protected static function attributeRule(bool|array $rules, \DOMAttr $attribute): ?bool {
    if (!is_array($rules)) {
      return $rules ?: NULL;
    }
    $values = static::findRule($rules, $attribute->name);
    if (!is_array($values)) {
      return $values;
    }
    foreach (preg_split('/\s+/', $attribute->value, -1, PREG_SPLIT_NO_EMPTY) as $token) {
      if (static::findRule($values, $token) !== TRUE) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Finds the rule for a name, or for a prefix of it, written ending in `*`.
   *
   * @see \Drupal\filter\Plugin\Filter\FilterHtml::findAllowedValue()
   */
  protected static function findRule(array $rules, string $name): bool|array|null {
    if (isset($rules[$name])) {
      return $rules[$name];
    }
    foreach ($rules as $pattern => $rule) {
      if (str_ends_with((string) $pattern, '*') && str_starts_with($name, substr((string) $pattern, 0, -1))) {
        return $rule;
      }
    }
    return NULL;
  }

  /**
   * Whether a text format has a text editor.
   */
  protected function hasEditor(string $format_id): bool {
    return $this->entityTypeManager->hasDefinition('editor')
      && $this->entityTypeManager->getStorage('editor')->load($format_id) !== NULL;
  }

}
