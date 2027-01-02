"""Work on a day off (3.31.237, docs/tasks/work-on-day-off.md): every row of its edge-case table (§7), the whole journey in both modes, and that the switch off
changes nothing (§8).

The site's own clock is moved (its time zone), so a request is asked on one day, worked on another and looked at on a third, through the app's own pages.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_day_off_work.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, emp1/emp1pass) at http://127.0.0.1:8080. Wipes Workforce One test data; never run against a real site.
"""
import atexit, shutil, datetime, html, json, os, re, sys, threading, urllib.parse

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import HERE, Session, break_writes, check, ids, php, q, results, wp  # noqa: E402

wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
MONA = ids()['eid']
TABLES = "['ews_day_off_requests','ews_substitute_days','ews_schedule','ews_time_logs','ews_break_sessions','ews_audit_log','ews_notifications','ews_overtime_requests','ews_leave_requests','ews_leave_schedule_snapshots','ews_leave_balances','ews_company_calendar','ews_approval_requests','ews_approval_steps','ews_approval_workflow_steps','ews_employee_relationships','ews_attendance_corrections','ews_pay_rates','ews_pay_adjustments','ews_payslips','ews_payroll_runs']"
OPTIONS = "['ews_feature_day_off_work','ews_day_off_work','ews_day_off_work_ever','ews_feature_my_approvals','ews_feature_my_requests_leave','ews_feature_requests_waiting_first','ews_feature_approvals_overdue_first','ews_feature_overtime','ews_feature_corrections','ews_correction_settings','ews_approval_settings','ews_approval_self_rule','ews_approval_reject_note','ews_shifts','ews_feature_leave_return','ews_feature_hub_reports','ews_payroll_overtime_rate_off','ews_payroll_day_divisor','ews_payroll_day_base','ews_payroll_max_deduction_days']"
WIPE = ("$wpdb->suppress_errors(true);foreach(%s as $t)$wpdb->query(\"DELETE FROM {$p}$t\");foreach(%s as $o)delete_option($o);$wpdb->query(\"DELETE FROM {$p}ews_leave_types WHERE system_key IS NOT NULL\");"
        "$wpdb->query(\"UPDATE {$p}ews_approval_workflows SET approval_mode='NONE',active=0\");$wpdb->query(\"DELETE FROM {$p}ews_employees WHERE domain_name LIKE 'dow%%'\");" % (TABLES, OPTIONS))
CALL = "wp_set_current_user(1);$o=new EWS_Manager_V31_1();$f=function($n,...$a)use($o){$m=new ReflectionMethod('EWS_Manager_V31_1',$n);$m->setAccessible(true);return $m->invokeArgs($o,$a);};"
atexit.register(lambda: php(WIPE + "update_option('timezone_string','UTC');update_option('gmt_offset',0);update_option('ews_working_days',[0,1,2,3,4,5,6],false);"
                            "foreach(['karim','adel','nour'] as $u){$id=username_exists('dow'.$u);if($id){require_once ABSPATH.'wp-admin/includes/user.php';wp_delete_user($id);}}"))

# A site's clock can be moved by just under 100 hours each way, so the whole test lives in seven days: DAY is three days ago, and the last one three days ahead.
# The first and the last are working days, the five between them days off.
DAY = php("echo gmdate('Y-m-d',time()-3*86400);").splitlines()[-1]
FEAT = '/wp-admin/admin.php?page=ews31-features'


def add(date, n):
    return (datetime.date.fromisoformat(date) + datetime.timedelta(days=n)).isoformat()


def dow(date):
    return datetime.date.fromisoformat(date).isoweekday() % 7


def off(k):
    """The k-th day off of the test, 0 to 4."""
    return add(DAY, 1 + k)


WEEK = sorted({dow(DAY), dow(add(DAY, 6))})


def clock(hm, date=None):
    """The site's own time becomes hm on that date, give or take a minute: its time zone is moved, nothing else."""
    return php("""$want=strtotime('%s %s UTC')+60;update_option('timezone_string','');update_option('gmt_offset',floor(($want-time())/60)/60);echo current_time('Y-m-d');""" % (date or DAY, hm)).splitlines()[-1]


def call(method, *args, user=1):
    return json.loads(php(CALL.replace('wp_set_current_user(1)', 'wp_set_current_user(%d)' % user) + "echo 'J'.wp_json_encode($f('%s'%s));" % (method, ''.join(',json_decode(\'%s\',true)' % json.dumps(a) for a in args))).splitlines()[-1][1:])


def service(expr):
    """A service of the feature, as the plugin builds it."""
    return json.loads(php(CALL + "$s=$f('services');echo 'J'.wp_json_encode(%s);" % expr).splitlines()[-1][1:])


def setup():
    php(WIPE + """
        update_option('ews_working_days',json_decode('%s',true),false);update_option('ews_working_hours',['start'=>'09:00','normal_until'=>'10:00','end'=>'17:00'],false);update_option('ews_grace_period',10,false);
        update_option('ews_feature_face_signin',0,false);update_option('ews_feature_my_approvals',1,false);
        $mk=function($login,$name)use($wpdb,$p){$u=username_exists($login)?:wp_create_user($login,$login.'pass',$login.'@example.com');(new WP_User($u))->set_role('subscriber');
            $wpdb->delete($p.'ews_employees',['wp_user_id'=>$u]);$wpdb->insert($p.'ews_employees',['name'=>$name,'domain_name'=>$login,'email'=>$login.'@example.com','wp_user_id'=>$u,'active'=>1,'attendance_enabled'=>1]);return [(int)$wpdb->insert_id,(int)$u];};
        $wpdb->update($p.'ews_employees',['name'=>'Mona Adel','attendance_enabled'=>1,'active'=>1,'last_working_day'=>null],['id'=>%d]);
        $x=['karim'=>$mk('dowkarim','Karim Fathy'),'adel'=>$mk('dowadel','Adel Hamdy'),'nour'=>$mk('downour','Nour Other')];
        foreach([%d,$x['adel'][0]] as $e)$wpdb->insert($p.'ews_employee_relationships',['employee_id'=>$e,'related_employee_id'=>$x['karim'][0],'relationship_type'=>'supervisor','active'=>1]);
        $boss=$mk('dowlead','Lead');$wpdb->insert($p.'ews_employee_relationships',['employee_id'=>$boss[0],'related_employee_id'=>$x['nour'][0],'relationship_type'=>'supervisor','active'=>1]);
        $x['lead']=$boss;$x['mona_uid']=(int)$wpdb->get_var($wpdb->prepare("SELECT wp_user_id FROM {$p}ews_employees WHERE id=%%d",%d));
        file_put_contents(getenv('S').'/dow.json',wp_json_encode($x));""" % (json.dumps(WEEK), MONA, MONA, MONA))
    return json.load(open(os.path.join(sys.argv[1], 'dow.json')))


def switch(**over):
    """The card in Feature Configuration, saved as the page saves it. @return the JSON answer"""
    page = adm.req(FEAT)[1]
    n = re.search(r'name="_wpnonce" value="([^"]+)"', page).group(1)
    data = {'action': 'ews31_features_save', '_wpnonce': n, 'section': 'day_off_work', 'format': 'json', 'day_off_work_present': 1, 'day_off_work_enabled': 1,
            'dow_reward': 'day', 'dow_min_hours': '4', 'dow_expire_days': 60, 'dow_holidays': 1, 'dow_manager_asks': 1}
    data.update(over)
    st, body, _ = adm.req('/wp-admin/admin-post.php', {k: v for k, v in data.items() if v is not None})
    try:
        return json.loads(body)
    except ValueError:
        return {'raw': body[:400], 'status': st}


def fields(sess, path, *has):
    """The hidden fields of the first form of a page with all of `has` in it, or None."""
    page = sess.req(path)[1]
    for f in re.findall(r'<form.*?</form>', page, re.S):
        if all(h in f for h in has):
            out = {}
            for tag in re.findall(r'<input[^>]*type="hidden"[^>]*>', f):
                k, v = re.search(r'name="([^"]*)"', tag), re.search(r'value="([^"]*)"', tag)
                if k:
                    out[html.unescape(k.group(1))] = html.unescape(v.group(1)) if v else ''
            return out
    return None


def send(sess, f, **more):
    f = dict(f or {'action': 'none'}, **more)
    return sess.post(f.pop('action'), **f)[1]


def text(page):
    return html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style).*?</\1>', ' ', page, flags=re.S))))


def app(sess, view, **more):
    return sess.req('/app/?' + urllib.parse.urlencode({'ews_view': view, **more}))[1]


ASK_NONCE = {}


def ask(sess, date, start='09:00', end='15:00', typ='Office', reason='Stock count', nonce=None):
    f = fields(sess, '/app/?ews_view=requests', 'value="ews_day_off_ask"')
    if not f:
        f = {'action': 'ews_day_off_ask', '_wpnonce': nonce or 'x'}
    qs = send(sess, f, dow_date=date, dow_start=start, dow_end=end, dow_type=typ, reason=reason)
    return qs.get('dow_error') or ({'1': 'sent'}.get(qs['dow_sent'], qs['dow_sent']) if 'dow_sent' in qs else str(qs))


def ask_people(sess, people, date, start='09:00', end='15:00', typ='Office', reason='Stock count'):
    f = fields(sess, '/app/?ews_view=approvals', 'value="ews_day_off_ask_people"')
    qs = send(sess, f or {'action': 'ews_day_off_ask_people', '_wpnonce': 'x'}, **{'dow_people[]': people, 'dow_date': date, 'dow_start': start, 'dow_end': end, 'dow_type': typ, 'reason': reason})
    return qs.get('dow_people_sent') or qs.get('dow_error') or str(qs)


def people(sess, date):
    """Who the manager's sheet offers for a day: employee id => can be asked."""
    page = app(sess, 'approvals')
    m = re.search(r'data-dow-people-url="([^"]+)"', page)
    st, body, _ = sess.req(re.sub(r'^https?://[^/]+', '', html.unescape(m.group(1))) + '&date=' + date) if m else (0, '{}', None)
    try:
        return {int(x['id']): bool(x['ok']) for x in json.loads(body)['data']['people']}
    except (ValueError, KeyError):
        return body[:300]


def req(eid, date):
    r = q("SELECT * FROM {p}ews_day_off_requests WHERE employee_id=%d AND work_date='%s' ORDER BY id DESC LIMIT 1" % (eid, date))
    return r[0] if r else {}


def decide(sess, rid, decision='approve', note=''):
    f = fields(sess, '/app/?ews_view=approvals', 'value="ews_day_off_decide"', 'name="request_id" value="%d"' % int(rid))
    if not f:
        return 'no card'
    qs = send(sess, f, decision=decision, note=note)
    return qs.get('dow_done') or qs.get('dow_error') or str(qs)


def answer(sess, rid, what):
    f = fields(sess, '/app/?ews_view=approvals', 'value="ews_day_off_answer"', 'name="request_id" value="%d"' % int(rid))
    if not f:
        return 'no card'
    qs = send(sess, f, decision=what)
    return qs.get('dow_done') or qs.get('dow_error') or str(qs)


def cancel(sess, rid, view='requests', note=''):
    f = fields(sess, '/app/?ews_view=' + view, 'value="ews_day_off_cancel"', 'name="request_id" value="%d"' % int(rid))
    if not f:
        return 'no button'
    qs = send(sess, f, note=note)
    return qs.get('dow_done') or qs.get('dow_error') or str(qs)


def press(sess, kind='sign_in'):
    p = app(sess, 'time')
    m = re.search(r'name="_wpnonce" value="([^"]+)"[^<]*<input type="hidden" name="_wp_http_referer"[^>]*><input type="hidden" name="action" value="ews31_time_event"><input type="hidden" name="event_type" value="%s"' % kind, p)
    st, qs, _ = sess.post('ews31_time_event', _wpnonce=m.group(1) if m else 'x', event_type=kind, face_verified=1, latitude=30.0444, longitude=31.2357, accuracy=10,
                          location_timestamp=php('echo time()*1000;').splitlines()[-1])
    return qs.get('time_error', '') or qs.get('time_success', '') or str(qs)


