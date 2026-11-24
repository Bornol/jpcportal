# Department Targets â†” Employee My Targets â€” Integration Report

Date: 2026-11-15
Status: Implemented and verified (backend + frontend)

## 1. Audit findings

- `employee_targets` (24 rows) and `department_targets` (8 rows) already existed, but
  there was **no Department Head workflow** to create a KPI, link deliverables, or
  assign employees. The Dept Targets page was read-only.
- `DepartmentTargetService::listTargets()` fabricated a default annual target when a
  department had no rows, and computed progress from **every** department task
  assignment rather than from tasks linked to the KPI.
- `EmployeeTargetService` resolved only tasks whose `employee_target_id` matched the
  target. Department KPI tasks created through the task workflow were never linked,
  so verified work could not reach My Targets.
- Live evidence of the gap: employee `emp#19` (department 12) had **3 completed task
  assignments but 0 employee targets**, so My Targets was empty despite real,
  approved work.
- `DepartmentDashboardService` built its KPI card from the latest
  `department_targets` row plus *all* completed department assignments, so it could
  disagree with the Dept Targets page.

## 2. Root cause of "zero targets"

There was no way for a Department Head to turn a department KPI into per-employee
targets. Task creation and assignment never provisioned an `employee_targets` row,
and the employee workspace only reads `employee_targets`. Existing approved
assignments therefore had no KPI record to surface. The previous target service also
invented a placeholder target, hiding the missing data instead of exposing it.

## 3. Data model reused (no new tables, no migrations)

| Table | Role in the feature |
|---|---|
| `department_targets` | Official department KPI records (CRUD + soft delete) |
| `department_plans` | Optional plan/year grouping for a KPI |
| `annual_plans` | Required parent for provisioned `employee_targets` |
| `employee_targets` | Per-employee target shown in My Targets, linked by `department_target_id` |
| `tasks` | Deliverables; linked through `tasks.department_target_id` |
| `task_assignments` | Employee ownership of a deliverable |
| `task_reviews` | Approval/verification trail (`decision = approved`) |
| `task_submissions` | Submitted evidence (never counted until approved) |
| `employees`, `departments` | Context and authorization boundaries |

No schema changes were made. Migrations: **none**.

## 4. Backend changes

- `app/Services/DepartmentHead/DepartmentTargetService.php` â€” rewritten:
  real CRUD, options, task link/unlink, employee assignment, idempotent
  `ensureEmployeeTarget()`, verified-deliverable progress.
- `app/Services/DepartmentHead/DepartmentTaskService.php` â€” accepts
  `department_target_id`, sets `department_plan_id`, provisions employee targets
  after create/assign.
- `app/Services/DepartmentHead/DepartmentDashboardService.php` â€” target card now
  delegates to `DepartmentTargetService::listTargets()`.
- `app/Services/Employee/EmployeeTargetService.php` â€” progress includes the KPI's
  tasks assigned to the employee, counts only verified assignments, deduplicates by
  task id, and exposes department/assignee/period/remaining fields.
- `app/Http/Controllers/Api/V1/DepartmentHead/DepartmentTargetController.php` â€”
  CRUD, options, assign, link, unlink.
- `app/Http/Requests/TaskManagement/StoreDepartmentTaskRequest.php` â€”
  `department_target_id` validation.
- `routes/api.php` â€” 9 target routes inside the existing department-head group.
- `tests/Feature/Api/V1/DepartmentHead/DepartmentTargetIntegrationTest.php` â€” new
  end-to-end suite (9 tests).

### Endpoints

```
GET    /api/v1/department-head/targets
GET    /api/v1/department-head/targets/options
POST   /api/v1/department-head/targets
GET    /api/v1/department-head/targets/{target}
PATCH  /api/v1/department-head/targets/{target}
DELETE /api/v1/department-head/targets/{target}
POST   /api/v1/department-head/targets/{target}/assign
POST   /api/v1/department-head/targets/{target}/tasks
DELETE /api/v1/department-head/targets/{target}/tasks/{task}
```

Existing employee endpoints used unchanged:
`GET /api/v1/employee/targets`, `GET /api/v1/employee/targets/suggestions`,
`GET /api/v1/employee/targets/{target}`.

### Relationships

- `DepartmentTarget` belongsTo `Department`, `DepartmentPlan`; hasMany `Task`,
  `EmployeeTarget`.
