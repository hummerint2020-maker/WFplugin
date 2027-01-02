# Work on a day off: design, and what was built (3.31.237: §13)

Base: origin/main 2a3b391e (3.31.236), read on 1 Jan 2027. Mockup: `docs/mockups/work-on-day-off/`. File:line references are to that commit, paths under `workforce-one/`.
Written before the code; §13 says what was built and where it differs.

## 0. What was decided, and what was not

**Decided by the owner (1 Jan 2027)**
- D1. The company chooses, in settings, what a worked day off earns: money, or a substitute day.
- D2. A substitute day is always a whole day. The company sets the minimum number of hours that earns it.

**Suggestions the design uses; the owner has not confirmed them** (each is a setting or one rule, cheap to change)
- S1. Public holidays (company calendar) can be asked for too. Setting, default on.
- S2. A manager may ask, and then the employee has to agree. Setting, default on.
- S3. A substitute day can be taken for 60 days from the day worked. Setting, default 60.
- S4. While this is on, overtime *on a day off* is asked for only through this request, so a day is never counted twice. Overtime on working days is untouched.

**Defaults picked here so the screens could be drawn** (also changeable): minimum 4 hours; reminder 14 days before the last day; first workflow = one level, the direct manager; no "No approval" mode; same-day hours only (no past midnight).

## 1. What happens today

- Overtime can already be approved on a day off and Payroll already has a rate for it: `PayCalculator` pays `ot_actual` at `overtime_rate_off` (default 2.0, `PayRules.php:11`) when the day's result is Off Day or Holiday (`PayCalculator.php:92,132`).
- But nobody can sign in that day: `SignInRules` refuses with `NOT_WORKING_DAY` (no schedule row) or `GENERAL_LEAVE` (holiday), so `DayMetrics::offDayOvertime()` (`DayMetrics.php:146`) finds no presence and the actual is 0. Only an attendance correction can fill it.
- There is no substitute-day balance. Leave is whole working days only, and balances are per type and leave year.

So the feature is three things: a request, an opened Sign In, and a place to keep earned days.

## 2. The flow

1. **Asking.** The employee picks a day off (today or later), from/to, office or home, and a reason. Or the manager picks a day and people of their team; each person agrees or declines, and only an agreement goes on.
2. **Deciding.** The normal approval engine. When the manager asked, the level whose approver is that manager counts as decided; a later level (HR) still decides.
3. **The day.** Sign In opens for that employee, that day, for those hours. No lateness, no absence if they do not come.
4. **After Sign Out.** Money: the minutes inside the asked hours go to Payroll at the existing day-off rate. Substitute day: if those minutes reach the minimum, one day is added to their balance with its last day.
5. **Taking it.** An ordinary leave request of the type "Substitute day", full pay, through the usual leave approvals. The day that ends first is taken first.

## 3. Data model

Two new tables and one column. Created by a new `src/DayOffWork/DayOffWorkSchema.php`, called from `trait-schema.php`, `ews_schema_target()` raised to the release's version, listed in `SchemaCheck::TABLES` / `COLUMNS`. The update makes both on every site and both feed pay or paid leave, so they belong in `SchemaCheck::MONEY` with `MONEY_SINCE` raised to this release (not in `MONEY_MADE`, which `trait-schema.php:444` ties to the employee journey's option).

### 3.1 `ews_day_off_requests`
| column | meaning |
|---|---|
| `id`, `employee_id`, `work_date`, `start_time`, `end_time` | who, which day, which hours (end after start, same date) |
| `schedule_type` | the type they work as (Office, WFH …): only types that require Sign In; decides whether location is checked |
| `reason`, `source` (`employee`/`manager`), `requested_by` | |
| `status` | `Asked` (waiting for the employee), `Pending`, `Approved`, `Rejected`, `Declined`, `Withdrawn`, `Cancelled`, `Closed` (by the system) |
| `reward` (`money`/`day`), `min_minutes`, `expire_days` | **copied from the settings when the request is made**, so a later change of settings never changes what someone was promised |
| `worked_minutes`, `settled_at`, `outcome` (`paid`/`day`/`short`/`no_show`/`open`) | filled after the day |
| `decided_by`, `decided_at`, `decision_note`, `created_at`, `updated_at` | |
| `open_key` | `employee|date` while the request is alive, NULL once closed; UNIQUE. One live request per person and day, even under two requests at once (same device as `ScheduleChangeSchema`) |

