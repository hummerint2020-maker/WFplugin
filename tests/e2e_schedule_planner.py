"""Behaviour tests for the schedule planner (3.31.170, docs/tasks/schedule-planner.md), HTTP on a real site.

Pins: off, nothing shows and every action refuses; only administrators plan; the draft fills only the empty days of next week
(not leave, not a pending leave request, not a saved day) with Office or WFH, by each person's office days and the office minimum,
and nothing is saved until Apply; a day changed by hand (JSON, with its revision); Apply is all or nothing (a day set by someone
else since refuses everything; Refresh drops it), then one Audit Log row per day in the grid's format, a summary row and one
message per person with their week; a final week cannot be planned; the employee's preferred days (app) and their own number
(wp-admin); the Features section (validated, the key sealed); the Gemini assistant through a fake Google (what is sent, the
changes, a change that breaks the minimum is warned, Undo, the limit and an unreachable Google).

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_schedule_planner.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, emp1/emp1pass) at http://127.0.0.1:8080.
Wipes Workforce One test data; never run against a real site.
"""
import atexit, datetime, html, json, os, re, sys, urllib.parse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import Session, check, php, q, results, wp, HERE  # noqa: E402

wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))

SUN = php("echo date('Y-m-d',strtotime('next sunday',current_time('timestamp')));").strip()
DATES = [(datetime.date.fromisoformat(SUN) + datetime.timedelta(days=i)).isoformat() for i in range(5)]
KEY = 'AQ.TEST_' + 'k' * 40   # the newer key format (with a dot)

setup = json.loads(php("""
    foreach(['ews_schedule','ews_leave_requests','ews_notifications','ews_audit_log','ews_company_calendar','ews_team_members','ews_teams'] as $t) $wpdb->query("DELETE FROM {$p}$t");
    $wpdb->query("DROP TABLE IF EXISTS {$p}ews_planner_people");
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%ews\\_sp\\_draft%'");
    foreach(['ews_feature_schedule_planner','ews_schedule_planner','ews_feature_planner_gemini','ews_planner_gemini_key','ews_planner_drafts','ews_office_minimum','ews_e2e_gemini','ews_e2e_gemini_sent','ews_e2e_gemini_listed','ews_planner_gemini_model','ews_week_lock'] as $o) delete_option($o);
    update_option('ews_feature_office_minimum',0,false); update_option('ews_feature_week_lock',0,false);
    update_option('ews_working_days',[0,1,2,3,4],false);
    $eid=(int)json_decode(file_get_contents(getenv('S').'/ids.json'))->eid;
    $wpdb->query("UPDATE {$p}ews_employees SET active=0 WHERE id<>$eid");
    $wpdb->update($p.'ews_employees',['active'=>1,'attendance_enabled'=>1,'name'=>'Emp1'],['id'=>$eid]);
    $wpdb->query("DELETE FROM {$p}ews_departments WHERE code LIKE 'SPD%'");
    $wpdb->insert($p.'ews_departments',['name'=>'Planning A','code'=>'SPDA','active'=>1]); $da=(int)$wpdb->insert_id;
    $wpdb->insert($p.'ews_departments',['name'=>'Planning B','code'=>'SPDB','active'=>1]); $db=(int)$wpdb->insert_id;
    $wpdb->update($p.'ews_employees',['department_id'=>$da],['id'=>$eid]);
    $ids=[$eid];
    for($i=2;$i<=12;$i++){
        $wpdb->insert($p.'ews_employees',['name'=>'Emp'.$i,'domain_name'=>'sp'.$i,'email'=>'sp'.$i.'@example.com','active'=>1,'attendance_enabled'=>1,'department_id'=>$i<=6?$da:$db]);
        $ids[]=(int)$wpdb->insert_id;
    }
    // Emp2 has a WordPress account (one message on Apply); Emp3 is on leave Monday; Emp4 is in the office Sunday; Emp5 asked for Tue-Wed.
    $u=username_exists('sp2user')?:wp_create_user('sp2user','sp2pass','sp2@example.com'); $wpdb->update($p.'ews_employees',['wp_user_id'=>$u],['id'=>$ids[1]]);
    $wpdb->insert($p.'ews_schedule',['employee_id'=>$ids[2],'work_date'=>'__D1__','status'=>'Vacation']);
    $wpdb->insert($p.'ews_schedule',['employee_id'=>$ids[3],'work_date'=>'__D0__','status'=>'Office']);
    $wpdb->insert($p.'ews_leave_requests',['employee_id'=>$ids[4],'leave_type_id'=>1,'start_date'=>'__D2__','end_date'=>'__D3__','requested_days'=>2,'status'=>'Pending','requested_at'=>current_time('mysql')]);
    echo wp_json_encode(['ids'=>$ids,'da'=>$da,'db'=>$db,'wp2'=>(int)$u]);
""".replace('__D0__', DATES[0]).replace('__D1__', DATES[1]).replace('__D2__', DATES[2]).replace('__D3__', DATES[3])).splitlines()[-1])
IDS = setup['ids']
EMPTY = 12 * 5 - 1 - 1 - 2   # Emp3's leave, Emp4's saved day, Emp5's pending request
php("$d=WPMU_PLUGIN_DIR; if(!is_dir($d)) wp_mkdir_p($d); copy('%s',$d.'/ews-e2e-planner-mu.php');" % os.path.join(HERE, 'e2e_schedule_planner_mu.php'))
atexit.register(lambda: php("@unlink(WPMU_PLUGIN_DIR.'/ews-e2e-planner-mu.php');"))

