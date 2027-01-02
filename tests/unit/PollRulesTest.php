<?php
use PHPUnit\Framework\TestCase;
use WorkforceOne\Polls\PollRules as P;

final class PollRulesTest extends TestCase
{
    public function testState(): void
    {
        $now = '2026-10-03 12:00:00';
        $this->assertSame(['open', 'scheduled', 'closed', 'hidden', 'archived', 'open'], [
            P::state('active', null, null, $now), P::state('active', '2026-10-04 00:00:00', null, $now), P::state('active', null, '2026-10-03 11:59:00', $now),
            P::state('inactive', null, null, $now), P::state('archived', null, null, $now), P::state('active', '2026-10-01 00:00:00', '2026-10-05 00:00:00', $now),
        ]);
    }

    public function testVoting(): void
    {
        $this->assertTrue(P::inAudience(null, 3));
        $this->assertTrue(P::inAudience(3, 3));
        $this->assertFalse(P::inAudience(3, 4));
        $this->assertFalse(P::inAudience(3, null));
        $this->assertSame(['', 'closed', 'not_for_you', 'already', ''], [P::voteError('open', true, false, false), P::voteError('closed', true, false, true), P::voteError('open', false, false, false), P::voteError('open', true, true, false), P::voteError('open', true, true, true)]);
    }

    public function testResultsVisible(): void
    {
        $this->assertSame([false, true, true], [P::resultsVisible('after_vote', 'open', false), P::resultsVisible('after_vote', 'open', true), P::resultsVisible('after_vote', 'closed', false)]);
        $this->assertSame([false, true, true], [P::resultsVisible('after_close', 'open', true), P::resultsVisible('after_close', 'closed', false), P::resultsVisible('after_close', 'archived', true)]);
        $this->assertFalse(P::resultsVisible('admins', 'closed', true));
    }

    public function testSaveChecks(): void
    {
        $this->assertSame(['question', 'question', 'dates', 'choices_locked', '', ''], [
            P::saveError('', ['a', 'b'], null, null, null), P::saveError('Q', ['a'], null, null, null), P::saveError('Q', ['a', 'b'], '2026-10-05 00:00:00', '2026-10-04 00:00:00', null),
            P::saveError('Q', ['a', 'c'], null, null, ['a', 'b']), P::saveError('Q', ['a', 'b'], null, null, ['a', 'b']), P::saveError('Q', ['a', 'b'], null, null, null),
        ]);
    }

    public function testNumbers(): void
    {
        $this->assertSame([1 => 34, 2 => 33, 3 => 33], P::percentages([1 => 1, 2 => 1, 3 => 1]));
        $this->assertSame(['a' => 0, 'b' => 0], P::percentages(['a' => 0, 'b' => 0]));
        $this->assertSame(['a' => 67, 'b' => 33], P::percentages(['a' => 2, 'b' => 1]));
        $this->assertSame([30, null, 100], [P::participation(12, 40), P::participation(3, 0), P::participation(5, 4)]);
        $now = '2026-10-03 12:00:00';
        $this->assertSame(['Closes in 3 days', 'Closes tomorrow', 'Closes in 5 hours', 'Closes soon', '', ''], [
            P::closesLabel('2026-10-06 13:00:00', $now), P::closesLabel('2026-10-04 13:00:00', $now), P::closesLabel('2026-10-03 17:30:00', $now), P::closesLabel('2026-10-03 12:30:00', $now), P::closesLabel(null, $now), P::closesLabel('2026-10-03 11:00:00', $now),
        ]);
    }

    /** @param array<string,mixed> $over */
    private static function row(array $over = []): object
    {
        return (object) ($over + ['status' => 'active', 'starts_at' => null, 'ends_at' => null, 'closed_at' => null, 'anonymous' => 1, 'admin_results' => 'always', 'min_votes' => 0, 'names_withheld' => 0, 'question' => 'Q?', 'description' => '', 'audience_department_id' => null]);
    }

    /** 3.31.238: closed by a person is a state of its own, whatever its dates say. */
    public function testClosedByHand(): void
    {
        $this->assertSame('closed', P::state('closed', null, '2030-01-01 00:00:00', '2026-10-03 12:00:00'));
        $this->assertSame(['hidden', 'archived', 'scheduled', 'open', 'closed'], array_keys(P::STATES));
    }

    public function testMovesSayWhereTheyGo(): void
    {
        $now = '2026-10-03 12:00:00';
        $from = ['hidden' => ['status' => 'inactive'], 'scheduled' => ['starts_at' => '2026-10-04 00:00:00'], 'open' => [], 'closed' => ['status' => 'closed', 'closed_at' => '2026-10-01 00:00:00'], 'archived' => ['status' => 'archived']];
        $to = ['publish' => ['hidden' => 'open'], 'hide' => ['scheduled' => 'hidden', 'open' => 'hidden', 'closed' => 'hidden'], 'close' => ['open' => 'closed'],
            'archive' => ['hidden' => 'archived', 'scheduled' => 'archived', 'open' => 'archived', 'closed' => 'archived'], 'restore' => ['archived' => 'closed'], 'reopen' => ['closed' => 'open']];
        foreach (array_keys(P::MOVES) as $what) foreach ($from as $state => $over) {
            $r = P::move($what, self::row($over), $now, true);
            $want = $to[$what][$state] ?? null;
            $this->assertSame($want === null ? 'move' : '', $r['error'], "$what from $state");
            if ($want !== null) $this->assertSame($want, P::of((object) ($r['set'] + (array) self::row($over)), $now), "$what from $state");
        }
        $this->assertSame('move', P::move('toggle', self::row(), $now, false)['error']);
        // An end or a start that does not allow it is said; a poll hidden while closed is not opened by Publish.
        $this->assertSame('reopen_end', P::move('reopen', self::row(['ends_at' => '2026-10-01 00:00:00']), $now, true)['error']);
        $this->assertSame('reopen_start', P::move('reopen', self::row(['status' => 'closed', 'starts_at' => '2026-11-01 00:00:00']), $now, true)['error']);
        $this->assertSame('closed', P::move('publish', self::row(['status' => 'inactive', 'closed_at' => '2026-10-01 00:00:00']), $now, true)['set']['status']);
        $this->assertSame('2026-10-01 00:00:00', P::move('hide', self::row(['ends_at' => '2026-10-01 00:00:00']), $now, true)['set']['closed_at']);
        // A draft that is archived was never seen, and is not shown by that.
        $this->assertSame([1, null], [P::move('archive', self::row(['status' => 'inactive']), $now, false)['set']['unseen'] ?? null, P::move('archive', self::row(['status' => 'inactive']), $now, true)['set']['unseen'] ?? null]);
    }

