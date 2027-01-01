# 3.31.236: daily workers' payouts: nothing missed before locking, cancel a payout, a maximum daily rate (#125 R38, R39, R40, R51)

**Status:** design by the read-only architect on 3.31.235 (`403034a1`). It comes from reading the code; no test, database or site was used. The owner answered §11 on 1 January 2027: the recommended answer to every question (Q1 a, Q2 a, Q3 a, Q4 a, Q5 a, Q6 a, Q7 a, Q8 a, Q9 a, Q10 a, Q11a a, Q11b a). The text says so at **[Q1]** to **[Q11]**.

Paths are under `workforce-one/` unless they start with `tests/` or `docs/`. **DW** = `includes/trait-daily-workers.php`. **[D]** = deduced, not verified.

**Issue #133**, read afterwards: R41, R42, R53-R58, R62 and R63 are not in this release. R54 (a switched-off site that owes money) is the deactivated site of §1.5; R55 (the list of amounts owed stops at 200), R57 (the currency) and R63 (the one big file, which §6 starts to split) touch the same screens and are not made harder.

**Scope**

| Item | In this release? | Why |
|---|---|---|
| R38: question before locking, cancel | Yes | The subject |
| R40: maximum rate, rates in the Audit Log | Yes | Decided by the owner |
| Daily workers' money saved whole | Yes | Decided: `docs/tasks/money-atomic.md` §3, table "daily workers" |
| R39: a period found by its first day | **Yes** | Cancelling and paying again use the same "which payout covers this day" code. Two rules for it would be worse than one. |
| R51: deleting a worker who is owed money | **Yes** | Same tables and lock. Cancelling also makes paid days "owed" again, so the case becomes more common. |

## 1. What is wrong today

### 1.1 Locking

- **Only today is checked.** `dw_mark_paid_locked()` (DW:964) calls `dw_period_open()` (DW:999-1005). That refuses only a period that is not over (`open`), or a last day that is today with no sheet (`open_today`). Earlier days and waiting changes are never looked at.
- **After that nobody can repair it.** These all refuse with `paid`: `dw_save_sheet` (697), `dw_self_record` (1148), `dw_request_change` (791), `dw_decide_change_locked` (842), `dw_admin_set_day_locked` (1453).
- **Self sign-in sites have no check at all** on the last day: DW:1003 asks only where the foreman records. Locked at 07:00, every worker then reads `paid`.
- **A waiting change stays waiting for good.** It can only be rejected (the "pending" row after a payout is pinned in `tests/e2e_daily_workers.py`).
- **The warning would come too late if shown only at locking.** The real order is print, sign, hand over the cash, photograph, lock. So the list must be on the page and on the printed sheet too.
- **Cash paid and figures locked can differ.** A change approved between printing and locking is silently included: the signed paper says 900, the payout says 950. The form sends only `start` (DW:1010).
- **Setting one person's day makes the whole day look recorded.** `dw_admin_set_day_locked()` creates the sheet (1479-1482) even when HR marked one worker and left the others "Not recorded".

### 1.2 Period boundaries (R39)

- `dw_payout()` finds the paid payout by `period_start` only (DW:893), and the key is `UNIQUE (location_id, period_start)` (DW:173).
- **Daily to weekly midweek:** Saturday to Monday were paid daily. The week starts on Saturday, so the page shows Saturday's payout as "Paid". Tuesday to Friday are owed, are listed under "Earlier periods not paid", and cannot be paid.
- **Changing the week's first day** makes overlapping periods: the new week's payout covers days that the old one already paid.
- The other functions use the range (`dw_paid_for`, DW:328). The two rules disagree.

### 1.3 Concurrency

The lock is `dw_money` (`ews_with_lock`, `includes/trait-attendance.php:208`), one for the whole site. **Taken by** the payout (961), a change decision (826) and HR's day (1443). **Not taken by** the day sheet, self sign-in, asking for a change, an advance, deleting or moving a worker.

| At the same moment | Result today |
|---|---|
| Payout and a worker's own Sign In | The Sign In checked "not paid" first and is inserted after the payout. The day is inside a locked period with no payout, and can never be paid. |
| Payout and asking for a change | A change waits on a paid day |
| Payout and deleting a worker | The "has paid lines" check (1525) passes, then the lines are written: a payout with lines of nobody |
| Day sheet over a self sign-in row (730) | Updates by id, without `payout_id IS NULL` |

The photo is made smaller **inside** the lock (972, 407). A slow photo holds every other site, and would now hold every Sign In too.

