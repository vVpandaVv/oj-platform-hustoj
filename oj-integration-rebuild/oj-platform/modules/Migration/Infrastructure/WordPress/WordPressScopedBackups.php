<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Migration\Application\BackupScopePolicy;
use CodingPanda\OjPlatform\Modules\Migration\Contract\{ScopedBackups,ScopedBackupRestores};
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsManager;
use DomainException;
use Throwable;

/** Scope-specific, read-only snapshots, plus the site operator's same-installation restore of add-on rows. */
final class WordPressScopedBackups implements ScopedBackups,ScopedBackupRestores
{
    public function __construct(private BackupScopePolicy $policy,private SettingsManager $settings,
        private \Closure $addons,private \Closure $canExportAddon,private \Closure $canManageContext,private ?\Closure $judgeFactory=null,
        private ?\Closure $databaseFactory=null,private ?\Closure $restoreStoreFactory=null) {}

    private const RESTORE_MAX_BYTES=2147483648;

    public function choices(int $actor): array
    {
        $scopes=$this->policy->choices($actor);$plugins=['oj-platform'=>['label'=>'OJ Platform','ownAllowed'=>true]];
        global $wpdb;$active=function_exists('get_option')?(array)get_option('active_plugins',[]):[];
        $present=is_object($wpdb)&&($wpdb->dbh??null) instanceof \mysqli?$this->database($wpdb->dbh)->columns():[];
        foreach(($this->addons)() as $id=>$row){
            $tables=array_merge($row['absolute_tables']??[],array_map(static fn($name)=>$GLOBALS['wpdb']->prefix.$name,array_merge($row['tables']??[],array_keys($row['table_columns']??[]))));
            if(!in_array($row['entry'],$active,true)&&!array_intersect($tables,array_keys($present)))continue;
            $plugins[$id]=['label'=>$row['label'],'ownAllowed'=>($this->canExportAddon)($actor,$id)];
        }
        return ['scopes'=>$scopes,'plugins'=>$plugins];
    }

