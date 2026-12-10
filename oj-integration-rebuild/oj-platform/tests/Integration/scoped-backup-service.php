<?php

declare(strict_types=1);

// Run with mysqli, sqlite3, openssl and zip extensions. No live WordPress/DB.
$platform=dirname(__DIR__,2);
require_once $platform.'/src/Kernel/Autoloader.php';
CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);
require_once $platform.'/tests/Support/ScopedBackupServiceFixture.php';
if(!class_exists(SQLite3::class)||!class_exists(mysqli::class)||!class_exists(ZipArchive::class)||!extension_loaded('openssl'))throw new RuntimeException('Enable sqlite3, mysqli, zip and openssl for this isolated integration test.');

function is_multisite():bool{return false;}
function get_current_blog_id():int{return 1;}
function get_current_user_id():int{return 10;}
function wp_salt(string$scheme):string{return 'isolated-scoped-service-fixture-salt-'.$scheme;}
function get_option(string$key,mixed$default=null):mixed{return$key==='active_plugins'?['oj-essay-interview/oj-essay-interview.php','readcontents-library/contents-editor.php']:$default;}
function current_user_can(string$capability,mixed...$args):bool{return false;}
function wp_upload_dir(mixed$time=null,bool$create=false):array{return['basedir'=>$GLOBALS['backupFixture']->root.'/uploads','baseurl'=>'https://fixture.invalid/uploads','error'=>false];}
function get_attached_file(int$id,bool$unfiltered=false):string|false{return$GLOBALS['backupFixture']->media[$id]['path']??false;}
function wp_get_attachment_metadata(int$id):array|false{return$GLOBALS['backupFixture']->media[$id]['metadata']??false;}
function attachment_url_to_postid(string$url):int{return preg_match('~/image([0-9]+)\.png$~D',$url,$m)?(int)$m[1]:0;}
function get_post_field(string$field,int$id):mixed{
    if(!in_array($field,['post_type','post_author','post_parent'],true))throw new LogicException('Unexpected WordPress field');
    return$GLOBALS['backupFixture']->platformDb->querySingle('SELECT `'.$field.'` FROM wp_posts WHERE ID='.(int)$id);
}

