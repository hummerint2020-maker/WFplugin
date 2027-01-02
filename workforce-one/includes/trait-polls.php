<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\Polls\Data\PollQuery;
use WorkforceOne\Polls\Data\PollSchema;
use WorkforceOne\Polls\PollNoticePorts;
use WorkforceOne\Polls\PollPorts;
use WorkforceOne\Polls\PollRules;

/**
 * Employee polls: wp-admin → Employee Polls (create, audience, results visibility, vote changes,
 * anonymous or named voting, notifications, participation, export, the moves from state to state) and the
 * employee app (the Dashboard card and the Polls page). Rules: src/Polls/PollRules.php; saving and the files:
 * src/Polls/PollService.php, telling people: src/Polls/PollNotices.php (3.31.238, docs/tasks/polls-hardening.md);
 * pages: templates/admin/polls.php, templates/app/polls.php, templates/app/poll-card.php.
 */
trait EWS_Polls_Trait {

    /** Polls on a page, in wp-admin and of the past ones in the app. */
    private static $polls_a_page=20;

    private function ensure_polls_schema(){
        if($this->ews_schema_is_current())return;
        global $wpdb;
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        foreach(PollSchema::sql($wpdb->prefix,$wpdb->get_charset_collate()) as $sql)dbDelta($sql);
        if(!$this->services()->pollStore()->made()){$this->ews_step_errors[]='polls: the new columns or the table of who is told are not there';delete_option('ews_polls_made');return;}   // the update runs again
        if($this->option('ews_polls_made')!=='3.31.238')update_option('ews_polls_made','3.31.238',true);
        $this->polls_names_known();
    }

    /** The polls' own tables are as this version needs them, also while the update of another part of the plugin has not finished (autoloaded: no query). */
    private function polls_ready(){ return $this->option('ews_polls_made')==='3.31.238'; }

    /**
     * The polls there were before 3.31.238: may a file name who voted? Of an anonymous poll never; of a named one with votes only when the Audit Log shows that it
     * was named all along (docs/tasks/polls-hardening.md §6). Polls that were looked at are not looked at again.
     */
    private function polls_names_known(){
        $store=$this->services()->pollStore();
        $polls=$store->unsureNames();
        $trail=$polls?$this->services()->pollQuery()->trail():[];
        if($polls===null || $trail===null){$this->ews_step_errors[]='polls: whether old named polls were anonymous once could not be read';return;}
        $no=[];
        // An anonymous one is marked too: its names stay out also when an older version, put back for a while, lets somebody untick Anonymous.
        foreach($polls as $id=>$kind)if($kind==='anonymous' || ($kind==='named' && !PollRules::namedAllAlong(...($trail[$id]??[0,0,0]))))$no[]=(int)$id;
        if(!$store->setWithheld($no,true) || !$store->setWithheld(array_values(array_diff(array_map('intval',array_keys($polls)),$no)),false))$this->ews_step_errors[]='polls: whether old named polls were anonymous once could not be saved';
    }

    /** The two permissions of 3.31.238 go once to whoever has Manage Settings: our roles by roles_matrix(), here the site's other roles and the people who have it by name. */
    public function polls_permissions_once(){
        // init: the update itself runs before WordPress knows its users' functions. Autoloaded, so nothing is read once it is done.
        if($this->option('ews_polls_permissions_made') || !$this->polls_ready() || get_transient('ews_polls_permissions_retry'))return;
        $both=['ews_manage_polls','ews_export_polls'];$ok=true;
        foreach(wp_roles()->role_objects as $slug=>$role){
            if(isset($this->role_defs()[$slug]) || empty($role->capabilities['ews_manage_settings']))continue;
            foreach($both as $cap)if(!isset($role->capabilities[$cap]))$role->add_cap($cap);
        }
        global $wpdb;
        foreach($this->access_ids(['meta_query'=>[['key'=>$wpdb->get_blog_prefix().'capabilities','value'=>'"ews_manage_settings"','compare'=>'LIKE']]]) as $uid){ // phpcs:ignore WordPress.DB.SlowDBQuery.slow_db_query_meta_query -- once, in the update
            $caps=$this->access_caps($uid);
            if($caps===null){$ok=false;continue;}   // written now, these would be all that is left of their permissions
            if(!array_key_exists('ews_manage_settings',$caps))continue;
            $want=$caps;
            foreach($both as $cap)if(!array_key_exists($cap,$want))$want[$cap]=(bool)$caps['ews_manage_settings'];
            if($want!==$caps && update_user_meta($uid,$wpdb->get_blog_prefix().'capabilities',$want)===false)$ok=false;
        }
        if($ok && $wpdb->last_error==='')update_option('ews_polls_permissions_made',1,true);
        else set_transient('ews_polls_permissions_retry',1,5*MINUTE_IN_SECONDS);   // tried again, but not by every request
    }

