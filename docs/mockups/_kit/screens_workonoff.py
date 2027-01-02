"""Work on a day off (docs/tasks/work-on-day-off.md, Step 1 mockups; owner 2027-01-01).

An employee asks to work on a day off or a public holiday (or the manager asks and the employee agrees). Once it is approved, Sign In
opens for that person on that day only. The company chooses in Feature Configuration what the day earns: money (the day-off rate Payroll
already has) or a substitute day, always a whole day, with a minimum of hours. Substitute days are their own leave type: each keeps the
day it was worked for and its last day. Off by default.

The app's pages use the kit's real frames and the plugin's own classes (app-approvals.css, app-requests.css, app-time.css); what Step 2
would add is work-on-day-off.css. "Suggestion" tags (mock-sug) mark what the owner has not confirmed yet; they are not part of the product.
"""
import os
from build import T, Lang, esc, icon, app_page, admin_page, page_doc, sheet, write, gallery, Build
import build as _build

_build.ICONS.setdefault('sun', '<circle cx="12" cy="12" r="4"/><path d="M12 2v2M12 20v2M4.9 4.9l1.4 1.4M17.7 17.7l1.4 1.4M2 12h2M20 12h2M4.9 19.1l1.4-1.4M17.7 6.3l1.4-1.4"/>')
_build.ICONS.setdefault('dayplus', '<rect x="3" y="5" width="18" height="16" rx="2"/><path d="M3 10h18M8 3v4M16 3v4"/><path d="M12 13v5M9.5 15.5h5"/>')

F = 'work-on-day-off'
CSS = 'work-on-day-off.css'
APP = ['app-approvals.css', 'app-requests.css']
NAME = ('العمل في يوم إجازة', 'Work on a day off')
SUB_DAY = ('يوم بديل', 'Substitute day')
MONA, KARIM, HEBA, ADEL, SARA = ('منى عادل', 'Mona Adel'), ('كريم فتحي', 'Karim Fathy'), ('هبة فاروق', 'Heba Farouk'), ('عادل حمدي', 'Adel Hamdy'), ('سارة علي', 'Sara Ali')
REASON = ('جرد المخزن قبل بداية الأسبوع، ولازم يخلص والمحل مقفول.', 'Stock count before the week starts; it has to be done while the shop is closed.')


def t(p):
    return esc(T(*p))


def sug():
    return '<i class="mock-sug">%s</i>' % t(('اقتراح', 'Suggestion'))


def info(text, name='alert', cls=''):
    return '<p class="wfo-dow-info%s">%s<span>%s</span></p>' % (cls, icon(name, 17, 2), text)


def path_html(steps):
    return '<ol class="wfo-apv-path">%s</ol>' % ''.join('<li class="is-%s"><span class="wfo-apv-dot" aria-hidden="true">%s</span><div><b>%s</b><small>%s</small></div></li>' % (
        st, '✓' if st == 'done' else ('✕' if st == 'rejected' else str(i + 1)), t(b), t(s)) for i, (st, b, s) in enumerate(steps))


def item(title, sub, state, label, body='', tone='dayoff'):
    return ('<article class="wfo-apv-item tone-%s"><div class="wfo-apv-who"><div class="wfo-apv-t"><b>%s</b><small>%s</small></div><span class="wfo-apv-state is-%s">%s</span></div>%s</article>') % (
        tone, t(title), t(sub), state, t(label), body)


def more(steps, open_=True):
    return '<details class="wfo-apv-more"%s><summary>%s</summary>%s</details>' % (' open' if open_ else '', t(('مين بيقرّر', 'Who decides it')), path_html(steps))


def small_btn(text, cls='is-bad'):
    return '<div class="wfo-dow-one"><button type="button" class="wfo-apv-btn %s is-sm">%s</button></div>' % (cls, t(text))


# ---------------------------------------------------------------- the employee asks