### 1.4 Partial saves and reads

- As in `docs/tasks/money-atomic.md` §1: payout, sheet, change, HR's day, move and delete go on after a lost connection. The sheet and HR's day do not check START or COMMIT at all (719, 734, 1477, 1499).
- A read that fails is taken for "nothing": in `dw_outstanding` (872) the worker is overpaid, in `dw_paid_for` the period looks open, in the delete check (1525) a paid worker is deleted.
- Any refused payout insert says `paid` (980).
- `dw_self_record` says "already recorded" for any failure (1154).

### 1.5 Other findings

- **PDF:** the rate printed is the worker's rate **today** (897, 902), also on an old paid sheet. After a raise, a reprint shows the new rate beside the old amounts.
- **Photo:** no way to replace it.
- **A later rate is used for an old day:** HR's missing day takes the worker's rate of now (1486).
- **"Do not rehire" hides a worker:** `dw_site_workers` lists active workers only (311), so HR cannot record a missing day for them until they are active again.
- **Paying an earlier period after a later one:** `dw_outstanding` takes advances up to the period's end, less **all** deductions, also later ones. It can go below zero, and the advance is then not taken. Rare today, normal once payouts can be cancelled (§3.4).
- **Hourly rate loophole (R40):** quick add accepts `hourly_rate` by POST or API although the form has no such field (577, 605). 1 a day and 500 an hour passes any daily maximum.
- **A site without a foreman** can be paid by an unassigned cashier (244-248): nobody records, nobody notices.
- **A deactivated site** cannot be opened (`dw_site`, 262), so its unpaid days stay owed. Unchanged: switch it on, pay, switch it off.
- **API** `POST /daily-workers/sites/{id}/payout` (DW:1762) runs the same function with the same gaps.

## 2. The check before locking

### 2.1 What is listed

For each day of the payout's period, up to today:

| Kind | Rule | Asks? |
|---|---|---|
| `no_sheet` | No sheet, at least one active worker belonged to the site that day, and (foreman or both) the foreman should have recorded. Says how many signed in themselves. | Yes |
| `no_sign_in` | Self sign-in site, earlier day, no sheet and **no** record at all | Yes |
| `today_self` | Self sign-in site, the last day is today, and some of its workers have no record yet | Yes, with the number and names |
| `unmarked` | A sheet exists, and an active worker of the site that day has no record anywhere | Yes **[Q3]** |
| `waiting` | A change still waiting on a day of this payout | Yes |
| `rest` | `no_sheet` or `no_sign_in` on a rest day **[Q2]** | No, one grey line |

**Never listed**
- **Future days:** the period must be over (`open` stays).
- **Before the site's start date.**
- **After the site's end date,** unless something was recorded after it (the project ran over).
- **Nobody belonged to the site:** no active worker whose last move on or before that day is this site. Somebody recorded elsewhere that day does not count.
- **A self sign-in site where some came and others did not:** not signing in is how absence looks there.

**Kept as it is:** `open_today` stays a refusal for foreman sites. It can be done now, so it is not a question.

**Recording mode** is the one of now, as no history is kept. A day that has a sheet, or records on a self site, is never called missing because of a mode change.

**Company holidays are not looked at.** Sites often work on them. The day is listed and the person says yes.

### 2.2 The question

- The list is at the **top of the payout page**, before "Print the sheet". The unpaid PDF prints it too: "Not in this sheet: …".
- Above the button, a box to tick: "I checked. Lock the period without these." Nothing is ticked beforehand. The server decides; the script only enables the button.
- **Seal:** a hash of the site, the period, every worker's line (days, hours, amount, advance, net) and the list. The form sends `seal` and `sure`. Under the lock everything is worked out again:

| State under the lock | Answer |
|---|---|
| List not empty; no `sure` or no `seal` | `ask`, nothing saved |
| `seal` sent and different | `changed`: "The figures or the missing days changed since you opened the page. Check again, and print the sheet again if it was already signed." |
| List empty and `seal` missing (an old client, or a page open during the update) | Pays, as today |
| A figure or the list could not be read | `unread`, nothing saved |

- After a refusal the photo must be chosen again. A browser cannot keep it.
- **Audit Log:** the "Payout recorded" line gains `; locked without: 2027-01-05 no sheet; change #14 waiting; 2027-01-06 2 not marked`. No amounts.

### 2.3 What each role sees

