<?php
if (!defined('ABSPATH')) exit;

/**
 * A change approved or made after its payroll month was closed (3.31.235, docs/tasks/leave-closed-month.md; mockup docs/mockups/leave-closed-month/): what the
 * screens say about it. The work is in src/Payroll/ClosedMonthCarry.php. Nobody outside Payroll is told an amount.
 * Behaviour: tests/e2e_leave_closed_month.py.
 */
trait EWS_Closed_Month_Trait {

    /** @var array<string,array{months:list<string>,to:string|null}|null> what a page's cards already asked, by months */
    private $closed_month_known=[];

    private function closed_month_name($month){ return date_i18n('F Y',strtotime($month.'-01')); }

    /** The closed months among some days and, for one month, where its differences go. Nothing is read for days of this month or later. @return array{months:list<string>,to:string|null}|null null = not known */
    private function closed_month_of($from,$to){
        $k=substr((string)$from,0,7).' '.substr((string)$to,0,7);
        if(!array_key_exists($k,$this->closed_month_known)){
            $c=$this->services()->closedMonths();
            $months=$c->monthsIn((string)$from,(string)$to);
            $at=$months && count($months)===1?$c->target($months[0]):null;
            $this->closed_month_known[$k]=$months===null || ($months && count($months)===1 && $at===null)?null:['months'=>$months,'to'=>$at];
        }
        return $this->closed_month_known[$k];
    }

    /** Whether a closed month is among some days; false also when it is not known. */
    private function closed_month_any($from,$to){ return !empty(($this->closed_month_of($from,$to)??[])['months']); }

    /** What an approver reads above the buttons; '' when no day is in a closed month. */
    private function closed_month_line($from,$to){
        $c=$this->closed_month_of($from,$to);
        if($c===null)return __('It could not be checked whether the payroll of these days is closed. Open the page again before you decide.','workforce-one');
        if(!$c['months'])return '';
        $names=implode(', ',array_map([$this,'closed_month_name'],$c['months']));
        /* translators: %s: months */
        if($c['to']===null)return sprintf(__('The payroll of %s is closed. If you approve, any difference in pay goes to the first open month after each.','workforce-one'),$names);
        /* translators: 1: the closed month, 2: the month the difference goes to */
        return sprintf(__('The payroll of %1$s is closed. If you approve, any difference in pay goes to %2$s.','workforce-one'),$names,$this->closed_month_name($c['to']));
    }

    /**
     * What HR is asked before they save: one line for each closed month; [] = nothing to ask.
     * @param list<array{employee:int,from:string,to:string}> $days @return array{lines:list<string>,seal:string}|null null = not known
     */
    private function closed_month_question(array $days){
        $c=$this->services()->closedMonths();$lines=$seals=[];
        foreach($days as $d){
            $months=$c->monthsIn((string)$d['from'],(string)$d['to']);
            if($months===null)return null;
            foreach($months as $m){
                $to=$c->target($m);
                if($to===null)return null;
                /* translators: 1: the closed month, 2: the month the difference goes to */
                $lines[$m]=sprintf(__('The payroll of %1$s is closed. Its payslip stays as it is; any difference in pay goes to %2$s.','workforce-one'),$this->closed_month_name($m),$this->closed_month_name($to));
                $seals[$m]=$m.'>'.$to;
            }
        }
        ksort($lines);ksort($seals);
        return ['lines'=>array_values($lines),'seal'=>implode(',',$seals)];
    }

    /** What was just carried, as "2026-12.2027-01,…" (".x": they have no pay there; "2026-12.x": not worked out): for the page that comes next. @return array<string,string> */
    private function closed_month_done_arg(){
        $moves=array_values(array_unique(array_map(function($x){return $x['from'].($x['to']!==''?'.'.$x['to']:'').($x['paid']?'':'.x');},$this->services()->closedMonths()->carried())));
        return $moves?['cm_done'=>implode(',',$moves)]:[];
    }

