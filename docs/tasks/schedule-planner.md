# Schedule planner

**Owner request (2026-11-28):** "I want to add AI that makes the schedule, but it must be free."

**Status:** decisions taken (three rounds); the mockup is waiting for the owner's approval. No design or code yet.

## Owner decisions (2026-11-28)

**Second round (2026-11-28):** office days are set as a company default with an override per employee by the admin; the employee marks preferred days in the app; only administrators run the planner; when the rules cannot all be met, the planner makes its best try and lists warnings.

1. **Engine:** a planner built into the plugin. It runs on the site's own server and costs nothing. No employee data leaves the site, and no external AI or API key is used. It follows the rules exactly instead of guessing.
2. **What it fills:** the empty days of a chosen week (next week by default). Anything already set, leave and company holidays stay as they are.
3. **Rules it follows (all four):**
   - **The office minimum** already set in Features (overall, per department, managers).
   - **Office days per person:** a company default (e.g. 3 a week), with a different number for some employees set by the admin on their profile.
   - **Fair rotation:** office and home days are spread evenly over the weeks, so nobody always gets the same days.
   - **Preferred days:** the employee marks the days they prefer the office or home, in the app (My Profile). The planner tries to follow them; the rules come first.
4. **After planning:** a draft on the Attendance grid. The administrator changes what they want, then presses Apply. Nothing is saved before Apply.
5. **Who runs it:** administrators only, for everyone.
6. **When the rules cannot all be met** (e.g. too many on leave to reach the minimum): the planner builds the closest week it can and lists each day and rule it could not meet in the draft, before Apply.

**Third round (2026-11-28): where is the AI?** The owner was told plainly that the built-in planner is an algorithm, not an external AI, and chose **both**:

7. **The built-in planner stays the engine** (decisions 1–6 above unchanged): it makes the draft, free, on the site's server.
8. **An optional Gemini assistant** under the draft: the administrator writes a change in plain words (e.g. "Put Emp3 in the office on Monday") and Gemini changes the draft. Nothing is saved before Apply; its changes are listed with an "Undo these changes" button.
   - **Provider:** Gemini only. The administrator pastes the company's own Gemini API key (from Google AI Studio) in Features. Free tier, with its daily limit.
   - **What is sent:** the real employee names, their departments, the week's days and the rules. The settings and the box say so plainly, including that on the free tier Google may use the data to improve its products.
   - **Only the week being planned is sent** (owner, 2026-11-28): names, departments, who is a manager, the draft's days (leave/trip/holiday days only as "fixed", with no leave type or reason), the rules and the administrator's sentence. **No past weeks**, no attendance records, emails, phones or pay data. Fair rotation stays with the built-in planner.
   - **A change that breaks a rule** (e.g. the office minimum) is still put in the draft, with a yellow warning on that change; the administrator decides before Apply.
   - **Its own switch, off by default,** under the planner's switch. With it off, or with no key, there is no box and nothing is sent anywhere.

## House rules that apply

- **Off by default, behind its own switch.** With it off, nothing changes: no button, no profile fields, the same pages and queries.
- **HTML mockup before any code:** `docs/mockups/schedule-planner/`.
- **Design by the read-only architect** after the mockup is approved. It covers the algorithm, the draft's storage, the week lock, the schedule types that need sign-in, the audit trail and tests.

## Open points for the design (not product decisions)

- **What the planner fills an empty day with:** Office or WFH only, or every working schedule type?
- **Where the draft lives until Apply:** per administrator and week, and for how long.
- **A week locked by the week lock:** it cannot be planned.
- **Gemini:** the request and answer format (the answer must be a list of day changes the plugin checks, never free text applied as is), timeouts and errors, the daily limit message, and how the key is stored.
- **Apply:** goes through the same save as the grid (audit, notifications as today). It is all-or-nothing, and refuses if someone changed a day since the draft.
