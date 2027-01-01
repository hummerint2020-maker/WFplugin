# 3.31.235: leave approved on a closed payroll month (#123, R36)

**Status:** design by the read-only architect on 3.31.234. The owner answered §11 on 1 January 2027 (below). Nothing is built yet.

Paths are under `workforce-one/` unless they start with `tests/`. I read code only and ran no tests. **[D]** = deduced, not verified.

## 1. Behaviour

When an approved leave changes the pay of a closed month, the payslip stays as it is. The difference goes as one bonus or deduction to the first later month that is not closed. It is saved **together with the leave, or neither is saved**. Before deciding, the approver or HR is told the month is closed and where the difference goes, never the amount.

**Example.** Salary 9,000, divisor 30, so a day is 300. December closed with 2 absences at 8,400. On 8 January, fully paid sick leave for 10 December is approved.

| Case | Carried to January |
|---|---|
| Paid 100% | +300 (one day also leaves the balance) |
| Paid 75% | +225 |
| Unpaid, on the absent day | 0, no row |
| Unpaid, recorded by HR on a worked day | −300 |
| Absent all 26 days (closed at 0), one paid sick day | +1,500: 9,000 − 25×300 (Q1) |

## 2. Today

- **The leave change itself:** `leave_apply_final_approval()` (`includes/trait-leave.php:272`) changes request, balance, snapshots and schedule. It never looks at payroll. Its callers:
  - `trait-leave.php:558`: a request approved at once
  - `:646`, `leave_decide()`: app, My approvals, and WhatsApp (`includes/trait-whatsapp-approvals.php:206`)
  - `:897`, `leave_admin_decide()`: Requests Hub
  - `includes/trait-leave-admin.php:119`: HR record
- **Fifth path:** the pre-3.x table, `legacy_vacation_admin_decide()` (`includes/trait-admin-requests.php:465-500`), has the same defect.
- **No other path found:** no mobile API decision and no automatic approval (by search).
- **Late requests:** up to 60 days (`src/Leave/TypeRules.php:21`).
- **Corrections** carry after their COMMIT, with a "NOT CARRIED" note on failure (`includes/trait-corrections.php:603-636`). Known weaknesses: `docs/tasks/attendance-corrections.md:51`.
- **Pay figure:** `payroll_month()` counts only Approved leaves (`includes/trait-payroll.php:178-240`), so a Pending one does not affect `before`.
- **WhatsApp:** `src/WhatsApp/DecisionReply.php` voids the message on any unknown code. A "busy" code must be added there, or the approver cannot retry.

## 3. Decisions

**Same transaction.** `before` is read at the start of `leave_apply_final_approval`, `after` at its end, then the adjustments are inserted. Both figures come from one snapshot, so another save cannot leak into the difference. If a figure is unreadable, everything rolls back with code `save`.

**Preparation, before BEGIN and under the payroll lock:**
1. Read the closed months.
2. Read the figure once per closed month, which warms tables and caches.
3. Refuse with `save` if it is unreadable, or if `ews_schema_is_current()` (`includes/trait-schema.php:403`) is false. dbDelta would commit the open transaction.

If the final approval is reached for a past month without this step, it refuses.

**Lock order:** `leave_emp_<id>` (where used today) → `payroll` → BEGIN → limits, approval, leave, balance and schedule rows → adjustments.
- No payroll-lock holder asks for `leave_emp_` (close, adjustments, reopen, rules, advances, corrections, offline presses), so there is no cycle **[D, by reading]**.
- It is taken only when the leave starts before the current month, and not for a rejection. Every approval level takes it, because the last level is not known beforehand.
- Wait 20 s, or 5 s from WhatsApp, which already holds `wa_poll` (`includes/trait-whatsapp.php:344`).
- On an employee's submission it wraps only the transaction, never the redirect or notifications.
- This also closes the race between approving and closing the month.

**Busy.** New code `payroll_busy`, nothing saved. `DecisionReply` maps it to `open`.

**Once only.** The conditional Pending→Approved update and the adjustment commit together, so a retry, double click or second approver gets today's "already handled". The reason is also checked under the lock. An uncertain COMMIT behaves as today, because the adjustment shares the leave's fate.

**One adjustment per leave per closed month**, because reopening works by month. Reason, never translated: `Leave #41 (closed month 2026-12)`. The employee sees this text on the payslip, so it has no leave type.

