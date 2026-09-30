<?php

namespace Drupal\civicrm_entity\Api\Write;

/**
 * API3-compatible write preparation for Membership.
 */
class MembershipWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'membership';
  }

  /**
   * {@inheritdoc}
   */
  public function getAdapterFields(): array {
    return [
      'skipStatusCal',
      'num_terms',
    ];
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareMembershipValues($request->params, $request->operation);
  }

  /**
   * Restores API3's update default while retaining Core's API4 CRUD flow.
   */
  private function prepareMembershipValues(array $params, string $operation): array {
    if ($operation === 'create' && !empty($params['membership_type_id'])) {
      $dates = \CRM_Member_BAO_MembershipType::getDatesForMembershipType(
        $params['membership_type_id'],
        $params['join_date'] ?? NULL,
        $params['start_date'] ?? NULL,
        $params['end_date'] ?? NULL,
        $params['num_terms'] ?? 1,
      );
    }
    elseif ($operation === 'update' && !empty($params['id']) && !empty($params['num_terms'])) {
      $dates = \CRM_Member_BAO_MembershipType::getRenewalDatesForMembershipType(
        $params['id'],
        NULL,
        $params['membership_type_id'] ?? NULL,
        $params['num_terms'],
      );
    }
    foreach (($dates ?? []) as $date => $value) {
      if (in_array($date, ['join_date', 'start_date', 'end_date'], TRUE) && empty($params[$date])) {
        $params[$date] = $value;
      }
    }
    if ($operation === 'update' && !array_key_exists('skipStatusCal', $params)) {
      $params['skipStatusCal'] = 1;
    }
    return $params;
  }

}