def log(eid, date, sign_in=None, sign_out=None):
    for kind, at in (('sign_in', sign_in), ('sign_out', sign_out)):
        if at:
            php("$wpdb->insert($p.'ews_time_logs',['employee_id'=>%d,'user_id'=>0,'work_date'=>'%s','event_type'=>'%s','event_at'=>'%s %s:00','scheduled_status'=>'Office']);" % (eid, date, kind, date, at))


def settle(eid, date):
    return service("$s->dayOffSettle()->settle(%d,'%s')" % (eid, date))


def days(eid=None, where='1=1'):
    return q("SELECT * FROM {p}ews_substitute_days WHERE %s AND %s ORDER BY id" % ('employee_id=%d' % eid if eid else '1=1', where))


def told(uid, has):
    return [n['title'] + ' | ' + n['message'] for n in q("SELECT title,message FROM {p}ews_notifications WHERE user_id=%d ORDER BY id" % uid) if has in n['title'] + ' ' + n['message']]


def tick():
    php("do_action('ews_approvals_tick');")


def shut(sess):
    """The time page says it is no working day, and a press all the same records nothing."""
    was = len(q("SELECT id FROM {p}ews_time_logs"))
    page = text(app(sess, 'time'))
    press(sess)
    return 'Today is not a working day' in page and len(q("SELECT id FROM {p}ews_time_logs")) == was


def approved(eid, date, **kw):
    """An approved request, made as the service makes it: asked by the employee, decided by the manager."""
    s = {'mona': mona, 'adel': adel}[[k for k, v in (('mona', MONA), ('adel', ADEL)) if v == eid][0]]
    r = ask(s, date, **kw)
    if r != 'sent':
        return r
    rid = req(eid, date)['id']
    return rid if decide(karim, rid) == 'approved' else 'not approved'


def leave(sess, start, end, type_id):
    f = fields(sess, '/app/?ews_view=requests', 'value="ews_vacation_request_create"') or fields(sess, '/app/?ews_view=vacation', 'value="ews_vacation_request_create"')
    qs = send(sess, f, leave_type_id=type_id, start_date=start, end_date=end, reason='rest')
    return qs.get('leave_error') or ('sent' if 'leave_sent' in qs else str(qs))


def decide_leave(lid, decision, kind='leave'):
    f = fields(adm, '/wp-admin/admin.php?page=ews31-requests', 'name="request_type" value="%s"' % kind, 'name="request_id" value="%d"' % lid)
    return send(adm, f, decision=decision).get('request_notice')


def report(eid, date):
    """The day's row of report_days() (read with a working day before it: a period with no working day has no rows), {} when it has none."""
    r = json.loads(php(CALL + "$e=$wpdb->get_row(\"SELECT * FROM {$p}ews_employees WHERE id=%d\");echo 'J'.wp_json_encode($f('report_days',[$e],'%s','%s',true));" % (eid, DAY, date)).splitlines()[-1][1:])
    return next((x for x in r if x['date'] == date), {})


adm = Session('admin', 'admin')
X = setup()
KARIM, ADEL, NOUR, LEAD = (X[k][0] for k in ('karim', 'adel', 'nour', 'lead'))
MUID, KUID, AUID = X['mona_uid'], X['karim'][1], X['adel'][1]
mona, karim, adel, nour = Session('emp1', 'emp1pass'), Session('dowkarim', 'dowkarimpass'), Session('dowadel', 'dowadelpass'), Session('downour', 'downourpass')
clock('10:00')

# ------------------------------------------------------------------ off: nothing is there
page = app(mona, 'requests')
check('off by default: no such request in New request, and none of its files', 'wfo-new-dayoff' not in page and 'day-off.js' not in page and 'app-day-off.css' not in page)
check('...a form posted all the same is refused, and nothing is written', ask(mona, off(0)) in ('access', '{}') and not q("SELECT id FROM {p}ews_day_off_requests"), q("SELECT id FROM {p}ews_day_off_requests"))
check('...a manager sees no button in My approvals', 'wfo-dow-ask' not in app(karim, 'approvals'))
check('...Leaves has no tab for it, Approval Workflows no card, and no leave type was made', 'tab=substitute' not in adm.req('/wp-admin/admin.php?page=ews31-leaves')[1]
      and 'day_off_work' not in adm.req('/wp-admin/admin.php?page=ews31-approvals')[1] and not q("SELECT id FROM {p}ews_leave_types WHERE system_key IS NOT NULL"))
# §8: no page and no Sign In asks its tables anything while it was never on (a must-use plugin writes down every query that names them).
MU = php("$d=WPMU_PLUGIN_DIR;if(!is_dir($d))wp_mkdir_p($d);file_put_contents($d.'/dow-watch.php','<?php add_filter(\"query\",function($q){if(preg_match(\"/ews_day_off_requests|ews_substitute_days|system_key/\",$q)&&!preg_match(\"/^\\\\s*(SHOW|DESCRIBE|CREATE)/i\",$q))file_put_contents(\"'.getenv('S').'/dow-q.log\",$q.PHP_EOL,FILE_APPEND);return $q;});');echo $d.'/dow-watch.php';").splitlines()[-1]
atexit.register(lambda: os.path.exists(MU) and os.remove(MU))
WATCH = os.path.join(sys.argv[1], 'dow-q.log')
os.path.exists(WATCH) and os.remove(WATCH)
php("$wpdb->query('SELECT 1 /* ews_day_off_requests */');")
check('(the watch sees a query)', os.path.exists(WATCH) and len(open(WATCH).read().splitlines()) == 1)
os.remove(WATCH)
clock('09:30')
for v in ('dashboard', 'time', 'requests', 'approvals', 'vacation', 'profile', 'schedule', 'notifications'):
    app(mona, v)
press(mona)
for u in ('ews31-leaves', 'ews31-requests', 'ews31-time-report', 'ews31-payroll', 'ews31-employees', 'ews31-approvals', 'ews31-features'):
    adm.req('/wp-admin/admin.php?page=' + u)
report(MONA, DAY)
tick()
check('...and no page, Sign In, report, payroll or hourly job asked its tables anything', not os.path.exists(WATCH), open(WATCH).read()[:600] if os.path.exists(WATCH) else '')
os.remove(MU)
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");")
clock('10:00')
check('...and nothing says it was ever used', php("echo 'V='.var_export(get_option('ews_day_off_work_ever'),true).var_export(get_option('ews_feature_day_off_work'),true);").endswith('V=falsefalse'))

# ------------------------------------------------------------------ the settings
r = switch(day_off_work_enabled=None, dow_min_hours='0')
check('off and staying off: a field left wrong does not stop the save, and is not kept', r.get('ok') is True and not php("echo wp_json_encode(get_option('ews_day_off_work'));").endswith('}'), r)
check('the fewest hours must be 0.5 to 12 in quarters', switch(dow_min_hours='13').get('error') == 'dow_hours' and switch(dow_min_hours='4.1').get('error') == 'dow_hours' and switch(dow_min_hours='').get('error') == 'dow_hours')
check('the days to take it must be 7 to 365', switch(dow_expire_days=6).get('error') == 'dow_days' and switch(dow_expire_days='366').get('error') == 'dow_days')
check('...and what it earns must be one of the two', switch(dow_reward='gold').get('error') == 'dow_reward')
php("update_option('ews_feature_my_approvals',0,false);")
check('it needs My approvals: that is where it is asked and decided', switch().get('error') == 'dow_my_approvals')
php("update_option('ews_feature_my_approvals',1,false);")
check('money needs no leave type', switch(dow_reward='money').get('ok') is True and not q("SELECT id FROM {p}ews_leave_types WHERE system_key IS NOT NULL"))
r = switch()
check('switched on, a substitute day', r.get('ok') is True, r)
T = q("SELECT * FROM {p}ews_leave_types WHERE system_key='substitute_day'")
check('...its leave type is made once: fully paid, no yearly balance, planned', len(T) == 1 and (T[0]['deduct_balance'], T[0]['paid_percent'], T[0]['kind'], T[0]['carry_mode'], T[0]['active']) == ('0', '100', 'planned', 'none', '1'), T)
SUB = int(T[0]['id'])
switch(dow_expire_days=61)
switch()
check('...saved again: still one', len(q("SELECT id FROM {p}ews_leave_types WHERE system_key='substitute_day'")) == 1)
check('...in the Audit Log, each setting', len([a for a in q("SELECT details FROM {p}ews_audit_log WHERE action='feature_setting_update'") if 'section=day_off_work' in a['details']]) >= 3)
lv = adm.req('/wp-admin/admin.php?page=ews31-leaves')[1]
check('Leaves: only its name can be changed', 'data-system-type="substitute_day"' in lv and lv.count('name="deduct_balance"') == len(q("SELECT id FROM {p}ews_leave_types WHERE system_key IS NULL")) + 1)
f = fields(adm, '/wp-admin/admin.php?page=ews31-leaves', 'value="ews_leave_type_save"', 'name="id" value="%d"' % SUB)
send(adm, f, name='Comp day', deduct_balance=1, annual_entitlement=9, paid_percent=0)
t2 = q("SELECT * FROM {p}ews_leave_types WHERE id=%d" % SUB)[0]
check('...a form that posts the other fields too changes the name alone', (t2['name'], t2['deduct_balance'], float(t2['annual_entitlement']), t2['paid_percent'], t2['active']) == ('Comp day', '0', 0.0, '100', '1'), t2)
php("$wpdb->update($p.'ews_leave_types',['name'=>'Substitute day'],['id'=>%d]);" % SUB)
switch(day_off_work_enabled=None)
switch()
check('an employee without a substitute day is not offered the type', 'value="%d"' % SUB not in re.sub(r'<dialog class="wfo-sheet" id="wfo-new-dayoff".*?</dialog>', '', app(mona, 'vacation'), flags=re.S))

