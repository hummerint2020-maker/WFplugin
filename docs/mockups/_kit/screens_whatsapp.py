"""WhatsApp W1: notifications by WhatsApp through Unlimited Messaging (docs/tasks/whatsapp.md §12–13 and the owner's answers).

Off by default. W1 is notifications only (approvals by reply come in W2–W4, one release per approval type). The Free plan with
polling: the plugin reads replies every minute; every text ends with the gateway's "Sent with UnlimitedMessaging.app" line.
The employee writes first: they type their number on My Profile, then send "START code" from it. Administrators see full
numbers (owner, Q9), and each view of that list is written to the Audit Log.

whatsapp.css is what W1 would ship for the new components (logical properties, so its -rtl copy is identical).
"""
import os, sys
sys.path.insert(0, os.path.dirname(os.path.abspath(__file__)))
from build import T, Lang, esc, icon, admin_page, app_page, write, gallery, Build

F = 'whatsapp'
CSS = 'whatsapp.css'
SUB = [('dash', ('لوحة التحكم', 'Dashboard')), ('emp', ('الموظفين', 'Employees')), ('notif', ('إعدادات الإشعارات', 'Notification Settings')),
       ('hub', ('مركز الطلبات', 'Requests Hub')), ('feat', ('إعدادات الميزات', 'Feature Configuration'))]

WA = ('<svg class="wfo-icon" width="%d" height="%d" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" stroke-linecap="round" '
      'stroke-linejoin="round" aria-hidden="true" focusable="false"><path d="M4 20l1.3-3.9A8 8 0 1 1 8 19z"/><path d="M9 9.5c0 3 2.5 5.5 5.5 5.5l1-1.5-2-1-1 .8a4 4 0 0 1-1.8-1.8l.8-1-1-2z"/></svg>')


def wa(size=18):
    return WA % (size, size)


def pill(kind, text):
    return '<span class="wfo-wa-pill is-%s">%s</span>' % (kind, esc(text))


# ---------------------------------------------------------------- Feature Configuration