### 3.2 `ews_substitute_days` (the ledger: one row per earned day)
`id`, `employee_id`, `request_id` UNIQUE (a request can never earn two days), `worked_date`, `worked_minutes`, `earned_at`, `expires_on`, `state` (`free`,`held`,`used`,`expired`,`removed`), `leave_request_id`, `leave_date`, `changed_by`, `change_reason`, `updated_at`. Keys on (`employee_id`,`state`,`expires_on`) and `leave_request_id`.

### 3.3 `ews_leave_types.system_key` (VARCHAR(40) NULL, UNIQUE)
The "Substitute day" type is a normal leave-type row marked `substitute_day`: paid 100 %, planned, `deduct_balance=0`, no entitlement, no carry. It is made only when the setting is first saved with "substitute day". Its name can be edited; its other fields, and deleting it, are locked in Leave Types. A type the company made by hand is never adopted or touched.

**Why a ledger and not a yearly balance.** `ews_leave_balances` holds one number per type and leave year. A substitute day has its own worked date and last day and crosses leave years (earned 20 December, taken 10 January). In the yearly balance it would need carry rules, and "which day is used" would be lost. The ledger is the only truth; screens show its count where they show balances.

### 3.4 Upgrade
dbDelta plus one guarded ALTER; no data is moved or rewritten; an interrupted update continues on the next load like the others. Going back to an older version leaves two unused tables and an inactive type.

## 4. Settings (Feature Configuration → Requests & approvals)

Switch `ews_feature_day_off_work` (default false), options in `ews_day_off_work`: `reward` (`day`), `min_hours` (4, 0.5–12), `expire_days` (60, 7–365), `holidays` (true), `manager_asks` (true). A one-way flag `ews_day_off_work_ever` is set by the first request. Declared in `src/Settings/FeatureSections.php` and `Options.php`, audited like the other sections.

Two things the card says to the administrator:
- "Money" needs Payroll to be on for the hours to be paid; without it, the hours show in the reports only.
- Switching off asks first and says how many waiting requests, and approved days not worked yet, will close. Earned days stay and can still be taken until their last day.

## 5. Code: files and functions

### 5.1 New module `src/DayOffWork/` (declared in `docs/architecture/modules.json`)
| file | content |
|---|---|
| `DayOffRules.php` | pure: `canAsk(facts): ?string` (refusal code), `isDayOff(facts)`, `minutesInside(in,out,from,to)`, `outcome(reward,minutes,min)`, `lastDay(workedDate,days)`, `pick(rows,leaveDays)` (which earned days a leave takes: earliest last day first, each valid on its leave day, or null) |
| `DayOffRequestService.php` | `ask`, `askPeople` (manager), `answer` (employee agrees/declines), `withdraw`, `cancel`, `finalApprove`, `reject`, `closeStale` |
| `DayOffSettleService.php` | `settle(employee,date)`, `settleDue()` |
| `SubstituteDayService.php` | `hold(leave)`, `release(leave[,from])`, `use`, `expireDue`, `extend`, `remove`, `counts(employees)`, `listOf(employee)` |
| `DayOffPorts.php`, `Data/*Store.php`, `Data/WordPress*Store.php`, `DayOffWorkSchema.php` | the usual shape |

Controller: new `includes/trait-day-off-work.php` (forms, nonces, permissions, notifications, one helper `day_off_work_on($eid,$date)` that returns the approved request or null, primed per request). Templates: a part in `templates/app/new-request.php`, cards in My approvals / My requests, `templates/admin/substitute-days.php`. Styles go to the existing stylesheets (`work-on-day-off.css` in the mockup is exactly what is added).

