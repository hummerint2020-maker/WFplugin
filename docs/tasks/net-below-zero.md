# The net is never below zero without somebody having seen it (3.31.233)

Issue #122, and R7 and R23 of issue #126 (both decided by the owner, 31 December 2026). Paths are under `workforce-one/`. PAY = `includes/trait-payroll.php`, ADV = `includes/trait-advances.php`, CX = `includes/trait-corrections.php`, CALC = `src/Payroll/PayCalculator.php`.

## 0. In short

- **An advance comes last.** It takes only what is left of the pay after everything else. The rest stays open in the employee's name.
- **A partly covered instalment is split into two rows.** No new table, column or option.
- **Nobody present all month: the salary part is zero.** One pure function decides it.
- **The people to look at are listed above the Close button, with a tick box.** The server works the list out again under the payroll lock and refuses if it is not the list that was seen.
- **Own salary, bonus and deduction are refused** in the four handlers that write them. No extra SQL.
- **Two places would go wrong silently if only the calculator changed:** carrying a correction out of a closed month (section 5), and joining the split rows again at reopening (section 3.2).

## 1. Today

| What | Where |
|---|---|
| Net = earned + overtime + bonuses − deductions, with no lower limit | CALC 151-152 |
| A day = salary ÷ divisor (30); absence counts working days only | CALC 52-53, 92-97 |
| Someone leaving is paid salary ÷ the month's real days | CALC 65-70 |
| Instalments due, late ones, and "the rest (last month)" become deduction lines at their full amount | ADV 338-363 |
| Every instalment on a payslip is marked taken, whatever the net | ADV 370-386, called at PAY 475 |
| Closing checks the month, "nobody" and missing Sign Outs. It never looks at the net. | PAY 457-461 |
| `total_net` adds the negative nets, so the total is lower | PAY 461 |
| Reopening sets `taken_run_id=0` | ADV 389-392 |
| A correction of a closed month carries net after − net before, instalments included | CX 582-590, 609-613 |
| "Open" = any instalment not taken | ADV 88-108 |
| Paying or moving one's own advance is refused; own salary, bonus or deduction is not | ADV 462, 503; PAY 337, 361, 643, 669 |
| Taking an advance back outside payroll (an early settlement): **does not exist** | only "paid" and "move", ADV 446, 488 |
| Importing salaries: **does not exist** | grep |

Nothing else reads the net. The AI's facts leave advances out (`src/Ai/RequestFacts.php:28`), the Timesheet has hours only, and HR letters read the salary, not the payslip.

**How a net gets below zero today**
- An advance larger than the pay.
- A deduction by hand, or a carried difference, larger than the pay.
- More than one day's pay per absence, or a divisor smaller than the working days. Divisor 22, salary 9,000, 26 absences: −1,636.36 (9,000 − 26 × 409.09, cents rounded per day).
- Leaving in a 31-day month after being absent every day: 967.75 − 1,000 = −32.25.

## 2. The rule

### 2.1 The order

1. **Salary part** = earned − attendance deductions (after their limit) − unpaid leave.
2. Nobody present all month (2.2): the salary part becomes 0.
3. \+ overtime + bonuses − deductions by hand, carried differences included = **pay before the advance**.
4. **The advance takes min(what is due, pay before the advance), and never less than 0.**
5. Net = 3 − 4.

So an advance can never push a net below zero. Only steps 1 and 3 can, and then closing asks.

**Which instalment first:** by month, then instalment number, then advance, then row id. Late ones come first, then this month's, then a leaver's later ones. Each is taken whole until the money ends; at most one per employee is split.

| Case | Before the advance | Due | Taken | Stays open | Net |
|---|---|---|---|---|---|
| **Issue #122:** 6,000, leaves 5 Oct, advance 10,000 (4 × 2,500) | 967.75 | 10,000.00 | 967.75 | 9,032.25 | **0.00** (today −9,032.25) |
| Late 750 and this month's 750 | 1,000.00 | 1,500.00 | 750 + 250 | 500.00 | 0.00 |
| Pay covers it | 8,000.00 | 750.00 | 750.00 | 0 | 7,250.00, as today |
| Pay 1,500, deduction by hand 2,000, instalment 750 | −500.00 | 750.00 | 0 | 750.00 | **−500.00, asked** [Q7] |

### 2.2 Nobody present all month (R7)

**Zero when all three are true.** Only paid days count: from the first salary's start to the last working day.
1. No press on any day.
2. No other day that counts as present, and no paid leave.
3. At least one working day was missed: absent, or leave paid at 0% [Q2].

| Day (`report_days()`) | Effect |
|---|---|
| A Sign In **or** Sign Out: on time, late, WFH, a day off, a holiday, a day with no plan, automatic attendance, from an approved correction, without a Sign Out | Present: no zero |
| Leave paid above 0%, or planned by a manager without a request (paid today) | No zero [Q3] |
| Mission, training, or a planned type that needs no Sign In | No zero [Q1] |
| Absent; leave paid at 0% | Missed |
| Holiday, day off, no plan, before the first day (journey) | Neither |
| Still to come | No zero: the rule waits until the last paid day has passed |