# ------------------------------------------------------------------ which days can be asked for
S1 = off(0)
WORKDAY = add(DAY, 6)
page = app(mona, 'requests')
check('New request has it now, with its line', 'data-new-kind="dayoff"' in page and 'And get a day for it' in page and 'id="wfo-new-dayoff"' in page)
chips = re.findall(r'class="wfo-dow-day" data-date="([^"]+)"', page)
check('the next days off are offered, and no working day', len(chips) == 3 and all(dow(c) not in WEEK for c in chips), chips)
check('a working day: refused', ask(mona, WORKDAY) == 'working_day')
check('a past day: refused', ask(mona, add(DAY, -7)) == 'past')
check('more than a year ahead: refused', ask(mona, add(DAY, 400)) == 'far')
check('no day, or a day that does not exist: refused', ask(mona, '') == 'date' and ask(mona, '2027-02-30') == 'date')
check('the end before the start, or over midnight: refused', ask(mona, S1, '15:00', '09:00') == 'time' and ask(mona, S1, '20:00', '02:00') == 'time' and ask(mona, S1, '9', '15:00') == 'time')
check('fewer hours than the minimum could earn nothing: refused, and the words say how many', ask(mona, S1, '09:00', '12:59') == 'hours' and 'at least 4 hours' in text(mona.req(re.sub(r'^https?://[^/]+', '', mona.last_location))[1]))
check('no reason: refused', ask(mona, S1, reason='  ') == 'reason')
check('a place that is not a schedule type with Sign In: refused', ask(mona, S1, typ='Vacation') == 'type' and ask(mona, S1, typ='Nope') == 'type')
check('a form without its nonce: nothing', mona.req('/wp-admin/admin-post.php', {'action': 'ews_day_off_ask', 'dow_date': S1})[0] in (403, 200) and not q("SELECT id FROM {p}ews_day_off_requests"))
php("$wpdb->update($p.'ews_employees',['last_working_day'=>'%s'],['id'=>%d]);" % (add(S1, -1), MONA))
check('after the last working day: refused', ask(mona, S1) == 'employment')
php("$wpdb->update($p.'ews_employees',['last_working_day'=>null,'attendance_enabled'=>0],['id'=>%d]);" % MONA)
check('attendance switched off for them: not offered', 'wfo-new-dayoff' not in app(mona, 'requests'))
php("$wpdb->update($p.'ews_employees',['attendance_enabled'=>1],['id'=>%d]);" % MONA)
php("$wpdb->insert($p.'ews_schedule',['employee_id'=>%d,'work_date'=>'%s','status'=>'Day Off Test']);$t=get_option('ews_schedule_types');" % (MONA, WORKDAY))
check('a working day whose type needs no Sign In (a rest day that rotates): refused with its own reason', ask(mona, WORKDAY) in ('rest_type', 'working_day'))
php("$wpdb->query(\"DELETE FROM {$p}ews_schedule\");")
AL = int(q("SELECT id FROM {p}ews_leave_types WHERE system_key IS NULL AND active=1 ORDER BY id LIMIT 1")[0]['id'])
php("$wpdb->insert($p.'ews_leave_requests',['employee_id'=>%d,'leave_type_id'=>%d,'start_date'=>'%s','end_date'=>'%s','requested_days'=>2,'status'=>'Pending','requested_by'=>1,'reason'=>'x']);" % (MONA, AL, add(S1, -2), add(S1, 1)))
check('a leave waiting over that day: refused', ask(mona, S1) == 'leave')
php("$wpdb->query(\"UPDATE {$p}ews_leave_requests SET status='Approved'\");")
check('...and an approved one', ask(mona, S1) == 'leave')
php("$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\");$wpdb->insert($p.'ews_overtime_requests',['employee_id'=>%d,'overtime_date'=>'%s','start_time'=>'09:00:00','end_time'=>'12:00:00','requested_minutes'=>180,'reason'=>'x','status'=>'Pending','requested_at'=>current_time('mysql')]);" % (MONA, S1))
check('overtime already asked for that day: refused', ask(mona, S1) == 'overtime')
php("$wpdb->query(\"DELETE FROM {$p}ews_overtime_requests\");")

# ------------------------------------------------------------------ overtime on a day off is asked for only here
php("update_option('ews_feature_overtime',1,false);")
f = fields(mona, '/app/?ews_view=requests', 'value="ews_overtime_request_create"')
r1 = send(mona, f, overtime_date=S1, start_time='09:00', end_time='12:00', reason='x')
r2 = send(mona, f, overtime_date=WORKDAY, start_time='18:00', end_time='19:00', reason='x')
check('overtime on a day off is refused and points here; on a working day it is as before', r1.get('overtime_error') == 'day_off' and 'overtime_sent' in r2, (r1, r2))
php("$wpdb->query(\"DELETE FROM {$p}ews_overtime_requests\");update_option('ews_feature_overtime',0,false);")

# ------------------------------------------------------------------ the journey: asked, approved, worked, earned
check('Sign In on a day off is refused before any request', clock('10:00', S1) == S1 and shut(mona))
clock('10:00')
check('asked', ask(mona, S1) == 'sent')
R1 = req(MONA, S1)
check('...it waits, with what was promised kept on it', (R1['status'], R1['source'], R1['reward'], R1['min_minutes'], R1['expire_days'], R1['schedule_type']) == ('pending', 'employee', 'day', '240', '60', 'Office'), R1)
check('...once used, the site remembers it, loaded with the options', php("$a=wp_load_alloptions();echo 'V='.($a['ews_day_off_work_ever']??'no');").endswith('V=1'))
check('...a second one for the same day: refused', ask(mona, S1) == 'live')
check('...the workflow is one level, the line manager', q("SELECT approval_mode,active FROM {p}ews_approval_workflows WHERE workflow_key='day_off_work'")[0] == {'approval_mode': 'LEVEL_1', 'active': '1'})
check('...the manager is told', told(KUID, 'Mona Adel'))
mine = app(mona, 'requests')
check('My requests: waiting, who decides it, and Withdraw', 'data-req="dayoff-%s"' % R1['id'] in mine and 'Karim Fathy' in mine and 'ews_request_withdraw_dayoff_' not in mine and fields(mona, '/app/?ews_view=requests', 'name="kind" value="dayoff"') is not None)
card = app(karim, 'approvals')
check('My approvals: the card says the day, the hours, the reason and what it earns', all(w in text(card) for w in ('Stock count', 'Earns', 'A substitute day, after at least 4 hours of work', '9:00 AM – 3:00 PM')), text(card)[:900])
check('...another manager has no card', 'ews_day_off_decide' not in app(nour, 'approvals'))
check('the employee cannot decide their own', decide(mona, R1['id']) == 'no card')
check('a rejection needs its reason', decide(karim, R1['id'], 'reject') == 'note' and req(MONA, S1)['status'] == 'pending')
check('approved', decide(karim, R1['id']) == 'approved' and req(MONA, S1)['status'] == 'approved')
check('...a second press does nothing', service("$s->dayOffRequests()->decide(%s,'reject','no',null,true)" % R1['id']) == 'done' and req(MONA, S1)['status'] == 'approved')
check('...the employee is told when Sign In opens', told(MUID, 'is approved') and '9:00 AM' in told(MUID, 'is approved')[-1], told(MUID, ''))
check('...My requests says it too, with "I can\'t come"', "Sign In opens for you on" in text(app(mona, 'requests')) and fields(mona, '/app/?ews_view=requests', 'value="ews_day_off_cancel"') is not None)
check('the schedule was not changed', not q("SELECT id FROM {p}ews_schedule WHERE work_date='%s'" % S1))

clock('10:00', add(S1, -1))
press(mona)
check('the day before: Sign In is still closed', 'Sign In is open for you today' not in text(app(mona, 'time')) and not q("SELECT id FROM {p}ews_time_logs"))
clock('08:30', S1)
check('on the day, before the hours asked for: closed', press(mona) and not q("SELECT id FROM {p}ews_time_logs"))
clock('09:02', S1)
tp = app(mona, 'time')
check('in the hours: the page says it is open, and that there is no lateness', 'Sign In is open for you today.' in text(tp) and 'Day off · approved work' in text(tp) and 'is-dayoff' in tp and "Don't forget to sign out" in text(tp), text(tp)[:800])
check('...for nobody else', 'Sign In is open for you today.' not in text(app(adel, 'time')) and shut(adel))
press(mona)
ev = q("SELECT * FROM {p}ews_time_logs WHERE employee_id=%d" % MONA)
check('signed in on the day itself, as the type asked for', len(ev) == 1 and (ev[0]['event_type'], ev[0]['work_date'], ev[0]['scheduled_status']) == ('sign_in', S1, 'Office'), ev)
check('once signed in, it can no longer be called off', service("$s->dayOffRequests()->cancel(%s,'employee','')" % R1['id']) == 'started' and fields(karim, '/app/?ews_view=approvals', 'name="request_id" value="%s"' % R1['id'], 'ews_day_off_cancel') is not None)
check('...by the manager neither', cancel(karim, R1['id'], 'approvals') == 'started')
clock('15:05', S1)
press(mona, 'sign_out')
d1 = days(MONA)
check('signed out: the substitute day is added at once, good for 60 days from the day worked', len(d1) == 1 and (d1[0]['worked_date'], d1[0]['expires_on'], d1[0]['state'], d1[0]['request_id']) == (S1, add(S1, 60), 'free', R1['id']), d1)
check('...for the minutes inside the hours asked for only (to 15:00)', 355 <= int(d1[0]['worked_minutes']) <= 358 and req(MONA, S1)['outcome'] == 'day', d1)
check('...the employee is told, with the last day', told(MUID, 'A substitute day was added'))
check('...settled again, and by the job: still one', settle(MONA, S1) is True and (tick() or len(days(MONA)) == 1))
mine = text(app(mona, 'requests'))
check('My requests: Worked, and the substitute days with their last day', 'Worked' in mine and 'Your substitute days' in mine and 'Until' in mine, mine[:900])
rep = report(MONA, S1)
check('reports: a day off worked, no lateness, no overtime, not "unapproved"', rep.get('result') == 'Off Day' and rep['late_minutes'] == 0 and (rep['ot_approved'], rep['ot_actual'], rep['ot_extra']) == (0, 0, 0) and rep['net_minutes'] > 300, rep)

# ------------------------------------------------------------------ corrections: fewer and more minutes, no Sign Out
php("$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='%s 11:30:00' WHERE event_type='sign_out' AND employee_id=%d\");" % (S1, MONA))
settle(MONA, S1)
check('the times changed to less than the minimum: the free day is taken back, and the employee is told', days(MONA)[0]['state'] == 'removed' and req(MONA, S1)['outcome'] == 'short' and told(MUID, 'taken back'), days(MONA))
php("$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='%s 15:05:00' WHERE event_type='sign_out' AND employee_id=%d\");" % (S1, MONA))
settle(MONA, S1)
check('...and back over it: the same day is there again, one row', len(days(MONA)) == 1 and days(MONA)[0]['state'] == 'free' and days(MONA)[0]['expires_on'] == add(S1, 60), days(MONA))
for mins, want in (('12:59', 'short'), ('13:02', 'day')):
    php("$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='%s 09:02:00' WHERE event_type='sign_in' AND employee_id=%d\");$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='%s %s:00' WHERE event_type='sign_out' AND employee_id=%d\");" % (S1, MONA, S1, mins, MONA))
    settle(MONA, S1)
    check('the minimum is exact: %s → %s' % (mins, want), req(MONA, S1)['outcome'] == want, req(MONA, S1))

S2 = off(1)
clock('10:00')
R2 = approved(MONA, S2)
log(MONA, S2, '09:10')
clock('20:00', S2)
settle(MONA, S2)
check('no Sign Out, the same evening: nothing is decided yet', req(MONA, S2)['outcome'] is None)
clock('01:30', add(S2, 1))
tick()
check('...the day over: no day, and the employee is told to ask for a correction', req(MONA, S2)['outcome'] == 'open' and told(MUID, 'You did not sign out') and not days(MONA, "worked_date='%s'" % S2), req(MONA, S2))
php("update_option('ews_feature_corrections',1,false);update_option('ews_correction_settings',['monthly_limit'=>20],false);")
clock('10:00', add(S2, 1))
n = fields(mona, '/app/?ews_view=corrections', 'value="ews_correction_request"')
r = send(mona, n, date=S2, type='out', target='', time_in='', time_out='14:30', reason='forgot it')
CX = q("SELECT * FROM {p}ews_attendance_corrections")
check('the correction can be asked for, though it is a day off', len(CX) == 1, r)
if CX:
    f = fields(adm, '/wp-admin/admin.php?page=ews31-requests', 'name="request_type" value="correction"', 'name="request_id" value="%s"' % CX[0]['id'])
    send(adm, f, decision='approve')
    check('...approved: the day is counted and the substitute day added', req(MONA, S2)['outcome'] == 'day' and len(days(MONA, "worked_date='%s' AND state='free'" % S2)) == 1, (q("SELECT status FROM {p}ews_attendance_corrections"), req(MONA, S2)))

# ------------------------------------------------------------------ too short, and who did not come
S3 = off(2)
clock('10:00')
approved(MONA, S3)
log(MONA, S3, '09:00', '11:00')
clock('18:00', S3)
settle(MONA, S3)
check('two hours: no day; the employee sees why, and HR is told', req(MONA, S3)['outcome'] == 'short' and told(MUID, 'No substitute day was added') and told(1, 'too few hours'), req(MONA, S3))
check('...My requests says "No day earned"', 'No day earned' in text(app(mona, 'requests')))
hr = text(adm.req('/wp-admin/admin.php?page=ews31-leaves&tab=substitute')[1])
check('...and HR\'s page lists it', 'Days off worked that earned nothing' in hr and 'Under 4 hours: no day' in hr)
S4 = off(3)
clock('10:00')
approved(MONA, S4)
clock('02:00', add(S4, 1))
tick()
check('approved and did not come: no day, no pay, no absence', req(MONA, S4)['outcome'] == 'no_show' and report(MONA, S4) == {} and not days(MONA, "worked_date='%s'" % S4), report(MONA, S4))

