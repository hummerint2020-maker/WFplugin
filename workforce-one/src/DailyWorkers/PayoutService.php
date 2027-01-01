<?php
namespace WorkforceOne\DailyWorkers;

use WorkforceOne\DailyWorkers\Data\PayoutStore;
use WorkforceOne\Platform\AuditLog;
use WorkforceOne\Platform\WholeSave;

if (!defined('ABSPATH')) exit;

/**
 * What a site's daily workers are owed, paying it and taking that back (3.31.236, docs/tasks/daily-worker-payouts.md). Who may do it is asked by the caller.
 *
 * A $site: {id, name, mode, period, week_start, start, end, rest} (SiteRules mode, daily | weekly, 0 = Sunday, the project's dates or null, rest weekdays).
 */
final class PayoutService
{
    /** @var PayoutStore */
    private $store;
    /** @var WholeSave */
    private $save;
    /** @var PayoutPorts */
    private $ports;
    /** @var AuditLog */
    private $audit;

    public function __construct(PayoutStore $store, WholeSave $save, PayoutPorts $ports, AuditLog $audit)
    {
        $this->store = $store;
        $this->save = $save;
        $this->ports = $ports;
        $this->audit = $audit;
    }

    /**
     * The payout that covers a day, as it was paid; else what is owed now for its period, and what is missing from it.
     * @param array<string,mixed> $site
     * @return array{start:string,end:string,paid:?object,lines:array<int,array<string,mixed>>,amount:float,advance:float,net:float,day_ids:list<int>,items:list<array{kind:string,date:string,workers:list<int>,signed:int,change:int}>,names:array<int,string>,seal:string,left:int}|null
     *         left: days recorded in a paid period that are in no payout; null = it could not be read, so nobody knows
     */
    public function view(array $site, string $date): ?array
    {
        $v = $this->ports->complete(function () use ($site, $date) {
            $range = PayRules::period($date, $site['period'], $site['week_start']);
            $s = PayPeriods::stretch($date, $site['period'], $site['week_start'], $this->store->valid($site['id'], min($range[0], $date)));
            return $s['payout'] ? $this->paid($site['id'], $s) : $this->owed($site, $s['start'], $s['end']);
        });
        return is_array($v) ? $v : null;
    }

    /** One payout by its number, cancelled or not, as view() gives a paid one. @return array<string,mixed>|null */
    public function one(int $id): ?array
    {
        $v = $this->ports->complete(function () use ($id) {
            $p = $this->store->payout($id);
            return $p ? $this->paid((int) $p->location_id, ['start' => (string) $p->period_start, 'end' => (string) $p->period_end, 'payout' => $id]) : null;
        });
        return is_array($v) && $v['paid'] ? $v : null;
    }

    /**
     * Why a payout as it was seen cannot be locked now.
     * @param array<string,mixed> $site
     * @param array<string,mixed>|null $v view()
     * @return string '' | unread | paid | update | open | open_today | nothing | changed | ask
     */
    public function refusal(array $site, ?array $v, string $seal, bool $sure): string
    {
        if ($v === null) return 'unread';
        if ($v['paid']) return 'paid';
        $open = $this->openYet($site, $v['end']);
        if ($open !== '') return $open;
        if (!$v['lines'] || $v['amount'] <= 0) return 'nothing';
        if ($seal !== '' && !hash_equals($v['seal'], $seal)) return 'changed';
        return PayoutCheck::needsYes($v['items']) && (!$sure || $seal === '') ? 'ask' : '';
    }

    /** '' when a period that ends on $end may be paid now; update (the plugin's tables are not up to date), open (days still to come) or open_today (today's sheet is not saved). @param array<string,mixed> $site */
    public function openYet(array $site, string $end): string
    {
        if (!$this->ports->schemaReady()) return 'update';
        $today = $this->ports->today();
        if ($end > $today) return 'open';
        return $end === $today && SiteRules::allows($site['mode'], 'foreman') && !$this->store->hasSheet($site['id'], $today) ? 'open_today' : '';
    }