**Target:** the first month after the closed one without a run, same as corrections.

**Reopening.**
- *The closed month M:* its leave rows are removed if their month is open. If that month is closed, reopening is refused (`carried_closed`). Match on id, employee and exact reason, **whatever the leave's status now**, since M is recomputed from the current state.
- *The month holding the adjustment:* the row stays.
- *"Check" list:* approved leaves with a day in M, `reviewed_at` later than the run's `closed_at`, and no matching row. It can also list leaves whose difference was zero.

**Cancel or return later.**
- *Leave return on:* closed months are kept (`src/Leave/LeaveReturnService.php:271, 412, 438`). Nothing to undo.
- *Leave return off:* `applyCancellation` (`:200-222`) and `applyCancellationFrom` (`:227`) have no closed-month check. A cancellation asked earlier and decided after closing removes closed days with no carry. This is the same defect reversed (Q3).

**Shared piece.** A new payroll service, used by leave now. **Corrections are not moved in this release**: carrying inside their transaction would change their order, SQL and failure notes, and another agent is editing those files. The service calls the existing `cx_payroll_net()` for the figure, so the R7 and advance rules stay in one place.

## 4. Data model and upgrade

No table, column, option or upgrade step. Existing adjustments are untouched. It is a money fix, so it is always on.

**Sites without payroll:** a leave starting this month or later sends the same SQL as now. A past-month leave adds the lock and one SELECT on runs, and nothing more when no month is closed. There is no payroll feature switch to test, so "nothing extra" is exact only for current-month leaves. If it must be exact for past ones too, an autoloaded "a month was ever closed" flag would be needed; I advise against it.

## 5. Files and functions

**New**
- `src/Payroll/ClosedMonthCarry.php`
  - `monthsIn(string $from, string $to): ?array`. `[]` without a query when `$from` is in the current month or later; `null` = not known.
  - `target(string $month): ?string`
  - `guarded(int $employeeId, string $from, string $to, callable $work, int $wait = 20)`: lock and preparation, then `$work()`. Returns its result, `'payroll_busy'` or `'save'`.
  - `before(int $employeeId, string $from, string $to): ?array`: month => net, where null = no pay; the whole result is null = refuse.
  - `carry(array $before, int $employeeId, callable $reason): ?array`: list of `{from,to}` without amounts; null = roll back.
- `src/Payroll/ClosedMonthPorts.php` (interface): lock, closed months, net, schema current, clock, audit.
- `src/Payroll/Data/WordPressAdjustmentStore.php`: first open month, reason exists, insert.
- `src/Leave/Data/WordPressLateLeaveQuery.php`: `decidedAfter(string $month, string $closedAt): array`.

**Small edits**
- `src/Payroll/CarriedDifference.php`: `leaveReason(int $id, string $month): string` and `matchLeaves(array $adjustments, array $lateLeaves, string $month): array`. `reason()` and `match()` unchanged.
- `src/Platform/Services.php`, `includes/trait-services.php`: wiring, with an anonymous port class.
- `includes/trait-leave.php`: before/carry in `leave_apply_final_approval`; `guarded()` around the transaction at 558, 646 and 897; card facts.
- `includes/trait-leave-admin.php`: `guarded()` and HR's question.
- `includes/trait-payroll.php`: `payroll_carried` (541) and `payroll_reopen_locked` (562) also take leave rows; separate audit text, because the current one says "correction #".
- `src/WhatsApp/DecisionReply.php`, `trait-whatsapp-approvals.php`, `trait-admin-requests.php`, `PayRules::ERRORS`, templates, `docs/architecture/modules.json`, Arabic translations.

Leave reaches payroll only through `$this->services()`, so no `leave->payroll` pair appears **[D: run check_modules]**. New SQL on leave tables goes in `src/Leave/Data`, so the baselines of `trait-leave.php` and `trait-leave-admin.php` do not rise.

**Flow per path**

| Path | Flow |
|---|---|
| Approved at once | `leave_emp_` → guarded → transaction (limits lock still its first statement) → release payroll → notify, redirect |
| App, My approvals, WhatsApp | today's checks → guarded → transaction → notify |
| Requests Hub | same; busy has its own notice |
| HR record | `leave_emp_` → limits and closed-month question → guarded; asks again if the closed months changed |
| Old vacation table | Q8 |