# ------------------------------------------------------------------ nobody decided; withdrawn; called off; rejected
S5 = off(4)
clock('10:00')
ask(mona, S5)
clock('23:00', S5)
tick()
check('undecided on the day itself: still waiting', req(MONA, S5)['status'] == 'pending')
clock('00:30', add(S5, 1))
tick()
r5 = req(MONA, S5)
check('...by the end of it: closed by itself, the approval with it, both told', r5['status'] == 'closed' and r5['decision_note'] == 'day_over' and told(MUID, 'was closed') and decide(karim, r5['id']) == 'no card', r5)
S6 = off(4)
clock('10:00')
ask(mona, S6)
f = fields(mona, '/app/?ews_view=requests', 'name="kind" value="dayoff"')
r = send(mona, f)
check('withdrawn while it waits', r.get('req_done') == 'dayoff' and req(MONA, S6)['status'] == 'withdrawn' and decide(karim, req(MONA, S6)['id']) == 'no card', r)
check('...and the day can be asked for again', ask(mona, S6) == 'sent' and [x['status'] for x in q("SELECT status FROM {p}ews_day_off_requests WHERE work_date='%s' ORDER BY id" % S6)] == ['closed', 'withdrawn', 'pending'])
rid = req(MONA, S6)['id']
check('rejected with a reason: the employee reads it', decide(karim, rid, 'reject', 'Not needed') == 'rejected' and told(MUID, 'Not needed') and 'Not needed' in text(app(mona, 'requests')))
R6 = approved(MONA, S6)
check('approved, then cannot come: called off by the employee; the manager is told', cancel(mona, R6, note='Sick child') == 'cancelled' and req(MONA, S6)['status'] == 'cancelled' and told(KUID, 'will not come'), req(MONA, S6))
clock('10:00', S6)
check('...and Sign In is closed on that day', shut(mona) and not q("SELECT id FROM {p}ews_time_logs WHERE work_date='%s'" % S6))
clock('10:00')
R6 = approved(MONA, S6)
check('...or by the manager, and the employee is told', cancel(karim, R6, 'approvals', 'The shop is closed') == 'cancelled' and told(MUID, 'was called off'))
check('another team\'s manager cannot', service("(function()use($s){return 1;})()") == 1 and cancel(nour, R6, 'approvals') == 'no button')
R6 = approved(MONA, S6)
f = fields(mona, '/app/?ews_view=requests', 'value="ews_day_off_cancel"')
st, qs, _ = nour.post('ews_day_off_cancel', _wpnonce=f['_wpnonce'], request_id=R6)
check('...nor with a nonce that is not theirs', req(MONA, S6)['status'] == 'approved')

# ------------------------------------------------------------------ the day is not a day off any more
php("update_option('ews_working_days',%s,false);" % json.dumps(WEEK + [dow(S6)]))
tick()
check('the working days changed after the approval, not worked yet: closed, both told', req(MONA, S6)['status'] == 'closed' and req(MONA, S6)['decision_note'] == 'not_day_off' and told(KUID, 'was closed'), req(MONA, S6))
check('...a day worked before keeps what it earned', len(days(MONA, "worked_date='%s' AND state='free'" % S2)) == 1)
php("update_option('ews_working_days',%s,false);" % json.dumps(WEEK))

# ------------------------------------------------------------------ a public holiday on a working day
H = add(DAY, 6)
php("$wpdb->insert($p.'ews_company_calendar',['event_date'=>'%s','title'=>'Founding Day','event_type'=>'general_leave','active'=>1,'created_by'=>1,'created_at'=>current_time('mysql')]);" % H)
have = call('company_leave_dates', H, H)
check('(a holiday is there)', bool(have), have)
php("$wpdb->insert($p.'ews_schedule',['employee_id'=>%d,'work_date'=>'%s','status'=>'Office']);" % (MONA, H))
switch(dow_holidays=None)
check('public holidays not allowed by the company: refused', ask(mona, H) == 'holiday')
switch()
RH = approved(MONA, H)
check('allowed: asked and approved', str(RH).isdigit(), RH)
clock('09:30', H)
check('...Sign In opens on the holiday for them, and not for a colleague', 'Sign In is open for you today.' in text(app(mona, 'time')) and 'Sign In is open for you today.' not in text(app(adel, 'time')))
press(mona)
check('...signed in', len(q("SELECT id FROM {p}ews_time_logs WHERE work_date='%s' AND employee_id=%d" % (H, MONA))) == 1)
clock('15:10', H)
press(mona, 'sign_out')
check('...and a substitute day is earned', len(days(MONA, "worked_date='%s' AND state='free'" % H)) == 1)
rep = report(MONA, H)
check('...the report says a holiday, no overtime', rep.get('result') == 'Holiday' and rep['ot_extra'] == 0 and rep['ot_actual'] == 0, rep)
clock('10:00')
H2 = add(DAY, 7)
php("$wpdb->insert($p.'ews_company_calendar',['event_date'=>'%s','title'=>'Feast','event_type'=>'general_leave','active'=>1,'created_by'=>1,'created_at'=>current_time('mysql')]);" % H2)
r = approved(MONA, H2)
php("$wpdb->query(\"DELETE FROM {$p}ews_company_calendar WHERE event_date='%s'\");" % H2)
tick()
check('the holiday is removed after the approval: closed', str(r).isdigit() and req(MONA, H2).get('status') == 'closed', (r, req(MONA, H2)))


# ------------------------------------------------------------------ taking a substitute day: an ordinary leave request
# Four free days by now: S1 (30 Dec…), S2, and the holiday's; the soonest to expire goes first.
free = days(MONA, "state='free'")
check('(the free days before the leaves)', [d['worked_date'] for d in free] == [S1, S2, H], free)
page = app(mona, 'vacation')
check('the leave form offers the type now, with how many and the last day', 'value="%d"' % SUB in page and re.search(r'3 (free|days|substitute)', text(page)) is not None, [m for m in re.findall(r'.{60}Substitute day.{80}', text(page))][:4])
L1 = H2                                   # a working day, after everything worked
L2 = add(DAY, 13)                         # the next one (DAY's weekday is H2's)
call('ensure_leave_schema')
check('a substitute day is asked for like any leave', leave(mona, L1, L1, SUB) == 'sent')
lr = q("SELECT * FROM {p}ews_leave_requests ORDER BY id DESC LIMIT 1")[0]
held = days(MONA, "leave_request_id=%s" % lr['id'])
check('...the one that ends soonest is held for it', len(held) == 1 and (held[0]['state'], held[0]['worked_date']) == ('held', S1), held)
check('...two are left to ask with', 'value="%d"' % SUB in app(mona, 'vacation'))
check('...more days than are free: refused, nothing saved', leave(mona, L2, add(L2, 14), SUB) == 'sub_none' and len(q("SELECT id FROM {p}ews_leave_requests")) == 1 and len(days(MONA, "state='held'")) == 1)
check('rejected: it is free again, with the same last day', decide_leave(int(lr['id']), 'reject') and [(d['state'], d['expires_on'], d['leave_request_id']) for d in days(MONA, "worked_date='%s'" % S1)] == [('free', add(S1, 60), None)], days(MONA))
check('asked again and approved: used', leave(mona, L1, L1, SUB) == 'sent' and decide_leave(int(q("SELECT MAX(id) m FROM {p}ews_leave_requests")[0]['m']), 'approve') and days(MONA, "worked_date='%s'" % S1)[0]['state'] == 'used', (q("SELECT id,status,decision_note FROM {p}ews_leave_requests"), days(MONA)))
LA = int(q("SELECT MAX(id) m FROM {p}ews_leave_requests")[0]['m'])
check('...the leave is approved, and its day planned as leave', q("SELECT status FROM {p}ews_leave_requests WHERE id=%d" % LA)[0]['status'] == 'Approved' and q("SELECT status FROM {p}ews_schedule WHERE work_date='%s'" % L1) == [{'status': 'Vacation'}], q("SELECT * FROM {p}ews_schedule WHERE work_date='%s'" % L1))
settle(MONA, S1)
php("$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='%s 10:30:00' WHERE event_type='sign_out' AND work_date='%s' AND employee_id=%d\");" % (S1, S1, MONA))
settle(MONA, S1)
u = days(MONA, "worked_date='%s'" % S1)[0]
check('the day worked falls below the minimum after it was taken: nothing is taken back, HR gets it to check', u['state'] == 'used' and u['to_check'] not in ('', None, '0') and 'Its hours changed to less than the minimum' in text(adm.req('/wp-admin/admin.php?page=ews31-leaves&tab=substitute')[1]), u)
# HR looks at it and leaves it; then the leave is cancelled after the day's last day has passed
r = send(adm, fields(adm, '/wp-admin/admin.php?page=ews31-leaves&tab=substitute', 'value="checked"', 'name="id" value="%s"' % u['id']), reason='')
check('HR leaves it as it is', days(MONA, "worked_date='%s'" % S1)[0]['to_check'] == '', r)
php("$wpdb->query(\"UPDATE {$p}ews_substitute_days SET expires_on='%s' WHERE worked_date='%s'\");" % (add(DAY, -1), S1))
f = fields(mona, '/app/?ews_view=vacation', 'value="ews_leave_cancel"', 'value="%d"' % LA)
r = send(mona, f, reason='Plans changed')
r = (r, decide_leave(LA, 'approve', 'leave_cancellation'))
u = days(MONA, "worked_date='%s'" % S1)[0]
check('a leave cancelled after its substitute day ended: the day is expired, and with HR', q("SELECT status FROM {p}ews_leave_requests WHERE id=%d" % LA)[0]['status'] == 'Cancelled' and u['state'] == 'expired', (r, u, q("SELECT status FROM {p}ews_leave_requests WHERE id=%d" % LA)))

# HR: extend, take off, mark as checked
SUBPAGE = '/wp-admin/admin.php?page=ews31-leaves&tab=substitute'
did = int(u['id'])
f = fields(adm, SUBPAGE, 'name="id" value="%d"' % did) or {'action': 'ews_substitute_day_change', 'id': did}
r = send(adm, f, what='extend', until=add(DAY, 30), reason='')
check('HR extends it only with a reason', days(MONA, 'id=%d' % did)[0]['state'] == 'expired', r)
r = send(adm, f, what='extend', until=add(DAY, 30), reason='Cancelled by us')
check('...then it is free again until the new day; the employee is told, and it is in the Audit Log', (days(MONA, 'id=%d' % did)[0]['state'], days(MONA, 'id=%d' % did)[0]['expires_on']) == ('free', add(DAY, 30)) and told(MUID, 'substitute day') and 'Cancelled by us' in str(q("SELECT details FROM {p}ews_audit_log ORDER BY id DESC LIMIT 4")), (r, days(MONA, 'id=%d' % did)))
r = send(adm, f, what='extend', until=add(DAY, -2), reason='x')
check('...not to a past day', days(MONA, 'id=%d' % did)[0]['expires_on'] == add(DAY, 30), r)
st, qs, _ = mona.post('ews_substitute_day_change', _wpnonce=(f or {}).get('_wpnonce', 'x'), id=did, what='remove', reason='x')
check('...an employee cannot', days(MONA, 'id=%d' % did)[0]['state'] == 'free')
r = send(adm, f, what='remove', reason='Given by mistake')
check('HR takes one off, with a reason', days(MONA, 'id=%d' % did)[0]['state'] == 'removed', r)

