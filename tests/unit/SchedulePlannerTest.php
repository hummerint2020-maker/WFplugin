<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Schedule\GeminiContract as G;
use WorkforceOne\Schedule\PlanCheck;
use WorkforceOne\Schedule\PlanDraft;
use WorkforceOne\Schedule\PlannerPrefs;
use WorkforceOne\Schedule\WeekPlanner as P;
use WorkforceOne\Settings\PlannerSettings;
use WorkforceOne\Support\SecretBox;

/** The schedule planner's pure parts (3.31.170, docs/tasks/schedule-planner.md). Week: Sunday 13 – Thursday 17 December 2026. */
final class SchedulePlannerTest extends TestCase
{
    private const WEEK = ['2026-12-13', '2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17'];

    /** @param array<string,mixed> $extra @return array<string,mixed> */
    private function input(int $people = 10, int $target = 3, array $extra = []): array
    {
        $p = [];
        for ($i = 1; $i <= $people; $i++) $p[$i] = ['name' => 'Emp' . $i, 'dept' => $i <= $people / 2 ? 1 : 2, 'manager' => $i <= 2, 'target' => $target];
        return $extra + ['week' => self::WEEK, 'open' => self::WEEK, 'holidays' => [], 'office' => 'Office', 'home' => 'WFH',
            'office_statuses' => ['Office'], 'home_statuses' => ['WFH'], 'people' => $p, 'fixed' => [], 'blocked' => [], 'prefs' => [],
            'history' => [], 'history_weeks' => 0, 'constraints' => [], 'options' => ['prefs' => true, 'rotation' => true], 'seed' => 's'];
    }

    /** @param array<int,array<string,string>> $cells @return array<int,int> */
    private function officeDays(array $cells): array
    {
        $out = [];
        foreach ($cells as $eid => $days) $out[$eid] = count(array_filter($days, function ($s) { return $s === 'Office'; }));
        return $out;
    }

    /** @param array<int,array<string,string>> $cells */
    private function onDay(array $cells, string $d, ?array $members = null): int
    {
        $n = 0;
        foreach ($cells as $eid => $days) if (($members === null || in_array($eid, $members, true)) && ($days[$d] ?? '') === 'Office') $n++;
        return $n;
    }

    public function testFillsEveryEmptyDayWithOfficeOrWfhAndMeetsEachPersonsNumber(): void
    {
        $r = P::plan($this->input());
        $this->assertCount(10, $r['cells']);
        foreach ($r['cells'] as $days) {
            $this->assertSame(self::WEEK, array_keys($days));
            foreach ($days as $s) $this->assertContains($s, ['Office', 'WFH']);
        }
        foreach ($this->officeDays($r['cells']) as $n) $this->assertSame(3, $n);
        // spread over the week: 30 office days over 5 days → 6 each
        foreach (self::WEEK as $d) $this->assertSame(6, $this->onDay($r['cells'], $d));
        $this->assertSame([], $r['overs']);
    }

    public function testOnlyEmptyOpenDaysAreFilledAndSavedDaysCount(): void
    {
        $in = $this->input(2, 3, ['open' => array_slice(self::WEEK, 2), 'fixed' => [1 => ['2026-12-15' => 'Office', '2026-12-16' => 'Business Trip']],
            'blocked' => [2 => ['2026-12-17' => true]]]);
        $r = P::plan($in);
        $this->assertSame(['2026-12-17'], array_keys($r['cells'][1]));   // 15 saved, 16 a trip, 13–14 not open
        $this->assertSame(['2026-12-15', '2026-12-16'], array_keys($r['cells'][2]));   // 17 a pending leave: left empty
        // Emp1: 3 days × 4/5 (a trip) = 2.4 → 2; one saved, so one more
        $this->assertSame('Office', $r['cells'][1]['2026-12-17']);
    }

