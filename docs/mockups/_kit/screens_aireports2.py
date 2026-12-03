"""AI on reports, part 2: requests and the attendance schedule (owner request 2026-12-01; design and answers in docs/tasks/ai-reports-2.md).

Same three steps as part 1: Gemini picks a query, the plugin computes, Gemini explains, and the plugin's own table is always shown.
New: time and attendance requests (counts, status, overdue and with whom) and the schedule (who is in the office on a day, office
days per person, plan against attendance, changes to a final week). The past plus this week and next week; anything later is
refused. Two sub-switches inside the AI on reports card ("Requests", "Schedule"), off by default; managers too, for their department.
Today in the screens: Tuesday 1 December 2026; this week 29 Nov – 3 Dec, next week 6–10 Dec.
"""
from build import T, esc, icon, app_page, admin_page, write, gallery
from screens_aireports import report_head, n, MGR, RAIL, SUB

F = 'ai-reports-2'
CSS = 'ai-reports-2.css'
ADMIN = ('هبة فاروق', 'Heba Farouk')


def table(head, rows, num_cols=()):
    th = ''.join('<th%s>%s</th>' % (' class="num"' if i in num_cols else '', esc(h)) for i, h in enumerate(head))
    body = ''.join('<tr>%s</tr>' % ''.join('<td%s data-label="%s">%s</td>' % (' class="num"' if i in num_cols else '', esc(head[i]), c) for i, c in enumerate(r)) for r in rows)
    return '<div class="wfo-ai-table is-list"><table><thead><tr>%s</tr></thead><tbody>%s</tbody></table></div>' % (th, body)


def tag(text, cls=''):
    return '<span class="wfo-ai-tag%s">%s</span>' % ((' is-' + cls) if cls else '', esc(text))


def answer(text, tbl, foot, link, kind='ok', note=''):
    """kind: ok | refused"""
    if kind == 'refused':
        return ('<div class="wfo-ai-a is-refused"><p class="wfo-ai-text">%s</p><p class="wfo-ai-label">%s %s</p></div>') % (
            esc(text), icon('alert', 14, 2), esc(T('البرنامج رفض السؤال قبل ما يحسب حاجة. مفيش حاجة اتبعتت لـ Google غير سؤالك.',
                                                   'The plugin refused the question before computing anything. Only your question was sent to Google.')))
    extra = ('<p class="wfo-ai-note">%s</p>' % esc(note)) if note else ''
    return ('<div class="wfo-ai-a"><p class="wfo-ai-text">%s</p><p class="wfo-ai-label">%s %s</p>%s%s<div class="wfo-ai-foot"><span>%s</span><a href="#" class="ews-btn">%s %s</a></div></div>') % (
        esc(text), icon('sparkle', 14, 2), esc(T('Gemini كتب الكلام ده من الأرقام دي. ممكن يغلط.', 'Written by Gemini from these numbers. It can be wrong.')),
        tbl, extra, esc(foot), esc(link), icon('arrow', 14, 2))


CHIPS = [('مين عنده أكتر من ٣ طلبات وقت إضافي الشهر ده؟', 'Who has more than 3 overtime requests this month?'),
         ('إيه الطلبات المتأخرة، ومستنية عند مين؟', 'Which requests are overdue, and with whom?'),
         ('مين في المكتب يوم الأحد؟', 'Who is in the office on Sunday?'),
         ('مين عنده أقل من ٣ أيام مكتب الأسبوع الجاي؟', 'Who has fewer than 3 office days next week?'),
         ('إيه اللي اتغير في الأسبوع ده بعد ما اتقفل؟', 'What changed in this week after it became final?')]