adm, emp = Session('admin', 'admin'), Session('emp1', 'emp1pass')
ATT = '/app/?ews_view=attendance&week=' + SUN
FEAT = '/wp-admin/admin.php?page=ews31-features'


def att():
    return adm.req(ATT)[1]


def form_nonce(page, action):
    for f in re.findall(r'<form.*?</form>', page, re.S):
        if 'name="action" value="%s"' % action in f:
            m = re.search(r'name="_wpnonce" value="([^"]+)"', f)
            if m:
                return m.group(1)
    return None


def rows():
    return int(q("SELECT COUNT(*) AS n FROM {p}ews_schedule")[0]['n'])


def draft():
    out = php("$d=get_transient('ews_sp_draft_'.get_user_by('login','admin')->ID.'_%s'); echo wp_json_encode($d?:null);" % SUN.replace('-', ''))
    return json.loads(out.splitlines()[-1] if out else 'null')


def PlanDraft_cells(d):
    return {e: {dt: c['status'] for dt, c in days.items()} for e, days in (d or {}).get('cells', {}).items()}


def sp(action, page=None, **data):
    page = page or att()
    n = form_nonce(page, action) or form_nonce(page, 'ews_sp_plan')
    return adm.post(action, _wpnonce=n, week=SUN, **data)


# ------------------------------------------------------------------ off
pg = att()
check('off: no planner on the Attendance page', 'data-sp-root' not in pg and 'wfo-sp-' not in pg, len(pg))
off_nonce = php("wp_set_current_user(get_user_by('login','admin')->ID); echo wp_create_nonce('ews_sp');").strip()
st, qs, body = adm.post('ews_sp_plan', _wpnonce=off_nonce, week=SUN)
check('off: Plan is refused (404) and nothing is saved', st == 404 and rows() == 2 and draft() is None, (st, rows()))
st, _, _ = adm.post('ews_sp_ask', _wpnonce=off_nonce, week=SUN, text='x')
check('off: the Gemini action is refused too', st == 404, st)
pg = emp.req('/app/?ews_view=profile')[1]
check('off: no preferred days on My Profile', 'wfo-sp-prefs' not in pg)
pg = adm.req('/wp-admin/admin.php?page=ews31-employee-profile&employee_id=%d' % IDS[0])[1]
check('off: no planner panel on the employee profile', 'id="ews-planner"' not in pg)
pg = adm.req(FEAT)[1]
check('Features shows the planner section, off', 'id="ews-schedule-planner"' in pg and re.search(r'name="schedule_planner_enabled" value="1"\s*>', pg) is not None, '')

# ------------------------------------------------------------------ Features: validated, then on
fn = form_nonce(pg, 'ews31_features_save')
st, qs, _ = adm.post('ews31_features_save', _wpnonce=fn, schedule_planner_present=1, schedule_planner_enabled=1, sp_office_days='9', sp_prefs=1, sp_rotation=1)
check('Features: 9 office days is refused and nothing is saved', qs.get('features_error') == 'sp_days' and php("echo (int)get_option('ews_feature_schedule_planner');").strip() == '0', qs)
st, qs, _ = adm.post('ews31_features_save', _wpnonce=fn, schedule_planner_present=1, schedule_planner_enabled=1, sp_office_days='2', sp_prefs=1, sp_rotation=1, sp_gemini_key='not a key')
check('Features: a key that is not a key is refused', qs.get('features_error') == 'sp_key' and php("echo (int)get_option('ews_feature_schedule_planner');").strip() == '0', qs)
st, qs, _ = adm.post('ews31_features_save', _wpnonce=fn, schedule_planner_present=1, schedule_planner_enabled=1, sp_office_days='2', sp_prefs=1, sp_rotation=1)
check('Features: the planner is on, 2 office days, its table made', php("echo (int)get_option('ews_feature_schedule_planner'),'|',wp_json_encode(get_option('ews_schedule_planner')),'|',$wpdb->get_var(\"SHOW TABLES LIKE '{$p}ews_planner_people'\")?1:0;").strip() == '1|{"office_days":2}|1')
check('...and an Audit Log row', q("SELECT COUNT(*) AS n FROM {p}ews_audit_log WHERE action='schedule_planner_feature_update' AND details='enabled'")[0]['n'] == '1')
php("update_option('ews_feature_office_minimum',1,false); update_option('ews_office_minimum',['min'=>5,'statuses'=>['Office']],false);")

