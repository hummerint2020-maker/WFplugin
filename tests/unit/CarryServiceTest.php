<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Leave\CarryService;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\Clock;
use WorkforceOne\Tests\Fakes\MemoryLeaveReturnStore;
use WorkforceOne\Tests\Fakes\MemoryWholeSave;

require_once __DIR__ . '/Fakes/MemoryWholeSave.php';
require_once __DIR__ . '/Fakes/MemoryLeaveReturnStore.php';

/** Days carried into the next leave year follow the year they came from (3.31.233, docs/tasks/leave-carry.md): the writes, their order and what is refused. */
final class CarryServiceTest extends TestCase
{
    /** @var MemoryLeaveReturnStore */
    private $store;
    /** @var MemoryWholeSave */
    private $tx;
    /** @var object */
    private $audit;
    /** @var object */
    private $type;

    protected function setUp(): void
    {
        $this->store = new MemoryLeaveReturnStore();
        $this->tx = new MemoryWholeSave();
        $this->audit = new class implements AuditLog {
            public $rows = [];
            public function record(string $action, string $entity, int $entityId, string $details): void { $this->rows[] = [$action, $entityId, $details]; }
        };
        $this->type = $this->store->types[2] = (object) ['id' => '2', 'name' => 'Annual', 'annual_entitlement' => '21.00', 'deduct_balance' => '1', 'kind' => 'planned', 'carry_mode' => 'all', 'carry_max' => '0.00'];
    }

    private function service(): CarryService
    {
        return new CarryService($this->store, $this->store, $this->tx, $this->audit, new class implements Clock { public function now(): string { return '2026-12-31 10:00:00'; } });
    }

    private function year(int $year, float $total, float $used = 0.0, float $pending = 0.0, float $carried = 0.0): object
    {
        $id = count($this->store->balances) + 1;
        return $this->store->balances[$id] = (object) ['id' => (string) $id, 'employee_id' => '3', 'leave_type_id' => '2', 'leave_year' => (string) $year, 'entitlement' => $total, 'used' => $used, 'pending' => $pending, 'carried' => $carried, 'carry_cap' => null, 'carry_extra' => '0'];
    }

    public function testDaysTakenFromLastYearLeaveTheNextOne(): void
    {
        $this->year(2026, 21, 11, 5);
        $n = $this->year(2027, 31, 0, 2, 10);
        $this->assertSame(['code' => '', 'added' => -5.0], $this->service()->moved($this->type, 1, -5.0, 'leave #12', true));
        $this->assertSame([5.0, 26.0], [$n->carried, $n->entitlement]);
        $this->assertSame([['leave_carry_lowered', 2, 'leave #12: 2026 → 2027 -5 carried (10 → 5, total 31 → 26)']], $this->audit->rows);
        $this->assertSame(['2026', '2027', '2028'], $this->store->locked);   // the older year first, always
        $this->assertSame([], $this->tx->log);   // in the caller's transaction
    }

    public function testAThirdYearFollowsByWhatReallyChanged(): void
    {
        $this->year(2026, 21, 16);
        $this->year(2027, 26, 0, 0, 5);
        $this->year(2028, 47, 0, 0, 26);
        $this->assertSame(-0.0 + 0.0, $this->service()->moved($this->type, 1, 0.0, 'x')['added']);
        $this->store->balances[1]->used = 19.0;
        $this->service()->moved($this->type, 1, -3.0, 'x');
        $this->assertSame([2.0, 23.0, 23.0, 44.0], [$this->store->balances[2]->carried, $this->store->balances[2]->entitlement, $this->store->balances[3]->carried, $this->store->balances[3]->entitlement]);
    }

    public function testDaysAlreadyUsedInTheNextYearAreNotTakenTwice(): void
    {
        $this->year(2026, 21, 11, 5);
        $n = $this->year(2027, 31, 28, 0, 10);
        $this->assertSame('carry_used', $this->service()->moved($this->type, 1, -5.0, 'x', true)['code']);
        $this->assertSame([10.0, []], [$n->carried, $this->audit->rows]);
        // HR lowering last year on purpose is not refused: the next year goes below zero, and shows it.
        $this->assertSame('', $this->service()->moved($this->type, 1, -5.0, 'x')['code']);
        $this->assertSame(5.0, $n->carried);
    }