### 5.2 Sign In opens (the smallest change that works)
`AttendanceService` and `SignInRules` are **not** changed. In `trait-attendance.php:156` `attendance_site()` and `:133` `attendance_site_at()` (offline), when `day_off_work_on()` finds an approved request:
- `schedule` returns an object with the request's type (never written to `ews_schedule`);
- `generalLeave` answers false for that employee and day. Today's closure receives only the day, and `AttendanceService` keeps calling it that way: the trait closes over the employee resolved by `employee`, and the kiosk, face, QR and offline entries must each be checked to use the same one;
- `windowOpen`/`windowBounds` use the asked hours: open at the start, last Sign In at the end;
- `classify` answers On Time: there is no lateness on a day off.

The same helper is used wherever the app says "today is not a working day": `templates/app/time.php` (through `trait-frontend.php:705`), the home nudge (`trait-frontend.php:503`), `trait-dashboard-view.php:63`, `trait-my-profile.php:51`, `trait-offline-screen.php:104`, `trait-attendance-api.php`, `trait-schedule-api.php`. `AutoAttendanceService` records nothing on these days: coming has to be shown by a real Sign In.

Overnight shifts: a request cannot start before the previous night's shift ends, because that Sign Out still belongs to the day before (`ShiftDay::resolve`).

### 5.3 After the day: `settle(employee, date)`
Called after every event that closes or changes the day: Sign Out, offline press, approved correction (`trait-corrections.php`), manual record (`trait-time-report.php`), and hourly as a safety net. It can run any number of times: inside one transaction under the employee's lock it reads the day again, writes the minutes and the outcome, and inserts, keeps or removes the ledger row (`request_id` UNIQUE).
- Minutes = presence inside the asked hours, breaks not taken off: the same number `DayMetrics::offDayOvertime()` gives today, so screens, reports and pay agree.
- Below the minimum: no day, the employee sees why, HR is told.
- No Sign Out: outcome `open`; the employee is told to ask for a correction. `CorrectionRules::noWork` must accept a day with an approved request as it does a day with approved overtime.
- A later correction that lowers the hours removes a **free** day; if the day was already held or used, nothing is taken back and HR gets it in "to check".

### 5.4 Money: through the numbers Payroll already reads
`report_days_batch()` (`trait-reports.php:323`) adds the approved requests to `$windows`, for both off days and holidays:
- `money` requests: as overtime windows. `ot_actual` then reaches `PayCalculator` unchanged and is paid at `overtime_rate_off`. This must not depend on the Overtime switch (`$ot_on`), or a company without Overtime would never pay it; it depends on the `_ever` flag, so a day worked before the feature was switched off is still paid in its month.
- `day` requests: a separate field `dow_minutes`, and `ot_approved = ot_actual = ot_extra = 0`, so the day is neither paid nor shown as unapproved overtime.

`src/Payroll/` is not edited. Every path that changes a past day's pay already goes through `ClosedMonthCarry`; approving, settling and cancelling are wrapped in it too, because a correction can settle a day of a closed month.
Also: `Timesheet` must not add a `day` day to the hours balance (it would be earned twice), and the Overtime report counts `money` requests beside overtime requests.

### 5.5 Substitute days in Leave
The type goes through the normal leave request. Hooks, each in the leave's own transaction:
- `leave_insert_checked`: `hold()` one free row per working day; refuse with "you have N, the last one until D" when there are not enough valid on those dates. A held day does not expire.
- `leave_apply_final_approval`: held → used. Reject, withdraw (`leave_withdraw`), cancel and return (`LeaveReturnService::restoreDay`, `HolidayRefundService`): back to free with the **same** last day; if that day has passed, the row becomes expired and HR can extend it.
- Every place that lists balances asks `counts()` for this one type: My requests strip, leave form (`leave_form_types`), profile, employee profile, leave admin, journey, reports. The type is left out of the leave-year carry and of "entitlement" screens.
- Leave limits, attachments, substitutes and the week lock treat it as any other leave.

HR page Leaves → Substitute days: who, worked date, hours, last day, state; "Extend" and "Remove" ask for a reason, write the Audit Log and tell the employee. Permission: the one that edits leave balances today.

