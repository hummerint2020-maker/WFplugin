<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\DayOffWork\DayOffRules;
use WorkforceOne\DayOffWork\DayOffSettings;
use WorkforceOne\Requests\Hub;

/**
 * What the employee app shows of "Work on a day off" (3.31.237, docs/tasks/work-on-day-off.md; the rules and handlers are in
 * trait-day-off-work.php): the Time page on an approved day, the request's sheet, My requests, the substitute days, and in My approvals the
 * cards and the manager's "Ask someone". wp-admin is in trait-day-off-admin.php. Nothing is printed and nothing is read while the feature is
 * off and was never used.
 */
trait EWS_Day_Off_Views_Trait {

    /** The styles and the script, on the pages that show something of it. */
    private function dow_assets(){
        $root=plugin_dir_url(dirname(__DIR__).'/employee-schedule-manager.php');$ver=defined('EWS_ASSET_VERSION')?EWS_ASSET_VERSION:'1';
        wp_enqueue_style('workforce-one-day-off',$root.'assets/css/app-day-off.css',['workforce-one'],$ver);
        wp_style_add_data('workforce-one-day-off','rtl','replace');
        wp_enqueue_script('workforce-one-day-off',$root.'assets/js/day-off.js',['workforce-one-sheet'],$ver,true);
    }

    /* ------------------------------------------------------------------ the day itself */

    /** The Time page on an approved day: its hours, and what happens after Sign Out. @return array{hours:array<string,mixed>,title:string,text:string}|null */
    private function day_off_time_page($employee_id,$date){
        $r=$this->day_off_request_on($employee_id,$date);
        if(!$r)return null;
        $this->dow_assets();
        $text=(string)$r->reward===DayOffRules::MONEY?__('The hours between your Sign In and Sign Out are paid at the day-off rate.','workforce-one')
            /* translators: %s: hours, e.g. "4 hours" */
            :sprintf(__('The substitute day is added once you sign out, if you worked %s or more.','workforce-one'),$this->dow_hours_text((int)$r->min_minutes/60));
        return ['hours'=>$this->day_off_hours($employee_id,$date)+$this->working_hours($employee_id),'title'=>__("Don't forget to sign out",'workforce-one'),'text'=>$text];
    }

    /* ------------------------------------------------------------------ the sheets */

    /** The next days off and public holidays, as the sheets offer them. @return list<array{date:string,label:string,kind:string}> */
    private function dow_next_days($want,$own){
        $today=current_time('Y-m-d');$to=DayOffRules::addDays($today,62);$c=$this->dow_settings();
        $holidays=(array)$this->company_leave_dates($today,$to);$out=[];
        for($d=$today;$d<=$to && count($out)<$want;$d=DayOffRules::addDays($d,1)){
            $h=array_key_exists($d,$holidays);
            if($h?!$c['holidays']:$this->is_working_day($d))continue;
            /* translators: %s: holiday name */
            $out[]=['date'=>$d,'label'=>$this->dow_day($d),'kind'=>$h?sprintf(__('Public holiday: %s','workforce-one'),(string)$holidays[$d]):($own?__('Your day off','workforce-one'):__('A day off','workforce-one'))];
        }
        return $out;
    }

    /** What both sheets have: the days, the usual hours, the places, the reward. @return array<string,mixed> */
    private function dow_sheet(array $days,$employee_id){
        $c=$this->dow_settings();$h=$this->working_hours((int)$employee_id);
        $from=(string)($h['start']??'');$to=(string)($h['end']??'');
        if(!DayOffRules::isTime($from) || !DayOffRules::isTime($to) || $from>=$to){$from='09:00';$to='17:00';}
        $types=[];foreach($this->dow_types() as $t)$types[$t]=$this->swap_status_word($t);
        $today=current_time('Y-m-d');
        return ['days'=>$days,'start'=>$from,'end'=>$to,'types'=>$types,'min'=>$today,'max'=>DayOffRules::addDays($today,DayOffRules::MAX_AHEAD_DAYS),
            'reward'=>$c['reward'],'min_minutes'=>DayOffSettings::minMinutes($c),'min_text'=>$this->dow_hours_text($c['min_hours']),'expire_days'=>(int)$c['expire_days'],
            'last'=>$days?$this->dow_day(DayOffRules::lastDay($days[0]['date'],(int)$c['expire_days'])):''];
    }

