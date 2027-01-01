"""A change approved or made after its payroll month was closed: the difference goes to an open month (3.31.235, issue #123, docs/tasks/leave-closed-month.md).

Pins, for a leave (app, two levels, Requests Hub, HR's own record), a cancelled leave, overtime, early leave and Sign In / Out added, edited, moved or reset by hand:
the closed payslip stays as it was, and the difference is one adjustment in the first open month after it; what is said before and after, with no amount for
anybody outside Payroll; HR asked before saving, and asked again when the closed months changed; the employee told; a second press adds nothing; the month reopened
takes everything back; the lock of closing a month busy: nothing saved; a vacation request from before version 3: refused; a month that is open: nothing added.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_leave_closed_month.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, emp1/emp1pass) at http://127.0.0.1:8080. Wipes Workforce One test data; never run against a real site.
"""
import atexit, html, json, os, re, subprocess, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import HERE, WP, Session, check, ids, php, q, results, site_day, use_utc, wp  # noqa: E402

use_utc()
site_day(900)
wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
E = ids()['eid']
PAY, HUB, LEAVES, TIME = ('/wp-admin/admin.php?page=ews31-' + x for x in ('payroll', 'requests', 'leaves', 'time-report'))
TABLES = "['ews_payslips','ews_payroll_runs','ews_pay_adjustments','ews_pay_rates','ews_salary_advances','ews_advance_instalments','ews_attendance_corrections','ews_time_logs','ews_schedule','ews_audit_log','ews_overtime_requests','ews_early_leave_requests','ews_leave_requests','ews_leave_balances','ews_leave_changes','ews_leave_schedule_snapshots','ews_company_calendar','ews_notifications','ews_approval_requests','ews_approval_steps','ews_break_sessions']"
OPTIONS = "['ews_payroll_day_divisor','ews_payroll_day_base','ews_payroll_absence_days','ews_payroll_max_deduction_days','ews_payroll_currency','ews_payroll_employee_view','ews_payroll_late_mode','ews_shifts','ews_feature_advances','ews_feature_corrections','ews_feature_overtime','ews_feature_leave_return','ews_feature_leave_limits','ews_feature_my_approvals','ews_feature_approvals_overdue_first']"
CALL = "wp_set_current_user(1);$o=new EWS_Manager_V31_1();$f=function($n,...$a)use($o){$m=new ReflectionMethod('EWS_Manager_V31_1',$n);$m->setAccessible(true);return $m->invokeArgs($o,$a);};"
WIPE = "$wpdb->suppress_errors(true);foreach(%s as $t)$wpdb->query(\"DELETE FROM {$p}$t\");foreach(%s as $x)delete_option($x);" % (TABLES, OPTIONS)
NOFLOW = "$wpdb->query(\"DELETE FROM {$p}ews_approval_workflow_steps\");$wpdb->query(\"UPDATE {$p}ews_approval_workflows SET approval_mode='NONE',active=0\");"
atexit.register(lambda: php(WIPE + NOFLOW + "$wpdb->query(\"DELETE FROM {$p}ews_employees WHERE domain_name IN ('cmtwo','cmlead')\");$wpdb->query(\"DELETE FROM {$p}ews_leave_types WHERE name='CM Unpaid'\");require_once ABSPATH.'wp-admin/includes/user.php';foreach(['cmboss','cmlead'] as $n)if($u=username_exists($n))wp_delete_user($u);"))
BOSS = int(php("$u=username_exists('cmboss')?:wp_create_user('cmboss','cmbosspass','cmboss@example.com');(new WP_User($u))->set_role('administrator');echo $u;"))
adm, boss = Session('admin', 'admin'), Session('cmboss', 'cmbosspass')   # the last level is the first one's: two different people, or one press decides both