def new_types():
    groups = [(('الإجازات والساعات', 'Time off and hours'), [
                  ('leave', 'leave', ('إجازة', 'Leave'), ('فاضل من السنوية: 14', 'Annual Leave left: 14')),
                  ('early', 'logout', ('انصراف بدري', 'Early leave'), ('فاضل الشهر ده: 4 ساعات', '4 h left this month')),
                  ('overtime', 'overtime', ('وقت إضافي', 'Overtime'), ('قبل الشغل أو بعده', 'Before or after work')),
                  ('dayoff', 'dayplus', NAME, ('وتاخد بداله يوم', 'And get a day for it'))]),
              (('الحضور والجدول', 'Attendance and schedule'), [
                  ('correction', 'history', ('تصحيح حضور', 'Attendance correction'), ('يوم نسيت فيه البصمة', 'A day you forgot to sign')),
                  ('swap', 'calendar', ('تبديل مع زميل', 'Swap with a colleague'), ('يوم بيوم', 'A day for a day'))])]
    body = ''
    for g, kinds in groups:
        body += '<p class="wfo-new-group">%s</p><div class="wfo-new-types">%s</div>' % (t(g), ''.join(
            '<button type="button" class="wfo-new-type tone-%s%s"><span class="wfo-new-ic" aria-hidden="true">%s</span><b>%s</b><small>%s</small></button>' % (
                k, ' is-shown' if k == 'dayoff' else '', icon(i, 18, 2), t(l), t(s)) for k, i, l, s in kinds))
    return ('<dialog class="wfo-sheet wfo-new" id="mock-sheet" aria-labelledby="mock-sheet-title"><div class="wfo-sheet-body"><div class="wfo-sheet-grip" aria-hidden="true"></div>'
            '<div class="wfo-sheet-head"><h2 id="mock-sheet-title">%s</h2><button type="button" class="wfo-sheet-x" aria-label="%s">%s</button></div>%s</div></dialog>'
            '<script>document.getElementById("mock-sheet").showModal()</script>') % (t(('محتاج إيه؟', 'What do you need?')), t(('إغلاق', 'Close')), icon('close', 18, 2.2), body)


def day_chips(chosen=1, team=False):
    off = ('يوم إجازة', 'A day off') if team else ('يوم إجازتك', 'Your day off')
    days = [(('الخميس 7 يناير', 'Thu 7 Jan'), ('إجازة رسمية: عيد الميلاد', 'Public holiday: Christmas')), (('السبت 9 يناير', 'Sat 9 Jan'), off),
            (('الجمعة 15 يناير', 'Fri 15 Jan'), off)]
    return '<div class="wfo-dow-days" role="group">%s<button type="button" class="wfo-dow-day is-other" aria-pressed="false">%s<b>%s</b></button></div>' % (''.join(
        '<button type="button" class="wfo-dow-day" aria-pressed="%s"><b>%s</b><small>%s</small></button>' % ('true' if i == chosen else 'false', t(d), t(k)) for i, (d, k) in enumerate(days)),
        icon('calendar', 16, 2), t(('يوم تاني', 'Another day')))


def times(a='09:00', b='15:00'):
    return ('<div class="wfo-rq-two"><div class="wfo-rq-field"><label for="d-from">%s</label><input id="d-from" type="time" value="%s"></div>'
            '<div class="wfo-rq-field"><label for="d-to">%s</label><input id="d-to" type="time" value="%s"></div></div><p class="wfo-rq-total">%s<span>%s</span></p>') % (
        t(('من', 'From')), a, t(('لحد', 'To')), b, icon('clock', 16, 2.2), t(('6 ساعات', '6 hours')))


def where():
    opts = [(('المكتب', 'Office'), True), (('من البيت', 'Work from home'), False)]
    return '<div class="wfo-rq-field" role="group"><span class="wfo-rq-label">%s</span><div class="wfo-dow-seg">%s</div></div>' % (
        t(('هتشتغل منين؟', 'Where will you work?')), ''.join('<button type="button" aria-pressed="%s">%s</button>' % ('true' if on else 'false', t(l)) for l, on in opts))


def reward(mode):
    if mode == 'money':
        return ('<div class="wfo-dow-reward is-money"><span class="wfo-dow-ric" aria-hidden="true">%s</span><div><b>%s</b><small>%s</small></div></div>') % (
            icon('cash', 20, 2), t(('هتاخد بدالها فلوس', 'You are paid for it')),
            t(('الساعات اللي بين حضورك وانصرافك بتنزل مع مرتب الشهر بسعر شغل يوم الإجازة.', 'The hours between your Sign In and Sign Out are paid with the month, at the day-off rate.')))
    return ('<div class="wfo-dow-reward"><span class="wfo-dow-ric" aria-hidden="true">%s</span><div><b>%s</b><small>%s</small></div></div>') % (
        icon('dayplus', 20, 2), t(('هتاخد بداله يوم إجازة كامل', 'You get a whole day off for it')),
        t(('لو اشتغلت 4 ساعات أو أكتر. اليوم بينزل في رصيدك بعد ما تسجّل الانصراف، وتقدر تاخده لحد 10 مارس.', 'If you work 4 hours or more. The day is added after you sign out, and you can take it until 10 Mar.')))


def form(mode='day'):
    def make():
        body = ('<div class="wfo-rq-field"><span class="wfo-rq-label">%s</span>%s</div>%s%s%s'
                '<div class="wfo-rq-field"><label for="d-why">%s</label><textarea id="d-why" rows="2">%s</textarea></div>') % (
            t(('اليوم', 'The day')), day_chips(), times(), where(), reward(mode), t(('السبب', 'Reason')), t(REASON))
        s = sheet(T(*NAME), body, T('ابعت الطلب', 'Send request'), note=T('بيروح لمديرك. لما يوافق، الحضور بيفتحلك في اليوم ده بس.', 'It goes to your manager. Once approved, Sign In opens for you on that day only.'))
        return app_page(T('طلباتي', 'My requests'), '', active='dashboard', css_files=APP, feature_css=CSS, who=MONA, fab=s)
    return make


