<?php

class CRM_Casetools_Utils_Case {

  /**
   * Cache for case statuses
   *
   * @var array|null
   */
  protected static $caseStatuses = null;

  /**
   * Gets case statuses from database
   *
   * @return array
   */
  public static function getStatusesFromDb() {
    return \Civi\Api4\OptionValue::get(FALSE)
      ->addSelect('value', 'grouping')
      ->addWhere('option_group_id:name', '=', 'case_status')
      ->execute()
      ->getArrayCopy();
  }

  /**
   * Gets a case, including trashed cases
   *
   * @param int $caseId
   *
   * @return array|null
   */
  public static function getCase($caseId) {
    return \Civi\Api4\CiviCase::get(FALSE)
      ->addSelect('id', 'status_id')
      ->addWhere('id', '=', $caseId)
      ->addWhere('is_deleted', 'IN', [TRUE, FALSE])
      ->execute()
      ->first();
  }

  /**
   * Gets the client contact IDs of a case
   *
   * @param int $caseId
   *
   * @return int[]
   */
  public static function getClientIds($caseId) {
    return \Civi\Api4\CaseContact::get(FALSE)
      ->addSelect('contact_id')
      ->addWhere('case_id', '=', $caseId)
      ->addOrderBy('id')
      ->execute()
      ->column('contact_id');
  }

  /**
   * Gets case statuses from cache(if exist)
   *
   * @return array
   */
  public static function getStatuses() {
    if (!isset(self::$caseStatuses)) {
      self::$caseStatuses = self::getStatusesFromDb();
    }

    return self::$caseStatuses;
  }

  /**
   * Gets case statuses where grouping is Opened
   *
   * @return array
   */
  public static function getOpenedStatusesValues() {
    $values = [];
    foreach (self::getStatuses() as $status) {
      if ($status['grouping'] == 'Opened') {
        $values[] = $status['value'];
      }
    }

    return $values;
  }

  /**
   * Gets case statuses where grouping is Closed
   *
   * @return array
   */
  public static function getClosedStatusesValues() {
    $values = [];
    foreach (self::getStatuses() as $status) {
      if ($status['grouping'] == 'Closed') {
        $values[] = $status['value'];
      }
    }

    return $values;
  }

}