    public function testLeaveReducesTheNumberInProportion(): void
    {
        $in = $this->input(1, 3, ['fixed' => [1 => ['2026-12-13' => 'Vacation', '2026-12-14' => 'Vacation']]]);
        $this->assertSame([1 => 2], P::targets($in));   // 3 × 3/5 = 1.8 → 2 (decision 11)
        $in['holidays'] = ['2026-12-15' => 'Holiday'];
        $this->assertSame([1 => 1], P::targets($in));   // 3 × 2/5 = 1.2 → 1
        $r = P::plan($in);
        $this->assertSame(['2026-12-16', '2026-12-17'], array_keys($r['cells'][1]));   // the holiday is never filled
        $this->assertSame([1 => 1], $this->officeDays($r['cells']));
    }

    public function testTheMinimumIsMetWithAtMostOneExtraDayAndTheRestIsAWarning(): void
    {
        $min = array_fill_keys(self::WEEK, 0);
        $min['2026-12-14'] = 8;
        $in = $this->input(6, 1, ['constraints' => [['id' => 'company', 'kind' => 'company', 'members' => range(1, 6), 'min' => $min]]]);
        $r = P::plan($in);
        // 6 people, each 1 day + 1 extra at most: Monday gets all 6, short by 2
        $this->assertSame(6, $this->onDay($r['cells'], '2026-12-14'));
        foreach ($this->officeDays($r['cells']) as $n) $this->assertLessThanOrEqual(2, $n);
        $check = PlanCheck::run($in, $r['cells'], $r['overs']);
        $day = array_values(array_filter($check['warnings'], function ($w) { return $w['kind'] === 'day'; }));
        $this->assertCount(1, $day);
        $this->assertSame(['date' => '2026-12-14', 'office' => 6, 'min' => 8], array_intersect_key($day[0], ['date' => 1, 'office' => 1, 'min' => 1]));
    }

    public function testExtraDaysAreTakenToReachAMinimumAndReported(): void
    {
        $min = array_fill_keys(self::WEEK, 4);
        $in = $this->input(4, 3, ['constraints' => [['id' => 'company', 'kind' => 'company', 'members' => range(1, 4), 'min' => $min]]]);
        $r = P::plan($in);
        // 20 office days are needed; each may get 3 + 1 extra: 16, everyone 4 of 3
        $this->assertSame([1 => 4, 2 => 4, 3 => 4, 4 => 4], $this->officeDays($r['cells']));
        $this->assertNotEmpty($r['overs']);
        $over = array_values(array_filter(PlanCheck::run($in, $r['cells'], $r['overs'])['warnings'], function ($w) { return $w['kind'] === 'person_over'; }));
        $this->assertCount(4, $over);
        $this->assertSame(4, $over[0]['days']);
        $this->assertSame(3, $over[0]['target']);
        $this->assertArrayHasKey('for', $over[0]);
    }

    public function testManagersAndDepartmentsHaveTheirOwnMinimums(): void
    {
        $mgr = array_fill_keys(self::WEEK, 2);
        $dept = array_fill_keys(self::WEEK, 0);
        $dept['2026-12-16'] = 4;
        $in = $this->input(10, 2, ['constraints' => [
            ['id' => 'mgr', 'kind' => 'mgr', 'members' => [1, 2], 'min' => $mgr],
            ['id' => 'dept:2', 'kind' => 'dept', 'dept' => 2, 'members' => [6, 7, 8, 9, 10], 'min' => $dept],
        ]]);
        $r = P::plan($in);
        // both managers every day would be 5 days each: they get 2 + 1 extra, the other days are short and warned
        $this->assertSame([1 => 3, 2 => 3], array_intersect_key($this->officeDays($r['cells']), [1 => 1, 2 => 1]));
        $this->assertGreaterThanOrEqual(4, $this->onDay($r['cells'], '2026-12-16', [6, 7, 8, 9, 10]));
        $kinds = array_column(PlanCheck::run($in, $r['cells'], $r['overs'])['warnings'], 'kind');
        $this->assertContains('mgr_day', $kinds);
    }

