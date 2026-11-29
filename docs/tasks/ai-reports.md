# AI on reports: questions and a weekly summary

Status: built in 3.31.172 (PR #71); design by the read-only architect, owner's answers and mockups approved 2026-11-29.

## Owner's request and decisions

- **2026-11-29:** "عايزين نخلي AI مدعوم اكتر في البرنامج" (more AI across the plugin).
- From a list of six ideas, the owner chose to start with two:
  1. **Questions about the reports.** A manager asks about attendance, leave and overtime in their own words. The system computes the numbers from the existing reports (`src/Reports/*`), and Gemini only reads and explains the computed numbers.
  2. **A weekly summary** on the dashboard: a short paragraph on what changed in attendance, leave and overtime.
- Constraints that apply to every AI feature:
  - It is switchable and off by default. With it off, nothing changes for the current company.
  - It uses the existing Gemini key (Features, sealed with SecretBox, `x-goog-api-key` header).
  - Never sent to Google: national IDs, salaries or pay, emails, logins, phone numbers, or internal IDs.
  - The owner sees exactly what is sent, and decides, before it is built.
  - Gemini never saves or approves anything by itself.
  - HTML mockups come before the UI.
- Deferred by the owner ("محتاجه تفكير"): what more to send to the schedule planner's Gemini (the conversation, warnings and counts, reasons for absence, teams and earlier weeks).
- Later candidates, not chosen yet:
  - help on request decisions;
  - an employee writing a request in their own words;
  - drafting HR letters;
  - summarising poll comments.

## Owner's answers on the design (2026-11-29, cards)

| # | Question | Answer |
|---|---|---|
| 1 | Who may ask | Admins and managers by default, **behind a permission**. New capability `ews_ai_reports_ask` ("Ask AI about reports"), granted by default to the administrator role and to the manager role(s) through `role_defs()`, and changeable on Roles & Permissions. The scope is always the viewer's Reports scope. |
| 2 | Names to Google | **Yes, the names.** Call 2 rows carry the employee's name, not `e1…` (department and team names are sent too). Still never sent: emails, phones, national IDs, logins (`domain_name`), database IDs, pay, leave reasons, Sign In times and places. |
| 3 | Summary audience | Admins by default, **behind a permission**. New capability `ews_ai_summary_view` ("See the AI weekly summary"), granted by default to the administrator role only. Who holds it sees the company summary if they are an admin; otherwise their own department's. |
| 4 | Reports | **Attendance and leave.** No overtime, no timesheet, capacity or workforce. |
| 5 | Language | The question's language (Arabic or English); the summary uses the site's language. |
| 6 | Summary time | The first working day at 7:00 (site time), about the previous week. |
| 7 | Limits | 20 questions per person a day, 200 for the site. |
| 8 | Memory | The last 5 questions, like the planner, with "Clear the conversation". |
| 9 | Small departments | No summary of their own under 3 people (they count in the company summary). |
| 10 | Audit Log | Keep the question text (not the answer). |
| 11 | Inactive employees | Left out. |
| 12 | Gemini key | **One shared "Google Gemini" card** on Feature Configuration, used by the planner and AI on reports. The saved key keeps working (same option and sealing context). |

How the answers change the architect's design below:
- §4: the overtime queries are removed.
- §5: call 2 sends names, so there is no `e\d+` replacement. The number check stays. Each name must be one of the rows sent.
- §8: the permissions `manage_options` and `audience` are replaced by the two new capabilities.
- The memory: the last 5 questions and answers are sent with call 1, so follow-ups resolve, and with call 2.
  - They are kept per user per site in a transient (2 hours), and "Clear the conversation" empties them.
  - The planner's pattern is followed.
- The key card moves out of the planner section. It needs a golden check that the Features page is unchanged with the planner off, or an expected diff.

## Design (architect, 2026-11-29)

### 1. Approach: two calls with a fixed list of queries

1. **Pick.** Gemini gets the question and a fixed catalogue of queries. It returns JSON (`responseSchema`, like the planner) naming one query and its parameters, by enums and references only.
2. **Compute.** The plugin validates the pick and runs the existing report code (`report_days()`, `EmployeeSummary`, `LeaveReport`, `Trend`). It works out every difference and direction itself, so Gemini never does arithmetic.
3. **Explain.** Gemini gets only the computed result and writes a short paragraph. The plugin then:
   - checks that every number in the paragraph is one it sent;
   - escapes the text;
   - always shows its own table of the numbers and an "Open in Reports" link built from the validated parameters.

Rejected:
- one call with a precomputed digest: too much data, and it cannot answer "more than 3 times";
- native function calling: it needs several turns and behaves differently across models.

### 2. Data model

There is no new table and no migration. All options are listed in `src/Settings/Options.php`, with `autoload=false`.

| Option | Holds |
|---|---|
| `ews_feature_ai_reports`, `ews_feature_ai_summary` | The two switches (default false) |
| `ews_ai_reports` | `{per_user_day:20, site_day:200}` |
| `ews_ai_summary` | `{day:<first working day>, hour:7, min_group:3}` |
| `ews_ai_summary_c`, `ews_ai_summary_d{dept}` | `{weeks:{'Y-m-d':{text,stats,model,at,status,tries}}}`, the last 2 weeks |
| `ews_ai_usage` | Site counter |
| User meta `ews_ai_uses` | Per-user counter |
| Reused: `ews_planner_gemini_key`, `ews_planner_gemini_model` | One key and one model for every AI feature |

- **Cron:** an hourly `ews_ai_summary_tick`, scheduled only while the summary is on. It is cleared on switch-off and on deactivation.
- **Uninstall** removes all of the above.

### 3. Shared Gemini client (the planner's behaviour does not change)

- `src/Ai/Gemini.php` (pure) takes `url`, `modelsUrl`, `validModel`, `pickModel`, `thinking` and `errorText` from `GeminiContract`. It adds `failure()`, `text()`, and `cleanText()` (which also strips bidi overrides).
- `GeminiContract` keeps its API and delegates to it.
- `includes/trait-ai.php` (module platform) provides:
  - `ai_key_secret()` with the same `planner-gemini-v1` context;
  - `ai_gemini_key()`, `ai_gemini_model()`, `ai_gemini_post()`, `ai_gemini_discover()`;
  - `ai_gemini_ladder()`: the planner's order of 404, 429, then 503/timeout, with an overall deadline.
- The planner's `sp_key`, `sp_gemini_model` and `sp_gemini_discover` become delegates. Its ask ladder stays as it is in this release.

### 4. Questions

**Query catalogue** (`src/Ai/ReportQueries.php`):
- `attendance_totals`, `attendance_people`, `attendance_trend` (`EmployeeSummary`, `Trend`)
- `leave_totals`, `leave_people` (`LeaveReport`)
- `none` (with a reason)

**Validated parameters** (anything else gives `ai_unclear`):
- `period`: presets from `report_quick_ranges()`, or a custom range of at most 93 days, ending today at the latest, within 13 months.
- `compare`: none, the previous period, or the same days of the previous month.
- `department` and `team`: references sent in call 1. A non-admin is held to their own department.
- `employee_name`: matched locally against the viewer's scoped employees, with Arabic letter normalisation.
- `metric`, `op` and `value` (0–10000), `group_by`, `sort`, and `limit` (1–20).

**Computation** (`includes/trait-ai-reports.php`, module reports):
- `air_scope()` starts from `report_employee_scope('all',0,'active')`, which is exactly what the Reports page shows the same user.
- `report_leave_data()` gains an optional `$filters` parameter. With `null` it behaves as today.

### 5. What is sent to Google

The header is `x-goog-api-key` only, `redirection:0`, `temperature:0`, a JSON `responseSchema` and `maxOutputTokens:1024`. A fixed system instruction says the question and the names are data.

**Call 1 (pick):**
- today, its weekday and the working days;
- the departments and teams in the viewer's scope, as `{ref, name}`;
- the catalogue;
- the last 5 questions and answers;
- the question (300 characters at most).

**Call 2 (explain):**
- the question and its language;
- the report's name, the period and the compare period;
- the scope's names and the filter;
- definitions of the metrics used;
- the totals, the previous totals and the computed changes;
- up to 20 rows: `{name, team, metric values}`, plus the total row count.

**Never sent:** emails, phones, national IDs, logins, database IDs, pay or salaries, leave reasons, Sign In times or places, or the key.

### 6. Weekly summary (`includes/trait-ai-summary.php`)

- **Hourly tick:** after the first working day at 7:00, for the previous full week, it writes:
  - the company summary;
  - a summary for each department with at least 3 people.

  At most 30 scopes and 3 tries each per week.
- **Cron employees:** `emps()` filtered as the Reports page filters (active, attendance tracked, department). A test pins this against the Summary report.
- **Sent:** aggregates only (attendance and leave, this week, the previous week and the change, and the departments' rates in the company summary). The schema is `{summary}`, at most 700 characters, with the same number check.
- **Display:**
  - Page views never call Google.
  - A holder of `ews_ai_summary_view` sees the company summary if they are an admin, otherwise their department's.
  - If the summary is due but missing, the page schedules a single event.
  - If Gemini fails, the card shows the plugin's own stats.
  - "Write again": admins only, once a day per scope.

### 7. Defences

- The question and the names are JSON values. Call 1 can choose only from enums and references, and every value is re-validated on the server. Call 2 cannot cause any action.
- Every answer goes through these checks:
  1. The text must be STOP text.
  2. It must be valid JSON matching the schema.
  3. `cleanText()` removes tags, URLs, control characters and bidi characters, and caps the length.
  4. **The number check:** Arabic-Indic digits are normalised, and every number must be one that was sent, a part of a date that was sent, or a difference between them. Otherwise the paragraph is withheld, the table is shown, and the attempt is audited.
  5. It is printed with `esc_html()`, labelled "Written by Gemini from these numbers. It can be wrong."
- Responses are capped at 256 KB.

### 8. Off by default, limits, audit, UI

**When off**
- No box, no card, no assets, no cron and no Google requests.
- The handlers refuse with 409.
- Golden tests: every page is identical with no extra queries. The new hooks are `admin_post_ews_ai_ask`, `admin_post_ews_ai_chat_reset`, `admin_post_ews_ai_summary_regen` and `ews_ai_summary_tick`.
- **Risk:** reading the switches adds queries. Read them only inside the guarded paths.

**Limits**
- 20 questions per user and 200 per site each day. A question is counted before the first call, under a lock.
- One question at a time per user.
- Each call times out after 45 s, the whole question after 100 s, and a summary call after 60 s.
- The free-tier quota is shared with the planner, and Features says so.

**Audit**
- `ai_reports_feature_update`, `ai_summary_feature_update`
- `ai_report_ask`: query, params, model, HTTP, tries, outcome, question
- `ai_summary_written`, `ai_summary_rewritten`

The key and the answers are never logged.

**UI** (mockup in `docs/mockups/ai-reports/`)
- **Report Center:** an "Ask about the reports" card with:
  - example chips;
  - "N questions left today";
  - the conversation;
  - each answer as a paragraph, the plugin's table, "Open in Reports" and "It can be wrong".
  
  It uses AJAX.
- **Dashboard:** a "Last week in brief" card with the paragraph, three stat chips with arrows, "See the numbers", and "Write again" for admins.
- **Features:**
  - the shared "Google Gemini" card (the key, its status, and "What is sent to Google");
  - an "AI on reports" section with the two switches, the limits, and the summary day and hour.
- **Roles & Permissions:** the two new capabilities.

### 9. Files

**New**
- `src/Ai/{Gemini,ReportQueries,ReportAnswer,WeeklySummary,Usage,AiHooks}.php`
- `src/Settings/AiSettings.php`
- `includes/trait-ai.php`, `trait-ai-reports.php`, `trait-ai-summary.php`
- `templates/app/report-ask.php`, `ai-summary-card.php`
- `assets/js/report-ask.js`, `assets/css/app-ai(.rtl).css`

**Changed**
- `GeminiContract.php`, `trait-schedule-planner.php`, `trait-reports.php`
- `templates/app/reports.php`, `trait-dashboard-view.php`, `dashboard.php`
- `trait-features.php`, `admin/features.php`
- `trait-permissions.php` (the two capabilities)
- `Options.php`, `employee-schedule-manager.php`, `uninstall.php`
- `modules.json`, `languages/*`, `golden/expected.json`, `CHANGELOG.md`

### Tests

**Unit**
- `GeminiTest`: the delegates give the same results.
- `ReportQueriesTest`: every refusal.
- What-is-sent: a recursive allow-list over the bodies, with seeded email, phone, national ID, login, IDs and salary absent.
- `ReportAnswerTest`: the number check, Arabic-Indic digits, a made-up number, a name not in the rows, tags, links and bidi characters.
- `WeeklySummaryTest`, `UsageTest`, `AiSettingsTest`, `OptionsTest`.

**E2E:** `tests/e2e_ai_reports.py`, with a fake Google (`_mu.php`) that has a reply queue and a request log. It covers:
- **Off:** nothing shows and nothing is sent.
- **On without a key:** the box stays hidden.
- **Admin:** the answer's numbers equal the Summary report, and HTML from the fake is escaped.
- **What is sent:** no seeded secret is in any request.
- **Manager:** only their own department is sent; picks of other departments or people are refused.
- **Permissions:** without `ews_ai_reports_ask`, 403 and no box; a role granted it on Roles & Permissions can ask.
- **Limits:** they stop a question before Google is called.
- **Failures:** the error ladder, and the number-check failure.
- **Memory and Clear the conversation.**
- **Summary:**
  - the tick writes the company and department summaries;
  - the numbers match the Summary report;
  - page views send nothing;
  - switching off clears the event;
  - Write again works once a day;
  - only holders of `ews_ai_summary_view` see the card.

**Regression:** `e2e_schedule_planner.py` passes unchanged, golden passes with the switches off, plus phpstan, phpcs, modules, layers and translations.

### Edge cases

- **An empty scope, or a manager with no department:** the plugin says so, and there is no call 2.
- **A period with no working days:** the plugin says so.
- **More than 20 rows:** the answer says "20 of N" and links to the report.
- **The question in English with Arabic names** (or the reverse) works.
- **An employee archived between the two calls:** the scope taken at the start is used.
- **The key becomes unreadable:** the box is hidden.
- **Cron runs twice:** a lock, `tries` and `status` prevent duplicates.

### Risks

- The tone of a paragraph can be wrong even when its numbers are right. The `direction` field, the plugin's table and the label reduce this.
- The free-tier quota is shared with the planner.
- In small departments the numbers can point at one person (`min_group`).
- A 93-day period can be slow.
- The number check can refuse wording like "the second week".
- The planner refactor is kept to delegation only.

## Open notes (owner, 2026-11-29)

- **The number check stays as it is for now** (owner: "سيبها حاليا ونكمل بس خليها في الملاحظات").
  - The problem: `ReportAnswer::SMALL` always allows 0–10, and any number found anywhere in the data sent passes. A wrong small count can therefore pass, for example "Ali was late 4 times" when the table says 6.
  - Why it is acceptable for now: the plugin's table under the words is always right.
  - The option not taken: allow 0–3 only, and require a number next to a person's name to be in that person's row. Wrong numbers would be caught more often, at the cost of sometimes withholding correct words.
  - Review 3.31.172, finding 4.
