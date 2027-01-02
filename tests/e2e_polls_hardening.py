"""Polls: votes saved whole, anonymity that cannot change, and a clear life for each poll (#148, docs/tasks/polls-hardening.md). HTTP on a real site.

The number in front of each line is the point of the issue it belongs to. Written before the change and run on 3.31.236 first, where the lines about a fault fail;
"guard" marks what was right already and must stay so. A connection lost at every statement of every save: tests/e2e_polls_atomic.py.

Usage: WP_CLI="wp --path=/path/to/wp" python3 tests/e2e_polls_hardening.py <state-dir>
Needs tests/e2e_setup.php users (admin/admin, emp1/emp1pass) at http://127.0.0.1:8080, on a server with several workers (PHP_CLI_SERVER_WORKERS=6).
Wipes Workforce One test data; never run against a real site.
"""
import atexit, concurrent.futures, csv, datetime, html, io, json, os, re, shutil, sys, time, urllib.error, urllib.parse, urllib.request
from html.parser import HTMLParser

sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from e2e_support import B, HERE, Session, check, php, q, results, site_day, use_utc, wp  # noqa: E402

PAGE = '/wp-admin/admin.php?page=ews31-polls'
use_utc()
TODAY = datetime.date.fromisoformat(site_day(900))
wp('eval-file', os.path.join(HERE, 'e2e_setup.php'))
MU = php("wp_mkdir_p(WPMU_PLUGIN_DIR);echo WPMU_PLUGIN_DIR;").splitlines()[-1] + '/ews-e2e-polls.php'
shutil.copy(os.path.join(HERE, 'e2e_polls_mu.php'), MU)
atexit.register(lambda: os.path.exists(MU) and os.remove(MU))


def day(n, t='09:00'):
    return '%sT%s' % (TODAY + datetime.timedelta(days=n), t)


ids = json.loads(php("""
    $eid=(int)json_decode(file_get_contents(getenv('S').'/ids.json'))->eid;
    $wpdb->suppress_errors(true);
    foreach(['ews_polls','ews_poll_options','ews_poll_votes','ews_poll_notices','ews_departments','ews_notifications','ews_audit_log','ews_push_subscriptions'] as $t) $wpdb->query("DELETE FROM {$p}$t");
    delete_option('ews_notification_policy');
    $dep=function($n,$a=1)use($wpdb,$p){$wpdb->insert($p.'ews_departments',['name'=>$n,'code'=>strtolower($n),'active'=>$a]);return (int)$wpdb->insert_id;};
    $ops=$dep('Ops');$sales=$dep('Sales');$old=$dep('Oldies');
    $wpdb->update($p.'ews_employees',['name'=>'Emp One','department_id'=>$ops],['id'=>$eid]);
    $mk=function($login,$name,$d)use($wpdb,$p){$u=username_exists($login)?:wp_create_user($login,$login.'pass',$login.'@example.com');$wpdb->insert($p.'ews_employees',['name'=>$name,'domain_name'=>$login,'email'=>$login.'@example.com','wp_user_id'=>$u,'active'=>1,'attendance_enabled'=>1,'department_id'=>$d]);return (int)$wpdb->insert_id;};
    $cap=function($login,$caps){$u=new WP_User(username_exists($login)?:wp_create_user($login,$login.'pass',$login.'@example.com'));$u->set_role('subscriber');foreach($caps as $c)$u->add_cap($c);return $u->ID;};
    $cap('pmake',['ews_manage_polls']);$cap('pfile',['ews_export_polls']);$cap('pset',['ews_manage_settings']);
    echo wp_json_encode(['emp'=>$eid,'ola'=>$mk('ola','Ola Ops',$ops),'sam'=>$mk('sam','Sam Sales',$sales),'ops'=>$ops,'sales'=>$sales,'old'=>$old]);
""").splitlines()[-1])
OLD = ['id', 'question', 'description', 'status', 'show_homepage', 'starts_at', 'ends_at', 'audience_department_id', 'results_visibility', 'allow_change', 'anonymous', 'notified_at', 'created_by', 'created_at', 'updated_at']


# ---------------------------------------------------------------- helpers
class Forms(HTMLParser):
    """The forms of a page with the fields a browser would send."""

    def __init__(self, page):
        super().__init__()
        self.forms, self.f, self.sel, self.area = [], None, None, None
        self.feed(page)

    def handle_starttag(self, tag, attrs):
        a = dict(attrs)
        if tag == 'form':
            self.f = []
            self.forms.append(self.f)
        if self.f is None or 'disabled' in a:
            if tag == 'select':
                self.sel = None
            return
        if tag == 'input' and a.get('name'):
            if a.get('type') in ('checkbox', 'radio') and 'checked' not in a or a.get('type') == 'submit':
                return
            self.f.append((a['name'], a.get('value', 'on')))
        elif tag == 'select' and a.get('name'):
            self.sel = [a['name'], None]
        elif tag == 'option' and self.sel and ('selected' in a or self.sel[1] is None):
            self.sel[1] = a.get('value', '')
        elif tag == 'textarea' and a.get('name'):
            self.area = [a['name'], '']

    def handle_data(self, data):
        if self.area:
            self.area[1] += data

    def handle_endtag(self, tag):
        if tag == 'form':
            self.f = None
        elif tag == 'select' and self.sel and self.f is not None:
            self.f.append((self.sel[0], self.sel[1] or ''))
            self.sel = None
        elif tag == 'textarea' and self.area and self.f is not None:
            self.f.append(tuple(self.area))
            self.area = None


def form_of(page, action, **has):
    for f in Forms(page).forms:
        if ('action', action) in f and all((k, str(v)) in f for k, v in has.items()):
            return f
    return []


def send(sess, path, data=None, headers=None):
    """@return (status, body, where it goes)"""
    body = urllib.parse.urlencode(data).encode() if data is not None else None
    try:
        r = sess.op.open(urllib.request.Request(B + path, data=body, headers=headers or {}), timeout=60)
        return r.status, r.read().decode('utf-8', 'replace'), ''
    except urllib.error.HTTPError as e:
        return e.code, e.read().decode('utf-8', 'replace'), (e.headers.get('Location', '') or '').replace(B, '')


def asked(loc):
    return {k: v[0] for k, v in urllib.parse.parse_qs(urllib.parse.urlparse(loc).query).items()}


def form(pid=0, sess=None):
    return form_of((sess or adm).req(PAGE + ('&poll_id=%d' % pid if pid else ''))[1], 'ews_poll_save')


