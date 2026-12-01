"""Leave attachments (owner request 2026-11-30: "sick leave should allow uploading a photo the manager can see before approving";
decisions and design in docs/tasks/leave-attachments.md).

Off by default. When on, each leave type is set to no files / optional / required (wp-admin → Leaves). A photo or PDF, up to 3
files, 10 MB each. The employee adds or removes files while the request waits (after level 1 acts: add only); they lock at the
decision. Seen by the employee, the approvers on the path, administrators and the new "See leave attachments" permission. Deleted
12 months after the leave's last day (the request stays, with a note).

The app screens start from the real My requests snapshot (_kit/snap/requests.{ar,en}.html, 3.31.157); leave-files.css is what
Step 2 would ship (logical properties, so its -rtl copy is identical).
"""
import base64, os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from build import T, Lang, esc, icon, admin_page, write, gallery, Build

F = 'leave-attachments'
KIT = os.path.dirname(os.path.abspath(__file__))
SUB = [('dash', ('لوحة التحكم', 'Dashboard')), ('emp', ('الموظفين', 'Employees')), ('leaves', ('الإجازات', 'Leaves')),
       ('hub', ('مركز الطلبات', 'Requests Hub')), ('roles', ('الأدوار والصلاحيات', 'Roles & Permissions')), ('feat', ('إعدادات الميزات', 'Feature Configuration'))]

# A sample photo of a medical report (drawn, no real data), as the approver's thumbnail and the viewer show it.
REPORT_SVG = ('<svg xmlns="http://www.w3.org/2000/svg" width="900" height="1200" viewBox="0 0 900 1200">'
              '<rect width="900" height="1200" fill="#d9d4c8"/><g transform="rotate(-2 450 600)"><rect x="90" y="70" width="720" height="1060" rx="6" fill="#fbfaf6"/>'
              '<rect x="140" y="120" width="90" height="90" rx="12" fill="#e2f0ec"/><path d="M185 140v50M160 165h50" stroke="#1f8a70" stroke-width="14" stroke-linecap="round"/>'
              '<rect x="260" y="130" width="380" height="26" rx="6" fill="#2b3a4a"/><rect x="260" y="175" width="250" height="16" rx="5" fill="#9aa4b0"/>'
              '<rect x="140" y="250" width="620" height="4" fill="#1f8a70"/>'
              + ''.join('<rect x="140" y="%d" width="%d" height="14" rx="5" fill="#b9c0c8"/>' % (300 + i * 46, w) for i, w in enumerate([520, 600, 430, 580, 610, 360, 540, 600, 470, 300]))
              + '<rect x="140" y="800" width="230" height="16" rx="5" fill="#6b7682"/><path d="M150 900c40-50 70 30 110-10s60-40 90 0 50 10 80-20" stroke="#2c4fa3" stroke-width="5" fill="none"/>'
              '<circle cx="640" cy="900" r="70" fill="none" stroke="#b03a48" stroke-width="6" opacity=".7"/><circle cx="640" cy="900" r="52" fill="none" stroke="#b03a48" stroke-width="3" opacity=".7"/>'
              '</g></svg>')
PHOTO = 'data:image/svg+xml;base64,' + base64.b64encode(REPORT_SVG.encode()).decode()


def shell(body, extra_head='', after=''):
    """The real My requests page (snapshot) with `body` in place of the list."""
    h = open(os.path.join(KIT, 'snap', 'requests.%s.html' % Lang.code)).read().replace('{ASSETS}', Build.assets)
    a = h.index('<div class="wfo-apv is-mine">')
    b = h.index('<dialog class="wfo-sheet wfo-new"')
    css = '<link rel="stylesheet" href="leave-files%s.css">' % ('-rtl' if Lang.rtl() else '')
    return h[:a].replace('</head>', css + extra_head + '</head>', 1) + body + h[b:].replace('</body>', after + '</body>', 1)


# ---------------------------------------------------------------- the pieces Step 2 adds

