"""Load and stress test (owner, 2026-12-08: a CI copy, run only when asked; 500 employees; the morning Sign In rush and the
background jobs; measure first, no pass mark yet). docs/tasks/load-test.md.

1. The company: tests/load/seed.php (N employees, a year of history).
2. Everyone logs in (as their phone already is), then the rush: each person opens the Time page and presses Sign In, arriving at a
   fixed rate. The rate goes up stage by stage (STAGES, people per second) until it breaks: more than 10% errors or the 95th
   percentile over 15 s. Today's Sign Ins are cleared between stages, so every stage is the same morning.
3. The same rush at BG_RATE with the background jobs running at the same time (Smart Nudges' Sign In reminders, WhatsApp sending
   through a fake gateway to N linked numbers, auto attendance, approvals, corrections, office minimum, breaks), each timed.
4. A report: tests/load/report.md and report.json in $OUT (and the CI job summary).

Usage: WP_CLI="wp --path=/path/to/wp" BASE=http://127.0.0.1:8080 OUT=/tmp/load python3 tests/load/run.py
Wipes Workforce One data; never run against a real site.
"""
import concurrent.futures, http.cookiejar, json, os, re, statistics, subprocess, sys, threading, time, urllib.error, urllib.parse, urllib.request

HERE = os.path.dirname(os.path.abspath(__file__))
B = os.environ.get('BASE', 'http://127.0.0.1:8080')
WP = os.environ.get('WP_CLI', 'wp').split()
OUT = os.environ.get('OUT', '/tmp/load')
N = int(os.environ.get('N', '500'))
STAGES = [float(x) for x in os.environ.get('STAGES', '5,10,20,40,80,160').split(',')]
BG_RATE = float(os.environ.get('BG_RATE', '20'))
WORKERS = int(os.environ.get('WORKERS', '300'))
os.makedirs(OUT, exist_ok=True)
LOC = {'latitude': '30.0444', 'longitude': '31.2357', 'accuracy': '20'}
HOOKS = ['ews_smart_nudges_tick', 'ews_whatsapp_tick', 'ews_auto_attendance_tick', 'ews_approvals_tick', 'ews_corrections_tick',
         'ews_office_minimum_tick', 'ews_break_duration_reminder', 'ews_push_deliver']


def wp(*args, env=None):
    r = subprocess.run(WP + list(args), capture_output=True, text=True, env={**os.environ, **(env or {})})
    if r.returncode:
        raise RuntimeError('wp ' + ' '.join(args)[:200] + '\n' + r.stderr[-2000:])
    return r.stdout.strip()


def php(code):
    return wp('eval', 'global $wpdb; $p=$wpdb->prefix; ' + code)


class NoRedirect(urllib.request.HTTPRedirectHandler):
    def redirect_request(self, *a, **k):
        return None


class User:
    def __init__(self, login):
        self.login = login
        self.jar = http.cookiejar.CookieJar()
        self.op = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar), NoRedirect)

    def req(self, path, data=None, timeout=60, profile=''):
        if isinstance(data, dict):
            data = urllib.parse.urlencode(data).encode()
        t = time.perf_counter()
        try:
            r = self.op.open(urllib.request.Request(B + path, data=data, headers={'X-Load-Profile': profile} if profile else {}), timeout=timeout)
            st, body, h = r.status, r.read().decode('utf-8', 'replace'), dict(r.headers)
        except urllib.error.HTTPError as e:
            st, body, h = e.code, e.read().decode('utf-8', 'replace'), dict(e.headers)
        except Exception as e:   # timeouts, refused connections: an error, with no status
            st, body, h = 0, str(e), {}
        return time.perf_counter() - t, st, body, h


def login(u):
    u.req('/wp-login.php')
    dt, st, _, _ = u.req('/wp-login.php', {'log': u.login, 'pwd': 'loadpass', 'testcookie': '1', 'redirect_to': B + '/app/'})
    return dt, any(c.name.startswith('wordpress_logged_in') for c in u.jar)


def sign_in(u, profile=False):
    """Open the Time page, then press Sign In. @return (seconds to open, status, seconds to sign in, status, signed in)"""
    t_open, st_open, page, _ = u.req('/app/?ews_view=time', profile='open' if profile else '')
    nonce = None
    for form in re.findall(r'<form.*?</form>', page, re.S):
        if 'value="ews31_time_event"' in form and 'name="event_type" value="sign_in"' in form:
            m = re.search(r'name="_wpnonce" value="([^"]+)"', form)
            nonce = m.group(1) if m else None
    if not nonce:
        return t_open, st_open, 0.0, 0, False
    t_post, st_post, _, h = u.req('/wp-admin/admin-post.php', dict(LOC, action='ews31_time_event', event_type='sign_in', _wpnonce=nonce,
                                                                     location_timestamp=str(int(time.time() * 1000))), profile='signin' if profile else '')
    return t_open, st_open, t_post, st_post, 'time_success' in h.get('Location', '')