    public function download(int $actor,string $mode,?int $school,array $plugins,bool $encrypted=true): array
    {
        $scope=$this->policy->authorize($actor,$mode,$school);
        if(!array_is_list($plugins)||!$plugins||count($plugins)>18||count(array_unique($plugins))!==count($plugins))throw new DomainException('백업할 플러그인을 선택하세요.');
        $known=$this->choices($actor)['plugins'];
        foreach($plugins as $id){if(!is_string($id)||!isset($known[$id]))throw new DomainException('등록된 플러그인을 선택하세요.');if($mode==='own'&&$id!=='oj-platform'&&!($this->canExportAddon)($actor,$id))throw new DomainException('선택한 플러그인의 내 자료 백업 권한이 없습니다: '.$known[$id]['label']);}
        global $wpdb;
        $install=$this->settings->read('installation_id')->value();
        if(!is_string($install)||!preg_match('/^[a-f0-9]{32}$/D',$install)||!$wpdb->dbh instanceof \mysqli
            ||!function_exists('is_multisite')||is_multisite())throw new DomainException('설치가 완료된 단일 WordPress 사이트에서 백업하세요.');
        $db=$this->database($wpdb->dbh);$columns=$db->columns();
        $this->assertSingleSite($db,(string)$wpdb->prefix,$columns);
        if(in_array('oj-ml-playgrounds',$plugins,true)){
            if(!class_exists(\OJML\Playgrounds\Database\SchemaUpgrade::class))throw new DomainException('ML 저장소 소유권 검사를 위해 설치된 ML 플러그인을 활성화해 주세요.');
            \OJML\Playgrounds\Database\SchemaUpgrade::assertRuntimeOwnership();
        }
        $workRoot=$this->privateRoot($install);
        $engine=$this->engine($workRoot,$install);
        $judgeInfo=in_array('oj-platform',$plugins,true)&&$this->judgeFactory!==null?($this->judgeFactory)($actor):null;
        if(in_array('oj-platform',$plugins,true)&&$judgeInfo===null)throw new DomainException('문제·학생 코드 원문을 포함하려면 현재 채점 저장소 연결을 먼저 설정하세요.');
        $judgeDb=$judgeInfo!==null?$this->database($judgeInfo['db']):null;
        $judgeColumns=$judgeDb?->columns();$snapshotStarted=gmdate('c');
        $scratch=[];
        try {
            $produce=function()use($scope,$columns,$plugins,$db,$install,&$scratch,$workRoot,$judgeDb,$judgeColumns,$judgeInfo,$snapshotStarted):array{
                return $db->snapshot(function()use($scope,$columns,$plugins,$db,$install,&$scratch,$workRoot,$judgeDb,$judgeColumns,$judgeInfo,$snapshotStarted):array{
                $rootsResolver=new ScopedBackupRoots($db,$this->canManageContext,$this->addonNamespaces());$roots=$rootsResolver->resolve($scope,$columns);
                $plans=[];$allAddons=array_values(array_diff($plugins,['oj-platform','oj-ai-dashboard']));
                if($allAddons)$plans[]=ScopedAddonBackupCatalog::plan((string)$GLOBALS['wpdb']->prefix,array_diff_key($roots,['coreSharedItems'=>true]),$allAddons,$columns);
                if(in_array('oj-ai-dashboard',$plugins,true)){
                    AiDashboardBackupBinding::assertBound($GLOBALS['wpdb']->dbh,$install,$GLOBALS['wpdb']->prefix,false,
                        is_array($approval=$this->settings->read('backup_ownership',[])->value())?$approval:null);
                    $aiColumns=array_filter($columns,static fn($name)=>str_starts_with($name,'oj_ai_'),ARRAY_FILTER_USE_KEY);
                    $plans[]=AiDashboardBackupScope::plan($rootsResolver->ai($roots,$columns),$aiColumns);
                }
                if(in_array('oj-platform',$plugins,true)){
                    foreach($plans as &$sourcePlan){foreach($sourcePlan['guards']??[] as $guard)$this->guard($db,$guard);$sourcePlan['_guardsChecked']=true;}unset($sourcePlan);
                    $roots=ScopedBackupWorkflowRoots::resolve($roots,$plans,fn(string $sql,array $params):array=>$db->rows($sql,$params));
                    $coreKeys=['mode','global','actorId','classIds','groupIds','contestIds','ownedProblemIds','submissionIds','quizAttemptIds','mediaIds','schoolKeys','defaultSchoolId','workflowContextKeys','participationScopeKeys','workflowScopes',
                        'participationRestrictedScopes','participationActorPairs','participationContextRestrictedScopes','participationContextKeys'];
                    $coreRoots=array_intersect_key($roots,array_flip($coreKeys));$coreRoots['sharedItems']=$roots['coreSharedItems']??[];
                    $core=ScopedCoreBackupCatalog::plan($coreRoots,ScopedCoreBackupCatalog::schemaColumnsSubset($columns));
                    $users=$GLOBALS['wpdb']->users??($GLOBALS['wpdb']->prefix.'users');ScopedBackupDatabase::identifier($users);
                    $core['tables']['wordpress_identities']=['table'=>$users,'where'=>'ID IN ('.$core['identities']['sql'].')','params'=>$core['identities']['params'],
                        'projection'=>['ID','user_login','display_name'],'columns'=>['ID','user_login','display_name']];
                    $plans[]=$core;
                    if($judgeDb!==null){$judge=ScopedJudgeBackupCatalog::plan($roots,$judgeInfo['actorLogin'],$judgeInfo['names'],$judgeColumns);$judge['_reader']=$judgeDb;$judge['_columns']=$judgeColumns;$plans[]=$judge;}
                }
                $sources=[];$tableMetadata=[];$extras=[];$totalBytes=0;
                foreach($plans as $plan){
                    $reader=$plan['_reader']??$db;$planColumns=$plan['_columns']??$columns;
                    if(!($plan['_guardsChecked']??false))foreach($plan['guards']??[] as $guard)$this->guard($reader,$guard);
                    foreach($plan['tables'] as $part=>$table){
                        $name=$table['table'];$actual=$planColumns[$name]??null;
                        if(!$actual)throw new DomainException('선택한 플러그인의 데이터 표가 없습니다: '.$name);
                        $projection=$table['projection']??[];
                        if(!$projection||array_diff($projection,$actual))throw new DomainException('백업 스키마와 실제 열이 다릅니다: '.$name);
                        $this->assertTransactional($reader,$name);
                        $file=tempnam($workRoot,'data-');if($file===false)throw new DomainException('비공개 백업 임시 파일을 만들지 못했습니다.');chmod($file,0600);$scratch[]=$file;
                        $handle=fopen($file,'wb');if(!$handle)throw new DomainException('백업 임시 파일을 열지 못했습니다.');$count=0;
                        try{
                            foreach($reader->iterate('SELECT '.implode(',',array_map(ScopedBackupDatabase::identifier(...),$projection)).' FROM '.ScopedBackupDatabase::identifier($name).' WHERE '.$table['where'],$table['params']??[]) as $row){
                                if(($table['sanitizer']??'')==='core')$row=ScopedCoreBackupCatalog::sanitizeRow($table,$row);
                                elseif(str_starts_with($name,'oj_ai_'))$row=AiDashboardBackupScope::sanitizeRow($table,$row);
                                elseif(isset($table['jsonColumns']))$row=ScopedAddonBackupCatalog::sanitizeRow($table,$row);
                                else{$row=array_replace($row,$table['replacements']??[]);if(isset($table['suspendStates'],$row['state'])&&in_array($row['state'],$table['suspendStates'],true))$row['state']='failed';}
                                foreach($row as &$value){if(is_string($value)&&preg_match('//u',$value)!==1)$value=['binaryBase64'=>base64_encode($value)];}unset($value);
                                $line=json_encode($row,JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR)."\n";
                                $totalBytes+=strlen($line);if(strlen($line)>33554432||$totalBytes>2147483648)throw new DomainException('백업 크기가 처리 한도를 초과했습니다. 플러그인이나 학교 범위를 나누어 주세요.');
                                if(fwrite($handle,$line)!==strlen($line))throw new DomainException('백업 디스크의 남은 공간을 확인하세요.');++$count;
                            }
                        }finally{fclose($handle);}
                        $logical='data/'.hash('sha256',$part.':'.$name).'.jsonl';
                        $sources[]=['name'=>$logical,'kind'=>'data','path'=>$file,'root'=>$workRoot];
                        $tableMetadata[]=['table'=>$name,'part'=>$part,'file'=>$logical,'columns'=>$table['columns']??array_values(array_unique(array_merge($projection,array_keys($table['replacements']??[])))),'rows'=>$count];
                    }
                    $extras[]=$plan['metadata']??[];
                    foreach($plan['anchors']??[] as $anchor){$extras[]=['externalAnchor'=>$anchor,'rows'=>$reader->rows($anchor['sql'],$anchor['params']??[])];}
                    foreach($this->attachments($plan,$reader,$planColumns) as $source)$sources[]=$source;
                }
                return ['sources'=>$this->uniqueSources($sources),'metadata'=>['format'=>'oj-platform-scoped-data-v2','createdAt'=>gmdate('c'),
                    'snapshotStarted'=>$snapshotStarted,'snapshotFinished'=>gmdate('c'),'crossStoreAtomic'=>false,
                    'plugins'=>$plugins,'tables'=>$tableMetadata,'scopeDetails'=>$extras,'automaticRestore'=>false,'resumeJobs'=>false]];
                });
            };
            $snapshot=$judgeDb!==null?$judgeDb->snapshot(fn()=>$produce()):$produce();
            // Recheck authorization after the long snapshot, before any downloadable archive exists.
            $this->policy->authorize($actor,$mode,$school);
            if($mode==='own')foreach($plugins as $id){if($id!=='oj-platform'&&!($this->canExportAddon)($actor,$id))throw new DomainException('백업 중 자료 접근 권한이 바뀌었습니다. 다시 확인하세요.');}
            $context=$scope+['installation'=>$install,'sitePrefix'=>$wpdb->prefix,'blogId'=>get_current_blog_id()];
            $path=$engine->create($context,$snapshot['metadata']+['encrypted'=>$encrypted],$snapshot['sources'],$encrypted);
            error_log('[OJ Platform audit] '.json_encode(['event'=>'scoped_backup_download','actor'=>$actor,'mode'=>$mode,'school'=>$school,'plugins'=>$plugins,'encrypted'=>$encrypted],JSON_THROW_ON_ERROR));
            return ['path'=>$path,'bytes'=>filesize($path),'filename'=>'oj-backup-'.$mode.'-'.gmdate('Ymd-His').'Z'.($encrypted?'.ojbackup':'-plain.zip'),
                'cleanup'=>static fn()=>$engine->cleanup($path)];
        }finally{foreach($scratch as $file)if(is_file($file)&&!is_link($file))unlink($file);}
    }

