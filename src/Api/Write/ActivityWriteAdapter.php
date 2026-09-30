<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Activity.
 */
class ActivityWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'activity';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'assignee_contact_id',
      'target_contact_id',
      'source_contact_id',
      'case_id',
      'assignee_id',
      'target_id',
      'activity_name',
      'activity_label',
      'duration_minutes',
      'skipRecentView',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareActivityValues($request->params, $request->operation);
  }

  /**
   * Applies API3 Activity write-only semantics to Core's API4 fields.
   */
  private function prepareActivityValues(array $params, string $operation): array {
    // These two buildOptions() calls intentionally mirror API3's own
    // Activity.create, which is the behaviour this adapter exists to
    // reproduce. Core deprecates buildOptions() in favour of
    // Civi::entity()->getOptions(), but that returns option records rather
    // than API3's context-keyed name => name and value => label shapes, so
    // swapping it here would change how activity_name and activity_label
    // resolve. Migrate once there is coverage for both resolutions.
    $activityTypes = \CRM_Activity_BAO_Activity::buildOptions('activity_type_id', 'validate');
    $activityName = ucfirst((string) ($params['activity_name'] ?? ''));
    $activityLabel = (string) ($params['activity_label'] ?? '');
    if ($activityLabel !== '') {
      $activityTypes = \CRM_Activity_BAO_Activity::buildOptions('activity_type_id', 'create');
    }
    if ($activityName !== '' || $activityLabel !== '') {
      $resolvedId = array_search($activityName ?: $activityLabel, $activityTypes);
      if (!$resolvedId) {
        throw new \CRM_Core_Exception(
          $activityName !== '' ? "Invalid Activity Name : $activityName" : 'Invalid Activity Type Label',
          'invalid_activity_type',
          ['fields' => [$activityName !== '' ? 'activity_name' : 'activity_label']],
        );
      }
      if (!empty($params['activity_type_id']) && (int) $params['activity_type_id'] !== (int) $resolvedId) {
        throw new \CRM_Core_Exception('Mismatch in Activity', 'activity_type_mismatch', [
          'fields' => ['activity_type_id'],
        ]);
      }
      $params['activity_type_id'] = (int) $resolvedId;
    }
    elseif (!empty($params['activity_type_id'])) {
      // API3 resolves an option name or label supplied in a pseudoconstant
      // field, and API4 resolves it too, so rejecting anything non-numeric
      // here would be stricter than either API.
      if (!is_numeric($params['activity_type_id'])) {
        $resolvedId = array_search($params['activity_type_id'], $activityTypes, TRUE)
          ?: array_search(
            $params['activity_type_id'],
            \CRM_Activity_BAO_Activity::buildOptions('activity_type_id', 'create'),
            TRUE,
          );
        if (!$resolvedId) {
          throw new \CRM_Core_Exception('Invalid Activity Type ID', 'invalid_activity_type', [
            'fields' => ['activity_type_id'],
          ]);
        }
        $params['activity_type_id'] = (int) $resolvedId;
      }
      elseif (!array_key_exists($params['activity_type_id'], $activityTypes)) {
        throw new \CRM_Core_Exception('Invalid Activity Type ID', 'invalid_activity_type', [
          'fields' => ['activity_type_id'],
        ]);
      }
    }
    if (isset($params['duration_minutes'])) {
      if (!is_numeric($params['duration_minutes'])) {
        throw new \CRM_Core_Exception('Invalid Activity Duration (in minutes)', 'invalid_duration', [
          'fields' => ['duration_minutes'],
        ]);
      }
      // duration_minutes is a CE compatibility spelling of the stored
      // duration field; it must be written, not validated and dropped.
      if (!isset($params['duration'])) {
        $params['duration'] = $params['duration_minutes'];
      }
      elseif ((int) $params['duration'] !== (int) $params['duration_minutes']) {
        throw new \CRM_Core_Exception('Fields "duration" and "duration_minutes" are aliases and must have the same value.', 'invalid_duration', [
          'fields' => ['duration', 'duration_minutes'],
        ]);
      }
    }
    unset($params['activity_name'], $params['activity_label'], $params['duration_minutes']);
    // API3 always suppresses recently-viewed side effects for API writes.
    $params['skipRecentView'] = TRUE;

    if ($operation === 'create' && empty($params['source_contact_id'])) {
      $params['source_contact_id'] = \CRM_Core_Session::getLoggedInContactID();
    }
    // API3 only permits a case association while creating an Activity.
    if ($operation === 'update') {
      unset($params['case_id']);
    }
    return $params;
  }

}
