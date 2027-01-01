"""The net is never below zero without somebody having seen it (3.31.233, docs/tasks/net-below-zero.md; #122, R7 and R23 of #126; owner, 31 December 2026).

Pins: an advance takes what the pay covers and the rest stays open, also the rest of someone who left; the list before closing, its tick, and a tick of other figures;
reopening gives back exactly the same rows; nobody present all month: no salary, and who it is not for; a correction of a closed month carries its difference;
a payslip from before this version; one's own salary, bonus and deduction; "Paid back another way" and its undo; an update from the version before.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_net_below_zero.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, emp1/emp1pass) at http://127.0.0.1:8080. Wipes Workforce One test data; never run against a real site.
"""
import atexit, html, io, json, os, re, shutil, subprocess, sys, time, uuid, zipfile

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import HERE, WP, Session, break_writes, check, ids, php, q, results, wp  # noqa: E402

PAY, ADV = '/wp-admin/admin.php?page=ews31-payroll', '/wp-admin/admin.php?page=ews31-advances'
wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
E = ids()['eid']
TABLES = "['ews_payslips','ews_payroll_runs','ews_pay_adjustments','ews_pay_rates','ews_salary_advances','ews_advance_instalments','ews_advance_repayments','ews_attendance_corrections','ews_time_logs','ews_schedule','ews_audit_log','ews_overtime_requests','ews_early_leave_requests','ews_leave_requests','ews_leave_schedule_snapshots','ews_company_calendar','ews_notifications']"
OPTIONS = "['ews_payroll_day_divisor','ews_payroll_day_base','ews_payroll_absence_days','ews_payroll_max_deduction_days','ews_payroll_currency','ews_payroll_employee_view','ews_payroll_late_mode','ews_shifts','ews_feature_advances','ews_feature_corrections']"
CALL = "wp_set_current_user(1);$o=new EWS_Manager_V31_1();$f=function($n,...$a)use($o){$m=new ReflectionMethod('EWS_Manager_V31_1',$n);$m->setAccessible(true);return $m->invokeArgs($o,$a);};"
WIPE = "$wpdb->suppress_errors(true);foreach(%s as $t)$wpdb->query(\"DELETE FROM {$p}$t\");foreach(%s as $x)delete_option($x);" % (TABLES, OPTIONS)
PEOPLE = "foreach(['nbzfin','nbzboss'] as $l){$u=get_user_by('login',$l);if($u){require_once ABSPATH.'wp-admin/includes/user.php';$wpdb->delete($p.'ews_employees',['wp_user_id'=>$u->ID]);wp_delete_user($u->ID);}}"


def clean():
    break_writes()
    php(WIPE + PEOPLE + "$wpdb->update($p.'ews_employees',['active'=>1,'last_working_day'=>null,'attendance_enabled'=>1],['id'=>%d]);$wpdb->query(\"DELETE FROM {$p}ews_employees WHERE wp_user_id=1 AND name='The Admin'\");" % E)


atexit.register(clean)
clean()
adm, emp = Session('admin', 'admin'), Session('emp1', 'emp1pass')


def files(month):
    """The payslip PDF of the month and its Excel, as text."""
    page = adm.req(PAY + '&month=%s&employee=%d' % (month, E))[1]
    pdf = adm.op.open(html.unescape(re.search(r'href="([^"]*action=ews_payroll_pdf[^"]*)"', page).group(1))).read()
    out = subprocess.run(['pdftotext', '-layout', '-', '-'], input=pdf, capture_output=True).stdout.decode() if shutil.which('pdftotext') else None
    x = zipfile.ZipFile(io.BytesIO(adm.op.open(html.unescape(re.search(r'href="([^"]*action=ews_payroll_export[^"]*)"', adm.req(PAY + '&month=' + month)[1]).group(1))).read()))
    return pdf[:5], out, ' '.join(html.unescape(re.sub(r'<[^>]+>', ' ', x.read(n).decode())) for n in x.namelist() if 'xml' in n)


money = lambda x: '{:,.2f}'.format(x)  # noqa: E731



def text(h):
    h = h[h.index('id="wpbody-content"'):] if 'id="wpbody-content"' in h else h
    return html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style).*?</\1>', ' ', h, flags=re.S))))


def seed(basic=9000, work=True):
    """Three past months, worked in full (or nobody came). @return the months"""
    return json.loads(php(CALL + "$f('ensure_payroll_schema');$f('ensure_advances_schema');$f('ensure_corrections_schema');" + WIPE + r"""
        update_option('ews_working_days',[0,1,2,3,4],false); update_option('ews_working_hours',['start'=>'08:00','normal_until'=>'10:00','end'=>'16:00'],false); update_option('ews_grace_period',10,false); update_option('ews_feature_breaks',0,false);
        update_option('ews_feature_corrections',1,false); update_option('ews_feature_advances',1,false); $e=%d; $wpdb->update($p.'ews_employees',['active'=>1,'last_working_day'=>null,'attendance_enabled'=>1,'hire_date'=>'2020-01-01'],['id'=>$e]);
        $now=strtotime(current_time('Y-m').'-01'); $m=[]; foreach([-3,-2,-1] as $n)$m[]=gmdate('Y-m',strtotime("$n month",$now));
        for($t=strtotime($m[0].'-01');$t<$now;$t+=86400){ if((int)gmdate('w',$t)>4)continue; $d=gmdate('Y-m-d',$t); $wpdb->insert($p.'ews_schedule',['employee_id'=>$e,'work_date'=>$d,'status'=>'Office']);
            if(%d)foreach(['sign_in'=>'08:00:00','sign_out'=>'16:00:00'] as $k=>$h)$wpdb->insert($p.'ews_time_logs',['employee_id'=>$e,'user_id'=>0,'work_date'=>$d,'event_type'=>$k,'event_at'=>"$d $h",'scheduled_status'=>'Office','location_status'=>'office']); }
        $wpdb->insert($p.'ews_pay_rates',['employee_id'=>$e,'effective_from'=>'2020-01-01','basic'=>%s,'allowances'=>'[]','note'=>'','created_by'=>1]);
        echo wp_json_encode($m);""" % (E, 1 if work else 0, basic)).splitlines()[-1])


