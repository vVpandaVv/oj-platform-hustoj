<?php
declare(strict_types=1);
namespace CodingPanda\ScienceWebzine;

use DomainException;

final class Schema
{
    public const VERSION='1';
    public const TABLES=['ojwz_issue_state','ojwz_issue_revision','ojwz_suggestion','webzine_feed_preferences','webzine_feed_health','webzine_feed_items','webzine_pulse_slots','webzine_working_drafts','webzine_month_jobs','webzine_job_inputs','webzine_job_receipts'];
    public static function install(Database $database):void
    {
        $wpdb=$database->handle();
        $definitions=[
            'ojwz_issue_state'=>'scope_id bigint unsigned NOT NULL, issue_key varchar(7) NOT NULL, token bigint NOT NULL, state_json longtext NOT NULL, PRIMARY KEY  (scope_id,issue_key)',
            'ojwz_issue_revision'=>'scope_id bigint unsigned NOT NULL, issue_key varchar(7) NOT NULL, rev bigint unsigned NOT NULL, digest char(64) NOT NULL, revision_json longtext NOT NULL, PRIMARY KEY  (scope_id,issue_key,rev)',
            'ojwz_suggestion'=>'receipt char(32) NOT NULL, scope_id bigint unsigned NOT NULL, actor_id bigint unsigned NOT NULL, issue_key char(7) NOT NULL, topic_key char(64) NOT NULL, topic varchar(140) NOT NULL, category varchar(80) NOT NULL, day_key char(10) NOT NULL, created_at bigint NOT NULL, withdrawn tinyint NOT NULL DEFAULT 0, PRIMARY KEY  (receipt), UNIQUE KEY owner_topic (scope_id,actor_id,issue_key,topic_key), KEY owner_day (scope_id,actor_id,day_key)',
            'webzine_feed_preferences'=>'school bigint unsigned NOT NULL, choices longtext NOT NULL, PRIMARY KEY  (school)',
            'webzine_feed_health'=>'school bigint unsigned NOT NULL, source varchar(48) NOT NULL, checked bigint NOT NULL, status varchar(24) NOT NULL, items int NOT NULL, PRIMARY KEY  (school,source)',
            'webzine_feed_items'=>'id bigint unsigned NOT NULL AUTO_INCREMENT, school bigint unsigned NOT NULL, issue varchar(7) NOT NULL, event char(64) NOT NULL, digest char(64) NOT NULL, observed bigint NOT NULL, payload longtext NOT NULL, PRIMARY KEY  (id), UNIQUE KEY snapshot (school,issue,event,digest), KEY latest_event (school,issue,event,id)',
            'webzine_pulse_slots'=>'school bigint unsigned NOT NULL, slot varchar(80) NOT NULL, state varchar(24) NOT NULL, reason varchar(80) NOT NULL, attempts int NOT NULL, touched bigint NOT NULL, PRIMARY KEY  (school,slot)',
            'webzine_working_drafts'=>'school bigint unsigned NOT NULL, issue varchar(7) NOT NULL, digest char(64) NOT NULL, state varchar(24) NOT NULL, created bigint NOT NULL, payload longtext NOT NULL, PRIMARY KEY  (school,issue,digest)',
            'webzine_month_jobs'=>'school bigint unsigned NOT NULL, issue varchar(7) NOT NULL, kind varchar(191) NOT NULL, ran_at bigint NOT NULL, PRIMARY KEY  (school,issue,kind)',
            'webzine_job_inputs'=>'issue varchar(7) NOT NULL, payload longtext NOT NULL, created bigint NOT NULL, PRIMARY KEY  (issue)',
            'webzine_job_receipts'=>'receipt char(64) NOT NULL, state varchar(16) NOT NULL, payload longtext NOT NULL, created bigint NOT NULL, PRIMARY KEY  (receipt)',
        ];
        foreach($definitions as $name=>$definition){
            $sql='CREATE TABLE IF NOT EXISTS `'.$database->table($name).'` ('.$definition.') ENGINE=InnoDB '.$wpdb->get_charset_collate();
            if($wpdb->query($sql)===false){$database->checkError();throw new DomainException('database_schema_failed');}
            $table=$database->table($name);
            $engine=$wpdb->get_var($wpdb->prepare('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=%s',$table));
            $database->checkError();
            if(strtolower((string)$engine)!=='innodb')throw new DomainException('database_requires_innodb');
        }
    }
}