def features(state):
    """state: off | on | down"""
    def make():
        on = state != 'off'
        chk = ' checked' if on else ''
        status = pill('ok', T('شغّال', 'On')) if on else pill('off', T('مقفول', 'Off'))
        if state == 'down':
            health = ('<div class="wfo-wa-health is-bad">%s<div><b>%s</b><p>%s</p></div></div>') % (
                icon('alert', 20, 2), esc(T('الرقم مفصول عن واتساب', 'The number is disconnected from WhatsApp')),
                esc(T('افتح لوحة Unlimited Messaging وامسح كود الـ QR تاني من الرقم +20 ••••••••47. لحد ما يرجع: مفيش رسايل بتتبعت، والإشعارات بتستنى 12 ساعة وبعدين كل واحد يوصله ملخص واحد. 14 إشعار مستنيين دلوقتي.',
                        'Open the Unlimited Messaging dashboard and scan the QR code again from +20 ••••••••47. Until then nothing is sent; notifications wait 12 hours, then each person gets one summary. 14 notifications are waiting now.')))
        elif on:
            health = ('<div class="wfo-wa-health is-ok">%s<div><b>%s</b><p>%s</p></div></div>') % (
                icon('check', 20, 2.2), esc(T('متصل: +20 10 ••• •• 47 (رقم الشركة)', 'Connected: +20 10 ••• •• 47 (the company number)')),
                esc(T('آخر قراءة للردود: من 40 ثانية · اتبعت النهارده 37 من 200 · أيام البداية: يوم 6 من 14 (50 في اليوم)',
                        'Replies last read: 40 seconds ago · Sent today: 37 of 200 · Warm-up: day 6 of 14 (50 a day)')))
        else:
            health = ''
        key = ('<p><label>%s<br><input type="password" class="regular-text" placeholder="%s" autocomplete="off"></label></p><p class="description">%s</p>') % (
            esc(T('مفتاح الـ API من Unlimited Messaging', 'API key from Unlimited Messaging')),
            esc(T('فيه مفتاح محفوظ · سيبه فاضي عشان يفضل', 'A key is saved · leave blank to keep it')) if on else 'um_live_…',
            esc(T('بيتحفظ مشفّر ومش بيظهر تاني. اعمله من لوحة Unlimited Messaging ← API keys.',
                  'Stored sealed and never shown again. Create it in the Unlimited Messaging dashboard → API keys.')))
        if on:
            key += '<p><label><input type="checkbox"> %s</label></p>' % esc(T('امسح المفتاح المحفوظ', 'Remove the saved key'))
        account = ('<p><label>%s<br><select disabled><option>%s</option></select></label> <button type="button" class="button">%s</button></p>') % (
            esc(T('رقم الواتساب', 'WhatsApp number')), esc(T('+20 10 ••• •• 47 · الدعم', '+20 10 ••• •• 47 · Support') if on else T('— اختبر الاتصال الأول —', '— test the connection first —')),
            esc(T('اختبار الاتصال', 'Test connection')))
        limits = ('<fieldset class="wfo-wa-grid"><legend>%s</legend>'
                  '<label>%s<input type="number" value="8"></label><label>%s<input type="number" value="4"></label>'
                  '<label>%s<input type="number" value="200"></label><label>%s<input type="number" value="4"></label>'
                  '<label>%s<input type="number" value="14"></label><label>%s<input type="number" value="50"></label></fieldset>'
                  '<p class="description">%s</p>') % (
            esc(T('حدود الإرسال (ضد الحظر)', 'Sending limits (against bans)')),
            esc(T('لكل شخص في اليوم', 'Per person a day')), esc(T('لكل شخص في الساعة', 'Per person an hour')),
            esc(T('للموقع كله في اليوم', 'Whole site a day')), esc(T('للموقع كله في الدقيقة', 'Whole site a minute')),
            esc(T('أيام البداية', 'Warm-up days')), esc(T('في اليوم أيام البداية', 'A day during warm-up')),
            esc(T('بين كل رسالة والتانية من 4 لـ 12 ثانية عشوائي. ننصح كمان تخلي "Send interval" في Unlimited Messaging من 10 لـ 15 ثانية (دلوقتي: 5).',
                  'A random 4–12 seconds between messages. We also advise setting "Send interval" in Unlimited Messaging to 10–15 seconds (now: 5).')))
        more = ('<fieldset class="wfo-wa-grid"><legend>%s</legend><label>%s<input type="time" value="22:00"></label><label>%s<input type="time" value="07:00"></label></fieldset>'
                '<p class="description">%s</p>'
                '<p><label><input type="checkbox" checked> %s</label></p><p class="description">%s</p>'
                '<p><label>%s <input type="number" value="12" class="small-text"> %s</label></p>') % (
            esc(T('ساعات الهدوء', 'Quiet hours')), esc(T('من', 'From')), esc(T('لحد', 'Until')),
            esc(T('الإشعارات بتستنى للصبح. (طلبات الموافقة من W2 بتتبعت في أي وقت.)', 'Notifications wait until morning. (Approval prompts, from W2, go at any time.)')),
            esc(T('حط رابط الطلب في الرسالة', 'Include the link in the message')),
            esc(T('بيسهّل على الناس، بس اللينكات من رقم جديد ممكن الواتساب يعتبرها سبام.', 'It helps people, but links from a new number can look like spam to WhatsApp.')),
            esc(T('لو الرقم اتفصل، الإشعارات تستنى', 'If the number disconnects, notifications wait')), esc(T('ساعة', 'hours')))
        cron = ('<div class="wfo-wa-note">%s<div><p>%s</p><code>* * * * * curl -fsS https://example.com/wp-cron.php?doing_wp_cron &gt;/dev/null</code></div></div>') % (
            icon('clock', 18, 2), esc(T('الردود بتتقري كل دقيقة بـ WP-Cron، وده بيشتغل بس لما حد يفتح الموقع. عشان الردود توصل في دقيقة حتى بالليل، ضيف cron على السيرفر (cPanel ← Cron Jobs):',
                                         'Replies are read every minute by WP-Cron, which runs only when someone opens the site. For replies within a minute even at night, add a server cron (cPanel → Cron Jobs):')))
        people = ''
        if on:
            rows = [(T('منى عادل', 'Mona Adel'), '+20 100 123 4567', pill('ok', T('مربوط', 'Linked')), T('2 ديسمبر', '2 Dec')),
                    (T('كريم ناجي', 'Karim Nagi'), '+20 111 765 4321', pill('ok', T('مربوط', 'Linked')), T('3 ديسمبر', '3 Dec')),
                    (T('رنا مجدي', 'Rana Magdy'), '+20 122 555 0198', pill('wait', T('مستني START', 'Waiting for START')), '—'),
                    (T('حسام طارق', 'Hossam Tarek'), '+20 155 222 3344', pill('off', T('موقوف: الرقم مش بيستقبل', 'Paused: number not receiving')), T('20 نوفمبر', '20 Nov'))]
            people = ('<details class="wfo-wa-people"><summary>%s</summary><p class="description">%s</p><table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th></th></tr></thead><tbody>%s</tbody></table></details>') % (
                esc(T('المربوطين: 24 · مستنيين: 3 · موقوفين: 1', 'Linked: 24 · Waiting: 3 · Paused: 1')),
                esc(T('الأرقام كاملة (قرار المالك). فتح القائمة دي بيتسجل في سجل التدقيق.', 'Full numbers (owner\'s decision). Opening this list is written to the Audit Log.')),
                esc(T('الموظف', 'Employee')), esc(T('الرقم', 'Number')), esc(T('الحالة', 'State')), esc(T('اتربط', 'Linked on')),
                ''.join('<tr><td>%s</td><td dir="ltr">%s</td><td>%s</td><td>%s</td><td><button type="button" class="button-link">%s</button></td></tr>' % (
                    esc(n), esc(p), s, esc(d), esc(T('اقفل', 'Turn off'))) for n, p, s, d in rows))
        body = ('<h1>%s</h1><div class="wfo-wa-ghost">%s</div><div class="wfo-wa-admin"><h2>%s %s %s</h2><p>%s</p>'
                '<p><label><input type="checkbox"%s> %s</label></p>%s%s%s%s%s%s%s'
                '<details class="wfo-wa-sent"%s><summary>%s</summary><ul>%s</ul><p>%s</p></details></div>') % (
            esc(T('إعدادات الميزات', 'Feature Configuration')), esc(T('… باقي الكروت زي ما هي', '… the other cards as today')),
            wa(18), esc(T('إشعارات واتساب', 'WhatsApp notifications')), status,
            esc(T('الإشعارات اللي تختارها في إعدادات الإشعارات بتوصل كمان على الواتساب، من رقم الشركة عن طريق Unlimited Messaging. الموظف هو اللي بيربط رقمه من صفحته.',
                  'The notifications you choose in Notification Settings also go to WhatsApp, from the company number through Unlimited Messaging. Each employee links their own number on My Profile.')),
            chk, esc(T('تشغيل إشعارات واتساب', 'Turn on WhatsApp notifications')), health, key, account, cron, limits, more, people,
            ' open' if not on else '', esc(T('إيه اللي بيتبعت وفين بيتحفظ', 'What is sent and where it is kept')),
            ''.join('<li>%s</li>' % esc(s) for s in [
                T('عنوان محايد للإشعار واسم الشخص الأول، ورابط الطلب لو مفعّل. عمره ما بيتبعت نص الإشعار نفسه (سبب، نوع إجازة مرضية، مرتب، مكان).',
                  'A neutral title, the person\'s first name, and the link if it is on. Never the notification\'s own text (a reason, a sick-leave type, pay, a place).'),
                T('في الخطة المجانية كل رسالة آخرها "Sent with UnlimitedMessaging.app".', 'On the Free plan every message ends with "Sent with UnlimitedMessaging.app".'),
                T('Unlimited Messaging (في أوروبا) بيحتفظ بالرسايل 30 يوم.', 'Unlimited Messaging (EU) keeps the messages for 30 days.'),
                T('البرنامج بيحتفظ بسجل (لمين واتبعت امتى، من غير النص) 30 يوم.', 'The plugin keeps a log (to whom and when, no text) for 30 days.')]),
            esc(T('الرسايل من أرقام مش مربوطة بتتجاهل ومفيش رد عليها.', 'Messages from numbers that are not linked are ignored, with no reply.')))
        return admin_page(T('إعدادات الميزات', 'Feature Configuration'), body, SUB, 'feat', feature_css=CSS)
    return make


# ---------------------------------------------------------------- Notification Settings

