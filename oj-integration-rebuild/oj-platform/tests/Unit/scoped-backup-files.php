<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ScopedBackupDatabase;
use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ScopedBackupFiles;

if (PHP_SAPI!=='cli') { exit; }
require dirname(__DIR__,2).'/modules/Migration/Infrastructure/WordPress/ScopedBackupDatabase.php';
require dirname(__DIR__,2).'/modules/Migration/Infrastructure/WordPress/ScopedBackupFiles.php';
$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'oj-backup-files-test-'.bin2hex(random_bytes(12));
mkdir($root,0700); mkdir($root.'/wordpress',0700); mkdir($root.'/content',0700); mkdir($root.'/uploads',0700); mkdir($root.'/ml',0700);
define('ABSPATH',$root.'/wordpress/'); define('WP_CONTENT_DIR',$root.'/content');
define('WP_PLUGIN_DIR',is_dir(dirname(__DIR__,4).'/learning-materials')?dirname(__DIR__,4):dirname(__DIR__,3));
$GLOBALS['backupFixtureRoot']=$root; $GLOBALS['backupMedia']=[]; $GLOBALS['backupCursorOpen']=false;
function __(string $text,?string $domain=null): string { return $text; }
function trailingslashit(string $path): string { return rtrim($path,'/\\').'/'; }
function wp_mkdir_p(string $path): bool { return is_dir($path) || mkdir($path,0700,true); }
function wp_upload_dir(mixed $time=null,bool $create=true): array { if ($GLOBALS['backupCursorOpen']) { throw new RuntimeException('Getter queried WordPress while cursor open'); } return ['basedir'=>$GLOBALS['backupFixtureRoot'].'/uploads','baseurl'=>'https://fixture.invalid/uploads','error'=>false]; }
function apply_filters(string $tag,mixed $value): mixed { return $tag==='oj_ml_playgrounds_private_storage_dir'?$GLOBALS['backupFixtureRoot'].'/ml':$value; }
function wp_salt(string $kind): string { return 'fixture-salt-never-production'; }
function wp_check_filetype(string $name,array $types=[]): array { return ['type'=>str_ends_with($name,'.jpg')?'image/jpeg':'image/png']; }
function get_attached_file(int $id,bool $unfiltered=false): string|false { if ($GLOBALS['backupCursorOpen']) { throw new RuntimeException('Media getter inside cursor'); } return $GLOBALS['backupMedia'][$id]['path']??false; }
function wp_get_attachment_metadata(int $id): array|false { return $GLOBALS['backupMedia'][$id]['metadata']??false; }
function get_post_field(string $field,int $id): mixed { return $GLOBALS['backupMedia'][$id][$field]??($field==='post_author' && $id===801?15:''); }
function current_user_can(string $cap,int $id=0): bool { return false; }
function attachment_url_to_postid(string $url): int { foreach ($GLOBALS['backupMedia'] as $id=>$record) { if (($record['url']??null)===$url) { return $id; } } return 0; }
$checks=0;
$check=static function (bool $ok,string $case) use (&$checks): void { if (!$ok) { throw new RuntimeException($case); } ++$checks; };
$deny=static function (Closure $run,string $case) use ($check): void { try { $run(); } catch (DomainException) { $check(true,$case); return; } throw new RuntimeException('Expected rejection: '.$case); };
$db=new ScopedBackupDatabase(new mysqli());
$rows=[]; $columns=[]; $plan=['tables'=>[],'files'=>[]];
$register=static function (string $addon,string $part,string $kind,string $id,string $column,array $records,?string $hash=null,?string $bytes=null) use (&$rows,&$columns,&$plan): void {
    $table='wp_'.$part; $rows[$table]=$records; $columns[$table]=array_keys($records[0]);
    $scope=['table'=>$table,'where'=>'1=1','params'=>[]]; $plan['tables'][$addon.':'.$part]=$scope;
    $plan['files'][]=['addon'=>$addon,'part'=>$part,'table'=>$table,'where'=>'1=1','params'=>[],
        'path_kind'=>$kind,'id_column'=>$id,'path_column'=>$column,'hash_column'=>$hash,'size_column'=>$bytes];
};
$read=static function (string $sql,array $params) use (&$rows): Generator {
    if (!preg_match('/FROM `([A-Za-z0-9_]+)` WHERE 1=1$/D',$sql,$m) || $params!==[]) { throw new RuntimeException('Unexpected fixture query'); }
    $GLOBALS['backupCursorOpen']=true;
    try { foreach ($rows[$m[1]] as $row) { yield $row; } }
    finally { $GLOBALS['backupCursorOpen']=false; }
};
try {
    $material=str_repeat('a',48).'.pdf'; mkdir($root.'/content/learning-materials-private',0700); file_put_contents($root.'/content/learning-materials-private/'.$material,'sample-pdf');
    $ml='artifacts/2026/12/'.str_repeat('b',32).'.mlpx'; mkdir($root.'/ml/artifacts/2026/12',0700,true); file_put_contents($root.'/ml/'.$ml,'immutable-ml-file');
    mkdir($root.'/uploads/teaching-tools-whiteboard/31',0700,true); $picture=str_repeat('c',32).'.png'; $background='bg-'.str_repeat('d',32).'.png';
    file_put_contents($root.'/uploads/teaching-tools-whiteboard/31/'.$picture,'plain-image');
    $nonce=random_bytes(12); $tag=''; $cipher=openssl_encrypt('private-background','aes-256-gcm',hash('sha256',wp_salt('auth'),true),OPENSSL_RAW_DATA,$nonce,$tag,'31:'.$background);
    $sealed='TTBG1'.$nonce.$tag.$cipher; file_put_contents($root.'/uploads/teaching-tools-whiteboard/31/'.$background.'.bin',$sealed);
    file_put_contents($root.'/uploads/image.jpg','media-original'); file_put_contents($root.'/uploads/image-150.jpg','media-thumbnail');
    $GLOBALS['backupMedia'][901]=['path'=>$root.'/uploads/image.jpg','url'=>'https://fixture.invalid/uploads/image.jpg',
        'post_type'=>'attachment','post_author'=>15,'post_parent'=>801,'metadata'=>['sizes'=>['thumbnail'=>['file'=>'image-150.jpg']]]];
    $register('learning-materials','learning_materials','learning-materials-private','id','storage_filename',[
        ['id'=>1,'storage_filename'=>$material,'file_size'=>10], ['id'=>2,'storage_filename'=>null,'file_size'=>0]],null,'file_size');
    $register('oj-ml-playgrounds','oj_ml_artifacts','ml-private-artifact','id','storage_key',[
        ['id'=>21,'storage_key'=>$ml,'sha256'=>hash_file('sha256',$root.'/ml/'.$ml),'bytes'=>17]],'sha256','bytes');
    $register('teaching-tools','teaching_tools_sessions','teaching-whiteboard-session','id','state',[
        ['id'=>31,'state'=>json_encode(['objects'=>[['url'=>'https://fixture.invalid/wp-admin/admin-post.php?action=teaching_tools_whiteboard_image&code=SECRET&file='.$picture]],
            'background'=>['url'=>'https://fixture.invalid/wp-admin/admin-post.php?action=teaching_tools_whiteboard_image&file='.$background]],JSON_THROW_ON_ERROR)]]);
    $register('readcontents-library','posts','wordpress-media-references','ID','post_content',[
        ['ID'=>801,'post_author'=>15,'post_content'=>'<img src="https://fixture.invalid/uploads/image.jpg"><img src="https://external.invalid/public.jpg">']]);
    $register('readcontents-library','postmeta','wordpress-media-references','meta_id','meta_value',[
        ['meta_id'=>88,'post_id'=>801,'meta_value'=>serialize(['type'=>'img','src'=>'https://fixture.invalid/uploads/image.jpg'])]]);
    $collector=new ScopedBackupFiles($read); $sources=iterator_to_array($collector->collect($plan,$db,$columns),false);
    $check(count($sources)===6,'All five descriptors include files and media sizes with duplicate references merged');
    foreach ($sources as $source) {
        $check(is_file($source['path']) && $source['kind']==='attachment','Referenced existing file');
        $check($source['expectedBytes']===filesize($source['path']) && $source['expectedSha256']===hash_file('sha256',$source['path']),'Expected file digest propagated to encrypted writer');
        $check(!str_contains($source['name'],'SECRET') && !str_contains($source['name'],$root),'No original URL tokens or server path in logical file name');
    }
    $backgroundSource=array_values(array_filter($sources,static fn($s)=>str_ends_with($s['name'],$background.'.bin')))[0];
    $check(file_get_contents($backgroundSource['path'])===$sealed,'Whiteboard preserves authenticated sealed bytes, never a public decrypted file');
    $native=['files'=>['kind'=>'wordpress_attachments','schema'=>'oj_platform.wordpress_attachment_files.v1','attachment_ids'=>[901]]];
    $check(count(iterator_to_array($collector->collect($native,$db,$columns)))===2,'Core authorized media includes registered generated sizes');
    $bad=$plan; $bad['files'][0]['where']='1=1 OR 1=1';
    $deny(fn()=>iterator_to_array($collector->collect($bad,$db,$columns)),'Descriptor cannot expand authorized SQL scope');
    $bad=$plan; $bad['files'][0]['path_column']='source_url';
    $deny(fn()=>iterator_to_array($collector->collect($bad,$db,$columns)),'Arbitrary source column rejected');
    $bad=$plan; $bad['files'][0]['path_kind']='arbitrary-root';
    $deny(fn()=>iterator_to_array($collector->collect($bad,$db,$columns)),'Unknown storage kind rejected');
    foreach (['../secret','/etc/passwd','C:\\secret',$material.':stream',str_repeat('a',48).'.php'] as $badName) {
        $original=$rows['wp_learning_materials'][0]['storage_filename']; $rows['wp_learning_materials'][0]['storage_filename']=$badName;
        $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'Unsafe material basename'); $rows['wp_learning_materials'][0]['storage_filename']=$original;
    }
    foreach (['artifacts/2026/12/../../secret','/absolute.mlpx','artifacts/2026/99/'.str_repeat('b',32).'.mlpx'] as $badKey) {
        $rows['wp_oj_ml_artifacts'][0]['storage_key']=$badKey;
        $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'Unsafe ML relative key');
    }
    $rows['wp_oj_ml_artifacts'][0]['storage_key']=$ml;
    $rows['wp_oj_ml_artifacts'][0]['sha256']=str_repeat('0',64);
    $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'ML digest mismatch fails whole export');
    $rows['wp_oj_ml_artifacts'][0]['sha256']=hash_file('sha256',$root.'/ml/'.$ml);
    $rows['wp_oj_ml_artifacts'][0]['bytes']=99;
    $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'ML byte size mismatch fails whole export'); $rows['wp_oj_ml_artifacts'][0]['bytes']=17;
    rename($root.'/content/learning-materials-private/'.$material,$root.'/content/learning-materials-private/temporary.pdf');
    $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'Missing required file fails whole export');
    rename($root.'/content/learning-materials-private/temporary.pdf',$root.'/content/learning-materials-private/'.$material);
    $rows['wp_teaching_tools_sessions'][0]['state']='{"url":"/?action=teaching_tools_whiteboard_image&file=../secret"}';
    $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'Whiteboard URL traversal rejected');
    $rows['wp_teaching_tools_sessions'][0]['state']='{}';
    $GLOBALS['backupMedia'][901]['metadata']['sizes']['thumbnail']['file']='../secret';
    $deny(fn()=>iterator_to_array($collector->collect($native,$db,$columns)),'Media metadata cannot leave original directory');
    $GLOBALS['backupMedia'][901]['metadata']['sizes']['thumbnail']['file']='image-150.jpg';
    $original=$GLOBALS['backupMedia'][901]['path']; $GLOBALS['backupMedia'][901]['path']=$root.'/ml/'.$ml;
    $deny(fn()=>iterator_to_array($collector->collect($native,$db,$columns)),'Media getter cannot return arbitrary server file'); $GLOBALS['backupMedia'][901]['path']=$original;
    $GLOBALS['backupMedia'][901]['post_author']=99; $GLOBALS['backupMedia'][901]['post_parent']=0;
    $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'Reading cannot borrow unowned private media');
    $GLOBALS['backupMedia'][901]['post_author']=15; $GLOBALS['backupMedia'][901]['post_parent']=801;
    $rows['wp_posts'][0]['post_content']='<img src="https://fixture.invalid/uploads/missing.jpg">';
    $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'Missing local media registry reference fails export');
    $rows['wp_posts'][0]['post_content']='';
    $sources=iterator_to_array($collector->collect($plan,$db,$columns),false);
    $check(count(array_filter($sources,static fn($s)=>str_contains($s['name'],'/wordpress/901/')))===2,'Actual serialized lesson meta independently collects original and generated media');
    $rows['wp_posts'][0]['post_content']='<img src=/uploads/image.jpg>';
    $check(count(iterator_to_array($collector->collect($plan,$db,$columns),false))===4,'Relative unquoted HTML image source resolves safely');
    $rows['wp_postmeta'][0]['meta_value']='a:1:{s:4:"node";O:8:"stdClass":0:{}}';
    $deny(fn()=>iterator_to_array($collector->collect($plan,$db,$columns)),'Serialized object in lesson metadata is never instantiated or traversed');
    $deny(fn()=>new ScopedBackupFiles(null,['untrusted'=>static fn()=>[]]),'Only fixed test/host adapters accepted');
    echo 'Scoped backup files: '.$checks." checks passed.\n";
} finally {
    $resolved=realpath($root); $temporary=realpath(sys_get_temp_dir());
    if (!$resolved || dirname($resolved)!==$temporary || !preg_match('/^oj-backup-files-test-[a-f0-9]{24}$/D',basename($resolved)) || is_link($root)) { throw new RuntimeException('Refuse fixture cleanup outside generated temp directory'); }
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $file) { if ($file->isLink() || $file->isFile()) { unlink($file->getPathname()); } else { rmdir($file->getPathname()); } }
    rmdir($resolved);
}
