<?php

namespace Civi\Casetools\Integration;

use Civi\Casetools\Test\CasetoolsTestCase;

/**
 * mailutils' use of casetools: support case processing of inbound emails
 *
 * @group headless
 */
class MailutilsTest extends CasetoolsTestCase {

  /**
   * A reply in a thread whose case was closed reopens the case, records the
   * status change and files the email on the case.
   */
  public function testReplyReopensCase(): void {
    $this->requireExtension('mailutils');
    // the support case processor uses supportcase's case type and custom fields
    $this->requireExtension('supportcase');

    $clientId = $this->createContact(['first_name' => 'Mail', 'last_name' => 'Client']);
    $caseId = $this->createCase($clientId, 'support_case');
    $threadId = \Civi\Api4\MailutilsThread::create(FALSE)->execute()->single()['id'];
    $firstEmailId = $this->createEmail($clientId, $threadId, 'first@example.org');
    \Civi\Api4\CaseActivity::create(FALSE)
      ->addValue('case_id', $caseId)
      ->addValue('activity_id', $firstEmailId)
      ->execute();
    civicrm_api3('Case', 'create', ['id' => $caseId, 'status_id' => 'Closed']);

    $replyId = $this->createEmail($clientId, $threadId, 'reply@example.org');
    $processedCaseId = (new \Civi\Mailutils\Processor\SupportCase($replyId, 1))->process();

    $this->assertEquals($caseId, $processedCaseId);
    $case = \Civi\Api4\CiviCase::get(FALSE)
      ->addSelect('status_id:name', 'end_date')
      ->addWhere('id', '=', $caseId)
      ->execute()
      ->single();
    $this->assertEquals('Open', $case['status_id:name']);
    $this->assertNull($case['end_date']);
    $activities = $this->getCaseActivities($caseId, 'Change Case Status');
    $this->assertCount(1, $activities);
    $this->assertEquals('Case status changed from Resolved to Ongoing', $activities[0]['subject']);
    $this->assertEquals(1, \Civi\Api4\CaseActivity::get(FALSE)
      ->addWhere('case_id', '=', $caseId)
      ->addWhere('activity_id', '=', $replyId)
      ->execute()
      ->count());
  }

  private function createEmail(int $contactId, int $threadId, string $messageId): int {
    $activityId = \Civi\Api4\Activity::create(FALSE)
      ->addValue('activity_type_id:name', 'Inbound Email')
      ->addValue('subject', 'Support request')
      ->addValue('source_contact_id', $contactId)
      ->addValue('target_contact_id', [$contactId])
      ->execute()
      ->single()['id'];
    \Civi\Api4\MailutilsMessage::create(FALSE)
      ->addValue('activity_id', $activityId)
      ->addValue('mailutils_thread_id', $threadId)
      ->addValue('message_id', $messageId)
      ->addValue('headers', '{}')
      ->addValue('body', '{}')
      ->execute();
    return $activityId;
  }

}
