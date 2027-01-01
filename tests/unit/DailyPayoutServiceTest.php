<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WorkforceOne\DailyWorkers\PayoutPorts;
use WorkforceOne\DailyWorkers\PayoutService;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Tests\Fakes\MemoryPayoutStore;
use WorkforceOne\Tests\Fakes\MemoryWholeSave;

require_once __DIR__ . '/Fakes/MemoryPayoutStore.php';
require_once __DIR__ . '/Fakes/MemoryWholeSave.php';

/** Paying a period, cancelling a payout and replacing its photo (3.31.236, docs/tasks/daily-worker-payouts.md). */
final class DailyPayoutServiceTest extends TestCase
{
    private const SITE = ['id' => 5, 'name' => 'Tower', 'mode' => 'foreman', 'period' => 'weekly', 'week_start' => 6, 'start' => null, 'end' => null, 'rest' => [5]];
    private const WEEK = ['2026-12-19', '2026-12-20', '2026-12-21', '2026-12-22', '2026-12-23', '2026-12-24'];   // Saturday to Thursday; Friday is a rest day

    /** @var MemoryPayoutStore */ private $store;
    /** @var MemoryWholeSave */ private $save;
    /** @var object */ private $ports;
    /** @var PayoutService */ private $pay;

    protected function setUp(): void
    {
        $this->store = new MemoryPayoutStore();
        $this->save = new MemoryWholeSave();
        $this->ports = new class implements PayoutPorts, AuditLog {
            public $log = []; public $today = '2026-12-28'; public $ready = true; public $lost = false; public $busy = false; public $held = false; public $actor = 3;
            public function now(): string { return $this->today . ' 12:00:00'; }
            public function today(): string { return $this->today; }
            public function actorId(): int { return $this->actor; }
            public function schemaReady(): bool { return $this->ready; }
            public function complete(callable $read) { $x = $read(); return $this->lost ? null : $x; }
            public function lock(callable $fn, array $busy) { if ($this->busy) return $busy; $this->held = true; try { return $fn(); } finally { $this->held = false; } }
            public function record(string $a, string $e, int $id, string $d): void { $this->log[] = [$a, $e, $id, $d]; }
        };
        $this->pay = new PayoutService($this->store, $this->save, $this->ports, $this->ports);
        $id = 0;
        foreach (self::WEEK as $d) {
            $this->store->sheetDays[] = $d;
            foreach ([1 => 300.0, 2 => 400.0] as $w => $rate) {
                $id++;
                $this->store->days[$id] = ['id' => $id, 'worker_id' => $w, 'name' => 'W' . $w, 'trade' => 'Helper', 'location_id' => 5, 'work_date' => $d, 'mark' => 'in', 'extra_hours' => 0.0, 'daily_rate' => $rate, 'amount' => $rate, 'payout_id' => null];
            }
        }
        foreach ([1, 2] as $w) $this->store->moved[] = ['id' => $w, 'worker' => $w, 'site' => 5, 'from' => '2026-11-01'];
    }

    private function seal(string $date = '2026-12-19'): string { return (string) $this->pay->view(self::SITE, $date)['seal']; }

    public function test_a_whole_week_is_paid_without_a_question(): void
    {
        $this->store->advances[] = ['worker_id' => 1, 'location_id' => 5, 'amount' => 500, 'given_on' => '2026-12-20'];
        $v = $this->pay->view(self::SITE, '2026-12-22');
        $this->assertSame(['2026-12-19', '2026-12-25', 4200.0, 500.0, 3700.0], [$v['start'], $v['end'], $v['amount'], $v['advance'], $v['net']]);
        $this->assertSame(['rest'], array_column($v['items'], 'kind'));
        $this->assertSame(['id' => 1], $this->pay->pay(self::SITE, '2026-12-22', 'a.jpg', '', false));
        $this->assertSame(['begin', 'commit'], $this->save->log);
        $this->assertSame(['daily_site', 5], $this->save->about);
        $this->assertCount(12, $this->store->paidDays(1));
        $this->assertSame([300.0, 400.0], array_column($this->store->lines, 'rate'));
        $this->assertSame('Payout recorded: Tower 2026-12-19 – 2026-12-25', $this->ports->log[0][3]);
        $this->assertSame(['error' => 'paid'], $this->pay->pay(self::SITE, '2026-12-24', 'b.jpg', '', true));
        $this->assertSame([1 => 0.0], $this->pay->advancesLeft([1], '2026-12-31'));
    }

