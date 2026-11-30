<?php
/**
 * AI on reports: "Ask about the reports" in the Report Center (3.31.172, docs/tasks/ai-reports.md; mockup docs/mockups/ai-reports/ask).
 * Every value is escaped here: the person's question, Gemini's words (already plain text) and the plugin's own numbers.
 *
 * @var list<array<string,mixed>> $chat     the last questions: q, text, status (ok|withheld|unreadable|failed|late), result, link
 * @var int                       $left     questions left today
 * @var string                    $nonce
 * @var string                    $post_url
 * @var array{type:string,text:string}|null $message
 */
if (!defined('ABSPATH')) exit;

use WorkforceOne\Ui\Icons;
// phpcs:disable WordPress.Security.EscapeOutput -- Icons::svg() is static markup.

$labels = [
    'attendance_rate' => __('Attendance rate', 'workforce-one'), 'punctuality_rate' => __('Punctuality', 'workforce-one'), 'present' => __('Present', 'workforce-one'),
    'late' => __('Late', 'workforce-one'), 'absent' => __('Absent', 'workforce-one'), 'late_minutes' => __('Late (min)', 'workforce-one'),
    'early_minutes' => __('Early Leave (min)', 'workforce-one'), 'missing_sign_out' => __('Missing Sign-out', 'workforce-one'),
    'leave_days' => __('Leave days', 'workforce-one'), 'approved_requests' => __('Approved requests', 'workforce-one'), 'pending_requests' => __('Pending requests', 'workforce-one'),
    'on_leave' => __('On leave', 'workforce-one'), 'rate' => __('Attendance rate', 'workforce-one'),
];
$pct = ['attendance_rate', 'punctuality_rate', 'rate'];
$fmt = function ($k, $v) use ($pct) { if ($v === null) return '–'; return is_numeric($v) ? number_format_i18n((float) $v, is_float($v) && floor((float) $v) !== (float) $v ? 1 : 0) . (in_array($k, $pct, true) ? '%' : '') : (string) $v; };
$label = function ($k) use ($labels) { return $labels[$k] ?? $k; };
$table = function (array $r) use ($fmt, $label) {
    $kind = (string) ($r['kind'] ?? 'totals');
    $cols = (array) ($r['columns'] ?? []);
    if ($kind === 'totals') {
        $t = (array) ($r['totals'] ?? []); $p = (array) ($r['previous'] ?? []); $ch = (array) ($r['change'] ?? []);
        echo '<div class="wfo-ai-table"><table><thead><tr><th>' . esc_html__('Measure', 'workforce-one') . '</th><th class="num">' . esc_html__('This period', 'workforce-one') . '</th>';
        if ($p) echo '<th class="num">' . esc_html__('Before', 'workforce-one') . '</th><th class="num">' . esc_html__('Change', 'workforce-one') . '</th>';
        echo '</tr></thead><tbody>';
        foreach ($t as $k => $v) {
            echo '<tr><td>' . esc_html($label($k)) . '</td><td class="num">' . esc_html($fmt($k, $v)) . '</td>';
            if ($p) {
                $c = (array) ($ch[$k] ?? []);
                $arrow = ($c['direction'] ?? '') === 'up' ? '▲ ' : (($c['direction'] ?? '') === 'down' ? '▼ ' : '');
                echo '<td class="num">' . esc_html($fmt($k, $p[$k] ?? 0)) . '</td><td class="num">' . esc_html($arrow . $fmt($k, $c['diff'] ?? 0)) . '</td>';
            }
            echo '</tr>';
        }
        echo '</tbody></table></div>';
        return;
    }
    $first = $kind === 'trend' ? 'date' : 'name';
    echo '<div class="wfo-ai-table"><table><thead><tr><th>' . esc_html($kind === 'trend' ? __('Day', 'workforce-one') : ($kind === 'groups' ? __('Group', 'workforce-one') : __('Employee', 'workforce-one'))) . '</th>';
    if ($kind === 'people') echo '<th>' . esc_html__('Department', 'workforce-one') . '</th>';
    foreach ($cols as $c) echo '<th class="num">' . esc_html($label($c)) . '</th>';
    echo '</tr></thead><tbody>';
    foreach ((array) ($r['rows'] ?? []) as $row) {
        $first_v = $first === 'date' ? date_i18n('D d M', strtotime((string) $row['date'] . ' 12:00')) : (string) $row['name'];
        echo '<tr><td>' . esc_html($first_v) . '</td>';
        if ($kind === 'people') echo '<td>' . esc_html((string) ($row['department'] ?? '')) . '</td>';
        foreach ($cols as $c) echo '<td class="num">' . esc_html($fmt($c, array_key_exists($c, $row) ? $row[$c] : 0)) . '</td>';
        echo '</tr>';
    }
    if (!(array) ($r['rows'] ?? [])) echo '<tr><td colspan="' . (count($cols) + ($kind === 'people' ? 2 : 1)) . '">' . esc_html__('No one matches.', 'workforce-one') . '</td></tr>';
    echo '</tbody></table></div>';
};
$examples = [__('Who was late more than 3 times this month?', 'workforce-one'), __('Attendance rate this month compared with last month', 'workforce-one'), __('Who has pending leave requests?', 'workforce-one')];
?>
<section class="wfo-ai-ask" data-ai-ask aria-label="<?php esc_attr_e('Ask about the reports', 'workforce-one'); ?>">
    <div class="wfo-ai-ask-head"><?php echo Icons::svg('sparkle', 20, 2); ?><div><b><?php esc_html_e('Ask about the reports', 'workforce-one'); ?></b><span><?php esc_html_e('Ask in your own words about attendance and leave. The plugin computes the numbers; Gemini explains them.', 'workforce-one'); ?></span></div>
        <?php if ($chat): ?><form method="post" action="<?php echo esc_url($post_url); ?>" data-ai-reset data-confirm="<?php esc_attr_e('Clear the conversation?', 'workforce-one'); ?>"><input type="hidden" name="action" value="ews_ai_chat_reset"><input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>"><button type="submit" class="ews-btn ews-btn-ghost wfo-ai-clear"><?php esc_html_e('Clear the conversation', 'workforce-one'); ?></button></form><?php endif; ?>
    </div>
    <?php if ($message && $message['text'] !== ''): ?><div class="ews-notice wfo-ai-msg is-<?php echo esc_attr($message['type']); ?>" role="<?php echo $message['type'] === 'error' ? 'alert' : 'status'; ?>"><?php echo esc_html($message['text']); ?></div><?php endif; ?>
    <?php if ($chat): ?><div class="wfo-ai-chat" aria-live="polite" data-ai-chat>
        <?php foreach ($chat as $c): $r = (array) $c['result']; $ok = ($c['status'] ?? '') === 'ok'; ?>
        <p class="wfo-ai-me"><?php echo esc_html((string) $c['q']); ?></p>
        <div class="wfo-ai-a<?php echo $ok ? '' : ' is-withheld'; ?>">
            <?php if ($ok): ?><p class="wfo-ai-text"><?php echo esc_html((string) $c['text']); ?></p>
            <p class="wfo-ai-label"><?php echo Icons::svg('sparkle', 14, 2); ?><?php esc_html_e('Written by Gemini from these numbers. It can be wrong.', 'workforce-one'); ?></p>
            <?php elseif (($c['status'] ?? '') === 'withheld'): ?><p class="wfo-ai-label"><?php echo Icons::svg('alert', 14, 2); ?><?php esc_html_e('The explanation was withheld: it had a number that is not in the report. The numbers below are the plugin\'s own.', 'workforce-one'); ?></p>
            <?php else: ?><p class="wfo-ai-label"><?php echo Icons::svg('alert', 14, 2); ?><?php esc_html_e('Google did not explain these numbers this time. The numbers below are the plugin\'s own.', 'workforce-one'); ?></p><?php endif; ?>
            <?php $table($r); ?>
            <div class="wfo-ai-foot"><span><?php
                $period = date_i18n('d M', strtotime((string) ($r['period']['start'] ?? '') . ' 12:00')) . ' – ' . date_i18n('d M Y', strtotime((string) ($r['period']['end'] ?? '') . ' 12:00'));
                $parts = [$r['report'] === 'Leave & Balances' ? __('Leave & Balances', 'workforce-one') : __('Attendance Summary', 'workforce-one'), $period];
                if (!empty($r['scope']['department']) && $r['scope']['department'] !== 'all') $parts[] = (string) $r['scope']['department'];
                if (!empty($r['scope']['team'])) $parts[] = (string) $r['scope']['team'];
                if (!empty($r['scope']['employee'])) $parts[] = (string) $r['scope']['employee'];
                /* translators: 1: rows shown, 2: rows in all */
                if ((int) ($r['rows_total'] ?? 0) > count((array) ($r['rows'] ?? []))) $parts[] = sprintf(__('%1$d of %2$d', 'workforce-one'), count((array) $r['rows']), (int) $r['rows_total']);
                echo esc_html(implode(' · ', $parts));
            ?></span><a class="ews-btn" href="<?php echo esc_url((string) $c['link']); ?>"><?php esc_html_e('Open in Reports', 'workforce-one'); ?> <?php echo Icons::svg('arrow', 14, 2); ?></a></div>
        </div>
        <?php endforeach; ?>
    </div><?php endif; ?>
    <div class="wfo-ai-chips"><?php foreach ($examples as $x): ?><button type="button" class="wfo-ai-chip" data-ai-example><?php echo esc_html($x); ?></button><?php endforeach; ?></div>
    <form class="wfo-ai-row" method="post" action="<?php echo esc_url($post_url); ?>" data-ai-form data-thinking="<?php esc_attr_e('Gemini is working on it… This can take up to a minute.', 'workforce-one'); ?>" data-failed="<?php esc_attr_e('The question could not be sent. Try again.', 'workforce-one'); ?>">
        <input type="hidden" name="action" value="ews_ai_ask"><input type="hidden" name="_wpnonce" value="<?php echo esc_attr($nonce); ?>">
        <input type="text" name="text" maxlength="300" required aria-label="<?php esc_attr_e('Your question', 'workforce-one'); ?>" placeholder="<?php esc_attr_e('e.g. Who was absent more than 2 days last week?', 'workforce-one'); ?>"<?php echo $left > 0 ? '' : ' disabled'; ?>>
        <button type="submit" class="ews-btn wfo-ai-go"<?php echo $left > 0 ? '' : ' disabled'; ?>><?php echo Icons::svg('sparkle', 16, 2); ?> <?php esc_html_e('Ask', 'workforce-one'); ?></button>
    </form>
    <p class="wfo-ai-thinking" data-ai-status role="status" hidden></p>
    <p class="wfo-ai-note"><?php echo esc_html(sprintf(/* translators: %d: questions left today */ _n('%d question left today.', '%d questions left today.', $left, 'workforce-one'), $left)); ?> <?php esc_html_e('Sent to Google: your question, and the department and employee names in the report with their numbers only.', 'workforce-one'); ?></p>
</section>
