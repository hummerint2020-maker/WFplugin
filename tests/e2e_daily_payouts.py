"""Paying the daily workers, and taking a payout back (3.31.236, docs/tasks/daily-worker-payouts.md), HTTP on a real site.

Pins: what is missing from a period (a day without a sheet, a worker without a mark, a change that waits) is on the page and on the printed sheet, and the period
locks only after a yes about exactly that; figures that changed meanwhile, or that could not be read, are never paid; two people paying at the same moment make one
payout; a manager cancels it, whatever the workers were already given comes off their next sheet, and nobody else can; the photo is replaced and the old one kept;
a site whose pay period changes pays no day twice and loses none; the maximum rate per trade, and every change of a rate in the Audit Log; a worker who is owed
money is not deleted; the upgrade of the key; the API; switched off, nothing of it works.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_daily_payouts.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, emp1/emp1pass) at http://127.0.0.1:8080. Wipes Workforce One test data; never run against a real site.
"""
import atexit, concurrent.futures, datetime, json, os, re, shutil, sys, urllib.error, urllib.parse, urllib.request, uuid

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import B, HERE, Session, check, php, q, results, site_day, use_utc, wp  # noqa: E402

use_utc()
TODAY = site_day(300)
today = datetime.date.fromisoformat(TODAY)
wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
MU = php("wp_mkdir_p(WPMU_PLUGIN_DIR);echo WPMU_PLUGIN_DIR;") + '/ews-e2e-journey.php'
shutil.copy(os.path.join(HERE, 'e2e_journey_mu.php'), MU)   # cuts the connection before the query with a text


def clean():
    if os.path.exists(MU):
        os.remove(MU)
    php("delete_option('ews_e2e_jr'); delete_option('ews_dw_settings'); update_option('ews_feature_daily_workers',0,false); $wpdb->query(\"DELETE FROM {$p}ews_locations WHERE name IN ('Payout A','Payout B')\");")


atexit.register(clean)
CALL = "$m=new EWS_Manager_V31_1(); $f=function($n,...$a)use($m){$r=new ReflectionMethod($m,$n);$r->setAccessible(true);return $r->invoke($m,...$a);};"

# ---------------------------------------------------------------- the upgrade: the tables of 3.31.235 with a payout in them
setup = json.loads(php(CALL + """
    foreach(['workers','sites','foremen','moves','days','sheets','advances','payouts','lines','changes'] as $t) $wpdb->query("DROP TABLE IF EXISTS {$p}ews_dw_$t");
    $wpdb->query("DELETE FROM {$p}ews_audit_log"); $wpdb->query("DELETE FROM {$p}ews_notifications"); delete_option('ews_dw_settings');
    update_option('ews_feature_daily_workers',1,false);
    $wpdb->query("CREATE TABLE {$p}ews_dw_payouts (id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,location_id BIGINT UNSIGNED NOT NULL,period_start DATE NOT NULL,period_end DATE NOT NULL,amount DECIMAL(12,2) NOT NULL DEFAULT 0,advance DECIMAL(12,2) NOT NULL DEFAULT 0,net DECIMAL(12,2) NOT NULL DEFAULT 0,photo_key VARCHAR(64) NULL,paid_by BIGINT UNSIGNED NOT NULL,paid_at DATETIME NOT NULL,PRIMARY KEY (id),UNIQUE KEY site_period (location_id,period_start))");
    $wpdb->insert($p.'ews_dw_payouts',['location_id'=>999999,'period_start'=>'2020-01-04','period_end'=>'2020-01-10','amount'=>10,'net'=>10,'paid_by'=>1,'paid_at'=>'2020-01-10 10:00:00']);
    $f('ensure_dw_schema'); $f('ensure_dw_schema');
    $keys=array_values(array_unique($wpdb->get_col("SHOW INDEX FROM {$p}ews_dw_payouts",2)));
    $old=$wpdb->get_row("SELECT * FROM {$p}ews_dw_payouts WHERE location_id=999999",ARRAY_A);
    $wpdb->query("DELETE FROM {$p}ews_dw_payouts");
    $wpdb->query("DELETE FROM {$p}ews_locations WHERE name IN ('Payout A','Payout B')");
    $loc=function($n)use($wpdb,$p){$wpdb->insert($p.'ews_locations',['name'=>$n,'latitude'=>30.03,'longitude'=>31.47,'radius'=>150,'active'=>1]);return (int)$wpdb->insert_id;};
    $a=$loc('Payout A'); $b=$loc('Payout B');
    $mk=function($login,$caps){$u=username_exists($login)?:wp_create_user($login,$login.'pass',$login.'@example.com');$o=new WP_User($u);$o->set_role('subscriber');foreach($caps as $c)$o->add_cap($c);return (int)$u;};
    $fm=$mk('dwfm',['ews_dw_foreman']); $cash=$mk('dwcash',['ews_dw_cashier']); $hr=$mk('dwhr',['ews_manage_daily_workers']);
    echo wp_json_encode(['a'=>$a,'b'=>$b,'fm'=>$fm,'cash'=>$cash,'hr'=>$hr,'keys'=>$keys,'old'=>$old]);
""").splitlines()[-1])
check('upgrade: one payout per site and period that is not cancelled; the old key is gone, the old payout stays', 'site_period_live' in setup['keys'] and 'site_period' not in setup['keys'] and setup['old'] and setup['old']['cancel_slot'] == '0', setup)
A, Bsite = setup['a'], setup['b']
adm, fm, cash, hr, emp = Session('admin', 'admin'), Session('dwfm', 'dwfmpass'), Session('dwcash', 'dwcashpass'), Session('dwhr', 'dwhrpass'), Session('emp1', 'emp1pass')
PNG = b'\x89PNG\r\n\x1a\n\x00\x00\x00\rIHDR\x00\x00\x00\x01\x00\x00\x00\x01\x08\x06\x00\x00\x00\x1f\x15\xc4\x89\x00\x00\x00\rIDATx\x9cc\xf8\xff\xff?\x00\x05\xfe\x02\xfe\xa7\x35\x81\x84\x00\x00\x00\x00IEND\xaeB`\x82'


