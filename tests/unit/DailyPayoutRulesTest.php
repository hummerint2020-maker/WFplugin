<?php
declare(strict_types=1);

use PHPUnit\Framework\TestCase;
use WorkforceOne\DailyWorkers\AdvanceRules;
use WorkforceOne\DailyWorkers\PayoutCheck;
use WorkforceOne\DailyWorkers\PayPeriods;
use WorkforceOne\DailyWorkers\RateRules;
use WorkforceOne\DailyWorkers\SiteRoster;
use WorkforceOne\Settings\DailyWorkerSettings;

/** The rules of a daily workers' payout (3.31.236, docs/tasks/daily-worker-payouts.md). */
final class DailyPayoutRulesTest extends TestCase
{
    private const WEEK = ['start' => '2027-01-02', 'end' => '2027-01-08'];   // Saturday to Friday

    public function testAPeriodWithNoPayout(): void
    {
        $this->assertSame(self::WEEK + ['payout' => 0], PayPeriods::stretch('2027-01-05', 'weekly', 6, []));
        $this->assertSame(['start' => '2027-01-05', 'end' => '2027-01-05', 'payout' => 0], PayPeriods::stretch('2027-01-05', 'daily', 6, []));
    }

    public function testADayBelongsToThePayoutThatCoversItWhateverTheSettingIsNow(): void
    {
        $paid = [['id' => 4, 'start' => '2027-01-02', 'end' => '2027-01-08']];
        $this->assertSame(self::WEEK + ['payout' => 4], PayPeriods::stretch('2027-01-05', 'daily', 6, $paid));
        $this->assertSame(['start' => '2027-01-09', 'end' => '2027-01-15', 'payout' => 0], PayPeriods::stretch('2027-01-09', 'weekly', 6, $paid));
    }

    public function testFromDailyToWeeklyInTheMiddleOfAWeekTheOtherDaysCanStillBePaid(): void
    {
        $paid = [['id' => 1, 'start' => '2027-01-02', 'end' => '2027-01-02'], ['id' => 2, 'start' => '2027-01-05', 'end' => '2027-01-05']];
        $this->assertSame(['start' => '2027-01-03', 'end' => '2027-01-04', 'payout' => 0], PayPeriods::stretch('2027-01-04', 'weekly', 6, $paid));
        $this->assertSame(['start' => '2027-01-06', 'end' => '2027-01-08', 'payout' => 0], PayPeriods::stretch('2027-01-08', 'weekly', 6, $paid));
        $this->assertSame(1, PayPeriods::stretch('2027-01-02', 'weekly', 6, $paid)['payout']);
        $this->assertSame([['start' => '2027-01-06', 'end' => '2027-01-08'], ['start' => '2027-01-03', 'end' => '2027-01-04']],
            PayPeriods::unpaid(['2027-01-02', '2027-01-03', '2027-01-04', '2027-01-05', '2027-01-07'], 'weekly', 6, $paid, 8));
        $this->assertCount(1, PayPeriods::unpaid(['2027-01-03', '2027-01-07'], 'weekly', 6, $paid, 1));
    }

    public function testTwoOverTheSameDaysAreEachOpenedByTheirFirstDay(): void
    {
        $paid = [['id' => 1, 'start' => '2027-01-02', 'end' => '2027-01-08'], ['id' => 2, 'start' => '2027-01-04', 'end' => '2027-01-10'], ['id' => 3, 'start' => '2027-01-06', 'end' => '2027-01-06']];
        foreach ([1 => '2027-01-02', 2 => '2027-01-04', 3 => '2027-01-06'] as $id => $day) $this->assertSame($id, PayPeriods::stretch($day, 'weekly', 1, $paid)['payout']);
        $this->assertSame([1, 2], [PayPeriods::stretch('2027-01-05', 'weekly', 1, $paid)['payout'], PayPeriods::stretch('2027-01-09', 'weekly', 1, $paid)['payout']]);
    }

