<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Relationship.
 */
class RelationshipWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'relationship';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'is_current_employer',
      'relationship_type',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareRelationshipValues($request->params);
  }

  /**
   * Resolves API3's deprecated Relationship relationship_type input.
   */
  private function prepareRelationshipValues(array $params): array {
    if (empty($params['relationship_type_id']) && !empty($params['relationship_type'])) {
      foreach (\CRM_Core_PseudoConstant::relationshipType('name') as $id => $names) {
        if (\CRM_Utils_Array::key(ucfirst((string) $params['relationship_type']), $names)) {
          $params['relationship_type_id'] = $id;
        }
      }
    }
    unset($params['relationship_type']);
    return $params;
  }

}