## 6. Screens

- **My approvals card, Leave page, Hub details, WhatsApp:** `The payroll of %1$s is closed. If you approve, any difference in pay goes to %2$s.`
  - Several months: `The payroll of %1$s is closed. If you approve, any difference in pay goes to the first open month after each.`
  - Not known: `It could not be checked whether the payroll of these days is closed. Open the page again before you decide.`
- **Card signal:** `Payroll closed for some of the days` (exists already for cancellations).
- **After approving, if something was carried:** `Approved. The payroll of %1$s was closed, so the difference in pay was added to %2$s.`
- **HR, before saving** (in the existing limit question box, `templates/admin/leaves.php:84`): `The payroll of %1$s is closed. Its payslip stays as it is; any difference in pay goes to %2$s.`
  - Button `Record it anyway` stays. The line "The Audit Log keeps that you recorded it over the limit." must show only when a limit is also exceeded.
- **Busy:** `Payroll is being closed or changed right now. Nothing was saved; try again in a moment.`
- **Employee's message, only if something was carried:** `The payroll of %1$s was closed, so the difference is in your pay for %2$s.`
- **Reopened notice** (`templates/admin/payroll.php:69-70`): add `The difference of %d leave(s) was removed from %s: this month has it in its figures again.` and `Check %d leave(s) of this month: they were approved after it was closed and no difference was found in a later month. If you added it by hand, remove it there. The Audit Log says which.`
- **Reopen confirmation** (`:171`): "attendance corrections" becomes `attendance corrections and late leaves`.
- **`carried_closed`:** `An attendance correction or a leave of this month was carried to a later month that is closed. …` (rest unchanged).
- **Audit:** `pay_adjustment_added`, `<name> 2027-01: bonus — Leave #41 (closed month 2026-12)`. No amount.

Approvers have no payroll access by default: `ews_administrator` lacks `ews_manage_payroll` (`includes/trait-permissions.php:54`). **Amounts show only in Payroll and the employee's own My Pay.** "If something was carried" does reveal that pay changed, but not by how much.

**A small mockup is needed:** card line, Hub line, HR question, reopening notice.

## 7. Edge cases

| Case | Result |
|---|---|
| Closed and open month | Closed part carried, open part counted normally |
| Two closed months | Two rows, possibly in the same month |
| Next month also closed | First open month after it |
| No rate or no pay that month | Leave approved, nothing carried |
| Joined later | Only paid days count |
| Archived | Cannot be approved or recorded, as today |
| Closed by an old version (no `no_attendance` key) | R7 not applied, same as corrections |
| Month with no attendance | Full difference (Q1) |
| Advance instalment | `before_advance` is compared, so the advance has no effect |
| Deduction makes net negative | Existing "net below zero" list at closing |
| Leave on a holiday or rest day | 0 |
| Half day | Does not exist for leave |
| Late or early day becomes leave | That day's deduction also comes back |
| Correction already carried for the day | Already in `before`; only the rest is carried |
| Pending employee correction on the covered day | Closes itself if nothing was recorded (`trait-corrections.php:428`); HR's own do not. Unchanged |
| Rules or salary changed since closing | Only this leave's effect is carried, but at today's rules, as corrections do |
| Employee has no payslip in the target month | The row stays there unpaid, as corrections today |
| Unreadable figure | Nothing saved, `save` |
| Adjustment deleted by hand | Not added again; shown in "Check" on reopening |

## 8. The same defect elsewhere

**Follow-up, using the same service:**
- Overtime decided after closing: `includes/trait-overtime.php:63, 159, 298`. The day is checked only at request (`src/Overtime/RequestRules.php:27`).
- Early leave: `trait-overtime.php:223, 274, 330`; checked only at request (`src/EarlyLeave/RequestRules.php:26`).
- HR's manual day record and reset: `src/Attendance/ManualRecordService.php`, `includes/trait-time-report.php:172, 193`.
- Direct schedule edits and import (`includes/trait-attendance.php:255, 431, 500`), general leave days (`includes/trait-schedule-config.php:175, 188`), past shift changes (`includes/trait-shift-history.php:258`), leave type paid % **[D: no closed-month check found by search]**.

