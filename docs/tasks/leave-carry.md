# Carried leave days follow the year they came from (3.31.233; #124, and R47 of #129)

## The problem
Both were still there on 3.31.231.
- **#124.** A type can carry what is left at year end. The new year's balance was worked out once, the first time anybody looked at it, and `entitlement` kept the carried days inside.
  Days taken from the old year after that (a sick day recorded in January, a December leave approved late) did not leave the new one, so the same day was spent twice. Days that came
  back (a refusal, a withdrawal, a cancellation with Leave return off) were lost. Only a return and a holiday refund raised the new year (`LeaveReturnService::carryTopUp()`), and
  nothing ever lowered it.
- **R47.** HR's form wrote the total and left `carried` as it was: 26 (21 + 5 carried) edited to 21 became "16 of its own + 5 carried", and the year after started from 16. A year HR
  wrote before anybody looked at it was never given its carried days.

## The rule
Every change of a year's balance moves the carried days of the next year, in the same transaction: by no more than the days that moved, and never past what the type's rule gives.

With t = what the rule gives on the old year's figures now, c = the carried days stored, d = the days that moved:
- days taken: c becomes `c − min(d, max(0, c − t))`;
- days back: c becomes `c + min(d, max(0, t − c))` (as a return has done since 3.31.161).

A balance that agrees with the rule stays so. One that HR wrote on purpose is moved, never replaced. What really changed goes on to the year after, for at most five years.

| What happens in the old year | The new year |
|---|---|
| 10 left and carried, 5 more asked | 5 carried |
| ... refused, withdrawn or cancelled, Leave return on or off | 10 again |
| ... approved | No change: the days were taken when they were asked |
| At most 5 are carried, 10 left, 3 taken, then 4 | 5, then 3 |
| Asked in December and waiting on 1 January | Not carried while it waits; carried if it is refused |
| Days that a leave of the new year already uses | The new request, or HR's record, is refused with the reason (`carry_used`), and nothing changes. HR raises one of the two balances first |
| HR lowers last year's days below what the new year used | Saved; the new year shows less than 0 in red |
| The type no longer carries | The days carried before stay, and follow nothing |
| A type that does not deduct | Nothing moves |

A type that carries nothing, the default: the same statements and the same page as before, apart from two more columns read with a leave.

## HR's page (Leaves → Types and balances)
Only when a type carries days, or a balance shown has some. Mockup: `docs/mockups/leave-carry/index.html`.
- **The table** has the days of the year, the carried ones, the total, used, pending, remaining, and Edit.
- **The form** has "Days of the year (without carried days)" and "Carried from the year before", with what is left of that year and what the rule gives. Without JavaScript.
- **The carried field left empty:** saved when there is nothing to carry; otherwise nothing is saved, and the form comes back filled with both numbers.
- **The number the form said the rule gives** follows the rule again under the lock, so a page left open does not write an old one. **Another number** is HR's own (`carry_kept`).
- **Refused:** more than the type's limit, or carried days on a type that carries none, unless it lowers what is there.
- **"Carried days to check"** lists the balances of the year shown (this one or the next) whose carried days are not what the rule gives and that HR has not kept. The update changes no
  balance: a row that was wrong before cannot be told from one that HR wrote. "Set by the rule" or "Keep as they are", up to 200 at a time, each a save of its own.

Audit Log (`leave_balance`): `leave_carry_lowered`, `leave_carry_topped_up`, `leave_carry_set`, `leave_carry_kept`, and `leave_balance_update` with both numbers.

## In the code
- `src/Leave/CarryRules.php` (pure), `CarryService.php` (`moved()`, `make()`, `look()`, `setByHr()`, `differences()`, `settle()`), `Data/LeaveCarryStore.php`, `Data/LeaveCarryQuery.php`.
- `moved()` runs in the caller's transaction, right after the year's own row changed: the request (`leave_insert_checked()`), the refusal, the withdrawal, both cancellations, the return and
  the holiday refund. The approval moves nothing.
- `ews_leave_balances.carry_kept TINYINT(1) NOT NULL DEFAULT 0`, made by `ensure_leave_schema()`; `ews_schema_target()` is 3.31.233. Going back to an older version is safe.
- **Two at once.** The older year's row is always locked first, then the next one. `make()` and HR's saves lock the year before, then write. HR's saves also hold the employee's leave lock.
  A decision and a withdrawal hold no such lock, so the row locks are what counts.
- **A lost connection:** all of it is inside `WholeSave::run()`, as the rest of a leave (docs/tasks/leave-atomic.md).

## Looked at and not done
- Setting the carried days to the rule's figure each time: a refusal could take days because the type's limit had changed, and HR's own number would be lost.
- Working them out when they are read: nine places read a balance, and two of them write by a condition on it.
- Fixing them once on 1 January: January leaves are asked in December, and December's are decided in January.

## Not covered
- An employee without a balance for the old year carries nothing, as before.
- A balance made for a year after the next one's exists; "Deduct" switched on while a leave waits.

## Questions for the owner (nothing waits for them)
1. Old days that a leave of the new year already uses: refused, HR decides (built). Or let the new year go below zero?
2. An employee whose old year was never opened carries nothing. Keep?
3. Balances that were wrong before: HR decides one by one (built). Or set all of them by the rule at once?
4. Carried days HR wrote by hand still grow when old days come back. Keep?

## Tests
`tests/unit/CarryRulesTest.php`, `CarryServiceTest.php`, `LeaveReturnServiceTest.php` (a cancellation with Leave return off), `tests/e2e_leave_carry.py`.