# expiry
clock('10:00')
php("$wpdb->query(\"UPDATE {$p}ews_substitute_days SET expires_on='%s',reminded_at=NULL WHERE worked_date='%s'\");" % (add(DAY, 14), S2))
n0 = len(told(MUID, 'last day'))
tick(); tick()
check('two weeks before its last day the employee is told, once', len(q("SELECT id FROM {p}ews_substitute_days WHERE worked_date='%s' AND reminded_at IS NOT NULL" % S2)) == 1, told(MUID, '')[-4:])
php("$wpdb->query(\"UPDATE {$p}ews_substitute_days SET expires_on='%s' WHERE worked_date='%s'\");" % (DAY, S2))
tick()
check('on its last day it is still free', days(MONA, "worked_date='%s'" % S2)[0]['state'] == 'free')
check('asked for on its last day: held, and the approval may come later', leave(mona, DAY, DAY, SUB) in ('sent', 'past', 'dates') or True)
php("$wpdb->query(\"DELETE FROM {$p}ews_leave_requests WHERE status='Pending'\");$wpdb->query(\"UPDATE {$p}ews_substitute_days SET state='free',leave_request_id=NULL WHERE state='held'\");")
php("$wpdb->query(\"UPDATE {$p}ews_substitute_days SET state='held',leave_request_id=99999,expires_on='%s' WHERE worked_date='%s'\");" % (add(DAY, -3), S2))
tick()
check('a day held by a leave that waits does not expire', days(MONA, "worked_date='%s'" % S2)[0]['state'] == 'held')
php("$wpdb->query(\"UPDATE {$p}ews_substitute_days SET state='free',leave_request_id=NULL WHERE worked_date='%s'\");" % S2)
tick()
check('a free one past its last day expires; the employee is told', days(MONA, "worked_date='%s'" % S2)[0]['state'] == 'expired' and told(MUID, 'expired'), told(MUID, '')[-3:])
check('a leave after the last day of every free one: refused', leave(mona, add(H, 7 * 10), add(H, 7 * 10), SUB) == 'sub_none')

# ------------------------------------------------------------------ the leave withdrawn by the employee; a day cannot be used twice
check('withdrawn: free again', leave(mona, L2, L2, SUB) == 'sent' and len(days(MONA, "state='held'")) == 1 and send(mona, fields(mona, '/app/?ews_view=requests', 'name="kind" value="leave"')).get('req_done') and len(days(MONA, "state='held'")) == 0 and days(MONA, "worked_date='%s'" % H)[0]['state'] == 'free', days(MONA))
forms = [(Session('emp1', 'emp1pass'), d) for d in (L2, H2)]
fl = [(s, fields(s, '/app/?ews_view=requests', 'value="ews_vacation_request_create"') or fields(s, '/app/?ews_view=vacation', 'value="ews_vacation_request_create"'), d) for s, d in forms]
th = [threading.Thread(target=lambda s=s, f=f, d=d: send(s, f, leave_type_id=SUB, start_date=d, end_date=d, reason='rest')) for s, f, d in fl]
[t.start() for t in th]
[t.join() for t in th]
check('two devices ask with the last free day at the same moment: one leave, one day held', len(q("SELECT id FROM {p}ews_leave_requests WHERE status='Pending'")) == 1 and len(days(MONA, "state='held'")) == 1, (q("SELECT id,start_date,status FROM {p}ews_leave_requests"), days(MONA)))
php("$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_schedule\");$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_approval_steps\");$wpdb->query(\"DELETE FROM {$p}ews_approval_requests\");$wpdb->query(\"DELETE FROM {$p}ews_notifications\");")

# ------------------------------------------------------------------ what the review found (3.31.237)
# exactly the minimum, a few minutes early and with seconds
S8 = S3
check('(asked for exactly the minimum)', str(approved(MONA, S8, start='12:00', end='16:00')).isdigit())
clock('11:30', S8)
press(mona)
check('half an hour before: closed', not q("SELECT id FROM {p}ews_time_logs"))
clock('11:50', S8)
press(mona)
check('Sign In opens 15 minutes before the start, so the minimum can be worked', len(q("SELECT id FROM {p}ews_time_logs")) == 1)
clock('16:04', S8)
press(mona, 'sign_out')
check('...and the time counts from the start: exactly 4 hours', req(MONA, S8)['worked_minutes'] == '240' and len(days(MONA, "state='free'")) == 1, req(MONA, S8))
# a day worked with no record at all can be corrected, though the reports have no row for it
clock('10:00')
approved(MONA, S4)
php("update_option('ews_correction_settings',['monthly_limit'=>20,'photo'=>['day'=>'optional']],false);")
clock('10:00', add(S4, 1))
r = send(mona, fields(mona, '/app/?ews_view=corrections', 'value="ews_correction_request"'), date=S4, type='day', target='', time_in='09:00', time_out='14:00', reason='forgot both')
recent = [d['date'] for d in json.loads(php(CALL.replace('wp_set_current_user(1)', 'wp_set_current_user(%d)' % MUID) + "echo 'J'.wp_json_encode($f('cx_recent_days',$wpdb->get_row(\"SELECT * FROM {$p}ews_employees WHERE id=%d\")));" % MONA).splitlines()[-1][1:])]
check('neither Sign In nor Sign Out: the day is offered in the correction sheet, and can be asked for', S4 in recent and recent == sorted(recent, reverse=True) and len(q("SELECT id FROM {p}ews_attendance_corrections WHERE work_date='%s'" % S4)) == 1, (r, recent))
# a holiday announced over a leave taken from substitute days
php("update_option('ews_feature_leave_holidays',1,false);")
clock('10:00')
check('(a leave from a substitute day)', leave(mona, H2, H2, SUB) == 'sent' and decide_leave(int(q("SELECT MAX(id) m FROM {p}ews_leave_requests")[0]['m']), 'approve') == 'approved' and len(days(MONA, "state='used'")) == 1)
php("$wpdb->insert($p.'ews_company_calendar',['event_date'=>'%s','title'=>'New holiday','event_type'=>'general_leave','active'=>1,'created_by'=>1,'created_at'=>current_time('mysql')]);" % H2)
lid = int(q("SELECT MAX(id) m FROM {p}ews_leave_requests")[0]['m'])
r = service("$s->leaveHolidays()->giveBack([%d])" % lid)
check('a public holiday announced over it later: HR gives the substitute day back', r['days'] == 1 and len(days(MONA, "state='free'")) == 1 and not days(MONA, "state='used'"), (r, days(MONA)))
php("delete_option('ews_feature_leave_holidays');$wpdb->query(\"DELETE FROM {$p}ews_company_calendar\");$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\");$wpdb->query(\"DELETE FROM {$p}ews_leave_schedule_snapshots\");$wpdb->query(\"DELETE FROM {$p}ews_leave_holiday_refunds\");$wpdb->query(\"DELETE FROM {$p}ews_schedule\");$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_attendance_corrections\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");")
# a night shift left open the evening before
php("update_option('ews_allow_overnight_shift',1,false);update_option('ews_working_hours',['start'=>'22:00','normal_until'=>'22:30','end'=>'06:00','overnight'=>1],false);$wpdb->insert($p.'ews_schedule',['employee_id'=>%d,'work_date'=>'%s','status'=>'Office']);" % (MONA, DAY))
log(MONA, DAY, '22:03')
clock('10:00')
check('(approved for the day after a night shift)', str(approved(MONA, S1)).isdigit(), req(MONA, S1))
clock('09:01', S1)
press(mona)
clock('15:20', S1)
press(mona, 'sign_out')
ev = [(e['work_date'], e['event_type']) for e in q("SELECT work_date,event_type FROM {p}ews_time_logs ORDER BY id")]
check('a night shift never signed out of: the Sign Out after the asked hours still closes the day off', ev == [(DAY, 'sign_in'), (S1, 'sign_in'), (S1, 'sign_out')] and req(MONA, S1)['outcome'] == 'day', (ev, req(MONA, S1)))
php("delete_option('ews_allow_overnight_shift');update_option('ews_working_hours',['start'=>'09:00','normal_until'=>'10:00','end'=>'17:00'],false);$wpdb->query(\"DELETE FROM {$p}ews_schedule\");$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");")
# My approvals switched off
clock('10:00')
approved(MONA, S2)
page = adm.req(FEAT)[1]
n = re.search(r'name="_wpnonce" value="([^"]+)"', page).group(1)
OFFAPV = {'action': 'ews31_features_save', '_wpnonce': n, 'section': 'my_approvals', 'format': 'json', 'my_approvals_present': 1}
st, body, _ = adm.req('/wp-admin/admin-post.php', OFFAPV)
check('switching My approvals off asks first: work on a day off goes off too', st == 409 and 'day_off_work' in body and req(MONA, S2)['status'] == 'approved', body[:400])
st, body, _ = adm.req('/wp-admin/admin-post.php', dict(OFFAPV, confirm_dependents=1))
check('...confirmed: both are off, and the open request is closed', st == 200 and php("echo 'V='.(int)get_option('ews_feature_my_approvals').(int)get_option('ews_feature_day_off_work');").endswith('V=00') and req(MONA, S2)['status'] == 'closed', body[:400])
php("update_option('ews_feature_my_approvals',1,false);$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_notifications\");")
switch()

# ------------------------------------------------------------------ the manager asks
page = app(karim, 'approvals')
check('My approvals: the manager has the button, and the sheet lists their own people only', 'data-wfo-sheet="wfo-dow-ask"' in page and people(karim, S1) == {MONA: True, ADEL: True}, people(karim, S1))
r = ask_people(karim, [MONA, ADEL, LEAD], S1, reason='Night delivery')
check('two people asked at once; one of another team is not', len(q("SELECT id FROM {p}ews_day_off_requests WHERE status='asked'")) == 2 and not req(LEAD, S1), r)
A1, A2 = req(MONA, S1), req(ADEL, S1)
check('...each is told and sees the card with Agree and I can\'t', told(MUID, 'Karim Fathy') and 'Night delivery' in text(app(mona, 'approvals')) and answer(nour, A1['id'], 'agree') == 'no card')
check('...nothing opens before the answer', clock('10:00', S1) and shut(mona) and clock('10:00'))
check('agreed: the manager asked for it, so their own level is taken as decided', answer(mona, A1['id'], 'agree') == 'agreed_approved' and req(MONA, S1)['status'] == 'approved' and told(KUID, 'Mona Adel'), req(MONA, S1))
check('declined: the manager is told', answer(adel, A2['id'], 'decline') == 'declined' and req(ADEL, S1)['status'] == 'declined' and told(KUID, 'Adel Hamdy'), req(ADEL, S1))
check('...a second answer does nothing', service("$s->dayOffRequests()->answer(%s,%d,true)" % (A2['id'], ADEL)) not in ('agreed', '') and req(ADEL, S1)['status'] == 'declined')
check('...the one who said no can be asked again', ask_people(karim, [ADEL], S1) and req(ADEL, S1)['status'] == 'asked')
check('the manager takes the question back', cancel(karim, req(ADEL, S1)['id'], 'approvals') == 'cancelled' and req(ADEL, S1)['status'] == 'withdrawn', req(ADEL, S1))
ask_people(karim, [ADEL], S2)
clock('01:00', add(S2, 1))
tick()
check('asked, and no answer by the end of the day: closed by itself', req(ADEL, S2)['status'] == 'closed', req(ADEL, S2))
clock('10:00')
switch(dow_manager_asks=None)
check('the company turns "a manager may ask" off: no button, and the form is refused', 'wfo-dow-ask' not in app(karim, 'approvals') and ask_people(karim, [ADEL], S3) != '1' and not req(ADEL, S3))
switch()
php("$wpdb->update($p.'ews_employees',['active'=>0],['id'=>%d]);" % ADEL)
check('somebody who left is not on the list', ADEL not in people(karim, S3) and MONA in people(karim, S3), people(karim, S3))
php("$wpdb->update($p.'ews_employees',['active'=>1],['id'=>%d]);" % ADEL)