**Already right:** schedule change requests (`src/Schedule/ScheduleChangeService.php:83, 220, 305`), corrections, offline presses. Swaps refuse a past day when decided too (`includes/trait-swap.php:269, 478`). Holiday refunds have no pay effect **[D]**.

**Old damage.** A read-only list is possible: leaves with a day in a closed month and `reviewed_at` after `closed_at`, minus those with an adjustment. It can show today's calculated difference, but not whether HR already fixed it under another reason. See Q6.

## 9. Tests

**Unit:** leave reason and match (other employee, edited text, similar ids, any status); carry with fakes (null, false, zero, plus, minus, two months, next closed, existing reason); refusal without preparation; lock not taken for a current month; `DecisionReply` with `payroll_busy`.

**`tests/e2e_leave_closed_month.py`** (model: `tests/e2e_payroll_carry.py`):
- each path, one and two levels
- closed plus open month, two closed, next also closed
- double press
- 100%, 75%, unpaid, worked day
- R7 month, old payslip, advance, holiday, no rate
- warning seen on each screen before deciding, with no amount anywhere for an approver
- HR question alone, with a limit, and with closed months changed meanwhile
- reopening with the later month open, then closed
- busy lock, month closed while the page was open
- WhatsApp busy, then a successful retry
- site without payroll: SQL unchanged for a current-month leave

**Fault injection:**
- `tests/leave_atomic_lab.php`: the four main paths on a closed month, with `pay_adjustments` and `payroll_runs` among the watched tables. Rule: an approved leave with a difference exists **if and only if** its adjustment exists. Also no DDL inside the transaction.
- `tests/money_atomic_lab.php`: reopening with leave rows.

**Rerun:** leave (all suites), my_approvals and legacy, admin_requests, whatsapp, corrections and balance, payroll (carry, close, reads, net_below_zero), advances, money_atomic, money_safety, offline_mode, level_guard, own_records, golden, check_layers, check_modules, check_translations.

**Golden:** only the release number should change. No Golden action approves a leave through this code **[D]**. The dates of the seeded pending leaves (`tests/golden/seed_approvals.php:39`) are not verified: if one starts in a past month, the added read appears on that page.

## 10. Risks

- **Longer payroll lock:** up to three month calculations for one employee per closed month. Measure it on a large site.
- **MySQL 5.6** keeps one named lock per connection, so taking `payroll` drops `leave_emp_` or `wa_poll`. Conditional updates still protect the leave. Accept and note it.
- **Persistent object cache:** `payroll_fresh()` (`trait-payroll.php:445`) re-reads options inside the transaction. Small risk of a stale value; `payroll_rules_write` already does this.
- **Salary saves do not take the payroll lock.** The single snapshot protects the difference.
- **Overlap with #121 and #127-#132:** logic stays in new files. `trait-corrections.php` is not edited.

## 11. Open questions for the owner

1. **The employee had no attendance all month and was paid 0; one sick day is then approved. What is carried?** (a) The full difference, 1,500 in the example. (b) Only that day, 300. (c) Stop and ask HR. *Recommend (a): it is what they would have got if approved in time.*
2. **The month closed after the approver's page or WhatsApp message was sent. What happens?** (a) Approve, and say so in the answer. (b) Refuse once and show the warning first. *Recommend (a): the approver's decision is about the leave, and the pay is corrected either way.* Note: "sees it before deciding" is then not strictly met in this rare case; (b) meets it fully.
3. **Leave return is off and a cancellation is approved after the month closed.** (a) Carry the difference back. (b) Keep those days as leave. (c) Leave as today. *Recommend (a): the same mistake in the other direction. It adds a little to this release.*
4. **HR records a leave in a closed month.** (a) Ask before saving. (b) Only a note afterwards. *Recommend (a): the screen already has such a question for limits.*
5. **Tell the employee that the difference is in the next month's pay?** (a) Yes, without the amount. (b) No. *Recommend (a): it avoids questions to HR.*
6. **Leaves already approved on closed months in the past.** (a) A read-only list for HR in the next release. (b) In this one. (c) None. *Recommend (a): nothing is paid automatically, and it does not delay the fix.*
7. **Overtime, early leave and manual day records have the same problem.** (a) Next release. (b) All now. *Recommend (a): smaller and safer steps.*
8. **Old vacation requests from before version 3 that touch a closed month.** (a) Refuse, and say to record it from Leaves. (b) Carry for them too. *Recommend (a): very few should remain, and that screen already does it correctly.*