def seed():
    """Three past months: every working day worked 08:00-16:00, but the first two of the first one. @return the months, and the working days of each"""
    x = json.loads(php(CALL + "$f('ensure_payroll_schema');$f('ensure_advances_schema');$f('ensure_corrections_schema');$f('ensure_leave_schema');$f('ensure_overtime_schema');" + WIPE + NOFLOW + r"""
        update_option('ews_working_days',[0,1,2,3,4],false); update_option('ews_working_hours',['start'=>'08:00','normal_until'=>'10:00','end'=>'16:00'],false); update_option('ews_grace_period',10,false); update_option('ews_feature_breaks',0,false); update_option('ews_feature_overtime',1,false);
        $now=strtotime(current_time('Y-m').'-01'); $m=[]; foreach([-3,-2,-1] as $n)$m[]=gmdate('Y-m',strtotime("$n month",$now)); $e=%d; $work=[];
        $wpdb->query("DELETE FROM {$p}ews_employees WHERE domain_name='cmtwo'"); $wpdb->insert($p.'ews_employees',['name'=>'Two CM','domain_name'=>'cmtwo','email'=>'cmtwo@example.com','active'=>1,'attendance_enabled'=>1]); $two=(int)$wpdb->insert_id;
        foreach([$e,$two] as $who){ for($t=strtotime($m[0].'-01');$t<$now;$t+=86400){ if((int)gmdate('w',$t)>4)continue; $d=gmdate('Y-m-d',$t); $wpdb->insert($p.'ews_schedule',['employee_id'=>$who,'work_date'=>$d,'status'=>'Office']);
            if($who===$e)$work[substr($d,0,7)][]=$d; if($who===$e && substr($d,0,7)===$m[0] && count($work[$m[0]])<3)continue;
            foreach(['sign_in'=>'08:00:00','sign_out'=>'16:00:00'] as $k=>$h)$wpdb->insert($p.'ews_time_logs',['employee_id'=>$who,'user_id'=>0,'work_date'=>$d,'event_type'=>$k,'event_at'=>"$d $h",'scheduled_status'=>'Office','location_status'=>'office']); }
          $wpdb->insert($p.'ews_pay_rates',['employee_id'=>$who,'effective_from'=>'2020-01-01','basic'=>9000,'allowances'=>'[]','note'=>'','created_by'=>1]); }
        $wpdb->query("UPDATE {$p}ews_leave_types SET active=1,deduct_balance=1,annual_entitlement=21,paid_percent=100 WHERE name='Annual Leave'");
        if(!$wpdb->get_var("SELECT id FROM {$p}ews_leave_types WHERE name='CM Unpaid'"))$wpdb->insert($p.'ews_leave_types',['name'=>'CM Unpaid','active'=>1,'deduct_balance'=>0,'annual_entitlement'=>0,'paid_percent'=>0]);
        echo wp_json_encode([$m,$work,$two]);""" % E).splitlines()[-1])
    return x


def form(sess, path, *has):
    """The first form of a page with all of `has` in it: its hidden fields. None when there is none."""
    page = sess.req(path)[1]
    for f in re.findall(r'<form.*?</form>', page, re.S):
        if all(h in f for h in has):
            return {html.unescape(k): html.unescape(v) for k, v in re.findall(r'<input[^>]*type="hidden"[^>]*name="([^"]+)"[^>]*value="([^"]*)"', f)}
    return None


def text(page):
    return html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', re.sub(r'<(script|style).*?</\1>', ' ', page, flags=re.S))))


def send(sess, fields, **more):
    """Posts the fields of a form. @return what the link back says"""
    fields = dict(fields, **more)
    return sess.post(fields.pop('action'), **fields)[1]


def after(sess=None):
    """What the page the last post goes to says."""
    s = sess or adm
    return text(s.req(re.sub(r'^https?://[^/]+', '', s.last_location).split('#')[0])[1])


def press(action, month):
    seen = re.search(r'name="seen" value="([^"]+)"', adm.req(PAY + '&month=' + month)[1])   # "I have looked at them"
    return send(adm, form(adm, PAY + '&month=' + month, 'value="%s"' % action) or {'action': action}, month=month, **({'seen': html.unescape(seen.group(1))} if seen else {}))


close = lambda m: press('ews_payroll_close', m)  # noqa: E731
reopen = lambda m: press('ews_payroll_reopen', m)  # noqa: E731


def net(month, who=None):
    return round(float(php(CALL + "$r=$f('payroll_run','%s');foreach($r?$f('payroll_payslips',(int)$r->id):$f('payroll_month','%s') as $x)if((int)($x['employee']->id??$x['employee_id']??0)===%d)echo $x['pay']['net'];" % (month, month, who or E))), 2)


def leave(a, b, kind='Annual Leave', levels=False):
    """A leave waiting for a decision, as if asked for before its days. @return its id"""
    return int(php(CALL + "$t=$wpdb->get_row(\"SELECT * FROM {$p}ews_leave_types WHERE name='%s'\");$n=count(\\WorkforceOne\\Leave\\WorkingDays::dates('%s','%s',[0,1,2,3,4],[]));$bal=$f('ensure_leave_balance',%d,(int)$t->id,(int)substr('%s',0,4));"
        "$wpdb->insert($p.'ews_leave_requests',['employee_id'=>%d,'leave_type_id'=>$t->id,'balance_id'=>$bal?(int)$bal->id:null,'start_date'=>'%s','end_date'=>'%s','requested_days'=>$n,'reason'=>'x','status'=>'Pending','requested_by'=>1,'requested_at'=>current_time('mysql')]);$id=(int)$wpdb->insert_id;"
        "if($bal && (int)$t->deduct_balance)$wpdb->query(\"UPDATE {$p}ews_leave_balances SET pending=pending+$n WHERE id=\".(int)$bal->id);%s echo $id;"
        % (kind, a, b, E, a, E, a, b, "$r=$f('approval_start','vacation','leave',$id,%d);if(is_wp_error($r))echo $r->get_error_message();" % E if levels else '')).split()[-1])


def levels(key):
    php("$w=(int)$wpdb->get_var(\"SELECT id FROM {$p}ews_approval_workflows WHERE workflow_key='%s'\");$wpdb->update($p.'ews_approval_workflows',['approval_mode'=>'LEVEL_2','active'=>1],['id'=>$w]);foreach([1=>%d,2=>1] as $i=>$who)$wpdb->insert($p.'ews_approval_workflow_steps',['workflow_id'=>$w,'step_order'=>$i,'step_type'=>'APPROVAL','resolver_type'=>'SPECIFIC_USER','resolver_value'=>(string)$who,'required'=>1,'active'=>1]);" % (key, BOSS))


