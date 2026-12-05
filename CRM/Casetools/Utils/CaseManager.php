<?php

class CRM_Casetools_Utils_CaseManager {

  /**
   * Case id
   *
   * @var int
   */
  protected $caseId;

  /**
   * Relationship type info for case manager
   *
   * @var array
   */
  protected $relationshipTypeInfo;

  /**
   * Case client id
   *
   * @var int
   */
  protected $clientId;

  /**
   * CRM_Casetools_Utils_CaseManager constructor.
   * @param $caseId
   */
  public function __construct($caseId) {
    if (empty($caseId)) {
      throw new CRM_Core_Exception('Case id is empty.', 'case_does_not_exist');
    }

    if (!CRM_Casetools_Utils_Case::getCase($caseId)) {
      throw new CRM_Core_Exception('Case does not exist.', 'case_does_not_exist');
    }
    $this->caseId = $caseId;

    //TODO handle when client is multiple (now it gets the last client id)
    $clientIds = CRM_Casetools_Utils_Case::getClientIds($caseId);
    $clientContactId = end($clientIds);
    if (empty($clientContactId)) {
      throw new CRM_Core_Exception('Cannot retrieve case client id.', 'cannot_retrieve_case_client_id');
    }
    $this->clientId = $clientContactId;

    $caseType = CRM_Case_BAO_Case::getCaseType($this->caseId, 'name');
    if (empty($caseType)) {
      throw new CRM_Core_Exception('Cannot retrieve case type.', 'cannot_retrieve_case_type');
    }

    $this->relationshipTypeInfo = CRM_Casetools_Utils_Settings::getCaseManagerRelationshipTypeInfo($caseType);
    if (empty($this->relationshipTypeInfo)) {
      throw new CRM_Core_Exception(
        'Cannot retrieve relationship type info for case manager. Looks like something wrong with case settings.',
        'cannot_retrieve_manager_relationship_type'
      );
    }
  }

  /**
   * Gets relationship type info for case manager
   *
   * @return array
   */
  public function getCaseManagerRelationshipTypeInfo() {
    return $this->relationshipTypeInfo;
  }

  /**
   * Get case manger contact ids
   *
   * @return array
   */
  public function getCaseManagerContactIds() {
    $managersIds = [];
    $managerRoleQuery = "
      SELECT civicrm_contact.id as casemanager_id, civicrm_contact.sort_name as casemanager
      FROM civicrm_contact
      LEFT JOIN civicrm_relationship ON (civicrm_relationship." . $this->relationshipTypeInfo['manager_column_name'] . " = civicrm_contact.id
      AND civicrm_relationship.relationship_type_id = %1) AND civicrm_relationship.is_active
      LEFT JOIN civicrm_case ON civicrm_case.id = civicrm_relationship.case_id
      WHERE civicrm_case.id = %2 AND is_active = 1";

    $dao = CRM_Core_DAO::executeQuery($managerRoleQuery, [
      1 => [$this->relationshipTypeInfo['manager_relationship_type_id'], 'Integer'],
      2 => [$this->caseId, 'Integer'],
    ]);

    while ($dao->fetch()) {
      $managersIds[] = (int) $dao->casemanager_id;
    }

    return $managersIds;
  }

  /**
   * Sets managers to case
   *
   * @param $newManagerIds
   *
   * @return array
   */
  public function setManagerIds($newManagerIds) {
    $this->validateNewManagerIds($newManagerIds);
    $currentManagerIds = $this->getCaseManagerContactIds();
    $neededToSetManagerIds = array_diff($newManagerIds, $currentManagerIds);
    $neededToUnsetManagerIds = array_diff($currentManagerIds, $newManagerIds);

    foreach ($neededToSetManagerIds as $managerContactId) {
      $this->setManager($managerContactId, $this->clientId);
    }

    foreach ($neededToUnsetManagerIds as $managerContactId) {
      $this->unsetManager($managerContactId, $this->clientId);
    }

    return [
      'managers_before_update' => $currentManagerIds,
      'managers_after_update' => $newManagerIds,
      'added_manager_ids' => $neededToSetManagerIds,
      'removed_manager_ids' => $neededToUnsetManagerIds,
    ];
  }

  /**
   * Validates manager ids
   *
   * @param $newManagerIds
   */
  private function validateNewManagerIds($newManagerIds) {
    if (!is_array($newManagerIds)) {
      throw new CRM_Core_Exception('Manager contact ids have to be array.', 'wrong_format');
    }

    foreach ($newManagerIds as $managerContactId) {
      $exists = \Civi\Api4\Contact::get(FALSE)
        ->addSelect('id')
        ->addWhere('id', '=', $managerContactId)
        ->execute()
        ->count();
      if (!$exists) {
        throw new CRM_Core_Exception('Manager contact(id = ' . $managerContactId . ') does not exist', 'manager_contact_id_does_not_exist');
      }
    }
  }

  /**
   * Set manager to case
   *
   * @param $newManagerContactId
   * @param $clientContactId
   */
  private function setManager($newManagerContactId, $clientContactId) {
    $relationship = self::findRelationship($newManagerContactId, $clientContactId);

    if (empty($relationship)) {
      \Civi\Api4\Relationship::create(FALSE)
        ->addValue('relationship_type_id', $this->relationshipTypeInfo['manager_relationship_type_id'])
        ->addValue('case_id', $this->caseId)
        ->addValue($this->relationshipTypeInfo['manager_column_name'], $newManagerContactId)
        ->addValue($this->relationshipTypeInfo['client_column_name'], $clientContactId)
        ->execute();
    }
    elseif (!$relationship['is_active']) {
      $this->setRelationshipActive($relationship['id'], TRUE);
    }
  }

  /**
   * Unset manager on case
   *
   * @param $managerContactId
   * @param $clientContactId
   */
  private function unsetManager($managerContactId, $clientContactId) {
    $relationship = self::findRelationship($managerContactId, $clientContactId);
    if (!empty($relationship['id']) && $relationship['is_active']) {
      $this->setRelationshipActive($relationship['id'], FALSE);
    }
  }

  private function setRelationshipActive(int $relationshipId, bool $isActive): void {
    \Civi\Api4\Relationship::update(FALSE)
      ->addWhere('id', '=', $relationshipId)
      ->addValue('is_active', $isActive)
      ->execute();
  }

  /**
   * Finds case manager relationship
   *
   * @param $managerContactId
   * @param $clientContactId
   *
   * @return array
   */
  private function findRelationship($managerContactId, $clientContactId) {
    return \Civi\Api4\Relationship::get(FALSE)
      ->addSelect('id', 'is_active')
      ->addWhere($this->relationshipTypeInfo['manager_column_name'], '=', $managerContactId)
      ->addWhere($this->relationshipTypeInfo['client_column_name'], '=', $clientContactId)
      ->addWhere('relationship_type_id', '=', $this->relationshipTypeInfo['manager_relationship_type_id'])
      ->addWhere('case_id', '=', $this->caseId)
      ->execute()
      ->first() ?? [];
  }

}