**Who this leaves alone**
- **Attendance not tracked** (`attendance_enabled=0`): there are no days, so nothing was missed. No extra check needed.
- **A month in progress and the My Pay estimate:** never zero while a paid day is today or later. On the 1st, nobody has signed in yet.
- **A month of only holidays and days off, or with no plan:** nothing was missed, so it is paid as today.
- **Approved overtime:** it only counts with a press, so a month with worked overtime is never zero.
- **Hired or leaving in the month:** only their paid days are looked at.
- **A missing Sign Out:** present. Closing already asks for it.

**What zero does:** one line, "No attendance this month", brings the salary part to exactly 0.00, up or down. It goes over the limit on deductions, because the limit protects an attendance deduction, not a month nobody came [Q5].

| | Today | Then |
|---|---|---|
| 9,000, 26 absent | 1,200.00 | **0.00** (line −1,200.00) |
| The same with divisor 22 | −1,636.36 | 0.00 (line +1,636.36) |
| The same with a limit of 5 days | 7,500.00 | 0.00 (line −7,500.00) |
| 26 days of leave at 0% | 1,200.00 | 0.00 |
| 26 days of leave at 50% | 5,100.00 | 5,100.00 [Q3] |
| 25 absent, 1 worked | 1,500.00 | 1,500.00: the decision is about months with none |
| 26 absent + bonus 500 + instalment 750 | 950.00 | 0.00: the bonus is owed, the advance takes the 500, and 250 stays open [Q4] |
| 26 absent + 300 carried from October | 1,500.00 | 300.00 [Q4] |

**Known limit:** the plugin keeps no history of "attendance tracked". Someone switched to tracked today is absent for all of last month. Already so; the list before closing now shows them.

### 2.3 Your own pay (R23)

Refused when the employee is linked to the account that is signed in: adding or removing a bonus or deduction, adding or removing a salary. New answer `self`.

- **Compare the employee's `wp_user_id` with the signed-in user, not `current_employee()`.** That also covers an archived profile and an account linked to two employees.
- **Administrators** are included: "nobody".
- **One payroll person:** the message names who else has Manage Payroll. If nobody has, it says to give it to a second person [Q10].
- **Imports:** there are none for salaries. A later one must use the same check.
- **Carried differences** are not entered by hand. They are still carried, whoever approves the correction [Q11].
- **Allowed as today:** closing or reopening a month with one's own payslip in it (reopening removes one's own carried rows by itself), the payroll rules, exports.
- **Not solved:** an administrator can make a second account, or change which account an employee is linked to. The Audit Log has both.

## 3. Data: no schema change

### 3.1 A partly covered instalment is two rows

Closing run R, row 5 = 2,500.00, covered 967.75:
1. `UPDATE … SET amount=967.75, taken_run_id=R WHERE id=5 AND taken_run_id=0 AND amount=2500.00`. Anything but 1 row is `changed`.
2. `INSERT … (advance_id,employee_id,month,seq,amount,moved,taken_run_id) SELECT advance_id,employee_id,month,seq,1532.25,0,0 … WHERE id=5`. Must be 1 row.

**Why split and not a "taken amount" column**
- `taken_run_id` stays the one truth: every row is wholly taken or wholly open. "Left", "open" and what is due next month are then right without touching their SQL.
- Several months can each take a part. One column could not say which month took what.
- Going back to 3.31.231 is safe: the sums are right. Only "x of 5" would show instead of "x of 4".

**The rest keeps its month.** Next month it is simply a late instalment and is taken first. `moved` starts at 0, so the limit of moves (a sum per advance) does not change. An instalment that got nothing is not touched.

### 3.2 Reopening gives back exactly what it took

After `taken_run_id=0`, open rows with the same **advance, number and month** become one again: the lowest id gets the sum, the others are deleted. The table is then exactly as before the closing.

| Case | Result |
|---|---|
| Nothing happened to the rest | Row 5 is 2,500.00 again, the other row is gone |
| A later closed month took the rest | Row 5 is open with 967.75; the later month keeps its part |
| That month is reopened too, in either order | Joined then |
| The rest was moved to the end | Both stay, in their own months; the sum is right |
| Advances switched off since | The same |

The rows are read under the payroll lock, inside the reopening's `completeRead()`, before the transaction. That is one more read per reopening. Updates and deletes are sent only when there is something to join; any count but the expected one is `reopen_save`.

### 3.3 What a payslip keeps (JSON, new keys only)

