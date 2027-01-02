# Polls: votes saved whole, anonymity that cannot change, and a clear life for each poll (#148; owner, 2027-01-01)

Target 3.31.238 (3.31.237 is taken by PR #147). Scope: the Polls module only; every poll, vote and result there is stays. No destructive migration.
Paths are under `workforce-one/` unless they start with `tests/` or `docs/`.

## 0. What the code of 3.31.236 does (read before the change)

| # | Asked for | Today | Fault? |
|---|---|---|---|
| 1 | Anonymous / named fixed by the first vote | `poll_save()` writes it at any time; the export then names the voters (R137) | yes |
| 2 | Saved whole, one write at a time per poll | No transaction, no result checked (R140). A refused vote says "Thanks for voting!". A vote landing while the choices are replaced loses its choice | yes |
| 3 | What is voted on is fixed | Only the choices. Unchanged choices of a poll without votes are deleted and written again with new ids | yes |
| 4 | Restore, Reopen | Neither. `poll_toggle()` turns whatever is not active into active, an archived poll too, from an old link | yes |
| 5 | Five states | Derived from status and dates; nobody can close a poll except with an end date | partly |
| 6 | Told when it opens | `poll_notify()` runs only in the save request, and only for a poll that is open then. Everybody in one request (R141), in the actor's language (R138) | yes |
| 7 | Checks on the server | An unreadable date becomes "none". Any department id. Editing a poll of an archived department makes it for everyone (the list has no such entry). Lengths and the number of choices only in the browser; repeated choices nowhere | yes |
| 8 | No first choice ticked | `poll-card.php` ticks `$i === 0` | yes |
| 9 | Participation | all ballots ÷ today's audience, cut at 100% | yes |
| 10 | Pages | wp-admin: every poll, 2-3 queries each (R141). App: the last 60 polls of any state | yes |
| 11 | Permissions | Manage Settings for everything | a gap |
| 12 | Anonymous | The Audit Log names who voted. "nobody sees who voted for what" promises more than the storage gives | yes |
| 13 | One snapshot for the file | Totals and names are two reads | yes |
| 14 | Transfers, people who left | The department and being active are read again by every request, so an old form is refused already. Not read again at the moment of saving; the named file drops a vote whose employee row is gone | mostly right |

## 1. Data (additive; `ews_schema_target()` 3.31.238)

`ews_polls`: `rev VARCHAR(16) DEFAULT ''` (a new random value at every save and move, not at a vote; a form or link carries the one it was made from, and it says whether a COMMIT without an answer was done: a counter could be somebody else's) · `closed_at DATETIME NULL` (closed by a person, or restored) · `notify TINYINT DEFAULT 0`
("tell them when it opens" was asked) · `admin_results VARCHAR(12) DEFAULT 'always'` (`always` | `after_close`) · `min_votes SMALLINT UNSIGNED DEFAULT 0` · `names_withheld TINYINT NULL` (§6; NULL = not known yet, and then no names) ·
`unseen TINYINT DEFAULT 0` (archived before employees ever saw it).
`status` gets one more value, `closed`. Stored: `inactive` (Draft / Hidden), `active`, `closed`, `archived`.

`ews_poll_notices`, one row for each person to tell: `poll_id, employee_id, user_id, state, tries, next_at, push_url, updated_at` (state: wait, push, pushing, sent, skipped, stopped, failed, unsure), UNIQUE (poll_id, employee_id).

Nothing is rewritten on existing rows but `names_withheld` (§6). Going back to an older version: `closed` reads as hidden there, and nothing is lost.

## 2. States and moves (`src/Polls/PollRules.php`)

| State | Stored | Employees |
|---|---|---|
| Draft / Hidden | `inactive` | never see it |
| Scheduled | `active`, start to come | do not see it |
| Open | `active`, between its dates | vote |
| Closed | `closed`, or `active` after its end | Past polls |
| Archived | `archived` | Past polls |

| Move | From | To | Conditions |
|---|---|---|---|
| Publish | Draft / Hidden | Scheduled or Open; Closed if it was closed before it was hidden | |
| Hide | Scheduled, Open, Closed | Draft / Hidden | |
| Close now | Open | Closed | |
| Archive | all but Archived | Archived | |
| Restore | Archived | Closed | always Closed, never open by itself |
| Reopen | Closed | Open | start not to come, end none or still to come; else it says which date to change |

Each move names where it goes. There is no toggle; the old action `ews_poll_toggle` only answers that the page is out of date. A link carries `rev`: another one means somebody changed the poll since, and nothing is done.
Hiding never throws away "closed", so Publish cannot be used as Reopen. Saving the form of a closed poll with a later end keeps it closed, also when it was
closed by its date: the save and Hide write down that it was closed. Publishing and hiding are moves, not a tick on the form of a poll that is there. The Dashboard link says on or off. A draft (or a poll that had not begun) with no votes that is
archived stays unseen by employees; drafts archived before this version stay as they are.

## 3. Saving (`src/Polls/PollService.php`, `Data/PollStore`)

Every write runs in `WholeSave::run()`. It begins with the poll's row `FOR UPDATE`, so a save, a vote, a move, a batch of notifications and an export of the same poll wait for each other, always in this order (poll, then the rest).
Everything that decides is read after that lock: the state with the clock of that moment, the votes, the employee (active, department), the department. A read that failed is never an answer, for whatever reason:
the store throws `SaveBroken` and the save answers `save`. Each statement's result is looked at. When the answer of COMMIT is lost, the poll's `rev`, or the vote with its time, is looked up. WholeSave itself is not changed.

Once there is one vote: question, description, choices, audience and Anonymous cannot change; the start cannot move to a later time; the two options of §5 can only become stricter. Results visibility, changing votes, the end and the Dashboard can.
"Voting starts" is the first vote, not the opening: until then a mistake in an open poll can be put right.
Choices of a poll without votes: the ones whose text stays keep their id; the others are added or removed.

## 4. Notifications (`src/Polls/PollNotices.php`)

- **Asked** with the tick on the form (`notify`). Until now a tick on a poll that starts later was lost, so nothing is assumed for the scheduled polls there are: tick it again.
- **When it is open**, and not before: a job at its start, and every five minutes. Its audience at that moment (active, with an app account, of its department) is written to `ews_poll_notices` once, and `notified_at` is set.
- **Batches of 50.** One transaction a batch: the poll is locked and looked at again, and the notifications and the marks are saved together, so a stop midway tells nobody twice and forgets nobody. Saving a poll that is open now sends the first batch in
  the request (a site whose WP-Cron does not run still tells 50 people), the rest in the background.
- **Another audience or a later start** before the first vote: who still waits is dropped and the new audience is written when it opens; who heard already does not hear again.
- **Skipped:** who left, moved to another department or has voted already. **Stopped:** everybody still waiting when it closes, is hidden or archived; they are told if it opens again. Nobody is told twice.
- **Preferences:** the Notifications settings of "Polls" (in the app, push, WhatsApp), as everywhere. In the reader's own language.
- **Failures:** a database error keeps nothing of the batch and it runs again. A notification that is refused, or a push that no device of the person took, is tried again after 5, 15, 60 and 240 minutes, five times in all. A push is marked before it is
  sent: if the request stops in the middle nobody knows whether it went, and it is not sent again. The poll is looked at again before each batch of pushes and each new try. Somebody without a device, or with expired ones only, counts as told.
- **WhatsApp** waits in its own queue for up to its own hours: a poll that may be over by then sends none, and the lines still waiting are dropped when the poll is closed, hidden, archived or given an end that is near.
  They are taken back by their notification in the app, so with that one switched off for Polls there is no WhatsApp line either.
- **Another poll that cannot be saved** does not keep the others waiting. A push that was sent and whose answer never came is not sent again.
- The list shows how many were told, wait and failed.

## 5. Anonymous polls, and what that word covers

No name beside a vote on the page, in the file or in the Audit Log: votes in an anonymous poll are not written in the log at all. **Not promised:** the votes table keeps who chose what, because one person has one vote and may change it. Someone who reads the
database can see it, and the texts on the form say so. Results seen again and again while people vote can also tell who voted what; that is what the two options are for (off by default, anonymous polls only):
- **Results only after it closes**, for administrators too.
- **At least N votes** (3 to 1,000) before anybody sees results or a file of them. Fewer when it closes: they are never shown, only how many voted.

## 6. Polls that were anonymous once

A named poll with votes from before this version may have been anonymous when they were cast, and nothing in the database says so. Its names stay in the file only when the Audit Log shows that it was not: the row of its creation and that of its first vote are
there, and no save comes after that vote (by the order of the rows, not by the clock). Otherwise the file has the totals, and says why there are no names (`names_withheld`). Only polls nobody looked at yet (NULL) are worked out, by the update; until then, or
when the log cannot be read, no names. Totals, votes and the page stay as they were. An anonymous poll stays anonymous, and is marked too (at the update, and by every first vote in it): its names stay out also when an older version is put back for a while and somebody unticks Anonymous there.

The Audit Log page no longer shows the rows "X voted in employee poll #N" of anonymous polls and of these. They are not deleted.

## 7. Participation and audience

- **Audience:** the active employees of the department, or of the company, as today. Having no app account does not take somebody out of it (unchanged).
- **Two numbers.** "3 of 40 voted (8%)" are the people it is for **now** and how many of them voted. Votes of people it is no longer for are said beside it, and count in the results. Never above 100%.
- **Closed and archived:** the votes cast, and the same sentence "of the people it is for today". How many it was for then was never recorded, and is not made up.

## 8. Who may do what

- `ews_manage_polls` **Manage polls:** the page, creating, editing, every move; sees the results there. `ews_export_polls` **Export poll results:** the files, with names for a named poll. With that one alone the page is a list with the files.
- The update gives both, once, to every role and person who has Manage Settings then (the plugin's own roles, other roles, and people who have it by name); a role it was taken from does not get them. After that they are separate ticks in Roles & Permissions.
- **No department scope.** Both are for the whole company's polls, as Manage Settings was. The page says so.

## 9. Pages

- wp-admin: 20 a page, by state (Open, Scheduled, Draft / Hidden, Closed, Archived), open ones first; counts, results and participation of a page in a fixed number of queries.
- App: open polls first whatever came after them, then past ones, 20 a page on the Polls page. Home and the menu keep their one query: the open ones sort before the limit.
- No choice is ticked for somebody who has not voted.

## 10. Checks on a save

Question 1-500 characters, description up to 1,000, 2 to 30 choices of up to 255 characters, no two the same (case and spaces aside). Dates: a real date and time or nothing; the end after the start, and when it is new or changed, still to come. The department
exists and is active, or is the one the poll had. Too long is refused, never cut. What does not change on an old poll is not checked again.

## 11. The file

Poll, choices and votes are read in one transaction under the poll's lock; the totals are counted from the same votes that are listed. Somebody whose employee row is gone is listed as such, so the names add up to the totals.

## 12. Tests

`tests/e2e_polls_hardening.py` (HTTP, two at the same moment on a server with six workers, refused writes, notifications, the update) and `tests/e2e_polls_atomic.py` with `tests/polls_atomic_lab.php` (a fault at every statement of every way of saving) were
written first and run on 3.31.236 on GitHub. Unit: `PollRulesTest`, `PollServiceTest`, `PollNoticesTest`, `WholeSaveUseTest`. `tests/e2e_polls.py` keeps its 36 checks.

## 13. Questions for the owner (what is built is the first of each)

1. Old named polls that were edited after a vote: names left out of the file (§6), or given as until now?
2. "Voting starts": the first vote (§3), or the moment it opens?
3. Participation counts employees without an app account (§7): keep, or leave them out?
4. Should a department manager see only their department's polls (§8)? Not built: the page was always for the whole company.
5. At least N votes (§5): off, and the form suggests 5 when it is switched on. Should new anonymous polls start with it?
6. Old rows of the Audit Log that say who voted (never what) in an anonymous poll: hidden on the page and kept in the database (§6), or deleted?

## 14. Limits, written down

An older version put back knows none of this: there a named poll can be made anonymous, voted in and made named again, and its later file here would have the names.
Site times are local times, as before: in the night the clock goes back, a poll that ended in the repeated hour is open again until that time comes the second time. Reopening a poll whose results were seen, then closing it again, shows what changed in between.
