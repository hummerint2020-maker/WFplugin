<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * New request → Work on a day off (3.31.237, docs/tasks/work-on-day-off.md; mockups docs/mockups/work-on-day-off/form, form-money).
 *
 * @var array<string,mixed> $dow      EWS_Day_Off_Views_Trait::dow_sheet()
 * @var string              $post_url
 * @var callable            $head     the sheet's head (new-request.php)
 */
if (!defined('ABSPATH')) exit;
use WorkforceOne\Ui\Icons;
// phpcs:disable WordPress.Security.EscapeOutput -- Icons::svg() is static markup; $head is built escaped
$dow_id = 'wfo-dow-own';
?>
<dialog class="wfo-sheet" id="wfo-new-dayoff" aria-labelledby="wfo-new-dayoff-title">
    <form method="post" action="<?php echo esc_url($post_url); ?>" class="wfo-sheet-body" data-dow-form><?php wp_nonce_field('ews_day_off_ask'); ?><input type="hidden" name="action" value="ews_day_off_ask">
        <?php echo $head('wfo-new-dayoff-title', __('Work on a day off', 'workforce-one')); ?>
<?php include __DIR__ . '/day-off-fields.php'; ?>
        <?php if ($dow['reward'] === 'money'): ?>
        <div class="wfo-dow-reward is-money"><span class="wfo-dow-ric" aria-hidden="true"><?php echo Icons::svg('cash', 20, 2); ?></span><div><b><?php esc_html_e('You are paid for it', 'workforce-one'); ?></b><small><?php esc_html_e('The hours between your Sign In and Sign Out are paid with the month, at the day-off rate.', 'workforce-one'); ?></small></div></div>
        <?php else: ?>
        <div class="wfo-dow-reward"><span class="wfo-dow-ric" aria-hidden="true"><?php echo Icons::svg('dayplus', 20, 2); ?></span><div><b><?php esc_html_e('You get a whole day off for it', 'workforce-one'); ?></b><small data-dow-last data-expire="<?php echo (int) $dow['expire_days']; ?>" data-text="<?php /* translators: 1: hours, e.g. "4 hours", 2: last day */ echo esc_attr(sprintf(__('If you work %1$s or more. The day is added after you sign out, and you can take it until %2$s.', 'workforce-one'), $dow['min_text'], '%s')); ?>"><?php echo esc_html($dow['last'] !== '' ? sprintf(/* translators: 1: hours, e.g. "4 hours", 2: last day */ __('If you work %1$s or more. The day is added after you sign out, and you can take it until %2$s.', 'workforce-one'), $dow['min_text'], $dow['last']) : ''); ?></small></div></div>
        <?php endif; ?>
        <div class="wfo-rq-field"><label for="wfo-dow-own-why"><?php esc_html_e('Reason', 'workforce-one'); ?></label><textarea id="wfo-dow-own-why" name="reason" rows="2" maxlength="2000" required></textarea></div>
        <p class="wfo-sheet-note"><?php esc_html_e('It goes to your manager. Once approved, Sign In opens for you on that day only.', 'workforce-one'); ?></p>
        <button class="wfo-sheet-submit" type="submit"><?php echo Icons::svg('arrow', 18, 2.2); ?><?php esc_html_e('Send request', 'workforce-one'); ?></button>
    </form>
</dialog>
