# AI on reports, part 2: requests and the attendance schedule

Status: owner's request recorded; decisions and design next.

## Owner's request (2026-12-01)
"عايزين نضيف الطلبات و جدول الحضور" — the questions about the reports (3.31.172, docs/tasks/ai-reports.md) answer about
attendance and leave only; add **requests** and the **attendance schedule** (who works from the office, from home, off, on which days).

## Unchanged from part 1 (binding, docs/tasks/ai-reports.md)
- The plugin computes every number from its own data; Gemini only picks one of a fixed list of queries and explains the result;
  the plugin's own table is always shown; a number Gemini writes that is not in the result withholds its words.
- A manager asks about their own department only (the Reports scope); administrators about everyone.
- Never sent to Google: emails, phones, national IDs, logins, pay, leave reasons, Sign In places and times.
- Switchable; nothing changes for a site that does not turn it on.

## Owner's decisions (cards, 2026-12-01)
| # | Question | Answer |
|---|---|---|
| 1 | Which requests | **Time and attendance**: leave, early leave, overtime, attendance corrections, shift swaps, schedule changes. Not HR letters, not advances. |
| 2 | What about requests | **Counts and status** (how many, waiting / approved / rejected, per kind, in a period); **who has requests** (e.g. "who has more than 3 overtime requests this month?"); **overdue ones and with whom** (waiting past their deadline, at which approver). |
| 3 | What about the schedule | **Who is in the office on a day** (count, share, names); **office days per employee** (e.g. "who has fewer than 3 office days this week?"); **the schedule against attendance** (planned Office but absent, came while not planned). |
| 4 | Schedule period | **The past, and this week and next week** (planning); attendance and leave stay past only. |
| 5 | Changes to a locked week | **Any change made after a week became final (week lock) is a change, whoever made it, administrators included, and the answer says so**: which days changed after the lock, from what to what, by whom and when (owner, 2026-12-01). |

## Design (read-only architect, 2026-12-01)
Binding: decisions 1–5 above and part 1 (docs/tasks/ai-reports.md). Product questions are in §11, not settled here.

### 1. Approach
Same three steps as part 1:
1. **Pick:** Gemini picks a query (`ReportQueries::validate`).
2. **Compute:** the plugin computes the result.
3. **Explain:** Gemini explains it (`ReportAnswer::read`).

There are seven new queries in two families, `requests_*` and `schedule_*`. No schema change and no migration.

New code:
- Pure classes: `src/Ai/RequestFacts.php` and `src/Ai/ScheduleFacts.php`.
- Traits in module `reports`: `includes/trait-ai-reports-requests.php` (`air_run_requests()`) and `includes/trait-ai-reports-schedule.php` (`air_run_schedule()`). `air_run()` dispatches to them.
- No new SQL in traits. Every read goes through `services()`, and every function called in another module is listed in that module's `api`.

### 2. New queries (`src/Ai/ReportQueries.php`)
| Query | Metrics | Extra params |
|---|---|---|
| `requests_totals` | all, waiting, approved, rejected, withdrawn, cancelled | kind, group_by none/kind/department/team, compare |
| `requests_people` | same | kind, status, op/value, sort, limit |
| `requests_overdue` | overdue, waiting | kind, limit (now; no period) |
| `schedule_day` | office, home, leave, business_trip, off, not_set, office_share | date, or weekday + period; category (names list); group_by |
| `schedule_people` | office_days, home_days, leave_days, off_days, not_set_days | period (next_week allowed), op/value |
| `schedule_vs_attendance` | planned_office_absent, came_unplanned, planned_office_present | totals, or people with op |
| `schedule_changes` | changes, people, by_requests, by_edits | period (next_week allowed) |

Enums:
- `KINDS` = leave, early_leave, overtime, correction, shift_swap, schedule_change (decision 1).
- `CATEGORIES` = office, home, leave, business_trip, off, not_set.
- `WEEKDAYS` = sunday … saturday.

