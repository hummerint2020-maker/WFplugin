<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * The day, the hours and the place, in both sheets of "Work on a day off" (3.31.237: day-off-form.php, day-off-team.php). Without scripts the day is a
 * date field; assets/js/day-off.js shows the next days off as buttons, with "Another day" for the field.
 *
 * @var array<string,mixed> $dow    EWS_Day_Off_Views_Trait::dow_sheet()
 * @var string              $dow_id a prefix for the ids
 */
if (!defined('ABSPATH')) exit;
use WorkforceOne\Ui\Icons;
// phpcs:disable WordPress.Security.EscapeOutput -- Icons::svg() is static markup
?>
        <div class="wfo-rq-field"><label for="<?php echo esc_attr($dow_id); ?>-date"><?php esc_html_e('The day', 'workforce-one'); ?></label>
            <div class="wfo-dow-days" data-dow-days hidden><?php foreach ($dow['days'] as $i => $d): ?><button type="button" class="wfo-dow-day" data-date="<?php echo esc_attr($d['date']); ?>" aria-pressed="<?php echo $i ? 'false' : 'true'; ?>"><b><?php echo esc_html($d['label']); ?></b><small><?php echo esc_html($d['kind']); ?></small></button><?php endforeach; ?><button type="button" class="wfo-dow-day is-other" data-dow-other aria-pressed="<?php echo $dow['days'] ? 'false' : 'true'; ?>"><?php echo Icons::svg('calendar', 16, 2); ?><b><?php esc_html_e('Another day', 'workforce-one'); ?></b></button></div>
            <input type="date" id="<?php echo esc_attr($dow_id); ?>-date" name="dow_date" data-dow-date min="<?php echo esc_attr($dow['min']); ?>" max="<?php echo esc_attr($dow['max']); ?>" value="<?php echo esc_attr($dow['days'][0]['date'] ?? ''); ?>" required></div>
        <div class="wfo-rq-two">
            <div class="wfo-rq-field"><label for="<?php echo esc_attr($dow_id); ?>-from"><?php esc_html_e('From', 'workforce-one'); ?></label><input type="time" id="<?php echo esc_attr($dow_id); ?>-from" name="dow_start" data-dow-from value="<?php echo esc_attr($dow['start']); ?>" required></div>
            <div class="wfo-rq-field"><label for="<?php echo esc_attr($dow_id); ?>-to"><?php esc_html_e('To', 'workforce-one'); ?></label><input type="time" id="<?php echo esc_attr($dow_id); ?>-to" name="dow_end" data-dow-to value="<?php echo esc_attr($dow['end']); ?>" required></div>
        </div>
        <p class="wfo-rq-total" role="status" data-dow-total data-hm="<?php /* translators: 1: hours, 2: minutes */ esc_attr_e('%1$s h %2$s min', 'workforce-one'); ?>" data-h="<?php /* translators: %s: hours */ esc_attr_e('%s h', 'workforce-one'); ?>" data-bad="<?php esc_attr_e('The end must be after the start, on the same day.', 'workforce-one'); ?>" data-short="<?php echo $dow['reward'] === 'day' ? esc_attr(sprintf(/* translators: %s: hours, e.g. "4 hours" */ __('Ask for at least %s: fewer earn no substitute day.', 'workforce-one'), $dow['min_text'])) : ''; ?>" data-min="<?php echo (int) $dow['min_minutes']; ?>"></p>
        <?php if (count($dow['types']) > 1): ?>
        <div class="wfo-rq-field" role="radiogroup" aria-labelledby="<?php echo esc_attr($dow_id); ?>-where"><span class="wfo-rq-label" id="<?php echo esc_attr($dow_id); ?>-where"><?php esc_html_e('Where is the work?', 'workforce-one'); ?></span><div class="wfo-dow-seg"><?php $i = 0; foreach ($dow['types'] as $t => $l): ?><label><input type="radio" name="dow_type" value="<?php echo esc_attr($t); ?>"<?php checked($i++, 0); ?>><span><?php echo esc_html($l); ?></span></label><?php endforeach; ?></div></div>
        <?php else: ?><input type="hidden" name="dow_type" value="<?php echo esc_attr((string) key($dow['types'])); ?>"><?php endif; ?>
<?php // phpcs:enable WordPress.Security.EscapeOutput ?>