def tile(kind, name, size, remove=False, deleted=False):
    """One file: a photo thumbnail (opens the viewer), a PDF, or a deleted one."""
    if deleted:
        return '<li class="wfo-lf-tile is-gone">%s<span><b>%s</b><small>%s</small></span></li>' % (
            icon('close', 16, 2), esc(T('اتمسح', 'Deleted')), esc(T('بعد 12 شهر من آخر يوم في الإجازة', '12 months after the leave\'s last day')))
    x = ('<button type="button" class="wfo-lf-x" aria-label="%s">%s</button>' % (esc(T('امسح %s', 'Remove %s') % name), icon('close', 14, 2.4))) if remove else ''
    if kind == 'photo':
        return ('<li class="wfo-lf-tile is-photo"><a href="%s" data-wfo-photo aria-label="%s"><img src="%s" alt=""></a><span><b>%s</b><small>%s</small></span>%s</li>') % (
            PHOTO, esc(name), PHOTO, esc(name), esc(size), x)
    return ('<li class="wfo-lf-tile is-pdf"><a href="#" class="wfo-lf-doc" aria-label="%s"><span class="wfo-lf-pdf">PDF</span></a><span><b>%s</b><small>%s</small></span>%s</li>') % (
        esc(name), esc(name), esc(size), x)


def tiles(files, remove=False, add=None, note=None):
    out = '<ul class="wfo-lf-tiles">%s' % ''.join(tile(*f, remove=remove) if f[0] != 'gone' else tile('', '', '', deleted=True) for f in files)
    if add:
        out += ('<li class="wfo-lf-add"><label>%s<span>%s</span><input type="file" accept="image/*,application/pdf" hidden></label></li>') % (icon('plus', 18, 2.2), esc(T(*add)))
    out += '</ul>'
    if note:
        out += '<p class="wfo-lf-note">%s%s</p>' % (icon(note[0], 14, 2), esc(T(*note[1])))
    return '<div class="wfo-lf">%s</div>' % out


def files2():
    return [('photo', T('تقرير-طبي.jpg', 'medical-report.jpg'), T('صورة · 640 KB', 'Photo · 640 KB')), ('pdf', T('روشتة.pdf', 'prescription.pdf'), T('PDF · 1.2 MB', 'PDF · 1.2 MB'))]


# ---------------------------------------------------------------- 1. the new request sheet

def field(state):
    """The files field in the leave sheet, shown when the chosen type takes files."""
    chips = ''
    if state in ('chosen', 'error'):
        items = [(T('IMG_2041.jpg', 'IMG_2041.jpg'), T('صورة · 620 KB بعد التصغير', 'Photo · 620 KB after resizing'), '')]
        if state == 'error':
            items.append((T('scan-full.pdf', 'scan-full.pdf'), T('12.4 MB · أكبر من 10 MB', '12.4 MB · over 10 MB'), ' is-bad'))
        else:
            items.append((T('روشتة.pdf', 'prescription.pdf'), 'PDF · 1.2 MB', ''))
        chips = '<ul class="wfo-lf-chips">%s</ul>' % ''.join(
            '<li class="wfo-lf-chip%s">%s<span><b>%s</b><small>%s</small></span><button type="button" aria-label="%s">%s</button></li>' % (
                cls, icon('alert' if cls else 'id', 16, 2), esc(n), esc(s), esc(T('شيل', 'Remove')), icon('close', 14, 2.4)) for n, s, cls in items)
    req = state == 'required'
    err = ''
    if state == 'error':
        err = '<p class="wfo-lf-err" role="alert">%s</p>' % esc(T('الملف ده أكبر من 10 MB. صوّره بدل ما تبعته PDF، أو ابعت نسخة أصغر.', 'This file is over 10 MB. Take a photo of it instead, or send a smaller copy.'))
    if req:
        err = '<p class="wfo-lf-err" role="alert">%s</p>' % esc(T('النوع ده محتاج تقرير طبي أو ملف. صوّره أو اختاره قبل ما تبعت.', 'This leave type needs a medical report or another file. Take a photo or choose one before sending.'))
    return ('<div class="wfo-rq-field wfo-lf-field"><label>%s <span class="wfo-optional">%s</span></label>'
            '<div class="wfo-lf-pick"><label class="wfo-lf-btn">%s<span>%s</span><input type="file" accept="image/*" capture="environment" hidden></label>'
            '<label class="wfo-lf-btn">%s<span>%s</span><input type="file" accept="image/*,application/pdf" multiple hidden></label></div>%s%s'
            '<p class="wfo-lf-hint">%s</p></div>') % (
        esc(T('تقرير طبي أو ملف', 'Medical report or other file')), esc(T('(مطلوب)', '(required)') if req else T('(اختياري)', '(optional)')),
        icon('camera', 18, 2), esc(T('صوّر', 'Take a photo')), icon('upload', 18, 2), esc(T('اختار ملف', 'Choose a file')), chips, err,
        esc(T('صورة أو PDF · لحد 3 ملفات · 10 MB للملف. مديرك والموارد البشرية بس اللي يشوفوه.', 'Photo or PDF · up to 3 files · 10 MB each. Only your managers and HR can see it.')))