def ask(qa, who_note=None):
    chat = ''.join('<p class="wfo-ai-me">%s</p>%s' % (esc(q), a) for q, a in qa)
    return ('<section class="wfo-ai-ask"><div class="wfo-ai-ask-head">%s<div><b>%s</b><span>%s</span></div>'
            '<button type="button" class="ews-btn ews-btn-ghost wfo-ai-clear">%s</button></div>'
            '<div class="wfo-ai-chat" aria-live="polite">%s</div><div class="wfo-ai-chips">%s</div>'
            '<form class="wfo-ai-row" onsubmit="return false"><input type="text" aria-label="%s" placeholder="%s"><button type="button" class="ews-btn wfo-ai-go">%s %s</button></form>'
            '<p class="wfo-ai-note">%s</p></section>') % (
        icon('sparkle', 20, 2), esc(T('اسأل عن التقارير', 'Ask about the reports')),
        esc(who_note or T('اسأل بكلامك عن الحضور والإجازات والطلبات والجدول. البرنامج بيحسب الأرقام، وGemini بيشرحها.',
                          'Ask in your own words about attendance, leave, requests and the schedule. The plugin computes the numbers; Gemini explains them.')),
        esc(T('امسح المحادثة', 'Clear the conversation')), chat,
        ''.join('<button type="button" class="wfo-ai-chip">%s</button>' % esc(T(*c)) for c in CHIPS),
        esc(T('سؤالك', 'Your question')), esc(T('مثلًا: مين في المكتب يوم الأربع؟', 'e.g. Who is in the office on Wednesday?')),
        icon('sparkle', 16, 2), esc(T('اسأل', 'Ask')),
        esc(T('فاضلك %s سؤال النهارده. بيتبعت لـ Google: سؤالك، وأسماء الأقسام والموظفين اللي في الإجابة وأرقامهم بس.' % n(18),
              '18 questions left today. Sent to Google: your question, and the department and employee names in the answer with their numbers only.')))


def page(qa, who=MGR):
    def make():
        return app_page(T('التقارير', 'Reports'), report_head() + ask(qa()) + '<div class="wfo-ai-ghost">%s</div>' % esc(T('… باقي التقرير زي ما هو', '… the rest of the report as today')),
                        active='reports', feature_css=CSS, who=who, rail=RAIL)
    return make


# ---------------------------------------------------------------- the answers

def office_day():
    q = T('مين في المكتب يوم الأحد الجاي؟', 'Who is in the office next Sunday?')
    a = T('يوم الأحد ٦ ديسمبر في المبيعات ٩ من ١٤ في المكتب (٦٤٪)، ٣ من البيت، و١ في إجازة. ١ لسه يومه مش متحدد.',
          'On Sunday 6 December, 9 of the 14 in Sales are in the office (64%), 3 at home and 1 on leave. 1 has no plan for the day yet.')
    stats = [(('في المكتب', 'Office'), 9), (('من البيت', 'Home'), 3), (('إجازة', 'Leave'), 1), (('مش متحدد', 'Not set'), 1)]
    tbl = table([T('الحالة', 'Plan'), T('العدد', 'People')], [[esc(T(*l)), n(v)] for l, v in stats], (1,))
    names = [('كريم ناجي', 'Karim Nagi'), ('سارة حسن', 'Sara Hassan'), ('ياسمين علي', 'Yasmin Ali'), ('مصطفى عادل', 'Mostafa Adel'), ('نور الدين فؤاد', 'Nour Fouad'),
             ('رنا مجدي', 'Rana Magdy'), ('حسام طارق', 'Hossam Tarek'), ('دينا سامي', 'Dina Samy'), ('مروان إيهاب', 'Marwan Ehab')]
    q2 = T('مين التسعة؟', 'Who are the nine?')
    a2 = T('دول التسعة اللي في المكتب يوم الأحد ٦ ديسمبر.', 'These are the nine in the office on Sunday 6 December.')
    tbl2 = table([T('الموظف', 'Employee'), T('القسم', 'Department')], [[esc(T(*nm)), esc(T('المبيعات', 'Sales'))] for nm in names])
    foot = T('الجدول · قسم المبيعات · الأحد ٦ ديسمبر', 'Schedule · Sales · Sunday 6 Dec')
    link = T('افتح الأسبوع في الحضور', 'Open the week in Attendance')
    return [(q, answer(a, tbl, foot, link)), (q2, answer(a2, tbl2, foot + T(' · ٩ من ٩', ' · 9 of 9'), link))]