    public function testPreferencesComeFirstAndRotationOnEitherDays(): void
    {
        $in = $this->input(1, 2, ['prefs' => [1 => [2 => 'o', 3 => 'o', 0 => 'h']]]);
        $r = P::plan($in);
        $this->assertSame('Office', $r['cells'][1]['2026-12-15']);   // Tuesday
        $this->assertSame('Office', $r['cells'][1]['2026-12-16']);   // Wednesday
        $this->assertSame('WFH', $r['cells'][1]['2026-12-13']);
        $this->assertSame(100, PlanCheck::run($in, $r['cells'])['stats']['prefs_met']);
        $in['options']['prefs'] = false;
        $in['history'] = [1 => [0 => 0, 1 => 0, 2 => 8, 3 => 8, 4 => 8]];
        $in['history_weeks'] = 8;
        $r = P::plan($in);
        $this->assertSame('Office', $r['cells'][1]['2026-12-13']);   // the weekdays they had least
        $this->assertSame('Office', $r['cells'][1]['2026-12-14']);
        $in['options']['rotation'] = false;
        $this->assertSame(2, $this->officeDays(P::plan($in)['cells'])[1]);
    }

    public function testDeterministicAndPlanAgainChangesOnlyTies(): void
    {
        $in = $this->input(9, 2);
        $this->assertSame(P::plan($in), P::plan($in));
        $other = P::plan(['seed' => 'other'] + $in);
        $this->assertSame($this->officeDays(P::plan($in)['cells']), $this->officeDays($other['cells']));
    }

    public function testPlanAgainGivesARealAlternativeWithinTheRules(): void
    {
        // Rotation decides most days once there is history; "Plan again" (variety) still moves days (owner, 2026-11-29).
        $hist = [];
        for ($i = 1; $i <= 12; $i++) foreach ([0, 1, 2, 3, 4] as $w) $hist[$i][$w] = ($i * 7 + $w * 3) % 5;
        $min = array_fill_keys(self::WEEK, 4);
        $in = $this->input(12, 2, ['history' => $hist, 'history_weeks' => 4, 'prefs' => [3 => [1 => 'o', 2 => 'h']],
            'constraints' => [['id' => 'company', 'kind' => 'company', 'members' => range(1, 12), 'min' => $min]]]);
        $first = P::plan($in)['cells'];
        $again = P::plan(['seed' => 's|1', 'options' => ['prefs' => true, 'rotation' => true, 'variety' => P::VARIETY]] + $in)['cells'];
        $moved = 0;
        foreach ($first as $eid => $days) foreach ($days as $d => $s) if ($again[$eid][$d] !== $s) $moved++;
        $this->assertGreaterThanOrEqual(4, $moved);   // at least two people on other days
        $this->assertSame($this->officeDays($first), $this->officeDays($again));   // each person's office days
        foreach (self::WEEK as $d) $this->assertGreaterThanOrEqual(4, $this->onDay($again, $d));   // the minimum
        $this->assertSame(['Office', 'WFH'], [$again[3][self::WEEK[1]], $again[3][self::WEEK[2]]]);   // a preferred day still wins
        $this->assertSame($first, P::plan($in)['cells']);   // the first plan is as before
    }

    public function testFastEnoughForAThousandDays(): void
    {
        $min = array_fill_keys(self::WEEK, 120);
        $in = $this->input(300, 3, ['constraints' => [['id' => 'company', 'kind' => 'company', 'members' => range(1, 300), 'min' => $min]]]);
        $t = microtime(true);
        $r = P::plan($in);
        $this->assertLessThan(2.0, microtime(true) - $t);
        foreach (self::WEEK as $d) $this->assertGreaterThanOrEqual(120, $this->onDay($r['cells'], $d));
    }

    public function testCheckCountsLeaveCappedAndHomeSetOnAShortDay(): void
    {
        $min = array_fill_keys(self::WEEK, 0);
        $min['2026-12-17'] = 4;
        $in = $this->input(5, 1, ['fixed' => [1 => ['2026-12-17' => 'Vacation'], 2 => ['2026-12-17' => 'WFH']],
            'constraints' => [['id' => 'company', 'kind' => 'company', 'members' => range(1, 5), 'min' => $min]]]);
        $cells = [3 => ['2026-12-13' => 'Office', '2026-12-17' => 'WFH'], 4 => ['2026-12-17' => 'Office'], 5 => ['2026-12-17' => 'WFH']];
        $w = PlanCheck::run($in, $cells)['warnings'][0];
        $this->assertSame(['office' => 1, 'min' => 4, 'leave' => 1, 'capped' => 1, 'home_set' => 1], array_intersect_key($w, ['office' => 1, 'min' => 1, 'leave' => 1, 'capped' => 1, 'home_set' => 1]));
    }