def sheet(state):
    def make():
        h = shell('<div class="wfo-apv is-mine"></div>',
                  after='<script>document.getElementById("wfo-new-leave").showModal()</script>')
        # Sick Leave chosen, with its file rule on the option (only when the feature is on)
        h = h.replace('<option value="29" ', '<option value="29" selected data-files="%s" ' % ('required' if state == 'required' else 'optional'), 1)
        h = h.replace('<form method="post" action="#" class="wfo-sheet-body">', '<form method="post" action="#" class="wfo-sheet-body" enctype="multipart/form-data">', 1)
        a = h.index('<dialog class="wfo-sheet" id="wfo-new-leave"')
        r = h.index('<div class="wfo-rq-field"><label for="wfo-new-leave-reason">', a)
        return h[:r] + field(state) + h[r:]
    return make


# ---------------------------------------------------------------- 2. My requests (the employee)

def mine_item(title, sub, when, state, label, body, tone='leave'):
    return ('<article class="wfo-apv-item tone-%s"><div class="wfo-apv-who"><div class="wfo-apv-t"><b>%s</b><small>%s</small></div><span class="wfo-apv-state is-%s">%s</span></div>%s</article>') % (
        tone, esc(T(*title)), esc(' · '.join(x for x in (T(*sub), T(*when)) if x)), state, esc(T(*label)), body)


def mine(toast=None):
    def make():
        items = [
            mine_item(('إجازة مرضية · 29 نوفمبر – 1 ديسمبر', 'Sick Leave · 29 Nov – 1 Dec'), ('3 أيام', '3 days'), ('طلبتها النهارده', 'Asked today'), 'waiting', ('مستني · المستوى 1 من 2', 'Waiting · level 1 of 2'),
                      tiles(files2(), remove=True, add=('ضيف ملف', 'Add a file'),
                            note=('alert', ('تقدر تضيف أو تمسح ملفات لحد ما مديرك يقرر.', 'You can add or remove files until your manager decides.'))) +
                      '<details class="wfo-apv-withdraw"><summary class="wfo-apv-btn is-bad is-sm">%s</summary></details>' % esc(T('اسحب الطلب', 'Withdraw'))),
            mine_item(('إجازة مرضية · 16–17 نوفمبر', 'Sick Leave · 16–17 Nov'), ('يومين', '2 days'), ('الأحد 15 نوفمبر', 'Sun 15 Nov'), 'waiting', ('مستني · المستوى 2 من 2', 'Waiting · level 2 of 2'),
                      tiles([files2()[0]], add=('ضيف ملف', 'Add a file'),
                            note=('alert', ('المستوى الأول وافق: تقدر تضيف ملفات، بس مش تمسحها.', 'Level 1 has approved: you can add files, not remove them.')))),
            mine_item(('إجازة مرضية · 3–4 نوفمبر', 'Sick Leave · 3–4 Nov'), ('يومين', '2 days'), ('الاثنين 2 نوفمبر', 'Mon 2 Nov'), 'approved', ('اتوافق عليها', 'Approved'),
                      tiles([files2()[0]], note=('lock', ('الملفات اتقفلت بعد القرار.', 'Files are locked after the decision.')))),
            mine_item(('إجازة مرضية · 10 أكتوبر 2025', 'Sick Leave · 10 Oct 2025'), ('', ''), ('الخميس 9 أكتوبر 2025', 'Thu 9 Oct 2025'), 'approved', ('اتوافق عليها', 'Approved'),
                      tiles([('gone', '', '')])),
        ]
        t = '<div class="wfo-apv-toast is-ok" role="status">%s</div>' % esc(T(*toast)) if toast else ''
        body = ('<div class="wfo-apv is-mine">%s<div class="wfo-apv-bar"><span class="wfo-apv-bar-gap"></span><button type="button" class="wfo-apv-btn is-new">+ %s</button></div>'
                '<nav class="wfo-apv-filters"><a href="#">%s</a><a href="#" aria-current="true">%s</a><a href="#">%s</a></nav><div class="wfo-apv-list">%s</div></div>') % (
            t, esc(T('طلب جديد', 'New request')), esc(T('الكل', 'All')), esc(T('إجازات', 'Leave')), esc(T('مستني · 2', 'Waiting · 2')), ''.join(items))
        return shell(body)
    return make