| Role | Missing day | Waiting change |
|---|---|---|
| Manager | Link to Days, on that day | Link to Changes |
| Foreman | "HR can set it in wp-admin → Days" | "Waiting for a manager" |
| Cashier | The same texts, names of workers, no links | The same |

Who may say yes: **[Q1]**.

### 2.4 The waiting changes after a yes **[Q4]**

They stay waiting. In Changes the row reads "The period is paid. Cancel the payout to approve it". Approve is off, Reject works as today.

### 2.5 API

- `GET …/payout` gains `check: {needed, seal, days:[{date,kind,count}], changes:[{id,date,worker_id}]}` and `payout_id`. Nothing is removed.
- `POST …/payout` takes `seal` and `sure`.
- A client that does not know the question is **refused only when the list is not empty**: 400 `VALIDATION_FAILED`, `reason: confirm_needed`, with the same `check` object. With an empty list it works as before. That is not backward compatible on purpose: locking without a clear yes is the bug.
- No API for cancelling in this release.

## 3. Cancel a payout

### 3.1 Who and when

- **Who:** "Manage Daily Workers" for an active site. No new permission. Also one they recorded themselves **[Q7]**.
- **Until when:** any time **[Q6]**. Only a payout that is not cancelled.
- **Where:** the paid state of the payout page in the app. To get there: "Last payouts" (8) on that page, and a link on each payout in the worker's profile.

### 3.2 What the manager answers

1. **The reason** (required, up to 1,000 characters).
2. **Was the money given to the workers? [Q5]** Everybody / Nobody / Some of them (a list). Nothing is chosen beforehand.

**Why the second question is needed.** Cancelling does not bring the cash back. Without it, the new sheet shows the full amount again and workers are paid twice.

### 3.3 What it does, in one save

1. The payout is marked cancelled, with who, when and why. Its lines and photo stay.
2. Its days are open again: changes can be asked and approved, and HR can set missing days.
3. The advances it took are owed again.
4. For each worker who already got the money, their net is recorded as an advance "Handed over with cancelled sheet DW-2027-014". It counts from the first day of the cancelled period, so the new payout of that period takes it.
5. One Audit Log line: `dw_payout_cancel`, `Payout DW-2027-014 cancelled: <site> <start> – <end>; money handed to 5 of 6 — <reason>`.

**Example.** A worker has 550, minus an advance of 200, so 350 was handed over. The payout is cancelled because a day of 450 was missing.

| | Amount | Advance | Net |
|---|---|---|---|
| New sheet, money was handed over | 1,000 | 200 + 350 | **450** |
| New sheet, nobody got money | 1,000 | 200 | **800** |

### 3.4 Later payouts

Cancelling an earlier payout while later ones stay is allowed. What a period may take becomes: the advances given up to a day, less what payouts ending up to that day took, at its **lowest from the period's end onwards**. With no later payout this is exactly today's figure. With one, it takes what is really left for this period, and never twice.

### 3.5 The rest

- **Re-paid payout:** it is a normal payout and can be cancelled as well. The cancelled one stays on the record.
- **Second press:** `cancelled`, "This payout is already cancelled", nothing changes.
- **An old overlapping payout** (1.2) covers some of the same days: refused (`overlap`), naming the sheet to cancel first. Otherwise those days would still look paid.
- **Photo:** kept with the cancelled payout and opens for the same people.
- **PDF:** a cancelled sheet can still be printed by its number, with "Cancelled on … by …" in the heading. The new payout gets a new number.
- **Notification** (category Daily Workers, no amounts): to whoever recorded the payout, and the site's foremen and cashiers, except the person cancelling. It opens the payout page.
- **Shown on the page of that period:** "Cancelled: DW-2027-014, paid by …, cancelled by …, reason", with its photo and PDF.
- **Wrong photo only [Q8]:** "Replace the photo", for a manager, with a reason. The old photo is kept, and the Audit Log says it (`dw_payout_photo`).

## 4. Maximum daily rate per trade

- **Where:** Daily Workers → Settings → Trades. The text box becomes a table: trade, maximum a day. Below it, one row "Any other trade, or none" **[Q10]**.
- **Empty = no maximum.** All are empty after the update, so nothing changes until HR fills them in.

| Path | Above the maximum |
|---|---|
| Quick add, app and API, also for a manager | Refused: `rate_max`, "The most for Helper is EGP 350 a day. A higher rate is set by HR in wp-admin." |
| wp-admin add or edit, by a manager | Asked once: a box "Above the maximum for this trade. Save it anyway" **[Q9]**. Written down as above the maximum. |
| Import | There is none for daily workers |

