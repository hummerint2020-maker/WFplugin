<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\Journey\JourneyRules as Road;

/**
 * Employee journey (3.31.222, docs/tasks/employee-journey.md): what happens by itself, every five minutes and only while it is on. A road ends
 * when its last step is done and the person is here; new or moved steps are told in one message a person; from 9:00 on working days, one
 * reminder a day a person for everything due: on the day, once more after two working days with HR told, then silence. What was told and the
 * notifications are saved together, so a stop midway tells nobody twice and forgets nobody. No text names anyone: a phone shows it to whoever
 * holds it. Behaviour: tests/e2e_journey.py.
 */
trait EWS_Journey_Tick_Trait {

    /** The job, only while on (no query while off). */
    public function journey_schedule(){
        if($this->journey_on() && wp_next_scheduled('ews_journey_tick')===false)wp_schedule_event(time()+120,'ews_auto_five_minutes','ews_journey_tick');
    }

    /** WP-Cron, every five minutes while on. */
    public function journey_tick(){
        if(!$this->journey_on()){wp_clear_scheduled_hook('ews_journey_tick');return;}
        $this->ews_with_lock('journey_tick',function(){
            $roads=$this->journey_open_roads();
            if(!$roads)return;
            if($this->journey_follow($roads))$roads=$this->journey_open_roads();
            if(!$roads)return;
            if($this->journey_tell_new($roads))$roads=$this->journey_open_roads();   // what it told is not reminded about again below
            $this->journey_tell_due($roads);
        },null,0);
    }

    /** Everyone on the road, as it is now. @return list<array<string,mixed>> none also when it could not be read: the next run tries again */
    private function journey_open_roads(){
        $rows=$this->journey_store()->open(self::$journey_most);
        return $rows?(array)$this->journey_build($rows):[];
    }

    /** What changed outside the road: the person was archived, their hiring date was changed on their profile, or everything is done and their day came. */
    private function journey_follow(array $roads){
        $store=$this->journey_store();$now=current_time('mysql');$today=substr($now,0,10);$any=false;
        foreach($roads as $r){
            if(!$r['here']){
                if($store->close($r['id'],'cancelled','left','',0,$now)){$this->audit('journey_left','journey',$r['id']);$any=true;}
                continue;
            }
            if($r['anchor']!==(string)$r['row']->anchor && $store->setDay($r['id'],(int)$r['row']->rev,$r['anchor'],$today,$now)){$this->audit('journey_day_changed','journey',$r['id'],$r['row']->anchor.' → '.$r['anchor']);$any=true;}
            if(!$r['open'] && $this->journey_finish($r))$any=true;
        }
        return $any;
    }

    /** New steps, and those of a first day that moved: one message a person, whatever the number of people on the road. */
    private function journey_tell_new(array $roads){
        $by=[];$ids=[];$mine=[];
        foreach($roads as $r)foreach($r['steps'] as $s)if($s['state']==='open' && !$s['told']){$ids[]=$s['id'];$by[$s['id']]=['r'=>$r,'s'=>$s];}
        if(!$ids)return false;
        $ids=array_slice($ids,0,500);$today=current_time('Y-m-d');$at=current_time('Y-m-d H:i:s');
        return $this->journey_send(function($store)use($ids,$by,$today,$at){
            $ids=$store->lockUntold($ids);
            if($ids===null)return null;
            if(!$ids)return [];
            if(!$store->told($ids,$at))return null;
            $n=[];$due=[];
            foreach($ids as $id){
                $r=$by[$id]['r'];$s=$by[$id]['s'];
                // One that is due already is in this message: no reminder about it on top, today.
                if($s['stage'])$due[$s['due'].'|'.$s['stage']][]=$id;
                foreach($s['owes']['to'] as $e){
                    $own=$e===$r['employee'];
                    $n[$e]=$n[$e]??['own'=>0,'new'=>0,'today'=>0,'by'=>[]];
                    $n[$e][$own?'own':'new']++;
                    if(!$own && $s['due']<=$today)$n[$e]['today']++;
                    $n[$e]['by'][(int)$r['row']->created_by]=1;
                }
            }
            foreach($due as $k=>$x){[$d,$stage]=explode('|',$k);if(!$store->reminded($x,$d,(int)$stage))return null;}
            return $n;
        },function($uid,$c){
            // Whoever put them on the road has just seen the steps.
            if(!$c['own'] && array_keys($c['by'])===[$uid])return null;
            $t=[];
            /* translators: %d: how many steps */
            if($c['own'])$t[]=sprintf(_n('%d step is yours in your first days.','%d steps are yours in your first days.',$c['own'],'workforce-one'),$c['own']);
            /* translators: %d: how many steps */
            if($c['new'])$t[]=sprintf(_n('%d step for a new colleague is new or has a new day.','%d steps for new colleagues are new or have a new day.',$c['new'],'workforce-one'),$c['new']);
            /* translators: %d: how many steps */
            if($c['today'])$t[]=sprintf(_n('%d is for today.','%d are for today.',$c['today'],'workforce-one'),$c['today']);
            return [$c['new']?__('Something to prepare','workforce-one'):__('Your first days','workforce-one'),implode(' ',$t)];
        });
    }

