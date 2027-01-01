<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\DayOffWork\DayOffRules;
use WorkforceOne\DayOffWork\DayOffSettings;

/**
 * "Work on a day off" in wp-admin (3.31.237, docs/tasks/work-on-day-off.md): its card in Feature Configuration → Requests & approvals, and
 * wp-admin → Leaves → Substitute days, where HR sees every earned day, gives one more time or takes one away with a reason, and finds the
 * days off that earned nothing because they were too short or had no Sign Out.
 */
trait EWS_Day_Off_Admin_Trait {

    /* ------------------------------------------------------------------ Feature Configuration */

    /** The card's data. @return array<string,mixed> */
    private function dow_features_view(){
        return ['on'=>$this->dow_enabled(),'s'=>$this->dow_settings(),'my_approvals'=>$this->my_approvals_enabled(),
            'workflow_url'=>admin_url('admin.php?page=ews31-approvals'),'days_url'=>$this->substitute_tab_url()];
    }

    /** Checked before anything is saved; choosing a substitute day makes its leave type. @param array<string,mixed> $post @return array{0:bool,1:array<string,mixed>}|null null = not in the post */
    private function dow_features_validate(array $post){
        if(!isset($post['day_off_work_present']))return null;
        $on=!empty($post['day_off_work_enabled']);$was=$this->dow_enabled();
        [$s,$error]=DayOffSettings::fromPost($post);
        if($error!==''){
            if(!$on && !$was)return [false,$this->dow_settings()];   // off and staying off: a field left wrong does not stop the rest of the page (and is not saved)
            $this->features_redirect(['features_error'=>'dow_'.$error]);
        }
        $apv=isset($post['my_approvals_present'])?!empty($post['my_approvals_enabled']):$this->my_approvals_enabled();
        if($on && !$was && !$apv)$this->features_redirect(['features_error'=>'dow_my_approvals']);
        if($on){
            global $wpdb;
            $missing=function()use($wpdb){foreach(['ews_day_off_requests','ews_substitute_days'] as $t)if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($wpdb->prefix.$t)))!==$wpdb->prefix.$t)return true;return false;};
            if(!$was && $missing()){$this->services()->dayOffWorkSchema();if($missing())$this->features_redirect(['features_error'=>'dow_table']);}
            if($s['reward']===DayOffRules::DAY && !$this->substitute_leave_type_make())$this->features_redirect(['features_error'=>'dow_table']);
        }
        return [$on,$s];
    }

    /** Saved only when it changed. Switching it off closes what nobody worked yet, and everyone concerned is told. @param array{0:bool,1:array<string,mixed>}|null $v */
    private function dow_features_save($v){
        if($v===null)return;
        [$on,$s]=$v;$was=$this->dow_enabled();
        if($s!==$this->dow_settings())update_option('ews_day_off_work',$s,true);
        if($on===$was)return;
        update_option('ews_feature_day_off_work',$on?1:0,true);   // loaded with the options: asked on every page
        $this->day_off_forget();
        if(!$on && $this->dow_used())$this->services()->dayOffRequests()->closeAll();
    }

    /** What switching it off would close, for the page's question. @return array{asked:int,pending:int,approved:int} */
    private function dow_open_counts(){ return $this->dow_used()?$this->services()->dayOffRequests()->openCounts():['asked'=>0,'pending'=>0,'approved'=>0]; }

    /* ------------------------------------------------------------------ Leaves → Substitute days */

    /** The tab's address, '' while there is nothing to show: the company gives a day, or somebody earned one before. */
    private function substitute_tab_url(){
        return $this->dow_used() || ($this->dow_enabled() && $this->dow_settings()['reward']===DayOffRules::DAY)?admin_url('admin.php?page=ews31-leaves&tab=substitute'):'';
    }

    /** The page HR's messages open. @param string $state a filter of the list */
    private function dow_hr_url($state=''){ return add_query_arg(array_filter(['page'=>'ews31-leaves','tab'=>'substitute','sub_state'=>$state]),admin_url('admin.php')); }

    /** The tab's data. @return array<string,mixed> */
    private function substitute_days_view(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only filters and messages after a redirect
        $state=sanitize_key($_GET['sub_state']??'');$emp=absint($_GET['employee']??0);$pg=max(1,absint($_GET['paged']??1));$per=30;
        $states=['free','ending','held','used','expired','removed','check'];
        if(!in_array($state,$states,true))$state='';
        $days=$this->services()->substituteDays();$people=$emp?[$emp]:null;
        $page=$days->page($people,$state,$per,($pg-1)*$per);
        $bad=$pg===1 && in_array($state,['','check'],true)?$this->services()->dayOffRequestStore()->notEarned(DayOffRules::addDays(current_time('Y-m-d'),-60),$people,50):[];
        $ids=array_merge(array_map(function($d){return (int)$d->employee_id;},$page['rows']),array_map(function($r){return (int)$r->employee_id;},$bad));
        $names=$this->people_names_by_ids(array_values(array_unique($ids)));$today=current_time('Y-m-d');$rows=[];
        foreach($page['rows'] as $d){
            $st=(string)$d->state;$holiday=$this->company_leave_dates((string)$d->worked_date,(string)$d->worked_date);
            $rows[]=['id'=>(int)$d->id,'name'=>$names[(int)$d->employee_id]??'#'.(int)$d->employee_id,'state'=>$st==='free' && (string)$d->expires_on<$today?'expired':$st,'worked'=>$this->dow_day($d->worked_date).($holiday?' · '.(string)reset($holiday):''),
                'hours'=>$this->duration_label((int)$d->worked_minutes),'last'=>$this->dow_day($d->expires_on),'leave_day'=>$d->leave_date?$this->dow_day($d->leave_date):'','check'=>(string)$d->to_check,'reason'=>(string)$d->change_reason,
                'can'=>in_array($st,['free','expired'],true),'min'=>max($today,DayOffRules::addDays((string)$d->expires_on,1)),'max'=>DayOffRules::addDays($today,2*DayOffSettings::EXPIRE_DAYS[1])];
        }
        $none=[];
        foreach($bad as $r)$none[]=['name'=>$names[(int)$r->employee_id]??'#'.(int)$r->employee_id,'worked'=>$this->dow_day($r->work_date),'hours'=>$r->worked_minutes!==null?$this->duration_label((int)$r->worked_minutes):'—','open'=>(string)$r->outcome===DayOffRules::OPEN,
            'money'=>(string)$r->reward===DayOffRules::MONEY,'min'=>$this->dow_hours_text((int)$r->min_minutes/60)];
        $done=['extended'=>__('The day has a new last day, and the employee was told.','workforce-one'),'removed'=>__('The day was removed, and the employee was told.','workforce-one'),'checked'=>__('Marked as looked at.','workforce-one')];
        $err=['reason'=>__('Write the reason. Nothing was changed.','workforce-one'),'date'=>__('Choose a last day after the present one, within two years. Nothing was changed.','workforce-one'),
            'done'=>__('That day changed meanwhile, so nothing was changed. Look at it again.','workforce-one'),'save'=>__('It could not be saved. Try again.','workforce-one')];
        return ['rows'=>$rows,'none'=>$none,'totals'=>$days->totals(null),'total'=>$page['total'],'page'=>$pg,'pages'=>max(1,(int)ceil($page['total']/$per)),'state'=>$state,'employee'=>$emp,'employees'=>$this->people_active_list(),
            'done'=>$done[sanitize_key($_GET['sub_done']??'')]??'','error'=>isset($_GET['sub_error'])?($err[sanitize_key($_GET['sub_error'])]??$err['save']):'','post_url'=>admin_url('admin-post.php'),'page_url'=>admin_url('admin.php?page=ews31-leaves'),'tab_url'=>$this->dow_hr_url(),
            'return_tabs'=>$this->leave_return_on(),'holiday_tab'=>$this->leave_holidays_on(),'limits_tab'=>$this->leave_limits_tab_url(),'files_tab'=>$this->leave_files_tab_url()];
        // phpcs:enable
    }

    /** admin-post ews_substitute_day_change: more time, removed, or looked at. With a reason, in the Audit Log. */
    public function substitute_day_change(){
        if(!$this->can('ews_manage_settings'))wp_die('Access denied');
        $id=absint($_POST['id']??0);
        check_admin_referer('ews_substitute_day_change_'.$id);
        $do=sanitize_key($_POST['what']??'');$reason=sanitize_textarea_field(wp_unslash($_POST['reason']??''));
        $days=$this->services()->substituteDays();
        if($do==='extend')$r=$days->extend($id,sanitize_text_field(wp_unslash($_POST['until']??'')),$reason);
        elseif($do==='remove')$r=$days->remove($id,$reason);
        else $r=$days->checked($id);
        $back=$this->dow_hr_url(sanitize_key($_POST['sub_state']??''));
        if(absint($_POST['employee']??0))$back=add_query_arg('employee',absint($_POST['employee']),$back);
        wp_safe_redirect(add_query_arg($r===''?['sub_done'=>$do==='extend'?'extended':($do==='remove'?'removed':'checked')]:['sub_error'=>$r],$back));exit;
    }
}
