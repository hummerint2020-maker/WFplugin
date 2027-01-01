<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WorkforceOne\Payroll\AdjustmentStore;
use WorkforceOne\Payroll\CarriedDifference;
use WorkforceOne\Payroll\ClosedMonthCarry;
use WorkforceOne\Payroll\ClosedMonthPorts;
use WorkforceOne\Platform\AuditLog;

/** A change made after its payroll month was closed (3.31.235, docs/tasks/leave-closed-month.md). */
final class ClosedMonthCarryTest extends TestCase
{
    /** @var object */
    private $w;

    protected function setUp(): void
    {
        $this->w = new class implements AdjustmentStore, ClosedMonthPorts, AuditLog {
            /** @var list<string>|null */ public $closed = ['2026-11', '2026-12'];
            /** @var array<string,mixed> "employee month" => the pays read, in order */ public $pay = [];
            public $rows = []; public $log = []; public $locked = 0; public $held = false; public $busy = false; public $ready = true; public $reads = 0; public $refuse = false; public $lost = false; public $paid = true; public $slip = false;
            public function thisMonth(): string { return '2027-01'; }
            public function now(): string { return '2027-01-08 10:00:00'; }
            public function actorId(): int { return 7; }
            public function name(int $e): string { return 'P' . $e; }
            public function closedMonths(string $f, string $t): ?array {
                $this->reads++;
                return $this->closed === null ? null : array_values(array_filter($this->closed, static function ($m) use ($f, $t) { return $m >= substr($f, 0, 7) && $m <= substr($t, 0, 7); }));
            }
            public function pay(int $e, string $m) { $k = "$e $m"; return count($this->pay[$k]) > 1 ? array_shift($this->pay[$k]) : $this->pay[$k][0]; }
            public function paidIn(int $e, string $m): ?bool { return $this->paid; }
            public function hasPayslip(int $e, string $m): ?bool { return $this->slip; }
            public function schemaReady(): bool { return $this->ready; }
            public function lock(callable $fn, string $busy, int $wait) { if ($this->busy) return $busy; $this->locked++; $this->held = true; try { return $fn(); } finally { $this->held = false; } }
            public function closedAfter(string $m): ?array { return $this->lost ? null : array_values(array_filter($this->closed, static function ($x) use ($m) { return $x > $m; })); }
            public function reasons(int $e, string $b): ?array { return array_values(array_map(static function ($r) { return $r[4]; }, array_filter($this->rows, static function ($r) use ($e, $b) { return $r[0] === $e && strpos($r[4], $b) === 0; }))); }
            public function add(int $e, string $m, string $k, float $a, string $r, int $by, string $at): bool { if ($this->refuse) return false; $this->rows[] = [$e, $m, $k, $a, $r]; return true; }
            public function record(string $action, string $entity, int $id, string $details): void { $this->log[] = $details; }
        };
    }

    private function service(): ClosedMonthCarry
    {
        return new ClosedMonthCarry($this->w, $this->w, $this->w);
    }

    /** @return mixed the change's answer: true, or what stopped it */
    private function change(ClosedMonthCarry $s, array $days, string $kind, int $id = 0)
    {
        return $s->guarded($days, static function () use ($s, $days, $kind, $id) {
            $b = $s->before($days);
            return $b !== null && $s->carry($b, $kind, $id) ? true : 'refused';
        });
    }

    public function testThisMonthReadsAndLocksNothing(): void
    {
        $s = $this->service();
        $this->assertTrue($this->change($s, [['employee' => 5, 'from' => '2027-01-01', 'to' => '2027-02-03']], 'leave', 41));
        $this->assertSame([0, 0, [], []], [$this->w->locked, $this->w->reads, $this->w->rows, $s->carried()]);
    }

