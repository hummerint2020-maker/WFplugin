# Company rules (idea for version 4, not approved for building)

Mockup: `docs/mockups/company-rules/index.html`. No design yet; nothing is built.

The owner asked (2026-12-26) for an addition large enough to be called version 4, chose this one of three (the others: an assistant to talk to; the
employee's journey from hiring to leaving) and asked for it to be drawn.

- A rule is written in plain words; AI turns it into a sentence whose parts can be changed (who, what happens, how many, what to do, except whom).
- Before it runs it is tried on the last three months: whom it would have touched, by name, with the days.
- It starts by only watching, or for real, from that day on; everything it does is logged with its reason and it can be stopped.
- AI writes the rule and judges nobody; it is sent the sentence, not the staff. Money and penalties are suggestions someone approves.

Proposed steps: 1 write and try, nothing is carried out; 2 watching, notices, WhatsApp, tasks, the log; 3 deductions and rewards through the
approvals, ready-made rules.

## Step 1: the architect's design (2026-12-26, base 3.31.221, shortened)

**What the mockup cannot keep.** Leave balances have no history: a balance can only be tried as of today. A waiting request's past is known as a whole
(from sending to the final answer, by the request's own times), not for each approver. The past is worked out with today's records: later corrections are
in, people who left are out. All the names fit 24 people, not 500: only those touched are shown. Numbers out of range are refused, never rounded.
Starting, watching, the log and the phone message are not in step 1.

**The rule is data**, a closed grammar with a version: `who` (company, department, team), `when` (type, number, per month), `except` (new people), `do`
(kept, and shown as not sent yet). Unknown parts are refused. Each condition is a pure class giving hits with their evidence; its words are whole
translatable sentences. New = by the hiring date only; without one a person counts as not new, and the screen says how many.

| Condition | Past | Release |
|---|---|---|
| late, days a month (1 to 15) | reliable | A |
| absent (1 to 10) | reliable | A |
| a month without lateness | reliable | A |
| a request waiting more than N days (1 to 15) | the whole wait | B |
| leave balance of N days or more (1 to 60) | today only | B |

**The trial.** `report_days_each()` once for the three months gives facts for each person and month (late days with minutes, absent days, the clean month by
`MonthRules`); changing a word filters the facts again. Kept 10 minutes in one transient made under a lock, with "worked out at" and Refresh. At most
150,000 employee-days. A failed read is an error. Trials are never stored.

**AI (release B).** Its own switch. Sent: the instruction, the grammar and the sentence (300 characters); the answer is checked here, what it left out is
shown, a number not in the sentence is marked. Names of departments are matched here. It never saves, evaluates or explains. Everything works without it.

**Storage.** One table `ews_company_rules` (drafts, with a revision against overwriting), made when it is turned on. One permission, `ews_company_rules`,
and the box for one person by name. Its own app screen, shown only while on and allowed. A new module `rules`.

**Later steps.** Versions and events tables; an event is once for each rule, subject and period, not version, or editing a rule would tell someone twice; no
backdating; money and penalties become approval requests.

**Split.** A: the sentence, the examples, the three attendance conditions, the trial, drafts. B: writing with AI, waiting requests, balances. The name
"4.0" is best kept for the step where rules act; the owner's call.

### The owner's answers for release A (2026-12-26)
1. Administrators, and whoever they name, for the whole company. Managers with their own team: not now.
2. Absent = no Sign In and no leave, and the days a manager marked Absent. A day whose leave or correction request is still waiting is shown, not counted.
3. A month without lateness = the full-month badge's own rule.
4. The last three finished months.

Still to ask before release B: which leave type a balance is about and that it is as of today; which days a waiting request counts; employees' names in
the sentence.
