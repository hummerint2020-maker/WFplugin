<?php
namespace WorkforceOne\Polls;

if (!defined('ABSPATH')) exit;

/** What PollNotices reaches in the plugin (3.31.238). */
interface PollNoticePorts
{
    public function now(): string;
    /** now() and some minutes. */
    public function after(int $minutes): string;
    /** Who a poll is for now and can be told: active, with an app account. @return list<array{0:int,1:int}> employee, user */
    public function audience(int $department): array;
    /** Of these employees, the active ones. @param list<int> $employees @return array<int,object> id => wp_user_id, department_id */
    public function here(array $employees): array;
    /** What this request has waiting for phones and WhatsApp leaves first: it is not this batch's. */
    public function begin(): void;
    /** One person's notification, in their language. @return string|null|false the address for their phone ('' = no push for this kind), null = it could not be saved, false = they are not told (switched off, or no longer here) */
    public function tell(int $user, object $poll);
    /** The batch is saved: what goes out with it may leave. */
    public function kept(): void;
    /** It is not: nothing of it leaves. */
    public function dropped(): void;
    /** @param array<int,string> $urls user => address @return array<int,bool|null> user => false: no device took it, try again; null: sent, and no answer came */
    public function push(object $poll, array $urls): array;
}