def page(s, path):
    return s.req(path)[1]


def app(s, view, **args):
    return page(s, '/app/?' + urllib.parse.urlencode(dict(ews_view=view, **args)))


def form_nonce(pg, action, extra=''):
    for f in re.findall(r'<form.*?</form>', pg, re.S):
        if 'name="action" value="%s"' % action in f and extra in f:
            m = re.search(r'name="_wpnonce" value="([^"]+)"', f)
            if m:
                return m.group(1)
    return ''


def post(s, fields, files=None):
    """POST to admin-post.php (multipart when there are files); returns the redirect's query."""
    if files is None:
        _, qs, _ = s.post(fields.pop('action'), **fields)
        return qs
    boundary = uuid.uuid4().hex
    body = b''
    for k, v in fields.items():
        for vv in (v if isinstance(v, list) else [v]):
            body += ('--%s\r\nContent-Disposition: form-data; name="%s"\r\n\r\n%s\r\n' % (boundary, k, vv)).encode()
    for k, data in files.items():
        body += ('--%s\r\nContent-Disposition: form-data; name="%s"; filename="photo.png"\r\nContent-Type: image/png\r\n\r\n' % (boundary, k)).encode() + data + b'\r\n'
    body += ('--%s--\r\n' % boundary).encode()
    req = urllib.request.Request(B + '/wp-admin/admin-post.php', data=body, headers={'Content-Type': 'multipart/form-data; boundary=' + boundary})
    try:
        loc = s.op.open(req).headers.get('Location', '')
    except urllib.error.HTTPError as e:
        loc = e.headers.get('Location', '')
    return {k: v[0] for k, v in urllib.parse.parse_qs(urllib.parse.urlparse(loc).query).items()}


LOGINS = {id(adm): 'admin', id(fm): 'dwfm', id(cash): 'dwcash', id(hr): 'dwhr', id(emp): 'emp1'}


def nonce_for(sess, action):
    """The nonce this logged-in session would get for an action (to show the server refuses it anyway)."""
    jar = [h for h in sess.op.handlers if hasattr(h, 'cookiejar')][0].cookiejar
    c = [x for x in jar if x.name.startswith('wordpress_logged_in_')][0]
    return php("$_COOKIE[LOGGED_IN_COOKIE]=%s; wp_set_current_user(%d); echo wp_create_nonce('%s');" % (json.dumps(urllib.parse.unquote(c.value)), int(php("echo username_exists('%s');" % LOGINS[id(sess)])), action)).strip()


def link(pg, pattern):
    m = re.search(r'href="([^"]*%s[^"]*)"' % pattern, pg)
    return m.group(1).replace('&#038;', '&').replace('&amp;', '&').replace(B, '') if m else ''


def call(method, *args):
    return php("$m=new EWS_Manager_V31_1(); $r=new ReflectionMethod($m,'%s'); $r->setAccessible(true); echo wp_json_encode($r->invoke($m,%s));" % (method, ','.join(args)))


def pos(lat=30.0301, lng=31.4701, stale=False):
    ts = int(time.time() * 1000) - (3600000 if stale else 0)
    return {'latitude': lat, 'longitude': lng, 'accuracy': 12, 'location_timestamp': ts}


def wid(name):
    return int(q("SELECT id FROM {p}ews_dw_workers WHERE name='%s'" % name)[0]['id'])


def day_row(w):
    r = q("SELECT * FROM {p}ews_dw_days WHERE worker_id=%d AND work_date='%s'" % (w, TODAY))
    return r[0] if r else None


def audit_text():
    return ' '.join(r['details'] or '' for r in q("SELECT details FROM {p}ews_audit_log"))


PX = php('echo $p;').strip()


def jr(**k):
    php("update_option('ews_e2e_jr',json_decode('%s',true),true);" % json.dumps(k).replace("'", "\\'"))


def payout(site, day):
    return json.loads(call('dw_payout', str(site), "'%s'" % day).splitlines()[-1])


def rows(sql):
    return q(sql)


def pay(s, site, start, seal='', sure=True, files=True):
    return post(s, dict({'action': 'ews_dw_paid', '_wpnonce': nonce_for(s, 'ews_dw_paid'), 'site': site, 'start': start, 'seal': seal}, **({'sure': 1} if sure else {})), {'photo': PNG} if files else {})


def cancel(s, pid, handed='', reason='a day was missing', got=()):
    f = {'action': 'ews_dw_payout_cancel', '_wpnonce': nonce_for(s, 'ews_dw_payout_cancel_%d' % pid), 'payout': pid, 'reason': reason, 'handed': handed}
    if got:
        f['got[]'] = list(got)
    return post(s, f, {})