    /**
     * Pays a period and locks its days. $photo is saved already: when the answer is an error and the save is not uncertain(), the caller deletes it.
     * @param array<string,mixed> $site
     * @param object|null $on WholeSave::connection() from before the first read of what is asked, here when null
     * @return array{id?:int,error?:string}
     */
    public function pay(array $site, string $date, string $photo, string $seal, bool $sure, ?object $on = null): array
    {
        $on = $on ?? $this->save->connection();   // before the lock: when the answer about it is lost, the lock is not held
        return $this->ports->lock(function () use ($site, $date, $photo, $seal, $sure, $on) {
            if (!$this->ports->schemaReady()) return ['error' => $this->save->same($on) ? 'update' : 'unread'];
            $v = $this->view($site, $date);
            $why = $this->refusal($site, $v, $seal, $sure);
            if ($v === null || $why !== '') return ['error' => $this->save->same($on) ? $why : 'unread'];
            $id = 0;
            $saved = $this->save->run(function () use ($site, $photo, $v, &$id) {
                $this->save->about('daily_site', $site['id']);
                $id = $this->store->addPayout(['location_id' => $site['id'], 'period_start' => $v['start'], 'period_end' => $v['end'], 'amount' => $v['amount'], 'advance' => $v['advance'], 'net' => $v['net'],
                    'photo_key' => $photo, 'paid_by' => $this->ports->actorId(), 'paid_at' => $this->ports->now()]);
                if (!$id) return WholeSave::FAILED;
                foreach ($v['lines'] as $l) {
                    if (!$this->store->addLine(['payout_id' => $id, 'worker_id' => $l['worker_id'], 'days' => $l['days'], 'extra_hours' => $l['extra_hours'], 'amount' => $l['amount'], 'advance' => $l['advance'], 'net' => $l['net'], 'rate' => $l['rate']])) return WholeSave::FAILED;
                }
                if ($this->store->payDays($v['day_ids'], $id) !== count($v['day_ids'])) return WholeSave::FAILED;
                $without = PayoutCheck::auditText($v['items']);
                $this->audit->record('dw_payout', 'daily_site', $site['id'], 'Payout recorded: ' . $site['name'] . ' ' . $v['start'] . ' – ' . $v['end'] . ($without !== '' ? '; locked without: ' . $without : ''));
                return true;
            }, function () use ($photo) {
                return $this->store->savedWithPhoto($photo);
            }, $on);
            return $saved === true ? ['id' => $id] : ['error' => WholeSave::FAILED];
        }, ['error' => 'busy']);
    }

    /**
     * Takes a payout back: its days are open again and its advances owed again. What the workers were already given goes off their next payout as an advance.
     * @param string $site its name, for the Audit Log
     * @param string $handed who got the money: all | none | some
     * @param list<int> $workers those who did, for "some"
     * @return array{payout?:object,error?:string,other?:string} other: the number of the sheet to cancel first
     */
    public function cancel(int $id, string $site, string $reason, string $handed, array $workers, ?object $on = null): array
    {
        $reason = trim($reason);
        if ($reason === '') return ['error' => 'cancel_reason'];
        if (!in_array($handed, ['all', 'none', 'some'], true)) return ['error' => 'handed'];
        $on = $on ?? $this->save->connection();
        return $this->ports->lock(function () use ($id, $site, $reason, $handed, $workers, $on) {
            if (!$this->ports->schemaReady()) return ['error' => $this->save->same($on) ? 'update' : 'unread'];
            [$p, $lines, $others] = $this->ports->complete(function () use ($id) {
                $p = $this->store->payout($id);
                return [$p, $p ? $this->store->lines($id) : [], $p ? $this->store->valid((int) $p->location_id, (string) $p->period_start) : []];
            }) ?? [null, null, null];
            if ($lines === null || !$this->save->same($on)) return ['error' => 'unread'];
            if (!$p) return ['error' => 'access'];
            if ((int) $p->cancel_slot) return ['error' => 'cancelled'];
            // Paid later over some of the same days (versions before 3.31.236 could): they would still look paid.
            foreach ($others as $o) if ($o['id'] > $id && $o['start'] <= (string) $p->period_end) return ['error' => 'overlap', 'other' => PayPeriods::number($o['start'], $o['id'])];
            $net = $got = [];
            foreach ($lines as $l) if ((float) $l->net > 0) $net[(int) $l->worker_id] = (float) $l->net;
            if ($handed === 'all') $got = $net;
            if ($handed === 'some') {
                $got = array_intersect_key($net, array_flip(array_map('intval', $workers)));
                if (!$got) return ['error' => 'handed'];
            }
            $now = $this->ports->now();
            $by = $this->ports->actorId();
            $reason = mb_substr($reason, 0, 1000);
            $saved = $this->save->run(function () use ($id, $p, $site, $reason, $net, $got, $now, $by) {
                $this->save->about('daily_payout', $id);
                if (!$this->store->cancel($id, $by, $now, $reason) || $this->store->openPaidDays($id) === false) return WholeSave::FAILED;
                foreach ($got as $w => $amount) {
                    if (!$this->store->addAdvance(['worker_id' => $w, 'location_id' => (int) $p->location_id, 'amount' => $amount, 'given_on' => (string) $p->period_start, 'by_user' => $by, 'created_at' => $now, 'from_payout' => $id])) return WholeSave::FAILED;
                }
                $this->audit->record('dw_payout_cancel', 'daily_site', (int) $p->location_id, 'Payout ' . PayPeriods::number((string) $p->period_start, $id) . ' cancelled' . ((int) $p->paid_by === $by ? ' by who recorded it' : '') . ': ' . $site . ' ' . $p->period_start . ' – ' . $p->period_end
                    . '; money handed to ' . count($got) . ' of ' . count($net) . ' — ' . $reason);
                return true;
            }, function () use ($id, $by, $now) {
                $p = $this->store->payout($id, true);
                return $p && (int) $p->cancel_slot === $id && (int) $p->cancelled_by === $by && (string) $p->cancelled_at === $now;
            }, $on);
            return $saved === true ? ['payout' => $p] : ['error' => WholeSave::FAILED];
        }, ['error' => 'busy']);
    }