    public function restoreAllowed(int $actor): bool
    {
        try{$this->policy->authorize($actor,'global',null);return true;}catch(DomainException){return false;}
    }

    public function restoreChunkBytes(): int
    {
        $limit=static function(string $key):int{
            $value=trim((string)ini_get($key));if($value===''||$value==='0'||$value==='-1')return PHP_INT_MAX;
            return (int)$value*match(strtolower(substr($value,-1))){'g'=>1073741824,'m'=>1048576,'k'=>1024,default=>1};
        };
        return max(262144,min($limit('upload_max_filesize'),$limit('post_max_size')-65536,8388608));
    }

    public function receiveRestoreUpload(int $actor,string $uploadId,int $offset,int $total,string $piecePath): array
    {
        [,$root]=$this->restoreRoot($actor);
        if($total<22||$total>self::RESTORE_MAX_BYTES)throw new DomainException('복구할 수 있는 백업 파일은 2 GiB까지입니다.');
        clearstatcache(true,$piecePath);$size=@filesize($piecePath);
        if(!is_int($size)||$size<1||$offset<0||$size>$total-$offset)throw new DomainException('업로드한 조각의 크기를 확인하세요.');
        if($uploadId===''){
            if($offset!==0)throw new DomainException('업로드를 처음부터 다시 시작하세요.');
            $uploadId=bin2hex(random_bytes(16));
            $this->writeRestoreMeta($root,$uploadId,['actor'=>$actor,'total'=>$total,'created'=>time(),'sha256'=>null],true);
        }
        $meta=$this->restoreMeta($root,$uploadId,$actor);
        if($meta['total']!==$total||$meta['sha256']!==null)throw new DomainException('업로드 정보가 맞지 않습니다. 처음부터 다시 올려 주세요.');
        $part=$this->restorePath($root,$uploadId,'part');
        $lock=fopen($this->restorePath($root,$uploadId,'json'),'rb');
        if(!$lock||!flock($lock,LOCK_EX)){if($lock)fclose($lock);throw new DomainException('업로드 잠금을 얻지 못했습니다.');}
        try{
            clearstatcache(true,$part);$current=is_file($part)?(int)filesize($part):0;
            if($offset!==$current)throw new DomainException('업로드 순서가 어긋났습니다. 처음부터 다시 올려 주세요.');
            $in=fopen($piecePath,'rb');$out=fopen($part,'ab');
            try{
                if(!$in||!$out)throw new DomainException('업로드 조각을 저장하지 못했습니다.');
                if(stream_copy_to_stream($in,$out)!==$size||!fflush($out))throw new DomainException('업로드 조각을 저장하지 못했습니다. 서버 디스크 공간을 확인하세요.');
            }finally{if($in)fclose($in);if($out)fclose($out);}
            @chmod($part,0600);$received=$offset+$size;
            if($received===$total){
                $file=$this->restorePath($root,$uploadId,'ojbackup');
                if(!rename($part,$file))throw new DomainException('업로드한 백업 파일을 보관하지 못했습니다.');
            }
        }finally{flock($lock,LOCK_UN);fclose($lock);}
        // Written after the lock is released: a second lock on the same file would block on Windows.
        if($received===$total)$this->writeRestoreMeta($root,$uploadId,['sha256'=>hash_file('sha256',$this->restorePath($root,$uploadId,'ojbackup'))]+$meta,false);
        return ['uploadId'=>$uploadId,'received'=>$received,'total'=>$total,'complete'=>$received===$total];
    }