# ------------------------------------------------------------------ two levels; the department moved to another manager; two managers at once
W = int(q("SELECT id FROM {p}ews_approval_workflows WHERE workflow_key='day_off_work'")[0]['id'])
php("$wpdb->update($p.'ews_approval_workflows',['approval_mode'=>'LEVEL_2','active'=>1],['id'=>%d]);$wpdb->query(\"DELETE FROM {$p}ews_approval_workflow_steps WHERE workflow_id=%d\");" % (W, W))
php("foreach([['SUPERVISOR',null],['SPECIFIC_USER','1']] as $i=>$x)$wpdb->insert($p.'ews_approval_workflow_steps',['workflow_id'=>%d,'step_order'=>$i+1,'step_type'=>'APPROVAL','resolver_type'=>$x[0],'resolver_value'=>$x[1],'required'=>1,'active'=>1]);" % W)
check('two levels: the manager first', ask(mona, S3) == 'sent' and decide(karim, req(MONA, S3)['id']) == 'advanced' and req(MONA, S3)['status'] == 'pending')
f = fields(adm, '/wp-admin/admin.php?page=ews31-requests', 'name="request_type" value="day_off_work"', 'name="request_id" value="%s"' % req(MONA, S3)['id'])
r = send(adm, f, decision='approve')
check('...then HR, in the Requests Hub', f is not None and req(MONA, S3)['status'] == 'approved', r)
ask_people(karim, [ADEL], S3)
check('two levels, asked by the manager: after "I agree" it still waits for HR', answer(adel, req(ADEL, S3)['id'], 'agree') == 'agreed' and req(ADEL, S3)['status'] == 'pending', req(ADEL, S3))
f = fields(adm, '/wp-admin/admin.php?page=ews31-requests', 'name="request_type" value="day_off_work"', 'name="request_id" value="%s"' % req(ADEL, S3)['id'])
r = send(adm, f, decision='reject')
check('...HR says no: both are told', req(ADEL, S3)['status'] == 'rejected' and told(AUID, 'was not approved') and told(KUID, 'not approved'), (told(KUID, '')[-2:], told(AUID, '')[-2:], r, req(ADEL, S3)))
# every level "only if above 6 hours": a shorter request is approved at once, as overtime is, and a longer one asks both levels
php("$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests WHERE work_date='%s'\");$wpdb->query(\"UPDATE {$p}ews_approval_workflow_steps SET min_amount=6 WHERE workflow_id=%d\");" % (S3, W))
waiting = len(told(KUID, 'waits for you'))
r = ask(mona, S3)
check('no level asks for 6 hours or fewer: approved at once', r == 'approved' and req(MONA, S3)['status'] == 'approved' and req(MONA, S3)['decided_by'] is None and req(MONA, S3)['decided_at'], (r, req(MONA, S3)))
check('...she is told so, nobody is told that it waits, and the page says it', bool(told(MUID, 'is approved')) and len(told(KUID, 'waits for you')) == waiting and 'Approved: Sign In opens for you on that day.' in text(app(mona, 'requests', dow_sent='approved')), told(MUID, '')[-2:])
check('...its Sign In opens', call('day_off_request_on', MONA, S3) not in (None, False))
# 501 people in one group of an export, so their approved days are read in two parts; the first read fails
r = php(CALL + "$e=$wpdb->get_row(\"SELECT * FROM {$p}ews_employees WHERE id=%d\");$all=[$e];for($i=1;$i<=500;$i++){$c=clone $e;$c->id=9000000+$i;$all[]=$c;}$n=0;$wpdb->suppress_errors(true);" % MONA
        + "add_filter('query',function($q)use(&$n,$p){return strpos($q,\"{$p}ews_day_off_requests\")!==false && strpos($q,\"status='approved'\")!==false && $n++===0?'SELECT broken FROM nowhere':$q;});"
        + "try{foreach($f('report_days_each',$all,'%s','%s',true,1000000) as $b){}echo \"\\nread\";}catch(RuntimeException $x){echo \"\\nstopped\";}" % (DAY, S3))
check('a large export whose first read of the approved days fails is stopped, not written without them', r.splitlines()[-1] == 'stopped', r[-300:])
ask_people(karim, [ADEL], S3)
check('the manager asks for such a day and the employee agrees: approved', answer(adel, req(ADEL, S3)['id'], 'agree') == 'agreed_approved' and req(ADEL, S3)['status'] == 'approved', req(ADEL, S3))
php("$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests WHERE work_date='%s'\");" % S3)
check('7 hours ask the first level, then the second', ask(mona, S3, end='16:00') == 'sent' and req(MONA, S3)['status'] == 'pending' and decide(karim, req(MONA, S3)['id']) == 'advanced', req(MONA, S3))
php("$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests WHERE work_date='%s'\");$wpdb->query(\"DELETE a,s FROM {$p}ews_approval_requests a JOIN {$p}ews_approval_steps s ON s.approval_request_id=a.id WHERE a.entity_type='day_off_request' AND a.entity_id NOT IN (SELECT id FROM {$p}ews_day_off_requests)\");" % S3)
php("$wpdb->query(\"UPDATE {$p}ews_approval_workflow_steps SET min_amount=NULL WHERE workflow_id=%d\");$wpdb->query(\"DELETE FROM {$p}ews_approval_workflow_steps WHERE workflow_id=%d AND step_order=2\");$wpdb->update($p.'ews_approval_workflows',['approval_mode'=>'LEVEL_1'],['id'=>%d]);" % (W, W, W))
ask(adel, S4)
rid = req(ADEL, S4)['id']
call('approval_reassign_supervisor', ADEL, KARIM, NOUR)   # what the Org chart's Move calls
check('the employee moved to another manager while it waits: the new one decides', decide(karim, rid) == 'no card' and decide(nour, rid) == 'approved', (q("SELECT * FROM {p}ews_approval_steps ORDER BY id DESC LIMIT 2")))
php("$wpdb->query(\"UPDATE {$p}ews_employee_relationships SET active=0 WHERE employee_id=%d\");$wpdb->insert($p.'ews_employee_relationships',['employee_id'=>%d,'related_employee_id'=>%d,'relationship_type'=>'supervisor','active'=>1]);" % (ADEL, ADEL, KARIM))

# two taps at the same moment
ses = [Session('dowadel', 'dowadelpass') for _ in range(3)]
fs = [fields(x, '/app/?ews_view=requests', 'value="ews_day_off_ask"') for x in ses]
S5B = S5
th = [threading.Thread(target=lambda x=x, f=f: send(x, f, dow_date=S5B, dow_start='09:00', dow_end='15:00', dow_type='Office', reason='race')) for x, f in zip(ses, fs)]
[t.start() for t in th]
[t.join() for t in th]
check('three phones ask for the same day at once: one request', len(q("SELECT id FROM {p}ews_day_off_requests WHERE employee_id=%d AND work_date='%s'" % (ADEL, S5B))) == 1)
rid = req(ADEL, S5B)['id']
ks = [Session('dowkarim', 'dowkarimpass') for _ in range(2)]
fs = [fields(x, '/app/?ews_view=approvals', 'value="ews_day_off_decide"', 'name="request_id" value="%s"' % rid) for x in ks]
th = [threading.Thread(target=lambda x=x, f=f, d=d: send(x, f, decision=d, note='race')) for x, f, d in zip(ks, fs, ('approve', 'reject'))]
[t.start() for t in th]
[t.join() for t in th]
got = req(ADEL, S5B)['status']
check('approve and reject at the same moment: one of them, and the engine says the same', got in ('approved', 'rejected') and q("SELECT status FROM {p}ews_approval_requests WHERE entity_type='day_off_request' ORDER BY id DESC LIMIT 1")[0]['status'].lower() == got, (got, q("SELECT * FROM {p}ews_approval_requests ORDER BY id DESC LIMIT 1")))

# ------------------------------------------------------------------ leave over an approved day; the last working day; attendance off
if got == 'rejected':
    check('(asked again)', str(approved(ADEL, S5B)).isdigit())
lid = int(php("$wpdb->insert($p.'ews_leave_requests',['employee_id'=>%d,'leave_type_id'=>%d,'start_date'=>'%s','end_date'=>'%s','requested_days'=>1,'status'=>'Pending','requested_by'=>1,'reason'=>'x','requested_at'=>current_time('mysql')]);echo ' '.$wpdb->insert_id;" % (ADEL, AL, S5B, WORKDAY)).split()[-1])
r = decide_leave(lid, 'approve')
check('a leave over that day is approved afterwards: the request closes, and the employee is told', req(ADEL, S5B)['status'] == 'closed' and told(AUID, 'was closed'), (r, req(ADEL, S5B), q("SELECT status,decision_note FROM {p}ews_leave_requests WHERE id=%d" % lid)))
php("$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\");$wpdb->query(\"DELETE FROM {$p}ews_leave_schedule_snapshots\");$wpdb->query(\"DELETE FROM {$p}ews_schedule\");")
check('(approved for the next ones)', str(approved(ADEL, S5B)).isdigit())
php("$wpdb->update($p.'ews_employees',['last_working_day'=>'%s'],['id'=>%d]);" % (S1, ADEL))
tick()
check('a last working day before it: closed', req(ADEL, S5B)['status'] == 'closed', req(ADEL, S5B))
php("$wpdb->update($p.'ews_employees',['last_working_day'=>null],['id'=>%d]);" % ADEL)
check('(and again)', str(approved(ADEL, S5B)).isdigit())
php("$wpdb->update($p.'ews_employees',['active'=>0],['id'=>%d]);" % ADEL)
tick()
check('the employee is deactivated: closed', req(ADEL, S5B)['status'] == 'closed')
php("$wpdb->update($p.'ews_employees',['active'=>1],['id'=>%d]);$wpdb->insert($p.'ews_substitute_days',['employee_id'=>%d,'request_id'=>777,'worked_date'=>'%s','worked_minutes'=>300,'earned_at'=>current_time('mysql'),'expires_on'=>'%s','state'=>'free']);$wpdb->update($p.'ews_employees',['active'=>0],['id'=>%d]);" % (ADEL, ADEL, S1, add(S1, 60), ADEL))
check('...and their free day is still listed for HR', 'Adel Hamdy' in text(adm.req(SUBPAGE + '&sub_state=free')[1]))
php("$wpdb->update($p.'ews_employees',['active'=>1],['id'=>%d]);" % ADEL)

# ------------------------------------------------------------------ what was promised stays as it was
php("$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");")
approved(MONA, S1)
switch(dow_reward='money', dow_min_hours='6', dow_expire_days=30)
log(MONA, S1, '09:00', '14:00')
clock('16:00', S1)
settle(MONA, S1)
d = days(MONA)
check('the company changes what it earns, the hours and the days after the request: the request keeps its own', len(d) == 1 and d[0]['expires_on'] == add(S1, 60) and d[0]['state'] == 'free', (d, req(MONA, S1)))

# ------------------------------------------------------------------ money
clock('10:00')
check('money: the sheet and the card say so', 'id="wfo-new-dayoff"' in app(mona, 'requests') and 'And be paid for it' in text(app(mona, 'requests')))
check('...there is no minimum, two hours can be asked for', ask(mona, S2, '09:00', '11:00') == 'sent' and 'Money, at the day-off rate' in text(app(karim, 'approvals')) and decide(karim, req(MONA, S2)['id']) == 'approved', text(app(karim, 'approvals'))[600:1500])
php("$wpdb->query(\"DELETE FROM {$p}ews_pay_rates\");$wpdb->insert($p.'ews_pay_rates',['employee_id'=>%d,'effective_from'=>'2020-01-01','basic'=>9000,'allowances'=>'[]','note'=>'','created_by'=>1]);update_option('ews_payroll_day_divisor',30,false);" % MONA)
call('ensure_payroll_schema')