def notif_settings():
    rows = [(T('الإجازات', 'Leave'), 1, 1, 1), (T('تصحيح الحضور', 'Attendance corrections'), 1, 1, 1), (T('تبديل الورديات', 'Shift swaps'), 1, 1, 1),
            (T('الجدول', 'Schedule'), 1, 1, 1), (T('محتاج موافقتك', 'Approval needed'), 1, 1, 1), (T('العمل الإضافي', 'Overtime'), 1, 1, 0),
            (T('الاستئذان', 'Early leave'), 1, 1, 0), (T('الإنجازات', 'Achievements'), 1, 0, 0), (T('التذكير بالانصراف', 'Sign-out reminder'), 1, 1, 0),
            (T('المرتبات', 'Payroll'), 1, 0, 0)]

    def box(v):
        return '<input type="checkbox"%s>' % (' checked' if v else '')

    def make():
        body = ('<h1>%s</h1><p>%s</p><table class="widefat striped wfo-wa-notif"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th class="is-new">%s %s <span class="wfo-wa-new">%s</span></th></tr></thead><tbody>%s</tbody></table>'
                '<p class="description">%s</p>') % (
            esc(T('إعدادات الإشعارات', 'Notification Settings')), esc(T('اختار كل نوع إشعار بيوصل فين.', 'Choose where each kind of notification goes.')),
            esc(T('النوع', 'Kind')), esc(T('داخل التطبيق', 'In-app')), esc(T('إشعار الموبايل', 'Push')), wa(16), esc(T('واتساب', 'WhatsApp')), esc(T('جديد', 'New')),
            ''.join('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>' % (esc(n), box(a), box(b), box(c)) for n, a, b, c in rows),
            esc(T('عمود الواتساب بيظهر بس لما الميزة تكون شغالة. كل موظف كمان يقدر يقفل أي نوع لنفسه من صفحته.',
                  'The WhatsApp column shows only while the feature is on. Each employee can also turn any kind off for themselves on My Profile.')))
        return admin_page(T('إعدادات الإشعارات', 'Notification Settings'), body, SUB, 'notif', feature_css=CSS)
    return make


# ---------------------------------------------------------------- My Profile card

def card(state):
    """state: none | waiting | linked | reconfirm"""
    def inner():
        head = '<div class="wfo-wa-card-head">%s<div><h2>%s</h2><p>%s</p></div>%s</div>' % (
            wa(22), esc(T('إشعارات واتساب', 'WhatsApp notifications')),
            esc(T('توصلك الإشعارات اللي تختارها على الواتساب من رقم الشركة.', 'Get the notifications you choose on WhatsApp, from the company number.')),
            {'none': pill('off', T('مش مربوط', 'Not linked')), 'waiting': pill('wait', T('مستني رسالتك', 'Waiting for your message')),
             'linked': pill('ok', T('مربوط', 'Linked')), 'reconfirm': pill('wait', T('أكّد رقمك', 'Confirm your number'))}[state])
        if state == 'none':
            body = ('<form class="wfo-wa-form" onsubmit="return false"><label>%s<input type="tel" dir="ltr" placeholder="01xxxxxxxxx" value="01001234567"></label>'
                    '<label class="wfo-wa-consent"><input type="checkbox" checked> <span>%s</span></label>'
                    '<button type="button" class="ews-btn">%s</button></form>') % (
                esc(T('رقم الواتساب بتاعك', 'Your WhatsApp number')),
                esc(T('موافق إن Workforce One يبعتلي إشعارات على الرقم ده عن طريق Unlimited Messaging (بيحتفظوا بالرسايل 30 يوم في أوروبا، وآخر كل رسالة سطر منهم). أقدر أوقفها في أي وقت بكلمة STOP.',
                      'I agree that Workforce One sends me notifications on this number through Unlimited Messaging (they keep messages 30 days in the EU, and each message ends with a line from them). I can stop at any time by sending STOP.')),
                esc(T('التالي', 'Next')))
        elif state == 'waiting':
            body = ('<ol class="wfo-wa-steps"><li>%s</li><li>%s<div class="wfo-wa-code" dir="ltr">%s K7Q2MX</div></li></ol>'
                    '<a class="ews-btn wfo-wa-open" href="#">%s %s</a><p class="wfo-wa-hint">%s</p>'
                    '<p class="wfo-wa-wait"><span class="wfo-wa-dot"></span>%s</p><button type="button" class="ews-btn ews-btn-ghost">%s</button>') % (
                esc(T('افتح الواتساب من الرقم ‎+20 100 123 4567', 'Open WhatsApp on +20 100 123 4567')),
                esc(T('ابعت الرسالة دي لرقم الشركة:', 'Send this message to the company number:')), esc(T('ابدأ', 'START')),
                wa(18), esc(T('افتح الواتساب والرسالة جاهزة', 'Open WhatsApp with the message ready')),
                esc(T('الكود صالح 30 دقيقة. لازم تبعته من نفس الرقم اللي كتبته.', 'The code is valid for 30 minutes. Send it from the number you typed.')),
                esc(T('مستنيين رسالتك… الصفحة بتتحدّث لوحدها (ممكن تاخد لحد دقيقة).', 'Waiting for your message… this page updates by itself (it can take up to a minute).')),
                esc(T('غيّر الرقم', 'Change the number')))
        elif state == 'linked':
            cats = [(T('الإجازات', 'Leave'), 1), (T('تصحيح الحضور', 'Attendance corrections'), 1), (T('تبديل الورديات', 'Shift swaps'), 0),
                    (T('الجدول', 'Schedule'), 1), (T('محتاج موافقتك', 'Approval needed'), 1)]
            body = ('<p class="wfo-wa-num">%s <b>+20 100 123 4567</b></p><fieldset class="wfo-wa-cats"><legend>%s</legend>%s</fieldset>'
                    '<p class="wfo-wa-hint">%s</p><div class="wfo-wa-actions"><button type="button" class="ews-btn">%s</button>'
                    '<button type="button" class="ews-btn ews-btn-ghost">%s</button><button type="button" class="ews-btn ews-btn-ghost is-danger">%s</button></div>') % (
                esc(T('مربوط بالرقم', 'Linked to')), esc(T('ابعتلي على الواتساب:', 'Send me on WhatsApp:')),
                ''.join('<label><input type="checkbox"%s> %s</label>' % (' checked' if v else '', esc(n)) for n, v in cats),
                esc(T('من 10 بالليل لـ 7 الصبح الإشعارات بتستنى للصبح. أكتر حاجة 8 رسايل في اليوم؛ الباقي بيوصلك في ملخص.',
                      'From 10 pm to 7 am notifications wait until morning. At most 8 messages a day; the rest come in one summary.')),
                esc(T('احفظ', 'Save')), esc(T('ابعتلي رسالة تجربة', 'Send me a test')), esc(T('اقفل واتساب', 'Turn off WhatsApp')))
        else:
            body = ('<p>%s</p><a class="ews-btn wfo-wa-open" href="#">%s %s</a><p class="wfo-wa-hint">%s</p>') % (
                esc(T('عدّى 180 يوم من ساعة ما ربطت رقمك. ابعت الكود ده تاني من نفس الرقم عشان الإشعارات ترجع توصلك.',
                      'It has been 180 days since you linked your number. Send this code again from the same number to keep getting notifications.')),
                wa(18), esc(T('افتح الواتساب: ابدأ P4WN8C', 'Open WhatsApp: START P4WN8C')),
                esc(T('لحد ما تأكّد، مفيش رسايل بتتبعتلك.', 'Until you confirm, nothing is sent to you.')))
        return '<section class="wfo-wa-card">%s%s</section>' % (head, body)

    def make():
        body = '<div class="wfo-wa-ghost">%s</div>%s<div class="wfo-wa-ghost">%s</div>' % (
            esc(T('… بياناتك وكلمة السر زي ما هي', '… your details and password as today')), inner(), esc(T('… باقي الصفحة زي ما هي', '… the rest of the page as today')))
        return app_page(T('صفحتي', 'My Profile'), body, active='', feature_css=CSS)
    return make


