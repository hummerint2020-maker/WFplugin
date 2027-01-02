<?php
namespace WorkforceOne\Polls;

if (!defined('ABSPATH')) exit;

/** WordPress hooks of Employee Polls (action names unchanged; export is new). */
final class Hooks
{
    /** @param object $plugin The plugin instance that implements the handlers. */
    public static function register($plugin): void
    {
        add_action('admin_post_ews_poll_save', [$plugin, 'poll_save']);
        // 3.31.238: each move says where it goes; the toggle only answers that its page is out of date.
        add_action('admin_post_ews_poll_publish', [$plugin, 'poll_publish']);
        add_action('admin_post_ews_poll_hide', [$plugin, 'poll_hide']);
        add_action('admin_post_ews_poll_close', [$plugin, 'poll_close']);
        add_action('admin_post_ews_poll_restore', [$plugin, 'poll_restore']);
        add_action('admin_post_ews_poll_reopen', [$plugin, 'poll_reopen']);
        add_action('ews_polls_tick', [$plugin, 'polls_tick']);
        add_action('ews_polls_notify', [$plugin, 'polls_tick']);
        add_action('admin_post_ews_poll_toggle', [$plugin, 'poll_toggle']);
        add_action('admin_post_ews_poll_homepage', [$plugin, 'poll_homepage']);
        add_action('admin_post_ews_poll_archive', [$plugin, 'poll_archive']);
        add_action('admin_post_ews_poll_export', [$plugin, 'poll_export']);
        add_action('admin_post_ews_poll_vote', [$plugin, 'poll_vote']);
    }
}
