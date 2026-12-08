# W2 design: approving leave requests by replying on WhatsApp (release 3.31.179)

Written by the read-only architect (Opus), as the CLAUDE.md working method asks. The owner's answers to §9 are added at the end once given.

---

## 0. Basis and scope

**Binding owner decisions this design follows** (`docs/tasks/whatsapp.md`):
- **Q1:** W0 first. Done in 3.31.177:
  - `leave_decide()` at `includes/trait-leave.php:534`
  - `leave_cancel_decide()` at `:731`
  - `leave_transaction_result()` at `:187`
- **Q3/Q4:** only the level's approver, or their substitute, decides from WhatsApp. Administrator-only levels and the manager away stay in the app.
- **Q6:** the prompt shows the requester's name, the kind, the dates/days and the leave type.
- **Q10:** leave of at most 3 days, 20 decisions a day per approver, code valid 24 h, approve and reject both allowed. All four are settings.
- **Q14:** quiet hours 22:00–07:00 hold notifications. "Approval prompts go at any time."
- **§13.9:** one release per approval type, each with its own switch, off by default.

**What W1 (3.31.178) gives us, and the gaps that matter for W2:**
- **Polling.** `whatsapp_tick` (`trait-whatsapp.php:231`) polls under the `wa_poll` lock (`:308-338`). Each received message is claimed once through the unique key `inbound.dedup_key` (`claimInbound`, `WordPressWhatsAppStore.php:338`).
- **Matching the sender.** `whatsapp_handle_inbound` (`:344-378`) matches the sender by `number_hash` and handles START, STOP and HELP. Any other text is `other` and gets no answer.
- **Outbox.** Kinds are notify, confirm, reply, final and test. `send_due` (`:409-478`) applies quiet hours (`:427`), `Pacing::decide` (`Pacing.php:26`) and the summary merge, which only picks `kind='notify'` (`:449-453`).
- **Hook into notify().** `notify()` calls `whatsapp_queue_notify($uid,$cat,$link,$message,$nid)` (`trait-notifications.php:163`). It passes **no entity or entity_id**.
- **No contact version.** `ews_wa_contacts` has no `version` column, which the original §1 assumed. A number change sets the contact to `pending` with a new hash (`whatsapp_number_save`, `:688-713`). Turning it off clears the hash (`whatsapp_forget`, `:758-766`).
- **Code lockout.** `Codes` uses 6 characters from a 31-letter alphabet. Five wrong tries in an hour, counted as inbound `kind='bad'`, lock the number (`:360`).
- **Late messages.** `PollWindow::late` (more than 2 h) suppresses replies (`whatsapp_reply`, `:381-391`).
- **Audit.** `audit()` (`trait-core.php:242`) has no channel suffix.

**Scope.** Recommended: leave requests (`entity_type='leave'` in workflow `vacation`) only. Leave cancellations are open question **OQ1**. The data model and code paths below are written so that cancellations are one more entity type behind their own switch.

---

## 1. The prompt: when, to whom, what

### 1.1 Who gets a prompt (`ApprovalEligibility::why()`, a new pure class)
A pending engine level gets a prompt only when **all** of these hold:
1. The approvals switch is on and `leave` is ticked (see §4).
2. The step:
   - is `PENDING`;
   - its request is `WAITING%`;
   - its workflow is `vacation` and its `entity_type` is `leave`;
   - `rerouted=0` and `approver_wp_user_id>0`. This excludes administrator-only levels (Q4).
3. The prompt goes to `approver_wp_user_id` only. That is the normal approver, or the substitute when `for_employee_id` is set ("A for B"). The manager away (`managerMayDecide`, `SubstituteService.php:74`) is **never** prompted (Q3).
4. The approver is not the requester. With the self rule `allow`, the engine would let them decide their own leave; this design keeps that in the app (**OQ7**).
5. `requested_days <= max_days` (default 3).
6. The approver's contact:
   - is `confirmed`;
   - does not need re-confirming (`Eligibility::why` rules: not paused, stopped or reconfirm);
   - has **opted in to approvals** (`contacts.approve=1`).
7. The approver's account is usable. The rule is the same as `api_account_gate` (`trait-api-auth.php:230`): an active employee (`people_employee_by_user`), or no linked employee at all (`people_user_is_linked` false) and an EWS administrator. An archived approver is refused.
8. There is no token yet for (step_id, approver). A level whose approver changes (escalation or a substitute starting) is a new pair, so the new approver gets their own prompt.
9. The approver has had fewer than `daily` prompts today. Over the cap, no prompt is sent and the W1 neutral notification goes as today.

### 1.2 When prompts are issued
Two triggers. Both run the same `whatsapp_approval_scan(?array $uids)`.

**(a) At the end of the request that opened or moved the level: `whatsapp_flush()` (shutdown).**
- Every path that creates or moves a leave level also calls `notify()` for the new approver. Today's calls:

  | Path | Where | Category |
  |---|---|---|
  | New request | `leave_notify_pending_approvers`, `trait-leave.php:405` | `vacation` |
  | Next level after a decision | `leave_decide`, `:579-582` | `vacation` |
  | Next level after a Hub decision | `leave_admin_decide`, `:853/856` | `vacation` |
  | Escalation | `approval_tell_moved_up`, `trait-approval-deadlines.php:33` | `system`, entity `approval`, entity_id = request id |
  | Substitute start | `substitute_tell_started`, `trait-substitutes.php:127` | `system`, entity `approval` |
  | Engine reminder | `approval_tell_reminded` | `system` |

- In the flush, for the recipients in the batch whose contact row (already loaded by `contactsOf`) has `approve=1`, run the scan for those users only, before the notify rows are queued. No extra query happens unless someone opted in.
- This also covers decisions made from WhatsApp itself. They run in the tick, `notify()` queues, and the cron request's shutdown flushes.

**(b) A safety-net scan in `whatsapp_tick` every 5 minutes** (`health['scanned_at']`, the same pattern as `synced_at`):
- It runs for all opted-in approvers.
- It catches levels whose `notify()` did not name the approver: org moves (`approval_reassign_supervisor`), substitutes when the notify went in bulk, a flush that failed, and a contact that opted in after the level opened.
- The same scan voids open tokens whose step is no longer PENDING for that user (`state='void'`, reason `moved` or `decided`). This keeps the log honest.

**Duplicate suppression (owner question OQ12).** When the flush issued (or finds an open) prompt for user U on leave E, it drops U's notify rows in this batch that concern the same request:
- category `vacation`, `leave` or `system`;
- and entity_id E, or entity `approval` with id = the approval request.

They are counted in the daily tally as reason `as_prompt`. The prompt's outbox row takes that notification's `nid`, so the log's person view shows "Sent as an approval message". This needs `whatsapp_queue_notify()` to receive `$entity` and `$entity_id`. That is a one-line change in `notify()` (`trait-notifications.php:163`), still guarded by `whatsapp_on()`.

