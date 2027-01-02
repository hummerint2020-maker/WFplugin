<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\DayOffWork\DayOffRules;
use WorkforceOne\DayOffWork\DayOffSettings;
use WorkforceOne\DayOffWork\SubstituteDayService;
use WorkforceOne\Requests\Hub;

/**
 * Work on a day off (3.31.237, docs/tasks/work-on-day-off.md, mockups docs/mockups/work-on-day-off/). Off by default (Feature Configuration →
 * Requests & approvals). An employee asks to work on a day off or a public holiday, or the manager asks and the employee agrees; once approved,
 * Sign In opens for that person on that day only, and the day earns what the company chose: money (the day-off rate of Payroll) or a whole
 * substitute day. Controllers, the words and the plugin's side of the ports only: the rules are in src/DayOffWork/, the SQL in its stores;
 * what the pages show is in trait-day-off-views.php. Behaviour: tests/e2e_day_off_work.py.
 *
 * Two switches, both loaded with the options (no query): the feature, and "used once" (a request was made), which keeps an approved day, its
 * reports and the earned days working after the feature is switched off.
 */
trait EWS_Day_Off_Work_Trait {

    /** @var array<string,?object> "employee|date" => the approved request, read once in a request */
    private $dow_on_cache=[];
    /** @var array<string,array<string,object>> "Y-m" => "employee|date" => the approved request, for the lists of many people */
    private $dow_month_cache=[];

    /** The feature is on. */
    private function dow_enabled(){ $all=wp_load_alloptions(); return !empty($all['ews_feature_day_off_work']); }

    /** A request was made once on this site. */
    private function dow_used(){ $all=wp_load_alloptions(); return !empty($all['ews_day_off_work_ever']); }

    /** @return array{reward:string,min_hours:float,expire_days:int,holidays:int,manager_asks:int} */
    private function dow_settings(){ return DayOffSettings::config($this->option('ews_day_off_work')); }

    /** Employees ask, and managers, in My requests and My approvals: both belong to My approvals. */
    private function dow_requestable(){ return $this->dow_enabled() && $this->my_approvals_enabled(); }

    /** Both tables (an upgrade step; created while the feature is off too). */
    private function ensure_day_off_work_schema(){
        if($this->ews_schema_is_current())return;
        $this->services()->dayOffWorkSchema();
    }

    /* ------------------------------------------------------------------ an approved day, for the rest of the plugin */

    /** The approved request of this person on this day, or null. No query on a site that never used it. */
    private function day_off_request_on($employee_id,$date,$fresh=false){
        if(!$this->dow_used() || !(int)$employee_id)return null;
        $k=(int)$employee_id.'|'.$date;
        if(!$fresh && array_key_exists($k,$this->dow_on_cache))return $this->dow_on_cache[$k];
        return $this->dow_on_cache[$k]=$this->services()->dayOffRequestStore()->approvedOn((int)$employee_id,(string)$date);
    }

    /** The same for the lists that ask about many people and days: one read a month. */
    private function day_off_listed($employee_id,$date){
        if(!$this->dow_used())return null;
        $k=(int)$employee_id.'|'.$date;
        if(array_key_exists($k,$this->dow_on_cache))return $this->dow_on_cache[$k];
        $m=substr((string)$date,0,7);
        if(!isset($this->dow_month_cache[$m])){
            $this->dow_month_cache[$m]=[];
            foreach((array)$this->services()->dayOffRequestStore()->approvedBetween(null,$m.'-01',gmdate('Y-m-t',(int)strtotime($m.'-01'))) as $r)$this->dow_month_cache[$m][(int)$r->employee_id.'|'.(string)$r->work_date]=$r;
        }
        return $this->dow_month_cache[$m][$k]??null;
    }

    /** What was read is asked again (under the lock a Sign In is recorded with, and after a request changed). */
    private function day_off_forget(){ $this->dow_on_cache=[];$this->dow_month_cache=[]; }

    /** The day's plan as Sign In, Home and the profile read it: the type asked for. Never written to the schedule. */
    private function day_off_schedule($employee_id,$date){
        $r=$this->day_off_request_on($employee_id,$date);
        return $r?(object)['id'=>0,'employee_id'=>(int)$employee_id,'work_date'=>(string)$date,'status'=>(string)$r->schedule_type,'note'=>'','location_id'=>null,'day_off_request'=>(int)$r->id]:null;
    }

    /** The day's hours, as working_hours() gives them: the ones asked for. @return array<string,mixed>|null */
    private function day_off_hours($employee_id,$date){
        $r=$this->day_off_request_on($employee_id,$date);
        if(!$r)return null;
        $from=substr((string)$r->start_time,0,5);$to=substr((string)$r->end_time,0,5);
        return ['start'=>$from,'end'=>$to,'normal_until'=>$to,'grace'=>0,'overnight'=>0,'sign_in_cutoff_minutes'=>DayOffRules::minutes($from,$to),'sign_in_early_minutes'=>0];
    }