# ------------------------------------------------------------------ who may plan
pg = emp.req(ATT)[1]
check('an employee sees no planner', 'data-sp-root' not in pg)
en = php("wp_set_current_user(get_user_by('login','emp1')->ID); echo wp_create_nonce('ews_sp');").strip()
st, _, _ = emp.post('ews_sp_plan', _wpnonce=en, week=SUN)
check('...and Plan is refused for them (403)', st == 403 and draft() is None, st)
php("$u=get_user_by('login','emp1'); $u->add_cap('ews_manage_attendance'); $u->add_cap('ews_manage_settings');")
pg = emp.req(ATT)[1]
check('a manager with "Manage attendance" and "Manage settings" (not an administrator) sees no planner', 'Draft schedule' not in pg and 'data-sp-root' not in pg and 'ews-grid-form' in pg)
fp = emp.req(FEAT)[1]
check('...Features gives them nothing of the planner they could post', 'name="schedule_planner_present"' not in fp)
fn_mgr = form_nonce(fp, 'ews31_features_save')
emp.post('ews31_features_save', _wpnonce=fn_mgr, schedule_planner_present=1, schedule_planner_enabled=0, sp_office_days='5', planner_gemini_enabled=1, sp_gemini_key=KEY)
check('...and a crafted Features post changes nothing of the planner', php("echo (int)get_option('ews_feature_schedule_planner'),'|',wp_json_encode(get_option('ews_schedule_planner')),'|',(int)get_option('ews_feature_planner_gemini'),'|',get_option('ews_planner_gemini_key')?1:0;").strip() == '1|{"office_days":2}|0|0')
php("$u=get_user_by('login','emp1'); $u->remove_cap('ews_manage_attendance'); $u->remove_cap('ews_manage_settings');")
st, _, _ = adm.post('ews_sp_plan', _wpnonce='x' + off_nonce[1:], week=SUN)
check('a forged or missing nonce is refused (403), even for an administrator', st == 403 and draft() is None, st)
php("$wpdb->update($p.'ews_employees',['name'=>'Emp6<script>alert(1)</script>'],['id'=>%d]);" % IDS[5])

# ------------------------------------------------------------------ plan
pg = att()
check('the bar: Plan the week', 'Plan the week' in pg and form_nonce(pg, 'ews_sp_plan'), '')
st, qs, _ = sp('ews_sp_plan', pg)
check('Plan: a draft of the empty days, nothing saved', qs.get('sp_msg') == 'planned' and int(qs.get('sp_n', 0)) == EMPTY and rows() == 2, (qs, rows()))
check('...and back on the planned week (Plan next week from the current week shows next week)', 'week=' + SUN in adm.last_location and 'ews_view=attendance' in adm.last_location, adm.last_location)
dr = draft()
cells = {(int(e), dt): c['status'] for e, days in dr['cells'].items() for dt, c in days.items()}
check('...only empty days: not the leave, the saved day or the pending request', (IDS[2], DATES[1]) not in cells and (IDS[3], DATES[0]) not in cells
      and (IDS[4], DATES[2]) not in cells and (IDS[4], DATES[3]) not in cells and len(cells) == EMPTY, len(cells))
check('...Office or WFH only', set(cells.values()) <= {'Office', 'WFH'}, set(cells.values()))
per = {}
for (e, dt), s in cells.items():
    per[e] = per.get(e, 0) + (s == 'Office')
for dt in DATES:
    n = sum(1 for (e, d2), s in cells.items() if d2 == dt and s == 'Office') + (1 if dt == DATES[0] else 0)
    check('...the minimum of 5 is met on ' + dt, n >= 5, n)
check('...nobody more than 1 day over their number (2, 3 at most)', max(per.values()) <= 3, per)
check('...Emp5 (2 days of pending leave): 2 × 3/5 → 1, plus 1 at most', per.get(IDS[4], 0) <= 2, per.get(IDS[4]))
pg = att()
check('the page shows the draft: dashed days, its numbers', pg.count('wfo-sp-proposed') == EMPTY and 'Apply the draft' in pg and '<b>%d</b>' % EMPTY in pg, pg.count('wfo-sp-proposed'))
check('...the minimum under each day counts the draft', all('data-om-day="%s" data-om-base="' % d in pg for d in DATES))
check('...a name with HTML is shown as text, never run', '<script>alert(1)</script>' not in pg and 'Emp6&lt;script&gt;alert(1)&lt;/script&gt;' in pg, '')
check('an Audit Log row for the plan', q("SELECT COUNT(*) AS n FROM {p}ews_audit_log WHERE action='schedule_planner_planned'")[0]['n'] == '1')

# ------------------------------------------------------------------ a day changed by hand
edit_cell = next((e, dt) for (e, dt) in sorted(cells) if e == IDS[0])
nonce = re.search(r'data-sp-draft[^>]*data-nonce="([^"]+)"', pg) or re.search(r'data-nonce="([^"]+)"', pg)
nonce = nonce.group(1) if nonce else ''
rev = dr['rev']
st, body, _ = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_edit', '_wpnonce': nonce, 'week': SUN, 'rev': rev, 'employee': edit_cell[0], 'date': edit_cell[1], 'status': 'Business Trip'})
j = json.loads(body) if body.strip().startswith('{') else {}
check('edit: kept in the draft, the revision moves, the panel comes back', st == 200 and j.get('ok') and j.get('rev') == rev + 1 and 'data-sp-draft' in j.get('html', ''), (st, body[:200]))
check('...marked as by hand', draft()['cells'][str(edit_cell[0])][edit_cell[1]] == {'status': 'Business Trip', 'src': 'manual'})
st, body, _ = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_edit', '_wpnonce': nonce, 'week': SUN, 'rev': rev, 'employee': edit_cell[0], 'date': edit_cell[1], 'status': 'WFH'})
check('...an old revision is refused (409)', st == 409 and 'stale' in body and draft()['cells'][str(edit_cell[0])][edit_cell[1]]['status'] == 'Business Trip', (st, body[:200]))
st, body, _ = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_edit', '_wpnonce': nonce, 'week': SUN, 'rev': rev + 1, 'employee': IDS[2], 'date': DATES[1], 'status': 'WFH'})
check('...a day that is not in the draft (a leave day) is refused', st == 409, (st, body[:100]))
st, body, _ = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_edit', '_wpnonce': nonce, 'week': SUN, 'rev': rev + 1, 'employee': edit_cell[0], 'date': edit_cell[1], 'status': 'Not a type'})
check('...a status that is not a schedule type is refused', st == 400, (st, body[:100]))
other = next((e, dt) for (e, dt) in sorted(cells) if e == IDS[1])
st, body, _ = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_edit', '_wpnonce': nonce, 'week': SUN, 'rev': rev + 1, 'employee': other[0], 'date': other[1], 'status': ''})
st2, body2, _ = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_edit', '_wpnonce': nonce, 'week': SUN, 'rev': rev + 2, 'employee': other[0], 'date': other[1], 'status': 'Office'})
check('...a day taken out ("Not set") can come back while it is still free', st == 200 and st2 == 200 and draft()['cells'][str(other[0])][other[1]]['status'] == 'Office', (st, st2, body2[:120]))

