"""AI on reports (owner request 2026-11-29: "more AI in the program"; decisions in docs/tasks/ai-reports.md).

Two features, each off by default and behind its own permission:
 1. Ask about the reports (Report Center): a manager asks in their own words; the plugin computes the numbers from its own reports
    (attendance and leave only), Gemini writes a short explanation, and the plugin's own table is always shown under it. The last 5
    questions are kept, with "Clear the conversation". 20 questions a person a day.
 2. Last week in brief (Dashboard): a short paragraph written on the first working day at 7:00 about the week before; the company's
    for administrators, a department's (3 people or more) for its manager when given the permission.
One shared "Google Gemini" card on Feature Configuration holds the key for the planner and the reports.
"""
from build import T, esc, icon, app_page, admin_page, write, gallery

F = 'ai-reports'
CSS = 'ai-reports.css'
MGR = ('أحمد سمير', 'Ahmed Samir')
RAIL = [('dashboard', 'home', ('الرئيسية', 'Dashboard')), ('time', 'clock', ('الحضور / الانصراف', 'Sign In / Out')),
        ('attendance', 'attendance', ('الحضور', 'Attendance')), ('reports', 'reports', ('التقارير', 'Reports')), ('people', 'people', ('الموظفين', 'People'))]
SUB = [('dash', ('لوحة التحكم', 'Dashboard')), ('emp', ('الموظفين', 'Employees')), ('rep', ('التقارير', 'Reports')),
       ('roles', ('الأدوار والصلاحيات', 'Roles & Permissions')), ('feat', ('إعدادات الميزات', 'Feature Configuration'))]

# Who was late more than 3 times this month (the plugin's own numbers)
LATE = [(('كريم ناجي', 'Karim Nagi'), ('المبيعات', 'Sales'), 6, 142), (('سارة حسن', 'Sara Hassan'), ('المبيعات', 'Sales'), 5, 97),
        (('عمر خالد', 'Omar Khaled'), ('خدمة العملاء', 'Customer Service'), 4, 61), (('ياسمين علي', 'Yasmin Ali'), ('المبيعات', 'Sales'), 4, 38)]
AR_DIGITS = str.maketrans('0123456789', '٠١٢٣٤٥٦٧٨٩')


def n(v):
    s = str(v)
    return s.translate(AR_DIGITS) if T('ar', 'en') == 'ar' else s


def report_head():
    return ('<section class="wfo-ai-rc-head"><h2>%s</h2><p>%s</p><nav class="wfo-ai-rc-tabs">%s</nav></section>') % (
        esc(T('مركز التقارير', 'Report Center')), esc(T('ملخص الحضور والإجازات والوقت الإضافي لفترة تختارها.', 'Attendance, leave and overtime for a period you choose.')),
        ''.join('<a href="#" class="%s">%s</a>' % ('is-on' if i == 0 else '', esc(T(*l))) for i, l in enumerate(
            [('الملخص', 'Summary'), ('السجل اليومي', 'Daily log'), ('الإجازات', 'Leave'), ('الوقت الإضافي', 'Overtime')])))


def late_table(rows):
    body = ''.join('<tr><td>%s</td><td>%s</td><td class="num">%s</td><td class="num">%s</td></tr>' % (
        esc(T(*name)), esc(T(*dept)), n(times), esc(T('%s دقيقة' % n(mins), '%d min' % mins))) for name, dept, times, mins in rows)
    return ('<div class="wfo-ai-table"><table><thead><tr><th>%s</th><th>%s</th><th class="num">%s</th><th class="num">%s</th></tr></thead><tbody>%s</tbody></table></div>') % (
        esc(T('الموظف', 'Employee')), esc(T('القسم', 'Department')), esc(T('مرات التأخير', 'Times late')), esc(T('دقايق التأخير', 'Minutes late')), body)


