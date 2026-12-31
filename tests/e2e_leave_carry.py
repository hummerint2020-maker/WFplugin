"""Days carried into the next leave year follow the year they came from (3.31.234, docs/tasks/leave-carry.md; #124, and R47 of #129).

A type that carries what is left at year end: days asked, refused, withdrawn, cancelled or recorded in the old year move the carried days of the next one, by no
more than those days and never past the type's limit; days that a leave of the next year already uses are not taken twice; HR's page keeps the year's own days and
the carried ones apart, asks when one is missing, and lists the balances that do not match. A type that carries nothing works as before.

"The old year" is the next calendar year (its days can always be asked for), or this one on HR's page, so the suite does not depend on the day it runs.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_leave_carry.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, mgr1/mgr1pass, emp1/emp1pass) at http://127.0.0.1:8080.
Wipes Workforce One test data; never run against a real site.
"""
import json, os, re, sys, threading, time

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import Session, check, d, ids, php, q, results, today, wp, HERE  # noqa: E402

PAGE = '/wp-admin/admin.php?page=ews31-leaves'
NOW = today.year
OLD, NEW = NOW + 1, NOW + 2

wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
EID = ids()['eid']


def seed(mode='all', limit=0):
    php("""
        foreach(['ews_leave_requests','ews_leave_balances','ews_leave_schedule_snapshots','ews_leave_changes','ews_approval_requests','ews_approval_steps','ews_audit_log','ews_schedule'] as $t) $wpdb->query("DELETE FROM {$p}$t");
        $wpdb->query("DELETE FROM {$p}ews_leave_types WHERE name NOT IN ('Annual Leave')");
        $wpdb->query("UPDATE {$p}ews_leave_types SET active=1,deduct_balance=1,annual_entitlement=21,kind='planned',after_days=0,carry_mode='%s',carry_max=%s WHERE name='Annual Leave'");
        update_option('ews_working_days',[0,1,2,3,4,5,6],false);
        foreach(['ews_feature_leave_return','ews_feature_leave_requests','ews_feature_leave_limits'] as $o) delete_option($o);
        $wf=(int)$wpdb->get_var("SELECT id FROM {$p}ews_approval_workflows WHERE workflow_key='vacation'");
        $wpdb->update($p.'ews_approval_workflows',['approval_mode'=>'NONE','active'=>0],['id'=>$wf]);
    """ % (mode, limit))


seed()
TYPE = int(q("SELECT id FROM {p}ews_leave_types WHERE name='Annual Leave'")[0]['id'])
adm, emp = Session('admin', 'admin'), Session('emp1', 'emp1pass')
NONCE = emp.nonce('ews_vacation_request_create')


def put(year, total, used=0, pending=0, carried=0, employee=None):
    php("$wpdb->query('DELETE FROM '.$p.'ews_leave_balances WHERE employee_id=%d AND leave_type_id=%d AND leave_year=%d');"
        "$wpdb->insert($p.'ews_leave_balances',['employee_id'=>%d,'leave_type_id'=>%d,'leave_year'=>%d,'entitlement'=>%s,'used'=>%s,'pending'=>%s,'carried'=>%s]);"
        % (employee or EID, TYPE, year, employee or EID, TYPE, year, total, used, pending, carried))


def bal(year, employee=None):
    """(total, carried, used, pending) of a year, or None."""
    r = q("SELECT entitlement,carried,used,pending FROM {p}ews_leave_balances WHERE employee_id=%d AND leave_type_id=%d AND leave_year=%d" % (employee or EID, TYPE, year))
    return tuple(float(r[0][k]) for k in ('entitlement', 'carried', 'used', 'pending')) if r else None


def ask(start, end, year=OLD):
    _, qs, _ = emp.post('ews_vacation_request_create', _wpnonce=NONCE, leave_type_id=TYPE, start_date='%d-%s' % (year, start), end_date='%d-%s' % (year, end), reason='trip')
    r = q("SELECT id,status FROM {p}ews_leave_requests ORDER BY id DESC LIMIT 1")
    return qs, int(r[0]['id']) if r else 0


def status(rid):
    return q("SELECT status FROM {p}ews_leave_requests WHERE id=%d" % rid)[0]['status']