    public function testNumberAndDays(): void
    {
        $this->assertSame('DW-2027-007', PayPeriods::number('2027-01-02', 7));
        $this->assertSame(['2027-01-01', '2026-12-31'], [PayPeriods::day('2026-12-31', 1), PayPeriods::day('2027-01-01', -1)]);
    }

    public function testAnAdvanceIsTakenOnce(): void
    {
        $given = [['on' => '2027-01-03', 'amount' => 500.0], ['on' => '2027-01-12', 'amount' => 200.0]];
        $this->assertSame(500.0, AdvanceRules::available($given, [], '2027-01-08'), 'one given later waits');
        $this->assertSame(300.0, AdvanceRules::available($given, [['on' => '2027-01-08', 'amount' => 400.0]], '2027-01-15'));
        $this->assertSame(0.0, AdvanceRules::available([], [], '2027-01-08'));
    }

    public function testAnEarlierPeriodPaidAgainTakesNothingALaterOneTook(): void
    {
        $given = [['on' => '2027-01-03', 'amount' => 500.0]];
        $later = [['on' => '2027-01-15', 'amount' => 500.0]];   // 2–8 January was cancelled, 9–15 took it
        $this->assertSame(0.0, AdvanceRules::available($given, $later, '2027-01-08'));
        $this->assertSame(100.0, AdvanceRules::available($given, [['on' => '2027-01-15', 'amount' => 400.0]], '2027-01-08'));
        $this->assertSame(500.0, AdvanceRules::available([['on' => '2027-01-03', 'amount' => 500.0], ['on' => '2027-01-10', 'amount' => 500.0]], $later, '2027-01-08'), 'the later one is covered by its own advance');
    }

    public function testWhoIsAtTheSite(): void
    {
        $m = static function ($id, $w, $s, $f) { return ['id' => $id, 'worker' => $w, 'site' => $s, 'from' => $f]; };
        $moves = [$m(3, 1, 8, '2027-01-05'), $m(1, 1, 7, '2027-01-01'), $m(2, 2, 7, '2027-01-04'), $m(5, 3, 7, '2027-01-02'), $m(4, 3, 8, '2027-01-02')];
        $this->assertSame([1, 3], SiteRoster::at($moves, 7, '2027-01-03'), 'of two on one day, the last written');
        $this->assertSame([2, 3], SiteRoster::at($moves, 7, '2027-01-05'));
        $this->assertSame([], SiteRoster::at($moves, 7, '2026-12-31'));
    }

    /** @param array<string,mixed> $f */
    private function items(array $f): array
    {
        return PayoutCheck::items($f + ['site' => 7, 'today' => '2027-01-08', 'mode' => 'foreman', 'site_start' => null, 'site_end' => null, 'rest' => [5], 'sheets' => [], 'records' => [], 'changes' => [],
            'moves' => [['id' => 1, 'worker' => 1, 'site' => 7, 'from' => '2027-01-01'], ['id' => 2, 'worker' => 2, 'site' => 7, 'from' => '2027-01-01']]] + self::WEEK);
    }

    /** @return list<array{worker:int,date:string,site:int}> */
    private function days(array $dates, array $workers = [1, 2], int $site = 7): array
    {
        $out = [];
        foreach ($dates as $d) foreach ($workers as $w) $out[] = ['worker' => $w, 'date' => $d, 'site' => $site];
        return $out;
    }

    private function kinds(array $items): array
    {
        return array_map(static function ($i) { return $i['kind'] . ' ' . substr($i['date'], 8); }, $items);
    }

    public function testAFullWeekAsksNothing(): void
    {
        $all = ['2027-01-02', '2027-01-03', '2027-01-04', '2027-01-05', '2027-01-06', '2027-01-07'];
        $i = $this->items(['today' => '2027-01-09', 'sheets' => $all, 'records' => $this->days($all)]);
        $this->assertSame(['rest 08'], $this->kinds($i), 'Friday is only said');
        $this->assertFalse(PayoutCheck::needsYes($i));
        $this->assertSame('', PayoutCheck::auditText($i));
    }