def advance(months, each, who=E, paid='2020-01-02'):
    """An advance already paid, with one instalment in each month. @return its id"""
    return int(php("""$wpdb->insert($p.'ews_salary_advances',['employee_id'=>%d,'amount'=>%s,'instalments'=>%d,'reason'=>'car','status'=>'Paid','paid_on'=>'%s','paid_method'=>'cash','requested_at'=>current_time('mysql')]);$a=(int)$wpdb->insert_id;
        foreach(%s as $i=>$m)$wpdb->insert($p.'ews_advance_instalments',['advance_id'=>$a,'employee_id'=>%d,'seq'=>$i+1,'month'=>$m,'amount'=>%s]); echo $wpdb->last_error?:$a;""" % (who, each * len(months), len(months), paid, json.dumps(months), who, each)))


def later(month, n):
    return php("echo gmdate('Y-m',strtotime('%s-01 +%d month'));" % (month, n))


def form(s, page, action, more=''):
    """The hidden fields of the form with this action (and this text) on a page, and the form. ({}, '') when it is not there"""
    body = s.req(page)[1]
    for f in re.findall(r'<form.*?</form>', body, re.S):
        if 'name="action" value="%s"' % action in f and more in f:
            out = {}
            for tag in re.findall(r'<input[^>]*type="(?:hidden|checkbox)"[^>]*>', f):
                n, v = re.search(r'name="([^"]*)"', tag), re.search(r'value="([^"]*)"', tag)
                if n and n.group(1) not in ('action', '_wp_http_referer'):
                    out[n.group(1)] = html.unescape(v.group(1)) if v else ''
            return out, f
    return {}, ''


def press(s, page, action, more='', drop=(), **fields):
    f = {**form(s, page, action, more)[0], **fields}
    return s.post(action, **{k: v for k, v in f.items() if k not in drop})[1]


close = lambda m, **k: press(adm, PAY + '&month=' + m, 'ews_payroll_close', **k)  # noqa: E731
reopen = lambda m: press(adm, PAY + '&month=' + m, 'ews_payroll_reopen')  # noqa: E731
rows = lambda: q("SELECT id,advance_id,month,seq,amount,moved,taken_run_id FROM {p}ews_advance_instalments ORDER BY id")  # noqa: E731
shape = lambda: sorted((int(r['seq']), r['month'], float(r['amount']), 0 if int(r['taken_run_id']) == 0 else 2 if int(r['taken_run_id']) > 2000000000 else 1) for r in rows())  # noqa: E731
log = lambda a: q("SELECT entity_id,details FROM {p}ews_audit_log WHERE action='%s' ORDER BY id" % a)  # noqa: E731
runs = lambda: len(q("SELECT id FROM {p}ews_payroll_runs"))  # noqa: E731


def pay(month, who=E):
    """The payslip of a month, or its figures while it is open."""
    return json.loads(php(CALL + "$r=$f('payroll_run','%s');$x=array_values(array_filter($r?$f('payroll_payslips',(int)$r->id):$f('payroll_month','%s'),function($x){return (int)(is_object($x['employee'])?$x['employee']->id:$x['employee']['id'])===%d;}));echo wp_json_encode($x[0]['pay']);" % (month, month, who)).splitlines()[-1])


# ------------------------------------------------------------------ the example of #122: left with an advance the last pay does not cover
M, N, O = seed(967.75)
A = advance([later(O, i) for i in range(4)], 2500)
php("$wpdb->update($p.'ews_employees',['active'=>0,'last_working_day'=>'%s-28'],['id'=>%d]);$wpdb->update($p.'ews_pay_rates',['basic'=>967.75],['employee_id'=>%d]);" % (O, E, E))
p0 = pay(O)
first = rows()
due = p0['advance']['taken']
Z = q("SELECT ID FROM {p}users WHERE user_login='admin'")[0]['ID']
hash_of = lambda uid, month: php(CALL + "$l=WorkforceOne\\Payroll\\BeforeClosing::people($f('payroll_month','%s'));wp_set_current_user(%s);echo $f('payroll_seen','%s',$l);" % (O, uid, month))  # noqa: E731
check('the pay covers a part: the net is zero, and the rest stays open', p0['net'] == 0.0 and 0 < due < 1000 and round(p0['advance']['left'] + due, 2) == 10000.0 and p0['before_advance'] == due, p0)
page = adm.req(PAY + '&month=' + O)[1]
look = re.search(r'<div class="ews-pay-look".*?</div>', page, re.S)
check('the page lists them above the button, with the amounts', look and 'data-look="%d"' % E in look.group(0) and 'stays open ' + money(10000 - due) in text(look.group(0)) and 'Advance not covered (1)' in text(look.group(0)), text(look.group(0)) if look else page[-500:])
qs = close(O, drop=('seen',))
check('without the tick nothing is closed', qs.get('payroll_error') == 'unseen' and runs() == 0 and rows() == first, qs)
qs = close(O, seen='x')
check('...nor with a tick of something else', qs.get('payroll_error') == 'seen_changed' and runs() == 0, qs)
for what, tick in (('another person', hash_of(int(Z) + 1, O)), ('another month', hash_of(Z, N))):
    qs = close(O, seen=tick)
    check('...nor with the tick of ' + what, qs.get('payroll_error') == 'seen_changed' and runs() == 0, qs)
