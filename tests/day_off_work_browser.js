/* Work on a day off (3.31.237, docs/tasks/work-on-day-off.md; assets/js/day-off.js), in Chromium on a phone: the request sheet (the days as buttons, the hours, the
   last day of the substitute day), the manager's sheet and its people, Agree and I can't, "I can't come", taking a substitute day, HR's page, Arabic, dark, a small
   phone, and no JavaScript.
   Usage: WP_CLI="wp --path=..." S=<state dir> node tests/day_off_work_browser.js   (http://127.0.0.1:8080, tests/e2e_setup.php users; wipes the feature's data)
   SHOTS=<dir>: keeps pictures. */
const path = require('path');
let chromium;
try { ({ chromium } = require('playwright')); }
catch (e) { ({ chromium } = require(path.join(require('child_process').execSync('npm root -g').toString().trim(), 'playwright'))); }
const { execFileSync } = require('child_process');
const B = 'http://127.0.0.1:8080', wp = (process.env.WP_CLI || 'wp').split(' ').filter(Boolean), SHOTS = process.env.SHOTS || '';
const run = a => execFileSync(wp[0], wp.slice(1).concat(a), { env: Object.assign({ S: '/tmp' }, process.env) }).toString().trim();
const php = code => run(['eval', 'global $wpdb;$p=$wpdb->prefix;' + code]).split('\n').pop();
let ok = 0, fail = 0;
const check = (name, cond, extra) => { if (cond) { ok++; console.log('PASS ' + name); } else { fail++; console.log('FAIL ' + name + (extra !== undefined ? '  | ' + JSON.stringify(extra) : '')); } };
const OPTS = "['ews_feature_day_off_work','ews_day_off_work','ews_day_off_work_ever','ews_feature_my_approvals','ews_feature_dark_mode','ews_working_days','ews_working_hours']";
const WIPE = `foreach(['ews_day_off_requests','ews_substitute_days','ews_leave_requests','ews_approval_requests','ews_approval_steps','ews_approval_workflow_steps','ews_employee_relationships','ews_time_logs','ews_schedule'] as $t)$wpdb->query("DELETE FROM {$p}$t");$wpdb->query("DELETE FROM {$p}ews_employees WHERE domain_name='dowboss'");$wpdb->query("DELETE FROM {$p}ews_leave_types WHERE system_key IS NOT NULL");$wpdb->query("UPDATE {$p}ews_approval_workflows SET approval_mode='NONE',active=0 WHERE workflow_key='day_off_work'");`;