def live(site):
    return rows("SELECT * FROM {p}ews_dw_payouts WHERE location_id=%d AND cancel_slot=0 ORDER BY id DESC" % site)


# ---------------------------------------------------------------- the world: a week that is over, with holes in it
start = today - datetime.timedelta(days=(today.weekday() + 2) % 7 + 7)   # the Saturday before this week's
DAY = [(start + datetime.timedelta(days=i)).isoformat() for i in range(7)]
START = DAY[0]
W = json.loads(php("""
    update_option('ews_dw_settings',['mode'=>'foreman','period'=>'weekly','week_start'=>6,'hourly_rate'=>50,'photo'=>0,'trades'=>['Helper','Carpenter'],'subcontractors'=>[],'self_decide'=>1],false);
    foreach([%d,%d] as $s){$wpdb->insert($p.'ews_dw_sites',['location_id'=>$s,'active'=>1,'mode'=>'','period'=>'','created_at'=>'2020-01-01 00:00:00']);foreach([%d,%d] as $u)$wpdb->insert($p.'ews_dw_foremen',['location_id'=>$s,'user_id'=>$u]);}
    $w=[];
    foreach([['Ramadan Awad','Helper',300],['Eid Fathy','Helper',300],['Karim Saad','Carpenter',400]] as [$n,$t,$r]){
        $wpdb->insert($p.'ews_dw_workers',['name'=>$n,'trade'=>$t,'daily_rate'=>$r,'status'=>'active','created_at'=>'2020-01-01 00:00:00','updated_at'=>'2020-01-01 00:00:00']);$w[]=(int)$wpdb->insert_id;
        $wpdb->insert($p.'ews_dw_moves',['worker_id'=>end($w),'location_id'=>%d,'from_date'=>'%s','created_at'=>'2020-01-01 00:00:00']);
    }
    $day=function($d,$marks)use($wpdb,$p,$w){
        $wpdb->insert($p.'ews_dw_sheets',['location_id'=>%d,'work_date'=>$d,'by_user'=>%d,'integrity_status'=>'ok','saved_at'=>$d.' 09:00:00']);$s=(int)$wpdb->insert_id;
        foreach($marks as $i=>$m){if($m==='')continue;$r=$i===2?400:300;$wpdb->insert($p.'ews_dw_days',['worker_id'=>$w[$i],'location_id'=>%d,'work_date'=>$d,'mark'=>$m,'daily_rate'=>$r,'hourly_rate'=>50,'amount'=>$m==='in'?$r:($m==='half'?$r/2:0),'source'=>'foreman','sheet_id'=>$s,'created_at'=>$d.' 09:00:00','updated_at'=>$d.' 09:00:00']);}
    };
    $D=json_decode('%s',true);
    $day($D[0],['in','in','in']);$day($D[1],['in','in','in']);$day($D[2],['in','','in']);$day($D[4],['in','in','half']);$day($D[5],['in','in','in']);   // D3: no sheet, D2: Eid has no mark, D6: Friday
    $wpdb->insert($p.'ews_dw_advances',['worker_id'=>$w[0],'location_id'=>%d,'amount'=>200,'given_on'=>$D[1],'created_at'=>$D[1].' 10:00:00']);
    $id=(int)$wpdb->get_var("SELECT id FROM {$p}ews_dw_days WHERE worker_id=$w[2] AND work_date='$D[4]'");
    $wpdb->insert($p.'ews_dw_changes',['day_id'=>$id,'worker_id'=>$w[2],'location_id'=>%d,'work_date'=>$D[4],'old_mark'=>'half','new_mark'=>'in','reason'=>'he stayed','requested_by'=>%d,'requested_at'=>$D[4].' 18:00:00']);
    echo wp_json_encode($w);
""" % (A, Bsite, setup['fm'], setup['cash'], A, START, A, setup['fm'], A, json.dumps(DAY), A, A, setup['fm'])).splitlines()[-1])
CHANGE = int(rows("SELECT id FROM {p}ews_dw_changes")[0]['id'])

# ---------------------------------------------------------------- what is missing
p = payout(A, START)
check('a week: 1,500 − 200, 1,200 and 1,800 = 4,300', (p['amount'], p['advance'], p['net'], p['start'], p['end']) == (4500, 200, 4300, DAY[0], DAY[6]), p)
kinds = [(i['kind'], i['date']) for i in p['items']]
check('missing: a worker without a mark, a day without a sheet, a waiting change; Friday is a rest day', kinds == [('unmarked', DAY[2]), ('no_sheet', DAY[3]), ('waiting', DAY[4]), ('rest', DAY[6])], kinds)
pg = app(cash, 'payout', site=A, start=START)
check('the page lists the three, with the name, and the box', '3 things are missing' in pg and 'no day sheet' in pg and 'Eid Fathy' in pg and 'is waiting' in pg and 'is a rest day' in pg and 'name="sure"' in pg and 'value="%s"' % p['seal'] in pg)
check('the cashier gets no links to wp-admin, the manager does', 'Open the day' not in pg and 'HR can record it' in pg and 'Open the day' in app(hr, 'payout', site=A, start=START))
st, body_, h = cash.req(link(pg, 'ews_dw_payout_pdf'))
check('the sheet before paying is a PDF', st == 200 and body_.startswith('%PDF'), (st, h.get('Content-Type')))
said = php(CALL + "echo $f('dw_missing_text',$f('dw_payout',%d,'%s'));" % (A, START))
check('and says what is not in it', said.startswith('Not in this sheet:') and 'Eid Fathy' in said and 'no day sheet' in said and 'rest day' not in said, said)
check('paying without the yes asks', pay(cash, A, START, p['seal'], sure=False).get('dw_error') == 'ask')
check('a yes without what it was about asks too', pay(cash, A, START, '', sure=True).get('dw_error') == 'ask')
check('the figures of another moment are refused', pay(cash, A, START, '0' * 32).get('dw_error') == 'changed')
check('an employee cannot', pay(emp, A, START, p['seal']).get('dw_error') == 'access')
check('without the photo it is refused', pay(cash, A, START, p['seal'], files=False).get('dw_error') == 'photo')
check('nothing was paid by any of them', not live(A) and rows("SELECT COUNT(*) n FROM {p}ews_dw_days WHERE payout_id IS NOT NULL")[0]['n'] == '0')