# ---------------------------------------------------------------- 3. My approvals (the manager)

def card(name, ini, title, what, pills, files_html, late=False):
    return ('<article class="wfo-apv-item tone-leave%s"><form onsubmit="return false"><div class="wfo-apv-who"><span class="wfo-apv-av" aria-hidden="true">%s</span>'
            '<div class="wfo-apv-t"><b>%s</b><small>%s</small></div></div><p class="wfo-apv-what">%s</p><div class="wfo-apv-meta">%s</div>%s'
            '<details class="wfo-apv-more"><summary>%s</summary></details><div class="wfo-apv-acts"><button class="wfo-apv-btn is-ok">%s</button><button class="wfo-apv-btn is-bad">%s</button></div></form></article>') % (
        ' is-late' if late else '', esc(ini), esc(T(*name)), esc(T(*title)), esc(T(*what)),
        ''.join('<span class="wfo-apv-pill%s">%s</span>' % (c, esc(T(*p))) for p, c in pills), files_html,
        esc(T('التفاصيل', 'Details')), esc(T('وافق', 'Approve')), esc(T('ارفض', 'Reject')))


def approvals(viewer=False):
    def make():
        cards = [
            card(('منى عادل', 'Mona Adel'), T('مع', 'MA'), ('إجازة · إجازة مرضية', 'Leave · Sick Leave'), ('29 نوفمبر – 1 ديسمبر · 3 أيام · "دور برد وحرارة"', '29 Nov – 1 Dec · 3 days · "Flu and fever"'),
                 [(('المستوى 1 من 2', 'Level 1 of 2'), ''), (('مستني ساعتين شغل', 'Waiting 2 working h'), ''), (('2 ملف مرفق', '2 files attached'), ' is-brand')],
                 tiles(files2())),
            card(('كريم ناجي', 'Karim Nagi'), T('كن', 'KN'), ('إجازة · إجازة مرضية', 'Leave · Sick Leave'), ('30 نوفمبر · يوم واحد', '30 Nov · 1 day'),
                 [(('المستوى 1 من 2', 'Level 1 of 2'), ''), (('مفيش ملف مرفق', 'No file attached'), ' is-warn')],
                 '<p class="wfo-lf-note is-warn">%s%s</p>' % (icon('alert', 14, 2), esc(T('النوع ده بقى محتاج ملف بعد ما الطلب اتبعت. تقدر تقرر عادي.', 'This type started needing a file after the request was sent. You can still decide it.')))),
        ]
        body = ('<div class="wfo-apv"><div class="wfo-apv-bar"><nav class="wfo-apv-filters"><a href="#" aria-current="true">%s</a><a href="#">%s</a></nav></div><div class="wfo-apv-list">%s</div></div>') % (
            esc(T('الكل', 'All')), esc(T('إجازات', 'Leave')), ''.join(cards))
        h = shell(body)
        h = h.replace('My requests</h1>', 'My approvals</h1>').replace('طلباتي</h1>', 'موافقاتي</h1>')
        if viewer:
            v = ('<div class="wfo-photo-view is-ready" role="dialog" aria-modal="true"><button type="button" class="wfo-photo-x" aria-label="%s">×</button><img src="%s" alt="%s"></div>') % (
                esc(T('إغلاق', 'Close')), PHOTO, esc(T('تقرير-طبي.jpg', 'medical-report.jpg')))
            h = h.replace('</body>', v + '</body>', 1)
        return h
    return make


