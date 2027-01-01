<?php
namespace WorkforceOne\DayOffWork\Data;

if (!defined('ABSPATH')) exit;

/**
 * The tables of "Work on a day off" (3.31.237, docs/tasks/work-on-day-off.md §3): the requests, and one row per earned substitute day.
 * open_key is "employee|date" while a request is live and NULL after, so the UNIQUE key allows one a person and day; a request earns one
 * day at the most (request_id is UNIQUE).
 */
final class DayOffWorkSchema
{
    /** Creates or updates both tables of the container's prefix (the upgrade step). */
    public static function create(\wpdb $db): void
    {
        require_once ABSPATH . 'wp-admin/includes/upgrade.php';
        $c = $db->get_charset_collate();
        dbDelta(self::requestsSql($db->prefix . 'ews_day_off_requests', $c));
        dbDelta(self::daysSql($db->prefix . 'ews_substitute_days', $c));
    }

    public static function requestsSql(string $table, string $collate): string
    {
        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            employee_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            start_time TIME NOT NULL,
            end_time TIME NOT NULL,
            schedule_type VARCHAR(100) NOT NULL,
            reason TEXT NOT NULL,
            source VARCHAR(10) NOT NULL DEFAULT 'employee',
            requested_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'pending',
            reward VARCHAR(6) NOT NULL DEFAULT 'day',
            min_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            expire_days SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            worked_minutes SMALLINT UNSIGNED NULL,
            outcome VARCHAR(8) NULL,
            settled_at DATETIME NULL,
            answered_at DATETIME NULL,
            decided_by BIGINT UNSIGNED NULL,
            decided_at DATETIME NULL,
            decision_note VARCHAR(500) NOT NULL DEFAULT '',
            requested_at DATETIME NOT NULL,
            updated_at DATETIME NULL,
            open_key VARCHAR(40) NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY open_key (open_key),
            KEY employee_date (employee_id,work_date),
            KEY status_date (status,work_date),
            KEY asker (requested_by,id)
        ) {$collate};";
    }

    public static function there(\wpdb $db): bool
    {
        foreach (['ews_day_off_requests', 'ews_substitute_days'] as $t) if ($db->get_var($db->prepare('SHOW TABLES LIKE %s', $db->esc_like($db->prefix . $t))) !== $db->prefix . $t) return false;
        return true;
    }

    public static function daysSql(string $table, string $collate): string
    {
        return "CREATE TABLE {$table} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            employee_id BIGINT UNSIGNED NOT NULL,
            request_id BIGINT UNSIGNED NOT NULL,
            worked_date DATE NOT NULL,
            worked_minutes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
            earned_at DATETIME NOT NULL,
            expires_on DATE NOT NULL,
            state VARCHAR(8) NOT NULL DEFAULT 'free',
            leave_request_id BIGINT UNSIGNED NULL,
            leave_date DATE NULL,
            to_check VARCHAR(10) NOT NULL DEFAULT '',
            reminded_at DATETIME NULL,
            changed_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
            change_reason VARCHAR(500) NOT NULL DEFAULT '',
            updated_at DATETIME NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY request (request_id),
            KEY employee_state (employee_id,state,expires_on),
            KEY state_expiry (state,expires_on),
            KEY leave_request (leave_request_id)
        ) {$collate};";
    }
}