def new_page():
    return app_page(T('طلباتي', 'My requests'), '', active='dashboard', css_files=APP, feature_css=CSS, who=MONA, fab=new_types())


# ---------------------------------------------------------------- My requests

def mine():
    def make():
        mgr = ('المدير المباشر · كريم فتحي', 'Line manager · Karim Fathy')
        got = '<p class="wfo-dow-got">%s<span>%s</span></p>' % (icon('check', 16, 2.4), t((
            'حضور 9:02 وانصراف 3:05: 5 ساعات و58 دقيقة. اتضاف لرصيدك يوم بديل، آخر يوم ليه 24 فبراير.', 'In 9:02, out 3:05: 5 h 58 min. A substitute day was added to your balance; its last day is 24 Feb.')))
        items = [
            item(('الجمعة 15 يناير · 9:00 – 3:00', 'Fri 15 Jan · 9:00 – 15:00'), ('العمل في يوم إجازة · المكتب', 'Work on a day off · Office'), 'waiting', ('مستني', 'Waiting'),
                 more([('now', mgr, ('مستني من النهارده', 'Waiting since today'))]) + small_btn(('اسحب الطلب', 'Withdraw'))),
            item(('السبت 9 يناير · 9:00 – 3:00', 'Sat 9 Jan · 9:00 – 15:00'), ('العمل في يوم إجازة · المكتب', 'Work on a day off · Office'), 'approved', ('اتوافق عليه', 'Approved'),
                 info(t(('الحضور هيفتحلك السبت من 9:00 الصبح.', 'Sign In opens for you on Saturday at 9:00 AM.')), 'clock') + small_btn(('مش هقدر أجي', "I can't come"))),
            item(('السبت 26 ديسمبر · 6 ساعات', 'Sat 26 Dec · 6 hours'), ('العمل في يوم إجازة · المكتب', 'Work on a day off · Office'), 'approved', ('اشتغلته', 'Worked'), got),
            item(('السبت 19 ديسمبر · ساعتين', 'Sat 19 Dec · 2 hours'), ('العمل في يوم إجازة · المكتب', 'Work on a day off · Office'), 'cancelled', ('من غير يوم بديل', 'No day earned'),
                 info(t(('اشتغلت ساعتين، وأقل حاجة 4 ساعات. لو الوقت غلط اطلب تصحيح حضور.', 'You worked 2 hours; the minimum is 4. If the times are wrong, ask for a correction.')))),
        ]
        body = ('<div class="wfo-apv is-mine"><nav class="wfo-apv-filters"><a href="#">%s</a><a href="#" aria-current="true">%s</a><a href="#">%s</a></nav><div class="wfo-apv-list">%s</div></div>') % (
            t(('الكل', 'All')), t(NAME), t(('مستني · 1', 'Waiting · 1')), ''.join(items))
        return app_page(T('طلباتي', 'My requests'), body, active='dashboard', css_files=APP, feature_css=CSS, who=MONA)
    return make


# ---------------------------------------------------------------- the day itself

def signin():
    def make():
        body = ('<div class="ews-time-card wfo-clock"><section class="wfo-clock-hero is-out"><div class="wfo-clock-top"><span class="ews-time-date">%s</span><span class="wfo-clock-shift" dir="ltr">9:00 AM – 3:00 PM</span></div>'
                '<div class="wfo-clock-face"><div class="wfo-clock-avatar"><svg class="wfo-clock-ring" width="132" height="132" viewBox="0 0 200 200" aria-hidden="true"><circle cx="100" cy="100" r="92" class="wfo-ring-track" fill="none" stroke="rgba(255,255,255,.25)" stroke-width="8"/></svg>'
                '<span class="wfo-clock-photo wfo-clock-initials" aria-hidden="true">%s</span></div><div class="wfo-clock-who"><strong class="wfo-clock-name">%s</strong><span class="wfo-clock-meta">%s</span>'
                '<span class="wfo-clock-chip is-dayoff">%s%s</span></div><div class="wfo-clock-time"><span>%s</span><strong dir="ltr">09:02 AM</strong></div></div>'
                '<div class="ews-time-window open" role="status"><strong>%s</strong> %s</div>'
                '<div class="ews-time-actions"><button type="button" class="ews-time-btn sign-in">%s<span>%s</span></button></div></section>'
                '<div class="wfo-panel wfo-dow-today">%s<h3>%s</h3><p>%s</p></div></div>') % (
            t(('السبت 9 يناير 2027', 'Saturday, 9 January 2027')), T('م ع', 'MA'), t(MONA), t(('الحسابات', 'Accounts')), icon('dayplus', 14, 2), t(('يوم إجازة · شغل متوافق عليه', 'Day off · approved work')),
            t(('دلوقتي', 'Now')), t(('الحضور مفتوح ليك النهارده.', 'Sign In is open for you today.')),
            t(('وقتك بيتحسب من 9:00 لحد 3:00. مفيش تأخير في يوم الإجازة.', 'Your time counts from 9:00 to 3:00. There is no lateness on a day off.')),
            icon('arrow', 22, 2.2), t(('تسجيل حضور', 'Sign In')), icon('dayplus', 22, 2), t(('متنساش الانصراف', "Don't forget to sign out")),
            t(('اليوم البديل بيتضاف بعد تسجيل الانصراف، لو اشتغلت 4 ساعات أو أكتر.', 'The substitute day is added once you sign out, if you worked 4 hours or more.')))
        return app_page(T('الحضور / الانصراف', 'Sign In / Out'), body, active='time', css_files=['app-time.css'], feature_css=CSS, who=MONA)
    return make