def save(pid=0, headers=None, fields=None, sess=None, **over):
    """Opens the form, changes some fields (None = not sent) and sends the rest as a browser does. @return the redirect's query"""
    f = list(fields if fields is not None else form(pid, sess))
    opts = over.pop('options', None)
    if opts is not None:
        f = [x for x in f if x[0] != 'options[]'] + [('options[]', o) for o in opts]
    for k, v in over.items():
        f = [x for x in f if x[0] != k] + ([(k, str(v))] if v is not None else [])
    st, body, loc = send(sess or adm, '/wp-admin/admin-post.php', f, headers)
    return dict(asked(loc), _loc=loc, _body=body[:300])


def new(question, options=('A', 'B'), **over):
    save(question=question, options=list(options), notify=over.pop('notify', None), **over)
    r = q("SELECT MAX(id) id FROM {p}ews_polls WHERE question='%s'" % question)
    return int(r[0]['id'] or 0) if r else 0


def poll(pid):
    r = q("SELECT * FROM {p}ews_polls WHERE id=%d" % pid)
    return r[0] if r else {}


def choices(pid):
    return {r['option_text']: int(r['id']) for r in q("SELECT id,option_text FROM {p}ews_poll_options WHERE poll_id=%d ORDER BY sort_order,id" % pid)}


def votes(pid):
    return {int(r['employee_id']): r['option_text'] for r in q("SELECT v.employee_id,o.option_text FROM {p}ews_poll_votes v LEFT JOIN {p}ews_poll_options o ON o.id=v.option_id WHERE v.poll_id=%d" % pid)}


def vote(sess, pid, choice, headers=None, page=None):
    """@return the redirect's query"""
    f = form_of(page or sess.req('/app/?ews_view=polls')[1], 'ews_poll_vote', poll_id=pid)
    if not f:
        return {'none': '1'}
    f = [x for x in f if x[0] != 'option_id'] + ([('option_id', str(choices(pid).get(choice, 0)))] if choice else [])
    return asked(send(sess, '/wp-admin/admin-post.php', f, headers)[2])


def link(page, what, pid):
    """The address of a poll's action on the page ('' = there is none)."""
    for h in re.findall(r'href="([^"]*action=ews_poll_[^"]*)"', page):
        u = html.unescape(h).replace(B, '')
        a = asked(u)
        if a.get('action') in ['ews_poll_' + w for w in ([what] if isinstance(what, str) else what)] and a.get('poll_id') == str(pid):
            return u
    return ''


def go(u, headers=None, sess=None):
    return asked(send(sess or adm, u, None, headers)[2]) if u else {'none': '1'}


def act(what, pid, headers=None):
    return go(link(listed(pid), what, pid), headers)


def listed(pid, sess=None, page=''):
    """The page of the list this poll is on."""
    for n in range(1, 9):
        if 'data-poll="%d"' % pid in page:
            break
        page = (sess or adm).req(PAGE + '&paged=%d' % n)[1]
    return page


def own(sess, action, **fields):
    """A form or link made by hand, with this person's own valid nonce. @return the answer (status, body, where it goes)"""
    name = action + ('_%d' % fields['poll_id'] if action != 'ews_poll_save' else '')
    nonce = re.search(r'NONCE=(\w+)', send(sess, '/wp-admin/admin-ajax.php', None, {'X-Polls-Nonce': name})[1])
    data = dict(fields, action=action, ews_poll_nonce=nonce.group(1) if nonce else 'none')
    if action == 'ews_poll_save':
        return send(sess, '/wp-admin/admin-post.php', [(k, str(v)) for k, v in data.items() if k != 'options'] + [('options[]', o) for o in data['options']])
    return send(sess, '/wp-admin/admin-post.php?' + urllib.parse.urlencode(data))


def row(pid, page=None):
    m = re.search(r'<tr data-poll="%d".*?</tr>' % pid, listed(pid, None, page or ''), re.S)
    return html.unescape(re.sub(r'\s+', ' ', re.sub(r'<[^>]+>', ' ', m.group(0)))) if m else ''


def pill(pid, page=None):
    m = re.search(r'<tr data-poll="%d".*?</tr>' % pid, listed(pid, None, page or ''), re.S)
    m = m and re.search(r'wfo-poll-pill wfo-poll-(\w+)">([^<]*)<', m.group(0))
    return (m.group(1), html.unescape(m.group(2))) if m else ('', '')


def cards(page):
    return {int(a): (b, c) for a, b, c in re.findall(r'<section class="ews-poll-card[^"]*" data-poll="(\d+)" data-state="([a-z]+)"(.*?)</section>', page, re.S)}


def notices(page):
    return html.unescape(' '.join(re.sub(r'<[^>]+>', ' ', n).strip() for n in re.findall(r'<div class="(?:notice|ews-poll-error|ews-poll-success)[^"]*"[^>]*>(.*?)</div>', page, re.S)))


def said(r, sess=None):
    """What the page says after a redirect."""
    return notices((sess or adm).req(r['_loc'])[1]) if r.get('_loc') else ''


def export(pid, sess=None, headers=None, u=None):
    u = u or link(listed(pid, sess), 'export', pid)
    if not u:
        return ''
    st, body, loc = send(sess or adm, u, None, headers)
    return body.lstrip('﻿') if st == 200 and not loc else ''


def counted(text):
    """(the total of the choices, the number of people listed) of a file."""
    rows = list(csv.reader(io.StringIO(text)))
    at = next((i for i, r in enumerate(rows) if r[:1] == ['Employee']), len(rows))
    return sum(int(r[1]) for r in rows[2:at] if len(r) > 2), len([r for r in rows[at + 1:] if r])


def sql(code):
    php('$wpdb->suppress_errors(true);' + code)


def both(first, second, wait=0.8):
    """Two requests at the same moment: the second starts while the first waits."""
    with concurrent.futures.ThreadPoolExecutor(2) as ex:
        a = ex.submit(first)
        time.sleep(wait)
        b = ex.submit(second)
        return a.result(), b.result()


def pause(re_, nth=1, ms=2500):
    return {'X-Polls-Pause': '%d|%d|%s' % (nth, ms, re_)}


def refuse(re_, nth=1):
    return {'X-Polls-Refuse': '%d|0|%s' % (nth, re_)}


def cut(re_, nth=1):
    return {'X-Polls-Cut': '%d|0|%s' % (nth, re_)}


VOTE = 'INSERT INTO .*ews_poll_votes'
OPTIONS = '^ *(DELETE FROM|INSERT INTO|UPDATE) .*ews_poll_options'
adm, emp, ola, sam = Session('admin', 'admin'), Session('emp1', 'emp1pass'), Session('ola', 'olapass'), Session('sam', 'sampass')
adm2 = Session('admin', 'admin')

