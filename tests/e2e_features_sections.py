"""Feature Configuration saved one section at a time (3.31.184, docs/tasks/features-safety.md): every section saved alone changes
only its own settings; a section post missing its fields, from someone who may not change it, or with a wrong value changes nothing;
switching off what another feature needs asks first (and is refused for someone who may not change that one); the evidence card and
Face Verification each keep the other's part; one Audit Log row per changed setting; the page's full post works as before.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_features_sections.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin) at http://127.0.0.1:8080. Wipes Workforce One test data; never run against a real site.
"""
import html, json, os, re, sys, urllib.parse
from html.parser import HTMLParser

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import Session, check, php, q, results, wp, HERE  # noqa: E402

PAGE = '/wp-admin/admin.php?page=ews31-features'
POST = '/wp-admin/admin-post.php'


class Form(HTMLParser):
    """The Features form's fields as the browser would send them."""
    def __init__(self):
        super().__init__()
        self.inside, self.data, self.area, self.select = False, [], None, None

    def handle_starttag(self, tag, a):
        a = dict(a)
        if tag == 'form':
            self.inside = True
        if not self.inside:
            return
        if tag == 'input' and a.get('name'):
            t = a.get('type', 'text')
            if t in ('checkbox', 'radio') and 'checked' not in a:
                return
            self.data.append((a['name'], a.get('value', 'on' if t == 'checkbox' else '')))
        elif tag == 'textarea' and a.get('name'):
            self.area = [a['name'], '']
        elif tag == 'select' and a.get('name'):
            self.select = [a['name'], None, None]
        elif tag == 'option' and self.select:
            if self.select[2] is None:
                self.select[2] = a.get('value', '')
            if 'selected' in a:
                self.select[1] = a.get('value', '')

    def handle_data(self, d):
        if self.area is not None:
            self.area[1] += d

    def handle_endtag(self, tag):
        if tag == 'textarea' and self.area is not None:
            self.data.append((self.area[0], html.unescape(self.area[1])))
            self.area = None
        elif tag == 'select' and self.select:
            self.data.append((self.select[0], self.select[1] if self.select[1] is not None else self.select[2]))
            self.select = None
        elif tag == 'form':
            self.inside = False


def page_fields(sess):
    st, page, _ = sess.req(PAGE)
    f = Form()
    # The page's own form (3.31.185: the classic page may show the new layout's offer, a small form of its own, above it).
    at = page.find('value="ews31_features_save"')
    f.feed(page[page.rindex('<form method="post"', 0, at):] if at > 0 else '')
    return f.data


REG = json.loads(php("echo wp_json_encode(\\WorkforceOne\\Settings\\FeatureSections::all());").splitlines()[-1])
OPTIONS = sorted({o for s in REG.values() for o in s['options']})


def owner(name):
    base = name.split('[')[0]
    for k, s in REG.items():
        if base in s['fields']:
            return k
    return 'whatsapp' if base.startswith('wa_') else ''


def snap():
    return json.loads(php("$n=json_decode('%s',true); $o=[]; foreach($n as $x)$o[$x]=get_option($x,null); echo wp_json_encode($o);" % json.dumps(OPTIONS)).splitlines()[-1])


def section_post(sess, key, fields, json_mode=True, **extra):
    # The whole page's fields with the section named (review): the server must keep only that section's own.
    data = list(fields)
    data += [('section', key)] + ([('format', 'json')] if json_mode else []) + list(extra.items())
    st, body, h = sess.req(POST, urllib.parse.urlencode(data).encode())
    try:
        return st, json.loads(body), h
    except ValueError:
        return st, body, h


def with_field(fields, name, value):
    """The fields with one changed (None removes it, as an unticked box)."""
    out = [(k, v) for k, v in fields if k != name]
    return out + ([(name, value)] if value is not None else [])


def audits(action):
    return q("SELECT details FROM {p}ews_audit_log WHERE action='%s' ORDER BY id" % action)


def others_same(before, after, key):
    mine = set(REG[key]['options']) if key in REG else set()
    return {o: (before[o], after[o]) for o in OPTIONS if o not in mine and before[o] != after[o]}


# ---------------------------------------------------------------- set-up: a known state, saved once by the full page
ORIGINAL = snap()   # every section's settings as found, before this test changes any: put back at the end for the suites after it
wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
php("$wpdb->query(\"DELETE FROM {$p}ews_audit_log\"); update_option('ews_feature_tasks',1,false); update_option('ews_feature_overtime',1,false); update_option('ews_feature_breaks',1,false);"
    "update_option('ews_feature_recognition',1,false); update_option('ews_confirm_global',1,false); update_option('ews_location_retention_days',90,false);"
    "update_option('ews_signin_evidence',['attempts'=>1,'attempt_days'=>60,'alert'=>3,'photo'=>1,'photo_days'=>30,'photo_viewers'=>'hr_manager'],false);")