# ---------------------------------------------------------------- What the employee sees in WhatsApp

def chat():
    def bubble(me, text, time, wm=False):
        mark = '<small class="wfo-wa-wm">Sent with UnlimitedMessaging.app</small>' if wm else ''
        return '<div class="wfo-wa-b %s"><p>%s</p>%s<time>%s</time></div>' % ('is-me' if me else 'is-them', text, mark, esc(time))

    def make():
        msgs = [
            bubble(True, esc(T('ابدأ K7Q2MX', 'START K7Q2MX')), '09:12'),
            bubble(False, esc(T('Workforce One · منى، رقمك اتربط. هتوصلك الإشعارات اللي اخترتها. ابعت STOP في أي وقت عشان توقفها.',
                                'Workforce One · Mona, your number is linked. You will get the notifications you chose. Send STOP at any time to turn them off.')), '09:13', True),
            bubble(False, esc(T('Workforce One · الإجازات: منى، اتخد قرار في طلب إجازتك. افتح: ', 'Workforce One · Leave: Mona, a decision was made on your leave request. Open: ')) + '<u>nile.example.com/app/?ews_nid=8812</u>', '11:40', True),
            bubble(False, esc(T('Workforce One · محتاج موافقتك: منى، فيه طلب مستنيك. افتح: ', 'Workforce One · Approval needed: Mona, a request is waiting for you. Open: ')) + '<u>nile.example.com/app/?ews_nid=8830</u>', '13:05', True),
            bubble(True, 'STOP', '18:20'),
            bubble(False, esc(T('Workforce One · منى، وقفنا رسايل الواتساب. تقدر ترجعها من صفحتك.', 'Workforce One · Mona, WhatsApp messages are off. You can turn them back on from My Profile.')), '18:21', True),
        ]
        body = ('<div class="wfo-wa-phone"><div class="wfo-wa-top">%s<b>Nile Contracting</b><span>%s</span></div><div class="wfo-wa-thread">%s</div></div>'
                '<p class="wfo-wa-caption">%s</p>') % (
            wa(20), esc(T('رقم الشركة', 'company number')), ''.join(msgs),
            esc(T('عرض توضيحي لشكل الرسايل في الواتساب نفسه (مش جزء من البرنامج). نص الإشعار نفسه عمره ما بيتبعت.',
                  'An illustration of the messages in WhatsApp itself (not part of the plugin). The notification\'s own text is never sent.')))
        return app_page(T('شكل الرسايل', 'The messages'), body, active='', feature_css=CSS, header=False)
    return make


# ---------------------------------------------------------------- the WhatsApp log (docs/tasks/whatsapp-log.md)

LSUB = SUB[:3] + [('walog', ('سجل واتساب', 'WhatsApp log'))] + SUB[3:]


def st(tone, text):
    return '<span class="wfo-wa-st is-%s">%s</span>' % (tone, esc(text))


def log_cards(empty=False):
    def c(label, today, week, tone, parts):
        br = '' if empty else '<ul>%s</ul>' % ''.join('<li><span>%s</span><b>%s</b></li>' % (esc(T(*k)), v) for k, v in parts)
        return ('<a class="wfo-wl-card is-%s" href="#"><span>%s</span><strong>%s</strong><small>%s</small>%s</a>') % (
            tone, esc(T(*label)), '0' if empty else today, esc(T('آخر 7 أيام: %s', 'Last 7 days: %s') % ('0' if empty else week)), br)
    return '<div class="wfo-wl-cards">%s</div>' % ''.join([
        c(('اتبعتت', 'Sent'), '31', '214', 'ok', [(('في ملخص', 'in a summary'), '6')]),
        c(('وصلت أو اتقرت', 'Delivered or read'), '27', '201', 'ok', [(('اتقرت', 'read'), '19')]),
        c(('مستنية', 'Waiting'), '4', '4', 'wait', [(('ساعات الهدوء', 'quiet hours'), '3'), (('حد اليوم للشخص', "a person's day limit"), '1')]),
        c(('فشلت', 'Failed'), '6', '9', 'bad', [(('البوابة رفضت', 'rejected by the gateway'), '1'), (('الرقم مش بيستقبل', 'undeliverable'), '5')]),
        c(('ماتبعتتش', 'Not sent'), '148', '1,032', 'off', [(('مش مربوطين', 'not linked'), '121'), (('النوع مقفول', 'kind off'), '18'),
                                                           (('الموظف قافل النوع', 'person turned it off'), '7'), (('محتاج يأكد رقمه', 'must re-confirm'), '2')]),
    ])


def log_filters(sel_outcome='', person=''):
    def sel(name, opts, cur):
        return '<label>%s<select>%s</select></label>' % (esc(T(*name)), ''.join('<option%s>%s</option>' % (' selected' if T(*o) == cur else '', esc(T(*o))) for o in opts))
    return ('<form class="wfo-wl-filters" onsubmit="return false">%s%s%s%s<button class="button">%s</button> <a class="button" href="#">%s CSV</a></form>') % (
        sel(('النتيجة', 'Outcome'), [('الكل', 'All'), ('اتبعتت', 'Sent'), ('وصلت أو اتقرت', 'Delivered or read'), ('مستنية', 'Waiting'), ('فشلت', 'Failed'), ('ماتبعتتش', 'Not sent')], sel_outcome),
        sel(('الموظف', 'Employee'), [('الكل', 'All'), ('منى عادل', 'Mona Adel'), ('كريم ناجي', 'Karim Nagi')], person),
        sel(('النوع', 'Kind'), [('الكل', 'All'), ('الإجازات', 'Leave'), ('الجدول', 'Schedule'), ('محتاج موافقتك', 'Approval needed')], ''),
        sel(('الفترة', 'Period'), [('النهارده', 'Today'), ('آخر 7 أيام', 'Last 7 days'), ('آخر 30 يوم', 'Last 30 days'), ('من … لـ …', 'From … to …')], T('النهارده', 'Today')),
        esc(T('اعرض', 'Show')), esc(T('تصدير', 'Export')))