    /** The reminders of the day: from 9:00 on a working day, once. */
    private function journey_tell_due(array $roads){
        $now=current_time('mysql');$today=substr($now,0,10);
        if((int)substr($now,11,2)<Road::FROM_HOUR || (string)get_option('ews_journey_reminded_on')===$today || !Road::works($today,$this->working_days(),$this->leave_company_holidays($today,$today)))return;
        $by=[];
        foreach($roads as $r)foreach($r['steps'] as $s)if($s['state']==='open' && $s['stage'])$by[$s['id']]=['stage'=>$s['stage'],'due'=>$s['due'],'to'=>$s['owes']['to'],'employee'=>$r['employee']];
        $hr=$this->journey_group_people()['hr'];
        $sent=!$by || $this->journey_send(function($store)use($by,$hr){
            $ids=$store->lockOpen(array_keys($by));
            if($ids===null)return null;
            $sets=[];$steps=[];
            foreach($ids as $id){$sets[$by[$id]['due'].'|'.$by[$id]['stage']][]=$id;$steps[]=$by[$id];}
            foreach($sets as $k=>$x){[$d,$stage]=explode('|',$k);if(!$store->reminded($x,$d,(int)$stage))return null;}
            return Road::digest($steps,$hr);
        },function($uid,$c){
            $t=[];
            /* translators: %d: how many steps */
            if($c['own'])$t[]=sprintf(_n('%d step of your first days is waiting.','%d steps of your first days are waiting.',$c['own'],'workforce-one'),$c['own']);
            /* translators: %d: how many steps */
            if($c['due'])$t[]=sprintf(_n('%d step for a new colleague is due.','%d steps for new colleagues are due.',$c['due'],'workforce-one'),$c['due']);
            /* translators: %d: how many steps */
            if($c['late'])$t[]=sprintf(_n('%d is late.','%d are late.',$c['late'],'workforce-one'),$c['late']);
            /* translators: %d: how many steps */
            if($c['others'])$t[]=sprintf(_n('%d step is late with someone else.','%d steps are late with someone else.',$c['others'],'workforce-one'),$c['others']);
            return [array_sum($c)===$c['own']?__('Your first days','workforce-one'):__('New colleagues: what is waiting','workforce-one'),implode(' ',$t)];
        });
        // The day is closed only when everything was saved: after a database error the next run tries again.
        if($sent)update_option('ews_journey_reminded_on',$today,false);
    }

    /** Someone pressed Remind. @param array<string,mixed> $road @param array<string,mixed> $s @return string '' or the error */
    private function journey_ask(array $road,array $s){
        $to=array_values(array_filter($s['owes']['to'],function($e){return $e!==$this->journey_me()['employee'];}));
        if(!$to)return 'nobody';
        if($s['nudged'])return 'nudged';
        $none=false;$name=$this->journey_me()['name'];
        $ok=$this->journey_send(function($store)use($s,$to,&$none){
            if(!$store->nudge($s['id'],current_time('Y-m-d'))){$none=true;return null;}
            return array_fill_keys($to,1);
        },function()use($name){
            /* translators: %s: a name */
            return [__('New colleagues: what is waiting','workforce-one'),sprintf(__('%s is asking about a step that is with you.','workforce-one'),$name)];
        });
        return $ok?'':($none?'nudged':'save');
    }

    /**
     * Saves what is told and its notifications together. With an error nothing of it is kept, and nothing of it leaves.
     * @param callable $claim gets the store; employee id => what the text counts, or null when it could not be saved
     * @param callable $text user id, count => [title, text] in the current language, or null for nothing
     */
    private function journey_send(callable $claim,callable $text){
        $store=$this->journey_store();
        $this->push_flush();   // what this request had waiting before is not this one's
        if($this->whatsapp_on())$this->whatsapp_flush();
        if(!$store->begin())return false;
        $n=$claim($store);$ok=$n!==null;
        $people=$n?$this->people_by_ids(array_keys($n),true):[];
        foreach($n?:[] as $e=>$c){
            $uid=(int)($people[$e]->wp_user_id??0);
            if(!$uid)continue;
            $switched=switch_to_locale(get_user_locale($uid));
            $t=$text($uid,$c);
            $id=$t?$this->notify($uid,'journey',$t[0],$t[1],['url'=>$this->journey_url()]):0;
            if($switched)restore_previous_locale();
            if($t && !$id && $this->notification_in_app_allowed('journey')){$ok=false;break;}
        }
        if(!$ok || !$store->commit()){$store->rollback();self::$ews_push_queue=[];self::$ews_wa_queue=[];return false;}
        $this->push_flush();
        if($this->whatsapp_on())$this->whatsapp_flush();
        return true;
    }

    /** With the daily clean-up: those who declined, after six months. Also while off. */
    public function journey_purge(){
        if(!$this->option('ews_journey_made'))return 0;
        $n=$this->journey_store()->purgeDeclined(gmdate('Y-m-d H:i:s',(int)strtotime(current_time('mysql').' UTC -'.Road::KEEP_MONTHS.' months')));
        if($n)$this->audit('journey_declined_deleted','settings',0,'kept '.Road::KEEP_MONTHS.' months');
        return $n;
    }
}