    public function testDeltaWarnsOnlyWhenAChangeMakesItWorse(): void
    {
        $min = array_fill_keys(self::WEEK, 2);
        $in = $this->input(2, 3, ['constraints' => [['id' => 'company', 'kind' => 'company', 'members' => [1, 2], 'min' => $min]]]);
        $before = [1 => ['2026-12-14' => 'Office'], 2 => ['2026-12-14' => 'Office']];
        $after = [1 => ['2026-12-14' => 'WFH'], 2 => ['2026-12-14' => 'Office']];
        $d = PlanCheck::delta($in, $before, $after, 1, '2026-12-14');
        $this->assertSame('day', $d[0]['kind']);
        $this->assertSame(1, $d[0]['office']);
        $this->assertSame([], PlanCheck::delta($in, $after, $before, 1, '2026-12-14'));
    }

    public function testDraftEditsBatchesUndoAndRefresh(): void
    {
        $plan = ['cells' => [1 => ['2026-12-14' => 'Office', '2026-12-15' => 'WFH'], 2 => ['2026-12-14' => 'WFH']], 'overs' => []];
        $d = PlanDraft::fromPlan('2026-12-13', self::WEEK, 0, $plan, 9, '2026-12-01 10:00:00');
        $this->assertSame(1, $d['rev']);
        $d = PlanDraft::setCell($d, 2, '2026-12-14', 'Business Trip');
        $this->assertSame(['status' => 'Business Trip', 'src' => 'manual'], $d['cells'][2]['2026-12-14']);
        $d = PlanDraft::addBatch($d, 'b1', 'now', 'swap', [['eid' => 1, 'date' => '2026-12-14', 'from' => 'Office', 'to' => 'WFH', 'warn' => []],
            ['eid' => 1, 'date' => '2026-12-15', 'from' => 'WFH', 'to' => 'Office', 'warn' => []]]);
        $this->assertSame('ai', $d['cells'][1]['2026-12-14']['src']);
        $d = PlanDraft::setCell($d, 1, '2026-12-15', 'WFH');   // changed by hand since
        $m = PlanDraft::addBatch(PlanDraft::setCell($d, 2, '2026-12-14', 'WFH'), 'b2', 'now', 't', [['eid' => 2, 'date' => '2026-12-14', 'from' => 'WFH', 'to' => 'Office', 'warn' => [], 'from_src' => 'manual']]);
        $this->assertSame(['status' => 'WFH', 'src' => 'manual'], PlanDraft::undoBatch($m, 'b2')['draft']['cells'][2]['2026-12-14']);   // a day changed by hand stays the person's
        $u = PlanDraft::undoBatch($d, 'b1');
        $this->assertSame([1, 1, true], [$u['undone'], $u['skipped'], $u['found']]);
        $this->assertSame('Office', $u['draft']['cells'][1]['2026-12-14']['status']);
        $this->assertSame([], $u['draft']['batches']);
        for ($i = 0; $i < 7; $i++) $d = PlanDraft::addBatch($d, 'x' . $i, 'now', 't', []);
        $this->assertCount(5, $d['batches']);
        // Gemini's answer after a day was changed by hand meanwhile (3.31.171): that day stays as set; the rest go in.
        $s = PlanDraft::stillAsShown(PlanDraft::setCell($d, 1, '2026-12-14', 'Business Trip'), [
            ['eid' => 1, 'date' => '2026-12-14', 'from' => 'Office', 'to' => 'WFH', 'warn' => []],
            ['eid' => 1, 'date' => '2026-12-15', 'from' => 'WFH', 'to' => 'Office', 'warn' => []]]);
        $this->assertSame(1, $s['skipped']);
        $this->assertSame(['2026-12-15'], array_column($s['changes'], 'date'));
        // Set by hand back to the value Gemini was shown: still a hand edit (its source changed), so it stays (review 3.31.171, 3).
        $this->assertSame(['status' => 'WFH', 'src' => 'ai'], $d['cells'][1]['2026-12-14']);
        $s = PlanDraft::stillAsShown(PlanDraft::setCell($d, 1, '2026-12-14', 'WFH'), [
            ['eid' => 1, 'date' => '2026-12-14', 'from' => 'WFH', 'from_src' => 'ai', 'to' => 'Office', 'warn' => []]]);
        $this->assertSame(['changes' => [], 'skipped' => 1], $s);
        $c = PlanDraft::clearBatches($d);
        $this->assertSame([], $c['batches']);
        $this->assertSame($d['cells'], $c['cells']);   // the days stay
        $this->assertSame($d['rev'] + 1, $c['rev']);
        $r = PlanDraft::dropTaken($d, [1 => ['2026-12-14' => 'Office']], [], [], [1]);
        $this->assertSame(2, $r['dropped']);   // Emp1's Monday is saved now; Emp2 is no longer planned
        $this->assertSame(['2026-12-15'], array_keys($r['draft']['cells'][1]));
        $this->assertSame(['plan' => 0, 'manual' => 1, 'ai' => 0], PlanDraft::sources($r['draft']));
    }

