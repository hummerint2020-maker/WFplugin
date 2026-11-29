<?php
namespace WorkforceOne\Schedule;

if (!defined('ABSPATH')) exit;

/** WordPress hooks of the schedule planner (3.31.170). Always registered; each handler refuses while the planner is off. */
final class PlannerHooks
{
    /** @param object $plugin The plugin instance that implements the handlers. */
    public static function register($plugin): void
    {
        add_action('admin_post_ews_sp_plan', [$plugin, 'sp_plan_handler']);
        add_action('admin_post_ews_sp_discard', [$plugin, 'sp_discard_handler']);
        add_action('admin_post_ews_sp_edit', [$plugin, 'sp_edit_handler']);
        add_action('admin_post_ews_sp_refresh', [$plugin, 'sp_refresh_handler']);
        add_action('admin_post_ews_sp_apply', [$plugin, 'sp_apply_handler']);
        add_action('admin_post_ews_sp_ask', [$plugin, 'sp_ask_handler']);
        add_action('admin_post_ews_sp_undo', [$plugin, 'sp_undo_handler']);
        add_action('admin_post_ews_sp_chat_reset', [$plugin, 'sp_chat_reset_handler']);   // 3.31.171
        add_action('admin_post_ews_sp_prefs_save', [$plugin, 'sp_prefs_save_handler']);
        add_action('admin_post_ews_sp_employee_save', [$plugin, 'sp_employee_save_handler']);
    }
}
