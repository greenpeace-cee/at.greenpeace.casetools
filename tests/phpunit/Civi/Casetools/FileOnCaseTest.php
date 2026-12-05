<?php

namespace Civi\Casetools;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * API3 Activity.fileoncase (deprecated)
 *
 * @group headless
 */
class FileOnCaseTest extends CasetoolsTestCase {

  /**
   * @var int
   */
  private $activityId;

  /**
   * CaseActivity post hooks seen during the test
   *
   * @var array
   */
  private $postHooks = [];

  protected function setUp(): void {
    parent::setUp();
    $this->setUpCase();
    $this->activityId = \Civi\Api4\Activity::create(FALSE)
      ->addValue('activity_type_id:name', 'Meeting')
      ->addValue('source_contact_id', $this->clientId)
      ->addValue('target_contact_id', [$this->clientId])
      ->execute()
      ->single()['id'];
    $this->collectDeprecations();
  }

  public function hook_civicrm_post($op, $objectName, $objectId, &$objectRef) {
    if ($objectName === 'CaseActivity') {
      $this->postHooks[] = [$op, $objectId, $objectRef->case_id, $objectRef->activity_id];
    }
  }

  /**
   * @dataProvider idParamProvider
   */
  public function testFileOnCase(string $idParam): void {
    $result = civicrm_api3('Activity', 'fileoncase', [
      $idParam => $this->activityId,
      'case_id' => $this->caseId,
    ]);

    $caseActivity = \Civi\Api4\CaseActivity::get(FALSE)
      ->addWhere('activity_id', '=', $this->activityId)
      ->execute()
      ->single();
    $this->assertEquals($this->caseId, $caseActivity['case_id']);
    $this->assertEquals($caseActivity['id'], $result['id']);
    $this->assertEquals($this->activityId, $result['values'][$result['id']]['activity_id']);
    $this->assertEquals([['create', $caseActivity['id'], $this->caseId, $this->activityId]], $this->postHooks);
    $this->assertCount(1, $this->deprecations);
    $this->assertStringStartsWith('API3 Activity.fileoncase is deprecated, use API4 CaseActivity.create.', $this->deprecations[0]);
  }

  public static function idParamProvider(): array {
    return [
      'id' => ['id'],
      'activity_id alias' => ['activity_id'],
    ];
  }

  public function testAlreadyFiledFails(): void {
    civicrm_api3('Activity', 'fileoncase', ['id' => $this->activityId, 'case_id' => $this->caseId]);
    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('Activity is already filed on this case');
    civicrm_api3('Activity', 'fileoncase', ['id' => $this->activityId, 'case_id' => $this->caseId]);
  }

  public function testUnknownActivityFails(): void {
    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('Cannot find activity');
    civicrm_api3('Activity', 'fileoncase', ['id' => $this->getUnusedId('civicrm_activity'), 'case_id' => $this->caseId]);
  }

}