    private function polls_now(){
        return current_time('mysql');
    }

    /** What PollService reaches in the plugin. */
    private function poll_ports(): PollPorts {
        $call=function($fn,...$args){return $this->$fn(...$args);};
        $department=function($id){return $this->services()->departmentStore()->activeId($id)!==null;};
        return new class($call,$department) implements PollPorts {
            private $call;private $department;
            public function __construct(callable $call,callable $department){ $this->call=$call;$this->department=$department; }
            public function now(): string { return (string)($this->call)('polls_now'); }
            public function actorId(): int { return (int)get_current_user_id(); }
            public function schemaReady(): bool { return (bool)($this->call)('polls_ready'); }
            public function employee(int $userId): ?object { $e=($this->call)('people_employee_by_user',$userId); return is_object($e)?$e:null; }
            public function departmentActive(int $id): bool { return $id>0 && (bool)($this->department)($id); }
            public function audience(int $department): array { return ($this->call)('poll_people',$department); }
        };
    }

    /** Who a poll is for and can be told: active, with an app account. @return list<array{0:int,1:int}> employee, user */
    private function poll_people($department){
        $out=[];
        foreach($this->people_active_users() as $e)if(!$department || (int)$e->department_id===$department)$out[]=[(int)$e->id,(int)$e->wp_user_id];
        return $out;
    }

    /** What PollNotices reaches in the plugin. */
    private function poll_notice_ports(): PollNoticePorts {
        $call=function($fn,...$args){return $this->$fn(...$args);};
        return new class($call) implements PollNoticePorts {
            private $call;
            public function __construct(callable $call){ $this->call=$call; }
            public function now(): string { return (string)($this->call)('polls_now'); }
            public function after(int $minutes): string { return gmdate('Y-m-d H:i:s',(int)strtotime($this->now().' UTC')+$minutes*60); }
            public function audience(int $department): array { return ($this->call)('poll_people',$department); }
            public function here(array $employees): array { return (array)($this->call)('people_by_ids',$employees,true); }
            public function begin(): void { ($this->call)('poll_queues_leave'); }
            public function tell(int $user,object $poll){ return ($this->call)('poll_tell',$user,$poll); }
            public function kept(): void { ($this->call)('poll_queues_leave'); }
            public function dropped(): void { ($this->call)('poll_queues_drop'); }
            public function push(object $poll,array $urls): array { return (array)($this->call)('poll_push',$poll,$urls); }
        };
    }

    private function poll_notices(){ return $this->services()->pollNotices(); }

    /** The pushes and WhatsApp lines this request has waiting go out now. */
    private function poll_queues_leave(){
        $this->push_flush();
        if($this->whatsapp_on())$this->whatsapp_flush();
    }

    private function poll_queues_drop(){ self::$ews_push_queue=[];self::$ews_wa_queue=[]; }

    /** It may be over before a WhatsApp line that is queued now goes out. */
    private function poll_ends_soon($ends_at){
        return $ends_at && strtotime((string)$ends_at)<=strtotime($this->polls_now())+(int)$this->whatsapp_settings()['notify_ttl_hours']*3600;
    }

    /** One person's notification, in their language. @return string|null|false PollNoticePorts::tell() */
    private function poll_tell($uid,$poll){
        $app=$this->notification_in_app_allowed('poll');
        // A WhatsApp line waits in its queue for up to its own hours: none for a poll that may be over by then, and none that could not be taken back (by its notification).
        $whatsapp=$app && $this->whatsapp_on() && !$this->poll_ends_soon($poll->ends_at);
        if(!$this->still_here([$uid]) || (!$app && !$whatsapp && !$this->notification_push_allowed('poll')))return false;
        $push=count(self::$ews_push_queue);$wa=count(self::$ews_wa_queue);
        $switched=switch_to_locale(get_user_locale($uid));
        try{ $id=$this->notify($uid,'poll',__('New poll','workforce-one'),(string)$poll->question,['entity_id'=>(int)$poll->id,'url'=>add_query_arg('ews_view','polls',$this->app_home_url()),'whatsapp'=>$whatsapp]); }
        finally{ if($switched)restore_previous_locale(); }
        $mine=array_splice(self::$ews_push_queue,$push);   // sent by poll_push(), which knows whether a device took it
        if(!$id && $app){array_splice(self::$ews_wa_queue,$wa);return null;}
        return $mine?(string)$mine[0]['url']:'';
    }