- `pay.before_advance`
- `pay.no_attendance`: null, or `{amount}`. The key is always there from this version, and section 5 needs that.
- `pay.advance`: null, or `{due, taken, left, open:[{id, reason, amount}]}`
- An advance line keeps `instalment_id` or `instalment_ids` for what was taken, whole or in part, and gets `part:{id, taken, of}` when split. **An instalment that got nothing is only in `advance.open`.** So "on a payslip = taken" stays true, for the lab too.
- `total_deductions` includes the no-attendance line, so earned + overtime + bonuses − total = net still holds.

**Old payslips are never worked out again.** Every reader uses `?? null`.

### 3.4 Upgrade

Nothing to run and no version to raise. An open month uses the new rules at its next page view [Q12]. A page opened before the update sends no tick: it closes if there is nobody to look at, otherwise it is asked to look.

## 4. Closing: the list and the yes

**Who is on it** [Q8]
- **Below zero:** pay before the advance, and the net.
- **Advance not covered:** due, taken, stays open.
- **No attendance all month:** the salary that is not paid.

**How**
1. The month's page has already worked the month out. It shows the list, all of it, above the Close button, and one tick box: `seen` = `wp_hash(user | month | the list with its amounts)`. Nobody on the list: no box, and the form is as today.
2. `payroll_close()` passes `seen` on. After the complete read and the checks of today, `payroll_close_locked()` makes the list again **under the lock**.
3. No tick: `unseen`. A different list: `seen_changed`. Nothing is closed, and the page shows the list as it is now.

| Case | Result |
|---|---|
| A bonus, a correction or a moved instalment changes a listed person | `seen_changed` |
| Someone not on the list changes and stays off it | Closes |
| Pressed twice | The second waits for the lock: `already_closed` |
| The tick of a colleague, or of another month | Refused: the user and the month are in it |
| Two people close with their own ticks | One closes, the other: `already_closed` |
| A read refused, or a table gone | As today: no list, no button |

**Permission and nonce** as today (`ews_manage_payroll`, `ews_payroll_close`). No new action, so `Health/Routes` does not change. The tick is not a permission; the nonce guards the form.

**Audit Log, no amounts:** `payroll_closed` adds "seen: 1 below zero, 2 advances not covered, 1 with no attendance". One `payroll_seen` row per person has the name and the reason.

**Transaction:** the same `WholeSave::run()`. The part statements go inside `advance_mark_taken()`. `$kept` is unchanged: the run's row proves all.

## 5. Corrections of a closed month: this must change with it

`cx_payroll_net_read()` compares two nets. Two things would break it:

1. **The advance hides the difference.** Pay 500, instalment 2,000, and 1,500 still open. A correction adds 300. The net is 0 before and 0 after, so **the 300 would be lost**. It must return `pay.before_advance`.
2. **An old payslip was closed without R7.** 26 absent, paid 1,200. HR corrects one day. With the new rule before = 0 and after = 1,500, so 1,500 would be carried: 2,700 in all instead of 1,500. So the rule applies to a closed month only when its payslip has the `no_attendance` key.

One more read there: the employee's payslip of that month, inside the same complete read.

## 6. What changes, by file

| File | Change |
|---|---|
| `src/Payroll/NoAttendance.php` (new, pure) | `applies(array $days, string $from, string $to, string $today, array $rules): bool`. The whole table of 2.2. The answers to Q1, Q2, Q3 and Q5 live here. |
| `src/Payroll/Advances.php` | `cover(float $available, array $lines): array` (whole cents, the order of 2.1); `rejoin(array $rows, int $runId): array` (which rows to join) |
| `src/Payroll/PayCalculator.php` `month()` | A last parameter `array $context=[]` (`today`, `no_attendance`). Empty = the rule is off, so existing callers and tests keep their figures. Advance lines are the adjustments with instalment ids; they are covered last. |
| `src/Payroll/BeforeClosing.php` (new, pure) | `people(array $people): list` with the reasons and amounts; `text(array $list): string`, the fixed text that is hashed |
| `src/Payroll/PayRules.php` | `ERRORS`: `unseen`, `seen_changed`, `self` |
| PAY `payroll_month()` | A fourth parameter: the no-attendance rule on or off (section 5). Passes `$context`. |
| PAY `payroll_close()`, `payroll_close_locked()` | `seen`, the list under the lock, the audit rows |
| PAY `payroll_reopen_locked()` | Reads the split rows in its complete read; joins them after `advance_release_run()` |
| PAY `payroll_adjust_save()`, `payroll_rate_save()` | `self`, from the employee row they already read |
| PAY `payroll_adjust_delete()`, `payroll_rate_delete()` | `e.wp_user_id` added to the SELECT they already send; then `self` |
| PAY `admin_payroll()`, `payroll_export()` | The list and its tick; new columns |
| ADV `advance_payroll_lines()` | Each line gets `parts` (id and amount of each instalment); order `i.month,i.seq,i.advance_id,i.id` |
| ADV `advance_mark_taken()` | Whole ones as today, one UPDATE and its count; then the parts of 3.1 |
| ADV `advance_rows()` | `count` = different numbers; `taken` = numbers with nothing open; `schedule` one entry per number; a due row says when it is the rest of a part |
| ADV `admin_advances()` | For those who left: whether their last month is closed (one read) |
| CX `cx_payroll_net_read()` | Section 5 |
| `includes/trait-reports.php` 392 | The row of a planned type that needs no Sign In gets one extra key, only then. Without it, such a day looks like a day before somebody's first day: both are "Not Scheduled". |
| `includes/trait-employee-admin.php` 154 | "…taken off their last pay, **as far as it covers it**" |
| `templates/admin/payroll.php`, `templates/admin/advances.php`, `templates/app/pay.php`, `src/Payroll/PayslipPdf.php`, `languages/` | Section 8 |

