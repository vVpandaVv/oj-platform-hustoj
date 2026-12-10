<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;

/** Explicit offline export import; this class never opens SQLite or executes source SQL. */
final class LegacyImport
{
    public const COLUMNS=[
        'ojwz_issue_state'=>['scope_id','issue_key','token','state_json'],
        'ojwz_issue_revision'=>['scope_id','issue_key','rev','digest','revision_json'],
        'ojwz_suggestion'=>['receipt','scope_id','actor_id','issue_key','topic_key','topic','category','day_key','created_at','withdrawn'],
        'webzine_feed_preferences'=>['school','choices'],
        'webzine_feed_health'=>['school','source','checked','status','items'],
        'webzine_feed_items'=>['id','school','issue','event','digest','observed','payload'],
        'webzine_pulse_slots'=>['school','slot','state','reason','attempts','touched'],
        'webzine_working_drafts'=>['school','issue','digest','state','created','payload'],
        'webzine_month_jobs'=>['school','issue','kind','ran_at'],
        'webzine_job_inputs'=>['issue','payload','created'],
        'webzine_job_receipts'=>['receipt','state','payload','created'],
    ];
    public static function run(string $file):array
    {
        $raw=WordPressStorage::readFile($file,67108864);$digest=hash('sha256',$raw);
        $data=json_decode($raw,true,64,JSON_THROW_ON_ERROR);
        if(!is_array($data)||($data['format']??null)!=='oj-webzine-sqlite-export'||($data['version']??null)!==1||!is_array($data['tables']??null))throw new DomainException('invalid_legacy_export');
        $tables=$data['tables'];$keys=array_keys($tables);$expected=array_keys(self::COLUMNS);sort($keys);sort($expected);
        if($keys!==$expected)throw new DomainException('invalid_legacy_export');
        $total=0;
        foreach(self::COLUMNS as $table=>$columns){
            $rows=$tables[$table];
            if(!is_array($rows)||!array_is_list($rows)||($total+=count($rows))>100000)throw new DomainException('invalid_legacy_export');
            foreach($rows as $row){
                if(!is_array($row)||count($row)!==count($columns)||array_diff(array_keys($row),$columns)!==[])throw new DomainException('invalid_legacy_export');
                foreach($columns as $column)if(!is_int($row[$column])&&(!is_string($row[$column])||strlen($row[$column])>2097152))throw new DomainException('invalid_legacy_export');
                if(isset($row['issue']))Issue::month($row['issue']);
                if(isset($row['issue_key']))Issue::month($row['issue_key']);
                if($table==='webzine_job_inputs'){
                    if(strlen($row['payload'])>32768||!is_array(json_decode($row['payload'],true,32,JSON_THROW_ON_ERROR)))throw new DomainException('invalid_legacy_export');
                }
                if($table==='webzine_job_receipts'&&(!preg_match('/^[a-f0-9]{64}$/D',$row['receipt'])||!in_array($row['state'],['started','ready'],true)))throw new DomainException('invalid_legacy_export');
            }
        }
        $db=Installer::database();
        $wpdb=$db->handle();
        $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$wpdb->options));$db->checkError();
        if(strtolower((string)$engine)!=='innodb')throw new DomainException('legacy_options_requires_innodb');
        return $db->migration(static fn():array=>WordPressStorage::locked(static function()use($db,$digest,$tables):array{
            if(\get_option(Installer::IMPORT_OPTION)===$digest)return ['status'=>'already_imported','sha256'=>$digest];
            foreach(self::COLUMNS as $table=>$columns){
                $q=$db->prepare('SELECT COUNT(*) FROM '.$table);$q->execute();
                if((int)$q->fetchColumn()!==0)throw new DomainException('legacy_target_not_empty');
            }
            // Publish the safe blocked state before any data becomes visible.
            \update_option(Installer::MIGRATION_OPTION,true,false);
            if(!Installer::migrationPending())throw new DomainException('legacy_marker_failed');
            $counts=[];$db->beginTransaction();
            try{
                foreach(self::COLUMNS as $table=>$columns){
                    $sql='INSERT INTO '.$table.' (`'.implode('`,`',$columns).'`) VALUES ('.implode(',',array_fill(0,count($columns),'?')).')';
                    $q=$db->prepare($sql);
                    foreach($tables[$table] as $row)$q->execute(array_map(static fn(string $column):mixed=>$row[$column],$columns));
                    $verify=$db->prepare('SELECT `'.implode('`,`',$columns).'` FROM '.$table);$verify->execute();$stored=$verify->fetchAll();
                    if(self::fingerprint($stored,$columns)!==self::fingerprint($tables[$table],$columns))throw new DomainException('legacy_verification_failed');
                    $counts[$table]=count($stored);
                }
                // Write markers in the same transaction without exposing uncommitted option cache values.
                $wpdb=$db->handle();
                foreach([Installer::IMPORT_OPTION=>$digest,Installer::BACKEND_OPTION=>'wordpress'] as $option=>$value){
                    $db->query($wpdb->prepare("INSERT INTO `{$wpdb->options}` (option_name,option_value,autoload) VALUES (%s,%s,'off') ON DUPLICATE KEY UPDATE option_value=VALUES(option_value),autoload='off'",$option,$value));
                    $db->checkError();
                }
                $db->query($wpdb->prepare("DELETE FROM `{$wpdb->options}` WHERE option_name=%s",Installer::MIGRATION_OPTION));$db->checkError();
                $db->commit();
            }catch(\Throwable $error){
                if($db->inTransaction())$db->rollBack();
                throw $error;
            }
            foreach([Installer::IMPORT_OPTION,Installer::BACKEND_OPTION,Installer::MIGRATION_OPTION,'notoptions','alloptions'] as $option)\wp_cache_delete($option,'options');
            return ['status'=>'imported','sha256'=>$digest,'counts'=>$counts];
        }));
    }
    private static function fingerprint(array $rows,array $columns):string
    {
        $serialized=[];
        foreach($rows as $row)$serialized[]=json_encode(array_map(static fn(string $column):string=>(string)$row[$column],$columns),JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
        sort($serialized,SORT_STRING);return hash('sha256',implode("\n",$serialized));
    }
}
