"""Behaviour tests for AI on reports with Groq (3.31.176, docs/tasks/ai-groq.md), HTTP on a real site with a fake Groq.

Pins: Gemini stays the default and Groq is never called while it is chosen; Feature Configuration: Groq needs a key to be chosen with
the questions on, a key that is not one is refused, the key is stored sealed (never in plain text), removing it works; a question with
Groq: two calls (pick, explain), the key only in the Authorization header, emails and logins never sent, the box says Groq; a list
longer than 20 is shown whole while the explanation gets 20 rows and displayed_rows; an Arabic "who was absent" is answered as people
with absent > 0 whatever the pick; Groq refusing the key gives Groq's message and the Audit Log keeps Groq's reason; back to Gemini.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_ai_groq.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, emp1/emp1pass) at http://127.0.0.1:8080.
Wipes Workforce One test data; never run against a real site.
"""
import atexit, base64, datetime, json, os, re, sys

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import Session, check, php, q, results, today, wp, HERE  # noqa: E402

wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))

SUNDAY = today - datetime.timedelta(days=(today.weekday() + 1) % 7)
DAY = (SUNDAY - datetime.timedelta(days=6)).isoformat()      # Monday of last week
GROQ = 'gsk_TEST' + 'q' * 40
GEMINI = 'AQ.TEST_' + 'r' * 40

ids = json.loads(php("""
    $eid=(int)json_decode(file_get_contents(getenv('S').'/ids.json'))->eid;
    foreach(['ews_time_logs','ews_schedule','ews_company_calendar','ews_departments','ews_teams','ews_team_members','ews_audit_log'] as $t) $wpdb->query("DELETE FROM {$p}$t");
    foreach(['ews_feature_ai_reports','ews_feature_ai_summary','ews_ai_reports','ews_ai_usage','ews_planner_gemini_key','ews_planner_gemini_model','ews_ai_report_provider','ews_ai_groq_key',
             'ews_e2e_groq_queue','ews_e2e_groq_log','ews_e2e_gemini_log','ews_schedule_types_config','ews_shifts'] as $o) delete_option($o);
    $wpdb->query("DELETE FROM {$wpdb->options} WHERE option_name LIKE '\\_transient%%ews\\_ai\\_chat%%'");
    $wpdb->query("DELETE FROM {$wpdb->usermeta} WHERE meta_key LIKE '%%ews_ai_uses'");
    update_option('ews_working_days',[0,1,2,3,4,5,6],false);
    update_option('ews_working_hours',['start'=>'09:00','normal_until'=>'11:00','end'=>'17:00'],false); update_option('ews_grace_period',10,false);
    $wpdb->query("UPDATE {$p}ews_employees SET active=0 WHERE id<>$eid");
    $wpdb->insert($p.'ews_departments',['name'=>'Ops','code'=>'ops','active'=>1]); $ops=$wpdb->insert_id;
    $wpdb->update($p.'ews_employees',['name'=>'Mona Manager','department_id'=>$ops,'active'=>1,'attendance_enabled'=>1,'email'=>'mona.secret@example.com'],['id'=>$eid]);
    $day='%(day)s';
    $wpdb->insert($p.'ews_schedule',['employee_id'=>$eid,'work_date'=>$day,'status'=>'Office']);
    $wpdb->insert($p.'ews_time_logs',['employee_id'=>$eid,'user_id'=>1,'work_date'=>$day,'event_type'=>'sign_in','event_at'=>$day.' 09:00:00','scheduled_status'=>'Office']);
    // 24 people planned in the office who never came: a list longer than the 20 rows an explanation gets.
    for($i=1;$i<=24;$i++){$dn=sprintf('login_absent%%02d',$i);$wpdb->insert($p.'ews_employees',['name'=>sprintf('Absent %%02d',$i),'domain_name'=>$dn,'email'=>$dn.'.secret@example.com','active'=>1,'attendance_enabled'=>1,'department_id'=>$ops]);
        $wpdb->insert($p.'ews_schedule',['employee_id'=>$wpdb->insert_id,'work_date'=>$day,'status'=>'Office']);}
    echo wp_json_encode(['ops'=>$ops,'mona'=>$eid]);
""" % {'day': DAY}).splitlines()[-1])
php("$d=WPMU_PLUGIN_DIR; if(!is_dir($d)) wp_mkdir_p($d); copy('%s',$d.'/ews-e2e-groq-mu.php');" % os.path.join(HERE, 'e2e_ai_groq_mu.php'))
atexit.register(lambda: php("@unlink(WPMU_PLUGIN_DIR.'/ews-e2e-groq-mu.php');"))

