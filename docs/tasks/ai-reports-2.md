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
