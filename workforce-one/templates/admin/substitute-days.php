<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * wp-admin → Leaves → Substitute days (3.31.237, docs/tasks/work-on-day-off.md; mockup docs/mockups/work-on-day-off/hr-days).
 * Data: EWS_Day_Off_Admin_Trait::substitute_days_view(). Styles: assets/css/admin-day-off.css.
 *
 * @var list<array<string,mixed>> $rows     the earned days: id, name, state, worked, hours, last, leave_day, check, reason, can, min, max
 * @var list<array<string,mixed>> $none     days off worked that earned nothing
 * @var array{free:int,ending:int,check:int} $totals
 * @var int $total
 * @var int $page
 * @var int $pages
 * @var string $state
 * @var int $employee
 * @var array<int,object> $employees
 * @var string $done
 * @var string $error
 * @var string $post_url
 * @var string $page_url
 * @var string $tab_url
 * @var bool $return_tabs
 * @var bool $holiday_tab
 * @var string $limits_tab
 * @var string $files_tab
 */
if (!defined('ABSPATH')) exit;
$tab_link = static function (string $url, string $label, bool $now = false): string { return '<a class="nav-tab' . ($now ? ' nav-tab-active' : '') . '" href="' . esc_url($url) . '">' . esc_html($label) . '</a>'; };
$num = static function ($n): string { return number_format_i18n((float) $n); };
$states = ['' => __('All', 'workforce-one'), 'free' => __('Free', 'workforce-one'), 'ending' => __('End within 2 weeks', 'workforce-one'), 'held' => __('Kept for a leave', 'workforce-one'), 'used' => __('Taken', 'workforce-one'),
    'expired' => __('Expired', 'workforce-one'), 'removed' => __('Removed', 'workforce-one'), 'check' => __('To check', 'workforce-one')];