    public function testAnOpenPastMonthOnlyTakesTheLock(): void
    {
        $this->w->closed = [];
        $this->assertTrue($this->change($this->service(), [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']], 'leave', 41));
        $this->assertSame([1, []], [$this->w->locked, $this->w->rows]);
    }

    public function testPlusGoesAsABonusToTheFirstOpenMonthWithNoAmountInTheLog(): void
    {
        $this->w->pay = ['5 2026-12' => [8400.0, 8400.0, 8700.0]];
        $s = $this->service();
        $this->assertTrue($this->change($s, [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']], 'leave', 41));
        $this->assertSame([[5, '2027-01', 'bonus', 300.0, 'Leave #41 (closed month 2026-12)']], $this->w->rows);
        $this->assertSame(['P5 2027-01: bonus — Leave #41 (closed month 2026-12)'], $this->w->log);
        $this->assertSame([['employee' => 5, 'from' => '2026-12', 'to' => '2027-01', 'paid' => true]], $s->carried());
    }

    public function testMinusTwoMonthsAndTheNextMonthsAlsoClosed(): void
    {
        $this->w->closed = ['2026-11', '2026-12', '2027-01'];
        $this->w->pay = ['5 2026-11' => [100.0, 100.0, 50.5], '5 2026-12' => [100.0, 100.0, 100.0]];
        $this->assertTrue($this->change($this->service(), [['employee' => 5, 'from' => '2026-11-29', 'to' => '2026-12-02']], 'leave_cancel', 9));
        $this->assertSame([[5, '2027-02', 'deduction', 49.5, 'Leave #9 cancelled (closed month 2026-11)']], $this->w->rows);
    }

    public function testNotPaidThatMonthCarriesNothing(): void
    {
        $this->w->pay = ['5 2026-12' => [null]];
        $this->assertTrue($this->change($this->service(), [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']], 'leave', 41));
        $this->assertSame([], $this->w->rows);
    }

    /** @dataProvider stops */
    public function testNothingIsSavedWhen(string $what, string $answer): void
    {
        $this->w->pay = ['5 2026-12' => [1.0, 1.0, 2.0]];
        switch ($what) {
            case 'busy': $this->w->busy = true; break;
            case 'months': $this->w->closed = null; break;
            case 'schema': $this->w->ready = false; break;
            case 'first': $this->w->pay['5 2026-12'] = [false]; break;
            case 'before': $this->w->pay['5 2026-12'] = [1.0, false]; break;
            case 'after': $this->w->pay['5 2026-12'] = [1.0, 1.0, false]; break;
            case 'target': $this->w->lost = true; break;
            case 'insert': $this->w->refuse = true; break;
        }
        $this->assertSame($answer, $this->change($this->service(), [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']], 'leave', 41));
        $this->assertSame([], $this->w->rows);
    }

    public static function stops(): array
    {
        return ['busy' => ['busy', 'payroll_busy'], 'months' => ['months', 'save'], 'schema' => ['schema', 'save'], 'first' => ['first', 'save'], 'before' => ['before', 'refused'], 'after' => ['after', 'refused'],
            'target' => ['target', 'refused'], 'insert' => ['insert', 'refused']];
    }

    public function testRefusedWithoutThePreparation(): void
    {
        $s = $this->service();
        $this->w->pay = ['5 2026-12' => [1.0]];
        $days = [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']];
        $this->assertNull($s->before($days));
        $this->change($s, $days, 'leave', 1);
        $this->assertNull($s->before($days), 'nor after it ended');
    }

    public function testARequestIsCarriedOnceAndADayAsOftenAsItChanges(): void
    {
        $days = [['employee' => 5, 'from' => '2026-12-27', 'to' => '2026-12-27']];
        foreach ([1, 2] as $_) {
            $this->w->pay = ['5 2026-12' => [1.0, 1.0, 2.0]];
            $this->change($this->service(), $days, 'overtime', 12);
            $this->w->pay = ['5 2026-12' => [1.0, 1.0, 3.0]];
            $this->change($this->service(), $days, 'day');
        }
        $this->assertSame(['Overtime #12 for 2026-12-27 (closed month 2026-12)', 'Sign In / Out of 2026-12-27, change 1 (closed month 2026-12)', 'Sign In / Out of 2026-12-27, change 2 (closed month 2026-12)'],
            array_column($this->w->rows, 4));
    }

    public function testARecordMovedToAnotherDayAndEmployee(): void
    {
        $this->w->pay = ['5 2026-12' => [10.0, 10.0, 4.0], '6 2026-11' => [10.0, 10.0, 13.0]];
        $this->assertTrue($this->change($this->service(), [['employee' => 5, 'from' => '2026-12-27', 'to' => '2026-12-27'], ['employee' => 6, 'from' => '2026-11-03', 'to' => '2026-11-03']], 'day'));
        $this->assertSame([[5, '2027-01', 'deduction', 6.0, 'Sign In / Out of 2026-12-27, change 1 (closed month 2026-12)'], [6, '2027-01', 'bonus', 3.0, 'Sign In / Out of 2026-11-03, change 1 (closed month 2026-11)']], $this->w->rows);
        $this->w->pay = ['5 2026-12' => [10.0, 10.0, 4.0]];
        $this->change($this->service(), [['employee' => 5, 'from' => '2026-12-27', 'to' => '2026-12-27'], ['employee' => 5, 'from' => '2026-12-28', 'to' => '2026-12-28']], 'day');
        $this->assertSame('Sign In / Out of 2026-12-28, change 1 (closed month 2026-12)', $this->w->rows[2][4], 'one difference for one month, under the new day');
    }

    public function testReopeningTakesBackOnlyItsOwnWords(): void
    {
        $row = static function ($id, $month, $reason) { return (object) ['id' => $id, 'employee_id' => 5, 'month' => $month, 'kind' => 'bonus', 'reason' => $reason]; };
        $m = CarriedDifference::matchCarried([
            $row(1, '2027-01', 'Leave #41 (closed month 2026-12)'), $row(2, '2027-02', 'Leave #41 cancelled (closed month 2026-12)'), $row(3, '2027-01', 'Overtime #12 for 2026-12-27 (closed month 2026-12)'),
            $row(4, '2027-01', 'Early leave #7 for 2026-12-27 (closed month 2026-12)'), $row(5, '2027-01', 'Sign In / Out of 2026-12-27, change 12 (closed month 2026-12)'),
            $row(6, '2027-01', 'Leave #41 (closed month 2026-11)'), $row(7, '2026-12', 'Leave #42 (closed month 2026-12)'), $row(8, '2027-01', 'Leave #41 (closed month 2026-12) paid by hand'),
            $row(9, '2027-01', 'Overtime #12 for 2026-11-27 (closed month 2026-12)'), $row(10, '2027-01', 'Leave #041 (closed month 2026-12)'), $row(11, '2027-01', 'Leave #5 bonus'),
            $row(12, '2027-01', 'Overtime #12 (closed month 2026-12)'), $row(13, '2027-01', 'Leave #4 for 2026-12-01 (closed month 2026-12)'), $row(14, '2027-01', "Leave #41 (closed month 2026-12)\n"),
        ], '2026-12');
        $ids = static function ($l) { return array_column($l, 'id'); };
        $this->assertSame([[1, 2, 3, 4, 5], [8, 9, 10, 12, 13, 14], ['2027-01', '2027-02']], [$ids($m['remove']), $ids($m['left']), $m['months']]);
        $this->assertSame(['leave' => 1, 'leave_cancel' => 1, 'overtime' => 1, 'early_leave' => 1, 'day' => 1], $m['kinds']);
        $this->assertSame('1 leave, 1 cancelled leave, 1 overtime request, 1 early leave request and 1 change of Sign In / Out records', CarriedDifference::said($m['kinds']));
        $this->assertSame('2 attendance corrections', CarriedDifference::said(['correction' => 2]));
        $this->assertSame(['leave' => 2], CarriedDifference::counts('leave.2,x.1,overtime.y,day'));
        $this->assertSame([], CarriedDifference::match([$row(1, '2027-01', 'Leave #41 (closed month 2026-12)')], [], '2026-12')['remove'], 'a correction matches only its own');
    }

    /** They left before the month the difference goes to: the row stays, and whoever saved it is told to settle it by hand. */
    public function testSomebodyWithNoPayInTheNextMonthIsSaidToBeSettledByHand(): void
    {
        $this->w->paid = false;
        $this->w->pay['5 2026-12'] = [1000.0, 1000.0, 1100.0];
        $s = $this->service();
        $this->assertTrue($this->change($s, [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']], 'leave', 41));
        $this->assertCount(1, $this->w->rows);
        $this->assertFalse($s->carried()[0]['paid']);
        $this->assertStringContainsString('settle it by hand', $this->w->log[0]);
    }

    /** Archived since without a last working day: the closed month has their payslip, and it cannot be worked out again. */
    public function testAPayslipThatCannotBeWorkedOutAgainIsSaidNotDropped(): void
    {
        $days = [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']];
        $this->w->pay['5 2026-12'] = [null];
        $s = $this->service();
        $this->assertTrue($this->change($s, $days, 'leave', 41));
        $this->assertSame([[], [], []], [$this->w->rows, $this->w->log, $s->carried()], 'never paid that month: nothing to say');
        $this->w->slip = true;
        $this->assertTrue($this->change($s, $days, 'leave', 41));
        $this->assertSame([], $this->w->rows);
        $this->assertSame([['employee' => 5, 'from' => '2026-12', 'to' => '', 'paid' => false]], $s->carried());
        $this->assertStringContainsString('settle it by hand', $this->w->log[0]);
    }

    /** Reading the closed months may make a missing table, which ends a transaction: once, under the lock, before it. */
    public function testTheClosedMonthsAreReadOnceUnderTheLock(): void
    {
        $this->w->pay['5 2026-12'] = [1000.0, 1000.0, 1100.0];
        $this->assertTrue($this->change($this->service(), [['employee' => 5, 'from' => '2026-12-10', 'to' => '2026-12-10']], 'leave', 41));
        $this->assertSame(1, $this->w->reads);
    }
}