def decide(rid, what, kind='ews_vacation_request_respond'):
    adm.post(kind, _wpnonce=adm.nonce(kind), request_id=rid, decision=what)


def audits(action):
    return [x['details'] for x in q("SELECT details FROM {p}ews_audit_log WHERE action='%s' ORDER BY id" % action)]


def private(call):
    """Runs PHP with $m (the plugin), $emp, $type, and $r(name) for a private method; the last line is JSON."""
    out = php("wp_set_current_user((int)get_user_by('login','emp1')->ID); $m=new EWS_Manager_V31_1(); $r=function($n,...$a)use($m){$x=new ReflectionMethod($m,$n);$x->setAccessible(true);return $x->invoke($m,...$a);};"
              "$emp=$wpdb->get_row(\"SELECT * FROM {$p}ews_employees WHERE id=%d\"); $type=$wpdb->get_row(\"SELECT * FROM {$p}ews_leave_types WHERE id=%d\"); echo wp_json_encode(call_user_func(function()use($m,$r,$emp,$type,$wpdb,$p){%s}));" % (EID, TYPE, call))
    return json.loads(out.splitlines()[-1])


# ---------------------------------------------------------------- 1. the old year changes, the new one follows (#124)
put(OLD, 21, 11)
qs, a = ask('01-10', '01-10', NEW)
check('a leave of the new year makes its balance: 21 + the 10 days left', qs.get('leave_sent') == '1' and bal(NEW) == (31, 10, 0, 1), (qs, bal(NEW)))
qs, b = ask('07-01', '07-05')
check('5 more days asked in the old year: 5 are left to carry, not 10', qs.get('leave_sent') == '5' and bal(NEW) == (26, 5, 0, 1), (qs, bal(NEW)))
check('...in the Audit Log', audits('leave_carry_lowered') == ['leave #%d: %d → %d -5 carried (10 → 5, total 31 → 26)' % (b, OLD, NEW)], audits('leave_carry_lowered'))
decide(b, 'reject')
check('refused: the 5 days are carried again', status(b) == 'Rejected' and bal(OLD) == (21, 0, 11, 0) and bal(NEW) == (31, 10, 0, 1), (status(b), bal(OLD), bal(NEW)))
qs, b = ask('07-01', '07-05')
w = private("return $r('leave_withdraw',%d,(int)$emp->id);" % b)
check('withdrawn by the employee: the same', w is True and status(b) == 'Cancelled' and bal(NEW) == (31, 10, 0, 1), (w, status(b), bal(NEW)))
qs, b = ask('07-01', '07-05')
decide(b, 'approve')
check('approved: the days asked are now used, nothing moves again', status(b) == 'Approved' and bal(OLD) == (21, 0, 16, 0) and bal(NEW) == (26, 5, 0, 1), (bal(OLD), bal(NEW)))
emp.post('ews_leave_cancel', _wpnonce=emp.nonce('ews_leave_cancel'), request_id=b)
decide(b, 'approve', 'ews_leave_cancel_respond')
check('cancelled later, Leave return off: carried again', status(b) == 'Cancelled' and bal(OLD) == (21, 0, 11, 0) and bal(NEW) == (31, 10, 0, 1), (status(b), bal(OLD), bal(NEW)))

# Cancelled from a day on, Leave return off (My requests' "back at work").
qs, b = ask('07-01', '07-05')
decide(b, 'approve')
php("update_option('ews_feature_leave_requests',1,false);")
r = private("$x=$r('leave_request_row',%d); $x->cancel_from='%d-07-03'; $x->cancellation_status='Pending'; $wpdb->update($p.'ews_leave_requests',['cancellation_status'=>'Pending','cancel_from'=>'%d-07-03'],['id'=>%d]);"
            "$bal=$r('leave_request_balance',$x); $wpdb->query('START TRANSACTION'); $o=$r('leave_apply_cancellation',$x,$emp,$bal,current_time('mysql')); $wpdb->query($o===true?'COMMIT':'ROLLBACK'); return $o;" % (b, OLD, OLD, b))
check('cancelled from its third day on: 3 days are carried again', r is True and bal(OLD)[2] == 13 and bal(NEW) == (29, 8, 0, 1), (r, bal(OLD), bal(NEW)))

