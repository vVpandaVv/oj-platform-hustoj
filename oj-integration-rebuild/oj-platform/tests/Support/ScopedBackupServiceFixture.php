<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\{ScopedBackupDatabase,ScopedBackupArchive,WordPressScopedBackups,ScopedJudgeBackupCatalog,ScopedRestoreStore};
use CodingPanda\OjPlatform\Modules\Migration\Application\BackupScopePolicy;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccount,CurrentAccountProvider,UserIdentity,SchoolScope,AccessStatus};
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Permission\Contract\{Authorization,PermissionContext};
use CodingPanda\OjPlatform\Modules\Settings\Contract\{SettingsManager,SettingsSnapshot};

/** Actual service/policy/catalogs/crypto; only WordPress and SQL driver are synthetic. */
final class ScopedBackupServiceFixture
{
    public SQLite3 $platformDb;
    public SQLite3 $judgeDb;
    public mysqli $platformConnection;
    public mysqli $judgeConnection;
    public array $columns=[],$judgeColumns=[],$postFields=[],$media=[],$queries=[],$snapshots=[],$restoreWrites=[];
    public object $accounts,$schools,$permissions;
    public BackupScopePolicy $policy;
    public WordPressScopedBackups $service;
    public ?Closure $afterPlatformSnapshot=null;
    public bool $addonGrant=true;
    public string $root,$install,$workRoot;