    /** The signed sheet's photo was wrong: another takes its place and the old one is kept. $photo as in pay(). @return string '' or an error code */
    public function replacePhoto(int $id, string $site, string $photo, string $reason, ?object $on = null): string
    {
        $reason = trim($reason);
        if ($reason === '') return 'reason';
        $on = $on ?? $this->save->connection();
        $r = $this->ports->lock(function () use ($id, $site, $photo, $reason, $on) {
            if (!$this->ports->schemaReady()) return ['error' => $this->save->same($on) ? 'update' : 'unread'];
            $p = $this->ports->complete(function () use ($id) { return [$this->store->payout($id)]; });
            if ($p === null || !$this->save->same($on)) return ['error' => 'unread'];
            $p = $p[0];
            if (!$p) return ['error' => 'access'];
            if ((int) $p->cancel_slot) return ['error' => 'cancelled'];
            $before = self::photosBefore($p);
            $before[] = ['key' => (string) $p->photo_key, 'by' => $this->ports->actorId(), 'at' => $this->ports->now(), 'why' => mb_substr($reason, 0, 1000)];
            $saved = $this->save->run(function () use ($id, $p, $site, $photo, $reason, $before) {
                $this->save->about('daily_payout', $id);
                if (!$this->store->setPhoto($id, (string) $p->photo_key, $photo, (string) json_encode($before, JSON_UNESCAPED_UNICODE))) return WholeSave::FAILED;
                $this->audit->record('dw_payout_photo', 'daily_site', (int) $p->location_id, 'Photo of payout ' . PayPeriods::number((string) $p->period_start, $id) . ' replaced: ' . $site . ' — ' . mb_substr($reason, 0, 1000));
                return true;
            }, function () use ($photo) {
                return $this->store->savedWithPhoto($photo);
            }, $on);
            return $saved === true ? [] : ['error' => WholeSave::FAILED];
        }, ['error' => 'busy']);
        return (string) ($r['error'] ?? '');
    }

    /** The photos that were replaced, the oldest first. @return list<array{key:string,by:int,at:string,why:string}> */
    public static function photosBefore(object $payout): array
    {
        $out = [];
        foreach ((array) json_decode((string) ($payout->photos_before ?? ''), true) as $x) if (is_array($x)) $out[] = ['key' => (string) ($x['key'] ?? ''), 'by' => (int) ($x['by'] ?? 0), 'at' => (string) ($x['at'] ?? ''), 'why' => (string) ($x['why'] ?? '')];
        return $out;
    }

    /** @return array{latest:array<int,object>,cancelled:array<int,object>} a site's last payouts, and the cancelled ones of these days */
    public function history(int $site, string $start, string $end): array
    {
        return ['latest' => $this->store->latest($site, 8), 'cancelled' => $this->store->cancelled($site, $start, $end)];
    }

    /** The valid payout that covers a day. */
    public function paidFor(int $site, string $date): ?object
    {
        return $this->store->covering($site, $date);
    }

