<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * Daily workers → Payout (3.31.76): what each worker of a site is owed for a period, advances
 * deducted; print the sheet (PDF), record an advance, then mark the period paid with a photo of the
 * signed sheet (locks it). Days and changes missing from it are listed first and need a yes; a manager
 * cancels a payout and replaces its photo (3.31.236). Without a site: the choice of site. Styles: assets/css/app-daily-workers.css.
 *
 * @var array<int,object> $sites
 * @var object|null $site
 * @var callable $url          site id => payout URL
 * @var array<string,mixed> $p EWS_Daily_Workers_Trait::dw_payout()
 * @var string $period
 * @var string $paid_by
 * @var string $open      '' when the period may be paid now, else why not (open | open_today)
 * @var callable $open_text
 * @var list<array{start:string,label:string,url:string}> $earlier
 * @var string $pdf_url
 * @var string $photo_url
 * @var string $photo_thumb  the small copy for the page
 * @var array<int,object> $workers  the site's workers today (advance)
 * @var array<int,object> $advances advances given at this site in the period
 * @var callable $money
 * @var callable $days_text
 * @var string $post_url
 * @var list<array{kind:string,date:string,title:string,note:string,count:int}> $missing  what is not in the payout
 * @var bool $needs_yes  something in it has to be accepted before paying
 * @var bool $manager
 * @var callable $days_url  date => the day in wp-admin
 * @var string $changes_url
 * @var string $number  the paid sheet's number
 * @var list<array{url:string,by:string,at:string,why:string}> $photos  photos that were replaced
 * @var list<array{label:string,number:string,net:float,cancelled:bool,url:string}> $latest
 * @var list<array{number:string,text:string,paid_by:string,net:float,pdf:string,photo:string}> $cancelled  the cancelled sheets of this period
 */
if (!defined('ABSPATH')) exit;
use WorkforceOne\Ui\Icons;
// phpcs:disable WordPress.Security.EscapeOutput -- Icons::svg() is static markup
?>
<div class="wfo-dw">
<?php if (!$site): ?>
    <?php if (!$sites): ?>
        <section class="wfo-rq-card"><div class="wfo-rq-empty"><span class="wfo-rq-ico" aria-hidden="true"><?php echo Icons::svg('cash', 24, 2); ?></span><strong><?php esc_html_e('No sites to pay', 'workforce-one'); ?></strong><p><?php esc_html_e('Ask the site manager to assign you to a site in wp-admin.', 'workforce-one'); ?></p></div></section>
    <?php endif; ?>
    <?php foreach ($sites as $id => $s): ?>
        <a class="wfo-dw-site" href="<?php echo esc_url($url($id)); ?>"><div class="wfo-dw-site-top"><span class="wfo-dw-site-ico"><?php echo Icons::svg('cash', 22, 2); ?></span><div><h3><?php echo esc_html($s->name); ?></h3><p><?php echo esc_html($s->eff_period === 'daily' ? __('Paid daily', 'workforce-one') : __('Paid weekly', 'workforce-one')); ?></p></div></div></a>
    <?php endforeach; ?>
