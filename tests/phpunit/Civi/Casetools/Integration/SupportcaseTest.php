<?php

namespace Civi\Casetools\Integration;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * supportcase's use of casetools, through supportcase's own APIs
 *
 * @group headless
 */
class SupportcaseTest extends CasetoolsTestCase {

  protected function setUp(): void {
    parent::setUp();
    $this->requireExtension('supportcase');
    $this->setUpCase('support_case');
  }

  public function testUpdateCaseInfo(): void {
    $managerId = $this->createContact(['first_name' => 'Case', 'last_name' => 'Manager']);
    $tagId = $this->createCaseTag('casetools test tag');

    civicrm_api3('SupportcaseManageCase', 'update_case_info', [
      'case_id' => $this->caseId,
      'status_id' => $this->getCaseStatusId('spam'),
    ]);
    civicrm_api3('SupportcaseManageCase', 'update_case_info', [
      'case_id' => $this->caseId,
      'new_case_manager_ids' => [$managerId],
    ]);
    civicrm_api3('SupportcaseManageCase', 'update_case_info', [
      'case_id' => $this->caseId,
      'tags_ids' => [$tagId],
    ]);

    $case = \Civi\Api4\CiviCase::get(FALSE)
      ->addSelect('status_id:name', 'end_date')
      ->addWhere('id', '=', $this->caseId)
      ->execute()
      ->single();
    $this->assertEquals('spam', $case['status_id:name']);
    // "spam" is in the Closed grouping, only casetools sets the end date
    $this->assertEquals(date('Y-m-d'), $case['end_date']);
    $this->assertCount(1, $this->getCaseActivities($this->caseId, 'Change Case Status'));

    $this->assertEquals([$managerId], \CRM_Supportcase_Utils_CaseManager::getCaseManagerContactIds($this->caseId));
    $this->assertCount(1, $this->getCaseActivities($this->caseId, 'Reassigned Case'));

    $this->assertEquals([$tagId], array_values(\CRM_Core_BAO_EntityTag::getTag($this->caseId, 'civicrm_case')));
    $this->assertCount(1, $this->getCaseActivities($this->caseId, 'Change Case Tags'));
  }

  public function testChangeClient(): void {
    $newClientId = $this->createContact(['first_name' => 'New', 'last_name' => 'Client']);
    civicrm_api3('SupportcaseManageCase', 'change_client', [
      'case_id' => $this->caseId,
      'new_case_client_id' => $newClientId,
    ]);
    $this->assertEquals([$newClientId], \Civi\Api4\CaseContact::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->execute()
      ->column('contact_id'));
    $this->assertCount(1, $this->getCaseActivities($this->caseId, 'Reassigned Case'));
  }

  public function testQuickActionAddsTag(): void {
    $existingTagId = $this->createCaseTag('casetools existing tag');
    civicrm_api3('Case', 'create', ['id' => $this->caseId, 'tags_ids' => [$existingTagId]]);

    // applying it again doesn't change anything
    foreach ([1, 2] as $i) {
      civicrm_api3('SupportcaseQuickAction', 'apply_no_sms', [
        'case_id' => $this->caseId,
        'contact_ids' => [$this->clientId],
      ]);
    }

    $noSmsTagId = \CRM_Supportcase_Utils_Tags::getTagId(\CRM_Supportcase_Install_Entity_Tag::DO_NOT_SMS);
    $this->assertEquals(
      $this->sorted([$existingTagId, $noSmsTagId]),
      $this->sorted(\CRM_Core_BAO_EntityTag::getTag($this->caseId, 'civicrm_case'))
    );
    $this->assertCount(1, $this->getCaseActivities($this->caseId, 'Change Case Tags'));
  }

  public function testFastTaskChangeStatus(): void {
    $otherCaseId = $this->createCase($this->clientId, 'support_case');
    civicrm_api3('SupportcaseFastTask', 'change_status', [
      'case_ids' => "{$this->caseId},{$otherCaseId}",
      'status' => 'Closed',
    ]);
    foreach ([$this->caseId, $otherCaseId] as $caseId) {
      $activities = $this->getCaseActivities($caseId, 'Change Case Status');
      $this->assertCount(1, $activities);
      $this->assertEquals('Case status changed from Ongoing to Resolved', $activities[0]['subject']);
    }
  }

}