def request(table, **row):
    """An overtime or early leave request of emp1, waiting."""
    cols = dict(row, employee_id=E, reason='x', status='Pending')
    return int(php("$wpdb->insert($p.'%s',json_decode('%s',true)+['requested_at'=>current_time('mysql')]);if(!$wpdb->insert_id)echo $wpdb->last_error;echo ' '.$wpdb->insert_id;" % (table, json.dumps(cols))).split()[-1])


def hub(kind, i, decision='approve'):
    return send(adm, form(adm, HUB, 'name="request_type" value="%s"' % kind, 'name="request_id" value="%d"' % i), decision=decision)


ADJ = "SELECT id,employee_id,month,kind,amount,reason FROM {p}ews_pay_adjustments ORDER BY id"
shape = lambda: [(a['month'], a['kind'], float(a['amount'])) for a in q(ADJ)]  # noqa: E731
reasons = lambda: [a['reason'] for a in q(ADJ)]  # noqa: E731
status = lambda t, i: q("SELECT status FROM {p}%s WHERE id=%d" % (t, i))[0]['status']  # noqa: E731
name = lambda m: php("echo gmdate('F Y',strtotime('%s-01'));" % m)  # noqa: E731
told = lambda: [n['message'] for n in q("SELECT message FROM {p}ews_notifications WHERE user_id=%d ORDER BY id" % ids()['uid'])]  # noqa: E731

# ------------------------------------------------------------------ a leave, from the app
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
MN, NN, ON = name(M), name(N), name(O)
WARN = 'The payroll of %s is closed. If you approve, any difference in pay goes to %s.' % (MN, NN)
DONE = 'Approved. The payroll of %s was closed, so the difference in pay was added to %s.' % (MN, NN)
MINE = 'The payroll of %s was closed, so the difference is in your pay for %s.' % (MN, NN)
i = leave(W[0][0], W[0][1])
page = adm.req('/app/?ews_view=vacation')[1]
check('the month is open: nothing is said above the buttons', 'value="ews_vacation_request_respond"' in page and 'data-closed-month' not in page)
close(M)
check('the month closes with two absent days', net(M) == 8400.0, net(M))
page = adm.req('/app/?ews_view=vacation')[1]
check('closed: the approver is told before they decide, above the buttons, with no amount', WARN in text(page) and page.find('data-closed-month') < page.find('value="ews_vacation_request_respond"') and '600' not in text(page), text(page)[-1500:])
f = form(adm, '/app/?ews_view=vacation', 'value="ews_vacation_request_respond"', 'value="%d"' % i)
r = send(adm, f, decision='approve')
said = after()
check('approved: the whole difference is one bonus in the next month', status('ews_leave_requests', i) == 'Approved' and shape() == [(N, 'bonus', 600.0)] and net(M) == 8400.0 and net(N) == 9600.0, (r, shape(), net(M), net(N)))
check('...the words of the row', reasons() == ['Leave #%d (closed month %s)' % (i, M)], reasons())
check('...the page says where it went, without the amount', DONE in said and '600' not in said, said[:1500])
check('...and only once: no link of the page keeps it', r.get('cm_done') == M + '.' + N and not re.search(r'(?:href|action)="[^"]*cm_done', adm.req(re.sub(r'^https?://[^/]+', '', adm.last_location).split('#')[0])[1]), r)
check('the employee is told, without the amount', len(told()) == 1 and MINE in told()[0] and '600' not in told()[0], told())
log = ' '.join(x['action'] + ': ' + x['details'] for x in q("SELECT action,details FROM {p}ews_audit_log"))
check('the Audit Log has the adjustment, without the amount', 'pay_adjustment_added' in log and 'Leave #%d (closed month %s)' % (i, M) in log and '600' not in log, log[-800:])
r = send(adm, f, decision='approve')
check('a second press adds nothing', shape() == [(N, 'bonus', 600.0)], (r, shape()))
r = reopen(M)
said = after()
check('the month reopened takes it back: paid once', r.get('payroll_saved') == 'reopened' and shape() == [] and net(M) == 9000.0 and net(N) == 9000.0, (r, shape(), net(M), net(N)))
check('...and the page says what was taken back', 'The difference of 1 leave was removed from %s' % NN in said, said[-900:])