old = form(adm, PAY + '&month=' + O, 'ews_payroll_close')[0]
check('(the tick of this person and month is the one on the page)', old['seen'] == hash_of(Z, O))
php("$wpdb->insert($p.'ews_pay_adjustments',['employee_id'=>%d,'month'=>'%s','kind'=>'bonus','amount'=>0.01,'reason'=>'a cent','created_by'=>1,'created_at'=>current_time('mysql')]);" % (E, O))
qs = adm.post('ews_payroll_close', **old)[1]
said = text(adm.req('/wp-admin/admin.php?' + adm.last_location.split('?', 1)[1])[1])
check('one cent changed since the page was opened: not closed, and it says so', qs.get('payroll_error') == 'seen_changed' and runs() == 0 and 'The list below changed since you opened the page' in said, (qs, said[:600]))
php("$wpdb->query(\"DELETE FROM {$p}ews_pay_adjustments\");")
old = form(adm, PAY + '&month=' + O, 'ews_payroll_close')[0]
qs = close(O)
check('with the tick it is closed', qs.get('payroll_saved') == 'closed' and runs() == 1, qs)
s = shape()
check('one instalment is two rows: the part that was taken and the rest, open', len(rows()) == 5 and round(sum(r[2] for r in s if r[3] == 1), 2) == due and round(sum(r[2] for r in s if r[3] == 0), 2) == round(10000 - due, 2) and (1, O, due, 1) in s and (1, O, round(2500 - due, 2), 0) in s, s)
check('the Audit Log says who was on the list, and no amount', 'seen: ' in log('payroll_closed')[0]['details'] and len(log('payroll_seen')) == 1 and int(log('payroll_seen')[0]['entity_id']) == E and 'advance not covered' in log('payroll_seen')[0]['details'] and '9,' not in str(log('payroll_seen')), (log('payroll_closed'), log('payroll_seen')))
page = text(adm.req(PAY + '&month=%s&employee=%d' % (O, E))[1])
check('the payslip says how much of it was taken, and what stays open', '%s of %s' % (money(due), money(2500)) in page and 'Advance: the rest (last month) · 7,500.00' in page and 'Stays open: ' + money(10000 - due) in page and 'did not cover' in page, page[-1500:])
qs = adm.post('ews_payroll_close', **old)[1]
check('the same form sent again closes nothing twice', qs.get('payroll_error') == 'already_closed' and runs() == 1 and shape() == s, qs)
head, pdf, xls = files(O)
check('the PDF and Excel too', head == b'%PDF-' and (pdf is None or (money(due) + ' of 2,500.00' in pdf and 'was not covered' in pdf)) and 'Advance still open' in xls and 'Not covered by the pay, stays open' in xls and str(round(10000 - due, 2)) in xls, (pdf, xls[-900:]))
page = text(adm.req(ADV)[1])
check('Advances: 0 of 4 taken, a part of the next one, and nobody will take the rest', '0 of 4 taken' in page and money(due) + ' EGP taken in part' in page and money(10000 - due) + ' EGP' in page and 'No payslip will take what is left' in page and '(the rest of one)' in page, page[-2500:])
qs = reopen(O)
check('reopened: exactly the rows from before', qs.get('payroll_saved') == 'reopened' and rows() == first, (qs, rows()))
check('...and the same figures', pay(O) == p0)

# ------------------------------------------------------------------ the next month takes the rest first
M, N, O = seed(1000)
A = advance([M, N, O], 1500)
first = rows()
check('the rest of the first month comes before the next instalment', close(M).get('payroll_saved') == 'closed' and close(N).get('payroll_saved') == 'closed' and shape() == [(1, M, 500.0, 1), (1, M, 1000.0, 1), (2, N, 500.0, 1), (2, N, 1000.0, 0), (3, O, 1500.0, 0)], shape())
page = text(adm.req(ADV)[1])
check('...1 of 3 taken, and 500 of the next one', '1 of 3 taken' in page and '500 EGP taken in part' in page and '2,500 EGP' in page, page[-1500:])
reopen(M)
check('the first month reopened: its own part is open again, the later month keeps its own', (1, M, 1000.0, 0) in shape() and (1, M, 500.0, 1) in shape() and (2, N, 500.0, 1) in shape() and round(sum(r[2] for r in shape()), 2) == 4500.0, shape())
reopen(N)
check('both reopened, this one first: the planned instalments again', [(r['month'], r['seq'], r['amount'], r['taken_run_id']) for r in rows()] == [(r['month'], r['seq'], r['amount'], r['taken_run_id']) for r in first], rows())
close(M), close(N), reopen(N), reopen(M)
check('...and in the other order', [(r['month'], r['seq'], r['amount'], r['taken_run_id']) for r in rows()] == [(r['month'], r['seq'], r['amount'], r['taken_run_id']) for r in first], rows())
php("$wpdb->update($p.'ews_pay_rates',['basic'=>9000],['employee_id'=>%d]);" % E)
qs = close(M, drop=('seen',))
check('a pay that covers it: nobody to look at, no tick, closed as before', qs.get('payroll_saved') == 'closed' and 'data-look-list' not in adm.req(PAY + '&month=' + N)[1] and shape()[0] == (1, M, 1500.0, 1), (qs, shape()))