def pct(xs, p):
    if not xs:
        return 0.0
    xs = sorted(xs)
    return xs[min(len(xs) - 1, int(round(p / 100.0 * (len(xs) - 1))))]


def reset_day():
    php("$d=current_time('Y-m-d'); $wpdb->query($wpdb->prepare(\"DELETE FROM {$p}ews_time_logs WHERE work_date=%s\",$d)); wp_cache_flush();")


def rush(users, rate):
    """Everyone once, arriving at `rate` people a second. @return the stage's numbers"""
    reset_day()
    t0 = time.perf_counter() + 1.0
    rows = []

    def one(i, u):
        wait = t0 + i / rate - time.perf_counter()
        if wait > 0:
            time.sleep(wait)
        late = time.perf_counter() - (t0 + i / rate)
        return (late,) + sign_in(u)

    with concurrent.futures.ThreadPoolExecutor(max_workers=min(WORKERS, len(users))) as ex:
        for f in concurrent.futures.as_completed([ex.submit(one, i, u) for i, u in enumerate(users)]):
            rows.append(f.result())
    took = time.perf_counter() - t0
    db = json.loads(php("$d=current_time('Y-m-d'); echo wp_json_encode(['ins'=>(int)$wpdb->get_var($wpdb->prepare(\"SELECT COUNT(*) FROM {$p}ews_time_logs WHERE work_date=%s AND event_type IN ('sign_in','late_sign_in')\",$d)),"
                        "'twice'=>(int)$wpdb->get_var($wpdb->prepare(\"SELECT COUNT(*) FROM (SELECT employee_id FROM {$p}ews_time_logs WHERE work_date=%s AND event_type IN ('sign_in','late_sign_in') GROUP BY employee_id HAVING COUNT(*)>1) x\",$d))]);").splitlines()[-1])
    ok = [r for r in rows if r[5]]
    opens = [r[1] for r in rows if r[2] == 200]
    posts = [r[3] for r in rows if r[4] in (301, 302, 303)]
    total = [r[1] + r[3] for r in ok]
    return {'rate': rate, 'people': len(rows), 'signed_in': len(ok), 'errors': len(rows) - len(ok), 'error_pct': round(100.0 * (len(rows) - len(ok)) / max(1, len(rows)), 1),
            'seconds': round(took, 1), 'achieved_per_s': round(len(ok) / max(0.001, took), 1),
            'open_p50': round(pct(opens, 50), 3), 'open_p95': round(pct(opens, 95), 3), 'open_max': round(max(opens or [0]), 3),
            'signin_p50': round(pct(posts, 50), 3), 'signin_p95': round(pct(posts, 95), 3), 'signin_p99': round(pct(posts, 99), 3), 'signin_max': round(max(posts or [0]), 3),
            'both_p95': round(pct(total, 95), 3), 'start_late_p95': round(pct([r[0] for r in rows], 95), 3),
            'statuses': {str(k): v for k, v in sorted(_count([r[4] for r in rows]).items())},
            'db_sign_ins': db['ins'], 'db_twice': db['twice']}


def _count(xs):
    out = {}
    for x in xs:
        out[x] = out.get(x, 0) + 1
    return out


def background_on():
    """WhatsApp on with a fake gateway and every employee linked, so the jobs have real work (Sign In reminders on WhatsApp)."""
    php("""$o=new EWS_Manager_V31_1(); $r=function($n)use($o){$m=new ReflectionMethod($o,$n);$m->setAccessible(true);return $m;};
        update_option('ews_whatsapp_key',\\WorkforceOne\\Support\\SecretBox::seal('um_live_LOAD'.str_repeat('k',30),$r('whatsapp_secret')->invoke($o,'gateway')),false);
        update_option('ews_whatsapp_gateway',['account_id'=>'acc_1','phone'=>'+201009998887','name'=>'Load'],false);
        $store=$r('whatsapp_store')->invoke($o); $store->ensureSchema(true);
        update_option('ews_whatsapp_tables',1,false); if(get_option('ews_feature_whatsapp',null)===null)add_option('ews_feature_whatsapp',1,'','yes');else update_option('ews_feature_whatsapp',1,true);
        update_option('ews_whatsapp_health',['status'=>'ACTIVE','phone'=>'+201009998887','checked_at'=>time(),'schema'=>2,'first_active'=>time()-60*86400],false);
        update_option('ews_whatsapp_settings',['site_daily'=>2000,'site_per_minute'=>20,'person_daily'=>50,'person_hourly'=>20,'warmup_days'=>0,'quiet_from'=>'00:00','quiet_until'=>'00:00'],false);
        $pol=$r('whatsapp_policy')->invoke($o); $pol['smart_nudge']=1; $pol['signout_reminder']=1; update_option('ews_whatsapp_policy',$pol+['_reminders'=>1],false);
        $i=0; foreach($wpdb->get_col("SELECT wp_user_id FROM {$p}ews_employees") as $uid){ $n=sprintf('+2010%08d',++$i);
            $store->saveContact((int)$uid,['number_sealed'=>\\WorkforceOne\\Support\\SecretBox::seal($n,$r('whatsapp_secret')->invoke($o,'number')),'number_hash'=>$r('whatsapp_number_hash')->invoke($o,$n),'state'=>'confirmed','confirmed_at'=>gmdate('Y-m-d H:i:s')]); }
        echo 'ok';""")


