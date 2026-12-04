<?php

namespace Civi\Casetools;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * API3 Case.change_clients
 *
 * @group headless
 */
class ChangeClientsTest extends CasetoolsTestCase {

  /**
   * @var int
   */
  private $newClientId;

  /**
   * Make creating the "Reassigned Case" activity fail
   *
   * @var bool
   */
  private $failReassignedActivity = FALSE;

  public function hook_civicrm_pre($op, $objectName, $id, &$params) {
    if (!$this->failReassignedActivity || $objectName !== 'Activity' || $op !== 'create') {
      return;
    }
    $reassignedTypeId = \CRM_Core_PseudoConstant::getKey('CRM_Activity_BAO_Activity', 'activity_type_id', 'Reassigned Case');
    if (($params['activity_type_id'] ?? NULL) == $reassignedTypeId) {
      throw new \CRM_Core_Exception('Reassigned Case activity failed');
    }
  }

  protected function setUp(): void {
    parent::setUp();
    $this->setUpCase();
    $this->newClientId = $this->createContact(['first_name' => 'New', 'last_name' => 'Client']);
  }

  public function testChangeClient(): void {
    $oldClientId = $this->clientId;
    $otherId = $this->createContact(['first_name' => 'Other']);
    $meetingId = (int) civicrm_api3('Activity', 'create', [
      'activity_type_id' => 'Meeting',
      'case_id' => $this->caseId,
      'source_contact_id' => $oldClientId,
      'target_contact_id' => [$oldClientId, $otherId],
      'assignee_contact_id' => [$oldClientId],
    ])['id'];
    $activityIds = \Civi\Api4\CaseActivity::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->execute()
      ->column('activity_id');
    $oldClientActivityContactIds = \Civi\Api4\ActivityContact::get(FALSE)
      ->addWhere('activity_id', 'IN', $activityIds)
      ->addWhere('contact_id', '=', $oldClientId)
      ->execute()
      ->column('id');
    // created for the case creator
    $coordinatorId = \Civi\Api4\Relationship::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->addWhere('relationship_type_id:name', '=', 'Case Coordinator is')
      ->execute()
      ->single()['id'];
    $specialistId = \Civi\Api4\Relationship::create(FALSE)
      ->addValue('case_id', $this->caseId)
      ->addValue('relationship_type_id:name', 'Benefits Specialist is')
      ->addValue('contact_id_a', $oldClientId)
      ->addValue('contact_id_b', $otherId)
      ->execute()
      ->single()['id'];

    $result = civicrm_api3('Case', 'change_clients', [
      'id' => $this->caseId,
      'client_id' => $this->newClientId,
    ]);

    $this->assertEquals([$this->newClientId], \Civi\Api4\CaseContact::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->execute()
      ->column('contact_id'));

    // every activity contact of the old client moves, others stay
    $this->assertEquals([$this->newClientId], $this->getActivityContactIds($meetingId, 'Activity Source'));
    $this->assertEquals($this->sorted([$this->newClientId, $otherId]), $this->getActivityContactIds($meetingId, 'Activity Targets'));
    $this->assertEquals([$this->newClientId], $this->getActivityContactIds($meetingId, 'Activity Assignees'));
    $this->assertEquals(
      array_fill(0, count($oldClientActivityContactIds), $this->newClientId),
      \Civi\Api4\ActivityContact::get(FALSE)
        ->addWhere('id', 'IN', $oldClientActivityContactIds)
        ->execute()
        ->column('contact_id'),
      'Activity contacts are updated in place'
    );

    // only relationships of the manager role ("Case Coordinator") move
    $relationships = \Civi\Api4\Relationship::get(FALSE)
      ->addWhere('id', 'IN', [$coordinatorId, $specialistId])
      ->execute()
      ->indexBy('id')
      ->column('contact_id_a');
    $this->assertEquals([$coordinatorId => $this->newClientId, $specialistId => $oldClientId], $relationships);

    $reassigned = $this->getCaseActivities($this->caseId, 'Reassigned Case');
    $this->assertCount(1, $reassigned);
    $this->assertEquals(
      "Case {$this->caseId} reassigned client from contact id {$oldClientId} to contact id {$this->newClientId}.",
      $reassigned[0]['subject']
    );
    $this->assertEquals([$this->userContactId], $this->getActivityContactIds($reassigned[0]['id'], 'Activity Source'));

    // supportcase reads values.rows[0].activity_id
    $row = $result['values']['rows'][0];
    $this->assertEquals($this->sorted($activityIds), $this->sorted($row['activity_id']));
    $this->assertEquals([$coordinatorId], $row['relationship']);
    $this->assertEquals($this->sorted($oldClientActivityContactIds), $this->sorted($row['activity_contact']));
    $this->assertEquals($reassigned[0]['id'], $row['reassigned_case_activity']['id']);
    $this->assertEquals($this->caseId, $result['values']['id']);
  }

