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
        if($this->dow_leave_type===null)$this->dow_leave_type=$this->services()->systemLeaveTypes()->find(SubstituteDayService::TYPE_KEY)?:false;
        return $this->dow_leave_type?:null;
    }

    /** Made when the company chooses a substitute day, once; what an administrator renamed stays. @return bool */
    private function substitute_leave_type_make(){
        $this->ensure_leave_schema();
        $this->dow_leave_type=null;
        $name=__('Substitute day','workforce-one');
        $other=$name.' ('.__('Work on a day off','workforce-one').')';
        // One type, also when two people switch it on together or the connection is lost: a day is taken through the first one only.
        $save=$this->services()->wholeSave();$on=$save->connection();$r=['ok'=>false,'id'=>0,'name'=>''];
        $done=$this->ews_with_lock('dow_leave_type',function()use($save,$on,$name,$other,&$r){
            return $save->run(function()use($save,$name,$other,&$r){
                $save->about('leave_type',0);
                $r=$this->services()->systemLeaveTypes()->ensure(SubstituteDayService::TYPE_KEY,$name,$other);
                return $r['ok']?true:'save';
            },function(){$t=$this->services()->systemLeaveTypes()->find(SubstituteDayService::TYPE_KEY);return $t && (int)$t->active;},$on);
        },'busy');
        if($done!==true)return false;
        if($r['id'])$this->audit('leave_type_update','leave_type',$r['id'],$r['name'].' · made by Work on a day off');
        return $r['ok'];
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

    /** The substitute days of these dates of a leave go back: they are company holidays now. In its transaction. @param string[] $days @return bool|null null: not such a leave */
    private function substitute_days_back_on($leave,array $days){ return $this->is_substitute_leave($leave)?$this->services()->substituteDays()->giveBackOn((int)$leave->id,$days):null; }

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
