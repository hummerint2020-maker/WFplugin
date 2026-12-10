<?php
if (!defined('ABSPATH')) exit;

use WorkforceOne\Attendance\Data\OfflineStore;
use WorkforceOne\Attendance\Data\WordPressOfflineStore;
use WorkforceOne\Settings\OfflineMode;

/**
 * Offline mode of the installed app (3.31.183, docs/tasks/offline-mode.md, owner 2026-12-10): saved pages open offline, and a Sign In /
 * Out pressed offline is kept on the phone (signed by the phone's own key) and sent when back online. The server accepts it
 * automatically when every check passes; otherwise it goes to the manager as an attendance correction. One switch, off by default;
 * needs the Offline screen and Attendance Corrections on (owner Q1). While it is off nothing changes. No SQL here.
 */
trait EWS_Offline_Mode_Trait {

    /** @var OfflineStore|null */
    private $ews_offline_store=null;
    /** @var array{enabled:int,max_delay_hours:int,monthly_cap:int}|null */
    private $ews_offline_mode=null;

    private function offline_store(){
        if($this->ews_offline_store===null){global $wpdb;$this->ews_offline_store=new WordPressOfflineStore($wpdb);}
        return $this->ews_offline_store;
    }

    /** @return array{enabled:int,max_delay_hours:int,monthly_cap:int} */
    private function offline_mode_settings(){
        if($this->ews_offline_mode===null)$this->ews_offline_mode=OfflineMode::config($this->option('ews_offline_mode'));
        return $this->ews_offline_mode;
    }

    /** On: its switch, and what it needs still on (the Offline screen and Attendance Corrections). */
    private function offline_mode_enabled(){
        return !empty($this->offline_mode_settings()['enabled'])&&$this->offline_enabled()&&$this->corrections_enabled();
    }

    private function ensure_offline_mode_schema(){
        return $this->offline_store()->ensureSchema();
    }

    // ------------------------------------------------------------------ Feature Configuration

    /**
     * The block's values, checked before anything on the page is saved. Turning it on needs the Offline screen and Attendance
     * Corrections on (as this same form leaves them), and makes its tables. @return array<string,int>|null null: not posted
     */
    private function offline_mode_features_validate(array $post){
        if(!isset($post['offline_mode_present'])||!current_user_can('manage_options'))return null;
        $was=$this->offline_mode_settings();
        $v=OfflineMode::fromPost($post,$was);
        if(is_string($v))$this->features_redirect(['features_error'=>$v]);
        if($v['enabled']&&!$was['enabled']){
            $screen=isset($post['offline_present'])?!empty($post['offline_enabled']):$this->offline_enabled();
            $cx=isset($post['corrections_present'])?!empty($post['corrections_enabled']):$this->corrections_enabled();
            if(!$screen||!$cx)$this->features_redirect(['features_error'=>'offline_mode_needs']);
            if(!$this->ensure_offline_mode_schema())$this->features_redirect(['features_error'=>'offline_mode_table']);
        }
        return $v;
    }

    /** Saves what offline_mode_features_validate() returned, only when it changed: a save that leaves it off writes nothing. */
    private function offline_mode_features_save($v){
        if(!is_array($v))return;
        $was=$this->offline_mode_settings();
        if($v==$was)return;
        update_option('ews_offline_mode',$v,false);
        $this->ews_offline_mode=null;
        $this->audit('offline_mode_update','settings',0,OfflineMode::summary($v));
    }
}