# ------------------------------------------------------------------ below zero for another reason; the total
M, N, O = seed(1000)
php("$wpdb->insert($p.'ews_pay_adjustments',['employee_id'=>%d,'month'=>'%s','kind'=>'deduction','amount'=>1250,'reason'=>'Laptop','created_by'=>1,'created_at'=>current_time('mysql')]);" % (E, M))
A = advance([M, N], 300)
page = text(adm.req(PAY + '&month=' + M)[1])
check('a deduction by hand may go below zero: listed, and the total says it apart', pay(M)['net'] == -250.0 and pay(M)['advance']['taken'] == 0 and 'Below zero (1)' in page and 'below zero −250.00' in page and 'not covered (1)' in page, page[-1800:])
qs = close(M)
check('...seen, it closes with the negative net, and the advance is whole', qs.get('payroll_saved') == 'closed' and float(q("SELECT net FROM {p}ews_payslips WHERE employee_id=%d" % E)[0]['net']) == -250.0 and shape() == [(1, M, 300.0, 0), (2, N, 300.0, 0)], (qs, shape()))

# ------------------------------------------------------------------ nobody present all month
M, N, O = seed(9000, work=False)
x = pay(M)
page = text(adm.req(PAY + '&month=' + M)[1])
check('absent all month: the salary is zero, and it is listed', x['net'] == 0.0 and x['no_attendance'] and 'No attendance all month (1)' in page and 'salary not paid ' + money(x['no_attendance']['amount']) in page, x)
php("$wpdb->insert($p.'ews_pay_adjustments',['employee_id'=>%d,'month'=>'%s','kind'=>'bonus','amount'=>500,'reason'=>'Project','created_by'=>1,'created_at'=>current_time('mysql')]);" % (E, M))
check('a bonus is still paid', pay(M)['net'] == 500.0, pay(M))
qs = close(M)
page = text(adm.req(PAY + '&month=%s&employee=%d' % (M, E))[1])
php("update_option('ews_payroll_employee_view',1,false);")
check('closed, and the payslip says why', qs.get('payroll_saved') == 'closed' and 'No attendance this month' in page, (qs, page[-900:]))
mine = text(emp.req('/app/?ews_view=pay&month=' + M)[1])
check('My Pay says it too', 'No attendance this month' in mine and '500.00' in mine, mine[-1200:])
now = php("echo current_time('Y-m');")
check('the month that is not over is never zero for it', pay(now).get('no_attendance') is None, pay(now).get('no_attendance'))
DAY = php("$t=strtotime('%s-01');while((int)gmdate('w',$t)>4)$t+=86400;echo gmdate('Y-m-d',$t);" % N)
for what, sql in (('one Sign In', "$wpdb->insert($p.'ews_time_logs',['employee_id'=>%d,'user_id'=>0,'work_date'=>'%s','event_type'=>'sign_in','event_at'=>'%s 08:00:00','scheduled_status'=>'Office','location_status'=>'office']);" % (E, DAY, DAY)),
                  ('one mission day', "$wpdb->update($p.'ews_schedule',['status'=>'Business Trip'],['employee_id'=>%d,'work_date'=>'%s']);" % (E, DAY)),
                  ('absence that deducts 0 days', "update_option('ews_payroll_absence_days',0,false);")):
    M, N, O = seed(9000, work=False)
    php(sql)
    check('not for somebody with ' + what, pay(N).get('no_attendance') is None, pay(N).get('no_attendance'))
# Rest days planned as a type without Sign In (a company with rotating days off): neither present nor absent.
M, N, O = seed(9000, work=False)
TYPES = php("echo base64_encode(serialize(get_option('ews_schedule_types_config')));").splitlines()[-1]
atexit.register(lambda: php("$t=unserialize(base64_decode('%s'));if($t===false)delete_option('ews_schedule_types_config');else update_option('ews_schedule_types_config',$t,false);" % TYPES))
php(CALL + "$t=$f('default_schedule_types_config');$t[]=['name'=>'Day Off','requires_sign_in'=>0,'requires_location'=>0,'attendance_rule'=>'attendance','active'=>1,'icon'=>'•','bg_color'=>'#f2f4f7','text_color'=>'#667085','border_color'=>'#e5e7eb'];update_option('ews_schedule_types_config',$t,false);$wpdb->update($p.'ews_schedule',['status'=>'Day Off'],['employee_id'=>%d,'work_date'=>'%s']);" % (E, DAY))
check('a planned rest day is not a presence: zero, and listed', (pay(N).get('no_attendance') or {}).get('amount') is not None and pay(N)['net'] == 0.0 and 'No attendance all month (1)' in text(adm.req(PAY + '&month=' + N)[1]), pay(N))
M, N, O = seed(9000, work=False)
php("$wpdb->query(\"DELETE FROM {$p}ews_schedule\");for($t=strtotime('%s-01');$t<strtotime('%s-01');$t+=86400)$wpdb->insert($p.'ews_company_calendar',['event_date'=>gmdate('Y-m-d',$t),'title'=>'x','event_type'=>'holiday','is_working_day'=>0]);" % (N, O))
check('a month of holidays only is paid', pay(N)['net'] == 9000.0, pay(N))
M, N, O = seed(9000, work=False)
php("$wpdb->update($p.'ews_employees',['attendance_enabled'=>0],['id'=>%d]);" % E)
check('nor for somebody whose attendance is not tracked', pay(N)['net'] == 9000.0, pay(N))

# ------------------------------------------------------------------ a correction of a closed month