### 5.6 Approvals, Hub, notifications
- `Workflows.php`: key `day_off_work` in `IN_USE` with LEVEL_1–4, `NOT_SET_MEANS`, `NONE_MEANS` (empty), `AMOUNT_UNITS` = hours; `WorkflowService::seedDefaults` inactive row; first request sets one level, the direct manager. Own request: the workflow's self rule, administrators by default.
- `Asked` is a stage before the engine starts, like the colleague's answer in a swap (`trait-swap.php`). The engine starts when the employee agrees, and the asking manager's own level is then recorded as decided by them, with the time they asked.
- `trait-approval-deadlines.php`, `trait-my-approvals.php` (cards, `my_requests_new()` group "time", `request_withdraw()`), `trait-admin-requests.php`, `src/Requests/Hub.php` TYPES, `WordPressHubReportQuery`, `WordPressDecisionQuery`, `Notifications/Links.php`. WhatsApp approvals stay leave-only.
- Messages: asked by the manager; decided; cancelled by the other side; day added; not enough hours; two weeks left; expired. Arabic and English.

### 5.7 Overtime
`trait-overtime.php` create: while the feature is on, a date that is a day off for that employee is refused with a link to this request. Overtime approved before stays and is paid as today. A day with waiting or approved overtime cannot get this request, and the other way round. A carried or planner-made overtime request goes through the same check.

## 6. Which days can be asked for

Yes: a weekday outside the company's working days; a public holiday (S1). No: a past day; a day the employee is on leave or has a leave waiting; a working day; after the last working day or before the first day; a person whose attendance is switched off; an overlapping overtime request; a second live request.

Companies whose rest days rotate put a schedule type without Sign In (for example "Day Off") on a working weekday. Today overtime on such a day is not paid at the day-off rate, because its result is not Off Day. First release: those days are **not** offered, and the form says why. This needs the owner's word before it is widened (see §10).

## 7. Edge cases

| case | result |
|---|---|
| Not decided by the end of the day asked for | closes by itself, both sides told |
| Manager asked, no answer by the end of that day | closes by itself |
| Approved, did not come | nothing: no pay, no day, no absence |
| Approved, then cannot come | the employee or the manager can cancel until Sign In; the other is told |
| The holiday is removed or the working days change after approval | not worked yet: closes and both are told (the day is an ordinary working day now). Already worked: what was earned stays |
| Leave approved on the day after the request was approved | the request closes |
| Signs in late or leaves early | only the real minutes count |
| Stays after the asked end | the extra shows as unapproved, as on a day off today |
| Two taps, two devices, two managers | employee lock + `open_key` + the engine's `LevelGuard` |
| Reward or minimum changed between request and day | the request keeps what it was made with |
| Feature switched off | §4; earned days and worked money days are kept |
| Employee deactivated or has a last working day | live requests close; free days are listed for HR. Not paid out automatically |
| Substitute day taken, then the leave is cancelled after its last day | expired, in HR's "to check", can be extended |
| Takes the last day of its validity as leave, approval comes later | held at the request, so it does not expire while waiting |
| Payroll month closed, then a correction settles the day | `ClosedMonthCarry` carries the difference to the open month |
| Department moved to another manager while waiting | `reassignSupervisor`, as for other types |

## 8. Why "off" changes nothing

With the switch off and `_ever` false: no tile, no card, no menu entry, no query (`day_off_work_on()` returns before the database), the closures in `attendance_site()` return exactly what they return today, `report_days_batch()` takes the same path, no leave type is created. What exists is two empty tables, one empty column and one inactive workflow row. Proven by: golden harness unchanged, a query-count test on Home, Sign In and a payroll month, and the full existing suites with the switch off.

## 9. Tests