    /** @param array<int,string> $urls @return array<int,bool> */
    private function poll_push($poll,array $urls){
        $batch=[];
        foreach($urls as $uid=>$url){
            $switched=switch_to_locale(get_user_locale($uid));
            $batch[]=['user_id'=>(int)$uid,'title'=>__('New poll','workforce-one'),'message'=>(string)$poll->question,'category'=>'poll','entity_id'=>(int)$poll->id,'url'=>$url];
            if($switched)restore_previous_locale();
        }
        return $this->push_report($batch);
    }

    /** Every five minutes, and when a poll that was asked to be announced opens: whoever is due hears of it, in batches. One run at a time. */
    public function polls_tick(){
        if(!$this->polls_ready())return;
        $failed=false;
        $this->ews_with_lock('poll_notify',function()use(&$failed){
            $n=$this->poll_notices();$until=time()+25;
            $failed=!$n->fill();
            for($bad=0;$bad<5 && time()<$until;){   // a poll that cannot be saved does not keep the others waiting
                $told=$n->tell();$pushed=$n->push();
                if($told===null || $pushed===null){$failed=true;$bad++;}
                elseif(!$told && !$pushed)break;
            }
        },null,0);
        $this->polls_next($failed);
    }

    /** The next run, when somebody is due or a poll opens; after a database error a minute later. */
    private function polls_next($failed=false){
        $store=$this->services()->pollStore();
        $at=array_filter([$store->nextDue(),$store->nextStart($this->polls_now())]);
        if(!$at)return;
        $when=max(time()+($failed?60:0),(int)get_gmt_from_date(min($at),'U'));
        $there=wp_next_scheduled('ews_polls_notify');
        if($there!==false && $there<=$when)return;
        if($there!==false)wp_clear_scheduled_hook('ews_polls_notify');
        wp_schedule_single_event($when,'ews_polls_notify');
        if($when<=time() && !wp_doing_cron() && !(defined('DISABLE_WP_CRON') && DISABLE_WP_CRON) && function_exists('spawn_cron'))spawn_cron();
    }

    /** After a save: a poll that is open now tells its first people in this request (a site whose WP-Cron does not run tells them too), the rest hear in the background. @return array{notified?:int,waiting?:int} */
    private function poll_announce($id){
        $seen=0;
        $this->ews_with_lock('poll_notify',function()use($id,&$seen){
            $n=$this->poll_notices();
            $n->fill();$seen=(int)$n->tell((int)$id);
        },null,0);
        $this->polls_next();
        if(!$seen)return [];
        $t=$this->services()->pollQuery()->told([(int)$id])[(int)$id]??[];
        return array_filter(['notified'=>($t['sent']??0)+($t['push']??0)+($t['pushing']??0),'waiting'=>$t['wait']??0]);
    }

    /** Nobody gets a WhatsApp line any more about a poll that was closed, hidden or archived. */
    private function poll_whatsapp_drop($id){
        if($this->option('ews_whatsapp_tables'))$this->whatsapp_requeue($this->notification_ids_about('poll',$id),'drop','poll_over');
    }

    /** What an employee sees of some polls (templates/app/poll-card.php), all of them read together. @param object[] $polls @return array<int,array<string,mixed>> */
    private function poll_cards(array $polls,$emp,$compact=false){
        $ids=array_map(static function($p){return (int)$p->id;},$polls);
        $read=$this->services()->pollQuery();
        $choices=$read->choices($ids);$mine=$read->mine($ids,(int)$emp->id);$tallies=$read->tallies($ids);
        $out=[];
        foreach($polls as $p)$out[(int)$p->id]=$this->poll_card($p,$emp,$choices[(int)$p->id],$mine[(int)$p->id]??0,$tallies[(int)$p->id],$compact);
        return $out;
    }