- `EmployeeTarget` belongsTo `Employee`, `DepartmentTarget`, `AnnualPlan`; hasMany
  `Task`, `Breakdown`, `Milestone`, `Note`.
- `Task` belongsTo `Department`, `DepartmentTarget`, `EmployeeTarget`; hasMany
  `TaskAssignment`, `TaskReview`.
- Verification chain: `TaskAssignment(status=completed)` â† `TaskReview(approved)`;
  a deliverable counts only when **every non-cancelled assignment is completed**.
  Aggregate task status follows `TaskService::syncAggregateStatus()`.

## 5. Progress rules

- Department KPI: `verified deliverables / linked deliverables` (distinct task ids).
  Submitted, under-review, rejected, and in-progress work counts as pending only.
  Percent KPIs compare the measured share against the configured `target_value`.
- Employee target: its own linked tasks plus KPI deliverables assigned to that
  employee, deduplicated by task id; only the employee's verified assignments count.
- No double counting: the same task cannot add twice; re-linking is idempotent.
- Unverified submissions never increase progress.

## 6. Frontend changes

- `src/pages/departmentHead/DepartmentTargetsPage.tsx` â€” full planning workspace:
  create/edit/remove KPI, assign employees, link/unlink deliverables, verified vs
  pending deliverable list, assignee chips, verified progress bar.
- `src/pages/employee/EmployeeTargetsPage.tsx` â€” target cards now show department,
  assignee, period, deadline, verified progress, remaining target, and "No data"
  when nothing is measurable.
- `src/services/departmentHeadService.ts` â€” new types and CRUD/assign/link APIs.
- `src/services/employeePortalService.ts` â€” richer employee target fields.

The AI suggestions panel renders the API's exact no-data message:
`No targets are assigned to you yet, so there is nothing to analyse.`

## 7. Permissions

- All department-head target routes: `role:department_head,admin`.
- HR is denied (403); verified by test.
- Department Head is scoped to their own department: cross-department target read is
  404, cross-department assignment and task linking are 403.
- Employee endpoints resolve the employee from the authenticated user; other
  employees' targets are 404. AI suggestions remain Employee-role only.
- Deletes are soft deletes; tasks, assignments, reviews, and employee targets are
  preserved for audit.

## 8. Test results (actually run)

| Suite | Result |
|---|---|
| `DepartmentTargetIntegrationTest` | 9 passed, 74 assertions |
| `EmployeeTargetWorkspaceTest` + integration | 22 passed, 119 assertions |
| Dashboard / TaskManagement / TaskReview / Planning / Dept-Head group | 205 passed, 1038 assertions |
| Full backend suite | 1079 passed, 3 failed, 5252 assertions |
| `ScheduledNotificationCommandTest` in isolation | 5 passed, 22 assertions |
| Frontend `npm run build` | success (chunk-size warning only) |
| Full frontend suite | 360 passed, 1 failed / 361 |
| `AdminAchievementsPage.test.tsx` in isolation | 16 passed |

The 3 backend failures are all `ScheduledNotificationCommandTest` deadline-reminder
timing assertions; they pass 5/5 in isolation. The frontend failure is a 5 s
`AdminAchievementsPage` timeout that passes 16/16 in isolation. Both are
pre-existing flaky timing tests, not target-module regressions.