`FIELDS` gains `kind`, `status`, `category`, `date`, `weekday`. `GROUP` gains `kind`.

Validation:
- **`next_week`** is a new preset (`report_work_week_range(null,+1)`). It is accepted only for `schedule_day`, `schedule_people` and `schedule_changes`. Any other query with a future end is refused with the reason `future` (`ai_future`).
- **`this_week` for the schedule** keeps the whole week. A schedule custom range ends at the end of next week at the latest and is at most 31 days long.
- **`weekday`** is resolved to a date by the plugin inside this, last or next week. A non-working day is refused.
- **`schedule_vs_attendance`** ends at today at the latest.
- **Kinds:** only kinds whose feature is on are offered. A kind that is off is refused as out of scope.
- **`schedule_changes`** is offered only while the week lock is on.

### 3. Computation
Scope is `air_scope()`, unchanged: active employees, and a manager's own department.

**Requests: counts**
- New read method `HubReportQuery::countsByEmployee()`, with `{$emp} AS e` added to the union.
- Kinds map to Hub types: leave is `leave` plus `legacy_vacation`. `face_reset`, `hr_letter` and `leave_cancellation` are never counted.
- **Schedule changes** are not in the Hub read model, so the Hub tab is unchanged. They are counted with a new `ScheduleChangeStore::requestedBetween()`, which never reads the reason or the notes. Statuses map as:
  - pending → waiting
  - approved or partial → approved
  - rejected → rejected
  - withdrawn → withdrawn
  - expired or closed → cancelled
- Swaps and schedule changes count for their requester.
- Archived employees are left out.
- Only counts are sent.

**Requests: overdue**
- New read method `ApprovalReads::openSteps()`, using `overdueCandidates()` (at most 500 per workflow), over the workflows vacation, overtime, attendance_correction, shift_swap and schedule_change.
- **Overdue** means `WorkingHours::between(pending_since, now) >= approval_overdue_hours(workflow)`, the same rule My approvals uses. A step without `pending_since` is not counted, and nothing is written.
- **The approver** is the employee's name, never a WordPress `display_name`. A substitute shows as "A for B". A level rerouted with no approver shows as "Administrators".
- Requests outside the engine (legacy) are never overdue. They are counted as `waiting_without_deadline` (Q1).
- Result: kind **`list`** with the columns kind, name, department, since (date), hours (integer), approver. Longest waiting first, 20 at most, with `rows_total`.

**Schedule**
- Reads go through `scheduleDays()->rowsBetween()`, cut to the scope.
- `ScheduleFacts::category()` sorts each day into a category:
  - **office:** the office-minimum statuses (`om_cfg`, default Office);
  - **home:** the wfh icon;
  - **leave:** the leave rule, or Vacation;
  - **business_trip:** the business_trip rule;
  - **off:** no sign-in needed;
  - **not_set:** no row, or Not Set.

  Approved leave is already Vacation in the schedule.
- **`schedule_day`** gives counts per category and the office share (office ÷ people planned). With `category` it gives a names list (20 at most); with `group_by` it gives groups. A holiday or non-working day gets "no working day".
- **`schedule_people`** gives per-person day counts. Days not planned yet are `not_set_days`, with a footer note.
- **`schedule_vs_attendance`** uses `report_days()` (with off days included):
  - `planned_office_absent`: the category is office and the result is Absent;
  - `planned_office_present`: the category is office and the result is Present or Late;
  - `came_unplanned`: a sign-in on an off, not_set or leave day, or on a non-working day.

  A WFH day with a sign-in does not count (Q3). Sign-in times and places are never sent.

### 4. Changes to a final week (decision 5)
**Where these changes are recorded today** (`ews_audit_log`; `user_id` and `created_at` give who and when). Administrators pass the override and are audited the same way.