def fix(day, first='08:00', last='16:00'):
    """HR corrects a day. @return what it carried"""
    out = php(CALL + "$wpdb->insert($p.'ews_attendance_corrections',['employee_id'=>%d,'work_date'=>'%s','type'=>'day','sign_in_at'=>'%s %s:00','sign_out_at'=>'%s %s:00','reason'=>'x','status'=>'pending','source'=>'hr','requested_by'=>1,'requested_at'=>current_time('mysql')]);echo $f('cx_finalize',(int)$wpdb->insert_id,true,'',true);" % (E, day, day, first, day, last))
    assert out == 'approved', out
    return [(a['month'], a['kind'], float(a['amount'])) for a in q("SELECT month,kind,amount FROM {p}ews_pay_adjustments ORDER BY id")]


M, N, O = seed(9000)
DAY = php("$t=strtotime('%s-01');while((int)gmdate('w',$t)>4)$t+=86400;echo gmdate('Y-m-d',$t);" % M)
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs WHERE work_date='%s'\");" % DAY)
advance([M], 20000)
close(M)
check('a corrected day carries its difference, although the advance took the whole pay', fix(DAY) == [(N, 'bonus', 300.0)], q("SELECT * FROM {p}ews_pay_adjustments"))
M, N, O = seed(9000, work=False)
close(M)
whole = pay(M)['no_attendance']['amount']
check('present one day of a month closed as "no attendance": the whole difference', fix(DAY) == [(N, 'bonus', round(300.0 + whole, 2))], (whole, q("SELECT * FROM {p}ews_pay_adjustments")))
M, N, O = seed(9000, work=False)
php("update_option('ews_payroll_absence_days',2,false);")
close(M)
check('an absent day deducts 2: one day at work never leaves them owing more than none', pay(M)['net'] == 0.0 and fix(DAY) == [], (pay(M), q("SELECT * FROM {p}ews_pay_adjustments")))
reopen(M)
page = text(adm.req(PAY + '&month=%s&employee=%d' % (M, E))[1])
check('...and the open month says what was not deducted', pay(M)['net'] == 0.0 and pay(M)['no_attendance'] is None and pay(M)['over_salary'] > 0 and 'Not deducted' in page, page[-1200:])
M, N, O = seed(9000, work=False)
close(M)
# The payslip as the version before made it: absent days taken off, none of the new keys.
php(CALL + "$r=$wpdb->get_row(\"SELECT * FROM {$p}ews_payslips WHERE employee_id=%d\");$d=json_decode($r->data,true);$z=$d['pay']['no_attendance']['amount'];unset($d['pay']['no_attendance'],$d['pay']['before_advance'],$d['pay']['advance']);$d['pay']['net']=$z;$d['pay']['total_deductions']-=$z;$wpdb->update($p.'ews_payslips',['net'=>$z,'data'=>wp_json_encode($d)],['id'=>$r->id]);" % E)
check('a month closed before the rule: the corrected day only, not the salary it never knew of', fix(DAY) == [(N, 'bonus', 300.0)], q("SELECT * FROM {p}ews_pay_adjustments"))
st, body = adm.req(PAY + '&month=%s&employee=%d' % (M, E))[:2]
head, pdf, xls = files(M)
check('...its PDF and Excel still open', head == b'%PDF-' and (pdf is None or ('Net pay' in pdf and 'No attendance' not in pdf)) and 'Warning' not in xls and 'No attendance this month' not in xls and 'Emp One' in xls, (head, xls[:300]))
check('...its payslip still opens', st == 200 and 'Net pay' in body and 'Warning' not in body and 'No attendance this month' not in body, st)
php("update_option('ews_payroll_employee_view',1,false);")
check('...and My Pay', 'Warning' not in emp.req('/app/?ews_view=pay&month=' + M)[1])

# ------------------------------------------------------------------ one's own pay
M, N, O = seed(9000)
php(PEOPLE + """foreach(['nbzfin','nbzboss'] as $l){$u=new WP_User(wp_create_user($l,$l.'pass',$l.'@example.com'));$u->set_role($l==='nbzfin'?'subscriber':'ews_administrator');foreach(['ews_manage_payroll','ews_manage_employees'] as $c)$u->add_cap($c);
    $wpdb->insert($p.'ews_employees',['name'=>$l,'domain_name'=>$l,'email'=>$l.'@example.com','wp_user_id'=>$u->ID,'active'=>1,'attendance_enabled'=>0,'department_id'=>0,'hire_date'=>'2020-01-01']);}
    $wpdb->insert($p.'ews_employees',['name'=>'The Admin','domain_name'=>'theadmin','email'=>'ta@example.com','wp_user_id'=>1,'active'=>1,'attendance_enabled'=>0,'department_id'=>0,'hire_date'=>'2020-01-01']);""")
who = {r['name']: int(r['id']) for r in q("SELECT id,name FROM {p}ews_employees WHERE name IN ('nbzfin','nbzboss','The Admin')")}


def own(s, eid):
    """The four things one can do to a pay, posted with a nonce of the same person. @return the four answers"""
    php("$wpdb->query(\"DELETE FROM {$p}ews_pay_adjustments WHERE id=900 OR employee_id=%d\");$wpdb->query(\"DELETE FROM {$p}ews_pay_rates WHERE id=900 OR employee_id=%d\");$wpdb->query(\"DELETE FROM {$p}ews_audit_log\");" % (eid, eid))
    php("$wpdb->insert($p.'ews_pay_adjustments',['id'=>900,'employee_id'=>%d,'month'=>'%s','kind'=>'deduction','amount'=>77,'reason'=>'x','created_by'=>1,'created_at'=>current_time('mysql')]);$wpdb->insert($p.'ews_pay_rates',['id'=>900,'employee_id'=>%d,'effective_from'=>'2020-01-01','basic'=>5000,'allowances'=>'[]','note'=>'','created_by'=>1]);" % (eid, M, eid))
    n = lambda a: s.nonce(a)  # noqa: E731
    out = [s.post('ews_payroll_adjust_save', _wpnonce=n('ews_payroll_adjust_save'), employee_id=eid, month=M, kind='bonus', amount='999', reason='mine')[1],
           s.post('ews_payroll_adjust_delete', _wpnonce=n('ews_payroll_adjust_delete'), adjustment_id=900)[1],
           s.post('ews_payroll_rate_save', _wpnonce=n('ews_payroll_rate_save'), employee_id=eid, effective_from='2020-06-01', basic='99999', note='')[1],
           s.post('ews_payroll_rate_delete', _wpnonce=n('ews_payroll_rate_delete'), rate_id=900)[1]]
    return [a.get('payroll_error') or a.get('payroll_saved') for a in out]