# ---------------------------------------------------------------- 4. wp-admin

def features(state):
    def make():
        on = state != 'off'
        blocked = state == 'blocked'
        notice = ''
        if blocked:
            notice = '<div class="notice notice-error inline"><p><b>%s</b> %s</p></div>' % (
                esc(T('مينفعش تتشغّل.', 'Cannot be turned on.')),
                esc(T('السيرفر بيسمح بفتح الملفات الخاصة برابط مباشر، والملفات دي طبية. ظبّط السيرفر (القاعدة في «صحة النظام») أو حدّد WFO_PRIVATE_DIR برّه الموقع، وبعدين شغّلها.',
                      'This server lets private files be opened by a direct link, and these files are medical. Fix the server (the rule is on System Health) or set WFO_PRIVATE_DIR outside the site, then turn it on.')))
        months = ''.join('<option%s>%s</option>' % (' selected' if m == 12 else '', esc(T('%d شهر', '%d months') % m)) for m in (3, 6, 12, 24, 36))
        body = ('<h1>%s</h1><p>%s</p><div class="wfo-lf-admin">%s<h2>%s %s <span class="wfo-lf-%s">%s</span></h2><p>%s</p>'
                '<p><label><input type="checkbox"%s%s> %s</label></p>'
                '<table class="form-table" role="presentation"><tr><th scope="row">%s</th><td><select>%s</select><p class="description">%s</p></td></tr>'
                '<tr><th scope="row">%s</th><td>%s</td></tr><tr><th scope="row">%s</th><td>%s</td></tr></table></div>') % (
            esc(T('إعدادات الميزات', 'Feature Configuration')), esc(T('… باقي الإعدادات زي ما هي', '… the other settings as today')), notice,
            icon('id', 18, 2), esc(T('مرفقات الإجازات', 'Leave attachments')), 'on' if on and not blocked else 'off', esc(T('شغالة', 'On') if on and not blocked else T('مقفولة', 'Off')),
            esc(T('الموظف يرفع صورة أو PDF (تقرير طبي مثلاً) مع طلب الإجازة، والمدير يشوفه قبل ما يقرر. صورة أو PDF، لحد 3 ملفات، 10 MB للملف.',
                  'The employee uploads a photo or PDF (a medical report, say) with a leave request, and the manager sees it before deciding. Photo or PDF, up to 3 files, 10 MB each.')),
            ' checked' if on and not blocked else '', ' disabled' if blocked else '', esc(T('تشغيل مرفقات الإجازات', 'Turn on leave attachments')),
            esc(T('امسح الملفات بعد', 'Delete files after')), months,
            esc(T('من آخر يوم في الإجازة. الطلب نفسه بيفضل، ومكتوب عليه إن الملف اتمسح. الطلبات المستنية ملفاتها مبتتمسحش.',
                  'From the leave\'s last day. The request itself stays, with a note that the file was deleted. Files of requests still waiting are never deleted.')),
            esc(T('أنواع الإجازات', 'Leave types')),
            esc(T('مفيش نوع بياخد ملفات لحد ما تختار من صفحة «الإجازات»: من غير ملفات، اختياري، أو مطلوب.', 'No type takes files until you choose on the Leaves page: no files, optional, or required.')),
            esc(T('مين يشوف الملفات', 'Who sees the files')),
            esc(T('الموظف صاحب الطلب، المديرين اللي في طريق الموافقة (وبدلاءهم)، المسؤولين، واللي معاه صلاحية «شوف مرفقات الإجازات».',
                  'The employee who sent it, the managers on its approval path (and their substitutes), administrators, and whoever has "See leave attachments".')))
        return admin_page(T('إعدادات الميزات', 'Feature Configuration'), body, SUB, 'feat', feature_css='leave-files.css')
    return make