  /**
   * Managers of case types with another manager role move too, in both
   * relationship directions.
   *
   * @dataProvider managerRoleProvider
   */
  public function testCaseTypeManagerRole(string $managerRole, string $clientColumn, string $managerColumn): void {
    $this->createCaseType('casetools_specialist', $managerRole);
    $caseId = $this->createCase($this->clientId, 'casetools_specialist');
    $managerId = $this->createContact(['first_name' => 'Specialist']);
    civicrm_api3('Case', 'create', ['id' => $caseId, 'new_case_manager_ids' => [$managerId]]);

    civicrm_api3('Case', 'change_clients', ['id' => $caseId, 'client_id' => $this->newClientId]);

    $relationship = \Civi\Api4\Relationship::get(FALSE)
      ->addWhere('case_id', '=', $caseId)
      ->addWhere('relationship_type_id:name', '=', 'Benefits Specialist is')
      ->addWhere($managerColumn, '=', $managerId)
      ->execute()
      ->single();
    $this->assertEquals($this->newClientId, $relationship[$clientColumn]);
  }

  public static function managerRoleProvider(): array {
    return [
      // a role named like name_b_a: the client is contact A
      'a_b' => ['Benefits Specialist', 'contact_id_a', 'contact_id_b'],
      // a role named like name_a_b: the client is contact B
      'b_a' => ['Benefits Specialist is', 'contact_id_b', 'contact_id_a'],
    ];
  }

  /**
   * The new client already is on a case activity in the same role, e.g. as
   * another recipient of an email.
   */
  public function testNewClientAlreadyOnActivity(): void {
    $emailId = (int) civicrm_api3('Activity', 'create', [
      'activity_type_id' => 'Email',
      'case_id' => $this->caseId,
      'source_contact_id' => $this->userContactId,
      'target_contact_id' => [$this->clientId, $this->newClientId],
    ])['id'];

    civicrm_api3('Case', 'change_clients', [
      'id' => $this->caseId,
      'client_id' => $this->newClientId,
    ]);

    $this->assertEquals([$this->newClientId], $this->getActivityContactIds($emailId, 'Activity Targets'));
    $this->assertCount(1, $this->getCaseActivities($this->caseId, 'Reassigned Case'));
  }

  public function testSameClientKeepsActivityContacts(): void {
    $activityId = (int) civicrm_api3('Activity', 'create', [
      'activity_type_id' => 'Meeting',
      'case_id' => $this->caseId,
      'source_contact_id' => $this->clientId,
      'target_contact_id' => [$this->clientId],
    ])['id'];

    civicrm_api3('Case', 'change_clients', [
      'id' => $this->caseId,
      'client_id' => $this->clientId,
    ]);

    $this->assertEquals([$this->clientId], $this->getActivityContactIds($activityId, 'Activity Source'));
    $this->assertEquals([$this->clientId], $this->getActivityContactIds($activityId, 'Activity Targets'));
  }

  /**
   * A failure in a late step leaves the case unchanged.
   */
  public function testFailureRollsBack(): void {
    $meetingId = (int) civicrm_api3('Activity', 'create', [
      'activity_type_id' => 'Meeting',
      'case_id' => $this->caseId,
      'source_contact_id' => $this->clientId,
    ])['id'];
    $this->failReassignedActivity = TRUE;

    try {
      civicrm_api3('Case', 'change_clients', [
        'id' => $this->caseId,
        'client_id' => $this->newClientId,
      ]);
      $this->fail('Expected an exception');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertStringContainsString('Reassigned Case activity failed', $e->getMessage());
    }

    $this->assertEquals([$this->clientId], \Civi\Api4\CaseContact::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->execute()
      ->column('contact_id'));
    $this->assertEquals([$this->clientId], $this->getActivityContactIds($meetingId, 'Activity Source'));
    $this->assertEquals([$this->clientId], \Civi\Api4\Relationship::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->addWhere('relationship_type_id:name', '=', 'Case Coordinator is')
      ->execute()
      ->column('contact_id_a'));
  }

  /**
   * Arrays are rejected, even with one element.
   */
  public function testArrayClientIdFails(): void {
    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('No multi-client cases implemented.');
    civicrm_api3('Case', 'change_clients', [
      'id' => $this->caseId,
      'client_id' => [$this->newClientId],
    ]);
  }

  public function testUnknownCaseFails(): void {
    $caseId = $this->getUnusedId('civicrm_case');
    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage("CaseContact change failed: Case {$caseId} has no client");
    civicrm_api3('Case', 'change_clients', [
      'id' => $caseId,
      'client_id' => $this->newClientId,
    ]);
  }

}