## 12. The owner's answers (1 January 2027)

1. A month paid 0 for no attendance, one paid sick day approved later: **the full difference**.
2. The month closed after the page or message was sent: **approve, and say so in the answer**.
3. Leave return off, a cancellation approved after the month closed: **the difference is carried**.
4. HR records a leave in a closed month: **ask before saving**.
5. The employee is told that the difference is in a later month's pay, **without the amount**.
6. Leaves approved on closed months in the past: **left as they are, no list**.
7. Overtime, early leave and manual day records: **all in this release** (§13).
8. Vacation requests from before version 3 that touch a closed month: **refused, with the way to record it from Leaves**.

*Lines are current on the branch, under `workforce-one/`. `OT` = `includes/trait-overtime.php`. [D] = deduced, not verified. No tests were run.*

**Two things change in §3, §5, §6 and §9 because of answer 6 (no list of past leaves):**
- The "Check" list of late leaves on reopening is dropped, with its string and `WordPressLateLeaveQuery`.
- Rows are matched by their exact text and employee only.

## 13. Overtime, early leave, manual day records

### 13.1 Does pay depend on it?

| Change | Effect on pay |
|---|---|
| Overtime approved | Only if the time was worked inside the approved window (`src/Reports/DayMetrics.php`, `overtime()`, `offDayOvertime()`; read at `includes/trait-reports.php:356`). Zero or a bonus. Zero with the overtime feature off. |
| Early leave approved | Reduces that day's early minutes (`src/Payroll/PayCalculator.php`, `approved_early`). Zero or a bonus. |
| Sign In / Out added, edited, reset | Absence, lateness, early leave, overtime, and "no attendance all month". Either direction. |
| Breaks (also deleted by Reset Day) | None: pay never uses net or break minutes. |
| Rejecting, withdrawing | None. Only Pending can be withdrawn (`OT:441, 452`); nothing cancels an approved one. |
| Creating a request | None: the day must be today or later. Includes overtime approved at once (`OT:153`). |

### 13.2 Paths and changes

| Path | Today | Change |
|---|---|---|
| Overtime, levels (`OT:178-187`) | Raw transaction, no lock. `$fail` redirects inside it. | The block becomes a closure that returns `true` or a code, run by `WholeSave` inside `guarded()`. Redirect after the lock is released. |
| Overtime, no levels (`OT:203`) | One UPDATE, no transaction or lock | Past month, approve: `guarded()` + `WholeSave`. Otherwise as today. |
| Overtime, Hub, levels (`OT:305-312`) | Raw transaction, no lock | As levels |
| Overtime, Hub, no levels (`OT:326`) | One UPDATE | As no levels |
| Early leave, app (`OT:287-290`) | Raw transaction, no lock | `guarded()` + `WholeSave` |
| Early leave, Hub (`OT:337`) | One UPDATE | As no levels |
| Manual add or edit (`includes/trait-time-report.php:172`, `src/Attendance/ManualRecordService.php`, `save()`) | One INSERT or UPDATE, no transaction, no lock | See 13.4 |
| Reset Day (`trait-time-report.php:193`, service `reset()`) | Two DELETEs, no transaction, no lock | See 13.4 |

- My approvals posts to the same overtime and early leave handlers (`OT:356, 389`). Neither has a WhatsApp or mobile API decision (by search).
- Single-record delete does not exist: HR can only reset the day. `TimeLogStore::delete()` is used by Sign In and the automatic records to undo their own row.
- The carry goes right after `overtime_set_status()` (`OT:63`) and `early_leave_set_status()` (`OT:223`), on approval only. `before` is read before them.
- No other hand-written path to the time log was found, apart from corrections (`includes/trait-corrections.php:554`).

### 13.3 The shared service

```php
// $days: list<array{employee:int, from:string, to:string}>
guarded(array $days, callable $work, int $wait = 20)        // $work()'s result | 'payroll_busy' | 'save'
before(array $days): ?array                                 // "employee|month" => ?float; null = refuse
carry(array $before, string $kind, int $id, array $days): ?array   // list of {employee, from, to}; null = roll back
```

`$days` is a list because an edit can move a record to another day, month or employee: **up to two employees and two months**, each with its own difference.