    public function testPrefsAndSettings(): void
    {
        $this->assertSame([1 => 'o', 3 => 'h'], PlannerPrefs::decode('-o-h---'));
        $this->assertSame('-o-h---', PlannerPrefs::encode([1 => 'o', 3 => 'h', 5 => 'o', 2 => 'x'], [0, 1, 2, 3, 4]));
        $this->assertSame(PlannerSettings::DEFAULTS, PlannerSettings::config(null));
        $this->assertSame(['office_days' => 7, 'prefs' => 0, 'rotation' => 1], PlannerSettings::config(['office_days' => '7', 'prefs' => 0, 'rotation' => 'x']));
        $this->assertSame(['value' => [], 'error' => ''], PlannerSettings::fromPost(['sp_office_days' => '3', 'sp_prefs' => '1', 'sp_rotation' => '1']));
        $this->assertSame(['value' => ['office_days' => 4, 'prefs' => 0], 'error' => ''], PlannerSettings::fromPost(['sp_office_days' => '4', 'sp_rotation' => '1']));
        $this->assertSame('sp_days', PlannerSettings::fromPost(['sp_office_days' => '8'])['error']);
        $this->assertNull(PlannerSettings::officeDaysFromPost('default', '9', 5));
        $this->assertSame(5, PlannerSettings::officeDaysFromPost('own', '5', 5));
        $this->assertFalse(PlannerSettings::officeDaysFromPost('own', '6', 5));
        $this->assertTrue(PlannerSettings::validKey('AIza' . str_repeat('x', 35)));
        $this->assertTrue(PlannerSettings::validKey('AQ.' . str_repeat('Ab8_-x', 9)));   // the newer key format
        $this->assertFalse(PlannerSettings::validKey('AIza x'));
        $this->assertFalse(PlannerSettings::validKey('AQ.' . str_repeat('x', 40) . "\r\nX-Evil: 1"));
    }

    public function testSecretBox(): void
    {
        if (!SecretBox::available()) $this->markTestSkipped('sodium');
        $k = str_repeat('k', 32);
        $s = SecretBox::seal('AIzaSecret', $k);
        $this->assertStringStartsWith('v1:', $s);
        $this->assertStringNotContainsString('AIzaSecret', $s);
        $this->assertSame('AIzaSecret', SecretBox::open($s, $k));
        $this->assertNull(SecretBox::open($s, str_repeat('z', 32)));
        $this->assertNull(SecretBox::open('v1:' . base64_encode(str_repeat('a', 40)), $k));
    }