    public function __construct(public string $pluginRoot)
    {
        $this->root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'oj-scoped-service-test-'.bin2hex(random_bytes(12));
        mkdir($this->root,0700);mkdir($this->root.'/web',0700);mkdir($this->root.'/uploads',0700);
        $this->install=bin2hex(random_bytes(16));$this->workRoot=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ojp-scoped-backup-v2-'.$this->install;
        $this->platformDb=new SQLite3(':memory:');$this->judgeDb=new SQLite3(':memory:');
        $this->platformDb->enableExceptions(true);$this->judgeDb->enableExceptions(true);
        $this->platformDb->createFunction('JSON_UNQUOTE',static fn($v)=>$v===null?null:(string)$v,1);
        $this->platformDb->createFunction('JSON_TYPE',static function($v):string{$d=json_decode((string)$v);return is_object($d)?'OBJECT':(is_array($d)?'ARRAY':'NULL');},1);
        $this->platformDb->createFunction('JSON_CONTAINS_PATH',static function($json,$mode,$path):int{$v=json_decode($json);return is_object($v)&&preg_match('/^\$\."([^\"]+)"$/D',$path,$m)&&property_exists($v,$m[1])?1:0;},3);
        foreach(glob($pluginRoot.'/config/*-schema.php') as $file){foreach(require $file as $definition){
            if(str_starts_with($definition['name'],'judge0_'))continue;
            $this->declare($definition['name'],array_column($definition['columns'],'name'));
        }}
        $this->declare('wp_options',['option_id','option_name','option_value','autoload']);
        $this->declare('wp_users',['ID','user_login','display_name','user_email','user_pass']);
        $this->declare('wp_posts',['ID','post_author','post_parent','post_type','post_status','post_password','post_content','post_excerpt','post_title','post_mime_type']);
        $this->declare('wp_postmeta',['meta_id','post_id','meta_key','meta_value']);
        foreach([
            'assignments'=>'id teacher_id title rubric blueprint materials content_map status revision archived',
            'targets'=>'id assignment_id context_type context_id created_by',
            'sessions'=>'id assignment_id student_id target_id transcript teacher_grade note_record lease_token lease_until status participation_reservation_id',
            'events'=>'id session_id event_name', 'help'=>'id session_id request_key question reply lease_token lease_until',
            'figures'=>'id assignment_id data', 'library'=>'id owner_id payload',
        ]as$suffix=>$fields)$this->declare('wp_oj_essay_'.$suffix,explode(' ',$fields));
        $judgeSchema=require $this->judgeSchemaPath();$names=[];
        foreach($judgeSchema as$definition){$logical=substr($definition['name'],7);$physical='j_'.$logical;$names[$logical]=$physical;
            $fields=array_column($definition['columns'],'name');$this->judgeColumns[$physical]=$fields;
            $this->judgeDb->exec('CREATE TABLE `'.$physical.'` (`'.implode('` TEXT,`',$fields).'` TEXT)');}
        $this->seed();
        $this->accounts=new class implements CurrentAccountProvider{
            public bool $active=true,$password=false;
            public function current():CurrentAccount{return new CurrentAccount(new UserIdentity(10,'teacher','teacher@example.test','Teacher'),new UserProfile(10,null,null,$this->active?AccessStatus::Active:AccessStatus::Suspended,$this->password));}
        };
        $this->schools=new class implements SchoolScope{
            public bool $site=false;public array $admin=[];
            public function isSiteOperator(int$userId):bool{return$this->site;}
            public function schoolKeysOf(int$userId):array{return[1];}
            public function adminSchoolKeysOf(int$userId):array{return$this->admin;}
            public function belongsTo(int$userId,int$schoolKey):bool{return$schoolKey===1;}
            public function administers(int$userId,int$schoolKey):bool{return$this->site||in_array($schoolKey,$this->admin,true);}
            public function userManagementSchoolKeysOf(int$userId):?array{return$this->site?null:$this->admin;}
            public function shareSchool(int$userId,int$otherUserId):bool{return true;}
            public function homeSchoolKey(int$userId):int{return 1;}
            public function keyOf(?int$storedSchoolId):int{return$storedSchoolId??0;}
            public function storedIdOf(int$schoolKey):?int{return$schoolKey?:null;}
            public function placeNewAccount(int$userId,int$schoolKey,bool$asTeacher,int$actorUserId):void{throw new LogicException('Backup must not change accounts.');}
        };
        $this->permissions=new class implements Authorization{
            public bool $console=true,$migration=false;
            public function can(int$userId,string$capability,?PermissionContext$context=null):bool{return$capability==='oj_access_console'?$this->console:($capability==='oj_manage_migration'&&$this->migration);}
            public function canAny(int$userId,array$capabilities):bool{foreach($capabilities as$cap)if($this->can($userId,$cap))return true;return false;}
            public function isSuperAdmin(int$userId):bool{return false;}
        };
        $this->policy=new BackupScopePolicy($this->accounts,$this->schools,$this->permissions);
        $settings=new class($this->install) implements SettingsManager{
            public function __construct(private string$install){}
            public function read(string$key,mixed$default=null):SettingsSnapshot{return new SettingsSnapshot(0,$key==='installation_id'?$this->install:$default);}
            public function save(string$key,mixed$value,int$expectedRevision):SettingsSnapshot{throw new LogicException('Backup must not save settings.');}
        };
        $this->platformConnection=new class extends mysqli{public function __construct(){}};
        $this->judgeConnection=new class extends mysqli{public function __construct(){}};
        $GLOBALS['wpdb']=(object)['dbh'=>$this->platformConnection,'prefix'=>'wp_','users'=>'wp_users','options'=>'wp_options'];
        $this->service=new WordPressScopedBackups($this->policy,$settings,
            fn():array=>require $pluginRoot.'/config/backup-addons.php',fn(int$actor,string$addon):bool=>$this->addonGrant,
            static fn(int$actor,string$type,int$id):bool=>in_array($id,[1,2],true),
            fn(int$actor):array=>['db'=>$this->judgeConnection,'names'=>$names,'actorLogin'=>'teacher'],
            fn(mysqli$connection):ScopedBackupDatabase=>$this->driver($connection),
            fn(mysqli$connection):ScopedRestoreStore=>$this->restoreStore($connection));
    }
    private function judgeSchemaPath():string
    {
        foreach([$this->pluginRoot.'/config/judge0-schema.php',dirname($this->pluginRoot,2).'/oj-platform-judge0/config/judge0-schema.php']as$file)if(is_file($file))return$file;
        throw new RuntimeException('Judge source schema fixture unavailable.');
    }
    public function driver(mysqli$connection):ScopedBackupDatabase
    {
        $judge=$connection===$this->judgeConnection;
        if(!$judge&&$connection!==$this->platformConnection)throw new LogicException('Unexpected DB connection.');
        $db=$judge?$this->judgeDb:$this->platformDb;$columns=$judge?$this->judgeColumns:$this->columns;$label=$judge?'judge':'platform';
        return new ScopedBackupDatabase($connection,function(string$sql,array$params)use($db,$columns,$label):iterable{
            $this->queries[]=[$label,$sql,$params];
            if(str_contains($sql,'information_schema.COLUMNS')){foreach($columns as$table=>$names)foreach($names as$name)yield['TABLE_NAME'=>$table,'COLUMN_NAME'=>$name];return;}
            if(str_contains($sql,'information_schema.TABLES')){if(isset($columns[$params[0]??'']))yield['ENGINE'=>'InnoDB'];return;}
            if(!preg_match('/^SELECT /i',$sql)||str_contains($sql,';'))throw new LogicException('Only real readonly SELECTs may be adapted.');
            $statement=$db->prepare($sql);foreach($params as$i=>$value)$statement->bindValue($i+1,$value,$value===null?SQLITE3_NULL:(is_int($value)?SQLITE3_INTEGER:SQLITE3_TEXT));
            $result=$statement->execute();try{while($row=$result->fetchArray(SQLITE3_ASSOC))yield$row;}finally{$result->finalize();}
        },function(Closure$operation,ScopedBackupDatabase$reader)use($db,$label):mixed{
            $db->exec('BEGIN');$this->snapshots[]=[$label,'begin'];
            try{$result=$operation($reader);}finally{$db->exec('ROLLBACK');$this->snapshots[]=[$label,'rollback'];}
            if($label==='platform'&&$this->afterPlatformSnapshot!==null)($this->afterPlatformSnapshot)();return$result;
        });
    }
    /** SQLite write adapter for the operator restore; primary keys follow the real schemas (id / ID / meta_id). */
    public function restoreStore(mysqli$connection):ScopedRestoreStore
    {
        if($connection!==$this->platformConnection)throw new LogicException('Restore writes only the platform DB.');
        $fixture=$this;
        return new class($fixture) implements ScopedRestoreStore{
            private bool$open=false;public array$writes=[];
            public function __construct(private ScopedBackupServiceFixture$fixture){}
            public function columns():array{return$this->fixture->columns;}
            public function primaryKey(string$table):array{$c=$this->fixture->columns[$table]??[];foreach(['ID','meta_id','option_id','id']as$k)if(in_array($k,$c,true))return[$k];return[];}
            public function transactional(string$table):bool{return true;}
            public function select(string$sql,array$params):array{
                if(!preg_match('/^SELECT /',$sql))throw new LogicException('select only');
                $s=$this->fixture->platformDb->prepare($sql);foreach(array_values($params)as$i=>$v)$s->bindValue($i+1,$v,$v===null?SQLITE3_NULL:SQLITE3_TEXT);
                $r=$s->execute();$out=[];while($row=$r->fetchArray(SQLITE3_ASSOC))$out[]=$row;$r->finalize();return$out;
            }
            public function execute(string$sql,array$params):int{
                if(!$this->open||!preg_match('/^(INSERT INTO|UPDATE) `/',$sql))throw new LogicException('Writes only inside the restore transaction.');
                $this->fixture->restoreWrites[]=$sql;
                $s=$this->fixture->platformDb->prepare($sql);foreach(array_values($params)as$i=>$v)$s->bindValue($i+1,$v===null?null:(string)$v,$v===null?SQLITE3_NULL:SQLITE3_TEXT);
                $s->execute()->finalize();return$this->fixture->platformDb->changes();
            }
            public function transaction(Closure$operation,bool$commit):mixed{
                $db=$this->fixture->platformDb;$db->exec('BEGIN');$this->open=true;$done=false;
                try{$result=$operation($this);if($commit){$db->exec('COMMIT');$done=true;}return$result;}
                finally{$this->open=false;if(!$done)$db->exec('ROLLBACK');}
            }
        };
    }
    public function declare(string$table,array$fields):void
    {$this->columns[$table]=$fields;$this->platformDb->exec('CREATE TABLE `'.$table.'` (`'.implode('` TEXT,`',$fields).'` TEXT)');}
    public function insert(string$table,array$row,bool$judge=false):void
    {$db=$judge?$this->judgeDb:$this->platformDb;$s=$db->prepare('INSERT INTO `'.$table.'` (`'.implode('`,`',array_keys($row)).'`) VALUES ('.implode(',',array_fill(0,count($row),'?')).')');foreach(array_values($row)as$i=>$v)$s->bindValue($i+1,$v,$v===null?SQLITE3_NULL:(is_int($v)?SQLITE3_INTEGER:SQLITE3_TEXT));$s->execute()->finalize();}
    private function seed():void
    {
        foreach([1,2]as$id)$this->insert('schools',['id'=>$id,'name'=>'School '.$id,'is_default'=>0]);
        foreach([1=>[10,1,101],2=>[20,1,102],3=>[30,2,103]]as$id=>[$owner,$school,$student]){
            $this->insert('classes',['id'=>$id,'owner_user_id'=>$owner,'school_id'=>$school,'enabled'=>1,'password_hash'=>'NEVER_EXPORT_CLASS_PASSWORD']);
            $this->insert('learning_groups',['id'=>$id,'owner_user_id'=>$owner,'school_id'=>$school,'enabled'=>1,'join_code_hash'=>'NEVER_EXPORT_GROUP_KEY']);
            $this->insert('class_enrollments',['id'=>$id,'class_id'=>$id,'user_id'=>$student,'status'=>'active']);
            $this->insert('group_memberships',['id'=>$id,'group_id'=>$id,'user_id'=>$student,'status'=>'active']);
            $this->insert('class_group_links',['id'=>$id,'class_id'=>$id,'group_id'=>$id]);
            $this->insert('class_assessment_results',['id'=>$id,'class_id'=>$id,'user_id'=>$student,'teacher_grade'=>json_encode(['score'=>20-$id]),'feedback'=>'{"approved":"Retained feedback"}']);
            $this->insert('group_assessment_manual',['id'=>$id,'group_id'=>$id,'created_by'=>$owner,'definition'=>'{"rubric":[10,5,0]}']);
            $this->insert('group_assessment_marks',['id'=>$id,'assessment_id'=>$id,'group_id'=>$id,'user_id'=>$student,'payload'=>'{"officialScore":10}']);
            $this->insert('group_assessment_reports',['id'=>$id,'group_id'=>$id,'user_id'=>$student,'payload'=>'{"body":"Retained report"}']);
            $this->insert('submission_contexts',['submission_id'=>$id*1000,'class_id'=>$id,'group_id'=>$id]);
            $this->insert('submission_ai_feedback',['submission_id'=>$id*1000,'content'=>'Retained submission feedback','metadata'=>'{}']);
            $this->insert('problem_ownerships',['problem_id'=>$id*100,'owner_user_id'=>$owner,'school_id'=>$school]);
            $this->insert('user_profiles',['user_id'=>$student,'affiliation'=>'Class '.$id,'birth_date'=>'NEVER_EXPORT_BIRTHDATE']);
            $this->insert('wp_users',['ID'=>$student,'user_login'=>'student'.$student,'display_name'=>'Student '.$student,'user_pass'=>'NEVER_EXPORT_USER_PASSWORD','user_email'=>'private@example.test']);
            $this->insert('j_problem',['problem_id'=>$id*100,'title'=>'Problem '.$id,'description'=>'Original problem body '.$id],true);
            $this->insert('j_solution',['solution_id'=>$id*1000,'problem_id'=>$id*100,'user_id'=>'student'.$student,'result'=>4,'ip'=>'NEVER_EXPORT_STUDENT_IP','judge0_plan'=>'NEVER_EXPORT_WORKER_PLAN'],true);
            $this->insert('j_source_code',['solution_id'=>$id*1000,'source'=>'print("END_TO_END_STUDENT_'.$student.'_SOURCE")'],true);
        }
        $this->insert('class_instructors',['id'=>1,'class_id'=>2,'user_id'=>10,'status'=>'active']);
        $this->insert('group_managers',['id'=>1,'group_id'=>2,'user_id'=>10]);
        $this->insert('wp_users',['ID'=>10,'user_login'=>'teacher','display_name'=>'Teacher','user_pass'=>'NEVER_EXPORT_TEACHER_PASSWORD']);
        $this->insert('user_profiles',['user_id'=>10,'affiliation'=>'School A']);
        $this->insert('j_solution',['solution_id'=>50,'problem_id'=>100,'user_id'=>'teacher','result'=>4],true);
        $this->insert('j_source_code',['solution_id'=>50,'source'=>'print("TEACHER_PERSONAL_SOURCE")'],true);
        foreach([1=>20,2=>10,3=>30]as$id=>$teacher)$this->insert('wp_oj_essay_assignments',['id'=>$id,'teacher_id'=>$teacher,'title'=>'Essay '.$id,'status'=>'deployed','rubric'=>'{"levels":[10,5,0]}','materials'=>'[]','blueprint'=>'{}','content_map'=>'{}','revision'=>1,'archived'=>0]);
        foreach([11=>[1,1,101],12=>[1,3,103],13=>[2,2,102],14=>[3,3,103]]as$target=>[$assignment,$class,$student]){
            $this->insert('wp_oj_essay_targets',['id'=>$target,'assignment_id'=>$assignment,'context_type'=>'class','context_id'=>'class:'.$class]);
            $this->insert('wp_oj_essay_sessions',['id'=>$target,'assignment_id'=>$assignment,'target_id'=>$target,'student_id'=>$student,
                'transcript'=>json_encode([['role'=>'student','text'=>'END_TO_END_ESSAY_STUDENT_'.$student]]),'teacher_grade'=>'{"total":25,"feedback":"Retained feedback"}',
                'note_record'=>'{"approved":"Retained student note"}','lease_token'=>'NEVER_EXPORT_ESSAY_LEASE','status'=>'submitted']);
            $context=['source'=>'oj-essay-interview','evaluation'=>'essay.target:'.$target,'assignment'=>'essay.design:'.$assignment,'student'=>$student];
            $key=hash('sha256',json_encode($context,JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION));
            $this->insert('assessment_workflow_records',['id'=>$target,'context_key'=>$key,'source_id'=>$context['source'],'evaluation_id'=>$context['evaluation'],
                'assignment_id'=>$context['assignment'],'student_id'=>$student,'state_json'=>'{"outputs":{"report":{"approved":{"body":"Retained individual report"}}}}']);
        }
        $this->insert('wp_oj_essay_figures',['id'=>1,'assignment_id'=>1,'data'=>base64_encode('EXACT_EMBEDDED_FIGURE')]);
        $this->insert('wp_options',['option_id'=>1,'option_name'=>'sensitive_ai_profile','option_value'=>'NEVER_EXPORT_API_KEY']);
        foreach([1=>10,2=>20,3=>30]as$id=>$author){
            $media=200+$id;$this->insert('wp_posts',['ID'=>$id,'post_author'=>$author,'post_parent'=>0,'post_type'=>'rcis_content_node','post_status'=>'private',
                'post_password'=>'','post_excerpt'=>'','post_content'=>'<img src="https://fixture.invalid/uploads/image'.$media.'.png">','post_title'=>'Book '.$id]);
            $this->insert('wp_posts',['ID'=>$media,'post_author'=>$author,'post_parent'=>$id,'post_type'=>'attachment','post_status'=>'inherit','post_password'=>'','post_content'=>'','post_excerpt'=>'','post_mime_type'=>'image/png']);
            $this->insert('content_shares',['id'=>$id,'owner'=>'addon:readcontents_library','item_type'=>'topic','item_id'=>$id,'school_key'=>$id===3?2:1,'creator_user_id'=>$author,'share_scope'=>'private']);
            foreach(['image'.$media.'.png','image'.$media.'-thumb.png']as$name)file_put_contents($this->root.'/uploads/'.$name,'EXACT_MEDIA_BYTES_'.$name);
            $this->media[$media]=['path'=>$this->root.'/uploads/image'.$media.'.png','metadata'=>['sizes'=>['thumbnail'=>['file'=>'image'.$media.'-thumb.png']]]];
        }
    }
    public function digest():string
    {$all=[];foreach([[$this->platformDb,$this->columns],[$this->judgeDb,$this->judgeColumns]]as[$db,$tables])foreach($tables as$table=>$fields){$r=$db->query('SELECT * FROM `'.$table.'` ORDER BY rowid');$rows=[];while($row=$r->fetchArray(SQLITE3_ASSOC))$rows[]=$row;$all[$table]=$rows;}return hash('sha256',json_encode($all,JSON_THROW_ON_ERROR));}
    public function engine():ScopedBackupArchive
    {return new ScopedBackupArchive($this->workRoot,hash_hkdf('sha256',wp_salt('auth'),32,'oj-scoped-backup-v2',implode(':',[$this->install,DB_NAME,'wp_',1])));}
    public function cleanup():void
    {
        foreach([$this->root,$this->workRoot]as$path){if(!is_dir($path))continue;$real=realpath($path);$parent=realpath(sys_get_temp_dir());
            if(!$real||!$parent||dirname($real)!==$parent||is_link($path)||!preg_match('/^(?:oj-scoped-service-test-[a-f0-9]{24}|ojp-scoped-backup-v2-[a-f0-9]{32})$/D',basename($real)))throw new RuntimeException('Unsafe fixture cleanup');
            $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
            foreach($items as$item){if($item->isLink()||$item->isFile())unlink($item->getPathname());elseif($item->isDir())rmdir($item->getPathname());else throw new RuntimeException('Unexpected fixture entry');}rmdir($real);
        }
    }
}