<?php else: $paid = $p['paid']; ?>
    <?php if (count($sites) > 1): ?><div class="wfo-dw-sites-pick"><?php foreach ($sites as $id => $s): ?><a href="<?php echo esc_url($url($id)); ?>" class="wfo-dw-chip<?php echo (int) $id === (int) $site->location_id ? ' is-pri' : ''; ?>"><?php echo esc_html($s->name); ?></a><?php endforeach; ?></div><?php endif; ?>
    <?php if ($p['unread']): ?>
        <section class="wfo-rq-hero"><div class="wfo-rq-hero-main"><p class="wfo-rq-hero-label"><?php echo esc_html($site->name . ' · ' . $period); ?></p><p class="wfo-rq-hero-value">—</p></div></section>
        <div class="wfo-dw-gps is-bad" role="alert" data-dw-unread><?php echo Icons::svg('alert', 18, 2.2); ?><div><?php esc_html_e('The figures could not be read completely. Nothing is shown, so nobody pays from half of them. Open the page again in a moment.', 'workforce-one'); ?></div></div>
    <?php else: ?>
    <section class="wfo-rq-hero"><div class="wfo-rq-hero-main"><p class="wfo-rq-hero-label"><?php echo esc_html($site->name . ' · ' . $period); ?></p><p class="wfo-rq-hero-value"><?php echo esc_html($money($p['net'])); ?></p>
        <div class="wfo-rq-hero-chips"><span class="wfo-rq-hero-chip"><?php /* translators: %d: number of workers */ echo esc_html(sprintf(_n('%d worker', '%d workers', count($p['lines']), 'workforce-one'), count($p['lines']))); ?></span>
            <?php if ($number !== ''): ?><span class="wfo-rq-hero-chip"><?php echo esc_html($number); ?></span><?php endif; ?>
            <span class="wfo-rq-hero-chip<?php echo $paid ? '' : ' is-wait'; ?>"><?php echo esc_html($paid ? __('Paid · locked', 'workforce-one') : __('Not paid yet', 'workforce-one')); ?></span></div></div></section>
    <?php if ($earlier): ?><div class="wfo-dw-earlier"><span><?php esc_html_e('Earlier periods not paid:', 'workforce-one'); ?></span><?php foreach ($earlier as $e): ?><a class="wfo-dw-chip is-warn" href="<?php echo esc_url($e['url']); ?>"><?php echo esc_html($e['label']); ?></a><?php endforeach; ?></div><?php endif; ?>

    <?php if ($missing): $n = count(array_filter($missing, static function ($m) { return $m['kind'] !== 'rest'; })); ?>
    <section class="wfo-dw-missing<?php echo $n ? '' : ' is-rest'; ?>" data-dw-missing="<?php echo (int) $n; ?>">
        <?php if ($n): ?><h3><?php /* translators: %d: how many */ echo esc_html(sprintf(_n('%d thing is missing from this period', '%d things are missing from this period', $n, 'workforce-one'), $n)); ?></h3><?php endif; ?>
        <ul><?php foreach ($missing as $m): ?>
            <li class="is-<?php echo esc_attr($m['kind']); ?>"><?php if ($m['kind'] === 'rest'): ?><small><?php echo esc_html($m['title']); ?></small><?php else: ?><strong><?php echo esc_html($m['title']); ?></strong><?php if ($m['note'] !== ''): ?><small><?php echo esc_html($m['note']); ?></small><?php endif; ?>
                <?php if ($m['kind'] === 'waiting'): if ($manager): ?><a href="<?php echo esc_url($changes_url); ?>"><?php esc_html_e('Open the changes', 'workforce-one'); ?></a><?php else: ?><small><?php esc_html_e('A manager decides it in wp-admin. Once the period is paid, it cannot be approved.', 'workforce-one'); ?></small><?php endif;
                elseif ($m['kind'] !== 'today_self'): if ($manager): ?><a href="<?php echo esc_url($days_url($m['date'])); ?>"><?php esc_html_e('Open the day', 'workforce-one'); ?></a><?php else: ?><small><?php esc_html_e('HR can record it in wp-admin.', 'workforce-one'); ?></small><?php endif; endif; ?>
            <?php endif; ?></li>
        <?php endforeach; ?></ul>
    </section>
    <?php endif; ?>
    <?php if ($p['left']): ?><div class="wfo-dw-missing" data-dw-left><strong><?php /* translators: %d: number of days */ echo esc_html(sprintf(_n('%d day in this period was recorded after the payout, and was not paid. Cancel the payout and pay again to include it.', '%d days in this period were recorded after the payout, and were not paid. Cancel the payout and pay again to include them.', (int) $p['left'], 'workforce-one'), (int) $p['left'])); ?></strong></div><?php endif; ?>

    <section class="wfo-dw-pay">
        <?php if (!$p['lines']): ?><div class="wfo-rq-empty"><span class="wfo-rq-ico" aria-hidden="true"><?php echo Icons::svg('cash', 24, 2); ?></span><strong><?php esc_html_e('There is nothing to pay in this period.', 'workforce-one'); ?></strong></div><?php endif; ?>
        <?php foreach ($p['lines'] as $l): ?>
            <div class="wfo-dw-pay-row" data-dw-line="<?php echo (int) $l['worker_id']; ?>"><strong><?php echo esc_html($l['name']); ?></strong>
                <small><?php echo esc_html($days_text($l['days']) . ' · ' . $money($l['amount'])); ?><?php if ($l['advance'] > 0): ?><span class="is-adv"> · <?php /* translators: %s: amount */ echo esc_html(sprintf(__('advance −%s', 'workforce-one'), $money($l['advance']))); ?></span><?php endif; ?></small>
                <div class="wfo-dw-net"><?php echo esc_html($money($l['net'])); ?><small><?php esc_html_e('net', 'workforce-one'); ?></small></div></div>
        <?php endforeach; ?>
        <div class="wfo-dw-total"><span><?php esc_html_e('Total after advances', 'workforce-one'); ?></span><b><?php echo esc_html($money($p['net'])); ?></b></div>
    </section>

    <?php if ($advances): ?>
        <section class="wfo-dw-pay wfo-dw-adv-list"><h3><?php esc_html_e('Advances in this period', 'workforce-one'); ?></h3>
            <?php foreach ($advances as $a): ?><div class="wfo-dw-pay-row"><strong><?php echo esc_html($a->name); ?></strong><small><?php echo esc_html(date_i18n('j M', strtotime($a->given_on)) . ($a->note ? ' · ' . $a->note : '')); ?></small><div class="wfo-dw-net"><?php echo esc_html($money($a->amount)); ?></div></div><?php endforeach; ?>
        </section>
    <?php endif; ?>

    <?php if ($paid): ?>
        <div class="wfo-dw-photo is-set"><?php if ($photo_url): ?><a href="<?php echo esc_url($photo_url); ?>" target="_blank" rel="noopener" class="wfo-dw-shot" data-wfo-photo style="background-image:url('<?php echo esc_url($photo_thumb); ?>')" aria-label="<?php esc_attr_e('Signed sheet photo', 'workforce-one'); ?>"></a><?php endif; ?>
            <div><strong><?php esc_html_e('Signed sheet photo', 'workforce-one'); ?></strong><?php /* translators: 1: name, 2: date and time */ echo esc_html(sprintf(__('Uploaded by %1$s, %2$s', 'workforce-one'), $paid_by, mysql2date('D H:i', $paid->paid_at))); ?></div></div>
        <?php foreach ($photos as $x): ?><div class="wfo-dw-photo is-old"><a href="<?php echo esc_url($x['url']); ?>" target="_blank" rel="noopener" data-wfo-photo><?php esc_html_e('The photo before', 'workforce-one'); ?></a><span><?php /* translators: 1: name, 2: date and time, 3: reason */ echo esc_html(sprintf(__('Replaced by %1$s, %2$s: %3$s', 'workforce-one'), $x['by'], mysql2date('j M H:i', $x['at']), $x['why'])); ?></span></div><?php endforeach; ?>
        <div class="wfo-dw-pay-actions<?php echo $manager ? '' : ' is-one'; ?>"><a class="wfo-dw-btn" href="<?php echo esc_url($pdf_url); ?>"><?php echo Icons::svg('printer', 18, 2); ?><?php esc_html_e('Print the sheet', 'workforce-one'); ?></a>
            <?php if ($manager): ?><button class="wfo-dw-btn" type="button" data-wfo-sheet="wfo-dw-newphoto"><?php echo Icons::svg('upload', 18, 2.2); ?><?php esc_html_e('Replace the photo', 'workforce-one'); ?></button><?php endif; ?></div>
        <div class="wfo-dw-locked"><?php echo Icons::svg('lock', 18, 2.2); ?><?php esc_html_e('The period is paid and locked. A new advance comes off the next payout.', 'workforce-one'); ?></div>
        <?php if ($manager): ?>
        <button class="wfo-dw-btn is-danger" type="button" data-wfo-sheet="wfo-dw-cancel"><?php esc_html_e('Cancel this payout', 'workforce-one'); ?></button>
        <dialog class="wfo-sheet" id="wfo-dw-cancel" aria-labelledby="wfo-dw-cancel-title">
            <form method="post" action="<?php echo esc_url($post_url); ?>" class="wfo-sheet-body" data-dw-cancel data-money="<?php echo esc_attr($money(1234)); ?>"
                data-pick="<?php esc_attr_e('First choose who was given the money.', 'workforce-one'); ?>" data-none="<?php esc_attr_e('No money is taken off. The new sheet has the full amount.', 'workforce-one'); ?>"
                data-some="<?php /* translators: 1: amount, 2: number of workers, 3: all workers on the sheet */ esc_attr_e('%1$s with %2$s of %3$s workers comes off their new sheet.', 'workforce-one'); ?>">
                <?php wp_nonce_field('ews_dw_payout_cancel_' . (int) $paid->id); ?><input type="hidden" name="action" value="ews_dw_payout_cancel"><input type="hidden" name="payout" value="<?php echo (int) $paid->id; ?>">
                <div class="wfo-sheet-grip" aria-hidden="true"></div>
                <div class="wfo-sheet-head"><h2 id="wfo-dw-cancel-title"><?php /* translators: %s: sheet number */ echo esc_html(sprintf(__('Cancel sheet %s', 'workforce-one'), $number)); ?></h2><button type="button" class="wfo-sheet-x" data-wfo-sheet-close aria-label="<?php esc_attr_e('Close', 'workforce-one'); ?>"><?php echo Icons::svg('close', 18, 2.2); ?></button></div>
                <p class="wfo-dw-hint"><?php esc_html_e('Its days open again, and the advances it took are owed again.', 'workforce-one'); ?></p>
                <div class="wfo-rq-field"><label for="wfo-dw-cancel-why"><?php esc_html_e('Reason (written in the Audit Log)', 'workforce-one'); ?></label><textarea id="wfo-dw-cancel-why" name="reason" rows="2" maxlength="500" required></textarea></div>
                <fieldset class="wfo-dw-who-got"><legend><?php esc_html_e('Were the workers given the money?', 'workforce-one'); ?></legend>
                    <label><input type="radio" name="handed" value="all" required><span><?php esc_html_e('Yes, all of them', 'workforce-one'); ?></span></label>
                    <label><input type="radio" name="handed" value="none"><span><?php esc_html_e('No, nobody', 'workforce-one'); ?></span></label>
                    <label><input type="radio" name="handed" value="some"><span><?php esc_html_e('Only some of them', 'workforce-one'); ?></span></label>
                    <div class="wfo-dw-got" data-dw-got><?php foreach ($p['lines'] as $l): if ($l['net'] <= 0) continue; /* nothing was handed over */ ?><label><input type="checkbox" name="got[]" value="<?php echo (int) $l['worker_id']; ?>" data-net="<?php echo esc_attr((string) max(0, (float) $l['net'])); ?>"><span><?php echo esc_html($l['name']); ?></span><b><?php echo esc_html($money($l['net'])); ?></b></label><?php endforeach; ?></div></fieldset>
                <p class="wfo-dw-locked" data-dw-say aria-live="polite" hidden></p>
                <button class="wfo-sheet-submit is-danger" type="submit"><?php esc_html_e('Cancel the payout', 'workforce-one'); ?></button>
                <p class="wfo-sheet-note"><?php esc_html_e('Whoever recorded it and the people of the site are told, without amounts.', 'workforce-one'); ?></p>
            </form>
        </dialog>
        <dialog class="wfo-sheet" id="wfo-dw-newphoto" aria-labelledby="wfo-dw-newphoto-title">
            <form method="post" action="<?php echo esc_url($post_url); ?>" enctype="multipart/form-data" class="wfo-sheet-body">
                <?php wp_nonce_field('ews_dw_payout_photo_' . (int) $paid->id); ?><input type="hidden" name="action" value="ews_dw_payout_photo"><input type="hidden" name="payout" value="<?php echo (int) $paid->id; ?>">
                <div class="wfo-sheet-grip" aria-hidden="true"></div>
                <div class="wfo-sheet-head"><h2 id="wfo-dw-newphoto-title"><?php esc_html_e('Replace the photo', 'workforce-one'); ?></h2><button type="button" class="wfo-sheet-x" data-wfo-sheet-close aria-label="<?php esc_attr_e('Close', 'workforce-one'); ?>"><?php echo Icons::svg('close', 18, 2.2); ?></button></div>
                <label class="wfo-dw-photo" data-dw-photo data-taken="<?php esc_attr_e('Photo ready · tap to change it', 'workforce-one'); ?>"><span class="wfo-dw-site-ico"><?php echo Icons::svg('upload', 22, 2.2); ?></span><div><strong><?php esc_html_e('The new photo', 'workforce-one'); ?></strong><span data-dw-photo-text><?php esc_html_e('The signed sheet of this payout', 'workforce-one'); ?></span></div>
                    <input type="file" name="photo" accept="image/*" required class="screen-reader-text"></label>
                <div class="wfo-rq-field"><label for="wfo-dw-newphoto-why"><?php esc_html_e('Reason', 'workforce-one'); ?></label><input id="wfo-dw-newphoto-why" type="text" name="reason" maxlength="190" required></div>
                <button class="wfo-sheet-submit" type="submit"><?php echo Icons::svg('check', 18, 2.2); ?><?php esc_html_e('Replace the photo', 'workforce-one'); ?></button>
                <p class="wfo-sheet-note"><?php esc_html_e('The old photo is kept with the reason. The payout itself does not change.', 'workforce-one'); ?></p>
            </form>
        </dialog>
        <?php endif; ?>
    <?php else: ?>
        <div class="wfo-dw-pay-actions"><a class="wfo-dw-btn" href="<?php echo esc_url($pdf_url); ?>"><?php echo Icons::svg('printer', 18, 2); ?><?php esc_html_e('Print the sheet', 'workforce-one'); ?></a>
            <button class="wfo-dw-btn" type="button" data-wfo-sheet="wfo-dw-advance"<?php echo $workers ? '' : ' disabled'; ?>><?php echo Icons::svg('plus', 18, 2.2); ?><?php esc_html_e('Advance', 'workforce-one'); ?></button></div>
        <?php if ($p['lines'] && $open !== ''): ?>
        <div class="wfo-dw-locked"><?php echo Icons::svg('clock', 18, 2.2); ?><?php echo esc_html($open_text($open)); ?></div>
        <?php elseif ($p['lines']): ?>
        <form method="post" action="<?php echo esc_url($post_url); ?>" enctype="multipart/form-data" class="wfo-dw" data-dw-paid-form>
            <?php wp_nonce_field('ews_dw_paid'); ?><input type="hidden" name="action" value="ews_dw_paid"><input type="hidden" name="site" value="<?php echo (int) $site->location_id; ?>"><input type="hidden" name="start" value="<?php echo esc_attr($p['start']); ?>"><input type="hidden" name="seal" value="<?php echo esc_attr($p['seal']); ?>">
            <label class="wfo-dw-photo" data-dw-photo data-taken="<?php esc_attr_e('Photo ready · tap to change it', 'workforce-one'); ?>"><span class="wfo-dw-site-ico"><?php echo Icons::svg('upload', 22, 2.2); ?></span><div><strong><?php esc_html_e('Signed sheet photo', 'workforce-one'); ?></strong><span data-dw-photo-text><?php esc_html_e('After the workers sign or thumbprint it', 'workforce-one'); ?></span></div>
                <input type="file" name="photo" accept="image/*" required class="screen-reader-text"></label>
            <?php if ($needs_yes): ?><label class="wfo-dw-sure"><input type="checkbox" name="sure" value="1" required data-dw-sure><span><?php esc_html_e('I checked them. Lock the period without them.', 'workforce-one'); ?></span></label><?php endif; ?>
            <button class="wfo-dw-confirm" type="submit"><?php echo Icons::svg('check', 18, 2.4); ?><?php esc_html_e('Paid · lock the period', 'workforce-one'); ?></button>
            <p class="wfo-dw-confirm-note"><?php esc_html_e('Amounts are not written to the Audit Log, only "payout recorded".', 'workforce-one'); ?></p>
        </form>
        <?php endif; ?>
        <dialog class="wfo-sheet" id="wfo-dw-advance" aria-labelledby="wfo-dw-adv-title">
            <form method="post" action="<?php echo esc_url($post_url); ?>" class="wfo-sheet-body">
                <?php wp_nonce_field('ews_dw_advance'); ?><input type="hidden" name="action" value="ews_dw_advance"><input type="hidden" name="site" value="<?php echo (int) $site->location_id; ?>">
                <div class="wfo-sheet-grip" aria-hidden="true"></div>
                <div class="wfo-sheet-head"><h2 id="wfo-dw-adv-title"><?php esc_html_e('Record an advance', 'workforce-one'); ?></h2><button type="button" class="wfo-sheet-x" data-wfo-sheet-close aria-label="<?php esc_attr_e('Close', 'workforce-one'); ?>"><?php echo Icons::svg('close', 18, 2.2); ?></button></div>
                <div class="wfo-rq-field"><label for="wfo-dw-adv-w"><?php esc_html_e('Worker', 'workforce-one'); ?></label><select id="wfo-dw-adv-w" name="worker" required><?php foreach ($workers as $w): ?><option value="<?php echo (int) $w->id; ?>"><?php echo esc_html($w->name); ?></option><?php endforeach; ?></select></div>
                <div class="wfo-rq-two"><div class="wfo-rq-field"><label for="wfo-dw-adv-a"><?php esc_html_e('Amount', 'workforce-one'); ?></label><input id="wfo-dw-adv-a" type="number" name="amount" min="1" step="0.01" required inputmode="decimal"></div>
                    <div class="wfo-rq-field"><label for="wfo-dw-adv-n"><?php esc_html_e('Note (optional)', 'workforce-one'); ?></label><input id="wfo-dw-adv-n" type="text" name="note" maxlength="190"></div></div>
                <button class="wfo-sheet-submit" type="submit"><?php echo Icons::svg('check', 18, 2.2); ?><?php esc_html_e('Record', 'workforce-one'); ?></button>
                <p class="wfo-sheet-note"><?php esc_html_e('It comes off the worker\'s next payout.', 'workforce-one'); ?></p>
            </form>
        </dialog>
    <?php endif; ?>

    <?php foreach ($cancelled as $x): ?>
        <section class="wfo-dw-pay wfo-dw-void"><h3><?php /* translators: %s: sheet number */ echo esc_html(sprintf(__('Cancelled sheet: %s', 'workforce-one'), $x['number'])); ?></h3>
            <p><?php /* translators: 1: name, 2: amount */ echo esc_html(sprintf(__('Paid by %1$s: %2$s.', 'workforce-one'), $x['paid_by'], $money($x['net']))); ?> <?php echo esc_html($x['text']); ?></p>
            <p><a href="<?php echo esc_url($x['pdf']); ?>"><?php esc_html_e('Print the sheet', 'workforce-one'); ?></a><?php if ($x['photo'] !== ''): ?> · <a href="<?php echo esc_url($x['photo']); ?>" target="_blank" rel="noopener" data-wfo-photo><?php esc_html_e('Signed sheet photo', 'workforce-one'); ?></a><?php endif; ?></p></section>
    <?php endforeach; ?>
    <?php if ($latest): ?>
        <section class="wfo-dw-pay wfo-dw-adv-list" data-dw-latest><h3><?php esc_html_e('Latest payouts', 'workforce-one'); ?></h3>
            <?php foreach ($latest as $x): ?><a class="wfo-dw-pay-row" href="<?php echo esc_url($x['url']); ?>"><strong><?php echo esc_html($x['label']); ?></strong><small><?php echo esc_html($x['number']); ?><?php if ($x['cancelled']): ?> · <span class="is-adv"><?php esc_html_e('Cancelled', 'workforce-one'); ?></span><?php endif; ?></small><div class="wfo-dw-net"><?php echo esc_html($money($x['net'])); ?></div></a><?php endforeach; ?>
        </section>
    <?php endif; ?>
    <?php endif; ?>
<?php endif; ?>
</div>
