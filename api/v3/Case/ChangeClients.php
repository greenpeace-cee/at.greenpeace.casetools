<?php

use Civi\Api4\Activity;
use Civi\Api4\ActivityContact;
use Civi\Api4\CaseActivity;
use Civi\Api4\CaseContact;

/**
 * Case.change_clients API specification (optional)
 * This is used for documentation and validation.
 *
 * @param array $spec description of fields supported by this API call
 *
 * @see https://docs.civicrm.org/dev/en/latest/framework/api-architecture/
 */
function _civicrm_api3_case_change_clients_spec(&$spec) {
  $spec['id'] = [
    'name'         => 'id',
    'title'        => 'Case ID',
    'type'         => CRM_Utils_Type::T_INT,
    'api.required' => 1,
  ];

  $spec['client_id'] = [
    'name'         => 'client_id',
    'title'        => 'Client IDs',
    'type'         => CRM_Utils_Type::T_INT,
    'api.required' => 1,
  ];
}

/**
 * Case.change_clients API
 *
 * @param array $params
 *
 * @return array
 *   API result descriptor
 *
 * @see civicrm_api3_create_success
 *
 * @throws CRM_Core_Exception
 */
function civicrm_api3_case_change_clients($params)
{
  if (is_array($params['client_id'])) {
    throw new CRM_Core_Exception('No multi-client cases implemented.', 'no_multi_client');
  }

  $return_values = [
    'id' => $params['id'],
    'client_id' => $params['client_id'],
    'rows' => [],
  ];

  // API3 only wraps create/delete/submit actions in a transaction. Use a
  // savepoint, so a failure doesn't roll back the caller's transaction.
  $transaction = new CRM_Core_Transaction(TRUE);
  try {
    $return_values['rows'][] = change_clients_single_row($params['id'], (int) $params['client_id']);
  }
  catch (Throwable $e) {
    $transaction->rollback()->commit();
    throw $e;
  }
  $transaction->commit();

  return civicrm_api3_create_success($return_values, $params, 'Case', 'change_clients');
}

/**
 * Change client single row (one client)
 *
 * @param $case_id
 * @param $client_id
 * @return array
 * @throws CRM_Core_Exception
 */
function change_clients_single_row($case_id, $client_id) : array
{
  $return_values = [
    'activity_id' => [],
    'activity_contact' => [],
    'relationship' => [],
  ];
  try {
    $case_contact = CaseContact::get(FALSE)
      ->addSelect('id', 'contact_id')
      ->addWhere('case_id', '=', $case_id)
      ->addOrderBy('id')
      ->execute()
      ->first();
    if (!$case_contact) {
      throw new CRM_Core_Exception("Case {$case_id} has no client");
    }
    $current_client_id = $case_contact['contact_id'];
    CaseContact::delete(FALSE)
      ->addWhere('id', '=', $case_contact['id'])
      ->execute();
    CaseContact::create(FALSE)
      ->addValue('case_id', $case_id)
      ->addValue('contact_id', $client_id)
      ->execute();
  }
  catch (CRM_Core_Exception $e) {
    throw new CRM_Core_Exception('CaseContact change failed: ' . $e->getMessage());
  }
  $return_values['activity_id'] = change_clients_get_case_activities($case_id);
  try {
    foreach ($return_values['activity_id'] as $activity_id) {
      $return_values['activity_contact'] = array_merge(
        $return_values['activity_contact'],
        change_clients_update_activity_contacts($activity_id, $current_client_id, $client_id)
      );
    }
  }
  catch (CRM_Core_Exception $e) {
    throw new CRM_Core_Exception('ActivityContact update failed: ' . $e->getMessage());
  }
  $return_values['relationship'] = change_clients_change_case_relationships($case_id, $current_client_id, $client_id);
  $return_values['reassigned_case_activity'] = change_clients_add_reassigned_activity($case_id, $current_client_id, $client_id);
  return $return_values;
}

/**
 * Get case activities associated to the case
 *
 * @param $case_id
 * @return array
 */