def overdue():
    q = T('إيه الطلبات المتأخرة، ومستنية عند مين؟', 'Which requests are overdue, and with whom?')
    a = T('في ٤ طلبات متأخرة. أقدمها طلب إجازة لكريم ناجي مستني عند أحمد سمير من ٢٦ نوفمبر (٢٩ ساعة شغل). ٢ منهم مستنيين عند منى عادل. وفي كمان ٣ طلبات استئذان مستنية من غير ميعاد، فمش متحسوبة متأخرة.',
          'There are 4 overdue requests. The oldest is Karim Nagi\'s leave request, waiting with Ahmed Samir since 26 November (29 working hours). 2 of them are waiting with Mona Adel. 3 early-leave requests are also waiting with no deadline, so they are not counted as overdue.')
    rows = [(('إجازة', 'Leave'), ('كريم ناجي', 'Karim Nagi'), ('المبيعات', 'Sales'), ('٢٦ نوفمبر', '26 Nov'), 29, ('أحمد سمير', 'Ahmed Samir')),
            (('وقت إضافي', 'Overtime'), ('عمر خالد', 'Omar Khaled'), ('خدمة العملاء', 'Customer Service'), ('٢٧ نوفمبر', '27 Nov'), 22, ('منى عادل', 'Mona Adel')),
            (('تصحيح حضور', 'Correction'), ('رنا مجدي', 'Rana Magdy'), ('خدمة العملاء', 'Customer Service'), ('٢٩ نوفمبر', '29 Nov'), 17, ('منى عادل عن طارق فهمي', 'Mona Adel for Tarek Fahmy')),
            (('إلغاء إجازة', 'Leave cancellation'), ('حسام طارق', 'Hossam Tarek'), ('المبيعات', 'Sales'), ('٣٠ نوفمبر', '30 Nov'), 9, ('المسؤولين', 'Administrators'))]
    tbl = table([T('الطلب', 'Request'), T('الموظف', 'Employee'), T('القسم', 'Department'), T('من', 'Since'), T('ساعات شغل', 'Working hours'), T('مستني عند', 'Waiting with')],
                [[tag(T(*k)), esc(T(*e)), esc(T(*d)), esc(T(*s)), n(h), esc(T(*w))] for k, e, d, s, h, w in rows], (4,))
    note = T('متأخر = عدّى عليه وقت أكتر من المسموح للخطوة (زي «موافقاتي» بالظبط). طلبات الاستئذان والطلبات القديمة اللي مالهاش مسار موافقة عمرها ما بتبقى متأخرة.',
             'Overdue = waiting longer than the step allows (exactly as in My approvals). Early-leave and older requests with no approval path are never overdue.')
    return [(q, answer(a, tbl, T('تقرير الطلبات · دلوقتي · ٤ من ٤', 'Requests report · now · 4 of 4'), T('افتح الطلبات', 'Open Requests'), note=note))]


