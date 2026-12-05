<?php

namespace Civi\Casetools;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * End date handling on status changes (CRM_Casetools_Hooks_CaseEndDate)
 *
 * Core itself only sets the end date when a case is saved with the status
 * "Closed" (CRM_Case_BAO_Case::create(), before the pre hook), and never clears
 * it. Core's "Change Case Status" form handles both, but passes end_date itself.
 *
 * @group headless
 */
class CaseEndDateTest extends CasetoolsTestCase {

  private const OLD_END_DATE = '2020-01-31';

  protected function setUp(): void {
    parent::setUp();
    // a second status in the "Closed" grouping, which core doesn't know about
    \Civi\Api4\OptionValue::create(FALSE)
      ->addValue('option_group_id:name', 'case_status')
      ->addValue('name', 'casetools_resolved')
      ->addValue('label', 'Resolved')
      ->addValue('grouping', 'Closed')
      ->execute();
    $this->setUpCase();
  }

  /**
   * @dataProvider transitionProvider
   */
  public function testTransition(string $api, string $from, ?string $oldEndDate, string $to, ?string $expected): void {
    $this->setStatusInDb($from, $oldEndDate);

    $this->saveStatus($api, $to);

    $this->assertSame($expected === 'today' ? date('Y-m-d') : $expected, $this->getEndDate());
  }

  public static function transitionProvider(): array {
    return [
      'open to closed sets end date' => ['api3', 'Open', NULL, 'casetools_resolved', 'today'],
      'open to closed replaces stale end date' => ['api3', 'Urgent', self::OLD_END_DATE, 'casetools_resolved', 'today'],
      'closed to open clears end date' => ['api3', 'casetools_resolved', self::OLD_END_DATE, 'Open', NULL],
      'Closed to open clears end date' => ['api3', 'Closed', self::OLD_END_DATE, 'Urgent', NULL],
      'open to open keeps end date' => ['api3', 'Open', self::OLD_END_DATE, 'Urgent', self::OLD_END_DATE],
      'closed to closed keeps end date' => ['api3', 'casetools_resolved', self::OLD_END_DATE, 'casetools_resolved', self::OLD_END_DATE],
      'api4: open to closed sets end date' => ['api4', 'Open', NULL, 'casetools_resolved', 'today'],
      'api4: closed to open clears end date' => ['api4', 'casetools_resolved', self::OLD_END_DATE, 'Open', NULL],
    ];
  }

  public function testTrashedCase(): void {
    $this->setStatusInDb('casetools_resolved', self::OLD_END_DATE);
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_case SET is_deleted = 1 WHERE id = %1', [1 => [$this->caseId, 'Integer']]);
    $this->saveStatus('api3', 'Open');
    $this->assertNull($this->getEndDate());
  }

  /**
   * An end date passed with the status wins.
   */
  public function testExplicitEndDateIsKept(): void {
    civicrm_api3('Case', 'create', [
      'id' => $this->caseId,
      'status_id' => 'casetools_resolved',
      'end_date' => '2021-05-06',
    ]);
    $this->assertSame('2021-05-06', $this->getEndDate());
  }

  /**
   * Saving without a status doesn't touch the end date.
   */
  public function testNoStatusKeepsEndDate(): void {
    $this->setStatusInDb('Open', self::OLD_END_DATE);
    civicrm_api3('Case', 'create', ['id' => $this->caseId, 'subject' => 'New subject']);
    $this->assertSame(self::OLD_END_DATE, $this->getEndDate());
  }

  /**
   * Set status and end date without going through the hook
   */
  private function setStatusInDb(string $status, ?string $endDate): void {
    \CRM_Core_DAO::executeQuery('UPDATE civicrm_case SET status_id = %1, end_date = ' . ($endDate ? '%2' : 'NULL') . ' WHERE id = %3', [
      1 => [$this->getCaseStatusId($status), 'Integer'],
      2 => [$endDate ?? '', 'String'],
      3 => [$this->caseId, 'Integer'],
    ]);
  }

  private function saveStatus(string $api, string $status): void {
    if ($api === 'api3') {
      civicrm_api3('Case', 'create', ['id' => $this->caseId, 'status_id' => $status]);
    }
    else {
      \Civi\Api4\CiviCase::update(FALSE)
        ->addWhere('id', '=', $this->caseId)
        ->addValue('status_id:name', $status)
        ->execute();
    }
  }

  private function getEndDate(): ?string {
    return \CRM_Core_DAO::singleValueQuery('SELECT end_date FROM civicrm_case WHERE id = %1', [
      1 => [$this->caseId, 'Integer'],
    ]);
  }

}