    public function previewRestore(int $actor,string $uploadId): array
    {
        [$install,$root]=$this->restoreRoot($actor);$meta=$this->restoreMeta($root,$uploadId,$actor,true);
        $summary=$this->runRestore($install,$root,$uploadId,false,null);$expires=time()+1800;
        return ['uploadId'=>$uploadId,'expires'=>$expires,'summary'=>$summary,
            'token'=>$expires.'.'.$this->restoreMac($install,$uploadId,$meta['sha256'],$actor,$expires,$summary['digest'])];
    }

    public function applyRestore(int $actor,string $uploadId,string $token): array
    {
        [$install,$root]=$this->restoreRoot($actor);$meta=$this->restoreMeta($root,$uploadId,$actor,true);
        if(!preg_match('/^([0-9]{1,12})\.([a-f0-9]{64})$/D',$token,$m)||(int)$m[1]<time())throw new DomainException('복구 미리보기가 만료되었습니다. 다시 미리보기 하세요.');
        $summary=$this->runRestore($install,$root,$uploadId,true,function(array $result)use($install,$uploadId,$meta,$actor,$m):void{
            if(!hash_equals($this->restoreMac($install,$uploadId,$meta['sha256'],$actor,(int)$m[1],$result['digest']),$m[2]))
                throw new DomainException('미리보기 이후 현재 자료가 바뀌었습니다. 아무것도 바꾸지 않았으니 다시 미리보기 하세요.');
        });
        error_log('[OJ Platform audit] '.json_encode(['event'=>'scoped_backup_restore','actor'=>$actor,'totals'=>$summary['totals'],'backupCreatedAt'=>$summary['backup']['createdAt']],JSON_THROW_ON_ERROR));
        $this->discardRestore($actor,$uploadId);
        return ['summary'=>$summary];
    }

