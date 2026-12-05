# AI on reports: Groq as a second provider (3.31.176)

## Owner's request (2026-12-03)
The owner built 3.31.175.3 (a test zip, "report-month") on top of 3.31.175: Groq as a second provider for the Report Center
questions, and better reading of questions (named months, plain Arabic "who …" questions, whole lists). Asked: review it, improve
it, and if it is sound, bring it into the repository.

## Owner's decisions (cards, 2026-12-03) — binding
| # | Decision |
|---|---|
| 1 | The better reading of questions (the rules in `ReportQueries::validate($pick, $ctx, $question)`, whole lists up to 200 rows, the new instruction text) applies **to everyone**, Gemini included: they are accuracy fixes to part 1, stated in the CHANGELOG. |
| 2 | Groq comes in **its own PR after #74** (#74 merged on 2026-12-03), as release 3.31.176. |

Unchanged: Gemini is the default provider; Groq needs its own key; the weekly summary and the schedule planner stay on Gemini.

## Review of the owner's build (2026-12-03) and what was changed
1. `ApprovalRequestStore::overdueCandidates()` gained `$employeeIds`; the unit-test fake did not, so four suites ended in a fatal error. Fixed.
2. An answer of more than 20 rows was kept with 20 rows and computed again (`air_run`) for every view of the Reports page and every
   answer: up to five reports of up to 93 days each, per page view. Now the result is kept as shown (at most `MAX_SHOWN` = 200 rows),
   never computed again; the scope check of an earlier answer is kept, for every answer.
3. Groq's refusal body was dropped, so the Audit Log had no reason. Its message is kept for a refusal only.
4. `Groq` used `wp_json_encode` in a pure class. It uses `json_encode` like `Gemini`.
5. No tests. Added `tests/unit/AiGroqTest.php` (the request, the answer, named months, the Arabic rules, list sizes) and
   `tests/e2e_ai_groq.py` with a fake Groq (`tests/e2e_ai_groq_mu.php`).
6. The "too many changes" note is gone: the final-week changes are now read in full.

## Privacy
Groq is a second processor (a US company): with Groq chosen, the question, the department and team names, and the names and figures
of the people in the answer go to Groq (as they go to Google with Gemini). Feature Configuration and the box say which provider is used.

## Opus review of 3.31.176 (2026-12-03) — all fixed
1. A top-N the pick set (`limit`) was thrown away and the whole list shown. Now the number in the question, else the pick's own limit, else all.
2. "top N" forced the sort to descending even when the pick chose ascending ("the 5 most punctual"). Now only when the pick has no sort, and never for punctuality words.
3. The late filter replaced a correct pick (`lte 1` → `eq 0`; a ranking → `gt 0`). Now it acts only when the pick has no threshold (or "at least 0") and never on compound questions or rankings.
4. A named month swallowed ranges ("the two months ending in November") and months that are names (an employee called June). Guarded.
5. A trend's explanation got the oldest 20 days. It gets the latest 20.
6. Changing the provider or the Groq key wrote no Audit Log row. Now `ai_report_provider_update`, `ai_groq_key_saved`, `ai_groq_key_removed` (never the key).
7. Five answers of 500 rows (~0.75–1 MB) could exceed an object cache's 1 MB item. `MAX_SHOWN` is 200.
8. "On time every working day" counted today before people sign in. It stops at yesterday.