def types():
    def make():
        rows = [(('سنوية', 'Annual Leave'), 21, 'none'), (('عارضة', 'Casual Leave'), 7, 'none'), (('مرضية', 'Sick Leave'), 15, 'optional'), (('بدون مرتب', 'Unpaid Leave'), 10, 'none')]
        opts = [('none', ('من غير ملفات', 'No files')), ('optional', ('اختياري', 'Optional')), ('required', ('مطلوب', 'Required'))]
        trs = ''.join('<tr%s><td><b>%s</b></td><td class="num">%d</td><td><select>%s</select></td></tr>' % (
            ' class="is-on"' if r != 'none' else '', esc(T(*n)), d, ''.join('<option%s>%s</option>' % (' selected' if k == r else '', esc(T(*l))) for k, l in opts)) for n, d, r in rows)
        body = ('<h1>%s</h1><table class="widefat striped wfo-lf-types"><thead><tr><th>%s</th><th class="num">%s</th><th>%s <span class="wfo-lf-new">%s</span></th></tr></thead><tbody>%s</tbody></table>'
                '<p class="description">%s</p><p><button class="button button-primary">%s</button></p>') % (
            esc(T('أنواع الإجازات', 'Leave types')), esc(T('النوع', 'Type')), esc(T('أيام في السنة', 'Days a year')), esc(T('ملفات', 'Files')), esc(T('جديد', 'New')), trs,
            esc(T('«مطلوب»: الطلب مبيتبعتش من غير ملف. لو غيّرته لـ«مطلوب» والطلبات المستنية من غير ملف، المدير يشوف «مفيش ملف مرفق» ويقرر عادي. العمود ده بيظهر بس لما مرفقات الإجازات تكون شغالة.',
                  '"Required": the request cannot be sent without a file. If you change it to "Required", requests already waiting without one show "No file attached" and are decided as usual. The column only shows while leave attachments are on.')),
            esc(T('حفظ', 'Save')))
        return admin_page(T('الإجازات', 'Leaves'), body, SUB, 'leaves', feature_css='leave-files.css')
    return make


def roles():
    def make():
        roles_ = [T('مسؤول', 'Administrator'), T('مدير', 'Manager'), T('موارد بشرية', 'HR'), T('موظف', 'Employee')]
        caps = [(T('إدارة الإجازات', 'Manage Leave'), [1, 1, 1, 0], False), (T('شوف مرفقات الإجازات', 'See leave attachments'), [1, 0, 0, 0], True),
                (T('عرض سجل التدقيق', 'View Audit Log'), [1, 0, 1, 0], False)]
        head = ''.join('<th class="num">%s</th>' % esc(r) for r in roles_)
        rows = ''.join('<tr%s><td>%s%s</td>%s</tr>' % (' class="is-new"' if new else '', esc(c), (' <span class="wfo-lf-new">%s</span>' % esc(T('جديد', 'New'))) if new else '',
                       ''.join('<td class="num"><input type="checkbox"%s></td>' % (' checked' if v else '') for v in vals)) for c, vals, new in caps)
        body = ('<h1>%s</h1><p>%s</p><table class="widefat striped wfo-lf-roles"><thead><tr><th>%s</th>%s</tr></thead><tbody>%s</tbody></table><p class="description">%s</p>'
                '<p><button class="button button-primary">%s</button></p>') % (
            esc(T('الأدوار والصلاحيات', 'Roles & Permissions')), esc(T('… باقي الصلاحيات زي ما هي', '… the other permissions as today')), esc(T('الصلاحية', 'Permission')), head, rows,
            esc(T('المديرين اللي في طريق الموافقة بيشوفوا ملفات الطلبات اللي عندهم من غير الصلاحية دي. الصلاحية دي للموارد البشرية: كل ملفات الإجازات. الإجازات اللي من غير مستويات موافقة: المسؤولين واللي معاه الصلاحية دي بس.',
                  'Managers on an approval path see the files of the requests that reach them without this permission. This one is for HR: every leave file. Leave decided without approval levels: administrators and this permission only.')),
            esc(T('حفظ', 'Save')))
        return admin_page(T('الأدوار والصلاحيات', 'Roles & Permissions'), body, SUB, 'roles', feature_css='leave-files.css')
    return make