def with_nonces(s, login):
    """Nonces of another person's session: a page of theirs prints none for a form they are not offered."""
    tok = [c.value for h in s.op.handlers if hasattr(h, 'cookiejar') for c in h.cookiejar if c.name.startswith('wordpress_logged_in')][0]
    s.nonce = lambda a: php("$_COOKIE[LOGGED_IN_COOKIE]=urldecode('%s');wp_set_current_user(get_user_by('login','%s')->ID);echo wp_create_nonce('%s');" % (tok, login, a))
    return s


fin, boss = with_nonces(Session('nbzfin', 'nbzfinpass'), 'nbzfin'), with_nonces(Session('nbzboss', 'nbzbosspass'), 'nbzboss')
with_nonces(adm, 'admin')
state = "SELECT (SELECT GROUP_CONCAT(id,':',amount) FROM {p}ews_pay_adjustments WHERE employee_id=%d) a,(SELECT GROUP_CONCAT(id,':',basic) FROM {p}ews_pay_rates WHERE employee_id=%d) r"
for s, n in ((fin, 'nbzfin'), (boss, 'nbzboss')):
    r = own(s, who[n])
    left = q(state % (who[n], who[n]))[0]
    check('%s: refused on their own salary, bonus and deduction, and nothing is written' % n, r == ['self'] * 4 and left == {'a': '900:77.00', 'r': '900:5000.00'} and not q("SELECT id FROM {p}ews_audit_log WHERE action LIKE 'pay%%'"), (r, left))
php("$wpdb->insert($p.'ews_pay_rates',['employee_id'=>%d,'effective_from'=>'2020-01-01','basic'=>5000,'allowances'=>'[]','note'=>'','created_by'=>1]);" % who['nbzfin'])
page = fin.req(PAY + '&month=%s&employee=%d' % (M, who['nbzfin']))[1]
check('...their own page says why, with no form', 'This is your own pay.' in text(page) and 'ews_payroll_adjust_save' not in page and 'ews_payroll_adjust_delete' not in page, text(page)[-900:])
page = fin.req(PAY + '&tab=salaries')[1]
check('...and Salaries does not offer them, but offers the others', not re.search(r'<option value="%d"' % who['nbzfin'], page) and re.search(r'<option value="%d"' % E, page) and 'you cannot enter your own salary' in text(page), text(page)[-900:])
r = own(fin, E)
check('for somebody else it works, with no mark', r == ['adjustment', 'adjustment_removed', 'rate', 'deleted'] and not log('pay_own_change'), (r, log('pay_own_change')))
r = own(adm, who['The Admin'])
m = log('pay_own_change')
check('an administrator may, and each of the four is marked, without the amount', r == ['adjustment', 'adjustment_removed', 'rate', 'deleted'] and len(m) == 4 and all(int(x['entity_id']) == who['The Admin'] for x in m) and '99' not in str([x['details'] for x in m]), (r, m))
check('...and their page says so', 'The Audit Log will mark' in text(adm.req(PAY + '&month=%s&employee=%d' % (M, who['The Admin']))[1]))
r = own(adm, E)
check('an administrator on somebody else: no mark', r[0] == 'adjustment' and not log('pay_own_change'), r)

# ------------------------------------------------------------------ paid back another way
M, N, O = seed(9000)
A = advance([N, O, later(O, 1), later(O, 2)], 750)
TODAY = php("echo current_time('Y-m-d');")
close(N)
base = rows()
mark = 'name="advance_id" value="%d"' % A


def repaid(s=adm, **k):
    return press(s, ADV, 'ews_advance_repaid', mark, **{'amount': '100', 'paid_on': TODAY, 'paid_method': 'cash', 'paid_note': 'in hand', **k})


for what, k, code in (('too much', {'amount': '2250.01'}, 'repaid_more'), ('nothing', {'amount': '0'}, 'repaid_amount'), ('a minus', {'amount': '-5'}, 'repaid_amount'), ('no number', {'amount': 'abc'}, 'repaid_amount'), ('infinite', {'amount': '1e999'}, 'repaid_amount'),
                      ('tomorrow', {'paid_on': '2099-01-01'}, 'repaid_date'), ('before it was paid', {'paid_on': '2019-12-31'}, 'repaid_date'), ('no day', {'paid_on': '2026-02-31'}, 'repaid_date'), ('a stale page', {'left': '2250.01'}, 'left_changed'), ('no page', {'once': 'x'}, 'left_changed')):
    qs = repaid(**k)
    check('refused: ' + what, qs.get('adv_error') == code and rows() == base and not q("SELECT id FROM {p}ews_advance_repayments"), qs)