def run_job(hook):
    out = php("$q0=$wpdb->num_queries; $t=microtime(true); do_action('%s'); echo wp_json_encode(['s'=>round(microtime(true)-$t,3),'q'=>$wpdb->num_queries-$q0]);" % hook)
    return json.loads(out.splitlines()[-1])


def main():
    report = {'n': N, 'started': time.strftime('%Y-%m-%d %H:%M:%S'), 'stages': [], 'background': {}}
    print('seeding', N, 'employees …', flush=True)
    report['seed'] = json.loads(wp('eval-file', os.path.join(HERE, 'seed.php'), env={'N': str(N)}).splitlines()[-1])
    print(report['seed'], flush=True)
    users = [User('load%04d' % i) for i in range(1, N + 1)]
    t = time.perf_counter()
    with concurrent.futures.ThreadPoolExecutor(max_workers=32) as ex:
        res = list(ex.map(login, users))
    report['login'] = {'seconds': round(time.perf_counter() - t, 1), 'failed': sum(1 for _, ok in res if not ok), 'p95': round(pct([d for d, _ in res], 95), 3)}
    print('login', report['login'], flush=True)
    users = [u for u, (_, ok) in zip(users, res) if ok]

    # Where one Sign In's time goes (alone, nothing else running), and one Smart Nudges run.
    reset_day()
    sign_in(users[0], profile=True)
    sign_in(users[1])   # warms what a first request fills
    t_open, _, page, _ = users[2].req('/app/?ews_view=time')
    sign_in(users[3], profile=True)   # the profile files are written per name: this one is the steady state
    php("define('SAVEQUERIES',true); $m=['start'=>microtime(true)]; do_action('ews_smart_nudges_tick'); ews_load_profile_write('nudges',$m);")
    report['profile'] = {}
    for name in ('open', 'signin', 'nudges'):   # 'signin' is overwritten by the fourth person's (steady state)
        try:
            report['profile'][name] = json.loads(php("echo file_get_contents(WP_CONTENT_DIR.'/load-profile/%s.json');" % name))
        except Exception as e:
            report['profile'][name] = {'error': str(e)[:200]}
    print('profile', json.dumps(report['profile'], indent=1), flush=True)
    if os.environ.get('PROFILE_ONLY'):
        json.dump(report, open(os.path.join(OUT, 'report.json'), 'w'), indent=1)
        return

    # The rush, faster and faster, until it breaks.
    for rate in STAGES:
        s = rush(users, rate)
        report['stages'].append(s)
        print('stage', json.dumps(s), flush=True)
        if s['error_pct'] > 10 or s['signin_p95'] > 15:
            report['broke_at'] = rate
            break

    # The same morning at BG_RATE with the background jobs running alongside.
    background_on()
    stop = threading.Event()
    jobs = {h: [] for h in HOOKS}

    def loop():
        while not stop.is_set():
            for h in HOOKS:
                if stop.is_set():
                    break
                try:
                    jobs[h].append(run_job(h))
                except Exception as e:   # a job that fails is a finding, not the end of the test
                    jobs[h].append({'s': -1, 'q': 0, 'error': str(e)[:300]})
    bg = threading.Thread(target=loop)
    bg.start()
    time.sleep(3)
    s = rush(users, BG_RATE)
    stop.set()
    bg.join()
    report['with_background'] = s
    for h, xs in jobs.items():
        good = [x for x in xs if x['s'] >= 0]
        report['background'][h] = {'runs': len(xs), 'failed': len(xs) - len(good), 'max_s': max([x['s'] for x in good] or [0]), 'max_queries': max([x['q'] for x in good] or [0]),
                                   'error': next((x['error'] for x in xs if 'error' in x), '')}
    report['whatsapp'] = json.loads(php("echo wp_json_encode(['queued'=>(int)$wpdb->get_var(\"SELECT COUNT(*) FROM {$p}ews_wa_outbox WHERE status='queued'\"),'sent'=>(int)$wpdb->get_var(\"SELECT COUNT(*) FROM {$p}ews_wa_outbox WHERE status='sent'\")]);").splitlines()[-1])
    report['debug_log'] = php("$f=WP_CONTENT_DIR.'/debug.log'; echo is_file($f)?substr_count(file_get_contents($f),'PHP Fatal').' fatal, '.substr_count(file_get_contents($f),'PHP Warning').' warnings, '.substr_count(file_get_contents($f),'WordPress database error').' database errors':'no log';")

    json.dump(report, open(os.path.join(OUT, 'report.json'), 'w'), indent=1)
    md = markdown(report)
    open(os.path.join(OUT, 'report.md'), 'w').write(md)
    if os.environ.get('GITHUB_STEP_SUMMARY'):
        open(os.environ['GITHUB_STEP_SUMMARY'], 'a').write(md)
    print(md)