# ------------------------------------------------------------------ two levels, in My approvals; the next month closed too; rejected; unpaid
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
levels('vacation')
i, j = leave(W[0][0], W[0][0], levels=True), leave(W[0][1], W[0][1], levels=True)
close(M), close(N)
WARN2 = 'The payroll of %s is closed. If you approve, any difference in pay goes to %s.' % (MN, ON)
php("update_option('ews_feature_my_approvals',1,false);update_option('ews_feature_approvals_overdue_first',1,false);")
page = text(boss.req('/app/?ews_view=approvals')[1])
check('My approvals, overdue first: said on the card', page.count(WARN2) == 2, page[:1500])
php("update_option('ews_feature_approvals_overdue_first',0,false);")
page = text(boss.req('/app/?ews_view=approvals')[1])
check('My approvals without it: said too', page.count(WARN2) == 2, page[:1500])
card = lambda n, who=None: form(who or adm, '/app/?ews_view=approvals', 'name="request_id" value="%d"' % n, 'name="approval_step"')  # noqa: E731
send(boss, card(i, boss), decision='approve')
send(boss, card(j, boss), decision='approve')
check('the first level carries nothing', status('ews_leave_requests', i) == 'Pending' and shape() == [], shape())
r = send(adm, card(i), decision='approve')
check('the last level does, to the first open month', status('ews_leave_requests', i) == 'Approved' and shape() == [(O, 'bonus', 300.0)], (r, shape()))
check('...and back in My approvals the decision is said with its months', 'was closed, so the difference in pay was added to %s.' % ON in after(), after()[:900])
send(adm, card(j), decision='reject')
check('a rejected one carries nothing', status('ews_leave_requests', j) == 'Rejected' and len(shape()) == 1, shape())
r = reopen(M)
check('the first month reopens: what it carried is in an open month', r.get('payroll_saved') == 'reopened' and shape() == [], (r, shape()))

# ------------------------------------------------------------------ the Requests Hub; a worked day; unpaid; both months in one leave; a closed later month
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
i, j, k = leave(W[0][5], W[0][5]), leave(W[0][6], W[0][6], 'CM Unpaid'), leave(W[0][-1], W[1][0], 'CM Unpaid')
close(M), close(N)
page = text(adm.req(HUB)[1])
check('the Hub says it on each', page.count(WARN2) == 2 and 'The payroll of %s, %s is closed. If you approve, any difference in pay goes to the first open month after each.' % (MN, NN) in page, page[:2500])
r = hub('leave', i)
check('a paid leave on a day that was worked: no difference, and nothing about pay is said', r == {'page': 'ews31-requests', 'request_notice': 'approved'} and shape() == [], (r, shape()))
r = hub('leave', j)
check('an unpaid one: a deduction', shape() == [(O, 'deduction', 300.0)] and 'difference in pay was added to %s' % ON in after(), (r, shape()))
r = hub('leave', k)
check('a leave over two closed months: one row for each', shape()[1:] == [(O, 'deduction', 300.0)] * 2 and reasons()[1:] == ['Leave #%d (closed month %s)' % (k, m) for m in (M, N)], (shape(), reasons()))
close(O)
r = reopen(M)
check('a later month with a carried row is closed: not reopened, nothing changed', r.get('payroll_error') == 'carried_closed' and len(shape()) == 3, (r, shape()))

# ------------------------------------------------------------------ HR records a leave: asked first
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
annual = int(q("SELECT id FROM {p}ews_leave_types WHERE name='Annual Leave'")[0]['id'])
rec = lambda a, b, **more: send(adm, form(adm, LEAVES, 'value="ews_admin_leave_record"', 'name="reason"', 'required'), employee_id=E, leave_type_id=annual, start_date=a, end_date=b, reason='a private reason', **more)  # noqa: E731
r = rec(W[0][0], W[0][0])
check('an open month: recorded at once, as always', r.get('leave_recorded') == '1' and 'cm_done' not in r and told() == [], (r, told()))
close(M)
r = rec(W[0][1], W[0][1])
said = after()
ASK = 'The payroll of %s is closed. Its payslip stays as it is; any difference in pay goes to %s.'
check('a closed one: HR is asked, and nothing is saved', r.get('leave_limit_ask') == '1' and ASK % (MN, NN) in said and 'over the limit' not in said and shape() == [] and len(q("SELECT id FROM {p}ews_leave_requests")) == 1, (r, said[:1200]))
yes = form(adm, LEAVES + '&leave_limit_ask=1', 'name="closed_yes"')
close(N)
r = send(adm, yes)
yes = form(adm, LEAVES + '&leave_limit_ask=1', 'name="closed_yes"')
check('the next month was closed meanwhile: asked again, with the month after', r.get('leave_limit_ask') == '1' and ASK % (MN, ON) in after() and len(q("SELECT id FROM {p}ews_leave_requests")) == 1, r)
r = send(adm, yes, reason='x')
check('yes: recorded, and carried', r.get('leave_recorded') == '1' and shape() == [(O, 'bonus', 300.0)] and 'Saved. The payroll of %s was closed, so the difference in pay was added to %s.' % (MN, ON) in after(), (r, shape()))
check('the employee is told of this one', len(told()) == 1 and 'was recorded' in told()[0] and 'pay for %s' % ON in told()[0] and '300' not in told()[0], told())
check('the question is gone', 'not recorded yet' not in text(adm.req(LEAVES + '&leave_limit_ask=1')[1]))

# ------------------------------------------------------------------ a leave cancelled after closing
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
a, b = leave(W[0][0], W[0][0]), leave(W[0][5], W[0][5])
c = leave(W[0][1], W[0][1])
for x in (a, b, c):
    hub('leave', x)