| Path | Action | From → to |
|---|---|---|
| Attendance grid, single cell, CSV import | `schedule_locked_edit` | yes |
| Leave approval, HR-recorded leave, legacy vacation | `schedule_locked_by_leave` | no (dates only; to = Vacation) |
| Swap | `schedule_locked_by_swap` | no |
| Leave cancel, return, restore | `schedule_locked_by_leave_cancel` / `_leave_restore` | no |
| Holiday refund | `schedule_locked_by_leave_holiday_refund` | no |
| Schedule change | `schedule_locked_by_schedule_change` | no |

**Gaps**
- **G1:** a branch-only change on a final day writes no audit row.
- **G2:** the request-made changes have no from → to.
- **G3:** a single-cell save is audited even when the status did not change.
- **G4:** a planner apply can cross the cutoff between drafting and applying.
- **G5:** nothing is recorded while the week lock is off. That is consistent, because weeks are not final then.

**Closing them**
- **At read time (G2, G3):**
  - **Swap:** the swap row's requester and target statuses (`swap_statuses_of()`).
  - **Schedule change:** `ScheduleChangeStore::daysOf()` old and new statuses.
  - **Leave, cancel, restore:** the snapshots (`LeaveDayQuery::snapshotsOf()`).
  - **Legacy vacation and holiday refund:** shown as "—".
  - Days where from = to are dropped.
- **Forward, behind the new schedule sub-switch:**
  - **G1:** the grid audits branch X → Y.
  - **G2 residue:** `week_lock_record_request(..., $changes)` appends "d: A → B".
  - **G4:** a separate small fix (`sp_apply` re-checks the lock).

**Reading the changes**
- A new read model, `Platform\AuditReads::byActionPrefix('schedule_locked_', since)`, SELECT only, leaving out `schedule_locked_refused`.
- `ScheduleFacts::lockedChange()` parses each row. The rows are kept when the day is in the period and the employee is in scope. The person who made the change is named even when outside the scope, and user 0 shows as "Automatic".
- Result: kind `list` with the columns date, name, from, to, by, at, source. Totals: changes, people, by_requests, by_edits.
- Week lock off: `ai_no_lock`.

### 5. Privacy, switch, number check
**Newly sent (call 2):**
- request kinds and status counts;
- overdue rows: employee, department, kind, since, whole hours, **approver's name**;
- schedule status names and categories, the office share, names in a category;
- planned-against-actual counts;
- locked-week changes: day, employee, from and to, **who made the change**, when, source.

**Never sent:**
- reasons, notes and decision notes;
- leave types;
- amounts, overtime hours and pay;
- ids;
- Sign In times and places;
- branch names;
- `display_name` and logins.

The Features "What is sent" list gains two lines, and "Never sent" gains "request reasons and notes, amounts".

**Switch (proposal, Q4):** two sub-switches in `ews_ai_reports` (`requests`, `schedule`), both default off. With them off:
- the catalogue is unchanged;
- a stale pick is refused;
- no forward records are written;
- the chips are unchanged.

**Number check:** no code change. `hours` and `office_share` are integers, and `at` is sent as Y-m-d H:i. The explain instruction gains: "for lists, name only people in the rows; say the total if rows_total is larger". The 20-row cap applies to lists too.

### 6. UI
- **Table kind `list`** in `report-ask.php`, with dates formatted and "from → to" in one cell.
- **Footer:** the report name (Requests or Schedule). Links: requests → the Hub Reports tab for admins; schedule → the Attendance page week.
- **Chips:**
  - "Who has more than 3 overtime requests this month?"
  - "Which requests are overdue, and with whom?"
  - "Who is in the office on Sunday?"
  - "Who has fewer than 3 office days next week?"
  - "What changed in this week after it became final?"
- **Features card:** the two sub-switches and the "What is sent" lines.
- **Mockups** (`docs/mockups/ai-reports-2/`): ask-office-day, ask-overdue, ask-schedule-people, ask-vs-attendance, ask-changes, ask-future-refused, features, and the phone layout of a list.