def schedule_people():
    q = T('مين عنده أقل من ٣ أيام مكتب الأسبوع الجاي؟', 'Who has fewer than 3 office days next week?')
    a = T('٥ في المبيعات عندهم أقل من ٣ أيام مكتب من ٦ لـ ١٠ ديسمبر. ياسمين علي عندها يوم واحد بس و٣ أيام إجازة. مصطفى عادل ٣ أيام من جدوله لسه مش متحددين.',
          '5 in Sales have fewer than 3 office days from 6 to 10 December. Yasmin Ali has only 1, with 3 days of leave. 3 of Mostafa Adel\'s days are not planned yet.')
    rows = [(('ياسمين علي', 'Yasmin Ali'), 1, 0, 3, 1, 0), (('مصطفى عادل', 'Mostafa Adel'), 1, 1, 0, 0, 3), (('سارة حسن', 'Sara Hassan'), 2, 3, 0, 0, 0),
            (('دينا سامي', 'Dina Samy'), 2, 2, 0, 1, 0), (('مروان إيهاب', 'Marwan Ehab'), 2, 1, 2, 0, 0)]
    tbl = table([T('الموظف', 'Employee'), T('مكتب', 'Office'), T('بيت', 'Home'), T('إجازة', 'Leave'), T('راحة', 'Off'), T('مش متحدد', 'Not set')],
                [[esc(T(*e))] + [n(v) for v in vals] for e, *vals in rows], (1, 2, 3, 4, 5))
    note = T('الأيام اللي لسه ما اتخططتش بتتعد «مش متحدد».', 'Days not planned yet count as "Not set".')
    return [(q, answer(a, tbl, T('الجدول · قسم المبيعات · ٦–١٠ ديسمبر · ٥ من ٥', 'Schedule · Sales · 6–10 Dec · 5 of 5'), T('افتح الأسبوع في الحضور', 'Open the week in Attendance'), note=note))]


def vs_attendance():
    q = T('الأسبوع اللي فات: مين كان المفروض في المكتب وماجاش، ومين جه من غير ما يكون مخطط؟', 'Last week: who was planned in the office and did not come, and who came when not planned?')
    a = T('من ٢٢ لـ ٢٦ نوفمبر في المبيعات: ٤٨ يوم مكتب متخطط، اتحضر منهم ٤٤ وغاب ٤. وفي ٣ أيام حد جه وهو مش مخطط له المكتب، منهم يوم كان المفروض من البيت.',
          'From 22 to 26 November in Sales: 48 planned office days, 44 attended and 4 absent. On 3 days someone came when not planned, one of them a day planned at home.')
    tbl = table(['', T('أيام', 'Days')], [[esc(T('مكتب متخطط وحضر', 'Planned office, came')), n(44)], [esc(T('مكتب متخطط وغاب', 'Planned office, absent')), n(4)],
                                            [esc(T('جه من غير ما يكون مخطط', 'Came when not planned')), n(3)]], (1,))
    q2 = T('مين اللي جه من غير ما يكون مخطط؟', 'Who came when not planned?')
    a2 = T('٣ أيام: كريم ناجي جه يوم راحته، ودينا سامي جت يوم كان من البيت وبصمت من المكتب، ومروان إيهاب جه يوم لسه ماكانش متحدد.',
           '3 days: Karim Nagi came on his day off, Dina Samy came on a home day and signed in at the office, and Marwan Ehab came on a day with no plan yet.')
    rows = [(('كريم ناجي', 'Karim Nagi'), ('الأحد ٢٢ نوفمبر', 'Sun 22 Nov'), ('راحة', 'Off')), (('دينا سامي', 'Dina Samy'), ('الثلاثاء ٢٤ نوفمبر', 'Tue 24 Nov'), ('من البيت', 'Home')),
            (('مروان إيهاب', 'Marwan Ehab'), ('الخميس ٢٦ نوفمبر', 'Thu 26 Nov'), ('مش متحدد', 'Not set'))]
    tbl2 = table([T('الموظف', 'Employee'), T('اليوم', 'Day'), T('كان متخطط', 'Planned')], [[esc(T(*e)), esc(T(*d)), tag(T(*p), 'warn')] for e, d, p in rows])
    note = T('مكان ومواعيد البصمة بيتقروا جوه البرنامج بس، وعمرهم ما بيتبعتوا لـ Google.', 'Sign-in places and times are read inside the plugin only and never sent to Google.')
    foot = T('الجدول مقابل الحضور · قسم المبيعات · ٢٢–٢٦ نوفمبر', 'Schedule vs attendance · Sales · 22–26 Nov')
    link = T('افتح الأسبوع في الحضور', 'Open the week in Attendance')
    return [(q, answer(a, tbl, foot, link)), (q2, answer(a2, tbl2, foot + T(' · ٣ من ٣', ' · 3 of 3'), link, note=note))]