close(M)
php("$wpdb->query(\"UPDATE {$p}ews_leave_requests SET cancellation_status='Pending'\");")
page = text(adm.req(HUB)[1])
check('a cancellation says it too', page.count(WARN) == 3, page[:2000])
r = hub('leave_cancellation', a)
check('cancelled, and they did not come: a deduction', shape() == [(N, 'deduction', 300.0)] and reasons() == ['Leave #%d cancelled (closed month %s)' % (a, M)] and 'cm_done' in r, (r, shape(), reasons()))
check('...and the employee is told', len(told()) >= 1 and 'was cancelled' in told()[-1] and MINE in told()[-1], told())
r = hub('leave_cancellation', b)
check('cancelled, and they had worked: no difference', len(shape()) == 1, shape())
php("update_option('ews_feature_leave_return',1,false);")
page = text(adm.req(HUB)[1])
r = hub('leave_cancellation', c)
check('with Leave return on, the days of a closed month stay leave: nothing carried, nothing said', len(shape()) == 1 and WARN not in page and 'cm_done' not in r, (r, shape()))

# ------------------------------------------------------------------ a request from before version 3
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
old = lambda a: int(php("$wpdb->query(\"CREATE TABLE IF NOT EXISTS {$p}ews_vacation_requests (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,employee_id BIGINT UNSIGNED NOT NULL,start_date DATE NOT NULL,end_date DATE NOT NULL,requested_days INT UNSIGNED NOT NULL DEFAULT 0,reason TEXT NULL,status VARCHAR(20) NOT NULL DEFAULT 'Pending',requested_by BIGINT UNSIGNED NOT NULL,reviewed_by BIGINT UNSIGNED NULL,requested_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,reviewed_at DATETIME NULL,PRIMARY KEY(id))\");$wpdb->insert($p.'ews_vacation_requests',['employee_id'=>%d,'start_date'=>'%s','end_date'=>'%s','requested_days'=>1,'reason'=>'x','requested_by'=>1]);echo $wpdb->insert_id;" % (E, a, a)))  # noqa: E731
i, j = old(W[0][0]), old(W[1][0])
close(M)
page = text(adm.req(HUB)[1])
check('the Hub says it cannot be approved there', page.count('This request covers a closed payroll month') == 1, page[:1500])
r = hub('legacy_vacation', i)
check('a vacation request from before version 3 on a closed month is refused, and the page says what to do', status('ews_vacation_requests', i) == 'Pending' and r.get('request_notice') == 'closed_month' and 'Reject it, then record the leave from Leaves.' in after(), r)
r = hub('legacy_vacation', i, 'reject')
check('...it can be rejected', status('ews_vacation_requests', i) == 'Rejected', r)
r = hub('legacy_vacation', j)
check('...and one in an open month approved, as always', status('ews_vacation_requests', j) == 'Approved' and shape() == [], r)
php("$wpdb->query(\"DELETE FROM {$p}ews_vacation_requests\");")

# ------------------------------------------------------------------ overtime and early leave
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
late = W[0][5]
php("foreach(['%s','%s','%s'] as $d)$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='$d 18:00:00' WHERE employee_id=%d AND work_date='$d' AND event_type='sign_out'\");$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='%s 14:00:00' WHERE employee_id=%d AND work_date IN ('%s','%s') AND event_type='sign_out'\");update_option('ews_payroll_late_mode','minutes',false);" % (W[0][5], W[0][6], W[0][7], E, W[0][8], E, W[0][8], W[0][8]))
php("$wpdb->query(\"UPDATE {$p}ews_time_logs SET event_at='%s 14:00:00' WHERE employee_id=%d AND work_date='%s' AND event_type='sign_out'\");" % (W[0][9], E, W[0][9]))
ot = lambda day, a='16:00', b='18:00': request('ews_overtime_requests', overtime_date=day, start_time=a, end_time=b, requested_minutes=120, requested_by=1)  # noqa: E731
el = lambda day: request('ews_early_leave_requests', work_date=day, leave_minutes=120, requested_by=1)  # noqa: E731
o1, o2, o3 = ot(W[0][5]), ot(W[0][6]), ot(W[0][10])
e1, e2 = el(W[0][8]), el(W[0][9])
close(M)
base = net(M)
page = text(adm.req('/app/?ews_view=overtime')[1])
check('the Overtime page says it on each request', page.count(WARN) == 3, page[:1500])
r = send(adm, form(adm, '/app/?ews_view=overtime', 'name="request_id" value="%d"' % o1, 'value="approve"'), decision='approve')
s = shape()
check('overtime that was worked: a bonus in the next month', status('ews_overtime_requests', o1) == 'Approved' and len(s) == 1 and s[0][:2] == (N, 'bonus') and s[0][2] > 0 and net(M) == base and reasons() == ['Overtime #%d for %s (closed month %s)' % (o1, W[0][5], M)], (r, s, reasons()))
check('...the page says it, and the employee hears it', DONE in after() and MINE in told()[-1] and str(int(s[0][2])) not in told()[-1], (after()[:900], told()))
r = hub('overtime', o2)
check('from the Hub: the same', shape()[1:] == [s[0]] and DONE in after() and len([t for t in told() if MINE in t]) == 2, (r, shape(), told()))
r = send(adm, form(adm, '/app/?ews_view=overtime', 'name="request_id" value="%d"' % o3, 'value="approve"'), decision='approve')
check('overtime that was not worked: approved, and nothing carried or said', status('ews_overtime_requests', o3) == 'Approved' and len(shape()) == 2 and 'cm_done' not in r and MINE not in told()[-1], (r, shape()))
page = text(adm.req('/app/?ews_view=vacation')[1])
check('the early leaves waiting say it', page.count(WARN) == 2, page[-1500:])
r = send(adm, form(adm, '/app/?ews_view=vacation', 'value="ews_early_leave_respond"', 'value="%d"' % e1), decision='approve')
s = shape()
check('an early leave: what was deducted comes back', status('ews_early_leave_requests', e1) == 'Approved' and len(s) == 3 and s[2][:2] == (N, 'bonus') and reasons()[2] == 'Early leave #%d for %s (closed month %s)' % (e1, W[0][8], M) and DONE in after() and MINE in told()[-1], (r, s, reasons()))
r = hub('early_leave', e2)
check('from the Hub: the same', shape()[3:] == [s[2]] and DONE in after() and MINE in told()[-1], (r, shape()))
levels('overtime')
php("update_option('ews_feature_my_approvals',1,false);")
o4 = ot(W[0][7])
php(CALL + "$f('approval_start','overtime','overtime_request',%d,%d);" % (o4, E))
send(boss, card(o4, boss), decision='approve')
check('overtime with two levels: nothing at the first', status('ews_overtime_requests', o4) == 'Pending' and len(shape()) == 4, shape())
r = send(adm, card(o4), decision='approve')
check('...and carried at the last', status('ews_overtime_requests', o4) == 'Approved' and len(shape()) == 5 and 'cm_done' in r, (r, shape()))
total = net(M) + net(N)
r = reopen(M)
said = after()
check('reopened: all of it is taken back, and both months together pay the same', shape() == [] and 'The difference of 3 overtime requests and 2 early leave requests was removed from %s' % NN in said and round(net(M) + net(N), 2) == round(total, 2), (r, said[-900:], total, net(M) + net(N)))