    public function testGeminiGetsOnlyThePlannedWeek(): void
    {
        $min = array_fill_keys(self::WEEK, 1);
        $in = $this->input(2, 3, ['open' => array_slice(self::WEEK, 1), 'fixed' => [1 => ['2026-12-15' => 'Vacation', '2026-12-16' => 'Office']],
            'blocked' => [2 => ['2026-12-17' => true]], 'prefs' => [1 => [1 => 'o']],
            'constraints' => [['id' => 'company', 'kind' => 'company', 'members' => [1, 2], 'min' => $min]]]);
        $cells = [1 => ['2026-12-14' => 'Office', '2026-12-17' => 'WFH'], 2 => ['2026-12-14' => 'WFH', '2026-12-15' => 'Business Trip']];
        $w = G::week($in, $cells, [1 => 'Sales'], 'Put Emp2 in on Monday');
        $this->assertSame(['p1' => 1, 'p2' => 2], $w['refs']);
        $this->assertSame(['week', 'values', 'rules', 'people', 'request'], array_keys($w['data']));
        $this->assertSame(['2026-12-14', '2026-12-15', '2026-12-16', '2026-12-17'], array_column($w['data']['week'], 'date'));
        $p1 = $w['data']['people'][0];
        $this->assertSame(['ref', 'name', 'department', 'manager', 'office_days', 'preferred', 'days'], array_keys($p1));
        $this->assertSame(['2026-12-14' => 'office', '2026-12-15' => 'fixed', '2026-12-16' => 'office_set', '2026-12-17' => 'home'], $p1['days']);
        $this->assertSame(['Monday' => 'office'], $p1['preferred']);
        $this->assertSame('Sales', $p1['department']);
        $this->assertSame(['2026-12-14' => 'home', '2026-12-15' => 'fixed', '2026-12-16' => 'fixed', '2026-12-17' => 'fixed'], $w['data']['people'][1]['days']);
        $json = json_encode(G::body($w['data']));
        $this->assertStringNotContainsString('2026-12-13', $json);   // only the planned days
        $this->assertStringNotContainsString('Vacation', $json);     // leave as "fixed"
        $this->assertStringNotContainsString('"id"', $json);
    }