# ---------------------------------------------------------------- 2. up to 5 days
seed('max', 5)
put(OLD, 21, 11)
ask('01-10', '01-10', NEW)
check('up to 5 carried: 10 left, 5 carried', bal(NEW) == (26, 5, 0, 1), bal(NEW))
ask('07-01', '07-03')
check('3 more days taken: 7 left, still 5', bal(NEW) == (26, 5, 0, 1) and not audits('leave_carry_lowered'), bal(NEW))
_, b = ask('07-10', '07-13')
check('4 more: 3 left, 3 carried', bal(NEW) == (24, 3, 0, 1), bal(NEW))
decide(b, 'reject')
check('...refused: back to 5, not more', bal(NEW) == (26, 5, 0, 1), bal(NEW))

# ---------------------------------------------------------------- 3. waiting over New Year
seed()
put(OLD, 21, 11)
_, b = ask('07-01', '07-05')
ask('01-10', '01-10', NEW)
check('days still waiting are not carried when the new year starts', bal(NEW) == (26, 5, 0, 1), bal(NEW))
decide(b, 'reject')
check('...refused in January: they are', bal(NEW) == (31, 10, 0, 1), bal(NEW))

# ---------------------------------------------------------------- 4. days the new year already uses
seed()
put(OLD, 21, 11)
put(NEW, 31, 25, 2, 10)   # 4 left
qs, _ = ask('07-01', '07-05')
n = int(q("SELECT COUNT(*) c FROM {p}ews_leave_requests")[0]['c'])
check('a request for old days that the new year already uses is refused, and nothing changes', qs.get('leave_error') == 'carry_used' and n == 0 and bal(OLD) == (21, 0, 11, 0) and bal(NEW) == (31, 10, 25, 2), (qs, n, bal(OLD), bal(NEW)))
_, page, _ = emp.req('/app/?ews_view=vacation&leave_error=carry_used')
check('...and the employee reads why', 'Those days were carried to next year, and a leave there already uses them. Ask HR.' in page)
qs, _ = ask('07-01', '07-04')
check('4 days fit: asked, the new year has 0 left', qs.get('leave_sent') == '4' and bal(NEW) == (27, 6, 25, 2), (qs, bal(NEW)))
put(NOW, 21, 11)
put(OLD, 31, 30, 0, 10)
rec = re.search(r'name="_wpnonce" value="([^"]+)"', [f for f in re.findall(r'<form.*?</form>', adm.req(PAGE)[1], re.S) if 'value="ews_admin_leave_record"' in f][0]).group(1)
before = int(q("SELECT COUNT(*) c FROM {p}ews_leave_requests")[0]['c'])
_, qs, _ = adm.post('ews_admin_leave_record', _wpnonce=rec, employee_id=EID, leave_type_id=TYPE, start_date='%d-03-01' % NOW, end_date='%d-03-05' % NOW, reason='late')
check('HR records such days: refused with the reason, nothing changes', 'a leave there already uses them' in qs.get('leave_record_error', '') and int(q("SELECT COUNT(*) c FROM {p}ews_leave_requests")[0]['c']) == before and bal(NOW) == (21, 0, 11, 0) and bal(OLD) == (31, 10, 30, 0), (qs, bal(NOW), bal(OLD)))
put(OLD, 31, 0, 0, 10)
_, qs, _ = adm.post('ews_admin_leave_record', _wpnonce=rec, employee_id=EID, leave_type_id=TYPE, start_date='%d-03-01' % NOW, end_date='%d-03-05' % NOW, reason='late')
check('...recorded when they are free: the next year goes down with it', qs.get('leave_recorded') == '1' and bal(NOW) == (21, 0, 16, 0) and bal(OLD) == (26, 5, 0, 0), (qs, bal(NOW), bal(OLD)))

# ---------------------------------------------------------------- 5. three years
seed()
put(NOW, 21, 16)
put(OLD, 26, 0, 0, 5)
put(NEW, 47, 0, 0, 26)
_, qs, _ = adm.post('ews_admin_leave_record', _wpnonce=rec, employee_id=EID, leave_type_id=TYPE, start_date='%d-03-01' % NOW, end_date='%d-03-03' % NOW, reason='sick')
check('three years: the change goes on to the third', qs.get('leave_recorded') == '1' and bal(OLD) == (23, 2, 0, 0) and bal(NEW) == (44, 23, 0, 0), (qs, bal(OLD), bal(NEW)))

