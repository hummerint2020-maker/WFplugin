<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * The open facts of a request to work on a day off, on its card in My approvals (3.31.237, mockups docs/mockups/work-on-day-off/approve, asked).
 *
 * @var array<string,mixed> $it with dow_facts (list of [label, text]) and dow_info
 */
if (!defined('ABSPATH')) exit;
?>
            <dl class="wfo-dow-facts"><?php foreach ($it['dow_facts'] as [$k, $v]): ?><div><dt><?php echo esc_html($k); ?></dt><dd dir="auto"><?php echo esc_html($v); ?></dd></div><?php endforeach; ?></dl>
            <?php if (($it['dow_info'] ?? '') !== ''): ?><p class="wfo-dow-info"><?php echo \WorkforceOne\Ui\Icons::svg('people', 17, 2); // phpcs:ignore WordPress.Security.EscapeOutput -- static markup ?><span><?php echo esc_html($it['dow_info']); ?></span></p><?php endif; ?>