    public function test_a_hole_asks_and_the_yes_is_about_what_was_seen(): void
    {
        unset($this->store->sheetDays[3], $this->store->days[7], $this->store->days[8]);
        $seal = $this->seal();
        $this->assertSame(['error' => 'ask'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', $seal, false));
        $this->assertSame(['error' => 'ask'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true));
        $this->store->days[1]['amount'] = 150.0;   // HR corrected a day while the page was open
        $this->store->days[1]['mark'] = 'half';
        $this->assertSame(['error' => 'changed'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', $seal, true));
        $this->assertSame([], $this->store->payouts);
        $this->assertSame(['id' => 1], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', $this->seal(), true));
        $this->assertStringContainsString('locked without: 2026-12-22 no sheet', $this->ports->log[0][3]);
    }

    public function test_nothing_is_paid_on_figures_that_could_not_be_read(): void
    {
        $this->ports->lost = true;
        $this->assertNull($this->pay->view(self::SITE, '2026-12-19'));
        $this->assertSame(['error' => 'unread'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true));
        $this->ports->lost = false;
        $this->ports->ready = false;   // the plugin's tables are not up to date: said on the page before the money is handed out
        $this->assertSame('update', $this->pay->openYet(self::SITE, '2026-12-25'));
        $this->assertSame([['error' => 'update'], ['error' => 'update'], 'update'], [$this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true), $this->pay->cancel(1, 'Tower', 'x', 'none', []), $this->pay->replacePhoto(1, 'Tower', 'b.jpg', 'x')]);
        $this->ports->ready = true;
        $this->ports->busy = true;
        $this->assertSame(['error' => 'busy'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true));
        $this->assertSame([], $this->save->log);
    }

    public function test_a_period_that_is_not_over_is_not_paid(): void
    {
        $this->ports->today = '2026-12-24';
        $this->assertSame(['error' => 'open'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true));
        $this->ports->today = '2026-12-25';
        $this->assertSame(['error' => 'open_today'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true));
        $this->assertSame('', $this->pay->openYet(['mode' => 'self'] + self::SITE, '2026-12-25'));
        $this->store->days = [];
        $this->ports->today = '2026-12-28';
        $this->assertSame(['error' => 'nothing'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', $this->seal(), true));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusals')]
    public function test_a_write_that_is_refused_keeps_nothing(string $refuse, bool $paid): void
    {
        if ($paid) $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true);
        $this->store->refuse = $refuse;
        $r = $paid ? ($refuse === 'photo' ? ['error' => $this->pay->replacePhoto(1, 'Tower', 'b.jpg', 'x')] : $this->pay->cancel(1, 'Tower', 'x', 'all', [])) : $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true);
        $this->assertSame(['error' => 'save'], $r);
        $this->assertSame('rollback', end($this->save->log));
    }

    /** @return array<string,array{0:string,1:bool}> */
    public static function refusals(): array
    {
        return ['payout' => ['payout', false], 'line' => ['line', false], 'days' => ['days', false], 'cancel' => ['cancel', true], 'open' => ['open', true], 'advance' => ['advance', true], 'photo' => ['photo', true]];
    }

    public function test_a_commit_nobody_heard_of_is_not_called_paid(): void
    {
        $this->save->answer = 'save';
        $this->assertSame(['error' => 'save'], $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true));
    }

    public function test_cancelling_owes_the_advances_again_and_takes_back_what_was_handed_over(): void
    {
        $this->store->advances[] = ['worker_id' => 1, 'location_id' => 5, 'amount' => 500, 'given_on' => '2026-12-20'];
        $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true);
        $this->assertSame(['error' => 'cancel_reason'], $this->pay->cancel(1, 'Tower', ' ', 'all', []));
        $this->assertSame(['error' => 'handed'], $this->pay->cancel(1, 'Tower', 'x', '', []));
        $this->assertSame(['error' => 'handed'], $this->pay->cancel(1, 'Tower', 'x', 'some', [99]));
        $this->assertSame(['error' => 'access'], $this->pay->cancel(8, 'Tower', 'x', 'all', []));
        $this->ports->actor = 9;
        $this->assertSame(1, $this->pay->cancel(1, 'Tower', 'a day was missing', 'some', [1, 99])['payout']->id);
        $this->assertSame([], $this->store->paidDays(1));
        $given = end($this->store->advances);
        $this->assertSame([1, 1300.0, '2026-12-19', 1], [$given['worker_id'], $given['amount'], $given['given_on'], $given['from_payout']]);
        $this->assertSame('Payout DW-2026-001 cancelled: Tower 2026-12-19 – 2026-12-25; money handed to 1 of 2 — a day was missing', $this->ports->log[1][3]);
        $v = $this->pay->view(self::SITE, '2026-12-19');
        $this->assertSame([1 => 0.0, 2 => 2400.0], array_map(static function ($l) { return $l['net']; }, $v['lines']));
        $this->assertSame(['error' => 'cancelled'], $this->pay->cancel(1, 'Tower', 'x', 'none', []));
        $this->assertSame('cancelled', $this->pay->replacePhoto(1, 'Tower', 'b.jpg', 'x'));
        $this->assertSame('2026-12-19', $this->pay->unpaidBefore(self::SITE, '2026-12-26')[0]['start']);
    }

    public function test_who_recorded_it_may_cancel_it_and_it_is_written_down(): void
    {
        $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true);
        $this->pay->cancel(1, 'Tower', 'x', 'none', []);
        $this->assertStringContainsString('cancelled by who recorded it', $this->ports->log[1][3]);
        $this->assertSame([], $this->store->advances);
    }