### 1.3 Message text (`MessageText::prompt()`, pure, at most 500 characters, in the recipient's locale)
```
Workforce One · Leave approval: Sara Ali asks for Annual leave · 3 days · 12–14 Dec (level 1 of 2, for Mona).
Reply 1 K7Q2MX to approve, or 2 K7Q2MX and the reason to reject. Valid until tomorrow 10:30. Open: https://…/?ews_view=approvals
```
- Uses `switch_to_locale(get_user_locale($uid))`. There are 2–3 wording variants (`MessageText::variant`, §13.6 no identical bulk text).
- Always includes: the requester's full name, "Leave approval", the leave type (Q6), the days, the date range (`leave_day_range`), and "level i of n" when n>1.
- "for {manager}" appears when `for_employee_id` is set.
- The expiry is local time. The link is the My approvals view (or the Leave view while My approvals is off), only when `include_link` is on.
- **Never included:** the leave reason, balance, files, other people away, the office-minimum warning (**OQ11**), numbers, ids.
- The Free-plan watermark is added by the gateway. `MessageText::MAX` already leaves room for it.

### 1.4 The code
- 6 characters from `Codes::ALPHABET` (no 0/O/1/I/L), from `Codes::make(random_bytes(6))`.
- Stored only as `HMAC(secret('hash'), 'approve|'.$uid.'|'.$code)`. The domain is separate from the START hash (`Codes::hash` uses `'code|'`), so a START code can never be an approval code.
- Unique per approver among their tokens: `UNIQUE(user_id, code_hash)`; on a collision, generate again (at most 3 tries).
- The plaintext exists only in the outbox `body` until it is sent. W1 clears `body` on `sent` (`:464`) and purges texts after a day.

### 1.5 How prompts fit the W1 outbox
- **New outbox kind `approval`** (it fits `VARCHAR(10)`), category `leave_approval`, with a new column `token_id`.
- **Quiet hours:** prompts are not held (owner Q14). `send_due` treats `approval` as not quiet, alongside `$reply` and `$timely` (`:427`). To confirm: **OQ5**.
- **Summaries:** never merged into one, and never merging others in. W1's merge already selects only `kind='notify'` (`:451`), so it is safe as is.
- **Limits:** handled like the TIMELY reminders (`Pacing::decide(..., $timely)`):
  - the site per-minute limit and the person per-hour limit apply (LATER);
  - the person and site daily limits do not, and prompts are not counted in them (`sentCounts`, `WordPressWhatsAppStore.php:282-292`: add `kind='approval'` to the exclusion);
  - prompts have their own cap per approver per day (§1.1 item 9).
  - The owner decides in **OQ4**.
- **Expiry:** the outbox row expires 30 minutes before its token.
- **Before sending:** `send_due` re-checks that the token is still `open` and its step is still pending for that user. Otherwise the row becomes `expired` with reason `decided`, a new log reason. This is one query per approval row, and only for approval rows.
- **Disconnected number:** the prompt waits like the others and expires with its token.
- **Reminders:** no re-send (**OQ6**).

---

## 2. Handling replies in the polling loop

### 2.1 Grammar (`ReplyParser`, extended)
The whole message is one command, as today. Commands are matched after trimming and collapsing whitespace, with Arabic-Indic digits mapped to ASCII:

| Kind | Accepted |
|---|---|
| `APPROVE` | `^(1\|approve\|ok\|yes\|موافق\|موافقة\|نعم)\s+CODE$` |
| `REJECT` | `^(2\|reject\|no\|رفض\|لا)\s+CODE(?:\s+(.{1,500}))?$` (the reason is the rest of the message, trimmed and run through `sanitize_textarea_field`) |
| `START`, `STOP`, `HELP`, `ECHO` | unchanged. The echo guard (`'UnlimitedMessaging.app'`, `'Workforce One ·'`) is checked first, so a pasted prompt is never a command. |
| `HINT` (new) | a bare `1`, `2`, `approve`, `reject`, `موافق` or `رفض` with no code |

- `CODE` goes through `Codes::clean`.
- The parser returns `[kind, code, reason]`.
- **While W2 is off,** `whatsapp_handle_inbound` maps APPROVE, REJECT and HINT back to `other`: the inbound `kind` and the absence of a reply are identical to W1.

### 2.2 Pipeline: `whatsapp_handle_inbound` → `whatsapp_command($c,$kind,$code,$reason,$at,$now,$key)`
1. **Contact.** It is the `contactByHash` row (W1 `:353`). It must be `state='confirmed'` and must not need re-confirming. Otherwise the reply is "Confirm your number again in the app" (rate-limited) and the inbound kind is `refused`.
2. **Lockout.** `inboundCount($hash,'bad',now-1h) >= Codes::BAD_PER_HOUR (5)` → `locked`, no reply. START and approval codes share this counter. The first lock in an hour writes the audit row `whatsapp_locked`.
3. **Token lookup**, scoped to the sender: `tokenByCode($uid, HMAC(code))`, in any state.
   - Not found → inbound `bad`, reply "This code is not recognised or has expired." (once an hour per contact).
   - Found but not `open` → reply by its state: used means "already decided"; void or expired means "no longer valid".
4. **Binding.** All must hold, else void and reply:
   - `token.number_hash === contact.number_hash` (this stands in for the missing contact version);
   - `token.expires_at > min($at ?: $now, $now)`: a command sent before expiry and read late within `catchup_hours` is honoured (**OQ9**);
   - the switch for `token.entity_type` is still on;
   - `contact.approve=1`;
   - the account rule from §1.1.7.
5. **Level guard before claiming.** `approval_current_step(token.approval_request_id)` must have:
   - `id === token.step_id`;
   - `approver_wp_user_id === token.user_id`;
   - `rerouted == 0`.

   This is the **explicit** Q3 guard. Without it, `mayDecide` (`ApprovalEngine.php:303`) would let the manager away decide with an old token after a substitute took the level. Failing the check → void `moved`, reply "This request moved to another level or person; nothing was changed."