    /** The sentence on that page, with the months it is about; '' when nothing was carried. @param string $kind approved | saved */
    private function closed_month_done_text($kind){
        // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- months only, shown after a redirect
        $raw=isset($_GET['cm_done'])?sanitize_text_field(wp_unslash($_GET['cm_done'])):'';
        $out=[];
        foreach(explode(',',substr($raw,0,200)) as $x){
            if(!preg_match('/^(\d{4}-(?:0[1-9]|1[0-2]))(?:\.(\d{4}-(?:0[1-9]|1[0-2])))?(\.x)?$/D',$x,$m) || (($m[2]??'')==='' && empty($m[3])))continue;
            $to=$m[2]??'';
            $a=[$this->closed_month_name($m[1]),$to!==''?$this->closed_month_name($to):''];
            if($to!=='')$out[]=$kind==='saved'
                /* translators: 1: the closed month, 2: the month the difference went to */
                ?vsprintf(__('Saved. The payroll of %1$s was closed, so the difference in pay was added to %2$s.','workforce-one'),$a)
                /* translators: 1: the closed month, 2: the month the difference went to */
                :vsprintf(__('Approved. The payroll of %1$s was closed, so the difference in pay was added to %2$s.','workforce-one'),$a);
            if(!empty($m[3]))$out[]=$this->closed_month_by_hand($m[1],$to);
        }
        return implode(' ',$out);
    }

    /** They get no pay in the month it went to, or the closed month could not be worked out again: somebody has to settle it. */
    private function closed_month_by_hand($from,$to){
        return $to!==''
            /* translators: %s: month */
            ?sprintf(__('The employee has no pay in %s, so it will not be paid by itself: settle it by hand.','workforce-one'),$this->closed_month_name($to))
            /* translators: %s: month */
            :sprintf(__('The change was saved, but the employee\'s pay of %s could not be worked out again, so no difference was added: settle it by hand.','workforce-one'),$this->closed_month_name($from));
    }

    /** The same for an answer that is not a page (WhatsApp). */
    private function closed_month_said(){
        $out='';$said=[];
        foreach($this->services()->closedMonths()->carried() as $x){
            if(isset($said[$x['from']]))continue;
            $said[$x['from']]=true;
            /* translators: 1: the closed month, 2: the month the difference went to */
            if($x['to']!=='')$out.=' '.sprintf(__('The payroll of %1$s was closed, so the difference in pay was added to %2$s.','workforce-one'),$this->closed_month_name($x['from']),$this->closed_month_name($x['to']));
            if(!$x['paid'])$out.=' '.$this->closed_month_by_hand($x['from'],$x['to']);
        }
        return $out;
    }

    /** What the employee's message adds, without the amount; '' when nothing of theirs goes to a pay they will get. */
    private function closed_month_told($employee_id){
        $out=[];
        foreach($this->services()->closedMonths()->carried() as $x){
            if($x['employee']!==(int)$employee_id || !$x['paid'])continue;
            /* translators: 1: the closed month, 2: the month whose pay has the difference */
            $out[]=sprintf(__('The payroll of %1$s was closed, so the difference is in your pay for %2$s.','workforce-one'),$this->closed_month_name($x['from']),$this->closed_month_name($x['to']));
        }
        return $out?' '.implode(' ',$out):'';
    }

    /** Whether an open month pays them. @return bool|null null = could not be read */
    private function closed_month_paid_in($employee_id,$month){
        $reads=$this->services()->completeRead();
        $paid=$reads->run(function()use($employee_id,$month){
            foreach($this->payroll_month($month,(int)$employee_id,true) as $x)if((int)$x['employee']->id===(int)$employee_id)return $x['pay']!==null;
            return false;
        });
        return $reads->failed()?null:(bool)$paid;
    }

    /** @return bool|null null = could not be read */
    private function closed_month_has_payslip($employee_id,$month){
        $reads=$this->services()->completeRead();
        $slip=$reads->run(function()use($employee_id,$month){return $this->payroll_payslip($month,(int)$employee_id)!==null;});
        return $reads->failed()?null:(bool)$slip;
    }

    /** Somebody is closing a month, or changing what its pay is made of, right now. */
    private function closed_month_busy_text(){
        return __('Payroll is being closed or changed right now. Nothing was saved; try again in a moment.','workforce-one');
    }
}