# ---------------------------------------------------------------- 1. anonymous or named
a = new('Anonymous one?', anonymous='1')
check('1 guard: before any vote Anonymous can still be changed', save(a, anonymous=None).get('poll_saved') == '1' and poll(a)['anonymous'] == '0' and save(a, anonymous='1').get('poll_saved') == '1' and poll(a)['anonymous'] == '1')
vote(emp, a, 'A')
r = save(a, anonymous=None)
check('1 an anonymous poll cannot be made named after a vote', poll(a)['anonymous'] == '1' and r.get('poll_error'), r)
check('1 ...and its file never names who voted', 'Emp One' not in export(a) and 'A,1' in export(a), export(a)[:200])
n1 = new('Named one?', anonymous=None)
vote(emp, n1, 'B')
r = save(n1, anonymous='1')
check('1 a named poll cannot be made anonymous after a vote', poll(n1)['anonymous'] == '0' and r.get('poll_error'), r)
check('1 guard: a named poll still names them', 'Emp One' in export(n1), export(n1)[:200])
c = new('Changed while voting?', anonymous='1')
pg = emp.req('/app/?ews_view=polls')[1]
both(lambda: vote(emp, c, 'A', pause(VOTE), pg), lambda: save(c, anonymous=None))
check('1 a vote and a change of Anonymous at the same moment: whoever voted in an anonymous poll stays unnamed', bool(votes(c)) and poll(c)['anonymous'] == '1', (votes(c), poll(c)['anonymous']))

# ---------------------------------------------------------------- 2. whole or not at all
v = new('Refused vote?')
r = vote(emp, v, 'A', refuse(VOTE))
check('2 a vote the database refused is never "Thanks for voting"', 'poll_voted' not in r and r.get('poll_error') and not votes(v), (r, votes(v)))
r = vote(emp, v, 'A', cut(VOTE))
check('2 a vote on a connection that is lost: kept and said, or neither', bool(votes(v)) == ('poll_voted' in r), (r, votes(v)))
n0 = int(q('SELECT COUNT(*) c FROM {p}ews_polls')[0]['c'])
for how, h in (('refused', refuse(OPTIONS, 2)), ('lost connection', cut(OPTIONS, 2))):
    r = save(question='Half a poll?', options=['A', 'B', 'C'], headers=h)
    left = q("SELECT p.id,(SELECT COUNT(*) FROM {p}ews_poll_options o WHERE o.poll_id=p.id) n FROM {p}ews_polls p WHERE p.question='Half a poll?'")
    check('2 a new poll is there with all its choices or not at all (%s)' % how, 'poll_saved' not in r and not left or left and left[0]['n'] == '3' and 'poll_saved' in r, (r, left))
    sql("$wpdb->query(\"DELETE FROM {$p}ews_polls WHERE question='Half a poll?'\");")
for how, h in (('refused', refuse(OPTIONS, 2)), ('lost connection', cut(OPTIONS, 2))):
    e = new('Replace %s?' % how, ['A', 'B', 'C'])
    r = save(e, options=['D', 'E', 'F'], headers=h)
    now = list(choices(e))
    check('2 replacing the choices is done or not at all (%s)' % how, (now == ['A', 'B', 'C'] and 'poll_saved' not in r) or (now == ['D', 'E', 'F'] and 'poll_saved' in r), (r, now))
s = new('Refused archive?')
r = act('archive', s, refuse('UPDATE .*ews_polls'))
check('2 an archiving the database refused is not reported as done', poll(s)['status'] == 'active' and not (set(r) & {'poll_deleted', 'poll_status'}), (r, poll(s)['status']))
LOST = 'SELECT v.id FROM {p}ews_poll_votes v LEFT JOIN {p}ews_poll_options o ON o.id=v.option_id AND o.poll_id=v.poll_id WHERE o.id IS NULL'
x = new('Vote during a save?')
pg = emp.req('/app/?ews_view=polls')[1]
both(lambda: save(x, options=['A2', 'B2'], headers=pause(OPTIONS)), lambda: vote(emp, x, 'A', None, pg))
check('2 a vote while the choices are being replaced keeps a choice, or is not taken', not q(LOST), q(LOST))
sql("$wpdb->query(\"DELETE FROM {$p}ews_poll_votes WHERE poll_id=%d\");" % x)
y = new('Save during a vote?')
pg = emp.req('/app/?ews_view=polls')[1]
both(lambda: vote(emp, y, 'A', pause(VOTE), pg), lambda: save(y, options=['A2', 'B2']))
check('2 ...and the other way round', not q(LOST) and votes(y) == {ids['emp']: 'A'}, (q(LOST), votes(y)))
sql("$wpdb->query(\"DELETE FROM {$p}ews_poll_votes WHERE poll_id=%d\");" % y)
emp2 = Session('emp1', 'emp1pass')
z = new('Twice at once?')
pg, pg2 = emp.req('/app/?ews_view=polls')[1], emp2.req('/app/?ews_view=polls')[1]
r1, r2 = both(lambda: vote(emp, z, 'A', pause(VOTE), pg), lambda: vote(emp2, z, 'B', pause(VOTE, 1, 10), pg2))
check('2 the same person voting twice at the same moment has one vote, and only one of the two is told it was taken', len(votes(z)) == 1 and ('poll_voted' in r1) != ('poll_voted' in r2), (r1, r2, votes(z)))
w = new('Vote while it ends?')
pg, ap = emp.req('/app/?ews_view=polls')[1], adm.req(PAGE)[1]
after = {}


def end_it():
    go(link(ap, 'archive', w))
    after['n'] = len(votes(w))


r1, _ = both(lambda: vote(emp, w, 'A', pause(VOTE), pg), end_it)
check('2 once a poll was ended no vote comes in any more', after['n'] == len(votes(w)) and ('poll_voted' in r1) == bool(votes(w)), (after, votes(w), r1))

# ---------------------------------------------------------------- 3. what people vote on
k = new('Kept ids?', ['A', 'B', 'C'])
before = choices(k)
save(k, show_homepage=None)
check('3 saving without touching the choices keeps them as they are', choices(k) == before, (before, choices(k)))
before = choices(k)
save(k, options=['A', 'X', 'C'])
now = choices(k)
check('3 changing one choice keeps the others', list(now) == ['A', 'X', 'C'] and now.get('A') == before['A'] and now.get('C') == before['C'], (before, now))
f = new('Fixed?', description='As asked', audience_department_id=ids['ops'])
vote(emp, f, 'A')
for name, ch, col in (('question', {'question': 'Something else?'}, 'question'), ('description', {'description': 'Other words'}, 'description'), ('audience', {'audience_department_id': 0}, 'audience_department_id')):
    was = poll(f)[col]
    r = save(f, **ch)
    check('3 the %s cannot change after a vote' % name, poll(f)[col] == was and r.get('poll_error'), (r, poll(f)[col]))
    sql("$wpdb->update($p.'ews_polls',['question'=>'Fixed?','description'=>'As asked','audience_department_id'=>%d],['id'=>%d]);" % (ids['ops'], f))