### 7. Edge cases
- **Future dates** for attendance, leave and requests are refused.
- **Next week not planned yet:** counted as not_set, with the count shown.
- **Holidays** are not working days.
- **Swaps** count in the requester's department, and the target is named only when in scope.
- **Archived employees** are left out.
- **Legacy requests** are never overdue.
- **Employee-name filter:** works for every family.
- **A schedule change HR makes for others** counts for its requester.

### 8. Files
**Changed:**
- `ReportQueries`, `ReportAnswer` (the instruction), `trait-ai-reports`, `report-ask.php`
- `AiSettings`, `trait-ai`, `features.php`
- `HubReportQuery` and its store, `ApprovalReads`, `ScheduleChangeStore`, `LeaveDayQuery`
- `trait-swap` (`swap_statuses_of`)
- `trait-attendance` (G1, gated), `trait-week-lock` (`$changes`, gated)
- languages, CHANGELOG

**New:** `RequestFacts`, `ScheduleFacts`, `Platform/AuditReads` and its WordPress implementation, and the two traits.

**modules.json `api`:** approval_overdue_hours, om_settings, schedule_type_config, swap_statuses_of, swap_enabled, overtime_enabled.

### 9. Tests
**Unit:**
- validate: next_week only for the schedule queries, the end caps, weekday resolution, kinds, enums;
- RequestFacts: the status map, Hub types, the overdue boundary;
- ScheduleFacts: categories, the vs-attendance truth tables, `lockedChange` parsing (every format), from = to dropped;
- the privacy allow-list recursion;
- ReportAnswer with lists.

**E2E:**
- off: golden identical, no new audit rows;
- request totals equal to the Hub tiles;
- overdue with approver, substitute and admins, and legacy not listed;
- office day with names (matching office minimum), office days, an unplanned next week;
- vs attendance matching `report_days`;
- a future attendance question refused;
- locked-week changes by an admin override, a manager override, a leave, a swap and a schedule change, and G1 only with the switch on;
- a manager's scope;
- privacy: no reason, note, amount or login sent.

**Regression:** hub reports, week lock, planner, office minimum, my approvals, golden, phpstan, phpcs, modules, layers, translations.

### 10. Risks
- Approver and changer names from outside the department go to Google.
- The 500-step cap per workflow.
- "Office" means the office-minimum statuses.
- Counts cover active employees only, unlike the Hub.
- `schedule_changes` parses the audit text, so a format test pins it.
- No branch or legacy from → to before the switch was turned on.
- The 31-day cap.
- G4 stays until its separate fix.

### 11. Open questions for the owner
1. Requests with no approval workflow (every early leave, legacy ones): never overdue (proposed), or overdue after 24 working hours, shown as "Anyone who can manage Sign In / Out"?
2. Leave cancellations: left out of the request counts (proposed), or counted with leave?
3. "Came while not planned": only a sign-in on an off, not-set or leave day (proposed), or also a WFH day signed in at an office branch (the place is used locally, never sent)?
4. Switches: two sub-switches, Requests and Schedule, off by default (proposed), or the one existing switch?
5. Managers by default through "Ask AI about reports" (as attendance is), or administrators only at first?

## Owner's answers to the open questions (cards, 2026-12-01) — binding
| # | Answer |
|---|---|
| Q1 | Requests with no approval workflow (every early leave, legacy ones) are **never overdue**: counted as "waiting with no deadline". |
| Q2 | Leave cancellations are **their own kind** (as in the Requests Hub): not counted with leave; `KINDS` gains `leave_cancellation`. |
| Q3 | "Came while not planned" **also includes a WFH day signed in at the office** (the sign-in place is read locally and never sent to Google), besides a sign-in on an off, not-set or leave day. |
| Q4/Q5 | **Two sub-switches** ("Requests", "Schedule") inside the AI on reports card, off by default; **managers too**, through "Ask AI about reports", about their own department as for attendance. |

## Owner's answers after the test zip (2026-12-01) — binding
- The office share is office ÷ **everyone in scope** (as in the mockup, "9 of 14"), not ÷ the people with a plan.
- The "Clear the conversation" fix applies whether or not the sub-switches are on (it fixes part 1's button).
