<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for CustomField.
 */
class CustomFieldWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'custom_field';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'option_values',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareCustomFieldValues($request->params, $request->operation);
  }

  /**
   * Normalizes API3 CustomField option and HTML compatibility inputs.
   */
  private function prepareCustomFieldValues(array $params, string $operation): array {
    if (!empty($params['html_type'])) {
      if ($params['html_type'] === 'CheckBox' || str_starts_with($params['html_type'], 'Multi-')) {
        $params['serialize'] = 1;
      }
      $params['html_type'] = str_replace(
        ['Multi-Select', 'Select Country', 'Select State/Province'],
        'Select',
        $params['html_type'],
      );
    }
    if (isset($params['option_values']) && is_array($params['option_values'])) {
      $weight = 0;
      foreach ($params['option_values'] as $key => &$option) {
        if (!is_array($option)) {
          $option = [
            'label' => $option,
            'id' => $key,
            'is_active' => 1,
            'weight' => $weight++,
          ];
        }
        else {
          $option['id'] ??= $option['value'] ?? $key;
          $option['is_active'] ??= 1;
          $option['weight'] ??= $weight++;
        }
      }
      unset($option);
    }
    elseif ($operation === 'create'
      && empty($params['option_group_id'])
      && empty($params['option_value'])
      && in_array($params['data_type'] ?? NULL, ['String', 'Int', 'Float', 'Money'], TRUE)
      && !empty($params['html_type'])
      && $params['html_type'] !== 'Text') {
      // API3 creates an empty option group for select-style custom fields.
      $params['option_value'] = 1;
    }
    return $params;
  }

}