r = save(f, ends_at=day(30), results_visibility='after_close')
check('3 guard: when it ends and who sees the results still can', r.get('poll_saved') == '1' and poll(f)['ends_at'] == day(30).replace('T', ' ') + ':00' and poll(f)['results_visibility'] == 'after_close', (r, poll(f)))

# ---------------------------------------------------------------- 4. and 5. the life of a poll
t = new('Life?', anonymous=None)
vote(emp, t, 'A')
ap = adm.req(PAGE)[1]
old_hide, old_archive = link(ap, ['toggle', 'hide'], t), link(ap, 'archive', t)
go(old_archive)
check('4 guard: archiving keeps the votes', poll(t)['status'] == 'archived' and votes(t) == {ids['emp']: 'A'})
go(old_hide)
go(old_hide)
check('4 an old Hide link never brings an archived poll back', poll(t)['status'] == 'archived', poll(t)['status'])
sql("$wpdb->update($p.'ews_polls',['status'=>'archived'],['id'=>%d]);" % t)
restore = link(listed(t), 'restore', t)
go(restore)
check('4 Restore brings an archived poll back closed, with its votes', pill(t)[0] == 'closed' and votes(t) == {ids['emp']: 'A'}, (pill(t), votes(t)))
check('4 ...and nobody can vote in it', not form_of(ola.req('/app/?ews_view=polls')[1], 'ews_poll_vote', poll_id=t) and pill(t)[0] == 'closed')
r = go(old_archive)
check('4 an old Archive link does nothing to a poll that was restored since', pill(t)[0] == 'closed' and r.get('poll_error'), (pill(t), r))
r = go(restore)
check('4 ...nor an old Restore link, and the page says it is out of date', pill(t)[0] == 'closed' and r.get('poll_error'), r)
act('reopen', t)
check('4 Reopen opens it again, with its votes', pill(t)[0] == 'open' and votes(t) == {ids['emp']: 'A'}, pill(t))
vote(ola, t, 'B')
check('4 ...and the others can vote', votes(t).get(ids['ola']) == 'B' and pill(t)[0] == 'open', votes(t))
u = new('Ended?')
vote(emp, u, 'A')
sql("$wpdb->update($p.'ews_polls',['ends_at'=>'2020-01-01 00:00:00'],['id'=>%d]);" % u)
r = act('reopen', u)
check('4 a poll whose end has passed is not reopened, and it says why', pill(u)[0] == 'closed' and r.get('poll_error') and 'none' not in r, r)
save(u, ends_at=day(5))
check('4 a later end does not open a closed poll by itself', pill(u)[0] == 'closed' and poll(u)['ends_at'][:10] == day(5)[:10], (pill(u), poll(u).get('ends_at')))
act('reopen', u)
check('4 ...Reopen does, now that the date allows it', pill(u)[0] == 'open' and len(votes(u)) == 1, pill(u))
m = new('Two administrators?')
first = form(m)
save(m, sess=adm2, results_visibility='admins')
r = save(m, fields=first, show_homepage=None)
check('4 a form opened before somebody else saved does not undo what they saved', poll(m)['results_visibility'] == 'admins' and r.get('poll_error'), (r, poll(m)['results_visibility']))

st = {'hidden': new('State hidden?', active=None), 'scheduled': new('State scheduled?', starts_at=day(3)), 'open': new('State open?'), 'closed': new('State closed?'), 'archived': new('State archived?')}
pg = emp.req('/app/?ews_view=polls')[1]
act('close', st['closed'])
act('archive', st['archived'])
ap = adm.req(PAGE)[1]
got = {k: pill(v, ap) for k, v in st.items()}
check('5 the five states are told apart on the page', {k: v[0] for k, v in got.items()} == {k: k for k in st} and len({v[1] for v in got.values()}) == 5 and 'Draft' in got['hidden'][1], got)
check('5 a poll closed by hand takes no vote, also from a form that was open', vote(emp, st['closed'], 'A', None, pg).get('poll_error') and not votes(st['closed']), votes(st['closed']))
seen = cards(emp.req('/app/?ews_view=polls')[1])
check('5 ...and employees see it under past polls; a draft and a scheduled one they do not see', seen.get(st['closed'], ('',))[0] == 'closed' and st['hidden'] not in seen and st['scheduled'] not in seen, {k: v[0] for k, v in seen.items()})
check('5 each state offers only the moves it has', bool(link(ap, 'publish', st['hidden']) and link(ap, 'close', st['open']) and link(ap, 'reopen', st['closed']) and link(ap, 'restore', st['archived']))
      and not link(ap, 'close', st['hidden']) and not link(ap, 'reopen', st['archived']) and not link(ap, 'archive', st['archived']))
dr = new('Never shown?', active=None)
act('archive', dr)
check('5 a draft that is archived without ever being shown is not shown by that', poll(dr)['status'] == 'archived' and dr not in cards(emp.req('/app/?ews_view=polls')[1]))
act('hide', st['closed'])
act('publish', st['closed'])
check('5 hiding and publishing a closed poll does not open it', pill(st['closed'])[0] == 'closed', pill(st['closed']))

# ---------------------------------------------------------------- 6. told when it opens
TOLD = "SELECT n.user_id,COUNT(*) c FROM {p}ews_notifications n WHERE n.entity='poll' AND n.entity_id=%d GROUP BY n.user_id"


def told(pid):
    return {int(r['user_id']): int(r['c']) for r in q(TOLD % pid)}


def job(before=''):
    php("$wpdb->suppress_errors(true); %s do_action('ews_polls_tick'); do_action('ews_polls_notify');" % before)


def due():
    sql("$wpdb->query(\"UPDATE {$p}ews_poll_notices SET next_at='2001-01-01 00:00:00' WHERE state IN ('wait','push')\");")


def begins(pid):
    sql("$wpdb->update($p.'ews_polls',['starts_at'=>gmdate('Y-m-d H:i:s',time()-60)],['id'=>%d]);" % pid)