    /** The Sign In window of an approved day: the hours asked for, to their end, open a little before the start (not while the night shift of the day before runs). @return array<string,mixed>|null */
    private function day_off_window($employee_id,$date){
        $r=$this->day_off_request_on($employee_id,$date);
        if(!$r)return null;
        $from=(int)strtotime($date.' '.$r->start_time);$to=(int)strtotime($date.' '.$r->end_time);$opens=$from-60*DayOffRules::OPENS_EARLY;
        $y=$this->working_hours((int)$employee_id,DayOffRules::addDays((string)$date,-1));
        if($opens<(int)strtotime($date.' 00:00:00') || (!empty($y['overnight']) && $y['start']>$y['end'] && strtotime($date.' '.$y['end'])>=$opens))$opens=$from;
        return ['start'=>$from,'cutoff'=>$to,'end'=>$to,'cutoff_minutes'=>intdiv($to-$from,60),'opens'=>$opens];
    }

    /** Whether today is theirs: the approved hours run, or they signed in today already, whatever was left open yesterday. */
    private function day_off_open_now($employee_id,$at=null){
        if(!$this->dow_used())return false;
        $now=$at===null?(int)current_time('timestamp'):(int)$at;
        $w=$this->day_off_window($employee_id,gmdate('Y-m-d',$now));
        if(!$w || $now<$w['opens'])return false;
        if($now<=$w['cutoff'])return true;
        $p=$this->dow_presence($employee_id,gmdate('Y-m-d',$now));
        return $p && $p['in']!==null;
    }

    /** Whether the signed-in employee is approved to work on this day. */
    private function day_off_mine($date){
        $me=$this->dow_used()?$this->current_employee():null;
        return $me && $this->day_off_request_on((int)$me->id,$date)!==null;
    }

    /** The approved requests of these people in a period, as the reports read them; after a failed read $wpdb->last_error says so, as for every read of a report. @param int[] $employee_ids @return array<int,array<string,object>> employee id => date => request */
    private function day_off_requests_between(array $employee_ids,$from,$to){
        if(!$this->dow_used() || !$employee_ids)return [];
        $out=[];
        foreach(array_chunk(array_map('intval',$employee_ids),500) as $part){
            $rows=$this->services()->dayOffRequestStore()->approvedBetween($part,(string)$from,(string)$to);
            if($rows===null)break;   // not read: the next read would clear last_error, and a report would be made without these days
            foreach($rows as $r)$out[(int)$r->employee_id][(string)$r->work_date]=$r;
        }
        return $out;
    }

    /** The day was closed or changed (Sign Out, an offline press, a correction, a record by HR): what it came to is worked out again. Never stops what called it. */
    private function day_off_settle($employee_id,$date){
        if(!$this->dow_used() || !(int)$employee_id || !DayOffRules::isDate((string)$date))return;
        global $wpdb;$last=$wpdb->insert_id;
        try{ if($this->services()->dayOffSettle()->settle((int)$employee_id,(string)$date)===false)$this->audit('day_off_settle_failed','employee',(int)$employee_id,(string)$date.': the job tries again'); }
        catch(\Throwable $e){ $this->audit('day_off_settle_failed','employee',(int)$employee_id,(string)$date.': the job tries again'); }
        $wpdb->insert_id=$last;   // the Sign Out's own audit row reads it
    }

    /** A leave was approved: a live request on its days closes. After the leave is saved. */
    private function day_off_leave_approved($employee_id,$from,$to){
        if(!$this->dow_used())return;
        $this->services()->dayOffRequests()->closeForLeave((int)$employee_id,(string)$from,(string)$to);
        $this->day_off_forget();
    }

    /** Overtime on a day off is asked for here only, while the feature is on, so a day is never counted twice; never on a day this person has a request for. */
    private function day_off_takes_overtime($employee_id,$date){
        if($this->dow_used() && DayOffRules::isDate((string)$date) && $this->services()->dayOffRequestStore()->liveBetween([(int)$employee_id],(string)$date,(string)$date))return true;
        return $this->dow_requestable() && DayOffRules::isDate((string)$date) && (!$this->is_working_day($date) || (bool)$this->company_leave_dates($date,$date));
    }

    /* ------------------------------------------------------------------ the facts of a day (the ports) */

    /** @param int[] $employee_ids @return array<int,array<string,mixed>> see DayOffPorts::dayFacts() */
    private function dow_day_facts(array $employee_ids,$date){
        $people=$this->people_by_ids($employee_ids,true);
        if(!$people || !DayOffRules::isDate((string)$date))return [];
        $ids=array_keys($people);
        $holiday=(bool)$this->company_leave_dates($date,$date);$working=$this->is_working_day($date);
        $leave=$this->services()->leaveDays()->statesOn($ids,(string)$date);
        $overtime=$this->overtime_live_on($ids,$date);
        $plan=$this->services()->scheduleDays()->statusesOn((string)$date);
        $this->shift_prime_people(array_values($people));
        $before=DayOffRules::addDays((string)$date,-1);$out=[];
        foreach($people as $id=>$e){
            $status=trim((string)($plan[$id]??''));
            $state=(string)($leave[$id]??'');
            // A leave written on the schedule by hand has no request.
            if($state==='' && $status!=='' && $this->schedule_type_attendance_rule($status)==='leave')$state='approved';
            // The night before still belongs to its own shift until that ends (ShiftDay): nobody signs in to the day before then.
            $night='';
            foreach([$before,(string)$date] as $d){$h=$this->working_hours($id,$d);if(!empty($h['overnight']) && $h['start']>$h['end'])$night=max($night,(string)$h['end']);}
            $out[$id]=['attendance'=>!isset($e->attendance_enabled) || (bool)(int)$e->attendance_enabled,
                'from'=>$this->journey_not_started($id,$date)?DayOffRules::addDays((string)$date,1):'','until'=>(string)($e->last_working_day??''),
                'working_day'=>$working,'holiday'=>$holiday,'rest_type'=>$working && $status!=='' && !$this->schedule_type_requires_sign_in($status),
                'leave'=>$state,'overtime'=>!empty($overtime[$id]),'night_until'=>$night];
        }
        return $out;
    }