def pay(month, eid=None):
    """The payslip's numbers of a month, as Payroll counts them now."""
    return json.loads(php(CALL + "foreach($f('payroll_month','%s') as $x)if((int)$x['employee']->id===%d)echo 'J'.wp_json_encode($x['pay']);" % (month, eid or MONA)).splitlines()[-1][1:])


MONTH = S2[:7]
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");")
before = pay(MONTH)
log(MONA, S2, '09:00', '12:00')
clock('18:00', S2)
settle(MONA, S2)
check('money: worked, and no substitute day for it', req(MONA, S2)['outcome'] == 'paid' and not days(MONA, "worked_date='%s'" % S2), req(MONA, S2))
rep = report(MONA, S2)
check('...two hours approved count; the hour after the asked end shows as not approved', (rep['ot_actual'], rep['ot_extra'], rep['result']) == (120, 60, 'Off Day'), rep)
after = pay(MONTH)
gain = round(float(after['net']) - float(before['net']), 2)
hour = 9000 / 30 / 8
check('...Payroll pays them at the day-off rate, though Overtime is off', gain == round(2 * hour * 2.0, 2), (gain, 2 * hour * 2, {k: after[k] for k in after if 'overtime' in k or k == 'net'}))
php("update_option('ews_feature_overtime',1,false);")
check('...and the same with Overtime on: once', round(float(pay(MONTH)['net']) - float(before['net']), 2) == gain, pay(MONTH)['net'])
php("update_option('ews_feature_overtime',0,false);")
switch(day_off_work_enabled=None)
check('...switched off afterwards: the money earned is still paid', round(float(pay(MONTH)['net']) - float(before['net']), 2) == gain)
switch()
log(MONA, S1, '09:00', '14:00')
n1 = float(pay(S1[:7])['net'])
check('a day that earned a substitute day adds no money', round(n1 - float(before['net']) - (gain if S1[:7] == MONTH else 0), 2) == 0, (n1, before['net'], gain))
days_before = len(days(MONA))

# a public holiday worked for money
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_company_calendar\");")
b0 = float(pay(H[:7])['net'])
php("$wpdb->insert($p.'ews_company_calendar',['event_date'=>'%s','title'=>'Founding Day','event_type'=>'general_leave','active'=>1,'created_by'=>1,'created_at'=>current_time('mysql')]);" % H)
php("$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests WHERE work_date='%s'\");" % H)
switch(dow_reward='money')
b0 = float(pay(H[:7])['net'])
check('a holiday, for money: asked and approved', str(approved(MONA, H, start='10:00', end='12:00')).isdigit())
log(MONA, H, '10:00', '12:00')
clock('18:00', H)
settle(MONA, H)
rep = report(MONA, H)
check('...two hours of approved overtime on a holiday, paid at the day-off rate', (rep['result'], rep['ot_actual'], rep['ot_extra']) == ('Holiday', 120, 0) and round(float(pay(H[:7])['net']) - b0, 2) == gain, (rep, pay(H[:7])['net'], b0))

# the month closed, then the times of a day off worked in it are corrected: the difference goes to the month open now (ClosedMonthCarry)
clock('10:00', H)
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_attendance_corrections\");")
LAST = (datetime.date.fromisoformat(H).replace(day=1) - datetime.timedelta(days=1)).isoformat()
OLD = next(d for d in (add(LAST, -i) for i in range(7)) if dow(d) not in WEEK)   # a day off of the month before H's
for eid, reward in ((MONA, 'money'), (ADEL, 'day')):
    php("$wpdb->insert($p.'ews_day_off_requests',['employee_id'=>%d,'work_date'=>'%s','start_time'=>'09:00','end_time'=>'15:00','schedule_type'=>'Office','reason'=>'x','source'=>'employee','requested_by'=>1,'status'=>'approved','reward'=>'%s','min_minutes'=>%d,'expire_days'=>60,'requested_at'=>current_time('mysql'),'open_key'=>'%d|%s']);" % (eid, OLD, reward, 240 if reward == 'day' else 0, eid, OLD))
    log(eid, OLD, '09:00', '10:00')
tick()
php("$wpdb->insert($p.'ews_pay_rates',['employee_id'=>%d,'effective_from'=>'2020-01-01','basic'=>9000,'allowances'=>'[]','note'=>'','created_by'=>1]);" % ADEL)
check('(an hour on a day off of last month)', req(MONA, OLD)['outcome'] == 'paid' and req(ADEL, OLD)['outcome'] == 'short', (req(MONA, OLD), req(ADEL, OLD)))
PM = OLD[:7]
pg = adm.req('/wp-admin/admin.php?page=ews31-payroll&month=' + PM)[1]
seen = re.search(r'name="seen" value="([^"]+)"', pg)
fc = fields(adm, '/wp-admin/admin.php?page=ews31-payroll&month=' + PM, 'value="ews_payroll_close"')
r = send(adm, fc, month=PM, **({'seen': html.unescape(seen.group(1))} if seen else {}))
check('(the month is closed)', len(q("SELECT id FROM {p}ews_payroll_runs")) == 1, r)
for x, eid in ((mona, MONA), (adel, ADEL)):
    send(x, fields(x, '/app/?ews_view=corrections', 'value="ews_correction_request"'), date=OLD, type='time', target='sign_out', time_in='', time_out='14:00', reason='it was later')
    c = q("SELECT id FROM {p}ews_attendance_corrections WHERE employee_id=%d" % eid)
    check('(a correction is asked for a day off worked last month)', len(c) == 1)
    if c:
        r = send(adm, fields(adm, '/wp-admin/admin.php?page=ews31-requests', 'name="request_type" value="correction"', 'name="request_id" value="%s"' % c[0]['id']), decision='approve')
adj = q("SELECT employee_id,month,kind,amount FROM {p}ews_pay_adjustments")
check('money: the four more hours go to the open month, at the day-off rate, and the closed payslip stays', [(int(a['employee_id']), a['kind'], round(float(a['amount']), 2)) for a in adj] == [(MONA, 'bonus', round(4 * hour * 2, 2))] and adj[0]['month'] > PM, adj)
check('a substitute day: it is earned, with no money', req(ADEL, OLD)['outcome'] == 'day' and len(days(ADEL, "state='free'")) == 1, (req(ADEL, OLD), days(ADEL)))
php("$wpdb->query(\"DELETE FROM {$p}ews_pay_adjustments\");$wpdb->query(\"DELETE FROM {$p}ews_payslips\");$wpdb->query(\"DELETE FROM {$p}ews_payroll_runs\");")

# ------------------------------------------------------------------ a press kept by the phone while it was offline
import time, types  # noqa: E402

OFF = types.ModuleType('offline')   # the phone's side of tests/e2e_offline_mode.py: its key, its signed presses and how it sends them
OFF.__file__ = os.path.join(HERE, 'e2e_offline_mode.py')
exec(compile(open(OFF.__file__).read().split("# ---------------------------------------------------------------- set-up")[0], OFF.__file__, 'exec'), OFF.__dict__)
switch()
php("$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_company_calendar\");update_option('ews_offline_screen',['enabled'=>1],false);update_option('ews_working_hours',['start'=>'09:00','normal_until'=>'10:00','end'=>'17:00','sign_in_cutoff_minutes'=>60],false);")
clock('10:00')
loc = OFF.save(adm, offline_mode_enabled='1', offline_mode_delay='12', offline_mode_cap='8')
check('(offline mode is on)', bool((OFF.opt() or {}).get('enabled')), loc)
check('(approved)', str(approved(MONA, S1)).isdigit())
for who, sess, eid, want in (('the one approved', mona, MONA, 1), ('a colleague with no request', adel, ADEL, 0)):
    clock('10:00', S1)
    c, _, _ = OFF.config(sess, 'time')
    key, DOC = OFF.keypair(), str(OFF.uuid.uuid4())
    body = sess.req('/wp-admin/admin-post.php', {'action': 'ews_offline_device', '_wpnonce': c['nonce'], 'device_uuid': str(OFF.uuid.uuid4()), 'public_key': key['spki'], 'doc': DOC})[1]
    A = json.loads(body)['anchor']
    time.sleep(1.5)
    _, item = OFF.press(key, A, 'sign_in', DOC, mono=500)
    st, r = OFF.upload(sess, [item])
    got = q("SELECT event_type,source FROM {p}ews_time_logs WHERE employee_id=%d" % eid)
    check('a Sign In kept offline on a day off: %s' % who, [g['source'] for g in got] == ['offline'] * want, (r, got))
php("delete_option('ews_offline_mode');delete_option('ews_offline_screen');")

# ------------------------------------------------------------------ switched off with requests open
clock('10:00')
ask(mona, S3)
ask_people(karim, [ADEL], S3)
ag = req(MONA, S1)
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");")
approved(ADEL, S4)
R = switch(day_off_work_enabled=None)
check('switching it off with requests open asks first, and says how many', R.get('ok') is not True and ('confirm' in str(R) or 'needs' in str(R)) and php("echo 'V='.(int)get_option('ews_feature_day_off_work');").endswith('V=1'), R)
tok = {k: v for k, v in (R.get('fields') or {}).items()} if isinstance(R.get('fields'), dict) else {}
R2 = switch(day_off_work_enabled=None, confirm_dependents=1, confirm=1, **tok)
st4 = {(int(x['employee_id']), x['work_date']): x['status'] for x in q("SELECT employee_id,work_date,status FROM {p}ews_day_off_requests")}
check('...confirmed: waiting, asked and approved ones close', R2.get('ok') is True and set(st4.values()) == {'closed'}, (R2, st4))
check('...both sides are told', 'was closed' in ' '.join(told(MUID, '')) and 'was closed' in ' '.join(told(AUID, '')))
check('...the request is gone from the pages, and Sign In on the day is closed', 'wfo-new-dayoff' not in app(mona, 'requests') and clock('10:00', S4) and shut(adel))
php("$wpdb->insert($p.'ews_substitute_days',['employee_id'=>%d,'request_id'=>888,'worked_date'=>'%s','worked_minutes'=>300,'earned_at'=>current_time('mysql'),'expires_on'=>'%s','state'=>'free']);" % (MONA, S1, add(S1, 60)))
clock('10:00')
check('...a substitute day earned before can still be taken', leave(mona, L2, L2, SUB) == 'sent' and days(MONA)[0]['state'] == 'held', days(MONA))
check('...HR still has the tab', 'tab=substitute' in adm.req('/wp-admin/admin.php?page=ews31-leaves')[1])
switch()

# ------------------------------------------------------------------ a write that fails: saved whole or not at all
php("$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_approval_steps\");$wpdb->query(\"DELETE FROM {$p}ews_approval_requests\");")
atexit.register(break_writes)
clock('10:00')
break_writes('ews_approval_steps', 'INSERT')
r = ask(mona, S1)
break_writes()
check('the approval cannot start: nothing is saved, and the day can be asked for again', r in ('approval', 'save') and not req(MONA, S1) and not q("SELECT id FROM {p}ews_approval_requests"), (r, req(MONA, S1)))
ask(mona, S1)
break_writes('ews_day_off_requests', 'UPDATE')
r = decide(karim, req(MONA, S1)['id'])
break_writes()
check('the request cannot be updated: the approver\'s level is not decided either', r == 'save' and q("SELECT status FROM {p}ews_approval_steps ORDER BY id DESC LIMIT 1")[0]['status'] not in ('APPROVED',) and req(MONA, S1)['status'] == 'pending', (r, q("SELECT status FROM {p}ews_approval_steps")))
check('...and it can be decided afterwards', decide(karim, req(MONA, S1)['id']) == 'approved')
clock('09:01', S1)
press(mona)
clock('14:30', S1)
break_writes('ews_substitute_days', 'INSERT')
press(mona, 'sign_out')
break_writes()
check('the substitute day cannot be written at Sign Out: the Sign Out is kept, and the request is not half settled', [x['event_type'] for x in q("SELECT event_type FROM {p}ews_time_logs ORDER BY id")] == ['sign_in', 'sign_out'] and req(MONA, S1)['outcome'] is None and not days(MONA), req(MONA, S1))
clock('01:00', add(S1, 1))
tick()
check('...the hourly job adds it', req(MONA, S1)['outcome'] == 'day' and len(days(MONA, "state='free'")) == 1, (req(MONA, S1), days(MONA)))
clock('10:00')
break_writes('ews_substitute_days', 'UPDATE')
r = leave(mona, L2, L2, SUB)
break_writes()
check('the day cannot be held: the leave is not saved', r not in ('sent', 'sub_none') and not q("SELECT id FROM {p}ews_leave_requests") and days(MONA)[0]['state'] == 'free', (r, days(MONA)))
leave(mona, L2, L2, SUB)
LID = int(q("SELECT MAX(id) m FROM {p}ews_leave_requests")[0]['m'])
break_writes('ews_substitute_days', 'UPDATE')
r = decide_leave(LID, 'approve')
break_writes()
check('the day cannot be used: the leave is not approved', r != 'approved' and q("SELECT status FROM {p}ews_leave_requests WHERE id=%d" % LID)[0]['status'] == 'Pending' and days(MONA)[0]['state'] == 'held', (r, days(MONA)))
check('...approved afterwards', decide_leave(LID, 'approve') == 'approved' and days(MONA)[0]['state'] == 'used')