6. **Daily cap.** `tokensUsedSince($uid, local midnight)` with a decision outcome must be below `daily` (20). Otherwise: reply "You reached today's limit for WhatsApp decisions. Decide it in the app: link", and the token stays `open`.
7. **Claim.** `UPDATE tokens SET state='claimed', claimed_at=now WHERE id=? AND state='open'`. Exactly one winner. A loser (two ticks at once, or the same command in two messages) answers "Already handled".
8. **Decide as the approver:** `whatsapp_decide_one($token,$decision,$reason)`:
   ```php
   $prev=get_current_user_id();
   wp_set_current_user($uid); $this->whatsapp_reset_request_state($uid);
   $this->audit_channel=' · from WhatsApp';
   try {
     $r = $token->entity_type==='leave'
        ? $this->leave_decide((int)$token->entity_id,$decision,$reason,(int)$token->step_id)
        : $this->leave_cancel_decide((int)$token->entity_id,$decision,$reason,(int)$token->step_id,$token->round_id?:null);
   } finally { $this->audit_channel=''; wp_set_current_user($prev); $this->whatsapp_reset_request_state($uid); }
   ```
   - `whatsapp_reset_request_state` clears:
     - `self::$ews_current_employee_cache[$uid]` (`trait-core.php:8`);
     - `$this->my_approvals_memo` (`trait-my-approvals.php:23`);
     - `$this->leave_cancel_outcome` and `$this->leave_return_applied` (`trait-leave.php`).
   - **No capability is added:** the engine path only needs the user to be the approver.
   - The posted step = `token.step_id`, so `approval_level_moved` and LevelGuard (`approval_act` `$expected_step`) apply exactly as on My approvals.
   - With no workflow, the legacy path fails with `moved`, because a posted non-zero step has no open level (`leave_decide`, `:543`). WhatsApp can therefore never decide the legacy `ews_manage_settings` path.
   - `$reason` is passed as the note. If the workflow requires a reason (`approval_reject_note_required`, `trait-approvals.php:178`; off for `vacation` by default), the engine returns `approval_note_required` and the code becomes `note`.
9. **Map the result** with `DecisionReply::map(code, outcome)`, a new pure class:

| `leave_decide` result | Token | Reply |
|---|---|---|
| `done` + `APPROVED` | used / approved | "Done: Sara's leave (12–14 Dec) is approved." |
| `done` + `WAITING…` | used / advanced | "Approved. It moved to the next level." |
| `rejected`, or `done` + `REJECTED` | used / rejected | "Done: rejected. Sara is told." |
| `done` + `''` (no longer waiting: decided elsewhere, or withdrawn) | void / decided | "This request is no longer waiting for a decision." |
| `moved` | void / moved | "This request moved to another level; nothing was changed." |
| `access`, `self`, `employee` | void / access | "You can no longer decide this one here. Open the app: link" |
| `note` | back to `open` | "Send 2 K7Q2MX and the reason in one message." |
| `balance`, `save`, `approval`, `invalid` | back to `open` (`save`) or void (others) | "Not saved. Open the app to see why: link" |

   The same table for `leave_cancel_decide` covers `decided` and `die_*`.
10. **Write-ups.** The reply is queued with `kind='reply'` and category `leave_approval`. It is **sent even when the command was read late**: pass `$late=false`, because it answers the person's own action. Then:
    - audit `whatsapp_decision`: entity `approval_request`/id, details `"leave #E · step S · approve|reject → outcome · token #T"`, never the number or the code;
    - refusals are logged as `whatsapp_refused` with a code only;
    - in-app tamper alarm to the approver: `notify(uid,'system',…,['push'=>false,'whatsapp'=>false])` (**OQ10**).
11. **A crashed run.** A `claimed` token older than 10 minutes becomes `void` (`crashed`) in cleanup. The engine's step state is the truth, and the next reply says "no longer waiting" or "moved".

### 2.3 Idempotency and concurrency
- **The same inbound message polled twice:** `claimInbound` unique key (W1).
- **Two ticks at once:** the `wa_poll` lock, plus the inbound claim, plus the token claim, plus the engine's conditional `decideStep` (`ApprovalEngine.php:342`, LevelGuard → `moved`).
- **The app and WhatsApp at the same moment:** the same engine guard decides. The loser gets `moved` or "no longer waiting". **First decision wins** (**OQ8**).
- **Transactions:** the cores open their own (`leave_transaction_result`). The tick holds no open transaction, and the named locks (`GET_LOCK`) are not transactions. With Leave return on, `leave_cancel_decide` takes a row lock inside its transaction, as it does today.
- **Per-run limits:** W1's 30 commands and 25 s per run. A decision is a few dozen queries.

### 2.4 HELP and HINT
- For an approver who opted in, HELP adds: "To decide a leave: reply 1 CODE to approve, 2 CODE reason to reject."
- HINT (a bare "1" or "approve") gets the same line, at most once an hour per contact (inbound kind `hint`, counted). Otherwise there is no answer, as in W1.

---

## 3. Data model and upgrade path

### 3.1 New table `{prefix}ews_wa_tokens`
Created by `WordPressWhatsAppStore::ensureTokens()`. It runs only when the approvals switch is first turned on, in `whatsapp_features_validate()`; a failure gives `wa_table`.
```
id BIGINT UNSIGNED AUTO_INCREMENT PK,
user_id BIGINT UNSIGNED NOT NULL,            -- the approver
number_hash CHAR(64) NOT NULL,               -- the contact's at issue (binding; replaces a contact version)
code_hash CHAR(64) NULL,                     -- cleared once used/void/expired
workflow_key VARCHAR(40) NOT NULL,           -- 'vacation'
entity_type VARCHAR(30) NOT NULL,            -- 'leave' | 'leave_cancellation'
entity_id BIGINT UNSIGNED NOT NULL,
approval_request_id BIGINT UNSIGNED NOT NULL,
step_id BIGINT UNSIGNED NOT NULL,
round_id BIGINT UNSIGNED NOT NULL DEFAULT 0, -- leave_round_token() at issue (cancellations)
state VARCHAR(10) NOT NULL DEFAULT 'open',   -- open|claimed|used|void|expired
outcome VARCHAR(16) NOT NULL DEFAULT '',     -- approved|rejected|advanced|decided|moved|access|crashed|off|stop…
outbox_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
expires_at DATETIME NOT NULL, created_at DATETIME NOT NULL, claimed_at DATETIME NULL, used_at DATETIME NULL,
PRIMARY KEY (id), UNIQUE KEY step_user (step_id,user_id), UNIQUE KEY user_code (user_id,code_hash),
KEY state_exp (state,expires_at), KEY user_used (user_id,used_at), KEY request (approval_request_id)
```
- `UNIQUE(step_id,user_id)` is the binding: two scans at once can never both issue. Queue the outbox row only when the `INSERT IGNORE` affected one row.
- MySQL allows several NULL `code_hash` values under the unique key.

### 3.2 Column additions
Added by the same `ensureTokens()` through `dbDelta`; W1's `ensureSchema(true)` statements gain the columns too.
- `ews_wa_contacts.approve TINYINT UNSIGNED NOT NULL DEFAULT 0` and `approve_at DATETIME NULL`.
- `ews_wa_outbox.token_id BIGINT UNSIGNED NOT NULL DEFAULT 0`.

### 3.3 Upgrade path
- A site with W1 off: nothing.
- A site with W1 on and W2 never on: nothing. `whatsapp_schema_ready` (`:258`) is **not** bumped. Tokens get their own flag `health['tokens']=1`, and `tokensReady()` is cached per request.
- Every read and write of tokens returns empty or false while the table is missing.