    /** $fn under the lock a Sign In of this person is recorded with, or $busy. @return mixed */
    private function dow_attendance_locked($employee_id,callable $fn,$busy){
        if(!$this->attendance_lock((int)$employee_id))return $busy;
        try{ return $fn(); }finally{ $this->attendance_unlock((int)$employee_id); }
    }

    /** First Sign In and last Sign Out of a day, as the reports read them. @return array{in:?string,out:?string}|null null on a database error */
    private function dow_presence($employee_id,$date){
        global $wpdb;$wpdb->last_error='';
        $in=null;$out=null;
        foreach($this->services()->timeLogStore()->liveInOut((int)$employee_id,(string)$date) as $r){
            if((string)$r->event_type==='sign_out')$out=(string)$r->event_at;
            elseif($in===null)$in=(string)$r->event_at;
        }
        return $wpdb->last_error!==''?null:['in'=>$in,'out'=>$out];
    }

    /** The places that can be chosen: the types in use that need a Sign In. @return string[] */
    private function dow_types(){
        return array_values(array_filter($this->schedule_type_names(true),function($t){return $this->schedule_type_requires_sign_in($t) && $this->schedule_type_attendance_rule($t)!=='leave';}));
    }

    /** Who the signed-in person may ask: their direct reports; with Manage attendance, their department; an administrator, everybody. @return object[] active employees */
    private function dow_team(){
        $me=$this->current_employee();$my=$me?(int)$me->id:0;
        if(!$my && !current_user_can('manage_options'))return [];
        $list=$this->can('ews_manage_attendance')?$this->department_scoped_employees($this->emps()):[];
        $ids=array_flip(array_map(function($e){return (int)$e->id;},$list));
        if($my){
            $mine=array_keys(array_filter($this->people_manager_ids(),function($m)use($my){return (int)$m===$my;}));
            foreach($this->people_by_ids(array_values(array_diff(array_map('intval',$mine),array_keys($ids))),true) as $e)$list[]=$e;
        }
        return array_values(array_filter($list,function($e)use($my){return (int)$e->id!==$my && (!isset($e->attendance_enabled) || (int)$e->attendance_enabled);}));
    }

    private function dow_in_scope($employee_id){
        $id=(int)$employee_id;$me=$this->current_employee();$my=$me?(int)$me->id:0;
        if(!$id || $id===$my || !$this->people_active_id($id) || !$this->employee_attendance_enabled($id))return false;
        if($this->can('ews_manage_attendance') && $this->department_scope_allows_employee($id))return true;
        return $my>0 && $this->people_manager_of($id)===$my;
    }

    /** Whether the signed-in person can ask others: a manager of somebody, or who manages attendance. */
    private function dow_can_ask_people(){
        if(!$this->dow_requestable() || !is_user_logged_in() || !$this->dow_settings()['manager_asks'])return false;
        $me=$this->current_employee();
        return $this->can('ews_manage_attendance') || ($me && $this->people_has_reports((int)$me->id));
    }

    /** The first request sets the workflow to one level, the line manager; their own goes to the administrators; rejecting needs a reason. */
    private function dow_workflow_ready(){
        $save=$this->services()->wholeSave();$on=$save->connection();
        $w=$this->approval_workflow('day_off_work');
        if($w && (int)$w->active)return true;
        if(!$w || !$save->same($on))return false;   // not read: the company's own levels may be there
        // All of it or nothing, and the rules before the workflow: once it is active, nobody comes back here.
        if(!$this->dow_rule_kept('ews_approval_self_rule','admins') || !$this->dow_rule_kept('ews_approval_reject_note',1))return false;
        return $save->run(function()use($save){
            $save->about('approval_workflow',0);
            return $this->approval_configure_workflow('day_off_work','LEVEL_1',[1=>['resolver_type'=>'SUPERVISOR']],\WorkforceOne\Approvals\Workflows::IN_USE['day_off_work'][1],false)===true?true:'save';
        },function(){$w=$this->approval_workflow('day_off_work');return $w && (int)$w->active;},$on)===true;
    }

