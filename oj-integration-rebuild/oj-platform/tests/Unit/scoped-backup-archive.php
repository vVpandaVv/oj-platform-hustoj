<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\ScopedBackupArchive;

if (PHP_SAPI !== 'cli') { exit; }
require dirname(__DIR__,2).'/modules/Migration/Infrastructure/WordPress/ScopedBackupArchive.php';

$checks=0;
function backupCheck(bool $ok,string $label): void
{
    global $checks;
    if (!$ok) { throw new RuntimeException($label); }
    ++$checks;
}
function backupDeny(Closure $operation,string $label): void
{
    try { $operation(); } catch (DomainException) { backupCheck(true,$label); return; }
    throw new RuntimeException('Expected rejection: '.$label);
}
function backupZip(string $path,Closure $change): void
{
    $zip=new ZipArchive();
    if ($zip->open($path)!==true) { throw new RuntimeException('Open fixture ZIP'); }
    $change($zip);
    if (!$zip->close()) { throw new RuntimeException('Save fixture ZIP'); }
}
function backupReplace(ZipArchive $zip,string $name,string $data): void
{
    if (!$zip->addFromString($name,$data) || !$zip->setCompressionName($name,ZipArchive::CM_STORE)
        || !$zip->setExternalAttributesName($name,ZipArchive::OPSYS_UNIX,0100600<<16)) { throw new RuntimeException('Replace fixture entry'); }
}
function backupManifest(string $path,string $key,Closure $change): void
{
    backupZip($path,static function (ZipArchive $zip) use ($key,$change): void {
        $format=json_decode($zip->getFromName('format.json'),true,32,JSON_THROW_ON_ERROR); $id=$format['archiveId'];
        $derived=hash_hkdf('sha256',$key,32,ScopedBackupArchive::FORMAT.':manifest',$id);
        $aad=ScopedBackupArchive::FORMAT.':'.$id.':manifest'; $blob=$zip->getFromName('manifest.bin');
        $plain=openssl_decrypt(substr($blob,28),'aes-256-gcm',$derived,OPENSSL_RAW_DATA,substr($blob,0,12),substr($blob,12,16),$aad);
        $manifest=json_decode($plain,true,32,JSON_THROW_ON_ERROR); $change($manifest);
        $nonce=random_bytes(12); $tag='';
        $cipher=openssl_encrypt(json_encode($manifest,JSON_THROW_ON_ERROR),'aes-256-gcm',$derived,OPENSSL_RAW_DATA,$nonce,$tag,$aad,16);
        backupReplace($zip,'manifest.bin',$nonce.$tag.$cipher);
    });
}
/** Generate raw STORE-only ZIP records so duplicate names cannot be silently replaced by libzip. */
function backupRawZip(string $path,array $entries): void
{
    $body=''; $central='';
    foreach ($entries as [$name,$data]) {
        $offset=strlen($body); $size=strlen($data); $crc=crc32($data); $length=strlen($name);
        $body.=pack('VvvvvvVVVvv',0x04034b50,20,0,0,0,0,$crc,$size,$size,$length,0).$name.$data;
        $central.=pack('VvvvvvvVVVvvvvvVV',0x02014b50,788,20,0,0,0,0,$crc,$size,$size,$length,0,0,0,0,0100600<<16,$offset).$name;
    }
    file_put_contents($path,$body.$central.pack('VvvvvVVv',0x06054b50,0,0,count($entries),count($entries),strlen($central),strlen($body),0));
}
function backupRemoveFixture(string $root): void
{
    $real=realpath($root); $temporary=realpath(sys_get_temp_dir());
    if ($real===false || $temporary===false || dirname($real)!==$temporary
        || !preg_match('/^oj-scoped-backup-test-[a-f0-9]{24}$/D',basename($real)) || is_link($root)) {
        throw new RuntimeException('Refuse cleanup outside the generated test fixture');
    }
    $items=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($real,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($items as $item) {
        if ($item->isLink() || $item->isFile()) { unlink($item->getPathname()); }
        elseif ($item->isDir()) { rmdir($item->getPathname()); }
        else { throw new RuntimeException('Unknown fixture type'); }
    }
    rmdir($real);
}

// This branch runs in a separate 32 MiB process; retaining all file bytes must fail here.
if (($argv[1]??'')==='--memory-worker') {
    $root=$argv[2]; $source=$root.'/large.data'; $stream=fopen($source,'xb');
    $block=str_repeat('memory-bounded-backup-',4096);
    for ($i=0;$i<768;++$i) { fwrite($stream,$block); }
    fclose($stream); unset($block);
    $engine=new ScopedBackupArchive($root.'/work',str_repeat('m',32),['maxArchiveBytes'=>134217728,'maxPlainBytes'=>134217728,'maxManifestBytes'=>1048576]);
    $context=['installation'=>'memory','scope'=>'global'];
    $path=$engine->create($context,[],[['name'=>'attachments/large.data','kind'=>'attachment','path'=>$source,'root'=>$root]]);
    $opened=$engine->open($path,$context);
    if ($opened['files'][0]['sha256']!==hash_file('sha256',$source)) { throw new RuntimeException('Memory worker digest'); }
    $engine->cleanup($opened['workDirectory']); $engine->cleanup($path);
    echo json_encode(['bytes'=>filesize($source),'peak'=>memory_get_peak_usage(true)],JSON_THROW_ON_ERROR); exit;
}

$root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'oj-scoped-backup-test-'.bin2hex(random_bytes(12));
mkdir($root,0700); mkdir($root.'/sources',0700); mkdir($root.'/work',0700);
$key=random_bytes(32); $context=['schoolKey'=>'학교-1','scope'=>'owner','actor'=>15,'installation'=>'test-install'];
$metadata=['title'=>'개인 백업','plugins'=>['oj-platform','활동지'],'complete'=>true];
$engine=new ScopedBackupArchive($root.'/work',$key);
try {
    file_put_contents($root.'/sources/database.jsonl',"{\"학생\":\"테스트\"}\n");
    file_put_contents($root.'/sources/empty.data','');
    $stream=fopen($root.'/sources/attachment.bin','xb');
    fwrite($stream,str_repeat('A',ScopedBackupArchive::CHUNK_BYTES)); fwrite($stream,str_repeat('B',ScopedBackupArchive::CHUNK_BYTES)); fwrite($stream,"last\0bytes"); fclose($stream);
    $sources=[
        ['name'=>'data/학생.jsonl','kind'=>'data','path'=>$root.'/sources/database.jsonl','root'=>$root.'/sources'],
        ['name'=>'attachments/과제.bin','kind'=>'attachment','path'=>$root.'/sources/attachment.bin','root'=>$root.'/sources'],
        ['name'=>'attachments/empty.data','kind'=>'attachment','path'=>$root.'/sources/empty.data','root'=>$root.'/sources'],
    ];
    $archive=$engine->create($context,$metadata,$sources);
    $opened=$engine->open($archive,$context);
    backupCheck($opened['context']['schoolKey']==='학교-1' && $opened['metadata']==$metadata,'Private Unicode metadata round trip');
    backupCheck(count($opened['files'])===3,'All input files returned');
    foreach ($sources as $i=>$source) {
        backupCheck(hash_file('sha256',$source['path'])===hash_file('sha256',$opened['files'][$i]['path']),'Chunked bytes round trip '.$i);
        backupCheck($source['name']===$opened['files'][$i]['name'],'Logical name round trip '.$i);
    }
    $engine->cleanup($opened['workDirectory']);
    backupCheck(!is_dir($opened['workDirectory']),'Explicit plaintext cleanup');
    // Operator-chosen unencrypted export: a regular ZIP readable on another server.
    $plainArchive=$engine->create($context,$metadata,$sources,false);
    $plainZip=new ZipArchive(); backupCheck($plainZip->open($plainArchive)===true,'Plain export is a regular ZIP');
    $plainManifest=json_decode((string)$plainZip->getFromName('manifest.json'),true,64,JSON_THROW_ON_ERROR);
    backupCheck($plainManifest['format']===ScopedBackupArchive::PLAIN_FORMAT && $plainManifest['encrypted']===false,'Plain manifest declares the plain format');
    backupCheck($plainManifest['context']['schoolKey']==='학교-1' && $plainManifest['metadata']==$metadata,'Plain manifest keeps context and metadata');
    foreach ($sources as $i=>$source) {
        backupCheck($plainZip->getFromName($source['name'])===file_get_contents($source['path']),'Plain entry bytes '.$i);
        backupCheck($plainManifest['files'][$i]['sha256']===hash_file('sha256',$source['path']),'Plain manifest digest '.$i);
    }
    backupCheck($plainZip->getFromName('manifest.bin')===false && is_string($plainZip->getFromName('README.txt')),'Plain export has no encrypted manifest and has a README');
    $plainZip->close();
    $engine->cleanup($plainArchive);
    backupCheck(!is_file($plainArchive),'Plain export cleanup');
    $zip=new ZipArchive(); $zip->open($archive); $entries=[];
    for ($i=0;$i<$zip->numFiles;++$i) { $entries[]=[$zip->getNameIndex($i),$zip->getFromIndex($i)]; }
    $public=$zip->getFromName('format.json').implode('',array_column($entries,0)); $zip->close();
    backupCheck(!str_contains($public,'학교') && !str_contains($public,'actor') && !str_contains($public,$root)
        && !str_contains($public,'과제') && !str_contains($public,'학생'),'Public header and names disclose no metadata or paths');
    $callbackCount=0;
    $opened=$engine->open($archive,static function (array $actual,array $details) use (&$callbackCount): bool { ++$callbackCount; return $actual['actor']===15 && $details['title']==='개인 백업'; });
    backupCheck($callbackCount===1,'Authorizer receives authenticated context and metadata'); $engine->cleanup($opened['workDirectory']);
    backupDeny(fn()=>$engine->open($archive,array_replace($context,['actor'=>99])),'Different scope denied');
    backupDeny(fn()=>$engine->open($archive,static fn()=>false),'Authorizer denial');
    backupDeny(fn()=>(new ScopedBackupArchive($root.'/work',random_bytes(32)))->open($archive,$context),'Different key denied');
    backupDeny(fn()=>new ScopedBackupArchive($root.'/work','short'),'Invalid key');
    backupDeny(fn()=>new ScopedBackupArchive($root.'/work',$key,['maxFiles'=>0]),'Zero bound');
    backupDeny(fn()=>new ScopedBackupArchive($root.'/work',$key,['unknown'=>2]),'Unknown bound');
    backupDeny(fn()=>new ScopedBackupArchive($root.'/work',$key,['maxManifestBytes'=>67108865]),'Manifest hard ceiling');
    backupDeny(fn()=>$engine->create([],[],$sources),'Unbound scope');
    backupDeny(fn()=>$engine->create($context,['float'=>1.2],$sources),'Noncanonical metadata values');
    foreach (['../secret','/absolute','C:/secret','a\\b','a//b','a/./b',"bad\0name"] as $name) {
        backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['name'=>$name])]),'Unsafe logical path');
    }
    backupDeny(fn()=>$engine->create($context,[],[$sources[0],$sources[0]]),'Duplicate source name');
    backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['expectedSha256'=>str_repeat('0',64)])]),'Database digest rechecked during streaming');
    backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['expectedBytes'=>999])]),'Database byte size rechecked');
    backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['expectedSha256'=>'invalid'])]),'Invalid database digest rejected');
    backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['expectedSha256'=>null])]),'Explicit null database digest cannot weaken validation');
    backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['root'=>$root.'/work'])]),'Source escapes allowed root');
    backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['path'=>$root.'/sources'])]),'Source directory rejected');
    backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['path'=>$root.'/sources/../sources/database.jsonl'])]),'Lexical traversal rejected even when resolved within source root');
    $phpSource=$root.'/sources/must-not-execute.php';
    file_put_contents($phpSource,'<?php file_put_contents('.var_export($root.'/EXECUTED',true).',"bad");');
    $nonExecutable=$engine->create($context,[],[['name'=>'attachment.php','kind'=>'attachment','path'=>$phpSource,'root'=>$root.'/sources']]);
    $nonExecutableOpened=$engine->open($nonExecutable,$context);
    backupCheck(!file_exists($root.'/EXECUTED'),'Attachment source and restored bytes never execute');
    $engine->cleanup($nonExecutableOpened['workDirectory']); $engine->cleanup($nonExecutable);
    if (@symlink($root.'/sources/database.jsonl',$root.'/sources/linked.jsonl')) {
        backupDeny(fn()=>$engine->create($context,[],[array_replace($sources[0],['path'=>$root.'/sources/linked.jsonl'])]),'Source symlink rejected');
        unlink($root.'/sources/linked.jsonl');
    }
    $changing=(static function () use ($sources,$root): Generator {
        yield $sources[0]; file_put_contents($root.'/sources/database.jsonl','changed length');
    })();
    backupDeny(fn()=>$engine->create($context,[],$changing),'Source stat rechecked after enumeration');
    file_put_contents($root.'/sources/database.jsonl',"{\"학생\":\"테스트\"}\n");
    foreach ([['maxFiles'=>1],['maxChunks'=>1],['maxPlainBytes'=>10],['maxArchiveBytes'=>1024],['maxMetadataBytes'=>2],['maxManifestBytes'=>30],['minFreeBytes'=>intdiv(PHP_INT_MAX,16)]] as $limits) {
        backupDeny(fn()=>(new ScopedBackupArchive($root.'/work',$key,$limits))->create($context,$metadata,$sources),'Writer configurable bounds '.json_encode($limits));
    }
    foreach ([['maxFiles'=>1],['maxChunks'=>1],['maxPlainBytes'=>10],['maxArchiveBytes'=>1024],['maxMetadataBytes'=>2],['maxManifestBytes'=>30]] as $limits) {
        backupDeny(fn()=>(new ScopedBackupArchive($root.'/work',$key,$limits))->open($archive,$context),'Reader configurable bounds '.json_encode($limits));
    }
    $case=0;
    $mutate=static function (Closure $change,string $label) use ($archive,$root,$engine,$context,&$case): void {
        $path=$root.'/mutation-'.(++$case).'.zip'; copy($archive,$path); $change($path);
        $before=glob($root.'/work/oj-scoped-backup-*');
        backupDeny(fn()=>$engine->open($path,$context),$label);
        backupCheck($before===glob($root.'/work/oj-scoped-backup-*'),'No leaked plaintext on failure: '.$label);
    };
    $first='chunks/f00000001/00000000.bin'; $second='chunks/f00000001/00000001.bin';
    $mutate(static fn($p)=>backupZip($p,static function ($z) use ($first): void { $b=$z->getFromName($first); $b[35]=chr(ord($b[35])^1); backupReplace($z,$first,$b); }),'Ciphertext tamper');
    $mutate(static fn($p)=>backupZip($p,static function ($z) use ($first,$second): void { $a=$z->getFromName($first); $b=$z->getFromName($second); backupReplace($z,$first,$b); backupReplace($z,$second,$a); }),'Chunk sequence authenticated');
    $mutate(static fn($p)=>backupZip($p,static fn($z)=>$z->deleteName($second)),'Missing sequence');
    $mutate(static fn($p)=>backupZip($p,static fn($z)=>backupReplace($z,'chunks/f00000001/000000ff.bin','extra')),'Unexpected sequence');
    $mutate(static fn($p)=>backupZip($p,static fn($z)=>$z->setCompressionName($first,ZipArchive::CM_DEFLATE)),'Compressed content rejected before extraction');
    $mutate(static fn($p)=>backupZip($p,static fn($z)=>$z->setExternalAttributesName($first,ZipArchive::OPSYS_UNIX,0120777<<16)),'ZIP symlink rejected');
    $mutate(static fn($p)=>backupZip($p,static fn($z)=>$z->setArchiveComment('hidden')),'Archive comments rejected');
    $mutate(static fn($p)=>backupZip($p,static fn($z)=>$z->setCommentName($first,'hidden')),'Entry comments rejected');
    $mutate(static fn($p)=>file_put_contents($p,'junk',FILE_APPEND),'Trailing data rejected');
    $mutate(static fn($p)=>file_put_contents($p,'junk'.file_get_contents($p)),'Prepended data rejected');
    foreach (['../escape','/absolute','C:/escape','chunks/f00000000/../escape','chunks\\escape','directory/'] as $unsafe) {
        $mutate(static function ($p) use ($entries,$unsafe): void { backupRawZip($p,array_merge($entries,[[$unsafe,'data']])); },'Adversarial ZIP path');
    }
    $mutate(static fn($p)=>backupRawZip($p,array_merge($entries,[$entries[0]])),'Duplicate central directory name');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['files'][1]['sha256']=str_repeat('0',64); }),'Plaintext file digest verified');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['files'][1]['bytes']+=1; }),'Authenticated manifest size mismatch');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['files'][1]['name']='../escape'; }),'Encrypted logical traversal rejected');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['files'][1]['name']=$m['files'][0]['name']; }),'Encrypted duplicate logical path');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['files'][1]['chunks']=PHP_INT_MAX; }),'Authenticated chunk count bound');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['files'][1]['bytes']=PHP_INT_MAX; }),'Authenticated byte bound');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['context']['actor']=99; }),'Rebound context denied');
    $mutate(static fn($p)=>backupManifest($p,$key,static function (&$m): void { $m['metadata']=array_fill(0,140000,0); }),'JSON value-count allocation attack rejected');
    $unauthenticated=$root.'/unauthenticated.zip'; copy($archive,$unauthenticated);
    backupZip($unauthenticated,static function ($z): void { $b=$z->getFromName('manifest.bin'); $b[30]=chr(ord($b[30])^1); backupReplace($z,'manifest.bin',$b); });
    $called=false;
    backupDeny(function () use ($engine,$unauthenticated,&$called): void {
        $engine->open($unauthenticated,static function () use (&$called): bool { $called=true; return true; });
    },'Unauthenticated manifest denied');
    backupCheck(!$called,'Scope authorizer only receives authenticated metadata');
    $scopePath=$root.'/scope-aad.zip'; copy($archive,$scopePath);
    backupManifest($scopePath,$key,static function (&$m): void { $m['context']['actor']=99; });
    backupDeny(fn()=>$engine->open($scopePath,array_replace($context,['actor'=>99])),'Scope itself authenticated by chunk AAD');
    $other=$engine->create($context,[],$sources); $foreign=new ZipArchive(); $foreign->open($other); $blob=$foreign->getFromName($first); $foreign->close();
    $mutate(static fn($p)=>backupZip($p,static fn($z)=>backupReplace($z,$first,$blob)),'Cross archive chunk substitution'); $engine->cleanup($other);
    backupDeny(fn()=>$engine->cleanup($root.'/sources'),'Cleanup cannot remove input folder');
    backupDeny(fn()=>$engine->cleanup($root.'/mutation-1.zip'),'Cleanup cannot remove user archive');
    backupDeny(fn()=>(new ScopedBackupArchive($root.'/work',str_repeat('x',32)))->cleanup($archive),'Other engine key cannot delete a workspace');
    $spoof=$root.'/work/oj-scoped-backup-'.str_repeat('0',32); mkdir($spoof,0700);
    file_put_contents($spoof.'/.reserved','0:'.str_repeat('0',64)); file_put_contents($spoof.'/user-backup','keep');
    backupDeny(fn()=>$engine->cleanup($spoof),'UUID-like user directory lacks authenticated engine ownership');
    backupCheck(file_exists($spoof.'/user-backup'),'Refused cleanup preserves other files');
    backupCheck($engine->cleanupExpired()===0 && file_exists($spoof.'/user-backup'),'Expiry never deletes an unsigned UUID-like user folder');
    $extra=$engine->create($context,[],[]);
    backupCheck(is_file($spoof.'/user-backup') && is_file($extra),'Unsigned pre-reservation debris does not permanently block new jobs'); $engine->cleanup($extra);
    unlink($spoof.'/.reserved'); unlink($spoof.'/user-backup'); rmdir($spoof);
    $busy=new ScopedBackupArchive($root.'/work',$key,['maxActiveWorkspaces'=>1]);
    backupDeny(fn()=>$busy->create($context,[],$sources),'Active job reservation enforced');
    $budget=new ScopedBackupArchive($root.'/work',$key,['maxWorkBytes'=>1]);
    backupDeny(fn()=>$budget->open($archive,$context),'Work disk reservation enforced');
    backupCheck(count(glob($root.'/work/oj-scoped-backup-*'))===1,'All rejected work removed');
    $engine->cleanup($archive);
    $stale=$engine->create($context,[],$sources); $claimPath=dirname($stale).'/.reserved';
    $claim=file_get_contents($claimPath); touch($claimPath,time()-172800);
    backupCheck($engine->cleanupExpired()===0 && is_file($stale),'Filesystem mtime cannot impersonate authenticated expiry');
    $age=static function (string $archive,string $key): void {
        $directory=dirname($archive); $path=$directory.'/.reserved'; [$bytes]=explode(':',file_get_contents($path)); $created=time()-86410;
        $normalized=str_replace('\\','/',$directory); if (PHP_OS_FAMILY==='Windows') { $normalized=strtolower($normalized); }
        $tag=hash_hmac('sha256',ScopedBackupArchive::FORMAT.':workspace:'.$normalized.':'.$bytes.':'.$created,$key);
        file_put_contents($path,$bytes.':'.$created.':'.$tag); clearstatcache(true,$path);
    };
    $age($stale,$key);
    $opened=$engine->open($stale,static function () use ($engine,$stale): bool {
        backupCheck($engine->cleanupExpired()===0 && is_file($stale),'Expiry skips archive actively being read');
        backupDeny(fn()=>$engine->cleanup($stale),'Explicit cleanup cannot delete active reader'); return true;
    });
    $engine->cleanup($opened['workDirectory']);
    backupCheck($engine->cleanupExpired()===1 && !is_file($stale),'Authenticated abandoned archive removed after reader closes');
    $stale=$engine->create($context,[],$sources); $age($stale,$key);
    unlink(dirname($stale).'/.active');
    $one=new ScopedBackupArchive($root.'/work',$key,['maxActiveWorkspaces'=>1]);
    $replacement=$one->create($context,[],$sources);
    backupCheck(!is_file($stale) && is_file($replacement),'New job automatically releases expired crash reservation');
    $one->cleanup($replacement);
    $empty=$engine->create($context,[],[]); $opened=$engine->open($empty,$context);
    backupCheck($opened['files']===[],'Empty authorized snapshot round trip'); $engine->cleanup($opened['workDirectory']); $engine->cleanup($empty);
    mkdir($root.'/memory',0700); mkdir($root.'/memory/work',0700);
    $process=proc_open([PHP_BINARY,'-d','memory_limit=32M',__FILE__,'--memory-worker',$root.'/memory'],[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);
    if (!is_resource($process)) { throw new RuntimeException('Start memory-bound worker'); }
    fclose($pipes[0]); $output=stream_get_contents($pipes[1]); $errors=stream_get_contents($pipes[2]); fclose($pipes[1]); fclose($pipes[2]);
    $exit=proc_close($process); backupCheck($exit===0,'Memory-bound worker completed: '.$errors);
    $memory=json_decode($output,true,16,JSON_THROW_ON_ERROR);
    backupCheck($memory['bytes']>60000000 && $memory['peak']<=33554432,'Large file stays within 32 MiB process memory');
    echo 'Scoped backup archive: '.$checks.' checks passed; '.$memory['bytes'].'-byte stream, peak '.$memory['peak']." bytes.\n";
} finally { backupRemoveFixture($root); }