# ------------------------------------------------------------------ Sign In / Out by hand
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
day = lambda d: [(x['event_type'], x['event_at'][11:16]) for x in q("SELECT event_type,event_at FROM {p}ews_time_logs WHERE employee_id=%d AND work_date='%s' ORDER BY event_at" % (E, d))]  # noqa: E731
logid = lambda d, k: int(q("SELECT id FROM {p}ews_time_logs WHERE employee_id=%d AND work_date='%s' AND event_type='%s'" % (E, d, k))[0]['id'])  # noqa: E731
blank = form(adm, TIME + '&add_time=1', 'value="ews31_time_save"')


def put(d, kind, at, i=0, who=None, **more):
    return send(adm, blank, employee_id=who or E, work_date=d, event_type=kind, event_at='%sT%s' % (d, at), **({'time_id': i} if i else {}), **more)


def agreed():
    """The yes of the question that is open. @return what the link back says"""
    return send(adm, form(adm, TIME + '&time_ask=1', 'name="closed_yes"') or {'action': 'none'})


SAVED = 'Saved. The payroll of %s was closed, so the difference in pay was added to %s.' % (MN, NN)
r = put(W[0][0], 'sign_in', '08:00')
check('an open month: saved at once, as always', r.get('time_notice') == 'saved' and 'cm_done' not in r and day(W[0][0]) == [('sign_in', '08:00')] and told() == [], (r, told()))
r = put(W[0][0], 'sign_out', '16:00')
close(M)
r = put(W[0][1], 'sign_in', '08:00')
said = after()
check('a closed one: HR is asked, and nothing is saved', r.get('time_ask') == '1' and day(W[0][1]) == [] and ASK % (MN, NN) in said and 'Emp One,' in said and 'Sign In 08:00: not saved yet.' in said and 'Save it anyway' in said, (r, said[:1500]))
r = agreed()
check('yes: saved; the day is not absent any more', r.get('time_notice') == 'saved' and day(W[0][1]) == [('sign_in', '08:00')] and [x[:2] for x in shape()] == [(N, 'bonus')] and SAVED in after(), (r, shape()))
check('the employee is told that it was changed, without the amount', len(told()) == 1 and told()[0].startswith('Your attendance of ') and ' was changed. ' + MINE in told()[0] and '300' not in told()[0], told())
check('the words of the row', reasons() == ['Sign In / Out of %s, change 1 (closed month %s)' % (W[0][1], M)], reasons())
put(W[0][1], 'sign_out', '16:00'), agreed()
n = len(shape())
r = put(W[0][1], 'sign_out', '16:00')
check('a second press of the same is refused as a duplicate', r.get('time_error') == 'duplicate' and len(shape()) == n, (r, shape()))
i = logid(W[0][1], 'sign_in')
put(W[0][1], 'sign_in', '12:00', i), agreed()
s = shape()
check('an edit: its own difference, a deduction', day(W[0][1])[0] == ('sign_in', '12:00') and len(s) == n + 1 and s[-1][1] == 'deduction' and reasons()[-1].startswith('Sign In / Out of %s, change %d' % (W[0][1], n + 1)), (s, reasons()))
put(W[0][1], 'sign_in', '12:00', i), agreed()
check('the same edit again changes nothing', shape() == s, shape())
bonus = lambda rows: round(sum(x[2] if x[1] == 'bonus' else -x[2] for x in rows), 2)  # noqa: E731
reset = lambda d: send(adm, form(adm, TIME + '&start=%s&end=%s' % (d, d), 'value="ews31_time_reset"', 'value="%s"' % d))  # noqa: E731
r = reset(W[0][1])
said = after()
check('Reset Day is asked about too', r.get('time_ask') == '1' and len(day(W[0][1])) == 2 and 'not reset yet. Its Sign In / Out records will be deleted.' in said and 'Reset it anyway' in said, (r, said[:1200]))
r = agreed()
check('...then the day is absent again, and everything carried for it is worth nothing together', r.get('time_reset') == '2' and day(W[0][1]) == [] and bonus(shape()) == 0.0 and SAVED in after(), (r, shape()))
i = logid(W[0][5], 'sign_in')
x = len(shape())
put(W[1][0], 'sign_in', '08:00', i)
r = agreed() if adm.last_location.find('time_ask') > 0 else {}
check('a record moved to an open month that has one already is refused, and nothing carried', len(shape()) == x and len(day(W[0][5])) == 2, (r, shape()))
put(W[0][5], 'sign_in', '08:00', i, who=TWO)
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs WHERE employee_id=%d AND work_date='%s'\");" % (TWO, W[0][5]))
r = put(W[0][5], 'sign_in', '08:00', i, who=TWO)
r = agreed()
s = q(ADJ)[x:]
check('moved to another employee: each has a difference', r.get('time_notice') == 'saved' and {int(a['employee_id']) for a in s} == {E, TWO}, (r, s))
before = (q(ADJ), q("SELECT COUNT(*) c FROM {p}ews_time_logs"))
r = reopen(M)
said = after()
check('reopened: all of them are taken back', r.get('payroll_saved') == 'reopened' and shape() == [] and 'changes of Sign In / Out records was removed from %s' % NN in said, (r, said[-700:]))
put(W[1][5], 'sign_out', '15:00', logid(W[1][5], 'sign_out'))
check('an open month is not asked about', adm.last_location.find('time_notice=saved') > 0 and shape() == [], adm.last_location)