    /** HR's number where the choice saved with it no longer gives it: it is taken as it is, never jumped away from. */
    public function testHrsNumberIsNeverRaisedByDaysTaken(): void
    {
        // Written while last year had no balance (the rule gave 0): 5 "on top". Then last year's balance is made, with a day taken.
        $this->year(2026, 21, 0, 1);
        $n = $this->year(2027, 26, 0, 0, 5);
        $n->carry_extra = '5';
        $this->assertSame(['code' => '', 'added' => 0.0], $this->service()->moved($this->type, 1, -1.0, 'x', true));
        $this->assertSame([5.0, 5.0, 0.0], [$n->carried, $n->carry_cap, $n->carry_extra]);
        // Written while the type carried nothing, and the limit raised since.
        foreach ([['all', 0, 10.0, 3.0, 3.0], ['max', 10, 15.0, 8.0, 3.0]] as [$mode, $max, $left, $carried, $extra]) {
            $this->setUp();
            $this->type->carry_mode = $mode;
            $this->type->carry_max = $max;
            $y = $this->year(2026, 21, 21 - $left, 1);
            $n = $this->year(2027, 21 + $carried, 0, 0, $carried);
            $n->carry_extra = $extra;
            $this->service()->moved($this->type, 1, -1.0, 'x', true);
            $this->assertSame($carried, $n->carried);
            $y->pending = 0.0;
            $this->service()->moved($this->type, 1, 1.0, 'x');
            $this->assertSame($carried, $n->carried);
        }
    }

    /** HR lets 3 days through and 3 are left: changing the year's own days leaves the 3 HR's. */
    public function testAChoiceThatEqualsTheRuleTodayStays(): void
    {
        $y = $this->year(2026, 21, 18);
        $n = $this->year(2027, 24, 0, 0, 3);
        $n->carry_cap = 3.0;
        $this->assertSame('', $this->service()->setByHr(3, $this->type, 2027, 22.0, '3', 3.0, 3.0, 'x'));
        $this->assertSame([25.0, 3.0], [$n->entitlement, $n->carry_cap]);
        $y->used = 11.0;
        $this->service()->moved($this->type, 1, 7.0, 'x');
        $this->assertSame(3.0, $n->carried);
    }

    /** A site whose table has no columns for HR's choice yet: what needs none of them works. */
    public function testATableWithoutTheNewColumns(): void
    {
        $this->year(2026, 21, 16);
        $n = $this->year(2027, 26, 0, 0, 5);
        unset($n->carry_cap, $n->carry_extra);
        $this->assertSame('', $this->service()->setByHr(3, $this->type, 2027, 22.0, '5', 5.0, 5.0, 'x'));
        $this->assertSame([27.0, false], [$n->entitlement, property_exists($n, 'carry_cap')]);
    }

    public function testATypeThatCarriesNothingReadsNothing(): void
    {
        $this->type->carry_mode = 'none';
        $this->year(2026, 21, 16);
        $this->year(2027, 26, 0, 0, 5);
        $this->assertSame(['code' => '', 'added' => 0.0], $this->service()->moved($this->type, 1, -3.0, 'x', true));
        $this->assertSame([[], []], [$this->store->locked, $this->store->log]);
    }

    public function testWhatCannotBeReadOrWrittenIsNotSaved(): void
    {
        $this->year(2026, 21, 16);
        $this->year(2027, 31, 0, 0, 10);
        foreach (['lock', 'read', 'moveCarried'] as $fail) {
            $this->store->fail = $fail;
            $this->assertSame('save', $this->service()->moved($this->type, 1, -5.0, 'x')['code'], $fail);
        }
        $this->assertSame([], $this->audit->rows);
    }

    public function testANewYearIsMadeUnderLastYearsLock(): void
    {
        $this->year(2026, 25, 16, 2, 4);   // 21 of its own, 7 left
        $r = $this->service()->make(3, $this->type, 2027);
        $this->assertSame([28.0, 7.0], [$r->entitlement, $r->carried]);
        $this->assertSame(['begin', 'commit'], $this->tx->log);
        $this->assertSame('2026', $this->store->locked[0]);
        $this->assertSame([21.0, 0.0], [$this->service()->make(3, $this->type, 2030)->entitlement, $this->store->balances[3]->carried]);   // only the year just before is carried
        $this->assertSame(21.0, $this->service()->make(4, $this->type, 2027)->entitlement);   // the first one ever
        $this->store->fail = 'read';
        $this->assertNull($this->service()->make(5, $this->type, 2027));
    }