adm = Session('admin', 'admin')
REP = '/app/?ews_view=reports'
FEAT = '/wp-admin/admin.php?page=ews31-features'


def reply(obj, status=200, finish='stop'):
    return {'status': status, 'body': json.dumps({'choices': [{'finish_reason': finish, 'message': {'role': 'assistant', 'content': json.dumps(obj)}}]})}


def queue(*items):
    php("update_option('ews_e2e_groq_queue',json_decode(base64_decode('%s'),true),false); update_option('ews_e2e_groq_log',[],false); update_option('ews_e2e_gemini_log',[],false);"
        % base64.b64encode(json.dumps(list(items)).encode()).decode())


def log(name='ews_e2e_groq_log'):
    out = php("echo wp_json_encode(get_option('%s',[]));" % name).splitlines()
    return json.loads(out[-1]) if out else []


def data_of(req):
    return json.loads(json.loads(req['body'])['messages'][1]['content'])


def form_nonce(page, action):
    for f in re.findall(r'<form.*?</form>', page, re.S):
        if 'name="action" value="%s"' % action in f:
            m = re.search(r'name="_wpnonce" value="([^"]+)"', f)
            if m:
                return m.group(1)
    return None


def ask(text):
    n = form_nonce(adm.req(REP)[1], 'ews_ai_ask')
    st, body, _ = adm.req('/wp-admin/admin-post.php', {'action': 'ews_ai_ask', '_wpnonce': n or 'x', 'text': text, 'ajax': '1'})
    try:
        return st, json.loads(body)
    except ValueError:
        return st, {'raw': body[:200]}


def features(**extra):
    pg = adm.req(FEAT)[1]
    data = {'_wpnonce': form_nonce(pg, 'ews31_features_save'), 'schedule_planner_present': 1, 'sp_office_days': '3', 'sp_prefs': 1, 'sp_rotation': 1,
            'ai_reports_present': 1, 'ai_reports_enabled': 1, 'ai_per_user_day': '100', 'ai_site_day': '500', 'ai_summary_hour': '7', 'ai_report_provider': 'gemini'}
    data.update(extra)
    return adm.post('ews31_features_save', **data)


def opt(name):
    return php("echo (string)get_option('%s','');" % name).strip()


# ------------------------------------------------------------------ Gemini stays the default
features(sp_gemini_key=GEMINI)
fp = adm.req(FEAT)[1]
check('Features: the provider list, Gemini chosen', 'name="ai_report_provider"' in fp and re.search(r'<option value="gemini"\s+selected', fp) is not None and 'name="ai_groq_key"' in fp, '')
check('...nothing about Groq stored', opt('ews_ai_report_provider') in ('', 'gemini') and opt('ews_ai_groq_key') == '')

# ------------------------------------------------------------------ choosing Groq
st, qs, _ = features(ai_report_provider='groq')
check('Groq without a key, with the questions on: refused, nothing saved', qs.get('features_error') == 'ai_groq_required' and opt('ews_ai_report_provider') in ('', 'gemini'), qs)
st, qs, _ = features(ai_report_provider='groq', ai_groq_key='sk-not-groq')
check('a key that is not a Groq key: refused', qs.get('features_error') == 'ai_groq_key' and opt('ews_ai_groq_key') == '', qs)
st, qs, _ = features(ai_report_provider='nobody')
check('an unknown provider: refused', qs.get('features_error') == 'ai_provider', qs)
st, qs, _ = features(ai_report_provider='groq', ai_groq_key=GROQ)
sealed = opt('ews_ai_groq_key')
check('Groq with a key: chosen, the key stored sealed (never in plain text)', opt('ews_ai_report_provider') == 'groq' and sealed != '' and GROQ not in sealed and 'TEST' not in sealed, qs)
fp = adm.req(FEAT)[1]
check('...the page says a key is saved, and never shows it', 'A key is saved' in fp and GROQ not in fp)
pg = adm.req(REP)[1]
check('...the box says Groq', 'Groq explains the figures' in pg and 'Sent to Groq' in pg, '')