def answer(text, table, foot, checked=True):
    label = (esc(T('Gemini كتب الكلام ده من الأرقام دي. ممكن يغلط.', 'Written by Gemini from these numbers. It can be wrong.')) if checked else
             esc(T('الشرح اتشال لأنه فيه رقم مش موجود في التقرير. الأرقام تحت من البرنامج نفسه.', 'The explanation was withheld: it had a number that is not in the report. The numbers below are the plugin\'s own.')))
    para = ('<p class="wfo-ai-text">%s</p>' % esc(text)) if checked else ''
    return ('<div class="wfo-ai-a%s">%s<p class="wfo-ai-label">%s %s</p>%s<div class="wfo-ai-foot"><span>%s</span><a href="#" class="ews-btn">%s %s</a></div></div>') % (
        '' if checked else ' is-withheld', para, icon('sparkle' if checked else 'alert', 14, 2), label, table, esc(foot),
        esc(T('افتح في التقارير', 'Open in Reports')), icon('arrow', 14, 2))


def ask_card(state):
    """state: empty | chat | withheld"""
    chips = [T('مين اتأخر أكتر من ٣ مرات الشهر ده؟', 'Who was late more than 3 times this month?'),
             T('نسبة الحضور الشهر ده مقارنة باللي فات', 'Attendance rate this month vs last month'),
             T('مين عليه إجازات معلّقة؟', 'Who has pending leave requests?')]
    chat = ''
    if state in ('chat', 'withheld'):
        q1 = T('مين اتأخر أكتر من ٣ مرات الشهر ده؟', 'Who was late more than 3 times this month?')
        a1 = T('٤ موظفين اتأخروا أكتر من ٣ مرات من ١ لـ ٢٩ نوفمبر. أكترهم كريم ناجي: ٦ مرات و١٤٢ دقيقة. ٣ منهم في المبيعات.',
               '4 employees were late more than 3 times from 1 to 29 November. The most was Karim Nagi: 6 times, 142 minutes. 3 of them are in Sales.')
        chat += '<p class="wfo-ai-me">%s</p>' % esc(q1)
        chat += answer(a1, late_table(LATE), T('تقرير الملخص · ١–٢٩ نوفمبر · ٤ من ٤', 'Summary report · 1–29 Nov · 4 of 4'), state == 'chat')
        if state == 'chat':
            q2 = T('وقسم المبيعات بس، مقارنة بالشهر اللي فات؟', 'And Sales only, compared with last month?')
            a2 = T('في المبيعات ٣ اتأخروا أكتر من ٣ مرات الشهر ده، والشهر اللي فات كانوا ١ بس. نسبة الالتزام بالمواعيد في القسم نزلت من ٩٤٪ لـ ٨٨٪.',
                   'In Sales, 3 were late more than 3 times this month; last month it was 1. The department\'s punctuality went down from 94% to 88%.')
            cmp = ('<div class="wfo-ai-table"><table><thead><tr><th></th><th class="num">%s</th><th class="num">%s</th><th class="num">%s</th></tr></thead><tbody>'
                   '<tr><td>%s</td><td class="num">%s</td><td class="num">%s</td><td class="num is-up">%s</td></tr>'
                   '<tr><td>%s</td><td class="num">%s</td><td class="num">%s</td><td class="num is-down">%s</td></tr></tbody></table></div>') % (
                esc(T('أكتوبر', 'October')), esc(T('نوفمبر', 'November')), esc(T('الفرق', 'Change')),
                esc(T('اتأخروا أكتر من ٣ مرات', 'Late more than 3 times')), n(1), n(3), '▲ ' + n(2),
                esc(T('الالتزام بالمواعيد', 'Punctuality')), n(94) + '%', n(88) + '%', '▼ ' + n(6))
            chat += '<p class="wfo-ai-me">%s</p>' % esc(q2)
            chat += answer(a2, cmp, T('تقرير الملخص · قسم المبيعات · نوفمبر مقابل أكتوبر', 'Summary report · Sales · November vs October'))
        chat = '<div class="wfo-ai-chat" aria-live="polite">%s</div>' % chat
    clear = ('<button type="button" class="ews-btn ews-btn-ghost wfo-ai-clear">%s</button>' % esc(T('امسح المحادثة', 'Clear the conversation'))) if chat else ''
    return ('<section class="wfo-ai-ask"><div class="wfo-ai-ask-head">%s<div><b>%s</b><span>%s</span></div>%s</div>%s'
            '<div class="wfo-ai-chips">%s</div>'
            '<form class="wfo-ai-row" onsubmit="return false"><input type="text" aria-label="%s" placeholder="%s"><button type="button" class="ews-btn wfo-ai-go">%s %s</button></form>'
            '<p class="wfo-ai-note">%s</p></section>') % (
        icon('sparkle', 20, 2), esc(T('اسأل عن التقارير', 'Ask about the reports')),
        esc(T('اسأل بكلامك عن الحضور والإجازات. البرنامج بيحسب الأرقام، وGemini بيشرحها.', 'Ask in your own words about attendance and leave. The plugin computes the numbers; Gemini explains them.')),
        clear, chat,
        ''.join('<button type="button" class="wfo-ai-chip">%s</button>' % esc(c) for c in chips),
        esc(T('سؤالك', 'Your question')), esc(T('مثلًا: مين غاب أكتر من يومين الأسبوع اللي فات؟', 'e.g. Who was absent more than 2 days last week?')),
        icon('sparkle', 16, 2), esc(T('اسأل', 'Ask')),
        esc(T('فاضلك %s سؤال النهارده. بيتبعت لـ Google: سؤالك، أسماء الأقسام والموظفين اللي في التقرير وأرقامهم بس.' % n(17 if chat else 20),
              '%d questions left today. Sent to Google: your question, and the department and employee names in the report with their numbers only.' % (17 if chat else 20))))