ROWS = [
    ('13:05', ('منى عادل', 'Mona Adel'), ('محتاج موافقتك', 'Approval needed'), 'ok', ('اتقرت', 'Read'), ''),
    ('12:41', ('كريم ناجي', 'Karim Nagi'), ('الجدول', 'Schedule'), 'ok', ('وصلت', 'Delivered'), ''),
    ('12:40', ('حسام طارق', 'Hossam Tarek'), ('الجدول', 'Schedule'), 'bad', ('فشلت', 'Failed'), ('الواتساب ماقدرش يوصلها للرقم ده (3 مرات: الشخص اتوقف مؤقتًا).', 'WhatsApp could not deliver it to this number (3 times: the person is paused).')),
    ('11:58', ('رنا مجدي', 'Rana Magdy'), ('الإجازات', 'Leave'), 'wait', ('مستنية لحد 07:00', 'Waiting until 07:00'), ('ساعات الهدوء.', 'Quiet hours.')),
    ('11:20', ('منى عادل', 'Mona Adel'), ('الإجازات', 'Leave'), 'ok', ('اتبعتت في ملخص', 'Sent in a summary'), ''),
    ('10:02', ('عمر خالد', 'Omar Khaled'), ('تصحيح الحضور', 'Attendance correction'), 'bad', ('فشلت', 'Failed'), ('البوابة رفضتها (422).', 'Rejected by the gateway (422).')),
    ('09:15', ('كريم ناجي', 'Karim Nagi'), ('الإجازات', 'Leave'), 'off', ('ماتبعتتش', 'Not sent'), ('انتظرت أكتر من 12 ساعة والرقم مفصول.', 'Waited more than 12 hours while the number was disconnected.')),
]


def log_table(rows, older=True):
    body = ''.join('<tr><td>%s</td><td><a href="#">%s</a></td><td>%s</td><td>%s%s</td></tr>' % (
        esc(t), esc(T(*n)), esc(T(*k)), st(tone, T(*s_)), ('<br><small>%s</small>' % esc(T(*w))) if w else '') for t, n, k, tone, s_, w in rows)
    return ('<table class="widefat striped wfo-wl-table"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>%s</tbody></table>'
            '<p class="wfo-wl-pager">%s</p>') % (esc(T('الوقت', 'When')), esc(T('الموظف', 'Employee')), esc(T('النوع', 'Kind')), esc(T('اللي حصل', 'What happened')), body,
                                                ('<a class="button" href="#">%s</a>' % esc(T('الأقدم ←', 'Older →'))) if older else '')


def walog(state):
    def make():
        head = '<h1>%s %s</h1><p class="description">%s</p>' % (wa(22), esc(T('سجل واتساب', 'WhatsApp log')),
            esc(T('كل رسالة واتساب لموظف مربوط، واللي حصلها. الإشعارات اللي ماتبعتتش لناس مش مربوطين أو أنواع مقفولة بتتعد كأرقام في اليوم من غير سطر لكل إشعار. بيتحفظ 30 يوم.',
                  'Every WhatsApp message for a linked employee and what happened to it. Notifications not sent because a person is not linked or a kind is off are counted per day, with no row per notification. Kept 30 days.')))
        if state == 'empty':
            body = head + log_cards(True) + '<div class="wfo-wl-empty">%s</div>' % esc(T('لسه مفيش رسايل. أول ما حد يربط رقمه وييجي له إشعار هيظهر هنا.', 'No message yet. As soon as someone links their number and gets a notification, it shows here.'))
        elif state == 'failed':
            alert = '<div class="notice notice-error inline"><p><b>%s</b> %s</p></div>' % (esc(T('6 رسايل فشلت النهارده.', '6 messages failed today.')),
                esc(T('5 منهم لنفس الرقم (حسام طارق): غالبًا الرقم غلط أو مش على واتساب.', '5 of them to the same number (Hossam Tarek): the number is probably wrong or not on WhatsApp.')))
            body = head + alert + log_cards() + log_filters(T('فشلت', 'Failed')) + log_table([r for r in ROWS if r[3] == 'bad'], older=False)
        else:
            body = head + log_cards() + log_filters() + '<p class="description">%s</p>' % esc(T('ماتبعتتش لأنهم مش مربوطين أو النوع مقفول: أرقام بس (فوق)، مش في الجدول.', 'Not sent because the person is not linked or the kind is off: counted only (above), not listed.')) + log_table(ROWS)
        return admin_page(T('سجل واتساب', 'WhatsApp log'), '<div class="wfo-wl">%s</div>' % body, LSUB, 'walog', feature_css=CSS)
    return make


def walog_person():
    def make():
        kinds = [(('الإجازات', 'Leave'), 'yes', ''), (('الجدول', 'Schedule'), 'yes', ''), (('محتاج موافقتك', 'Approval needed'), 'yes', ''),
                 (('تبديل الورديات', 'Shift swaps'), 'no', ('هي قافلاه من صفحتها', 'she turned it off on My Profile')),
                 (('المهام', 'Tasks'), 'no', ('مقفول لواتساب في إعدادات الإشعارات', 'off for WhatsApp in Notification Settings'))]
        matrix = ''.join('<li>%s %s%s</li>' % (st('ok' if ok == 'yes' else 'off', T('أيوه', 'Yes') if ok == 'yes' else T('لأ', 'No')), esc(T(*k)), (' — ' + esc(T(*w))) if w else '') for k, ok, w in kinds)
        notes = [('13:05', ('محتاج موافقتك', 'Approval needed'), ('طلب إجازة مستنيك', 'A leave request is waiting for you'), 'ok', ('اتقرت', 'Read')),
                 ('11:20', ('الإجازات', 'Leave'), ('اتخد قرار في طلب الإجازة', 'Your leave request was decided'), 'ok', ('في ملخص', 'In a summary')),
                 ('10:44', ('تبديل الورديات', 'Shift swap'), ('كريم طلب يبدّل معاكي', 'Karim asked to swap with you'), 'off', ('ماتبعتش: هي قافلة النوع ده', 'Not sent: she turned this kind off')),
                 ('09:30', ('المهام', 'Tasks'), ('مهمة جديدة', 'A new task'), 'off', ('ماتبعتش: النوع مقفول لواتساب', 'Not sent: the kind is off for WhatsApp'))]
        rows = ''.join('<tr><td>%s</td><td>%s</td><td>%s</td><td>%s</td></tr>' % (esc(t), esc(T(*k)), esc(T(*ti)), st(tone, T(*o))) for t, k, ti, tone, o in notes)
        body = ('<p><a href="#">%s</a></p><h1>%s</h1>'
                '<div class="wfo-wl-person"><div><h2>%s</h2><dl><dt>%s</dt><dd>%s</dd><dt>%s</dt><dd>2 %s 2026</dd><dt>%s</dt><dd>31 %s 2027</dd><dt>%s</dt><dd>0</dd><dt>%s</dt><dd>+20 ••••••••67 <a href="#">%s</a></dd></dl></div>'
                '<div><h2>%s</h2><ul class="wfo-wl-matrix">%s</ul></div></div>'
                '<h2>%s</h2><p class="description">%s</p><table class="widefat striped"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>%s</tbody></table>') % (
            esc(T('→ السجل', '← The log')), esc(T('ليه منى عادل ماوصلهاش؟', "Why didn't Mona Adel get it?")),
            esc(T('ربط واتساب', 'Her WhatsApp')), esc(T('الحالة', 'State')), st('ok', T('مربوطة', 'Linked')), esc(T('ربطت من', 'Linked since')), esc(T('ديسمبر', 'Dec')),
            esc(T('تأكيد الرقم تاني', 'Confirm again by')), esc(T('مايو', 'May')), esc(T('رسايل ماوصلتش', 'Undeliverable')), esc(T('الرقم', 'Number')), esc(T('اعرض (بيتسجل)', 'Show (audited)')),
            esc(T('هيوصلها دلوقتي؟', 'Would she get it now?')), matrix,
            esc(T('آخر إشعاراتها (7 أيام)', 'Her latest notifications (7 days)')), esc(T('النوع والوقت والعنوان بس، عمره ما بيظهر نص الإشعار.', 'Kind, time and title only; the notification\'s text is never shown.')),
            esc(T('الوقت', 'When')), esc(T('النوع', 'Kind')), esc(T('العنوان', 'Title')), esc(T('على واتساب', 'On WhatsApp')), rows)
        return admin_page(T('سجل واتساب', 'WhatsApp log'), '<div class="wfo-wl">%s</div>' % body, LSUB, 'walog', feature_css=CSS)
    return make