    /** My requests → New request: the sheet's data, or null when the person cannot ask. @return array<string,mixed>|null */
    private function dow_form($emp){
        if(!$emp || !$this->dow_requestable() || !$this->employee_attendance_enabled((int)$emp->id))return null;
        $types=$this->dow_types();
        if(!$types)return null;
        $this->dow_assets();
        $days=[];
        foreach($this->dow_next_days(6,true) as $d){
            if(count($days)>=3)break;
            if($this->services()->dayOffRequests()->dayRefusals([(int)$emp->id],$d['date'])[(int)$emp->id]==='')$days[]=$d;
        }
        return $this->dow_sheet($days,(int)$emp->id);
    }

    /** The line under the request's name in the New request list. */
    private function dow_kind_line(){
        return $this->dow_settings()['reward']===DayOffRules::MONEY?__('And be paid for it','workforce-one'):__('And get a day for it','workforce-one');
    }

    /* ------------------------------------------------------------------ My requests */

    /** For My requests: the person's own, also after the feature was switched off. One the manager asked and they have not answered is in My approvals. @return list<array<string,mixed>> */
    private function dow_my_requests($employee_id,$limit=40){
        if(!$this->dow_used())return [];
        $days=[];$out=[];$today=current_time('Y-m-d');
        foreach($this->services()->substituteDayStore()->ofEmployee((int)$employee_id,max(60,(int)$limit)) as $d)$days[(int)$d->request_id]=$d;
        foreach($this->services()->dayOffRequestStore()->ofEmployee((int)$employee_id,(int)$limit) as $r){
            $st=(string)$r->status;
            if($st===DayOffRules::ASKED)continue;
            $id=(int)$r->id;$day=$this->dow_day($r->work_date);$times=$this->dow_times($r);$place=$this->swap_status_word((string)$r->schedule_type);
            $state=[DayOffRules::PENDING=>'waiting',DayOffRules::APPROVED=>'approved',DayOffRules::REJECTED=>'rejected',DayOffRules::WITHDRAWN=>'withdrawn',DayOffRules::DECLINED=>'cancelled',DayOffRules::CANCELLED=>'cancelled',DayOffRules::CLOSED=>'expired'][$st]??'waiting';
            $label='';$note='';$good=false;$cancel=false;$said=trim((string)$r->decision_note);
            if($st===DayOffRules::APPROVED){
                $worked=$r->worked_minutes!==null?$this->duration_label((int)$r->worked_minutes):'';$earned=$days[$id]??null;
                switch((string)($r->outcome??'')){
                    case DayOffRules::DAY:
                        $label=__('Worked','workforce-one');$good=true;
                        /* translators: %s: time worked, e.g. "5 h 58 min" */
                        $note=sprintf(__('You worked %s.','workforce-one'),$worked);
                        /* translators: %s: last day */
                        if($earned && (string)$earned->state!=='removed')$note.=' '.sprintf(__('A substitute day was added to your balance; its last day is %s.','workforce-one'),$this->dow_day($earned->expires_on));
                        break;
                    /* translators: %s: time worked, e.g. "5 h 58 min" */
                    case DayOffRules::PAID: $label=__('Worked','workforce-one');$good=true;$note=sprintf(__('You worked %s. They are paid with the month.','workforce-one'),$worked);break;
                    case DayOffRules::SHORT:
                        $state='cancelled';$label=(string)$r->reward===DayOffRules::DAY?__('No day earned','workforce-one'):__('No hours counted','workforce-one');
                        /* translators: 1: time worked, 2: hours */
                        $note=(string)$r->reward===DayOffRules::DAY?sprintf(__('You worked %1$s; the minimum is %2$s. If the times are wrong, ask for a correction.','workforce-one'),$worked,$this->dow_hours_text((int)$r->min_minutes/60)):__('No time inside the approved hours was found. If the times are wrong, ask for a correction.','workforce-one');
                        break;
                    case DayOffRules::NO_SHOW: $state='expired';$label=__('Not worked','workforce-one');$note=__('There was no Sign In on that day.','workforce-one');break;
                    case DayOffRules::OPEN: $state='expired';$label=__('No Sign Out','workforce-one');$note=__('Ask for an attendance correction, so the day can be counted.','workforce-one');break;
                    default:
                        if((string)$r->work_date<$today)break;
                        $cancel=true;
                        /* translators: 1: day, 2: time */
                        $note=sprintf(__('Sign In opens for you on %1$s at %2$s.','workforce-one'),$day,$this->format_time_label(substr((string)$r->start_time,0,5)));
                }
            }
            elseif($st===DayOffRules::DECLINED){$label=__('You declined','workforce-one');}
            elseif($st===DayOffRules::CLOSED){$label=__('Closed automatically','workforce-one');$note=$this->dow_closed_text($said);}
            /* translators: %s: reason */
            elseif(in_array($st,[DayOffRules::REJECTED,DayOffRules::CANCELLED],true) && $said!=='')$note=sprintf(__('Reason: %s','workforce-one'),$this->sc_note_text($said));
            $out[]=['key'=>'dayoff-'.$id,'tone'=>'dayoff','title'=>$day.' · '.$times,'sub'=>__('Work on a day off','workforce-one').' · '.$place,'state'=>$state,'state_label'=>$label,
                'when'=>(string)$r->requested_at,'note'=>$note,'dow_good'=>$good,'dow_cancel'=>$cancel,'approval'=>['day_off_work','day_off_request',$id],'withdraw'=>$st===DayOffRules::PENDING?'dayoff':'','id'=>$id]
                +($cancel?['keep'=>true]:[])
                +($this->requests_waiting?['name'=>__('Work on a day off','workforce-one'),'line'=>$day.' · '.$times.' · '.$place,'since'=>(string)($r->answered_at?:$r->requested_at),'done_at'=>(string)($r->settled_at?:($r->decided_at?:($r->updated_at??'')))]:[]);
        }
        if($out)$this->dow_assets();
        return $out;
    }