### 3.4 Voiding tokens
`voidTokens($uid,$reason)`, one UPDATE, is added in:
- `whatsapp_forget` (off, admin off, user deleted);
- STOP (`:370`);
- `whatsapp_number_save` (number change);
- the status sync that pauses a contact (`:540`);
- the person turning approvals off on My Profile.

Turning the approvals switch off voids every open token (`off`), so W1 later never honours an old reply.

### 3.5 Retention
In `whatsapp_cleanup` (hourly) and `whatsapp_cleanup_while_off`:
- open tokens past `expires_at` become `expired` and `code_hash` is set to NULL;
- `claimed` tokens older than 10 minutes become `void/crashed`;
- rows older than `retention_days` (30) are deleted.

### 3.6 Uninstall and options
- `uninstall.php:63`: add `'ews_wa_tokens'`. Options go with the existing `ews_%` pattern.

### 3.7 The WhatsApp log
- Approval prompts are outbox rows labelled "Leave approval" (`whatsapp_kind_label`). Decision replies are labelled "Leave approval · answer".
- `LogFilter` kinds: add `leave_approval`.
- New reasons in `whatsapp_log_reasons()`: `decided` ("Decided or moved before it could be sent") and `as_prompt` ("Sent as an approval message with a reply code").
- A new **"Reply" column** for approval rows shows the token's state and outcome (Approved, Rejected, Moved on, Expired, Not answered). It is read with one extra query by `outbox_id` per page. Mockup needed.
- The person view's "would they get it now" adds a line "Leave approvals from WhatsApp: yes / why not".
- No inbound text is ever stored.

---

## 4. Settings and switches

### 4.1 New option `ews_whatsapp_approvals`
- Grouped, `autoload=no`, page `ews31-features`, registered in `src/Settings/Options.php` next to `:155-162`.
- Parsed by a new pure class `ApprovalSettings` (`get`, `fromPost`, `stored`, `BOUNDS`):

| Key | Default | Bounds |
|---|---|---|
| `leave` (the W2 switch) | 0 | |
| `leave_cancellation` (only if OQ1 = yes) | 0 | |
| `max_days` | 3 | 0.5–30 |
| `daily` (decisions, and prompts, per approver per day) | 20 | 1–100 |
| `hours` (code life) | 24 | 1–72 |
| `reject` (allow reject) | 1 | |

- W3 and W4 add their own keys (corrections, swaps), each with its own switch.

### 4.2 When the option is read
Only when something needs it:
- in the flush, only when a loaded contact has `approve=1`;
- in the tick's 5-minute scan, only while W1 is on;
- in the features view, only while W1 is on.

### 4.3 Feature Configuration
- A sub-section "Approve leave from WhatsApp" inside the WhatsApp card (`templates/admin/features-whatsapp.php`).
- **Rendered only while WhatsApp is on**, so the golden features page is unchanged while off.
- Only `manage_options` can change it, as with W1 (`whatsapp_features_validate`, `:807`).
- Contents:
  - the switch;
  - the limits;
  - a risk line: anyone holding the approver's phone can decide within the limits; decisions are in the Audit Log;
  - how many approvers opted in;
  - a link to the log filtered to `leave_approval`.
- Validation:
  - `wa_approve_limits` for bad limits;
  - `wa_approve_needs_wa` when it is switched on while WhatsApp is off;
  - `wa_table` when `ensureTokens()` fails;
  - each new code is added to `FeatureSettings::errorMessage`;
  - audit `whatsapp_approvals_update` only when something changed.

### 4.4 My Profile (per-person opt-in)
- A toggle "Approve leave requests from WhatsApp" on the linked card (`templates/app/whatsapp-card.php`).
- Shown only when the switch is on **and** the person is or was an approver (`services()->approvalReads()->hasAnyStep($uid)`, `ApprovalReads.php:159`).
- Saved through the existing `ews_whatsapp_prefs` handler (`whatsapp_prefs_save`, `:715`) with a field `approve`, in place (AJAX), so there is no new admin-post hook.
- Default **off**: an explicit opt-in (**OQ3**).
- Turning it off voids that person's open tokens. Audit `whatsapp_approvals_optin` / `_optout`.
- A hint under it: the grammar, the limits, and "Leave of more than 3 days and requests you made yourself stay in the app."

### 4.5 Administrators also see
- Approval-prompt rows and outcomes in the WhatsApp log.
- Audit Log rows "· from WhatsApp".
- The opted-in count on the card.

### 4.6 Off must change nothing
- **W1 off:** every new path sits behind `whatsapp_on()`, which reads autoloaded options with no query (`:36-42`). `audit()` appends an empty string.
- **W1 on, W2 off:**
  - the W1 e2e suite passes unchanged;
  - the parser's new kinds map to `other`;
  - no tokens table exists;
  - flush suppression never triggers, because no contact has `approve`;
  - `sentCounts` only excludes rows of kind `approval`, and none exist.
- **Golden:** `tests/golden/expected.json` for 3.31.179 has no pages, no actions and no `hooks_added`. There are no new hooks, because the scan lives in the existing tick and flush and the toggle uses `ews_whatsapp_prefs`.

---

## 5. Files and functions

### New files
- `src/WhatsApp/ApprovalSettings.php` (pure).
- `src/WhatsApp/ApprovalEligibility.php` (pure): `why(?object $contact, array $s, array $step, array $facts, int $promptsToday, int $now): string`. Reasons: `off`, `not_linked`, `reconfirm`, `not_opted`, `admin_level`, `self`, `days`, `cap`, `account`.
- `src/WhatsApp/DecisionReply.php` (pure): maps `(code, outcome)` to `[token_state, outcome, reply_key]`.

### Changed pure classes
- `ReplyParser` (§2.1).
- `MessageText::prompt(array $facts, string $code, string $until, string $link)`.
- `Pacing`: an `approval` row behaves like `$timely`; replies remain replies.
- `LogRow` and `LogFilter`: the new reasons and kind.

### `src/WhatsApp/Data/WhatsAppStore.php` and `WordPressWhatsAppStore.php`
New methods:
- `tokensReady()`, `ensureTokens()`
- `issueToken(array): int`, which returns 0 on a duplicate
- `tokenByCode(int $uid, string $hash)`, `tokenById`, `claimToken(id, now)`, `finishToken(id, fields)`, `releaseToken(id)`
- `openTokensFor(array $uids)`, `voidTokens(int $uid, string $why)`, `voidAllTokens(string $why)`, `voidTokensNotIn(array $stepUserPairs)`
- `tokensUsedSince(int $uid, string $since)`, `promptsSince(int $uid, string $since)`
- `expireTokens(now)`, `purgeTokens(before)`
- `approvers(?array $uids)` (confirmed and `approve=1`)
- `tokenOutcomes(array $outboxIds)` (for the log)

Changed: `sentCounts` excludes `kind='approval'`; `purge` deletes tokens.

