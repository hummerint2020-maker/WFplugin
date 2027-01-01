# Carried leave days follow the year they came from (3.31.234; #124, and R47 of #129)

## The problem
Both were still there on 3.31.231.
- **#124.** A type can carry what is left at year end. The new year's balance was worked out once, the first time anybody looked at it, and `entitlement` kept the carried days inside.
  Days taken from the old year after that (a sick day recorded in January, a December leave approved late) did not leave the new one, so the same day was spent twice. Days that came
  back (a refusal, a withdrawal, a cancellation with Leave return off) were lost. Only a return and a holiday refund raised the new year (`LeaveReturnService::carryTopUp()`), and
  nothing ever lowered it.
- **R47.** HR's form wrote the total and left `carried` as it was: 26 (21 + 5 carried) edited to 21 became "16 of its own + 5 carried", and the year after started from 16. A year HR
  wrote before anybody looked at it was never given its carried days.

## The rule
Every change of a year's balance moves the carried days of the next year, in the same transaction:
- **By the rule** (the default): the carried days are what the type's rule gives on the old year's figures now.
- **HR gave fewer than the rule:** that is the most that may be carried. 3 of 10 left stay 3 while at least 3 are left.
- **HR gave more:** the difference is on top of the rule. 8 where the rule gives 5 stays 3 more than the rule.

All three only depend on the old year as it is, so days that are asked for and given back leave the carried days as they were, however often. Where HR's choice no longer gives the days that
are saved (the old year had no balance when HR wrote them, or the type's rule was changed since), it is taken again from those days first, so they never jump.

A balance from before this version may match neither, and nobody can tell why. Until HR checks it, it moves with the rule and never further from it: days too many stay as many too many,
and days that come back bring too few nearer.

What really changed goes on to the year after, for at most five years.

| What happens in the old year | The new year |
|---|---|
| 10 left and carried, 5 more asked | 5 carried |
| ... refused, withdrawn or cancelled, Leave return on or off | 10 again |
| ... approved | No change: the days were taken when they were asked |
| At most 5 are carried, 10 left, 3 taken, then 4 | 5, then 3 |
| Asked in December and waiting on 1 January | Not carried while it waits; carried if it is refused |
| Days that a leave of the new year already uses | The new request, or HR's record, is refused with the reason (`carry_used`), and nothing changes. HR raises one of the two balances first |
| HR lowers last year's days below what the new year used | Saved; the new year shows less than 0 in red |
| The type no longer carries | The days carried before stay, and follow nothing, also when HR has the list below open |
| A type that does not deduct | Nothing moves |

A type that carries nothing, the default: the same statements and the same page as before, apart from two more columns read with a leave.

## HR's page (Leaves → Types and balances)
Only when a type carries days, or a balance shown has some. Mockup: `docs/mockups/leave-carry/index.html`.
- **The table** has the days of the year, the carried ones, the total, used, pending, remaining, and Edit.
- **The form** has "Days of the year (without carried days)" and "Carried from the year before", with what is left of that year and what the rule gives. Without JavaScript.
- **The carried field left empty:** saved when there is nothing to carry; otherwise nothing is saved, and the form comes back filled with both numbers.
- **The number the form said the rule gives** follows the rule again under the lock, so a page left open does not write an old one. **The number that was there**, with only the year's days
  changed, stays as it is, HR's or not. **Another number** is HR's own.
- **A form filled for another employee, type or year:** nothing is saved, and it comes back with the right numbers.
- **Refused:** more than the type's limit, or carried days on a type that carries none, unless it lowers what is there.
- **"Carried days to check"** lists the balances of the year shown (this one or the next) whose carried days are not what the rule gives and that HR has not set or kept. The update changes no
  balance: a row that was wrong before cannot be told from one that HR wrote. "Set by the rule" or "Keep as they are", up to 200 at a time, each a save of its own.

Audit Log (`leave_balance`): `leave_carry_lowered`, `leave_carry_topped_up`, `leave_carry_set`, `leave_carry_kept`, and `leave_balance_update` with both numbers.

## In the code
- `src/Leave/CarryRules.php` (pure), `CarryService.php` (`moved()`, `make()`, `look()`, `setByHr()`, `differences()`, `settle()`), `Data/LeaveCarryStore.php`, `Data/LeaveCarryQuery.php`.
- `moved()` runs in the caller's transaction, right after the year's own row changed: the request (`leave_insert_checked()`), the refusal, the withdrawal, both cancellations, the return and
  the holiday refund. The approval moves nothing.
- `ews_leave_balances.carry_cap DECIMAL(8,2) NULL` (the most HR lets through) and `carry_extra DECIMAL(8,2) NOT NULL DEFAULT 0` (days on top), made by `ensure_leave_schema()`;
  `ews_schema_target()` is 3.31.234. A balance is made without naming them, so a site where they could not be added yet still opens the new year; HR's own number and the list need them. Going back to an older version is safe.
- **Two at once.** The older year's row is always locked first, then the next one. `make()` and HR's saves lock the year before, then write. HR's saves also hold the employee's leave lock.
  A decision and a withdrawal hold no such lock, so the row locks are what counts.
- **A lost connection:** all of it is inside `WholeSave::run()`, as the rest of a leave (docs/tasks/leave-atomic.md).

## Looked at and not done
- Moving the stored number by the days that moved, whatever it is: 2 days asked and refused raised HR's 3 to 5, and lowered an 8 to 6 (the review found it).
- Setting every balance to the rule's figure at the first change: balances from before, wrong or on purpose, would change without anybody deciding.
- Working them out when they are read: nine places read a balance, and two of them write by a condition on it.
- Fixing them once on 1 January: January leaves are asked in December, and December's are decided in January.

## Not covered
- An employee without a balance for the old year carries nothing, as before, unless HR writes the days.
- A balance made for a year after the next one's exists; "Deduct" switched on while a leave waits.
- Balances that R47 damaged before (16 + 5 for 21 + 5) match the rule, so the list cannot show them. The release note asks HR to look at the ones they edited.

## Questions for the owner (nothing waits for them)
1. Old days that a leave of the new year already uses: refused, HR decides (built). Or let the new year go below zero?
2. An employee whose old year was never opened carries nothing. Keep?
3. Balances that were wrong before: HR decides one by one (built). Or set all of them by the rule at once?
4. Carried days HR wrote by hand: fewer than the rule are a ceiling, more are on top of the rule (built). Agreed?

## Tests
`tests/unit/CarryRulesTest.php`, `CarryServiceTest.php`, `LeaveReturnServiceTest.php` (a cancellation with Leave return off), `tests/e2e_leave_carry.py`.
