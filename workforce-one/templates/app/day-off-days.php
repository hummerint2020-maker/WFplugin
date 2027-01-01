<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * "Your substitute days" in My requests (3.31.237, docs/tasks/work-on-day-off.md; mockup docs/mockups/work-on-day-off/balance): each day earned, the
 * day it was worked for and its last day. Data: EWS_Day_Off_Views_Trait::dow_days_card().
 *
 * @var array{rows:list<array{state:string,worked:string,hours:string,text:string}>,free:int,type:int} $dow_days
 * @var array<string,mixed> $new the New request sheet
 */
if (!defined('ABSPATH')) exit;
use WorkforceOne\Ui\Icons;
// phpcs:disable WordPress.Security.EscapeOutput -- Icons::svg() is static markup
$dow_icons = ['free' => 'dayplus', 'held' => 'lock', 'used' => 'check'];
?>
    <section class="wfo-dow-card" aria-labelledby="wfo-dow-days-h">
        <h3 id="wfo-dow-days-h"><?php esc_html_e('Your substitute days', 'workforce-one'); ?><?php if ($dow_days['free']): ?> <em><?php echo esc_html(number_format_i18n($dow_days['free'])); ?></em><?php endif; ?></h3>
        <p><?php esc_html_e('Each day off you worked gives one whole paid day. The one that ends first is taken first.', 'workforce-one'); ?></p>
        <?php foreach ([array_slice($dow_days['rows'], 0, 4), array_slice($dow_days['rows'], 4)] as $dow_i => $dow_part): if (!$dow_part) continue; ?>
        <?php if ($dow_i): ?><details class="wfo-apv-more"><summary><?php esc_html_e('Show older', 'workforce-one'); ?></summary><?php endif; ?>
        <ul class="wfo-dow-list"><?php foreach ($dow_part as $d): ?><li class="is-<?php echo esc_attr($d['state']); ?>"><span class="wfo-dow-dot" aria-hidden="true"><?php echo Icons::svg($dow_icons[$d['state']] ?? 'close', 16, 2.2); ?></span><div><b><?php echo esc_html(sprintf(/* translators: %s: day worked */ __('Worked %s', 'workforce-one'), $d['worked'])); ?></b><small><?php echo esc_html($d['hours']); ?></small></div><em><?php echo esc_html($d['text']); ?></em></li><?php endforeach; ?></ul>
        <?php if ($dow_i): ?></details><?php endif; ?>
        <?php endforeach; ?>
        <?php if ($dow_days['free'] && $dow_days['type'] && isset($new['kinds']['leave'])): ?><button type="button" class="wfo-apv-btn is-new wfo-dow-askbtn" data-wfo-sheet="wfo-new-leave" data-dow-take="<?php echo (int) $dow_days['type']; ?>"><?php echo Icons::svg('leave', 18, 2.2); ?><span><?php esc_html_e('Take a substitute day', 'workforce-one'); ?></span></button><?php endif; ?>
    </section>
<?php // phpcs:enable WordPress.Security.EscapeOutput ?>