Live data probe (department head user #3, department 3):

- KPI #5 "Academic Compliance Documentation": 3 deliverables, 2 verified, 66.7%,
  status In Progress.
- Dashboard target card reports the identical id, completed count (2) and 66.7%.
- Employee #4: target #5 shows 75% from 3/4 verified tasks.

## 10. Optional department plan fix (2026-11-15)

The Create KPI form has always offered "No plan", but the live MySQL column was
`NOT NULL` with `ON DELETE RESTRICT`, producing
`SQLSTATE[23000] ... department_plan_id cannot be null`.

- New migration
  `2026_11_15_000001_make_department_target_plan_optional.php`:
  makes `department_targets.department_plan_id` nullable and replaces the foreign
  key with `ON DELETE SET NULL ON UPDATE CASCADE`. It is idempotent, preserves all
  rows and links, and is a no-op on fresh databases that already have the new
  definition.
- Base create migration updated so fresh installs/tests match.
- `DepartmentTargetService::updateTarget()` now distinguishes "field omitted" from
  "field explicitly null", so a plan can be cleared without dropping other data.
- API responses now include `department_plan_title`.
- The React modal sends `null` for "No plan", never `0`; shows field-specific
  Laravel validation errors; blocks double submission; refreshes from the API
  after saving; and displays "No plan linked", target value/unit, dates and status
  in the list.

### Live MySQL verification

`SHOW CREATE TABLE department_targets` confirms:
`department_plan_id bigint unsigned DEFAULT NULL` and
`FOREIGN KEY ... ON DELETE SET NULL ON UPDATE CASCADE`.

A rolled-back probe against the live `acadtrack_db` created one KPI with
`department_plan_id = NULL` and one linked to live plan #3, updated the linked row
(plan preserved), then cleared its plan. Both persisted correctly in MySQL and the
rollback left **0** probe rows.

### New API test results

`DepartmentTargetIntegrationTest`: **14 passed / 107 assertions**, including:

- TEST A: create with no plan â†’ stored `NULL`, returned and listed correctly.
- TEST B: create with an existing plan â†’ stored plan id and title.
- TEST C: plan from another department â†’ 422 on `department_plan_id`, no row.
- TEST D: invalid payload â†’ 422 field errors, no SQL/exception payload.
- TEST E: reload/list still contains the created KPI.
- TEST F: update keeps the plan and data; clearing the plan persists `NULL`.

Full backend suite: **1084 passed, 3 failed** â€” the same three
`ScheduledNotificationCommandTest` timing assertions, which pass **5/5** in
isolation. Targeted target/dashboard/task suites: **145 passed / 655 assertions**.
Frontend `npm run build`: success.

## 11. Remaining issues / notes

1. Legacy unlinked work is not auto-backfilled. Employee #19 still has 0 targets
   until the head links their completed tasks to a KPI or assigns the KPI, by
   design â€” this avoids inventing target records or fabricating data.
2. Legacy KPIs (e.g. department 3 target #5) have task assignees but no provisioned
   `employee_targets`, so the KPI's "Assigned employees" count can read 0 while its
   deliverables list assignees. Using **Assign employees** provisions the missing
   per-employee targets.
3. Employees assigned to a KPI without linked deliverables see the target with
   progress "No data" until deliverables are linked and approved. This is truthful,
   not a zero.
4. Unrelated, unchanged blockers: OCR is unconfigured (`ocr_completed = 0`), and HR /
   Department Head access to the AI assistant remains denied by existing policy.
5. Only one additive migration was added for the optional plan link; no records were
   deleted, truncated, or reset, and no seeded/mock target data was created.

## 12. Department Head view of the Admin KPI Target Register

### Root cause

The Admin KPI Target Register reads `employee_targets` through
`AdminKpiTargetService`. The Department Head page (`/department-head/targets`)
read `department_targets` instead, so the 27 existing Admin-created KPI records
were invisible and the page showed its empty state. The two tables are unrelated:
`department_targets` holds the planning/deliverable definition, while each Admin
KPI is one `employee_targets` row anchored to a responsible employee.

### Fix

- `AdminKpiTargetService` gained department-scoped read methods
  (`paginateForDepartment`, `summaryForDepartment`, `detailForDepartment`) that
  reuse the exact same query, row decoration, derived-status and achievement
  logic as the Admin register. The department filter is forced server-side.
- New read-only endpoints `GET /api/v1/department-head/kpi-targets` and
  `GET /api/v1/department-head/kpi-targets/{target}` return the register filtered
  by `employee.department_id` = the authenticated head's department. There are no
  write routes, so Department Heads cannot edit or delete Admin-created KPIs; the
  Admin endpoints remain Admin-only.
- The Department Head page now defaults to a **KPI Targets** tab that renders the
  same register table (Employee, Department, KPI, Target, Actual, Achievement,
  Tasks, Derived Status, Period End, View) with the Admin design. The existing
  Department Planning tab is preserved for the separate planning/deliverable
  module.

### Verification

- Live MySQL probe (read-only) against `acadtrack_db`: head user #3 (College of
  Information Technology, department 3) sees **4** `employee_targets` rows and a
  summary total of 4; a target from department 12 is blocked by
  `detailForDepartment`. The 27 existing KPI rows remain untouched.
- New `DepartmentKpiTargetRegisterTest`: **5 passed / 31 assertions**
  (department scoping, cross-department block, read-only enforcement, Admin
  register still working).
- Existing Department Head + Admin KPI suites: **145 passed / 581 assertions**.
- Frontend `npm run build`: success.
