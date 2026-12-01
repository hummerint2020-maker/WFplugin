<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\Schedule\WeekLock;
use WorkforceOne\Settings\WeekLockSettings;

/**
 * Week lock (3.31.121, Feature Configuration → Week lock, off by default; docs/tasks/week-lock.md).
 *
 * From a weekly cutoff (site time) the coming week's schedule is final and stays final: the Attendance grid, the single-day
 * handler and the CSV import no longer change a final week, except for people with "Edit a locked week" (every such
 * change is in the Audit Log). Leave, leave cancellations and swaps are still requested, approved and applied as usual
 * (owner decision): their writes into a final week are only recorded. Attendance itself is not locked. Employees see
 * "Final" on the week and are told at the cutoff. When the switch is off nothing here runs a query or changes a page.
 *
 * Rules: src/Schedule/WeekLock.php; settings: src/Settings/WeekLockSettings.php. Behaviour: tests/e2e_week_lock.py.
 */
trait EWS_Week_Lock_Trait {

    private function week_lock_enabled(){ return (bool)$this->option('ews_feature_week_lock'); }

    private function week_lock_settings(){ return WeekLockSettings::config(get_option('ews_week_lock',[])); }

    /** One instant per request, so one save is judged against one time. */
    private function week_lock_now(){
        static $now=null;
        return $now??($now=current_time('mysql'));
    }

    /** Is the day in a final week? Always false when the switch is off. */
    private function week_lock_is_locked($date){
        if(!$this->week_lock_enabled())return false;
        $start=WeekLock::weekStart((string)$date,$this->working_days());
        $cfg=$this->week_lock_settings();
        return WeekLock::isLocked($start,$this->week_lock_now(),(int)$cfg['cutoff_day'],(string)$cfg['cutoff_time']);
    }

    private function week_lock_can_override(){ return $this->can('ews_week_lock_override'); }

    /**
     * A person's edit of a schedule day: '' (the week is open, or the switch is off), 'override' (final, and they may
     * still change it: audit it) or 'locked' (refused).
     */
    private function week_lock_refusal($date){
        if(!$this->week_lock_is_locked($date))return '';
        return $this->week_lock_can_override()?'override':'locked';
    }

    /** An edit of a final week by someone allowed to: one Audit Log row. */
    private function week_lock_audit_edit($employee_id,$date,$source,$old,$new){
        $this->audit('schedule_locked_edit','employee',(int)$employee_id,sprintf('%s | %s | %s → %s (final week)',$date,$source,$old!==null&&$old!==''?$old:'Not Set',$new));
    }

    /** Refused edits of a final week: one row per request, not per day. */
    private function week_lock_audit_refused($count,$source){
        if($count>0)$this->audit('schedule_locked_refused','schedule',0,$count.' day(s) not saved ('.$source.'): the week is final');
    }

    /**
     * An approved request wrote these days (leave, its cancellation, a swap): applied as usual, and the days that are in a
     * final week recorded once. $changes (3.31.175): date => [from, to], written into the row ("d: A → B") only while AI on reports
     * asks about the schedule (docs/tasks/ai-reports-2.md §4, G2); otherwise the row is as before.
     * @param string[] $dates @param array<string,array{0:string,1:string}> $changes
     */
    private function week_lock_record_request($employee_id,array $dates,$source,$ref,array $changes=[]){
        if(!$this->week_lock_enabled()||!$dates)return;
        $locked=array_values(array_filter(array_unique($dates),function($d){return $this->week_lock_is_locked($d);}));
        if(!$locked)return;
        $list=$changes&&$this->week_lock_changes_on()?\WorkforceOne\Ai\ScheduleFacts::recordList($locked,$changes):implode(', ',$locked);
        $this->audit('schedule_locked_by_'.$source,'employee',(int)$employee_id,$ref.' | '.$list.' (final week)');
    }

    /** Whether the changes to a final week are recorded in full (3.31.175): AI on reports asks about the schedule. */
    private function week_lock_changes_on(){
        return (bool)$this->option('ews_feature_ai_reports')&&\WorkforceOne\Settings\AiSettings::config(get_option('ews_ai_reports',[]))['schedule'];
    }

    /**
     * What a page shows for the week starting $week_start, or null when the switch is off.
     * @return array{locked:bool,since:string,override:bool,soon:string,banner:array{title:?string,text:?string}}|null since: when it
     *         became final; soon: today's cutoff that will make it final (empty otherwise); banner: the custom final-week banner in
     *         the person's language (3.31.169), each part null for the default text
     */
    private function week_lock_view($week_start){
        if(!$this->week_lock_enabled())return null;
        $cfg=$this->week_lock_settings();
        $start=WeekLock::weekStart((string)$week_start,$this->working_days());
        $from=WeekLock::lockedFrom($start,(int)$cfg['cutoff_day'],(string)$cfg['cutoff_time']);
        $now=$this->week_lock_now();
        $locked=$from!==''&&strcmp($now,$from)>=0;
        $soon=!$locked&&$from!==''&&substr($from,0,10)===substr($now,0,10)?$from:'';
        $banner=$locked?WeekLockSettings::banner($cfg,strpos((string)determine_locale(),'ar')===0?'ar':'en',$this->week_lock_when($from)):['title'=>null,'text'=>null];
        return ['locked'=>$locked,'since'=>$locked?$from:'','override'=>$locked&&$this->week_lock_can_override(),'soon'=>$soon,'banner'=>$banner];
    }

    /** "Thu 8 Oct, 5:00 PM" */
    private function week_lock_when($at){ return date_i18n(__('D j M, g:i A','workforce-one'),strtotime((string)$at)); }

    /** The next cutoff, for the settings page. @return array{week:string,at:string} */
    private function week_lock_next(){
        $cfg=$this->week_lock_settings();
        return WeekLock::next($this->week_lock_now(),$this->working_days(),(int)$cfg['cutoff_day'],(string)$cfg['cutoff_time']);
    }

    /* ------------------------------------------------------------------ the cutoff notification */

    /** Every five minutes (WP-Cron): once per cutoff, tell everyone with a schedule that week (WeekLockService, 3.31.127). */
    public function week_lock_tick(){
        if(!$this->week_lock_enabled())return;
        if($this->sc_enabled())$this->sc_expire_tick();   // schedule change requests (3.31.169): expired, or their payroll month closed
        $week=$this->services()->weekLock()->dueWeek($this->week_lock_settings(),$this->week_lock_now(),$this->working_days());
        if($week!=='')$this->week_lock_notify($week);
    }

    /** "Next week's schedule is final", with each person's days. @return int people told */
    private function week_lock_notify($week_start){
        [$dates]=$this->week_dates_configured($week_start);
        if(!$dates)return 0;
        $users=[];
        foreach($this->people_active_users() as $e)$users[(int)$e->id]=(int)$e->wp_user_id;
        return $this->services()->weekLock()->notifyWeek($dates,$users,add_query_arg(['ews_view'=>'schedule','week'=>$dates[0]],$this->app_home_url()));
    }
}