    /** @param list<object> $choices @param array<int,int> $votes choice => votes @return array<string,mixed> */
    private function poll_card($poll,$emp,array $choices,$mine,array $votes,$compact){
        $state=PollRules::of($poll,$this->polls_now());
        $in=PollRules::inAudience($poll->audience_department_id?(int)$poll->audience_department_id:null,(int)$emp->department_id);
        $can_vote=PollRules::voteError($state,$in,$mine>0,(bool)(int)$poll->allow_change)==='';
        $show=PollRules::resultsVisible((string)$poll->results_visibility,$state,$mine>0);
        $held=$show?PollRules::held($poll,$state,array_sum($votes)):'';
        $note='';
        if($held==='few'){
            $least=(int)$poll->min_votes;
            /* translators: %d: number of people */
            $note=$state==='open'?sprintf(_n('Results will be shown once at least %d person has voted.','Results will be shown once at least %d people have voted.',$least,'workforce-one'),$least):__('Too few people voted, so the results are not shown.','workforce-one');
        }elseif((!$show&&$mine)||$held==='open'){
            /* translators: %s: when the poll closes */
            $note=$poll->results_visibility==='admins'?__('Thanks! The results are shared with the admins only.','workforce-one'):($poll->ends_at?sprintf(__('Results will be shown when the poll closes (%s).','workforce-one'),date_i18n('d M, H:i',strtotime($poll->ends_at))):__('Results will be shown when the poll closes.','workforce-one'));
        }
        return [
            'id'=>(int)$poll->id,'question'=>(string)$poll->question,'description'=>(string)$poll->description,'state'=>$state,'choices'=>$choices,
            'mine'=>$mine,'can_vote'=>$can_vote,'changing'=>$can_vote&&$mine>0,'results'=>$show&&$held===''?$this->poll_results($choices,$votes):null,'note'=>$note,
            'closes'=>$state==='open'?PollRules::closesLabel($poll->ends_at?:null,$this->polls_now()):'',
            'anonymous'=>(bool)(int)$poll->anonymous,'nonce'=>wp_create_nonce('ews_poll_vote_'.$poll->id),'compact'=>$compact,
        ];
    }

    /** @param list<object> $choices @param array<int,int> $votes @return array{rows:array<int,object>,total:int} choices with votes and percentage (adding up to 100) */
    private function poll_results(array $choices,array $votes){
        $n=[];foreach($choices as $c)$n[(int)$c->id]=$votes[(int)$c->id]??0;
        $pct=PollRules::percentages($n);$rows=[];
        foreach($choices as $c)$rows[]=(object)['id'=>(int)$c->id,'option_text'=>(string)$c->option_text,'votes'=>$n[(int)$c->id],'percentage'=>$pct[(int)$c->id]];
        return ['rows'=>$rows,'total'=>array_sum($n)];
    }

    /**
     * Polls the employee can see: open ones (unanswered first, newest first), then past ones
     * (closed or archived). Hidden and scheduled polls are not shown.
     * @return array{0:object[],1:object[],2:bool} [open, past, whether there may be more past ones]
     */
    private function employee_polls($emp){
        // Home, the menu and the Polls page all ask in one request: one query per employee per request
        // (a vote is its own request, so this never shows a stale answer).
        static $memo=[];
        $key=(int)$emp->id.'|'.(int)$emp->department_id;
        if(isset($memo[$key]))return $memo[$key];
        $rows=$this->services()->pollQuery()->forEmployee((int)$emp->id,(int)$emp->department_id,$this->polls_now(),$this->polls_ready());
        $open=[];$past=[];
        foreach($rows as $p)if((int)$p->open_now)$open[]=$p;else $past[]=$p;
        usort($open,function($a,$b){return [(int)$a->answered,-(int)$a->id]<=>[(int)$b->answered,-(int)$b->id];});
        return $memo[$key]=[$open,$past,count($rows)>=PollQuery::FIRST];
    }

    /** Whether the app's Polls page has anything for the current user. */
    private function polls_available(){
        $emp=$this->current_employee();
        if(!$emp)return false;
        [$open,$past]=$this->employee_polls($emp);
        return (bool)($open||$past);
    }

    /** Dashboard card: the newest poll the employee has not answered (else the newest open one). */
    private function employee_poll_markup(){
        $emp=$this->current_employee();
        if(!$emp)return '';
        [$open]=$this->employee_polls($emp);
        $open=array_values(array_filter($open,function($p){return !empty($p->show_homepage);}));
        if(!$open)return '';
        wp_enqueue_style('workforce-one-polls-page');
        return $this->render_template('app/poll-card',['poll'=>$this->poll_cards([$open[0]],$emp,true)[(int)$open[0]->id],'more'=>count($open)-1,'polls_url'=>$this->app_view_url('polls'),
            'flash'=>$this->poll_flash((int)$open[0]->id)]);
    }