    /** "Your substitute days" in My requests, or null when the person never earned one. @return array<string,mixed>|null */
    private function dow_days_card($employee_id){
        if(!$this->dow_used())return null;
        $rows=$this->services()->substituteDays()->ofEmployee((int)$employee_id,40);
        if(!$rows)return null;
        $this->dow_assets();$today=current_time('Y-m-d');$list=[];
        foreach($rows as $d){
            $st=(string)$d->state;$last=$this->dow_day($d->expires_on);
            if($st==='free' && (string)$d->expires_on<$today)$st='expired';
            /* translators: %s: day */
            $text=['free'=>__('Until %s','workforce-one'),'held'=>__('Kept for the leave of %s','workforce-one'),'used'=>__('Taken on %s','workforce-one'),'expired'=>__('Expired on %s','workforce-one'),'removed'=>__('Removed by HR','workforce-one')][$st]??'%s';
            $list[]=['state'=>$st,'worked'=>$this->dow_day($d->worked_date),'hours'=>$this->duration_label((int)$d->worked_minutes),
                'text'=>sprintf($text,in_array($st,['held','used'],true)?$this->dow_day($d->leave_date):$last)];
        }
        $n=$this->services()->substituteDays()->count((int)$employee_id);$type=$this->substitute_leave_type();
        return ['rows'=>$list,'free'=>(int)$n['free'],'type'=>$type?(int)$type->id:0];
    }

