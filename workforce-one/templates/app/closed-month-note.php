<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * Above Approve and Reject: the payroll of the days is closed, and where the difference goes (3.31.235, docs/tasks/leave-closed-month.md).
 *
 * @var string $closed_note  closed_month_line(): '' = nothing is printed
 */
if (!defined('ABSPATH')) exit;
if ($closed_note !== ''): ?><div class="wfo-om-note wfo-closed-note" data-closed-month><?php echo \WorkforceOne\Ui\Icons::svg('alert', 18, 2.2); // phpcs:ignore WordPress.Security.EscapeOutput -- static markup ?><div><?php echo esc_html($closed_note); ?></div></div><?php endif; ?>