users = {int(r['id']): int(r['wp_user_id']) for r in q('SELECT id,wp_user_id FROM {p}ews_employees WHERE active=1')}
o = new('Opens later?', starts_at=day(2), notify='1', audience_department_id=ids['ops'])
job()
check('6 guard: nobody is told before a poll opens', not told(o))
begins(o)
job()
check('6 a poll that starts later tells its audience when it opens', told(o) == {users[ids['emp']]: 1, users[ids['ola']]: 1}, told(o))
job()
check('6 ...once', told(o) == {users[ids['emp']]: 1, users[ids['ola']]: 1}, told(o))
g = new('Over before anyone looked?', starts_at=day(1), ends_at=day(2), notify='1')
sql("$wpdb->update($p.'ews_polls',['starts_at'=>'2020-01-01 00:00:00','ends_at'=>'2020-01-02 00:00:00'],['id'=>%d]);" % g)
job()
check('6 guard: nobody is told of a poll that is over', not told(g))
h = new('Refused once?', starts_at=day(2), notify='1')
begins(h)
job("add_filter('query',function($q){return strpos($q,'INSERT INTO')!==false&&strpos($q,'ews_notifications')!==false&&preg_match('/VALUES \\(.?%d.?,/',$q)?'SELECT refused FROM':$q;});" % users[ids['ola']])
t1 = told(h)
due()
job()
check('6 a notification that could not be saved is tried again, and nobody else hears twice', users[ids['ola']] not in t1 and len(t1) == 2 and told(h) == {u: 1 for u in users.values()}, (t1, told(h)))
i = new('Lost midway?', starts_at=day(2), notify='1')
begins(i)
job("add_filter('query',function($q)use($wpdb){static $n=0;if(strpos($q,'INSERT INTO')!==false&&strpos($q,'ews_notifications')!==false&&++$n===2){$k=new mysqli(DB_HOST,DB_USER,DB_PASSWORD,DB_NAME);$k->query('KILL '.mysqli_thread_id($wpdb->__get('dbh')));usleep(300000);}return $q;});")
due()
job()
check('6 a connection lost in the middle: everybody is told in the end, exactly once', told(i) == {u: 1 for u in users.values()}, told(i))
php("""update_option('ews_notification_policy',['poll'=>['in_app'=>0,'push'=>0,'mandatory'=>0]],false);""")
j = new('Switched off?', notify='1')
job()
check('6 guard: with the notifications of polls switched off nobody is told', not told(j))
php("delete_option('ews_notification_policy');")
php("""
    $ids=[];
    for($i=1;$i<=117;$i++){$wpdb->insert($wpdb->users,['user_login'=>'crowd'.$i,'user_pass'=>'x','user_nicename'=>'crowd'.$i,'user_email'=>'crowd'.$i.'@example.com','user_registered'=>'2020-01-01 00:00:00','display_name'=>'Crowd '.$i]);
        $wpdb->insert($p.'ews_employees',['name'=>'Crowd '.$i,'domain_name'=>'crowd'.$i,'email'=>'crowd'.$i.'@example.com','wp_user_id'=>$wpdb->insert_id,'active'=>1,'attendance_enabled'=>1,'department_id'=>%d]);}
""" % ids['sales'])
l = new('Tell everybody?', notify='1')
t1 = told(l)
check('6 saving a poll for 120 people does not tell them all while the page waits', 0 < len(t1) <= 50, len(t1))
for _ in range(4):
    due()
    job()
check('6 ...the rest hear in the background, everybody once', len(told(l)) == 120 and set(told(l).values()) == {1}, (len(told(l)), set(told(l).values())))
m2 = new('Closed midway?', notify='1')
t1 = told(m2)
act('archive', m2)
for _ in range(3):
    due()
    job()
check('6 ...and nobody hears of it once it has ended', len(told(m2)) == len(t1) <= 50, (len(t1), len(told(m2))))
php("$wpdb->query(\"DELETE FROM {$p}ews_employees WHERE domain_name LIKE 'crowd%%'\");$wpdb->query(\"DELETE FROM {$wpdb->users} WHERE user_login LIKE 'crowd%%'\");".replace('%%', '%'))

# A phone: one person has a device whose push service cannot be reached, the other has none.
php("""$wpdb->insert($p.'ews_push_subscriptions',['user_id'=>%d,'endpoint'=>'https://push.example.invalid/none','endpoint_hash'=>hash('sha256','none'),'p256dh'=>'x','auth'=>'x','created_at'=>'2026-01-01 00:00:00','updated_at'=>'2026-01-01 00:00:00']);""" % users[ids['emp']])
ph = new('On the phone?', starts_at=day(2), notify='1', audience_department_id=ids['ops'])
begins(ph)
job()
PHONE = "SELECT employee_id,state,tries FROM {p}ews_poll_notices WHERE poll_id=%d"
at = {int(r['employee_id']): (r['state'], r['tries']) for r in q(PHONE % ph)}
check('6 a push that no device took waits to be tried again, and nobody waits for a phone that is not there', at == {ids['emp']: ('push', '1'), ids['ola']: ('sent', '1')}, at)
for _ in range(5):
    due()
    job()
at = {int(r['employee_id']): (r['state'], r['tries']) for r in q(PHONE % ph)}
check('6 ...five times in all, and the list says that somebody could not be told; the notification itself is there once', at.get(ids['emp']) == ('failed', '5') and '1 could not be told' in row(ph) and told(ph) == {users[ids['emp']]: 1, users[ids['ola']]: 1}, (at, row(ph), told(ph)))
php("$wpdb->query(\"DELETE FROM {$p}ews_push_subscriptions\");")
mid = new('Stopped while sending?', starts_at=day(2), notify='1', audience_department_id=ids['ops'])
begins(mid)
job("add_filter('query',function($q){return preg_match('/UPDATE .*ews_poll_notices.*.state. = .sent./s',$q)?'SELECT refused FROM':$q;});")
one = {r['state'] for r in q(PHONE % mid)}
sql("$wpdb->query(\"UPDATE {$p}ews_poll_notices SET next_at='2001-01-01 00:00:00' WHERE state='pushing'\");")
job()
check('6 pushes whose end nobody could write down are not sent again', one == {'pushing'} and {r['state'] for r in q(PHONE % mid)} == {'unsure'} and told(mid) == {users[ids['emp']]: 1, users[ids['ola']]: 1}, (one, q(PHONE % mid)))
wd = new('Another department?', notify='1', audience_department_id=ids['ops'])
save(wd, audience_department_id=ids['sales'])
job()
check('6 a poll that is given to other people before anybody voted tells them too, and nobody twice', told(wd) == {u: 1 for u in users.values()}, told(wd))

# ---------------------------------------------------------------- 7. checks on the server
BAD = {'a start that is no date': {'starts_at': 'soon'}, 'a day that does not exist': {'starts_at': '2030-02-31T10:00'}, 'an hour that does not exist': {'ends_at': '2030-01-01T25:00'}, 'an end without a time': {'ends_at': '2030-01-01'},
       'an end at the start': {'starts_at': day(3), 'ends_at': day(3)}, 'an end that has passed': {'ends_at': '2020-01-01T10:00'}, 'a department that does not exist': {'audience_department_id': 999999},
       'the same choice twice': {'options': ['Yes', ' yes ']}, 'a choice of 300 letters': {'options': ['x' * 300, 'B']}, 'a question of 501 letters': {'question': 'q' * 501},
       'a description of 1,001 letters': {'description': 'd' * 1001}, '31 choices': {'options': ['Choice %d' % i for i in range(31)]}}
