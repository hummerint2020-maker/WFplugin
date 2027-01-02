<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\Leave\AdminRecordRules;
use WorkforceOne\Leave\Balance;
use WorkforceOne\Leave\CarryRules;
use WorkforceOne\Leave\TypeRules;
use WorkforceOne\Platform\OwnRecord;
use WorkforceOne\Support\Format;

/**
 * wp-admin "Leaves" page: leave types, recording an approved leave for an employee, and annual
 * balances. Recording reuses the Leave module operations (includes/trait-leave.php), so the days
 * are reserved on the leave year's balance and then approved exactly like an employee request.
 * Rules: src/Leave/AdminRecordRules.php. Behaviour: tests/e2e_leave_admin.py.
 */
trait EWS_Leave_Admin_Trait {

    private function leave_admin_redirect($args=[]){
        wp_safe_redirect(add_query_arg($args,admin_url('admin.php?page=ews31-leaves')));
        exit;
    }

    public function admin_leaves(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view: the query values only choose what to show (filters, paging, notices); nothing is saved
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        $this->ensure_leave_schema();
        global $wpdb;
        // Leave return (3.31.161): two more tabs, only with the switch on.
        $tab=sanitize_key($_GET['tab']??'');
        if(($tab==='return'||$tab==='changed') && $this->leave_return_on()){$this->print_template('admin/leave-return',$this->leave_admin_return_view($tab));return;}
        // Company holidays are not leave days (3.31.162): its tab, only with the switch on.
        if($tab==='holidays' && $this->leave_holidays_on()){$this->print_template('admin/leave-holidays',$this->leave_admin_holidays_view());return;}
        // The most people away, and closed days (3.31.226): its tab, only with the switch on.
        if($tab==='limits' && $this->leave_limits_on()){$this->print_template('admin/leave-limits',$this->leave_limits_view());return;}
        // Substitute days (3.31.237): its tab, once the company gives them.
        if($tab==='substitute' && $this->substitute_tab_url()!==''){$this->print_template('admin/substitute-days',$this->substitute_days_view());return;}
        $year=$this->leave_year();
        $years=AdminRecordRules::balanceYears($year);
        $shown_year=absint($_GET['balance_year']??$year);
        if(!in_array($shown_year,$years,true))$shown_year=$year;
        $balances=$wpdb->get_results($wpdb->prepare("SELECT b.*,e.name employee_name,t.name type_name FROM {$wpdb->prefix}ews_leave_balances b
             JOIN %i e ON e.id=b.employee_id AND e.active=1
             JOIN {$wpdb->prefix}ews_leave_types t ON t.id=b.leave_type_id
             WHERE b.leave_year=%d ORDER BY e.name ASC,t.name ASC",$this->employees,$shown_year));
        $balance_rows=[];$sub=$this->substitute_in_balances([]);   // 3.31.237: on its own tab
        foreach((array)$balances as $b){
            if($sub && (int)$b->leave_type_id===$sub['type'])continue;
            $balance_rows[]=['employee'=>$b->employee_name,'type'=>$b->type_name,'entitlement'=>(float)$b->entitlement,'used'=>(float)$b->used,'pending'=>(float)$b->pending,
                'remaining'=>Balance::remaining((float)$b->entitlement,(float)$b->used,(float)$b->pending),
                'own'=>CarryRules::own($b),'carried'=>(float)($b->carried??0),'key'=>(int)$b->employee_id.'-'.(int)$b->leave_type_id];
        }
        $types=(array)$wpdb->get_results("SELECT * FROM {$wpdb->prefix}ews_leave_types ORDER BY id ASC");
        $this->print_template('admin/leaves',[
            'types'=>$types,'carry'=>$this->leave_carry_view($types,$balance_rows,$shown_year,$year),
            'file_rules'=>$this->leave_files_type_rules(),   // leave attachments (3.31.174): null while off
            'employees'=>$this->people_active_list(),
            'year'=>$year,'years'=>$years,'shown_year'=>$shown_year,'balances'=>$balance_rows,
            'saved'=>isset($_GET['leave_admin_saved']),'recorded'=>isset($_GET['leave_recorded'])?($this->closed_month_done_text('saved')?:'Leave recorded successfully.'):'',
            'record_error'=>isset($_GET['leave_record_error'])?sanitize_text_field(wp_unslash($_GET['leave_record_error'])):'',
            'post_url'=>admin_url('admin-post.php'),'page_url'=>admin_url('admin.php?page=ews31-leaves'),
            'tabs'=>$this->leave_return_on(),'holiday_tab'=>$this->leave_holidays_on(),'files_tab'=>$this->leave_files_tab_url(),'sub_tab'=>$this->substitute_tab_url(),'limits_tab'=>$this->leave_limits_tab_url(),'ask'=>$this->leave_limit_ask_view(),
        ]);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /**
     * Records an approved leave directly. The date can be in the past. The days are reserved on
     * the balance of the leave's year and then approved, like an employee request, so other
     * pending reservations, the charged year and later cancellation all stay consistent.
     */
    public function admin_admin_leave_record(){
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        check_admin_referer('ews_admin_leave_record');
        $on=$this->services()->wholeSave()->connection();   // what is read from here on is saved on this connection, or not at all (3.31.227)
        global $wpdb;
        $this->ensure_leave_schema();
        $employee_id=absint($_POST['employee_id']??0);
        $leave_type_id=absint($_POST['leave_type_id']??0);
        $start=sanitize_text_field(wp_unslash($_POST['start_date']??''));
        $end=sanitize_text_field(wp_unslash($_POST['end_date']??''));
        $reason=trim(sanitize_textarea_field(wp_unslash($_POST['reason']??'')));
        $fail=function($code,$remaining=0){$this->leave_admin_redirect(['leave_record_error'=>rawurlencode(AdminRecordRules::message($code,$remaining))]);};

        $facts=['start_valid'=>$employee_id&&$this->valid_date($start),'end_valid'=>$this->valid_date($end),'start'=>$start,'end'=>$end];
        if($error=AdminRecordRules::check($facts))$fail($error);
        $emp=$this->leave_active_employee($employee_id);
        // Approved as it is recorded, so never for oneself (3.31.232, docs/tasks/own-records.md); a WordPress administrator's own is marked in the Audit Log.
        if($emp && !current_user_can('manage_options') && OwnRecord::is((int)$emp->wp_user_id,(int)get_current_user_id()))$this->leave_admin_redirect(['leave_record_error'=>rawurlencode(__('You cannot record a leave for yourself. Ask for it from the app, or ask someone else in HR to record it.','workforce-one'))]);
        $type=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ews_leave_types WHERE id=%d AND active=1 LIMIT 1",$leave_type_id));
        $facts+=['employee_found'=>(bool)$emp,'type_found'=>(bool)$type];
        if($error=AdminRecordRules::check($facts))$fail($error);
        $days=$this->vacation_working_days_count($start,$end);
        $bal=$this->ensure_leave_balance($employee_id,$leave_type_id,\WorkforceOne\Leave\RequestRules::year($start));
        if(!$bal)$this->leave_admin_redirect(['leave_record_error'=>rawurlencode('Could not initialize the employee leave balance.')]);
        $remaining=Balance::remaining((float)$bal->entitlement,(float)$bal->used,(float)$bal->pending);
        $facts+=['working_days'=>$days,'overlaps'=>$this->leave_overlap($employee_id,$start,$end),'deducts'=>(bool)(int)$type->deduct_balance,'remaining'=>$remaining];
        if($error=AdminRecordRules::check($facts))$fail($error,max(0,$remaining));

        $now=current_time('mysql');
        // A day over the limit or closed (3.31.226): HR is asked first, then it is recorded (what they said yes to comes back with the form).
        $confirmed=$this->leave_limits_on()?sanitize_key($_POST['limit_yes']??''):null;
        $this->leave_limit_begin();
        // Under the employee's leave lock, as an employee's own request (3.31.91).
        // Days of a closed payroll month (3.31.235): under the lock of closing one too, and asked first, like the limits.
        $closed_yes=sanitize_text_field(wp_unslash($_POST['closed_yes']??''));
        $pay_days=[['employee'=>$employee_id,'from'=>$start,'to'=>$end]];
        $question=['lines'=>[],'seal'=>''];
        [$error,$id]=$this->ews_with_lock('leave_emp_'.$employee_id,function()use($emp,$type,$start,$end,$days,$reason,$bal,$now,$remaining,$confirmed,$on,$closed_yes,$pay_days,&$question){
            $r=$this->services()->closedMonths()->guarded($pay_days,function()use($emp,$type,$start,$end,$days,$reason,$bal,$now,$remaining,$confirmed,$on,$closed_yes,$pay_days,&$question){
                $question=$this->closed_month_question($pay_days);
                if($question===null)return ['Could not check whether the payroll of these days is closed. Nothing was recorded; please try again.',0];
                if($question['seal']!=='' && $question['seal']!==$closed_yes)return ['closed_ask',0];
                return $this->leave_admin_record_locked($emp,$type,$start,$end,$days,$reason,$bal,$now,$remaining,$confirmed,$on);
            });
            return is_array($r)?$r:[$r===\WorkforceOne\Payroll\ClosedMonthCarry::BUSY?$this->closed_month_busy_text():'Could not commit the leave record.',0];
        },['Another leave of this employee is being saved. Try again in a moment.',0]);
        $this->leave_limit_lost_audit();
        if($error==='limit_ask'||$error==='closed_ask')$this->leave_limit_ask($emp,$type,['employee_id'=>$employee_id,'leave_type_id'=>$leave_type_id,'start'=>$start,'end'=>$end,'reason'=>$reason],(array)$question);
        if($error)$this->leave_admin_redirect(['leave_record_error'=>rawurlencode($error)]);
        if($confirmed!==null && $confirmed!=='')$this->leave_limit_recorded($id,$emp);
        $this->day_off_leave_approved($employee_id,$start,$end);   // 3.31.237
        $this->audit('admin_leave_record','leave_request',$id,$emp->name.OwnRecord::mark((int)$emp->wp_user_id,(int)get_current_user_id()).' / '.$type->name.' / '.$start.' to '.$end.' / '.$days.' working day(s) / direct Admin approval');
        if($closed_yes!=='')delete_transient($this->leave_limit_ask_key());
        // The employee hears of it only when it changes their next pay (3.31.235, owner); otherwise, as before, they are not told.
        $told=$this->closed_month_told($employee_id);
        if($told!=='' && (int)($emp->wp_user_id??0))$this->notify((int)$emp->wp_user_id,'leave',__('Leave recorded','workforce-one'),
            /* translators: 1: leave type, 2: first day, 3: last day */
            sprintf(__('Your %1$s from %2$s to %3$s was recorded.','workforce-one'),$type->name,$start,$end).$told,['entity_id'=>$id]);
        $this->leave_admin_redirect(['leave_recorded'=>1]+$this->closed_month_done_arg());
    }

    /** @return array{0:string,1:int} [error message ('' = saved), request id] */
    private function leave_admin_record_locked($emp,$type,$start,$end,$days,$reason,$bal,$now,$remaining,$confirmed=null,?object $on=null){
        $error='';$id=0;
        $save=$this->services()->wholeSave();   // all of it or nothing, also when the connection is lost (3.31.227)
        $done=$save->run(function()use(&$error,&$id,$emp,$type,$start,$end,$days,$reason,$bal,$now,$remaining,$confirmed){
            $id=$this->leave_insert_request($emp,$type,$start,$end,$days,$reason,$bal,$confirmed);
            if(!is_int($id)){$error=$id==='limit_ask'?'limit_ask':($id==='overlap'||$id==='balance'||$id==='carry_used'||$id==='sub_none'?AdminRecordRules::message($id,max(0,$remaining)):'Could not create the leave record.');$id=0;return false;}
            // Direct Admin recording is an immediate approval through the normal final-approval path.
            $final=$this->leave_apply_final_approval($this->leave_request_row($id),$emp,$bal,get_current_user_id(),$now);
            if(is_wp_error($final))$error=$final->get_error_message();
            return $error==='';
        },function()use(&$id){return $this->leave_is_kept($id);},$on??$save->connection());
        if($done===\WorkforceOne\Platform\WholeSave::FAILED || ($done!==true && $error===''))$error='Could not commit the leave record.';   // also when a step gave its own reason for what it could not read
        return [$error,(int)$id];
    }

    public function admin_leave_type_save(){
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        check_admin_referer('ews_leave_type_save');
        global $wpdb;$this->ensure_leave_schema();
        $table=$wpdb->prefix.'ews_leave_types';
        $id=absint($_POST['id']??0);$name=trim(sanitize_text_field(wp_unslash($_POST['name']??'')));
        $ent=max(0,floatval(wp_unslash($_POST['annual_entitlement']??0)));$ded=!empty($_POST['deduct_balance'])?1:0;$active=!empty($_POST['active'])?1:0;
        // Share of a day's pay kept on this leave (Payroll); a form without the field keeps the saved value.
        $paid=isset($_POST['paid_percent'])?max(0,min(100,(int)$_POST['paid_percent'])):null;
        // Planned / unplanned and the year-end carry-over (3.31.99); a form without them keeps the saved values.
        $rules=isset($_POST['kind'])?\WorkforceOne\Leave\TypeRules::fromPost(wp_unslash($_POST)):null;
        if($name==='')wp_die('Leave Type name is required.');
        if($id){
            $was=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE id=%d",$table,$id));
            if(!$was)wp_die('Leave Type not found.');
            if($this->is_substitute_type($was)){$ent=0;$ded=0;$active=1;$paid=100;$rules=null;}   // only its name is the company's (3.31.237)
            $wpdb->update($table,['name'=>$name,'annual_entitlement'=>$ent,'deduct_balance'=>$ded,'active'=>$active]+($paid===null?[]:['paid_percent'=>$paid])+($rules??[]),['id'=>$id]);
        }else{
            $wpdb->insert($table,['name'=>$name,'annual_entitlement'=>$ent,'deduct_balance'=>$ded,'active'=>1,'paid_percent'=>$paid??100]+($rules??[]));
            $id=(int)$wpdb->insert_id;
        }
        $files=$this->leave_files_type_save($id,wp_unslash($_POST));   // leave attachments (3.31.174): only while on
        $this->audit('leave_type_update','leave_type',$id,$name.$files.($rules?' · '.$rules['kind'].($rules['kind']==='unplanned'?' up to '.$rules['after_days'].' day(s) after':'').' · carry '.$rules['carry_mode'].($rules['carry_mode']==='max'?' '.$rules['carry_max']:''):''));
        $this->leave_admin_redirect(['leave_admin_saved'=>1]);
    }

    public function admin_leave_balance_save(){
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        check_admin_referer('ews_leave_balance_save');
        global $wpdb;$this->ensure_leave_schema();
        $eid=absint($_POST['employee_id']??0);$tid=absint($_POST['leave_type_id']??0);$ent=max(0,floatval(wp_unslash($_POST['entitlement']??0)));
        $y=absint($_POST['leave_year']??$this->leave_year());
        if(!in_array($y,AdminRecordRules::balanceYears($this->leave_year()),true))wp_die('Invalid leave year.');
        if(!$this->leave_active_employee($eid))wp_die('Employee not found.');
        $type=$wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}ews_leave_types WHERE id=%d",$tid));
        if(!$type)wp_die('Leave Type not found.');
        $table=$wpdb->prefix.'ews_leave_balances';
        if($this->is_substitute_type($type))wp_die('Substitute days are earned by working on a day off, so they have no yearly balance. See Leaves → Substitute days.');
        $r=$wpdb->get_row($wpdb->prepare("SELECT * FROM %i WHERE employee_id=%d AND leave_type_id=%d AND leave_year=%d",$table,$eid,$tid,$y));
        if(CarryRules::on(TypeRules::config($type)) || ($r && (float)($r->carried??0)>0) || isset($_POST['carry_for']) || (float)wp_unslash($_POST['carried']??0)>0)$this->leave_carry_save($eid,$type,$y,$ent);   // the year's days and the carried ones, apart (3.31.234)
        if($r)$wpdb->update($table,['entitlement'=>$ent,'updated_at'=>current_time('mysql')],['id'=>$r->id],['%f','%s'],['%d']);
        else $wpdb->insert($table,['employee_id'=>$eid,'leave_type_id'=>$tid,'leave_year'=>$y,'entitlement'=>$ent],['%d','%d','%d','%f']);
        $this->audit('leave_balance_update','leave_balance',$r?$r->id:$wpdb->insert_id,'Annual entitlement set to '.$ent.' for '.$y);
        $this->leave_admin_redirect(['leave_admin_saved'=>1,'balance_year'=>$y]);
    }

    /* ------------------------------------------------------------------ days carried from the year before (3.31.234, docs/tasks/leave-carry.md) */

    /** Saves a balance that has, or should have, carried days. Always redirects. */
    private function leave_carry_save($eid,$type,$year,$own){
        // phpcs:disable WordPress.Security.NonceVerification.Missing -- admin_leave_balance_save() checked it
        $typed=isset($_POST['carried'])?sanitize_text_field(wp_unslash($_POST['carried'])):null;
        $key=$eid.'-'.(int)$type->id;
        // The form was filled for another employee, type or year: its numbers are not this one's.
        if(isset($_POST['carry_for']) && sanitize_text_field(wp_unslash($_POST['carry_for']))!==$key.'-'.$year)$this->leave_admin_redirect(['balance_for'=>$key,'balance_year'=>$year,'carry_error'=>'carry_other']);
        $number=function($k){return isset($_POST['carry_for'],$_POST[$k]) && is_numeric($_POST[$k])?(float)$_POST[$k]:null;};
        $seen=$number('carry_rule');$shown=$number('carry_had');   // what the page said the rule gives, and the carried days it showed
        // phpcs:enable WordPress.Security.NonceVerification.Missing
        $on=$this->services()->wholeSave()->connection();
        $emp=$this->people_employee($eid);
        $code=$this->ews_with_lock('leave_emp_'.$eid,function()use($eid,$type,$year,$own,$typed,$seen,$shown,$emp,$on){
            return $this->services()->leaveCarry()->setByHr($eid,$type,$year,(float)$own,$typed,$seen,$shown,($emp?$emp->name:'#'.$eid).' / '.$type->name,$on);
        },'busy');
        if($code==='')$this->leave_admin_redirect(['leave_admin_saved'=>1,'balance_saved'=>$key,'balance_year'=>$year]);
        $this->leave_admin_redirect(['balance_for'=>$key,'balance_year'=>$year,'balance_own'=>$own,'carry_error'=>$code]+($typed!==null && $code!=='carry_ask'?['balance_carried'=>rawurlencode($typed)]:[]));
    }

    /** One of the messages of the balance form. */
    private function leave_carry_message($code,$name,$type,$year){
        if($code==='carry_ask')
            /* translators: 1: employee, 2: a year */
            return sprintf(__('%1$s has days carried from %2$d. Check both numbers, then save. Nothing was saved yet.','workforce-one'),$name,$year-1);
        if($code==='carry_max')
            /* translators: %s: number of days */
            return sprintf(__('No more than %s days are carried for this leave type.','workforce-one'),Format::number(TypeRules::config($type)['carry_max']));
        if($code==='carry_other')
            /* translators: 1: employee, 2: leave type, 3: year */
            return sprintf(__('The form was filled for another balance. These are the numbers of %1$s, %2$s %3$d. Check them, then save. Nothing was saved yet.','workforce-one'),$name,$type->name,$year);
        if($code==='carry_none')return __('This leave type does not carry days over.','workforce-one');
        return $this->leave_admin_return_error($code==='busy'?'busy':'save');
    }

    /**
     * The carried days of the Leaves page: the form's two numbers, and the balances whose carried days do not match what is left of the year before. Null, and
     * nothing read, while no type carries days and no shown balance has any: the page is then as it was.
     * @return array{form:?array<string,mixed>,error:string,notice:string,list:list<array<string,mixed>>,more:int}|null
     */
    private function leave_carry_view(array $types,array $rows,$shown,$current){
        $on=isset($_GET['carry_error']);   // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- read-only view: nothing was saved, and it says why
        foreach($types as $t)if(CarryRules::on(TypeRules::config($t)))$on=true;
        foreach($rows as $b)if($b['carried']>0)$on=true;
        if(!$on)return null;
        $carry=$this->services()->leaveCarry();
        $view=['form'=>null,'error'=>'','notice'=>'','list'=>[],'more'=>0];
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view, as admin_leaves()
        $saved=isset($_GET['balance_saved'])?sanitize_text_field(wp_unslash($_GET['balance_saved'])):'';
        $for=isset($_GET['balance_for'])?sanitize_text_field(wp_unslash($_GET['balance_for'])):$saved;
        if(preg_match('/^(\d+)-(\d+)$/',$for,$m)){
            $emp=$this->leave_active_employee((int)$m[1]);$type=null;
            foreach($types as $t)if((int)$t->id===(int)$m[2])$type=$t;
            $look=$emp && $type?$carry->look((int)$emp->id,$type,(int)$shown):null;
            if($look && $saved!=='' && $look['row'])
                /* translators: 1: employee, 2: leave type, 3: year, 4: days of the year, 5: carried days, 6: total, 7: days left */
                $view['notice']=sprintf(__('%1$s, %2$s %3$d: %4$s + %5$s carried = %6$s, %7$s left.','workforce-one'),$emp->name,$type->name,$shown,Format::number($look['own']),Format::number($look['carried']),Format::number((float)$look['row']->entitlement),
                    Format::number(Balance::remaining((float)$look['row']->entitlement,(float)$look['row']->used,(float)$look['row']->pending)));
            elseif($look && $saved===''){
                $own=isset($_GET['balance_own'])?max(0,(float)$_GET['balance_own']):$look['own'];
                $carried=isset($_GET['balance_carried'])?max(0,(float)$_GET['balance_carried']):$look['carried'];
                $view['form']=['employee_id'=>(int)$emp->id,'type_id'=>(int)$type->id,'year'=>(int)$shown,'own'=>Format::number((float)$own),'carried'=>Format::number((float)$carried),'rule'=>$look['rule'],'had'=>$look['row']?$look['carried']:null,
                    /* translators: 1: a year, 2: days left in it, 3: days the rule carries */
                    'hint'=>$look['rule']===null?'':sprintf(__('%1$d has %2$s left; the type\'s rule gives %3$s.','workforce-one'),$shown-1,Format::number((float)$look['left']),Format::number($look['rule']))];
                if(isset($_GET['carry_error']))$view['error']=$this->leave_carry_message(sanitize_key($_GET['carry_error']),$emp->name,$type,(int)$shown);
            }
        }
        if(isset($_GET['carry_done'])){
            $n=absint($_GET['carry_done']);
            /* translators: %d: number of balances */
            $view['notice']=sprintf(_n('%d balance checked.','%d balances checked.',$n,'workforce-one'),$n);
            if(absint($_GET['carry_left']??0))$view['error']=__('Some balances could not be saved. Try them again.','workforce-one');
        }
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
        if($shown>=$current){
            $list=$carry->differences($types,(int)$shown);
            $view['list']=array_slice($list,0,200);$view['more']=count($list)-count($view['list']);
        }
        return $view;
    }

    /** HR's answer for the balances ticked under "Carried days to check": the rule's number, or keep them. Each is a save of its own. */
    public function admin_leave_carry_check(){
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        check_admin_referer('ews_leave_carry_check');
        $this->ensure_leave_schema();
        $do=sanitize_key($_POST['do']??'');
        if(!in_array($do,['rule','keep'],true))wp_die('Invalid choice.');
        $ids=array_slice(array_unique(array_filter(array_map('absint',(array)($_POST['balance']??[])))),0,200);
        $carry=$this->services()->leaveCarry();$done=0;$names=[];
        foreach($ids as $id){
            $b=$carry->balance($id);
            if(!$b)continue;
            $emp=$this->people_employee((int)$b->employee_id);
            if(!isset($names[(int)$b->leave_type_id])){$t=$this->services()->leaveCarryStore()->type((int)$b->leave_type_id);$names[(int)$b->leave_type_id]=is_object($t)?(string)$t->name:'#'.(int)$b->leave_type_id;}
            $who=($emp?$emp->name:'#'.(int)$b->employee_id).' / '.$names[(int)$b->leave_type_id];
            $on=$this->services()->wholeSave()->connection();
            if($this->ews_with_lock('leave_emp_'.(int)$b->employee_id,function()use($carry,$b,$do,$who,$on){return $carry->settle($b,$do==='rule',$who,$on);},'busy')==='')$done++;
        }
        $this->leave_admin_redirect(['balance_year'=>absint($_POST['balance_year']??0),'carry_done'=>$done,'carry_left'=>count($ids)-$done]);
    }

    /* ------------------------------------------------------------------ Leave return (3.31.161, docs/tasks/leave-return.md §4.4, §4.6) */

    /** The error messages of the HR pages (ReturnRules codes and the handlers' own). */
    private function leave_admin_return_error($code){
        $m=['changed'=>__('The leave changed since the preview. Check it again.','workforce-one'),'moved'=>__('The employee\'s change was decided meanwhile. Check the leave again.','workforce-one'),
            'busy'=>__('Another leave of this employee is being saved. Try again in a moment.','workforce-one'),'save'=>__('Could not save. Nothing was changed.','workforce-one'),
            'done'=>__('The leave is no longer approved.','workforce-one'),'snapshot'=>__('This day is no longer a leave day.','workforce-one'),'kept'=>__('This day is already leave in the schedule.','workforce-one')];
        return $m[$code]??$this->leave_return_message($code);
    }


    /** The data of the tabs "Back at work" and "Changed leave days". @return array<string,mixed> */
    private function leave_admin_return_view($tab){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters and a preview
        $base=['tab'=>$tab,'post_url'=>admin_url('admin-post.php'),'page_url'=>admin_url('admin.php?page=ews31-leaves'),'employees'=>$this->people_active_list(),
            'error'=>isset($_GET['lr_error'])?$this->leave_admin_return_error(sanitize_key($_GET['lr_error'])):'','sub_tab'=>$this->substitute_tab_url(),'limits_tab'=>$this->leave_limits_tab_url(),'done'=>isset($_GET['lr_done'])?sanitize_key($_GET['lr_done']):'','holiday_tab'=>$this->leave_holidays_on(),'files_tab'=>$this->leave_files_tab_url()];
        $today=current_time('Y-m-d');
        if($tab==='changed'){
            $from=sanitize_text_field(wp_unslash($_GET['from']??''));$to=sanitize_text_field(wp_unslash($_GET['to']??''));
            if(!$this->valid_date($from))$from=gmdate('Y-m-d',strtotime($today.' -3 months'));
            if(!$this->valid_date($to))$to=$today;
            $emp=absint($_GET['employee']??0);$pg=max(1,absint($_GET['paged']??1));
            $res=$this->services()->leaveChangedDays()->page($from,$to,$today,$emp,50,($pg-1)*50);
            $ids=array_values(array_unique(array_map(function($x){return (int)$x->employee_id;},$res['rows'])));
            $events=[];
            if($res['rows']){$ds=array_map(function($x){return (string)$x->work_date;},$res['rows']);[,$events]=$this->insights_load($ids,min($ds),max($ds));}
            $closed=$res['rows']?(array)$this->payroll_closed_months(min(array_map(function($x){return (string)$x->work_date;},$res['rows'])),$today):[];
            $rows=[];
            foreach($res['rows'] as $x){
                $ev=$events[(int)$x->employee_id][(string)$x->work_date]??[];
                $by=(int)$x->updated_by?get_userdata((int)$x->updated_by):null;
                $rows[]=['snap_id'=>(int)$x->snap_id,'employee_id'=>(int)$x->employee_id,'employee'=>(string)$x->employee_name,'leave_id'=>(int)$x->leave_id,'type'=>(string)$x->type_name,
                    'start'=>(string)$x->start_date,'end'=>(string)$x->end_date,'day'=>(string)$x->work_date,'status'=>$x->status!==null?(string)$x->status:'',
                    'by'=>$by?(string)$by->display_name:'','at'=>(string)($x->updated_at??''),
                    'in'=>isset($ev['sign_in'])?substr((string)$ev['sign_in']->event_at,11,5):'','out'=>isset($ev['sign_out'])?substr((string)$ev['sign_out']->event_at,11,5):'',
                    'closed'=>in_array(substr((string)$x->work_date,0,7),$closed,true)];
            }
            return $base+['rows'=>$rows,'total'=>$res['total'],'paged'=>$pg,'pages'=>max(1,(int)ceil($res['total']/50)),'from'=>$from,'to'=>$to,'employee'=>$emp];
        }
        $emp=absint($_GET['lr_emp']??0);$lid=absint($_GET['lr_leave']??0);
        $back=sanitize_text_field(wp_unslash($_GET['lr_back']??''));$reason=trim(sanitize_textarea_field(wp_unslash($_GET['lr_reason']??'')));
        // phpcs:enable
        $leaves=[];
        if($emp)$leaves=$this->services()->leaveReturns()->approvedLeaves($emp);
        $preview=null;$check=null;$r=null;
        if($lid){
            $r=$this->leave_request_row($lid,'AND r.employee_id='.(int)$emp);
            if($r && $this->valid_date($back)){
                $preview=$this->services()->leaveReturns()->preview($r,$back);
                $check=\WorkforceOne\Leave\ReturnRules::hrCheck(['reason'=>$reason,'self'=>$this->leave_admin_is_self($r),'status'=>(string)$r->status,'start'=>(string)$r->start_date,'end'=>(string)$r->end_date,'back'=>$back,'effective'=>$preview['effective']]);
                if(!$check && $preview['days']<1)$check=\WorkforceOne\Leave\ReturnRules::ENDED;
            }
        }
        return $base+['emp'=>$emp,'leaves'=>$leaves,'leave'=>$r,'back'=>$back,'reason'=>$reason,'preview'=>$preview,'check'=>$check?$this->leave_admin_return_error($check):''];
    }

    /** HR's own leave (owner: another HR person records it). */
    private function leave_admin_is_self($r){
        return (int)$this->people_user_id((int)$r->employee_id)===(int)get_current_user_id();
    }

    /**
     * HR records that the employee was back at work on a day (owner, 2026-11-24: a reason is required, no further approval, not on
     * HR's own leave; days in a closed payroll month stay leave). The days from then on go back; a change still waiting is closed.
     */
    public function admin_leave_return_record(){
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        check_admin_referer('ews_leave_return_record');
        $this->ensure_leave_schema();
        if(!$this->leave_return_on())wp_die(esc_html__('Leave return is off.','workforce-one'));
        $id=absint($_POST['leave_id']??0);
        $back=sanitize_text_field(wp_unslash($_POST['back_on']??''));
        $reason=trim(sanitize_textarea_field(wp_unslash($_POST['reason']??'')));
        $exp_from=sanitize_text_field(wp_unslash($_POST['expect_from']??''));$exp_days=absint($_POST['expect_days']??0);
        $on=$this->services()->wholeSave()->connection();   // what is read from here on is saved on this connection, or not at all (3.31.231)
        $r=$this->leave_request_row($id);
        if(!$r)wp_die('Leave request not found.');
        $again=['tab'=>'return','lr_emp'=>(int)$r->employee_id,'lr_leave'=>$id,'lr_back'=>$back,'lr_reason'=>rawurlencode($reason)];
        $preview=$this->services()->leaveReturns()->preview($r,$this->valid_date($back)?$back:'0000-00-00');
        $code=\WorkforceOne\Leave\ReturnRules::hrCheck(['reason'=>$reason,'self'=>$this->leave_admin_is_self($r),'status'=>(string)$r->status,'start'=>(string)$r->start_date,'end'=>(string)$r->end_date,'back'=>$back,'effective'=>$preview['effective']]);
        if(!$code && $preview['days']<1)$code=\WorkforceOne\Leave\ReturnRules::ENDED;
        if($code)$this->leave_admin_redirect($again+['lr_error'=>$code]);
        $emp=$this->people_employee((int)$r->employee_id);
        if(!$emp)wp_die('Employee not found.');
        // The return, under the employee's lock and in its own transaction (LeaveReturnService, 3.31.164).
        $o=$this->services()->leaveReturns()->recordReturn($id,$emp,$back,$reason,current_time('mysql'),$exp_from,$exp_days,$on);
        if($o['outcome']!==null)$this->leave_cancel_outcome=$o['outcome'];   // kept as before, also when it failed
        if($o['applied']!==null)$this->leave_return_applied=$o['applied'];
        if($o['result']!==true)$this->leave_admin_redirect($again+['lr_error'=>(string)$o['result']]);
        $closed_round=$o['closed_round'];
        $a=(array)$this->leave_return_applied;
        $days=rtrim(rtrim(number_format((float)($a['back']??0),2,'.',''),'0'),'.');
        /* translators: 1: the day back at work, 2: what happened to the leave (a sentence), 3: HR's reason */
        $msg=sprintf(__('HR recorded that you were back at work on %1$s. %2$s Reason: %3$s','workforce-one'),$back,
            !empty($a['whole'])
                /* translators: 1: leave type, 2: number of days */
                ?sprintf(__('Your %1$s leave was cancelled and %2$s day(s) went back to your balance.','workforce-one'),$r->type_name,$days)
                /* translators: 1: leave type, 2: new last day, 3: number of days, 4: first day given back */
                :sprintf(__('Your %1$s leave now ends on %2$s; %3$s day(s) from %4$s on went back to your balance.','workforce-one'),$r->type_name,gmdate('Y-m-d',strtotime((string)$a['from'].' -1 day')),$days,$a['from']),$reason);
        if($closed_round)$msg.=' '.__('Your change request was closed because HR recorded your return.','workforce-one');
        if($emp->wp_user_id)$this->notify((int)$emp->wp_user_id,'leave',__('Back at work recorded','workforce-one'),$msg,['entity_id'=>$id]);
        $mgr=(int)$this->people_manager_of((int)$emp->id);
        $mgr_user=$mgr?(int)$this->people_user_id($mgr,true):0;
        if($mgr_user && $mgr_user!==(int)get_current_user_id())$this->notify($mgr_user,'leave',__('Back at work recorded','workforce-one'),
            /* translators: 1: employee name, 2: the day back at work, 3: number of days, 4: leave type */
            sprintf(__('HR recorded that %1$s was back at work on %2$s: %3$s day(s) of %4$s went back to the balance.','workforce-one'),$emp->name,$back,$days,$r->type_name),['entity_id'=>$id]);
        $this->leave_admin_redirect(['tab'=>'return','lr_emp'=>(int)$emp->id,'lr_done'=>'recorded']);
    }


    /**
     * "Put the day back to leave" (the report, owner 2026-11-24): a past day of an approved leave that a manager changed is leave
     * again in the schedule. Open payroll months only; the leave and the balance do not change (the day is still charged).
     */
    public function admin_leave_day_restore(){
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        check_admin_referer('ews_leave_day_restore');
        $this->ensure_leave_schema();
        if(!$this->leave_return_on())wp_die(esc_html__('Leave return is off.','workforce-one'));
        $sid=absint($_POST['snap_id']??0);
        $keep=['tab'=>'changed'];
        foreach(['from','to','employee','paged'] as $k)if(isset($_POST[$k]))$keep[$k]=sanitize_text_field(wp_unslash($_POST[$k]));
        $result=$this->services()->leaveReturns()->putBackDay($sid);   // LeaveReturnService (3.31.164)
        $this->leave_admin_redirect($keep+($result===true?['lr_done'=>'restored']:['lr_error'=>(string)$result]));
    }
}