    public function testADayWithoutASheetAndAWorkerWithoutAMark(): void
    {
        $i = $this->items(['today' => '2027-01-05', 'sheets' => ['2027-01-02', '2027-01-04'], 'records' => array_merge($this->days(['2027-01-02']), $this->days(['2027-01-04'], [1]))]);
        $this->assertSame(['no_sheet 03', 'unmarked 04'], $this->kinds($i), 'today and the days to come are not asked about');
        $this->assertSame([2], $i[1]['workers']);
        $this->assertTrue(PayoutCheck::needsYes($i));
        $this->assertSame('2027-01-03 no sheet; 2027-01-04 1 not marked', PayoutCheck::auditText($i));
    }

    public function testARestDayWithSomebodyOnItIsNotARestDay(): void
    {
        $i = $this->items(['today' => '2027-01-09', 'start' => '2027-01-08', 'records' => $this->days(['2027-01-08'], [1])]);
        $this->assertSame(['no_sheet 08'], $this->kinds($i));
        $this->assertSame(1, $i[0]['signed']);
        $i = $this->items(['today' => '2027-01-03', 'mode' => 'both', 'records' => $this->days(['2027-01-02'])]);
        $this->assertSame([['kind' => 'no_sheet', 'date' => '2027-01-02', 'workers' => [], 'signed' => 2, 'change' => 0]], $i, 'all signed in themselves, and the foreman never confirmed it');
    }

    public function testSomebodyRecordedAtAnotherSiteIsNotMissing(): void
    {
        $i = $this->items(['today' => '2027-01-03', 'sheets' => ['2027-01-02'], 'records' => array_merge($this->days(['2027-01-02'], [1]), $this->days(['2027-01-02'], [2], 8))]);
        $this->assertSame([], $i);
    }

    public function testWhereTheySignInThemselvesOnlyANobodyDayIsAsked(): void
    {
        $i = $this->items(['mode' => 'self', 'today' => '2027-01-06', 'end' => '2027-01-06', 'records' => $this->days(['2027-01-02', '2027-01-04', '2027-01-05', '2027-01-06'], [1])]);
        $this->assertSame(['no_sign_in 03', 'today_self 06'], $this->kinds($i));
        $this->assertSame('2027-01-03 nobody signed in; 2027-01-06 1 not signed in yet', PayoutCheck::auditText($i));
        $this->assertSame([], $this->kinds($this->items(['mode' => 'self', 'today' => '2027-01-02'])), 'paid before its last day: today is left open');
    }

    public function testDaysSignedByThemselvesAreNotMissingAfterTheSiteBecameForemanOnly(): void
    {
        $i = $this->items(['today' => '2027-01-04', 'end' => '2027-01-03', 'records' => array_merge($this->days(['2027-01-02']), $this->days(['2027-01-03'], [1]))]);
        $this->assertSame([['no_sheet', '2027-01-03', [2]]], array_map(static function ($x) { return [$x['kind'], $x['date'], $x['workers']]; }, $i));
    }

    public function testASiteThatStartedLateOrEnded(): void
    {
        $i = $this->items(['today' => '2027-01-09', 'site_start' => '2027-01-04', 'site_end' => '2027-01-05']);
        $this->assertSame(['no_sheet 04', 'no_sheet 05'], $this->kinds($i));
        $i = $this->items(['today' => '2027-01-09', 'site_end' => '2027-01-03', 'records' => $this->days(['2027-01-05']), 'sheets' => ['2027-01-05']]);
        $this->assertSame(['no_sheet 02', 'no_sheet 03', 'no_sheet 04'], $this->kinds($i), 'it went on after its end date');
    }

    public function testAWaitingChangeIsAskedAbout(): void
    {
        $i = $this->items(['today' => '2027-01-02', 'changes' => [['id' => 9, 'date' => '2027-01-02', 'worker' => 2]]]);
        $this->assertSame([['kind' => 'waiting', 'date' => '2027-01-02', 'workers' => [2], 'signed' => 0, 'change' => 9]], $i);
        $this->assertSame('change #9 waiting', PayoutCheck::auditText($i));
    }