Reasons, built by `CarriedDifference::reasonFor()`. Never translated, never changed later:

| Kind | Text |
|---|---|
| `leave` | `Leave #41 (closed month 2026-12)` |
| `leave_cancel` | `Leave #41 cancelled (closed month 2026-12)` |
| `overtime` | `Overtime #12 for 2026-12-27 (closed month 2026-12)` |
| `early_leave` | `Early leave #7 for 2026-12-27 (closed month 2026-12)` |
| `day` | `Sign In / Out of 2026-12-27, change 1 (closed month 2026-12)` |

**Once only**
- *Requests:* Pending→Approved happens once and commits with the adjustment.
- *Manual records need no token.* Each press compares the real state before and after, under the payroll lock:
  - A double press of an edit or a reset finds the change already there: difference 0, no row.
  - A double press of an add is refused as `duplicate`, because the checks now run under the lock.
  - A real second edit carries only its own difference.
  - After an uncertain COMMIT, trying again is safe for the same reason.
- "Change N" is the highest N already used for that employee and day, plus 1, read under the lock. It only makes the text readable. An existing text never causes a skip.

**Reopening a month, all kinds.** `payroll_carried()` (`includes/trait-payroll.php:541`) searches the five beginnings. New `matchCarried($adjustments, $month)`:
- Exact text, closed month = M, adjustment month later than M → **removed**.
- If any such row sits in a closed month → `carried_closed`, nothing changed.
- Starts like ours but is not exact → left alone and counted in "Check".

Corrections keep `match()` unchanged. Manual rows cannot be checked against a source, since Reset Day deletes it; the exact text is enough, because M is calculated again from scratch.

### 13.4 Manual records, exact change

1. `admin_time_save()` always reads the old row on an edit (`byId`; today only with achievements on). `$days` = old and new employee/day.
2. `monthsIn()` empty → today's path, unchanged. Not known → `save`.
3. `save()` and `reset()` get a last parameter `?callable $around = null`. After the checks pass, the write goes through it. Audit follows the result, so a failure entry is not rolled back with the save.
4. Without HR's yes, `$around` answers `ask` and writes nothing. With it, the whole `save()` runs inside `guarded()`, and `$around` runs `before` → write → `carry` in one `WholeSave`.
5. Reset Day on a closed month: break table checked **before** BEGIN (it can create a table), both DELETEs inside, break reminders cleared **after** COMMIT. `deleteDay()` turns a failed DELETE into 0 (`src/Attendance/Data/WordPressTimeLogStore.php:151`, `WordPressBreakStore.php:75`), so this path needs a variant that reports failure.
6. Achievement updates stay after the save.

### 13.5 Screens

Same principles as the mockup: no amounts for anyone outside Payroll.

- **Overtime and early leave, before** (My approvals card, Overtime and Leave pages, Hub): the §6 line, `The payroll of %1$s is closed. If you approve, any difference in pay goes to %2$s.` It sits directly above the buttons.
- **After approving, if something was carried:** `Approved. The payroll of %1$s was closed, so the difference in pay was added to %2$s.`
- **Employee's message:** today's text plus the §6 sentence, only if something was carried.
- **Manual add, edit, Reset Day: ask before saving**, as the mockup shows and as answer 4 does for leave. A line on the form is not enough, because the date is chosen in the form.
  - `%1$s, %2$s, %3$s %4$s: not saved yet.` (employee, day, event, time)
  - `%1$s, %2$s: not reset yet. Its Sign In / Out records will be deleted.`
  - `The payroll of %1$s is closed. Its payslip stays as it is; any difference in pay goes to %2$s.`
  - Buttons: `Save it anyway` / `Reset it anyway` / `Cancel`
  - What was typed waits 10 minutes, as `leave_limit_ask()` does (`includes/trait-leave-limits.php:197`). Asked again if the closed months changed.
- **After saving, if something was carried:** `Saved. The payroll of %1$s was closed, so the difference in pay was added to %2$s.`
- **Busy:** the §6 text, added to the overtime, early leave, time report and Hub messages.
- **Reopened notice** (`templates/admin/payroll.php:69-70`):
  - `The difference of %1$s was removed from %2$s: this month has it in its figures again.` `%1$s` lists the kinds, e.g. `1 leave and 1 overtime request`, `2 changes of Sign In / Out records`, `1 cancelled leave`.
  - `Check %d item(s) of this month: the difference was not carried by the plugin, or somebody changed it by hand. If it was added to a later month, remove it there. The Audit Log says which.`
