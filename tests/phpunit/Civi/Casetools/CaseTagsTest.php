<?php

namespace Civi\Casetools;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * Case tags: Case.create with tags_ids (CRM_Casetools_APIWrappers_HandleCaseTags)
 *
 * @group headless
 */
class CaseTagsTest extends CasetoolsTestCase {

  /**
   * Tag IDs by name
   *
   * @var int[]
   */
  private $tagIds = [];

  protected function setUp(): void {
    parent::setUp();
    $this->setUpCase();
    foreach (['Red', 'Green', 'Blue'] as $name) {
      $this->tagIds[$name] = $this->createCaseTag("casetools $name");
    }
    $this->tagIds['ContactOnly'] = $this->createCaseTag('casetools contact only', ['civicrm_contact']);
  }

  public function testReplaceTags(): void {
    $this->setTags(['Red', 'Green']);
    $this->assertEquals($this->ids(['Red', 'Green']), $this->getTagIds());
    $redEntityTagId = $this->getEntityTagId('Red');
    $this->setTags(['Red', 'Blue']);
    $this->assertEquals($this->ids(['Red', 'Blue']), $this->getTagIds());
    $this->assertEquals($redEntityTagId, $this->getEntityTagId('Red'), 'Kept tags are not removed and re-added');
    $this->setTags(['Blue']);
    $this->assertEquals($this->ids(['Blue']), $this->getTagIds());
    $this->setTags([]);
    $this->assertEquals([], $this->getTagIds());
  }

  public function testOnlyAddTags(): void {
    $this->setTags(['Red']);
    // supportcase's quick actions add a single tag this way
    $this->setTags(['Red', 'Green'], ['is_only_add_tags' => 1]);
    $this->assertEquals($this->ids(['Red', 'Green']), $this->getTagIds());
    $this->assertEquals(2, \Civi\Api4\EntityTag::get(FALSE)
      ->addWhere('entity_table', '=', 'civicrm_case')
      ->addWhere('entity_id', '=', $this->caseId)
      ->execute()
      ->count(), 'Existing tags should not be added twice');
  }

  /**
   * Unknown tags and tags not used for cases are ignored.
   */
  public function testInvalidTagsAreIgnored(): void {
    $this->setTags(['Red', 'ContactOnly'], [], [$this->getUnusedId('civicrm_tag')]);
    $this->assertEquals($this->ids(['Red']), $this->getTagIds());
  }

  public function testTrackedChangeCreatesActivity(): void {
    $this->setTags(['Red']);
    $this->setTags(['Green', 'Blue'], [
      'track_tags_change' => 1,
      'tags_change_activity_params' => ['subject' => 'Custom subject'],
    ]);

    $activities = $this->getCaseActivities($this->caseId, 'Change Case Tags');
    $this->assertCount(1, $activities);
    $this->assertEquals('Custom subject', $activities[0]['subject']);
    $this->assertEquals('Tags are changed from: "casetools Red" to "casetools Green, casetools Blue".', $activities[0]['details']);
    $this->assertEquals([$this->clientId], $this->getActivityContactIds($activities[0]['id'], 'Activity Targets'));

    $this->setTags([], ['track_tags_change' => 1]);
    $activities = $this->getCaseActivities($this->caseId, 'Change Case Tags');
    $this->assertCount(2, $activities);
    $this->assertEquals("Case id {$this->caseId}. Tags are changed.", $activities[1]['subject']);
  }

  /**
   * No activity without the flag, or if the tags don't change: same tags in
   * any order, or only adding tags the case already has.
   */
  public function testNoActivity(): void {
    $this->setTags(['Red', 'Green']);
    $this->setTags(['Red', 'Green'], ['track_tags_change' => 1]);
    $this->setTags(['Green', 'Red'], ['track_tags_change' => 1]);
    $this->setTags(['Green'], ['track_tags_change' => 1, 'is_only_add_tags' => 1]);
    // supportcase's UI sends strings
    civicrm_api3('Case', 'create', [
      'id' => $this->caseId,
      'tags_ids' => array_map('strval', $this->ids(['Red', 'Green'])),
      'track_tags_change' => 1,
    ]);
    $this->assertCount(0, $this->getCaseActivities($this->caseId, 'Change Case Tags'));
    $this->assertEquals($this->ids(['Red', 'Green']), $this->getTagIds());
  }

  private function setTags(array $names, array $params = [], array $extraIds = []): void {
    $ids = array_map(function ($name) {
      return $this->tagIds[$name];
    }, $names);
    civicrm_api3('Case', 'create', $params + [
      'id' => $this->caseId,
      'tags_ids' => array_merge($ids, $extraIds),
    ]);
  }

  private function ids(array $names): array {
    $ids = array_map(function ($name) {
      return $this->tagIds[$name];
    }, $names);
    return $this->sorted($ids);
  }

  private function getEntityTagId(string $name): int {
    return \Civi\Api4\EntityTag::get(FALSE)
      ->addWhere('entity_table', '=', 'civicrm_case')
      ->addWhere('entity_id', '=', $this->caseId)
      ->addWhere('tag_id', '=', $this->tagIds[$name])
      ->execute()
      ->single()['id'];
  }

  private function getTagIds(): array {
    $ids = \Civi\Api4\EntityTag::get(FALSE)
      ->addWhere('entity_table', '=', 'civicrm_case')
      ->addWhere('entity_id', '=', $this->caseId)
      ->execute()
      ->column('tag_id');
    return $this->sorted($ids);
  }

}
