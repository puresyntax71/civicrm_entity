<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Participant.
 */
class ParticipantWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'participant';
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareParticipantValues($request->params, $request->operation);
  }

  /**
   * Rejects registration against an Event template as API3 does.
   */
  private function prepareParticipantValues(array $params, string $operation): array {
    if ($operation === 'create' && !empty($params['event_id'])
      && \CRM_Core_DAO::getFieldValue('CRM_Event_DAO_Event', $params['event_id'], 'is_template')) {
      throw new \CRM_Core_Exception('Event templates are not meant to be registered.', 'event_template', [
        'fields' => ['event_id'],
      ]);
    }
    return $params;
  }

}