    /** This type's own rule in a setting all types share, unless the company set it. The others' rules are never written over by a read that was lost. @return bool it is there */
    private function dow_rule_kept($option,$value){
        $on=$this->services()->wholeSave()->connection();
        $all=get_option($option,[]);
        if(!$this->services()->wholeSave()->same($on))return false;
        if(!is_array($all))$all=[];
        if(array_key_exists('day_off_work',$all))return true;
        $all['day_off_work']=$value;
        if(update_option($option,$all,false))return true;
        wp_cache_delete($option,'options');wp_cache_delete('notoptions','options');   // refused, or there already (somebody else's first request): what the database says
        $all=get_option($option,[]);
        return is_array($all) && array_key_exists('day_off_work',$all);
    }

    /**
     * "A request was made once", loaded with the options because every Sign In asks. Read back from the database: a request saved without it would be approved and never
     * open a Sign In, nor earn its day. @return bool it is there, so a request may be saved
     */
    private function dow_mark_used(){
        $this->day_off_forget();
        if($this->dow_used())return true;
        global $wpdb;$name='ews_day_off_work_ever';
        $there=function()use($wpdb,$name){
            $r=$wpdb->get_row($wpdb->prepare("SELECT option_value,autoload FROM {$wpdb->options} WHERE option_name=%s",$name));
            return $r && (string)$r->option_value==='1' && !in_array((string)$r->autoload,['no','off','auto-off'],true);
        };
        update_option($name,1,true);
        // There, but not loaded with the options (a copied site). Never deleted: somebody else's first request may be there already.
        if(!$there() && ($wpdb->update($wpdb->options,['option_value'=>'1','autoload'=>'yes'],['option_name'=>$name])===false || !$there()))return false;
        if($this->dow_used())return true;
        // Saved by somebody else a moment ago: what this request has loaded is older.
        $all=wp_load_alloptions();$all[$name]='1';
        wp_cache_set('alloptions',$all,'options');wp_cache_delete($name,'options');
        return $this->dow_used();
    }

    /* ------------------------------------------------------------------ words */

    /** "Sat 9 Jan" */
    private function dow_day($date){ return date_i18n('D j M',strtotime((string)$date)); }

    /** "9:00 AM – 3:00 PM" */
    private function dow_times($r){ return $this->format_time_label(substr((string)$r->start_time,0,5)).' – '.$this->format_time_label(substr((string)$r->end_time,0,5)); }

    /** What a day off is called on that day: "a day off", or the holiday. */
    private function dow_day_kind($date){
        $h=$this->company_leave_dates($date,$date);
        return $h?sprintf(/* translators: %s: holiday name */__('Public holiday: %s','workforce-one'),(string)reset($h)):__('A day off','workforce-one');
    }

    /** "4 hours", "4.5 hours" */
    private function dow_hours_text($hours){
        $h=(float)$hours;
        /* translators: %s: number of hours */
        return sprintf(_n('%s hour','%s hours',(int)ceil($h),'workforce-one'),number_format_i18n($h,floor($h)==$h?0:(floor($h*2)==$h*2?1:2)));
    }

    /** Why a day or a person cannot be asked for, on the manager's list (short). */
    private function dow_refused_text($code,$leave=''){
        $m=['live'=>__('Already asked for that day','workforce-one'),'leave'=>$leave!==''?$leave:__('On leave, or a leave is waiting','workforce-one'),'working_day'=>__('A working day','workforce-one'),
            'rest_type'=>__('Their schedule that day needs no Sign In','workforce-one'),'holiday'=>__('Public holidays cannot be asked for','workforce-one'),'overtime'=>__('Overtime is asked for that day','workforce-one'),
            'attendance'=>__('Attendance is off for them','workforce-one'),'employment'=>__('Not employed on that day','workforce-one'),'scope'=>__('Not in your team','workforce-one'),
            'night'=>__('Their night shift ends after that time','workforce-one'),'busy'=>__('Busy now: ask again','workforce-one')];
        return $m[$code]??__('It could not be asked','workforce-one');
    }

    /** The words of an error code (asking, answering, deciding, calling off). */
    private function dow_error_text($code){
        $c=$this->dow_settings();
        $m=[
            'access'=>__('Work on a day off is not available, or you cannot do that.','workforce-one'),
            'employee'=>__('Your account is not linked to an active employee.','workforce-one'),
            'date'=>__('Choose the day.','workforce-one'),
            'past'=>__('That day has passed.','workforce-one'),
            'far'=>__('Choose a day within a year from today.','workforce-one'),
            'attendance'=>__('Attendance tracking is disabled for your employee profile.','workforce-one'),
            'employment'=>__('The employee does not work here on that day.','workforce-one'),
            'live'=>__('There is already a request for that day.','workforce-one'),
            'leave'=>__('There is a leave on that day, or one waiting for a decision.','workforce-one'),
            'holiday'=>__('Public holidays cannot be asked for.','workforce-one'),
            'working_day'=>__('That day is a working day, so nothing needs to be asked.','workforce-one'),
            'rest_type'=>__('That day is a working day of the company that the schedule marks as needing no Sign In. Only the weekly days off and public holidays can be asked for.','workforce-one'),
            'overtime'=>__('Overtime is already asked for on that day.','workforce-one'),
            'time'=>__('The end must be after the start, on the same day.','workforce-one'),
            'over'=>__('Those hours are over already.','workforce-one'),
            'night'=>__('Start after the night shift of the day before has ended.','workforce-one'),
            /* translators: %s: hours, e.g. "4 hours" */
            'hours'=>sprintf(__('Ask for at least %s: fewer earn no substitute day.','workforce-one'),$this->dow_hours_text($c['min_hours'])),
            'type'=>__('Choose where the work will be.','workforce-one'),
            'reason'=>__('Write the reason.','workforce-one'),
            'nobody'=>__('Choose at least one person.','workforce-one'),
            /* translators: %d: people */
            'too_many'=>sprintf(__('At most %d people can be asked at once.','workforce-one'),\WorkforceOne\DayOffWork\DayOffRequestService::MAX_PEOPLE),
            'none'=>__('Nobody was asked.','workforce-one'),
            'approval'=>__('The request could not be sent for approval. Try again.','workforce-one'),
            'busy'=>__('Another request is being saved. Try again.','workforce-one'),
            'save'=>__('It could not be saved. Try again.','workforce-one'),
            'note'=>__('Write why you reject it, then reject it again.','workforce-one'),
            'moved'=>__('This request moved to another approval level since you opened the page, so nothing was changed. Open it again to see where it is.','workforce-one'),
            'done'=>__('This request is no longer waiting: it was already decided, withdrawn or closed.','workforce-one'),
            'started'=>__('There is a Sign In on that day already, so it can no longer be called off.','workforce-one'),
        ];
        return $m[$code]??$m['save'];
    }