(async () => {
  run(['eval-file', path.join(__dirname, 'e2e_setup.php')]);
  const was = php(`echo base64_encode(serialize(array_map(function($o){return get_option($o,null);},array_combine(${OPTS},${OPTS}))));`);
  let browser;
  try {
    // Tomorrow and the day after are days off, and nothing else this week. Karim manages emp1, and has one free substitute day of theirs to show.
    const W = JSON.parse(php(`$d=WPMU_PLUGIN_DIR;if(!is_dir($d))wp_mkdir_p($d);file_put_contents($d.'/ews-e2e-rtl-dow.php','<?php foreach(["locale","pre_determine_locale"] as $f)add_filter($f,function($l){return isset($_COOKIE["dowar"])?"ar":$l;});add_action("init",function(){if(isset($_COOKIE["dowar"])){global $wp_locale;if($wp_locale)$wp_locale->text_direction="rtl";}});');
      ${WIPE}
      $w=(int)gmdate('w',strtotime(current_time('Y-m-d')));update_option('ews_working_days',array_values(array_diff([0,1,2,3,4,5,6],[($w+1)%7,($w+2)%7])),false);
      update_option('ews_working_hours',['start'=>'09:00','normal_until'=>'10:00','end'=>'17:00'],false);update_option('ews_feature_my_approvals',1,false);update_option('ews_feature_dark_mode',1);
      wp_set_current_user(1);$o=new EWS_Manager_V31_1();$m=new ReflectionMethod($o,'substitute_leave_type_make');$m->setAccessible(true);$m->invoke($o);
      update_option('ews_day_off_work',['reward'=>'day','min_hours'=>4,'expire_days'=>60,'holidays'=>1,'manager_asks'=>1],true);update_option('ews_feature_day_off_work',1,true);update_option('ews_day_off_work_ever',1,true);
      $u=username_exists('dowboss')?:wp_create_user('dowboss','dowbosspass','dowboss@example.com');$wpdb->insert($p.'ews_employees',['name'=>'Karim Fathy','domain_name'=>'dowboss','email'=>'dowboss@example.com','wp_user_id'=>$u,'active'=>1,'attendance_enabled'=>1]);$k=(int)$wpdb->insert_id;
      $e=(int)$wpdb->get_var($wpdb->prepare("SELECT id FROM {$p}ews_employees WHERE wp_user_id=%d",get_user_by('login','emp1')->ID));
      $wpdb->insert($p.'ews_employee_relationships',['employee_id'=>$e,'relationship_type'=>'supervisor','related_employee_id'=>$k,'active'=>1]);
      $t=current_time('Y-m-d');$day=function($n)use($t){return gmdate('Y-m-d',strtotime("$t +$n day"));};
      $wpdb->insert($p.'ews_substitute_days',['employee_id'=>$e,'request_id'=>9001,'worked_date'=>$day(-20),'worked_minutes'=>358,'earned_at'=>current_time('mysql'),'expires_on'=>$day(40),'state'=>'free']);
      echo wp_json_encode(['e'=>$e,'k'=>$k,'d1'=>$day(1),'d2'=>$day(2),'type'=>(int)$wpdb->get_var("SELECT id FROM {$p}ews_leave_types WHERE system_key='substitute_day'")]);`));
    browser = await chromium.launch();
    const errs = [];
    const login = async (user, o = {}) => {
      const c = await browser.newContext(Object.assign({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block', deviceScaleFactor: SHOTS ? 2 : 1 }, o.ctx || {}));
      if (o.ar) await c.addCookies([{ name: 'dowar', value: '1', url: B }]);
      await c.request.get(B + '/wp-login.php');
      await c.request.post(B + '/wp-login.php', { form: { log: user, pwd: user === 'admin' ? 'admin' : user + 'pass', testcookie: '1' } });
      return c;
    };
    const open = async (c, url) => {
      const p = await c.newPage();
      p.on('pageerror', e => errs.push(e.message));
      await p.goto(B + url);
      await p.addStyleTag({ content: '#ews-pwa-splash,.ews-location-gate{display:none!important}' }).catch(() => {});
      return p;
    };
    const wide = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    const shot = async (p, n, full) => { if (SHOTS) await p.screenshot({ path: path.join(SHOTS, 'dow-' + n + '.png'), fullPage: !!full }); };
    const sheet = async (p, id) => { await p.evaluate(i => { const b = document.querySelector('[data-wfo-sheet="' + i + '"]'); if (b) b.click(); else document.getElementById(i).showModal(); }, id); await p.waitForTimeout(400); };

    // The employee asks.
    const me = await login('emp1'), boss = await login('dowboss');
    let p = await open(me, '/app/?ews_view=requests');
    await sheet(p, 'wfo-new-dayoff');
    const f = p.locator('#wfo-new-dayoff'), total = () => f.locator('[data-dow-total]').innerText();
    check('the days off are buttons, the first is chosen and the date field waits behind "Another day"', await f.locator('.wfo-dow-day[data-date]').count() >= 2 && await f.locator('.wfo-dow-day[aria-pressed=true]').getAttribute('data-date') === W.d1 && await f.locator('[data-dow-date]').isHidden());
    const until = await f.locator('[data-dow-last]').innerText();
    await f.locator(`.wfo-dow-day[data-date="${W.d2}"]`).click();
    check('another button: the date, and the last day of the substitute day, follow it', await f.locator('[data-dow-date]').inputValue() === W.d2 && await f.locator('[data-dow-last]').innerText() !== until, until);
    await f.locator('[data-dow-other]').click();
    check('"Another day" opens the date field', await f.locator('[data-dow-date]').isVisible());
    await f.locator(`.wfo-dow-day[data-date="${W.d1}"]`).click();
    await f.locator('[data-dow-from]').fill('09:00'); await f.locator('[data-dow-to]').fill('15:30');
    check('the length of the hours', /6.*30/.test(await total()), await total());
    await f.locator('[data-dow-to]').fill('12:00');
    check('fewer than the minimum: said at once', await f.locator('[data-dow-total].is-bad').count() === 1 && /4/.test(await total()), await total());
    await f.locator('[data-dow-to]').fill('08:00');
    check('the end before the start: said at once', await f.locator('[data-dow-total].is-bad').count() === 1, await total());
    await f.locator('[data-dow-to]').fill('15:00');
    await f.locator('textarea[name=reason]').fill('Stock count');
    check('the sheet fits the phone', await wide(p) <= 0, await wide(p));
    await shot(p, '1-ask');
    await Promise.all([p.waitForNavigation(), f.locator('button[type=submit]').click()]);
    check('sent: it waits in My requests', await p.locator('[data-req^="dayoff-"]').count() === 1, p.url());

    // The manager decides, and asks.
    p = await open(boss, '/app/?ews_view=approvals');
    await shot(p, '2-approvals', true);
    const card = p.locator('form:has(input[name=action][value=ews_day_off_decide])').first();
    await Promise.all([p.waitForNavigation(), card.locator('button[value=approve]').first().click()]);
    check('approved from the card', php(`echo $wpdb->get_var("SELECT status FROM {$p}ews_day_off_requests ORDER BY id LIMIT 1");`) === 'approved', p.url());
    await sheet(p, 'wfo-dow-ask');
    const g = p.locator('#wfo-dow-ask'), send = g.locator('[data-dow-send]');
    await g.locator('.wfo-dow-person').first().waitFor({ timeout: 8000 });
    check('the people of the first day: the one approved already cannot be chosen, and Send waits', await g.locator('.wfo-dow-person.is-off input:disabled').count() === 1 && await send.isDisabled(), await g.locator('[data-dow-people]').innerText());
    await g.locator(`.wfo-dow-day[data-date="${W.d2}"]`).click();
    await g.locator('.wfo-dow-person:not(.is-off) input').first().waitFor({ timeout: 8000 });
    await g.locator('.wfo-dow-person:not(.is-off) input').first().check();
    check('the other day: they can, and Send says how many', await send.isEnabled() && /1/.test(await g.locator('[data-dow-send-t]').innerText()));
    await g.locator('[data-dow-from]').fill('09:00'); await g.locator('[data-dow-to]').fill('15:00');
    await g.locator('textarea[name=reason]').fill('Delivery');
    await shot(p, '3-ask-team');
    check('the sheet fits the phone', await wide(p) <= 0, await wide(p));
    await Promise.all([p.waitForNavigation(), send.click()]);
    check('asked', php(`echo $wpdb->get_var("SELECT status FROM {$p}ews_day_off_requests ORDER BY id DESC LIMIT 1");`) === 'asked', p.url());

    // The employee answers, calls one off, and takes a substitute day.
    p = await open(me, '/app/?ews_view=approvals');
    await shot(p, '4-answer', true);
    await Promise.all([p.waitForNavigation(), p.locator('form:has(input[value=ews_day_off_answer]) button[value=agree]').first().click()]);
    check('agreed: approved at once, the manager asked for it', php(`echo $wpdb->get_var("SELECT status FROM {$p}ews_day_off_requests ORDER BY id DESC LIMIT 1");`) === 'approved');
    p = await open(me, '/app/?ews_view=requests');
    const off = p.locator('form:has(input[value=ews_day_off_cancel])').first();
    await p.evaluate(() => { const d = document.querySelector('input[value=ews_day_off_cancel]').closest('details'); if (d) d.open = true; });
    await shot(p, '5-my-requests', true);
    await Promise.all([p.waitForNavigation(), off.locator('button[type=submit]').click()]);
    check('"I can\'t come" calls one off', php(`echo $wpdb->get_var("SELECT COUNT(*) FROM {$p}ews_day_off_requests WHERE status='cancelled'");`) === '1');
    await p.locator('[data-dow-take]').first().click();
    await p.waitForTimeout(500);
    check('"Take a substitute day" opens the leave form on that type', await p.evaluate(() => { const d = document.getElementById('wfo-new-leave'); return d && d.open ? d.querySelector('select[name=leave_type_id]').value : ''; }) === String(W.type));
    await shot(p, '6-take');

    // Arabic, dark, a small phone.
    for (const [n, user, q] of [['7-requests-ar', 'emp1', 'requests'], ['8-approvals-ar', 'dowboss', 'approvals'], ['9-time-ar', 'emp1', 'time']]) {
      const c = await login(user, { ar: true, ctx: { viewport: { width: 320, height: 640 }, colorScheme: 'dark' } });
      p = await open(c, '/app/?ews_view=' + q);
      await p.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
      check('Arabic, dark, a small phone: ' + q, await wide(p) <= 0 && await p.evaluate(() => getComputedStyle(document.querySelector('main') || document.body).direction) === 'rtl', await wide(p));
      if (q === 'requests') {
        await sheet(p, 'wfo-new-dayoff');
        check('...the request sheet too', await p.evaluate(() => { const d = document.getElementById('wfo-new-dayoff'); return d.scrollWidth - d.clientWidth; }) <= 0 && /[\u0600-\u06ff]/.test(await p.locator('#wfo-new-dayoff').innerText()));
      }
      await shot(p, n, true);
    }

    // No JavaScript: the request can still be sent.
    const nc = await browser.newContext({ viewport: { width: 390, height: 844 }, javaScriptEnabled: false, storageState: await me.storageState() });
    p = await nc.newPage();
    await p.goto(B + '/app/?ews_view=requests');
    check('no JavaScript: the date field is there, and the buttons are not', await p.locator('#wfo-new-dayoff [data-dow-date]').count() === 1 && await p.locator('#wfo-new-dayoff [data-dow-days][hidden]').count() === 1);

    // wp-admin.
    const a = await login('admin', { ctx: { viewport: { width: 1280, height: 900 } } });
    p = await open(a, '/wp-admin/admin.php?page=ews31-leaves&tab=substitute');
    await p.locator('[data-sub-day] details summary').first().click();
    const x = p.locator('form:has(input[value=extend])').first();
    await x.locator('[name=until]').fill(php("echo gmdate('Y-m-d',strtotime(current_time('Y-m-d').' +70 day'));"));
    await x.locator('[name=reason]').fill('Busy season');
    await shot(p, '10-hr', true);
    await Promise.all([p.waitForNavigation(), x.locator('button').click()]);
    check('HR gives a day more time', php(`echo $wpdb->get_var("SELECT change_reason FROM {$p}ews_substitute_days WHERE request_id=9001");`) === 'Busy season' && await p.locator('.notice-success').count() >= 1, p.url());
    p = await open(a, '/wp-admin/admin.php?page=ews31-features#ews-day-off-work');
    await shot(p, '11-features');
    check('the card is in Feature Configuration', await p.locator('#ews-day-off-work').count() === 1);
    check('no script error anywhere', !errs.length, errs);
  } finally {
    php(`@unlink(WPMU_PLUGIN_DIR.'/ews-e2e-rtl-dow.php');${WIPE}foreach(unserialize(base64_decode('${was}')) as $k=>$v){if($v===null)delete_option($k);else update_option($k,$v);}`);
    if (browser) await browser.close();
  }
  console.log(`${ok} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})().catch(e => { console.error(e); process.exit(1); });
