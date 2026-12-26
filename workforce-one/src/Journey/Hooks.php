<?php
namespace WorkforceOne\Journey;

if (!defined('ABSPATH')) exit;

/** WordPress hooks of the employee journey (3.31.222). Every handler refuses while the feature is off. */
final class Hooks
{
    public const ACTIONS = ['open', 'tick', 'undo', 'skip', 'add', 'day', 'decline', 'reopen', 'link', 'remind', 'list', 'starter', 'groups'];

    /** @param object $plugin The plugin instance that implements the handlers. */
    public static function register($plugin): void
    {
        foreach (self::ACTIONS as $a) add_action('admin_post_ews_journey_' . $a, [$plugin, 'journey_' . $a . '_action']);
        add_action('ews_journey_tick', [$plugin, 'journey_tick']);
    }
}