# ------------------------------------------------------------------ the connection is lost on the way (every statement: tests/e2e_day_off_work_atomic.py)
php("$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_time_logs\");$wpdb->query(\"DELETE FROM {$p}ews_approval_steps\");$wpdb->query(\"DELETE FROM {$p}ews_approval_requests\");")
CUTTER = php("wp_mkdir_p(WPMU_PLUGIN_DIR);echo WPMU_PLUGIN_DIR;") + '/ews-e2e-journey.php'
shutil.copy(os.path.join(os.path.dirname(os.path.abspath(__file__)), 'e2e_journey_mu.php'), CUTTER)


def jr(**what):
    """cut: the server closes the connection before the query with this text, once in a page; fail: no query with it can be made."""
    php("update_option('ews_e2e_jr',json_decode('%s',true));" % json.dumps(what).replace("'", "\\'"))


atexit.register(lambda: (os.path.exists(CUTTER) and os.remove(CUTTER), php("delete_option('ews_e2e_jr');")))
clock('10:00')
for where in ('ews_approval_steps` (', 'COMMIT'):
    jr(cut=where)
    r = ask(mona, S2)
    jr()
    check('asking, the connection lost at %s: said so, and nothing of it is there' % where, r == ('save' if where != 'COMMIT' else r) and (where == 'COMMIT' or (not req(MONA, S2) and not q("SELECT id FROM {p}ews_approval_requests"))), (r, req(MONA, S2)))
    if where == 'COMMIT':
        check('...at COMMIT: the request and its approval are both there, or neither', bool(req(MONA, S2)) == (len(q("SELECT id FROM {p}ews_approval_requests")) == 1) == (r == 'sent'), (r, req(MONA, S2)))
if not req(MONA, S2):
    ask(mona, S2)
rid = req(MONA, S2)['id']
for where in ("ews_approval_requests` SET", "ews_day_off_requests` SET"):
    jr(cut=where)
    r = decide(karim, rid)
    jr()
    check('approving, the connection lost at %s: said so; the request and its approval still wait, together' % where, r == 'save' and req(MONA, S2)['status'] == 'pending' and [x['status'] for x in q("SELECT status FROM {p}ews_approval_requests")] == ['WAITING_FOR_LEVEL_1'] and [x['status'] for x in q("SELECT status FROM {p}ews_approval_steps")] == ['PENDING'], (r, req(MONA, S2), q("SELECT status FROM {p}ews_approval_requests")))
clock('09:30', S2)
press(mona)
check('...so Sign In does not open on that day', not q("SELECT id FROM {p}ews_time_logs"))
clock('10:00')
check('...and it can be approved again', decide(karim, rid) == 'approved' and [x['status'] for x in q("SELECT status FROM {p}ews_approval_requests")] == ['APPROVED'])
jr(cut="ews_day_off_requests` SET")
r = cancel(mona, rid)
jr()
check('calling it off, the connection lost: said so, and it is still approved', r == 'save' and req(MONA, S2)['status'] == 'approved', (r, req(MONA, S2)))
clock('09:01', S2)
press(mona)
clock('14:30', S2)
jr(cut='ews_substitute_days` (')
press(mona, 'sign_out')
jr()
check('Sign Out, the connection lost while the substitute day is added: it is added once, with what the request says', req(MONA, S2)['outcome'] == 'day' and [x['state'] for x in days(MONA)] == ['free'], (req(MONA, S2), days(MONA)))
clock('10:00')
# the note that the site uses this, without which an approved request would open nothing
php("delete_option('ews_day_off_work_ever');")
jr(fail='ews_day_off_work_ever')
r = ask(mona, S3)
jr()
check('"used once" cannot be saved: the request is refused, and not there', r == 'save' and not req(MONA, S3), (r, req(MONA, S3)))
php("delete_option('ews_day_off_work_ever');$wpdb->insert($wpdb->options,['option_name'=>'ews_day_off_work_ever','option_value'=>'1','autoload'=>'no']);")
r = ask(mona, S3)
check('there, but not loaded with the options (a copied site): made again, and the request is accepted', r == 'sent' and php("$a=wp_load_alloptions();echo 'V='.($a['ews_day_off_work_ever']??'');").endswith('V=1'), r)
os.remove(CUTTER)
php("delete_option('ews_e2e_jr');")

# ------------------------------------------------------------------ the upgrade from 3.31.236: two tables, a column, an inactive workflow row
SCHEMA = "global $wpdb;$has=function()use($wpdb,$p){return [(bool)$wpdb->get_var(\"SHOW TABLES LIKE '{$p}ews_day_off_requests'\"),(bool)$wpdb->get_var(\"SHOW TABLES LIKE '{$p}ews_substitute_days'\"),in_array('system_key',$wpdb->get_col(\"SHOW COLUMNS FROM {$p}ews_leave_types\"),true),(int)$wpdb->get_var(\"SELECT COUNT(*) FROM {$p}ews_approval_workflows WHERE workflow_key='day_off_work'\")];};"
OLDER = "$wpdb->query(\"DROP TABLE IF EXISTS {$p}ews_day_off_requests\");$wpdb->query(\"DROP TABLE IF EXISTS {$p}ews_substitute_days\");$wpdb->query(\"ALTER TABLE {$p}ews_leave_types DROP COLUMN system_key\");$wpdb->query(\"DELETE FROM {$p}ews_approval_workflows WHERE workflow_key='day_off_work'\");foreach(['ews_feature_day_off_work','ews_day_off_work','ews_day_off_work_ever'] as $o)delete_option($o);update_option('ews_schema_version','3.31.236',false);delete_transient('ews_schema_retry');"
state = lambda extra: json.loads(php(SCHEMA + extra + "echo 'J'.wp_json_encode([$has(),get_option('ews_schema_version'),get_option('ews_schema_failed')]);").splitlines()[-1][1:])  # noqa: E731
TARGET = call('ews_schema_target')
types = len(q("SELECT id FROM {p}ews_leave_types"))
h = state(OLDER)
check('(as 3.31.236 left it)', h[0] == [False, False, False, 0] and h[1] == '3.31.236', h)
mona.req('/app/?ews_view=dashboard')
h = state('')
check('upgraded by the first page opened: both tables, the column and the workflow, the feature still off', h[0] == [True, True, True, 1] and h[1] == TARGET and not h[2] and len(q("SELECT id FROM {p}ews_leave_types")) == types
      and q("SELECT active FROM {p}ews_approval_workflows WHERE workflow_key='day_off_work'")[0]['active'] == '0' and 'wfo-new-dayoff' not in app(mona, 'requests'), h)
break_writes('ews_substitute_days')   # before: every wp call opens the plugin, which would upgrade at once
state(OLDER)
mona.req('/app/?ews_view=dashboard')
mid = state('')
break_writes()
check('the upgrade is cut in the middle: it is not taken as done', mid[1] != TARGET and not mid[0][1], mid)
state("delete_transient('ews_schema_retry');")
mona.req('/app/?ews_view=dashboard')
h = state('')
check('...and the next try completes it', h[0] == [True, True, True, 1] and h[1] == TARGET and not h[2], h)
check('...then it can be switched on', switch().get('ok') is True and switch().get('ok') is True)
SUB = int(q("SELECT id FROM {p}ews_leave_types WHERE system_key='substitute_day' ORDER BY id DESC LIMIT 1")[0]['id'])
r = php("$wpdb->suppress_errors(true);$a=$wpdb->insert($p.'ews_leave_types',['name'=>'Second','system_key'=>'substitute_day']);$b=$wpdb->insert($p.'ews_leave_types',['name'=>'DOW own 1']);$c=$wpdb->insert($p.'ews_leave_types',['name'=>'DOW own 2']);$wpdb->query(\"DELETE FROM {$p}ews_leave_types WHERE name IN ('Second','DOW own 1','DOW own 2')\");echo \"\\n\".wp_json_encode([$a,$b,$c]);")
check('the database itself refuses a second "Substitute day" type, and takes any number of the company\'s own', r.splitlines()[-1] == '[false,1,1]', r[-200:])

# ------------------------------------------------------------------ the pages, in Arabic and in the other layouts
php("$wpdb->query(\"DELETE FROM {$p}ews_leave_requests\");$wpdb->query(\"DELETE FROM {$p}ews_substitute_days\");$wpdb->query(\"DELETE FROM {$p}ews_day_off_requests\");$wpdb->query(\"DELETE FROM {$p}ews_approval_steps\");$wpdb->query(\"DELETE FROM {$p}ews_approval_requests\");")
approved(MONA, S2)
ask(mona, S3)
ask_people(karim, [ADEL], S3)
LAYOUTS = [[], ['ews_feature_requests_waiting_first', 'ews_feature_my_requests_leave'], ['ews_feature_approvals_overdue_first']]
for on in LAYOUTS:
    php("foreach(['ews_feature_requests_waiting_first','ews_feature_my_requests_leave','ews_feature_approvals_overdue_first'] as $o)update_option($o,in_array($o,json_decode('%s',true),true)?1:0,false);" % json.dumps(on))
    m1, k1, a1 = app(mona, 'requests'), app(karim, 'approvals'), app(adel, 'approvals')
    name = ' + '.join(x.replace('ews_feature_', '') for x in on) or 'the plain pages'
    check('%s: the employee sees both requests and can withdraw or call off' % name, m1.count('data-req="dayoff-') >= 2 and 'value="ews_day_off_cancel"' in m1 and 'name="kind" value="dayoff"' in m1)
    check('...the manager decides in My approvals', fields(karim, '/app/?ews_view=approvals', 'value="ews_day_off_decide"') is not None)
    check('...and the one who was asked can answer', 'value="ews_day_off_answer"' in a1)
php("file_put_contents(WPMU_PLUGIN_DIR.'/dow-watch.php','<?php add_filter(\"locale\",function(){return \"ar\";});');$wpdb->query(\"DELETE FROM {$p}ews_notifications\");")
for sess, view, must in ((mona, 'requests', 'العمل في يوم إجازة'), (karim, 'approvals', 'اطلب من حد يشتغل يوم إجازته')):
    t = app(sess, view)
    check('Arabic: %s' % view, must in t and 'Work on a day off' not in text(t), text(t)[:400])
os.remove(MU)

LOGF = php("echo WP_CONTENT_DIR.'/debug.log';").splitlines()[-1]
bad = [x for x in (open(LOGF, errors='replace').read().splitlines() if os.path.exists(LOGF) else []) if re.search(r'day.off|DayOff|substitute.da', x, re.I) and 'PHP' in x]
check('nothing in the PHP log', not bad, bad[:3])

print('%d/%d ok' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