# ---------------------------------------------------------------- the manager

def approve():
    def make():
        facts = ('<dl class="wfo-dow-facts"><div><dt>%s</dt><dd>%s</dd></div><div><dt>%s</dt><dd>%s</dd></div><div><dt>%s</dt><dd>%s</dd></div><div><dt>%s</dt><dd>%s</dd></div></dl>') % (
            t(('اليوم', 'Day')), t(('السبت 9 يناير (يوم إجازة)', 'Sat 9 Jan (a day off)')), t(('الوقت', 'Time')), t(('9:00 – 3:00 · 6 ساعات · المكتب', '9:00 – 15:00 · 6 hours · Office')),
            t(('السبب', 'Reason')), t(REASON), t(('بتاخد', 'Earns')), t(('يوم بديل، بعد 4 ساعات شغل على الأقل', 'A substitute day, after at least 4 hours of work')))
        card = ('<article class="wfo-apv-item tone-dayoff"><div class="wfo-apv-who"><span class="wfo-apv-av" aria-hidden="true">%s</span><div class="wfo-apv-t"><b>%s</b><small>%s</small></div></div>%s%s%s'
                '<label class="wfo-apv-note"><span>%s</span><textarea rows="2"></textarea></label>'
                '<div class="wfo-apv-acts"><button type="button" class="wfo-apv-btn is-ok">%s</button><button type="button" class="wfo-apv-btn is-bad">%s</button></div></article>') % (
            T('م ع', 'MA'), t(MONA), t(('العمل في يوم إجازة · الحسابات', 'Work on a day off · Accounts')), facts,
            info(t(('في الرصيد يومين بديلين لسه ما اتاخدوش. وفيه طلب متوافق عليه لسارة علي في نفس اليوم.', '2 substitute days in the balance are not taken yet. Sara Ali has an approved request for the same day.')), 'users'),
            more([('now', KARIM, ('مستني قرارك', 'Waiting for you'))]), t(('ملاحظة (مطلوبة للرفض)', 'Note (needed to reject)')), t(('موافقة', 'Approve')), t(('رفض', 'Reject')))
        body = ('<div class="wfo-apv"><button type="button" class="wfo-apv-btn is-new wfo-dow-askbtn">%s<span>%s</span></button>'
                '<nav class="wfo-apv-filters"><a href="#">%s</a><a href="#" aria-current="true">%s</a></nav><div class="wfo-apv-list">%s</div></div>') % (
            icon('dayplus', 18, 2), t(('اطلب من حد يشتغل يوم إجازته', 'Ask someone to work on a day off')), t(('الكل · 3', 'All · 3')), t(('العمل في يوم إجازة · 1', 'Work on a day off · 1')), card)
        return app_page(T('موافقاتي', 'My approvals'), body, active='dashboard', css_files=APP, feature_css=CSS, who=KARIM)
    return make