    public function testResultsHeldBack(): void
    {
        $this->assertSame(['', 'open', '', 'few', 'few', '', ''], [
            P::held(self::row(), 'open', 0), P::held(self::row(['admin_results' => 'after_close']), 'open', 9), P::held(self::row(['admin_results' => 'after_close']), 'archived', 1),
            P::held(self::row(['min_votes' => 5]), 'open', 4), P::held(self::row(['min_votes' => 5]), 'closed', 4), P::held(self::row(['min_votes' => 5]), 'open', 5),
            P::held(self::row(['anonymous' => 0, 'min_votes' => 5, 'admin_results' => 'after_close']), 'open', 1),
        ]);
    }

    public function testNames(): void
    {
        $this->assertSame([true, false, false, false], [P::named(self::row(['anonymous' => 0])), P::named(self::row(['anonymous' => 0, 'names_withheld' => 1])), P::named(self::row(['anonymous' => 0, 'names_withheld' => null])), P::named(self::row())]);
        // created, first vote, last save: the numbers of the Audit Log's rows.
        $this->assertSame([true, true, false, false, false], [P::namedAllAlong(10, 20, 0), P::namedAllAlong(10, 20, 15), P::namedAllAlong(10, 20, 21), P::namedAllAlong(0, 20, 0), P::namedAllAlong(10, 0, 0)]);
    }

    public function testDates(): void
    {
        $this->assertSame([null, '2028-02-29 10:30:00', '2028-02-29 10:30:05', false, false, false, false, false], [P::date(' '), P::date('2028-02-29T10:30'), P::date('2028-02-29 10:30:05'), P::date('2027-02-29T10:30'), P::date('2027-01-01T24:00'), P::date('tomorrow'), P::date('2027-01-01'), P::date('1999-12-31T10:00')]);
        $this->assertSame([0, 0, 3, 1000, -1, -1, -1, -1], [P::minVotes(''), P::minVotes('0'), P::minVotes('3'), P::minVotes('1000'), P::minVotes('2'), P::minVotes('1001'), P::minVotes('-5'), P::minVotes('many')]);
    }

    public function testChecks(): void
    {
        $now = '2026-10-03 12:00:00';
        $in = ['question' => 'Q?', 'description' => '', 'choices' => ['A', 'B'], 'starts_at' => null, 'ends_at' => null, 'department' => 0, 'department_ok' => true, 'anonymous' => true, 'admin_results' => 'always', 'min_votes' => 0];
        $check = static function (array $over, ?object $old = null, bool $voted = false) use ($in, $now) { return P::check($over + $in, $old, ['A', 'B'], $voted, $now); };
        $this->assertSame('', $check([]));
        foreach (['date' => ['starts_at' => false], 'dates' => ['starts_at' => '2026-10-05 00:00:00', 'ends_at' => '2026-10-05 00:00:00'], 'ended' => ['ends_at' => '2026-10-03 12:00:00'], 'department' => ['department' => 5, 'department_ok' => false],
            'choices_same' => ['choices' => ['Yes', ' YES']], 'choice_long' => ['choices' => [str_repeat('x', 256), 'B']], 'choices_many' => ['choices' => array_map('strval', range(1, 31))], 'question_long' => ['question' => str_repeat('q', 501)],
            'description_long' => ['description' => str_repeat('d', 1001)], 'min_votes' => ['min_votes' => -1], 'question' => ['choices' => ['A']]] as $code => $over) $this->assertSame($code, $check($over), $code);
        $this->assertSame('', $check(['question' => str_repeat('س', 500), 'choices' => [str_repeat('ش', 255), 'B']]));
        // An old poll keeps what is not as it would be asked for today.
        $old = self::row(['question' => str_repeat('q', 600), 'ends_at' => '2026-01-01 00:00:00', 'audience_department_id' => 5]);
        $this->assertSame('', $check(['question' => str_repeat('q', 600), 'ends_at' => '2026-01-01 00:00:00', 'department' => 5, 'department_ok' => false], $old));
        $this->assertSame(['mode_locked', 'content_locked', 'choices_locked', ''], [$check(['anonymous' => false], self::row(), true), $check(['description' => 'x'], self::row(), true), $check(['choices' => ['A', 'C']], self::row(), true), $check(['ends_at' => '2026-12-01 00:00:00'], self::row(), true)]);
    }

    public function testChoicesKeepTheirIds(): void
    {
        $this->assertSame(['keep' => [3 => 0, 1 => 1], 'add' => [2 => 'D'], 'drop' => [2]], P::choiceChanges([1 => 'A', 2 => 'B', 3 => 'C'], ['C', 'A', 'D']));
    }
}
