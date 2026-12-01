<?php
namespace WorkforceOne\Platform;

if (!defined('ABSPATH')) exit;

/** Reads of the Audit Log (3.31.175, AI on reports: the changes made to a final week). SELECT only. */
interface AuditReads
{
    /**
     * Rows whose action starts with $prefix, written on or after $since (Y-m-d H:i:s), oldest first, at most $limit; the actions in
     * $except are left out. Each row: id, user_id, action, entity_id, details, created_at.
     * @param list<string> $except @return list<object>
     */
    public function byActionPrefix(string $prefix, string $since, array $except, int $limit): array;
}