sql("$wpdb->update($p.'ews_departments',['active'=>0],['id'=>%d]);" % ids['old'])
BAD['an archived department'] = {'audience_department_id': ids['old']}
blank = form()
for name, ch in BAD.items():
    n0 = q('SELECT COUNT(*) c FROM {p}ews_polls')[0]['c']
    r = save(fields=blank, **{**{'question': 'Checked?', 'options': ['A', 'B'], 'notify': None}, **ch})
    check('7 refused and not saved: ' + name, r.get('poll_error') and q('SELECT COUNT(*) c FROM {p}ews_polls')[0]['c'] == n0, r)
check('7 guard: an end before the start, one choice, no question', all(save(fields=blank, **{**{'question': 'Checked?', 'options': ['A', 'B'], 'notify': None}, **ch}).get('poll_error') for ch in ({'starts_at': day(4), 'ends_at': day(3)}, {'options': ['A']}, {'question': ''})))
d1 = new('Of a department that closed?', audience_department_id=ids['sales'])
sql("$wpdb->update($p.'ews_polls',['audience_department_id'=>%d],['id'=>%d]);" % (ids['old'], d1))
r = save(d1, show_homepage=None)
check('7 saving a poll of an archived department does not open it to everybody', poll(d1)['audience_department_id'] == str(ids['old']) and r.get('poll_saved') == '1', (r, poll(d1)['audience_department_id']))

# ---------------------------------------------------------------- 8. no choice made for the voter
e8 = new('Nothing ticked?', allow_change='1')
body = cards(emp.req('/app/?ews_view=polls')[1])[e8][1]
radios = re.findall(r'<input type="radio"[^>]*>', body)
check('8 no choice is ticked for somebody who has not voted, and one is asked for', len(radios) == 2 and not [x for x in radios if 'checked' in x] and all('required' in x for x in radios), radios)
check('8 guard: a vote without a choice is refused', vote(emp, e8, '').get('poll_error') == 'choice' and not votes(e8))
vote(emp, e8, 'B')
radios = re.findall(r'<input type="radio"[^>]*>', cards(emp.req('/app/?ews_view=polls')[1])[e8][1])
check('8 guard: changing a vote starts from their own choice', [('checked' in x) for x in radios] == [False, True], radios)

# ---------------------------------------------------------------- 9. participation, 14. transfers and people who left
p9 = new('Who counts?', anonymous=None, audience_department_id=ids['ops'])
vote(emp, p9, 'A')
vote(ola, p9, 'B')
check('9 guard: everybody it is for voted', '2 of 2 voted (100%)' in row(p9), row(p9))
pg = emp.req('/app/?ews_view=polls')[1]
p14 = new('Moved with the form open?', audience_department_id=ids['ops'])
pg = emp.req('/app/?ews_view=polls')[1]
sql("$wpdb->update($p.'ews_employees',['department_id'=>%d],['id'=>%d]);" % (ids['sales'], ids['emp']))
r = row(p9)
check('9 somebody who moved away is not counted among the people it is for now', '1 of 1 voted (100%)' in r, r)
check('9 ...and their vote still counts, and is said', re.search(r'\b1 (more )?vote\b', r) is not None and '50%' in r, r)
check('14 guard: an old form does not let them vote in their former department\'s poll', vote(emp, p14, 'A', None, pg).get('poll_error') == 'not_for_you' and not votes(p14), votes(p14))
go(link(listed(p9), 'archive', p9))
check('14 guard: nor see its results, now that they are in another', p9 not in cards(emp.req('/app/?ews_view=polls')[1]))
check('14 guard: their vote stays in the results and in the file', votes(p9).get(ids['emp']) == 'A' and counted(export(p9)) == (2, 2), counted(export(p9)))
check('9 an old poll does not say how many it was for then', 'of the people it is for today' in row(p9), row(p9))
sql("$wpdb->update($p.'ews_employees',['department_id'=>%d],['id'=>%d]);" % (ids['ops'], ids['emp']))
p15 = new('Left since?', anonymous=None)
vote(ola, p15, 'A')
vote(emp, p15, 'B')
sql("$wpdb->update($p.'ews_employees',['active'=>0],['id'=>%d]);" % ids['ola'])
check('9 somebody who left is not counted as taking part now', '1 of 2 voted (50%)' in row(p15), row(p15))
check('14 guard: what somebody who left voted stays', counted(export(p15)) == (2, 2) and 'Ola Ops' in export(p15))
sql("$wpdb->update($p.'ews_employees',['active'=>1],['id'=>%d]);" % ids['ola'])

# ---------------------------------------------------------------- 13. one moment
p13 = new('One moment?', anonymous=None)
vote(ola, p13, 'A')
u13, pg = link(listed(p13), 'export', p13), emp.req('/app/?ews_view=polls')[1]
text, _ = both(lambda: export(p13, u=u13, headers=pause('SELECT.*voted_at.*FROM.*ews_poll_votes')), lambda: vote(emp, p13, 'B', None, pg))
check('13 the totals and the names of a file are of the same moment', counted(text)[0] == counted(text)[1] > 0, (counted(text), text[:300]))

# ---------------------------------------------------------------- 12. anonymous polls
php("$wpdb->query(\"DELETE FROM {$p}ews_audit_log\");")
p12 = new('Secret?', anonymous='1', allow_change='1')
vote(emp, p12, 'A')
vote(emp, p12, 'B')
log = q("SELECT user_id,action,details FROM {p}ews_audit_log WHERE entity='poll' AND entity_id=%d AND action LIKE 'poll_vote%%'" % p12)
check('12 the Audit Log does not say who voted in an anonymous poll', not log, log)
check('12 ...and the poll remembers that somebody voted in it while it was anonymous', poll(p12).get('names_withheld') == '1', poll(p12).get('names_withheld'))
p12n = new('Not secret?', anonymous=None)
vote(emp, p12n, 'A')
check('12 guard: of a named poll it does', len(q("SELECT id FROM {p}ews_audit_log WHERE entity='poll' AND entity_id=%d AND action='poll_vote'" % p12n)) == 1)
fm = dict(form())
check('12 the form can keep results until the poll closes, and until enough people voted', 'admin_results' in fm and 'min_votes' in fm, sorted(fm))
page = adm.req(PAGE)[1]
check('12 the form does not promise more than there is', 'nobody sees who voted for what' not in page and 'database' in page)
s1 = new('After it closes?', anonymous='1', admin_results='after_close')
vote(emp, s1, 'A')
ap = adm.req(PAGE)[1]
check('12 "only after it closes" holds for administrators too: on the page and for the file', re.search(r'\b(50|100|0)%', row(s1, ap).split('voted', 1)[-1].split(')', 1)[-1]) is None and not link(ap, 'export', s1) and '1 of 3 voted' in row(s1, ap), row(s1, ap))
act('close', s1)
check('12 ...and then they are there', 'A,1' in export(s1) and '100%' in row(s1), row(s1))
s2 = new('Enough people?', anonymous='1', min_votes='3')
for who in (emp, ola):
    vote(who, s2, 'A')
