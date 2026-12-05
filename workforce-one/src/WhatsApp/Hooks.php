<?php
namespace WorkforceOne\WhatsApp;

if (!defined('ABSPATH')) exit;

/** WordPress hooks of WhatsApp notifications (3.31.178). Always registered: each handler refuses or does nothing while off. */
final class Hooks
{
    /** @param object $plugin The plugin instance that implements the handlers. */
    public static function register($plugin): void
    {
        add_action('ews_whatsapp_tick', [$plugin, 'whatsapp_tick']);
        add_action('ews_whatsapp_send', [$plugin, 'whatsapp_send_event']);
        add_action('admin_post_ews_whatsapp_number', [$plugin, 'whatsapp_number_save']);
        add_action('admin_post_ews_whatsapp_prefs', [$plugin, 'whatsapp_prefs_save']);
        add_action('admin_post_ews_whatsapp_test_send', [$plugin, 'whatsapp_test_send']);
        add_action('admin_post_ews_whatsapp_off', [$plugin, 'whatsapp_off']);
        add_action('admin_post_ews_whatsapp_status', [$plugin, 'whatsapp_status']);
        add_action('admin_post_ews_whatsapp_test_connection', [$plugin, 'whatsapp_test_connection']);
        add_action('admin_post_ews_whatsapp_admin_off', [$plugin, 'whatsapp_admin_off']);
        add_action('deleted_user', [$plugin, 'whatsapp_user_deleted']);
        add_action('ews_notifications_cleanup', [$plugin, 'whatsapp_cleanup_while_off'], 20);
        // The log's CSV (3.31.178): registered only while on, so nothing new exists while off.
        if (method_exists($plugin, 'whatsapp_on') && $plugin->whatsapp_on()) add_action('admin_post_ews_whatsapp_log_export', [$plugin, 'whatsapp_log_export']);   // the log is still deleted after 30 days while off (Q-L9)
    }
}