# ---------------------------------------------------------------- 6. HR's page: the year's own days and the carried ones (R47)
seed()
put(NOW, 21, 16)   # 5 left


def form(action, page):
    return next((f for f in re.findall(r'<form.*?</form>', page, re.S) if 'value="%s"' % action in f), '')


def field(f, name):
    m = re.search(r'<input[^>]*name="%s"[^>]*>' % re.escape(name), f)
    v = re.search(r'value="([^"]*)"', m.group(0)) if m else None
    return v.group(1) if v else None


def save(**f):
    _, page, _ = adm.req(PAGE)
    st, qs, body = adm.post('ews_leave_balance_save', _wpnonce=field(form('ews_leave_balance_save', page), '_wpnonce'), **f)
    return qs


def shown(qs):
    return adm.req(PAGE + ''.join('&%s=%s' % (k, v) for k, v in qs.items() if k != 'page'))[1]


key = '%d-%d' % (EID, TYPE)
qs = save(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, entitlement=21)
check('HR writes next year\'s days first, without the carried ones: asked, nothing saved', qs.get('carry_error') == 'carry_ask' and bal(OLD) is None, (qs, bal(OLD)))
page = shown(qs)
f = form('ews_leave_balance_save', page)
check('...the form comes back filled: 21 and 5, and says where the 5 are from', field(f, 'entitlement') == '21' and field(f, 'carried') == '5' and '%d has 5 left; the type&#039;s rule gives 5.' % NOW in f and 'Nothing was saved yet.' in page, f[-900:])
send = dict(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, carry_for=field(f, 'carry_for'), carry_rule=field(f, 'carry_rule'))
qs = save(entitlement=21, carried=5, **send)
check('...saved with both: 21 + 5', qs.get('balance_saved') == key and bal(OLD) == (26, 5, 0, 0), (qs, bal(OLD)))
page = shown(qs)
check('...and the page says so', 'Annual Leave %d: 21 + 5 carried = 26, 26 left.' % OLD in page, re.findall(r'notice-success.*?</div>', page, re.S)[:2])
check('the table has the two numbers apart, and Edit', all(x in page for x in ('Days of the year</th>', 'Carried from %d</th>' % NOW, '>Total</th>')) and 'balance_for=%s' % key in page)
_, qs, _ = adm.post('ews_admin_leave_record', _wpnonce=rec, employee_id=EID, leave_type_id=TYPE, start_date='%d-03-01' % NOW, end_date='%d-03-02' % NOW, reason='late')
check('what HR saved follows the old year too', bal(OLD) == (24, 3, 0, 0), bal(OLD))
qs = save(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, entitlement=21)
check('R47: writing 21 over 21 + 3 no longer takes 3 days: HR is asked', qs.get('carry_error') == 'carry_ask' and bal(OLD) == (24, 3, 0, 0), (qs, bal(OLD)))
page = shown({'balance_for': key, 'balance_year': OLD})
f = form('ews_leave_balance_save', page)
check('Edit opens the form with what is saved', field(f, 'entitlement') == '21' and field(f, 'carried') == '3', f[-700:])
send = dict(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, carry_for=field(f, 'carry_for'), carry_rule=field(f, 'carry_rule'))
php("$wpdb->query('UPDATE '.$p.'ews_leave_balances SET used=used+1 WHERE leave_year=%d');" % NOW)
qs = save(entitlement=25, carried=3, **send)
check('the rule\'s number, changed since the page was opened: the new one is saved', bal(OLD) == (27, 2, 0, 0), (qs, bal(OLD)))
qs = save(entitlement=25, carried=8, **send)
kept = q("SELECT carry_cap,carry_extra FROM {p}ews_leave_balances WHERE leave_year=%d" % OLD)[0]
check('a number of HR\'s own is kept as HR\'s: 6 on top of the rule\'s 2', bal(OLD) == (33, 8, 0, 0) and kept['carry_cap'] is None and float(kept['carry_extra']) == 6 and 'written by HR; the rule gives 2' in audits('leave_balance_update')[-1], (bal(OLD), kept, audits('leave_balance_update')[-1]))
private("return is_object($r('ensure_leave_balance',(int)$emp->id,(int)$type->id,%d));" % NEW)
check('the year after starts from the own days: 25, not 33', bal(NEW)[0] - bal(NEW)[1] == 25, bal(NEW))
put(NEW, 46, 0, 0, 21)
qs = save(employee_id=EID, leave_type_id=TYPE, leave_year=NOW, entitlement=24, carried=0)
check('HR gives 3 more days to the old year: 3 more are carried, and to the year after', bal(NOW)[0] == 24 and bal(OLD) == (36, 11, 0, 0) and bal(NEW) == (49, 24, 0, 0), (qs, bal(NOW), bal(OLD), bal(NEW)))
f = form('ews_leave_balance_save', shown({'balance_for': key, 'balance_year': OLD}))
send = dict(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, carry_for=field(f, 'carry_for'), carry_rule=field(f, 'carry_rule'), carry_had=field(f, 'carry_had'))
save(entitlement=27, carried=11, **send)
check('only the year\'s own days changed: HR\'s 6 on top stay', bal(OLD) == (38, 11, 0, 0) and float(q("SELECT carry_extra FROM {p}ews_leave_balances WHERE leave_year=%d" % OLD)[0]['carry_extra']) == 6, bal(OLD))
OTHER = int(php("$wpdb->insert($p.'ews_employees',['name'=>'Carry 0','domain_name'=>'carry.0','active'=>1]); echo (int)$wpdb->insert_id;"))
qs = save(entitlement=27, carried=11, **dict(send, employee_id=OTHER))
page = shown(qs)
f = form('ews_leave_balance_save', page)
check('the form of one employee sent for another: nothing saved, and it comes back with the other\'s numbers', qs.get('carry_error') == 'carry_other' and bal(OLD, OTHER) is None and 'filled for another balance' in page and field(f, 'carried') == '0' and field(f, 'entitlement') == '21', (qs, f[-500:]))
put(OLD, 38, 0, 0, 13)
php("$wpdb->query(\"UPDATE {$p}ews_leave_types SET carry_mode='max',carry_max=5\");")
qs = save(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, entitlement=21, carried=14)
page = shown(qs)
check('more than the type\'s limit is refused, with what was typed', qs.get('carry_error') == 'carry_max' and bal(OLD) == (38, 13, 0, 0) and 'No more than 5 days are carried' in page and field(form('ews_leave_balance_save', page), 'carried') == '14', qs)
php("$wpdb->query(\"UPDATE {$p}ews_leave_types SET carry_mode='none',carry_max=0\");")
qs = save(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, entitlement=21, carried=14)
check('a type that no longer carries: no new carried days', qs.get('carry_error') == 'carry_none' and bal(OLD) == (38, 13, 0, 0), qs)
qs = save(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, entitlement=21, carried=0)
check('...the old ones can be taken off, and the page says that it is saved', bal(OLD) == (21, 0, 0, 0) and 'Leave configuration saved.' in shown(qs), (qs, bal(OLD)))
php("$wpdb->insert($p.'ews_leave_types',['name'=>'Carry Plain','active'=>1,'deduct_balance'=>1,'annual_entitlement'=>6,'carry_mode'=>'none']); $wpdb->query(\"UPDATE {$p}ews_leave_types SET carry_mode='all' WHERE name='Annual Leave'\");")
PLAIN = int(q("SELECT id FROM {p}ews_leave_types WHERE name='Carry Plain'")[0]['id'])
qs = save(employee_id=EID, leave_type_id=PLAIN, leave_year=OLD, entitlement=6, carried=5)
check('carried days for a type beside it that carries none: refused, not dropped', qs.get('carry_error') == 'carry_none' and not q("SELECT id FROM {p}ews_leave_balances WHERE leave_type_id=%d" % PLAIN) and 'does not carry days over' in shown(qs), qs)
qs = save(employee_id=EID, leave_type_id=PLAIN, leave_year=OLD, entitlement=6, carried='')
check('...and without them it is saved as before', qs.get('leave_admin_saved') == '1' and float(q("SELECT entitlement FROM {p}ews_leave_balances WHERE leave_type_id=%d" % PLAIN)[0]['entitlement']) == 6, qs)