adm = Session('admin', 'admin')
fields = page_fields(adm)
check('the page posts fields of every section it shows', len({owner(k) for k, _ in fields if owner(k)}) >= 30, len({owner(k) for k, _ in fields}))
check('...and no field without a section', [k for k, _ in fields if not owner(k) and k not in ('_wpnonce', '_wp_http_referer', 'action')] == [],
      [k for k, _ in fields if not owner(k)])

# ---------------------------------------------------------------- every section alone changes only itself
SKIP_FLIP = {'whatsapp', 'leave_files', 'ai_reports', 'offline_mode', 'schedule_planner', 'health', 'office_minimum', 'week_lock', 'schedule_change'}
for key in REG:
    fields = page_fields(adm)
    # "Delete all data" (3.31.185): its own card on the new layout only; the classic page keeps its box inside Privacy.
    if key == 'uninstall':
        fields = fields + [('uninstall_present', '1')]
    if not any(owner(k) == key for k, _ in fields):
        check('section %s is on the page' % key, False)
        continue
    sw = next((f for f in REG[key]['fields'] if f.endswith('_enabled') or f in ('tasks_enabled', 'overtime_enabled', 'confirm_global', 'presence_qr_signin')), None)
    post = fields
    if sw and key not in SKIP_FLIP:
        on = any(k == sw for k, _ in fields)
        post = with_field(fields, sw, None if on else '1')
    before = snap()
    st, r, _ = section_post(adm, key, post)
    if st == 409:
        st, r, _ = section_post(adm, key, post, confirm_dependents='1')
    after = snap()
    diff = others_same(before, after, key)
    check('saving %s alone: answered' % key, st == 200 and isinstance(r, dict) and r.get('ok'), (st, str(r)[:300]))
    check('...and only its own settings changed', not diff, diff)

# ---------------------------------------------------------------- refused posts change nothing
fields = page_fields(adm)
before = snap()
st, r, _ = section_post(adm, 'breaks', [(k, v) for k, v in fields if k != 'breaks_per_day'])
check('a section post missing a required field is refused (400) and lists it', st == 400 and r['error'] == 'section_missing' and 'breaks_per_day' in r['missing'], (st, r))
st, r, _ = section_post(adm, 'nosuch', fields)
check('an unknown section is refused (400)', st == 400 and r['error'] == 'section_unknown', (st, r))
st, r, _ = section_post(adm, 'tasks', with_field(fields, '_wpnonce', 'bad'))
check('a bad nonce is refused (403)', st == 403 and r['error'] == 'nonce', (st, r))
st, r, _ = section_post(adm, 'early_leave', with_field(with_field(fields, 'early_leave_max', '200'), 'early_leave_monthly', '100'))
check('a wrong value is refused inside its section (422)', st == 422 and r['section'] == 'early_leave' and r['error'] == 'early_leave_monthly', (st, r))
check('...nothing changed by any of them', snap() == before, others_same(before, snap(), ''))
st, r, _ = section_post(adm, 'tasks', with_field(with_field(fields, 'early_leave_max', '200'), 'early_leave_monthly', '100'))
check('another section\'s wrong value does not stop this one', st == 200 and r['ok'], (st, r))

# ---------------------------------------------------------------- someone who may not change a section
php("$u=username_exists('fsmgr')?:wp_create_user('fsmgr','fsmgrpass','fsmgr@example.com'); $o=new WP_User($u); $o->set_role('editor'); $o->add_cap('ews_manage_settings');")
mgr = Session('fsmgr', 'fsmgrpass')
mfields = page_fields(mgr)
before = snap()
st, r, _ = section_post(mgr, 'offline_mode', mfields + [('offline_mode_present', '1'), ('offline_mode_enabled', '1')])
check('a settings manager (not a site administrator) cannot save offline mode (403)', st == 403 and r['error'] == 'section_forbidden', (st, r))
st, r, _ = section_post(mgr, 'whatsapp', mfields + [('whatsapp_present', '1')])
check('...nor WhatsApp (403)', st == 403 and r['error'] == 'section_forbidden', (st, r))
check('...and nothing changed', snap() == before)
st, r, _ = section_post(mgr, 'tasks', mfields)
check('...but saves a section of theirs', st == 200 and r['ok'], (st, r))

