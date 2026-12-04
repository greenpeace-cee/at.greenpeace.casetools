# Case Tools

[![Run unit tests](https://github.com/greenpeace-cee/at.greenpeace.casetools/actions/workflows/unit-tests.yml/badge.svg)](https://github.com/greenpeace-cee/at.greenpeace.casetools/actions/workflows/unit-tests.yml)

Case Tools adds some behind-the-scenes improvements to CiviCase. It is used by
[mailutils](https://github.com/greenpeace-cee/mailutils) and
[supportcase](https://github.com/greenpeace-cee/supportcase).

The extension is licensed under [AGPL-3.0](LICENSE.txt).

## Requirements

* PHP 8.5+
* CiviCRM 6.21+ with CiviCase enabled

For older CiviCRM versions, use the `0.1` branch.

## Installation (Web UI)

This extension has not yet been published for installation via the web UI.

## Installation (CLI, Zip)

Sysadmins and developers may download the `.zip` file for this extension and
install it with the command-line tool [cv](https://github.com/civicrm/cv).

```bash
cd <extension-dir>
cv dl at.greenpeace.casetools@https://github.com/greenpeace-cee/at.greenpeace.casetools/archive/master.zip
```

## Installation (CLI, Git)

Sysadmins and developers may clone the [Git](https://en.wikipedia.org/wiki/Git) repo for this extension and
install it with the command-line tool [cv](https://github.com/civicrm/cv).

```bash
git clone https://github.com/greenpeace-cee/at.greenpeace.casetools.git
cv en casetools
```

## Case end date

When a case's status changes between the "Opened" and "Closed" status groups
(through the API or any other code that saves the case), Case Tools sets the
end date to today when the case is closed and clears it when the case is
reopened, unless `end_date` is passed. Core only sets the end date for the
status "Closed" and never clears it (except in its "Change Case Status" form).

## Core API Improvements

#### The API3 `Case.create` action accepts additional parameters

These parameters only apply to existing cases (`id` is required). The extra
activity parameters are passed to API3 `Activity.create`. By default, the
activities are filed on the case, with the case clients as targets and the
logged-in user as source; without a logged-in user, pass `source_contact_id`.

##### Params related to case managers:
- `new_case_manager_ids` (array) - updates case managers. All case managers not in this param will be removed.
- `track_managers_change` (bool) - if it's set, it creates an activity (type `Reassigned Case`) with the case managers before and after the change in its details.
- `managers_change_activity_params` (array) - additional params for the activity created when `track_managers_change` is set.
---
##### Params related to case status:
- `track_status_change` (bool) - if it's set and the status changes, it creates an activity (type `Change Case Status`) with the status before and after the change in its subject.
- `status_change_activity` (array) - additional params for the activity created when `track_status_change` is set.
---
##### Params related to case tags:
- `tags_ids` (array) - updates case tags. All case tags not in this param will be removed. Tags that aren't used for cases are not added (but kept if the case already has them and they are listed).
- `is_only_add_tags` (bool) - if it's set, it only adds the tags from `tags_ids` and doesn't remove other tags.
- `track_tags_change` (bool) - if it's set and the tags change, it creates an activity (type `Change Case Tags`) with the tags before and after the change in its details.
- `tags_change_activity_params` (array) - additional params for the activity created when `track_tags_change` is set.

Managers and tags are compared as sets: the same IDs in a different order are
no change.

---
### New APIs:

#### `Case.change_clients`

Replaces the client of a case. Cases with several clients are not supported.

Params:
- `id` (int, required) - Case id.
- `client_id` (int, required) - The new client. Arrays are rejected.

The action changes the case client and moves the old client's activity contacts
(source, target, assignee) on the case's activities to the new client, as well as
the case manager relationships (the manager role of the case type). Other case
roles stay with the old client; for case types without a manager role, no
relationships move. It creates a `Reassigned Case` activity on the
case. All changes are made in one transaction.

Result values example:
```php
[
  'id' => 12,
  'client_id' => 34,
  'rows' => [
    [
      'activity_id' => [56, 57],           // activities of the case
      'activity_contact' => [78, 79],      // activity contacts now held by the new client
      'relationship' => [90],              // moved relationships
      'reassigned_case_activity' => [...], // the "Reassigned Case" activity
    ],
  ],
]
```
---
#### `CaseTools.get_case_managers`

This API returns list of case manager ids.

Available params:
- `case_id`(int)(required) - Case id.

Result values example:
```php
[
  'manager_ids' => [1, 2, 3]
]
```
---
#### `CaseTools.get_manager_settings` (deprecated)

Deprecated and unused, will be removed. Returns the case manager relationship
type settings of a case's case type.

Available params:
- `case_id`(int)(required) - Case id.

Result values example:
```php
[
    'case_manager_relationship_settings' => [
        'case_type' => 'your_case_type_name',
        'manager_relationship_type_id' => '9',
        'manager_relationship_direction' => '_a_b',
        'manager_column_name' => "contact_id_b",
        'client_column_name' => "contact_id_a",
        'manager_relationship_type' => [
            'id' => '9',
            'name_a_b' => "Case Coordinator is",
            'label_a_b' => "Case Coordinator is",
            'name_b_a' => "Case Coordinator",
            'label_b_a' => "Case Coordinator",
            'description' => "Case Coordinator",
            'contact_type_a' => "Individual",
            'contact_type_b' => "Individual",
            'is_reserved' => "0",
            'is_active' => "1"
        ],
    ]
]
```
---
#### `Activity.fileoncase` (deprecated)

Files an activity on a case. Deprecated, use API4 `CaseActivity.create` instead.

## Development

Tests are headless PHPUnit tests and require a buildkit/civibuild environment:

```bash
CIVICRM_UF=UnitTests phpunit9
```

The tests don't install the extensions that use Case Tools. They send the
parameters these extensions use instead (see the comments in the tests).

The test database is reused between runs. After changing `info.xml`, force a
reinstall once (e.g. temporarily use `->apply(TRUE)` in
`CasetoolsTestCase::setUpHeadless()`).