# ------------------------------------------------------------------ a record moved out of a closed month; somebody who left
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs WHERE employee_id=%d AND work_date IN ('%s','%s')\");" % (E, W[1][0], W[2][0]))
close(M)
put(W[2][0], 'sign_in', '08:00', logid(W[0][5], 'sign_in')), agreed()
s = q(ADJ)
check('moved to a day of an open month: only the closed one has a difference', [x[0] for x in day(W[0][5])] == ['sign_out'] and day(W[2][0]) == [('sign_in', '08:00')] and {a['reason'].split('(')[1] for a in s} <= {'closed month %s)' % M}, s)
close(N)
x = len(s)
put(W[1][0], 'sign_in', '08:00', logid(W[0][6], 'sign_in'))
ask = after()
agreed()
s = q(ADJ)[x:]
check('moved to another closed month: both are asked about', ASK % (MN, ON) in ask and ASK % (NN, ON) in ask and day(W[1][0]) == [('sign_in', '08:00')], ask[:1500])
check('...and the day that is not absent any more has its difference', any(a['kind'] == 'bonus' and a['month'] == O and a['reason'].endswith('(closed month %s)' % N) for a in s), s)
php("$wpdb->update($p.'ews_employees',['active'=>0,'last_working_day'=>'%s'],['id'=>%d]);" % (W[0][-1], TWO))
x = len(shape())
put(W[0][5], 'sign_in', '12:00', int(q("SELECT id FROM {p}ews_time_logs WHERE employee_id=%d AND work_date='%s' AND event_type='sign_in'" % (TWO, W[0][5]))[0]['id']), who=TWO), agreed()
check('somebody who left and gets no pay that month: HR is told to settle it by hand', len(shape()) == x + 1 and 'The employee has no pay in %s, so it will not be paid by itself: settle it by hand.' % ON in after(), (shape(), after()[:900]))

