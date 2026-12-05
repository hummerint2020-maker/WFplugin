# WhatsApp delivery follow-up ("WhatsApp log")

## Owner's request (2026-12-05)
- "If a notification did not go out from the program, how do I know?"
- "This needs a good design so it doesn't affect performance, and I can follow it up."

A first draft inserted a 'skipped' outbox row for every notification and listed the outbox on the Policy Center page. It was
reverted before shipping: it added a write per notification and a query on every visit.

## Design (read-only architect, 2026-12-05)

### 1. Where each "why not sent" is known, and how it is kept
- **notify() (the hot path):** unchanged. It only appends to the in-memory queue; the in-app notification id `nid` is added to the
  tuple at no SQL cost.
- **whatsapp_flush() at shutdown:** these reasons are **counted only**, never written as rows:
  - `not_linked`, `paused`, `stopped`;
  - `kind_off` (the admin), `person_off`;
  - `reconfirm`.

  They go to a daily counter keyed (day, reason, kind), written as one upsert per request, and none when everything was queued.
- **send_due() when it holds a message:** the reason (`quiet`, `limit_minute|hour|day`, `warmup`, `gw_retry`, `gw_paused`) is
  stored in a new `outbox.reason` column, inside the UPDATE that already runs.
- **While the number is not ACTIVE:** `disconnected` is worked out at read time. Rows stay queued with an empty reason; the page
  combines that with the health option.
- **expire():** sets `reason` (`disconnected`/`ttl`, or the last hold reason) inside the single UPDATE that already exists.
- **Failures:** `gw_rejected`, `gw_error`, `no_contact`, `lost` (send or reconcile) and `gw_failed`, `undeliverable` (status sync),
  each in the UPDATE that already runs.
- **Delivered and read:** already in `gw_status`.

Writes added:
- the hot path: none;
- the shutdown flush: at most one statement per request;
- the minute job: one indexed COUNT every 5 minutes (the alert) and one DELETE an hour.

**One rule for the flush and the page:** pure `Eligibility::why(contact, policy, settings, kind, now)`. The order is
`kind_off`, then `not_linked`/`paused`/`stopped`, then `reconfirm`, then `person_off`. The store's `confirmed()` becomes
`contactsOf()`: the same single query, without the state filter. Pure `Pacing::reason()` names which limit held a message.

### 2. Data model
W1 is unmerged, so these are edits to the CREATE TABLE.

**Outbox:**
- `reason VARCHAR(16) NOT NULL DEFAULT ''`;
- `nid BIGINT UNSIGNED NOT NULL DEFAULT 0`;
- the keys become `user_created(user_id,created_at)`, `created_sum(created_at,kind,status,reason,gw_status)` (covering the
  summary and the purge) and `status_created(status,created_at)`.

**New table:**
- `ews_wa_daily (day DATE, reason VARCHAR(16), category VARCHAR(30), n INT UNSIGNED)`, with `PRIMARY KEY (day,reason,category)`.
- `tally()` is `INSERT … ON DUPLICATE KEY UPDATE n=n+VALUES(n)`. On SQLite it uses the update-insert-update pattern of
  `health_upsert()`.
- The purge also deletes daily rows past the 30-day retention.

