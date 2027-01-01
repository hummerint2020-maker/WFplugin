<?php
/**
 * The two stores of "Work on a day off" on the real database (3.31.237; docs/tasks/work-on-day-off.md §5.1): temporary copies of the
 * installed tables, so nothing of the site is touched. Run with wp eval-file (CI's MySQL; SQLite works too).
 */
use WorkforceOne\DayOffWork\Data\DayOffWorkSchema;
use WorkforceOne\DayOffWork\Data\WordPressDayOffRequestStore;
use WorkforceOne\DayOffWork\Data\WordPressSubstituteDayStore;

global $wpdb;
$check = static function ($condition, $message) {
    if (!$condition) throw new RuntimeException($message);
    echo "PASS {$message}\n";
};
$prefix = $wpdb->prefix . 'dow_contract_';
$like = true;
foreach (['ews_day_off_requests', 'ews_substitute_days'] as $t) $like = $like && $wpdb->query("CREATE TEMPORARY TABLE {$prefix}{$t} LIKE {$wpdb->prefix}{$t}") !== false;
if (!$like) {   // SQLite: the schema class's own CREATE, dropped at the end
    $db0 = clone $wpdb;
    $db0->prefix = $prefix;
    DayOffWorkSchema::create($db0);
    register_shutdown_function(static function () use ($wpdb, $prefix) { foreach (['ews_day_off_requests', 'ews_substitute_days'] as $t) $wpdb->query("DROP TABLE IF EXISTS {$prefix}{$t}"); });
}
$check($wpdb->get_var("SELECT COUNT(*) FROM {$prefix}ews_substitute_days") === '0', 'contract tables ready (' . ($like ? 'copied from the installed schema' : 'the schema class, SQLite') . ')');
$db = clone $wpdb;
$db->prefix = $prefix;

/* ---- the requests */
$s = new WordPressDayOffRequestStore($db);
$add = static function (int $e, string $date, string $status = 'pending', array $more = []) use ($s): int {
    return $s->insert($more + ['employee_id' => $e, 'work_date' => $date, 'start_time' => '09:00', 'end_time' => '15:00', 'schedule_type' => 'Office', 'reason' => 'جرد المخزن', 'source' => 'employee', 'requested_by' => 3, 'status' => $status,
        'reward' => 'day', 'min_minutes' => 240, 'expire_days' => 60, 'decision_note' => '', 'requested_at' => '2027-01-01 10:00:00', 'open_key' => in_array($status, ['asked', 'pending', 'approved'], true) ? "$e|$date" : null]);
};
$a = $add(5, '2027-01-08');
$r = $s->find($a);
$check($a > 0 && $r->reason === 'جرد المخزن' && $r->start_time === '09:00:00' && $r->outcome === null && $r->settled_at === null && $s->find(99999) === null, 'insert() and find(): the row as it was given, null when there is none');
$check($add(5, '2027-01-08') === 0 && $s->lastWasDuplicate(), 'a second live request for the same person and day is refused by the UNIQUE open_key');
$check($add(5, '2027-01-08', 'rejected') > 0 && $add(5, '2027-01-08', 'rejected') > 0 && !$s->lastWasDuplicate(), '...closed ones can be there many times');
$check($s->claim($a, ['asked'], ['status' => 'approved']) === 0 && $s->find($a)->status === 'pending', 'claim(): not from this state, 0 rows');
$check($s->claim($a, ['pending'], ['status' => 'approved', 'decided_by' => 4, 'decided_at' => '2027-01-02 10:00:00']) === 1 && $s->claim($a, ['pending'], ['status' => 'rejected']) === 0 && $s->find($a)->status === 'approved', '...one decision wins');
$check($s->approvedOn(5, '2027-01-08')->id === (string) $a && $s->approvedOn(5, '2027-01-09') === null && $s->approvedOn(6, '2027-01-08') === null, 'approvedOn(): this person and this day');
$b = $add(6, '2027-01-09', 'approved');
$c = $add(7, '2027-01-20', 'asked', ['source' => 'manager', 'requested_by' => 9]);
$ids = static function ($rows) { return array_map(static function ($x) { return (int) $x->id; }, (array) $rows); };
$check($ids($s->approvedBetween(null, '2027-01-01', '2027-01-31')) === [$a, $b] && $ids($s->approvedBetween([6], '2027-01-01', '2027-01-31')) === [$b] && $s->approvedBetween([], '2027-01-01', '2027-01-31') === [], 'approvedBetween(): everybody, some, nobody');
$check($ids($s->liveBetween([5, 6, 7], '2027-01-08', '2027-01-09')) === [$a, $b] && $ids($s->liveBetween([7], '2027-01-20', '2027-01-20')) === [$c] && $s->liveBetween([], '2027-01-08', '2027-01-09') === [], 'liveBetween(): asked, waiting and approved');
$check($ids($s->askedBy(9, 10)) === [$c] && count($s->ofEmployee(5, 10)) === 3 && count($s->ofEmployee(5, 2)) === 2, 'askedBy(), ofEmployee() and its limit');
$check($ids($s->undecidedBefore('2027-01-21', 10)) === [$c] && $s->undecidedBefore('2027-01-20', 10) === [], 'undecidedBefore(): its own day is not over yet');
$check($ids($s->unsettledBefore('2027-01-09', 10)) === [$a], 'unsettledBefore()');
$s->claim($a, ['approved'], ['worked_minutes' => 120, 'outcome' => 'short', 'settled_at' => '2027-01-08 20:00:00']);
$check($s->unsettledBefore('2027-01-09', 10) === [] && $ids($s->notEarned('2027-01-01', null, 10)) === [$a] && $s->notEarned('2027-01-01', [6], 10) === [] && $s->notEarned('2027-01-09', null, 10) === [], '...a settled one leaves it; notEarned() lists it');
$check($ids($s->approvedFrom('2027-01-09', 10)) === [$b] && $s->openCounts('2027-01-09') == ['asked' => 1, 'pending' => 0, 'approved' => 1], 'approvedFrom(), openCounts()');
$check($ids($s->openFrom('2027-01-09', 10)) === [$b, $c] && $ids($s->openFrom('2027-01-09', 1)) === [$b] && $ids($s->openFrom('2027-01-08', 10)) === [$b, $c], 'openFrom(): the live ones from a day on, the nearest first; a settled one is not among them');
$check($s->claim($b, ['approved'], ['status' => 'cancelled', 'open_key' => null]) === 1 && $s->find($b)->open_key === null && $add(6, '2027-01-09') > 0, 'NULL is written as NULL: the day can be asked for again');

