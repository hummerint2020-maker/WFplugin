<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\DailyWorkers\NationalId;
use WorkforceOne\DailyWorkers\PayPeriods;
use WorkforceOne\DailyWorkers\PayRules;
use WorkforceOne\DailyWorkers\PayoutPdf;
use WorkforceOne\DailyWorkers\PayoutService;
use WorkforceOne\DailyWorkers\RateRules;
use WorkforceOne\DailyWorkers\SiteRules;
use WorkforceOne\Settings\DailyWorkerSettings;
use WorkforceOne\Support\Download;

/**
 * Daily workers (3.31.76, Feature Configuration → Daily Workers).
 *
 * Day labourers with no email and often no smartphone, at project sites, paid daily or weekly in
 * cash. They live in their own tables (ews_dw_*), not in ews_employees: none of the staff screens,
 * pick lists, Sign In rules, Payroll or staff reports can ever list them, and nothing built for staff
 * had to change. A site is a work location (ews_locations) flagged as a project site (ews_dw_sites).
 *
 * - Foremen (permission "Foreman (daily workers)", assigned to sites) record the day sheet of each of
 *   their sites from inside the site (LocationAssessment rules) with a group photo from the camera;
 *   a saved day is locked, and a later change is a request with a reason that a manager approves
 *   (the original values stay in ews_dw_changes).
 * - Workers can sign in themselves (mobile + PIN, no WordPress account) where the company or the
 *   site allows it (DailyWorkerSettings::MODES).
 * - Pay: src/DailyWorkers/PayRules.php; paying a period and cancelling it: src/DailyWorkers/PayoutService.php
 *   (3.31.236); the sheet PDF: src/DailyWorkers/PayoutPdf.php. A paid period is locked until its payout is
 *   cancelled. What a payout or an advance was worth never goes to the Audit Log; workers' rates do.
 * - Every save of a day, an advance, a payout or a deletion holds the lock dw_money and is kept whole or not at
 *   all (dw_money_save()). The phone's position and the photo are looked at before it.
 * - National IDs: src/DailyWorkers/NationalId.php — sealed with a key derived from the wp-config
 *   salts (never stored), searched by a keyed hash, shown masked; the full number only with "View
 *   national IDs", and every reveal or export is audited.
 *
 * Behaviour: tests/e2e_daily_workers.py.
 */
trait EWS_Daily_Workers_Trait {

    /** @var array<int,object|null> dw_site() by location id */
    private $dw_site_cache=[];
    /** @var object|null the connection that what is asked began with: dw_told() */
    private $dw_on=null;

    private function dw_enabled(){ return (bool)$this->option('ews_feature_daily_workers'); }

    private function dw_settings(){ return DailyWorkerSettings::config(get_option('ews_dw_settings',[])); }

    /** A daily workers table: workers, sites, foremen, moves, days, sheets, advances, payouts, lines, changes. */
    private function dw_t($name){ global $wpdb; return $wpdb->prefix.'ews_dw_'.$name; }

    /** A 32-byte key for one purpose, derived from the wp-config salts (never stored). */
    private function dw_key($purpose){
        $salt=defined('AUTH_SALT') && AUTH_SALT ? AUTH_SALT : wp_salt('auth');
        return hash('sha256',$salt.'|workforce-one|daily-workers-'.$purpose.'-v1',true);
    }

    private function ensure_dw_schema(){
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        $c=$wpdb->get_charset_collate();
        dbDelta("CREATE TABLE {$this->dw_t('workers')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            name VARCHAR(190) NOT NULL,
            mobile VARCHAR(40) NULL,
            mobile_norm VARCHAR(20) NULL,
            trade VARCHAR(60) NULL,
            daily_rate DECIMAL(10,2) NOT NULL DEFAULT 0,
            hourly_rate DECIMAL(10,2) NULL,
            subcontractor VARCHAR(60) NULL,
            notes TEXT NULL,
            rating TINYINT UNSIGNED NOT NULL DEFAULT 0,
            status VARCHAR(12) NOT NULL DEFAULT 'active',
            nid_kind VARCHAR(8) NULL,
            nid_enc TEXT NULL,
            nid_hash CHAR(64) NULL,
            nid_first VARCHAR(4) NULL,
            nid_last VARCHAR(4) NULL,
            nid_length TINYINT UNSIGNED NULL,
            birth_date DATE NULL,
            governorate CHAR(2) NULL,
            photo_key VARCHAR(64) NULL,
            pin_hash VARCHAR(255) NULL,
            created_by BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY nid_hash (nid_hash),
            KEY mobile_norm (mobile_norm),
            KEY status (status)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('sites')} (
            location_id BIGINT UNSIGNED NOT NULL,
            project VARCHAR(190) NULL,
            start_date DATE NULL,
            end_date DATE NULL,
            mode VARCHAR(10) NOT NULL DEFAULT '',
            period VARCHAR(10) NOT NULL DEFAULT '',
            active TINYINT(1) NOT NULL DEFAULT 1,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (location_id)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('foremen')} (
            location_id BIGINT UNSIGNED NOT NULL,
            user_id BIGINT UNSIGNED NOT NULL,
            PRIMARY KEY  (location_id,user_id),
            KEY user_id (user_id)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('moves')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            worker_id BIGINT UNSIGNED NOT NULL,
            location_id BIGINT UNSIGNED NOT NULL,
            from_date DATE NOT NULL,
            by_user BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            KEY worker_date (worker_id,from_date),
            KEY location_id (location_id)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('days')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            worker_id BIGINT UNSIGNED NOT NULL,
            location_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            mark VARCHAR(6) NOT NULL,
            extra_hours DECIMAL(4,1) NOT NULL DEFAULT 0,
            daily_rate DECIMAL(10,2) NOT NULL DEFAULT 0,
            hourly_rate DECIMAL(10,2) NOT NULL DEFAULT 0,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            source VARCHAR(10) NOT NULL DEFAULT 'foreman',
            sheet_id BIGINT UNSIGNED NULL,
            payout_id BIGINT UNSIGNED NULL,
            latitude DECIMAL(10,7) NULL,
            longitude DECIMAL(10,7) NULL,
            by_user BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            updated_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY worker_date (worker_id,work_date),
            KEY site_date (location_id,work_date),
            KEY payout_id (payout_id)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('sheets')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            location_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            by_user BIGINT UNSIGNED NOT NULL,
            latitude DECIMAL(10,7) NULL,
            longitude DECIMAL(10,7) NULL,
            accuracy DECIMAL(10,2) NULL,
            distance_meters DECIMAL(12,2) NULL,
            integrity_status VARCHAR(30) NULL,
            photo_key VARCHAR(64) NULL,
            saved_at DATETIME NOT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY site_date (location_id,work_date)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('advances')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            worker_id BIGINT UNSIGNED NOT NULL,
            location_id BIGINT UNSIGNED NOT NULL,
            amount DECIMAL(10,2) NOT NULL,
            given_on DATE NOT NULL,
            note VARCHAR(190) NULL,
            by_user BIGINT UNSIGNED NULL,
            created_at DATETIME NOT NULL,
            from_payout BIGINT UNSIGNED NULL,
            PRIMARY KEY  (id),
            KEY worker_id (worker_id),
            KEY location_id (location_id)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('payouts')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            location_id BIGINT UNSIGNED NOT NULL,
            period_start DATE NOT NULL,
            period_end DATE NOT NULL,
            amount DECIMAL(12,2) NOT NULL DEFAULT 0,
            advance DECIMAL(12,2) NOT NULL DEFAULT 0,
            net DECIMAL(12,2) NOT NULL DEFAULT 0,
            photo_key VARCHAR(64) NULL,
            paid_by BIGINT UNSIGNED NOT NULL,
            paid_at DATETIME NOT NULL,
            cancel_slot BIGINT UNSIGNED NOT NULL DEFAULT 0,
            cancelled_by BIGINT UNSIGNED NULL,
            cancelled_at DATETIME NULL,
            cancel_reason TEXT NULL,
            photos_before TEXT NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY site_period_live (location_id,period_start,cancel_slot)
        ) $c;");
        $this->dw_payout_key_upgrade();
        dbDelta("CREATE TABLE {$this->dw_t('lines')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            payout_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NOT NULL,
            days DECIMAL(5,1) NOT NULL DEFAULT 0,
            extra_hours DECIMAL(6,1) NOT NULL DEFAULT 0,
            amount DECIMAL(10,2) NOT NULL DEFAULT 0,
            advance DECIMAL(10,2) NOT NULL DEFAULT 0,
            net DECIMAL(10,2) NOT NULL DEFAULT 0,
            rate DECIMAL(10,2) NULL,
            PRIMARY KEY  (id),
            KEY payout_id (payout_id),
            KEY worker_id (worker_id)
        ) $c;");
        dbDelta("CREATE TABLE {$this->dw_t('changes')} (
            id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
            day_id BIGINT UNSIGNED NOT NULL,
            worker_id BIGINT UNSIGNED NOT NULL,
            location_id BIGINT UNSIGNED NOT NULL,
            work_date DATE NOT NULL,
            old_mark VARCHAR(6) NOT NULL,
            old_extra DECIMAL(4,1) NOT NULL DEFAULT 0,
            new_mark VARCHAR(6) NOT NULL,
            new_extra DECIMAL(4,1) NOT NULL DEFAULT 0,
            reason TEXT NULL,
            status VARCHAR(10) NOT NULL DEFAULT 'pending',
            requested_by BIGINT UNSIGNED NOT NULL,
            requested_at DATETIME NOT NULL,
            decided_by BIGINT UNSIGNED NULL,
            decided_at DATETIME NULL,
            note TEXT NULL,
            PRIMARY KEY  (id),
            KEY status (status),
            KEY day_id (day_id)
        ) $c;");
    }

    /**
     * 3.31.236: a period can be paid again after its payout was cancelled, so the key that allowed one payout for it goes, once the new one is in place (dbDelta never drops
     * a key). Not on SQLite, whose keys cannot be swapped: a cancelled period cannot be paid again there.
     */
    private function dw_payout_key_upgrade(){
        global $wpdb;
        if(defined('DB_ENGINE') && DB_ENGINE==='sqlite')return;
        $keys=(array)$wpdb->get_col($wpdb->prepare("SHOW INDEX FROM %i",$this->dw_t('payouts')),2);
        if(in_array('site_period_live',$keys,true) && in_array('site_period',$keys,true))$wpdb->query($wpdb->prepare("ALTER TABLE %i DROP INDEX site_period",$this->dw_t('payouts')));
    }