    /** R47: 26 = 21 + 5 carried; HR writes 21. */
    public function testHrIsAskedAboutTheCarriedDays(): void
    {
        $this->year(2026, 21, 16);
        $n = $this->year(2027, 26, 2, 0, 5);
        $this->assertSame('carry_ask', $this->service()->setByHr(3, $this->type, 2027, 21.0, null, null, null, 'Sara / Annual'));
        $this->assertSame([26.0, 5.0, [], ['begin', 'rollback']], [$n->entitlement, $n->carried, $this->audit->rows, $this->tx->log]);
        $this->assertSame('', $this->service()->setByHr(3, $this->type, 2027, 25.0, '5', 5.0, 5.0, 'Sara / Annual'));
        $this->assertSame([30.0, 5.0, null, 0.0], [$n->entitlement, $n->carried, $n->carry_cap, $n->carry_extra]);
        $this->assertSame('Sara / Annual 2027: days of the year 21 → 25, carried 5 → 5 (by the rule), total 26 → 30', $this->audit->rows[0][2]);
        $this->assertSame('', $this->service()->setByHr(3, $this->type, 2027, 25.0, '8', 5.0, 5.0, 'Sara / Annual'));
        $this->assertSame([33.0, 8.0, null, 3.0], [$n->entitlement, $n->carried, $n->carry_cap, $n->carry_extra]);
        $this->assertStringContainsString('carried 5 → 8 (written by HR; the rule gives 5)', $this->audit->rows[1][2]);
        $this->assertSame(['leave_balance', 2], $this->tx->about);
        // Only the year's days: HR's 3 on top stay, and a number nobody checked is not made HR's.
        $this->assertSame('', $this->service()->setByHr(3, $this->type, 2027, 24.0, '8', 5.0, 8.0, 'Sara / Annual'));
        $this->assertSame([32.0, 3.0], [$n->entitlement, $n->carry_extra]);
        $n->carry_extra = 0.0;
        $this->service()->setByHr(3, $this->type, 2027, 23.0, '8', 5.0, 8.0, 'Sara / Annual');
        $this->assertSame([31.0, 0.0], [$n->entitlement, $n->carry_extra]);
        $this->assertStringContainsString('carried 8 → 8 (as they were; the rule gives 5)', $this->audit->rows[3][2]);
    }

    public function testHrMakesAYearAndChangesLastYears(): void
    {
        $this->year(2026, 21, 16);
        $this->assertSame('', $this->service()->setByHr(3, $this->type, 2027, 22.0, '5', 5.0, null, 'Sara / Annual'));
        $this->assertSame([27.0, 5.0], [$this->store->balances[2]->entitlement, $this->store->balances[2]->carried]);
        $this->assertSame('', $this->service()->setByHr(3, $this->type, 2026, 24.0, '', null, null, 'Sara / Annual'));
        $this->assertSame([24.0, 30.0, 8.0], [$this->store->balances[1]->entitlement, $this->store->balances[2]->entitlement, $this->store->balances[2]->carried]);
        $this->assertSame('leave_carry_topped_up', $this->audit->rows[2][0]);
        $this->store->fail = 'write';
        $this->assertSame('save', $this->service()->setByHr(3, $this->type, 2027, 1.0, '5', null, null, 'x'));
    }

    public function testTheBalancesToCheckAndHrsAnswers(): void
    {
        $this->year(2026, 21, 16);
        $n = $this->year(2027, 31, 4, 0, 10);
        $this->year(2028, 48, 0, 0, 27);
        $s = $this->service();
        $this->assertSame([['id' => 2, 'employee' => 'E3', 'type' => 'T2', 'left' => 5.0, 'carried' => 10.0, 'rule' => 5.0, 'after' => 22.0]], $s->differences([$this->type], 2027));
        $this->assertSame([], $s->differences([(object) (['deduct_balance' => '0'] + (array) $this->type)], 2027));
        $this->assertSame([], $s->differences([(object) (['carry_mode' => 'none'] + (array) $this->type)], 2027));
        $this->assertSame('', $s->settle($s->balance(2), true, 'Sara / Annual'));
        $this->assertSame([26.0, 5.0, 22.0], [$n->entitlement, $n->carried, $this->store->balances[3]->carried]);
        $this->assertSame(['leave_carry_set', 2, 'Sara / Annual 2027: carried 10 → 5 (by the rule), total 31 → 26'], $this->audit->rows[0]);
        $this->assertSame([], $s->differences([$this->type], 2027));
        $n->carried = 9.0;
        $this->assertSame('', $s->settle($s->balance(2), false, 'Sara / Annual'));
        $this->assertSame([[], 9.0, 'leave_carry_kept'], [$s->differences([$this->type], 2027), $n->carried, $this->audit->rows[2][0]]);
        $this->type->carry_mode = 'none';   // switched while the list was open: the days carried before stay
        $this->assertSame(['gone', 9.0], [$s->settle($s->balance(2), true, 'x'), $n->carried]);
        $this->type->carry_mode = 'all';
        unset($this->store->balances[1]);
        $this->assertSame('gone', $s->settle($s->balance(2), true, 'x'));
    }
}
