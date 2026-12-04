<?php

namespace Civi\Casetools;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * Case.create with track_status_change (CRM_Casetools_APIWrappers_CaseStatus)
 *
 * @group headless
 */
class CaseStatusTrackingTest extends CasetoolsTestCase {

  protected function setUp(): void {
    parent::setUp();
    $this->createCaseType();
    $this->clientId = $this->createContact(['first_name' => 'Case', 'last_name' => 'Client']);
    // new cases are not tracked
    $this->caseId = $this->createCase($this->clientId, 'casetools_test', ['track_status_change' => TRUE]);
  }

  public function testStatusChangeCreatesActivity(): void {
    civicrm_api3('Case', 'create', [
      'id' => $this->caseId,
      'status_id' => 'Urgent',
      'track_status_change' => TRUE,
    ]);

    $activities = $this->getCaseActivities($this->caseId, 'Change Case Status');
    $this->assertCount(1, $activities);
    $this->assertEquals('Case status changed from Ongoing to Urgent', $activities[0]['subject']);
    $this->assertEquals([$this->clientId], $this->getActivityContactIds($activities[0]['id'], 'Activity Targets'));
    $this->assertEquals([$this->userContactId], $this->getActivityContactIds($activities[0]['id'], 'Activity Source'));
  }

  /**
   * Status changes as consumers send them
   *
   * @dataProvider consumerCallProvider
   */
  public function testConsumerCalls(string $from, string $to, bool $toAsValue, $track, bool $idAsString, string $expectedSubject): void {
    civicrm_api3('Case', 'create', ['id' => $this->caseId, 'status_id' => $from]);

    civicrm_api3('Case', 'create', [
      'id' => $idAsString ? (string) $this->caseId : $this->caseId,
      'status_id' => $toAsValue ? (string) $this->getCaseStatusId($to) : $to,
      'track_status_change' => $track,
    ]);

    $activities = $this->getCaseActivities($this->caseId, 'Change Case Status');
    $this->assertCount(1, $activities);
    $this->assertEquals($expectedSubject, $activities[0]['subject']);
  }

  public static function consumerCallProvider(): array {
    return [
      // Civi\Mailutils\Processor\SupportCase, on a reply to a closed case
      'mailutils' => ['Closed', 'Open', FALSE, TRUE, FALSE, 'Case status changed from Resolved to Ongoing'],
      // SupportcaseFastTask.change_status: case IDs from explode()
      'supportcase fast task' => ['Open', 'Closed', FALSE, TRUE, TRUE, 'Case status changed from Ongoing to Resolved'],
      // SupportcaseManageCase.update_case_info
      'supportcase update_case_info' => ['Open', 'Urgent', TRUE, 1, FALSE, 'Case status changed from Ongoing to Urgent'],
    ];
  }

  /**
   * gpapi (CRM_Gpapi_CaseHandler) reopens closed cases with these parameters
   * and expects the medium on the status change activity.
   */
  public function testActivityParamsArePassedToActivity(): void {
    civicrm_api3('Case', 'create', ['id' => $this->caseId, 'status_id' => 'Closed']);
    $mediumId = \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'medium_id', 'email');

    civicrm_api3('Case', 'create', [
      'check_permissions' => 0,
      'id' => $this->caseId,
      'status_id' => $this->getCaseStatusId('Open'),
      'track_status_change' => TRUE,
      'status_change_activity' => [
        'medium_id' => $mediumId,
        'subject' => 'Custom subject',
      ],
    ]);

    $activities = $this->getCaseActivities($this->caseId, 'Change Case Status');
    $this->assertCount(1, $activities);
    $this->assertEquals($mediumId, $activities[0]['medium_id']);
    $this->assertEquals('Custom subject', $activities[0]['subject']);
  }

  /**
   * No activity without the flag, or when the status does not change.
   *
   * @dataProvider noActivityProvider
   */
  public function testNoActivity(array $params): void {
    civicrm_api3('Case', 'create', $params + ['id' => $this->caseId]);
    $this->assertCount(0, $this->getCaseActivities($this->caseId, 'Change Case Status'));
  }

  public static function noActivityProvider(): array {
    return [
      'no flag' => [['status_id' => 'Urgent']],
      'flag is false' => [['status_id' => 'Urgent', 'track_status_change' => FALSE]],
      'same status' => [['status_id' => 'Open', 'track_status_change' => TRUE]],
    ];
  }

  public function testTrashedCase(): void {
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_case SET is_deleted = 1 WHERE id = %1', [1 => [$this->caseId, 'Integer']]);
    civicrm_api3('Case', 'create', [
      'id' => $this->caseId,
      'status_id' => 'Urgent',
      'track_status_change' => TRUE,
    ]);
    $this->assertCount(1, $this->getCaseActivities($this->caseId, 'Change Case Status'));
  }

  public function testUnknownCaseIsLogged(): void {
    $log = $this->captureLog();
    $missingId = $this->getUnusedId('civicrm_case');
    try {
      civicrm_api3('Case', 'create', [
        'id' => $missingId,
        'status_id' => 'Urgent',
        'track_status_change' => TRUE,
      ]);
    }
    catch (\CRM_Core_Exception $e) {
      // whether core rejects the unknown ID doesn't matter here
    }
    $this->assertContains(
      "Could not determine case status for case {$missingId}",
      $log->getMessages('warning')
    );
  }

}
