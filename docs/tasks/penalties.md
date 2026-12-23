# Penalties (brief; goes to docs/tasks/penalties.md on its own branch after PR #101 is merged)

Owner, 2026-12-23: "الجزاءات المباشرة والجزاءات والتحقيقات (جديدة)".

Decided (cards, 2026-12-23)
1. Direct penalties: the program suggests from attendance by the regulation; a person confirms or dismisses. Also entered by hand.
2. One deduction only: a day with a deduction penalty has no lateness deduction in payroll for the same thing.
3. A manager reports people under them; HR decides.
4. Release 1: the regulation, direct penalties, the payroll link. Release 2: investigations.

Law (14/2025): from published summaries only, the text could not be opened here (hosts not allowed). A lawyer must check before use: written notice and
hearing before any penalty; oral when a warning or up to one day; 5 days of basic pay for one violation and in one month; investigation starts within 7
days of discovery, penalty within 30 days of its end; dismissal belongs to the labour court.

Open: when the count of repeats starts again; how long the employee has to reply; who hears a grievance and until when.

---

# Direct penalties, release 1: design

Read-only study at 3.31.210. Nothing was edited or run. Line numbers are from this tree. Paths are relative to `workforce-one/` unless noted.

## 0. Three findings that shape the design
1. **Strict "the penalty replaces the deduction" can reward the violation.** Absence costs `absence_days` (default 1 day, on basic + allowances). A ½-day penalty that replaces it *raises* the pay. The same happens with 3 hours late and a ¼-day penalty. The design uses "one deduction, the larger of the two" (Q1).
2. **A month cannot close while a Sign Out is missing** (`trait-payroll.php:317`). HR must correct every "forgot to sign out" day, so a correction cannot simply erase that violation (Q3).
3. **Corrections recompute closed months.** `cx_payroll_net` / `cx_payroll_carry` (`trait-corrections.php:536-582`) call `payroll_month()` before and after, and carry the difference. Penalties must return the same figures for a closed month on both calls, or money is lost or doubled.

## 1. Data model
New module `penalties`: `includes/trait-penalties.php` (pages, permissions), `includes/trait-penalties-run.php` (job, payroll), `src/Penalties/*`. Five InnoDB tables, created only when the feature is first switched on (as `announce_features_validate`, `trait-announcements.php:211`). `ews_schema_target()` is not bumped. `ews_penalties_made` (autoloaded int) versions later table or role changes.

**`ews_penalties`** (the case)
- `id`, `submit_token CHAR(36) UNIQUE`, `day_key VARCHAR(80) UNIQUE`, `rev`
- `employee_id`, `work_date`, `source` (auto|manager|hr), `kind` (late|early|absent|missing_out|manual), `violation_id`, `rule_version`
- `facts TEXT` (JSON: minutes, in/out, shift), `details TEXT`, `reported_by`
- `status`, `closed_why`
- `step_no`, `told_step`, `told_days DECIMAL(4,2)`
- `asked_at/by`, `asked_how` (app|paper), `reply_due`, `seen_at`, `reply TEXT`, `replied_at`
- `outcome`, `outcome_days`, `reason`, `decided_at/by`
- `griev_status`, `griev_text`, `griev_at`, `griev_reason`, `griev_by`, `griev_decided_at`
- `needs_check VARCHAR(16)`, `created_at`, `updated_at`
- Keys: `(status,work_date)`, `(employee_id,violation_id,work_date)`, `(employee_id,status)`, `(griev_status)`

**`ews_penalty_lines`** (the money): `id, penalty_id, employee_id, line` (deduct|refund)`, days, pay_month CHAR(7), state` (due|held|void)`, taken_run_id, taken_amount, credit_amount, replaced_run_id`.
- UNIQUE `(penalty_id,line)`; keys `(employee_id,pay_month)`, `(taken_run_id)`, `(replaced_run_id)`.
- Refunds use `taken_amount` as their fixed amount.

**`ews_penalty_events`**: what, who, when, note. The texts live here; the Audit Log is open to more people.
**`ews_penalty_files`**: `penalty_id, purpose` (reply|grievance), key, kind, name, size.
**`ews_penalty_rules`**: `version, effective_from, body` (JSON)`, created_by/at`.

Options:
- Autoloaded: `ews_feature_penalties`, `ews_penalties_made`.
- Not autoloaded: `ews_penalty_settings`, `ews_penalty_cursor`.