def hub():
    def make():
        body = ('<h1>%s</h1><table class="widefat striped wfo-lf-hub"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th class="num">%s <span class="wfo-lf-new">%s</span></th></tr></thead><tbody>'
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s<div class="wfo-lf-hubfiles">%s <a href="#">%s</a> · <a href="#">%s</a></div></td><td class="num">2</td></tr>'
                '<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td><td class="num">0</td></tr></tbody></table><p class="description">%s</p>') % (
            esc(T('مركز الطلبات', 'Requests Hub')), esc(T('الموظف', 'Employee')), esc(T('النوع', 'Type')), esc(T('الحالة', 'Status')), esc(T('التفاصيل', 'Details')), esc(T('مرفقات', 'Files')), esc(T('جديد', 'New')),
            esc(T('منى عادل', 'Mona Adel')), esc(T('إجازة مرضية', 'Sick Leave')), esc(T('مستني', 'Waiting')), esc(T('29 نوفمبر – 1 ديسمبر · 3 أيام', '29 Nov – 1 Dec · 3 days')),
            esc(T('الملفات:', 'Files:')), esc(T('ملف 1', 'File 1')), esc(T('ملف 2', 'File 2')),
            esc(T('كريم ناجي', 'Karim Nagi')), esc(T('إجازة مرضية', 'Sick Leave')), esc(T('مستني', 'Waiting')), esc(T('30 نوفمبر · يوم', '30 Nov · 1 day')),
            esc(T('الروابط بتفتح في تاب جديد لمين مسموح له بس. التقرير والـ CSV فيهم عدد الملفات بس، من غير أسماء.', 'The links open in a new tab, only for people allowed to see them. The report and the CSV show the count only, no names.')))
        return admin_page(T('مركز الطلبات', 'Requests Hub'), body, SUB, 'hub', feature_css='leave-files.css')
    return make


def files_page():
    """Owner, 2026-11-30 (after the review): HR sees the files of decided leaves too, on a page of their own."""
    def make():
        rows = [
            (('منى عادل', 'Mona Adel'), ('إجازة مرضية', 'Sick Leave'), ('29 نوفمبر – 1 ديسمبر', '29 Nov – 1 Dec'), ('مستني', 'Waiting'), 'waiting', [('ملف 1', 'File 1', T('صورة', 'Photo')), ('ملف 2', 'File 2', 'PDF')], 0),
            (('كريم ناجي', 'Karim Nagi'), ('إجازة مرضية', 'Sick Leave'), ('16–17 نوفمبر', '16–17 Nov'), ('اتوافق عليها', 'Approved'), 'approved', [('ملف 1', 'File 1', 'PDF')], 0),
            (('سارة حسن', 'Sara Hassan'), ('إجازة مرضية', 'Sick Leave'), ('3 نوفمبر', '3 Nov'), ('اترفضت', 'Rejected'), 'rejected', [('ملف 1', 'File 1', T('صورة', 'Photo'))], 0),
            (('عمر خالد', 'Omar Khaled'), ('إجازة مرضية', 'Sick Leave'), ('10 أكتوبر 2025', '10 Oct 2025'), ('اتوافق عليها', 'Approved'), 'approved', [], 2),
        ]
        trs = ''
        for who, typ, when, st, cls, files, gone in rows:
            f = ' · '.join('<a href="#">%s</a> <small>(%s)</small>' % (esc(T(a, b)), esc(k)) for a, b, k in files)
            if gone:
                f = '<span class="wfo-lf-gone">%s</span>' % esc(T('%d ملف اتمسحوا بعد 12 شهر' % gone, '%d files deleted after 12 months' % gone))
            trs += '<tr><td><b>%s</b></td><td>%s</td><td>%s</td><td><span class="wfo-lf-st is-%s">%s</span></td><td>%s</td></tr>' % (esc(T(*who)), esc(T(*typ)), esc(T(*when)), cls, esc(T(*st)), f)
        emps = ''.join('<option>%s</option>' % esc(T(*w)) for w in [('كل الموظفين', 'All employees'), ('منى عادل', 'Mona Adel'), ('كريم ناجي', 'Karim Nagi')])
        tabs = '<nav class="nav-tab-wrapper" style="margin-bottom:12px">%s</nav>' % ''.join('<a class="nav-tab%s" href="#">%s</a>' % (' nav-tab-active' if a else '', esc(T(*l))) for l, a in [
            (('الأنواع والأرصدة', 'Types and balances'), False), (('الرجوع للشغل', 'Back at work'), False), (('مرفقات الإجازات', 'Leave attachments'), True)])
        body = ('<h1>%s</h1>' + tabs + '<p>%s</p><form class="wfo-lf-filter"><select>%s</select> <input type="month" value="2026-11"> <button class="button">%s</button></form>'
                '<table class="widefat striped wfo-lf-hub"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>%s</tbody></table>'
                '<p class="description">%s</p>') % (
            esc(T('إدارة الإجازات', 'Leave Management')),
            esc(T('كل الإجازات اللي ليها ملفات، المستنية واللي اتقرر فيها. فتح أي ملف بيتسجل في سجل التدقيق.', 'Every leave that has files, waiting or decided. Opening a file is recorded in the Audit Log.')),
            emps, esc(T('عرض', 'Show')),
            esc(T('الموظف', 'Employee')), esc(T('النوع', 'Type')), esc(T('الأيام', 'Days')), esc(T('الحالة', 'Status')), esc(T('الملفات', 'Files')), trs,
            esc(T('بتظهر بس للي معاه صلاحية «شوف مرفقات الإجازات» ولمسؤولي الموقع، وبس والمرفقات شغالة.', 'Shown only to "See leave attachments" and site administrators, and only while leave attachments are on.')))
        return admin_page(T('الإجازات', 'Leaves'), body, SUB, 'leaves', feature_css='leave-files.css')
    return make