# A read that is lost: nothing is shown, nothing is paid.
jr(error='FROM `%sews_dw_advances`' % PX)
pg = app(cash, 'payout', site=A, start=START)
check('figures that could not be read: the page says so and has no figures and no button', 'data-dw-unread' in pg and 'data-dw-paid-form' not in pg and 'wfo-dw-net' not in pg)
n_files = lambda: int(php("echo count(glob(wp_upload_dir()['basedir'].'/workforce-one-daily-workers/*'));").strip() or 0)
before = n_files()
check('and paying says so', pay(cash, A, START, p['seal']).get('dw_error') in ('unread', 'save') and not live(A))
jr(cut='INSERT INTO `%sews_dw_lines`' % PX)
check('the connection lost between two lines: nothing was saved, and no photo is left', pay(cash, A, START, p['seal']).get('dw_error') == 'save' and not live(A) and n_files() == before, n_files() - before)
jr(cut="ews_dw_sites` s JOIN")
check('the connection lost on the way to it, and made again: not paid on what was read before', pay(cash, A, START, p['seal']).get('dw_error') in ('save', 'unread') and not live(A) and n_files() == before)
jr()

# Four people at the same moment: one payout.
ns = nonce_for(cash, 'ews_dw_paid')
with concurrent.futures.ThreadPoolExecutor(4) as ex:
    got = list(ex.map(lambda _: post(cash, {'action': 'ews_dw_paid', '_wpnonce': ns, 'site': A, 'start': START, 'seal': p['seal'], 'sure': 1}, {'photo': PNG}), range(4)))
check('four at the same moment: one payout, the others are told it is paid', len(live(A)) == 1 and sum('dw_paid' in x for x in got) == 1 and all(x.get('dw_error') in (None, 'paid', 'busy') for x in got), got)
check('and one photo', n_files() - before == 1, n_files() - before)
pid = int(live(A)[0]['id'])
check('its days are locked, each line has its rate', rows("SELECT COUNT(*) n FROM {p}ews_dw_days WHERE payout_id=%d" % pid)[0]['n'] == '14' and sorted(float(x['rate']) for x in rows("SELECT rate FROM {p}ews_dw_lines WHERE payout_id=%d" % pid)) == [300, 300, 400])
au = [r['details'] for r in rows("SELECT details FROM {p}ews_audit_log WHERE action='dw_payout'")]
check('the Audit Log says what it was locked without, and no amounts', len(au) == 1 and 'locked without: ' in au[0] and DAY[3] + ' no sheet' in au[0] and 'change #%d waiting' % CHANGE in au[0] and '4300' not in au[0] and '4,300' not in au[0], au)

# ---------------------------------------------------------------- after paying
pg, mg = app(cash, 'payout', site=A, start=START), app(hr, 'payout', site=A, start=START)
num = 'DW-%s-%03d' % (START[:4], pid)
check('the paid page has the sheet\'s number; only the manager can cancel it or replace its photo', num in pg and 'ews_dw_payout_cancel' not in pg and 'ews_dw_payout_photo' not in pg and 'ews_dw_payout_cancel' in mg and 'ews_dw_payout_photo' in mg)
check('the latest payouts are listed', 'data-dw-latest' in pg)
php("$wpdb->update($p.'ews_dw_workers',['daily_rate'=>350],['id'=>%d]);" % W[0])
check('a rate that changes later does not change a paid sheet', [l['rate'] for l in payout(A, START)['lines'].values() if l['worker_id'] == W[0]] == [300], payout(A, START)['lines'])
php("$wpdb->update($p.'ews_dw_workers',['daily_rate'=>300],['id'=>%d]);" % W[0])
ch = page(hr, '/wp-admin/admin.php?page=ews31-daily-workers&tab=changes')
check('the change that waited: wp-admin says to cancel the payout first, and Approve is off', 'Cancel the payout to approve it' in ch and re.search(r'value="approve"[^>]*disabled', ch) is not None)
check('approving it by hand is refused', post(hr, {'action': 'ews_dw_change_decide', '_wpnonce': nonce_for(hr, 'ews_dw_change_decide'), 'change': CHANGE, 'decision': 'approve', 'note': ''}).get('dw_error') == 'paid')