### `includes/trait-whatsapp.php`
- **New:**
  - `whatsapp_approvals()` (settings);
  - `whatsapp_approval_scan(?array $uids, array &$issued=[])`;
  - `whatsapp_prompt_text($uid,$facts,$code,$expires)`;
  - `whatsapp_command(...)`;
  - `whatsapp_decide_one($token,$decision,$reason)`;
  - `whatsapp_reset_request_state($uid)`;
  - `whatsapp_account_ok($uid)`.
- **Changed:**
  - `whatsapp_queue_notify` takes `$entity`, `$entity_id`;
  - `whatsapp_flush` runs the scan and suppression first;
  - `whatsapp_tick` adds the 5-minute scan;
  - `whatsapp_handle_inbound` routes APPROVE, REJECT and HINT;
  - `whatsapp_reply` adds the HELP line and the decision replies;
  - `whatsapp_send_due` handles approval rows (quiet, token check);
  - `whatsapp_forget`, STOP, `whatsapp_number_save` and the pause void tokens;
  - `whatsapp_prefs_save` saves `approve`;
  - `whatsapp_profile_card_html` passes the toggle;
  - `whatsapp_features_view/validate/save` handle the approvals block;
  - `whatsapp_cleanup` handles tokens.

### Other plugin files
- `includes/trait-whatsapp-log.php`: the new reasons, the kind, the Reply column, the person view line.
- `includes/trait-notifications.php:163`: pass `$entity,$entity_id` to `whatsapp_queue_notify`.
- `includes/trait-core.php:242`: `private $audit_channel='';`, and `audit()` appends it to `details` when it is non-empty. The insert is byte-identical while empty.
- `includes/trait-leave.php`: new **api** `leave_prompt_facts($entity_type,$id)`. It returns `{employee_id, name, requester_user_id, type, start, end, days, round, back_from}`, or null when the request is no longer waiting. It is a read only, built on `leave_request_row` and `leave_round_token`. No change to `leave_decide` or `leave_cancel_decide`.
- `src/Approvals/ApprovalReads.php`, `Data/ApprovalRequestStore.php` and `Data/WordPressApprovalRequestStore.php`:
  - new `waitingForUsers(string $workflowKey, array $entityTypes, array $userIds): array`;
  - one query over steps, requests and workflows: `i.status='PENDING' AND r.status LIKE 'WAITING%' AND i.rerouted=0 AND i.approver_wp_user_id IN (...)`;
  - it returns `step_id, approval_request_id, approver_wp_user_id, for_employee_id, step_order, levels` (the count of the request's non-skipped steps), `entity_type, entity_id, requester_employee_id`.
  - Unit-test fakes of `ApprovalRequestStore` must implement it.
- `templates/admin/features-whatsapp.php`, `templates/app/whatsapp-card.php`, `assets/css/app-whatsapp(.css|-rtl.css)`, `assets/js/app-whatsapp.js` (the toggle in place).
- `src/Settings/Options.php` (plus `OptionsTest`), `src/Settings/FeatureSettings.php` (error codes), `uninstall.php`.
- Version 3.31.179, CHANGELOG, translations (`.pot` and the Arabic `.po`).

### `docs/architecture/modules.json`
- `whatsapp.tables`: add `wa_tokens`.
- `whatsapp.api`: add `whatsapp_approval_scan`.
- `leave.api`: add `leave_prompt_facts`. `leave_decide` and `leave_cancel_decide` are already listed.
- `people.api`: `people_employee_by_user` and `people_user_is_linked` are already listed.
- `approvals.api`: `approval_current_step`, `approval_reject_note_required`. The scan uses `services()->approvalReads()`, as W1 uses `services()->people()`.
- `notifications`: `notify` is unchanged as api.
- `core`: `audit` is kernel or platform.
- Run `check_modules.py`: the baseline must not grow. Run `check_layers.py`: the new pure classes contain no WordPress calls.

---

## 6. Security

**What polling guarantees:**
- We call `api.unlimitedmessaging.app` ourselves, over verified TLS, with our key, with no redirects (`whatsapp_http`, `:101`).
- So every item really came from **our gateway account**.
- It does not prove the sender. `interlocutor` is the gateway's (and WhatsApp's) claim.
- Our API key cannot create IN messages (§13.3).
- An outsider who knows neither a live code nor the approver's WhatsApp cannot decide anything.

**Controls:**
1. **Number binding.** Tokens are looked up only among the sender contact's own tokens, and `token.number_hash` must equal the contact's current hash. A code leaked through the company phone's chat history, the gateway's 30-day store or a forwarded screenshot is useless from any other number.
2. **One-time, expiring, hashed codes.** 31⁶ ≈ 8.9×10⁸ possible codes. Wrong codes lock the number after 5 in an hour. Claims are atomic.
3. **Engine-equal checks.** LevelGuard on the posted step, `mayDecide`, the self rule, balance, transactions. Plus the explicit approver-equals-token-user check, which excludes the manager away and admin levels.
4. **Scope limits.** Leave only, at most 3 days, 20 a day, 24 h, opt-in per person.
5. **Number change, STOP, admin off, pause, user deleted:** tokens are voided at once, and the binding refuses them anyway.
6. **Lost or stolen phone.** Anyone holding an unlocked approver phone (or a linked WhatsApp Web session) can decide open prompts within the limits until they expire. Remedies:
   - the person turns WhatsApp or approvals off from My Profile on another device;
   - an administrator turns them off (W1 people list, `whatsapp_admin_off`, `:900`);
   - the in-app alarm (OQ10) makes it visible.
7. **The gateway operator**, or whoever controls the company's linked session or the UM account, can inject IN messages "from" an approver and reads every code. This is the residual risk accepted in §6/§13.3, bounded by the limits and visible in the Audit Log.
8. **Privacy of the message:**
   - the requester's name, the leave type (Q6: possibly "Sick leave"), dates and days go to the gateway (EU, 30 days, watermark);
   - never the reason, balance, files or ids;
   - the reject reason the approver types passes through the gateway (it is their own message) and is stored only where the app stores it, the step comment.
9. **Audit:**
   - every decision is in the module's own rows (`leave_approved` / `leave_rejected` "… by Name · from WhatsApp");
   - plus `whatsapp_decision`, `whatsapp_refused`, `whatsapp_locked`, `whatsapp_approvals_update`, `whatsapp_approvals_optin`;
   - never a number (masked to the last 2 digits where needed) and never a code.
10. **No action links.** The prompt's link only opens My approvals behind the normal login.

---

## 7. Edge cases, tests, risks

### Edge cases (expected behaviour)
- **Decided in the app first:**
  - the queued prompt becomes `expired/decided`;
  - a later reply gets "no longer waiting";
  - the 5-minute scan voids the token.
- **Escalation to the manager's manager:** same step id, new approver.
  - The old token fails the approver guard (moved).
  - The new approver is prompted: flush on `system` with entity `approval`, or the scan.
