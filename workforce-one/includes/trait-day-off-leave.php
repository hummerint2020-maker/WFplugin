<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\DayOffWork\SubstituteDayService;
use WorkforceOne\Leave\WorkingDays;

/**
 * Substitute days as leave (3.31.237, docs/tasks/work-on-day-off.md §5.5): the leave type they are taken through, and what an ordinary leave
 * of it does to them, inside the leave's own transaction: asking keeps one for each of its days, approving takes them, and a leave that is
 * refused, withdrawn, cancelled or shortened gives them back. Every function here answers at once, with no query, on a site that never used
 * the feature. The days themselves: src/DayOffWork/SubstituteDayService.php.
 */
trait EWS_Day_Off_Leave_Trait {

    /** @var object|false|null the type, read once in a request */
    private $dow_leave_type=null;

    /** Whether this row of ews_leave_types is the type of substitute days. */
    private function is_substitute_type($type){ return is_object($type) && (string)($type->system_key??'')===SubstituteDayService::TYPE_KEY; }

    /** The leave type substitute days are taken through, or null. */
    private function substitute_leave_type(){
        if(!$this->dow_used() && !$this->dow_enabled())return null;
        if($this->dow_leave_type===null){
            global $wpdb;
            $this->dow_leave_type=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE system_key=%s ORDER BY id LIMIT 1',$wpdb->prefix.'ews_leave_types',SubstituteDayService::TYPE_KEY))?:false;
        }
        return $this->dow_leave_type?:null;
    }

    /** Made when the company chooses a substitute day, once; what an administrator renamed stays. @return bool */
    private function substitute_leave_type_make(){
        $this->ensure_leave_schema();
        $this->dow_leave_type=null;global $wpdb;$t=$wpdb->prefix.'ews_leave_types';
        $row=$wpdb->get_row($wpdb->prepare('SELECT * FROM %i WHERE system_key=%s ORDER BY id LIMIT 1',$t,SubstituteDayService::TYPE_KEY));
        if($wpdb->last_error!=='')return false;
        if($row){
            if((int)$row->active)return true;
            return $wpdb->update($t,['active'=>1],['id'=>(int)$row->id],['%d'],['%d'])!==false;
        }
        $name=__('Substitute day','workforce-one');
        if($wpdb->get_var($wpdb->prepare('SELECT id FROM %i WHERE name=%s LIMIT 1',$t,$name)))$name.=' ('.__('Work on a day off','workforce-one').')';   // the company has a type of that name already: theirs is left alone
        $ok=$wpdb->insert($t,['name'=>$name,'annual_entitlement'=>0,'deduct_balance'=>0,'active'=>1,'paid_percent'=>100,'kind'=>'planned','after_days'=>0,'carry_mode'=>'none','carry_max'=>0,'system_key'=>SubstituteDayService::TYPE_KEY],['%s','%f','%d','%d','%d','%s','%d','%s','%f','%s']);
        if($ok)$this->audit('leave_type_update','leave_type',(int)$wpdb->insert_id,$name.' · made by Work on a day off');
        return (bool)$ok;
    }

    /** Whether a leave (a row with leave_type_id) is taken from substitute days. */
    private function is_substitute_leave($leave){
        if(!$leave || !$this->dow_used())return false;
        $t=$this->substitute_leave_type();
        return $t && (int)$t->id===(int)$leave->leave_type_id;
    }

    /** A leave of that type was just inserted: one day is kept for each of its working days. In its transaction. @return string '' | sub_none | save */
    private function substitute_days_hold($id,$emp,$type,$start,$end,array $skipped){
        if(!$this->is_substitute_type($type))return '';
        if(!$this->dow_used())return 'sub_none';
        $r=$this->services()->substituteDays()->holdForLeave((int)$id,(int)$emp->id,WorkingDays::dates((string)$start,(string)$end,$this->working_days(),$skipped));
        return $r==='none'?'sub_none':$r;
    }

    /** The leave was approved. In its transaction. */
    private function substitute_days_use($leave){ return !$this->is_substitute_leave($leave) || $this->services()->substituteDays()->useForLeave((int)$leave->id); }

    /** The leave is over, or ends earlier: the days from $from on ('' = all) go back with the last day they had. In its transaction. */
    private function substitute_days_back($leave,$from=''){ return !$this->is_substitute_leave($leave) || $this->services()->substituteDays()->giveBack((int)$leave->id,(string)$from); }

    /** The type in the leave form: the days free, and until when. Null when the person has none. @return array<string,mixed>|null */
    private function substitute_form_type($employee_id){
        if(!$employee_id || !$this->dow_used())return null;
        $n=$this->services()->substituteDays()->count((int)$employee_id);
        if($n['free']<1)return null;
        /* translators: %s: last day of the substitute day that ends first */
        return ['deducts'=>true,'available'=>number_format_i18n($n['free']),'of'=>'','of_text'=>sprintf(__('The first until %s','workforce-one'),$this->dow_day($n['first']))];
    }

    /** The message when the free days do not cover the leave asked for. */
    private function substitute_none_text(){
        $me=$this->dow_used()?$this->current_employee():null;
        $n=$me?$this->services()->substituteDays()->count((int)$me->id):['free'=>0,'first'=>''];
        if($n['free']<1)return __('You have no substitute day to take.','workforce-one');
        $last='';
        foreach($this->services()->substituteDays()->ofEmployee((int)$me->id) as $d)if((string)$d->state==='free')$last=max($last,(string)$d->expires_on);
        /* translators: 1: number of days, 2: day */
        return sprintf(_n('You have %1$s substitute day, and it can be taken until %2$s. Ask for that many working days, up to that day.','You have %1$s substitute days, and the last one can be taken until %2$s. Ask for that many working days, each before the end of one of them.',$n['free'],'workforce-one'),number_format_i18n($n['free']),$this->dow_day($last));
    }

    /**
     * The balances of a list without this type's own row (always 0), and with the days free instead.
     * @param int[] $employee_ids @return array{type:int,name:string,free:array<int,array{free:int,first:string}>}|null null: nothing to add or take out
     */
    private function substitute_in_balances(array $employee_ids){
        $t=$this->dow_used()?$this->substitute_leave_type():null;
        if(!$t)return null;
        $free=[];
        foreach(array_chunk(array_map('intval',$employee_ids),500) as $part)$free+=$this->services()->substituteDays()->counts($part);
        return ['type'=>(int)$t->id,'name'=>(string)$t->name,'free'=>$free];
    }
}
