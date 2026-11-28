<?php
/**
 * wp-admin Employee Profile: the schedule planner's panel (3.31.170). Shown only with the planner on.
 * @var array{default:int,own:int|null,prefs:list<string>,can:bool,working:int,post_url:string,saved:bool,error:bool} $planner
 * @var int $employee_id
 */
if (!defined('ABSPATH')) exit;
?>
<section class="ews-profile-panel" id="ews-planner"><h2><?php esc_html_e('Schedule planner', 'workforce-one'); ?></h2><div class="ews-profile-body">
    <?php if ($planner['saved']): ?><div class="notice notice-success inline"><p><?php esc_html_e('Office days saved.', 'workforce-one'); ?></p></div><?php endif; ?>
    <?php if ($planner['error']): ?><div class="notice notice-error inline"><p><?php /* translators: %d: working days a week */ echo esc_html(sprintf(__('Enter a number from 0 to %d. Nothing was saved.', 'workforce-one'), (int) $planner['working'])); ?></p></div><?php endif; ?>
    <form method="post" action="<?php echo esc_url($planner['post_url']); ?>">
        <input type="hidden" name="action" value="ews_sp_employee_save"><input type="hidden" name="employee_id" value="<?php echo (int) $employee_id; ?>"><?php wp_nonce_field('ews_sp'); ?>
        <fieldset<?php echo $planner['can'] ? '' : ' disabled'; ?>><table class="form-table" role="presentation">
            <tr><th scope="row"><?php esc_html_e('Office days a week', 'workforce-one'); ?></th><td>
                <label><input type="radio" name="sp_mode" value="default"<?php checked($planner['own'] === null); ?>> <?php /* translators: %d: the company's number */ echo esc_html(sprintf(__('Company default (%d)', 'workforce-one'), (int) $planner['default'])); ?></label><br>
                <label><input type="radio" name="sp_mode" value="own"<?php checked($planner['own'] !== null); ?>> <?php esc_html_e('A different number:', 'workforce-one'); ?> <input type="number" class="small-text" name="sp_days" min="0" max="<?php echo (int) $planner['working']; ?>" value="<?php echo esc_attr((string) ($planner['own'] ?? $planner['default'])); ?>"> <?php esc_html_e('days', 'workforce-one'); ?></label>
                <p class="description"><?php esc_html_e('For example managers 5 days. Leave and holidays reduce the number in their week.', 'workforce-one'); ?></p></td></tr>
            <tr><th scope="row"><?php esc_html_e('Preferred days', 'workforce-one'); ?></th><td><p><?php echo esc_html($planner['prefs'] ? implode(' · ', $planner['prefs']) : __('None chosen', 'workforce-one')); ?></p>
                <p class="description"><?php esc_html_e('The employee sets these in the app.', 'workforce-one'); ?></p></td></tr>
        </table>
        <?php if ($planner['can']): ?><button class="button button-primary" type="submit"><?php esc_html_e('Save', 'workforce-one'); ?></button><?php else: ?><p class="description"><?php esc_html_e('Only administrators can change this.', 'workforce-one'); ?></p><?php endif; ?></fieldset>
    </form>
</div></section>