def reports_page(state, who=MGR):
    def make():
        return app_page(T('التقارير', 'Reports'), report_head() + ask_card(state) + '<div class="wfo-ai-ghost">%s</div>' % esc(T('… باقي التقرير زي ما هو', '… the rest of the report as today')),
                        active='reports', feature_css=CSS, who=who, rail=RAIL)
    return make


def summary_card(scope):
    """scope: company | dept"""
    if scope == 'company':
        title = T('الأسبوع اللي فات باختصار', 'Last week in brief')
        text = T('نسبة الحضور الأسبوع اللي فات كانت ٩١٪، أقل من الأسبوع اللي قبله بـ ٣ نقط، وأغلب النزول في خدمة العملاء يوم الخميس. التأخير زاد من ١٨ لـ ٢٥ مرة. ١٢ موظف كانوا في إجازة، و٥ طلبات إجازة لسه مستنية قرار.',
                 'Attendance was 91% last week, 3 points lower than the week before, mostly in Customer Service on Thursday. Late arrivals went up from 18 to 25. 12 employees were on leave, and 5 leave requests are still waiting for a decision.')
        chips = [(T('الحضور', 'Attendance'), n(91) + '%', '▼ ' + n(3), 'down'), (T('مرات التأخير', 'Late'), n(25), '▲ ' + n(7), 'up'), (T('في إجازة', 'On leave'), n(12), '▲ ' + n(2), 'flat')]
        scope_l = T('الشركة كلها', 'The whole company')
    else:
        title = T('قسم المبيعات: الأسبوع اللي فات باختصار', 'Sales: last week in brief')
        text = T('الحضور في المبيعات كان ٩٤٪ زي الأسبوع اللي قبله. التأخير نزل من ٩ لـ ٦ مرات. ٢ في إجازة، ومفيش طلبات مستنية.',
                 'Attendance in Sales was 94%, the same as the week before. Late arrivals went down from 9 to 6. 2 on leave, and no requests waiting.')
        chips = [(T('الحضور', 'Attendance'), n(94) + '%', '= ' + n(0), 'flat'), (T('مرات التأخير', 'Late'), n(6), '▼ ' + n(3), 'down-good'), (T('في إجازة', 'On leave'), n(2), '= ' + n(0), 'flat')]
        scope_l = T('قسم المبيعات · ١٤ موظف', 'Sales · 14 employees')
    stat = ''.join('<span class="wfo-ai-stat is-%s"><small>%s</small><b>%s</b><i>%s</i></span>' % (cls, esc(l), v, d) for l, v, d, cls in chips)
    regen = ('<button type="button" class="ews-btn ews-btn-ghost">%s</button>' % esc(T('اكتبه تاني', 'Write again'))) if scope == 'company' else ''
    return ('<section class="wfo-ai-sum"><div class="wfo-ai-sum-head">%s<div><b>%s</b><span>%s</span></div></div>'
            '<div class="wfo-ai-stats">%s</div><p class="wfo-ai-text">%s</p><p class="wfo-ai-label">%s %s</p>'
            '<div class="wfo-ai-foot"><span>%s</span><span class="wfo-ai-actions">%s<a href="#" class="ews-btn">%s %s</a></span></div></section>') % (
        icon('sparkle', 20, 2), esc(title), esc(T('٢٢–٢٦ نوفمبر · %s' % scope_l, '22–26 Nov · %s' % scope_l)), stat, esc(text),
        icon('sparkle', 14, 2), esc(T('اتكتب الأحد ٧:٠٠ الصبح بـ Gemini من أرقام البرنامج. ممكن يغلط.', 'Written on Sunday at 7:00 by Gemini from the plugin\'s numbers. It can be wrong.')),
        esc(T('الأرقام اللي فوق من البرنامج نفسه.', 'The numbers above are the plugin\'s own.')), regen, esc(T('شوف الأرقام', 'See the numbers')), icon('arrow', 14, 2))