    /** What My requests says after a step of this feature. @return array{type:string,text:string}|null */
    private function dow_requests_notice(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only
        if(isset($_GET['dow_sent']))return ['type'=>'success','text'=>$_GET['dow_sent']==='approved'?__('Approved: Sign In opens for you on that day.','workforce-one'):__('Request sent. You will be told when it is decided.','workforce-one')];
        if(isset($_GET['dow_done']))return ['type'=>'success','text'=>$this->dow_done_text(sanitize_key($_GET['dow_done']))];
        if(isset($_GET['dow_error']))return ['type'=>'error','text'=>$this->dow_error_text(sanitize_key($_GET['dow_error']))];
        // phpcs:enable
        return null;
    }

    private function dow_done_text($code){
        return ['agreed'=>__('You agreed. It now goes to the approver, and you will be told.','workforce-one'),'agreed_approved'=>__('You agreed, and the day is approved: Sign In opens for you then.','workforce-one'),
            'declined'=>__('You declined, and they were told.','workforce-one'),'advanced'=>__('Approved. It now goes to the next level.','workforce-one'),'approved'=>__('Approved, and they were told.','workforce-one'),
            'rejected'=>__('Rejected, and they were told.','workforce-one'),'cancelled'=>__('Called off. That day is a day off again.','workforce-one')][$code]??__('Done.','workforce-one');
    }

    /* ------------------------------------------------------------------ My approvals */

    /** The open facts of a request, as both its cards show them. @return list<array{0:string,1:string}> */
    private function dow_facts($r,$own){
        $kind=$this->dow_day_kind((string)$r->work_date);$holiday=(bool)$this->company_leave_dates((string)$r->work_date,(string)$r->work_date);
        if($own && !$holiday)$kind=__('Your day off','workforce-one');
        $minutes=DayOffRules::minutes(substr((string)$r->start_time,0,5),substr((string)$r->end_time,0,5));
        $min=$this->dow_hours_text((int)$r->min_minutes/60);
        if((string)$r->reward===DayOffRules::MONEY)$earns=__('Money, at the day-off rate','workforce-one');
        /* translators: %s: hours, e.g. "4 hours" */
        else $earns=$own?sprintf(__('A whole day off for it, if you work %s or more','workforce-one'),$min):sprintf(/* translators: %s: hours, e.g. "4 hours" */__('A substitute day, after at least %s of work','workforce-one'),$min);
        return [[__('Day','workforce-one'),$this->dow_day($r->work_date).' ('.$kind.')'],[__('Time','workforce-one'),$this->dow_times($r).' · '.$this->dow_hours_text(round($minutes/60,2)).' · '.$this->swap_status_word((string)$r->schedule_type)],
            [__('Reason','workforce-one'),(string)$r->reason],[$own?__('You get','workforce-one'):__('Earns','workforce-one'),$earns]];
    }