    public function testNobodyBelongedToTheSite(): void
    {
        $this->assertSame([], $this->items(['moves' => []]));
    }

    public function testTheSealIsOfWhatWasSeen(): void
    {
        $line = ['worker_id' => 1, 'days' => 2, 'extra_hours' => 0, 'amount' => 900, 'advance' => 0, 'net' => 900];
        $seal = static function ($lines, $items, $end = '2027-01-08') { return PayoutCheck::seal(7, '2027-01-02', $end, $lines, $items); };
        $i = $this->items(['today' => '2027-01-03']);
        $s = $seal([$line], $i);
        $this->assertSame(32, strlen($s));
        $this->assertSame($s, $seal([array_map('strval', $line)], $i), 'the database gives text');
        $this->assertSame($seal([$line, ['worker_id' => 2] + $line], $i), $seal([['worker_id' => 2] + $line, $line], $i), 'the order says nothing');
        $this->assertNotSame($s, $seal([['advance' => 100, 'net' => 800] + $line], $i));
        $this->assertNotSame($s, $seal([$line], []));
        $this->assertNotSame($s, $seal([$line], $i, '2027-01-07'));
    }

    public function testTheMaximumOfATrade(): void
    {
        $s = ['max_rates' => ['Helper' => 350.0], 'max_rate_other' => 0.0];
        $this->assertSame([350.0, null, null], [RateRules::maximum($s, 'Helper'), RateRules::maximum($s, 'Mason'), RateRules::maximum($s, '')]);
        $s['max_rate_other'] = 500.0;
        $this->assertSame([350.0, 500.0, 500.0], [RateRules::maximum($s, 'Helper'), RateRules::maximum($s, 'Mason'), RateRules::maximum($s, '')]);
        $this->assertNull(RateRules::maximum([], 'Helper'));
    }

    public function testWhoMayGoAboveIt(): void
    {
        $w = static function ($r, $h = null, $t = 'Helper') { return ['rate' => (float) $r, 'hourly' => $h, 'trade' => $t]; };
        $this->assertSame('', RateRules::check(null, $w(350), 350.0, 50, true, false));
        $this->assertSame('rate_max', RateRules::check(null, $w(351), 350.0, 50, true, true), 'at the site, a yes changes nothing');
        $this->assertSame('rate_over', RateRules::check(null, $w(351), 350.0, 50, false, false));
        $this->assertSame('', RateRules::check(null, $w(351), 350.0, 50, false, true));
        $this->assertSame('', RateRules::check($w(400), $w(400), 350.0, 50, false, false), 'nothing about the rate was changed');
        $this->assertSame('rate_over', RateRules::check($w(400, null, 'Mason'), $w(400), 350.0, 50, false, false), 'another trade');
        $this->assertSame('', RateRules::check(null, $w(9999), null, 50, true, false));
    }

    public function testTheHourlyRateIsNotAWayAround(): void
    {
        $w = static function ($h) { return ['rate' => 300.0, 'hourly' => $h, 'trade' => 'Helper']; };
        $this->assertSame('hourly_max', RateRules::check(null, $w(60.0), null, 50, true, false));
        $this->assertSame('', RateRules::check(null, $w(50.0), null, 50, true, false));
        $this->assertSame('', RateRules::check(null, $w(60.0), null, 50, false, false), 'a manager in wp-admin may');
        $this->assertSame('', RateRules::check(null, $w(60.0), null, 0, true, false), 'no company rate and no maximum: as before');
        $this->assertSame('hourly_max', RateRules::check(null, $w(60.0), 350.0, 0, true, false));
    }