- **Checked only when the rate or the trade changes.** Editing the mobile of a worker who is already above is not refused.
- **Workers already above:** nothing is lowered and no recorded day changes. Saving the settings says "3 workers are above their maximum", and the Workers list has a badge and a filter.
- **Extra hours [Q11]:** quick add does not take an hourly rate above the company's default (`hourly_max`). Managers set others in wp-admin.
- The quick-add form shows the maximum under the rate. The API's `sites` answer gains `settings.max_daily_rates` and `max_daily_rate_other`.

**Audit Log** (written in the same save as the rate):
- `dw_rate_set`: `<name>: daily rate 300.00, trade Helper (maximum 350.00)`
- `dw_rate_change`: `<name>: daily rate 300.00 -> 420.00, trade Helper (above the maximum 350.00)`. Also for an hourly rate, and for a trade change that leaves the rate above its maximum.
- `dw_rate_rules`: `Helper: maximum none -> 350.00`; `default hourly rate 50.00 -> 60.00`

Payout and advance amounts still never go there. The comment at DW:26 is corrected.

## 5. Data model and upgrade

**No new table.** `ews_schema_target()` becomes `3.31.236`.

| Table | Column | Meaning |
|---|---|---|
| `ews_dw_payouts` | `cancel_slot BIGINT UNSIGNED NOT NULL DEFAULT 0` | 0 = valid; its own id once cancelled |
| | `cancelled_by`, `cancelled_at`, `cancel_reason TEXT` (all NULL) | |
| | `photos_before TEXT NULL` | JSON of replaced photos: key, who, when, why |
| | `UNIQUE KEY site_period_live (location_id,period_start,cancel_slot)` | replaces `site_period` |
| `ews_dw_lines` | `rate DECIMAL(10,2) NULL` | the rate of the days paid; NULL = several, or an old row |
| `ews_dw_advances` | `from_payout BIGINT UNSIGNED NULL` | the cancelled payout this money was handed over with |

- **Old key:** dropped after the new one is there, as `achievements_period_upgrade()` does (`includes/trait-achievements.php:92`). Add both to `SchemaCheck::KEYS`, and the columns to `SchemaCheck::COLUMNS`.
- **Why not a separate table of cancelled payouts:** deleting the last payout row lets MySQL 5.7 give its number again after a restart, and two sheets would have the same number.
- **Old rows:** all valid, nothing recalculated. For an old line the PDF takes the rate from its days, or prints "—" when there are several.
- **R39 sites** can pay the remaining days right after the update.
- **If the update could not finish:** the new columns are missing, reads fail, and nothing can be locked (`unread`).
- **Option `ews_dw_settings`:** new keys `max_rates`, `max_rate_other`, `rest_days`.
- **Uninstall:** tables, folder and option are already in `uninstall.php`.
- **Privacy:** daily workers have no exporter today, and none is added. Cancelled lines still count as "has payouts", so that worker's record stays.
- **Going back to an older version** is safe until a payout was cancelled. After that the old code would take it for paid. Say so in the notes.

## 6. Files, classes and functions

### New, pure (`src/DailyWorkers/`)

- **`PayPeriods`**
  - `stretch(string $date, string $kind, int $weekStart, array $live): array{start,end,payout:?int}`. Covered by a valid payout: that one, with its own dates. Otherwise the unbroken run of uncovered days around `$date` inside the day or week. So valid payouts never overlap, and Tuesday to Friday is a period of its own.
  - `unpaid(array $days, …): list<array{start,end}>`, which replaces the `dw_payout()` call for each earlier period (DW:1299).
- **`AdvanceRules::available(array $given, array $taken, string $until): float`** (3.4).
- **`PayoutCheck`**
  - `items(array $facts): array` (2.1), `needsYes(array $items): bool`
  - `seal(int $site, string $start, string $end, array $lines, array $items): string`
  - `auditText(array $items): string`
- **`SiteRoster::on(array $moves, string $date): array<int,int>`**: worker => site.
- **`RateRules`**: `maximum(array $settings, string $trade): ?float`, `check(?array $old, array $new, ?float $max, bool $may): string`, `auditText(…)`.

### New, service and store

```php
final class PayoutService {
  public function view(array $site, string $date): array;   // period, payout|null, lines, totals, day ids, items, seal, unread
  public function pay(array $site, string $date, string $photoKey, string $seal, bool $sure): array;  // {id} | {error, check?}
  public function cancel(int $payoutId, string $reason, string $handed, array $workerIds): array;     // {id, told} | {error}
  public function replacePhoto(int $payoutId, string $photoKey, string $reason): string;
  public function history(int $locationId, string $start, string $end): array;   // last and cancelled payouts
}
```