**State machine**
- `new → asked → replied → decided`
- `new → dismissed`; `asked|replied → no_penalty`
- `new → outside` (step says Investigation; HR records what happened)
- `new → withdrawn` (the attendance changed), and back to `new` if it changes again
- `decided → cancelled`
- Grievance is a separate field: none → open → upheld | reduced | cancelled

"No reply" is computed (due date passed), not a status. Every change is claimed with `rev` + allowed statuses, as `AnnouncementStore::save`.

**Room for release 2:** `outside` rows and `violation_id` are enough for an investigations table to point at. Nothing else is prepared.

## 2. The regulation
Each violation has:
- a stable `id` and a name
- a source: attendance, or manager/HR
- a kind, with a minutes band for late and early
- for manual ones, "payroll item it covers": none, late, early or absence
- four steps: none, reminder, warning, deduct (0.05 to 1 day), or investigation

Rules:
- Bands are whole minutes, inclusive, counted from shift start as payroll does. They may not overlap: 15–30, then 31–60. A band under the grace period shows a note.
- After the 4th time, the 4th step repeats.
- **Versioning:** saving creates a version effective today or later, never backdated. A violation uses the version in force **on its day**. Name, step and days are frozen on the case when the employee is asked. Violation ids survive versions, so repeats keep counting.
- **Starts empty, so nothing is suggested.** "Load an example" fills the form unsaved, labelled "An example, not advice. Have a lawyer check it."

Settings (all editable):

| Setting | Default |
|---|---|
| Repeats restart after | 6 months |
| Reply time | 2 working days |
| Grievance time | 7 days |
| Monthly cap | 5 days (minimum 1) |
| Look-back | 7 days |
| Suggest from | the day it is switched on |

The one-day maximum for a direct penalty is fixed, as decided.

## 3. Suggestions
**Job.** `ews_penalties_tick` uses the existing five-minute schedule. It exits at once unless today's run is due (after 03:00 site time) or a cursor is open.
- Reads active, attendance-enabled employees through `report_days_each(..., true, $budget)` (`trait-reports.php:300`), about 2,000 employee-days a batch, 20 seconds a tick, under a `penalties` lock.
- The strict budget mode matters: a failed read stops the run instead of marking people absent.
- Range: yesterday back to the look-back limit. Never before "Suggest from", the regulation's first day, the employee's `created_at` day, or after `last_working_day`.
- 3,000 employees × 7 days = 21,000 employee-days a night.

**What counts**, from the same rows payroll reads (holidays, shift history, Ramadan and grace already handled):
- `late_minutes`
- `early_minutes` less approved early leave
- `result === 'Absent'`
- `missing_sign_out`

The approved-early query inside `payroll_month` (`trait-payroll.php:147`) moves to a shared `overtime_early_minutes()` in the overtime module, which owns that table. A pending leave, correction or early-leave request for the day delays the suggestion.

**Dedupe.** `day_key = employee:date:kind` (manual: `employee:date:v{id}`) with INSERT IGNORE. The key is by kind, not band, so 29 → 32 minutes updates one row. Dismissed and cancelled rows keep the key and are never suggested again. A manual entry for the same day and kind opens the existing case.

**Repeats** (`Repeats::step()`, pure): confirmed cases of the same violation with an earlier day, walking back while each gap is under 6 months. Warnings and reminders count. Dismissed, cancelled, withdrawn and undecided ones do not; the page says "1 more is waiting". The step is fixed when the employee is asked. At decision it is worked out again and may only go down.

**Attendance changed later**
- Undecided: re-read on opening, asking and deciding, and nightly. The case is updated or withdrawn; an asked employee is told.
- Decided and the fact is gone (late-approved leave, correction, a holiday added): `needs_check` is set and the line is **held**, so it is not deducted until HR keeps or cancels it. `payroll_month()` already has the month's days, so it checks this itself with no extra query.
- A smaller lateness in the same band changes nothing.

## 4. Payroll
**Amount:** `round(basic ÷ day_divisor × days, 2)`, always **basic**, even when `day_base` is gross. The salary is the one in effect at the end of the violation's month, or the pay month's if there was none.

**Covering (one deduction).** `PayCalculator::month()` gets a 7th argument `array $covers = []` (`[date][late|early|absence] => amount`). In each branch (`PayCalculator.php:101-121`): amount = `max(0, amount − cover)`, plus `covered` and `was` for the text "Replaced by the penalty".
- The day is worked out by tier or minute first, then covered.
- The total is the larger of the two.
- With no covers the output is byte-identical to today.