    /** Earlier periods that are still owed, the newest first. @param array<string,mixed> $site @return list<array{start:string,end:string}> */
    public function unpaidBefore(array $site, string $before): array
    {
        $days = $this->store->owedDates($site['id'], $before, 60);
        return $days ? PayPeriods::unpaid($days, $site['period'], $site['week_start'], $this->store->valid($site['id'], PayRules::period((string) end($days), $site['period'], $site['week_start'])[0]), 8) : [];
    }

    /** What is left of the advances given up to a day, per worker who ever had one. @param list<int> $workers @return array<int,float> */
    public function advancesLeft(array $workers, string $until): array
    {
        $given = $this->store->advancesGiven($workers);
        $taken = $given ? $this->store->advancesTaken($workers) : [];
        $out = [];
        foreach ($given as $w => $g) $out[$w] = AdvanceRules::available($g, $taken[$w] ?? [], $until);
        return $out;
    }

    /** @param array{start:string,end:string,payout:int} $s @return array<string,mixed> */
    private function paid(int $site, array $s): array
    {
        $p = $this->store->payout($s['payout']);
        $days = (int) ($p->cancel_slot ?? 0) ? [] : $this->store->paidDays($s['payout']);
        $rates = self::rates($days);
        $lines = [];
        foreach ($this->store->lines($s['payout']) as $l) {
            $w = (int) $l->worker_id;
            $lines[$w] = ['worker_id' => $w, 'name' => (string) $l->name, 'trade' => (string) $l->trade, 'rate' => $l->rate !== null ? (float) $l->rate : ($rates[$w] ?? null), 'days' => (float) $l->days, 'extra_hours' => (float) $l->extra_hours,
                'amount' => (float) $l->amount, 'advance' => (float) $l->advance, 'net' => (float) $l->net];
        }
        $left = 0;
        foreach ($p && !(int) $p->cancel_slot ? $this->store->openDays($site, $s['start'], $s['end']) : [] as $d) if ((float) $d['amount'] > 0) $left++;
        return ['start' => $s['start'], 'end' => $s['end'], 'paid' => $p, 'lines' => $lines, 'amount' => (float) ($p->amount ?? 0), 'advance' => (float) ($p->advance ?? 0), 'net' => (float) ($p->net ?? 0), 'day_ids' => [], 'items' => [], 'names' => [], 'seal' => '', 'left' => $left];
    }

    /** @param array<string,mixed> $site @return array<string,mixed> */
    private function owed(array $site, string $start, string $end): array
    {
        $days = $this->store->openDays($site['id'], $start, $end);
        $who = [];
        foreach ($days as $d) $who[(int) $d['worker_id']] = $d;
        $p = PayRules::payout($days, $this->advancesLeft(array_keys($who), $end));
        $rates = self::rates($days);
        $lines = [];
        foreach ($p['lines'] as $w => $l) $lines[$w] = $l + ['name' => (string) $who[$w]['name'], 'trade' => (string) $who[$w]['trade'], 'rate' => $rates[$w] ?? null];
        $items = PayoutCheck::items(['site' => $site['id'], 'start' => $start, 'end' => $end, 'today' => $this->ports->today(), 'mode' => $site['mode'], 'site_start' => $site['start'], 'site_end' => $site['end'], 'rest' => $site['rest'],
            'moves' => $this->store->moves($site['id'], $end), 'sheets' => $this->store->sheets($site['id'], $start, $end), 'records' => $this->store->records($site['id'], $start, $end), 'changes' => $this->store->waiting($site['id'], $start, $end)]);
        $missing = $items ? array_values(array_unique(array_merge(...array_column($items, 'workers')))) : [];
        return ['start' => $start, 'end' => $end, 'paid' => null, 'lines' => $lines, 'amount' => $p['amount'], 'advance' => $p['advance'], 'net' => $p['net'], 'day_ids' => array_values(array_map('intval', array_column($days, 'id'))),
            'items' => $items, 'names' => $this->store->names($missing), 'seal' => PayoutCheck::seal($site['id'], $start, $end, $lines, $items), 'left' => 0];
    }

    /** The daily rate of each worker's days; null when they have several. @param list<array<string,mixed>> $days @return array<int,float|null> */
    private static function rates(array $days): array
    {
        $out = [];
        foreach ($days as $d) {
            $w = (int) $d['worker_id'];
            $r = (float) $d['daily_rate'];
            $out[$w] = !array_key_exists($w, $out) || $out[$w] === $r ? $r : null;
        }
        return $out;
    }
}