def ask():
    def make():
        ppl = [(ADEL, ('يوم إجازة', 'A day off'), 1, 0), (SARA, ('يوم إجازة', 'A day off'), 1, 0), (MONA, ('فيه طلب متوافق عليه لليوم ده', 'Already approved for that day'), 0, 1), (('أحمد سمير', 'Ahmed Samir'), ('في إجازة سنوية', 'On annual leave'), 0, 1)]
        rows = ''.join('<label class="wfo-dow-person%s"><input type="checkbox"%s%s><span class="wfo-dow-av" aria-hidden="true">%s</span><span class="wfo-dow-pt"><b>%s</b><small>%s</small></span></label>' % (
            ' is-off' if off else '', ' checked' if on else '', ' disabled' if off else '', ' '.join(w[0] for w in T(*n).split()[:2]), t(n), t(s)) for n, s, on, off in ppl)
        body = ('<div class="wfo-rq-field"><span class="wfo-rq-label">%s</span>%s</div>%s<div class="wfo-rq-field"><span class="wfo-rq-label">%s</span><div class="wfo-dow-people">%s</div></div>'
                '<div class="wfo-rq-field"><label for="d-why">%s</label><textarea id="d-why" rows="2">%s</textarea></div>%s') % (
            t(('اليوم', 'The day')), day_chips(team=True), times(), t(('مين من فريقك؟', 'Who in your team?')), rows, t(('السبب (بيظهر لهم)', 'Reason (they see it)')), t(REASON),
            info(t(('كل واحد بيوافق أو يعتذر بنفسه. ولو اعتذر مفيش حاجة بتتسجّل عليه.', 'Each person agrees or declines. Nothing is recorded against someone who declines.')), 'users'))
        s = sheet(T('اطلب من فريقك يشتغل يوم إجازة', 'Ask your team to work on a day off'), body, T('ابعت لـ 2', 'Send to 2'), icon_name='arrow')
        return app_page(T('موافقاتي', 'My approvals'), '', active='dashboard', css_files=APP, feature_css=CSS, who=KARIM, fab=s)
    return make


def asked():
    def make():
        facts = ('<dl class="wfo-dow-facts"><div><dt>%s</dt><dd>%s</dd></div><div><dt>%s</dt><dd>%s</dd></div><div><dt>%s</dt><dd>%s</dd></div><div><dt>%s</dt><dd>%s</dd></div></dl>') % (
            t(('اليوم', 'Day')), t(('السبت 9 يناير (يوم إجازتك)', 'Sat 9 Jan (your day off)')), t(('الوقت', 'Time')), t(('9:00 – 3:00 · 6 ساعات · المكتب', '9:00 – 15:00 · 6 hours · Office')),
            t(('السبب', 'Reason')), t(REASON), t(('هتاخد', 'You get')), t(('يوم إجازة كامل بداله، لو اشتغلت 4 ساعات أو أكتر', 'A whole day off for it, if you work 4 hours or more')))
        card = ('<article class="wfo-apv-item tone-dayoff"><div class="wfo-apv-who"><span class="wfo-apv-av" aria-hidden="true">%s</span><div class="wfo-apv-t"><b>%s</b><small>%s</small></div></div>%s'
                '<div class="wfo-apv-acts"><button type="button" class="wfo-apv-btn is-ok">%s</button><button type="button" class="wfo-apv-btn">%s</button></div><p class="wfo-dow-quiet">%s</p></article>') % (
            T('ك ف', 'KF'), t(('كريم فتحي بيسألك: تشتغل السبت؟', 'Karim Fathy asks: can you work on Saturday?')), t(('مديرك المباشر · من ساعة', 'Your line manager · an hour ago')), facts,
            t(('موافق', 'I agree')), t(('مش هقدر', "I can't")), t(('لو ما رديتش لحد نهاية اليوم، الطلب بيتقفل لوحده.', 'Without an answer, the request closes at the end of that day.')))
        body = '<div class="wfo-apv"><div class="wfo-apv-list">%s</div></div>' % card
        return app_page(T('طلبات مستنية ردك', 'Waiting for your answer'), body, active='dashboard', css_files=APP, feature_css=CSS, who=ADEL)
    return make


# ---------------------------------------------------------------- the substitute days

def balance():
    def make():
        cells = [(('سنوية', 'Annual'), '14', ('من 21 يوم', 'of 21 days'), 'tone-0'), (('عارضة', 'Casual'), '4', ('من 7 أيام', 'of 7 days'), 'tone-1'), (('أيام بديلة', 'Substitute days'), '2', ('أقربهم لحد 24 فبراير', 'The first until 24 Feb'), 'tone-2 is-on')]
        strip = '<section class="wfo-lr-bals"><div class="wfo-lr-bals-h">%s<b>%s</b></div><div class="wfo-lr-bals-row">%s</div></section>' % (icon('leave', 16, 2), t(('رصيدك', 'Your balance')), ''.join(
            '<div class="wfo-lr-bal %s"><span>%s</span><b>%s</b><small>%s</small></div>' % (c, t(n), v, t(s)) for n, v, s, c in cells))
        rows = [(('السبت 26 ديسمبر', 'Sat 26 Dec'), ('5 ساعات و58 دقيقة', '5 h 58 min'), 'free', ('لحد 24 فبراير', 'Until 24 Feb')),
                (('السبت 9 يناير', 'Sat 9 Jan'), ('6 ساعات', '6 h'), 'free', ('لحد 10 مارس', 'Until 10 Mar')),
                (('السبت 12 ديسمبر', 'Sat 12 Dec'), ('7 ساعات', '7 h'), 'held', ('محجوز لإجازة 18 يناير', 'Kept for the leave of 18 Jan')),
                (('الجمعة 6 نوفمبر', 'Fri 6 Nov'), ('8 ساعات', '8 h'), 'used', ('خدته 30 نوفمبر', 'Taken on 30 Nov')),
                (('السبت 10 أكتوبر', 'Sat 10 Oct'), ('5 ساعات', '5 h'), 'gone', ('خلصت مدته 9 ديسمبر', 'Expired on 9 Dec'))]
        lst = ''.join('<li class="is-%s"><span class="wfo-dow-dot" aria-hidden="true">%s</span><div><b>%s</b><small>%s</small></div><em>%s</em></li>' % (
            st, icon({'free': 'dayplus', 'held': 'lock', 'used': 'check', 'gone': 'close'}[st], 16, 2.2), esc(T('اشتغلت ', 'Worked ') + T(*d)), t(h), t(s)) for d, h, st, s in rows)
        body = ('<div class="wfo-apv is-mine">%s<section class="wfo-dow-card"><h3>%s</h3><p>%s</p><ul class="wfo-dow-list">%s</ul>'
                '<button type="button" class="wfo-apv-btn is-new wfo-dow-askbtn">%s%s</button></section></div>') % (
            strip, t(('أيامك البديلة', 'Your substitute days')), t(('كل يوم إجازة اشتغلته ليه يوم كامل بمرتبه. الأقرب في المدة بيتاخد الأول.', 'Each day off you worked gives one whole paid day. The one that ends first is taken first.')),
            lst, icon('leave', 18, 2.2), t(('خُد يوم بديل', 'Take a substitute day')))
        return app_page(T('طلباتي', 'My requests'), body, active='vacation', css_files=APP, feature_css=CSS, who=MONA)
    return make