**Upgrade for sites already on 3.31.178** (the owner's test site):
- `ensureSchema(true)` runs dbDelta even when the tables exist.
- A new `ensure_whatsapp_schema` step in `upgrade_schema_locked()`. It does nothing when `ews_wa_outbox` is absent.
- `ews_schema_target` becomes 3.31.178.
- The tick self-heals through `health['schema']`.
- These tables are **not** added to `SchemaCheck::COLUMNS`: they are absent while off.
- `exists()` still checks the three original tables.
- `uninstall.php` drops `ews_wa_daily`.

**Every query, with its index:**
- **Summary** (today and 7 days, from the outbox): GROUP BY over `created_sum`, read from the index alone. At most 200 sends a day.
- **Counters:** the PK prefix range, at most about 900 rows.
- **List:** `created_at` range plus filters, `ORDER BY id DESC LIMIT 51`, keyset pagination (`before`/`after` id). There is no total
  COUNT over the table.
  - With a status filter it uses `status_created`.
  - With an employee filter it uses `user_created`.
- **Alert:** COUNT on `status_created` for one day.
- **Per-employee:** the in-app notifications use their own `user_read_date` index (LIMIT 50), matched to the outbox by `nid`.

### 3. The page
A separate admin page, **"WhatsApp log"** (`ews31-whatsapp-log`), registered only while WhatsApp is on. It loads only when it is
opened. Notification Settings and the Features card link to it, at no query cost.

**Summary cards** for today and the last 7 days, each count linking to the filtered list:
- Sent, including "in a summary".
- Delivered or read.
- Waiting: quiet hours, limits, disconnected, retry, paused, checking.
- Failed, by reason.
- Not sent: expired, plus the counted reasons by kind.

**Filters:** outcome or reason; employee; kind; date (today, 7 days, 30 days, or custom clamped to 30 days). Checked by the pure
`LogFilter`.

**Rows:** time, name, kind, outcome and the reason in words, from the pure `LogRow::describe()`. Never any message text.

**Per employee** ("Why didn't Mona get it?"):
- her contact: state, linked since, when re-confirm is due, the undeliverable count, the kinds she turned off, her number masked;
- "would she get it now", per kind, from `Eligibility`;
- her last 50 in-app notifications (7 days) with their WhatsApp outcome, showing the kind and time only, never their title or text.

**CSV:** time, name, kind, outcome and reason, with no numbers. At most 5,000 rows, streamed. Audited.

**Failure alert:**
- When the failures since midnight reach `alert_failed_daily`, administrators get one in-app notification a day.
- It is never sent to WhatsApp (`'whatsapp'=>false`) and is audited.

### 4. Permissions
- Opening the page needs `ews_manage_settings`.
- Showing a full number on the per-employee page needs `manage_options` and is audited (`whatsapp_numbers_viewed`).
- The CSV needs `ews_manage_settings`, has no numbers, and is audited.

### 5. Off by default
While WhatsApp is off:
- the page is not registered and its handlers refuse;
- the links render only inside blocks that are already shown only while on;
- nothing is counted;
- the daily table is created only at switch-on;
- the schema step does nothing without the outbox;
- the admin-post hooks are registered only while on (so golden's `hooks_added` is unchanged).

### 6. Tests
**Unit** (pure classes): `Eligibility`, `Pacing::reason`, `LogRow`, `LogFilter`, the daily summary merge, and the
`alert_failed_daily` setting.

**E2E:**
- **Off:** no daily table, the page is refused, no links.
- **Counters:** each counted reason, with no outbox row.
- **Performance guard:** five notifications make at most one statement on the daily table.
- **Index guard:** EXPLAIN shows a named key for every query.
- **Holds:** quiet hours, the day limit, disconnected and then expired.
- **Failures:** 400, 5×500, FAILED, UNDELIVERABLE; delivered and read.
- **Page:** the cards match the rows; the filters; keyset pagination over 60 rows.
- **Per employee:** the would-she matrix; matching by `nid`; no title or text on the page or in the CSV; the masked number, and
  showing it audited.
- **CSV:** the nonce, its columns, the audit.
- **Alert:** once a day per admin, never in the outbox.
- **Retention.**
- **Upgrade** from the 3.31.178 tables.

### 7. Release
The architect recommends adding it to W1 (PR #77, unmerged): the outbox schema can still change for free, and the flush is being
refactored anyway. Owner decides (Q-L7).

### 8. Mockups
In docs/mockups/whatsapp/:
- `log`, `log-failed`, `log-person`, `log-empty`, `alert`;
- `notification-settings` and `features-on` updated with the link.

### 9. Open questions for the owner
- **Q-L1:** where it lives;
- **Q-L2:** whether to count people who are not linked;
- **Q-L3:** the alert threshold and who gets it;
- **Q-L4:** who opens the log;
- **Q-L5:** the CSV;
- **Q-L6:** confirm the per-employee view shows the kind and time only;
- **Q-L7:** inside W1 or as W1.1;
- **Q-L8:** the delivered/read tracking window (2 h or 24 h);
- **Q-L9:** whether the log is kept while WhatsApp is switched off.

## Owner's answers (cards, 2026-12-05) — binding
- **Q-L7 Release:** inside W1 (PR #77).
- **Q-L1 / Q-L4 Where and who:**
  - a separate "WhatsApp log" page for settings managers (`ews_manage_settings`);
  - full numbers for site administrators only, and each showing is audited.
- **Q-L3 Alert:**
  - when 5 messages fail in a day (a setting), one in-app notification a day to site administrators;
  - never on WhatsApp.
- **Q-L2 Not linked:** counted as one number per day and kind.
- **Q-L5 CSV:** yes. Site administrators get it **with the numbers**; settings managers get it without them. Each export is audited.
- **Q-L6 Per employee:** shows the kind, the time **and the notification's title**, never its text.
- **Q-L8 Delivered/read:** tracked for 24 hours after sending.
- **Q-L9 After switching off:**
  - the log and the counters are still deleted after 30 days;
  - the cleanup runs daily even while WhatsApp is off, but only on a site that once had the tables (`ews_whatsapp_tables`), through an
    existing daily job, so no new cron is added.

## Where the code differs from the design
- **Upgrade path:** the schema is brought up by the minute job (`health['schema'] < 2` runs `ensureSchema(true)` once), not by a step in
  `upgrade_schema_locked()`. The minute job runs on any site where WhatsApp is on, and the tables exist only there.
- **Per-employee notifications:** they come through the notifications module's own `notification_inbox()->rows()` (its 50 latest),
  filtered to 7 days, so the WhatsApp module runs no SQL on the notifications table.
- **The CSV hook:** registered only while WhatsApp is on. Golden's hook list reads the source statically, so it still names the hook.

## Review of the log (Opus, read-only) and what was done

Fixed:
1. e2e: the counted reason is shown without its full stop; the check no longer expects it.
2. e2e: the "failed only" check reads the list, not the cards drawn above it.
3. e2e: the reset also drops `ews_wa_daily`.
4. The per-person view reads the person's notifications of the last 7 days, newest first (`Inbox::since`), not the inbox's unread-first 50. No new index: `user_read_date` narrows to one person, whose rows are short-lived.
5. The per-person view takes the kind from the outbox row (`category`). The notification's `type` is only its style. A notification with no outbox row gets no guessed reason; the page says the possible causes.
6. The cards now count every kind of message, like the list and the daily alert.
7. While WhatsApp is off, the daily cleanup drops queued messages past their time (reason `wa_off`) and marks sends that never finished as unknown, so the retention purge removes them.
8. CSV: the counted reasons stay within the chosen period (`dailySums(..., $toDay)`), one line per reason and kind.
9. CSV: the formula guard leaves only plain numbers as they are; anything starting with `= + - @`, tab or CR gets a leading quote.
10. Names in the list and the employee dropdown take two reads (`people_names_by_user` and `get_users`), not two per person. The dropdown is built only on the list view.
11. Status sync follows the newest 500 sent messages (it used to take the oldest).
12. The number's state (disconnected, or paused after a refusal) overrides an older hold, both in the log's view and in the reason a row is expired with.
13. The schema step also runs before the queue of a request and before the send event. The first test builds' `user_sent` and `created_at` keys are dropped.
14. The daily alert is decided under a lock, so two ticks cannot both send it.
15. e2e upgrade path: the test drops `created_sum` together with `reason`, so dbDelta rebuilds it.

Low findings: `whatsapp_forget` now expires with `no_contact`, and the unused `totalPages` line is gone. Not changed: the purge of the daily counters compares a UTC date to the local day, so counters stay 29 to 31 days. That is harmless.
