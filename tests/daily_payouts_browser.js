/* Paying the daily workers and cancelling a payout (3.31.236, docs/tasks/daily-worker-payouts.md; assets/js/daily-workers.js, admin-daily-workers.js), in
   Chromium on a phone and in wp-admin: the box that opens the button, the cancel sheet and its sentence, the photo sheet, the maximum under a new worker's rate,
   "Save it anyway", Arabic, dark, and the width of a small phone.
   Usage: WP_CLI="wp --path=..." S=<state dir> node tests/daily_payouts_browser.js   (http://127.0.0.1:8080, admin / admin; wipes daily workers data)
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
const PNG = { name: 's.png', mimeType: 'image/png', buffer: Buffer.from('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR4nGNgYGD4DwABBAEAX+XDSwAAAABJRU5ErkJggg==', 'base64') };

(async () => {
  run(['eval-file', path.join(__dirname, 'e2e_setup.php')]);
  const was = php("echo base64_encode(serialize([get_option('ews_feature_daily_workers',null),get_option('ews_dw_settings',null),get_option('ews_feature_dark_mode',null)]));");
  let browser;
  try {
    const W = JSON.parse(php(`$d=WPMU_PLUGIN_DIR;if(!is_dir($d))wp_mkdir_p($d);file_put_contents($d.'/ews-e2e-rtl-dw.php','<?php foreach(["locale","pre_determine_locale"] as $f)add_filter($f,function($l){return isset($_COOKIE["dwar"])?"ar":$l;});add_action("init",function(){if(isset($_COOKIE["dwar"])){global $wp_locale;if($wp_locale)$wp_locale->text_direction="rtl";}});');
      update_option('ews_feature_daily_workers',1,false);update_option('ews_feature_dark_mode',1);
      $o=new EWS_Manager_V31_1();$m=new ReflectionMethod($o,'ensure_dw_schema');$m->setAccessible(true);$m->invoke($o);
      foreach(['workers','sites','foremen','moves','days','sheets','advances','payouts','lines','changes'] as $t)$wpdb->query("DELETE FROM {$p}ews_dw_$t");
      update_option('ews_dw_settings',['mode'=>'foreman','period'=>'weekly','week_start'=>6,'hourly_rate'=>50,'photo'=>0,'trades'=>['Helper','Carpenter'],'subcontractors'=>[],'self_decide'=>1,'max_rates'=>['Helper'=>350]],false);
      $wpdb->query("DELETE FROM {$p}ews_locations WHERE name='برج النيل'");$wpdb->insert($p.'ews_locations',['name'=>'برج النيل','latitude'=>30.03,'longitude'=>31.47,'radius'=>150,'active'=>1]);$s=(int)$wpdb->insert_id;
      $wpdb->insert($p.'ews_dw_sites',['location_id'=>$s,'active'=>1,'mode'=>'','period'=>'','created_at'=>'2020-01-01 00:00:00']);
      $now=current_time('Y-m-d');$start=date('Y-m-d',strtotime($now.' -'.(((int)date('w',strtotime($now))+1)%7+7).' day'));$w=[];
      foreach([['رمضان عوض',300],['عيد فتحي',400],['كريم سعد',320]] as [$n,$r]){$wpdb->insert($p.'ews_dw_workers',['name'=>$n,'trade'=>'Helper','daily_rate'=>$r,'status'=>'active','created_at'=>'2020-01-01 00:00:00','updated_at'=>'2020-01-01 00:00:00']);$w[]=[(int)$wpdb->insert_id,$r];$wpdb->insert($p.'ews_dw_moves',['worker_id'=>$w[count($w)-1][0],'location_id'=>$s,'from_date'=>$start,'created_at'=>'2020-01-01 00:00:00']);}
      foreach([0,1,2,4,5] as $i){$d=date('Y-m-d',strtotime("$start +$i day"));$wpdb->insert($p.'ews_dw_sheets',['location_id'=>$s,'work_date'=>$d,'by_user'=>1,'integrity_status'=>'ok','saved_at'=>$d.' 09:00:00']);$sh=(int)$wpdb->insert_id;
        foreach($w as $k=>[$id,$r])if(!($i===2 && $k===1))$wpdb->insert($p.'ews_dw_days',['worker_id'=>$id,'location_id'=>$s,'work_date'=>$d,'mark'=>'in','daily_rate'=>$r,'hourly_rate'=>50,'amount'=>$r,'source'=>'foreman','sheet_id'=>$sh,'created_at'=>$d.' 09:00:00','updated_at'=>$d.' 09:00:00']);}
      $wpdb->insert($p.'ews_dw_advances',['worker_id'=>$w[0][0],'location_id'=>$s,'amount'=>200,'given_on'=>$start,'created_at'=>$start.' 10:00:00']);
      echo wp_json_encode(['site'=>$s,'start'=>$start,'w'=>array_column($w,0)]);`));
    browser = await chromium.launch();
    const login = async (o = {}) => {
      const c = await browser.newContext(Object.assign({ viewport: { width: 390, height: 844 }, serviceWorkers: 'block', deviceScaleFactor: SHOTS ? 2 : 1 }, o.ctx || {}));
      if (o.ar) await c.addCookies([{ name: 'dwar', value: '1', url: B }]);
      await c.request.get(B + '/wp-login.php');
      await c.request.post(B + '/wp-login.php', { form: { log: 'admin', pwd: 'admin', testcookie: '1' } });
      return c;
    };
    const open = async (c, url) => {
      const p = await c.newPage(); p.errors = [];
      p.on('pageerror', e => p.errors.push(e.message));
      await p.goto(B + url);
      await p.addStyleTag({ content: '#ews-pwa-splash,.ews-location-gate{display:none!important}' });
      return p;
    };
    const wide = p => p.evaluate(() => document.documentElement.scrollWidth - document.documentElement.clientWidth);
    const shot = async (p, n, full) => { if (SHOTS) await p.screenshot({ path: path.join(SHOTS, n + '.png'), fullPage: !!full }); };
    const PAY = `/app/?ews_view=payout&site=${W.site}&start=${W.start}`;
    const c = await login(), ar = await login({ ar: true });

    let p = await open(c, PAY), go = p.locator('.wfo-dw-confirm');
    check('two things are missing, and the button waits for the box', await p.getAttribute('[data-dw-missing]', 'data-dw-missing') === '2' && await go.isDisabled());
    await p.check('[data-dw-sure]');
    check('the box opens it', await go.isEnabled());
    await p.uncheck('[data-dw-sure]');
    check('and closes it again', await go.isDisabled());
    let a = await open(ar, PAY);
    check('Arabic, right to left, nothing wider than the phone', await a.evaluate(() => getComputedStyle(document.querySelector('.wfo-dw')).direction) === 'rtl' && await wide(a) <= 0 && /ناقص/.test(await a.innerText('[data-dw-missing]')), await wide(a));
    await shot(a, '1-missing-ar', true);
    await p.check('[data-dw-sure]');
    await p.setInputFiles('.wfo-dw-confirm >> xpath=ancestor::form//input[@type="file"]', PNG);
    await Promise.all([p.waitForNavigation(), go.click()]);
    check('paid', /dw_paid|payout/.test(p.url()) && await p.locator('#wfo-dw-cancel').count() === 1, p.url());

    a = await open(ar, PAY);
    await shot(a, '2-paid-ar', true);
    await a.click('[data-wfo-sheet="wfo-dw-cancel"]');
    await a.waitForTimeout(400);
    const s = a.locator('#wfo-dw-cancel .wfo-sheet-submit'), say = () => a.innerText('[data-dw-say]');
    check('the cancel sheet: nothing chosen, no list, the button off', await s.isDisabled() && await a.locator('[data-dw-got]').isHidden() && (await say()).length > 5);
    await a.check('[name=handed][value=none]');
    const none = await say();
    await a.check('[name=handed][value=all]');
    const all = await say();
    check('nobody, and everybody with the sum', none !== all && /[4٤][,٬،.]?[5٥][0٠][0٠]/.test(all) && /[3٣]/.test(all) && await s.isEnabled(), all);
    await a.check('[name=handed][value=some]');
    check('some: the list opens, and somebody must be chosen', await a.locator('[data-dw-got]').isVisible() && await s.isDisabled());
    await a.check('[data-dw-got] label:nth-child(1) input');
    check('one of them: the sentence says how much', await s.isEnabled() && await say() !== all, await say());
    await a.fill('#wfo-dw-cancel-why', 'يوم ناقص اتنسى');
    await shot(a, '3-cancel-ar');
    check('the sheet fits the phone', await wide(a) <= 0);
    await Promise.all([a.waitForNavigation(), s.click()]);
    check('cancelled: the period is open again and the cancelled sheet is under it', await a.locator('.wfo-dw-void').count() === 1 && await a.locator('[data-dw-paid-form]').count() === 1, a.url());
    await a.waitForTimeout(700);
    await shot(a, '4-cancelled-ar', true);

    // A new worker on site: the maximum under the rate.
    p = await open(ar, `/app/?ews_view=sites&site=${W.site}`);
    const form = p.locator('form:has(input[name=action][value=ews_dw_worker_add])');
    await p.evaluate(() => { const d = document.querySelector('form input[value=ews_dw_worker_add]').closest('dialog'); if (d) d.showModal(); });
    await form.locator('select[name=trade]').selectOption('Helper');
    check('the most for the trade is under the rate', /350|٣٥٠/.test(await form.locator('[data-dw-max]').innerText()), await form.locator('[data-dw-max]').innerText());
    await form.locator('[name=daily_rate]').fill('360');
    check('above it: said, and Add is off', await form.locator('[data-dw-max].is-bad').count() === 1 && await form.locator('button[type=submit]').isDisabled());
    await shot(p, '5-max-ar');
    await form.locator('[name=daily_rate]').fill('350');
    check('the maximum itself is fine', await form.locator('button[type=submit]').isEnabled());
    await form.locator('select[name=trade]').selectOption('Carpenter');
    await form.locator('[name=daily_rate]').fill('900');
    check('a trade without a maximum has no limit', await form.locator('button[type=submit]').isEnabled() && await form.locator('[data-dw-max]').innerText() === '');

    // Dark, and a small phone.
    const d = await login({ ar: true, ctx: { viewport: { width: 320, height: 640 }, colorScheme: 'dark' } });
    p = await open(d, PAY);
    check('a small phone, dark: nothing wider', await wide(p) <= 0, await wide(p));
    await p.evaluate(() => document.documentElement.setAttribute('data-theme', 'dark'));
    check('the links of a cancelled sheet can be read on dark', await p.evaluate(() => { const l = getComputedStyle(document.querySelector('.wfo-dw-void a')).color.match(/\d+/g).map(Number); return l[0] + l[1] + l[2] > 300; }));
    await shot(p, '6-small-dark', true);

    // wp-admin.
    const w = await login({ ctx: { viewport: { width: 1280, height: 900 } } });
    const errs = [];
    p = await open(w, `/wp-admin/admin.php?page=ews31-daily-workers&edit=${W.w[1]}`);
    const box = p.locator('[data-dw-over]');
    check('someone already above the maximum is opened without the box', await box.isHidden());
    await p.fill('#dw-rate', '410');
    check('a new rate above it shows the box, which must be ticked', await box.isVisible() && /410/.test(await box.innerText()) && await box.locator('input').evaluate(e => e.required));
    await shot(p, '7-admin-edit');
    await p.fill('#dw-rate', '340');
    check('below it: the box goes', await box.isHidden() && !(await box.locator('input').evaluate(e => e.required)));
    errs.push(...p.errors);
    const wa = await login({ ar: true, ctx: { viewport: { width: 1280, height: 900 } } });
    for (const [n, q] of [['8-admin-list', ''], ['9-admin-settings', '&tab=settings'], ['10-admin-changes', '&tab=changes'], ['11-admin-worker', '&worker=' + W.w[0]]]) {
      p = await open(wa, '/wp-admin/admin.php?page=ews31-daily-workers' + q);
      await shot(p, n, true);
      errs.push(...p.errors);
    }
    check('no script error anywhere', !errs.length, errs);
  } finally {
    php(`@unlink(WPMU_PLUGIN_DIR.'/ews-e2e-rtl-dw.php');foreach(['workers','sites','foremen','moves','days','sheets','advances','payouts','lines','changes'] as $t)$wpdb->query("DELETE FROM {$p}ews_dw_$t");$wpdb->query("DELETE FROM {$p}ews_locations WHERE name='برج النيل'");
      foreach(array_combine(['ews_feature_daily_workers','ews_dw_settings','ews_feature_dark_mode'],unserialize(base64_decode('${was}'))) as $k=>$v){if($v===null)delete_option($k);else update_option($k,$v);}`);
    if (browser) await browser.close();
  }
  console.log(`${ok} passed, ${fail} failed`);
  process.exit(fail ? 1 : 0);
})().catch(e => { console.log('FAIL', e); process.exit(1); });