# HR lets 3 days through, before the old year ends: asking for old days and taking the request back does not raise them.
seed()
put(OLD, 21, 11)
put(NEW, 24, 0, 0, 3)
php("$wpdb->query('UPDATE '.$p.'ews_leave_balances SET carry_cap=3 WHERE leave_year=%d');" % NEW)
for _ in range(2):
    _, b = ask('07-01', '07-02')
    mid = bal(NEW)
    decide(b, 'reject')
check('HR lets only 3 of the 10 days through: asked and refused twice, still 3', mid == (24, 3, 0, 0) and bal(NEW) == (24, 3, 0, 0), (mid, bal(NEW)))

# ---------------------------------------------------------------- 7. balances from before: the list
seed()
php("$wpdb->query(\"DELETE FROM {$p}ews_employees WHERE domain_name LIKE 'carry.%'\"); foreach([1,2,3] as $i) $wpdb->insert($p.'ews_employees',['name'=>'Carry '.$i,'domain_name'=>'carry.'.$i,'active'=>1]);")
C = [int(x['id']) for x in q("SELECT id FROM {p}ews_employees WHERE domain_name LIKE 'carry.%' ORDER BY id")]
for e, carried in zip(C, (10, 5, 0)):
    put(NOW, 21, 16, employee=e)
    put(OLD, 21 + carried, 0, 0, carried, employee=e)