    public function discardRestore(int $actor,string $uploadId): void
    {
        [,$root]=$this->restoreRoot($actor);$this->restoreMeta($root,$uploadId,$actor);
        foreach(['part','ojbackup','json'] as $kind){$path=$this->restorePath($root,$uploadId,$kind);if(is_file($path)&&!is_link($path))@unlink($path);}
    }

    private function runRestore(string $install,string $root,string $uploadId,bool $commit,?\Closure $confirm): array
    {
        global $wpdb;
        if(!$wpdb->dbh instanceof \mysqli||!function_exists('is_multisite')||is_multisite())throw new DomainException('설치가 완료된 단일 WordPress 사이트에서 복구하세요.');
        $prefix=(string)$wpdb->prefix;$reader=$this->database($wpdb->dbh);$this->assertSingleSite($reader,$prefix,$reader->columns());
        $engine=$this->engine($root,$install);$blog=get_current_blog_id();
        $opened=$engine->open($this->restorePath($root,$uploadId,'ojbackup'),static fn(array $context):bool=>($context['installation']??null)===$install
            &&($context['sitePrefix']??null)===$prefix&&($context['blogId']??null)===$blog);
        try{
            if(in_array('oj-ml-playgrounds',(array)($opened['metadata']['plugins']??[]),true)){
                if(!class_exists(\OJML\Playgrounds\Database\SchemaUpgrade::class))throw new DomainException('ML 자료를 복구하려면 설치된 ML 플러그인을 활성화해 주세요.');
                \OJML\Playgrounds\Database\SchemaUpgrade::assertRuntimeOwnership();
            }
            if(function_exists('set_time_limit'))@set_time_limit(0);
            $addons=array_values(array_diff(array_keys(($this->addons)()),['oj-platform','oj-ai-dashboard']));
            $summary=(new ScopedBackupRestorer($this->restoreStore($wpdb->dbh),$prefix,$addons))->run($opened,$commit,$confirm);
            $summary['backup']=['createdAt'=>(string)($opened['metadata']['createdAt']??''),'mode'=>(string)($opened['context']['mode']??''),
                'plugins'=>array_values(array_filter((array)($opened['metadata']['plugins']??[]),'is_string'))];
        }finally{$engine->cleanup($opened['workDirectory']);}
        if($commit&&function_exists('wp_cache_flush'))wp_cache_flush();
        return $summary;
    }