**Unit** (fakes): every refusal of `canAsk`; minutes with early in, late out, no out, outside the window; outcome at minimum −1, 0, +1 minutes; last day across month, leap day and year; `pick()` order, gaps, not enough, different last days; `settle()` twice, then lower, then higher, with the row free / held / used; hold–release–use transitions; expiry skips held; settings snapshot.
**Store contract** (MySQL and MariaDB): `open_key` and `request_id` under two connections; rollback in the middle of hold and settle.
**e2e**: employee journey in both modes; manager asks, agree and decline; two-level workflow; holiday; WFH without location and Office with it; Sign In refused one day before, for another employee, and after withdrawal; offline press; correction that reaches the minimum and one that drops below it; money reaches the payslip at the day-off rate with Overtime on **and** off, and a day-mode day does not; closed month; leave taken, refused, cancelled, returned; overtime refused on a day off and untouched on a working day; switching off; permissions (another team's manager, no nonce, own request).
**Browser**: phone width, Arabic and English, each mocked screen.
**Upgrade**: from 3.31.236 and from an older version, interrupted once.
**Existing suites to rerun**: attendance, overtime, leave (balances, carry, return, limits), payroll and golden, hub, approvals, offline, mobile API, translations, modules, layers.

## 10. Open questions for the owner

1. Are S1–S4 right? (Suggested: yes.)
2. When the manager asks and the employee agrees, is that enough? (Suggested: yes for the manager's level; if the company added HR as a level, HR still decides.)
3. Does anyone work on a day off past midnight, or have rest days that change from week to week (a "Day Off" type in the schedule)? (Suggested: first release without both; add them next if they are really used.)

Settled here unless the owner says otherwise: unused substitute days are not paid in money when they expire or when someone leaves; HR can extend or remove a day; HR cannot type in old balances in the first release.

## 11. Risks

- **Sign In is the most sensitive path.** Mitigation: no change in the service, only the adapter; the first thing it does is the switch check.
- **Double reward**: paid and given a day, or overtime and this request. Mitigation: one reward per request, `request_id` UNIQUE, S4, and zeroed overtime fields in day mode, each with a test.
- **Two truths for a balance** if a screen reads `ews_leave_balances` for this type. Mitigation: no balance row is made for it, and a test searches for readers that do not go through the port.
- **Many touch points** (about 30 existing files). Suggested as three releases, each useful and testable: (a) request, Sign In, money; (b) substitute days; (c) the manager asks. The switch stays hidden until (b) is in, or the card offers only "money" in (a).
- **Labour law**: many laws set what a worked rest day or holiday earns. The plugin offers the choice and does not claim it is enough; the card's help text should say so.

## 12. Where this meets other open work

Nothing was changed on, or taken from, any other branch.
- **Issues series (stopped, prepared but not merged)** also edits: `trait-admin-requests`, `trait-approval-deadlines`, `trait-approvals`, `trait-attendance`, `trait-features`, `trait-frontend`, `trait-leave*`, `trait-my-approvals`, `trait-schema`, `trait-services`, `trait-settings-pages`, `trait-substitutes`, `src/Approvals/ApprovalEngine` and its store, `src/Platform/Services.php`, `src/Support/SchemaCheck.php`, `templates/admin/leaves.php`. Whichever merges second has to merge main first.
- **Payroll, advances, daily workers (another session)**: `src/Payroll/`, `trait-payroll.php`, `WholeSave`. Not edited here; this feature only feeds `report_days_batch()` in `trait-reports.php` and uses `ClosedMonthCarry`.
- **Leave carry (3.31.234, merged)**: `CarryRules` / `CarryService` and the leave hooks are neighbours; the new type is left out of carry.
- Version: main is 3.31.236, so the next free number is 3.31.237, but the prepared series also wants numbers from there. Take the next free one when the code is ready.
- `CHANGELOG`, `readme`, translations and the schema target line always conflict; redo them on top of main at the end.

## 13. As built (3.31.237)

**Owner's answers (1 January 2027):** the company chooses money or a substitute day; the substitute day is always whole; public holidays included; the manager may ask and the employee agrees or declines; 4 hours at least; 60 days; an expired day is not paid in money and HR may give it more time; overtime on a day off only through this request while it is on; no work past midnight and no rotating rest days in the first release.

Where the code differs from the design above:
- **Sign In opens 15 minutes before the asked start** (`DayOffRules::OPENS_EARLY`), not while the night shift of the day before still runs; the time counts from the start. Otherwise who asks for exactly the minimum could never reach it. For a substitute day the seconds of Sign In and Sign Out are left out, so its minutes can be one more than the reports show.
- **A balance row of zero** can still be made for the substitute type, because the existing leave code needs one to save a request. It is shown nowhere.
- **The manager's sheet has the place** (the schedule type) too, as the employee's.
- **My approvals switched off** switches this off as well, after asking.
- **A public holiday announced over an approved substitute day** is given back by HR in Leaves → Company holidays, as for the other types, and not by itself.
- **A day whose hours fell under the minimum while a leave had it** does not come back when that leave is refused or cancelled, unless HR pressed "Leave it as it is".
- The Requests Hub's reports do not count the type (as for Schedule Change).
- No JavaScript: the employee's request works; the manager's list of people needs it.

Review of the diff (13 findings: 9 confirmed in the code, 2 low, 2 possible only in a very small window): all fixed. The exact minimum above; the hourly job read the oldest 2,000 approved requests instead of the ones to come; holidays announced over a substitute day; a settling that failed twice was never tried again; a night shift never signed out of took the day off's Sign Out; a day with no record was missing from the correction sheet; the unearned day above; Payroll's check of its tables did not know the new one; overtime on a day with a request once My approvals was off; the type of a colleague's leave in the manager's list although "Leave type" is off; expiry against HR's extension; closing today's request against a Sign In; the name of the type in "Your last decisions".

**Saved whole or not at all, also when the database connection is lost** (found by Codex on PR #147; the same failure as #116). The first version used the plain transaction: WordPress connects again by itself and repeats the statement that failed, so an approval could be undone by the server while the request was written as approved on the new connection, and Sign In opened for it. Seen on the first version with the lab below (five places in one approval, four in earning a day). Now:
- Every save goes through `Platform\WholeSave`, used as it is: asking, the manager's question, both answers, each decision, withdrawing, calling off, what the system closes, settling with the substitute day, and HR's and the job's changes of a day. Keeping, using and giving back a day run inside the leave's own save (WholeSave since 3.31.227).
- The connection is noted before the first read, so a refusal worked out from a read that was lost is "could not be saved", a named lock that went with the connection is not trusted, and a job does nothing with a "today" it could not read.
- When only the answer of COMMIT is lost, the row is looked for, so nobody is told "not saved" about something that was.
- "A request was made once" (`ews_day_off_work_ever`) is written and read back before the first request is saved; without it the request is refused ("It could not be saved. Try again."). The first request's workflow and its two rules are saved whole too, and never over the company's own.
- Settling is tried three times, then marked for the hourly job, which also looks once a day at each day worked in the last 45 days (300 an hour): a correction made while nothing could be written still reaches its substitute day.
- Overtime cannot meet a request on the same day: while this is on, overtime on a day off is refused, and a day with live overtime cannot be asked for (asked again under the lock, and at the approval).
- Tests: `tests/e2e_day_off_work_atomic.py` (39 ways of saving, a fault at every statement, the rules above after each), the connection cut over HTTP in `tests/e2e_day_off_work.py`, the three services in `DayOffServicesTest`, and `WholeSaveUseTest` so the plain transaction cannot come back.
- Reviewed again with this failure in the brief (6 findings, all fixed): the daily second look undid what HR had accepted; the closing job went on to the next date with settings it could not read; the note "used once" could be deleted for a moment while another first request relied on it; the second look missed hours without visitors, and money; two first requests together refused one of them; the leave type was inserted outside a save.

**Review of 2 January 2027** (a comment on PR #147, five points, each checked against the code):
1. *Every level "Only if above N hours", and a request that is shorter*: it was refused every time ("could not be sent for approval"). It is now approved in the save that makes it, as overtime is: nobody is told that it waits, the employee is told that Sign In opens, and no one is written as having decided it. The same when the manager asks and the employee agrees.
2. *"Public holidays" unticked*: overtime on a public holiday is then refused too, because overtime on a day off is asked for only here. **Decided by the owner on 2 January 2027: it stays like this.** A company that wants work on public holidays keeps the box ticked.
3. *A day worked under the minimum*: it earns no substitute day, and its hours are not in the hours balance. **Decided by the owner on 2 January 2027: it stays like this.** The employee and HR are told when it happens, as before.
4. *More than 500 people in one group of an export*: a failed read of the first 500 people's approved days was cleared by the next read, so the file could be written without them. Reading stops at the first one that fails, and the export is refused.
5. *`ews_leave_types.system_key`* now has the UNIQUE key that §3.3 speaks of.

**The Arabic name** of the request is "العمل في يوم إجازة" (owner, 2027-01-01; it was "شغل في يوم إجازة", which the settings search still finds).