page = adm.req(PAGE + '&balance_year=%d' % OLD)[1]
f = form('ews_leave_carry_check', page)
check('next year\'s page lists the balances that do not match, and only those', 'Carried days to check</h2>' in page.replace(' (2)', '') and 'Carry 1' in f and 'Carry 3' in f and 'Carry 2' not in f, f[:900])
check('...with nothing changed by looking', [bal(OLD, e)[1] for e in C] == [10, 5, 0], [bal(OLD, e) for e in C])
qty = {e: q("SELECT id FROM {p}ews_leave_balances WHERE employee_id=%d AND leave_year=%d" % (e, OLD))[0]['id'] for e in C}
n = field(f, '_wpnonce')
php("$wpdb->query(\"UPDATE {$p}ews_leave_types SET carry_mode='none'\");")
_, qs, _ = adm.post('ews_leave_carry_check', _wpnonce=n, balance_year=OLD, do='rule', **{'balance[]': qty[C[0]]})
check('the type no longer carries, the list still open: nothing is taken off', qs.get('carry_done') == '0' and bal(OLD, C[0]) == (31, 10, 0, 0), (qs, bal(OLD, C[0])))
php("$wpdb->query(\"UPDATE {$p}ews_leave_types SET carry_mode='all'\");")
_, qs, _ = adm.post('ews_leave_carry_check', _wpnonce=n, balance_year=OLD, do='rule', **{'balance[]': qty[C[0]]})
check('"Set by the rule": 10 → 5', qs.get('carry_done') == '1' and bal(OLD, C[0]) == (26, 5, 0, 0), (qs, bal(OLD, C[0])))
_, qs, _ = adm.post('ews_leave_carry_check', _wpnonce=n, balance_year=OLD, do='keep', **{'balance[]': qty[C[2]]})
page = adm.req(PAGE + '&balance_year=%d' % OLD)[1]
check('"Keep as they are": unchanged, and off the list', bal(OLD, C[2]) == (21, 0, 0, 0) and 'Carried days to check' not in page, (qs, bal(OLD, C[2])))
check('...both in the Audit Log', audits('leave_carry_set') == ['Carry 1 / Annual Leave %d: carried 10 → 5 (by the rule), total 31 → 26' % OLD] and audits('leave_carry_kept') == ['Carry 3 / Annual Leave %d: carried 0 kept by HR; the rule gives 5' % OLD], (audits('leave_carry_set'), audits('leave_carry_kept')))
st, qs, body = emp.post('ews_leave_carry_check', _wpnonce=n, balance_year=OLD, do='rule', **{'balance[]': qty[C[2]]})
check('an employee cannot use it', bal(OLD, C[2]) == (21, 0, 0, 0), (st, qs))