- **A substitute starts mid-way:** the manager's token is refused (Q3) and the substitute is prompted "for Mona".
- **A substitute ends:** the level returns to the manager. The substitute's token is refused and the manager is prompted.
- **Requester withdraws:** steps are CANCELLED, `leave_decide` returns `done` + `''`, and the reply is "no longer waiting".
- **Multi-level:**
  - approving level 1 replies "moved to the next level" and the next approver is prompted;
  - when the same person approves both levels, they get a second prompt with a new code.
- **Leave workflow switched off, or out of levels mode, after the prompt:** `moved` or `access`; nothing is decided.
- **Balance changed meanwhile:** `balance` → "Not saved, open the app"; the token is voided.
- **Reject reason required by the workflow and missing:** the token is kept open; the reply asks for `2 CODE reason`.
- **The same command sent twice (two message ids):** the second gets "already decided".
- **The same message id polled twice:** handled once.
- **A late read** (server cron missing; the command was sent before expiry and is read within 24 h): it is honoured, and the reply is sent. Read after 24 h: `old` (W1). The token is then expired.
- **A tick dies after the claim:** `crashed` in cleanup.
- **Approver archived:** refused. Approver without a WordPress account: not prompted.
- **Re-confirm due:** no prompts, replies refused.
- **The daily cap reached:** further prompts are not sent (the neutral line goes instead); decisions are refused with an app link.
- **Leave of more than 3 days:** no prompt; the W1 neutral line goes as today.
- **Disconnected number:** prompts wait and expire with the token. On reconnect, W1's summary carries the neutral lines only.
- **Quiet hours:** prompts go (Q14); notify rows stay held.
- **Approvals switched off:** all open tokens are voided. A reply gets "Approving from WhatsApp is off; open the app."
- **Leave cancellation with Leave return** (if OQ1 = yes): the round is checked. A new round, or a changed round, gives `moved`. A partial return is described as "back on X, N days".

### Unit tests (`tests/unit/WhatsAppTest.php` or new files)
- `ReplyParser`:
  - approve and reject in English and Arabic;
  - Arabic digits;
  - a reason with spaces and new lines, cut at 500;
  - a bare command → HINT;
  - echo first;
  - START, STOP and HELP unchanged;
  - a 6-character code with ambiguous letters refused.
- `Codes`: approval and START hashes differ.
- `MessageText::prompt`:
  - the facts present, no reason;
  - at most 500 characters;
  - the "for" and level parts;
  - Arabic and Latin joiners;
  - no link when `include_link` is off.
- `ApprovalEligibility`: every reason, in order.
- `ApprovalSettings`: defaults, bounds, `stored`.
- `DecisionReply`: every leave and cancel code, with the outcome mapping (`done`+`''` vs `done`+`APPROVED` vs `WAITING_*`).
- `Pacing`: approval rows pass quiet hours and the daily limits; minute and hour limits hold them.
- `LogRow`: `decided`.
- `OptionsTest`: the new option.
- `ApprovalReads::waitingForUsers` with the fake store.

### E2E (`tests/e2e_whatsapp_leave.py`, reusing `e2e_whatsapp_mu.php`'s fake gateway, IN mailbox and `wp cron event run`)
- **Off:**
  - W1 on, W2 off: leave created → only the neutral line;
  - no tokens table;
  - an inbound "1 ABCDEF" is recorded `other` with no reply;
  - the W1 suite rerun is green.
- **Switching on:** the errors (`wa_approve_needs_wa`, limits); the table is created; switching off voids tokens.
- **My Profile toggle:** hidden for non-approvers, saved in place.
- **Prompt content:** name, type, days, dates, code; no reason; the notify suppressed (`as_prompt` tally, `nid` on the prompt row).
- **Approve:**
  - the leave is Approved, the balance moves `pending` → `used`, schedule days become Vacation;
  - the requester is notified;
  - the audit rows carry " · from WhatsApp";
  - the reply text is right;
  - **twin comparison:** the same decision through `ews_vacation_request_respond` on a twin request gives the same rows, notifications and audit except the suffix.
- **Reject** with a reason (stored in the step comment). Reason required by the setting: asked, the token stays open, then succeeds.
- **Two levels:** "moved to the next level"; level-2 approver prompted.
- **Already decided** in the app; withdrawn; LevelGuard race (step marked APPROVED between the guard and the claim) → moved, nothing written.
- **Escalation** (`approval_deadlines_tick` with 0-hour deadlines): the old token refused, the new approver prompted.
- **Substitute A for B:** prompted "for B". The manager away with `manager_decides=1` replying with the old token is refused.
- **Not prompted:** an administrator-only level; a self level (rule `allow`); a 4-day leave; an archived approver.
- **Limits:**
  - daily cap (set to 1): the second decision refused, the prompt cap respected;
  - wrong code ×5 → lock, and the 6th is ignored even if right;
  - the right code from another linked number → `bad`;
  - expiry: `expires_at` backdated → "expired";
  - a late read honoured when sent before expiry.
- **Voiding:** number change, STOP, admin off → tokens void; the old number is ignored.
- **Concurrency:** two `wp cron event run ews_whatsapp_tick` processes at once over the same mailbox → one decision, one audit row, one reply each.
- **Gateway:**
  - a gateway 500 on the reply does not undo the decision;
  - while disconnected, the prompt waits and expires.
- **Quiet hours:** the prompt is sent (per Q14).
- **Cancellation** (only if OQ1 = yes): with and without Leave return; a stale round → moved.
- **Reruns:** `e2e_whatsapp`, `e2e_leave_requests`, `e2e_leave_return`, `e2e_my_approvals`, `e2e_level_guard`, `e2e_substitutes`, `e2e_self_approval`, `e2e_request_races`, `e2e_approvals`, `e2e_approval_engine`, `e2e_features`, `e2e_settings_overview`, `e2e_notification_links`, plus `whatsapp_browser.js` (toggle, RTL).
- **Checks:** golden `run.py` with an empty `expected.json`; phpunit, phpstan, phpcs, modules, layers, translations.

### Risks
- **Deciding without the full picture.** WhatsApp omits balance, others away, the office-minimum warning and attachments (a sick note). See OQ11.
- **Acting as another user in cron.** Restore is always in `finally`, and memos are reset. Other plugins' `set_current_user` hooks run. There is a test for a leak between two decisions in one run.
- **Duplicate suppression depends on `notify()`'s entity/id matching.** If it misses, the approver gets the neutral line as well (harmless). If it over-matches, a needed line could be lost, so it applies only to the approver who got the prompt, on the same request.
- **The ban risk grows** with prompts outside the daily limits (OQ4). The prompt cap per approver bounds it.
- **Replies depend on cron.** Without a server cron, a decision waits for a page visit; the reply says so implicitly by arriving late.
- **The watermark and an unofficial number** make prompts look like phishing to some approvers. The first prompt could carry "this is the Workforce One number you linked" (OQ13).
- **Gateway trust** (§6.7): accepted residual risk.