- **`PayoutPorts`** (interface): `now`, `today`, `actorId`, `schemaReady`, `lock(callable, $busy)`.
- **`Data/PayoutStore`** (interface) and **`Data/WordPressPayoutStore`**: the only SQL for payouts, lines and advances, and for the days, sheets, moves and changes that a payout needs. **Every read answers `null` when it failed, never an empty list.**
- **Wiring:** `Services::dailyPayouts()` and `Services::completeDailyRead()`, a `CompleteRead` whose "always there" list is a new `SchemaCheck::DAILY` (the ten tables). Ports in `includes/trait-services.php`, as `closed_month_ports()`.
- The texts of `connection_lost_audit()` and `table_gone_audit()` name daily workers as well.

### Changed in the trait

| Function | Change |
|---|---|
| `dw_payout`, `dw_unpaid_periods`, `dw_outstanding`, `dw_paid_for` | One-line calls to the service or store, same names (tests call them) |
| `dw_mark_paid` | Photo **before** the lock, then `pay()`. File deleted unless `uncertain()`. `dw_mark_paid_locked` and `dw_add_advance`'s insert move out. |
| `dw_save_sheet`, `dw_self_record`, `dw_request_change`, `dw_add_advance`, `dw_worker_delete` | Under `dw_money`. Position and photo before the lock, and the "paid / sheet / recorded" checks again inside. |
| `dw_decide_change_locked`, `dw_admin_set_day_locked`, `dw_move_to` | `WholeSave::run()` or `one()`, `$on` and `$kept` as in `docs/tasks/money-atomic.md` §3 |
| `dw_save_worker`, `dw_quick_add`, `dw_admin_worker_save` | `RateRules`; worker, move and rate audit line in one save |
| `dw_worker_delete` | `owed` when there are unpaid days worth money or an advance left (R51) **[Q11b]** |
| `dw_settings_save` | Sites, foremen and the option in one save, as `payroll_rules_write()` |
| `dw_site` | Its `static $cache` becomes a property, so the lab can start cold |
| New: `dw_payout_cancel`, `dw_payout_photo` | Actions `ews_dw_payout_cancel`, `ews_dw_payout_photo` |

**Stays in the trait:** screens, permissions, workers, national IDs, files, self sign-in, sheets, moves, settings, reports, API handlers. They move with later releases.

**Other files**
- `employee-schedule-manager.php`: two actions, version.
- `includes/trait-frontend.php:228`: notice keys `dw_cancel_done` and `dw_photo_saved` (both already fit `OnceKeys::PATTERN`). Add them to the lists at DW:538 and `dw_notice()`.
- `templates/app/dw-payout.php`, `templates/app/dw-day.php` (maximum hint), `templates/admin/daily-workers.php`.
- `assets/js/daily-workers.js`, and the app and admin daily-workers stylesheets with their RTL files.
- `src/DailyWorkers/PayoutPdf.php`: a warning block and a cancelled line.
- `src/Settings/DailyWorkerSettings.php`, `src/Settings/Options.php`, `src/Support/SchemaCheck.php`, `includes/trait-schema.php`.
- `docs/api/openapi.yaml` (description and new fields), translations, `CHANGELOG.md`.
- `docs/architecture/modules.json`: a `layered` slice "payouts". `tests/check_layers.py` does not see `$this->dw_t('…')` today, so teach it that form and record what is left in the trait as its first baseline.

**New error codes:** `ask`, `changed`, `unread`, `cancelled`, `cancel_reason`, `handed`, `overlap`, `rate_max`, `hourly_max`, `owed`.

## 7. Always on, or a setting

| Always on inside the feature | A setting |
|---|---|
| The question and the seal | Rest days |
| Cancelling, with its permission | Maximum per trade (empty = none) |
| Whole saves, complete reads, the lock | |
| R39 periods, deletion refused while money is owed | |
| Rates in the Audit Log | |

**Feature off:** no page, no action and no extra query. Only the columns are added by the update. Nothing here can be switched off separately, because each part protects money.

## 8. Edge cases, locks, permissions, privacy

**Lock order:** photo and position, then `dw_money` (waits 10 seconds, then `busy`), then the reads, then the transaction. No other named lock is taken inside. Tables are made before the lock, never inside the transaction.