    /** The thank-you or error after a vote, for the poll it is about. @return array{type:string,text:string}|null */
    private function poll_flash($poll_id){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view: the query values only choose what to show (filters, paging, notices); nothing is saved
        if(absint($_GET['poll_id']??($_GET['poll_voted']??0))!==(int)$poll_id)return null;
        if(isset($_GET['poll_voted']))return ['type'=>'success','text'=>__('Thanks for voting!','workforce-one')];
        $code=sanitize_key($_GET['poll_error']??'');
        // The messages an employee can get, translated (the rest stay as PollRules::ERRORS says).
        $text=['closed'=>__('This poll is closed.','workforce-one'),'not_for_you'=>__('This poll is not for your department.','workforce-one'),
            'choice'=>__('Please choose one of the poll\'s choices.','workforce-one'),'already'=>__('You have already voted in this poll.','workforce-one'),
            'save'=>__('Your vote was not saved. Please try again.','workforce-one'),'update'=>__('Your vote was not saved. Please try again.','workforce-one')];
        return isset(PollRules::ERRORS[$code])?['type'=>'error','text'=>$text[$code]??PollRules::ERRORS[$code]]:null;
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /** Employee app → Polls: open polls to answer and past polls with their results, the past ones in pages. */
    private function polls_content(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view: the query values only choose what to show (filters, paging, notices); nothing is saved
        $emp=$this->current_employee();
        if(!$emp)return $this->ews_empty_state('Employee profile required','Your account is not linked to an active employee.');
        [$open,$all,$more]=$this->employee_polls($emp);
        wp_enqueue_style('workforce-one-polls-page');
        $size=self::$polls_a_page;$page=max(1,min(100000,absint($_GET['polls_page']??1)));
        // All of them are read already unless there are very many; then this page of them is asked for.
        $past=$more && $this->polls_ready()?$this->services()->pollQuery()->past((int)$emp->id,(int)$emp->department_id,$this->polls_now(),$size+1,($page-1)*$size):array_slice($all,($page-1)*$size,$size+1);
        $older=count($past)>$size;$past=array_slice($past,0,$size);
        $cards=$this->poll_cards(array_merge($open,$past),$emp);
        $card=function($p)use($cards){return $this->render_template('app/poll-card',['poll'=>$cards[(int)$p->id],'more'=>0,'polls_url'=>'','flash'=>$this->poll_flash((int)$p->id)]);};
        // A refused vote for a poll that is not listed (switched off, not for this employee…) is told at the top.
        $about=absint($_GET['poll_id']??0);
        $error=$about&&!isset($cards[$about])?($this->poll_flash($about)['text']??''):'';
        $url=$this->app_view_url('polls');
        return $this->render_template('app/polls',['open'=>array_map($card,$open),'past'=>array_map($card,$past),'error'=>$error,
            'newer'=>$page>1?($page>2?add_query_arg('polls_page',$page-1,$url):$url):'','older'=>$older?add_query_arg('polls_page',$page+1,$url):'']);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    private function polls_admin_redirect($args){
        wp_safe_redirect(add_query_arg($args,admin_url('admin.php?page=ews31-polls')));exit;
    }

    /** The page is for who makes polls, and for who takes their files. */
    private function polls_can_open(){ return $this->can('ews_manage_polls')||$this->can('ews_export_polls'); }

    /** wp-admin → Employee Polls: create / edit a poll, and the list with results and participation. */
    public function admin_polls(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- read-only view: the query values only choose what to show (filters, paging, notices); nothing is saved
        if(!$this->polls_can_open()) wp_die('Access denied.');
        global $wpdb;
        $make=$this->can('ews_manage_polls');$now=$this->polls_now();$read=$this->services()->pollQuery();$size=self::$polls_a_page;
        $all_departments=(array)$wpdb->get_results("SELECT id,name,active FROM {$wpdb->prefix}ews_departments ORDER BY name ASC");
        $names=[];foreach($all_departments as $d)$names[(int)$d->id]=(int)$d->active?(string)$d->name:$d->name.' (archived)';
        $counts=$read->counts($now);
        $state=sanitize_key($_GET['poll_state']??'');if(!isset($counts[$state]))$state='';
        $total=$state!==''?$counts[$state]:array_sum($counts);$pages=max(1,(int)ceil($total/$size));$page=max(1,min($pages,absint($_GET['paged']??1)));
        $edit_id=$make?absint($_GET['poll_id']??0):0;$edit=$edit_id?$read->one($edit_id):null;
        $polls=$read->page($state,$now,$size,($page-1)*$size);
        $ids=array_map(static function($p){return (int)$p->id;},$polls);
        $asked=array_values(array_unique(array_merge($ids,$edit?[$edit_id]:[])));
        $choices=$read->choices($asked);$votes=$read->tallies($asked);$voted=$read->votedNow($ids);$audiences=$read->audiences();$told=$this->polls_ready()?$read->told($ids):[];
        $base=admin_url('admin.php?page=ews31-polls');
        $code=sanitize_key($_GET['poll_error']??'');
        $tabs=[''=>['label'=>'All','count'=>array_sum($counts),'url'=>$base]];
        foreach($counts as $s=>$n)$tabs[$s]=['label'=>PollRules::STATES[$s],'count'=>$n,'url'=>add_query_arg('poll_state',$s,$base)];
        $here=$state!==''?add_query_arg('poll_state',$state,$base):$base;
        $active=array_values(array_filter($all_departments,static function($d)use($edit){return (int)$d->active || ($edit && (int)$d->id===(int)$edit->audience_department_id);}));
        $this->print_template('admin/polls',[
            'polls'=>array_map(function($p)use($choices,$votes,$voted,$audiences,$told,$names,$make,$now){return $this->poll_admin_row($p,$choices[(int)$p->id],$votes[(int)$p->id],$voted[(int)$p->id],$audiences,$told[(int)$p->id]??[],$names,$make,$now);},$polls),
            'make'=>$make,'edit'=>$edit,'edit_state'=>$edit?PollRules::of($edit,$now):'','choices'=>$edit?array_map(static function($o){return (string)$o->option_text;},$choices[$edit_id]):['',''],'locked'=>$edit&&array_sum($votes[$edit_id])>0,
            'departments'=>$active,'visibility'=>PollRules::VISIBILITY,'states'=>PollRules::STATES,
            'tabs'=>$tabs,'state'=>$state,'page'=>$page,'pages'=>$pages,'total'=>$total,
            'prev'=>$page>1?add_query_arg('paged',$page-1,$here):'','next'=>$page<$pages?add_query_arg('paged',$page+1,$here):'',
            'notice'=>$this->polls_notice(),'error'=>PollRules::ERRORS[$code]??'',
        ]);
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /** What the page says after something was done. */
    private function polls_notice(){
        // phpcs:disable WordPress.Security.NonceVerification.Recommended -- which sentence to show; nothing is saved
        $n=absint($_GET['notified']??0);$w=absint($_GET['waiting']??0);
        $told=$n||$w?' '.$n.' employees were told it is open.'.($w?' '.$w.' more are told in the next minutes.':''):'';
        if(isset($_GET['poll_saved']))return 'Poll saved successfully.'.$told;
        if(isset($_GET['poll_deleted']))return absint($_GET['poll_deleted'])===2?'Poll archived. Employees never saw it, and do not see it now.':'Poll archived. Its votes are kept and employees see it under past polls.';
        $done=['publish'=>'Poll published.','publish_closed'=>'Employees see the poll again, as a closed one. Use Reopen to let people vote (after giving it a later end, if its end has passed).','hide'=>'Poll hidden from employees. Its votes are kept.','close'=>'Poll closed. Nobody can vote in it any more; its votes are kept.',
            'restore'=>'Poll restored as closed, with its votes. Reopen it to let people vote again.','reopen'=>'Poll reopened, with the votes it had.','homepage'=>'The Dashboard setting was saved.'];
        $what=sanitize_key($_GET['poll_status']??'');
        return isset($done[$what])?$done[$what].$told:'';
        // phpcs:enable WordPress.Security.NonceVerification.Recommended
    }

    /** One line of the list: what templates/admin/polls.php prints. */
    private function poll_admin_row($p,array $choices,array $votes,$voted_now,array $audiences,array $told,array $names,$make,$now){
        $total=(int)array_sum($votes);$state=(string)$p->state;$dep=(int)$p->audience_department_id;
        $audience=$audiences[$dep]??0;$share=PollRules::participation((int)$voted_now,$audience);
        $held=PollRules::held($p,$state,$total);
        $p->audience=$dep?($names[$dep]??'A department that is no longer there'):'Everyone';
        // Two numbers that are never mixed: the people it is for now, and votes of people it is no longer for (docs/tasks/polls-hardening.md §7).
        $over=in_array($state,['closed','archived'],true);
        $p->participation=(int)$voted_now.' of '.$audience.' voted'.($share!==null?' ('.$share.'%)':'').($over?' of the people it is for today':'');
        $p->others=max(0,$total-(int)$voted_now);
        $p->total=$total;
        $p->held=$held===''?'':($held==='open'?'Shown after the poll closes.':($over?'Not shown: fewer than '.(int)$p->min_votes.' votes.':'Shown from '.(int)$p->min_votes.' votes on.'));
        $p->results=$held===''?$this->poll_results($choices,$votes)['rows']:[];
        $lost=$total-array_sum(array_intersect_key($votes,array_flip(array_map(static function($c){return (int)$c->id;},$choices))));
        $p->lost=$held===''?$lost:0;   // versions before 3.31.238 could lose the choice of a vote
        $p->told=($told['sent']??0)+($told['push']??0)+($told['pushing']??0)+($told['unsure']??0);$p->waiting=($told['wait']??0)+($told['push']??0);$p->failed=$told['failed']??0;
        $p->to_tell=!empty($p->notify) && !$p->notified_at && in_array($state,['hidden','scheduled','open'],true);
        $link=static function($a,array $more=[])use($p){return wp_nonce_url(add_query_arg($more+['rev'=>(string)($p->rev??'')],admin_url('admin-post.php?action=ews_poll_'.$a.'&poll_id='.(int)$p->id)),'ews_poll_'.$a.'_'.$p->id,'ews_poll_nonce');};
        $p->links=[];
        if($make){
            foreach(PollRules::MOVES as $a=>$from)if(in_array($state,$from,true))$p->links[$a]=$link($a);
            if($state!=='archived')$p->links['homepage']=$link('homepage',['to'=>empty($p->show_homepage)?1:0]);
        }
        if($held==='' && $this->can('ews_export_polls'))$p->links['export']=$link('export');
        return $p;
    }

    public function poll_save(){
        $on=$this->services()->wholeSave()->connection();
        if(!$this->can('ews_manage_polls'))wp_die('Access denied.');
        check_admin_referer('ews_poll_save','ews_poll_nonce');
        $id=absint($_POST['poll_id']??0);
        $text=static function($k){return isset($_POST[$k])&&is_scalar($_POST[$k])?sanitize_text_field(wp_unslash($_POST[$k])):'';}; // phpcs:ignore WordPress.Security.NonceVerification.Missing -- inside poll_save(), after check_admin_referer()
        $options=null;
        if(isset($_POST['options'])&&is_array($_POST['options'])){$options=[];foreach(map_deep(wp_unslash($_POST['options']),'sanitize_text_field') as $v)if(is_string($v)&&$v!=='')$options[]=$v;}
        $visibility=sanitize_key($text('results_visibility'));$department=$text('audience_department_id');$anonymous=!empty($_POST['anonymous']);
        $r=$this->services()->polls()->save($id,[
            'question'=>isset($_POST['question'])?$text('question'):null,'description'=>isset($_POST['description'])&&is_scalar($_POST['description'])?sanitize_textarea_field(wp_unslash($_POST['description'])):null,'choices'=>$options,
            'starts_at'=>PollRules::date($text('starts_at')),'ends_at'=>PollRules::date($text('ends_at')),
            'department'=>!isset($_POST['audience_department_id'])?null:($department===''?0:(preg_match('/^\d{1,18}$/',$department)?(int)$department:-1)),
            'results_visibility'=>isset(PollRules::VISIBILITY[$visibility])?$visibility:'after_vote','allow_change'=>!empty($_POST['allow_change']),'show_homepage'=>!empty($_POST['show_homepage']),
            'anonymous'=>$anonymous,'admin_results'=>$text('admin_results')==='after_close'?'after_close':'always','min_votes'=>$anonymous?PollRules::minVotes($text('min_votes')):0,
            'notify'=>!empty($_POST['notify']),'publish'=>!empty($_POST['active']),
        ],isset($_POST['rev'])?$text('rev'):null,$on);
        if($r['error']!=='')$this->polls_admin_redirect(['poll_error'=>$this->save_answer($on,$r['error'])]+($id?['poll_id'=>$id]:[]));
        $told=$this->poll_announce($r['id']);
        if($id && $this->option('ews_whatsapp_tables')){   // an end that is near now: the WhatsApp lines still waiting would come after it
            $p=$this->services()->pollQuery()->one($id);
            if($p && $this->poll_ends_soon($p->ends_at))$this->poll_whatsapp_drop($id);
        }
        $this->polls_admin_redirect(['poll_saved'=>1]+$told);
    }

    /** One of the moves (PollRules::MOVES), from its link on the page. */
    private function poll_move($what){
        $on=$this->services()->wholeSave()->connection();
        if(!$this->can('ews_manage_polls'))wp_die('Access denied.');
        $id=absint($_GET['poll_id']??0);check_admin_referer('ews_poll_'.$what.'_'.$id,'ews_poll_nonce');
        $rev=isset($_GET['rev'])?sanitize_text_field(wp_unslash($_GET['rev'])):null;
        $error=$what==='homepage'?$this->services()->polls()->homepage($id,!empty($_GET['to']),$rev,$on):$this->services()->polls()->move($id,$what,$rev,$on);
        if($error!=='')$this->polls_admin_redirect(['poll_error'=>$this->save_answer($on,$error)]);
        if(in_array($what,['hide','close','archive'],true))$this->poll_whatsapp_drop($id);
        $p=$this->services()->pollQuery()->one($id);   // as it is now: what the page says of it
        $closed=$what==='publish' && $p && PollRules::of($p,$this->polls_now())==='closed';
        $this->polls_admin_redirect(($what==='archive'?['poll_deleted'=>$p && !empty($p->unseen)?2:1]:['poll_status'=>$closed?'publish_closed':$what])+(in_array($what,['publish','reopen'],true)?$this->poll_announce($id):[]));
    }

    public function poll_publish(){ $this->poll_move('publish'); }
    public function poll_hide(){ $this->poll_move('hide'); }
    public function poll_close(){ $this->poll_move('close'); }
    /** Archive: voting ends, votes are kept, and the poll's audience sees it under past polls. */
    public function poll_archive(){ $this->poll_move('archive'); }
    public function poll_restore(){ $this->poll_move('restore'); }
    public function poll_reopen(){ $this->poll_move('reopen'); }
    public function poll_homepage(){ $this->poll_move('homepage'); }

    /** A link of a page from before 3.31.238: it did not say where the poll was to go, so it does nothing any more. */
    public function poll_toggle(){
        if(!$this->can('ews_manage_polls'))wp_die('Access denied.');
        check_admin_referer('ews_poll_toggle_'.absint($_GET['poll_id']??0),'ews_poll_nonce');
        $this->polls_admin_redirect(['poll_error'=>'changed']);
    }

    /** CSV: votes per choice; for a named (not anonymous) poll also who voted for what. */
    public function poll_export(){
        $on=$this->services()->wholeSave()->connection();
        if(!$this->can('ews_export_polls'))wp_die('Access denied.');
        $id=absint($_GET['poll_id']??0);check_admin_referer('ews_poll_export_'.$id,'ews_poll_nonce');
        $file=$this->services()->polls()->file($id,$on);
        if($file['error']!=='')$this->polls_admin_redirect(['poll_error'=>$this->save_answer($on,$file['error'])]);
        // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- a stream (php://temp or php://output) for the download; WP_Filesystem works on whole files and has no streams
        $f=fopen('php://temp','w+');
        fputcsv($f,\WorkforceOne\Support\Csv::row([(string)$file['poll']->question]));
        fputcsv($f,['Choice','Votes','Percentage']);
        foreach($file['rows'] as [$choice,$votes,$share])fputcsv($f,\WorkforceOne\Support\Csv::row([$choice,$votes,$share.'%']));
        if($file['people']!==null){
            fputcsv($f,[]);fputcsv($f,['Employee','Employee ID','Choice','Voted at']);
            foreach($file['people'] as $v)fputcsv($f,\WorkforceOne\Support\Csv::row($v));
        }elseif(!(int)$file['poll']->anonymous){
            fputcsv($f,[]);fputcsv($f,['There are no names: this poll may have been anonymous when people voted.']);
        }
        rewind($f);$csv=stream_get_contents($f);
        nocache_headers();header('Content-Type:text/csv; charset=utf-8');header('Content-Disposition:attachment; filename=poll_'.$id.'.csv');\WorkforceOne\Support\Download::starting();echo "\xEF\xBB\xBF".$csv;exit; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- a CSV file download, not HTML
    }

    /** Back to the page the vote came from (Dashboard or Polls), with the outcome. */
    private function poll_vote_redirect($args){
        $ref=wp_get_referer();
        $path=$ref?(string)wp_parse_url($ref,PHP_URL_PATH):'';
        $target=($ref&&strpos($path,'/wp-admin/')===false&&basename($path)!=='admin-post.php')?remove_query_arg(['poll_voted','poll_error','poll_id'],$ref):add_query_arg('ews_view','polls',$this->app_home_url());
        wp_safe_redirect(add_query_arg($args,$target));exit;
    }

    public function poll_vote(){
        $on=$this->services()->wholeSave()->connection();
        if(!is_user_logged_in())wp_die('You must be logged in to vote.');
        $id=absint($_POST['poll_id']??0);
        check_admin_referer('ews_poll_vote_'.$id,'ews_poll_nonce');
        $error=$this->services()->polls()->vote($id,get_current_user_id(),absint($_POST['option_id']??0),$on);
        $this->poll_vote_redirect($error===''?['poll_voted'=>$id]:['poll_error'=>$this->save_answer($on,$error),'poll_id'=>$id]);
    }

    /**
     * For the Audit Log page (3.31.238): the rows that say who voted in an anonymous poll, or in one that may have been anonymous then, are not shown. New ones are
     * not written. @return array{0:string,1:list<mixed>} a condition and its arguments
     */
    private function poll_audit_hidden($a='a'){
        return $this->services()->pollQuery()->hiddenVotes($a,$this->polls_ready());
    }
}
