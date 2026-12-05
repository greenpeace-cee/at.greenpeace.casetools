<?php

/**
 * Class CRM_Casetools_APIWrappers_HandleCaseTags
 *
 * Changes case tags if exists 'tags_ids' param.
 * All tags not in 'tags_ids' param will be removed.
 *
 * If 'is_only_add_tags' is checked,
 * it will only add tags from 'tags_ids' param and don't remove tags not in 'tags_ids' param.
 *
 * Creates a 'case tag change activity' when the Case.create API is used with
 * the "track_tags_change" parameter set to TRUE.
 *
 * Activity params may be changed via the "tags_change_activity_params" parameter,
 * which is passed to Activity.create.
 */
class CRM_Casetools_APIWrappers_HandleCaseTags implements API_Wrapper {

  /**
   * @param array $apiRequest
   *
   * @return array
   */
  public function fromApiInput($apiRequest) {
    return $apiRequest;
  }

  /**
   * Update the case tags, and create a tags change activity if requested
   *
   * @param $apiRequest
   * @param $result
   *
   * @return array
   */
  public function toApiOutput($apiRequest, $result) {
    if (!$this->isShouldRun($apiRequest) || empty($result['id'])) {
      return $result;
    }

    $caseId = $apiRequest['params']['id'];
    $tagEntityTable = 'civicrm_case';
    $isOnlyAddTags = FALSE;

    if (isset($apiRequest['params']['is_only_add_tags'])) {
      $isOnlyAddTags = (bool) $apiRequest['params']['is_only_add_tags'];
    }

    $currentIds = CRM_Casetools_Utils_Tag::getTagsIds($caseId, $tagEntityTable);
    $newIds = $apiRequest['params']['tags_ids'];
    $isAddingTags = (bool) array_diff($newIds, $currentIds);
    $isRemovingTags = !$isOnlyAddTags && array_diff($currentIds, $newIds);
    if (!$isAddingTags && !$isRemovingTags) {
      return $result;
    }

    $tagsBeforeUpdate = CRM_Casetools_Utils_Tag::getTags($caseId, $tagEntityTable);
    CRM_Casetools_Utils_Tag::setTagIdsToEntity($caseId, $newIds, $tagEntityTable, $isOnlyAddTags);
    $tagsAfterUpdate = CRM_Casetools_Utils_Tag::getTags($caseId, $tagEntityTable);

    // unknown tags in tags_ids are ignored, so the tags may not have changed
    $idsAfter = CRM_Casetools_Utils_Tag::getTagsIds($caseId, $tagEntityTable);
    $isChanged = array_diff($currentIds, $idsAfter) || array_diff($idsAfter, $currentIds);

    if ($isChanged && !empty($apiRequest['params']['track_tags_change'])) {
      $activityParams = [];
      if (!empty($apiRequest['params']['tags_change_activity_params']) && is_array($apiRequest['params']['tags_change_activity_params'])) {
        $activityParams = $apiRequest['params']['tags_change_activity_params'];
      }

      $this->createTagsChangeActivity($caseId, $tagsBeforeUpdate, $tagsAfterUpdate, $activityParams);
    }

    return $result;
  }

  /**
   * Should the case tags be updated?
   *
   * @param $apiRequest
   *
   * @return bool
   */
  private function isShouldRun($apiRequest) {
    return !empty($apiRequest['params']['id'])
      && isset($apiRequest['params']['tags_ids'])
      && is_array($apiRequest['params']['tags_ids']);
  }

  /**
   * Record a tags change activity
   *
   * @param int $caseId
   * @param $tagsBeforeUpdate
   * @param $tagsAfterUpdate
   * @param array $activityParams
   */
  private function createTagsChangeActivity($caseId, $tagsBeforeUpdate, $tagsAfterUpdate, $activityParams) {
    $tagLabelsBeforeUpdate = [];
    foreach ($tagsBeforeUpdate as $tag) {
      $tagLabelsBeforeUpdate[] = $tag['label'];
    }
    $tagLabelsAfterUpdate = [];
    foreach ($tagsAfterUpdate as $tag) {
      $tagLabelsAfterUpdate[] = $tag['label'];
    }

    $subject = ts('Case id %1. Tags are changed.', [1 => $caseId]);
    $details = ts('Tags are changed from: "%1" to "%2".', [
      1 => implode(', ', $tagLabelsBeforeUpdate),
      2 => implode(', ', $tagLabelsAfterUpdate),
    ]);

    $params = [
      'case_id' => $caseId,
      'activity_type_id' => 'Change Case Tags',
      'subject' => $subject,
      'details' => $details,
    ];

    $params['target_id'] = CRM_Casetools_Utils_Case::getClientIds($caseId);
    $params = array_merge($params, $activityParams);
    civicrm_api3('Activity', 'create', $params);
  }

}