    private function ensure_dw_schema_once(){
        static $done=false;
        if($done)return;
        $done=true;
        global $wpdb;
        if($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s",$this->dw_t('changes')))!==$this->dw_t('changes'))$this->ensure_dw_schema();
    }

    /* ------------------------------------------------------------------ who may do what */

    private function dw_is_manager(){ return $this->can('ews_manage_daily_workers'); }

    private function dw_is_foreman(){ return $this->can('ews_dw_foreman'); }

    private function dw_is_cashier(){ return $this->can('ews_dw_cashier'); }

    /** Location ids of the current user's sites (managers: every active site). @return int[] */
    private function dw_my_site_ids(){
        global $wpdb;
        if($this->dw_is_manager())return array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT location_id FROM %i WHERE active=1",$this->dw_t('sites'))));
        if(!$this->dw_is_foreman() && !$this->dw_is_cashier())return [];
        return array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT f.location_id FROM %i f JOIN %i s ON s.location_id=f.location_id AND s.active=1 WHERE f.user_id=%d",$this->dw_t('foremen'),$this->dw_t('sites'),get_current_user_id())));
    }

    /** May the current user record this site's day sheet? Its foremen and the managers. */
    private function dw_can_record($location_id){
        if(!$this->dw_is_manager() && !$this->dw_is_foreman())return false;
        return in_array((int)$location_id,$this->dw_my_site_ids(),true);
    }

    /** May the current user pay this site? Its foremen, cashiers assigned to it, managers; cashiers without a site: every site. */
    private function dw_can_pay($location_id){
        if($this->dw_is_manager())return in_array((int)$location_id,$this->dw_my_site_ids(),true);
        if($this->dw_is_cashier()){
            global $wpdb;
            $assigned=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE user_id=%d",$this->dw_t('foremen'),get_current_user_id()));
            if(!$assigned)return (bool)$this->dw_site((int)$location_id);
        }
        return in_array((int)$location_id,$this->dw_my_site_ids(),true);
    }

    private function dw_can_view_ids(){ return current_user_can('ews_view_national_ids'); }

    /* ------------------------------------------------------------------ lookups */

    /** A project site with its location (name, coordinates, radius) and its own mode / period. */
    private function dw_site($location_id){
        global $wpdb;
        $id=(int)$location_id;
        if(!array_key_exists($id,$this->dw_site_cache)){
            $s=$wpdb->get_row($wpdb->prepare("SELECT s.*,l.name,l.latitude,l.longitude,l.radius FROM %i s JOIN %i l ON l.id=s.location_id AND l.active=1 WHERE s.location_id=%d AND s.active=1",$this->dw_t('sites'),$this->locations,$id));
            if($s){
                $r=DailyWorkerSettings::forSite($this->dw_settings(),(string)$s->mode,(string)$s->period);
                $s->eff_mode=$r['mode'];$s->eff_period=$r['period'];
            }
            if(!$s && $wpdb->last_error!=='')return null;   // not read: not remembered as "no such site"
            $this->dw_site_cache[$id]=$s?:null;
        }
        return $this->dw_site_cache[$id];
    }

    /** What PayoutService needs to know of a site (3.31.236). @param object $site dw_site() @return array<string,mixed> */
    private function dw_pay_site($site){
        $s=$this->dw_settings();
        return ['id'=>(int)$site->location_id,'name'=>(string)$site->name,'mode'=>(string)$site->eff_mode,'period'=>(string)$site->eff_period,'week_start'=>(int)$s['week_start'],
            'start'=>$site->start_date?(string)$site->start_date:null,'end'=>$site->end_date?(string)$site->end_date:null,'rest'=>$s['rest_days']];
    }

    /**
     * A save of the daily workers under their money lock (3.31.236): all of it, or nothing, also when the connection is lost on the way.
     * @param callable $check what is there now: '' or why it cannot be saved. Nothing it could not read counts as "not there"
     * @param callable $write gets the WholeSave; true, or why not
     * @param callable|null $kept WholeSave::run()
     * @return string '' or an error code
     */
    private function dw_money_save(callable $check,callable $write,?callable $kept=null){
        $save=$this->services()->wholeSave();$on=$this->dw_on?:$save->connection();   // before the lock: when the answer about it is lost, the lock is not held
        return $this->ews_with_lock('dw_money',function()use($check,$write,$kept,$save,$on){
            $reads=$this->services()->completeDailyRead();
            $e=$reads->run($check);
            if($reads->failed())return 'save';
            if($e!=='')return $this->save_answer($on,$e);
            $r=$save->run(function()use($write,$save){return $write($save);},$kept,$on);
            return $r===true?'':(is_string($r)?$r:'save');
        },'busy');
    }

    /**
     * Something a person asked for, from its first read on (3.31.236): a setting or a right that could not be read looks like "switched off" or "not yours", and an hourly rate
     * like the one the plugin comes with. When the connection was lost on the way nothing is saved, and the answer is that.
     * @return mixed what $do() answers: a code, or an array with its error
     */
    private function dw_told(callable $do){
        if($this->dw_on)return $do();
        $this->dw_on=$on=$this->services()->wholeSave()->connection();
        try{$r=$do();}finally{$this->dw_on=null;}
        $e=is_array($r)?(string)($r['error']??''):(string)$r;
        if(in_array($e,['','approved','rejected','busy','unread'],true))return $r;
        $now=$this->save_answer($on,$e);
        return $now===$e?$r:(is_array($r)?['error'=>$now]:$now);
    }

    /** The photo of a save that was refused; kept when nobody knows whether it was saved after all. */
    private function dw_drop_photo($key,$error){
        if($error!=='busy' && $this->services()->wholeSave()->uncertain())return;
        $this->dw_delete_file($key);
    }

    /** @return array<int,object> active project sites by location id */
    private function dw_sites(){
        global $wpdb;
        $out=[];
        foreach((array)$wpdb->get_results($wpdb->prepare("SELECT s.location_id FROM %i s JOIN %i l ON l.id=s.location_id AND l.active=1 WHERE s.active=1 ORDER BY l.name",$this->dw_t('sites'),$this->locations)) as $r){
            $s=$this->dw_site((int)$r->location_id);
            if($s)$out[(int)$s->location_id]=$s;
        }
        return $out;
    }

    private function dw_worker($id){
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$this->dw_t('workers'),(int)$id));
    }

    /** SQL: the site a worker (column $col) is at on a date (the last move on or before it). */
    private function dw_site_sql($col,$date){
        global $wpdb;
        // phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are the plugin's own, built from $wpdb->prefix; column names and expressions come from fixed lists in the code
        return $wpdb->prepare("(SELECT m.location_id FROM {$this->dw_t('moves')} m WHERE m.worker_id={$col} AND m.from_date<=%s ORDER BY m.from_date DESC,m.id DESC LIMIT 1)",$date);
        // phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    private function dw_worker_site($worker_id,$date){
        global $wpdb;
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- dw_site_sql() returns a prepare()d subquery on a fixed column
        return (int)$wpdb->get_var("SELECT ".$this->dw_site_sql((int)$worker_id,$date));
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
    }

    /**
     * The workers of a site on a date: active workers whose site that day is this one, plus anyone
     * already recorded there that day. Each with ->day (the day row or null).
     * @return array<int,object>
     */
    private function dw_site_workers($location_id,$date){
        global $wpdb;
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are the plugin's own, built from $wpdb->prefix; dw_site_sql() returns a prepare()d subquery on a fixed column
        $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT w.* FROM {$this->dw_t('workers')} w WHERE (w.status='active' AND ".$this->dw_site_sql('w.id',$date)."=%d) OR w.id IN (SELECT d.worker_id FROM {$this->dw_t('days')} d WHERE d.location_id=%d AND d.work_date=%s) ORDER BY w.name ASC",(int)$location_id,(int)$location_id,$date));
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        $days=[];
        foreach((array)$wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE work_date=%s AND worker_id IN (SELECT id FROM %i)",$this->dw_t('days'),$date,$this->dw_t('workers'))) as $d)$days[(int)$d->worker_id]=$d;
        $out=[];
        foreach($rows as $w){$w->day=$days[(int)$w->id]??null;$out[(int)$w->id]=$w;}
        return $out;
    }

    private function dw_sheet($location_id,$date){
        global $wpdb;
        return $wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE location_id=%d AND work_date=%s",$this->dw_t('sheets'),(int)$location_id,$date));
    }

    /** The payout that covers a date at a site (not a cancelled one), or null. */
    private function dw_paid_for($location_id,$date){ return $this->services()->dailyPayouts()->paidFor((int)$location_id,(string)$date); }

    /** Hourly rate for extra hours: the worker's own, else the company default. */
    private function dw_hourly($w){
        return ($w->hourly_rate!==null && (float)$w->hourly_rate>0)?(float)$w->hourly_rate:(float)$this->dw_settings()['hourly_rate'];
    }

    /** A trade's label: the built-in ones translated, the company's own as entered. */
    private function dw_trade_label($trade){
        $t=(string)$trade;
        $map=['Formwork carpenter'=>__('Formwork carpenter','workforce-one'),'Steel fixer'=>__('Steel fixer','workforce-one'),'Helper'=>__('Helper','workforce-one'),
            'Plasterer'=>__('Plasterer','workforce-one'),'Plumber'=>__('Plumber','workforce-one'),'Electrician'=>__('Electrician','workforce-one'),'Painter'=>__('Painter','workforce-one')];
        return $map[$t]??$t;
    }

    private function dw_money($v){
        $v=(float)$v;
        $n=number_format_i18n($v,abs($v-round($v))>0.001?2:0);
        /* translators: %s: amount */
        return sprintf(__('EGP %s','workforce-one'),$n);
    }

    private function dw_days_text($days){
        $d=(float)$days;
        $n=abs($d-round($d))>0.01?number_format_i18n($d,1):number_format_i18n($d);
        /* translators: %s: number of days, may be 4.5 */
        return sprintf(__('%s days','workforce-one'),$n);
    }

    private function dw_mark_label($mark){
        return ['in'=>__('Present','workforce-one'),'half'=>__('Half day','workforce-one'),'out'=>__('Absent','workforce-one')][$mark]??(string)$mark;
    }

    private function dw_mode_label($mode){
        return ['foreman'=>__('Foreman only records attendance','workforce-one'),'self'=>__('Workers sign in themselves (mobile + PIN, no email)','workforce-one'),'both'=>__('Both','workforce-one')][$mode]??'';
    }

    private function dw_period_label($p){ return $p==='daily'?__('Daily','workforce-one'):__('Weekly','workforce-one'); }

    private function dw_initials($name){
        $out='';
        foreach(array_slice(preg_split('/\s+/u',trim((string)$name))?:[],0,2) as $p)$out.=mb_substr($p,0,1);
        return $out;
    }

    /** The masked national ID, or '' when none. */
    private function dw_nid_masked($w){
        if(!$w || !$w->nid_hash)return '';
        $m=NationalId::mask((string)$w->nid_first,(string)$w->nid_last,(int)$w->nid_length);
        return $w->nid_kind==='other'?__('Other ID','workforce-one').' '.$m:$m;
    }

    /** The full national ID: only with "View national IDs"; every reveal is in the Audit Log. */
    private function dw_nid_reveal($w,$where){
        if(!$w || !$w->nid_enc || !$this->dw_can_view_ids())return '';
        $plain=NationalId::open((string)$w->nid_enc,$this->dw_key('nid-seal'));
        if($plain===null)return '';
        $this->audit('dw_national_id_view','daily_worker',(int)$w->id,'National ID shown: '.$w->name.' ('.$where.')');
        return $plain;
    }

    /* ------------------------------------------------------------------ files (photos) */

    /** Private folder of the photos (trait-private-files.php). */
    private function dw_file_dir(){
        return $this->private_files_dir('workforce-one-daily-workers');
    }

    /** @param mixed $f an entry of $_FILES @return array{0:?string,1:string} [key, error: '' | photo | photo_file | photo_size] */
    private function dw_save_photo($f){
        if(!is_array($f) || (int)($f['error']??UPLOAD_ERR_NO_FILE)===UPLOAD_ERR_NO_FILE)return [null,'photo'];
        if((int)$f['error']!==UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name']))return [null,'photo_file'];
        if((int)$f['size']>10*1048576)return [null,'photo_size'];
        $mimes=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];
        $check=wp_check_filetype_and_ext((string)$f['tmp_name'],sanitize_file_name(wp_basename((string)$f['name'])),$mimes);
        if(empty($check['ext']) || !isset($mimes[strtolower((string)$check['ext'])]))return [null,'photo_file'];
        $key=wp_generate_password(32,false).'.'.strtolower((string)$check['ext']);
        if(!@move_uploaded_file((string)$f['tmp_name'],$this->dw_file_dir().'/'.$key))return [null,'photo_file']; // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,Generic.PHP.ForbiddenFunctions.Found
        $this->dw_shrink($this->dw_file_dir().'/'.$key,2000);
        return [$key,''];
    }

    /**
     * A phone photo is often 4–10 MB: kept at most $max px on its long side (still sharp enough to read
     * a signed sheet), turned upright from its EXIF orientation. Left as it is when the server has no
     * image library.
     */
    private function dw_shrink($path,$max,$dest=null){
        if(!function_exists('wp_get_image_editor'))require_once ABSPATH.'wp-admin/includes/image.php';
        $ed=wp_get_image_editor($path);
        if(is_wp_error($ed))return false;
        if(method_exists($ed,'maybe_exif_rotate'))$ed->maybe_exif_rotate();
        $size=$ed->get_size();
        if($dest===null && max((int)$size['width'],(int)$size['height'])<=$max)return true;
        $ed->resize($max,$max,false);
        $ed->set_quality(82);
        $r=$ed->save($dest??$path);
        if(is_wp_error($r))return false;
        // save() may pick another file name (e.g. when the type changes): keep the one asked for.
        $want=$dest??$path;
        if(!empty($r['path']) && $r['path']!==$want && is_file($r['path'])){@rename($r['path'],$want);} // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.rename_rename
        return is_file($want);
    }

    /** The small copy shown on the pages (made the first time it is asked for). */
    private function dw_thumb_path($key){
        $full=$this->private_files_path('workforce-one-daily-workers',$key);
        $thumb=dirname($full).'/'.preg_replace('/\.([a-z]{3,4})$/','_t.$1',$key);
        if(is_file($thumb))return $thumb;
        return $this->dw_shrink($full,360,$thumb)?$thumb:$full;
    }

    private function dw_delete_file($key){
        if($key && preg_match('/^[A-Za-z0-9]{32}\.[a-z]{3,4}$/',(string)$key)){
            $this->private_files_delete('workforce-one-daily-workers',(string)$key);
            $this->private_files_delete('workforce-one-daily-workers',(string)preg_replace('/\.([a-z]{3,4})$/','_t.$1',(string)$key));
        }
    }

    /** A photo: kind sheet (the day's group photo), payout (the signed sheet) or worker. */
    private function dw_file_url($kind,$id,$thumb=false,$old=0){
        $args=['action'=>'ews_dw_file','kind'=>$kind,'id'=>(int)$id];
        if($old)$args['old']=(int)$old;   // a payout's photo that was replaced: 1 = the first
        if($thumb)$args['size']='thumb';
        return wp_nonce_url(add_query_arg($args,admin_url('admin-post.php')),'ews_dw_file_'.$kind.'_'.(int)$id);
    }

    public function dw_file(){
        if(!is_user_logged_in())auth_redirect();
        $kind=sanitize_key($_GET['kind']??'');$id=absint($_GET['id']??0);
        check_admin_referer('ews_dw_file_'.$kind.'_'.$id);
        global $wpdb;$key='';$ok=false;
        if($kind==='sheet'){$r=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$this->dw_t('sheets'),$id));if($r){$key=(string)$r->photo_key;$ok=$this->dw_can_record((int)$r->location_id)||$this->dw_can_pay((int)$r->location_id);}}
        elseif($kind==='payout'){$r=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$this->dw_t('payouts'),$id));if($r){$old=absint($_GET['old']??0);$key=$old?(string)(PayoutService::photosBefore($r)[$old-1]['key']??''):(string)$r->photo_key;$ok=$this->dw_can_pay((int)$r->location_id);}}
        elseif($kind==='worker'){$r=$this->dw_worker($id);if($r){$key=(string)$r->photo_key;$ok=$this->dw_is_manager()||($this->dw_is_foreman()&&in_array($this->dw_worker_site($id,current_time('Y-m-d')),$this->dw_my_site_ids(),true));}}
        if(!$ok)wp_die(esc_html__('Access denied','workforce-one'),'',['response'=>403]);
        if(!preg_match('/^[A-Za-z0-9]{32}\.[a-z]{3,4}$/',$key))wp_die(esc_html__('File not found.','workforce-one'),'',['response'=>404]);
        $path=$this->private_files_path('workforce-one-daily-workers',$key);
        if(!is_readable($path))wp_die(esc_html__('File not found.','workforce-one'),'',['response'=>404]);
        if('thumb'===sanitize_key(wp_unslash($_GET['size']??'')))$path=$this->dw_thumb_path($key);
        $ext=strtolower((string)pathinfo($key,PATHINFO_EXTENSION));
        $all=['jpg'=>'image/jpeg','jpeg'=>'image/jpeg','png'=>'image/png','webp'=>'image/webp'];
        Download::image((string)file_get_contents($path),$all[$ext]??'application/octet-stream',$kind.'-'.$id.'.'.$ext); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents
    }

    /* ------------------------------------------------------------------ messages */

    /** @param int|float|string|null $ref what it is about (a maximum, a sheet's number); null = the one in the address, which the app and wp-admin put there */
    private function dw_error_message($code,$ref=null){
        if($ref===null)$ref=sanitize_text_field(wp_unslash((string)($_GET['dw_ref']??''))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        $most=is_numeric($ref) && (float)$ref>=0?$this->dw_money((float)$ref):'';
        $m=[
            'disabled'=>__('Daily workers are switched off.','workforce-one'),
            'access'=>__('You do not have access to this site.','workforce-one'),
            'site'=>__('This site has no map position. Ask the site manager to set it in Work Locations.','workforce-one'),
            'location'=>__('Your position could not be read. Turn on location (GPS) and try again.','workforce-one'),
            'suspicious'=>__('Your position does not look real (it moved too fast). Try again from the site.','workforce-one'),
            'outside'=>__('You are outside the site. The day sheet is saved from inside the site only.','workforce-one'),
            'photo'=>__('Take the group photo first. A photo is needed to confirm the day, from the camera, not the gallery.','workforce-one'),
            'photo_file'=>__('The photo could not be read. Take it again (JPG, PNG or WebP).','workforce-one'),
            'photo_size'=>__('The photo is larger than 10 MB.','workforce-one'),
            'locked'=>__('This day is already saved and locked. Ask for a change instead.','workforce-one'),
            'paid'=>__('This period is paid and locked.','workforce-one'),
            'mode_foreman'=>__('At this site the workers sign in themselves; the foreman does not record the day.','workforce-one'),
            'mode_self'=>__('At this site the foreman records the day; workers do not sign in themselves.','workforce-one'),
            'mark'=>__('Choose present, half day or absent for every worker.','workforce-one'),
            'extra'=>__('Extra hours are between 0 and 12, in half hours.','workforce-one'),
            'empty'=>__('There are no workers at this site today.','workforce-one'),
            'elsewhere'=>__('A worker in the list was already recorded at another site today.','workforce-one'),
            'name'=>__('Enter the worker\'s name.','workforce-one'),
            'rate'=>__('Enter a daily rate above zero.','workforce-one'),
            'hourly'=>__('The hourly rate cannot be negative.','workforce-one'),
            'mobile'=>__('The mobile number is not valid (8 to 15 digits).','workforce-one'),
            'mobile_taken'=>__('Another active worker has this mobile number.','workforce-one'),
            'nid_digits'=>__('The national ID is not valid: it must contain digits only.','workforce-one'),
            'nid_length'=>__('The national ID is not valid: it must be 14 digits.','workforce-one'),
            'nid_century'=>__('The national ID is not valid: the first digit must be 2 or 3.','workforce-one'),
            'nid_birth'=>__('The national ID is not valid: the birth date in it is not a real date.','workforce-one'),
            'nid_governorate'=>__('The national ID is not valid: the governorate code is unknown.','workforce-one'),
            'nid_other'=>__('Enter the ID number (4 to 30 letters or digits).','workforce-one'),
            'nid_taken'=>__('A worker with this national ID is already registered.','workforce-one'),
            'no_rehire'=>__('This national ID belongs to a worker marked "Do not rehire".','workforce-one'),
            'pin'=>__('The PIN must be 4 to 6 digits.','workforce-one'),
            'trade'=>__('Choose a trade from the list.','workforce-one'),
            'date'=>__('Choose today or a later day.','workforce-one'),
            'date_past'=>__('Choose today or an earlier day.','workforce-one'),
            'date_today'=>__('Today is recorded by the site (the foreman or the workers). Set it here after it is saved, or choose an earlier day.','workforce-one'),
            'same'=>__('The worker is already at that site.','workforce-one'),
            'amount'=>__('Enter an amount above zero.','workforce-one'),
            'nothing'=>__('There is nothing to pay in this period.','workforce-one'),
            'open'=>__('This period is not over yet. Pay it on its last day or later: paying locks the period, so the days still to come could not be recorded.','workforce-one'),
            'open_today'=>__('Save today\'s day sheet first: paying locks the period, today included.','workforce-one'),
            'busy'=>__('Another payout or change is being saved. Try again in a moment.','workforce-one'),
            'reason'=>__('Write the reason for the change.','workforce-one'),
            'no_change'=>__('Nothing was changed.','workforce-one'),
            'pending'=>__('A change for this day is already waiting.','workforce-one'),
            'note'=>__('Write why you reject the change.','workforce-one'),
            'done'=>__('This change was already decided.','workforce-one'),
            'has_paid'=>__('This worker has paid days, so the record stays for the accounts. Mark the worker "Do not rehire" instead.','workforce-one'),
            'worker'=>__('Worker not found.','workforce-one'),
            'login'=>__('The mobile number or PIN is incorrect.','workforce-one'),
            'too_many'=>__('Too many attempts. Try again in 15 minutes.','workforce-one'),
            'no_site'=>__('You are not assigned to a site today. Ask your foreman.','workforce-one'),
            'recorded'=>__('Your day is already recorded.','workforce-one'),
            'save'=>__('Could not save. Please try again.','workforce-one'),
            'confirm_needed'=>__('Some days or changes are missing from this payout. Check them, then send it again with a yes.','workforce-one'),
            'ask'=>__('Some days or changes are missing from this payout. Look at the list at the top of the page, tick the box under it, then lock the period.','workforce-one'),
            'changed'=>__('The figures or the missing days changed since you opened the page. Check them again, and if the sheet was already signed, print it again.','workforce-one'),
            'unread'=>__('The figures could not be read completely, so nothing was saved. Try again in a moment.','workforce-one'),
            'cancelled'=>__('This payout is already cancelled.','workforce-one'),
            'cancel_reason'=>__('Write why you cancel the payout.','workforce-one'),
            'handed'=>__('Choose who was given the money: everybody, nobody, or the names of those who were.','workforce-one'),
            'update'=>__('The plugin\'s database update is not finished, so nothing can be paid or cancelled yet. Tell the administrator.','workforce-one'),
            /* translators: %s: the number of another sheet, like DW-2027-014 */
            'overlap'=>sprintf(__('Sheet %s covers some of the same days. Cancel that one first.','workforce-one'),preg_match('/^DW-\d{4}-\d{3,}$/',(string)$ref)?(string)$ref:'—'),
            /* translators: %s: amount */
            'rate_max'=>$most!==''?sprintf(__('The most for this trade is %s a day. A higher rate is set by HR in wp-admin.','workforce-one'),$most):__('This is above the most for this trade. A higher rate is set by HR in wp-admin.','workforce-one'),
            /* translators: %s: amount */
            'rate_over'=>$most!==''?sprintf(__('The most for this trade is %s a day. Tick "Save it anyway" to save a higher rate.','workforce-one'),$most):__('This is above the most for this trade. Tick "Save it anyway" to save it.','workforce-one'),
            'rate_rule'=>__('A maximum is an amount above zero, or empty for no maximum.','workforce-one'),
            /* translators: %s: amount */
            'hourly_max'=>$most!==''?sprintf(__('The hourly rate cannot be above the company\'s (%s). A higher one is set by HR in wp-admin.','workforce-one'),$most):__('The hourly rate cannot be above the company\'s. A higher one is set by HR in wp-admin.','workforce-one'),
            'owed'=>__('This worker is owed for days not paid yet, or has an advance that was not taken back. Settle it first, or mark the worker "Do not rehire".','workforce-one'),
        ];
        return $m[$code]??__('Could not save. Please try again.','workforce-one');
    }

    /** Back to where the form was, with the outcome in the query. */
    private function dw_back($args,$view='sites'){
        $url=wp_get_referer();
        if(!$url||strpos($url,'admin-post.php')!==false)$url=add_query_arg('ews_view',$view,$this->app_home_url());
        $url=remove_query_arg(['dw_error','dw_saved','dw_done','dw_moved','dw_added','dw_paid','dw_adv','dw_change','dw_open','dw_ref','dw_cancel_done','dw_photo_saved'],$url);
        wp_safe_redirect(add_query_arg($args,$url));exit;
    }

    /** The popup after an app form (ux_notice_from_query). */
    private function dw_notice(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only
        if(isset($_GET['dw_error']))return $this->ux_modal(__('Not saved','workforce-one'),$this->dw_error_message(sanitize_key($_GET['dw_error'])),'error');
        if(isset($_GET['dw_saved'])){
            global $wpdb;
            $sheet=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$this->dw_t('sheets'),absint($_GET['dw_saved'])));
            if(!$sheet)return '';
            $c=$wpdb->get_row($wpdb->prepare("SELECT COUNT(*) n,SUM(mark='in') p,SUM(mark='half') h,SUM(mark='out') a,SUM(amount) t FROM %i WHERE location_id=%d AND work_date=%s",$this->dw_t('days'),(int)$sheet->location_id,$sheet->work_date));
            $site=$this->dw_site((int)$sheet->location_id);
            /* translators: 1: workers, 2: site, 3: present, 4: half day, 5: absent, 6: amount */
            $msg=sprintf(__('%1$d workers at %2$s: %3$d present, %4$d half day, %5$d absent. Cost of the day %6$s.','workforce-one'),(int)$c->n,$site?$site->name:'',(int)$c->p,(int)$c->h,(int)$c->a,$this->dw_money((float)$c->t));
            return $this->ux_modal(__('Day sheet saved','workforce-one'),$msg,'success');
        }
        if(isset($_GET['dw_added']))return $this->ux_modal(__('Worker added','workforce-one'),__('No email or account needed. The worker is in today\'s list for this site.','workforce-one'),'success');
        if(isset($_GET['dw_moved']))return $this->ux_modal(__('Worker moved','workforce-one'),__('Days at the old site stay in the worker\'s history and in that project\'s cost.','workforce-one'),'success');
        if(isset($_GET['dw_adv']))return $this->ux_modal(__('Advance recorded','workforce-one'),__('It comes off the worker\'s next payout.','workforce-one'),'success');
        foreach(['dw_paid'=>[__('Payout recorded','workforce-one'),__('The period is paid and locked. A new advance comes off the next payout.','workforce-one')],
            'dw_cancel_done'=>[__('Payout cancelled','workforce-one'),__('Its days are open again and the advances it took are owed again. Record what was missing, then pay the period.','workforce-one')],
            'dw_photo_saved'=>[__('Photo replaced','workforce-one'),__('The old photo is kept with the payout.','workforce-one')]] as $k=>[$title,$msg])if(isset($_GET[$k]))return $this->ux_modal($title,$msg,'success');
        if(isset($_GET['dw_change']))return $this->ux_modal(__('Change requested','workforce-one'),__('The day stays as saved until a manager approves the change.','workforce-one'),'success');
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        return '';
    }

    /* ------------------------------------------------------------------ workers */

    private function dw_norm_mobile($m){
        $m=NationalId::normalize((string)$m);
        $m=(string)preg_replace('/[^0-9+]/','',$m);
        if(strpos($m,'+20')===0)$m='0'.substr($m,3);
        elseif(strpos($m,'0020')===0)$m='0'.substr($m,4);
        return ltrim($m,'+');
    }

    /** The worker fields from a form or the API. @param array<string,mixed> $src */
    private function dw_input(array $src){
        $g=function($k)use($src){return trim(sanitize_text_field(wp_unslash((string)($src[$k]??''))));};
        return ['name'=>$g('name'),'mobile'=>$g('mobile'),'trade'=>$g('trade'),'daily_rate'=>$g('daily_rate'),'hourly_rate'=>$g('hourly_rate'),
            'subcontractor'=>$g('subcontractor'),'notes'=>trim(sanitize_textarea_field(wp_unslash((string)($src['notes']??'')))),'rating'=>$g('rating'),'status'=>sanitize_key((string)($src['status']??'')),
            'nid'=>$g('nid'),'nid_kind'=>sanitize_key((string)($src['nid_kind']??'eg')),'pin'=>$g('pin')];
    }

    /**
     * Creates or updates a worker, puts them at a site and writes their rate to the Audit Log: all of it, or nothing (3.31.236). National ID: '' keeps the saved one (on an update).
     * @param array<string,mixed> $in dw_input()
     * @param array{site?:int,add?:bool,sure?:bool} $how site: they are there from today; add: added at the site, so never above the trade's maximum; sure: a manager said yes to a rate above it
     * @return array{id?:int,error?:string,worker?:int,max?:float}
     */
    private function dw_save_worker(array $in,$id=0,$full=false,array $how=[]){
        global $wpdb;
        $save=$this->services()->wholeSave();$on=$this->dw_on?:$save->connection();
        $reads=$this->services()->completeDailyRead();
        $r=$reads->run(function()use($in,$id,$full,$how){return $this->dw_worker_row($in,(int)$id,(bool)$full,$how);});
        if($reads->failed())return ['error'=>'save'];
        if(isset($r['error'])){$r['error']=$this->save_answer($on,$r['error']);return $r;}
        $row=$r['row'];$old=$r['old'];$max=$r['max'];$site=(int)($how['site']??0);$today=current_time('Y-m-d');
        $e=$save->run(function()use($wpdb,$save,$row,$old,$max,$site,$today,$in,$how,&$id){
            if($old)$save->about('daily_worker',(int)$id);
            if($old?$wpdb->update($this->dw_t('workers'),$row,['id'=>(int)$id])===false:!$wpdb->insert($this->dw_t('workers'),$row))return 'save';
            if(!$old)$id=(int)$wpdb->insert_id;
            if($site && $this->dw_worker_site((int)$id,$today)!==$site && !$this->dw_move_to((int)$id,$site,$today))return 'save';
            $this->audit($old?'dw_worker_update':'dw_worker_add','daily_worker',(int)$id,!empty($how['add'])?$row['name'].' added at '.$this->dw_site($site)->name:$in['name'].($in['nid']!==''?' (national ID set)':'').($in['pin']!==''?' (PIN set)':''));
            $said=RateRules::audit((string)$row['name'],$old?self::dw_rates_of($old):null,self::dw_rates_of((object)$row),$max);
            if($said)$this->audit($said[0],'daily_worker',(int)$id,$said[1]);
            return true;
        },function()use($wpdb,&$id,$row){return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND updated_at=%s AND daily_rate=%f FOR UPDATE",$this->dw_t('workers'),(int)$id,$row['updated_at'],$row['daily_rate']));},$on);
        return $e===true?['id'=>(int)$id]:['error'=>'save'];
    }

    /** @param object $w a worker's row @return array{rate:float,hourly:?float,trade:string} */
    private static function dw_rates_of($w){ return ['rate'=>(float)$w->daily_rate,'hourly'=>$w->hourly_rate!==null?(float)$w->hourly_rate:null,'trade'=>(string)$w->trade]; }

    /** What dw_save_worker() writes, once it is right. @param array<string,mixed> $in @param array<string,mixed> $how @return array{row?:array<string,mixed>,old?:?object,max?:?float,error?:string,worker?:int} */
    private function dw_worker_row(array $in,$id,$full,array $how){
        global $wpdb;
        $s=$this->dw_settings();
        $old=$id?$this->dw_worker($id):null;
        if($id && !$old)return ['error'=>'worker'];
        if($in['name']==='')return ['error'=>'name'];
        if(!is_numeric($in['daily_rate']) || (float)$in['daily_rate']<=0)return ['error'=>'rate'];
        if($in['hourly_rate']!=='' && (!is_numeric($in['hourly_rate']) || (float)$in['hourly_rate']<0))return ['error'=>'hourly'];
        $mobile=$in['mobile']!==''?$this->dw_norm_mobile($in['mobile']):'';
        if($in['mobile']!=='' && !preg_match('/^[0-9]{8,15}$/',$mobile))return ['error'=>'mobile'];
        if($mobile!=='' && (int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE mobile_norm=%s AND status='active' AND id<>%d",$this->dw_t('workers'),$mobile,(int)$id)))return ['error'=>'mobile_taken'];
        if($in['trade']!=='' && !in_array($in['trade'],$s['trades'],true)){
            if(!$old || (string)$old->trade!==$in['trade'])return ['error'=>'trade'];
        }
        if($in['pin']!=='' && !preg_match('/^[0-9]{4,6}$/',NationalId::normalize($in['pin'])))return ['error'=>'pin'];
        $now=current_time('mysql');
        $row=['name'=>mb_substr($in['name'],0,190),'mobile'=>$in['mobile']!==''?mb_substr($in['mobile'],0,40):null,'mobile_norm'=>$mobile!==''?$mobile:null,
            'trade'=>$in['trade']!==''?$in['trade']:null,'daily_rate'=>round((float)$in['daily_rate'],2),
            'hourly_rate'=>$in['hourly_rate']!==''?round((float)$in['hourly_rate'],2):null,
            'subcontractor'=>$in['subcontractor']!==''?mb_substr($in['subcontractor'],0,60):null,'updated_at'=>$now];
        if($full){
            $row['notes']=$in['notes']!==''?mb_substr($in['notes'],0,2000):null;
            $row['rating']=max(0,min(5,(int)$in['rating']));
            $row['status']=$in['status']==='no_rehire'?'no_rehire':'active';
        }
        if($in['pin']!=='')$row['pin_hash']=wp_hash_password(NationalId::normalize($in['pin']));
        if($in['nid']!==''){
            $kind=$in['nid_kind']==='other'?'other':'eg';
            $v=NationalId::normalize($in['nid']);
            $birth=null;$gov=null;
            if($kind==='eg'){
                $chk=NationalId::checkEgyptian($v,current_time('Y-m-d'));
                if(!$chk['ok'])return ['error'=>'nid_'.$chk['error']];
                $birth=$chk['birth'];$gov=$chk['governorate'];
            }elseif(!preg_match('/^[A-Za-z0-9]{4,30}$/',$v))return ['error'=>'nid_other'];
            $hash=NationalId::hash($v,$this->dw_key('nid-hash'));
            $dup=$wpdb->get_row($wpdb->prepare("SELECT id,status FROM %i WHERE nid_hash=%s AND id<>%d LIMIT 1",$this->dw_t('workers'),$hash,(int)$id));
            if($dup)return ['error'=>$dup->status==='no_rehire'?'no_rehire':'nid_taken','worker'=>(int)$dup->id];
            $p=NationalId::maskParts($v);
            $row+=['nid_kind'=>$kind,'nid_enc'=>NationalId::seal($v,$this->dw_key('nid-seal')),'nid_hash'=>$hash,'nid_first'=>$p['first'],'nid_last'=>$p['last'],
                'nid_length'=>$p['length'],'birth_date'=>$birth,'governorate'=>$gov];
        }
        $max=RateRules::maximum($s,(string)$row['trade']);
        $e=RateRules::check($old?self::dw_rates_of($old):null,self::dw_rates_of((object)$row),$max,(float)$s['hourly_rate'],!empty($how['add']),!empty($how['sure']));
        if($e!=='')return ['error'=>$e,'max'=>$e==='hourly_max'?(float)$s['hourly_rate']:$max];
        if(!$old)$row+=['created_by'=>get_current_user_id(),'created_at'=>$now,'status'=>'active'];
        return ['row'=>$row,'old'=>$old,'max'=>$max];
    }

    /** A worker's code, shown instead of an account name. */
    private function dw_code($id){ return 'dw-'.(int)$id; }

    /** Puts a worker at a site from a date (the history stays). Inside a whole save: two statements. */
    private function dw_move_to($worker_id,$location_id,$from){
        global $wpdb;
        if($wpdb->query($wpdb->prepare("DELETE FROM %i WHERE worker_id=%d AND from_date=%s",$this->dw_t('moves'),(int)$worker_id,$from))===false)return false;
        return $wpdb->insert($this->dw_t('moves'),['worker_id'=>(int)$worker_id,'location_id'=>(int)$location_id,'from_date'=>$from,'by_user'=>get_current_user_id(),'created_at'=>current_time('mysql')])===1;
    }

    /** Quick-add on site (foreman): the worker is at this site from today. @return array{id?:int,error?:string,worker?:int,max?:float} */
    private function dw_quick_add($location_id,array $in){ return $this->dw_told(function()use($location_id,$in){return $this->dw_quick_add_now($location_id,$in);}); }
    private function dw_quick_add_now($location_id,array $in){
        if(!$this->dw_enabled())return ['error'=>'disabled'];
        $this->ensure_dw_schema_once();
        if(!$this->dw_site($location_id) || !$this->dw_can_record($location_id))return ['error'=>'access'];
        return $this->dw_save_worker($in,0,false,['site'=>(int)$location_id,'add'=>true]);
    }

    /* ------------------------------------------------------------------ the day sheet */

    /** Position fields from a form or the API. @param array<string,mixed> $src */
    private function dw_position(array $src){
        $f=function($k)use($src){$v=$src[$k]??'';return is_numeric($v)?(float)$v:null;};
        $ts=$src['location_timestamp']??'';
        return ['lat'=>$f('latitude'),'lng'=>$f('longitude'),'accuracy'=>$f('accuracy'),'ts'=>is_numeric($ts)?(int)$ts:null];
    }

    /** The last position the current user's sheets (or the worker's own sign-ins) had, for the movement check. */
    private function dw_previous_position($by_user,$worker_id=0){
        global $wpdb;
        $r=$worker_id
            ?$wpdb->get_row($wpdb->prepare("SELECT latitude,longitude,created_at at FROM %i WHERE worker_id=%d AND source='self' AND latitude IS NOT NULL ORDER BY id DESC LIMIT 1",$this->dw_t('days'),(int)$worker_id))
            :$wpdb->get_row($wpdb->prepare("SELECT latitude,longitude,saved_at at FROM %i WHERE by_user=%d AND latitude IS NOT NULL ORDER BY id DESC LIMIT 1",$this->dw_t('sheets'),(int)$by_user));
        if(!$r)return null;
        // Saved in site time; the movement check compares Unix milliseconds.
        $ts=strtotime(get_gmt_from_date((string)$r->at).' UTC');
        return $ts?['latitude'=>$r->latitude,'longitude'=>$r->longitude,'location_timestamp'=>$ts*1000]:null;
    }

    /**
     * Saves and locks today's sheet of a site.
     * @param array<int,string> $marks worker id => in | half | out
     * @param array<int,mixed>  $extra worker id => hours
     * @param array{lat:?float,lng:?float,accuracy:?float,ts:?int} $pos
     * @param mixed $photo an entry of $_FILES
     * @return array{id?:int,error?:string}
     */
    private function dw_save_sheet($location_id,array $marks,array $extra,array $pos,$photo){ return $this->dw_told(function()use($location_id,$marks,$extra,$pos,$photo){return $this->dw_save_sheet_now($location_id,$marks,$extra,$pos,$photo);}); }
    private function dw_save_sheet_now($location_id,array $marks,array $extra,array $pos,$photo){
        if(!$this->dw_enabled())return ['error'=>'disabled'];
        $this->ensure_dw_schema_once();
        $site=$this->dw_site($location_id);
        if(!$site || !$this->dw_can_record($location_id))return ['error'=>'access'];
        if(!SiteRules::allows($site->eff_mode,'foreman'))return ['error'=>'mode_foreman'];
        global $wpdb;
        $date=current_time('Y-m-d');$workers=$plan=[];
        $check=function()use($location_id,$date,$marks,$extra,&$workers,&$plan){
            $plan=[];
            if($this->dw_sheet($location_id,$date))return 'locked';
            if($this->dw_paid_for($location_id,$date))return 'paid';
            $workers=$this->dw_site_workers($location_id,$date);
            foreach($workers as $wid=>$w){
                // Recorded at another site today (moved there, or signed in there): not this sheet's.
                if($w->day && (int)$w->day->location_id!==(int)$location_id)continue;
                $mark=(string)($marks[$wid]??'');
                if(!in_array($mark,PayRules::MARKS,true))return 'mark';
                $x=PayRules::extra($extra[$wid]??0);
                if($x===null)return 'extra';
                $plan[$wid]=[$mark,$mark==='out'?0.0:$x];
            }
            return $plan?'':'empty';
        };
        // Asked before the position and the photo, which take long, and again under the lock.
        $e=$check();
        if($e!=='')return ['error'=>$e];
        $loc=SiteRules::location($pos['lat'],$pos['lng'],$pos['accuracy'],$pos['ts'],time(),$site->latitude,$site->longitude,(float)max(1,(int)$site->radius),$this->dw_previous_position(get_current_user_id()));
        if($loc['error']!=='')return ['error'=>$loc['error']];
        $key=null;
        if((int)$this->dw_settings()['photo']){
            [$key,$e]=$this->dw_save_photo($photo);
            if($e!=='')return ['error'=>$e];
        }
        $now=current_time('mysql');$me=get_current_user_id();$sheet_id=0;
        $e=$this->dw_money_save($check,function($save)use($wpdb,$location_id,$site,$date,$pos,$loc,$key,$now,$me,&$workers,&$plan,&$sheet_id){
            $save->about('daily_site',(int)$location_id);
            // The unique (site, date) key makes a second save of the same day fail here where there are no locks.
            if(!$wpdb->insert($this->dw_t('sheets'),['location_id'=>(int)$location_id,'work_date'=>$date,'by_user'=>$me,'latitude'=>$pos['lat'],'longitude'=>$pos['lng'],
                'accuracy'=>$pos['accuracy'],'distance_meters'=>$loc['distance'],'integrity_status'=>$loc['integrity'],'photo_key'=>$key,'saved_at'=>$now]))return $this->dw_sheet($location_id,$date)?'locked':'save';
            $sheet_id=(int)$wpdb->insert_id;
            foreach($plan as $wid=>[$mark,$x]){
                $w=$workers[$wid];
                $rate=(float)$w->daily_rate;$hr=$this->dw_hourly($w);
                $data=['mark'=>$mark,'extra_hours'=>$x,'daily_rate'=>$rate,'hourly_rate'=>$hr,'amount'=>PayRules::dayAmount($mark,$x,$rate,$hr),'source'=>'foreman','sheet_id'=>$sheet_id,'by_user'=>$me,'updated_at'=>$now];
                $r=$w->day
                    ?$wpdb->update($this->dw_t('days'),$data,['id'=>(int)$w->day->id,'payout_id'=>null])
                    :$wpdb->insert($this->dw_t('days'),$data+['worker_id'=>$wid,'location_id'=>(int)$location_id,'work_date'=>$date,'created_at'=>$now]);
                if($r!==1)return 'save';
            }
            $this->audit('dw_sheet_save','daily_site',(int)$location_id,$site->name.' '.$date.': '.count($plan).' workers');
            return true;
        },function()use($wpdb,&$sheet_id,$location_id,$me){return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND location_id=%d AND by_user=%d FOR UPDATE",$this->dw_t('sheets'),$sheet_id,(int)$location_id,$me));});
        if($e!==''){$this->dw_drop_photo($key,$e);return ['error'=>$e];}
        return ['id'=>$sheet_id];
    }

    public function dw_sheet_save(){
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('ews_dw_sheet');
        $site=absint($_POST['site']??0);
        $marks=array_map(function($v){return sanitize_key((string)$v);},(array)wp_unslash($_POST['mark']??[])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in the callback
        $extra=array_map(function($v){return sanitize_text_field((string)$v);},(array)wp_unslash($_POST['extra']??[])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- sanitized in the callback
        $r=$this->dw_save_sheet($site,array_combine(array_map('intval',array_keys($marks)),$marks)?:[],array_combine(array_map('intval',array_keys($extra)),$extra)?:[],$this->dw_position($_POST),$_FILES['photo']??null); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload is checked by dw_save_photo()
        if(isset($r['error']))$this->dw_back(['dw_error'=>$r['error']]);
        $this->dw_back(['dw_saved'=>(int)$r['id']]);
    }

    public function dw_worker_add(){
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('ews_dw_worker_add');
        $r=$this->dw_quick_add(absint($_POST['site']??0),$this->dw_input($_POST));
        if(isset($r['error']))$this->dw_back(['dw_error'=>$r['error'],'dw_open'=>'add']+(isset($r['max'])?['dw_ref'=>$r['max']]:[]));
        $this->dw_back(['dw_added'=>(int)$r['id']]);
    }

    /** @return string '' or an error code */
    private function dw_move($worker_id,$to,$from){ return $this->dw_told(function()use($worker_id,$to,$from){return $this->dw_move_now($worker_id,$to,$from);}); }
    private function dw_move_now($worker_id,$to,$from){
        if(!$this->dw_enabled())return 'disabled';
        $w=$this->dw_worker($worker_id);
        if(!$w)return 'worker';
        $today=current_time('Y-m-d');
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from) || $from<$today)return 'date';
        $now_site=$this->dw_worker_site((int)$w->id,$today);
        if(!$this->dw_is_manager() && !($now_site && $this->dw_can_record($now_site)))return 'access';
        if(!$this->dw_site($to))return 'access';
        if($this->dw_worker_site((int)$w->id,$from)===(int)$to)return 'same';
        $old=$now_site?$this->dw_site($now_site):null;$name=$this->dw_site($to)->name;$save=$this->services()->wholeSave();
        $r=$save->run(function()use($save,$w,$to,$from,$old,$name){
            $save->about('daily_worker',(int)$w->id);
            if(!$this->dw_move_to((int)$w->id,(int)$to,$from))return 'save';
            $this->audit('dw_worker_move','daily_worker',(int)$w->id,$w->name.': '.($old?$old->name:'—').' -> '.$name.' from '.$from);
            return true;
        },function()use($w,$to,$from){return $this->dw_worker_site((int)$w->id,$from)===(int)$to;},$this->dw_on?:$save->connection());
        return $r===true?'':'save';
    }

    public function dw_move_save(){
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('ews_dw_move');
        $e=$this->dw_move(absint($_POST['worker']??0),absint($_POST['to']??0),sanitize_text_field(wp_unslash((string)($_POST['from']??''))));
        if($e!=='')$this->dw_back(['dw_error'=>$e]);
        $this->dw_back(['dw_moved'=>1]);
    }

    /* ------------------------------------------------------------------ a change to a saved day */

    /** @return array{id?:int,error?:string} */
    private function dw_request_change($day_id,$mark,$extra,$reason){ return $this->dw_told(function()use($day_id,$mark,$extra,$reason){return $this->dw_request_change_now($day_id,$mark,$extra,$reason);}); }
    private function dw_request_change_now($day_id,$mark,$extra,$reason){
        global $wpdb;
        if(!$this->dw_enabled())return ['error'=>'disabled'];
        $this->ensure_dw_schema_once();
        $d=new \stdClass();$x=PayRules::extra($extra);$reason=trim((string)$reason);$id=0;$w=null;$now=current_time('mysql');$me=get_current_user_id();
        $e=$this->dw_money_save(function()use($wpdb,$day_id,$mark,$reason,&$d,&$x,&$w){
            $d=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$this->dw_t('days'),(int)$day_id));
            if(!$d || !$this->dw_can_record((int)$d->location_id))return 'access';
            if($d->payout_id || $this->dw_paid_for((int)$d->location_id,(string)$d->work_date))return 'paid';
            if(!in_array($mark,PayRules::MARKS,true))return 'mark';
            if($x===null)return 'extra';
            if($mark==='out')$x=0.0;
            if($reason==='')return 'reason';
            if($mark===$d->mark && abs($x-(float)$d->extra_hours)<0.01)return 'no_change';
            if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE day_id=%d AND status='pending'",$this->dw_t('changes'),(int)$d->id)))return 'pending';
            $w=$this->dw_worker((int)$d->worker_id);
            return '';
        },function($save)use($wpdb,$mark,$reason,$now,$me,&$d,&$x,&$w,&$id){
            $save->about('daily_worker',(int)$d->worker_id);
            if(!$wpdb->insert($this->dw_t('changes'),['day_id'=>(int)$d->id,'worker_id'=>(int)$d->worker_id,'location_id'=>(int)$d->location_id,'work_date'=>$d->work_date,
                'old_mark'=>$d->mark,'old_extra'=>(float)$d->extra_hours,'new_mark'=>$mark,'new_extra'=>$x,'reason'=>mb_substr($reason,0,1000),
                'requested_by'=>$me,'requested_at'=>$now]))return 'save';
            $id=(int)$wpdb->insert_id;
            $this->audit('dw_change_request','daily_worker',(int)$d->worker_id,($w?$w->name:'').' '.$d->work_date.': '.$d->mark.' -> '.$mark);
            return true;
        },function()use($wpdb,&$id,&$d,$me){return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND day_id=%d AND requested_by=%d FOR UPDATE",$this->dw_t('changes'),$id,(int)$d->id,$me));});
        if($e!=='')return ['error'=>$e];
        foreach(get_users(['capability'=>'ews_manage_daily_workers','fields'=>['ID']]) as $u){
            if((int)$u->ID===$me)continue;
            $this->notify((int)$u->ID,'daily_workers',__('Day sheet change to review','workforce-one'),
                /* translators: 1: worker, 2: date */
                sprintf(__('A foreman asks to change %1$s\'s day on %2$s.','workforce-one'),$w?$w->name:'',$d->work_date),['entity_id'=>$id,'url'=>admin_url('admin.php?page=ews31-daily-workers&tab=changes')]);
        }
        return ['id'=>$id];
    }

    public function dw_change_save(){
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('ews_dw_change');
        $r=$this->dw_request_change(absint($_POST['day']??0),sanitize_key((string)($_POST['mark']??'')),sanitize_text_field(wp_unslash((string)($_POST['extra']??'0'))),sanitize_textarea_field(wp_unslash((string)($_POST['reason']??''))));
        if(isset($r['error']))$this->dw_back(['dw_error'=>$r['error']]);
        $this->dw_back(['dw_change'=>(int)$r['id']]);
    }

    /** A manager's decision. It holds the daily workers' money lock, so it never interleaves with a payout (3.31.90). @return string approved | rejected, or an error code */
    private function dw_decide_change($id,$decision,$note){ return $this->dw_told(function()use($id,$decision,$note){return $this->dw_decide_change_now($id,$decision,$note);}); }
    private function dw_decide_change_now($id,$decision,$note){
        global $wpdb;
        if(!$this->dw_is_manager())return 'access';
        if(!in_array($decision,['approve','reject'],true))return 'save';
        $note=trim((string)$note);$now=current_time('mysql');$me=get_current_user_id();$c=$d=new \stdClass();   // read under the lock
        $status=$decision==='approve'?'approved':'rejected';
        $e=$this->dw_money_save(function()use($wpdb,$id,$decision,$note,&$c,&$d){
            $c=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$this->dw_t('changes'),(int)$id));
            if(!$c)return 'worker';
            if($c->status!=='pending')return 'done';
            if($decision==='approve'){
                $d=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$this->dw_t('days'),(int)$c->day_id));
                if(!$d || $d->payout_id || $this->dw_paid_for((int)$d->location_id,(string)$d->work_date))return 'paid';
            }elseif($note==='')return 'note';
            return $this->approval_self_gate((int)$c->requested_by,(bool)(int)$this->dw_settings()['self_decide'],'daily_workers change #'.(int)$id)?'':'access';
        },function($save)use($wpdb,$id,$decision,$status,$note,$now,$me,&$c,&$d){
            $save->about('daily_worker',(int)$c->worker_id);
            if($wpdb->update($this->dw_t('changes'),['status'=>$status,'decided_by'=>$me,'decided_at'=>$now,'note'=>$note!==''?$note:null],['id'=>(int)$id,'status'=>'pending'])!==1)return 'save';
            if($decision==='approve'){
                // The day only if it is still unpaid: a payout that got in first wins, where there are no locks.
                $n=$wpdb->query($wpdb->prepare("UPDATE %i SET mark=%s,extra_hours=%f,amount=%f,updated_at=%s WHERE id=%d AND payout_id IS NULL",$this->dw_t('days'),(string)$c->new_mark,(float)$c->new_extra,PayRules::dayAmount((string)$c->new_mark,(float)$c->new_extra,(float)$d->daily_rate,(float)$d->hourly_rate),$now,(int)$d->id));
                if($n!==1)return $n===0?'paid':'save';
            }
            $this->audit($decision==='approve'?'dw_change_approve':'dw_change_reject','daily_worker',(int)$c->worker_id,$c->work_date.': '.($decision==='approve'?$c->old_mark.' -> '.$c->new_mark:$note));
            return true;
        },function()use($wpdb,$id,$status,$me,$now){return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND status=%s AND decided_by=%d AND decided_at=%s FOR UPDATE",$this->dw_t('changes'),(int)$id,$status,$me,$now));});
        if($e!=='')return $e;
        $this->notify((int)$c->requested_by,'daily_workers',$decision==='approve'?__('Day sheet change approved','workforce-one'):__('Day sheet change rejected','workforce-one'),
            $decision==='approve'?__('The day is changed. The original values are kept with the request.','workforce-one'):$note,['entity_id'=>(int)$id,'url'=>$this->dw_day_url(0,'')]);
        return $status;
    }

    public function dw_change_decide(){
        if(!$this->dw_is_manager())wp_die(esc_html__('Access denied','workforce-one'));
        check_admin_referer('ews_dw_change_decide');
        $r=$this->dw_decide_change(absint($_POST['change']??0),sanitize_key((string)($_POST['decision']??'')),sanitize_textarea_field(wp_unslash((string)($_POST['note']??''))));
        $args=in_array($r,['approved','rejected'],true)?['done'=>$r]:['dw_error'=>$r];
        wp_safe_redirect(add_query_arg($args,$this->dw_admin_url(['tab'=>'changes'])));exit;
    }

    /* ------------------------------------------------------------------ advances and payouts */

    /** Advances not deducted yet, per worker who ever had one (all sites), given on or before a date. @param int[] $worker_ids @return array<int,float> */
    private function dw_outstanding(array $worker_ids,$until){ return $this->services()->dailyPayouts()->advancesLeft(array_map('intval',$worker_ids),(string)$until); }

    /**
     * A site's payout for the period a day is in: the paid one (locked lines) or what is owed now (PayoutService::view()). unread: nobody knows, and nothing is shown.
     * @return array{site:object,unread:bool,start:string,end:string,paid:?object,lines:array<int,array<string,mixed>>,amount:float,advance:float,net:float,day_ids:list<int>,items:list<array{kind:string,date:string,workers:list<int>,signed:int,change:int}>,names:array<int,string>,seal:string,left:int}
     */
    private function dw_payout($location_id,$date){
        $site=$this->dw_site($location_id);$for=$this->dw_pay_site($site);
        $v=$this->services()->dailyPayouts()->view($for,(string)$date);
        if($v!==null)return ['site'=>$site,'unread'=>false]+$v;
        [$start,$end]=PayRules::period((string)$date,$for['period'],$for['week_start']);
        return ['site'=>$site,'unread'=>true,'start'=>$start,'end'=>$end,'paid'=>null,'lines'=>[],'amount'=>0.0,'advance'=>0.0,'net'=>0.0,'day_ids'=>[],'items'=>[],'names'=>[],'seal'=>'','left'=>0];
    }

    /** Earlier periods of a site with unpaid days, the newest first. @return list<array{start:string,end:string}> */
    private function dw_unpaid_periods($location_id,$before){ return $this->services()->dailyPayouts()->unpaidBefore($this->dw_pay_site($this->dw_site($location_id)),(string)$before); }

    /** @return string '' or an error code */
    private function dw_add_advance($worker_id,$location_id,$amount,$note){ return $this->dw_told(function()use($worker_id,$location_id,$amount,$note){return $this->dw_add_advance_now($worker_id,$location_id,$amount,$note);}); }
    private function dw_add_advance_now($worker_id,$location_id,$amount,$note){
        global $wpdb;
        if(!$this->dw_enabled())return 'disabled';
        $this->ensure_dw_schema_once();
        $site=$this->dw_site($location_id);
        if(!$site || !$this->dw_can_pay($location_id))return 'access';
        if(!$this->dw_worker($worker_id))return 'worker';
        if(!is_numeric($amount) || (float)$amount<=0 || (float)$amount>1000000)return 'amount';
        $today=current_time('Y-m-d');$now=current_time('mysql');$w=new \stdClass();$id=0;
        return $this->dw_money_save(function()use($wpdb,$worker_id,$location_id,$today,&$w){
            $w=$this->dw_worker($worker_id);   // deleted meanwhile?
            if(!$w)return 'worker';
            // A worker of this site: there today, or with days not paid yet there.
            return $this->dw_worker_site((int)$w->id,$today)!==(int)$location_id
                && !(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE worker_id=%d AND location_id=%d AND payout_id IS NULL",$this->dw_t('days'),(int)$w->id,(int)$location_id))?'access':'';
        },function($save)use($wpdb,&$w,&$id,$location_id,$site,$amount,$note,$today,$now){
            $save->about('daily_worker',(int)$w->id);
            if(!$wpdb->insert($this->dw_t('advances'),['worker_id'=>(int)$w->id,'location_id'=>(int)$location_id,'amount'=>round((float)$amount,2),'given_on'=>$today,
                'note'=>$note!==''?mb_substr((string)$note,0,190):null,'by_user'=>get_current_user_id(),'created_at'=>$now]))return 'save';
            $id=(int)$wpdb->insert_id;
            // The amount never goes to the Audit Log (same rule as salaries).
            $this->audit('dw_advance','daily_worker',(int)$w->id,'Advance recorded: '.$w->name.' at '.$site->name);
            return true;
        },function()use($wpdb,&$w,&$id){return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND worker_id=%d AND by_user=%d FOR UPDATE",$this->dw_t('advances'),$id,(int)$w->id,get_current_user_id()));});
    }

    public function dw_advance_save(){
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('ews_dw_advance');
        $e=$this->dw_add_advance(absint($_POST['worker']??0),absint($_POST['site']??0),sanitize_text_field(wp_unslash((string)($_POST['amount']??''))),sanitize_text_field(wp_unslash((string)($_POST['note']??''))));
        if($e!=='')$this->dw_back(['dw_error'=>$e],'payout');
        $this->dw_back(['dw_adv'=>1],'payout');
    }

    /**
     * Marks a period paid and locks it (the signed sheet's photo is required).
     * @param mixed $photo an entry of $_FILES
     * @param string $seal what the person looked at (view()['seal']); '' from a client that does not send it
     * @param bool $sure they accepted that days or changes are missing from it
     * @return array{id?:int,error?:string}
     */
    private function dw_mark_paid($location_id,$start,$photo,$seal='',$sure=false){ return $this->dw_told(function()use($location_id,$start,$photo,$seal,$sure){return $this->dw_mark_paid_now($location_id,$start,$photo,$seal,$sure);}); }
    private function dw_mark_paid_now($location_id,$start,$photo,$seal,$sure){
        if(!$this->dw_enabled())return ['error'=>'disabled'];
        $this->ensure_dw_schema_once();
        $site=$this->dw_site($location_id);
        if(!$site || !$this->dw_can_pay($location_id))return ['error'=>'access'];
        if(!$this->dw_is_date((string)$start) || $start>current_time('Y-m-d'))return ['error'=>'date'];
        $pay=$this->services()->dailyPayouts();$for=$this->dw_pay_site($site);
        // Asked before the photo is read and made smaller, and again under the lock.
        $ask=function()use($pay,$for,$start,$seal,$sure){return $pay->refusal($for,$pay->view($for,(string)$start),(string)$seal,(bool)$sure);};
        $e=$ask();
        if(in_array($e,['ask','changed','nothing'],true))$e=$ask();   // somebody paying it between two of these reads looks like a change: read again, it says paid
        if($e!=='')return ['error'=>$e];
        [$key,$e]=$this->dw_save_photo($photo);
        if($e!=='')return ['error'=>$e];
        $r=$pay->pay($for,(string)$start,(string)$key,(string)$seal,(bool)$sure,$this->dw_on);
        if(isset($r['error']))$this->dw_drop_photo($key,$r['error']);
        return $r;
    }

    public function dw_paid_save(){
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('ews_dw_paid');
        $r=$this->dw_mark_paid(absint($_POST['site']??0),sanitize_text_field(wp_unslash((string)($_POST['start']??''))),$_FILES['photo']??null,sanitize_key((string)($_POST['seal']??'')),!empty($_POST['sure'])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload is checked by dw_save_photo()
        if(isset($r['error']))$this->dw_back(['dw_error'=>$r['error']],'payout');
        $this->dw_back(['dw_paid'=>(int)$r['id']],'payout');
    }

    /** Cancels a payout (managers): PayoutService::cancel(), then whoever recorded it and the site's people are told. @param list<int> $workers @return array{error?:string,other?:int} */
    private function dw_cancel_payout($id,$reason,$handed,array $workers){ return $this->dw_told(function()use($id,$reason,$handed,$workers){return $this->dw_cancel_payout_now($id,$reason,$handed,$workers);}); }
    private function dw_cancel_payout_now($id,$reason,$handed,array $workers){
        if(!$this->dw_enabled())return ['error'=>'disabled'];
        if(!$this->dw_is_manager())return ['error'=>'access'];
        $this->ensure_dw_schema_once();
        $pay=$this->services()->dailyPayouts();
        $p=$pay->one((int)$id);$site=$p?$this->dw_site((int)$p['paid']->location_id):null;   // its site comes from the payout, never from the form
        if(!$site || !$this->dw_can_pay((int)$site->location_id))return ['error'=>'access'];
        $r=$pay->cancel((int)$id,(string)$site->name,(string)$reason,(string)$handed,$workers,$this->dw_on);
        if(!isset($r['payout']))return $r;
        $p=$r['payout'];$to=array_column($this->dw_site_foremen((int)$p->location_id),'id');$to[]=(int)$p->paid_by;
        foreach(array_diff(array_unique($to),[get_current_user_id()]) as $uid){
            if(!get_userdata($uid))continue;
            /* translators: 1: sheet number, 2: site, 3: period */
            $this->notify($uid,'daily_workers',__('A payout was cancelled','workforce-one'),sprintf(__('Sheet %1$s of %2$s (%3$s) was cancelled. Its days are open again.','workforce-one'),$this->dw_sheet_no($p),$site->name,$this->dw_period_text((string)$p->period_start,(string)$p->period_end)),
                ['entity_id'=>(int)$p->id,'url'=>$this->dw_payout_url((int)$p->location_id,(string)$p->period_start)]);
        }
        return [];
    }

    public function dw_payout_cancel(){
        if(!is_user_logged_in())auth_redirect();
        $id=absint($_POST['payout']??0);
        check_admin_referer('ews_dw_payout_cancel_'.$id);
        $r=$this->dw_cancel_payout($id,sanitize_textarea_field(wp_unslash((string)($_POST['reason']??''))),sanitize_key((string)($_POST['handed']??'')),array_map('absint',(array)($_POST['got']??[])));
        if(isset($r['error']))$this->dw_back(['dw_error'=>$r['error']]+(isset($r['other'])?['dw_ref'=>$r['other']]:[]),'payout');
        $this->dw_back(['dw_cancel_done'=>$id],'payout');
    }

    /** Another photo in place of a wrong one (managers); the old one is kept. */
    public function dw_payout_photo(){
        if(!is_user_logged_in())auth_redirect();
        $id=absint($_POST['payout']??0);
        check_admin_referer('ews_dw_payout_photo_'.$id);
        $this->ensure_dw_schema_once();
        $e=$this->dw_replace_photo($id,trim(sanitize_textarea_field(wp_unslash((string)($_POST['reason']??'')))),$_FILES['photo']??null); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- the upload is checked by dw_save_photo()
        if($e!=='')$this->dw_back(['dw_error'=>$e],'payout');
        $this->dw_back(['dw_photo_saved'=>$id],'payout');
    }

    /** The signed sheet's photo was wrong (3.31.236). @param mixed $file the upload @return string '' or an error code */
    private function dw_replace_photo($id,$reason,$file){
        return $this->dw_told(function()use($id,$reason,$file){
            $pay=$this->services()->dailyPayouts();
            $p=$this->dw_enabled() && $this->dw_is_manager()?$pay->one((int)$id):null;$site=$p?$this->dw_site((int)$p['paid']->location_id):null;
            if(!$site || !$this->dw_can_pay((int)$site->location_id))return 'access';
            if($reason==='')return 'reason';
            if((int)$p['paid']->cancel_slot)return 'cancelled';
            [$key,$e]=$this->dw_save_photo($file);
            if($e!=='')return $e;
            $e=$pay->replacePhoto((int)$id,(string)$site->name,(string)$key,(string)$reason,$this->dw_on);
            if($e!=='')$this->dw_drop_photo($key,$e);
            return $e;
        });
    }

    /** A payout's number on paper. @param object $p a row of payouts */
    private function dw_sheet_no($p){ return PayPeriods::number((string)$p->period_start,(int)$p->id); }

    /** The payout page; '' = the period of today. */
    private function dw_payout_url($location_id,$start=''){ return add_query_arg(['ews_view'=>'payout','site'=>(int)$location_id]+($start!==''?['start'=>$start]:[]),$this->app_home_url()); }

    private function dw_period_text($start,$end){
        if($start===$end)return date_i18n('l j F Y',strtotime($start));
        /* translators: 1: first day, 2: last day */
        return sprintf(__('%1$s – %2$s','workforce-one'),date_i18n('j M',strtotime($start)),date_i18n('j M Y',strtotime($end)));
    }

    /** @param int $payout a payout by its number, for a cancelled one (0 = the one of the period) */
    private function dw_pdf_url($location_id,$start,$payout=0){
        return wp_nonce_url(add_query_arg(['action'=>'ews_dw_payout_pdf','site'=>(int)$location_id,'start'=>$start]+($payout?['payout'=>(int)$payout]:[]),admin_url('admin-post.php')),'ews_dw_payout_pdf');
    }

    /** The printed payout sheet. */
    public function dw_payout_pdf(){
        if(!is_user_logged_in())auth_redirect();
        check_admin_referer('ews_dw_payout_pdf');
        $loc=absint($_GET['site']??0);
        if(!$this->dw_enabled() || !$this->dw_site($loc) || !$this->dw_can_pay($loc))wp_die(esc_html__('Access denied','workforce-one'),'',['response'=>403]);
        $start=sanitize_text_field(wp_unslash((string)($_GET['start']??current_time('Y-m-d'))));
        if(!$this->dw_is_date($start))wp_die(esc_html__('The date is not valid.','workforce-one'),'',['response'=>400]);
        $id=absint($_GET['payout']??0);
        if($id){   // by its number: also a cancelled one
            $p=$this->services()->dailyPayouts()->one($id);
            if(!$p || (int)$p['paid']->location_id!==$loc)wp_die(esc_html__('Access denied','workforce-one'),'',['response'=>403]);
            $p=['site'=>$this->dw_site($loc),'unread'=>false]+$p;
        }else $p=$this->dw_payout($loc,$start);
        if($p['unread'])wp_die(esc_html($this->dw_error_message('unread')),'',['response'=>500]);
        $num=function($v){return number_format_i18n((float)$v,abs((float)$v-round((float)$v))>0.001?2:0);};
        $rows=[];$i=0;
        foreach($p['lines'] as $l){
            $i++;
            $rows[]=[(string)$i,$l['name'],$this->dw_trade_label($l['trade']),number_format_i18n((float)$l['days'],abs((float)$l['days']-round((float)$l['days']))>0.01?1:0),$l['rate']!==null?$num($l['rate']):'—',$l['extra_hours']>0?$num($l['extra_hours']):'—',$num($l['amount']),$l['advance']>0?$num($l['advance']):'—',$num($l['net']),''];
        }
        $foremen=$this->dw_site_foremen($loc);
        $look=$this->appearance();
        $company=(string)($look['company_name']??'')?:get_bloginfo('name');
        $font=\WorkforceOne\Pdf\TrueTypeFont::fromFile(dirname(__DIR__).'/assets/vendor/dejavu/DejaVuSans.ttf');
        $pdf=PayoutPdf::render($font,[
            'rtl'=>is_rtl(),'company'=>$company,'title'=>__('Daily wages sheet','workforce-one'),
            /* translators: %s: company name */
            'subtitle'=>sprintf(__('%s · amounts in Egyptian pounds','workforce-one'),$company),
            'meta'=>[[__('Site','workforce-one'),$p['site']->name],[__('Period','workforce-one'),$this->dw_period_text($p['start'],$p['end'])],[__('Foreman','workforce-one'),implode('، ',array_column($foremen,'name'))?:'—'],
                [__('Sheet no.','workforce-one'),$p['paid']?$this->dw_sheet_no($p['paid']):__('Not paid yet','workforce-one')]],
            'cancelled'=>$p['paid']&&(int)$p['paid']->cancel_slot?$this->dw_cancelled_text($p['paid']):'','missing'=>$this->dw_missing_text($p),
            'heads'=>['#',__('Name','workforce-one'),__('Trade','workforce-one'),__('Days','workforce-one'),__('Rate','workforce-one'),__('Extra h','workforce-one'),__('Amount','workforce-one'),__('Advance','workforce-one'),__('Net','workforce-one'),__('Signature / thumbprint','workforce-one')],
            'rows'=>$rows,'total_label'=>__('Total','workforce-one'),'totals'=>[$num($p['amount']),$num($p['advance']),$num($p['net'])],
            'note'=>__('By signing next to my name I confirm I received the net amount shown for my work at this site in this period. Deducted advances were paid before.','workforce-one'),
            'signatures'=>[__('Foreman','workforce-one'),__('Cashier','workforce-one'),__('Site manager','workforce-one')],
            'generated'=>current_time('Y-m-d H:i'),'empty'=>__('There is nothing to pay in this period.','workforce-one'),
        ]);
        Download::send($pdf,'application/pdf','daily-wages-'.$loc.'-'.$p['start'].'.pdf');
    }

    /** "Cancelled on … by …" for the paper and the page. @param object $p a cancelled payout */
    private function dw_cancelled_text($p){
        $by=get_userdata((int)$p->cancelled_by);
        /* translators: 1: date and time, 2: name, 3: the reason */
        return sprintf(__('Cancelled on %1$s by %2$s: %3$s','workforce-one'),mysql2date('j M Y H:i',(string)$p->cancelled_at),$by?$by->display_name:'—',(string)$p->cancel_reason);
    }

    /** What is not in a payout that is not paid yet, in words. @param array<string,mixed> $p dw_payout() @return list<array{kind:string,date:string,title:string,note:string,count:int}> */
    private function dw_missing(array $p){
        $out=[];
        foreach($p['items'] as $i){
            $names=array_values(array_intersect_key($p['names'],array_flip($i['workers'])));$n=count($i['workers']);
            $day=date_i18n('l j F',strtotime($i['date']));$who=implode(is_rtl()?'، ':', ',$names);$note='';
            switch($i['kind']){
                case 'no_sheet':
                    /* translators: %s: day */
                    $title=sprintf(__('%s: no day sheet','workforce-one'),$day);
                    /* translators: %d: number of workers */
                    if($i['signed'])$note=sprintf(_n('%d worker signed in alone that day.','%d workers signed in by themselves that day.',$i['signed'],'workforce-one'),$i['signed']);
                    break;
                /* translators: %s: day */
                case 'no_sign_in': $title=sprintf(__('%s: nobody signed in','workforce-one'),$day);break;
                case 'today_self':
                    /* translators: 1: number of workers, 2: all workers of the site */
                    $title=sprintf(__('%1$d of %2$d have not signed in today yet','workforce-one'),$n,$n+(int)$i['signed']);
                    /* translators: %s: names */
                    $note=sprintf(__('%s. If you lock now, they cannot sign in any more.','workforce-one'),$who);break;
                case 'unmarked':
                    /* translators: 1: day, 2: number of workers */
                    $title=sprintf(_n('%1$s: %2$d worker without a mark','%1$s: %2$d workers without a mark',$n,'workforce-one'),$day,$n);$note=$who;break;
                case 'waiting':
                    /* translators: 1: day, 2: worker */
                    $title=sprintf(__('%1$s: a change for %2$s is waiting','workforce-one'),$day,$who);break;
                /* translators: %s: day */
                default: $title=sprintf(__('%s is a rest day, and has no day sheet.','workforce-one'),$day);
            }
            $out[]=['kind'=>$i['kind'],'date'=>$i['date'],'title'=>$title,'note'=>$note,'count'=>$n];
        }
        return $out;
    }

    /** The same for the printed sheet, in one line. @param array<string,mixed> $p dw_payout() */
    private function dw_missing_text(array $p){
        $t=[];foreach($this->dw_missing($p) as $m)if($m['kind']!=='rest')$t[]=$m['kind']==='unmarked'?$m['title'].' ('.$m['note'].')':$m['title'];
        /* translators: %s: days and names */
        return $t?sprintf(__('Not in this sheet: %s.','workforce-one'),implode(is_rtl()?'؛ ':'; ',$t)):'';
    }

    /** @return list<array{id:int,name:string}> */
    private function dw_site_foremen($location_id){
        global $wpdb;$out=[];
        foreach((array)$wpdb->get_col($wpdb->prepare("SELECT user_id FROM %i WHERE location_id=%d",$this->dw_t('foremen'),(int)$location_id)) as $uid){
            $u=get_userdata((int)$uid);
            if($u)$out[]=['id'=>(int)$u->ID,'name'=>(string)$u->display_name];
        }
        return $out;
    }

    /* ------------------------------------------------------------------ worker self-service (mobile + PIN) */

    private function dw_cookie_name(){ return 'wfo_dw_worker'; }

    /** The signed-in worker (self-service), or null. */
    private function dw_worker_session(){
        $raw=isset($_COOKIE[$this->dw_cookie_name()])?sanitize_text_field(wp_unslash((string)$_COOKIE[$this->dw_cookie_name()])):'';
        $parts=explode('|',$raw);
        if(count($parts)!==3)return null;
        [$id,$exp,$sig]=$parts;
        if(!ctype_digit($id) || !ctype_digit($exp) || (int)$exp<time())return null;
        $w=$this->dw_worker((int)$id);
        if(!$w || $w->status!=='active' || !$w->pin_hash)return null;
        $want=hash_hmac('sha256',$id.'|'.$exp.'|'.substr((string)$w->pin_hash,-16),$this->dw_key('session'));
        return hash_equals($want,$sig)?$w:null;
    }

    private function dw_set_cookie($value,$exp){
        if(headers_sent())return;
        setcookie($this->dw_cookie_name(),$value,['expires'=>$exp,'path'=>defined('COOKIEPATH')&&constant('COOKIEPATH')?(string)constant('COOKIEPATH'):'/','domain'=>defined('COOKIE_DOMAIN')&&constant('COOKIE_DOMAIN')?(string)constant('COOKIE_DOMAIN'):'','secure'=>is_ssl(),'httponly'=>true,'samesite'=>'Lax']);
    }

    /** Can any worker sign in himself (the company's mode or a site's)? */
    private function dw_self_anywhere(){
        if(!$this->dw_enabled())return false;
        if(SiteRules::allows($this->dw_settings()['mode'],'self'))return true;
        global $wpdb;
        if($wpdb->get_var($wpdb->prepare("SHOW TABLES LIKE %s",$this->dw_t('sites')))!==$this->dw_t('sites'))return false;
        return (bool)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE active=1 AND mode IN ('self','both')",$this->dw_t('sites')));
    }

    private function dw_worker_url($args=[]){ return add_query_arg(array_merge(['ews_view'=>'worker'],$args),$this->app_home_url()); }

    public function dw_worker_login(){
        check_admin_referer('ews_dw_worker_login');
        if(!$this->dw_enabled()){wp_safe_redirect($this->app_home_url());exit;}
        $mobile=$this->dw_norm_mobile(sanitize_text_field(wp_unslash((string)($_POST['mobile']??''))));
        $pin=NationalId::normalize(sanitize_text_field(wp_unslash((string)($_POST['pin']??''))));
        $ip=sanitize_text_field(wp_unslash((string)($_SERVER['REMOTE_ADDR']??'')));
        $tk='ews_dw_login_'.md5($ip.'|'.$mobile);
        $mk='ews_dw_login_m_'.md5($mobile);
        $tries=(int)get_transient($tk);$mtries=(int)get_transient($mk);
        if($tries>=5 || $mtries>=10){wp_safe_redirect($this->dw_worker_url(['dw_error'=>'too_many']));exit;}
        global $wpdb;$found=null;
        if($mobile!=='' && $pin!==''){
            foreach((array)$wpdb->get_results($wpdb->prepare("SELECT * FROM %i WHERE mobile_norm=%s AND status='active' AND pin_hash IS NOT NULL",$this->dw_t('workers'),$mobile)) as $w){
                if(wp_check_password($pin,(string)$w->pin_hash)){$found=$w;break;}
            }
        }
        if(!$found){
            set_transient($tk,$tries+1,15*MINUTE_IN_SECONDS);
            if($mobile!=='')set_transient($mk,$mtries+1,15*MINUTE_IN_SECONDS);
            wp_safe_redirect($this->dw_worker_url(['dw_error'=>'login']));exit;
        }
        delete_transient($tk);delete_transient($mk);
        $exp=time()+30*DAY_IN_SECONDS;
        $sig=hash_hmac('sha256',$found->id.'|'.$exp.'|'.substr((string)$found->pin_hash,-16),$this->dw_key('session'));
        $this->dw_set_cookie($found->id.'|'.$exp.'|'.$sig,$exp);
        wp_safe_redirect($this->dw_worker_url());exit;
    }

    public function dw_worker_logout(){
        check_admin_referer('ews_dw_worker_logout');
        $this->dw_set_cookie('',time()-3600);
        wp_safe_redirect($this->dw_worker_url());exit;
    }

    /** @param array{lat:?float,lng:?float,accuracy:?float,ts:?int} $pos @return string '' or an error code */
    private function dw_self_record($w,array $pos){ return $this->dw_told(function()use($w,$pos){return $this->dw_self_record_now($w,$pos);}); }
    private function dw_self_record_now($w,array $pos){
        global $wpdb;
        if(!$this->dw_enabled())return 'disabled';
        $this->ensure_dw_schema_once();
        $date=current_time('Y-m-d');$id=(int)$w->id;$loc=0;
        $check=function()use($wpdb,$id,$date,&$w,&$loc){
            $w=$this->dw_worker($id);   // as they are now: deleted, stopped or with another rate meanwhile
            if(!$w || $w->status!=='active')return 'worker';
            $loc=$this->dw_worker_site($id,$date);
            $site=$loc?$this->dw_site($loc):null;
            if(!$site)return 'no_site';
            if(!SiteRules::allows($site->eff_mode,'self'))return 'mode_self';
            if($wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE worker_id=%d AND work_date=%s",$this->dw_t('days'),$id,$date)))return 'recorded';
            if($this->dw_sheet($loc,$date))return 'locked';
            return $this->dw_paid_for($loc,$date)?'paid':'';
        };
        $e=$check();
        if($e!=='')return $e;
        $site=$this->dw_site($loc);$at=$loc;
        $chk=SiteRules::location($pos['lat'],$pos['lng'],$pos['accuracy'],$pos['ts'],time(),$site->latitude,$site->longitude,(float)max(1,(int)$site->radius),$this->dw_previous_position(0,$id));
        if($chk['error']!=='')return $chk['error'];
        $now=current_time('mysql');
        return $this->dw_money_save(function()use($check,&$loc,$at){
            $e=$check();
            return $e===''&&$loc!==$at?'outside':$e;   // moved meanwhile: the position was looked at for the other site
        },function($save)use($wpdb,$id,$date,$pos,$now,&$w,&$loc){
            $save->about('daily_worker',$id);
            $rate=(float)$w->daily_rate;$hr=$this->dw_hourly($w);
            if($wpdb->insert($this->dw_t('days'),['worker_id'=>$id,'location_id'=>$loc,'work_date'=>$date,'mark'=>'in','extra_hours'=>0,'daily_rate'=>$rate,'hourly_rate'=>$hr,
                'amount'=>PayRules::dayAmount('in',0,$rate,$hr),'source'=>'self','latitude'=>$pos['lat'],'longitude'=>$pos['lng'],'created_at'=>$now,'updated_at'=>$now]))return true;
            return $wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE worker_id=%d AND work_date=%s",$this->dw_t('days'),$id,$date))?'recorded':'save';
        },function()use($wpdb,$id,$date){return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE worker_id=%d AND work_date=%s FOR UPDATE",$this->dw_t('days'),$id,$date));});
    }

    public function dw_self_signin(){
        check_admin_referer('ews_dw_self');
        $w=$this->dw_worker_session();
        if(!$w){wp_safe_redirect($this->dw_worker_url());exit;}
        $e=$this->dw_self_record($w,$this->dw_position($_POST));
        wp_safe_redirect($this->dw_worker_url($e!==''?['dw_error'=>$e]:['dw_done'=>1]));exit;
    }

    /** The worker's page: the mobile + PIN form, or today's site, the Sign In button and his recent days. */
    private function dw_worker_page(){
        $this->enqueue_login_assets();
        wp_enqueue_style('workforce-one-daily-workers');
        wp_enqueue_script('workforce-one-daily-workers');
        $cfg=$this->appearance();
        $w=$this->dw_enabled()?$this->dw_worker_session():null;
        $data=['enabled'=>$this->dw_enabled(),'worker'=>$w,'post_url'=>admin_url('admin-post.php'),'app_name'=>(string)$cfg['app_name'],
            'error'=>isset($_GET['dw_error'])?$this->dw_error_message(sanitize_key($_GET['dw_error'])):'', // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
            'done'=>isset($_GET['dw_done']),'site'=>null,'today'=>null,'days'=>[],'owed'=>0.0,'can_self'=>false,'staff_url'=>$this->app_home_url()]; // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        if($w){
            global $wpdb;
            $date=current_time('Y-m-d');
            $loc=$this->dw_worker_site((int)$w->id,$date);
            $site=$loc?$this->dw_site($loc):null;
            $data['site']=$site;
            $data['can_self']=$site && SiteRules::allows($site->eff_mode,'self');
            $data['today']=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE worker_id=%d AND work_date=%s",$this->dw_t('days'),(int)$w->id,$date));
            $data['days']=(array)$wpdb->get_results($wpdb->prepare("SELECT d.*,l.name site_name FROM %i d LEFT JOIN %i l ON l.id=d.location_id WHERE d.worker_id=%d ORDER BY d.work_date DESC LIMIT 14",$this->dw_t('days'),$this->locations,(int)$w->id));
            // What the next payout will hand over: unpaid days less the advances not deducted yet.
            $gross=(float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM %i WHERE worker_id=%d AND payout_id IS NULL",$this->dw_t('days'),(int)$w->id));
            $data['owed']=max(0.0,$gross-max(0.0,(float)($this->dw_outstanding([(int)$w->id],$date)[(int)$w->id]??0)));
            $data['mark_label']=function($m){return $this->dw_mark_label($m);};
            $data['money']=function($v){return $this->dw_money($v);};
        }
        return $this->render_template('app/dw-worker',$data);
    }

    /* ------------------------------------------------------------------ app views */

    private function dw_view_allowed($view){
        if(!$this->dw_enabled())return false;
        if($view==='sites')return $this->dw_is_manager()||$this->dw_is_foreman();
        if($view==='payout')return $this->dw_is_manager()||$this->dw_is_foreman()||$this->dw_is_cashier();
        return false;
    }

    private function dw_enqueue(){
        wp_enqueue_style('workforce-one-requests');
        wp_enqueue_style('workforce-one-daily-workers');
        wp_enqueue_script('workforce-one-sheet');
        wp_enqueue_script('workforce-one-daily-workers');
    }

    /** My sites, or one site's day sheet (?site=). */
    private function dw_sites_content(){
        $this->ensure_dw_schema_once();
        $this->dw_enqueue();
        $site_id=absint($_GET['site']??0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation
        if($site_id && in_array($site_id,$this->dw_my_site_ids(),true) && $this->dw_site($site_id))return $this->dw_day_content($site_id);
        global $wpdb;
        $date=current_time('Y-m-d');$cards=[];$todo=0;$workers=0;
        foreach($this->dw_my_site_ids() as $id){
            $s=$this->dw_site($id);
            if(!$s)continue;
            $n=count($this->dw_site_workers($id,$date));
            $sheet=$this->dw_sheet($id,$date);
            $present=$sheet?(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE location_id=%d AND work_date=%s AND mark<>'out'",$this->dw_t('days'),$id,$date)):0;
            $foreman=SiteRules::allows($s->eff_mode,'foreman');
            if(!$sheet && $foreman)$todo++;
            $workers+=$n;
            $cards[]=['site'=>$s,'workers'=>$n,'sheet'=>$sheet,'present'=>$present,'foreman'=>$foreman,'url'=>$this->dw_day_url($id,$date)];
        }
        return $this->render_template('app/dw-sites',['cards'=>$cards,'todo'=>$todo,'workers'=>$workers,'today'=>date_i18n('l j F',current_time('timestamp')),
            'period_label'=>function($p){return $this->dw_period_label($p);}]);
    }

    private function dw_day_content($site_id){
        global $wpdb;
        $s=$this->dw_site($site_id);
        // ?dw_day= an earlier day (not ?day=: a WordPress date query var, the page would be a 404), shown as it was recorded (read-only; a change is a request).
        $today=current_time('Y-m-d');
        $date=sanitize_text_field(wp_unslash((string)($_GET['dw_day']??''))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation
        if(!$this->dw_is_date($date) || $date>$today)$date=$today;
        $past=$date<$today;
        $workers=$this->dw_site_workers($site_id,$date);
        if($past)$workers=array_filter($workers,function($w)use($site_id){return $w->day && (int)$w->day->location_id===(int)$site_id;});
        $sheet=$this->dw_sheet($site_id,$date);
        $rows=[];
        foreach($workers as $w){
            $d=$w->day&&(int)$w->day->location_id===(int)$site_id?$w->day:null;
            $rows[]=['id'=>(int)$w->id,'name'=>(string)$w->name,'initials'=>$this->dw_initials($w->name),'trade'=>$this->dw_trade_label($w->trade),
                'rate'=>(float)$w->daily_rate,'hourly'=>$this->dw_hourly($w),'sub'=>(string)$w->subcontractor,'mark'=>$d?(string)$d->mark:'in','extra'=>$d?(float)$d->extra_hours:0.0,
                'self'=>$d&&$d->source==='self','elsewhere'=>$w->day&&!$d,'day_id'=>$d?(int)$d->id:0,
                'pending'=>$d?(bool)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE day_id=%d AND status='pending'",$this->dw_t('changes'),(int)$d->id)):false];
        }
        $others=[];
        foreach($this->dw_sites() as $id=>$o)if($id!==(int)$site_id)$others[$id]=$o->name;
        $set=$this->dw_settings();
        $by=$sheet?get_userdata((int)$sheet->by_user):null;
        return $this->render_template('app/dw-day',[
            'site'=>$s,'rows'=>$rows,'sheet'=>$sheet,'saved_by'=>$by?$by->display_name:'','today'=>date_i18n('l j F',strtotime($date)),'past'=>$past,
            'prev_url'=>$this->dw_day_url($site_id,gmdate('Y-m-d',strtotime($date.' -1 day'))),'next_url'=>$past?$this->dw_day_url($site_id,gmdate('Y-m-d',strtotime($date.' +1 day'))):'',
            'today_url'=>$this->dw_day_url($site_id,$today),
            'foreman_ok'=>SiteRules::allows($s->eff_mode,'foreman'),'paid'=>(bool)$this->dw_paid_for($site_id,$date),'photo'=>(int)$set['photo']===1,
            'photo_url'=>$sheet&&$sheet->photo_key?$this->dw_file_url('sheet',(int)$sheet->id):'','photo_thumb'=>$sheet&&$sheet->photo_key?$this->dw_file_url('sheet',(int)$sheet->id,true):'','others'=>$others,'trades'=>$set['trades'],'max'=>$this->dw_maximums($set),'subs'=>$set['subcontractors'],
            'trade_label'=>function($t){return $this->dw_trade_label($t);},'money'=>function($v){return $this->dw_money($v);},
            'post_url'=>admin_url('admin-post.php'),'back_url'=>$this->dw_day_url(0,''),
            'open'=>sanitize_key($_GET['dw_open']??''), // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
            'tomorrow'=>gmdate('Y-m-d',strtotime($date.' +1 day')),'date'=>$date,
        ]);
    }

    /** The maximum of each trade, and of none (''); those without one are left out. @param array<string,mixed> $set @return array<string,float> */
    private function dw_maximums(array $set){
        $out=[];
        foreach(array_merge([''],$set['trades']) as $t){$m=RateRules::maximum($set,(string)$t);if($m!==null)$out[(string)$t]=$m;}
        return $out;
    }

    /** SQL of the active workers whose rate is above their trade's maximum; '' when there is no maximum. @param array<string,mixed> $set */
    private function dw_over_sql(array $set){
        global $wpdb;$or=[];
        foreach($set['max_rates'] as $t=>$m)$or[]=$wpdb->prepare('(w.trade=%s AND w.daily_rate>%f)',(string)$t,$m);
        if($set['max_rate_other']>0){
            $own=array_map('strval',array_keys($set['max_rates']));
            $not=$own?$wpdb->prepare('w.trade NOT IN ('.implode(',',array_fill(0,count($own),'%s')).')',$own):'1=1'; // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- one placeholder per trade
            $or[]=$wpdb->prepare('((w.trade IS NULL OR '.$not.') AND w.daily_rate>%f)',$set['max_rate_other']); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $not is a prepare()d list
        }
        return $or?"w.status='active' AND (".implode(' OR ',$or).')':'';
    }

    private function dw_is_date($d){
        return is_string($d) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/',$d,$m) && checkdate((int)$m[2],(int)$m[3],(int)$m[1]);
    }

    /** A site's day sheet in the app: today without ?dw_day=; site 0 = the list of sites. */
    private function dw_day_url($site_id,$date){
        $args=['ews_view'=>'sites']+($site_id?['site'=>(int)$site_id]:[]);
        if($date!=='' && $date<current_time('Y-m-d'))$args['dw_day']=$date;
        return add_query_arg($args,$this->app_home_url());
    }

    /** The payout of a site (?site=, ?start=), or the choice of site. */
    private function dw_payout_content(){
        $this->ensure_dw_schema_once();
        $this->dw_enqueue();
        $ids=array_values(array_filter($this->dw_my_site_ids(),function($id){return $this->dw_can_pay($id);}));
        if($this->dw_is_cashier() && !$ids)$ids=array_keys($this->dw_sites());
        $site_id=absint($_GET['site']??0); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation
        if(!$site_id && count($ids)===1)$site_id=$ids[0];
        $sites=[];
        foreach($ids as $id){$s=$this->dw_site($id);if($s)$sites[$id]=$s;}
        if(!$site_id || !isset($sites[$site_id]))return $this->render_template('app/dw-payout',['sites'=>$sites,'site'=>null,'url'=>function($id){return $this->dw_payout_url((int)$id);}]);
        $today=current_time('Y-m-d');
        $start=sanitize_text_field(wp_unslash((string)($_GET['start']??$today))); // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- navigation
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$start) || $start>$today)$start=$today;
        $p=$this->dw_payout($site_id,$start);$pay=$this->services()->dailyPayouts();$manager=$this->dw_is_manager();
        global $wpdb;
        $name=function($uid){$u=get_userdata((int)$uid);return $u?(string)$u->display_name:'—';};
        $workers=$this->dw_site_workers($site_id,$today);
        $history=$pay->history($site_id,$p['start'],$p['end']);$paid=$p['paid'];$photos=[];
        if($paid && $manager)foreach(PayoutService::photosBefore($paid) as $k=>$x)$photos[]=['url'=>$this->dw_file_url('payout',(int)$paid->id,false,$k+1),'by'=>$name($x['by']),'at'=>$x['at'],'why'=>$x['why']];
        return $this->render_template('app/dw-payout',[
            'sites'=>$sites,'site'=>$p['site'],'p'=>$p,'period'=>$this->dw_period_text($p['start'],$p['end']),'paid_by'=>$paid?$name($paid->paid_by):'',
            'earlier'=>array_map(function($r)use($site_id){return ['start'=>$r['start'],'label'=>$this->dw_period_text($r['start'],$r['end']),'url'=>$this->dw_payout_url($site_id,$r['start'])];},$this->dw_unpaid_periods($site_id,$p['start'])),
            'pdf_url'=>$this->dw_pdf_url($site_id,$p['start']),'open'=>$paid?'':$pay->openYet($this->dw_pay_site($p['site']),$p['end']),'open_text'=>function($code){return $this->dw_error_message($code);},'photo_url'=>$paid&&$paid->photo_key?$this->dw_file_url('payout',(int)$paid->id):'','photo_thumb'=>$paid&&$paid->photo_key?$this->dw_file_url('payout',(int)$paid->id,true):'',
            'missing'=>$this->dw_missing($p),'needs_yes'=>\WorkforceOne\DailyWorkers\PayoutCheck::needsYes($p['items']),'manager'=>$manager,'foreman'=>$this->dw_is_foreman(),
            'days_url'=>function($date)use($site_id){return $this->dw_admin_url(['tab'=>'days','site'=>$site_id,'day'=>$date]);},'changes_url'=>$this->dw_admin_url(['tab'=>'changes']),
            'number'=>$paid?$this->dw_sheet_no($paid):'','photos'=>$photos,
            'latest'=>array_map(function($r)use($site_id){return ['label'=>$this->dw_period_text((string)$r->period_start,(string)$r->period_end),'number'=>$this->dw_sheet_no($r),'net'=>(float)$r->net,'cancelled'=>(int)$r->cancel_slot>0,
                'url'=>(int)$r->cancel_slot?$this->dw_pdf_url($site_id,(string)$r->period_start,(int)$r->id):$this->dw_payout_url($site_id,(string)$r->period_start)];},$history['latest']),
            'cancelled'=>array_map(function($r)use($site_id,$name){return ['number'=>$this->dw_sheet_no($r),'text'=>$this->dw_cancelled_text($r),'paid_by'=>$name($r->paid_by),'net'=>(float)$r->net,'pdf'=>$this->dw_pdf_url($site_id,(string)$r->period_start,(int)$r->id),'photo'=>$r->photo_key?$this->dw_file_url('payout',(int)$r->id):''];},$history['cancelled']),
            'workers'=>$workers,'money'=>function($v){return $this->dw_money($v);},'days_text'=>function($d){return $this->dw_days_text($d);},
            'post_url'=>admin_url('admin-post.php'),'url'=>function($id){return $this->dw_payout_url((int)$id);},
            'advances'=>array_map(function($a){
                if($a->from_payout)/* translators: %s: sheet number */$a->note=sprintf(__('Handed over with cancelled sheet %s','workforce-one'),PayPeriods::number((string)$a->given_on,(int)$a->from_payout));
                return $a;
            },(array)$wpdb->get_results($wpdb->prepare("SELECT a.*,w.name FROM %i a JOIN %i w ON w.id=a.worker_id WHERE a.location_id=%d AND a.given_on BETWEEN %s AND %s ORDER BY a.id DESC",$this->dw_t('advances'),$this->dw_t('workers'),$site_id,$p['start'],$p['end']))),
        ]);
    }

    /* ------------------------------------------------------------------ wp-admin */

    private function dw_admin_url($args=[]){ return add_query_arg($args,admin_url('admin.php?page=ews31-daily-workers')); }

    /** Workers for the list, with today's site. @param array<string,mixed> $f @return array{rows:array<int,object>,total:int} */
    private function dw_list(array $f,$page=1,$per=50){
        global $wpdb;
        $today=current_time('Y-m-d');
        $where=['1=1'];$args=[];
        if($f['q']!==''){
            $digits=NationalId::normalize($f['q']);
            $like='%'.$wpdb->esc_like($f['q']).'%';
            $or=['w.name LIKE %s','w.mobile LIKE %s'];$args[]=$like;$args[]=$like;
            $m=$this->dw_norm_mobile($f['q']);
            if($m!==''){$or[]='w.mobile_norm LIKE %s';$args[]='%'.$wpdb->esc_like($m).'%';}
            // A full national ID matches through its keyed hash (never by decrypting rows).
            if(preg_match('/^[A-Za-z0-9]{4,30}$/',$digits)){$or[]='w.nid_hash=%s';$args[]=NationalId::hash($digits,$this->dw_key('nid-hash'));}
            if(preg_match('/^dw-(\d+)$/i',$f['q'],$mm)){$or[]='w.id=%d';$args[]=(int)$mm[1];}
            $where[]='('.implode(' OR ',$or).')';
        }
        if($f['trade']!==''){$where[]='w.trade=%s';$args[]=$f['trade'];}
        if($f['sub']==='-')$where[]="(w.subcontractor IS NULL OR w.subcontractor='')";
        elseif($f['sub']!==''){$where[]='w.subcontractor=%s';$args[]=$f['sub'];}
        if(in_array($f['status'],['active','no_rehire'],true)){$where[]='w.status=%s';$args[]=$f['status'];}
        if($f['rating']>0){$where[]='w.rating>=%d';$args[]=$f['rating'];}
        if(!empty($f['over_sql']))$where[]='('.$f['over_sql'].')';
        if($f['site']>0){$where[]=$this->dw_site_sql('w.id',$today).'=%d';$args[]=$f['site'];}
        $sql=implode(' AND ',$where);
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function
        $total=(int)$wpdb->get_var($args?$wpdb->prepare("SELECT COUNT(*) FROM {$this->dw_t('workers')} w WHERE $sql",$args):"SELECT COUNT(*) FROM {$this->dw_t('workers')} w WHERE $sql");
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
        $q="SELECT w.*,".$this->dw_site_sql('w.id',$today)." site_id FROM {$this->dw_t('workers')} w WHERE $sql ORDER BY w.status ASC,w.name ASC LIMIT %d OFFSET %d";
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared -- the SQL is fixed text and prepare() fragments built in this function
        $rows=(array)$wpdb->get_results($wpdb->prepare($q,array_merge($args,[$per,($page-1)*$per])));
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.NotPrepared
        return ['rows'=>$rows,'total'=>$total];
    }

    public function admin_daily_workers(){
        if(!$this->dw_is_manager())wp_die(esc_html__('Access denied','workforce-one'));
        $this->ensure_dw_schema_once();
        global $wpdb;
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- filters and navigation
        $tab=sanitize_key($_GET['tab']??'list');
        $wid=absint($_GET['worker']??0);
        if($wid)$tab='worker';
        if(isset($_GET['edit']))$tab='edit';
        $set=$this->dw_settings();$sites=$this->dw_sites();
        $data=['tab'=>$tab,'settings'=>$set,'sites'=>$sites,'post_url'=>admin_url('admin-post.php'),'url'=>function($a=[]){return $this->dw_admin_url($a);},
            'money'=>function($v){return $this->dw_money($v);},'trade_label'=>function($t){return $this->dw_trade_label($t);},'masked'=>function($w){return $this->dw_nid_masked($w);},
            'days_text'=>function($d){return $this->dw_days_text($d);},'mark_label'=>function($m){return $this->dw_mark_label($m);},
            'notice'=>sanitize_key($_GET['done']??''),'error'=>isset($_GET['dw_error'])?$this->dw_error_message(sanitize_key($_GET['dw_error'])):'',
            'pending_changes'=>(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE status='pending'",$this->dw_t('changes'))),'max'=>$this->dw_maximums($set)];
        $over=$this->dw_over_sql($set);
        if(in_array($tab,['list','settings'],true))$data['over']=$over!==''?(int)$wpdb->get_var("SELECT COUNT(*) FROM {$this->dw_t('workers')} w WHERE $over"):0; // phpcs:ignore PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- the plugin's own table; prepare() fragments
        if($tab==='list'){
            $f=['q'=>sanitize_text_field(wp_unslash((string)($_GET['q']??''))),'trade'=>sanitize_text_field(wp_unslash((string)($_GET['trade']??''))),'sub'=>sanitize_text_field(wp_unslash((string)($_GET['sub']??''))),
                'site'=>absint($_GET['site']??0),'status'=>sanitize_key($_GET['status']??''),'rating'=>absint($_GET['rating']??0),'over_sql'=>!empty($_GET['over'])?($over!==''?$over:'1=0'):''];
            $page=max(1,absint($_GET['paged']??1));
            $data+=['filters'=>$f,'page'=>$page,'over_only'=>!empty($_GET['over']),'above'=>function($w)use($set){return $w->status==='active' && RateRules::above((float)$w->daily_rate,RateRules::maximum($set,(string)$w->trade));}]+$this->dw_list($f,$page);
        }elseif($tab==='worker'){
            $w=$this->dw_worker($wid);
            if(!$w)wp_die(esc_html__('Worker not found.','workforce-one'));
            $revealed='';
            if(isset($_GET['reveal']) && wp_verify_nonce(sanitize_text_field(wp_unslash((string)($_GET['_wpnonce']??''))),'ews_dw_reveal_'.$wid))$revealed=$this->dw_nid_reveal($w,'worker profile');
            $data+=['w'=>$w,'revealed'=>$revealed,'can_reveal'=>$this->dw_can_view_ids()&&(bool)$w->nid_enc,'reveal_url'=>wp_nonce_url($this->dw_admin_url(['worker'=>$wid,'reveal'=>1]),'ews_dw_reveal_'.$wid),
                'photo_url'=>$w->photo_key?$this->dw_file_url('worker',$wid):'','gov'=>$w->governorate&&isset(NationalId::GOVERNORATES[$w->governorate])?NationalId::GOVERNORATES[$w->governorate][is_rtl()?0:1]:'',
                'history'=>(array)$wpdb->get_results($wpdb->prepare("SELECT d.location_id,l.name,MIN(d.work_date) first,MAX(d.work_date) last,SUM(CASE d.mark WHEN 'in' THEN 1 WHEN 'half' THEN 0.5 ELSE 0 END) days,SUM(d.amount) amount FROM %i d LEFT JOIN %i l ON l.id=d.location_id WHERE d.worker_id=%d GROUP BY d.location_id,l.name ORDER BY last DESC",$this->dw_t('days'),$this->locations,$wid)),
                'payouts'=>array_map(function($r){$r->url=(int)$r->cancel_slot?$this->dw_pdf_url((int)$r->location_id,(string)$r->period_start,(int)$r->payout_id):$this->dw_payout_url((int)$r->location_id,(string)$r->period_start);return $r;},(array)$wpdb->get_results($wpdb->prepare("SELECT l.*,p.period_start,p.period_end,p.location_id,p.cancel_slot,s.name site_name FROM %i l JOIN %i p ON p.id=l.payout_id LEFT JOIN %i s ON s.id=p.location_id WHERE l.worker_id=%d ORDER BY p.period_start DESC,p.id DESC LIMIT 20",$this->dw_t('lines'),$this->dw_t('payouts'),$this->locations,$wid))),
                'unpaid'=>(float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM %i WHERE worker_id=%d AND payout_id IS NULL",$this->dw_t('days'),$wid)),
                'outstanding'=>(float)($this->dw_outstanding([$wid],current_time('Y-m-d'))[$wid]??0),'site_today'=>$this->dw_worker_site($wid,current_time('Y-m-d'))];
        }elseif($tab==='edit'){
            $data+=['w'=>absint($_GET['edit']??0)?$this->dw_worker(absint($_GET['edit'])):null];
        }elseif($tab==='reports'){
            $to=sanitize_text_field(wp_unslash((string)($_GET['to']??current_time('Y-m-d'))));
            $from=sanitize_text_field(wp_unslash((string)($_GET['from']??current_time('Y-m-01'))));
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from))$from=current_time('Y-m-01');
            if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$to))$to=current_time('Y-m-d');
            if($from>$to)[$from,$to]=[$to,$from];
            $site=absint($_GET['site']??0);
            $data+=['report'=>$this->dw_report($from,$to,$site),'from'=>$from,'to'=>$to,'site'=>$site,
                'export'=>function($fmt)use($from,$to,$site){return wp_nonce_url(add_query_arg(['action'=>'ews_dw_export','format'=>$fmt,'from'=>$from,'to'=>$to,'site'=>$site],admin_url('admin-post.php')),'ews_dw_export');}];
        }elseif($tab==='settings'){
            $locs=(array)$wpdb->get_results($wpdb->prepare("SELECT l.id,l.name,s.location_id is_site,s.project,s.start_date,s.end_date,s.mode,s.period,s.active FROM %i l LEFT JOIN %i s ON s.location_id=l.id WHERE l.active=1 ORDER BY l.name",$this->locations,$this->dw_t('sites')));
            $fm=[];foreach((array)$wpdb->get_results($wpdb->prepare("SELECT * FROM %i",$this->dw_t('foremen'))) as $r)$fm[(int)$r->location_id][]=(int)$r->user_id;
            $data+=['locations'=>$locs,'foremen'=>$fm,'people'=>get_users(['capability__in'=>['ews_dw_foreman','ews_dw_cashier'],'fields'=>['ID','display_name'],'orderby'=>'display_name']),
                'saved'=>isset($_GET['saved']),'roles_url'=>admin_url('admin.php?page=ews31-roles')];
        }elseif($tab==='days'){
            $today=current_time('Y-m-d');
            $day=sanitize_text_field(wp_unslash((string)($_GET['day']??$today)));
            if(!$this->dw_is_date($day) || $day>$today)$day=$today;
            $site=absint($_GET['site']??0);
            if(!$site || !isset($sites[$site]))$site=$sites?(int)array_key_first($sites):0;
            $rows=[];
            if($site){
                foreach($this->dw_site_workers($site,$day) as $w){
                    $d=$w->day&&(int)$w->day->location_id===$site?$w->day:null;
                    $rows[]=['w'=>$w,'day'=>$d,'elsewhere'=>$w->day&&!$d?$this->dw_site((int)$w->day->location_id):null,
                        'pending'=>$d?(bool)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE day_id=%d AND status='pending'",$this->dw_t('changes'),(int)$d->id)):false];
                }
            }
            $sheet=$site?$this->dw_sheet($site,$day):null;
            $data+=['day'=>$day,'site'=>$site,'day_rows'=>$rows,'sheet'=>$sheet,'paid'=>$site?(bool)$this->dw_paid_for($site,$day):false,
                'sheet_by'=>$sheet?(($u=get_userdata((int)$sheet->by_user))?$u->display_name:''):'','today'=>$today];
        }elseif($tab==='changes'){
            $data+=['changes'=>array_map(function($c){
                $p=$c->status==='pending'?$this->dw_paid_for((int)$c->location_id,(string)$c->work_date):null;
                $c->day_paid=(bool)$p;$c->pay_url=$p?$this->dw_payout_url((int)$c->location_id,(string)$p->period_start):'';
                return $c;
            },(array)$wpdb->get_results($wpdb->prepare("SELECT c.*,w.name,l.name site_name FROM %i c LEFT JOIN %i w ON w.id=c.worker_id LEFT JOIN %i l ON l.id=c.location_id ORDER BY c.status='pending' DESC,c.requested_at DESC LIMIT 100",$this->dw_t('changes'),$this->dw_t('workers'),$this->locations)))];
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        $this->print_template('admin/daily-workers',$data);
    }

    public function dw_admin_worker_save(){
        if(!$this->dw_is_manager())wp_die(esc_html__('Access denied','workforce-one'));
        check_admin_referer('ews_dw_admin_worker');
        $this->ensure_dw_schema_once();
        $id=absint($_POST['id']??0);
        $site=absint($_POST['site']??0);
        $r=$this->dw_save_worker($this->dw_input($_POST),$id,true,['site'=>$site && $this->dw_site($site)?$site:0,'sure'=>!empty($_POST['rate_sure'])]);
        if(isset($r['error'])){wp_safe_redirect($this->dw_admin_url(['edit'=>$id,'dw_error'=>$r['error']]+(isset($r['max'])?['dw_ref'=>$r['max']]:[])));exit;}
        $id=(int)$r['id'];
        if(!empty($_FILES['photo']) && (int)($_FILES['photo']['error']??UPLOAD_ERR_NO_FILE)!==UPLOAD_ERR_NO_FILE){ // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- an error code
            [$key,$e]=$this->dw_save_photo($_FILES['photo']); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- dw_save_photo() checks the type, size and content
            if($e===''){
                global $wpdb;$old=$this->dw_worker($id);
                if($old && $wpdb->update($this->dw_t('workers'),['photo_key'=>$key],['id'=>$id])===1)$this->dw_delete_file($old->photo_key);
                elseif($wpdb->last_error!=='')$this->dw_delete_file($key);
            }
        }
        wp_safe_redirect($this->dw_admin_url(['worker'=>$id,'done'=>'saved']));exit;
    }

    /**
     * wp-admin → Days: HR sets a site's day directly, for any earlier day or today (a missed sheet, a
     * mistake found later). No GPS or photo; a reason is required, and every changed worker gets an
     * approved entry in Changes (old → new, by whom, why) and the Audit Log. A paid period stays locked.
     * @param array<int,string> $marks worker id => '' (no record) | in | half | out
     * @param array<int,mixed>  $extra
     * @return array{changed?:int,error?:string}
     */
    private function dw_admin_set_day($location_id,$date,array $marks,array $extra,$reason){ return $this->dw_told(function()use($location_id,$date,$marks,$extra,$reason){return $this->dw_admin_set_day_now($location_id,$date,$marks,$extra,$reason);}); }
    private function dw_admin_set_day_now($location_id,$date,array $marks,array $extra,$reason){
        global $wpdb;
        if(!$this->dw_enabled())return ['error'=>'disabled'];
        if(!$this->dw_is_manager())return ['error'=>'access'];
        $site=$this->dw_site($location_id);
        if(!$site)return ['error'=>'access'];
        if(!$this->dw_is_date($date) || $date>current_time('Y-m-d'))return ['error'=>'date_past'];
        $reason=trim((string)$reason);$workers=$plan=[];$sheet=null;$sheet_id=0;$me=get_current_user_id();$now=current_time('mysql');$change=0;
        $e=$this->dw_money_save(function()use($wpdb,$location_id,$date,$marks,$extra,$reason,&$workers,&$plan,&$sheet){
            if($this->dw_paid_for($location_id,$date))return 'paid';
            $sheet=$this->dw_sheet($location_id,$date);
            if($date===current_time('Y-m-d') && !$sheet)return 'date_today';   // a sheet made here would lock the foreman (and the workers' own Sign In) out
            if($reason==='')return 'reason';
            $workers=$this->dw_site_workers($location_id,$date);$plan=[];
            foreach($marks as $wid=>$mark){
                $wid=(int)$wid;$mark=(string)$mark;
                if(!isset($workers[$wid]) || $mark==='')continue;
                $w=$workers[$wid];
                if($w->day && (int)$w->day->location_id!==(int)$location_id)continue;   // recorded at another site that day
                if(!in_array($mark,PayRules::MARKS,true))return 'mark';
                $x=PayRules::extra($extra[$wid]??0);
                if($x===null)return 'extra';
                if($mark==='out')$x=0.0;
                if($w->day){
                    if($w->day->payout_id)return 'paid';
                    if($mark===(string)$w->day->mark && abs($x-(float)$w->day->extra_hours)<0.01)continue;
                    if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE day_id=%d AND status='pending'",$this->dw_t('changes'),(int)$w->day->id)))return 'pending';
                }
                $plan[$wid]=[$mark,$x];
            }
            return $plan?'':'no_change';
        },function($save)use($wpdb,$location_id,$site,$date,$reason,$me,$now,&$workers,&$plan,&$sheet,&$sheet_id,&$change){
            $save->about('daily_site',(int)$location_id);
            $sheet_id=$sheet?(int)$sheet->id:0;
            if(!$sheet){
                // The day counts as recorded (the app shows it locked), entered by HR: no position, no photo.
                if(!$wpdb->insert($this->dw_t('sheets'),['location_id'=>(int)$location_id,'work_date'=>$date,'by_user'=>$me,'integrity_status'=>'admin','saved_at'=>$now]))return 'save';
                $sheet_id=(int)$wpdb->insert_id;
            }
            foreach($plan as $wid=>[$mark,$x]){
                $w=$workers[$wid];$d=$w->day;
                $rate=$d?(float)$d->daily_rate:(float)$w->daily_rate;$hr=$d?(float)$d->hourly_rate:$this->dw_hourly($w);
                $row=['mark'=>$mark,'extra_hours'=>$x,'amount'=>PayRules::dayAmount($mark,$x,$rate,$hr),'updated_at'=>$now];
                if($d){
                    if($wpdb->update($this->dw_t('days'),$row,['id'=>(int)$d->id,'payout_id'=>null])!==1)return 'save';
                    $day_id=(int)$d->id;
                }else{
                    if(!$wpdb->insert($this->dw_t('days'),$row+['worker_id'=>$wid,'location_id'=>(int)$location_id,'work_date'=>$date,'daily_rate'=>$rate,'hourly_rate'=>$hr,'source'=>'admin','sheet_id'=>$sheet_id,'by_user'=>$me,'created_at'=>$now]))return 'save';
                    $day_id=(int)$wpdb->insert_id;
                }
                if(!$wpdb->insert($this->dw_t('changes'),['day_id'=>$day_id,'worker_id'=>$wid,'location_id'=>(int)$location_id,'work_date'=>$date,
                    'old_mark'=>$d?(string)$d->mark:'','old_extra'=>$d?(float)$d->extra_hours:0,'new_mark'=>$mark,'new_extra'=>$x,'reason'=>mb_substr($reason,0,1000),
                    'status'=>'approved','requested_by'=>$me,'requested_at'=>$now,'decided_by'=>$me,'decided_at'=>$now,'note'=>__('Set directly in wp-admin → Days','workforce-one')]))return 'save';
                $change=(int)$wpdb->insert_id;
            }
            $this->audit('dw_admin_day','daily_site',(int)$location_id,$site->name.' '.$date.': '.count($plan).' workers set in wp-admin — '.$reason);
            return true;
        },function()use($wpdb,&$change,$location_id,$me){return (bool)$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d AND location_id=%d AND decided_by=%d FOR UPDATE",$this->dw_t('changes'),$change,(int)$location_id,$me));});
        return $e!==''?['error'=>$e]:['changed'=>count($plan)];
    }

    public function dw_admin_day_save(){
        if(!$this->dw_is_manager())wp_die(esc_html__('Access denied','workforce-one'));
        check_admin_referer('ews_dw_admin_day');
        $this->ensure_dw_schema_once();
        $site=absint($_POST['site']??0);$day=sanitize_text_field(wp_unslash((string)($_POST['day']??'')));
        $marks=[];$extra=[];
        foreach((array)wp_unslash($_POST['mark']??[]) as $k=>$v)$marks[(int)$k]=sanitize_key((string)$v); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value sanitized here
        foreach((array)wp_unslash($_POST['extra']??[]) as $k=>$v)$extra[(int)$k]=sanitize_text_field((string)$v); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value sanitized here
        $r=$this->dw_admin_set_day($site,$day,$marks,$extra,sanitize_textarea_field(wp_unslash((string)($_POST['reason']??''))));
        $args=['tab'=>'days','site'=>$site,'day'=>$day];
        $args+=isset($r['error'])?['dw_error'=>$r['error']]:['done'=>'day_saved'];
        wp_safe_redirect($this->dw_admin_url($args));exit;
    }

    /** @return string '' or an error code: has_paid (a payout has their name), owed (days not paid yet, or an advance not taken back) */
    private function dw_delete_worker($id){ return $this->dw_told(function()use($id){return $this->dw_delete_worker_now($id);}); }
    private function dw_delete_worker_now($id){
        global $wpdb;
        if(!$this->dw_is_manager())return 'access';
        $w=new \stdClass();
        $e=$this->dw_money_save(function()use($wpdb,$id,&$w){
            $w=$this->dw_worker($id);
            if(!$w)return 'worker';
            if((int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE worker_id=%d",$this->dw_t('lines'),(int)$id)))return 'has_paid';
            $owed=(int)$wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM %i WHERE worker_id=%d AND payout_id IS NULL AND amount>0",$this->dw_t('days'),(int)$id));
            return $owed || ($this->dw_outstanding([(int)$id],'9999-12-31')[(int)$id]??0)>0?'owed':'';
        },function($save)use($wpdb,$id,&$w){
            $save->about('daily_worker',(int)$id);
            foreach(['days','moves','advances','changes'] as $t)if($wpdb->delete($this->dw_t($t),['worker_id'=>(int)$id])===false)return 'save';
            if($wpdb->delete($this->dw_t('workers'),['id'=>(int)$id])!==1)return 'save';
            $this->audit('dw_worker_delete','daily_worker',(int)$id,$w->name.' deleted with the national ID');
            return true;
        },function()use($wpdb,$id){return !$wpdb->get_var($wpdb->prepare("SELECT id FROM %i WHERE id=%d FOR UPDATE",$this->dw_t('workers'),(int)$id));});
        if($e==='')$this->dw_delete_file($w->photo_key);
        return $e;
    }

    public function dw_worker_delete(){
        if(!$this->dw_is_manager())wp_die(esc_html__('Access denied','workforce-one'));
        $id=absint($_POST['id']??0);
        check_admin_referer('ews_dw_worker_delete_'.$id);
        $this->ensure_dw_schema_once();
        if(!$this->dw_worker($id)){wp_safe_redirect($this->dw_admin_url());exit;}
        $e=$this->dw_delete_worker($id);
        wp_safe_redirect($this->dw_admin_url($e!==''?['worker'=>$id,'dw_error'=>$e]:['done'=>'deleted']));exit;
    }

    public function dw_settings_save(){
        if(!$this->dw_is_manager())wp_die(esc_html__('Access denied','workforce-one'));
        check_admin_referer('ews_dw_settings');
        $this->dw_on=$this->services()->wholeSave()->connection();   // until the end of this request: what the form leaves as it is comes from what is read here
        $this->ensure_dw_schema_once();
        $post=[];
        foreach(['dw_mode','dw_period','dw_hourly_rate','dw_week_start','dw_photo','dw_self_decide','dw_self_decide_shown'] as $k)$post[$k]=sanitize_text_field(wp_unslash((string)($_POST[$k]??'')));
        $post['dw_self_decide_kept']=(int)$this->dw_settings()['self_decide'];   // a form without the field keeps the saved value
        foreach(['dw_trades','dw_subcontractors'] as $k)$post[$k]=sanitize_textarea_field(wp_unslash((string)($_POST[$k]??'')));
        foreach(['dw_trade','dw_max','dw_rest_days'] as $k)if(isset($_POST[$k]) && is_array($_POST[$k]))$post[$k]=array_map(static function($v){return is_scalar($v)?sanitize_text_field((string)$v):'';},wp_unslash($_POST[$k])); // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- each value sanitized here
        foreach(['dw_max_other','dw_rest_shown'] as $k)if(isset($_POST[$k]))$post[$k]=sanitize_text_field(wp_unslash((string)$_POST[$k]));
        [$s,$err]=DailyWorkerSettings::fromPost($post,$this->dw_settings());
        if($err!==''){wp_safe_redirect($this->dw_admin_url(['tab'=>'settings','dw_error'=>$err==='rate'?'hourly':($err==='trades'?'trade':($err==='max'?'rate_rule':'save'))]));exit;}
        global $wpdb;$now=current_time('mysql');$sites=[];
        $reads=$this->services()->completeDailyRead();
        [$valid,$there,$allowed]=$reads->run(function()use($wpdb){return [array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT id FROM %i WHERE active=1",$this->locations))),array_map('intval',(array)$wpdb->get_col($wpdb->prepare("SELECT location_id FROM %i",$this->dw_t('sites')))),
            array_map('intval',wp_list_pluck(get_users(['capability__in'=>['ews_dw_foreman','ews_dw_cashier'],'fields'=>['ID']]),'ID'))];});
        if($reads->failed()){wp_safe_redirect($this->dw_admin_url(['tab'=>'settings','dw_error'=>'save']));exit;}
        foreach((array)($_POST['sites']??[]) as $loc=>$row){ // phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized,WordPress.Security.ValidatedSanitizedInput.MissingUnslash -- each field is unslashed and sanitized by $g below
            $loc=(int)$loc;
            if(!in_array($loc,$valid,true) || !is_array($row))continue;
            $g=function($k)use($row){return sanitize_text_field(wp_unslash((string)($row[$k]??'')));};
            $on=!empty($row['on']);
            $exists=in_array($loc,$there,true);
            if(!$on && !$exists)continue;
            $date=function($v){return preg_match('/^\d{4}-\d{2}-\d{2}$/',$v)?$v:null;};
            $data=['project'=>$g('project')!==''?mb_substr($g('project'),0,190):null,'start_date'=>$date($g('start')),'end_date'=>$date($g('end')),
                'mode'=>in_array($g('mode'),DailyWorkerSettings::MODES,true)?$g('mode'):'','period'=>in_array($g('period'),DailyWorkerSettings::PERIODS,true)?$g('period'):'','active'=>$on?1:0];
            $sites[$loc]=[$exists?$data:$data+['location_id'=>$loc,'created_at'=>$now],$exists,array_intersect(array_unique(array_map('intval',(array)($row['foremen']??[]))),$allowed)];
        }
        if(!$this->dw_settings_write($s,$sites)){wp_safe_redirect($this->dw_admin_url(['tab'=>'settings','dw_error'=>'save']));exit;}
        wp_safe_redirect($this->dw_admin_url(['tab'=>'settings','saved'=>1]));exit;
    }

    /**
     * The rules, the sites and their people are saved together or not at all (3.31.236), as payroll_rules_write().
     * @param array<string,mixed> $s DailyWorkerSettings::fromPost() @param array<int,array{0:array<string,mixed>,1:bool,2:array<int,int>}> $sites [the row, it is there already, its people] by location
     */
    private function dw_settings_write(array $s,array $sites){
        global $wpdb;$save=$this->services()->wholeSave();
        $forget=function(){wp_cache_delete('ews_dw_settings','options');wp_cache_delete('notoptions','options');$this->dw_site_cache=[];};
        $reads=$this->services()->completeDailyRead();
        $raw=$reads->run(function()use($forget){$forget();return get_option('ews_dw_settings',null);});   // update_option() saves nothing when it believes that the value is there already
        if($reads->failed())return false;
        $was=DailyWorkerSettings::config($raw);$new=DailyWorkerSettings::config($s);
        $r=$save->run(function()use($wpdb,$save,$s,$sites,$was,$new,$forget){
            $save->about('settings',0);
            update_option('ews_dw_settings',$s,false);
            $forget();
            if($this->dw_settings()!=$new)return 'save';   // as the table has it: the database may have refused it, and update_option() answers the same when nothing changed
            foreach($sites as $loc=>[$row,$exists,$people]){
                if($exists?$wpdb->update($this->dw_t('sites'),$row,['location_id'=>$loc])===false:!$wpdb->insert($this->dw_t('sites'),$row))return 'save';
                if($wpdb->delete($this->dw_t('foremen'),['location_id'=>$loc])===false)return 'save';
                foreach($people as $uid)if(!$wpdb->insert($this->dw_t('foremen'),['location_id'=>$loc,'user_id'=>$uid]))return 'save';
            }
            $this->audit('dw_settings','settings',0,'mode='.$s['mode'].';period='.$s['period'].';photo='.$s['photo']);
            $said=RateRules::rulesText($was,$new);
            if($said!=='')$this->audit('dw_rate_rules','settings',0,$said);
            return true;
        },null,$this->dw_on?:$save->connection());
        $forget();
        if($r===true)return true;
        // A settings table that keeps no transactions (MyISAM) still has the new one: put back here.
        if(!$save->uncertain() && $was!=$new && $this->dw_settings()==$new){
            if($raw===null)delete_option('ews_dw_settings');else update_option('ews_dw_settings',$raw,false);
            $forget();
        }
        return false;
    }

    /* ------------------------------------------------------------------ reports */

    /** @return array<string,mixed> */
    private function dw_report($from,$to,$site=0){
        global $wpdb;
        $d=$this->dw_t('days');$w=$this->dw_t('workers');
        $siteSql=$site?$wpdb->prepare(' AND d.location_id=%d',$site):'';
        $range=$wpdb->prepare('d.work_date BETWEEN %s AND %s',$from,$to).$siteSql;
        $daysExpr="SUM(CASE d.mark WHEN 'in' THEN 1 WHEN 'half' THEN 0.5 ELSE 0 END)";
        $by=function($group,$label)use($wpdb,$d,$w,$range,$daysExpr){
            // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function; column names and expressions come from fixed lists in the code
            return (array)$wpdb->get_results("SELECT {$group} k,{$label} label,SUM(d.amount) amount,{$daysExpr} days,COUNT(DISTINCT d.worker_id) workers FROM {$d} d JOIN {$w} w ON w.id=d.worker_id LEFT JOIN {$this->locations} l ON l.id=d.location_id WHERE {$range} GROUP BY {$group},{$label} ORDER BY amount DESC");
            // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        };
        $bySite=$by('d.location_id','l.name');
        foreach($bySite as $r){$s=$this->dw_site((int)$r->k);$r->project=$s&&$s->project?(string)$s->project:'';}
        $byTrade=$by('w.trade','w.trade');
        $bySub=$by('w.subcontractor','w.subcontractor');
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function
        $total=(float)$wpdb->get_var("SELECT COALESCE(SUM(d.amount),0) FROM {$d} d WHERE {$range}");
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
        // The project so far: the chosen site, else the one that cost most in the period.
        $heroSite=$site?:($bySite?(int)$bySite[0]->k:0);
        $hero=$heroSite?(float)$wpdb->get_var($wpdb->prepare("SELECT COALESCE(SUM(amount),0) FROM %i WHERE location_id=%d",$d,$heroSite)):0.0;
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function
        $owed=(float)$wpdb->get_var("SELECT COALESCE(SUM(d.amount),0) FROM {$d} d WHERE d.payout_id IS NULL".$siteSql);
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        // Workers per site and day (the last 31 days of the range).
        $gridFrom=max($from,gmdate('Y-m-d',strtotime($to.' -30 days')));
        $grid=[];
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function
        foreach((array)$wpdb->get_results($wpdb->prepare("SELECT d.location_id,d.work_date,COUNT(*) n FROM {$d} d WHERE d.mark<>'out' AND d.work_date BETWEEN %s AND %s".$siteSql." GROUP BY d.location_id,d.work_date",$gridFrom,$to)) as $r)$grid[(int)$r->location_id][(string)$r->work_date]=(int)$r->n;
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        $dates=[];for($t=strtotime($gridFrom);$t<=strtotime($to);$t+=86400)$dates[]=gmdate('Y-m-d',$t);
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function; column names and expressions come from fixed lists in the code
        $unpaid=(array)$wpdb->get_results("SELECT d.worker_id,w.name,w.trade,SUM(d.amount) amount,{$daysExpr} days FROM {$d} d JOIN {$w} w ON w.id=d.worker_id WHERE d.payout_id IS NULL AND d.amount>0".$siteSql." GROUP BY d.worker_id,w.name,w.trade ORDER BY amount DESC LIMIT 200");
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        $out=$this->dw_outstanding(array_map(function($r){return (int)$r->worker_id;},$unpaid),current_time('Y-m-d'));
        foreach($unpaid as $r){$r->advance=min(max(0,(float)($out[(int)$r->worker_id]??0)),(float)$r->amount);$r->net=(float)$r->amount-$r->advance;}
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function; column names and expressions come from fixed lists in the code
        return ['by_site'=>$bySite,'by_trade'=>$byTrade,'by_sub'=>$bySub,'total'=>$total,'hero'=>$hero,'hero_site'=>$heroSite?$this->dw_site($heroSite):null,'owed'=>$owed,
            'grid'=>$grid,'dates'=>$dates,'unpaid'=>$unpaid,'days'=>(float)$wpdb->get_var("SELECT COALESCE({$daysExpr},0) FROM {$d} d WHERE {$range}")];
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared
    }

    /** Excel (several sheets), PDF, or the social insurance report for the accountant (CSV). */
    public function dw_export(){
        if(!$this->dw_is_manager())wp_die(esc_html__('Access denied','workforce-one'));
        check_admin_referer('ews_dw_export');
        global $wpdb;
        $from=sanitize_text_field(wp_unslash((string)($_GET['from']??'')));$to=sanitize_text_field(wp_unslash((string)($_GET['to']??'')));
        if(!preg_match('/^\d{4}-\d{2}-\d{2}$/',$from)||!preg_match('/^\d{4}-\d{2}-\d{2}$/',$to))wp_die('Invalid dates.');
        $site=absint($_GET['site']??0);$fmt=sanitize_key($_GET['format']??'xlsx');
        $siteSql=$site?$wpdb->prepare(' AND d.location_id=%d',$site):'';
        if($fmt==='insurance'){
            // National IDs in full only for users who may see them; the export itself is audited.
            $full=$this->dw_can_view_ids();
            // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function
            $rows=(array)$wpdb->get_results($wpdb->prepare("SELECT DATE_FORMAT(d.work_date,'%%Y-%%m') month,w.*,SUM(CASE d.mark WHEN 'in' THEN 1 WHEN 'half' THEN 0.5 ELSE 0 END) days,SUM(d.amount) amount FROM {$this->dw_t('days')} d JOIN {$this->dw_t('workers')} w ON w.id=d.worker_id WHERE d.work_date BETWEEN %s AND %s".$siteSql." AND d.mark<>'out' GROUP BY month,w.id ORDER BY month,w.name",$from,$to));
            // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a stream (php://temp or php://output) for the download; WP_Filesystem works on whole files and has no streams
            $f=fopen('php://temp','w+');
            fputcsv($f,\WorkforceOne\Support\Csv::row(['Month','Worker','Code','National ID','Birth date','Trade','Days','Amount']));
            $key=$this->dw_key('nid-seal');
            foreach($rows as $r){
                $nid=$full&&$r->nid_enc?(string)NationalId::open((string)$r->nid_enc,$key):$this->dw_nid_masked($r);
                fputcsv($f,\WorkforceOne\Support\Csv::row([$r->month,$r->name,$this->dw_code($r->id),$nid,(string)$r->birth_date,$this->dw_trade_label($r->trade),(float)$r->days,round((float)$r->amount,2)]));
            }
            // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- a stream (php://temp or php://output) for the download; WP_Filesystem works on whole files and has no streams
            rewind($f);$csv=(string)stream_get_contents($f);fclose($f);
            $this->audit('dw_insurance_export','daily_workers',0,'Insurance report '.$from.' – '.$to.($full?' with full national IDs':' with masked national IDs'));
            Download::send("\xEF\xBB\xBF".$csv,'text/csv; charset=utf-8','daily-workers-insurance-'.$from.'-'.$to.'.csv');
        }
        $r=$this->dw_report($from,$to,$site);
        $num=function($v){return round((float)$v,2);};
        $sheets=[
            [__('By site','workforce-one'),[__('Site','workforce-one'),__('Project','workforce-one'),__('Workers','workforce-one'),__('Days','workforce-one'),__('Amount','workforce-one')],array_map(function($x)use($num){return [(string)$x->label,(string)$x->project,(int)$x->workers,$num($x->days),$num($x->amount)];},$r['by_site']),[30,26,10,10,14]],
            [__('By trade','workforce-one'),[__('Trade','workforce-one'),__('Workers','workforce-one'),__('Days','workforce-one'),__('Amount','workforce-one')],array_map(function($x)use($num){return [$this->dw_trade_label($x->label)?:'—',(int)$x->workers,$num($x->days),$num($x->amount)];},$r['by_trade']),[26,10,10,14]],
            [__('By subcontractor','workforce-one'),[__('Subcontractor','workforce-one'),__('Workers','workforce-one'),__('Days','workforce-one'),__('Amount','workforce-one')],array_map(function($x)use($num){return [(string)$x->label?:__('None (direct)','workforce-one'),(int)$x->workers,$num($x->days),$num($x->amount)];},$r['by_sub']),[26,10,10,14]],
            [__('Unpaid','workforce-one'),[__('Worker','workforce-one'),__('Trade','workforce-one'),__('Days','workforce-one'),__('Amount','workforce-one'),__('Advance','workforce-one'),__('Net','workforce-one')],array_map(function($x)use($num){return [(string)$x->name,$this->dw_trade_label($x->trade),$num($x->days),$num($x->amount),$num($x->advance),$num($x->net)];},$r['unpaid']),[26,18,10,14,12,14]],
        ];
        // phpcs:disable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared -- table names are the plugin's own, built from $wpdb->prefix; the SQL is fixed text and prepare() fragments built in this function
        $days=(array)$wpdb->get_results($wpdb->prepare("SELECT d.*,w.name,w.trade,l.name site FROM {$this->dw_t('days')} d JOIN {$this->dw_t('workers')} w ON w.id=d.worker_id LEFT JOIN {$this->locations} l ON l.id=d.location_id WHERE d.work_date BETWEEN %s AND %s".$siteSql." ORDER BY d.work_date,l.name,w.name",$from,$to));
        // phpcs:enable PluginCheck.Security.DirectDB.UnescapedDBParameter,WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared
        $sheets[]=[__('Days','workforce-one'),[__('Date','workforce-one'),__('Site','workforce-one'),__('Worker','workforce-one'),__('Trade','workforce-one'),__('Attendance','workforce-one'),__('Extra h','workforce-one'),__('Amount','workforce-one'),__('Paid','workforce-one')],
            array_map(function($x)use($num){return [(string)$x->work_date,(string)$x->site,(string)$x->name,$this->dw_trade_label($x->trade),$this->dw_mark_label($x->mark),$num($x->extra_hours),$num($x->amount),$x->payout_id?__('Yes','workforce-one'):__('No','workforce-one')];},$days),[12,26,24,18,12,8,12,8]];
        $this->audit('dw_report_export','daily_workers',0,'Daily workers report '.$from.' – '.$to.' ('.$fmt.')');
        if($fmt==='pdf'){
            $font=\WorkforceOne\Pdf\TrueTypeFont::fromFile(dirname(__DIR__).'/assets/vendor/dejavu/DejaVuSans.ttf');
            Download::send($this->dw_report_pdf($font,$r,$from,$to),'application/pdf','daily-workers-'.$from.'-'.$to.'.pdf');
        }
        if(!class_exists('ZipArchive'))wp_die('The PHP ZipArchive extension is required for Excel export.');
        Download::send($this->payroll_xlsx($sheets),'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet','daily-workers-'.$from.'-'.$to.'.xlsx');
    }

    /** The report as a PDF: the totals and the cost tables. @param array<string,mixed> $r */
    private function dw_report_pdf($font,array $r,$from,$to){
        $doc=new \WorkforceOne\Pdf\Document($font,['Title'=>__('Daily workers reports','workforce-one')]);
        $rtl=is_rtl();$L=32.0;$R=563.0;
        $x=function($side)use($rtl,$L,$R){return ($side==='start')===!$rtl?$L:$R;};
        $al=function($side)use($rtl){return ($side==='start')===!$rtl?'left':'right';};
        $doc->addPage();$y=48.0;
        $doc->text($x('start'),$y,__('Daily workers reports','workforce-one'),18,$al('start'),[0.07,0.09,0.2],true);$y+=20;
        $doc->text($x('start'),$y,$this->dw_period_text($from,$to),10,$al('start'),[0.4,0.42,0.5]);$y+=26;
        $kp=[[__('Labour cost in the period','workforce-one'),$this->dw_money($r['total'])],[__('Owed, not paid yet','workforce-one'),$this->dw_money($r['owed'])]];
        if($r['hero_site'])$kp[]=[sprintf(/* translators: %s: site */__('%s: labour so far','workforce-one'),$r['hero_site']->project?:$r['hero_site']->name),$this->dw_money($r['hero'])];
        foreach($kp as [$k,$v]){$doc->text($x('start'),$y,$k,10,$al('start'),[0.4,0.42,0.5]);$doc->text($x('end'),$y,$v,11,$al('end'),[0.07,0.09,0.2],true);$y+=18;}
        foreach([[__('By project / site','workforce-one'),$r['by_site']],[__('By trade','workforce-one'),$r['by_trade']],[__('By subcontractor','workforce-one'),$r['by_sub']]] as [$title,$rows]){
            $y+=16;
            if($y>760){$doc->addPage();$y=48.0;}
            $doc->text($x('start'),$y,$title,12,$al('start'),[0.07,0.09,0.2],true);$y+=8;
            foreach($rows as $row){
                $y+=18;
                if($y>800){$doc->addPage();$y=48.0;}
                $label=(string)$row->label;
                if($title===__('By trade','workforce-one'))$label=$this->dw_trade_label($label);
                if($label==='')$label=$title===__('By subcontractor','workforce-one')?__('None (direct)','workforce-one'):'—';
                $doc->text($x('start'),$y,$label,10,$al('start'));
                $doc->text($x('end'),$y,$this->dw_money($row->amount).'  ·  '.$this->dw_days_text($row->days),10,$al('end'));
                $doc->line($L,$y+6,$R,$y+6,[0.9,0.91,0.95]);
            }
        }
        $doc->text($L,822,'Workforce One · '.current_time('Y-m-d H:i'),7.5,'left',[0.4,0.42,0.5]);
        return $doc->output();
    }

    /* ------------------------------------------------------------------ API (native, token) */

    private function dw_api_guard(){
        if(!$this->dw_enabled())return $this->api_fail(\WorkforceOne\Api\ErrorMap::FORBIDDEN,['reason'=>'disabled']);
        if(!$this->dw_is_manager() && !$this->dw_is_foreman() && !$this->dw_is_cashier())return $this->api_fail(\WorkforceOne\Api\ErrorMap::FORBIDDEN,['reason'=>'access']);
        $this->ensure_dw_schema_once();
        return null;
    }

    /** @param int|float|null $ref what the message names (a maximum) @param array<string,mixed> $more */
    private function dw_api_error($code,$ref=null,array $more=[]){
        $status=$code==='access'?\WorkforceOne\Api\ErrorMap::FORBIDDEN:\WorkforceOne\Api\ErrorMap::VALIDATION_FAILED;
        return $this->api_fail($status,['reason'=>$code,'message'=>$this->dw_error_message($code,$ref??'')]+$more);
    }

    public function api_dw_sites($request){
        if($e=$this->dw_api_guard())return $e;
        $date=current_time('Y-m-d');$out=[];
        foreach($this->dw_my_site_ids() as $id){
            $s=$this->dw_site($id);
            if(!$s)continue;
            $out[]=['id'=>$id,'name'=>(string)$s->name,'project'=>(string)$s->project,'mode'=>$s->eff_mode,'period'=>$s->eff_period,'workers_today'=>count($this->dw_site_workers($id,$date)),
                'recorded_today'=>(bool)$this->dw_sheet($id,$date),'latitude'=>(float)$s->latitude,'longitude'=>(float)$s->longitude,'radius'=>(int)$s->radius];
        }
        return $this->api_ok(['date'=>$date,'sites'=>$out,'settings'=>['photo_required'=>(bool)$this->dw_settings()['photo'],'trades'=>$this->dw_settings()['trades'],'subcontractors'=>$this->dw_settings()['subcontractors'],
            'max_daily_rates'=>(object)$this->dw_settings()['max_rates'],'max_daily_rate_other'=>$this->dw_settings()['max_rate_other']>0?(float)$this->dw_settings()['max_rate_other']:null]]);
    }

    public function api_dw_day($request){
        if($e=$this->dw_api_guard())return $e;
        $id=absint($request['id']);
        if(!$this->dw_site($id) || !in_array($id,$this->dw_my_site_ids(),true))return $this->dw_api_error('access');
        $date=current_time('Y-m-d');$sheet=$this->dw_sheet($id,$date);$rows=[];
        foreach($this->dw_site_workers($id,$date) as $w){
            $d=$w->day&&(int)$w->day->location_id===$id?$w->day:null;
            $rows[]=['id'=>(int)$w->id,'code'=>$this->dw_code($w->id),'name'=>(string)$w->name,'trade'=>$this->dw_trade_label($w->trade),'daily_rate'=>(float)$w->daily_rate,'hourly_rate'=>$this->dw_hourly($w),
                'mark'=>$d?(string)$d->mark:null,'extra_hours'=>$d?(float)$d->extra_hours:0.0,'source'=>$d?(string)$d->source:null,'recorded_elsewhere'=>$w->day&&!$d];
        }
        return $this->api_ok(['date'=>$date,'locked'=>(bool)$sheet,'saved_at'=>$sheet?(string)$sheet->saved_at:null,'workers'=>$rows]);
    }

    public function api_dw_day_save($request){
        if($e=$this->dw_api_guard())return $e;
        $p=(array)$request->get_params();
        $marks=[];$extra=[];
        foreach((array)($p['marks']??[]) as $wid=>$m)$marks[(int)$wid]=sanitize_key((string)$m);
        foreach((array)($p['extra']??[]) as $wid=>$x)$extra[(int)$wid]=sanitize_text_field((string)$x);
        $files=$request->get_file_params();
        $r=$this->dw_save_sheet(absint($request['id']),$marks,$extra,$this->dw_position($p),$files['photo']??null);
        if(isset($r['error']))return $this->dw_api_error($r['error']);
        return $this->api_ok(['sheet_id'=>(int)$r['id']],201);
    }

    public function api_dw_worker_add($request){
        if($e=$this->dw_api_guard())return $e;
        $r=$this->dw_quick_add(absint($request['id']),$this->dw_input((array)$request->get_params()));
        if(isset($r['error']))return $this->dw_api_error($r['error'],$r['max']??null);
        $w=$this->dw_worker((int)$r['id']);
        return $this->api_ok(['worker'=>['id'=>(int)$w->id,'code'=>$this->dw_code($w->id),'name'=>(string)$w->name,'national_id'=>$this->dw_nid_masked($w)?:null]],201);
    }

    public function api_dw_payout($request){
        if($e=$this->dw_api_guard())return $e;
        $id=absint($request['id']);
        if(!$this->dw_site($id) || !$this->dw_can_pay($id))return $this->dw_api_error('access');
        $start=sanitize_text_field((string)($request->get_param('start')?:current_time('Y-m-d')));
        if(!$this->dw_is_date($start))$start=current_time('Y-m-d');
        $p=$this->dw_payout($id,$start);
        if($p['unread'])return $this->dw_api_error('unread');
        return $this->api_ok(['start'=>$p['start'],'end'=>$p['end'],'paid'=>(bool)$p['paid'],'amount'=>$p['amount'],'advance'=>$p['advance'],'net'=>$p['net'],
            'lines'=>array_values(array_map(function($l){return ['worker_id'=>(int)$l['worker_id'],'name'=>$l['name'],'days'=>$l['days'],'extra_hours'=>$l['extra_hours'],'amount'=>$l['amount'],'advance'=>$l['advance'],'net'=>$l['net']];},$p['lines'])),
            'payout_id'=>$p['paid']?(int)$p['paid']->id:null,'check'=>$this->dw_api_check($p)]);
    }

    /** What is missing from a payout, for a client that asks its person before paying. @param array<string,mixed> $p dw_payout() @return array<string,mixed> */
    private function dw_api_check(array $p){
        $days=$changes=[];
        foreach($p['items'] as $i){
            if($i['kind']==='waiting')$changes[]=['id'=>(int)$i['change'],'date'=>$i['date'],'worker_id'=>(int)($i['workers'][0]??0)];
            else $days[]=['date'=>$i['date'],'kind'=>$i['kind'],'count'=>count($i['workers'])];
        }
        return ['needed'=>\WorkforceOne\DailyWorkers\PayoutCheck::needsYes($p['items']),'seal'=>$p['seal'],'days'=>$days,'changes'=>$changes];
    }

    public function api_dw_payout_paid($request){
        if($e=$this->dw_api_guard())return $e;
        $files=$request->get_file_params();
        $id=absint($request['id']);$start=sanitize_text_field((string)$request->get_param('start'));
        $r=$this->dw_mark_paid($id,$start,$files['photo']??null,sanitize_key((string)$request->get_param('seal')),rest_sanitize_boolean($request->get_param('sure')??false));
        if(isset($r['error'])){
            // What is missing now: the client shows it and sends the payment again with its seal and sure=true.
            if(in_array($r['error'],['ask','changed'],true)){$p=$this->dw_payout($id,$start);return $this->dw_api_error($r['error']==='ask'?'confirm_needed':'changed',null,$p['unread']?[]:['check'=>$this->dw_api_check($p)]);}
            return $this->dw_api_error($r['error']);
        }
        return $this->api_ok(['payout_id'=>(int)$r['id']],201);
    }
}