# ---------------------------------------------------------------- W2: approving leave by reply (docs/tasks/whatsapp-w2.md, owner 2026-12-06)

def features_approve(err=''):
    def make():
        e = ''
        if err == 'needs_wa':
            e = '<div class="notice notice-error inline"><p>%s</p></div>' % esc(T('شغّل إشعارات واتساب الأول، وبعدين الموافقة على الإجازات.', 'Turn on WhatsApp notifications first, then approving leave.'))
        elif err == 'limits':
            e = '<div class="notice notice-error inline"><p>%s</p></div>' % esc(T('الحدود لازم تكون: أيام الإجازة من 0.5 لـ 30، القرارات في اليوم من 1 لـ 100، صلاحية الكود من 1 لـ 72 ساعة.',
                                                                                     'Limits must be: leave days 0.5–30, decisions a day 1–100, code valid 1–72 hours.'))
        block = ('<div class="wfo-wa-approve"><h3>%s %s</h3>%s'
                 '<p class="wfo-wa-switch"><input type="checkbox"%s> <span><b>%s</b><br><small>%s</small></span></p>'
                 '<fieldset class="wfo-wa-grid"><legend>%s</legend><label>%s<input type="number" value="3"></label><label>%s<input type="number" value="20"></label>'
                 '<label>%s<input type="number" value="24"></label></fieldset>'
                 '<ul><li>%s</li><li>%s</li><li>%s</li><li>%s</li></ul>'
                 '<div class="wfo-wa-risk">%s</div>'
                 '<p>%s · <a href="#">%s</a></p></div>') % (
            wa(18), esc(T('الموافقة على الإجازات من واتساب', 'Approve leave from WhatsApp')), e,
            ' checked' if err != 'needs_wa' else '', esc(T('شغّل الموافقة على طلبات الإجازة بالرد على واتساب', 'Turn on approving leave requests by replying on WhatsApp')),
            esc(T('مقفولة من الأول. كل مدير بيفعّلها لنفسه من صفحته.', 'Off by default. Each manager turns it on for themselves on My Profile.')),
            esc(T('الحدود', 'Limits')), esc(T('أقصى أيام للإجازة', 'Longest leave (days)')), esc(T('قرارات لكل مدير في اليوم', 'Decisions per manager a day')),
            esc(T('صلاحية الرسالة (ساعة)', 'Message valid (hours)')),
            esc(T('المدير يرد على رسالة الطلب (Swipe) بـ 1 للموافقة أو 2 والسبب للرفض.', 'The manager swipe-replies to the request message: 1 to approve, 2 and the reason to reject.')),
            esc(T('بس صاحب المستوى أو البديل بتاعه. مستويات الأدمن والمدير وهو في إجازة: من التطبيق.', 'Only the level\'s approver or their substitute. Administrator levels and a manager while away: in the app.')),
            esc(T('الإجازات الأطول من الحد، وطلبات المدير لنفسه، وإلغاء الإجازة: من التطبيق.', 'Longer leave, a manager\'s own request, and leave cancellations: in the app.')),
            esc(T('الرسالة بتستنى ساعات الهدوء، وبتتبعت خارج الحد اليومي للرسايل (20 لكل مدير في اليوم).', 'Prompts wait for quiet hours, and go outside the daily message limits (20 per manager a day).')),
            esc(T('أي حد ماسك موبايل المدير يقدر يوافق في الحدود دي. كل قرار بيتسجل في سجل التدقيق، والمدير بيجيله إشعار في التطبيق بكل قرار.',
                  'Anyone holding a manager\'s phone can decide within these limits. Every decision is in the Audit Log, and the manager gets an in-app notice of each one.')),
            esc(T('مفعّلها: 6 مديرين', 'Turned on by: 6 managers')), esc(T('رسايل الموافقة في السجل', 'Approval messages in the log')))
        body = '<h1>%s</h1><div class="wfo-wa-ghost">%s</div><div class="wfo-wa-admin"><h2>%s %s %s</h2><div class="wfo-wa-ghost">%s</div>%s</div>' % (
            esc(T('إعدادات الميزات', 'Feature Configuration')), esc(T('… باقي الكروت زي ما هي', '… the other cards as today')),
            wa(18), esc(T('إشعارات واتساب', 'WhatsApp notifications')), pill('ok', T('شغّال', 'On')),
            esc(T('… إعدادات W1 زي ما هي (المفتاح، الرقم، الحدود، ساعات الهدوء)', '… the W1 settings as today (key, number, limits, quiet hours)')), block)
        return admin_page(T('إعدادات الميزات', 'Feature Configuration'), body, SUB, 'feat', feature_css=CSS)
    return make