# ---------------------------------------------------------------- what depends on a section (owner: confirmation first)
php("update_option('ews_offline_screen',array_merge((array)get_option('ews_offline_screen',[]),['enabled'=>1]),false); update_option('ews_feature_corrections',1,false);"
    "$m=new EWS_Manager_V31_1(); $r=new ReflectionMethod($m,'ensure_offline_mode_schema'); $r->setAccessible(true); $r->invoke($m);"
    "update_option('ews_offline_mode',['enabled'=>1,'max_delay_hours'=>12,'monthly_cap'=>8],false);")
fields = page_fields(adm)
off = with_field(fields, 'corrections_enabled', None)
st, r, _ = section_post(mgr, 'corrections', page_fields(mgr) and with_field(page_fields(mgr), 'corrections_enabled', None))
check('Corrections off while offline mode is on, by someone who may not change offline mode: refused (owner)', st == 403 and r['error'] == 'section_offline_admin', (st, r))
st, r, _ = section_post(adm, 'corrections', off)
check('...by an administrator: asked first (409), naming offline mode', st == 409 and r['error'] == 'section_confirm' and r['dependents'][0]['section'] == 'offline_mode', (st, r))
check('...nothing changed yet', json.loads(php("echo wp_json_encode([get_option('ews_feature_corrections'),get_option('ews_offline_mode')['enabled']]);").splitlines()[-1]) in ([1, 1], ['1', 1]))
st, r, _ = section_post(adm, 'corrections', off, confirm_dependents='1')
om = json.loads(php("echo wp_json_encode(get_option('ews_offline_mode'));").splitlines()[-1])
check('...confirmed: Corrections off and offline mode off with it, audited', st == 200 and not om['enabled'] and [a for a in audits('offline_mode_update') if 'Attendance Corrections' in a['details']], (st, r, om))
php("update_option('ews_feature_corrections',1,false); delete_option('ews_offline_mode');")

# ---------------------------------------------------------------- the evidence card and Face Verification keep each other's part
fields = page_fields(adm)
st, r, _ = section_post(adm, 'signin_attempts', with_field(fields, 'evidence_attempt_days', '90'))
ev = json.loads(php("echo wp_json_encode(get_option('ews_signin_evidence'));").splitlines()[-1])
check('the attempts card saves its part only', st == 200 and ev['attempt_days'] == 90 and ev['photo_days'] == 30, ev)
st, r, _ = section_post(adm, 'face', with_field(page_fields(adm), 'evidence_photo_days', '60'))
ev = json.loads(php("echo wp_json_encode(get_option('ews_signin_evidence'));").splitlines()[-1])
check('Face Verification saves the photo part only', st == 200 and ev['photo_days'] == 60 and ev['attempt_days'] == 90, ev)

# ---------------------------------------------------------------- the Audit Log: one row per changed setting
php("$wpdb->query(\"DELETE FROM {$p}ews_audit_log\");")
fields = page_fields(adm)
tasks_on = any(k == 'tasks_enabled' for k, _ in fields)
st, r, _ = section_post(adm, 'tasks', with_field(fields, 'tasks_enabled', None if tasks_on else '1'))
rows = audits('feature_setting_update')
check('one row for the changed setting, before → after (owner)', len(rows) == 1 and 'section=tasks' in rows[0]['details'] and '→' in rows[0]['details'], rows)
check('...and the full page row is not written', not audits('feature_update'))
st, r, _ = section_post(adm, 'tasks', page_fields(adm))
check('saving it unchanged writes no row', len(audits('feature_setting_update')) == 1)

# ---------------------------------------------------------------- without JavaScript: back to the card
st, body, h = section_post(adm, 'tasks', page_fields(adm), json_mode=False)
check('a section post without JSON comes back to its card', 'features_saved=1' in h.get('Location', '') and 'section=tasks' in h.get('Location', '') and h.get('Location', '').endswith('#ews-tasks'), h.get('Location'))

# ---------------------------------------------------------------- the page's full post, as before
fields = page_fields(adm)
st, body, h = adm.req(POST, urllib.parse.urlencode(fields).encode())
check('the page\'s full post still saves and comes back', 'features_saved=1' in h.get('Location', '') and 'section=' not in h.get('Location', ''), h.get('Location'))
check('...with its own Audit Log row as before', audits('feature_update'))

# Leave the site as the next tests expect it: every section's settings as found, no test user.
php("$o=json_decode(base64_decode('%s'),true); foreach($o as $k=>$v){ if($v===null)delete_option($k); else update_option($k,$v,false); }"
    "$u=username_exists('fsmgr'); if($u){require_once ABSPATH.'wp-admin/includes/user.php'; wp_delete_user($u);}" % __import__('base64').b64encode(json.dumps(ORIGINAL).encode()).decode())
check('the site is left as found', snap() == ORIGINAL, others_same(ORIGINAL, snap(), ''))

print('%d/%d passed' % (sum(results), len(results)))
sys.exit(0 if all(results) else 1)