f = form(adm, ADV, 'ews_advance_repaid', mark)[0]
twice = [adm.post('ews_advance_repaid', **f, amount='1000', paid_on=TODAY, paid_method='transfer', paid_note='in hand')[1] for _ in (1, 2)]
s = shape()
check('a part: from the last instalment back, once, although pressed twice', [t.get('adv_done') for t in twice] == ['repaid'] * 2 and len(q("SELECT id FROM {p}ews_advance_repayments")) == 1 and s == [(1, N, 750.0, 1), (2, O, 750.0, 0), (3, later(O, 1), 250.0, 2), (3, later(O, 1), 500.0, 0), (4, later(O, 2), 750.0, 2)], (twice, s))
note = q("SELECT title,message FROM {p}ews_notifications WHERE title LIKE '%advance%' ORDER BY id")
check('the employee is told, once', len(note) == 1 and 'was recorded' in note[0]['title'] and 'EGP' not in note[0]['message'], note)
check('the Audit Log has it, without the amount', len(log('advance_repaid')) == 1 and '1,000' not in log('advance_repaid')[0]['details'] and 'transfer' in log('advance_repaid')[0]['details'], log('advance_repaid'))
page = text(adm.req(ADV)[1])
check('Advances shows it', '1,000 EGP paid back another way' in page and '1 of 4 taken' in page and '1,250 EGP' in page and 'in hand' in page, page[-2000:])
check('the next payslip has its usual instalment', pay(O)['advance'] == {'due': 750, 'taken': 750, 'left': 0, 'open': []}, pay(O)['advance'])
i = [r for r in rows() if int(r['taken_run_id']) > 2000000000][0]
qs = adm.post('ews_advance_move', _wpnonce=adm.nonce('ews_advance_move_' + i['id']), instalment_id=i['id'])[1]
check('an instalment that was paid back cannot be moved', qs.get('adv_error') == 'repaid_already', qs)
close(O)
reopen(N)
check('a month reopened gives back only its own', (1, N, 750.0, 0) in shape() and sum(1 for r in shape() if r[3] == 2) == 2 and (2, O, 750.0, 1) in shape(), shape())
R = int(q("SELECT id FROM {p}ews_advance_repayments")[0]['id'])
qs = press(adm, ADV, 'ews_advance_repaid_undo', 'value="%d"' % R)
check('undone: open again, joined with its rest', qs.get('adv_done') == 'undone' and shape() == [(1, N, 750.0, 0), (2, O, 750.0, 1), (3, later(O, 1), 750.0, 0), (4, later(O, 2), 750.0, 0)] and len(log('advance_repaid_undone')) == 1, (qs, shape()))
note = q("SELECT title FROM {p}ews_notifications WHERE title LIKE '%taken back%'")
page = adm.req(ADV)[1]
check('...the employee is told, and the line stays, crossed out, with who did it', len(note) == 1 and 'line-through' in page and 'Undone by admin' in text(page) and 'ews_advance_repaid_undo' not in page, note)
qs = adm.post('ews_advance_repaid_undo', _wpnonce=adm.nonce('ews_advance_repaid_undo_%d' % R), repayment_id=R)[1]
check('undoing it twice changes nothing more', qs.get('adv_done') == 'undone' and len(log('advance_repaid_undone')) == 1, qs)
f['once'] = str(uuid.uuid4())
qs = repaid(amount='1500')
check('missed first: the month that is closed no more is not "missed", the last ones go', qs.get('adv_done') == 'repaid' and [r[3] for r in shape()] == [0, 1, 2, 2], shape())
php("$wpdb->insert($p.'ews_payroll_runs',['month'=>'%s','employees'=>0,'total_net'=>0,'currency'=>'EGP','closed_by'=>1]);" % N)
qs = repaid(amount='750')
check('all of it: the advance is done, and another may be asked for', qs.get('adv_done') == 'repaid' and all(r[3] for r in shape()) and form(adm, ADV, 'ews_advance_repaid', mark)[0] == {} and json.loads(php(CALL + "echo wp_json_encode($f('advance_rows',%d)[0]['state']);" % E)) == 'done', (qs, text(form(adm, ADV, 'ews_advance_repaid', mark)[1]), php(CALL + "echo wp_json_encode($f('advance_rows',%d));" % E)))
# The part of an instalment that a month took, with the rest paid back in two goes: the same number three times.
M, N, O = seed(1000)
A = advance([M], 1500)
mark = 'name="advance_id" value="%d"' % A
close(M)
first = rows()
repaid(amount='200'), repaid(amount='300', paid_method='transfer')
check('the rest of a part, paid back in two goes', shape() == [(1, M, 200.0, 2), (1, M, 300.0, 2), (1, M, 1000.0, 1)], shape())
x = json.loads(php(CALL + "echo wp_json_encode($f('advance_rows',%d)[0]);" % E))
check('...which is one instalment, taken, and nothing left', [x[k] for k in ('state', 'taken', 'count', 'left', 'part', 'repaid')] == ['done', 1, 1, 0, 0, 500], x)
for r in q("SELECT id FROM {p}ews_advance_repayments ORDER BY id"):
    press(adm, ADV, 'ews_advance_repaid_undo', 'value="%s"' % r['id'])
check('...both undone, the oldest first: one row again', [(r['seq'], r['amount'], r['taken_run_id']) for r in rows()] == [(r['seq'], r['amount'], r['taken_run_id']) for r in first], rows())
repaid(amount='200')
reopen(M)
check('reopened while a part was paid back: the rest is one, the payment stays', shape() == [(1, M, 200.0, 2), (1, M, 1300.0, 0)], shape())
press(adm, ADV, 'ews_advance_repaid_undo')
check('...and undone after it: the planned instalment', shape() == [(1, M, 1500.0, 0)], shape())

