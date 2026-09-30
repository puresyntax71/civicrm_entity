<?php

namespace Drupal\civicrm_entity\Api\Write;

use Drupal\civicrm_entity\Api\Api4ActionFactoryInterface;

/**
 * API3-compatible write preparation for Mailing.
 */
class MailingWriteAdapter extends Api4WriteAdapterBase {

  /**
   * {@inheritdoc}
   */
  public function getEntity(): string {
    return 'mailing';
  }

  /**
   * {@inheritdoc}
   */
  public function prepareParams(Api4WriteRequest $request): void {
    $request->params = $this->prepareMailingValues($request->params, $request->operation, $request->actions);
  }

  /**
   * Preserves API3 Mailing optimistic-lock behavior for API4 draft CRUD.
   */
  private function prepareMailingValues(array $params, string $operation, Api4ActionFactoryInterface $actions): array {
    if ($operation === 'update' && !empty($params['id']) && !empty($params['modified_date'])) {
      $current = $actions->createAction('Mailing', 'get')
        ->addSelect('modified_date')
        ->addWhere('id', '=', (int) $params['id'])
        ->setLimit(1)
        ->execute()
        ->first();
      if ($current && strtotime((string) $current['modified_date']) > strtotime((string) $params['modified_date'])) {
        throw new \CRM_Core_Exception('Mailing has not been saved, Content maybe out of date, please refresh the page and try again', 'stale_record', [
          'error_code' => 'stale_record',
          'fields' => ['modified_date'],
        ]);
      }
      unset($params['modified_date']);
    }
    return $params;
  }

}