    /** The card of a request waiting for a level. @return array<string,mixed>|null */
    private function dow_approval_card($id,$light=false){
        if(!$this->dow_enabled())return null;
        $r=$this->services()->dayOffRequestStore()->find((int)$id);
        if(!$r || (string)$r->status!==DayOffRules::PENDING)return null;
        $eid=(int)$r->employee_id;
        if($light)return ['employee_id'=>$eid,'tone'=>'dayoff','since'=>(string)$r->requested_at];
        $this->dow_assets();
        $facts=$this->dow_facts($r,false);$date=(string)$r->work_date;$more=[];
        $free=$this->services()->substituteDays()->count($eid)['free'];
        /* translators: %s: number of days */
        if($free)$more[]=sprintf(_n('%s substitute day in the balance is not taken yet.','%s substitute days in the balance are not taken yet.',$free,'workforce-one'),number_format_i18n($free));
        $others=[];foreach((array)$this->services()->dayOffRequestStore()->approvedBetween(null,$date,$date) as $o)if((int)$o->employee_id!==$eid)$others[]=(int)$o->employee_id;
        $see=array_values(array_filter($others,function($o){return $this->dow_in_scope($o);}));
        if($see){$names=$this->people_names_by_ids(array_slice($see,0,4));/* translators: %s: names */$more[]=sprintf(__('Already approved for the same day: %s.','workforce-one'),implode(__(', ','workforce-one'),$names).(count($see)>4?'…':''));}
        $what=$this->dow_day($date).' · '.$this->dow_times($r);
        return ['employee_id'=>$eid,'tone'=>'dayoff','kind'=>__('Work on a day off','workforce-one'),'what'=>$what,'facts'=>$this->approvals_face?array_merge($facts,$more?[[__('Note','workforce-one'),implode(' ',$more)]]:[]):[],
            'dow_facts'=>$facts,'dow_info'=>implode(' ',$more),'since'=>(string)$r->requested_at,'action'=>'ews_day_off_decide','nonce'=>'ews_day_off_decide','fields'=>['request_id'=>(int)$r->id],'bulk'=>false,
            'decisions'=>['yes'=>['approve',__('Approve','workforce-one')],'no'=>['reject',__('Reject','workforce-one')]]]
            +($this->approvals_face?['face'=>['big'=>$this->dow_day($date),'line'=>$this->dow_times($r).' · '.$this->swap_status_word((string)$r->schedule_type),
                'signals'=>array_map(function($m){return ['people',$m,''];},$more),'quote'=>trim((string)$r->reason)]]:[]);
    }

    /** The requests the signed-in employee's managers made, waiting for their answer. @return list<array{0:object,1:object,2:array<string,mixed>}> */
    private function dow_asked_cards($employee_id){
        if(!$this->dow_used() || !$this->dow_enabled())return [];
        $today=current_time('Y-m-d');$rows=[];$out=[];
        foreach($this->services()->dayOffRequestStore()->liveBetween([(int)$employee_id],$today,DayOffRules::addDays($today,DayOffRules::MAX_AHEAD_DAYS)) as $r)if((string)$r->status===DayOffRules::ASKED)$rows[]=$r;
        if(!$rows)return [];
        if($this->my_approvals_full)$this->dow_assets();
        foreach($rows as $r){
            $id=(int)$r->id;$asker=(int)$r->requested_by;
            $who=$this->people_employee_by_user($asker)?:(object)['id'=>0,'name'=>$this->approval_user_name($asker),'job_title'=>'','wp_user_id'=>$asker];
            $facts=$this->dow_facts($r,true);$day=$this->dow_day($r->work_date);
            $hint=__('Without an answer, the request closes at the end of that day.','workforce-one');
            $out[]=[$r,$who,['employee_id'=>(int)$who->id,'tone'=>'dayoff','kind'=>__('Asks you to work on a day off','workforce-one'),
                /* translators: %s: day */
                'what'=>sprintf(__('Can you work on %s?','workforce-one'),$day),'facts'=>[],'dow_facts'=>$facts,'since'=>(string)$r->requested_at,'action'=>'ews_day_off_answer','nonce'=>'ews_day_off_answer_'.$id,'fields'=>['request_id'=>$id],
                'peer'=>true,'bulk'=>false,'item_key'=>'dayoff-'.$id,'anchor'=>'apv-dayoff-'.$id,'hint'=>$hint,'decisions'=>['yes'=>['agree',__('I agree','workforce-one')],'no'=>['decline',__("I can't",'workforce-one')]]]
                +($this->approvals_face?['face'=>['big'=>sprintf(__('Can you work on %s?','workforce-one'),$day),'line'=>$facts[1][1],'signals'=>[['dayplus',$facts[3][1],'brand'],['info',$hint,'']],'quote'=>trim((string)$r->reason)]]:[])];
        }
        return $out;
    }