    /** @return array{0:string,1:string} installation id and private work root. */
    private function restoreRoot(int $actor): array
    {
        if(!$this->restoreAllowed($actor))throw new DomainException('자료 백업 복구는 사이트 운영자만 할 수 있습니다.');
        $install=$this->settings->read('installation_id')->value();
        if(!is_string($install)||!preg_match('/^[a-f0-9]{32}$/D',$install))throw new DomainException('설치가 완료된 사이트에서 복구하세요.');
        $root=$this->privateRoot($install);
        foreach(glob($root.DIRECTORY_SEPARATOR.'restore-*')?:[] as $file){
            if(!is_link($file)&&is_file($file)&&preg_match('/^restore-[a-f0-9]{32}\.(?:part|ojbackup|json)$/D',basename($file))&&filemtime($file)<time()-86400)@unlink($file);
        }
        return [$install,$root];
    }
    private function restorePath(string $root,string $uploadId,string $kind): string
    {
        if(!preg_match('/^[a-f0-9]{32}$/D',$uploadId))throw new DomainException('업로드한 백업 파일을 다시 선택하세요.');
        return $root.DIRECTORY_SEPARATOR.'restore-'.$uploadId.'.'.$kind;
    }
    private function restoreMeta(string $root,string $uploadId,int $actor,bool $complete=false): array
    {
        $path=$this->restorePath($root,$uploadId,'json');
        $meta=is_file($path)&&!is_link($path)?json_decode((string)file_get_contents($path),true):null;
        if(!is_array($meta)||($meta['actor']??null)!==$actor||!is_int($meta['total']??null))throw new DomainException('업로드한 백업 파일이 만료되었거나 다른 계정의 파일입니다. 다시 올려 주세요.');
        if($complete&&(!is_string($meta['sha256']??null)||!is_file($file=$this->restorePath($root,$uploadId,'ojbackup'))||filesize($file)!==$meta['total']))
            throw new DomainException('백업 파일 업로드가 끝나지 않았습니다. 다시 올려 주세요.');
        return $meta;
    }
    private function writeRestoreMeta(string $root,string $uploadId,array $meta,bool $create): void
    {
        $path=$this->restorePath($root,$uploadId,'json');$json=json_encode($meta,JSON_THROW_ON_ERROR);
        if($create){$h=@fopen($path,'xb');if(!$h||fwrite($h,$json)!==strlen($json)){if($h)fclose($h);throw new DomainException('업로드 정보를 저장하지 못했습니다.');}fclose($h);@chmod($path,0600);return;}
        if(file_put_contents($path,$json)!==strlen($json))throw new DomainException('업로드 정보를 저장하지 못했습니다.');
    }
    private function restoreMac(string $install,string $uploadId,string $sha,int $actor,int $expires,string $digest): string
    {
        global $wpdb;
        return hash_hmac('sha256',implode('|',[$uploadId,$sha,$actor,$expires,$digest]),hash_hkdf('sha256',wp_salt('auth'),32,'oj-scoped-restore-v1',implode(':',[$install,DB_NAME,$wpdb->prefix])));
    }
    private function engine(string $root,string $install): ScopedBackupArchive
    {
        global $wpdb;
        return new ScopedBackupArchive($root,hash_hkdf('sha256',wp_salt('auth'),32,'oj-scoped-backup-v2',implode(':',[$install,DB_NAME,$wpdb->prefix,get_current_blog_id()])));
    }
    private function restoreStore(\mysqli $connection): ScopedRestoreStore
    {
        $store=$this->restoreStoreFactory!==null?($this->restoreStoreFactory)($connection):new ScopedRestoreMysqlStore($connection);
        if(!$store instanceof ScopedRestoreStore)throw new \LogicException('복구 저장소 연결이 올바르지 않습니다.');return $store;
    }

