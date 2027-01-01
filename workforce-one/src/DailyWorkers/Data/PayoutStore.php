<?php
namespace WorkforceOne\DailyWorkers\Data;

if (!defined('ABSPATH')) exit;

/**
 * Payouts, their lines and the advances, and what a payout needs of the days, sheets, moves and changes (3.31.236). A cancelled payout stays in its table
 * (cancel_slot is its own id, 0 = valid) and never counts as paid. A read that failed looks empty: PayoutPorts::complete() goes around the ones that decide money.
 */
interface PayoutStore
{
    /** @return list<array{id:int,start:string,end:string}> the site's valid payouts that end on or after $from */
    public function valid(int $site, string $from): array;
    public function payout(int $id, bool $wait = false): ?object;
    /** The valid payout that covers a day. */
    public function covering(int $site, string $date): ?object;
    /** @return array<int,object> payouts of a site, the newest first, cancelled ones too */
    public function latest(int $site, int $most): array;
    /** @return array<int,object> the cancelled payouts that touch these days, the newest first */
    public function cancelled(int $site, string $start, string $end): array;
    /** @return array<int,object> a payout's lines with the worker's name and trade (LEFT JOIN), by name */
    public function lines(int $payout): array;
    /** @return list<array<string,mixed>> the days a payout paid: id, worker_id, daily_rate, mark */
    public function paidDays(int $payout): array;
    /** @return list<array<string,mixed>> the days not paid yet, with the worker's name and trade, by name */
    public function openDays(int $site, string $start, string $end): array;
    /** @return list<string> days before $before with something owed, the newest first */
    public function owedDates(int $site, string $before, int $most): array;
    public function hasSheet(int $site, string $date): bool;
    /** @return list<string> */
    public function sheets(int $site, string $start, string $end): array;
    /** @return list<array{id:int,worker:int,site:int,from:string}> every move up to $until of the active workers who were ever sent to the site */
    public function moves(int $site, string $until): array;
    /** @return list<array{worker:int,date:string,site:int}> days recorded at the site, and at any site for who was ever sent to it */
    public function records(int $site, string $start, string $end): array;
    /** @return list<array{id:int,date:string,worker:int}> changes that wait on a day not paid yet */
    public function waiting(int $site, string $start, string $end): array;
    /** @param list<int> $workers @return array<int,string> */
    public function names(array $workers): array;
    /** @param list<int> $workers @return array<int,list<array{on:string,amount:float}>> */
    public function advancesGiven(array $workers): array;
    /** What valid payouts took of them; on = the last day of the payout's period. @param list<int> $workers @return array<int,list<array{on:string,amount:float}>> */
    public function advancesTaken(array $workers): array;

    /** @param array<string,mixed> $row @return int its id, 0 = refused */
    public function addPayout(array $row): int;
    /** @param array<string,mixed> $row */
    public function addLine(array $row): bool;
    /** @param array<string,mixed> $row */
    public function addAdvance(array $row): bool;
    /** Marks days paid, only those not paid yet. @param list<int> $days @return int how many */
    public function payDays(array $days, int $payout): int;
    /** @return int|false the days that are open again */
    public function openPaidDays(int $payout);
    /** @return bool false = refused, or already cancelled */
    public function cancel(int $payout, int $by, string $at, string $reason): bool;
    /** @return bool false = refused, or cancelled or another photo meanwhile */
    public function setPhoto(int $payout, string $was, string $key, string $before): bool;
    /** Whether the payout saved with this photo is there; waits for a save that is not finished. */
    public function savedWithPhoto(string $key): bool;
}