# ---------------------------------------------------------------- 8. Leave return, and the most people away, on
seed()
php("update_option('ews_feature_leave_return',1,false);")
put(OLD, 21, 11)
_, b = ask('07-01', '07-05')
decide(b, 'approve')
ask('01-10', '01-10', NEW)
check('(Leave return on) 5 left, 5 carried', bal(NEW) == (26, 5, 0, 1), bal(NEW))
o = private("$x=$r('services')->leaveReturns(); $w=$r('services')->wholeSave(); $l=null; $w->run(function()use($x,$emp,&$l){$l=$x->applyReturn(%d,$emp,current_time('mysql'),'%d-07-02','hr','Not Requested'); return $l['result'];}); if($l['result']!==true){$w->run(function()use($x,$emp,&$l){$l=$x->applyReturn(%d,$emp,current_time('mysql'),'%d-07-02','hr',''); return $l['result'];});} return $l;" % (b, OLD, b, OLD))
check('...back at work after 1 day: 4 more are carried', o['result'] is True and bal(NEW) == (30, 9, 0, 1), (o, bal(NEW)))

# ---------------------------------------------------------------- 9. two at once, on two connections
seed()
put(OLD, 21, 11)


def beside(first, second):
    """first writes in another process and keeps its transaction open; second starts once that is done, and has to wait. (its answer, seconds it waited, inside PHP)."""
    failed = []

    def hold():
        try:
            php("$wpdb->query('START TRANSACTION'); %s $wpdb->get_var(\"SELECT GET_LOCK('e2e_leave_carry',5)\"); sleep(8); $wpdb->query('COMMIT');" % first)
        except Exception as e:
            failed.append(e)
    t = threading.Thread(target=hold)
    t.start()
    for _ in range(60):
        if php("echo 'LOCK '.(int)$wpdb->get_var(\"SELECT IS_USED_LOCK('e2e_leave_carry')\");") != 'LOCK 0':
            break
        time.sleep(.2)
    out = private("$t0=microtime(true); %s return [$out,microtime(true)-$t0];" % second)
    t.join()
    return out[0], out[1], failed


MAKE = "$b=$r('services')->leaveCarry()->make((int)$emp->id,$type,%d); $out=$b?[(float)$b->carried,(float)$b->entitlement]:null;" % NEW
r, waited, failed = beside("$wpdb->query('UPDATE '.$p.'ews_leave_balances SET pending=pending+5 WHERE employee_id=%d AND leave_year=%d');" % (EID, OLD), MAKE)
check('the new year is opened while 5 old days are being saved: it waits, and carries the 5 that are left', r == [5, 26] and waited > 1 and not failed, (r, waited, failed))
php("$wpdb->query('DELETE FROM '.$p.'ews_leave_balances WHERE leave_year=%d'); $wpdb->query('UPDATE '.$p.'ews_leave_balances SET pending=0');" % NEW)
r, waited, failed = beside("$wpdb->insert($p.'ews_leave_balances',['employee_id'=>%d,'leave_type_id'=>%d,'leave_year'=>%d,'entitlement'=>30,'carried'=>9]);" % (EID, TYPE, NEW), MAKE)
check('somebody else is making the same balance: it waits, and gets that one', r == [9, 30] and waited > 1 and not failed, (r, waited, failed))

# ---------------------------------------------------------------- 10. nothing carried: as before
seed('none')
put(NOW, 21, 16)
put(OLD, 21, 0)
_, page, _ = adm.req(PAGE)
check('no type carries days: the page is as it was', '<th>Entitlement</th>' in page and 'name="carried"' not in page and 'Carried' not in re.sub(r'<option.*?</option>', '', page).split('Assign Annual Balance')[1])
qs = save(employee_id=EID, leave_type_id=TYPE, leave_year=OLD, entitlement=25)
check('...and a balance is saved as it was', qs.get('leave_admin_saved') == '1' and bal(OLD) == (25, 0, 0, 0) and audits('leave_balance_update') == ['Annual entitlement set to 25 for %d' % OLD], (qs, bal(OLD), audits('leave_balance_update')))
_, qs, _ = adm.post('ews_admin_leave_record', _wpnonce=rec, employee_id=EID, leave_type_id=TYPE, start_date='%d-03-01' % NOW, end_date='%d-03-02' % NOW, reason='late')
check('...and nothing moves', qs.get('leave_recorded') == '1' and bal(OLD) == (25, 0, 0, 0), bal(OLD))

seed('none')
php("$wpdb->query(\"DELETE FROM {$p}ews_employees WHERE domain_name LIKE 'carry.%'\");")
print(f'{sum(results)} / {len(results)}')
sys.exit(0 if all(results) else 1)