    /** @return array<string,string> namespace => add-on id. The ledger wins; a registered id spelled with underscores is the fallback. */
    private function addonNamespaces(): array
    {
        $out=[];
        foreach(array_keys(($this->addons)()) as $id){if(is_string($id))$out[str_replace('-','_',$id)]=$id;}
        $ledger=function_exists('get_option')?get_option('oj_platform_addon_namespace_ledger',[]):[];
        if(is_array($ledger))foreach($ledger as $namespace=>$id){if(is_string($namespace)&&is_string($id)&&in_array($id,$out,true))$out[$namespace]=$id;}
        return $out;
    }

    private function assertSingleSite(ScopedBackupDatabase $db,string $prefix,array $columns):void
    {
        if(!preg_match('/^[A-Za-z0-9_]*$/D',$prefix)||!isset($columns[$prefix.'options']))throw new DomainException('현재 WordPress 사이트 연결을 확인하세요.');
        foreach(array_keys($columns) as $table){if($table!==$prefix.'options'&&str_ends_with($table,'options')&&in_array('option_name',$columns[$table],true)&&in_array('option_value',$columns[$table],true))throw new DomainException('같은 DB의 다른 WordPress 사이트와 접두사 없는 자료의 소유권을 구분할 수 없어 백업을 중단했습니다.');}
    }
    private function guard(ScopedBackupDatabase $db,array $guard):void
    {
        if(isset($guard['sql'])){
            if($db->rows($guard['sql'],$guard['params']??[],1))throw new DomainException('관련 자료의 소유권 또는 연결이 일치하지 않아 백업을 중단했습니다.');
            return;
        }
        if(($guard['type']??'')==='ml-installation-binding'){
            $rows=$db->rows("SELECT payload_json FROM oj_ml_events WHERE event_type='installation.bound' ORDER BY id LIMIT 1",[],1);
            if((json_decode((string)($rows[0]['payload_json']??''),true)['prefix']??null)!==$GLOBALS['wpdb']->prefix)throw new DomainException('ML 평가 저장소가 현재 사이트 소유인지 확인할 수 없습니다.');
            return;
        }
        throw new DomainException('등록된 백업 소유권 검사를 실행할 수 없습니다.');
    }
    private function assertTransactional(ScopedBackupDatabase $db,string $table):void
    {
        $rows=$db->rows('SELECT ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_NAME=?',[$table],1);
        if(($rows[0]['ENGINE']??'')!=='InnoDB')throw new DomainException('일관된 백업을 위해 InnoDB 데이터 표가 필요합니다: '.$table);
    }
    private function privateRoot(string $install):string
    {
        $base=realpath(sys_get_temp_dir());$web=realpath(ABSPATH);
        if(!$base||!$web||str_starts_with(strtolower(str_replace('\\','/',$base)).'/',strtolower(str_replace('\\','/',$web)).'/'))throw new DomainException('웹 공개 경로 밖의 비공개 임시 저장소가 필요합니다.');
        $root=$base.DIRECTORY_SEPARATOR.'ojp-scoped-backup-v2-'.$install;
        if(is_link($root)||(!is_dir($root)&&!mkdir($root,0700)))throw new DomainException('비공개 백업 저장소를 준비하지 못했습니다.');
        if(function_exists('posix_geteuid')&&fileowner($root)!==posix_geteuid())throw new DomainException('백업 임시 저장소의 소유권을 확인하세요.');
        if(!chmod($root,0700))throw new DomainException('백업 임시 저장소를 비공개로 보호하지 못했습니다.');
        if(DIRECTORY_SEPARATOR==='/'&&(fileperms($root)&0077)!==0)throw new DomainException('백업 임시 저장소 권한을 확인하세요.');
        // Only flat, old source files in this exclusive private directory can be abandoned by a killed request.
        foreach(glob($root.DIRECTORY_SEPARATOR.'data-*')?:[] as $file){
            if(is_link($file)||!is_file($file)||!preg_match('/^data-[A-Za-z0-9]+$/D',basename($file)))continue;
            if(filemtime($file)<time()-86400&&(!function_exists('posix_geteuid')||fileowner($file)===posix_geteuid()))unlink($file);
        }
        return $root;
    }