def take():
    def make():
        body = ('<div class="wfo-rq-field"><label for="v-type">%s</label><select id="v-type"><option>%s</option></select></div>'
                '<div class="wfo-rq-two"><div class="wfo-rq-field"><label for="v-a">%s</label><input id="v-a" type="text" value="%s"></div><div class="wfo-rq-field"><label for="v-b">%s</label><input id="v-b" type="text" value="%s"></div></div>'
                '<p class="wfo-rq-total">%s<span>%s</span></p>%s') % (
            t(('نوع الإجازة', 'Leave type')), t(('يوم بديل · فاضل 2', 'Substitute day · 2 left')), t(('من', 'From')), t(('الثلاثاء 2 فبراير', 'Tue 2 Feb')), t(('لحد', 'To')), t(('الثلاثاء 2 فبراير', 'Tue 2 Feb')),
            icon('calendar', 16, 2.2), t(('يوم عمل واحد', '1 working day')),
            info(t(('هياخد يوم السبت 26 ديسمبر (مدته لحد 24 فبراير). لو الإجازة اترفضت أو اتلغت، اليوم بيرجعلك بنفس المدة.', 'It uses the day of Sat 26 Dec (until 24 Feb). If the leave is refused or cancelled, the day comes back with the same last day.')), 'dayplus'))
        s = sheet(T('إجازة', 'Leave'), body, T('ابعت الطلب', 'Send request'), note=T('بتمشي في نفس موافقات الإجازات، وبمرتب كامل.', 'It follows the usual leave approvals, at full pay.'))
        return app_page(T('طلباتي', 'My requests'), '', active='vacation', css_files=APP, feature_css=CSS, who=MONA, fab=s)
    return make


def pushes():
    def make():
        msgs = [(('كريم فتحي بيسألك: تشتغل السبت؟', 'Karim Fathy asks: can you work on Saturday?'), ('السبت 9 يناير، 9:00 – 3:00، وتاخد بداله يوم. رد من «موافقاتي».', 'Sat 9 Jan, 9:00 – 15:00, and you get a day for it. Answer in My approvals.')),
                (('اتوافق على شغلك يوم السبت', 'Your Saturday work is approved'), ('الحضور هيفتحلك السبت 9 يناير من 9:00 لحد 3:00.', 'Sign In opens for you on Sat 9 Jan from 9:00 to 15:00.')),
                (('اتضاف لرصيدك يوم بديل', 'A substitute day was added'), ('عن السبت 9 يناير. تقدر تاخده لحد 10 مارس.', 'For Sat 9 Jan. You can take it until 10 Mar.')),
                (('يومك البديل قرب يخلص', 'Your substitute day ends soon'), ('يوم السبت 26 ديسمبر آخره 24 فبراير. فاضل أسبوعين.', 'The one of Sat 26 Dec ends on 24 Feb: two weeks left.'))]
        body = '<div class="mock-lock"><div class="mock-lock-time" dir="ltr">9:41</div><div class="mock-lock-date">%s</div>%s</div>' % (t(('الإشعارات اللي بتوصل للموظف', 'What the employee is told')), ''.join(
            '<div class="mock-push"><span class="mock-push-icon">WO</span><div class="mock-push-body"><div class="mock-push-top"><span>WORKFORCE ONE</span></div><strong>%s</strong>%s</div></div>' % (t(a), t(b)) for a, b in msgs))
        return page_doc(T('الإشعارات', 'Notifications'), '<link rel="stylesheet" href="%smock.css">' % Build.kit, '<body style="margin:0">%s</body>' % body)
    return make