**Order:** day amounts → covers → `max_deduction_days` cap → leave → penalty lines, bonuses and advances. The attendance cap never limits penalties; penalties have their own cap.

**Lines:** `penalty_payroll_lines($month,$emps)` joins `advance_payroll_lines()` at `trait-payroll.php:154`, using the existing adjustment shape plus `penalty_line_id`. `PayCalculator.php:158` must pass that key through for deductions and bonuses. The templates title it "Penalty: ½ day".

**Month:** chosen at decision under the existing `payroll` lock. It is the first open month from the violation's month where the penalties already placed, plus this one, fit the cap. HR sees the month before confirming.

**When the penalty lands after a closed month:** the closed payslip already took the lateness. The line becomes `max(0, penalty − what that payslip took)`, with the reason in words. "Took" respects that month's attendance cap: `min(A,cap) − min(A−a,cap)`. It is 0 when that run had already covered the day (`replaced_run_id`).

**Closed months recomputed for a correction:** covers apply only where `replaced_run_id` is that run, and lines only where `taken_run_id` is that run, at the recorded amount. This keeps `cx_payroll_carry` correct.

**Close** (`payroll_close_locked`, after `trait-payroll.php:342`): `penalty_mark_taken($run_id,$month,$people)` in the same transaction.
- It updates only rows still `due` with the same days, and records amount, credit and `replaced_run_id`.
- A different row count returns `changed` and rolls back. The `changed` text (`PayRules.php:40`) must stop naming only advances.
- After commit, untaken lines of that month move to the next open month with room.

**Reopen** (after line 382): `penalty_release_run()`, also while the feature is off if the tables were made. If a refund is still untaken, the deduction and refund are merged. If the refund was already taken, the deduction keeps its recorded amount.

**Race:** decide, cancel, grievance and hold all take the `payroll` lock, then a transaction. On SQLite (no lock) the row count is the guard.

**No salary:** the case works, and HR sees "No salary on file: nothing is deducted". The line waits for a month with a payslip.
**Leaver:** lines for months after the last payslip are not deducted, and HR sees that.
**Cancelled or reduced after closing:** a refund line on the next open month.