def dashboard(scope):
    def make():
        kpis = ('<div class="wfo-ai-ghost">%s</div>' % esc(T('… كروت لوحة التحكم زي ما هي (الحاضرين، المتأخرين، الإجازات)', '… the dashboard cards as today (present, late, on leave)')))
        who = ('هبة فاروق', 'Heba Farouk') if scope == 'company' else MGR
        return app_page(T('الرئيسية', 'Dashboard'), kpis + summary_card(scope), active='dashboard', feature_css=CSS, who=who, rail=RAIL)
    return make


def phone():
    def make():
        return app_page(T('التقارير', 'Reports'), ask_card('chat'), active='reports', feature_css=CSS, who=MGR, rail=RAIL)
    return make


def features():
    def make():
        sent = [T('سؤال المدير، وآخر ٥ أسئلة في المحادثة', 'The manager\'s question, and the last 5 in the conversation'),
                T('أسماء الأقسام والفرق اللي يشوفها', 'The department and team names they can see'),
                T('أسماء الموظفين اللي في الإجابة وأرقامهم (حضور، تأخير، غياب، إجازات)', 'The names of the employees in the answer, with their numbers (attendance, late, absent, leave)'),
                T('في الملخص الأسبوعي: أرقام مجمّعة بس، من غير أسماء', 'In the weekly summary: totals only, no names')]
        never = T('عمره ما بيتبعت: الإيميل، التليفون، الرقم القومي، اسم الدخول، المرتبات، أسباب الإجازات، أماكن ومواعيد البصمة.',
                  'Never sent: email, phone, national ID, login, pay, leave reasons, sign-in places and times.')
        body = ('<h1>%s</h1>'
                '<div class="wfo-ai-admin"><h2>%s %s</h2><p>%s</p>'
                '<table class="form-table" role="presentation"><tr><th scope="row"><label for="k">%s</label></th><td><input id="k" type="password" class="regular-text" value="••••••••••••" autocomplete="off"> <span class="wfo-ai-ok">%s</span>'
                '<p class="description">%s</p></td></tr><tr><th scope="row">%s</th><td>%s</td></tr></table></div>'
                '<div class="wfo-ai-admin"><h2>%s <span class="wfo-ai-off">%s</span></h2><p>%s</p>'
                '<p><label><input type="checkbox"> %s</label></p><p><label><input type="checkbox"> %s</label></p>'
                '<table class="form-table" role="presentation">'
                '<tr><th scope="row">%s</th><td><input type="number" class="small-text" value="20"> %s &nbsp; <input type="number" class="small-text" value="200"> %s</td></tr>'
                '<tr><th scope="row">%s</th><td><select><option>%s</option></select> <select><option>07:00</option></select><p class="description">%s</p></td></tr>'
                '<tr><th scope="row">%s</th><td>%s</td></tr></table>'
                '<details class="wfo-ai-sent" open><summary>%s</summary><ul>%s</ul><p>%s</p></details></div>') % (
            esc(T('إعدادات الميزات', 'Feature Configuration')),
            icon('sparkle', 18, 2), esc(T('Google Gemini', 'Google Gemini')),
            esc(T('مفتاح واحد لكل مميزات الذكاء الاصطناعي: مساعد مخطط الجدول والأسئلة عن التقارير.', 'One key for every AI feature: the schedule planner\'s assistant and the questions about the reports.')),
            esc(T('مفتاح Gemini API', 'Gemini API key')), esc(T('محفوظ ✓', 'Saved ✓')),
            esc(T('من Google AI Studio. بيتحفظ مشفّر وماحدش يقدر يشوفه تاني. الباقة المجانية ليها حد في اليوم لكل موديل، والمميزات بتتشاركه.',
                  'From Google AI Studio. Stored encrypted and never shown again. The free tier has a daily limit per model, shared by the features.')),
            esc(T('بيستخدمه', 'Used by')), esc(T('مساعد مخطط الجدول · الأسئلة عن التقارير · الملخص الأسبوعي', 'Schedule planner assistant · Questions about the reports · Weekly summary')),
            esc(T('الذكاء الاصطناعي في التقارير', 'AI on reports')), esc(T('مقفول', 'Off')),
            esc(T('البرنامج بيحسب الأرقام من تقاريره (الحضور والإجازات)، وGemini بيشرحها بس. مين يستخدمها بيتحدد من «الأدوار والصلاحيات».',
                  'The plugin computes the numbers from its own reports (attendance and leave); Gemini only explains them. Who may use them is set on "Roles & Permissions".')),
            esc(T('تشغيل الأسئلة عن التقارير (مركز التقارير)', 'Turn on questions about the reports (Report Center)')),
            esc(T('تشغيل الملخص الأسبوعي (لوحة التحكم)', 'Turn on the weekly summary (Dashboard)')),
            esc(T('عدد الأسئلة في اليوم', 'Questions a day')), esc(T('لكل شخص', 'per person')), esc(T('للموقع كله', 'for the whole site')),
            esc(T('ميعاد الملخص', 'Summary time')), esc(T('أول يوم شغل (الأحد)', 'First working day (Sunday)')),
            esc(T('عن الأسبوع اللي فات. الأقسام اللي أقل من ٣ موظفين ملهاش ملخص لوحدها (بتدخل في ملخص الشركة).', 'About the week before. Departments under 3 people get no summary of their own (they count in the company\'s).')),
            esc(T('الصلاحيات', 'Permissions')), esc(T('«اسأل الذكاء الاصطناعي عن التقارير»: المسؤولين والمديرين · «شوف الملخص الأسبوعي»: المسؤولين. غيّرها من الأدوار والصلاحيات.',
                                                     '"Ask AI about reports": administrators and managers · "See the AI weekly summary": administrators. Change them on Roles & Permissions.')),
            esc(T('إيه اللي بيتبعت لـ Google', 'What is sent to Google')), ''.join('<li>%s</li>' % esc(s) for s in sent), esc(never))
        return admin_page(T('إعدادات الميزات', 'Feature Configuration'), body, SUB, 'feat', feature_css=CSS)
    return make