    /** My approvals: "Ask someone to work on a day off", and the team's days already asked or approved; null for whoever asks nobody. @return array<string,mixed>|null */
    private function dow_team_panel(){
        $can=$this->dow_can_ask_people();
        if(!$can && !$this->dow_used())return null;
        $me=$this->current_employee();$uid=(int)get_current_user_id();
        $team=$this->dow_team();
        if(!$team)return null;
        $today=current_time('Y-m-d');$names=[];
        foreach($team as $e)$names[(int)$e->id]=(string)$e->name;
        $list=[];
        if($this->dow_used()){
            foreach(array_chunk(array_keys($names),500) as $part)foreach($this->services()->dayOffRequestStore()->liveBetween($part,$today,DayOffRules::addDays($today,DayOffRules::MAX_AHEAD_DAYS)) as $r){
                $st=(string)$r->status;
                if($st===DayOffRules::PENDING || $r->outcome!==null || ($st===DayOffRules::ASKED && (int)$r->requested_by!==$uid && !current_user_can('manage_options')))continue;
                $list[]=$r;
            }
            usort($list,function($a,$b){return [(string)$a->work_date,(int)$a->id]<=>[(string)$b->work_date,(int)$b->id];});
        }
        if(!$can && !$list)return null;
        $rows=[];
        foreach(array_slice($list,0,30) as $r)$rows[]=['id'=>(int)$r->id,'name'=>$names[(int)$r->employee_id]??'','line'=>$this->dow_day($r->work_date).' · '.$this->dow_times($r),
            'state'=>(string)$r->status===DayOffRules::ASKED?__('Waiting for their answer','workforce-one'):__('Approved','workforce-one'),'waiting'=>(string)$r->status===DayOffRules::ASKED,'take_back'=>(string)$r->status!==DayOffRules::ASKED || (int)$r->requested_by===$uid];
        $this->dow_assets();
        wp_enqueue_style('workforce-one-requests');wp_enqueue_script('workforce-one-sheet');
        $types=$can?$this->dow_types():[];
        $refused=[];
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- display only
        if(isset($_GET['dow_people_sent']) || (isset($_GET['dow_error']) && $_GET['dow_error']==='none')){
            $key='ews_dow_refused_'.$uid;$was=get_transient($key);
            foreach(is_array($was)?$was:[] as $id=>$code)$refused[]=['name'=>(string)($names[(int)$id]??$this->people_name((int)$id)),'why'=>$this->dow_refused_text((string)$code)];
            delete_transient($key);
        }
        return ['ask'=>$types?$this->dow_sheet($this->dow_next_days(3,false),$me?(int)$me->id:0)+['url'=>add_query_arg(['action'=>'ews_day_off_people','_wpnonce'=>wp_create_nonce('ews_day_off_people')],admin_url('admin-post.php')),'most'=>\WorkforceOne\DayOffWork\DayOffRequestService::MAX_PEOPLE]:null,
            'rows'=>$rows,'more'=>max(0,count($list)-30),'refused'=>$refused];
    }

    /** What My approvals says after a step of this feature. @return array{type:string,text:string}|null */
    private function dow_approvals_notice(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- display only
        if(isset($_GET['dow_people_sent'])){
            $n=absint($_GET['dow_people_sent']);
            /* translators: %s: number of people */
            return ['type'=>'success','text'=>sprintf(_n('%s person was asked. You will be told when they answer.','%s people were asked. You will be told when they answer.',$n,'workforce-one'),number_format_i18n($n))];
        }
        // phpcs:enable
        return $this->dow_requests_notice();
    }

    /* ------------------------------------------------------------------ the Requests page (wp-admin; in English) */

    /** @return object[] waiting for a level; none while off: no query */
    private function dow_hub_rows(){ return $this->dow_enabled() && $this->dow_used()?$this->services()->dayOffRequestStore()->pending(200):[]; }

    private function dow_hub_details($r){
        return Hub::details((string)$r->work_date.' '.substr((string)$r->start_time,0,5).'–'.substr((string)$r->end_time,0,5),(string)$r->schedule_type,(string)$r->reward===DayOffRules::MONEY?'earns money':'earns a substitute day','"'.mb_substr((string)$r->reason,0,200).'"');
    }
}