    /** Why the system closed a request. */
    private function dow_closed_text($why){
        $m=['day_over'=>__('Nobody decided it by the end of the day.','workforce-one'),'not_day_off'=>__('The day is a working day now.','workforce-one'),'leave'=>__('There is an approved leave on that day.','workforce-one'),
            'inactive'=>__('The employee no longer works here on that day.','workforce-one'),'off'=>__('Work on a day off was switched off.','workforce-one')];
        return $m[$why]??'';
    }

    /* ------------------------------------------------------------------ handlers */

    /** @return array<string,mixed> the fields both forms have */
    private function dow_posted(){
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- the handler checked its own nonce
        return ['date'=>sanitize_text_field(wp_unslash($_POST['dow_date']??'')),'start'=>sanitize_text_field(wp_unslash($_POST['dow_start']??'')),'end'=>sanitize_text_field(wp_unslash($_POST['dow_end']??'')),
            'type'=>sanitize_text_field(wp_unslash($_POST['dow_type']??'')),'reason'=>sanitize_textarea_field(wp_unslash($_POST['reason']??''))];
        // phpcs:enable WordPress.Security.NonceVerification.Missing
    }

    private function dow_go($view,array $args){
        wp_safe_redirect(add_query_arg($args,$this->app_return_url($view)));exit;
    }

    /** Back with why nothing was saved. @param object|null $on WholeSave::connection() from before the first read */
    private function dow_stop($view,$code,$on){ $this->dow_go($view,['dow_error'=>$this->save_answer($on,$code)]); }

    /** admin-post ews_day_off_ask: the employee's own request (My requests → New request). */
    public function day_off_ask(){
        if(!is_user_logged_in())wp_die(esc_html__('You must be logged in.','workforce-one'));
        check_admin_referer('ews_day_off_ask');
        $on=$this->services()->wholeSave()->connection();   // what is read from here on is saved on this connection, or not at all
        if(!$this->dow_requestable())$this->dow_stop('requests','access',$on);
        $r=$this->services()->dayOffRequests()->ask($this->current_employee(),(int)get_current_user_id(),$this->dow_posted(),$on);
        $this->day_off_forget();
        if($r['error']!=='')$this->dow_stop('requests',$r['error'],$on);
        $this->dow_go('requests',['dow_sent'=>$r['approved']?'approved':1]);
    }

    /** admin-post ews_day_off_ask_people: the manager asks people of their team (My approvals). */
    public function day_off_ask_people(){
        if(!is_user_logged_in())wp_die(esc_html__('You must be logged in.','workforce-one'));
        check_admin_referer('ews_day_off_ask_people');
        $on=$this->services()->wholeSave()->connection();   // as day_off_ask()
        if(!$this->dow_can_ask_people())$this->dow_stop('approvals','access',$on);
        $ids=array_map('absint',(array)wp_unslash($_POST['dow_people']??[]));
        $r=$this->services()->dayOffRequests()->askPeople((int)get_current_user_id(),$ids,$this->dow_posted(),$on);
        $this->day_off_forget();
        $key='ews_dow_refused_'.get_current_user_id();
        if($r['refused'])set_transient($key,array_slice($r['refused'],0,50,true),5*MINUTE_IN_SECONDS);else delete_transient($key);
        if($r['error']!=='')$this->dow_stop('approvals',$r['error'],$on);
        if(!$r['sent'])$this->dow_stop('approvals','none',$on);
        $this->dow_go('approvals',['dow_people_sent'=>count($r['sent'])]);
    }