# ------------------------------------------------------------------ apply: all or nothing
taken = next((e, dt) for (e, dt) in sorted(cells) if e == IDS[5])
php("$wpdb->insert($p.'ews_schedule',['employee_id'=>%d,'work_date'=>'%s','status'=>'WFH']);" % taken)
pg = att()
check('a day set by someone else since: the panel says so', 'set by someone else since' in pg)
dr = draft()
st, qs, _ = sp('ews_sp_apply', pg, rev=dr['rev'])
check('Apply refuses everything: one day was taken', qs.get('sp_msg') == 'changed' and rows() == 3, (qs, rows()))
check('...and says so in the Audit Log', q("SELECT COUNT(*) AS n FROM {p}ews_audit_log WHERE action='schedule_planner_apply_refused'")[0]['n'] == '1')
st, qs, _ = sp('ews_sp_refresh')
check('Refresh drops that day and keeps the rest', qs.get('sp_msg') == 'refreshed' and qs.get('sp_n') == '1' and sum(len(v) for v in draft()['cells'].values()) == EMPTY - 1, qs)
dr = draft()
st, qs, _ = sp('ews_sp_apply', rev=dr['rev'] - 1)
check('Apply with an old revision is refused', qs.get('sp_msg') == 'stale' and rows() == 3, qs)
st, qs, _ = sp('ews_sp_apply', rev=dr['rev'])
check('Apply saves the draft', qs.get('sp_msg') == 'applied' and int(qs.get('sp_n', 0)) == EMPTY - 1 and rows() == 3 + EMPTY - 1, (qs, rows()))
check('...the day changed by hand is saved as such', q("SELECT status FROM {p}ews_schedule WHERE employee_id=%d AND work_date='%s'" % edit_cell)[0]['status'] == 'Business Trip')
audit = q("SELECT details FROM {p}ews_audit_log WHERE action='attendance_grid'")
check('...one Audit Log row per day in the grid\'s format', len(audit) == EMPTY - 1 and all(' | Old: Not Set | New: ' in a['details'] for a in audit), len(audit))
summ = q("SELECT details FROM {p}ews_audit_log WHERE action='schedule_planner_applied'")
check('...and one summary row', len(summ) == 1 and 'by hand 2' in summ[0]['details'], summ)
notes = q("SELECT user_id,title,message FROM {p}ews_notifications WHERE entity='schedule_planner'")
emp1_user = int(php("echo get_user_by('login','emp1')->ID;").strip())
check('...one message per person with an account (Emp1, Emp2), each with their whole week, not one per day',
      sorted(int(n['user_id']) for n in notes) == sorted([emp1_user, setup['wp2']]) and all(n['title'] == 'Your schedule is ready' and n['message'].count(':') == 5 for n in notes), notes)
check('...the draft is gone', draft() is None)
st, qs, _ = sp('ews_sp_apply', rev=1)
check('a second Apply finds no draft', qs.get('sp_msg') == 'expired' and rows() == 3 + EMPTY - 1, qs)
check('nothing left to plan', sp('ews_sp_plan')[1].get('sp_msg') == 'nothing')

# ------------------------------------------------------------------ a final week
php("$wpdb->query(\"DELETE FROM {$p}ews_schedule WHERE work_date>='%s' AND updated_by>0\"); update_option('ews_feature_week_lock',1,false); update_option('ews_week_lock',['cutoff_day'=>(int)current_time('w'),'cutoff_time'=>'00:00'],false);" % DATES[1])
pg = att()
if 'This week is final' in pg:
    check('a final week: no bar, a note', 'Plan the week' not in pg)
    n = form_nonce(adm.req('/wp-admin/admin.php?page=ews31-employee-profile&employee_id=%d' % IDS[0])[1], 'ews_sp_employee_save')
    st, qs, _ = adm.post('ews_sp_plan', _wpnonce=n, week=SUN)
    check('...and Plan is refused', qs.get('sp_msg') == 'locked' and draft() is None, (st, qs))
else:
    check('the week lock makes next week final (test set-up)', False, 'no lock note')
php("update_option('ews_feature_week_lock',0,false);")

