<?php

class CRM_Casetools_Utils_Tag {

  /**
   * Gets tags ids connected to the entity
   *
   * @param $entityId
   * @param $entityTableName
   * @return array
   */
  public static function getTagsIds($entityId, $entityTableName) {
    if (empty($entityId) || empty($entityTableName)) {
      return [];
    }

    $entityTagIds = CRM_Core_BAO_EntityTag::getTag($entityId, $entityTableName);
    $preparedEntityTagIds = [];

    if (!empty($entityTagIds)) {
      foreach ($entityTagIds as $entityTagId) {
        $preparedEntityTagIds[] = $entityTagId;
      }
    }

    return $preparedEntityTagIds;
  }

  /**
   * Gets available tags for entity
   * @param $entityTableName
   * @return array
   */
  public static function getAvailableTags($entityTableName) {
    if (empty($entityTableName)) {
      return [];
    }

    $preparedAvailableTags = [];
    $availableTags = CRM_Core_BAO_Tag::getTagsUsedFor($entityTableName, FALSE);

    if (!empty($availableTags)) {
      foreach ($availableTags as $tagId => $availableTag) {
        $preparedAvailableTags[$tagId] = [
          'id' => $tagId,
          'name' => $availableTag['name'],
          'description' => $availableTag['description'],
          'color' => $availableTag['color'],
        ];
      }
    }

    return $preparedAvailableTags;
  }

  /**
   * Gets tags data connected to the entity
   *
   * @param $entityId
   * @param $entityTableName
   * @return array
   */
  public static function getTags($entityId, $entityTableName) {
    if (empty($entityId) || empty($entityTableName)) {
      return [];
    }

    $availableTags = self::getAvailableTags($entityTableName);
    $tagsIds = self::getTagsIds($entityId, $entityTableName);
    $tags = [];

    foreach ($tagsIds as $tagId) {
      if (!empty($availableTags[$tagId])) {
        $tags[] = $availableTags[$tagId];
      }
    }

    return $tags;
  }

  /**
   * Is entity's tag exist
   *
   * @param $entityTagId
   * @param $entityTableName
   * @return bool
   */
  public static function isTagExist($entityTagId, $entityTableName) {
    if (empty($entityTagId) || empty($entityTableName)) {
      return FALSE;
    }

    return (bool) \Civi\Api4\Tag::get(FALSE)
      ->addSelect('id')
      ->addWhere('id', '=', $entityTagId)
      ->addWhere('used_for', 'CONTAINS', $entityTableName)
      ->execute()
      ->count();
  }

  /**
   * Remove tags from the entity
   *
   * @param int $entityId
   * @param string $entityTableName
   * @param array $tagIds
   */
  public static function removeTags($entityId, $entityTableName, array $tagIds) {
    if (empty($tagIds)) {
      return;
    }
    \Civi\Api4\EntityTag::delete(FALSE)
      ->addWhere('entity_table', '=', $entityTableName)
      ->addWhere('entity_id', '=', $entityId)
      ->addWhere('tag_id', 'IN', $tagIds)
      ->execute();
  }

  /**
   * Sets list of tags ids to the entity
   *
   * @param $entityId
   * @param $newTagsIds
   * @param $entityTableName
   * @param bool $isOnlyAddTags
   */
  public static function setTagIdsToEntity($entityId, $newTagsIds, $entityTableName, $isOnlyAddTags = FALSE) {
    if (!$isOnlyAddTags) {
      $removedTagIds = array_diff(self::getTagsIds($entityId, $entityTableName), $newTagsIds);
      self::removeTags($entityId, $entityTableName, $removedTagIds);
    }

    $entityIds = [$entityId];

    // addEntitiesToTag() skips tags the entity already has
    foreach ($newTagsIds as $tagId) {
      if (self::isTagExist($tagId, $entityTableName)) {
        CRM_Core_BAO_EntityTag::addEntitiesToTag($entityIds, $tagId, $entityTableName, FALSE);
      }
    }
  }

}