    /** admin-post ews_day_off_people (GET): the manager's team on one day, and why somebody cannot be asked. JSON. */
    public function day_off_people(){
        if(!is_user_logged_in() || !$this->dow_can_ask_people() || !check_ajax_referer('ews_day_off_people','_wpnonce',false))wp_send_json_error(['code'=>'access'],403);
        nocache_headers();
        $date=sanitize_text_field(wp_unslash($_GET['date']??''));
        if(!DayOffRules::isDate($date))wp_send_json_error(['code'=>'date'],400);
        $team=$this->dow_team();
        $ids=array_map(function($e){return (int)$e->id;},$team);
        $no=$ids?$this->services()->dayOffRequests()->dayRefusals($ids,$date):[];
        $kinds=$this->leave_type_enabled()?$this->leave_types_by_day($ids,$date,$date):[];$kind=$this->dow_day_kind($date);$rows=[];
        foreach($team as $e){
            $id=(int)$e->id;$code=(string)($no[$id]??'employment');
            $rows[]=['id'=>$id,'name'=>(string)$e->name,'ok'=>$code==='','line'=>$code===''?$kind:$this->dow_refused_text($code,(string)($kinds[$id][$date]??''))];
        }
        usort($rows,function($a,$b){return $a['ok']!==$b['ok']?($a['ok']?-1:1):strcasecmp($a['name'],$b['name']);});
        wp_send_json_success(['date'=>$date,'people'=>$rows]);
    }

    /** admin-post ews_day_off_answer: the employee agrees with the manager who asked, or says they cannot. */
    public function day_off_answer(){
        if(!is_user_logged_in())wp_die(esc_html__('You must be logged in.','workforce-one'));
        $id=absint($_POST['request_id']??0);
        check_admin_referer('ews_day_off_answer_'.$id);
        $on=$this->services()->wholeSave()->connection();   // as day_off_ask()
        $me=$this->current_employee();$agree=sanitize_key($_POST['decision']??'')==='agree';
        $r=$me?$this->services()->dayOffRequests()->answer($id,(int)$me->id,$agree,$on):'employee';
        $this->day_off_forget();
        if(!in_array($r,['','approved'],true))$this->dow_stop('approvals',$r,$on);
        $this->dow_go('approvals',['dow_done'=>$agree?($r===''?'agreed':'agreed_approved'):'declined']);
    }

    /** admin-post ews_day_off_decide: a level's decision (My approvals). */
    public function day_off_decide(){
        if(!is_user_logged_in())wp_die(esc_html__('You must be logged in.','workforce-one'));
        check_admin_referer('ews_day_off_decide');
        $id=absint($_POST['request_id']??0);$decision=sanitize_key($_POST['decision']??'');
        $r=$this->services()->dayOffRequests()->decide($id,$decision,$this->approval_posted_note(),$this->approval_posted_step(),false);
        $this->day_off_forget();
        $this->dow_go($this->approvals_return_view('approvals'),in_array($r,['advanced','approved','rejected'],true)?['dow_done'=>$r]:['dow_error'=>$r]);
    }

    /**
     * admin-post ews_day_off_cancel: an approved day is called off before its Sign In, by the employee or by a manager of theirs; a manager's
     * request the employee has not answered is taken back the same way. Under the lock a Sign In is recorded with: one of the two wins.
     */
    public function day_off_cancel(){
        if(!is_user_logged_in())wp_die(esc_html__('You must be logged in.','workforce-one'));
        $id=absint($_POST['request_id']??0);
        check_admin_referer('ews_day_off_cancel_'.$id);
        $on=$this->services()->wholeSave()->connection();   // as day_off_ask(), and the lock of the Sign In is taken on it
        $me=$this->current_employee();$my=$me?(int)$me->id:0;
        $r=$this->services()->dayOffRequestStore()->find($id);
        $own=$r && $my && (int)$r->employee_id===$my;
        $view=$own?'requests':'approvals';
        if(!$r)$this->dow_stop('requests','done',$on);
        if(!$own && !$this->dow_in_scope((int)$r->employee_id) && (int)$r->requested_by!==(int)get_current_user_id())$this->dow_stop($view,'access',$on);
        if((string)$r->status!==DayOffRules::APPROVED)$res=$this->services()->dayOffRequests()->withdraw($id,$my,(int)get_current_user_id(),$on);
        else{
            // Not while a Sign In of theirs is being recorded: the two never pass each other.
            $res=$this->dow_attendance_locked((int)$r->employee_id,function()use($id,$own,$on){return $this->services()->dayOffRequests()->cancel($id,$own?'employee':'manager',$this->approval_posted_note(),$on);},'busy');
        }
        $this->day_off_forget();
        if($res!=='')$this->dow_stop($view,$res,$on);
        $this->dow_go($view,['dow_done'=>'cancelled']);
    }

    /** My requests → Withdraw. @return true|string */
    private function dow_withdraw($id,$employee_id){
        $r=$this->services()->dayOffRequests()->withdraw((int)$id,(int)$employee_id,(int)get_current_user_id());
        $this->day_off_forget();
        return $r===''?true:$r;
    }

    /** An administrator's decision on the Requests page (the override of a level). @return string a Hub outcome */
    private function dow_hub_decide($id,$decision){
        $r=$this->services()->dayOffRequests()->decide((int)$id,$decision,$decision==='reject'?self::$sc_hub_note:'',$this->approval_posted_step(),true);
        $this->day_off_forget();
        return ['advanced'=>Hub::ADVANCED,'approved'=>Hub::APPROVED,'rejected'=>Hub::REJECTED,'moved'=>Hub::MOVED][$r]??Hub::ERROR;
    }