/* ---- the earned days */
$d = new WordPressSubstituteDayStore($db);
$earn = static function (int $e, int $req, string $to, string $state = 'free') use ($d): int {
    return $d->insert(['employee_id' => $e, 'request_id' => $req, 'worked_date' => '2026-12-04', 'worked_minutes' => 300, 'earned_at' => '2026-12-04 15:00:00', 'expires_on' => $to, 'state' => $state, 'to_check' => '', 'updated_at' => '2026-12-04 15:00:00']);
};
$x = $earn(5, 1, '2027-03-01');
$y = $earn(5, 2, '2027-01-20');
$z = $earn(6, 3, '2026-12-31');
$check($x > 0 && $y > 0 && $z > 0 && $earn(5, 1, '2027-03-01') === 0, 'one day a request: the second is refused by the UNIQUE request_id');
$check($ids($d->lockFree(5)) === [$y, $x] && $d->lockFree(7) === [], 'lockFree(): the nearest end first');
$check((int) $d->lockByRequest(2)->id === $y && $d->lockByRequest(77) === null, 'lockByRequest()');
$check($d->change($y, ['free'], ['state' => 'held', 'leave_request_id' => 40, 'leave_date' => '2027-01-11']) === 1 && $d->change($y, ['free'], ['state' => 'held', 'leave_request_id' => 41]) === 0, 'change(): a day is held by one leave');
$check($ids($d->lockOfLeave(40)) === [$y] && $d->lockOfLeave(41) === [], 'lockOfLeave()');
$check($d->free([5, 6, 7], '2027-01-02') === [5 => ['free' => 1, 'first' => '2027-03-01']] && $d->free([], '2027-01-02') === [], 'free(): not the held one, not one past its last day');
$check($d->free([6], '2026-12-31') === [6 => ['free' => 1, 'first' => '2026-12-31']] && $d->overdue('2026-12-31', 10) === [] && $ids($d->overdue('2027-01-01', 10)) === [$z], 'its last day is still good; the day after, it is overdue');
$check($ids($d->toRemind('2027-02-20', '2027-03-06', 10)) === [$x] && $d->change($x, ['free'], ['reminded_at' => '2027-02-20 10:00:00']) === 1 && $d->toRemind('2027-02-20', '2027-03-06', 10) === [], 'toRemind(): once');
$d->change($y, ['held'], ['state' => 'used', 'to_check' => 'hours']);
$t = $d->totals('2027-02-20', '2027-03-06', null);
$check($t == ['free' => 1, 'ending' => 1, 'check' => 1] && $d->totals('2027-02-20', '2027-03-06', [6]) == ['free' => 0, 'ending' => 0, 'check' => 0], 'totals(): ' . json_encode($t));
$p = $d->page(null, '', '2027-02-20', '2027-03-06', 2, 0);
$check($p['total'] === 3 && count($p['rows']) === 2 && (int) $p['rows'][0]->id === $y, 'page(): what HR should look at comes first');
$check($ids($d->page(null, 'check', '2027-02-20', '2027-03-06', 10, 0)['rows']) === [$y] && $ids($d->page([5], 'ending', '2027-02-20', '2027-03-06', 10, 0)['rows']) === [$x] && $d->page([], '', '2027-02-20', '2027-03-06', 10, 0)['total'] === 0, '...by state, by people, and nobody');
$check((int) $db->get_var("SELECT COUNT(*) FROM {$wpdb->prefix}ews_day_off_requests WHERE reason='جرد المخزن'") === 0, 'the stores followed the prefix of their connection: the site\'s tables are untouched');
echo "work on a day off stores: all passed\n";
$zz = $earn(6, 97, '2027-06-01');
$check($d->expire($zz, '2027-01-01', '2027-01-01 01:00:00') === 0 && $d->find($zz)->state === 'free' && $d->expire($zz, '2027-06-02', '2027-06-02 01:00:00') === 1 && $d->find($zz)->state === 'expired', 'expire(): not a day HR gave more time meanwhile');