def card_approver(on):
    def make():
        cats = [(T('الإجازات', 'Leave'), 1), (T('محتاج موافقتك', 'Approval needed'), 1), (T('الجدول', 'Schedule'), 1),
                (T('تذكير الحضور', 'Sign-in reminder'), 1), (T('تذكير الانصراف', 'Sign-out reminder'), 1)]
        inner = ('<section class="wfo-wa-card"><div class="wfo-wa-card-head">%s<div><h2>%s</h2><p>%s</p></div>%s</div>'
                 '<p class="wfo-wa-num">%s <b>+20 100 123 4567</b></p><fieldset class="wfo-wa-cats"><legend>%s</legend>%s</fieldset>'
                 '<div class="wfo-wa-approve"><p class="wfo-wa-switch"><input type="checkbox"%s> <span><b>%s</b><br><small>%s</small></span></p>%s</div>'
                 '<div class="wfo-wa-actions"><button type="button" class="ews-btn">%s</button><button type="button" class="ews-btn ews-btn-ghost">%s</button></div></section>') % (
            wa(22), esc(T('إشعارات واتساب', 'WhatsApp notifications')), esc(T('توصلك الإشعارات اللي تختارها على الواتساب من رقم الشركة.', 'Get the notifications you choose on WhatsApp, from the company number.')),
            pill('ok', T('مربوط', 'Linked')), esc(T('مربوط بالرقم', 'Linked to')), esc(T('ابعتلي على الواتساب:', 'Send me on WhatsApp:')),
            ''.join('<label><input type="checkbox"%s> %s</label>' % (' checked' if v else '', esc(n)) for n, v in cats),
            ' checked' if on else '', esc(T('وافق على طلبات الإجازة من واتساب', 'Approve leave requests from WhatsApp')),
            esc(T('هتوصلك رسالة لكل طلب إجازة مستنيك. اعمل Swipe على الرسالة ورد بـ 1 للموافقة أو 2 والسبب للرفض.',
                  'You get a message for each leave request waiting for you. Swipe-reply to it: 1 to approve, 2 and the reason to reject.')),
            ('<ul><li>%s</li><li>%s</li><li>%s</li></ul>' % (
                esc(T('إجازة لحد 3 أيام، ولحد 20 قرار في اليوم. الرسالة صالحة 24 ساعة.', 'Leave of up to 3 days, up to 20 decisions a day. Each message is valid 24 hours.')),
                esc(T('الأطول من كده، وطلباتك انت، وإلغاء الإجازة: من التطبيق.', 'Longer leave, your own requests, and cancellations: in the app.')),
                esc(T('هيوصلك إشعار في التطبيق بكل قرار تاخده من واتساب.', 'You get an in-app notice of each decision you make from WhatsApp.')))) if on else '',
            esc(T('احفظ', 'Save')), esc(T('ابعتلي رسالة تجربة', 'Send me a test')))
        body = '<div class="wfo-wa-ghost">%s</div>%s' % (esc(T('… بياناتك زي ما هي', '… your details as today')), inner)
        return app_page(T('صفحتي', 'My Profile'), body, active='', feature_css=CSS)
    return make


def chat_approve():
    def bubble(me, text, time, wm=False, quote=None):
        q = '<div class="wfo-wa-q"><b>%s</b>%s</div>' % (esc(T('رقم الشركة', 'Company number')), esc(quote)) if quote else ''
        mark = '<small class="wfo-wa-wm">Sent with UnlimitedMessaging.app</small>' if wm else ''
        return '<div class="wfo-wa-b %s">%s<p>%s</p>%s<time>%s</time></div>' % ('is-me' if me else 'is-them', q, text, mark, esc(time))

    def make():
        p1 = T('Workforce One · موافقة إجازة: سارة علي طالبة إجازة اعتيادية · 3 أيام · 12–14 ديسمبر. (ملف واحد مرفق، افتح التطبيق تشوفه.) اعمل Swipe على الرسالة دي ورد بـ 1 للموافقة، أو 2 والسبب للرفض (أو 1 K7Q2MX). صالحة لحد بكرة 10:30. افتح: ',
               'Workforce One · Leave approval: Sara Ali asks for Annual leave · 3 days · 12–14 Dec. (1 file attached, open the app to see it.) Swipe-reply to this message: 1 to approve, or 2 and the reason to reject (or 1 K7Q2MX). Valid until tomorrow 10:30. Open: ')
        p2 = T('Workforce One · موافقة إجازة: كريم ناجي طالب إجازة مرضية · يوم واحد · 15 ديسمبر (المستوى 1 من 2، بالنيابة عن هشام). اعمل Swipe ورد بـ 1 أو 2 والسبب (أو 1 P4WN8C).',
               'Workforce One · Leave approval: Karim Nagi asks for Sick leave · 1 day · 15 Dec (level 1 of 2, for Hesham). Swipe-reply: 1 or 2 and the reason (or 1 P4WN8C).')
        msgs = [
            bubble(False, esc(p1) + '<u>nile.example.com/app/?ews_view=approvals</u>', '10:30', True),
            bubble(True, '1', '10:34', quote=p1[:70] + '…'),
            bubble(False, esc(T('Workforce One · تمام: إجازة سارة (12–14 ديسمبر) اتوافق عليها.', 'Workforce One · Done: Sara\'s leave (12–14 Dec) is approved.')), '10:35', True),
            bubble(False, esc(p2), '11:02', True),
            bubble(True, esc(T('2 محتاجينك يوم 15، خليها 17', '2 we need you on the 15th, take the 17th')), '11:05', quote=p2[:70] + '…'),
            bubble(False, esc(T('Workforce One · تمام: اترفضت، وكريم هيعرف السبب.', 'Workforce One · Done: rejected. Karim is told the reason.')), '11:06', True),
            bubble(True, '1', '11:20'),
            bubble(False, esc(T('Workforce One · اعمل Swipe على رسالة الطلب نفسها وابعت 1 أو 2.', 'Workforce One · Swipe-reply to the request message itself and send 1 or 2.')), '11:21', True),
            bubble(True, '1', '16:40', quote=p1[:70] + '…'),
            bubble(False, esc(T('Workforce One · الطلب ده اتاخد فيه قرار خلاص.', 'Workforce One · This request was already decided.')), '16:41', True),
        ]
        body = ('<div class="wfo-wa-phone"><div class="wfo-wa-top">%s<b>Nile Contracting</b><span>%s</span></div><div class="wfo-wa-thread">%s</div></div>'
                '<div class="wfo-app-alarm">%s<div><b>%s</b><p>%s</p></div></div>'
                '<p class="wfo-wa-caption">%s</p>') % (
            wa(20), esc(T('رقم الشركة', 'company number')), ''.join(msgs),
            icon('check', 20, 2.2), esc(T('وافقت على إجازة سارة علي من واتساب', 'You approved Sara Ali\'s leave from WhatsApp')),
            esc(T('12–14 ديسمبر · 10:35. لو مش انت، اقفل الموافقة من واتساب من صفحتك وكلّم الأدمن.', '12–14 Dec · 10:35. If this was not you, turn WhatsApp approvals off on My Profile and tell your administrator.')),
            esc(T('عرض توضيحي للمدير في الواتساب، وتحته الإشعار اللي بيوصله في التطبيق بعد كل قرار. مثال كمان: رد من غير Swipe، ورد على طلب اتقرر فيه من التطبيق.',
                  'An illustration of a manager in WhatsApp, and below it the in-app notice after each decision. Also shown: a reply without a swipe, and a reply to a request already decided in the app.')))
        return app_page(T('موافقة من واتساب', 'Approving from WhatsApp'), body, active='', feature_css=CSS, header=False)
    return make


