# Load and stress test (owner, 2026-12-08)

## Owner's answers

| Question | Answer |
|---|---|
| Where | A copy in CI (GitHub Actions), **run only when the owner asks**, never on every release and never against a real site. |
| Size | **500 employees**, with a year of history. |
| Scenarios | **The morning Sign In rush** and **the background jobs** running during it. |
| Pass mark | **Measure first.** Targets are set after seeing the numbers. |

## How it works

- **Workflow:** `.github/workflows/load.yml`. It starts from Actions → "Load test" → Run workflow, where the employees, the stages and the PHP-FPM workers can be changed, or from a commit whose message contains `[load-test]`.
- **Server:** WordPress + MySQL 8, served by **nginx + PHP-FPM** (16 workers by default, `pm = static`), as a host serves it. WP-Cron is off; the test runs the jobs itself.
- **Data:** `tests/load/seed.php` creates:
  - 500 employees with their WordPress accounts;
  - 10 departments, with a manager over each 25 people;
  - today's Office schedule;
  - a year of Sunday–Thursday history: about 260,000 Sign In/Out rows and 130,000 schedule days;
  - 2,500 approved leaves;
  - 20,000 notifications.
- **The rush:** `tests/load/run.py`.
  1. Everyone is logged in first, as their phone already is.
  2. Each person opens the Time page, then presses Sign In.
  3. People arrive at a fixed rate, in stages of 5, 10, 20, 40, 80 and 160 a second.
  4. Today's Sign Ins are cleared between stages, so every stage is the same morning.
  5. The test stops at the stage where it breaks: more than 10% errors, or 95% of Sign Ins slower than 15 s.
  6. After each stage the database is checked: every Sign In saved, and nobody signed in twice.
- **Background jobs:** the same rush at 20 a second, while these jobs run in a loop, each timed and its queries counted: Smart Nudges, WhatsApp, auto attendance, approvals, corrections, office minimum, breaks and push.
  - WhatsApp is on, with all 500 numbers linked through a fake gateway (`tests/load/fake_gateway_mu.php`, which answers at once and keeps nothing), so the Sign In reminders really go out.
- **Report:** in the job summary, and as the `load-report` artifact (`report.md`, `report.json`).

## Reading the numbers

The runner has 4 CPUs and MySQL in a container on the same machine. The numbers compare releases and show where it breaks and why; they are not the owner's hosting. Running it on a staging copy of the site comes later, if the owner asks.
