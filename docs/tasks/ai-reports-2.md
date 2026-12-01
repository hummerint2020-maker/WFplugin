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