    public function test_the_later_of_two_over_the_same_days_goes_first(): void
    {
        foreach ([[1, '2026-12-19'], [2, '2026-12-22']] as [$id, $start]) $this->store->payouts[$id] = (object) ['id' => $id, 'location_id' => 5, 'period_start' => $start, 'period_end' => '2026-12-25', 'cancel_slot' => 0, 'paid_by' => 1, 'photo_key' => 'k'];
        $this->assertSame(['error' => 'overlap', 'other' => 'DW-2026-002'], $this->pay->cancel(1, 'Tower', 'x', 'none', []));
        $this->assertArrayHasKey('payout', $this->pay->cancel(2, 'Tower', 'x', 'none', []));
        $this->assertArrayHasKey('payout', $this->pay->cancel(1, 'Tower', 'x', 'none', []));
    }

    public function test_the_old_photos_are_kept_in_order(): void
    {
        $this->pay->pay(self::SITE, '2026-12-19', 'a.jpg', '', true);
        $this->assertSame('reason', $this->pay->replacePhoto(1, 'Tower', 'b.jpg', ''));
        $this->assertSame('', $this->pay->replacePhoto(1, 'Tower', 'b.jpg', 'موقع تاني'));
        $this->assertSame('', $this->pay->replacePhoto(1, 'Tower', 'c.jpg', 'blurred'));
        $this->assertSame(['a.jpg', 'b.jpg'], array_column(PayoutService::photosBefore($this->store->payouts[1]), 'key'));
        $this->assertSame('موقع تاني', PayoutService::photosBefore($this->store->payouts[1])[0]['why']);
        $this->assertSame('c.jpg', $this->store->payouts[1]->photo_key);
    }
}