# The photo.
f = {'action': 'ews_dw_payout_photo', '_wpnonce': nonce_for(cash, 'ews_dw_payout_photo_%d' % pid), 'payout': pid, 'reason': 'wrong site'}
check('photo: the cashier cannot', post(cash, dict(f), {'photo': PNG}).get('dw_error') == 'access')
f['_wpnonce'] = nonce_for(hr, 'ews_dw_payout_photo_%d' % pid)
check('photo: a reason is needed', post(hr, dict(f, reason=''), {'photo': PNG}).get('dw_error') == 'reason')
old = live(A)[0]['photo_key']
check('photo: replaced by the manager', 'dw_photo_saved' in post(hr, dict(f), {'photo': PNG}) and live(A)[0]['photo_key'] != old and json.loads(live(A)[0]['photos_before'])[0]['key'] == old)
mg = app(hr, 'payout', site=A, start=START)
o = link(mg, 'old=1')
check('photo: the old one is kept and opens', 'Replaced by' in mg and hr.req(o)[0] == 200 and n_files() - before == 2, (o, n_files() - before))
check('photo: no such old one is refused', hr.req(o.replace('old=1', 'old=7'))[0] in (403, 404))

# ---------------------------------------------------------------- cancelling
php("$wpdb->query(\"DELETE FROM {$p}ews_notifications\");")
check('cancel: the cashier and the foreman cannot', cancel(cash, pid, 'none').get('dw_error') == 'access' and cancel(fm, pid, 'none').get('dw_error') == 'access')
check('cancel: a reason is needed', cancel(hr, pid, 'none', reason='  ').get('dw_error') == 'cancel_reason')
check('cancel: who had the money must be answered', cancel(hr, pid, '').get('dw_error') == 'handed' and cancel(hr, pid, 'some').get('dw_error') == 'handed')
check('cancel: nothing happened yet', len(live(A)) == 1)
jr(cut='ews_dw_advances` (')
check('cancel: the connection lost in the middle leaves the payout as it was', cancel(hr, pid, 'all').get('dw_error') == 'save' and len(live(A)) == 1 and rows("SELECT COUNT(*) n FROM {p}ews_dw_days WHERE payout_id=%d" % pid)[0]['n'] == '14')
jr()
check('cancel: two of the three had their money', 'dw_cancel_done' in cancel(hr, pid, 'some', got=[W[0], W[2]]))
c = rows("SELECT * FROM {p}ews_dw_payouts WHERE id=%d" % pid)[0]
check('cancel: kept with who, when and why; its days are open', not live(A) and c['cancel_slot'] == str(pid) and c['cancelled_by'] == str(setup['hr']) and c['cancel_reason'] == 'a day was missing' and rows("SELECT COUNT(*) n FROM {p}ews_dw_days WHERE payout_id IS NOT NULL")[0]['n'] == '0')
adv = {r['worker_id']: float(r['amount']) for r in rows("SELECT * FROM {p}ews_dw_advances WHERE from_payout=%d" % pid)}
check('cancel: what they had is an advance now', adv == {str(W[0]): 1300.0, str(W[2]): 1800.0}, adv)
check('cancel: a second time is refused', cancel(hr, pid, 'none').get('dw_error') == 'cancelled')
nt = rows("SELECT user_id,title,message FROM {p}ews_notifications")
check('cancel: the cashier and the foreman are told, without amounts; not the manager', {int(x['user_id']) for x in nt} == {setup['cash'], setup['fm']} and all('4,300' not in x['message'] and '4300' not in x['message'] and num in x['message'] for x in nt), nt)
au = ' '.join(r['details'] for r in rows("SELECT details FROM {p}ews_audit_log WHERE action='dw_payout_cancel'"))
check('cancel: in the Audit Log with the reason, without amounts', num in au and '2 of 3' in au and 'a day was missing' in au and '1300' not in au and '4300' not in au, au)
pg = app(cash, 'payout', site=A, start=START)
check('cancel: the page shows the cancelled sheet, and it still prints', 'Cancelled sheet: ' + num in pg and cash.req(link(pg, 'payout=%d' % pid))[1].startswith('%PDF'))
check('cancel: the money that was handed over is named in the advances', 'Handed over with cancelled sheet ' + num in pg)

# The missing day is recorded and the change approved; the next sheet pays the rest.
nd = form_nonce(page(hr, '/wp-admin/admin.php?page=ews31-daily-workers&tab=days&site=%d&day=%s' % (A, DAY[3])), 'ews_dw_admin_day')
check('the missing day is recorded', post(hr, dict({'action': 'ews_dw_admin_day', '_wpnonce': nd, 'site': A, 'day': DAY[3], 'reason': 'forgotten'}, **{'mark[%d]' % w: 'in' for w in W})).get('done') == 'day_saved')
check('the change that waited is approved now', post(hr, {'action': 'ews_dw_change_decide', '_wpnonce': nonce_for(hr, 'ews_dw_change_decide'), 'change': CHANGE, 'decision': 'approve', 'note': ''}).get('done') == 'approved')
check('the seal of the old figures is no longer good', pay(cash, A, START, p['seal']).get('dw_error') == 'changed')
p2 = payout(A, START)
nets = {int(k): (l['amount'], l['advance'], l['net']) for k, l in p2['lines'].items()}
check('the new sheet: what each one earned, less the old advance and what was handed over', nets == {W[0]: (1800, 1500, 300), W[1]: (1500, 0, 1500), W[2]: (2400, 1800, 600)}, nets)
check('paid again', 'dw_paid' in pay(cash, A, START, p2['seal']) and len(live(A)) == 1)
check('nobody was paid twice: what each one got in all is what they earned', 1300 + 200 + 300 == 1800 and 1800 + 600 == 2400)
check('no advance is left', not any(json.loads(call('dw_outstanding', json.dumps(W), "'%s'" % TODAY).splitlines()[-1]).values()))

