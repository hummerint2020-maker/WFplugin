<?php
namespace WorkforceOne\DailyWorkers;

if (!defined('ABSPATH')) exit;

/** What PayoutService reaches in the plugin (3.31.236): the clock, who is asking, and the daily workers' money lock. */
interface PayoutPorts
{
    public function now(): string;
    public function today(): string;
    public function actorId(): int;
    /** Whether the plugin's tables are up to date. */
    public function schemaReady(): bool;
    /** @return mixed what $read returned; null when one of its reads failed, so what it found may not be used */
    public function complete(callable $read);
    /** Runs $fn under the lock that every save of a day, an advance or a payout takes. @return mixed what it returned, or $busy */
    public function lock(callable $fn, array $busy);
}