$why = ['hours' => __('Its hours changed to less than the minimum after it was promised to a leave or taken.', 'workforce-one'), 'late' => __('It came back from a leave, or was earned, after its last day.', 'workforce-one')];
$keep = '<input type="hidden" name="sub_state" value="' . esc_attr($state) . '"><input type="hidden" name="employee" value="' . (int) $employee . '">';
?>
<div class="wrap"><h1><?php esc_html_e('Leave Management', 'workforce-one'); ?></h1>
<nav class="nav-tab-wrapper" style="margin-bottom:12px"><?php echo $tab_link($page_url, __('Types and balances', 'workforce-one')) . ($return_tabs ? $tab_link(add_query_arg('tab', 'return', $page_url), __('Back at work', 'workforce-one')) . $tab_link(add_query_arg('tab', 'changed', $page_url), __('Changed leave days', 'workforce-one')) : '') . ($holiday_tab ? $tab_link(add_query_arg('tab', 'holidays', $page_url), __('Company holidays', 'workforce-one')) : '') . ($limits_tab ? $tab_link($limits_tab, __('Limits and closed days', 'workforce-one')) : '') . $tab_link($tab_url, __('Substitute days', 'workforce-one'), true) . ($files_tab ? $tab_link($files_tab, __('Leave attachments', 'workforce-one')) : ''); // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped above ?></nav>
<?php if ($error !== ''): ?><div class="notice notice-error"><p><?php echo esc_html($error); ?></p></div><?php endif; ?>
<?php if ($done !== ''): ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html($done); ?></p></div><?php endif; ?>
<div class="wfo-dow-hr">
    <div class="wfo-dow-nums"><div><b><?php echo esc_html($num($totals['free'])); ?></b><span><?php esc_html_e('Free', 'workforce-one'); ?></span></div><div><b><?php echo esc_html($num($totals['ending'])); ?></b><span><?php esc_html_e('End within 2 weeks', 'workforce-one'); ?></span></div><div><b><?php echo esc_html($num($totals['check'])); ?></b><span><?php esc_html_e('To check', 'workforce-one'); ?></span></div></div>
    <form method="get" action="<?php echo esc_url(admin_url('admin.php')); ?>" class="wfo-dow-hr-f"><input type="hidden" name="page" value="ews31-leaves"><input type="hidden" name="tab" value="substitute">
        <label><span><?php esc_html_e('Show', 'workforce-one'); ?></span> <select name="sub_state"><?php foreach ($states as $k => $l): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($state, $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select></label>
        <label><span><?php esc_html_e('Employee', 'workforce-one'); ?></span> <select name="employee"><option value="0"><?php esc_html_e('Everyone', 'workforce-one'); ?></option><?php foreach ($employees as $e): ?><option value="<?php echo (int) $e->id; ?>" <?php selected($employee, (int) $e->id); ?>><?php echo esc_html($e->name); ?></option><?php endforeach; ?></select></label>
        <button class="button"><?php esc_html_e('Show', 'workforce-one'); ?></button></form>

    <?php if (!$rows): ?><p class="wfo-dow-hr-none"><?php echo $state === '' && !$employee ? esc_html__('Nobody earned a substitute day yet. One is added here when somebody works enough hours on a day off that was approved.', 'workforce-one') : esc_html__('Nothing to show here.', 'workforce-one'); ?></p><?php endif; ?>
    <ul class="wfo-dow-hr-l">
    <?php foreach ($rows as $r): $cls = $r['check'] !== '' ? 'wait' : (['free' => 'ok', 'held' => 'hold', 'used' => 'used', 'expired' => 'bad', 'removed' => 'bad'][$r['state']] ?? 'bad'); ?>
        <li class="is-<?php echo esc_attr($cls); ?>" data-sub-day="<?php echo (int) $r['id']; ?>" data-state="<?php echo esc_attr($r['state']); ?>">
            <div class="wfo-dow-hr-h"><b dir="auto"><?php echo esc_html($r['name']); ?></b><span><?php echo esc_html($r['state'] === 'held' ? sprintf(/* translators: %s: day */ __('Kept for the leave of %s', 'workforce-one'), $r['leave_day']) : ($r['state'] === 'used' ? sprintf(/* translators: %s: day */ __('Taken on %s', 'workforce-one'), $r['leave_day']) : $states[$r['state']])); ?></span></div>
            <p><?php echo esc_html(sprintf(/* translators: 1: day, 2: time worked */ __('Worked %1$s · %2$s', 'workforce-one'), $r['worked'], $r['hours'])); ?></p>
            <p><?php echo esc_html(sprintf(/* translators: %s: day */ __('Last day: %s', 'workforce-one'), $r['last'])); ?><?php if ($r['reason'] !== ''): ?> · <span dir="auto"><?php echo esc_html(sprintf(/* translators: %s: reason */ __('Reason: %s', 'workforce-one'), $r['reason'])); ?></span><?php endif; ?></p>
            <?php if ($r['check'] !== ''): ?><p class="wfo-dow-hr-w"><?php echo esc_html($why[$r['check']] ?? __('Look at it.', 'workforce-one')); ?></p><?php endif; ?>
            <?php if ($r['can'] || $r['check'] !== ''): ?>
            <div class="wfo-dow-hr-a">
                <?php if ($r['can']): ?>
                <details><summary class="button"><?php esc_html_e('Extend', 'workforce-one'); ?></summary>
                    <form method="post" action="<?php echo esc_url($post_url); ?>"><?php wp_nonce_field('ews_substitute_day_change_' . $r['id'], '_wpnonce', true); ?><input type="hidden" name="action" value="ews_substitute_day_change"><input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>"><input type="hidden" name="what" value="extend"><?php echo $keep; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped above ?>
                        <label><?php esc_html_e('New last day', 'workforce-one'); ?> <input type="date" name="until" min="<?php echo esc_attr($r['min']); ?>" max="<?php echo esc_attr($r['max']); ?>" required></label>
                        <label><?php esc_html_e('Reason', 'workforce-one'); ?> <input type="text" name="reason" maxlength="500" required></label>
                        <button class="button button-primary"><?php esc_html_e('Save the new last day', 'workforce-one'); ?></button></form></details>
                <details><summary class="button"><?php esc_html_e('Remove', 'workforce-one'); ?></summary>
                    <form method="post" action="<?php echo esc_url($post_url); ?>"><?php wp_nonce_field('ews_substitute_day_change_' . $r['id'], '_wpnonce', true); ?><input type="hidden" name="action" value="ews_substitute_day_change"><input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>"><input type="hidden" name="what" value="remove"><?php echo $keep; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped above ?>
                        <label><?php esc_html_e('Reason', 'workforce-one'); ?> <input type="text" name="reason" maxlength="500" required></label>
                        <button class="button button-primary"><?php esc_html_e('Yes, remove the day', 'workforce-one'); ?></button></form></details>
                <?php endif; ?>
                <?php if ($r['check'] !== ''): ?><form method="post" action="<?php echo esc_url($post_url); ?>"><?php wp_nonce_field('ews_substitute_day_change_' . $r['id'], '_wpnonce', true); ?><input type="hidden" name="action" value="ews_substitute_day_change"><input type="hidden" name="id" value="<?php echo (int) $r['id']; ?>"><input type="hidden" name="what" value="checked"><?php echo $keep; // phpcs:ignore WordPress.Security.EscapeOutput -- built escaped above ?><button class="button"><?php esc_html_e('Leave it as it is', 'workforce-one'); ?></button></form><?php endif; ?>
            </div>
            <?php endif; ?>
        </li>
    <?php endforeach; ?>
    </ul>
    <?php if ($pages > 1): ?><p class="wfo-dow-hr-p"><?php $here = add_query_arg(array_filter(['sub_state' => $state, 'employee' => $employee]), $tab_url); ?>
        <?php if ($page > 1): ?><a class="button" href="<?php echo esc_url(add_query_arg('paged', $page - 1, $here)); ?>"><?php esc_html_e('Previous', 'workforce-one'); ?></a><?php endif; ?>
        <span><?php echo esc_html(sprintf(/* translators: 1: page, 2: pages */ __('Page %1$s of %2$s', 'workforce-one'), $num($page), $num($pages))); ?></span>
        <?php if ($page < $pages): ?><a class="button" href="<?php echo esc_url(add_query_arg('paged', $page + 1, $here)); ?>"><?php esc_html_e('Next', 'workforce-one'); ?></a><?php endif; ?></p><?php endif; ?>
    <p class="description"><?php esc_html_e('Extending or removing a day asks for a reason, is written in the Audit Log, and the employee is told. An expired day is not paid in money.', 'workforce-one'); ?></p>

    <?php if ($none): ?>
    <h2><?php esc_html_e('Days off worked that earned nothing', 'workforce-one'); ?></h2>
    <p class="description"><?php esc_html_e('The last 60 days. Correct the attendance if its times are wrong: the day is then counted by itself.', 'workforce-one'); ?></p>
    <ul class="wfo-dow-hr-l">
    <?php foreach ($none as $r): ?>
        <li class="is-<?php echo $r['open'] ? 'wait' : 'bad'; ?>"><div class="wfo-dow-hr-h"><b dir="auto"><?php echo esc_html($r['name']); ?></b><span><?php echo $r['open'] ? esc_html__('No Sign Out: waiting for a correction', 'workforce-one') : ($r['money'] ? esc_html__('No time inside the approved hours', 'workforce-one') : esc_html(sprintf(/* translators: %s: hours, e.g. "4 hours" */ __('Under %s: no day', 'workforce-one'), $r['min']))); ?></span></div>
            <p><?php echo esc_html(sprintf(/* translators: 1: day, 2: time worked */ __('Worked %1$s · %2$s', 'workforce-one'), $r['worked'], $r['hours'])); ?></p></li>
    <?php endforeach; ?>
    </ul>
    <?php endif; ?>
</div></div>