# ------------------------------------------------------------------ an approver who is not an administrator; a month nobody came; a leave paid in part
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
php("$wpdb->query(\"DELETE FROM {$p}ews_time_logs WHERE employee_id=%d AND work_date LIKE '%s%%'\");" % (E, M))
LEAD = int(php("$u=username_exists('cmlead')?:wp_create_user('cmlead','cmleadpass','cmlead@example.com');(new WP_User($u))->set_role('subscriber');$wpdb->query(\"DELETE FROM {$p}ews_employees WHERE domain_name='cmlead'\");$wpdb->insert($p.'ews_employees',['name'=>'Lead CM','domain_name'=>'cmlead','email'=>'cmlead@example.com','wp_user_id'=>$u,'active'=>1,'attendance_enabled'=>1]);echo $u;").split()[-1])
levels('vacation')
php("$wpdb->query(\"UPDATE {$p}ews_approval_workflows SET approval_mode='LEVEL_1' WHERE workflow_key='vacation'\");$wpdb->query(\"DELETE FROM {$p}ews_approval_workflow_steps WHERE step_order>1\");$wpdb->query(\"UPDATE {$p}ews_approval_workflow_steps SET resolver_value='%d' WHERE resolver_value='%d'\");update_option('ews_feature_my_approvals',1,false);" % (LEAD, BOSS))
lead = Session('cmlead', 'cmleadpass')
i = leave(W[0][0], W[0][0], levels=True)
close(M)
check('a month nobody saw them in pays nothing', net(M) == 0.0, net(M))
page = text(lead.req('/app/?ews_view=approvals')[1])
r = send(lead, card(i, lead), decision='approve')
said = after(lead)
s = shape()
worth = str(int(s[0][2])) if s else '?'
check('a manager who sees no pay reads the sentence, and never an amount', WARN in page and DONE in said and worth not in said and '{:,}'.format(int(worth) if worth != '?' else 0) not in said, (r, page[:900], said[:900]))
check('one paid day in it: the salary counts again, less the other absent days (owner, 1)', status('ews_leave_requests', i) == 'Approved' and len(s) == 1 and s[0][:2] == (N, 'bonus') and s[0][2] == max(0.0, round(9000 - 300.0 * (len(W[0]) - 1), 2)) and net(M) == 0.0, (s, len(W[0])))
check('...and a manager cannot open Payroll', lead.req(PAY)[0] != 200 and 'ews_payroll' not in lead.req(PAY)[1], lead.req(PAY)[0])
php(NOFLOW + "$wpdb->query(\"UPDATE {$p}ews_leave_types SET paid_percent=75 WHERE name='CM Unpaid'\");$wpdb->query(\"DELETE FROM {$p}ews_pay_adjustments\");")
close(N)
i = leave(W[1][5], W[1][5], 'CM Unpaid')
hub('leave', i)
check('a leave paid 75% on a worked day: a quarter of the day is taken', shape() == [(O, 'deduction', 75.0)], shape())
php("$wpdb->query(\"UPDATE {$p}ews_leave_types SET paid_percent=0 WHERE name='CM Unpaid'\");")

# ------------------------------------------------------------------ a month is being closed right now
(M, N, O), W, TWO = seed()
W = [W[M], W[N], W[O]]
i, j = leave(W[0][0], W[0][0]), ot(W[0][5])
k = el(W[0][6])
close(M)
forms = [form(adm, '/app/?ews_view=vacation', 'value="ews_vacation_request_respond"', 'value="%d"' % i),
         form(adm, '/app/?ews_view=overtime', 'name="request_id" value="%d"' % j, 'value="approve"'),
         form(adm, HUB, 'name="request_type" value="early_leave"', 'name="request_id" value="%d"' % k),
         dict(blank, employee_id=E, work_date=W[0][0], event_type='sign_in', event_at=W[0][0] + 'T08:00')]
# The wait for the lock is 20 seconds: here 1, so that the run is short.
php("@mkdir(WPMU_PLUGIN_DIR);file_put_contents(WPMU_PLUGIN_DIR.'/ews-cm-wait.php','<?php add_filter(\\'query\\',function($q){return preg_replace(\\'/GET_LOCK\\\\(([^)]*), ?20\\\\)/\\',\\'GET_LOCK($1,1)\\',$q);});');")
held = subprocess.Popen(WP + ['eval', CALL + "$f('ews_with_lock','payroll',function(){fwrite(STDOUT,'HELD');sleep(60);},'busy',5);"], stdout=subprocess.PIPE, text=True, env=dict(os.environ))
try:
    held.stdout.read(4)
    got = [(send(adm, f, decision='approve'), after()) for f in forms]
finally:
    held.kill()
    held.wait()
    php("@unlink(WPMU_PLUGIN_DIR.'/ews-cm-wait.php');")
BUSY = 'Payroll is being closed or changed right now. Nothing was saved; try again in a moment.'
check('busy: each says to try again', all(g and BUSY in g[1] for g in got), [(g[0], g[1][:300]) for g in got if g and BUSY not in g[1]])
check('...and nothing was saved', shape() == [] and status('ews_leave_requests', i) == 'Pending' and status('ews_overtime_requests', j) == 'Pending' and status('ews_early_leave_requests', k) == 'Pending' and day(W[0][0]) == [], shape())
send(adm, forms[0], decision='approve')
check('a moment later the same button works', status('ews_leave_requests', i) == 'Approved' and shape() == [(N, 'bonus', 300.0)], shape())

# ------------------------------------------------------------------ an amount nobody can work out: nothing is approved
i = leave(W[0][1], W[0][1])
php("$wpdb->query(\"RENAME TABLE {$p}ews_pay_rates TO {$p}ews_pay_rates_away\");")
try:
    r = hub('leave', i)
    bad = (status('ews_leave_requests', i), len(shape()), r)
finally:
    php("$wpdb->query(\"DROP TABLE IF EXISTS {$p}ews_pay_rates\");$wpdb->query(\"RENAME TABLE {$p}ews_pay_rates_away TO {$p}ews_pay_rates\");")
check('the pay cannot be read: the leave stays pending', bad[:2] == ('Pending', 1), bad)
r = hub('leave', i)
check('...and works when it can', status('ews_leave_requests', i) == 'Approved' and len(shape()) == 2, (r, shape()))

print('\n%d/%d passed' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