    public function testGeminiAnswers(): void
    {
        $ok = function (array $answer, string $reason = 'STOP') {
            return json_encode(['candidates' => [['finishReason' => $reason, 'content' => ['parts' => [['text' => json_encode($answer)]]]]]]);
        };
        $r = G::parse(200, $ok(['changes' => [['person' => 'p1', 'date' => '2026-12-14', 'to' => 'home']]]));
        $this->assertTrue($r['ok']);
        $this->assertSame([['person' => 'p1', 'date' => '2026-12-14', 'to' => 'home']], $r['changes']);
        $this->assertSame('unreadable', G::parse(200, $ok(['changes' => []], 'SAFETY'))['error']);
        $a = G::parse(200, $ok(['changes' => [], 'answer' => "<b>p2</b> is in the office on Monday. See https://evil.example/x <script>x</script>"]))['answer'];
        $this->assertSame('p2 is in the office on Monday. See x', $a);   // no tags, no links
        $this->assertSame('Emp2 is in the office on Monday. See x', G::namesIn($a, ['p2' => 7], [7 => 'Emp2']));
        $this->assertSame(600, mb_strlen(G::cleanAnswer(str_repeat('أ', 900))));
        $this->assertSame('', G::parse(200, $ok(['changes' => [], 'answer' => ['x']]))['answer']);
        $this->assertSame('unreadable', G::parse(200, 'nope')['error']);
        $this->assertSame('unreadable', G::parse(200, $ok(['changes' => array_fill(0, 1001, ['person' => 'p1', 'date' => 'x', 'to' => 'home'])]))['error']);
        $this->assertSame(['ok' => false, 'error' => 'quota', 'retry' => 30], G::parse(429, '{}', '30'));
        $this->assertSame(12, G::parse(429, json_encode(['error' => ['status' => 'RESOURCE_EXHAUSTED', 'details' => [['retryDelay' => '12s']]]]))['retry']);
        $this->assertSame('key', G::parse(400, json_encode(['error' => ['status' => 'INVALID_ARGUMENT', 'details' => [['reason' => 'API_KEY_INVALID']]]]))['error']);
        $this->assertSame('key', G::parse(403, '')['error']);
        $this->assertSame('model', G::parse(404, '')['error']);
        $this->assertSame('busy', G::parse(503, '')['error']);
        $this->assertSame('reach', G::parse(0, '')['error']);
        $this->assertSame('https://generativelanguage.googleapis.com/v1beta/models/gemini-2.5-flash:generateContent', G::url(G::DEFAULT_MODEL));
        $this->assertFalse(G::validModel('../x'));
        $list = json_encode(['models' => array_map(function ($n, $g) { return ['name' => 'models/' . $n, 'supportedGenerationMethods' => $g]; },
            ['gemini-2.0-flash', 'gemini-3.0-flash', 'gemini-3.0-flash-lite', 'gemini-3.5-flash-preview-09', 'gemini-3.0-pro', 'text-embedding-004', 'gemini-3.0-flash-image', 'gemini-4.0-flash'],
            [['generateContent'], ['generateContent', 'countTokens'], ['generateContent'], ['generateContent'], ['generateContent'], ['embedContent'], ['generateContent'], ['countTokens']])]);
        $this->assertSame('gemini-3.0-flash-lite', G::pickModel(200, $list));   // flash-lite first (the free tier's bigger daily limit); not preview, pro, image
        $this->assertSame('', G::pickModel(403, $list));
        $this->assertSame('gemini-3.0-flash', G::pickModel(200, $list, ['gemini-3.0-flash-lite']));   // another one when that is busy or at its limit
        $this->assertSame(['thinkingBudget' => 0], G::thinking('gemini-2.5-flash'));
        $this->assertSame(['thinkingLevel' => 'low'], G::thinking('gemini-3.8-flash'));
        $this->assertSame([], G::thinking('gemini-2.0-flash'));
        $this->assertSame(['thinkingLevel' => 'low'], G::body([], 'gemini-3.8-flash')['generationConfig']['thinkingConfig']);
        $this->assertArrayNotHasKey('thinkingConfig', G::body([], 'gemini-3.8-flash', false)['generationConfig']);
        $this->assertSame('', G::pickModel(200, '{"models":[{"name":"models/../../x","supportedGenerationMethods":["generateContent"]}]}'));
        $this->assertSame('models/gemini-x is not found for API version v1beta', G::errorText('{"error":{"code":404,"message":"models/gemini-x is not found for API version v1beta","status":"NOT_FOUND"}}'));
    }

    public function testOnlyAllowedChangesGoInTheDraft(): void
    {
        $in = $this->input(2, 3, ['open' => array_slice(self::WEEK, 1), 'fixed' => [1 => ['2026-12-16' => 'Office']]]);
        $cells = [1 => ['2026-12-14' => 'Office', '2026-12-15' => 'Business Trip'], 2 => ['2026-12-14' => 'WFH', '2026-12-15' => 'WFH']];
        $v = G::validate([
            ['person' => 'p2', 'date' => '2026-12-14', 'to' => 'office'],    // ok
            ['person' => 'p2', 'date' => '2026-12-14', 'to' => 'home'],      // the first one counts
            ['person' => 'p1', 'date' => '2026-12-15', 'to' => 'office'],    // a trip: not office or home
            ['person' => 'p1', 'date' => '2026-12-16', 'to' => 'home'],      // saved, not in the draft
            ['person' => 'p1', 'date' => '2026-12-13', 'to' => 'home'],      // not planned
            ['person' => 'Emp2', 'date' => '2026-12-15', 'to' => 'office'],  // a name, not a ref
            ['person' => 'p2', 'date' => '2026-12-15', 'to' => 'leave'],     // not a value
            ['person' => 'p2', 'date' => '2026-12-15', 'to' => 'home'],      // no change: left out silently
        ], ['p1' => 1, 'p2' => 2], $in, $cells);
        $this->assertSame([['eid' => 2, 'date' => '2026-12-14', 'from' => 'WFH', 'to' => 'Office']], $v['valid']);
        $this->assertSame(5, $v['dropped']);
    }
}
