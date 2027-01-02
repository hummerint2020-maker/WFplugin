<?php
// phpcs:disable WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedVariableFound -- a template: included inside render_template() / print_template(), so its variables are local to that call
/**
 * wp-admin → Employee Polls: create / edit a poll, and the list by state with audience, participation
 * and results, 20 a page. Style: assets/css/admin-polls.css; script: assets/js/admin-polls.js (choices, confirm).
 *
 * @var object[] $polls          with state, results, held, audience, participation, others, lost, told, waiting, failed, to_tell, links (poll_admin_row())
 * @var bool $make               may create and change polls (else the list and the files only)
 * @var object|null $edit
 * @var string $edit_state       the edited poll's state
 * @var string[] $choices        the edited poll's choices (two empty ones for a new poll)
 * @var bool $locked             employees have voted: what they voted on cannot change
 * @var object[] $departments    the active ones, and the edited poll's own
 * @var array<string,string> $visibility
 * @var array<string,string> $states
 * @var array<string,array{label:string,count:int,url:string}> $tabs
 * @var string $state            the chosen tab
 * @var int $page
 * @var int $pages
 * @var int $total
 * @var string $prev
 * @var string $next
 * @var string $notice
 * @var string $error
 */
if (!defined('ABSPATH')) exit;
$dt = static function ($v) { return $v ? gmdate((int) gmdate('s', strtotime($v)) ? 'Y-m-d\TH:i:s' : 'Y-m-d\TH:i', strtotime($v)) : ''; };
$moves = ['publish' => 'Publish', 'hide' => 'Hide', 'close' => 'Close now', 'reopen' => 'Reopen', 'restore' => 'Restore'];
$ask = ['close' => 'Close this poll now? Nobody can vote in it any more; its votes are kept.', 'hide' => 'Hide this poll? Employees do not see it any more; its votes are kept.'];
$anonymous = !$edit || !empty($edit->anonymous);
$lock = $locked ? ' disabled' : '';
$step = static function ($v) { return $v && (int) gmdate('s', strtotime($v)) ? ' step="1"' : ''; };   // a time with seconds: the browser takes it back as it is
?>
<div class="wrap"><h1>Employee Polls</h1>
<?php if ($notice !== ''): ?><div class="notice notice-success is-dismissible"><p><?php echo esc_html($notice); ?></p></div><?php endif; ?>
<?php if ($error !== ''): ?><div class="notice notice-error is-dismissible"><p><?php echo esc_html($error); ?></p></div><?php endif; ?>
<div class="wfo-poll-admin">
<?php if ($make): ?>
<div class="card"><h2><?php echo $edit ? 'Edit Poll' : 'Create New Poll'; ?></h2><p class="wfo-poll-muted">Ask a question, add choices, choose who it is for and when the results are shown. Polls are for the whole company: whoever can manage polls manages every department's.</p>
<form method="post" action="<?php echo esc_url(admin_url('admin-post.php')); ?>">
    <input type="hidden" name="ews_poll_nonce" value="<?php echo esc_attr(wp_create_nonce('ews_poll_save')); ?>"><input type="hidden" name="action" value="ews_poll_save"><input type="hidden" name="poll_id" value="<?php echo $edit ? (int) $edit->id : 0; ?>"><input type="hidden" name="rev" value="<?php echo esc_attr($edit->rev ?? ''); ?>">
    <div class="wfo-poll-grid"><div>
        <?php if ($locked): ?><p class="wfo-poll-locked">Employees have voted, so the question, the description, the choices, who it is for and Anonymous are locked. Everything else can still change.</p><?php endif; ?>
        <label for="wfo-poll-question">Question</label><input id="wfo-poll-question" type="text" name="question" required maxlength="500" value="<?php echo esc_attr($edit->question ?? ''); ?>" placeholder="What should we choose for Thursday?"<?php echo $locked ? ' readonly' : ''; ?>>
        <label for="wfo-poll-description" style="margin-top:14px">Description <span class="wfo-poll-muted">(optional)</span></label><textarea id="wfo-poll-description" name="description" rows="3" maxlength="1000" placeholder="Let’s make it a great day!"<?php echo $locked ? ' readonly' : ''; ?>><?php echo esc_textarea($edit->description ?? ''); ?></textarea>
        <label style="margin-top:14px">Choices <span class="wfo-poll-muted">(2 to 30, no two the same)</span></label>
        <div id="wfo-poll-options">
            <?php foreach ($choices as $v): ?><div class="wfo-poll-option-row"><input type="text" name="options[]" maxlength="255" required value="<?php echo esc_attr($v); ?>" placeholder="Choice" aria-label="Choice"<?php echo $locked ? ' readonly' : ''; ?>><?php if (!$locked): ?><button type="button" class="button wfo-poll-remove">Remove</button><?php endif; ?></div><?php endforeach; ?>
        </div>
        <?php if (!$locked): ?><button type="button" class="button wfo-poll-add" id="wfo-poll-add">+ Add choice</button><?php endif; ?>
    </div><div>
        <label for="wfo-poll-audience">Who is it for?</label><select id="wfo-poll-audience" name="audience_department_id"<?php echo esc_attr($lock); ?>><option value="0">Everyone</option><?php foreach ($departments as $d): ?><option value="<?php echo (int) $d->id; ?>" <?php selected((int) ($edit->audience_department_id ?? 0), (int) $d->id); ?>><?php echo esc_html($d->name); ?> department<?php echo (int) $d->active ? '' : ' (archived)'; ?></option><?php endforeach; ?></select>
        <?php if ($locked): ?><input type="hidden" name="audience_department_id" value="<?php echo (int) $edit->audience_department_id; ?>"><?php endif; ?>
        <label for="wfo-poll-results" style="margin-top:14px">Show results to employees</label><select id="wfo-poll-results" name="results_visibility"><?php foreach ($visibility as $k => $l): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($edit->results_visibility ?? 'after_vote', $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select>
        <label style="margin-top:14px">Voting</label>
        <label class="wfo-poll-check"><input type="checkbox" name="allow_change" value="1" <?php checked(!empty($edit->allow_change)); ?>> Employees can change their vote until it closes</label>
        <label class="wfo-poll-check"><input type="checkbox" id="wfo-poll-anonymous" name="anonymous" value="1" <?php checked($anonymous); ?><?php echo esc_attr($lock); ?>> Anonymous: no names beside the votes</label>
        <?php if ($locked && $anonymous): ?><input type="hidden" name="anonymous" value="1"><?php endif; ?>
        <span class="wfo-poll-muted">Anonymous: no page, file or Audit Log line of Workforce One says who voted for what. The database still keeps each person's vote, so that everybody votes once, and somebody who can read the database can see it. Untick for a file with each employee's vote.</span>
        <fieldset id="wfo-poll-privacy" class="wfo-poll-privacy"<?php echo $anonymous ? '' : ' hidden'; ?>><legend>More privacy for an anonymous poll</legend>
            <label for="wfo-poll-admin-results">Administrators see the results</label><select id="wfo-poll-admin-results" name="admin_results"><?php foreach (\WorkforceOne\Polls\PollRules::ADMIN_RESULTS as $k => $l): ?><option value="<?php echo esc_attr($k); ?>" <?php selected($edit->admin_results ?? 'always', $k); ?>><?php echo esc_html($l); ?></option><?php endforeach; ?></select>
            <label for="wfo-poll-min" style="margin-top:10px">Show results only from this many votes on</label><input id="wfo-poll-min" type="number" name="min_votes" min="3" max="1000" placeholder="No minimum" value="<?php echo !empty($edit->min_votes) ? (int) $edit->min_votes : ''; ?>">
            <span class="wfo-poll-muted">Empty: no minimum. For a sensitive question, 5 or more. Once somebody has voted, these two can only become stricter.</span>
        </fieldset>
        <label style="margin-top:14px">Status</label>
        <?php if ($edit): ?><p class="wfo-poll-state-now"><span class="wfo-poll-pill wfo-poll-<?php echo esc_attr($edit_state); ?>"><?php echo esc_html($states[$edit_state]); ?></span> <span class="wfo-poll-muted">Saving does not change it. Use the buttons in the list.</span></p>
        <?php else: ?><label class="wfo-poll-check"><input type="checkbox" name="active" value="1" checked> Publish it now <span class="wfo-poll-muted">(untick to keep it as a draft that employees do not see)</span></label><?php endif; ?>
        <label class="wfo-poll-check"><input type="checkbox" name="show_homepage" value="1" <?php checked(!$edit || !empty($edit->show_homepage)); ?>> Show on the employee Dashboard</label>
        <label class="wfo-poll-check"><input type="checkbox" name="notify" value="1" <?php checked(!$edit || (!empty($edit->notify) && !$edit->notified_at)); ?><?php echo $edit && $edit->notified_at ? ' disabled' : ''; ?>> Notify employees when it opens<?php echo $edit && $edit->notified_at ? ' (already notified)' : ''; ?></label>
        <label for="wfo-poll-start" style="margin-top:14px">Start <span class="wfo-poll-muted">(optional)</span></label><input id="wfo-poll-start" type="datetime-local" name="starts_at" value="<?php echo esc_attr($dt($edit->starts_at ?? '')); ?>"<?php echo $step($edit->starts_at ?? ''); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed text ?>>
        <label for="wfo-poll-end" style="margin-top:12px">End <span class="wfo-poll-muted">(optional)</span></label><input id="wfo-poll-end" type="datetime-local" name="ends_at" value="<?php echo esc_attr($dt($edit->ends_at ?? '')); ?>"<?php echo $step($edit->ends_at ?? ''); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- fixed text ?>>
        <?php if ($edit_state === 'closed'): ?><span class="wfo-poll-muted">A later end does not open a closed poll by itself: save, then press Reopen.</span><?php endif; ?>
    </div></div>
    <p style="margin-bottom:0"><button class="button button-primary" type="submit"><?php echo $edit ? 'Save Changes' : 'Create Poll'; ?></button><?php if ($edit): ?> <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=ews31-polls')); ?>">Cancel</a><?php endif; ?></p>
</form></div>
<?php endif; ?>

<div class="card"><h2>Polls</h2><p class="wfo-poll-muted">Employees see the open polls for them on the Polls page; the Dashboard shows the newest one they have not answered. "3 of 40 voted" counts the people a poll is for now: active employees of its department, or of the company.</p>
<nav class="wfo-poll-tabs" aria-label="Polls by state"><?php foreach ($tabs as $k => $tab): ?><a href="<?php echo esc_url($tab['url']); ?>"<?php echo $k === $state ? ' class="is-on" aria-current="page"' : ''; ?>><?php echo esc_html($tab['label']); ?> <span><?php echo (int) $tab['count']; ?></span></a><?php endforeach; ?></nav>
<table><thead><tr><th>Poll</th><th>State</th><th>For</th><th>Participation</th><th>Results</th><th>Actions</th></tr></thead><tbody>
<?php if (!$polls): ?><tr><td colspan="6"><?php echo $state === '' ? 'No polls created yet.' : 'No polls in this state.'; ?></td></tr><?php endif; ?>
<?php foreach ($polls as $p): ?>
    <tr data-poll="<?php echo (int) $p->id; ?>"><td><strong><?php echo esc_html($p->question); ?></strong><?php if (!empty($p->description)): ?><br><span class="wfo-poll-muted"><?php echo esc_html($p->description); ?></span><?php endif; ?>
        <br><span class="wfo-poll-muted">Created <?php echo esc_html(date_i18n('d M Y', strtotime($p->created_at))); ?><?php echo $p->state === 'scheduled' ? ' · opens ' . esc_html(date_i18n('d M Y H:i', strtotime($p->starts_at))) : ''; ?><?php echo $p->ends_at ? ' · ends ' . esc_html(date_i18n('d M Y H:i', strtotime($p->ends_at))) : ''; ?> · <?php echo (int) $p->anonymous ? 'anonymous' : 'named'; ?> · results: <?php echo esc_html(strtolower($visibility[$p->results_visibility] ?? '')); ?></span></td>
        <td><span class="wfo-poll-pill wfo-poll-<?php echo esc_attr($p->state); ?>"><?php echo esc_html($states[$p->state]); ?></span><?php if (!empty($p->show_homepage) && $p->state !== 'archived'): ?><br><span class="wfo-poll-pill wfo-poll-home">Dashboard</span><?php endif; ?></td>
        <td><?php echo esc_html($p->audience); ?></td>
        <td><?php echo esc_html($p->participation); ?><?php if ($p->others): ?><br><span class="wfo-poll-muted">+ <?php echo (int) $p->others; ?> <?php echo (int) $p->others === 1 ? 'vote' : 'votes'; ?> from people it is no longer for</span><?php endif; ?>
            <?php if ($p->to_tell): ?><br><span class="wfo-poll-muted">Employees are told when it opens</span><?php elseif ($p->told || $p->waiting || $p->failed): ?><br><span class="wfo-poll-muted"><?php echo (int) $p->told; ?> told<?php echo $p->waiting ? ', ' . (int) $p->waiting . ' still to go out' : ''; ?><?php echo $p->failed ? ', ' . (int) $p->failed . ' could not be told' : ''; ?></span><?php endif; ?></td>
        <td><?php if ($p->held !== ''): ?><span class="wfo-poll-muted"><?php echo esc_html($p->held); ?></span><?php endif; ?><?php foreach ($p->results as $r): ?><div style="margin-top:7px"><div class="wfo-poll-result-row"><span><?php echo esc_html($r->option_text); ?></span><b><?php echo (int) $r->percentage; ?>%</b></div><div class="wfo-poll-resultbar"><i style="width:<?php echo (int) $r->percentage; ?>%"></i></div></div><?php endforeach; ?><?php if ($p->lost): ?><span class="wfo-poll-muted"><?php echo (int) $p->lost; ?> older <?php echo (int) $p->lost === 1 ? 'vote is' : 'votes are'; ?> for a choice that is no longer there.</span><?php endif; ?></td>
        <td><div class="wfo-poll-actions"><?php if ($make): ?><a class="button" href="<?php echo esc_url(admin_url('admin.php?page=ews31-polls&poll_id=' . (int) $p->id)); ?>">Edit</a><?php endif; ?>
            <?php foreach ($moves as $a => $l): if (!isset($p->links[$a])) continue; ?><a class="button" href="<?php echo esc_url($p->links[$a]); ?>"<?php echo isset($ask[$a]) ? ' data-ews-confirm="' . esc_attr($ask[$a]) . '"' : ''; ?>><?php echo esc_html($l); ?></a><?php endforeach; ?>
            <?php if (isset($p->links['homepage'])): ?><a class="button" href="<?php echo esc_url($p->links['homepage']); ?>"><?php echo !empty($p->show_homepage) ? 'Hide from Dashboard' : 'Show on Dashboard'; ?></a><?php endif; ?>
            <?php if (isset($p->links['export'])): ?><a class="button" href="<?php echo esc_url($p->links['export']); ?>">Export CSV</a><?php endif; ?>
            <?php if (isset($p->links['archive'])): ?><a class="button" href="<?php echo esc_url($p->links['archive']); ?>" data-ews-confirm="Archive this poll? Voting ends; the votes are kept.">Archive</a><?php endif; ?></div></td></tr>
<?php endforeach; ?>
</tbody></table>
<?php if ($pages > 1): ?><p class="wfo-poll-paging"><?php if ($prev !== ''): ?><a class="button" href="<?php echo esc_url($prev); ?>">« Previous</a><?php endif; ?> <span>Page <?php echo (int) $page; ?> of <?php echo (int) $pages; ?> · <?php echo (int) $total; ?> polls</span> <?php if ($next !== ''): ?><a class="button" href="<?php echo esc_url($next); ?>">Next »</a><?php endif; ?></p><?php endif; ?>
</div></div></div>