    /* ------------------------------------------------------------------ jobs */

    /** Hourly (ews_approvals_tick). Returns at once on a site that never used it. */
    public function day_off_tick(){
        if(!$this->dow_used())return;
        $requests=$this->services()->dayOffRequests();
        if($this->dow_enabled())$requests->closeStale();else $requests->closeAll();   // what the switch could not close
        $settle=$this->services()->dayOffSettle();
        $settle->settleDue();
        $again=get_option('ews_day_off_again',[]);$today=current_time('Y-m-d');   // how far today's second look came
        if(!is_array($again) || ($again['day']??'')!==$today)$again=['day'=>$today,'after'=>0,'done'=>0];
        if(empty($again['done'])){$after=$settle->settleAgain((int)$again['after']);update_option('ews_day_off_again',['day'=>$today,'after'=>$after,'done'=>$after?0:1],false);}
        $days=$this->services()->substituteDays();
        $days->expireDue();
        $days->remindDue();
        $this->day_off_forget();
    }

    /* ------------------------------------------------------------------ notifications (after COMMIT; the ports call them) */

    /** HR's user, or the administrators when none is set. @return int[] */
    private function dow_hr_users(){
        $hr=(int)($this->approval_settings()['hr_user']??0);
        return $hr?[$hr]:array_map('intval',get_users(['capability'=>'manage_options','fields'=>'ID','number'=>20]));
    }

    private function dow_tell($user_id,$title,$text,$url){
        if((int)$user_id)$this->notify((int)$user_id,'system',$title,$text,['url'=>$url,'push'=>true]);
    }

    /** "one whole day off for it" or money, as the person is told. */
    private function dow_earns_text($r){
        if((string)$r->reward===DayOffRules::MONEY)return __('It is paid at the day-off rate.','workforce-one');
        /* translators: %s: hours, e.g. "4 hours" */
        return sprintf(__('You get a whole day off for it, if you work %s or more.','workforce-one'),$this->dow_hours_text((int)$r->min_minutes/60));
    }

    /** See DayOffPorts::notify(). @param array<string,mixed> $detail */
    private function dow_notify($event,$row,array $detail=[]){
        $eid=(int)$row->employee_id;$uid=(int)$this->people_user_id($eid,true);
        $home=$this->app_home_url();$mine=add_query_arg('ews_view','requests',$home);$inbox=add_query_arg('ews_view','approvals',$home);
        $name=(string)$this->people_name($eid);
        if(isset($row->worked_date)){ $this->dow_notify_day($event,$row,$detail,$uid,$name,$mine);return; }
        $day=$this->dow_day($row->work_date);$times=$this->dow_times($row);
        $asker=(string)$row->source==='manager'?(int)$row->requested_by:0;
        $note=trim((string)($detail['note']??''));
        switch($event){
            case 'asked':
                $who=$this->approval_user_name((int)$row->requested_by);
                $this->dow_tell($uid,sprintf(/* translators: 1: manager, 2: day */__('%1$s asks: can you work on %2$s?','workforce-one'),$who,$day),$times.'. '.$this->dow_earns_text($row).' '.__('Answer in My approvals.','workforce-one'),$inbox);
                break;
            case 'pending':
                $ar=$this->approval_find_request('day_off_work','day_off_request',(int)$row->id);
                $step=$ar?$this->approval_current_step((int)$ar->id):null;
                if($step && (int)$step->approver_wp_user_id)$this->notify((int)$step->approver_wp_user_id,'system',__('A request to work on a day off waits for you','workforce-one'),
                    /* translators: 1: employee, 2: day, 3: times */
                    sprintf(__('%1$s asks to work on %2$s, %3$s. Open My approvals.','workforce-one'),$name,$day,$times),['entity'=>'approval','entity_id'=>(int)$ar->id,'push'=>true]);
                break;
            case 'agreed':
                /* translators: 1: employee, 2: day */
                $this->dow_tell($asker,sprintf(__('%1$s agreed to work on %2$s','workforce-one'),$name,$day),!empty($detail['approved'])?__('It is approved: Sign In opens for them on that day.','workforce-one'):__('It now waits for the next approval.','workforce-one'),$inbox);
                break;
            case 'declined':
                /* translators: 1: employee, 2: day */
                $this->dow_tell($asker,sprintf(__('%1$s cannot work on %2$s','workforce-one'),$name,$day),__('You can ask somebody else.','workforce-one'),$inbox);
                break;
            case 'approved':
                /* translators: %s: day */
                $this->dow_tell($uid,sprintf(__('Your work on %s is approved','workforce-one'),$day),sprintf(/* translators: 1: day, 2: times */__('Sign In opens for you on %1$s, %2$s.','workforce-one'),$day,$times),$mine);
                break;
            case 'rejected':
                /* translators: %s: day */
                $title=sprintf(__('Work on %s was not approved','workforce-one'),$day);
                $text=$note!==''?sprintf(/* translators: %s: reason */__('Reason: %s','workforce-one'),$this->sc_note_text($note)):__('That day stays a day off.','workforce-one');
                $this->dow_tell($uid,$title,$text,$mine);
                if($asker && $asker!==(int)get_current_user_id())$this->dow_tell($asker,$title,$name.' · '.$text,$inbox);
                break;
            case 'cancelled':
                if(($detail['by']??'')==='employee'){
                    $to=$asker?:(int)($row->decided_by??0);
                    /* translators: 1: employee, 2: day */
                    $this->dow_tell($to,sprintf(__('%1$s will not come on %2$s','workforce-one'),$name,$day),$note!==''?$note:__('They called it off.','workforce-one'),$inbox);
                }else{
                    /* translators: %s: day */
                    $this->dow_tell($uid,sprintf(__('Your work on %s was called off','workforce-one'),$day),$note!==''?sprintf(/* translators: %s: reason */__('Reason: %s','workforce-one'),$note):__('That day is a day off again.','workforce-one'),$mine);
                }
                break;
            case 'closed':
                /* translators: %s: day */
                $title=sprintf(__('The request for %s was closed','workforce-one'),$day);$why=$this->dow_closed_text((string)($detail['why']??''));
                $this->dow_tell($uid,$title,$why,$mine);
                $to=$asker?:(($detail['was']??'')===DayOffRules::APPROVED?(int)($row->decided_by??0):0);
                if($to!==$uid)$this->dow_tell($to,$title,$name.' · '.$why,$inbox);
                break;
            case 'short':
                $worked=$this->duration_label((int)($detail['minutes']??0));$min=$this->dow_hours_text((int)$row->min_minutes/60);
                if((string)$row->reward!==DayOffRules::DAY)break;
                /* translators: 1: day, 2: time worked, 3: hours */
                $this->dow_tell($uid,__('No substitute day was added','workforce-one'),sprintf(__('%1$s: you worked %2$s, and the minimum is %3$s. If the times are wrong, ask for a correction.','workforce-one'),$day,$worked,$min),$mine);
                /* translators: 1: employee, 2: day, 3: time worked, 4: hours */
                foreach($this->dow_hr_users() as $hr)$this->dow_tell($hr,__('A day off worked for too few hours','workforce-one'),sprintf(__('%1$s worked %3$s on %2$s; the minimum for a substitute day is %4$s.','workforce-one'),$name,$day,$worked,$min),$this->dow_hr_url('check'));
                break;
            case 'open':
                /* translators: %s: day */
                $this->dow_tell($uid,sprintf(__('You did not sign out on %s','workforce-one'),$day),__('Ask for an attendance correction, so the day can be counted.','workforce-one'),$this->corrections_enabled()?add_query_arg('ews_view','corrections',$home):$mine);
                break;
        }
    }

