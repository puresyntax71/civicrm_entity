<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for ActionSchedule.
 */
class ActionScheduleWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'action_schedule';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'mapping_id',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareActionScheduleValues($request->params);
  }

  /**
   * Resolves a mapping name to the key CiviCRM's mapping registry is keyed by.
   *
   * `civicrm_action_schedule.mapping_id` is a varchar, and the registry keys
   * core's mappings by a legacy integer -- 1 for activity_type, 3 for event --
   * while newer ones use a string, 'contribpage'. API3 coerced a mapping
   * *name* to its key; API4 stores whatever it is given, and stores it
   * unvalidated: neither API offers 'activity_type' in getoptions, but API4
   * accepts it.
   *
   * The result is a scheduled reminder CiviCRM cannot run.
   * CRM_Core_BAO_ActionSchedule::getMapping('activity_type') returns NULL, so
   * every consumer of the mapping -- including the cron job that sends the
   * reminders -- skips the record silently.
   *
   * Recorded as B10 in docs/outstanding-punch-list.md.
   */
  private function prepareActionScheduleValues(array $params): array {
    if (!isset($params['mapping_id']) || $params['mapping_id'] === '') {
      return $params;
    }
    $supplied = (string) $params['mapping_id'];
    $mappings = \CRM_Core_BAO_ActionSchedule::getMappings();
    if (array_key_exists($supplied, $mappings)) {
      return $params;
    }
    foreach ($mappings as $key => $mapping) {
      if ($mapping->getName() === $supplied) {
        $params['mapping_id'] = $key;
        return $params;
      }
    }
    if (is_numeric($supplied)) {
      // A numeric key the registry does not currently list is most likely a
      // mapping whose component is disabled. That is the caller's business,
      // and storing it keeps the record round-trippable once it is enabled.
      return $params;
    }
    throw new \CRM_Core_Exception(
      sprintf("'%s' is not a scheduled reminder mapping. Expected one of: %s.", $supplied, implode(', ', array_keys($mappings))),
      'invalid_mapping_id',
      ['error_code' => 'invalid_mapping_id', 'fields' => ['mapping_id']],
    );
  }

}