# ------------------------------------------------------------------ the employee's preferred days and their own number
pg = emp.req('/app/?ews_view=profile')[1]
check('My Profile: my preferred days', 'wfo-sp-prefs' in pg and 'Your office days a week: 2' in pg)
n = form_nonce(pg, 'ews_sp_prefs_save')
st, body, h = emp.req('/wp-admin/admin-post.php', {'action': 'ews_sp_prefs_save', '_wpnonce': n, 'sp_pref[1]': 'o', 'sp_pref[2]': 'h', 'sp_pref[5]': 'o'})
check('...saved (a day off is never a preference)', 'profile_updated=prefs' in h.get('Location', '') and q("SELECT prefs FROM {p}ews_planner_people WHERE employee_id=%d" % IDS[0])[0]['prefs'] == '-oh----', h.get('Location'))
pg = adm.req('/wp-admin/admin.php?page=ews31-employee-profile&employee_id=%d' % IDS[0])[1]
check('wp-admin profile: the panel, with the preferred days', 'id="ews-planner"' in pg and 'Monday office' in pg, '')
n = form_nonce(pg, 'ews_sp_employee_save')
st, body, h = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_employee_save', '_wpnonce': n, 'employee_id': IDS[0], 'sp_mode': 'own', 'sp_days': '9'})
check('...9 days is refused', 'sp_error=1' in h.get('Location', '') and q("SELECT office_days FROM {p}ews_planner_people WHERE employee_id=%d" % IDS[0])[0]['office_days'] is None)
st, body, h = adm.req('/wp-admin/admin-post.php', {'action': 'ews_sp_employee_save', '_wpnonce': n, 'employee_id': IDS[0], 'sp_mode': 'own', 'sp_days': '4'})
check('...4 days saved, the preferences kept', q("SELECT office_days,prefs FROM {p}ews_planner_people WHERE employee_id=%d" % IDS[0])[0] == {'office_days': '4', 'prefs': '-oh----'})
st, qs, _ = sp('ews_sp_plan')
dr = draft()
mine = {dt: c['status'] for dt, c in dr['cells'].get(str(IDS[0]), {}).items()}
check('the next plan follows them: Emp1 in 3 or 4 days, Monday office, Tuesday home', 3 <= list(mine.values()).count('Office') <= 4
      and mine.get(DATES[1]) == 'Office' and mine.get(DATES[2]) == 'WFH', mine)
st, qs, _ = sp('ews_sp_plan')
dr_again = draft()
mine2 = {dt: c['status'] for dt, c in dr_again['cells'].get(str(IDS[0]), {}).items()}
check('Plan again: another arrangement, the preferred days kept', PlanDraft_cells(dr_again) != PlanDraft_cells(dr) and dr_again['attempt'] > dr['attempt']
      and mine2.get(DATES[1]) == 'Office' and mine2.get(DATES[2]) == 'WFH', (dr['attempt'], dr_again['attempt']))

# ------------------------------------------------------------------ Gemini
pg = att()
check('Gemini off: no box', 'Ask Gemini' not in pg)
fn = form_nonce(adm.req(FEAT)[1], 'ews31_features_save')
adm.post('ews31_features_save', _wpnonce=fn, schedule_planner_present=1, schedule_planner_enabled=1, sp_office_days='2', sp_prefs=1, sp_rotation=1, planner_gemini_enabled=1, sp_gemini_key=KEY)
sealed = php("echo get_option('ews_planner_gemini_key');").strip()
check('the key is sealed, never stored as pasted', sealed.startswith('v1:') and KEY not in sealed, sealed[:12])
fp = adm.req(FEAT)[1]
check('...and never shown again', KEY not in fp and 'A key is saved' in fp)
check('...the Audit Log keeps no key', not q("SELECT id FROM {p}ews_audit_log WHERE details LIKE '%%TEST\_kkk%%'"))
pg = att()
check('Gemini on: the box and what is sent', 'Ask Gemini for a change' in pg and 'Sent to Google' in pg)
dr = draft()
refs = {e: 'p%d' % (i + 1) for i, e in enumerate(sorted(IDS))}
home = next((int(e), dt) for e, days in sorted(dr['cells'].items(), key=lambda x: int(x[0])) for dt, c in sorted(days.items()) if c['status'] == 'WFH' and int(e) != IDS[0])
office = next((int(e), dt) for e, days in sorted(dr['cells'].items(), key=lambda x: int(x[0])) for dt, c in sorted(days.items()) if c['status'] == 'Office' and dt == DATES[4])
answer = {'changes': [{'person': refs[home[0]], 'date': home[1], 'to': 'office'}, {'person': refs[office[0]], 'date': office[1], 'to': 'home'},
                      {'person': refs[IDS[2]], 'date': DATES[1], 'to': 'office'}, {'person': 'Emp9', 'date': DATES[0], 'to': 'office'}]}


def gemini(status=200, body=None, retry=0, error=False, missing='', models='', busy='', quota='', edit_during=None):
    s = {'status': status, 'body': body if body is not None else json.dumps({'candidates': [{'finishReason': 'STOP', 'content': {'parts': [{'text': json.dumps(answer)}]}}]}), 'retry': retry, 'error': error,
         'missing': missing, 'models': models, 'busy': busy, 'quota': quota, 'edit_during': edit_during}
    php("update_option('ews_e2e_gemini',json_decode(base64_decode('%s'),true),false); delete_option('ews_e2e_gemini_sent');" % __import__('base64').b64encode(json.dumps(s).encode()).decode())