function change_clients_get_case_activities($case_id): array
{
  $case_activity_ids = [];
  $case_activity_query = "
      SELECT civicrm_case_activity.activity_id
      FROM civicrm_case_activity
      WHERE civicrm_case_activity.case_id = %1";
  $dao = CRM_Core_DAO::executeQuery($case_activity_query, [
    1 => [$case_id, 'Integer'],
  ]);
  while ($dao->fetch()) {
    $case_activity_ids[] = (int) $dao->activity_id;
  }
  return $case_activity_ids;
}

/**
 * Update activity contact to new client
 *
 * If the new client already has the same role on the activity, the old
 * client's record is deleted instead.
 *
 * @param $activity_id
 * @param $current_client_id
 * @param $new_client_id
 * @return array
 * @throws CRM_Core_Exception
 */
function change_clients_update_activity_contacts($activity_id, $current_client_id, $new_client_id): array
{
  $activity_contacts = ActivityContact::get(FALSE)
    ->addSelect('id', 'record_type_id')
    ->addWhere('activity_id', '=', $activity_id)
    ->addWhere('contact_id', '=', $current_client_id)
    ->execute();

  $new_client_record_types = ActivityContact::get(FALSE)
    ->addSelect('id', 'record_type_id')
    ->addWhere('activity_id', '=', $activity_id)
    ->addWhere('contact_id', '=', $new_client_id)
    ->execute()
    ->indexBy('record_type_id')
    ->column('id');

  $activity_contact_ids = [];

  foreach ($activity_contacts as $activity_contact) {
    $existing_id = $new_client_record_types[$activity_contact['record_type_id']] ?? NULL;
    if ($existing_id == $activity_contact['id']) {
      // the new client is the old client
      $activity_contact_ids[] = $existing_id;
      continue;
    }
    if ($existing_id) {
      ActivityContact::delete(FALSE)
        ->addWhere('id', '=', $activity_contact['id'])
        ->execute();
      $activity_contact_ids[] = $existing_id;
      continue;
    }
    ActivityContact::update(FALSE)
      ->addWhere('id', '=', $activity_contact['id'])
      ->addValue('contact_id', $new_client_id)
      ->execute();
    $activity_contact_ids[] = $activity_contact['id'];
  }

  return $activity_contact_ids;
}

/**
 * Move the case manager relationships (of the case type's manager role) to
 * the new client
 *
 * @param $case_id
 * @param $current_client_id
 * @param $new_client_id
 *
 * @return array
 * @throws \CRM_Core_Exception
 */
function change_clients_change_case_relationships($case_id, $current_client_id, $new_client_id): array {
  $caseType = CRM_Case_BAO_Case::getCaseType($case_id, 'name');
  $managerInfo = CRM_Casetools_Utils_Settings::getCaseManagerRelationshipTypeInfo($caseType);
  if (empty($managerInfo)) {
    return [];
  }
  $result = \Civi\Api4\Relationship::update(FALSE)
    ->addWhere('case_id', '=', $case_id)
    ->addWhere('relationship_type_id', '=', $managerInfo['manager_relationship_type_id'])
    ->addWhere($managerInfo['client_column_name'], '=', $current_client_id)
    ->addValue($managerInfo['client_column_name'], $new_client_id)
    ->execute()
    ->getArrayCopy();
  return array_column($result, 'id');
}

function change_clients_add_reassigned_activity($case_id, $current_client_id, $new_client_id): array {
  return Activity::create(FALSE)
    ->addValue('activity_type_id:name', 'Reassigned Case')
    ->addValue('source_contact_id', CRM_Core_Session::singleton()->getLoggedInContactID())
    ->addValue('subject', ts(
      'Case %1 reassigned client from contact id %2 to contact id %3.',
      [
        1 => $case_id,
        2 => $current_client_id,
        3 => $new_client_id,
      ]
    ))
    ->addValue('activity_date_time', 'now')
    ->addValue('status_id:name', 'Completed')
    ->addChain('case_activity', CaseActivity::create()
      ->addValue('activity_id', '$id')
      ->addValue('case_id', $case_id)
    )
    ->execute()
    ->first();
}