    /** The messages about one earned day. @param array<string,mixed> $detail */
    private function dow_notify_day($event,$d,array $detail,$uid,$name,$url){
        $day=$this->dow_day($d->worked_date);$last=$this->dow_day($d->expires_on);$note=trim((string)($detail['note']??''));
        switch($event){
            case 'earned': $this->dow_tell($uid,__('A substitute day was added','workforce-one'),sprintf(/* translators: 1: day worked, 2: last day */__('For %1$s. You can take it until %2$s.','workforce-one'),$day,$last),$url);break;
            case 'ending': $this->dow_tell($uid,__('Your substitute day ends soon','workforce-one'),sprintf(/* translators: 1: day worked, 2: last day */__('The one of %1$s can be taken until %2$s.','workforce-one'),$day,$last),$url);break;
            case 'expired': $this->dow_tell($uid,__('A substitute day has expired','workforce-one'),sprintf(/* translators: 1: day worked, 2: last day */__('The one of %1$s could be taken until %2$s.','workforce-one'),$day,$last),$url);break;
            case 'extended': $this->dow_tell($uid,__('Your substitute day has a new last day','workforce-one'),sprintf(/* translators: 1: day worked, 2: last day */__('The one of %1$s can be taken until %2$s.','workforce-one'),$day,$last),$url);break;
            /* translators: 1: day worked, 2: reason */
            case 'removed': $this->dow_tell($uid,__('A substitute day was removed','workforce-one'),sprintf(__('The one of %1$s. Reason: %2$s','workforce-one'),$day,$note),$url);break;
            case 'lost': $this->dow_tell($uid,__('A substitute day was taken back','workforce-one'),sprintf(/* translators: 1: day worked, 2: time worked */__('The times of %1$s changed to %2$s, which is under the minimum.','workforce-one'),$day,$this->duration_label((int)($detail['minutes']??0))),$url);break;
            case 'check':
                /* translators: 1: employee, 2: day worked */
                $text=($detail['why']??'')==='hours'?sprintf(__('%1$s: the hours of %2$s are now under the minimum, but its substitute day is already promised to a leave or taken.','workforce-one'),$name,$day)
                    /* translators: 1: employee, 2: day worked */
                    :sprintf(__('%1$s: the substitute day of %2$s had already expired when it was earned.','workforce-one'),$name,$day);
                foreach($this->dow_hr_users() as $hr)$this->dow_tell($hr,__('A substitute day to check','workforce-one'),$text,$this->dow_hr_url('check'));
                break;
        }
    }
}