def markdown(r):
    L = ['# Load test: %d employees (%s)' % (r['n'], r['started']), '',
         'Seed: %(employees)d employees, %(time_logs)d Sign In/Out rows, %(schedule)d schedule days, %(leave_requests)d leaves, %(notifications)d notifications (%(seconds)ss).' % r['seed'],
         'Login of everyone: %(seconds)ss, %(failed)d failed, 95%% under %(p95)ss.' % r['login'], '',
         '## Morning Sign In rush (open the Time page, then Sign In)', '',
         '| arriving / s | signed in | errors | took s | achieved / s | open p50 / p95 | Sign In p50 / p95 / p99 / max | open + Sign In p95 | in the database (twice) |',
         '|---|---|---|---|---|---|---|---|---|']
    for s in r['stages'] + ([dict(r['with_background'], rate='%s + jobs' % r['with_background']['rate'])] if r.get('with_background') else []):
        L.append('| %s | %d / %d | %s%% %s | %s | %s | %s / %s | %s / %s / %s / %s | %s | %d (%d) |' % (
            s['rate'], s['signed_in'], s['people'], s['error_pct'], '' if not s['errors'] else str(s['statuses']), s['seconds'], s['achieved_per_s'],
            s['open_p50'], s['open_p95'], s['signin_p50'], s['signin_p95'], s['signin_p99'], s['signin_max'], s['both_p95'], s['db_sign_ins'], s['db_twice']))
    L += ['', 'Broke at: %s people a second.' % r['broke_at'] if r.get('broke_at') else 'Did not break up to %s people a second.' % (r['stages'][-1]['rate'] if r['stages'] else '-'), '',
          '## Background jobs during the rush', '', '| job | runs | failed | slowest s | most queries |', '|---|---|---|---|---|']
    for h, b in r['background'].items():
        L.append('| %s | %d | %d | %s | %d |%s' % (h, b['runs'], b['failed'], b['max_s'], b['max_queries'], (' ' + b['error'][:120]) if b['error'] else ''))
    L += ['', 'WhatsApp after the rush: %(sent)d sent, %(queued)d waiting.' % r['whatsapp'], 'PHP log: %s.' % r['debug_log'], '']
    for name, pr in (r.get('profile') or {}).items():
        if 'total_ms' not in pr:
            continue
        L += ['## Profile: %s (%s)' % (name, pr['uri']), '', '%s ms, %d queries (%s ms in the database), %s MB. Phases (ms from start): %s' % (
            pr['total_ms'], pr['queries'], pr['db_ms'], pr['memory_mb'], ', '.join('%s %s' % kv for kv in pr['marks_ms'].items())), '',
              '| queries | ms | by caller |', '|---|---|---|'] + ['| %d | %s | %s |' % (v['n'], v['ms'], k.replace('|', '/')[:200]) for k, v in pr['by_caller'].items()] + [
              '', '| queries | ms | by shape |', '|---|---|---|'] + ['| %d | %s | `%s` |' % (v['n'], v['ms'], k.replace('|', '/')[:160]) for k, v in pr['by_shape'].items()] + [
              '', '| ms | slowest queries | by |', '|---|---|---|'] + ['| %s | `%s` | %s |' % (q['ms'], q['sql'].replace('|', '/')[:220], q['by'].replace('|', '/')[-120:]) for q in pr.get('slowest', [])] + ['']
    return '\n'.join(L)


if __name__ == '__main__':
    main()
