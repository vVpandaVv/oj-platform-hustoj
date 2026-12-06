<?php
declare(strict_types=1);
namespace EduGames\Typing;

final class Repository {
    public static function table(string $name): string {global $wpdb;return $wpdb->prefix.'edu_games_typing_'.$name;}
    public static function install(): bool {
        global $wpdb;$c=$wpdb->get_charset_collate();$evaluations=self::table('evaluations');$targets=self::table('targets');$runs=self::table('runs');$seeds=self::table('seeds');$batches=self::table('batches');
        require_once ABSPATH.'wp-admin/includes/upgrade.php';
        dbDelta("CREATE TABLE {$evaluations} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            owner_id bigint(20) unsigned NOT NULL,
            title varchar(191) NOT NULL,
            status varchar(16) NOT NULL DEFAULT 'draft',
            config_json longtext NOT NULL,
            audit_json longtext NOT NULL,
            created_at datetime NOT NULL,
            PRIMARY KEY  (id),
            KEY owner_status (owner_id,status)
        ) {$c};");
        dbDelta("CREATE TABLE {$targets} (
            evaluation_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            groups_json text NOT NULL,
            PRIMARY KEY  (evaluation_id,user_id),
            KEY learner (user_id,evaluation_id)
        ) {$c};");
        dbDelta("CREATE TABLE {$runs} (
            id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
            token varchar(64) NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            evaluation_id bigint(20) unsigned NOT NULL DEFAULT 0,
            attempt_no int(10) unsigned NOT NULL,
            challenge varchar(191) NOT NULL,
            version varchar(40) NOT NULL,
            status varchar(16) NOT NULL,
            revision int(10) unsigned NOT NULL DEFAULT 0,
            last_request varchar(64) NOT NULL DEFAULT '',
            state_json longtext NOT NULL,
            metrics_json text NOT NULL,
            deadline_at datetime NOT NULL,
            effective_cpm decimal(10,2) NOT NULL DEFAULT 0,
            input_accuracy decimal(5,2) NOT NULL DEFAULT 0,
            qualified tinyint(1) NOT NULL DEFAULT 0,
            started_at datetime NOT NULL,
            completed_at datetime NULL,
            participation_reservation varchar(64) NULL,
            PRIMARY KEY  (id),
            UNIQUE KEY token (token),
            UNIQUE KEY attempt (evaluation_id,user_id,attempt_no),
            KEY evaluation_results (evaluation_id,user_id,status),
            KEY ranked (evaluation_id,version,challenge,status,qualified,effective_cpm)
        ) {$c};");
        dbDelta("CREATE TABLE {$seeds} (
            run_id bigint(20) unsigned NOT NULL,
            samples_json longtext NOT NULL,
            PRIMARY KEY  (run_id)
        ) ENGINE=InnoDB {$c};");
        dbDelta("CREATE TABLE {$batches} (
            run_id bigint(20) unsigned NOT NULL,
            revision int(10) unsigned NOT NULL,
            request_id varbinary(64) NOT NULL,
            events_json longtext NOT NULL,
            event_count int(10) unsigned NOT NULL,
            received_at decimal(20,6) NOT NULL,
            finished tinyint(1) NOT NULL DEFAULT 0,
            PRIMARY KEY  (run_id,revision),
            UNIQUE KEY request_once (run_id,request_id)
        ) ENGINE=InnoDB {$c};");
        // D-016: teacher review per learner. D-017 adds the 특기사항 columns and the publish snapshot. Additive only; scoring tables are untouched.
        $reviews=self::table('reviews');
        dbDelta("CREATE TABLE {$reviews} (
            evaluation_id bigint(20) unsigned NOT NULL,
            user_id bigint(20) unsigned NOT NULL,
            score_json text NULL,
            score_approved tinyint(1) NOT NULL DEFAULT 0,
            score_approved_at datetime NULL,
            score_approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
            feedback text NULL,
            strengths text NULL,
            next_steps text NULL,
            overall text NULL,
            feedback_approved tinyint(1) NOT NULL DEFAULT 0,
            feedback_approved_at datetime NULL,
            feedback_approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
            published tinyint(1) NOT NULL DEFAULT 0,
            published_at datetime NULL,
            published_by bigint(20) unsigned NOT NULL DEFAULT 0,
            note_basis text NULL,
            note text NULL,
            note_approved tinyint(1) NOT NULL DEFAULT 0,
            note_approved_at datetime NULL,
            note_approved_by bigint(20) unsigned NOT NULL DEFAULT 0,
            note_recheck tinyint(1) NOT NULL DEFAULT 0,
            published_json text NULL,
            revision int(10) unsigned NOT NULL DEFAULT 0,
            updated_at datetime NULL,
            PRIMARY KEY  (evaluation_id,user_id)
        ) ENGINE=InnoDB {$c};");
        foreach(array($evaluations,$targets,$runs,$seeds,$batches,$reviews) as $t)if($wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s',$wpdb->esc_like($t)))!==$t)return false;
        return true;
    }
    public static function evaluation(int $id): ?array {global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('evaluations').' WHERE id=%d',$id),ARRAY_A)?:null;}
    /** Serialize settings changes with attempt creation; never used during typing updates. */
    public static function evaluation_transaction(int $id,callable $work): array|\WP_Error {
        global $wpdb;
        if(false===$wpdb->query('START TRANSACTION'))return Service::error('평가 저장을 시작하지 못했습니다.',500);
        try{
            if($id>0){
                $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('evaluations').' WHERE id=%d FOR UPDATE',$id),ARRAY_A);
                if($wpdb->last_error){$wpdb->query('ROLLBACK');return Service::error('평가 상태를 잠그지 못했습니다.',500);}
            }
            $result=$work();
            if(is_wp_error($result)){$wpdb->query('ROLLBACK');return $result;}
            if(false===$wpdb->query('COMMIT')){$wpdb->query('ROLLBACK');return Service::error('평가 저장을 확정하지 못했습니다.',500);}
            return $result;
        }catch(\Throwable $e){$wpdb->query('ROLLBACK');return Service::error('평가를 저장하지 못했습니다. 다시 조회해 주세요.',500);}
    }
    public static function run(string $token,int $user): ?array {global $wpdb;return $wpdb->get_row($wpdb->prepare('SELECT * FROM '.self::table('runs').' WHERE token=%s AND user_id=%d AND version IN (%s,%s,%s,%s)',$token,$user,Rules::VERSION,Rules::SPACE_VERSION,Rules::PREVIOUS_VERSION,Rules::LEGACY_VERSION),ARRAY_A)?:null;}
    public static function state(array $row): array {
        $s=json_decode($row['state_json'],true,512,JSON_THROW_ON_ERROR);
        if(Rules::incremental($s)){
            global $wpdb;$samples=$row['_typing_samples']??null;
            if($samples===null){
                $json=$wpdb->get_var($wpdb->prepare('SELECT samples_json FROM '.self::table('seeds').' WHERE run_id=%d',(int)$row['id']));
                if(!is_string($json))throw new \RuntimeException('Frozen typing samples are unavailable.');
                $samples=json_decode($json,true,512,JSON_THROW_ON_ERROR);
            }
            if(!is_array($samples)||!$samples)throw new \RuntimeException('Frozen typing samples are invalid.');
            $s['samples']=$samples;$s['journal']=array();
        }
        return $s;
    }
    public static function checkpoint(array $state): array {
        if(Rules::incremental($state))unset($state['samples'],$state['journal']);
        return $state;
    }
    public static function incremental_ready(): bool {
        global $wpdb;$tables=array(self::table('runs'),self::table('seeds'),self::table('batches'));
        $rows=$wpdb->get_results($wpdb->prepare('SHOW TABLE STATUS WHERE Name IN (%s,%s,%s)',...$tables),ARRAY_A);
        if(!is_array($rows)||count($rows)!==3)return false;
        foreach($rows as $row)if(!in_array($row['Name'],$tables,true)||strcasecmp($row['Engine']??'','InnoDB')!==0)return false;
        return true;
    }
    private static function rollback(string $error=''): bool {
        // ROLLBACK resets wpdb's error; retain the failure for the API status.
        global $wpdb;$wpdb->query('ROLLBACK');$wpdb->last_error=$error;return false;
    }
    public static function summary_columns(): string {return 'id,token,user_id,evaluation_id,attempt_no,challenge,version,status,revision,last_request,metrics_json,deadline_at,effective_cpm,input_accuracy,qualified,started_at,completed_at';}
    public static function save(array $row,array $state,string $request,bool $append=false,?float $receivedAt=null): bool {
        global $wpdb;
        if(!Rules::incremental($state))return self::save_checkpoint($row,$state,$request);
        if(false===$wpdb->query('START TRANSACTION'))return false;
        try{
            // The checkpoint CAS locks this run; both writes commit together.
            if(!self::save_checkpoint($row,$state,$request))return self::rollback($wpdb->last_error);
            if($append&&false===$wpdb->insert(self::table('batches'),array('run_id'=>(int)$row['id'],'revision'=>(int)$row['revision']+1,
                'request_id'=>$request,'events_json'=>wp_json_encode($state['journal']),'event_count'=>count($state['journal']),
                'received_at'=>sprintf('%.6F',$receivedAt??microtime(true)),'finished'=>$state['status']==='finished'?1:0)))return self::rollback($wpdb->last_error);
            if(false===$wpdb->query('COMMIT'))return self::rollback($wpdb->last_error);
            return true;
        }catch(\Throwable $error){return self::rollback($error->getMessage());}
    }
    private static function save_checkpoint(array $row,array $state,string $request): bool {
        global $wpdb;$metrics=Rules::metrics($state,microtime(true));$done=$state['status']==='finished';
        return 1===$wpdb->query($wpdb->prepare('UPDATE '.self::table('runs')." SET state_json=%s,metrics_json=%s,status=%s,revision=revision+1,last_request=%s,effective_cpm=%f,input_accuracy=%f,qualified=%d,completed_at=".($done?'%s':'NULL').' WHERE id=%d AND revision=%d',
            ...array_merge(array(wp_json_encode(self::checkpoint($state)),wp_json_encode($metrics),$state['status'],$request,$metrics['effectiveCpm'],$metrics['inputAccuracy'],$metrics['qualified']?1:0),$done?array(gmdate('Y-m-d H:i:s')):array(),array((int)$row['id'],(int)$row['revision']))));
    }
    public static function settle(array $row): array {
        if($row['status']!=='running')return $row;
        $s=self::state($row);
        if(microtime(true)>$s['deadline']+Rules::transport_grace($s)){
            $s['status']='finished';
            if(self::save($row,$s,$row['last_request'])){$m=Rules::metrics($s,microtime(true));$row['state_json']=wp_json_encode(self::checkpoint($s));if(Rules::incremental($s))$row['_typing_samples']=$s['samples'];$row['metrics_json']=wp_json_encode($m);$row['status']='finished';$row['revision']++;$row['completed_at']=gmdate('Y-m-d H:i:s');$row['effective_cpm']=$m['effectiveCpm'];$row['input_accuracy']=$m['inputAccuracy'];$row['qualified']=$m['qualified']?1:0;}
            else{$fresh=self::run($row['token'],(int)$row['user_id']);if($fresh)$row=$fresh;}
        }
        return $row;
    }
    public static function settle_summary(array $row): array {
        if($row['status']==='running'&&time()>strtotime($row['deadline_at'].' UTC')+3){$full=self::run($row['token'],(int)$row['user_id']);if($full){$row=self::settle($full);unset($row['state_json']);}}
        return $row;
    }
    public static function delete_solo(int $id): int|false {
        global $wpdb;if(false===$wpdb->query('START TRANSACTION'))return false;
        try{
            $run=$wpdb->get_row($wpdb->prepare('SELECT id FROM '.self::table('runs')." WHERE id=%d AND evaluation_id=0 AND status='finished' AND version IN (%s,%s,%s,%s) FOR UPDATE",$id,Rules::VERSION,Rules::SPACE_VERSION,Rules::PREVIOUS_VERSION,Rules::LEGACY_VERSION),ARRAY_A);
            if($wpdb->last_error){$wpdb->query('ROLLBACK');return false;}
            if(!$run){$wpdb->query('ROLLBACK');return 0;}
            foreach(array('batches','seeds') as $table)if(false===$wpdb->query($wpdb->prepare('DELETE FROM '.self::table($table).' WHERE run_id=%d',$id))){$wpdb->query('ROLLBACK');return false;}
            $deleted=$wpdb->query($wpdb->prepare('DELETE FROM '.self::table('runs').' WHERE id=%d',$id));
            if($deleted!==1||false===$wpdb->query('COMMIT')){$wpdb->query('ROLLBACK');return false;}
            return 1;
        }catch(\Throwable $error){$wpdb->query('ROLLBACK');return false;}
    }
}
