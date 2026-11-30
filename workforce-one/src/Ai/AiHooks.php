<?php
namespace WorkforceOne\Ai;

if (!defined('ABSPATH')) exit;

/** WordPress hooks of AI on reports (3.31.172). Always registered; each handler refuses while its feature is off, the tick does nothing. */
final class AiHooks
{
    /** @param object $plugin The plugin instance that implements the handlers. */
    public static function register($plugin): void
    {
        add_action('admin_post_ews_ai_ask', [$plugin, 'air_ask_handler']);
        add_action('admin_post_ews_ai_chat_reset', [$plugin, 'air_chat_reset_handler']);
        add_action('admin_post_ews_ai_summary_regen', [$plugin, 'ais_regen_handler']);
        add_action('ews_ai_summary_tick', [$plugin, 'ais_tick']);
    }
}
