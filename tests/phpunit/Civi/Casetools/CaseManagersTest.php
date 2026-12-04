<?php

namespace Civi\Casetools;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * Case managers: Case.create with new_case_manager_ids
 * (CRM_Casetools_APIWrappers_HandleCaseManagers) and the CaseTools API
 *
 * @group headless
 */
class CaseManagersTest extends CasetoolsTestCase {

  /**
   * @var int[]
   */
  private $managerIds = [];

  protected function setUp(): void {
    parent::setUp();
    foreach (['Alice', 'Bob', 'Carol'] as $name) {
      $this->managerIds[$name] = $this->createContact(['first_name' => $name, 'last_name' => 'Manager']);
    }
    $this->setUpCase();
    // the case creator (logged-in user) becomes the first manager
    $this->managerIds['User'] = $this->userContactId;
  }

  public function testSetManagers(): void {
    $this->setManagers(['Alice', 'Bob']);
    $this->assertEquals($this->ids(['Alice', 'Bob']), $this->getActiveManagerIds());

    // the relationship goes from client (a) to manager (b) on this case
    $relationship = \Civi\Api4\Relationship::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->addWhere('contact_id_b', '=', $this->managerIds['Alice'])
      ->addSelect('contact_id_a', 'relationship_type_id:name', 'is_active')
      ->execute()
      ->single();
    $this->assertEquals($this->clientId, $relationship['contact_id_a']);
    $this->assertEquals('Case Coordinator is', $relationship['relationship_type_id:name']);

    // removing deactivates, re-adding reactivates the same relationship
    $this->setManagers(['Bob']);
    $this->assertEquals($this->ids(['Bob']), $this->getActiveManagerIds());
    $this->setManagers(['Alice', 'Bob']);
    $this->assertEquals($this->ids(['Alice', 'Bob']), $this->getActiveManagerIds());
    $this->assertEquals(1, \Civi\Api4\Relationship::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->addWhere('contact_id_b', '=', $this->managerIds['Alice'])
      ->execute()
      ->count());

    $this->setManagers([]);
    $this->assertEquals([], $this->getActiveManagerIds());
  }

  public function testTrackedChangeCreatesActivity(): void {
    $this->setManagers(['Alice', 'Bob'], [
      'track_managers_change' => 1,
      'managers_change_activity_params' => ['subject' => 'Custom subject'],
    ]);

    $activities = $this->getCaseActivities($this->caseId, 'Reassigned Case');
    $this->assertCount(1, $activities);
    $this->assertEquals('Custom subject', $activities[0]['subject']);
    $this->assertEquals(
      'Managers are changed from: "Logged-in User" to "Alice Manager, Bob Manager".',
      $activities[0]['details']
    );
    $this->assertEquals([$this->clientId], $this->getActivityContactIds($activities[0]['id'], 'Activity Targets'));

    $this->setManagers(['Carol'], ['track_managers_change' => 1]);
    $activities = $this->getCaseActivities($this->caseId, 'Reassigned Case');
    $this->assertCount(2, $activities);
    $this->assertEquals("Case id {$this->caseId}. Managers are changed.", $activities[1]['subject']);
  }

  /**
   * No activity without the flag, or if the managers don't change (in any
   * order, or as strings like supportcase's UI sends them).
   */
  public function testNoActivity(): void {
    $this->setManagers(['Alice', 'Bob']);
    $this->setManagers(['Alice', 'Bob'], ['track_managers_change' => 1]);
    civicrm_api3('Case', 'create', [
      'id' => $this->caseId,
      'new_case_manager_ids' => array_reverse($this->ids(['Alice', 'Bob'])),
      'track_managers_change' => 1,
    ]);
    civicrm_api3('Case', 'create', [
      'id' => $this->caseId,
      'new_case_manager_ids' => array_map('strval', $this->ids(['Alice', 'Bob'])),
      'track_managers_change' => 1,
    ]);
    $this->assertCount(0, $this->getCaseActivities($this->caseId, 'Reassigned Case'));
    $this->assertEquals($this->ids(['Alice', 'Bob']), $this->getActiveManagerIds());
  }