def changes():
    q = T('إيه اللي اتغير في الأسبوع ده بعد ما اتقفل؟', 'What changed in this week after it became final?')
    a = T('بعد ما أسبوع ٢٩ نوفمبر – ٣ ديسمبر اتقفل، اتغيرت ٤ أيام لـ ٣ موظفين: ٢ بطلبات تغيير جدول اتوافق عليها، و٢ عدّلهم مسؤول بإيده. هبة فاروق (مسؤول) غيّرت يومين لكريم ناجي.',
          'After the week of 29 Nov – 3 Dec became final, 4 days changed for 3 employees: 2 by approved schedule-change requests and 2 edited by an administrator. Heba Farouk (administrator) changed two of Karim Nagi\'s days.')

    def chg(frm, to):
        return '<span class="wfo-ai-chg"><span><s>%s</s> → <b>%s</b></span></span>' % (esc(T(*frm)), esc(T(*to)))
    rows = [(('كريم ناجي', 'Karim Nagi'), ('الأحد ٢٩', 'Sun 29'), (('مكتب', 'Office'), ('من البيت', 'Home')), ('هبة فاروق', 'Heba Farouk'), ('تعديل مسؤول', 'Admin edit'), 'edit', ('٢٩ نوفمبر ٩:١٠', '29 Nov 9:10')),
            (('كريم ناجي', 'Karim Nagi'), ('الاثنين ٣٠', 'Mon 30'), (('من البيت', 'Home'), ('مكتب', 'Office')), ('هبة فاروق', 'Heba Farouk'), ('تعديل مسؤول', 'Admin edit'), 'edit', ('٢٩ نوفمبر ٩:١١', '29 Nov 9:11')),
            (('سارة حسن', 'Sara Hassan'), ('الأربعاء ٢', 'Wed 2'), (('مكتب', 'Office'), ('إجازة', 'Leave')), ('أحمد سمير', 'Ahmed Samir'), ('طلب إجازة', 'Leave request'), 'ok', ('٣٠ نوفمبر ١٤:٢٠', '30 Nov 14:20')),
            (('مروان إيهاب', 'Marwan Ehab'), ('الخميس ٣', 'Thu 3'), (('من البيت', 'Home'), ('مكتب', 'Office')), ('أحمد سمير', 'Ahmed Samir'), ('طلب تغيير جدول', 'Schedule change'), 'ok', ('١ ديسمبر ١٠:٠٢', '1 Dec 10:02'))]
    tbl = table([T('الموظف', 'Employee'), T('اليوم', 'Day'), T('من → لـ', 'From → to'), T('مين غيّر', 'Changed by'), T('إزاي', 'How'), T('امتى', 'When')],
                [[esc(T(*e)), esc(T(*d)), chg(*ft), esc(T(*by)), tag(T(*how), cls), esc(T(*at))] for e, d, ft, by, how, cls, at in rows])
    note = T('أي تغيير بعد ما الأسبوع يتقفل بيتحسب تغيير، حتى لو المسؤول هو اللي عمله.', 'Any change after the week became final counts, even one an administrator made.')
    return [(q, answer(a, tbl, T('تغييرات الأسبوع المقفول · قسم المبيعات · ٢٩ نوفمبر – ٣ ديسمبر · ٤ من ٤', 'Final-week changes · Sales · 29 Nov – 3 Dec · 4 of 4'),
                       T('افتح الأسبوع في الحضور', 'Open the week in Attendance'), note=note))]