---

## 8. UI that needs HTML mockups before implementation
In `docs/mockups/whatsapp/`, each screen in `.en` and `.ar` (RTL):
1. **Feature Configuration:** the WhatsApp card with the "Approve leave from WhatsApp" block: off, on with limits, the error states (`wa_approve_needs_wa`, `wa_approve_limits`).
2. **My Profile, linked card:**
   - the "Approve leave requests from WhatsApp" toggle on and off, with the hint;
   - the card for a non-approver (no toggle).
3. **Phone chat screens** (the `chat.*.html` style):
   - the prompt (single level; level 1 of 2 "for Mona");
   - approved; moved to the next level; rejected; reason needed;
   - not recognised or expired; no longer waiting; moved to another level;
   - daily limit; locked (no reply shown); HELP with the approval line; HINT;
   - the "more than 3 days" neutral line;
   - (if OQ10) the in-app alarm.
4. **WhatsApp log:**
   - "Leave approval" rows with the Reply column (Approved, Moved, Expired, Not answered);
   - the new reasons;
   - the person view's approvals line.
5. **Audit Log** rows "… by Name · from WhatsApp" and `whatsapp_decision`.

---

## 9. Open questions for the owner

1. **OQ1: leave cancellations in W2 or later?**
   - Recommended: **later**, as their own release (3.31.180), per "one release per approval type".
   - Why: cancellations return money (balance, carry-over top-up), touch closed payroll months, partial returns and rounds. The prompt would need "back at work on X, N days back".
   - The W2 data model already supports them, behind their own switch.
   - Trade-off: managers decide cancellations in the app for one more release.
2. **OQ2: must a reject carry a reason?**
   - Recommended: **as in the app**. A reason only when the Leave workflow's "reason required" setting is on (off by default). The `2 CODE reason` form is always accepted.
   - Alternative: always require one from WhatsApp. Then the requester always learns why, at the cost of one more rule that differs from the app.
3. **OQ3: per-person opt-in.**
   - Recommended: **off until the approver turns it on** on My Profile. Being linked for notifications does not imply deciding by WhatsApp.
   - Trade-off: fewer approvers will use it at first.
4. **OQ4: limits for prompts.**
   - Recommended:
     - prompts are outside the daily notification limits (the person's 8 and the site's 200), like the Sign In / Out reminders;
     - the per-minute and per-hour limits still apply;
     - their own cap of **20 prompts per approver per day**, the same number as the decision cap (Q10).
   - Trade-off: more messages from the number on a busy day (ban risk) versus prompts held until tomorrow, which defeats the purpose.
   - Also confirm the 3-day, 20-a-day and 24-hour defaults still fit now that the reply delay can be minutes.
5. **OQ5: prompts during quiet hours.**
   - Your earlier answer (Q14) was that prompts go at any time, and the design follows it.
   - Confirm, or choose: hold prompts until 07:00, since the code lasts 24 h anyway, so managers are not woken at night.
   - Recommended: **hold until morning**, given a 24-hour code. Your call.
6. **OQ6: resend a reminder?**
   - Recommended: **one prompt per level per approver, no resend.** When the workflow's reminder fires, the W1 neutral "a request waits for you" line goes as today.
   - Alternative: when the reminder fires and the code is still open, send the prompt again with a new code (the old one is voided). That is better for slow approvers, but more messages.
7. **OQ7: which approvers?**
   - Recommended: **any level's named approver or their substitute**: direct manager, manager's manager, department or team manager, and the HR / Finance user when a level resolves to them.
   - Excluded: administrator-only levels and the manager away (your Q3/Q4), and **an approver deciding their own request**, even where the workflow allows it.
   - Alternative: managers only, with HR levels in the app.
8. **OQ8: the same request in My approvals and on WhatsApp.**
   - Recommended: **first decision wins.** The other side sees "no longer waiting" or "moved".
   - No WhatsApp message is sent when it was decided in the app (no unsolicited messages); a reply comes only if they answer.
   - Alternative: tell the approver on WhatsApp "decided in the app". That is one more message each time.
9. **OQ9: a reply read late** (the number is disconnected, or no server cron).
   - Recommended: **honour a command sent before the code expired** if it is read within the 24-hour catch-up, and always answer it.
   - Alternative: judge expiry by the time it is read. That is stricter, but a disconnect can then void decisions made in time.
10. **OQ10: tamper alarm.**
    - Recommended: **yes.** Every WhatsApp decision also puts an in-app notification to the approver ("You approved Sara's leave from WhatsApp"), never on WhatsApp.
    - Should the requester see that it was decided from WhatsApp? Recommended: no; the Audit Log shows it.
11. **OQ11: what else goes in the prompt beyond Q6?**
    - Recommended: one warning line when relevant: "1 file attached", "office minimum would not be met", "2 others in the department away". Wording such as "open the app to see", with no details.
    - Never the leave reason.
    - Alternative: no prompt at all when the office-minimum check fails, or when the leave type requires an attachment (app only).
    - Also confirm the leave type is shown even for sensitive types (e.g. sick leave), given your Q6 answer.
12. **OQ12: one message, not two.**
    - Recommended: when a prompt is sent, the approver does **not** also get the neutral "a request is waiting for you" line for the same request.
    - Alternative: send both. That is simpler, but doubles messages and the ban risk.
13. **OQ13: W1 realities against the earlier answers.**
    - **No buttons:** decisions need typing `1 CODE` / `2 CODE reason`.
    - **N4, swipe-reply:** the gateway does give the replied-to message id, so swiping a prompt and typing just "1" could work. Recommended: **still require the code in W2.** It protects against a stray "1" sent to the wrong prompt, and the number binding remains the main control. Revisit after use.
    - **Up to about a minute of delay**, longer without a server cron. The approver may also open the app meanwhile, which OQ8 covers.
    - **The Free-plan watermark** on every prompt may look like phishing. Recommended: the first prompt to a person adds one line, "This is the company number you linked on My Profile."
14. **OQ14: Arabic command words.**
    - Recommended: `موافق`/`نعم` and `رفض`/`لا`, plus `1`/`2`.
    - Confirm, or add the words your managers actually use.

---

## 10. Owner's answers (2026-12-06)