- **Reopen confirmation** (`:171`): `What was carried from it to a later open month is taken back.`
- **`carried_closed`:** `A difference of this month was carried to a later month that is closed. Nothing was changed: reopen the later month first, or the difference is paid or deducted twice.`

### 13.6 Interactions

- **Approved correction on the same day:** it carries under the same payroll lock, so the two never mix. Resetting the day also deletes the correction's rows; the reset carries the opposite difference, so the sum stays right. Reopening removes both.
- **Offline presses:** a past day is recorded under the same lock, and a closed month becomes a correction (`includes/trait-offline-mode.php:365`). No change.
- **Automatic attendance:** writes only today and yesterday (`src/Attendance/AutoAttendanceService.php:66-87`), so it can touch a past month only on the 1st, without the payroll lock. An open Sign In blocks closing ("needs review"), so the risk is small **[D]**. Out of this release.
- **Manual record on a day covered by a leave:** the day stays leave, so lateness and absence do not change; overtime can. "No attendance all month" can also change if the leave is unpaid. The comparison covers all of these.

### 13.7 Cancellation after closing (answer 3)

- **Where:** in `leave_apply_cancellation()` (`includes/trait-leave.php:348`), only when Leave return is off: `before` → service → `carry('leave_cancel', $id)`. `LeaveReturnService` is not edited. With Leave return on, closed months are already kept.
- **Lock:** `guarded()` over first to last day of the leave, around the transaction in `leave_cancel_decide()` (calls it at `:851`) and both in `leave_admin_decide()` (at `:896`). Approvals only.
- **Examples** (day = 300): a paid leave day cancelled, employee did not come: −300. Came on time: 0. Unpaid leave cancelled, came on time: +300.
- **Both directions on one leave:** the texts differ, so both rows are kept and both are removed on reopening. Today this cannot happen for the same closed month: a leave already started cannot be cancelled whole, and "back at work" must be today or later (`src/Leave/CancellationRules.php:34, 56`).
- **Card:** the same warning line.

### 13.8 Pre-3 vacation requests (answer 8)

`legacy_vacation_admin_decide()` (`includes/trait-admin-requests.php:465`): approval only, checked under the payroll lock. New Hub outcome: `This request covers a closed payroll month, so it cannot be approved here. Reject it, then record the leave from Leaves.`

## 14. Out of this release, same defect

| Change | Where | Who it affects |
|---|---|---|
| One schedule day | `includes/trait-attendance.php:431` | One employee: can use the service |
| Schedule grid, import | `trait-attendance.php:405, 507` | Many: a loop per employee is slow under the lock; needs its own design |
| General leave days | `includes/trait-schedule-config.php:175, 188` | Everyone |
| Shift change from a past day | `includes/trait-shift-history.php:258` | One employee, perhaps several closed months: can use the service |
| Leave type paid % | `includes/trait-leave-admin.php:141` | Everyone with that type |

For "everyone" changes, a warning or a refusal fits better than carrying.

## 15. Tests, Golden, risks, build order

**Extra tests**
- *Unit:* all five texts and their matching; "change N"; two employees and two months in one edit.
- *E2E:*
  - overtime and early leave: each path in 13.2, worked and not worked
  - add, edit, reset; moving a record to another day, month and employee
  - double press, and a real second edit
  - question, cancel, closed months changed meanwhile
  - correction then reset; record on a leave day
  - cancellation in three cases, with Leave return on and off
  - pre-3 refusal
  - reopening with all kinds together, then with the later month closed
- *Fault injection:* each new path, in `tests/money_atomic_lab.php`. Same rule: the change and its adjustment both exist, or neither. Include a failed second DELETE.
- *Rerun also:* overtime, time_report, attendance, auto_attendance, early_sign_in, offline_mode, hub_reports.

**Golden** (`tests/golden/actions_records.php`)
- Manual edits (`man_edit…`) gain one SELECT of the old row.
- These actions also use yesterday's date. **On the 1st of a month yesterday is a past month**, so the lock and the closed-month read would appear. Record and compare on another day, or fix the date in the seed.
- No Golden action was found for the overtime or early leave decision handlers.