# ---------------------------------------------------------------- wp-admin

SUBMENU = [('requests', ('مركز الطلبات', 'Requests Hub')), ('leaves', ('الإجازات', 'Leaves')), ('approvals', ('مسارات الموافقة', 'Approval Workflows')), ('features', ('إعدادات الميزات', 'Feature Configuration'))]


def hr_days():
    def make():
        rows = [(MONA, ('السبت 26 ديسمبر', 'Sat 26 Dec'), '5:58', ('24 فبراير', '24 Feb'), ('متاح', 'Free'), 'ok', ''), (MONA, ('السبت 9 يناير', 'Sat 9 Jan'), '6:00', ('10 مارس', '10 Mar'), ('متاح', 'Free'), 'ok', ''),
                (ADEL, ('الخميس 7 يناير · عيد الميلاد', 'Thu 7 Jan · Christmas'), '7:10', ('8 مارس', '8 Mar'), ('محجوز لإجازة 20 يناير', 'Kept for the leave of 20 Jan'), 'hold', ''),
                (SARA, ('السبت 2 يناير', 'Sat 2 Jan'), '2:15', ('—', '—'), ('أقل من 4 ساعات: مفيش يوم', 'Under 4 hours: no day'), 'bad', ''),
                (KARIM, ('السبت 2 يناير', 'Sat 2 Jan'), '—', ('—', '—'), ('ناقص انصراف: مستني تصحيح', 'No Sign Out: waiting for a correction'), 'wait', '')]
        cards = ''.join('<li class="is-%s"><div class="wfo-dow-hr-h"><b>%s</b><span>%s</span></div><p>%s</p><p>%s</p>%s</li>' % (
            k, t(n), t(s), esc(T('اشتغل: ', 'Worked: ') + T(*d) + ' · ' + T('الساعات ', 'hours ') + h), esc(T('آخر يوم: ', 'Last day: ') + T(*e)),
            '<div class="wfo-dow-hr-a"><button class="button" type="button">%s</button><button class="button" type="button">%s</button></div>' % (t(('مد المدة', 'Extend')), t(('شيل اليوم', 'Remove'))) if k == 'ok' else '')
            for n, d, h, e, s, k, _ in rows)
        body = ('<h1>%s</h1><div class="wfo-dow-hr"><div class="wfo-dow-nums"><div><b>7</b><span>%s</span></div><div><b>2</b><span>%s</span></div><div><b>1</b><span>%s</span></div></div>'
                '<ul class="wfo-dow-hr-l">%s</ul><p class="description">%s</p></div>') % (
            t(('الأيام البديلة', 'Substitute days')), t(('متاحة للموظفين', 'free')), t(('هتخلص خلال أسبوعين', 'end within 2 weeks')), t(('محتاجة مراجعة', 'to check')), cards,
            t(('مد المدة أو شيل اليوم بيطلب سبب، وبيتسجّل مين عملها، والموظف بيوصله إشعار.', 'Extending or removing asks for a reason, is written in the Audit Log and the employee is told.')))
        return admin_page(T('الأيام البديلة', 'Substitute days'), body, SUBMENU, 'leaves', css_files=('admin-features.css',), feature_css=CSS)
    return make