  public function testUnknownManagerFails(): void {
    $missingId = $this->getUnusedId('civicrm_contact');
    try {
      civicrm_api3('Case', 'create', [
        'id' => $this->caseId,
        'new_case_manager_ids' => [$this->managerIds['Alice'], $missingId],
      ]);
      $this->fail('Expected an exception');
    }
    catch (\CRM_Core_Exception $e) {
      $this->assertEquals("Manager contact(id = {$missingId}) does not exist", $e->getMessage());
    }
    // all IDs are validated before any manager changes
    $this->assertEquals($this->ids(['User']), $this->getActiveManagerIds());
  }

  public function testCaseTypeWithoutManagerRoleFails(): void {
    $this->createCaseType('casetools_no_manager', FALSE);
    $caseId = $this->createCase($this->clientId, 'casetools_no_manager');
    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('Cannot retrieve relationship type info for case manager');
    civicrm_api3('Case', 'create', ['id' => $caseId, 'new_case_manager_ids' => []]);
  }

  public function testGetCaseManagers(): void {
    $this->setManagers(['Alice', 'Bob']);
    $result = civicrm_api3('CaseTools', 'get_case_managers', ['case_id' => $this->caseId]);
    $this->assertSame($this->ids(['Alice', 'Bob']), $this->sorted($result['values']['manager_ids']));
  }

  public function testGetManagerSettings(): void {
    $this->collectDeprecations();
    $settings = civicrm_api3('CaseTools', 'get_manager_settings', ['case_id' => $this->caseId])['values']['case_manager_relationship_settings'];
    $relationshipTypeId = \CRM_Core_PseudoConstant::getKey('CRM_Contact_BAO_Relationship', 'relationship_type_id', 'Case Coordinator is');
    $this->assertEquals('casetools_test', $settings['case_type']);
    $this->assertEquals($relationshipTypeId, $settings['manager_relationship_type_id']);
    $this->assertEquals('_a_b', $settings['manager_relationship_direction']);
    $this->assertEquals('contact_id_b', $settings['manager_column_name']);
    $this->assertEquals('contact_id_a', $settings['client_column_name']);
    $this->assertEquals('Case Coordinator is', $settings['manager_relationship_type']['name_a_b']);
    $this->assertCount(1, $this->deprecations);
    $this->assertStringStartsWith('API3 CaseTools.get_manager_settings is deprecated', $this->deprecations[0]);
  }

  /**
   * @dataProvider caseToolsActionProvider
   */
  public function testCaseToolsUnknownCaseFails(string $action): void {
    $this->collectDeprecations();
    $this->expectException(\CRM_Core_Exception::class);
    $this->expectExceptionMessage('Case does not exist.');
    civicrm_api3('CaseTools', $action, ['case_id' => $this->getUnusedId('civicrm_case')]);
  }

  public static function caseToolsActionProvider(): array {
    return [
      'get_case_managers' => ['get_case_managers'],
      'get_manager_settings' => ['get_manager_settings'],
    ];
  }

  private function setManagers(array $names, array $params = []): void {
    civicrm_api3('Case', 'create', $params + [
      'id' => $this->caseId,
      'new_case_manager_ids' => $this->ids($names),
    ]);
  }

  private function ids(array $names): array {
    $ids = array_map(function ($name) {
      return $this->managerIds[$name];
    }, $names);
    return $this->sorted($ids);
  }

  private function getActiveManagerIds(): array {
    $ids = \Civi\Api4\Relationship::get(FALSE)
      ->addWhere('case_id', '=', $this->caseId)
      ->addWhere('relationship_type_id:name', '=', 'Case Coordinator is')
      ->addWhere('is_active', '=', TRUE)
      ->execute()
      ->column('contact_id_b');
    return $this->sorted($ids);
  }

}