**Risks**
- The overtime block changes shape (redirects leave the transaction). This is the largest edit to existing code; `tests/e2e_overtime.py` covers today's behaviour.
- A manual edit across two employees and two closed months makes up to four pay calculations, three times each (preparation, before, after).
- `overtime->payroll` and more `attendance->payroll` references are not allowed, so everything goes through `$this->services()` **[D: run check_modules]**.

**Build order, each step testable alone**
1. Texts and matching, service, store, wiring: unit tests only.
2. Reopening for all kinds, and its strings: tested with inserted rows.
3. Leave: four paths, HR question, screens, employee message.
4. Cancellation and the pre-3 refusal.
5. Early leave, then overtime: first the change of shape alone with the existing tests passing, then the carry.
6. Manual records: `$around` with no behaviour change, then question and carry, then Reset Day.
7. Fault injection, translations, full rerun, Golden.

Step 2 must ship with or before steps 3-6: otherwise a reopened month would pay a difference twice.

## 16. New question for the owner

9. **HR changes a Sign In / Out in a closed month and the employee's next pay changes. Do we tell the employee?** Today a manual change sends no message. (a) Yes, without the amount. (b) No; they see the line in the next payslip. *Recommend (a): it can be a deduction, and answer 5 already does this for leave.* Text: `Your attendance of %1$s was changed. The payroll of %2$s was closed, so the difference is in your pay for %3$s.`

The owner (1 January 2027): **yes, without the amount**. The mockup is approved.

## 17. As built (3.31.235)

Where the code differs from the design:
- `carry($before, $kind, $id)` returns true, or false for "take the change back"; what was carried is read with `carried()`, after the save. `$days` is not passed again: `before()` keeps each month's day.
- A request's reason that is already there is skipped ("added once"). A day's never is.
- The words for the screens are in a trait of their own, `includes/trait-closed-month.php`.
- After a month is reopened the page counts corrections and other adjustments to check apart.
- A manual record or Reset Day of **any** day before this month takes the lock of closing a month, not only one whose month is known to be closed: the month could close between the question and the save. For this month nothing is locked.
- `deleteDay()` of the two stores answers null when the database refused, instead of a second method.
- An edited record that somebody moved to another day or employee since it was read is not saved ("could not be saved"): the difference would be worked out for the wrong day.
- From the Hub, and when HR records a leave, the employee hears nothing today. They are now told when, and only when, their next pay changes.
- The Hub shows the refusal of a pre-3 request on its row, before anybody presses Approve.
- Faults are in a lab of their own, `tests/closed_month_lab.php`; the screens in `tests/e2e_leave_closed_month.py`.

## 18. The review (read-only, of the release diff)

No way found to lose, double or half-save a difference, and no hole in permissions or privacy. Fixed:
- **A leave only shortened** was told as cancelled when decided from the Hub: the words are now one function, used by the app and the Hub.
- **The closed-month line of the WhatsApp prompt** was written before the language was switched to the approver's, and its "could not be checked… open the page again" is not for a message. It is written after the switch, and left out when the month could not be read (the decision itself then refuses).
- **Somebody who left** and has no pay in the month the difference goes to: whoever saves the change is told to settle it by hand, and so does the Audit Log; the employee is not told of a pay they will not get. The same when they have a payslip of the closed month but their pay of it cannot be worked out again (archived since, with no last working day): until now the difference was dropped without a word.
- **A question kept from before the update** (10 minutes) stopped the Leaves page with an error on PHP 8.
- **The closed months are read once under the lock**, never again inside the transaction, as reading them can make a missing table.
- Tests: the lab's break was never there; "said once" is now looked for in the page; added: WhatsApp (prompt, busy, answer, Arabic), a manager who is not an administrator, a month with no attendance, a leave paid in part, a record moved to an open and to another closed month, somebody who left.

Also changed on the way: a record that the database refused to save says its reason in the Audit Log (it said "Database error").

Not changed: a closed month with **no payslip** for the person (their salary was entered after it was closed). The difference is still carried, as approved corrections have always done. Changing it changes corrections too, so it is a question for the owner.

**The owner (1 January 2027): no, nothing is carried.** The month was never paid to them, so there is no difference; whoever approves is told to settle it by hand. Attendance corrections too. Not in 3.31.235: a later release.