| Case | Result |
|---|---|
| Sign In while the day is being paid | One waits. Either the day is in the payout, or the worker reads "paid". |
| 300 workers signing in at 07:00 | One lock, a few milliseconds each **[D]**. Measure it in the lab. |
| A change asked or approved while paying | The seal differs: `changed` |
| Cancel and approve a change at once | One after the other. The approval works if the cancel was first. |
| Two people cancel | The second reads `cancelled` |
| Cancel while another site pays the same worker | One after the other. The advance is taken once. |
| Worker moved between sites | Each site pays its own days. The first payout takes the advance, including "handed over" money. The total is right, but one site's net is lower. |
| Everybody absent in the period | `nothing`, as today |
| Old day left behind in a paid period (1.3) | The paid page says "1 day was recorded after this payout. Cancel it and pay again to include it." |
| Somebody paid in a cancelled period marked "Do not rehire" | Their days are open and are paid. They are not listed as missing. |
| Paid on the wrong site | Cancel, answer "Nobody", pay the right site |
| A wrong "Everybody got the money" | Advances cannot be deleted today, so the next payouts would be short. The dialog repeats the total before the button. |
| COMMIT answer lost | `$kept` looks for the payout id with its photo key, or the cancelled mark with who and when |
| MySQL 5.6, HyperDB, SQLite | As in `docs/tasks/money-atomic.md` §8 and §12. An upgraded SQLite site keeps the old key, so a cancelled period cannot be paid again there. |

**Permissions:** each action checks the site again under the lock. The cancel form takes only the payout's id, and its site is read from the payout.

**Privacy:** rates become readable for whoever has "View Audit Log". No national ID, no payout amount, and no photo link in the log. The reason is free text: the dialog says it is kept in the Audit Log.

## 9. Tests

**Unit**
- `PayPeriods`: daily to weekly and back, a changed week start, one paid day in the middle, a cancelled one between two paid.
- `AdvanceRules`: today's figure with no later payout, 3.4, partly taken, never below zero.
- `PayoutCheck`: each row of 2.1 and each "never listed"; the seal changes with a line, a name or a date, and not with the order.
- `SiteRoster`, `RateRules`, settings.
- `WholeSaveUseTest`: add the trait and `src/DailyWorkers/*`.

**`tests/e2e_daily_workers.py`** and a new `tests/e2e_daily_payouts.py`:
- The two "done when" cases: a missing day and a waiting change are not locked without a yes, each alone and together. A cancelled payout opens its days and gives its advances back, with the reason in the Audit Log.
- `changed` after an approval between opening and locking; an old page with no seal.
- Self sign-in site on the last day: nobody, some, all.
- HR marks one worker of a missing day.
- Cancel: foreman and cashier refused, forged site, no reason, twice, everybody / nobody / some, pay again, cancel that too, an earlier one with a later one standing.
- The API refused with `confirm_needed`, then accepted.
- R39 with daily to weekly. PDF before paying, paid after a raise, and cancelled.
- Rates: quick add above and at the maximum, manager with and without the box, an old worker above it, API, hourly rate, each Audit Log line.
- Deleting a worker who is owed days, owed an advance, or owes nothing.
- **An existing test changes:** "paid: recorded" pays site A while Ramadan Awad, added after the sheet, has no mark. It now needs the yes **[Q3]**. Its Audit Log checks should look at payout and advance lines only, as rates are written now.

**Fault lab:** `tests/daily_workers_atomic_lab.php` with `tests/e2e_daily_workers_atomic.py`, on `tests/atomic_lab.php`, in both CI jobs that run the other labs. Scenarios of `docs/tasks/money-atomic.md` §5, plus cancel (each answer) and replace photo. Rules asked after every try:
- a paid day points at a payout that is not cancelled, and a cancelled one has no days;
- each line equals its days, and each payout equals its lines;
- for every worker, advances taken by valid payouts are never more than the advances given;
- "handed over" advances exist exactly when their payout is cancelled;
- a rate never differs from the last Audit Log line about it.

**Two at once:** Sign In with payout, cancel with approve, two cancels, delete with payout.

**Browser:** the box enables the button; the "Some of them" list; the maximum hint follows the trade; Arabic and English at 390 px; dark mode.

**Golden:** `release`, and `hooks_added` with the two new admin-post actions. Pages and action traces should stay empty, as the feature is off there **[D]**.