    private function attachments(array $plan,ScopedBackupDatabase $db,array $columns): iterable
    {
        // Descriptor handling is centralized here, after the same snapshot authorized its owner rows.
        $descriptor=$plan['files']??[];
        if(isset($descriptor['table'])&&$descriptor['table']==='oj_ai_private_files'){
            $root=\OJAI\Dashboard\Storage\Infrastructure\Local_Private_Storage_Root::resolve();
            $store=new \OJAI\Dashboard\Storage\Infrastructure\Local_Private_File_Store($root);
            foreach($db->iterate('SELECT public_id,storage_key,sha256,byte_size FROM oj_ai_private_files WHERE '.$descriptor['where'],$descriptor['params']??[]) as $row){
                $path=$store->readable_path($row['storage_key'],$row['sha256']);
                if(filesize($path)!==(int)$row['byte_size'])throw new DomainException('첨부파일 크기가 원장과 다릅니다.');
                yield ['name'=>'attachments/oj-ai-dashboard/'.$row['public_id'],'kind'=>'attachment','path'=>$path,'root'=>$root,
                    'expectedSha256'=>$row['sha256'],'expectedBytes'=>(int)$row['byte_size']];
            }
            return;
        }
        if($descriptor)yield from (new ScopedBackupFiles())->collect($plan,$db,$columns);
    }

    private function uniqueSources(array $sources):array
    {
        $out=[];
        foreach($sources as $source){
            $name=$source['name'];
            if(isset($out[$name])){
                foreach(['path','root','kind','expectedSha256','expectedBytes'] as $key)if(($out[$name][$key]??null)!==($source[$key]??null))throw new DomainException('첨부파일의 논리 이름과 원문 지문이 충돌합니다.');
            }else{$out[$name]=$source;}
        }
        return array_values($out);
    }

    private function database(\mysqli $connection):ScopedBackupDatabase
    {
        $reader=$this->databaseFactory!==null?($this->databaseFactory)($connection):new ScopedBackupDatabase($connection);
        if(!$reader instanceof ScopedBackupDatabase)throw new \LogicException('백업 읽기 저장소 연결이 올바르지 않습니다.');return $reader;
    }
}