c2 = cards(emp.req('/app/?ews_view=polls')[1]).get(s2, ('', ''))[1]
ap = adm.req(PAGE)[1]
check('12 below the smallest number of votes nobody sees results', 'data-votes' not in c2 and not link(ap, 'export', s2) and '2 of 3 voted' in row(s2, ap) and 'min_votes' in fm, row(s2, ap))
r = save(s2, min_votes='0')
check('12 ...and the number cannot be lowered once somebody voted', poll(s2).get('min_votes') == '3' and r.get('poll_error'), r)
vote(sam, s2, 'B')
c2 = cards(emp.req('/app/?ews_view=polls')[1]).get(s2, ('', ''))[1]
check('12 ...from that number on they do', 'data-votes="2"' in c2 and 'A,2' in export(s2) and 'min_votes' in fm)

# ---------------------------------------------------------------- 11. two permissions
mk, fl, se = Session('pmake', 'pmakepass'), Session('pfile', 'pfilepass'), Session('pset', 'psetpass')
mp, fp = listed(p13, mk), listed(p13, fl)
check('11 Manage polls: the form and the moves, without the files', bool(form(0, mk)) and bool(link(mp, 'archive', p13)) and not link(mp, 'export', p13))
check('11 ...a file asked for with somebody else\'s address is refused', 'Emp One' not in export(p13, mk, None, u13))
check('11 Export poll results: the files, and nothing to change', 'Emp One' in export(p13, fl) and not form(0, fl) and not link(fp, ['archive', 'hide', 'close'], p13))
check('11 ...and an employee has neither', not form(0, emp) and not export(p13, emp, None, u13))

new_poll = {'poll_id': 0, 'question': 'By hand?', 'options': ['A', 'B'], 'active': '1'}
check('11 guard: the same requests made by hand, with a nonce of their own, work for who may', asked(own(mk, 'ews_poll_save', **new_poll)[2]).get('poll_saved') == '1' and 'Emp One' in own(fl, 'ews_poll_export', poll_id=p13)[1])
byhand = int(q("SELECT MAX(id) id FROM {p}ews_polls WHERE question='By hand?'")[0]['id'] or 0)
refused = {}
for who, sess, what in (('files only', fl, ['save', 'publish', 'hide', 'close', 'archive', 'restore', 'reopen', 'homepage']), ('polls only', mk, ['export']), ('employee', emp, ['save', 'export', 'hide', 'close', 'archive', 'homepage'])):
    for w in what:
        for_it = dict(new_poll, question='Not allowed?') if w == 'save' else {'poll_id': byhand, 'rev': poll(byhand)['rev'], 'to': '0'}
        st_, body_, loc_ = own(sess, 'ews_poll_' + w, **for_it)
        if 'Access denied' not in body_ or loc_:
            refused[who, w] = (st_, loc_, body_[:80])
check('11 ...and are refused to everybody else: each form, move and file', byhand and not refused, refused)
check('11 ...and changed nothing', poll(byhand)['status'] == 'active' and poll(byhand)['show_homepage'] == '0' and not q("SELECT id FROM {p}ews_polls WHERE question='Not allowed?'"), poll(byhand))
front = fl.req('/wp-admin/admin.php?page=ews31')[1]
check('11 somebody who has only the polls comes in at the polls, with their style', 'Employee Polls</h1>' in front and 'admin-polls' in front.split('</head>')[0])

# ---------------------------------------------------------------- 10. pages
oldest = new('The oldest open one?', audience_department_id=ids['ops'])
php("""for($i=1;$i<=90;$i++){$wpdb->insert($p.'ews_polls',['question'=>'History '.$i,'status'=>$i%%3?'archived':'active','starts_at'=>$i%%3?null:'2031-01-01 00:00:00','show_homepage'=>1,'anonymous'=>1,'created_at'=>'2026-01-01 00:00:00']);$id=$wpdb->insert_id;
    foreach(['A','B'] as $k=>$o)$wpdb->insert($p.'ews_poll_options',['poll_id'=>$id,'option_text'=>$o,'sort_order'=>$k]);}""".replace('%%', '%'))
sql("$wpdb->query(\"UPDATE {$p}ews_polls SET status='archived' WHERE status='active' AND id<>%d AND question NOT LIKE 'History%%'\");" % oldest)
page = ola.req('/app/?ews_view=polls')[1]
check('10 an open poll stays on the Polls page however many newer ones are archived or scheduled', cards(page).get(oldest, ('',))[0] == 'open', list(cards(page))[:5])
check('10 ...and on Home', oldest in cards(ola.req('/app/')[1]))
past = [x for x in cards(page) if x != oldest]
m = re.search(r'href="([^"]*polls_page=2[^"]*)"', page)
more = cards(ola.req(html.unescape(m.group(1)).replace(B, ''))[1]) if m else {}
check('10 past polls come in pages', len(past) == 20 and len([x for x in more if x != oldest and x not in past]) == 20, (len(past), len(more)))
ap = adm.req(PAGE)[1]
rows = [int(x) for x in re.findall(r'<tr data-poll="(\d+)"', ap)]
check('10 wp-admin shows 20 polls a page, the open ones first', len(rows) == 20 and rows[0] == oldest, (len(rows), rows[:3]))
m = re.search(r'href="([^"]*paged=2[^"]*)"', ap)
rows2 = [int(x) for x in re.findall(r'<tr data-poll="(\d+)"', adm.req(html.unescape(m.group(1)).replace(B, ''))[1])] if m else []
check('10 ...and the others on the next pages', len(rows2) == 20 and not set(rows) & set(rows2), len(rows2))


def queries(path, sess):
    m = re.search(r'POLLSQ=(\d+)', send(sess, path, None, {'X-Polls-Count': '1'})[1])
    return int(m.group(1)) if m else -1


few, many = queries(PAGE + '&poll_state=open', adm), queries(PAGE, adm)
check('10 a page of 20 polls takes no more queries than one with a single poll', 0 < many <= few + 1 and len(rows) == 20, (few, many))