# The rest of a part moved to the end, taken there by another month, then the first month reopened.
M, N, O = seed(1000)
A = advance([M, N], 1500)
close(M)
i = [r for r in rows() if float(r['amount']) == 500.0][0]
qs = adm.post('ews_advance_move', _wpnonce=adm.nonce('ews_advance_move_' + i['id']), instalment_id=i['id'], instalment_month=i['month'])[1]
check('the rest of a part can be moved to the end', qs.get('adv_done') == 'moved' and (1, O, 500.0, 0) in shape(), (qs, shape()))
reopen(M)
check('...and the month reopened: both parts stay, each in its month, and count as one instalment', shape() == [(1, M, 1000.0, 0), (1, O, 500.0, 0), (2, N, 1500.0, 0)] and '0 of 2 taken' in text(adm.req(ADV)[1]), rows())

# ------------------------------------------------------------------ who may
php("""$wpdb->query("DELETE FROM {$p}ews_salary_advances");$wpdb->query("DELETE FROM {$p}ews_advance_instalments");foreach(['nbzfin'] as $l){$u=get_user_by('login',$l);if($u)$u->add_cap('ews_manage_payroll');}""")
fa, aa, ea = advance([O], 500, who['nbzfin']), advance([O], 500, who['The Admin']), advance([O], 500)


def direct(s, aid, **k):
    return s.post('ews_advance_repaid', **{**dict(_wpnonce=s.nonce('ews_advance_repaid_%d' % aid), advance_id=aid, amount='100', left='500.00', paid_on=TODAY, paid_method='cash', once=str(uuid.uuid4())), **k})[1]


check('nobody records their own, an administrator neither', direct(fin, fa).get('adv_error') == 'self' and direct(adm, aa).get('adv_error') == 'self' and not [r for r in shape() if r[3]], shape())
page = fin.req(ADV)[1]
check('...and is not offered it, but the others', 'name="advance_id" value="%d"' % fa not in page and 'name="advance_id" value="%d"' % ea in page)
with_nonces(emp, 'emp1')
check('an employee cannot', direct(emp, fa).get('adv_error') == 'access' and not q("SELECT id FROM {p}ews_advance_repayments WHERE advance_id=%d" % fa))
# A month being closed holds the payroll lock and takes the instalment; the payment pressed meanwhile waits, looks again and records nothing.
closing = subprocess.Popen(WP + ['eval', """global $wpdb;$p=$wpdb->prefix;$m=new EWS_Manager_V31_1();$f=new ReflectionMethod($m,'ews_with_lock');$f->setAccessible(true);
$f->invoke($m,'payroll',function()use($wpdb,$p){echo "held\n";flush();sleep(3);$wpdb->query("UPDATE {$p}ews_advance_instalments SET taken_run_id=900 WHERE advance_id=%d");});""" % ea], stdout=subprocess.PIPE, text=True)
held = closing.stdout.readline().strip()
t0 = time.time()
qs = direct(fin, ea)
waited = time.time() - t0
closing.wait()
check('a payment while a month is closing waits for it, and what the month took is not recorded again', held == 'held' and waited > 1.5 and qs.get('adv_error') and 'adv_done' not in qs and not q("SELECT id FROM {p}ews_advance_repayments WHERE advance_id=%d" % ea), (held, waited, qs))
php("$wpdb->query(\"UPDATE {$p}ews_advance_instalments SET taken_run_id=0 WHERE advance_id=%d\");" % ea)
check('payroll records, and only an administrator undoes', direct(fin, ea).get('adv_done') == 'repaid' and 'ews_advance_repaid_undo' not in fin.req(ADV)[1])
R = int(q("SELECT MAX(id) id FROM {p}ews_advance_repayments")[0]['id'])
qs = fin.post('ews_advance_repaid_undo', _wpnonce=fin.nonce('ews_advance_repaid_undo_%d' % R), repayment_id=R)[1]
check('...posted directly, refused', qs.get('adv_error') == 'access' and not q("SELECT id FROM {p}ews_advance_repayments WHERE id=%d AND undone_at IS NOT NULL" % R), qs)
php("$wpdb->insert($p.'ews_advance_repayments',['advance_id'=>%d,'employee_id'=>%d,'amount'=>100,'paid_on'=>'%s','method'=>'cash','recorded_by'=>1,'created_at'=>current_time('mysql'),'once_key'=>wp_generate_uuid4()]);" % (aa, who['The Admin'], TODAY))
R = int(q("SELECT MAX(id) id FROM {p}ews_advance_repayments")[0]['id'])
qs = adm.post('ews_advance_repaid_undo', _wpnonce=adm.nonce('ews_advance_repaid_undo_%d' % R), repayment_id=R)[1]
check('...and not on their own', qs.get('adv_error') == 'self', qs)
php("update_option('ews_feature_advances',0,false);")
check('advances off: refused', direct(adm, ea, left='400.00').get('adv_error') == 'access')

# ------------------------------------------------------------------ the update, from the version before
php("$wpdb->query(\"DROP TABLE {$p}ews_advance_repayments\");update_option('ews_schema_version','3.31.225',false);")
adm.req(PAY)
check('the table is made by the update', len(q("SHOW TABLES LIKE '{p}ews_advance_repayments'")) == 1 and php("$f=new ReflectionMethod('EWS_Manager_V31_1','ews_schema_target');$f->setAccessible(true);echo get_option('ews_schema_version')===$f->invoke(new EWS_Manager_V31_1())?'same':'not';") == 'same')
print(f'{sum(results)} / {len(results)}')
sys.exit(0 if all(results) else 1)