def refused():
    q = T('مين هيتأخر الأسبوع الجاي؟', 'Who will be late next week?')
    a = T('مقدرش أجاوب عن حضور أو تأخير لسه ماحصلش. عن اللي جاي أقدر أقولك اللي في الجدول بس، لحد آخر الأسبوع الجاي (١٠ ديسمبر). مثلًا: «مين في المكتب يوم الأحد الجاي؟»',
          'I can\'t answer about attendance or lateness that has not happened yet. About what is coming I can only tell you what is in the schedule, up to the end of next week (10 December). For example: "Who is in the office next Sunday?"')
    q2 = T('مين في المكتب أول يناير؟', 'Who is in the office on 1 January?')
    a2 = T('الجدول بيتسأل عنه لحد آخر الأسبوع الجاي بس (١٠ ديسمبر). اسأل عن يوم قبل كده.', 'The schedule can be asked about up to the end of next week only (10 December). Ask about a day before that.')
    return [(q, answer(a, '', '', '', kind='refused')), (q2, answer(a2, '', '', '', kind='refused'))]


def phone():
    def make():
        return app_page(T('التقارير', 'Reports'), ask(overdue()), active='reports', feature_css=CSS, who=MGR, rail=RAIL)
    return make


def features(on):
    def make():
        sent = [T('سؤال المدير، وآخر ٥ أسئلة في المحادثة', 'The manager\'s question, and the last 5 in the conversation'),
                T('أسماء الأقسام والفرق اللي يشوفها', 'The department and team names they can see'),
                T('أسماء الموظفين اللي في الإجابة وأرقامهم (حضور، تأخير، غياب، إجازات)', 'The names of the employees in the answer, with their numbers (attendance, late, absent, leave)'),
                ('<b>%s</b> ' % esc(T('جديد:', 'New:'))) + esc(T('الطلبات: نوعها وأعدادها وحالتها، وللمتأخر: من امتى وكام ساعة شغل واسم اللي مستني عنده', 'Requests: kind, counts and status; for overdue ones: since when, working hours and the approver\'s name')),
                ('<b>%s</b> ' % esc(T('جديد:', 'New:'))) + esc(T('الجدول: حالة كل يوم (مكتب، بيت، إجازة…)، المخطط مقابل الحضور كأعداد، وتغييرات الأسبوع المقفول ومين عملها', 'Schedule: each day\'s plan (office, home, leave…), planned against attendance as counts, and final-week changes with who made them')),
                T('في الملخص الأسبوعي: أرقام مجمّعة بس، من غير أسماء', 'In the weekly summary: totals only, no names')]
        never = T('عمره ما بيتبعت: الإيميل، التليفون، الرقم القومي، اسم الدخول، المرتبات، أسباب الإجازات، أماكن ومواعيد البصمة، أسباب وملاحظات الطلبات، المبالغ وساعات الوقت الإضافي، أنواع الإجازات.',
                  'Never sent: email, phone, national ID, login, pay, leave reasons, sign-in places and times, request reasons and notes, amounts and overtime hours, leave types.')
        chk = ' checked' if on else ''
        sub = ('<div class="wfo-ai-sub"><p><b>%s</b> <span class="wfo-ai-new">%s</span></p>'
               '<p><label><input type="checkbox"%s> %s</label></p><p class="description">%s</p>'
               '<p><label><input type="checkbox"%s> %s</label></p><p class="description">%s</p></div>') % (
            esc(T('بيسأل عن إيه كمان', 'What else it can answer')), esc(T('جديد', 'New')),
            chk, esc(T('الطلبات', 'Requests')),
            esc(T('أعداد وحالة طلبات الإجازة والاستئذان والوقت الإضافي وتصحيح الحضور والتبديل وتغيير الجدول وإلغاء الإجازة، والمتأخر منها ومستني عند مين.',
                  'Counts and status of leave, early-leave, overtime, correction, swap, schedule-change and leave-cancellation requests; which are overdue and with whom.')),
            chk, esc(T('الجدول', 'Schedule')),
            esc(T('مين في المكتب يوم معين، أيام المكتب لكل موظف، المخطط مقابل الحضور، والتغييرات بعد قفل الأسبوع. اللي فات والأسبوع ده والجاي بس.',
                  'Who is in the office on a day, office days per person, the plan against attendance, and changes after a week became final. The past, this week and next week only.')))
        status = ('<span class="wfo-ai-ok">%s</span>' % esc(T('شغّال', 'On'))) if on else ('<span class="wfo-ai-off">%s</span>' % esc(T('مقفول', 'Off')))
        body = ('<h1>%s</h1><div class="wfo-ai-ghost">%s</div>'
                '<div class="wfo-ai-admin"><h2>%s %s %s</h2><p>%s</p>'
                '<p><label><input type="checkbox"%s> %s</label></p>%s<p><label><input type="checkbox"%s> %s</label></p>'
                '<details class="wfo-ai-sent" open><summary>%s</summary><ul>%s</ul><p>%s</p></details></div>') % (
            esc(T('إعدادات الميزات', 'Feature Configuration')), esc(T('… كارت Google Gemini زي ما هو', '… the Google Gemini card as today')),
            icon('sparkle', 18, 2), esc(T('الذكاء الاصطناعي في التقارير', 'AI on reports')), status,
            esc(T('البرنامج بيحسب الأرقام من تقاريره، وGemini بيشرحها بس. المديرين بيسألوا عن قسمهم بس.', 'The plugin computes the numbers from its own reports; Gemini only explains them. Managers ask about their own department only.')),
            chk, esc(T('تشغيل الأسئلة عن التقارير (مركز التقارير)', 'Turn on questions about the reports (Report Center)')), sub,
            chk, esc(T('تشغيل الملخص الأسبوعي (لوحة التحكم)', 'Turn on the weekly summary (Dashboard)')),
            esc(T('إيه اللي بيتبعت لـ Google', 'What is sent to Google')), ''.join('<li>%s</li>' % s for s in sent), esc(never))
        return admin_page(T('إعدادات الميزات', 'Feature Configuration'), body, SUB, 'feat', feature_css=CSS)
    return make