**Rerun:** schema, private_files, features (all), settings_overview, notification_links, api_foundation, self_approval, money_atomic, check_layers, check_modules, check_openapi, check_translations, check_file_exports.

## 10. Risks

1. **People tick yes without reading.** The list names the days, rest days do not ask, and the Audit Log keeps what was accepted.
2. **The wrong answer about the cash** pays twice or too little. Nothing is chosen beforehand, and the example's figures are shown live.
3. **A query that forgets cancelled payouts.** All SQL on payouts and lines goes through the store, and the lab checks the sums.
4. **One lock for all sites** now includes Sign In. Photo and position stay outside it.
5. **Size:** a big release. If it must be split, first whole saves, R39, R38 and R51; then the maximum rate.
6. **Later issues (#133):** three choices are fixed here:
   - a cancelled payout stays in the same table, marked by `cancel_slot`;
   - "handed over" money is an advance;
   - any new write to a day, advance or payout takes `dw_money` and goes through the store.

   Correcting an advance, paying one worker alone, or keeping rates with dates are not made harder **[D]**.

## 11. Questions for the owner (answered: the recommended one, each time)

1. **A day is missing, or a change is waiting. Who may still lock the payout?**
   (a) Whoever pays (cashier, foreman or manager), with their name kept.
   (b) Only a manager.
   *(b) is safer, but the workers' cash day can stop until a manager is reached. Recommend (a): a manager can now cancel, and the record shows who said yes.*

2. **Which days are rest days at the sites?** On those, a missing sheet is a grey note, not a question.
   (a) A new setting that starts with Friday.
   (b) A new setting that starts empty: every weekly site asks about Friday until HR fills it in.
   (c) The office's days off.
   *With (c), a Saturday that the site worked and the office did not could be missed. Recommend (a).*

3. **The day was saved, but one worker of the site has no mark at all. Ask about that too?**
   (a) Yes, with the names. (b) No, only whole missing days.
   *With (b) that worker loses the day quietly. Recommend (a).*

4. **A change was waiting and the payout was locked with a yes. What happens to it?**
   (a) It keeps waiting and can be approved only after the payout is cancelled; it can be rejected at any time.
   (b) It is closed by itself, and the foreman is told.
   *With (b) the foreman must ask again after a cancel. Recommend (a).*

5. **When a payout is cancelled, the cash may already be with the workers. What should the program do?**
   (a) Ask: everybody, nobody, or some of them got it. What they got comes off the new sheet.
   (b) Ask only everybody or nobody.
   (c) Do not ask: the new sheet shows the full amount, and the cashier works out the difference.
   *(c) risks paying twice. Recommend (a).*

6. **Until when can a payout be cancelled?**
   (a) Any time. (b) Within 30 days. (c) Only the site's last payout.
   *The sums stay right in all three. Recommend (a): mistakes are often found late, and the reason is kept.*

7. **May a manager cancel a payout they recorded themselves?**
   (a) Yes, and the Audit Log says it was their own. (b) No, another manager or an administrator.
   *(b) blocks companies with one manager. Recommend (a).*

8. **Only the photo is wrong, the payout is right.**
   (a) A manager replaces the photo; the old one is kept. (b) No replacing: cancel and pay again.
   *Recommend (a): cancelling for a photo is heavy and raises the cash question for nothing.*

9. **Who may give a rate above the maximum?**
   (a) A manager in wp-admin, after a clear yes. (b) Nobody: raise the maximum first. (c) Only an administrator.
   *With (b) the maximum rises for everybody because of one skilled worker. Recommend (a). A foreman never can.*

10. **A worker with no trade, or a trade with no maximum.**
    (a) One general maximum for "any other trade", which may be left empty.
    (b) No limit for them.
    *With (b) a foreman avoids the limit by choosing another trade. Recommend (a).*

11. **Two smaller ones**
    - **11a. Extra hours have a price of their own. Limit it too when a foreman adds a worker?** (a) Yes: a foreman cannot go above the company's hourly rate. (b) No. *With (b) the daily maximum can be avoided through the hours. Recommend (a).*
    - **11b. Deleting a worker who is still owed money, or has an advance left.** (a) Refused: pay first, or mark "Do not rehire". (b) Allowed after a yes and a reason; the days and the debt disappear. *Recommend (a).*

**Said, not asked:** a weekly payout can still be locked only on its last day or later. Paying on Thursday for a week that ends on Friday is refused, as today.

## 12. What the mockup must show

Made: `docs/mockups/daily-worker-payouts/index.html` (one Arabic page with the main states; waiting for the owner). States 3, 11, 13, 14 and 23 are not drawn, and 19 and 22 only in part; they are still to be built and checked.

Arabic and English. App at 390 px, wp-admin at desktop width, sheet at A4. Folder `docs/mockups/daily-worker-payouts/`, built on the existing `docs/mockups/daily-workers/` pages.

**App, payout page**
1. Nothing missing: as today, with "Last payouts".
2. With the list: a day with no sheet, two people with no mark, one change waiting, a grey rest day; the box not ticked and the button off. One version for a manager (links) and one for a cashier.
3. The box ticked, photo chosen.
4. Self sign-in site on its last day: "5 of 12 have not signed in yet", with names.
5. "The figures changed since you opened the page".
6. "Could not be read": no figures and no button.
7. Paid, for a manager: "Cancel this payout" and "Replace the photo". The same for a cashier, without them.
8. The cancel dialog: reason, who got the money, the "Some of them" list, the sentence with the totals.
9. After cancelling: the period open again, the cancelled sheet with its reason, and the new lines showing "handed over with DW-2027-014".
10. Replace the photo: the dialog, and the old photo kept.
11. A period from Tuesday to Friday after a change from daily to weekly.

**App, other**
12. Quick add with the maximum under the rate, and the refusal.
13. The worker's own page: "This period is paid".
14. The notification about a cancelled payout.

**wp-admin**
15. Settings: trades with their maximum, "any other trade", rest days, and the notice "3 workers are above their maximum".
16. Edit worker above the maximum: the box.
17. Workers list with the badge and filter.
18. Changes: a waiting one whose period is paid.
19. Worker profile: payouts with "Cancelled" and links; deleting refused because money is owed.
20. Audit Log: locked with a yes, cancelled, rate set, rate changed, maximum changed.

**Printed sheet**
21. Not paid yet, with "Not in this sheet: …".
22. Paid again, with the handed-over money in the Advance column.
23. Cancelled.

## 13. As built (3.31.236)

Where the code differs from the design above, and why.

- **Reads:** `PayoutPorts::complete()` goes around the reads of a payout; a failed one answers `unread` and nothing is shown or paid.
- **Asked first, then the photo.** The question about what is missing comes before the photo is looked at, so nobody takes a photo twice.
- **Overlap:** cancelling is refused only while a *later* payout covers some of the same days. The earlier one can follow it.
- **The maximum:** a trade without its own maximum takes the general one.
- **"Handed over"** on a new sheet comes from `dw_advances.from_payout`, not from a stored note, so it follows the language of the reader.
- **`PayoutService::one()`** was added, to print a cancelled sheet by its number.
- **Names:** `SiteRoster::at()`, `RateRules::audit()` and `RateRules::rulesText()`; the API answers `confirm_needed`.
- **The insert of an ordinary advance** stays in the trait.
- **`dw_told()`** was added after the fault lab: a setting read while the connection was lost looked like its default (an hourly rate of zero, "switched off", "not yours"). What a person asks
  for now begins with the connection it was read on; when that one is lost, nothing is saved and the answer says so.
- **The settings form** reads the people of the sites with the rest of what it needs, so a lost read never empties a site of its foremen (found by the lab).
- **SQLite:** the unique key cannot be swapped there, so a cancelled period cannot be paid again on such a site.
- **The hourly rate on site** (§11 Q11a) is refused above the company's also when no maximum is set. This is the one rule about rates that works before HR fills anything in.

**The review (read only, 2027-01-01)** found nothing that pays a day twice or loses an advance. All seven findings were fixed or written down: an old payout over the days of another could not be
opened by its own first day; a long "Not in this sheet" ran off the printed page; the hourly rule above was not in the changelog; an unfinished database update was called "could not be read"; days
where everybody had signed in were called "no sheet" after the site became foreman-only; the cancel dialog offered people with nothing to hand back; wrong issue numbers in the changelog. At a site that records both ways, a day nobody
confirmed still asks (§2.1). One more came from the test of four people paying at once: one of them was told "the figures changed" where the truth was "already paid"; the figures are read again before such an answer.

Tests: `tests/unit/DailyPayoutRulesTest.php`, `DailyPayoutServiceTest.php`, `WholeSaveUseTest.php`; `tests/e2e_daily_payouts.py`, `e2e_daily_workers.py`, `e2e_daily_workers_atomic.py`
(`daily_workers_atomic_lab.php`, 20 ways of saving, a fault at every statement), `daily_payouts_browser.js`.