def roles():
    def make():
        roles_ = [T('مسؤول', 'Administrator'), T('مدير', 'Manager'), T('موارد بشرية', 'HR'), T('موظف', 'Employee')]
        caps = [(T('عرض التقارير', 'View Reports'), [1, 1, 1, 0], False),
                (T('اسأل الذكاء الاصطناعي عن التقارير', 'Ask AI about reports'), [1, 1, 0, 0], True),
                (T('شوف الملخص الأسبوعي (ذكاء اصطناعي)', 'See the AI weekly summary'), [1, 0, 0, 0], True),
                (T('عرض سجل التدقيق', 'View Audit Log'), [1, 0, 1, 0], False)]
        head = ''.join('<th class="num">%s</th>' % esc(r) for r in roles_)
        rows = ''.join('<tr%s><td>%s%s</td>%s</tr>' % (' class="is-new"' if new else '', esc(c), (' <span class="wfo-ai-new">%s</span>' % esc(T('جديد', 'New'))) if new else '',
                       ''.join('<td class="num"><input type="checkbox"%s></td>' % (' checked' if v else '') for v in vals)) for c, vals, new in caps)
        body = ('<h1>%s</h1><p>%s</p><table class="widefat striped wfo-ai-roles"><thead><tr><th>%s</th>%s</tr></thead><tbody>%s</tbody></table>'
                '<p class="description">%s</p><p><button class="button button-primary">%s</button></p>') % (
            esc(T('الأدوار والصلاحيات', 'Roles & Permissions')), esc(T('… باقي الصلاحيات زي ما هي', '… the other permissions as today')),
            esc(T('الصلاحية', 'Permission')), head, rows,
            esc(T('المدير بيسأل عن قسمه بس، ويشوف ملخص قسمه بس (زي ما بيشوف في التقارير).', 'A manager asks about their own department only, and sees their own department\'s summary (as in the Reports).')),
            esc(T('حفظ', 'Save')))
        return admin_page(T('الأدوار والصلاحيات', 'Roles & Permissions'), body, SUB, 'roles', feature_css=CSS)
    return make