gemini(missing='gemini-2.5-flash', models=json.dumps({'models': [{'name': 'models/gemini-9.0-flash', 'supportedGenerationMethods': ['generateContent']},
                                                               {'name': 'models/gemini-9.0-pro', 'supportedGenerationMethods': ['generateContent']}]}))
before = sum(1 for days in dr['cells'].values() for c in days.values() if c['status'] == 'Office')
st, qs, _ = sp('ews_sp_ask', pg, rev=dr['rev'], text='Put %s in on that day <img src=x onerror=alert(1)>' % ('Emp' + str(IDS.index(home[0]) + 1)))
check('ask: 2 changes in the draft, 2 left out (a leave day, a name)', qs.get('sp_msg') == 'ai_ok' and qs.get('sp_n') == '2' and qs.get('sp_d') == '2', qs)
sent = json.loads(php("echo wp_json_encode(get_option('ews_e2e_gemini_sent'));").splitlines()[-1])
data = json.loads(json.loads(sent['body'])['contents'][0]['parts'][0]['text'])
check('...the model was not available to the key: the planner asked which are, took the flash one and asked again',
      'gemini-9.0-flash:generateContent' in sent['url'] and php("echo get_option('ews_planner_gemini_model'),'|',(int)get_option('ews_e2e_gemini_listed');").strip() == 'gemini-9.0-flash|1', sent['url'])
check('...the key goes in a header, never in the URL', sent['headers'].get('x-goog-api-key') == KEY and KEY not in sent['url'], sent['url'])
check('...only the planned week is sent', [w['date'] for w in data['week']] == DATES and not re.search(r'20\d\d-\d\d-\d\d', json.dumps(data).replace(DATES[0], '').replace(DATES[1], '').replace(DATES[2], '').replace(DATES[3], '').replace(DATES[4], '')), data['week'])
blob = sent['body']
check('...no emails, ids, logins or leave types', '@example.com' not in blob and 'Vacation' not in blob and '"id"' not in blob and 'sp2user' not in blob, '')
emp3 = next(p for p in data['people'] if p['name'] == 'Emp3')
check('...leave and a pending request as "fixed"', emp3['days'][DATES[1]] == 'fixed' and next(p for p in data['people'] if p['name'] == 'Emp5')['days'][DATES[2]] == 'fixed')
check('...departments and the rules', emp3['department'] == 'Planning A' and data['rules']['office_minimum']['company'][DATES[0]] == 5, data['rules'])
dr2 = draft()
check('...the changes are in the draft, marked as Gemini\'s', dr2['cells'][str(home[0])][home[1]] == {'status': 'Office', 'src': 'ai'} and dr2['cells'][str(office[0])][office[1]]['status'] == 'WFH')
check('...the sentence is in the Audit Log', q("SELECT COUNT(*) AS n FROM {p}ews_audit_log WHERE action='planner_gemini_ask' AND details LIKE '%%Put Emp%%'")[0]['n'] == '1')
pg = att()
check('...the panel lists them, with Undo', 'Gemini changed 2 days in the draft' in pg and 'Undo these changes' in pg)
check('...the sentence is shown as text', 'Put Emp' in pg and '<img' not in pg.split('wfo-sp-me')[1][:400] if 'wfo-sp-me' in pg else False)
st, qs, _ = sp('ews_sp_undo', pg, rev=dr2['rev'], batch=dr2['batches'][-1]['id'])
dr3 = draft()
check('Undo puts them back', qs.get('sp_msg') == 'undone' and dr3['cells'][str(home[0])][home[1]]['status'] == 'WFH' and dr3['cells'][str(office[0])][office[1]]['status'] == 'Office' and not dr3['batches'], qs)

# A change that leaves Thursday under the minimum is still made, with a warning.
php("update_option('ews_office_minimum',['min'=>%d,'statuses'=>['Office']],false);" % sum(1 for days in dr3['cells'].values() for dt, c in days.items() if dt == DATES[4] and c['status'] == 'Office'))
answer = {'changes': [{'person': refs[office[0]], 'date': office[1], 'to': 'home'}]}
gemini()
st, qs, _ = sp('ews_sp_ask', rev=dr3['rev'], text='Keep them home on Thursday')
pg = att()
check('a change that breaks the minimum: made, and warned', qs.get('sp_msg') == 'ai_ok' and draft()['cells'][str(office[0])][office[1]]['status'] == 'WFH' and 'class="is-warn"' in pg, qs)
php("update_option('ews_office_minimum',['min'=>5,'statuses'=>['Office']],false);")

# Google busy (503) for the model in use: once more, then another model the key may use; the one in use is kept for next time.
answer = {'changes': [{'person': refs[office[0]], 'date': office[1], 'to': 'office'}]}
gemini(busy='gemini-9.0-flash', models=json.dumps({'models': [{'name': 'models/gemini-9.0-flash', 'supportedGenerationMethods': ['generateContent']},
                                                              {'name': 'models/gemini-8.0-flash', 'supportedGenerationMethods': ['generateContent']}]}))
st, qs, _ = sp('ews_sp_ask', rev=draft()['rev'], text='Put them back in the office on Thursday')
sent = json.loads(php("echo wp_json_encode(get_option('ews_e2e_gemini_sent'));").splitlines()[-1])
check('Google busy: asked again, then another model; the change is made', qs.get('sp_msg') == 'ai_ok' and 'gemini-8.0-flash:generateContent' in sent['url']
      and php("echo get_option('ews_planner_gemini_model');").strip() == 'gemini-9.0-flash', (qs, sent['url']))
