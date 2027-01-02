<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * My approvals: the manager asks people of their team to work on a day off, and the days already asked or approved (3.31.237,
 * docs/tasks/work-on-day-off.md; mockup docs/mockups/work-on-day-off/ask). Data: EWS_Day_Off_Views_Trait::dow_team_panel(). The people of the chosen day
 * are read by assets/js/day-off.js (admin-post ews_day_off_people).
 *
 * @var array{ask:array<string,mixed>|null,rows:list<array<string,mixed>>,more:int,refused:list<array{name:string,why:string}>} $dow
 * @var string $post_url
 */
if (!defined('ABSPATH')) exit;
use WorkforceOne\Ui\Icons;
// phpcs:disable WordPress.Security.EscapeOutput -- Icons::svg() is static markup
$dow_panel = $dow;
?>
    <section class="wfo-dow-team" aria-label="<?php esc_attr_e('Work on a day off', 'workforce-one'); ?>">
    <?php if ($dow_panel['refused']): ?><div class="wfo-dow-info" role="status"><?php echo Icons::svg('alert', 17, 2); ?><span><?php esc_html_e('Not asked:', 'workforce-one'); ?><?php foreach ($dow_panel['refused'] as $r): ?><br><b dir="auto"><?php echo esc_html($r['name']); ?></b>: <?php echo esc_html($r['why']); ?><?php endforeach; ?></span></div><?php endif; ?>
    <?php if ($dow_panel['ask']): ?><button type="button" class="wfo-apv-btn is-new wfo-dow-askbtn" data-wfo-sheet="wfo-dow-ask"><?php echo Icons::svg('dayplus', 18, 2); ?><span><?php esc_html_e('Ask someone to work on a day off', 'workforce-one'); ?></span></button><?php endif; ?>
    <?php if ($dow_panel['rows']): ?>
    <details class="wfo-dow-card wfo-dow-up"><summary><?php echo esc_html(sprintf(/* translators: %s: number of days */ _n('%s day off your team works', '%s days off your team works', count($dow_panel['rows']) + $dow_panel['more'], 'workforce-one'), number_format_i18n(count($dow_panel['rows']) + $dow_panel['more']))); ?></summary>
        <ul class="wfo-dow-list"><?php foreach ($dow_panel['rows'] as $r): ?><li class="is-<?php echo $r['waiting'] ? 'held' : 'free'; ?>" data-dow-row="<?php echo (int) $r['id']; ?>"><div><b dir="auto"><?php echo esc_html($r['name']); ?></b><small><?php echo esc_html($r['line']); ?></small><?php if ($r['take_back']): ?>
            <details class="wfo-apv-withdraw"><summary class="wfo-apv-btn is-bad is-sm"><?php echo $r['waiting'] ? esc_html__('Withdraw', 'workforce-one') : esc_html__('Call it off', 'workforce-one'); ?></summary>
                <form method="post" action="<?php echo esc_url($post_url); ?>"><?php wp_nonce_field('ews_day_off_cancel_' . $r['id']); ?><input type="hidden" name="action" value="ews_day_off_cancel"><input type="hidden" name="request_id" value="<?php echo (int) $r['id']; ?>">
                    <p><?php echo esc_html(sprintf(/* translators: %s: employee name */ __('%s is told, and that day is a day off again.', 'workforce-one'), $r['name'])); ?></p>
                    <label class="wfo-apv-note"><span><?php esc_html_e('Note (optional)', 'workforce-one'); ?></span><textarea name="note" rows="2" maxlength="500"></textarea></label>
                    <button type="submit" class="wfo-apv-btn is-bad"><?php echo $r['waiting'] ? esc_html__('Yes, withdraw it', 'workforce-one') : esc_html__('Yes, call it off', 'workforce-one'); ?></button></form></details><?php endif; ?></div><em><?php echo esc_html($r['state']); ?></em></li><?php endforeach; ?></ul>
        <?php if ($dow_panel['more']): ?><p class="wfo-dow-quiet"><?php echo esc_html(sprintf(/* translators: %s: number */ __('And %s more later.', 'workforce-one'), number_format_i18n($dow_panel['more']))); ?></p><?php endif; ?>
    </details>
    <?php endif; ?>
    </section>
    <?php if ($dow_panel['ask']): $dow = $dow_panel['ask']; $dow_id = 'wfo-dow-team'; ?>
    <dialog class="wfo-sheet" id="wfo-dow-ask" aria-labelledby="wfo-dow-ask-title">
        <form method="post" action="<?php echo esc_url($post_url); ?>" class="wfo-sheet-body" data-dow-form data-dow-people-url="<?php echo esc_url($dow['url']); ?>" data-dow-most="<?php echo (int) $dow['most']; ?>"
            data-t-wait="<?php esc_attr_e('Looking who can be asked…', 'workforce-one'); ?>" data-t-fail="<?php esc_attr_e('The list could not be read. Choose the day again.', 'workforce-one'); ?>" data-t-none="<?php esc_attr_e('Nobody in your team can be asked for that day.', 'workforce-one'); ?>"
            data-t-send="<?php /* translators: %s: number of people */ esc_attr_e('Send to %s', 'workforce-one'); ?>"><?php wp_nonce_field('ews_day_off_ask_people'); ?><input type="hidden" name="action" value="ews_day_off_ask_people">
            <div class="wfo-sheet-grip" aria-hidden="true"></div><div class="wfo-sheet-head"><h2 id="wfo-dow-ask-title"><?php esc_html_e('Ask your team to work on a day off', 'workforce-one'); ?></h2><button type="button" class="wfo-sheet-x" data-wfo-sheet-close aria-label="<?php esc_attr_e('Close', 'workforce-one'); ?>"><?php echo Icons::svg('close', 20, 2); ?></button></div>
<?php include __DIR__ . '/day-off-fields.php'; ?>
            <div class="wfo-rq-field" role="group" aria-labelledby="wfo-dow-who"><span class="wfo-rq-label" id="wfo-dow-who"><?php esc_html_e('Who in your team?', 'workforce-one'); ?></span>
                <input type="search" data-dow-find hidden placeholder="<?php esc_attr_e('Search by name', 'workforce-one'); ?>" aria-label="<?php esc_attr_e('Search by name', 'workforce-one'); ?>" autocomplete="off">
                <div class="wfo-dow-people" data-dow-people aria-live="polite"></div></div>
            <div class="wfo-rq-field"><label for="wfo-dow-team-why"><?php esc_html_e('Reason (they see it)', 'workforce-one'); ?></label><textarea id="wfo-dow-team-why" name="reason" rows="2" maxlength="2000" required></textarea></div>
            <p class="wfo-dow-info"><?php echo Icons::svg('people', 17, 2); ?><span><?php esc_html_e('Each person agrees or declines. Nothing is recorded against someone who declines.', 'workforce-one'); ?></span></p>
            <button class="wfo-sheet-submit" type="submit" data-dow-send disabled><?php echo Icons::svg('arrow', 18, 2.2); ?><span data-dow-send-t><?php echo esc_html(sprintf(/* translators: %s: number of people */ __('Send to %s', 'workforce-one'), number_format_i18n(0))); ?></span></button>
        </form>
    </dialog>
    <?php endif; ?>
<?php // phpcs:enable WordPress.Security.EscapeOutput ?>