def build():
    for slug, make in [('sheet', sheet('chosen')), ('sheet-required', sheet('required')), ('sheet-error', sheet('error')),
                       ('mine', mine()), ('approvals', approvals()), ('viewer', approvals(True)),
                       ('files-page', files_page()), ('features', features('on')), ('features-blocked', features('blocked')), ('types', types()), ('roles', roles()), ('hub', hub())]:
        write(F, slug, make)
    D, P = 'desk', 'phone'
    gallery(F, 'Leave attachments — mockups (Step 1)', (
        '<p><b>Owner request (2026-11-30):</b> sick leave can take a photo the manager sees before approving. <b>Decisions:</b> a setting per leave '
        'type (no files / optional / required); photo or PDF, up to 3, 10 MB each; seen by the employee, the approvers on the path, administrators and '
        'a new "See leave attachments" permission; the employee adds or removes files while it waits (after level 1 acts: add only), locked at the decision; '
        'deleted 12 months after the leave&#39;s last day (the request stays). Off by default, and cannot be turned on while the server exposes private files.</p>'), [
        ('Asking for leave (employee, phone)', 'Two buttons: the camera, or the gallery / Files / Drive. Photos are made smaller on the phone before sending.',
         [('sheet', 'Sick Leave chosen: the files field, a photo and a PDF picked', P), ('sheet-required', 'A type that requires a file: sending without one', P),
          ('sheet-error', 'A file over 10 MB', P)]),
        ('My requests (employee)', '', [('mine', 'Waiting: remove and add; after level 1: add only; decided: locked; old: deleted after 12 months', P)]),
        ('My approvals (manager)', 'The files show before Approve and Reject, not inside Details.',
         [('approvals', 'A request with a photo and a PDF; one made required later, without a file', P), ('viewer', 'Tapping the photo opens it over the page', P)]),
        ('wp-admin', '', [('features', 'Features: the switch and how long files are kept', D), ('features-blocked', 'Refused while private files are reachable by link', D),
                          ('types', 'Leaves: the Files column per type', D), ('roles', 'Roles: the new permission', D), ('hub', 'Requests Hub: file links and a count', D),
                          ('files-page', 'Owner: HR sees every leave with files, decided ones too, in a tab of the Leaves page', D)]),
    ])


if __name__ == '__main__':
    build()
