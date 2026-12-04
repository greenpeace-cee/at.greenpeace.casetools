<?php

namespace Civi\Casetools\Test;

use Civi\Test;
use Civi\Test\HeadlessInterface;
use Civi\Test\HookInterface;
use Civi\Test\TransactionalInterface;
use PHPUnit\Framework\TestCase;

/**
 * Base class for headless casetools tests.
 *
 * All tests share one environment with CiviCase and casetools. Consumers
 * (mailutils, supportcase, gpapi) are not installed: tests send the parameters
 * they use instead, so casetools' suite doesn't depend on their code.
 *
 * @group headless
 */
abstract class CasetoolsTestCase extends TestCase implements HeadlessInterface, HookInterface, TransactionalInterface {

  /**
   * @var \Civi\Casetools\Test\LogCapture|null
   */
  private $logCapture = NULL;

  /**
   * Messages of E_USER_DEPRECATED errors, see collectDeprecations()
   *
   * @var string[]|null
   */
  protected $deprecations = NULL;

  /**
   * Contact ID of the logged-in user
   *
   * @var int
   */
  protected $userContactId;

  /**
   * Client of the case created by setUpCase()
   *
   * @var int
   */
  protected $clientId;

  /**
   * Case created by setUpCase()
   *
   * @var int
   */
  protected $caseId;

  public function setUpHeadless() {
    return Test::headless()
      // install() does not resolve requirements from info.xml
      ->install(['civi_case'])
      ->installMe(__DIR__)
      ->apply();
  }

  protected function setUp(): void {
    parent::setUp();
    // casetools caches case statuses and manager settings in static
    // properties, which would leak option values and case types between tests
    \Closure::bind(function () {
      static::$caseStatuses = NULL;
    }, NULL, \CRM_Casetools_Utils_Case::class)();
    \Closure::bind(function () {
      static::$caseManagerRelationshipTypeInfo = [];
    }, NULL, \CRM_Casetools_Utils_Settings::class)();
    \CRM_Case_XMLProcessor::flushStaticCaches();
    // option values and case types created by earlier tests were rolled back,
    // but are still cached
    \CRM_Core_PseudoConstant::flush();
    \Civi::cache('metadata')->clear();

    $this->userContactId = $this->createContact(['first_name' => 'Logged-in', 'last_name' => 'User']);
    \CRM_Core_Session::singleton()->set('userID', $this->userContactId);
  }

  protected function tearDown(): void {
    if ($this->deprecations !== NULL) {
      restore_error_handler();
      $this->deprecations = NULL;
    }
    if ($this->logCapture) {
      $this->logCapture->stop();
      $this->logCapture = NULL;
    }
    \CRM_Core_Session::singleton()->set('userID', NULL);
    parent::tearDown();
  }

  /**
   * Collect deprecation warnings in $this->deprecations until the end of the
   * test, instead of failing on them
   */
  protected function collectDeprecations(): void {
    $this->deprecations = [];
    $previous = set_error_handler(function ($errno, $errstr, ...$args) use (&$previous) {
      if ($errno === E_USER_DEPRECATED) {
        $this->deprecations[] = $errstr;
        return TRUE;
      }
      return $previous ? $previous($errno, $errstr, ...$args) : FALSE;
    });
  }

  /**
   * Capture Civi::log() messages until the end of the test
   */
  protected function captureLog(): LogCapture {
    $this->logCapture = LogCapture::start();
    return $this->logCapture;
  }

  /**
   * Create a case type, a client and an open case for them
   */
  protected function setUpCase(): void {
    $this->createCaseType();
    $this->clientId = $this->createContact(['first_name' => 'Case', 'last_name' => 'Client']);
    $this->caseId = $this->createCase($this->clientId);
  }

  protected function createContact(array $values = []): int {
    return \Civi\Api4\Contact::create(FALSE)
      ->setValues($values + [
        'contact_type' => 'Individual',
        'first_name' => 'Test',
        'last_name' => 'Contact',
      ])
      ->execute()
      ->single()['id'];
  }

  /**
   * Create a case type with "Case Coordinator" as the manager role
   *
   * @param string $name
   * @param bool $withManagerRole FALSE for a case type without a manager role
   */
  protected function createCaseType(string $name = 'casetools_test', bool $withManagerRole = TRUE): string {
    $definition = [
      'activityTypes' => [
        ['name' => 'Open Case', 'max_instances' => 1],
        ['name' => 'Meeting'],
        ['name' => 'Change Case Status'],
        ['name' => 'Reassigned Case'],
        ['name' => 'Change Case Tags'],
      ],
      'caseRoles' => [],
    ];
    if ($withManagerRole) {
      $definition['caseRoles'][] = ['name' => 'Case Coordinator', 'creator' => 1, 'manager' => 1];
    }
    $definition['caseRoles'][] = ['name' => 'Benefits Specialist'];
    \Civi\Api4\CaseType::create(FALSE)
      ->addValue('name', $name)
      ->addValue('title', $name)
      ->addValue('definition', $definition)
      ->execute();
    \CRM_Case_XMLProcessor::flushStaticCaches();
    \CRM_Core_PseudoConstant::flush();
    // option lists of table pseudoconstants (case_type_id) are cached here
    \Civi::cache('metadata')->clear();
    return $name;
  }

  /**
   * Create a case through API3, like the consumers do
   */
  protected function createCase(int $clientId, string $caseType = 'casetools_test', array $params = []): int {
    return (int) civicrm_api3('Case', 'create', $params + [
      'contact_id' => $clientId,
      'case_type_id' => $caseType,
      'subject' => 'Test case',
      'status_id' => 'Open',
    ])['id'];
  }

  protected function createCaseTag(string $name, array $usedFor = ['civicrm_case']): int {
    return \Civi\Api4\Tag::create(FALSE)
      ->addValue('name', $name)
      ->addValue('used_for', $usedFor)
      ->execute()
      ->single()['id'];
  }

  /**
   * An ID that no row of the table has
   */
  protected function getUnusedId(string $table): int {
    return (int) \CRM_Core_DAO::singleValueQuery("SELECT COALESCE(MAX(id), 0) + 1 FROM {$table}");
  }

  protected function sorted(array $ids): array {
    sort($ids);
    return $ids;
  }

  protected function getCaseStatusId(string $name): int {
    return (int) \CRM_Core_PseudoConstant::getKey('CRM_Case_BAO_Case', 'status_id', $name);
  }

  /**
   * Activities of the given type filed on a case, oldest first
   */
  protected function getCaseActivities(int $caseId, string $activityType): array {
    return \Civi\Api4\Activity::get(FALSE)
      ->addSelect('*', 'activity_type_id:name')
      ->addJoin('CaseActivity AS case_activity', 'INNER', ['id', '=', 'case_activity.activity_id'])
      ->addWhere('case_activity.case_id', '=', $caseId)
      ->addWhere('activity_type_id:name', '=', $activityType)
      ->addOrderBy('id')
      ->execute()
      ->getArrayCopy();
  }

  /**
   * Contact IDs of an activity for one record type (Activity Targets, ...)
   */
  protected function getActivityContactIds(int $activityId, string $recordType): array {
    $ids = \Civi\Api4\ActivityContact::get(FALSE)
      ->addSelect('contact_id')
      ->addWhere('activity_id', '=', $activityId)
      ->addWhere('record_type_id:name', '=', $recordType)
      ->execute()
      ->column('contact_id');
    return $this->sorted($ids);
  }

}