$fixture=new ScopedBackupServiceFixture($platform);$GLOBALS['backupFixture']=$fixture;
define('ABSPATH',$fixture->root.'/web/');define('DB_NAME','isolated_fixture_platform');define('WP_PLUGIN_DIR',dirname($platform,2));
$count=0;
$check=static function(bool$ok,string$why)use(&$count):void{++$count;if(!$ok)throw new RuntimeException($why);};
$deny=static function(Closure$operation,string$why)use($check):void{try{$operation();}catch(DomainException){$check(true,$why);return;}throw new RuntimeException($why);};
$digest=$fixture->digest();$sourceHashes=[];foreach(glob($fixture->root.'/uploads/*')as$file)$sourceHashes[$file]=hash_file('sha256',$file);
$plugins=['oj-platform','oj-essay-interview','readcontents-library'];
$artifacts=[];
try{
    foreach(['own','school','global']as$mode){
        $fixture->schools->admin=$mode==='own'?[]:[1];$fixture->schools->site=$mode==='global';$fixture->permissions->migration=$mode==='global';
        $school=$mode==='school'?1:null;
        $result=$fixture->service->download(10,$mode,$school,$plugins);$artifacts[]=$result;
        $check(is_file($result['path'])&&filesize($result['path'])===$result['bytes'],'Actual service returns a complete encrypted archive: '.$mode);
        $check(!str_contains(file_get_contents($result['path']),'END_TO_END_STUDENT_101_SOURCE'),'Student code is encrypted in the downloadable artifact.');
        $engine=$fixture->engine();$context=$fixture->policy->authorize(10,$mode,$school)+['installation'=>$fixture->install,'sitePrefix'=>'wp_','blogId'=>1];
        $opened=$engine->open($result['path'],$context);
        try{
            $check($opened['context']['mode']===$mode&&$opened['context']['global']===($mode==='global'),'Own/school request never silently becomes global.');
            $check($opened['metadata']['automaticRestore']===false&&$opened['metadata']['resumeJobs']===false,'Data download grants no restore/execution authority.');
            $check($opened['metadata']['crossStoreAtomic']===false&&isset($opened['metadata']['snapshotStarted'],$opened['metadata']['snapshotFinished']),'Separate source-store snapshot interval is disclosed.');
            $files=[];foreach($opened['files']as$file)$files[$file['name']]=$file;
            $data=[];
            foreach($opened['metadata']['tables']as$table){
                $check(isset($files[$table['file']]),'Every table manifest points to a verified data entry.');
                $lines=file($files[$table['file']]['path'],FILE_IGNORE_NEW_LINES|FILE_SKIP_EMPTY_LINES);$rows=[];
                foreach($lines as$line)$rows[]=json_decode($line,true,128,JSON_THROW_ON_ERROR);
                $check(count($rows)===$table['rows'],'Manifest JSONL row count matches decrypted bytes.');
                $data[$table['table']]=array_merge($data[$table['table']]??[],$rows);
            }
            $ids=static function(string$table,string$column='id')use($data):array{$values=array_map('intval',array_column($data[$table]??[],$column));sort($values);return$values;};
            $expectedSolutions=$mode==='global'?[50,1000,2000,3000]:($mode==='own'?[50,1000,2000]:[1000,2000]);
            $check($ids('j_source_code','solution_id')===$expectedSolutions,'Assigned students original code and personal code must be complete; foreign school excluded: '.$mode);
            $check($ids('j_solution','solution_id')===$expectedSolutions,'Judge score and source selection use the exact same scope.');
            $check($ids('class_assessment_results','user_id')===($mode==='global'?[101,102,103]:[101,102]),'Native teacher grades/feedback keep all authorized students.');
            $check($ids('group_assessment_marks','user_id')===($mode==='global'?[101,102,103]:[101,102]),'Manual rubric scores are included.');
            $check($ids('wp_oj_essay_sessions')===($mode==='global'?[11,12,13,14]:[11,13]),'Essay transcripts, grades and student notes follow selected deployments.');
            $check($ids('assessment_workflow_records','student_id')===($mode==='global'?[101,102,103,103]:[101,102]),'Independent common individual reports are included from the same native scope.');
            $check($ids('wp_posts','ID')===($mode==='global'?[1,2,3]:($mode==='school'?[1,2]:[1])),'School shared reading nodes use actual addon namespace ownership.');
            $all=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
            foreach(['NEVER_EXPORT_CLASS_PASSWORD','NEVER_EXPORT_GROUP_KEY','NEVER_EXPORT_USER_PASSWORD','NEVER_EXPORT_STUDENT_IP',
                'NEVER_EXPORT_WORKER_PLAN','NEVER_EXPORT_API_KEY','NEVER_EXPORT_ESSAY_LEASE','NEVER_EXPORT_BIRTHDATE']as$secret)$check(!str_contains($all,$secret),'Credential/profile secrets do not enter any JSONL table.');
            $check(str_contains($all,'Retained individual report')&&str_contains($all,'Retained student note')&&str_contains($all,'Retained feedback'),'Grade, feedback, note and independent report bodies survive the real pipeline.');
            $attachments=array_values(array_filter($opened['files'],static fn($file)=>$file['kind']==='attachment'));
            $check(count($attachments)===($mode==='global'?6:($mode==='school'?4:2)),'Original and generated image attachments are complete for the selected scope.');
            foreach($attachments as$file){$bytes=file_get_contents($file['path']);$check(str_starts_with($bytes,'EXACT_MEDIA_BYTES_'),'Actual file payload is encrypted/decrypted, not just a path reference.');$check($file['sha256']===hash('sha256',$bytes),'Attachment manifest hash matches exact source bytes.');}
            $check($fixture->digest()===$digest,'Export does not mutate original platform or judge rows.');
            $check((glob($fixture->workRoot.'/data-*')?:[])===[],'Plaintext source scratch files are removed before handing out the artifact.');
        }finally{$engine->cleanup($opened['workDirectory']);}
        ($result['cleanup'])();$check(!file_exists($result['path']),'Authorized archive cleanup removes the encrypted artifact.');array_pop($artifacts);
    }
    // Operator-chosen unencrypted export for moving data to another server.
    $fixture->schools->admin=[];$fixture->schools->site=false;$fixture->permissions->migration=false;
    $plain=$fixture->service->download(10,'own',null,$plugins,false);$artifacts[]=$plain;
    $check(str_ends_with($plain['filename'],'-plain.zip')&&is_file($plain['path'])&&filesize($plain['path'])===$plain['bytes'],'Plain export returns a complete ZIP with a .zip name.');
    $plainZip=new ZipArchive();$check($plainZip->open($plain['path'])===true,'Plain export opens as a regular ZIP without the site key.');
    $plainManifest=json_decode((string)$plainZip->getFromName('manifest.json'),true,64,JSON_THROW_ON_ERROR);
    $check($plainManifest['encrypted']===false&&$plainManifest['metadata']['encrypted']===false&&$plainManifest['context']['mode']==='own','Plain manifest records the own scope and the unencrypted choice.');
    $plainData='';foreach($plainManifest['files']as$file){if($file['kind']==='data')$plainData.=(string)$plainZip->getFromName($file['name']);}
    $check(str_contains($plainData,'END_TO_END_STUDENT_101_SOURCE')&&!str_contains($plainData,'NEVER_EXPORT'),'Plain export carries the scoped rows but still omits secrets.');
    $plainZip->close();($plain['cleanup'])();array_pop($artifacts);$check(!file_exists($plain['path']),'Plain export cleanup.');
    $fixture->schools->site=false;$fixture->schools->admin=[1];$fixture->permissions->migration=false;
    $fixture->afterPlatformSnapshot=function()use($fixture):void{$fixture->permissions->console=false;};
    $deny(fn()=>$fixture->service->download(10,'own',null,$plugins),'Account authorization revoked after snapshot must prevent archive creation.');
    $fixture->permissions->console=true;$fixture->afterPlatformSnapshot=function()use($fixture):void{$fixture->addonGrant=false;};
    $deny(fn()=>$fixture->service->download(10,'own',null,$plugins),'Addon export grant revoked after snapshot must prevent archive creation.');
    $fixture->addonGrant=true;$fixture->afterPlatformSnapshot=null;
    $check((glob($fixture->workRoot.'/data-*')?:[])===[],'Failure/revocation leaves no plaintext data scratch.');
    $check((glob($fixture->workRoot.'/oj-scoped-backup-*')?:[])===[],'Failure/revocation leaves no partial encrypted workspace.');
    $check($fixture->digest()===$digest,'Denied and revoked exports also preserve the original source rows.');
    foreach($sourceHashes as$file=>$hash)$check(hash_file('sha256',$file)===$hash,'Export/cleanup never edits or deletes original attachments.');
    $deny(fn()=>$fixture->service->download(11,'own',null,$plugins),'Spoofed actor cannot start actual service export.');
    $deny(fn()=>$fixture->service->download(10,'school',2,$plugins),'School administrator cannot request another school.');
    $check(in_array(['judge','begin'],$fixture->snapshots,true)&&in_array(['platform','rollback'],$fixture->snapshots,true),'Both actual source-reader snapshot lifecycles execute and close.');
    echo "Scoped backup service integration OK: $count assertions; actual own/school/global service, core/essay/reading/Judge catalogs, encrypted JSONL and attachments, source preservation and revocation cleanup.\n";
}finally{
    foreach($artifacts as$artifact){if(is_file($artifact['path']))($artifact['cleanup'])();}
    $fixture->cleanup();
}