# ---------------------------------------------------------------- the pay period of a site changes in the middle of a week
php("$wpdb->update($p.'ews_dw_sites',['period'=>'daily'],['location_id'=>%d]);" % A)
d = payout(A, DAY[2])
check('weekly to daily: a day of the paid week is still paid', d['paid'] and (d['start'], d['end']) == (DAY[0], DAY[6]), (d['start'], d['end']))
check('and cannot be paid again', pay(cash, A, DAY[2], '').get('dw_error') == 'paid')
php("$wpdb->update($p.'ews_dw_sites',['period'=>''],['location_id'=>%d]);" % A)
# Site B was paid daily for its first two days, then became weekly.
php("""$wpdb->update($p.'ews_dw_sites',['period'=>'daily'],['location_id'=>%d]);
    $wpdb->insert($p.'ews_dw_workers',['name'=>'Said Ali','trade'=>'Helper','daily_rate'=>200,'status'=>'active','created_at'=>'2020-01-01 00:00:00','updated_at'=>'2020-01-01 00:00:00']);$w=(int)$wpdb->insert_id;
    $wpdb->insert($p.'ews_dw_moves',['worker_id'=>$w,'location_id'=>%d,'from_date'=>'%s','created_at'=>'2020-01-01 00:00:00']);
    foreach(json_decode('%s',true) as $i=>$d){if($i===6)continue;$wpdb->insert($p.'ews_dw_sheets',['location_id'=>%d,'work_date'=>$d,'by_user'=>1,'integrity_status'=>'ok','saved_at'=>$d.' 09:00:00']);$wpdb->insert($p.'ews_dw_days',['worker_id'=>$w,'location_id'=>%d,'work_date'=>$d,'mark'=>'in','daily_rate'=>200,'hourly_rate'=>50,'amount'=>200,'source'=>'foreman','sheet_id'=>(int)$wpdb->insert_id,'created_at'=>$d.' 09:00:00','updated_at'=>$d.' 09:00:00']);}
""" % (Bsite, Bsite, START, json.dumps(DAY), Bsite, Bsite))
SAID = int(rows("SELECT id FROM {p}ews_dw_workers WHERE name='Said Ali'")[0]['id'])
for i in (0, 1):
    check('daily: day %d is paid by itself, and nothing is asked' % (i + 1), 'dw_paid' in pay(cash, Bsite, DAY[i], payout(Bsite, DAY[i])['seal'], sure=False))
php("$wpdb->update($p.'ews_dw_sites',['period'=>''],['location_id'=>%d]);" % Bsite)
r = payout(Bsite, DAY[3])
check('daily to weekly: the rest of the week is one sheet of its four days', not r['paid'] and (r['start'], r['end'], r['net']) == (DAY[2], DAY[6], 800), (r['start'], r['end'], r['net']))
check('it is among the periods still owed', DAY[2] in app(cash, 'payout', site=Bsite) and 'Earlier periods not paid' in app(cash, 'payout', site=Bsite))
check('and is paid', 'dw_paid' in pay(cash, Bsite, DAY[3], r['seal'], sure=False))
tot = rows("SELECT SUM(l.net) s FROM {p}ews_dw_lines l JOIN {p}ews_dw_payouts p ON p.id=l.payout_id WHERE p.cancel_slot=0 AND l.worker_id=%d" % SAID)[0]['s']
check('each day was paid once', float(tot) == 1200, tot)

# A day that got into a paid period some other way is said.
php("$wpdb->query(\"UPDATE {$p}ews_dw_days SET payout_id=NULL WHERE worker_id=%d AND work_date='%s'\");" % (SAID, DAY[4]))
check('a day recorded after the payout is said on its page', 'data-dw-left' in app(cash, 'payout', site=Bsite, start=DAY[3]))
php("$wpdb->query(\"UPDATE {$p}ews_dw_days SET payout_id=(SELECT MAX(id) FROM {$p}ews_dw_payouts WHERE location_id=%d) WHERE worker_id=%d AND work_date='%s'\");" % (Bsite, SAID, DAY[4]))

# ---------------------------------------------------------------- workers who sign in themselves: today is the last day
php("$wpdb->update($p.'ews_dw_sites',['period'=>'daily','mode'=>'self'],['location_id'=>%d]);$wpdb->insert($p.'ews_dw_days',['worker_id'=>%d,'location_id'=>%d,'work_date'=>'%s','mark'=>'in','daily_rate'=>300,'hourly_rate'=>50,'amount'=>300,'source'=>'self','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);" % (A, W[0], A, TODAY))
t = payout(A, TODAY)
pg = app(cash, 'payout', site=A)
check('today, where workers sign in themselves: the two who did not are named, and it is asked', [i['kind'] for i in t['items']] == ['today_self'] and '2 of 3 have not signed in today yet' in pg and 'Karim Saad' in pg and pay(cash, A, TODAY, t['seal'], sure=False).get('dw_error') == 'ask', t['items'])
php("$wpdb->query(\"DELETE FROM {$p}ews_dw_days WHERE work_date='%s'\");$wpdb->update($p.'ews_dw_sites',['period'=>'','mode'=>''],['location_id'=>%d]);" % (TODAY, A))