check('...the tries are in the Audit Log', q("SELECT COUNT(*) AS n FROM {p}ews_audit_log WHERE action='planner_gemini_ask' AND details LIKE '%%tried gemini-9.0-flash 503, gemini-9.0-flash 503, gemini-8.0-flash 200%%'")[0]['n'] == '1')
check('...light thinking is asked of a newer model', json.loads(sent['body'])['generationConfig'].get('thinkingConfig') == {'thinkingLevel': 'low'}, json.loads(sent['body'])['generationConfig'])

# The free tier's daily limit is per model: at the limit, another model the key may use, kept for next time.
answer = {'changes': [{'person': refs[office[0]], 'date': office[1], 'to': 'home'}]}
gemini(quota='gemini-9.0-flash', models=json.dumps({'models': [{'name': 'models/gemini-9.0-flash', 'supportedGenerationMethods': ['generateContent']},
                                                               {'name': 'models/gemini-9.0-flash-lite', 'supportedGenerationMethods': ['generateContent']}]}))
st, qs, _ = sp('ews_sp_ask', rev=draft()['rev'], text='Keep them home on Thursday')
check('at the free limit of one model: another one, kept for next time', qs.get('sp_msg') == 'ai_ok' and php("echo get_option('ews_planner_gemini_model');").strip() == 'gemini-9.0-flash-lite', qs)
php("update_option('ews_planner_gemini_model','gemini-9.0-flash',false);")

# A question: a short written answer, shown as text, with names instead of references; nothing in the draft changes.
answer = {'changes': [], 'answer': '%s is in the office on Monday. <img src=x onerror=alert(1)> https://evil.example/' % refs[IDS[1]]}
gemini()
before_q = draft()
st, qs, _ = sp('ews_sp_ask', rev=before_q['rev'], text='Who is in the office on Monday?')
pg = att()
check('a question: Gemini answers in writing, the draft days as they were', qs.get('sp_msg') == 'ai_answer' and PlanDraft_cells(draft()) == PlanDraft_cells(before_q), qs)
check('...the answer is shown as plain text with the name, no tag or link', 'Emp2 is in the office on Monday.' in pg and 'onerror' not in pg and 'evil.example' not in pg and 'it can be wrong' in pg)

php("delete_option('ews_e2e_gemini_listed');")
for name, kw, want in [('the free tier\'s limit', {'status': 429, 'body': '{}', 'retry': 30}, ('ai_quota', '30')),
                       ('Google unreachable', {'error': True}, ('ai_reach', None)),
                       ('a refused key', {'status': 403, 'body': '{}'}, ('ai_key', None)),
                       ('an answer that cannot be read', {'body': 'nope'}, ('ai_unreadable', None))]:
    gemini(**kw)
    dr = draft()
    st, qs, _ = sp('ews_sp_ask', rev=dr['rev'], text='anything')
    check('ask, %s: a clear message, the draft as it was (and the model kept)' % name, php("echo get_option('ews_planner_gemini_model');").strip() == 'gemini-9.0-flash' and qs.get('sp_msg') == want[0] and (want[1] is None or qs.get('sp_n') == want[1]) and draft() == dr, qs)
st, qs, _ = sp('ews_sp_ask', rev=draft()['rev'], text='')
check('an empty sentence is refused before anything is sent', qs.get('sp_msg') == 'ai_text', qs)

php("update_option('ews_feature_planner_gemini',0,false); delete_option('ews_e2e_gemini_sent');")
st, qs, _ = sp('ews_sp_ask', rev=draft()['rev'], text='anything')
check('Gemini off: nothing is sent', qs.get('sp_msg') == 'ai_key' and php("echo get_option('ews_e2e_gemini_sent')?1:0;").strip() == '0', qs)

# ------------------------------------------------------------------ discard, then off again
# ------------------------------------------------------------------ Gemini without reloading the page (3.31.171)
def ajax(action, **data):
    pg = att()
    n = form_nonce(pg, 'ews_sp_plan')
    st, body, _ = adm.req('/wp-admin/admin-post.php', dict({'action': action, '_wpnonce': n, 'week': SUN, 'ajax': '1'}, **data))
    try:
        return st, json.loads(body)
    except ValueError:
        return st, {'raw': body[:300]}


php("update_option('ews_feature_planner_gemini',1,false);")
ajax('ews_sp_chat_reset', rev=draft()['rev'])   # start from an empty conversation
dr = draft()
wfh = [(int(e), dt) for e, days in sorted(dr['cells'].items(), key=lambda x: int(x[0])) for dt, c in sorted(days.items()) if c['status'] == 'WFH']
a, b = wfh[0], wfh[-1]
answer = {'changes': [{'person': refs[a[0]], 'date': a[1], 'to': 'office'}, {'person': refs[b[0]], 'date': b[1], 'to': 'office'}], 'answer': 'Done.'}
key = 'ews_sp_draft_%s_%s' % (php("echo get_user_by('login','admin')->ID;").strip(), SUN.replace('-', ''))
gemini(edit_during=[key, b[0], b[1], 'Business Trip'])
st, j = ajax('ews_sp_ask', rev=dr['rev'], text='Both of them in the office')
cells = {(c['employee'], c['date']): c for c in j.get('cells', [])}
check('ask without reloading: JSON with the result, the panel and the draft days', st == 200 and j.get('ok') and j.get('code') == 'ai_ok' and 'data-sp-draft' in j.get('html', '')
      and cells.get(a, {}).get('status') == 'Office' and cells.get(a, {}).get('src') == 'ai', (st, str(j)[:300]))