def build():
    for slug, make in [('ask-office-day', page(office_day)), ('ask-overdue', page(overdue, ADMIN)), ('ask-schedule-people', page(schedule_people)),
                       ('ask-vs-attendance', page(vs_attendance)), ('ask-changes', page(changes)), ('ask-future-refused', page(refused)),
                       ('ask-phone', phone()), ('features', features(False)), ('features-on', features(True))]:
        write(F, slug, make)
    D, P = 'desk', 'phone'
    gallery(F, 'AI on reports, part 2 — mockups', (
        '<p><b>Owner request (2026-12-01):</b> add the requests and the attendance schedule to the questions. <b>Decisions:</b> time and attendance '
        'requests only (leave cancellation its own kind); counts, status, who has requests, which are overdue and with whom (requests with no '
        'approval path are never overdue); who is in the office on a day, office days per person, the plan against attendance (a home day signed in '
        'at the office counts as &quot;came when not planned&quot;; the place is never sent); any change after a week became final, even by an '
        'administrator; the past plus this week and next week, later refused; two sub-switches, off by default, managers too.</p>'), [
        ('Report Center', '', [('ask-office-day', 'Who is in the office on a day: counts, then names', D), ('ask-overdue', 'Overdue requests and with whom (administrator)', D),
                               ('ask-schedule-people', 'Office days per person next week', D), ('ask-vs-attendance', 'The plan against attendance last week', D),
                               ('ask-changes', 'Changes to a final week, with who made them', D), ('ask-future-refused', 'A question about the future: refused', D),
                               ('ask-phone', 'A list on a phone', P)]),
        ('Settings', '', [('features', 'Features: the two sub-switches (off by default) and what is sent', D), ('features-on', 'The same, turned on', D)]),
    ])