# ---------------------------------------------------------------- the update from 3.31.236
up = json.loads(php("""
    $wpdb->suppress_errors(true);
    foreach(['rev','closed_at','notify','admin_results','min_votes','names_withheld','unseen'] as $c)$wpdb->query("ALTER TABLE {$p}ews_polls DROP COLUMN $c");
    $wpdb->query("DROP TABLE IF EXISTS {$p}ews_poll_notices");
    $wpdb->query("DELETE FROM {$p}ews_polls"); $wpdb->query("DELETE FROM {$p}ews_poll_options"); $wpdb->query("DELETE FROM {$p}ews_poll_votes"); $wpdb->query("DELETE FROM {$p}ews_audit_log");
    $wpdb->insert($p.'ews_audit_log',['user_id'=>1,'action'=>'login','entity'=>'x','entity_id'=>1,'details'=>'','created_at'=>'2026-01-01 00:00:00']);
    $ids=[];
    $log=function($u,$a,$id,$d)use($wpdb,$p){$wpdb->insert($p.'ews_audit_log',['user_id'=>$u,'action'=>$a,'entity'=>'poll','entity_id'=>$id,'details'=>$d,'created_at'=>'2026-03-01 10:00:00']);};
    $uid=(int)$wpdb->get_var("SELECT wp_user_id FROM {$p}ews_employees WHERE id=%d");
    // What the log says of each, in the order it was written: c created, v a vote, u saved again.
    foreach([['Edited after a vote?',0,'cvu'],['Never edited?',0,'cv'],['Edited before the vote?',0,'cuv'],['Anonymous all along?',1,'cvu'],['The log does not go back so far?',0,'v']] as [$q,$anon,$did]){
        $wpdb->insert($p.'ews_polls',['question'=>$q,'status'=>'active','anonymous'=>$anon,'created_at'=>'2026-02-01 00:00:00','updated_at'=>'2026-03-01 10:00:00']);$id=(int)$wpdb->insert_id;
        $wpdb->insert($p.'ews_poll_options',['poll_id'=>$id,'option_text'=>'A','sort_order'=>0]);$o=(int)$wpdb->insert_id;$wpdb->insert($p.'ews_poll_options',['poll_id'=>$id,'option_text'=>'B','sort_order'=>1]);
        $wpdb->insert($p.'ews_poll_votes',['poll_id'=>$id,'option_id'=>$o,'employee_id'=>%d,'user_id'=>$uid,'voted_at'=>'2026-03-01 10:00:00']);
        foreach(str_split($did) as $x)$x==='v'?$log($uid,'poll_vote',$id,'Emp One voted in employee poll #'.$id):$log(1,'poll_saved',$id,($x==='c'?'Created':'Updated').' employee poll: '.$q);
        $ids[]=$id;
    }
    foreach(['ews_polls_names_checked','ews_polls_permissions_made'] as $o)delete_option($o);
    $dump=[$wpdb->get_results("SELECT %s FROM {$p}ews_polls ORDER BY id",ARRAY_A),$wpdb->get_results("SELECT * FROM {$p}ews_poll_options ORDER BY id",ARRAY_A),$wpdb->get_results("SELECT * FROM {$p}ews_poll_votes ORDER BY id",ARRAY_A)];
    update_option('ews_schema_version','3.31.236',false);
    echo wp_json_encode(['ids'=>$ids,'sum'=>md5(wp_json_encode($dump))]);
""" % (ids['emp'], ids['emp'], ','.join(OLD))).splitlines()[-1])
adm.req('/wp-admin/')
adm.req('/wp-admin/')
now = json.loads(php("$dump=[$wpdb->get_results(\"SELECT %s FROM {$p}ews_polls ORDER BY id\",ARRAY_A),$wpdb->get_results(\"SELECT * FROM {$p}ews_poll_options ORDER BY id\",ARRAY_A),$wpdb->get_results(\"SELECT * FROM {$p}ews_poll_votes ORDER BY id\",ARRAY_A)]; echo wp_json_encode(['sum'=>md5(wp_json_encode($dump)),'cols'=>$wpdb->get_col(\"SHOW COLUMNS FROM {$p}ews_polls\"),'failed'=>get_option('ews_schema_failed')]);" % ','.join(OLD)).splitlines()[-1])
check('the update changes no poll, choice or vote there is', now['sum'] == up['sum'] and not now['failed'], now['failed'])
check('...and adds what is new', {'rev', 'closed_at', 'notify', 'admin_results', 'min_votes', 'names_withheld', 'unseen'} <= set(now['cols']), now['cols'])
e0, e1, e2, e3, e4 = [export(x) for x in up['ids']]
check('1 a named poll that was saved again after people voted may have been anonymous: its file has the totals and no names', 'A,1' in e0 and 'Emp One' not in e0, e0)
check('1 ...and so may one whose beginning is no longer in the Audit Log', 'A,1' in e4 and 'Emp One' not in e4, e4)
check('1 guard: one that was named all along has them', 'Emp One' in e1 and 'Emp One' in e2, (e1, e2))
check('1 guard: an anonymous one never does', 'A,1' in e3 and 'Emp One' not in e3, e3)
php("$wpdb->update($p.'ews_polls',['anonymous'=>0],['id'=>%d]);" % up['ids'][3])   # what an older version, put back for a while, would let somebody do
check('1 ...also when somebody unticked Anonymous in an older version that was put back', 'Emp One' not in export(up['ids'][3]), export(up['ids'][3]))
php("$wpdb->update($p.'ews_polls',['anonymous'=>1],['id'=>%d]);" % up['ids'][3])
logs = adm.req('/wp-admin/admin.php?page=ews31-audit')[1]
check('12 the Audit Log page no longer shows who voted in an anonymous poll before this version', 'voted in employee poll #%d<' % up['ids'][1] in logs.replace(' <', '<') and 'voted in employee poll #%d<' % up['ids'][3] not in logs.replace(' <', '<'))
check('12 guard: nothing was taken out of the log itself', len(q("SELECT id FROM {p}ews_audit_log WHERE action='poll_vote'")) == 5)
caps = json.loads(php("$u=get_user_by('login','pset'); $m=get_role('ews_manager'); echo wp_json_encode([user_can($u,'ews_manage_polls'),user_can($u,'ews_export_polls'),$m->has_cap('ews_manage_polls'),$m->has_cap('ews_export_polls'),$m->has_cap('ews_manage_settings')]);").splitlines()[-1])
check('11 the update gives both permissions to whoever has Manage Settings, a role or one person', caps == [True] * 5, caps)
check('11 guard: so they work as before', bool(form(0, se)) and 'A,1' in export(up['ids'][1], se))

print(f'{sum(results)} / {len(results)}')
sys.exit(0 if all(results) else 1)