check('...a day changed by hand while Gemini thought stays as set; the rest goes in', cells.get(b, {}).get('status') == 'Business Trip' and cells.get(b, {}).get('src') == 'manual'
      and 'left as you set' in (j.get('message') or {}).get('text', ''), (cells.get(b), j.get('message')))
gemini()
st, j2 = ajax('ews_sp_ask', rev=draft()['rev'], text='Who is in the office?')
check('...the conversation keeps the last questions, oldest first', j2.get('ok') and j2.get('html', '').count('wfo-sp-me') == 2 and j2['html'].index('Both of them') < j2['html'].index('Who is in the office'), str(j2)[:200])
st, j3 = ajax('ews_sp_ask', rev=draft()['rev'] - 1, text='x')
check('...an old revision is refused as JSON, nothing sent', st == 409 and j3.get('code') == 'stale', (st, j3))
bid = next(b['id'] for b in draft()['batches'] if b['text'] == 'Both of them in the office')
st, j4 = ajax('ews_sp_undo', rev=draft()['rev'], batch=bid)
cells = {(c['employee'], c['date']): c for c in j4.get('cells', [])}
check('Undo without reloading: the day is back, the hand-set day untouched', j4.get('ok') and cells.get(a, {}).get('status') == 'WFH' and cells.get(b, {}).get('status') == 'Business Trip', str(j4)[:300])
before_reset = PlanDraft_cells(draft())
st, j5 = ajax('ews_sp_chat_reset', rev=draft()['rev'] - 1)
check('Clear the conversation from an old page is refused, nothing cleared', st == 409 and j5.get('code') == 'stale' and len(draft()['batches']) == 1, (st, str(j5)[:200]))
st, j5 = ajax('ews_sp_chat_reset', rev=draft()['rev'])
check('Clear the conversation: the messages go, the days stay', j5.get('ok') and j5.get('code') == 'chat_cleared' and draft()['batches'] == [] and PlanDraft_cells(draft()) == before_reset
      and 'wfo-sp-me' not in j5.get('html', ''), str(j5)[:300])
check('...and it is in the Audit Log', q("SELECT COUNT(*) AS n FROM {p}ews_audit_log WHERE action='planner_gemini_chat_cleared'")[0]['n'] == '2')   # the reset at the start of this section, and this one
# "Plan again" while Gemini thinks: its answer was about the old draft and is not used.
gemini(edit_during=[key, a[0], a[1], '__replan__'])
before_replan = PlanDraft_cells(draft())
st, j7 = ajax('ews_sp_ask', rev=draft()['rev'], text='Both of them in the office')
dr7 = draft()
check('Plan again while Gemini thinks: the answer is not used on the new draft', st == 409 and j7.get('code') == 'stale' and dr7['rev'] == 1 and dr7['batches'] == []
      and PlanDraft_cells(dr7) == before_replan, (st, str(j7)[:200], dr7['rev']))
check('...and the Audit Log says so', q("SELECT COUNT(*) AS n FROM {p}ews_audit_log WHERE action='planner_gemini_ask' AND details LIKE '%%planned again meanwhile%%'")[0]['n'] == '1')
gemini()
st, j8 = ajax('ews_sp_ask', rev=draft()['rev'], text='Both of them in the office')
php("update_option('ews_feature_planner_gemini',0,false);")
st, j6 = ajax('ews_sp_ask', rev=draft()['rev'], text='x')
check('Gemini off: the JSON request is refused too', j6.get('code') == 'ai_key' and not j6.get('ok'), j6)
nb = len(draft()['batches'])
st, j9 = ajax('ews_sp_chat_reset', rev=draft()['rev'])
st2, j10 = ajax('ews_sp_undo', rev=draft()['rev'], batch=draft()['batches'][-1]['id'] if nb else 'x')
check('Gemini off: Clear the conversation and Undo are refused, nothing changed', j8.get('ok') and nb == 1 and j9.get('code') == 'ai_key' and j10.get('code') == 'ai_key'
      and len(draft()['batches']) == 1, (j8.get('code'), nb, j9.get('code'), j10.get('code')))

kept = rows()
st, qs, _ = sp('ews_sp_discard')
check('Discard: the draft is gone, nothing saved', qs.get('sp_msg') == 'discarded' and draft() is None and rows() == kept, (qs, rows()))
pg = adm.req('/app/?ews_view=attendance&week=' + SUN + '&lang=ar')[1]
check('the bar renders in Arabic too', 'data-sp-root' in pg)
php("update_option('ews_feature_schedule_planner',0,false);")
check('off again: nothing shows', 'data-sp-root' not in att() and 'wfo-sp-prefs' not in emp.req('/app/?ews_view=profile')[1])

php("update_option('ews_feature_office_minimum',0,false); delete_option('ews_office_minimum'); delete_option('ews_e2e_gemini'); delete_option('ews_e2e_gemini_sent');"
    "$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\"); $wpdb->query(\"DELETE FROM {$p}ews_departments WHERE code LIKE 'SPD%%'\"); $u=get_user_by('login','sp2user'); if($u){require_once ABSPATH.'wp-admin/includes/user.php'; wp_delete_user($u->ID);}")
print('%d/%d passed' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