def settings():
    def make():
        def row(label, inner, note='', s=False):
            return '<div class="wfo-dow-set"><div class="wfo-dow-set-l"><b>%s</b>%s</div>%s%s</div>' % (t(label), sug() if s else '', inner, ('<p class="description">%s</p>' % t(note)) if note else '')

        def num(v, unit):
            return '<span class="wfo-dow-num"><input type="number" value="%s"> %s</span>' % (v, t(unit))

        def chk(l):
            return '<label class="wfo-dow-chk"><input type="checkbox" checked> %s</label>' % t(l)
        radios = ('<label class="wfo-dow-opt"><input type="radio" name="r"><span><b>%s</b><small>%s</small></span></label><label class="wfo-dow-opt is-on"><input type="radio" name="r" checked><span><b>%s</b><small>%s</small></span></label>') % (
            t(('فلوس', 'Money')), t(('الساعات بتنزل في المرتب بسعر شغل يوم الإجازة (من إعدادات المرتبات).', 'The hours are paid at the day-off rate (from Payroll\'s settings).')),
            t(SUB_DAY), t(('يوم إجازة كامل بمرتبه، له رصيد لوحده.', 'A whole paid day off, with a balance of its own.')))
        body = ('<h1>%s</h1><form class="wfo-dow-fc" onsubmit="return false"><div class="wfo-dow-fc-h"><div><h3>%s</h3><p>%s</p></div><span class="wfo-dow-tg"><i></i>%s</span></div>'
                '%s%s%s%s%s%s<div class="wfo-dow-note">%s<p>%s</p></div><div class="wfo-dow-fc-f"><span>%s</span><button class="button button-primary" type="button">%s</button></div></form>') % (
            t(('إعدادات الميزات', 'Feature Configuration')), t(NAME), t(('الموظف يطلب يشتغل يوم إجازته، ولما يتوافق الحضور بيفتحله في اليوم ده بس. مقفولة لحد ما تفتحها.', 'An employee asks to work on a day off; once approved, Sign In opens for them on that day only. Off until you switch it on.')),
            t(('شغالة', 'On')),
            row(('الموظف بياخد إيه؟', 'What does the day earn?'), radios),
            row(('أقل ساعات عشان ياخد اليوم', 'Fewest hours to earn the day'), num(4, ('ساعات', 'hours')), ('أقل من كده مفيش يوم بديل، والموارد البشرية بيوصلها تنبيه.', 'Below it there is no day, and HR is told.')),
            row(('اليوم البديل صالح لمدة', 'A substitute day can be taken for'), num(60, ('يوم من يوم الشغل', 'days from the day worked')), ('بيوصله تذكير قبل ما يخلص بأسبوعين.', 'They are reminded two weeks before it ends.'), True),
            row(('الإجازات الرسمية', 'Public holidays'), chk(('ينفع يطلب يشتغل فيها كمان', 'Can be asked for too')), '', True),
            row(('المدير', 'The manager'), chk(('يقدر يطلب من موظف، والموظف يوافق أو يعتذر', 'Can ask an employee, who agrees or declines')), '', True),
            row(('مين بيوافق؟', 'Who approves?'), '<p class="wfo-dow-path">%s <a href="#">%s</a></p>' % (t(('المدير المباشر', 'Line manager')), t(('غيّره', 'Change it')))),
            icon('alert', 18, 2), '%s %s' % (t(('طول ما الميزة شغالة، الوقت الإضافي في يوم إجازة بيتطلب من هنا بس، عشان اليوم ما يتحسبش مرتين.', 'While this is on, overtime on a day off is asked for only here, so a day is never counted twice.')), sug()),
            t(('فيه تعديلات ما اتحفظتش', 'Changes not saved')), t(('حفظ القسم ده', 'Save this section')))
        return admin_page(T('إعدادات الميزات', 'Feature Configuration'), body, SUBMENU, 'features', css_files=('admin-features.css',), feature_css=CSS)
    return make


SCREENS = [('new', lambda: new_page), ('form', form), ('form-money', lambda: form('money')), ('mine', mine), ('signin', signin), ('approve', approve), ('ask', ask), ('asked', asked),
           ('balance', balance), ('take', take), ('pushes', pushes), ('hr-days', hr_days), ('settings', settings)]


def build():
    d = os.path.join(Build.out, F)
    src = os.path.join(_build.ROOT, F, CSS)
    os.makedirs(d, exist_ok=True)
    css = open(src).read()
    for n in (CSS, CSS.replace('.css', '-rtl.css')):   # logical properties only: the -rtl copy is identical
        open(os.path.join(d, n), 'w').write(css)
    for slug, f in SCREENS:
        write(F, slug, f())
    gallery(F, 'Work on a day off — mockups (Step 1)',
            '<p>An employee asks to work on a day off or a public holiday, or the manager asks and the employee agrees. Once approved, Sign In opens for that person on that day only. '
            'The company chooses what it earns: money, or a whole substitute day with its own balance. Off by default.</p>'
            '<p><b>Decided by the owner (1 Jan 2027):</b> the company chooses money or a substitute day; a substitute day is always a whole day, with a minimum of hours the company sets. '
            '<b>Still suggestions</b> (tagged on the settings screen): public holidays included, the manager may ask, 60 days to take it, overtime on a day off only through this request.</p>',
            [('1. The employee asks', '', [('new', 'New request: a new type', 'phone'), ('form', 'The form (the company gives a substitute day)', 'phone'), ('form-money', 'The same form when the company pays money', 'phone')]),
             ('2. The manager', '', [('approve', 'My approvals: the request', 'phone'), ('ask', 'The manager asks the team', 'phone'), ('asked', 'The employee agrees or declines', 'phone')]),
             ('3. The day and after', '', [('signin', 'Sign In opens on the approved day', 'phone'), ('mine', 'My requests: waiting, approved, worked, too short', 'phone'), ('pushes', 'Notifications', 'phone')]),
             ('4. The substitute days', '', [('balance', 'The balance: where each day came from and its last day', 'phone'), ('take', 'Taking one: an ordinary leave request', 'phone'), ('hr-days', 'HR: every substitute day', 'phone')]),
             ('5. Settings', '', [('settings', 'Feature Configuration → Requests & approvals', 'phone')])])