| # | Answer |
|---|---|
| OQ1 | **Later**, as its own release. W2 covers leave requests only. The cancellation switch and code paths are not built now. |
| OQ2 | **Same as the app.** A reason is required only when the Leave workflow's "reason required" setting is on. A reject with a reason is always accepted. |
| OQ3 | **Opt-in** on My Profile, off by default. |
| OQ4 | **Outside the daily notification limits**, like the Sign In / Out reminders, with their own cap of 20 prompts per approver per day. The per-minute and per-hour limits still apply. Defaults kept: leave up to 3 days, 20 decisions a day, code valid 24 h. |
| OQ5 | **Held by quiet hours until 07:00.** The owner changed Q14; the 24-hour code is still valid in the morning. |
| OQ6 | **No resend.** One prompt per level per approver. The workflow reminder goes as the W1 neutral line. |
| OQ7 | **Any named approver** of a level, or their substitute. Never the approver's own request. Administrator-only levels and the manager away stay in the app. |
| OQ8 | Not asked. The recommendation stands: **first decision wins**, and nothing is sent when the request was decided in the app. |
| OQ9 | **Honour a reply sent before expiry** when it is read within the catch-up window, and always answer it. |
| OQ10 | **Yes.** Each WhatsApp decision puts an in-app notification to the approver, never on WhatsApp. The requester is not told the channel. |
| OQ11 | **A short warning line when relevant:** a file is attached, the office minimum would not be met, or others are away. It says "open the app to see" and gives no details. The leave type is shown even for sensitive types. Never the reason. |
| OQ12 | **One message only.** The prompt replaces the neutral "waiting for you" line for that request. |
| OQ13 | **Swipe-reply with just 1 or 2** (the owner chose against the recommendation). See §11. |
| OQ14 | Not asked. The recommendation stands: `1`/`موافق`/`نعم`/`approve`/`ok`/`yes` and `2`/`رفض`/`لا`/`reject`/`no`. |

## 11. Design change for OQ13: swipe-reply

- **What the gateway gives.** `GET /message` items carry `replyToMessageId` (§13.0 of `whatsapp.md`). When the approver swipes the prompt in WhatsApp and replies, that field is the gateway id of the prompt. W1 stores the same id as the prompt's outbox `provider_id`, from the `POST /message` answer or from reconcile.
- **Matching a reply.**
  1. An inbound whose text is a bare approve or reject word (`1`, `موافق`, …, or `2 [reason]`, `رفض [reason]`, …) and whose `replyToMessageId` is not empty is matched to the token by `outbox.provider_id = replyToMessageId AND outbox.kind='approval' AND outbox.user_id = sender's contact user`.
  2. That token then goes through every check in §2.2, steps 4 to 11: number hash binding, expiry, the level guard, the daily cap, the atomic claim, and the decision as the approver.
  3. A reply to the wrong message, such as a notification or an old prompt whose token is used, gets the matching answer: "no longer valid", or "Swipe-reply to the approval message and send 1 or 2".
- **The code stays as a fallback.** The prompt still carries a short code ("or reply 1 K7Q2MX"). If `replyToMessageId` is empty, which happens with some WhatsApp clients, forwarded text, or a gateway that gives the external id instead, `1 CODE` still works. A bare "1" with no swipe and no code gets the HINT answer. It never decides.
- **What this means for security.**
  - A swipe-reply binds to one prompt, so it cannot approve the wrong request. That was the reason codes were recommended.
  - The remaining controls are the sender's number (number hash binding), the token's state and expiry, and the level guard.
  - Anyone holding the unlocked phone could decide with one tap. The limits and the in-app alarm (OQ10) bound this. This was already accepted for the code: it sits in the same chat.
- **Prompt text:** "Swipe-reply to this message: 1 to approve, 2 and the reason to reject (or 1 K7Q2MX)."
- **To verify in e2e and on the owner's test site:**
  - The field: whether `replyToMessageId` holds the gateway id we store or WhatsApp's external id. The parser reads both `replyToMessageId` and `replyToExternalId`, and the outbox match accepts either.
  - The fake gateway (`tests/e2e_whatsapp_mu.php`) gains `replyToMessageId` on IN items.

## 12. Owner's answers, second round (2026-12-06)

- **Requests already waiting when a manager opts in, or when W2 is turned on:** no prompts. Only levels that reach the manager after they turn it on get one, so there is no burst. The scan issues tokens only for steps created after the later of `contacts.approve_at` and the switch-on time.
- **A mistaken "1":** no undo, as in the app. The in-app notice shows what was decided.
- **Check swipe-reply first:** done before building W2. The WhatsApp card on Feature Configuration has a link, "Check swipe-reply (records for 1 hour, no text kept)". For that hour, the poll records for each received message whether `replyToMessageId` / `replyToExternalId` are present and whether either one is one of our sent messages (`kindByProvider`). It keeps at most 10 entries in `ews_whatsapp_poll['probe']`, with no text and no number. The results show on the card. `UmGateway::parseInbound` now returns `reply_to` and `reply_ext`.
- **Server cron:** the owner is not sure. W2 shows a warning on the card when replies were last read more than 10 minutes ago. "Replies last read" already shows on the card.

## 13. Swipe-reply check result (owner's test site, 2026-12-06 22:27–22:29)

There were five received messages:
- **Swiped replies (2 of them, "2" and "1"):** `replyToMessageId` and `replyToExternalId` were both present, and both matched our sent message (kind `test`).
- **Messages sent without a swipe (3 of them):** neither field was present.

Swipe-reply therefore works through the gateway's API on the Free plan. Our stored `provider_id` is the gateway's id (`replyToMessageId`).

What changes in the design:
- The prompt no longer shows a code ("Swipe-reply to this message: 1 to approve, 2 and the reason to reject").
- The token is found by `outbox.provider_id = replyToMessageId` alone. Codes are not generated; `code_hash` stays in the table only as NULL.
- A bare "1" with no swipe gets the HINT answer and never decides.

## 14. Review of the release (Opus, read-only) and what was done

Fixed:
1. **Reject grammar.** "no" and "لا" count only as the whole message. A reason follows "2" or "reject" only after a space or a colon. So "لا مانع", "لا بأس", "no problem" and "2-3 days is fine" are never a reject; a swipe with them gets the how-to. There are unit and e2e cases for this.
2. **Only new levels.** A level whose `pending_since` (local time) is earlier than the later of the switch-on (`on_at`) and the person's opt-in (`approve_at`) gets a "before" record and no prompt. Deleting old records therefore never brings a second prompt.
3. **How-to answers.** They go only to people who turned approving on. An employee's "ok" is any other message, as in W1.
4. **Workflow reminder.** It is no longer swallowed. Only a prompt issued in the same batch replaces the short line about that request.
5. **Exception during a decision.** It rolls back the leave's transaction before the minute job goes on.
6. **Closing stale prompts.** They are closed from the request's open level (one read through `currentSteps`), never from a list that may be cut. A request waiting for nobody is "decided"; another level or person is "moved". The scan reads the newest 500 levels.
7. **Swipe-reply check.** It records only messages received since it started (each newly claimed one).
8. **Before sending.** `send_due` checks that the level is still the approver's, so a prompt held by quiet hours never goes after the level was decided in the app.
9. **Small items.** A claimed token answers "already decided". The re-confirm answer is limited to once an hour. The tick sets `scanned_at` even while W2 is off, so the approvals option is read once every 5 minutes. The `expire()` docblock is back in place.

Not changed: two Smart Nudges and similar cron races are unrelated to W2.
