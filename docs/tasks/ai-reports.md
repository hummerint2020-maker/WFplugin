# AI on reports: questions and a weekly summary

Status: decisions so far; design pending (architect).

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

## Open questions for the owner

The architect's design adds to these.