`modules.json` and both baselines should not change: payroll and advances are one module, and no layered table gets a new reference.

## 7. Always on

| Part | Why |
|---|---|
| The advance takes what the pay covers; the list before closing | Money integrity (#122) |
| No attendance = zero | A decision of the owner. It changes what people are paid, so everyone it touches is on the list first [Q6] |
| Own pay refused | As it already is for one's own advance |

Not a part of its own: with advances off, no instalment is taken, as today.

## 8. Screens, for the HTML mockup

**Payroll, month (admin, English as now)**
1. The box above Close: "Look at these 3 people before closing November 2026", three groups, each name a link, the amounts, then "I have looked at them" and the button.
2. The same box after `unseen`, and after `seen_changed` ("The list changed since you opened the page").
3. The Check column: "below zero", "advance not covered", "no attendance", also on closed months. An old closed month below zero gets the first one; that is how old ones are found.
4. The total: "Total 184,300.00 · to pay 184,800.00 · below zero −500.00". The stored `total_net` stays the plain sum.

**Payroll, one employee**
5. The line "No attendance this month". The split line: "Advance instalment (1 of 4) · 967.75 of 2,500.00".
6. "Stays open: 9,032.25", with "Move to the end" also on instalments that got nothing.
7. One's own page: no form and no Remove, but "Somebody else must enter your own salary, bonus or deduction". In Salaries: one's own name not in the list, no Remove in one's own history.

**Advances**
8. "0 of 4 taken · 967.75 of the first", and "2026-11: 1,532.25 (the rest of a part)".
9. Someone who left and whose last month is closed: "Left the company. No payslip will take this: 9,032.25".

**My Pay (Arabic, dark mode) and the PDF:** the no-attendance line; the split line; "9,032.25 of your advance was not taken and stays open"; a net of 0.00 and one below zero. Keep the PDF lines short: they do not wrap yet (R13).

**Excel:** three columns **at the end**, so files that people already use keep their columns: "No attendance", "Advance taken", "Advance still open". "Other deductions" still includes the advance taken. The Days sheet gets a row for each.

## 9. Other cases

- **Next advance** ("one at a time"): blocked while a rest is open. That is what "open" means.
- **Someone who left:** the rest stays on Advances, in the archive warning and on the leaving journey (`advance_left_for()` needs no change). Hired again: it comes off the next payslip as late. Paid back in cash: nowhere to record it [Q9].
- **A leaver whose last month is worked out again after a reopening:** everything open is due again and covered as far as it goes.
- **Two advances open:** the order of 2.1 goes across both.
- **MySQL, MariaDB, SQLite:** `INSERT … SELECT` from the same table works on all three. `amount=2500.00` compares two exact decimals.
- **SQLite and other sites without named locks:** the amount in the WHERE makes the second one `changed`.
- **MyISAM:** closing is not whole there today either, and this does not change it. The part is written before the rest, so a stop between the two makes the employee owe less, never more.
- **Multisite:** the tables, options and employee links are each site's own; the tick has the user in it.
- **SQL of a normal closing:** the same statements. Only a split instalment adds two.

## 10. Tests

**Unit**
- `PayrollTest`: the example of #122 (967.75 taken, 9,032.25 open, net 0.00); every row of the tables in 2.1 and 2.2; deductions add up to the net; without `$context`, the figures of today.
- `NoAttendanceTest`: each row of the days table alone, and each together with absences; today and later; hired and leaving in the month; no days at all.
- `AdvancesTest`: `cover()` with 0, below 0, one cent, exactly enough, late first, two advances, a leaver's rest. `rejoin()` with the five cases of 3.2.
- `BeforeClosingTest`: who is listed and why; the same text for the same figures; another text for one cent.
- `PayRules`: the three new words.

**E2E:** new `tests/e2e_net_below_zero.py`, next to `e2e_payroll_carry.py` in `ci.yml`
1. The example of #122: listed, refused without the tick, closed with it, 9,032.25 on Advances, "one at a time" still blocks. Reopen: the instalment rows are equal to those before, row by row.
2. The next month takes the rest first. Reopen both, in each order.
3. A tick with a changed figure, of another user, of another month; pressed twice.
4. 26 absent: 0.00; with a bonus; with 50% leave; a mission month; not tracked; the current month in My Pay is not zero.
5. **A correction of a month whose advance was not covered carries its difference. A correction of a month closed before the rule carries 300, not 1,500.**
6. Own salary, bonus and deduction refused when posted directly, also for an administrator; for somebody else they work.
7. An old payslip without the new keys: page, My Pay, PDF, Excel.
8. Every write of the part refused in turn (`break_writes`).

**The fault lab** (`money_atomic_lab.php`)
- New ways: closing with a split; closing a leaver with a split in the rest; reopening a split; reopening one whose rest a later month took; closing refused as `unseen`.
- Changed rule: an advance has all its **different numbers** (now it counts rows), still adding up to the amount.
- New rules: every number adds up to its planned instalment; no two open rows with the same advance, number and month; after closing and reopening, the instalment rows are the ones from before.
- `run_lab()` in `e2e_money_atomic.py` pins 28 ways and 1,250 tries: raise both.

**Existing suites**
- `e2e_advances.py` closes a leaver's month and expects every instalment taken: check that their pay still covers it.
- Rerun payroll, payroll_close, payroll_reads, payroll_carry, money_safety, money_atomic, corrections, journey_leave, employees, hr_letters, reports, my_approvals, requests_waiting.

**Golden:** no payroll month is in it. Expected differences: the release number, and the archive warning on the Employees page (`pages.json:545`), if its words change. Look whether a dump of `report_days()` shows the new key.

## 11. Risks

1. **On the first closing after the update, many people at zero.** Likely where schedules are planned but nobody signs in. They are on the list, and nothing closes without a look.
2. **The carried difference** (section 5) is the easiest thing to miss, and it is wrong without a word. Test 5 exists for it.
3. **Rows that are never joined** show as extra rows; the sums stay right.
4. **A long list gets ticked without reading.** Groups and counts help; nothing can force it.
5. **A company with one payroll person** meets R23 on the first day [Q10].

## 12. Left out

- A most that an advance may take of one salary (the labour law may set one).
- Taking a rest back outside payroll, and writing it off [Q9].
- Paying by days worked: one day of 26 still pays 1,500.
- A difference carried to a month in which the employee has no payslip any more (already so).
- The rest of #126: R8, R13, R113, R125, R132.

## 13. Paid back another way (owner's answer to Q9)

A button on every advance being paid back (state `paying`), whether the employee is still here or has left. Any amount from 0.01 to what is left.

### 13.1 Data: one new table

The date, method, note and person need a place. The Audit Log keeps no amounts, and an advance can have several such payments.

`ews_advance_repayments`:

| Column | Type |
|---|---|
| `id` | BIGINT UNSIGNED, key |
| `advance_id`, `employee_id` | BIGINT UNSIGNED, both indexed |
| `amount` | DECIMAL(12,2) |
| `paid_on` | DATE |
| `method`, `note` | VARCHAR(20), VARCHAR(190) |
| `recorded_by`, `created_at` | BIGINT UNSIGNED, DATETIME |
| `once_key` | CHAR(36), **UNIQUE** |
| `undone_by`, `undone_at` | BIGINT UNSIGNED default 0, DATETIME NULL |

**No new column on the instalments.** A repaid row gets `taken_run_id = Advances::OUTSIDE + repayment id`, with `OUTSIDE = 2000000000`.
- Every `taken_run_id=0` query already skips it, so no payslip takes it.
- Reopening looks for its own run number, so it never gives it back. Run numbers (one per closing) never get there, and it fits 32-bit PHP.
- After going back to 3.31.231 it still reads as taken, so it is not deducted again. A new column would have been ignored there.

**Upgrade**
- Create it in `ensure_advances_schema()`, set `ews_schema_target()` to 3.31.233, and add it to `SchemaCheck::TABLES`, `uninstall.php`, `modules.json` (payroll) and `modules.md`.
- Not in `SchemaCheck::MONEY`: payslips do not read it.
- Raising the version makes a lost money table again, empty. `lost_tables()` notes and says so.

### 13.2 Which instalments

1. **First what was missed:** rows whose month is closed, oldest first.
2. **Then from the end:** the last month first.

**Why:** someone still paid keeps the same deduction next month and finishes earlier. A missed part they paid in cash is not taken again next month. For a leaver everything is owed now, so the order does not matter.

- The last row reached is split exactly as in 3.1 (same helper): the paid part gets the marker, the rest keeps its month and number.
- Example: 750 missed in November (closed), then December to February at 750. Cash 1,000 covers November and 250 of February. December stays 750.
- **Finished** when no row is open: state `done`. `advance_has_open()` is then false and a new advance can be asked for. No change there.

**With split and rejoin:** `rejoin()` joins open rows only, so a marked row is never joined. Reopening a month opens only what that month took, and the advance becomes "being paid back" again.

### 13.3 The endpoint

`admin_post_ews_advance_repaid` → `advance_repaid()`, nonce `ews_advance_repaid_<advance id>`.

**Fields:** `advance_id`, `amount`, `paid_on`, `paid_method` (cash or transfer), `paid_note`, `left` (what the page showed), `once` (`wp_generate_uuid4()`, made with the page).

**Before the lock:** `$on` after the nonce; advances on and `advances_can_pay()`; not one's own, **administrators included**.

**Under the `payroll` lock, inside `completeRead()`:** the advance (status `Paid`), its rows, a repayment with this `once`, the closed months (`null` = not known = `save`). In this order:

| Case | Answer |
|---|---|
| `once` is there with the same amount, day and method | `repaid`: the second press says the same as the first |
| `once` is there with other values | `left_changed` |
| `left` is not what is left now | `left_changed` |
| Amount not a number, or below 0.01 | `repaid_amount` |
| More than is left | `repaid_more` (refused, never cut down) |
| Day not valid, in the future, or before the advance was paid | `repaid_date` |

**`WholeSave::run()`:** insert the repayment; mark the whole rows in one UPDATE and check its count; split the last one (its amount in the WHERE); any wrong count is `left_changed`. `$kept`: a repayment with this `once` and `recorded_by` = me, `FOR UPDATE`.

**Messages**
- `repaid`: "Recorded. It will not come off the pay."
- `left_changed`: "What is left changed since you opened the page. Nothing was recorded; look at it again."
- `repaid_more`: "That is more than is left."
- `repaid_amount`: "Enter an amount of at least 0.01."
- `repaid_date`: "Pick a day from the day the advance was paid until today."
- `self` becomes "You cannot pay, move or record your own advance. Someone else must."

`advance_move()` answers `closed` for any taken row. For a marked one it must say `repaid_already`: "That instalment was already paid back."

**Audit Log:** `advance_repaid`: "Paid back another way (cash) on 2026-12-30; something is still open" or "; nothing is left". No amount.

**Tell the employee:** recommended, in the app, when the account is open: "A payment towards your salary advance was recorded. My requests shows what is left." It is their receipt, and they notice cash that was handed over and written down wrong.

### 13.4 Undo

**Recommended: yes, in this release.** Without it, a wrong entry means money never collected, and only the database could correct it.

- `admin_post_ews_advance_repaid_undo`, nonce `ews_advance_repaid_undo_<repayment id>`, same people, lock and save. At any time.
- Set `undone_at` and `undone_by` where `undone_at IS NULL`; open its rows; `rejoin()`. The repayment row stays, crossed out. Audit: `advance_repaid_undone`.
- A second press finds it undone and says so as done. `$kept`: the row has `undone_at`.
- A wrong amount is corrected by undoing and recording again. There is no edit.
- If a new advance was asked for meanwhile, both are open. "One at a time" is checked only when asking.

**One question for the owner:** is Undo in this release? (a) Yes, recommended. (b) No, a wrong entry stays.

### 13.5 What it touches

| Where | Effect |
|---|---|
| `payroll_month()`, closing | No change: they read open rows. Recorded while a month closes: one waits for the other. |
| The list before closing | A listed person's amounts change: `seen_changed`. If nobody is left on the list, it closes whatever `seen` says. |
| Reopening | 13.2 |
| Correction differences | None: `before_advance` has no advance in it |
| My requests | "2,000 EGP left · 1 of 4 instalments · 1,000 EGP paid back another way". Finished: "Paid back". |
| My Pay, PDF | Nothing new. **The words of 8 change:** "stayed open **when this month was closed**", because it may be paid since. |
| Payroll Excel, totals | None: it is not pay. There is no export of advances. |
| Leaving journey, archive warning | Follow by themselves (`advance_left_for()`) |
| Removing an employee | They are archived, never deleted. Uninstall drops the table. |

`advance_rows()` counts a number as "taken" only by a payslip, and returns `repaid` (the sum) apart.

### 13.6 The Advances page

In "Being paid back", under what is left:

> 2,000 EGP
> 1 of 4 taken from pay · 1,000 EGP paid back another way
> **Paid back another way** (opens) → Amount [2,000.00] · Day [today] · [Cash / Bank transfer] · Note (optional) · **Record**

Confirmation: "Record this payment? It is taken off what is left and does not come off the pay."

Someone who left, with their last month closed: "**Left the company.** No payslip will take what is left. Record it here when it is paid back."

A new table below, **"Paid back another way"** (the last 50, also of finished advances, which the page does not show today): Employee · Amount · Day and how · Note · Recorded by · **Undo**. Confirmation: "Undo this payment? The amount is owed again and comes off the next pay." An undone one: "Undone by Mona, 31 Dec 2026".

One's own rows have no buttons.

### 13.7 Tests and risks

**Unit:** the order (missed first, then from the end); one cent; exactly all; a split of a row that is itself the rest of a part; `rejoin()` ignores marked rows.

**E2E**
- Part, then the rest; a new advance can be asked for.
- December's payslip has its usual instalment; one month is reopened, then the undo, and also the other way round.
- The same form twice; a stale `left`; too much; every date; one's own advance, also as administrator; no permission.
- Someone who left; a payment while a month is closing.
- An update from a 3.31.231 database.

**Lab**
- New ways: record all, record a part, record on a split row, undo.
- The rule "taken exactly when on a payslip" covers run numbers only. New rule: the rows of a marker add up to its repayment, which is not undone; an undone one has no rows.
- Add the table to `$TABLES`. `refs` must know the marker, or it shows every marked row as a link to nothing.

**Risks**
- Code that treats `taken_run_id>0` as "a closed month": ADV 104, 320, 504, 518 and the lab. Use one helper, `Advances::byPayslip()`.
- An undo after the last month was closed: nothing collects it by itself. The page says so.

## 14. Administrators and their own pay (Q10)

**"Administrator" is `current_user_can('manage_options')`.** The plugin already uses this meaning: `can()` (`trait-permissions.php:248`) and `Platform\Permissions::isAdmin()`.
- **Not** the role "EWS Administrator" (`ews_administrator`): it has neither `manage_options` nor, by default, Manage Payroll (`trait-permissions.php:54`). Given Manage Payroll, it is refused on itself like anyone else.
- On a network: each site's administrators, and super admins.

**One helper in PAY:** `payroll_own($wp_user_id)` returns `''` (not one's own), `'admin'` or `'refused'`. The four handlers of 2.3 use it: `refused` answers `self`, `admin` goes on.

**The mark:** the usual audit row stays as it is. After the save, a second row with an action of its own, `pay_own_change`, on the employee: "Mona Adel: bonus for 2026-12 added to their own pay, as an administrator". No amount. The Audit Log filters by exact action, so all of them can be listed; self-decided approvals are marked the same way (`approval_self_decision`).

**Words**
- `self` for payroll: "You cannot enter or remove your own salary, bonus or deduction. Ask an administrator, or somebody else who manages payroll."
- An administrator sees above the form: "This is your own pay. The Audit Log will mark it."

**Not changed:** one's own advance stays refused for administrators too, in paying, moving and 13.

**Tests:** all four handlers for a payroll person (refused, nothing written), an administrator (saved, one `pay_own_change` each, no amount), an EWS Administrator with Manage Payroll (refused); an administrator on somebody else (no mark).

## Corrections to the sections above

- **0, 3, 3.4:** "no new table" and "nothing to run" hold for the split only. See 13.1 for the table and the update.
- **2.2, Q5:** add a fourth condition: **never zero when "absent" deducts 0 days**, also for a month of leave at 0%. The limit on deductions does not stop the zero.
- **2.3:** "Administrators are included" and the "One payroll person" bullet are replaced by 14.
- **4:** an empty list closes whatever `seen` holds.
- **6:** add `employee-schedule-manager.php` (two hooks, next to line 331), `trait-schema.php`, `SchemaCheck`, `uninstall.php`, and `modules.json`, which does change.
- **8.7:** the refusal is for payroll people; an administrator sees the forms with the note of 14.
- **9:** "Paid back in cash: nowhere to record it" is replaced by 13.
- **10, E2E 6:** "also for an administrator" is replaced by the tests of 14.
- **11.5:** no longer a risk where that person is an administrator. Otherwise an administrator enters it.
- **12:** only writing off is left out.

---

# THE OWNER'S ANSWERS (31 December 2026)

Q1 (a), Q2 (a), Q3 (a), Q4 (a), Q5 (a), Q6 (a) always on, Q7 (a) it closes with the negative net once seen, Q8 (b) one tick for all, Q11 (a), Q12 (a).

Two are not what was recommended, and sections 13 and 14 were designed for them:
- **Q9 (b):** the button "Paid back another way" is in this release, on **any** open advance, for any amount up to what is left. Whoever records advances as paid presses it, never on one's own advance.
- **Q10 (b):** an administrator may enter their own salary, bonus or deduction, marked in the Audit Log. Everybody else is refused on themselves.

Asked after section 13 (the same day):
- **Undo (13.4): yes, for administrators only** (`manage_options`), and not on one's own advance. Whoever records a payment cannot take it back alone.
- **The employee is told** when a payment is recorded (13.3).

Asked after the review (the same day):
- **One day at work must not be worse than none.** Where an absent day deducts 2 days, or a day is the salary ÷ 22, 25 absent days took more than the salary (−6,000 on 9,000), while 26 gave 0; and a correction
  that proved one day of a closed month carried a *deduction* of 6,000. Answer: **absence, lateness and unpaid leave take the salary at most.** Overtime and bonuses are still paid on top; what is entered by hand can
  still bring the net below zero. The payslip has a line "Not deducted" (key `over_salary`), and Excel a column. A month closed before 3.31.233 is compared without it, as with the no-attendance rule.
- **A planned type without Sign In ("Day Off", "Rest") is neither present nor absent.** This replaces that part of Q1(a): one planned rest day kept the salary of somebody absent all month, and kept them off the
  list. Missions and training still count as present, and a month made only of such days is still paid (nothing was missed). So `report_days()` has no new key.

# THE REVIEW (31 December 2026)

Read-only, against this design. No path that loses, doubles or invents money was found (4,000 random histories of split, payment, undo, reopening and moving).

- **Fixed:** the two above; the buttons on one's own advance ("Paid", "Move to the end", also on the Payroll page) that were always refused; "own" by the linked account in paying and moving too, as in the new
  buttons; the message to the employee has no amount and no phone notification (13.3); the words of the undo question; "taken in part" instead of "of the next one", as two may be split.
- **Tests:** checks that could not fail, and the missing ones of §10 and §13.7 (the tick of another person or month, the form sent twice, the PDF and Excel of an old payslip, the update from 3.31.225, a rest
  that was moved).
- **Not changed:** a month closed before this version, reopened and closed again, uses the new rules (Q12 a); it is on the list before closing, but the question before reopening does not say it. `payroll_seen` in the
  Audit Log names who was on the list, without amounts, as designed.
- **Beyond the design:** the employee is told when a payment is undone, as they were told when it was recorded.
- **After the review:** the release became 3.31.233, as 3.31.232 is the release of #119. One instalment taken in part shows "Move to the end" once, not twice. A test: a payment pressed while a month
  is closing waits for it. Not made: the lab way "closing refused as unseen", as it writes nothing (the e2e suite checks that).

---

# THE QUESTIONS THE OWNER WAS ASKED

**No attendance**

**Q1. Does a month of official missions, training, or days that need no Sign In count as "present"?**
(a) Yes, paid as planned. (b) Missions and training only. (c) No, zero.
Recommended: (a). Nobody asked them to sign in.

**Q2. Someone who missed nothing because the month had only holidays, days off or no plan for them: are they paid?**
(a) Paid as today; zero needs at least one missed working day. (b) Zero.
Recommended: (a). With (b), a company that does not fill in schedules would see zeros for people who did nothing wrong.

**Q3. Does leave paid in part (for example 50%) count as paid leave, so that the month is not zero?**
(a) Yes, any percent above 0. (b) No, only 100%.
Recommended: (a).

**Q4. When the month is zero, what happens to a bonus, a deduction by hand, and a difference carried from an earlier month?**
(a) Only the salary is zero; these still count, and an advance can be taken from a bonus. (b) Everything is zero, bonus included. (c) Everything except differences carried from an earlier month.
Recommended: (a). A carried difference is pay they already earned.

**Q5. Does zero also apply where the company limits deductions, or set "absent" to deduct nothing?**
(a) Over the limit, but not where absence deducts 0 days. (b) Always. (c) Neither.
Recommended: (a). A company that set 0 chose not to deduct for absence.

**Q6. Is the no-attendance rule always on, or a switch in the payroll rules?**
(a) Always on, with everyone it touches listed before closing. (b) A switch, off. (c) A switch, on.
Recommended: (a).

**Q12. From which month does it apply?**
(a) Every month that is not closed, and any old one that is reopened. (b) Only from January 2027.
Recommended: (a). The other payroll rules already work that way.

**Below zero**

**Q7. A net still below zero after the advance (a large deduction by hand): what happens once somebody has seen it?**
(a) It closes with the negative net on the payslip, and HR collects it. (b) The payslip shows 0 and the shortage comes off the next month by itself. (c) It cannot close until HR changes it.
Recommended: (a) now, as in the issue. (b) can be its own release, because reopening must take the shortage back too.

**Q8. Who must be looked at before closing?**
(a) Only a net below zero. (b) Also advances that were not covered, and people at zero for no attendance; one tick for all.
Recommended: (b).

**Q9. What an employee who has left still owes: how is it closed when they pay it back in cash?**
(a) This release only shows it; a "Paid back another way" button is the next release. (b) That button in this release. (c) That button and "Write off" in this release.
Recommended: (a). It needs its own screen, permission and audit. Until then, someone who paid in cash and is hired again would have it deducted.

**Your own pay**

**Q10. A company with only one person who manages payroll: who enters that person's salary?**
(a) Nobody until a second person gets Manage Payroll; the message says so. (b) Administrators may do their own, marked in the Audit Log. (c) Allowed only while nobody else has the permission, marked, and administrators are told.
Recommended: (a). It is what you decided.

**Q11. An attendance correction of a payroll person's own closed month carries a difference to their pay by itself: is that allowed?**
(a) Yes, as now; the correction has its own approval. (b) It waits for somebody else in payroll.
Recommended: (a).
