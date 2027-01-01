<?php
use PHPUnit\Framework\TestCase;

/**
 * A leave is saved whole or not at all (3.31.227, docs/tasks/leave-atomic.md): nothing of the leave module opens a transaction by itself, so none can go on after a
 * lost connection. Behaviour: tests/e2e_leave_atomic.py.
 */
final class WholeSaveUseTest extends TestCase
{
    public function test_every_leave_transaction_goes_through_whole_save(): void
    {
        $root = dirname(__DIR__, 2) . '/workforce-one/';
        $files = array_merge((array) glob($root . 'includes/trait-leave*.php'), [$root . 'includes/trait-admin-requests.php'], (array) glob($root . 'src/Leave/*.php'), (array) glob($root . 'src/Leave/Data/*.php'));
        $this->assertGreaterThan(20, count($files));
        foreach ($files as $f) {
            $code = '';
            foreach (token_get_all((string) file_get_contents((string) $f)) as $t) if (!is_array($t) || !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) $code .= is_array($t) ? $t[1] : $t;
            $own = basename((string) $f) === 'WordPressLeaveLimitStore.php' ? 1 : 0;   // steady() asks whether a transaction keeps its connection, and writes nothing
            $this->assertSame($own, substr_count($code, 'START TRANSACTION'), (string) $f);
            $this->assertStringNotContainsString("'COMMIT'", $code, (string) $f);
        }
    }

    /** Each save says what it saves, so one nobody can be sure of is written down with its number. */
    public function test_every_leave_save_says_which_request_it_is(): void
    {
        $root = dirname(__DIR__, 2) . '/workforce-one/';
        $saves = 0;
        foreach (['includes/trait-leave.php', 'includes/trait-leave-files.php', 'includes/trait-admin-requests.php', 'src/Leave/HolidayRefundService.php', 'src/Leave/LeaveReturnService.php', 'src/Leave/CarryService.php', 'includes/trait-leave-admin.php'] as $f) {
            $code = (string) file_get_contents($root . $f);
            foreach (preg_split('/(?:leave_transaction|leave_transaction_result|->run)\(function/', $code) as $i => $part) {
                if (!$i) continue;
                $saves++;
                $this->assertMatchesRegularExpression('/->about\(|leave_insert_request\(/', substr($part, 0, 420), $f . ' save ' . $i);
            }
        }
        $this->assertGreaterThan(15, $saves);
    }

    /** Advances and payroll too (3.31.231, docs/tasks/money-atomic.md); behaviour: tests/e2e_money_atomic.py. */
    public function test_every_save_of_money_goes_through_whole_save(): void
    {
        $root = dirname(__DIR__, 2) . '/workforce-one/';
        $files = array_merge([$root . 'includes/trait-advances.php', $root . 'includes/trait-payroll.php'], (array) glob($root . 'src/Payroll/*.php'));
        $this->assertGreaterThan(5, count($files));
        foreach ($files as $f) {
            $code = (string) file_get_contents((string) $f);
            foreach (['START TRANSACTION', "'COMMIT'", "'ROLLBACK'"] as $sql) $this->assertStringNotContainsString($sql, $code, (string) $f);
            // What a write answers is always looked at: none stands by itself on a line, or right after a brace or a semicolon.
            $this->assertDoesNotMatchRegularExpression('/(?:^|[;{}])\s*\$wpdb->(?:insert|update|delete|replace|query)\(/m', $code, (string) $f);
        }
        foreach (['trait-advances.php' => 6, 'trait-payroll.php' => 3] as $f => $n) {
            $code = (string) file_get_contents($root . 'includes/' . $f);
            $this->assertSame($n, substr_count($code, '$save->run('), $f);
            foreach (array_slice(explode('$save->run(', $code), 1) as $i => $part) $this->assertStringContainsString('$save->about(', substr($part, 0, 620), $f . ' save ' . $i);
            // One statement by itself says whose it is too (payroll_adjust_locked() is given its statement by the bonus and the removal).
            foreach (array_slice(preg_split('/\$save->one\((?!\$write)|payroll_adjust_locked\(\S+,(?=function)/', $code) ?: [], 1) as $i => $part) $this->assertStringContainsString('->about(', substr($part, 0, 160), $f . ' one ' . $i);
        }
    }

    /** The daily workers (3.31.236, docs/tasks/daily-worker-payouts.md); behaviour: tests/e2e_daily_workers_atomic.py. */
    public function test_every_save_of_the_daily_workers_goes_through_whole_save(): void
    {
        $root = dirname(__DIR__, 2) . '/workforce-one/';
        $files = array_merge([$root . 'includes/trait-daily-workers.php'], (array) glob($root . 'src/DailyWorkers/*.php'), (array) glob($root . 'src/DailyWorkers/Data/*.php'));
        $this->assertGreaterThan(8, count($files));
        foreach ($files as $f) {
            $code = (string) file_get_contents((string) $f);
            foreach (['START TRANSACTION', "'COMMIT'", "'ROLLBACK'"] as $sql) $this->assertStringNotContainsString($sql, $code, (string) $f);
        }
        $code = (string) file_get_contents($root . 'includes/trait-daily-workers.php');
        foreach (array_slice(preg_split('/\$save->run\(function|\},function\(\$save\)/', $code) ?: [], 1) as $i => $part) if (strpos($part, '()use($write,$save)') !== 0) $this->assertStringContainsString('$save->about(', substr($part, 0, 420), 'save ' . $i);
        // Each thing a person asks for begins with dw_told(), so a right or a setting that was not read is never the answer.
        foreach (['dw_save_sheet', 'dw_self_record', 'dw_request_change', 'dw_decide_change', 'dw_add_advance', 'dw_quick_add', 'dw_move', 'dw_delete_worker', 'dw_cancel_payout', 'dw_mark_paid', 'dw_admin_set_day'] as $fn) {
            $this->assertMatchesRegularExpression('/function ' . $fn . '\([^{]*\)\{ return \$this->dw_told\(/', $code, $fn);
        }
    }

    /** Work on a day off (3.31.237, docs/tasks/work-on-day-off.md); behaviour: tests/e2e_day_off_work_atomic.py. */
    public function test_every_save_of_work_on_a_day_off_goes_through_whole_save(): void
    {
        $root = dirname(__DIR__, 2) . '/workforce-one/';
        $files = array_merge((array) glob($root . 'includes/trait-day-off*.php'), (array) glob($root . 'src/DayOffWork/*.php'), (array) glob($root . 'src/DayOffWork/Data/*.php'));
        $this->assertGreaterThan(12, count($files));
        $n = 0;
        foreach ($files as $f) {
            $code = (string) file_get_contents((string) $f);
            foreach (['START TRANSACTION', "'COMMIT'", "'ROLLBACK'", 'Platform\\Transaction', '->begin('] as $x) $this->assertStringNotContainsString($x, $code, (string) $f);
            foreach (array_slice(preg_split('/save->(?:run|one)\(/', $code) ?: [], 1) as $i => $part) {
                $n++;
                $this->assertMatchesRegularExpression('/save->about\(|\$this->agree\(/', substr($part, 0, 460), $f . ' save ' . $i);
            }
        }
        $this->assertSame(10, $n);
        // A store writes only from inside one: no service calls a write of a store outside it, but the leave's own (hold, use, give back), which run in the leave's save.
        $code = (string) file_get_contents($root . 'src/Platform/Services.php');
        foreach (['DayOffRequestService', 'DayOffSettleService', 'SubstituteDayService'] as $c) $this->assertMatchesRegularExpression('/new ' . $c . '\([^;]*\$this->wholeSave\(\)/', $code);
    }
}