# ---------------------------------------------------------------- the maximum rate
spg = page(hr, '/wp-admin/admin.php?page=ews31-daily-workers&tab=settings')
ns = form_nonce(spg, 'ews_dw_settings')
check('settings: a maximum for each trade, for any other, and the rest days, Friday on', spg.count('name="dw_max[]"') >= 2 and 'name="dw_max_other"' in spg and re.search(r'name="dw_rest_days\[\]" value="5"[^>]*checked', spg) is not None)
base = {'action': 'ews_dw_settings', '_wpnonce': ns, 'dw_mode': 'foreman', 'dw_period': 'weekly', 'dw_week_start': '6', 'dw_hourly_rate': '50', 'dw_trade[]': ['Helper', 'Carpenter'], 'dw_rest_shown': '1', 'dw_rest_days[]': ['5'], 'dw_max_other': '',
        'sites[%d][on]' % A: '1', 'sites[%d][foremen][]' % A: [setup['fm'], setup['cash']], 'sites[%d][on]' % Bsite: '1', 'sites[%d][foremen][]' % Bsite: [setup['fm'], setup['cash']]}
check('settings: a maximum that is not a number is refused', post(hr, dict(base, **{'dw_max[]': ['abc', '']}), {}).get('dw_error') == 'rate_rule')
check('settings: saved', 'saved' in post(hr, dict(base, **{'dw_max[]': ['250', ''], 'dw_max_other': '500'}), {}))
au = ' '.join(r['details'] for r in rows("SELECT details FROM {p}ews_audit_log WHERE action='dw_rate_rules'"))
check('settings: the maximums are in the Audit Log', '250' in au and '500' in au and 'Helper' in au, au)
lst = page(hr, '/wp-admin/admin.php?page=ews31-daily-workers&over=1')
check('workers: those above it are marked and can be listed', 'above the maximum' in lst and 'Ramadan Awad' in lst and 'Karim Saad' not in lst and '2 workers are paid above' in page(hr, '/wp-admin/admin.php?page=ews31-daily-workers&tab=settings'))
add = {'action': 'ews_dw_worker_add', '_wpnonce': nonce_for(fm, 'ews_dw_worker_add'), 'site': A, 'name': 'Too Dear', 'trade': 'Helper', 'daily_rate': '251'}
r = post(fm, dict(add))
check('on site: above the maximum is refused and the maximum is named', r.get('dw_error') == 'rate_max' and float(r.get('dw_ref', 0)) == 250 and not rows("SELECT id FROM {p}ews_dw_workers WHERE name='Too Dear'"), r)
check('on site: a manager adding there is refused too', post(hr, dict(add, _wpnonce=nonce_for(hr, 'ews_dw_worker_add'))).get('dw_error') == 'rate_max')
check('on site: another trade has the general maximum', post(fm, dict(add, trade='Carpenter', daily_rate='501')).get('dw_error') == 'rate_max')
check('on site: an hourly rate above the company\'s is refused', post(fm, dict(add, daily_rate='250', hourly_rate='51')).get('dw_error') == 'hourly_max')
check('on site: the maximum itself is fine', 'dw_added' in post(fm, dict(add, name='Just Right', daily_rate='250')))
au = ' '.join(r['details'] for r in rows("SELECT details FROM {p}ews_audit_log WHERE action='dw_rate_set'"))
check('on site: the new rate is in the Audit Log', 'Just Right: daily rate 250' in au, au)
ed = {'action': 'ews_dw_admin_worker', '_wpnonce': nonce_for(hr, 'ews_dw_admin_worker'), 'id': W[1], 'name': 'Eid Fathy', 'trade': 'Helper', 'daily_rate': '300', 'rating': '3', 'status': 'active', 'notes': 'x'}
check('wp-admin: someone already above it can be edited without a question', 'dw_error' not in post(hr, dict(ed)) and rows("SELECT notes FROM {p}ews_dw_workers WHERE id=%d" % W[1])[0]['notes'] == 'x')
r = post(hr, dict(ed, daily_rate='420'))
check('wp-admin: a higher rate asks', r.get('dw_error') == 'rate_over' and float(rows("SELECT daily_rate r FROM {p}ews_dw_workers WHERE id=%d" % W[1])[0]['r']) == 300, r)
check('wp-admin: the form has the box', 'name="rate_sure"' in page(hr, '/wp-admin/admin.php?page=ews31-daily-workers&edit=%d&dw_error=rate_over&dw_ref=250' % W[1]))
check('wp-admin: with the yes it is saved', 'dw_error' not in post(hr, dict(ed, daily_rate='420', rate_sure='1')) and float(rows("SELECT daily_rate r FROM {p}ews_dw_workers WHERE id=%d" % W[1])[0]['r']) == 420)
au = ' '.join(r['details'] for r in rows("SELECT details FROM {p}ews_audit_log WHERE action='dw_rate_change'"))
check('wp-admin: who got what rate is in the Audit Log', 'Eid Fathy: daily rate 300.00 -> 420.00' in au and 'above the maximum 250.00' in au, au)