`payroll_closed_months` (already in payroll's `api`) is used for month choice.

## 5. Permissions
Three permissions, following `announce_permission_defs()`. They are merged into `role_permission_defs()` (`trait-permissions.php:45`), not `permission_defs()`, so they do not open wp-admin.

| Permission | Default role |
|---|---|
| `ews_penalty_report` (people under them) | EWS Administrator, EWS Manager |
| `ews_penalty_decide` (sees all, asks, decides) | EWS Administrator |
| `ews_penalty_rules` (regulation and settings) | EWS Administrator |

- **Employee:** sees own cases from `asked` on, never a suggestion or a dismissal. Not told who reported it.
- **Manager:** `org_tree()->everyoneUnder()`, checked again on save. Sees status and outcome of their own reports; not the reply, files or amounts.
- **HR:** never opens or acts on their own case as HR, WordPress administrators included. The check is by employee id and user id.
- **Grievance:** refused to whoever decided the penalty and to the employee. If nobody else can decide, the Features card and the case say so.

## 6. Screens and forms
All work screens are in the app, `ews_view=penalties`. They work without JavaScript, in RTL and dark mode.

| Screen | Address | Action |
|---|---|---|
| HR list: Suggested, Waiting, To decide, Grievances, Needs a check, Done | `tab=` | bulk `ask` / `dismiss`, 50 at most |
| Case: facts, repeat strip, amount, cap left | `pen=ID` | `ask`, `dismiss`, `outside` |
| Handed over on paper (no account): date, reply text, scan | `pen=ID` | `paper` |
| Decision: allowed steps only, reason | `pen=ID` | `decide`, `cancel`, `keep` |
| Report (manager) / add (HR) | `act=new` | `report` |
| My cases, reply, "I do not agree" | `pen=ID` | `reply`, `grieve` |
| Grievance answer | `pen=ID` | `answer` |
| Regulation and settings; read-only for employees | `act=rules` | `rules_save` |
| File | | `file` |

- Actions are `admin_post_ews_penalty_*`, nonce `ews_penalty_{action}_{id}`, with one `penalty_guard()` modelled on `announce_guard` (`trait-announcements.php:511`): signed in, nonce, on, permission, not self, status, rev.
- Deciding is refused before a reply or the due date. A reply is accepted until the decision, once.
- "Change it" can only go down.
- Files: one photo or PDF each, `private_files_stage()`, folder `workforce-one-penalties`, sent with `Download::privateFile`.
- **No export in this release,** so `Download::FILES` is unchanged.
- Dashboard card for a case waiting for the employee's reply. My Pay shows the line, a link and "I do not agree", which opens the case; the case page works when My Pay is off.
- wp-admin: the Features card, Roles & Permissions, and the Payroll page lines with a warning count for held ones.

## 7. Notifications and audit
New category `penalty`, present only while on.
- **Employee:** asked, reminder the day before the due date, decided, withdrawn, cancelled, grievance answered.
- **HR:** one daily count of new suggestions; each report, reply and grievance.
- **Manager:** the outcome.

Push and WhatsApp stay neutral ("HR has a question about Mon 14 Dec"). WhatsApp is not in `ON_BY_DEFAULT`. Proof of notice is `asked_at` and `seen_at`, not the push.

Audit Log: every action with case, employee and day; no reasons, replies or amounts.

Reply time counts from the next working day (company days and holidays), and starts on return if the employee is on approved leave.

## 8. Other cases
- **Several violations in one day:** separate cases, each covering only its own payroll item.
- **Overnight shifts:** the work date decides.
- **An earlier case is cancelled after a later one was decided:** the later one gets `needs_check`; it does not change by itself.
- **Employee archived while a case is open:** suggestions are withdrawn; asked cases can be finished by HR.
- **Privacy:** the plugin has no WordPress exporter or eraser today and this adds none. The daily cleanup removes orphan files. Uninstall removes tables, folder and options.
- **Multisite:** prefix tables, a per-site folder, the job cleared per site.

**When off:** no query, job, menu item, notification kind or permission row, and payroll output is unchanged. If switched off after use, untaken lines and covers stop (as advances do) and the switch warns how many are waiting. Switched on again, lines in closed months move to the open one.

## 9. Files to change
**New**
- `src/Penalties/`: `Rulebook`, `Repeats`, `Detector`, `CaseRules`, `PayLines` (all pure), `Hooks`
- `src/Penalties/Data/`: `PenaltyStore`, `PenaltyQuery` and their WordPress adapters
- `templates/app/penalties*.php`, `assets/css/app-penalties.css`, `assets/js/penalties.js`

**Changed**
- `employee-schedule-manager.php:141, 274, 347`
- `includes/trait-payroll.php:154, 171, 342, 382`; export rows 535-546
- `src/Payroll/PayCalculator.php:48, 101-121, 158`; `PayRules.php:40`; `PayslipPdf.php:115-135`
- `templates/app/pay.php`, `templates/admin/payroll.php`
- `includes/trait-reports.php:300` (add `report_days_each` to the reports `api`)
- `trait-permissions.php:45`; `trait-settings-pages.php:24, 62, 75, 126`; `trait-engagement-admin.php:133-152`
- `trait-app-layout.php:42, 81, 92, 110`; `trait-dashboard-view.php:33`; `trait-frontend.php:362, 430`
- `trait-features.php:121, 222, 296, 413`; `templates/admin/features.php`; `trait-notifications.php:54, 377`; `trait-privacy.php:33`; `trait-private-files.php:76`; `trait-services.php`; `trait-whatsapp.php:216, 227`
- `src/Platform/Services.php:539`; `Settings/Options.php`, `Navigation.php`, `FeatureSections.php`, `FeatureSettings.php`; `Notifications/Links.php`; `Ui/Icons.php`, `Skeleton.php`
- `Support/Lifecycle.php:17`; `Support/SiteScope.php:30`; `uninstall.php:32, 66`
- `docs/architecture/modules.json` (module, layered slice, payroll and overtime `api`); translations; `tests/golden/expected.json` (Features page, options, hooks)

## 10. Tests
- **Unit:** bands and overlaps; version by date; repeats at the 6-month edge; lowering only; working-day due dates; covers by minute, tier and absence; the attendance cap; credit against a closed payslip; month choice; no-cover output identical.
- **e2e `e2e_penalties.py`:** the whole journey; self, foreign and closed-status posts for every action; correction, late leave and holiday before and after deciding; dismissed not suggested again; Ramadan; paper notice; grievance by the decider refused; off = no queries or tables; private files; archive; multisite; uninstall.
- **e2e `e2e_penalties_payroll.py`:** close, reopen and close again; decide during close (6-worker MySQL server, as `e2e_payroll_close.py`); cap overflow; no salary; refund; an advance and a penalty together; correction of a closed month.
- **Rerun:** payroll, payroll_close, advances, money_safety, corrections, corrections_balance, leave_return, features, roles, lifecycle, golden.
- **Browser:** phone, desktop, dark, Arabic; bulk ask; attachment; My Pay.
- **Load:** 3,000 employees, 7-day scan and one year of cases. Record time, memory and query count, and set the limits from the first run.

## 11. PRs
1. **The regulation, permissions, switch and tables.** Suggests nothing.
2. **Cases:** suggestions, manual entry, reply, decision, notifications. Deduction steps cannot be confirmed yet and say so.
3. **Payroll,** alone, with its own review.
4. **Grievance, refunds,** My Pay button, load results.

Release to the owner only after PR 4: cases without payroll would deduct twice or not at all.

## 12. Risks, ranked
1. Double or lost money across close, reopen and corrections (§4; most of the tests).
2. A penalty that lowers the deduction (Q1).
3. A flood of suggestions; bulk actions, the start date and one daily notice limit it.
4. A penalty standing after its fact disappeared: held automatically.
5. Salaries revealed through amounts (Q5).
6. Legal limits taken as advice; wording and the lawyer note.
7. Nightly cost with 3,000 employees; not measured yet.

## 13. Defaults I chose; tell the owner
- "Same violation" means the same row: 15–30 and 31–60 count separately.
- Reminders and warnings count as a time, and also need the reply step.
- HR may decide a report HR entered.
- The reporter's name is hidden from the employee.
- After a cancel in a closed month, the full penalty is refunded and the lateness is not charged again.
- A handled-outside case counts as a repeat only if HR says a penalty was given.
- A leaver's penalties beyond the monthly cap are dropped.

# OPEN QUESTIONS
1. **When the normal deduction is larger than the penalty, which applies?** Example: absence costs 1 day, the penalty is ½ day.
   *Recommended:* one deduction, the larger of the two. Otherwise a penalty raises the pay. Consequence: with absence at 1 day, an absence penalty of up to 1 day changes the record but usually not the pay. The alternative is an unpaid absent day *plus* the penalty, which is an exception to "one deduction only".
2. **Penalties pass the monthly cap: what happens to the rest?**
   *Recommended:* the whole penalty moves to the next month with room, shown to HR before confirming. The lawyer should confirm carrying over is allowed; dropping it is the alternative.
3. **An employee forgot to sign out and the correction was approved. Is it still a violation?**
   *Recommended:* the employee's own approved request clears an undecided suggestion; a fix HR makes to close the month does not. HR must fix all of them, so clearing on any fix would make the rule never apply.
4. **Is the penalty deducted while a grievance is open?**
   *Recommended:* no, it waits for the answer. It avoids deduct-then-refund. The cost is that it may land a month later.
5. **Who sees the amount in money?** The mockup shows 150 EGP to HR, which reveals the salary.
   *Recommended:* only people with "Manage Payroll"; other HR see "½ day". Payroll already keeps amounts from everyone else.
6. **If only one person decides penalties, who hears the grievance?**
   *Recommended:* a WordPress administrator who did not decide it. If there is none, the grievance stays open with a warning, so the decider never judges their own decision.

### Critical Files for Implementation
- workforce-one/includes/trait-payroll.php
- workforce-one/src/Payroll/PayCalculator.php
- workforce-one/includes/trait-reports.php
- workforce-one/includes/trait-corrections.php
- workforce-one/includes/trait-announcements.php

# Answers (owner, 2026-12-23)
- Q4: while a grievance is open the penalty is not deducted; it waits for the answer.
- Q6: when only one person decides penalties, the same person answers the grievance (the recommendation was a WordPress administrator). When there is
  someone else who may decide, it goes to them.
- Q1: one deduction, the larger of the two (absence too).
- Q2: over the monthly cap, the whole penalty moves to the next month with room; HR sees the month before confirming. The lawyer confirms it is allowed.
- Q3: a missing Sign Out is cleared by the employee's own approved request, not by a fix HR makes.
- Q5: the amount in money is seen by people with Manage Payroll and by the employee in their pay; other HR see the days only (the mockup's 150 EGP on the
  HR case page is for them only).
