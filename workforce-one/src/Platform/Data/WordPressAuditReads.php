<?php
namespace WorkforceOne\Platform\Data;

if (!defined('ABSPATH')) exit;

use WorkforceOne\Platform\AuditReads;

/** SQL adapter of AuditReads (3.31.175): the Audit Log table, read only. */
final class WordPressAuditReads implements AuditReads
{
    /** @var \wpdb */
    private $db;
    /** @var string */
    private $t;

    public function __construct(\wpdb $db, string $auditTable)
    {
        $this->db = $db;
        $this->t = $auditTable !== '' ? $auditTable : $db->prefix . 'ews_audit_log';
    }

    public function byActionPrefix(string $prefix, string $since, array $except, int $limit): array
    {
        $where = $this->db->prepare('action LIKE %s AND created_at>=%s', $this->db->esc_like($prefix) . '%', $since);
        foreach ($except as $a) $where .= $this->db->prepare(' AND action<>%s', (string) $a);
        return array_values((array) $this->db->get_results("SELECT id,user_id,action,entity_id,details,created_at FROM {$this->t} WHERE {$where} ORDER BY id ASC" . $this->db->prepare(' LIMIT %d', max(1, $limit))));
    }
}
