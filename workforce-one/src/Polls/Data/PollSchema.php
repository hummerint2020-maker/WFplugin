<?php
namespace WorkforceOne\Polls\Data;

if (!defined('ABSPATH')) exit;

/**
 * The polls' tables (docs/tasks/polls-hardening.md §1). Moved here in 3.31.238, which added to ews_polls what comes after updated_at, and the table of who is still
 * to be told that a poll is open.
 */
final class PollSchema
{
    /** @return list<string> for dbDelta() */
    public static function sql(string $prefix, string $collate): array
    {
        return [
            "CREATE TABLE {$prefix}ews_polls (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    question TEXT NOT NULL,
                    description TEXT NULL,
                    status VARCHAR(20) NOT NULL DEFAULT 'active',
                    show_homepage TINYINT(1) NOT NULL DEFAULT 1,
                    starts_at DATETIME NULL,
                    ends_at DATETIME NULL,
                    audience_department_id BIGINT UNSIGNED NULL,
                    results_visibility VARCHAR(20) NOT NULL DEFAULT 'after_vote',
                    allow_change TINYINT(1) NOT NULL DEFAULT 0,
                    anonymous TINYINT(1) NOT NULL DEFAULT 1,
                    notified_at DATETIME NULL,
                    created_by BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    updated_at DATETIME NULL,
                    rev VARCHAR(16) NOT NULL DEFAULT '',
                    closed_at DATETIME NULL,
                    notify TINYINT(1) NOT NULL DEFAULT 0,
                    admin_results VARCHAR(12) NOT NULL DEFAULT 'always',
                    min_votes SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                    names_withheld TINYINT(1) NULL,
                    unseen TINYINT(1) NOT NULL DEFAULT 0,
                    PRIMARY KEY(id),
                    KEY status(status),
                    KEY homepage(show_homepage,status),
                    KEY dates(starts_at,ends_at)
                ) {$collate};",
            "CREATE TABLE {$prefix}ews_poll_options (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    poll_id BIGINT UNSIGNED NOT NULL,
                    option_text VARCHAR(255) NOT NULL,
                    sort_order INT NOT NULL DEFAULT 0,
                    PRIMARY KEY(id),
                    KEY poll_order(poll_id,sort_order),
                    KEY poll_id(poll_id)
                ) {$collate};",
            "CREATE TABLE {$prefix}ews_poll_votes (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    poll_id BIGINT UNSIGNED NOT NULL,
                    option_id BIGINT UNSIGNED NOT NULL,
                    employee_id BIGINT UNSIGNED NOT NULL,
                    user_id BIGINT UNSIGNED NOT NULL,
                    voted_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                    PRIMARY KEY(id),
                    UNIQUE KEY employee_poll(poll_id,employee_id),
                    KEY poll_option(poll_id,option_id),
                    KEY employee_id(employee_id)
                ) {$collate};",
            "CREATE TABLE {$prefix}ews_poll_notices (
                    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
                    poll_id BIGINT UNSIGNED NOT NULL,
                    employee_id BIGINT UNSIGNED NOT NULL,
                    user_id BIGINT UNSIGNED NOT NULL DEFAULT 0,
                    state VARCHAR(10) NOT NULL DEFAULT 'wait',
                    tries TINYINT UNSIGNED NOT NULL DEFAULT 0,
                    next_at DATETIME NOT NULL,
                    push_url TEXT NULL,
                    updated_at DATETIME NULL,
                    PRIMARY KEY(id),
                    UNIQUE KEY poll_person(poll_id,employee_id),
                    KEY due(state,next_at)
                ) {$collate};",
        ];
    }
}