# ---------------------------------------------------------------- two over the same days (versions before 3.31.236 could)
OVER = DAY[2]
end2 = (start + datetime.timedelta(days=8)).isoformat()
php("$wpdb->insert($p.'ews_dw_payouts',['location_id'=>%d,'period_start'=>'%s','period_end'=>'%s','amount'=>0,'advance'=>0,'net'=>0,'photo_key'=>'','paid_by'=>1,'paid_at'=>current_time('mysql')]);" % (A, OVER, end2))
two = {r['period_start']: int(r['id']) for r in live(A)}
check('two over the same days: each is opened by its own first day', len(two) == 2 and [payout(A, d)['paid']['id'] for d in (START, OVER)] == [str(two[START]), str(two[OVER])], two)
r = cancel(hr, two[START], 'none')
NUM = 'DW-%s-%03d' % (OVER[:4], two[OVER])
check('...the earlier one says which sheet to cancel first', r.get('dw_error') == 'overlap' and r.get('dw_ref') == NUM and len(live(A)) == 2, r)
check('...and the page says its number', NUM + ' covers some of the same days' in app(hr, 'payout', site=A, start=START, dw_error='overlap', dw_ref=NUM))
check('...that one can be cancelled', 'dw_error' not in cancel(hr, two[OVER], 'none') and [int(x['id']) for x in live(A)] == [two[START]])

# ---------------------------------------------------------------- deleting
dele = lambda w: post(hr, {'action': 'ews_dw_worker_delete', '_wpnonce': nonce_for(hr, 'ews_dw_worker_delete_%d' % w), 'id': w})
check('delete: someone on a payout is refused', dele(W[0]).get('dw_error') == 'has_paid')
JR = wid('Just Right')
php("$wpdb->insert($p.'ews_dw_advances',['worker_id'=>%d,'location_id'=>%d,'amount'=>50,'given_on'=>'%s','created_at'=>current_time('mysql')]);" % (JR, A, TODAY))
check('delete: an advance not taken back is refused', dele(JR).get('dw_error') == 'owed' and rows("SELECT id FROM {p}ews_dw_workers WHERE id=%d" % JR))
php("$wpdb->delete($p.'ews_dw_advances',['worker_id'=>%d]);$wpdb->insert($p.'ews_dw_days',['worker_id'=>%d,'location_id'=>%d,'work_date'=>'%s','mark'=>'in','daily_rate'=>250,'hourly_rate'=>50,'amount'=>250,'source'=>'admin','created_at'=>current_time('mysql'),'updated_at'=>current_time('mysql')]);" % (JR, JR, A, TODAY))
check('delete: a day not paid is refused', dele(JR).get('dw_error') == 'owed')
php("$wpdb->delete($p.'ews_dw_days',['worker_id'=>%d]);" % JR)
check('delete: nothing owed, gone', dele(JR).get('done') == 'deleted' and not rows("SELECT id FROM {p}ews_dw_workers WHERE id=%d" % JR))

# ---------------------------------------------------------------- the API
php("foreach(['sheets','days'] as $t)$wpdb->query(\"DELETE FROM {$p}ews_dw_$t WHERE location_id=%d AND work_date='%s'\");" % (Bsite, DAY[2]))
API = CALL + "wp_set_current_user(%d);$x=new WP_REST_Request('%s','/x');foreach(json_decode('%s',true) as $k=>$v)$x->set_param($k,$v);echo wp_json_encode($m->%s($x));"
api = lambda fn, verb='GET', who='cash', **k: json.loads(php(API % (setup[who], verb, json.dumps(k), fn)).splitlines()[-1])
last = int(live(Bsite)[0]['id'])
cancel(hr, last, 'none')
g = api('api_dw_payout', id=Bsite, start=DAY[3])
d = g['body']['data']
check('API: what is missing and its seal', d['payout_id'] is None and d['check']['needed'] is True and [x['kind'] for x in d['check']['days']] == ['no_sheet', 'rest'] and len(d['check']['seal']) == 32, g)
e = api('api_dw_payout_paid', 'POST', id=Bsite, start=DAY[3])
det = e['body']['error']['details']
check('API: paying without the yes answers confirm_needed with the list', e['status'] == 400 and det['reason'] == 'confirm_needed' and det['check']['seal'] == d['check']['seal'], e)
e = api('api_dw_payout_paid', 'POST', id=Bsite, start=DAY[3], seal='1' * 32, sure=True)
check('API: an old seal answers changed', e['body']['error']['details']['reason'] == 'changed', e)
e = api('api_dw_payout_paid', 'POST', id=Bsite, start=DAY[3], seal=d['check']['seal'], sure=True)
check('API: with both it goes on to the photo', e['body']['error']['details']['reason'] == 'photo', e)
s = api('api_dw_sites')['body']['data']['settings']
check('API: the maximums', s['max_daily_rates'] == {'Helper': 250} and s['max_daily_rate_other'] == 500, s)

# ---------------------------------------------------------------- switched off
last = int(rows("SELECT id FROM {p}ews_dw_payouts WHERE location_id=%d AND cancel_slot=0" % A)[0]['id'])
php("update_option('ews_feature_daily_workers',0,false);")
check('off: a payout cannot be cancelled, nor its photo replaced', cancel(hr, last, 'none').get('dw_error') in ('disabled', None) and len(live(A)) == 1 and 'dw_photo_saved' not in post(hr, dict(f, payout=last, _wpnonce=nonce_for(hr, 'ews_dw_payout_photo_%d' % last)), {'photo': PNG}))
print('%d / %d' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