    public function testTheAuditLogSaysEveryRate(): void
    {
        $w = static function ($r, $h = null, $t = 'Helper') { return ['rate' => (float) $r, 'hourly' => $h, 'trade' => $t]; };
        $this->assertSame(['dw_rate_set', 'Ali: daily rate 300.00, trade Helper (maximum 350.00)'], RateRules::audit('Ali', null, $w(300), 350.0));
        $this->assertSame(['dw_rate_set', 'Ali: daily rate 300.00, hourly rate 40.00, trade none'], RateRules::audit('Ali', null, $w(300, 40.0, ''), null));
        $this->assertSame(['dw_rate_change', 'Ali: daily rate 300.00 -> 400.00, trade Helper (above the maximum 350.00)'], RateRules::audit('Ali', $w(300), $w(400), 350.0));
        $this->assertSame(['dw_rate_change', 'Ali: hourly rate company default -> 40.00, trade Helper'], RateRules::audit('Ali', $w(300), $w(300, 40.0), null));
        $this->assertSame(['dw_rate_change', 'Ali: daily rate 400.00 kept, trade Helper (above the maximum 350.00)'], RateRules::audit('Ali', $w(400, null, 'Mason'), $w(400), 350.0));
        $this->assertNull(RateRules::audit('Ali', $w(300), $w(300), 350.0));
        $this->assertNull(RateRules::audit('Ali', $w(300, 0.0), $w(300), 350.0), '0 is also the company default');
    }

    public function testTheAuditLogSaysAChangeOfTheRules(): void
    {
        $a = ['hourly_rate' => 50, 'max_rates' => ['Helper' => 350.0, 'Mason' => 500.0], 'max_rate_other' => 0.0];
        $this->assertSame('', RateRules::rulesText($a, $a));
        $this->assertSame('', RateRules::rulesText(['hourly_rate' => 50], ['hourly_rate' => 50.0, 'max_rates' => [], 'max_rate_other' => 0.0]));
        $this->assertSame('Helper: maximum 350.00 -> 400.00; Mason: maximum 500.00 -> none; Driver: maximum none -> 300.00; any other trade: maximum none -> 450.00; default hourly rate 50.00 -> 60.00',
            RateRules::rulesText($a, ['hourly_rate' => 60, 'max_rates' => ['Helper' => 400.0, 'Driver' => 300.0], 'max_rate_other' => 450.0]));
    }

    public function testTheNewSettings(): void
    {
        $c = DailyWorkerSettings::config([]);
        $this->assertSame([[], 0.0, [5]], [$c['max_rates'], $c['max_rate_other'], $c['rest_days']]);
        $c = DailyWorkerSettings::config(['trades' => ['Helper'], 'max_rates' => ['Helper' => '350', 'Gone' => 200, 'x' => 'y'], 'max_rate_other' => '400', 'rest_days' => ['6', 5, 9, 'x']]);
        $this->assertSame([['Helper' => 350.0], 400.0, [5, 6]], [$c['max_rates'], $c['max_rate_other'], $c['rest_days']]);
        $this->assertSame([], DailyWorkerSettings::config(['rest_days' => []])['rest_days'], 'no rest day is a choice');

        $post = ['dw_mode' => 'foreman', 'dw_period' => 'weekly', 'dw_week_start' => '6', 'dw_hourly_rate' => '50'];
        [$s, $e] = DailyWorkerSettings::fromPost($post + ['dw_trade' => ['Helper', ' ', 'Mason'], 'dw_max' => ['350', '9', ''], 'dw_max_other' => '', 'dw_rest_shown' => '1']);
        $this->assertSame(['', ['Helper', 'Mason'], ['Helper' => 350.0], 0.0, []], [$e, $s['trades'], $s['max_rates'], $s['max_rate_other'], $s['rest_days']]);
        $this->assertSame('max', DailyWorkerSettings::fromPost($post + ['dw_trade' => ['Helper'], 'dw_max' => ['-1']])[1]);
        $this->assertSame('max', DailyWorkerSettings::fromPost($post + ['dw_trade' => ['Helper'], 'dw_max_other' => 'x'])[1]);
        $this->assertSame('trades', DailyWorkerSettings::fromPost($post + ['dw_trade' => ['']])[1]);

        [$s, $e] = DailyWorkerSettings::fromPost($post + ['dw_trades' => "Helper\nMason"], $c);
        $this->assertSame(['', ['Helper' => 350.0], 400.0, [5, 6]], [$e, $s['max_rates'], $s['max_rate_other'], $s['rest_days']], 'a form without the fields keeps them');
    }
}