def walog_approve():
    def make():
        rows = [('11:06', ('هشام فؤاد', 'Hesham Fouad'), 'ok', ('اتبعتت', 'Sent'), ('رفض', 'Rejected')),
                ('10:35', ('منى عادل', 'Mona Adel'), 'ok', ('اتقرت', 'Read'), ('موافقة', 'Approved')),
                ('09:50', ('كريم ناجي', 'Karim Nagi'), 'ok', ('وصلت', 'Delivered'), ('اتنقل للمستوى التاني', 'Moved to the next level')),
                ('08:10', ('رنا مجدي', 'Rana Magdy'), 'off', ('ماتبعتتش', 'Not sent'), ('اتقرر فيه من التطبيق قبل ما يتبعت', 'Decided in the app before it went')),
                ('أمس 13:00', ('عمر خالد', 'Omar Khaled'), 'ok', ('اتقرت', 'Read'), ('ماحدش رد (انتهت)', 'Not answered (expired)'))]
        body = ''.join('<tr><td>%s</td><td><a href="#">%s</a></td><td>%s</td><td>%s</td><td class="wfo-wl-reply">%s</td></tr>' % (
            esc(T(t, t.replace('أمس', 'Yesterday'))), esc(T(*n)), esc(T('موافقة إجازة', 'Leave approval')), st(tone, T(*s_)), esc(T(*r))) for t, n, tone, s_, r in rows)
        table = ('<table class="widefat striped wfo-wl-table"><thead><tr><th>%s</th><th>%s</th><th>%s</th><th>%s</th><th>%s</th></tr></thead><tbody>%s</tbody></table>') % (
            esc(T('الوقت', 'When')), esc(T('الموظف', 'Employee')), esc(T('النوع', 'Kind')), esc(T('اللي حصل', 'What happened')), esc(T('الرد', 'Reply')), body)
        head = '<h1>%s %s</h1><p class="description">%s</p>' % (wa(22), esc(T('سجل واتساب', 'WhatsApp log')),
            esc(T('متفلتر على "موافقة إجازة". عمود الرد بيقول المدير عمل إيه. نص الرد نفسه عمره ما بيتحفظ هنا؛ سبب الرفض بيتحفظ مع الطلب زي التطبيق.',
                  'Filtered to "Leave approval". The Reply column says what the manager did. The reply\'s text is never kept here; a reject reason is kept with the request, as in the app.')))
        return admin_page(T('سجل واتساب', 'WhatsApp log'), '<div class="wfo-wl">%s%s%s</div>' % (head, log_filters(), table), LSUB, 'walog', feature_css=CSS)
    return make

def ltr_numbers(make):
    """Phone numbers stay left-to-right inside Arabic text (an isolated span, as the plugin would print them)."""
    import re
    def wrapped():
        out = make()
        return re.sub(r'(?<![\w=])(\+20[0-9 \u2022]*[0-9])', r'<bdi dir="ltr">\1</bdi>', out)
    return wrapped


def build():
    for slug, make in [('features', features('off')), ('features-on', features('on')), ('features-down', features('down')),
                       ('notification-settings', notif_settings()),
                       ('profile-none', card('none')), ('profile-waiting', card('waiting')), ('profile-linked', card('linked')),
                       ('profile-reconfirm', card('reconfirm')), ('chat', chat()),
                       ('log', walog('list')), ('log-failed', walog('failed')), ('log-empty', walog('empty')), ('log-person', walog_person()),
                       ('w2-features', features_approve()), ('w2-features-error', features_approve('needs_wa')), ('w2-profile-on', card_approver(True)),
                       ('w2-profile-off', card_approver(False)), ('w2-chat', chat_approve()), ('w2-log', walog_approve())]:
        write(F, slug, ltr_numbers(make))
    D, P = 'desk', 'phone'
    gallery(F, 'WhatsApp W1: notifications — mockups', (
        '<p><b>Owner request (2026-12-05):</b> notifications on WhatsApp, and later approving some requests by reply. <b>This release (W1):</b> '
        'notifications only, off by default. Gateway: Unlimited Messaging, Free plan, replies read every minute (no webhook). The employee links '
        'their own number: types it on My Profile, then sends &quot;START code&quot; from it. Neutral texts only (never the notification&#x27;s own '
        'text); anti-ban limits 8 a person a day, 200 a site a day, 50 a day for the first 14 days; quiet hours 10 pm – 7 am; administrators see full '
        'numbers (audited); re-confirm every 180 days. Approvals by reply come next, one release per type (leave, corrections, swaps).</p>'
        '<p>Design: <code>docs/tasks/whatsapp.md</code> §12–13 and the owner&#x27;s answers.</p>'), [
        ('Settings', '', [('features', 'Feature Configuration: off (the default)', D), ('features-on', 'On and connected, with the linked people', D),
                          ('features-down', 'The number disconnected', D), ('notification-settings', 'Notification Settings: the new WhatsApp column', D)]),
        ('My Profile', '', [('profile-none', 'Not linked: type the number and agree', P), ('profile-waiting', 'Waiting for the START message', P),
                            ('profile-linked', 'Linked: choose what comes on WhatsApp', P), ('profile-reconfirm', 'Every 180 days: confirm again', P)]),
        ('In WhatsApp', '', [('chat', 'What the employee sees (illustration)', P)]),
        ('WhatsApp log (docs/tasks/whatsapp-log.md)', 'Loaded only when opened; settings managers; numbers for site administrators (audited); CSV; an alert at 5 failures a day.',
         [('log', 'The log: today and 7 days, filters, the list', D), ('log-failed', 'Filtered to failed today, with the alert', D),
          ('log-person', '&quot;Why didn&#x27;t Mona get it?&quot;', D), ('log-empty', 'Just switched on', D)]),
        ('W2: approving leave by reply (docs/tasks/whatsapp-w2.md, 3.31.179)', 'Off by default; each manager opts in; swipe-reply 1 / 2 + reason; leave up to 3 days, 20 a day, valid 24 h; held by quiet hours; one message instead of the short line; an in-app notice of each decision.',
         [('w2-features', 'Feature Configuration: the approvals block', D), ('w2-features-error', 'Switched on while WhatsApp is off', D),
          ('w2-profile-off', 'My Profile: a manager, approvals off (the default)', P), ('w2-profile-on', 'My Profile: approvals on, with the rules', P),
          ('w2-chat', 'In WhatsApp: approve, reject with a reason, no swipe, already decided; the in-app notice', P),
          ('w2-log', 'The log: approval messages and what the manager replied', D)]),
    ])