# ------------------------------------------------------------------ a question with Groq
queue(reply({'query': 'attendance_totals', 'period': 'custom', 'start': DAY, 'end': DAY}), reply({'answer': '24 employees were absent.'}))
st, j = ask('مين غاب؟')
g = log()
h = j.get('html', '')
check('ask: answered, two calls to Groq, none to Google', st == 200 and j.get('code') == 'ai_ok' and len(g) == 2 and log('ews_e2e_gemini_log') == [], (st, j.get('code'), len(g)))
check('...the key only in the Authorization header', all(r['headers'].get('Authorization') == 'Bearer ' + GROQ and GROQ not in r['body'] and GROQ not in r['url'] for r in g))
check('...the model and JSON answers asked for', all(json.loads(r['body']).get('model') == 'openai/gpt-oss-120b' and json.loads(r['body'])['response_format']['type'] == 'json_schema' for r in g))
d2 = data_of(g[1]) if len(g) == 2 else {}
check('..."who was absent" answered as people with absent > 0 (the pick was totals)', d2.get('filter') == {'metric': 'absent', 'op': 'gt', 'value': 0} and d2.get('rows_total') == 24, (d2.get('filter'), d2.get('rows_total')))
check('...the explanation gets 20 rows and how many are shown (24)', len(d2.get('rows', [])) == 20 and d2.get('displayed_rows') == 24, (len(d2.get('rows', [])), d2.get('displayed_rows')))
check('...the box shows all 24, written by Groq', h.count('Absent ') >= 24 and 'Written by Groq' in h and '24 of 24' in h, '')
blob = json.dumps([r['body'] for r in g])
check('...never sent: emails or logins', 'secret@example.com' not in blob and 'login_' not in blob, '')

# Groq refuses the key: Groq's message, and its reason in the Audit Log.
queue({'status': 401, 'body': json.dumps({'error': {'message': 'Invalid API Key', 'type': 'invalid_request_error'}})})
st, j = ask('Attendance last week?')
check('a refused key: Groq\'s message', j.get('code') == 'ai_key' and 'Groq refused the API key' in j.get('html', ''), j.get('code'))
rows = [r['details'] for r in q("SELECT details FROM {p}ews_audit_log WHERE action='ai_report_ask' ORDER BY id DESC LIMIT 1")]
check('...the Audit Log keeps the model, the status and Groq\'s reason, not the key', rows and 'openai/gpt-oss-120b' in rows[0] and 'HTTP 401' in rows[0] and 'Invalid API Key' in rows[0] and GROQ not in rows[0], rows)

# ------------------------------------------------------------------ back to Gemini, the key removed
st, qs, _ = features(ai_report_provider='gemini', ai_groq_remove=1)
check('back to Gemini, the Groq key removed', opt('ews_ai_report_provider') == 'gemini' and opt('ews_ai_groq_key') == '', qs)
pg = adm.req(REP)[1]
check('...the box says Gemini again, Groq\'s conversation not shown', 'Groq explains' not in pg and 'Written by Groq' not in pg, '')

php("foreach(['ews_feature_ai_reports','ews_ai_reports','ews_planner_gemini_key','ews_ai_report_provider','ews_ai_groq_key','ews_e2e_groq_queue','ews_e2e_groq_log','ews_e2e_gemini_log'] as $o) delete_option($o);")

print(f'{sum(results)} / {len(results)}')
sys.exit(0 if all(results) else 1)