def build():
    for slug, make in [('ask-empty', reports_page('empty')), ('ask', reports_page('chat')), ('ask-withheld', reports_page('withheld')), ('ask-phone', phone()),
                       ('summary', dashboard('company')), ('summary-dept', dashboard('dept')), ('features', features()), ('roles', roles())]:
        write(F, slug, make)
    D, P = 'desk', 'phone'
    gallery(F, 'AI on reports — mockups', (
        '<p><b>Owner request (2026-11-29):</b> more AI in the program; first two features. <b>Decisions:</b> the plugin computes the numbers '
        'from its own reports (attendance and leave), Gemini only explains them, and the plugin&#39;s table is always shown; answers in the '
        'question&#39;s language; the last 5 questions kept; 20 questions a person a day, 200 for the site; employee names may be sent, nothing '
        'else personal; the weekly summary on the first working day at 7:00; two new permissions (admins and managers ask; admins see the '
        'summary); one shared Gemini key; both off by default.</p>'), [
        ('Report Center (a manager)', '', [('ask-empty', 'The question box, before asking', D), ('ask', 'Two questions: the answer, the plugin\'s table, a follow-up', D),
                                           ('ask-withheld', 'An answer with a number not in the report: the text is withheld, the table stays', D), ('ask-phone', 'On a phone', P)]),
        ('Dashboard', '', [('summary', 'Administrator: the company\'s week in brief', D), ('summary-dept', 'A manager given the permission: their department', D)]),
        ('Settings', '', [('features', 'Features: the shared Gemini card, the AI on reports section (off), what is sent', D),
                          ('roles', 'Roles & Permissions: the two new permissions', D)]),
    ])
