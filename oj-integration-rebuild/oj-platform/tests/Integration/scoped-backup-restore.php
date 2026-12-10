<?php

declare(strict_types=1);

// Operator restore of an encrypted scoped backup on the same installation. Needs mysqli, sqlite3, openssl and zip.
$platform=dirname(__DIR__,2);
require_once $platform.'/src/Kernel/Autoloader.php';
CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);
require_once $platform.'/tests/Support/ScopedBackupServiceFixture.php';
if(!class_exists(SQLite3::class)||!class_exists(mysqli::class)||!class_exists(ZipArchive::class)||!extension_loaded('openssl'))throw new RuntimeException('Enable sqlite3, mysqli, zip and openssl for this isolated integration test.');

function is_multisite():bool{return false;}
function get_current_blog_id():int{return 1;}
function get_current_user_id():int{return 10;}
function wp_salt(string$scheme):string{return 'isolated-scoped-restore-fixture-salt-'.$scheme;}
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
function wp_cache_flush():bool{$GLOBALS['cacheFlushes']=($GLOBALS['cacheFlushes']??0)+1;return true;}

$fixture=new ScopedBackupServiceFixture($platform);$GLOBALS['backupFixture']=$fixture;
define('ABSPATH',$fixture->root.'/web/');define('DB_NAME','isolated_fixture_platform');define('WP_PLUGIN_DIR',dirname($platform,2));
$count=0;
$check=static function(bool$ok,string$why)use(&$count):void{++$count;if(!$ok)throw new RuntimeException($why);};
$deny=static function(Closure$operation,string$why,string$message='')use($check):void{
    try{$operation();}catch(DomainException$e){$check($message===''||str_contains($e->getMessage(),$message),$why.' ('.$e->getMessage().')');return;}
    throw new RuntimeException($why);
};
$db=$fixture->platformDb;$service=$fixture->service;
$value=static fn(string$sql):mixed=>$db->querySingle($sql);
$upload=static function(string$path,int$pieces,int$actor=10)use($service,$fixture):string{
    $bytes=file_get_contents($path);$size=strlen($bytes);$step=(int)ceil($size/$pieces);$id='';
    for($offset=0;$offset<$size;$offset+=$step){
        $piece=tempnam(sys_get_temp_dir(),'ojr');file_put_contents($piece,substr($bytes,$offset,$step));
        try{$r=$service->receiveRestoreUpload($actor,$id,$offset,$size,$piece);}finally{unlink($piece);}
        $id=$r['uploadId'];
    }
    if(!$r['complete'])throw new RuntimeException('upload incomplete');
    return$id;
};
$artifacts=[];
try{
    $fixture->schools->site=true;$fixture->schools->admin=[1];$fixture->permissions->migration=true;
    $check($service->restoreAllowed(10),'Site operator with migration permission may restore.');
    $check($service->restoreChunkBytes()>=262144&&$service->restoreChunkBytes()<=8388608,'Upload pieces stay within a safe range.');
    $backup=$service->download(10,'global',null,['oj-platform','oj-essay-interview','readcontents-library']);$artifacts[]=$backup;

    // Live data drifts after the backup: a deleted session, an edited book, a rotated lease and a core change.
    $db->exec("UPDATE wp_posts SET post_title='CHANGED TITLE' WHERE ID=1");
    $db->exec('DELETE FROM wp_oj_essay_sessions WHERE id=11');
    $db->exec("UPDATE wp_oj_essay_sessions SET lease_token='LIVE_LEASE' WHERE id=12");
    $db->exec("UPDATE classes SET password_hash='LIVE_CLASS_PASSWORD' WHERE id=1");
    $db->exec("INSERT INTO wp_oj_essay_sessions (id,assignment_id,target_id,student_id,status) VALUES (99,1,11,101,'submitted')");
    $before=$fixture->digest();

    // Pieces must arrive in order and belong to the uploader.
    $bytes=file_get_contents($backup['path']);$piece=tempnam(sys_get_temp_dir(),'ojr');file_put_contents($piece,substr($bytes,0,100));
    try{
        $first=$service->receiveRestoreUpload(10,'',0,strlen($bytes),$piece);
        $check(!$first['complete']&&$first['received']===100&&preg_match('/^[a-f0-9]{32}$/D',$first['uploadId'])===1,'First piece starts a private pending upload.');
        $deny(fn()=>$service->receiveRestoreUpload(10,$first['uploadId'],500,strlen($bytes),$piece),'Out-of-order piece is rejected.','순서');
        $deny(fn()=>$service->receiveRestoreUpload(11,$first['uploadId'],100,strlen($bytes),$piece),'Another account cannot continue the upload.');
        $deny(fn()=>$service->previewRestore(10,$first['uploadId']),'Incomplete upload cannot be previewed.','끝나지');
        $service->discardRestore(10,$first['uploadId']);
        $check(glob($fixture->workRoot.'/restore-'.$first['uploadId'].'.*')===[],'Discard removes the pending upload.');
    }finally{unlink($piece);}

    $id=$upload($backup['path'],3);
    $preview=$service->previewRestore(10,$id);$summary=$preview['summary'];
    $check($fixture->digest()===$before,'Preview is a rolled-back dry run and changes nothing.');
    $check($summary['totals']['insert']===1&&$summary['totals']['update']===1,'Preview counts one re-created session and one reverted book: '.json_encode($summary['totals']));
    $tables=array_column($summary['tables'],null,'table');
    $check(isset($tables['wp_posts'],$tables['wp_oj_essay_sessions'])&&$tables['wp_posts']['update']===1&&$tables['wp_oj_essay_sessions']['insert']===1,'Per-table counts name the affected reading and essay tables.');
    $skipped=array_column($summary['skipped'],'table');
    $check(in_array('classes',$skipped,true)&&in_array('j_source_code',$skipped,true)&&!isset($tables['classes']),'Core platform and judge source tables are listed as not restored.');
    $check($summary['backup']['mode']==='global'&&$summary['backup']['createdAt']!=='','Preview describes the backup.');
    $check(preg_match('/^[0-9]+\.[a-f0-9]{64}$/D',$preview['token'])===1,'Preview issues a signed apply token.');

    $deny(fn()=>$service->applyRestore(10,$id,$preview['expires'].'.'.str_repeat('0',64)),'Forged token is rejected.','바뀌었습니다');
    $deny(fn()=>$service->applyRestore(10,$id,'1.'.str_repeat('0',64)),'Expired token is rejected.','만료');
    $check($fixture->digest()===$before,'Rejected apply rolls everything back.');
    $db->exec("UPDATE wp_posts SET post_title='EDITED AGAIN' WHERE ID=1");
    $deny(fn()=>$service->applyRestore(10,$id,$preview['token']),'Live change after preview stops the apply.','바뀌었습니다');
    $check($value('SELECT post_title FROM wp_posts WHERE ID=1')==='EDITED AGAIN'&&$value('SELECT COUNT(*) FROM wp_oj_essay_sessions WHERE id=11')===0,'Stopped apply leaves live rows as they were.');

    $preview=$service->previewRestore(10,$id);$flushes=$GLOBALS['cacheFlushes']??0;
    $result=$service->applyRestore(10,$id,$preview['token']);
    $check($result['summary']['totals']===$preview['summary']['totals'],'Apply writes exactly what the preview showed.');
    $check($value('SELECT post_title FROM wp_posts WHERE ID=1')==='Book 1','Edited reading node returns to the backed-up title.');
    $check($value('SELECT transcript FROM wp_oj_essay_sessions WHERE id=11')===json_encode([['role'=>'student','text'=>'END_TO_END_ESSAY_STUDENT_101']]),'Deleted essay session is re-created from the backup.');
    $check($value('SELECT lease_token FROM wp_oj_essay_sessions WHERE id=11')===null,'Re-created rows never carry a backed-up lease.');
    $check($value('SELECT lease_token FROM wp_oj_essay_sessions WHERE id=12')==='LIVE_LEASE','Blanked secret columns keep their live value.');
    $check($value("SELECT teacher_grade FROM wp_oj_essay_sessions WHERE id=12")==='{"total":25,"feedback":"Retained feedback"}','Unchanged structured values are left as stored.');
    $check($value('SELECT password_hash FROM classes WHERE id=1')==='LIVE_CLASS_PASSWORD','Core platform rows are never written.');
    $check($value('SELECT COUNT(*) FROM wp_oj_essay_sessions WHERE id=99')===1,'Rows created after the backup are not deleted.');
    $check(($GLOBALS['cacheFlushes']??0)===$flushes+1,'Object cache is flushed after the commit.');
    $check(glob($fixture->workRoot.'/restore-'.$id.'.*')===[],'Applied upload is removed from the server.');
    $check(count(glob($fixture->workRoot.'/oj-scoped-backup-*'))===1,'Decrypted restore workspaces are removed; only the downloaded artifact remains.');
    foreach($fixture->restoreWrites as$sql)$check(preg_match('/^(INSERT INTO|UPDATE) `(wp_posts|wp_postmeta|wp_oj_essay_[a-z]+)`/',$sql)===1,'Only add-on tables are written: '.$sql);

    // Restoring the same backup again changes nothing.
    $again=$upload($backup['path'],1);$preview=$service->previewRestore(10,$again);
    $check($preview['summary']['totals']['insert']===0&&$preview['summary']['totals']['update']===0,'Second restore of the same backup is a no-op.');
    $service->discardRestore(10,$again);

    // A tampered file never opens.
    $tampered=$fixture->root.'/tampered.ojbackup';$raw=file_get_contents($backup['path']);
    $zip=new ZipArchive();copy($backup['path'],$tampered);$zip->open($tampered);
    for($i=0;$i<$zip->numFiles;++$i){$name=$zip->getNameIndex($i);if($name!=='format.json'&&$name!=='manifest.bin'){$blob=$zip->getFromIndex($i);$blob[20]=chr(ord($blob[20])^1);$zip->addFromString($name,$blob);break;}}
    $zip->close();$bad=$upload($tampered,2);
    $deny(fn()=>$service->previewRestore(10,$bad),'Tampered archive is rejected before any write.');
    $service->discardRestore(10,$bad);

    // Only the site operator may restore.
    $fixture->schools->site=false;$fixture->permissions->migration=false;
    $check(!$service->restoreAllowed(10),'School administrators cannot restore.');
    $deny(fn()=>$upload($backup['path'],1),'Non-operator upload is refused.','사이트 운영자');
    echo "Scoped backup restore integration OK: $count assertions; chunked upload, dry-run preview, token-bound apply, secret retention, core/judge exclusion and cleanup.\n";
}finally{
    foreach($artifacts as$artifact){if(is_file($artifact['path']))($artifact['cleanup'])();}
    $fixture->cleanup();
}
