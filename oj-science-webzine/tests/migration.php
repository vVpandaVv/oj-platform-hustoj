<?php
declare(strict_types=1);
// Included after the native WordPress fixture; only its disposable site tables are changed.
use CodingPanda\ScienceWebzine\{Installer,LegacyImport,Schema,WordPressStorage};

$work=getenv('OJ_WEBZINE_TEST_WORK');$python=getenv('PYTHON_BINARY');
requireOk(is_string($python)&&is_file($python),'Migration fixture requires PYTHON_BINARY.');
$tableRows=[];
foreach(Schema::TABLES as $table){$query=$database->prepare('SELECT * FROM '.$table);$query->execute();$tableRows[$table]=$query->fetchAll();}
// Ensure every table is exercised, including pending work and byte-exact legacy jobs.
$tableRows['webzine_feed_preferences']=[['school'=>7,'choices'=>'["msit","nist"]']];
$tableRows['webzine_feed_health']=[['school'=>7,'source'=>'nist','checked'=>1800000000,'status'=>'ok','items'=>2]];
$event=hash('sha256','event');
$tableRows['webzine_feed_items']=[['id'=>4,'school'=>7,'issue'=>'2026-11','event'=>$event,'digest'=>hash('sha256','old'),'observed'=>1,'payload'=>'{"published":"2026-11-01T00:00:00Z","title":"첫 자료"}'],['id'=>9,'school'=>7,'issue'=>'2026-11','event'=>$event,'digest'=>hash('sha256','new'),'observed'=>2,'payload'=>'{"published":"2026-11-02T00:00:00Z","title":"수정 자료"}']];
$tableRows['webzine_pulse_slots']=[['school'=>7,'slot'=>'collect:2026-11-02','state'=>'blocked','reason'=>'feed_http_failed','attempts'=>2,'touched'=>1800000000]];
$tableRows['webzine_working_drafts']=[['school'=>7,'issue'=>'2026-11','digest'=>hash('sha256','draft'),'state'=>'started','created'=>1800000000,'payload'=>'{"status":"started"}']];
$tableRows['webzine_month_jobs']=[['school'=>7,'issue'=>'2026-11','kind'=>'publish','ran_at'=>1800000000]];
$jobRaw="{\r\n  \"sources\": {}, \"articles\": [], \"note\": \"한글 ' ? %\"\r\n}\r\n";
$jobDigest=hash('sha256',$jobRaw);$oldReceipt=hash('sha256',json_encode(['7','2026-11','synthetic-editor','ollama',$jobDigest],JSON_THROW_ON_ERROR));
$receiptResult=['revision'=>2,'hash'=>hash('sha256','legacy-result')];
$tableRows['webzine_job_inputs']=[['issue'=>'2026-11','payload'=>$jobRaw,'created'=>1800000000]];
$tableRows['webzine_job_receipts']=[['receipt'=>$oldReceipt,'state'=>'ready','payload'=>json_encode($receiptResult,JSON_THROW_ON_ERROR),'created'=>1800000000],['receipt'=>hash('sha256','pending-legacy'),'state'=>'started','payload'=>'{"status":"started"}','created'=>1800000000]];
$source=$work.'/legacy-source.json';$legacy=$work.'/legacy';$export=$work.'/legacy-export.json';
file_put_contents($source,json_encode(['tables'=>$tableRows],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
$run=static function(array $args):array{
    $process=proc_open($args,[0=>['pipe','r'],1=>['pipe','w'],2=>['pipe','w']],$pipes);requireOk(is_resource($process),'Cannot run offline migration.');fclose($pipes[0]);$out=stream_get_contents($pipes[1]);$err=stream_get_contents($pipes[2]);fclose($pipes[1]);fclose($pipes[2]);return [proc_close($process),$out,$err];
};
[$exit,$out,$err]=$run([$python,__DIR__.'/legacy-fixture.py',$source,$legacy]);requireOk($exit===0,'Cannot build legacy fixture: '.$err);
[$exit,$out,$err]=$run([$python,dirname(__DIR__).'/resources/migration/export_sqlite.py',$legacy,$export]);requireOk($exit===0,'Offline export failed: '.$err);
$exportHash=hash_file('sha256',$export);$sqliteHash=hash_file('sha256',$legacy.'/issues.sqlite');
[$exit]=$run([$python,dirname(__DIR__).'/resources/migration/export_sqlite.py',$legacy,$export]);requireOk($exit!==0&&hash_file('sha256',$export)===$exportHash,'Exporter overwrote private export.');
foreach(Schema::TABLES as $table)$database->exec('DELETE FROM '.$table);
delete_option(Installer::BACKEND_OPTION);delete_option(Installer::IMPORT_OPTION);
$setup=get_option(Installer::OPTION,[]);$setup['OJ_WEBZINE_STORAGE']=$work.'/missing-legacy-mount';update_option(Installer::OPTION,$setup,false);Installer::install();
requireOk(Installer::migrationPending(),'Missing legacy mount was treated as a new site.');
if(($preview=getenv('OJ_WEBZINE_TEST_PREVIEW'))&&is_dir($preview))file_put_contents($preview.'/setup-migration-fragment.html',\CodingPanda\ScienceWebzine\Settings::form((int)get_current_user_id()));
expectWp('legacy_migration_required',fn()=>WordPressStorage::job('2026-11'));
expectWp('legacy_migration_required',fn()=>WordPressStorage::locked(static fn()=>null));
// A duplicate late in the import must roll back tables inserted earlier.
$broken=json_decode(file_get_contents($export),true,64,JSON_THROW_ON_ERROR);$broken['tables']['webzine_job_inputs'][]=$broken['tables']['webzine_job_inputs'][0];
$badFile=$work.'/duplicate-export.json';file_put_contents($badFile,json_encode($broken,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
expectWp('database_conflict',fn()=>LegacyImport::run($badFile));
$database->migration(static function()use($database):void{foreach(Schema::TABLES as $table){$q=$database->prepare('SELECT COUNT(*) FROM '.$table);$q->execute();requireOk((int)$q->fetchColumn()===0,'Failed import left rows in '.$table);}});
requireOk(Installer::migrationPending()&&get_option(Installer::IMPORT_OPTION)===false,'Failed import opened runtime or wrote success marker.');
$result=LegacyImport::run($export);requireOk($result['status']==='imported'&&count($result['counts'])===11&&!Installer::migrationPending()&&get_option(Installer::BACKEND_OPTION)==='wordpress','Import did not atomically activate WordPress DB.');
foreach(Schema::TABLES as $table)requireOk($result['counts'][$table]===count($tableRows[$table]),'Import count mismatch in '.$table);
requireOk(WordPressStorage::job('2026-11')['digest']===$jobDigest&&WordPressStorage::receipt($oldReceipt)===$receiptResult,'Old job bytes/receipt identity changed.');
requireOk(WordPressStorage::receipt(hash('sha256','pending-legacy'))===['status'=>'started'],'Uncertain legacy receipt was reset.');
requireOk(LegacyImport::run($export)['status']==='already_imported','Same import was not idempotent.');
expectWp('legacy_target_not_empty',fn()=>LegacyImport::run($badFile));
requireOk(hash_file('sha256',$legacy.'/issues.sqlite')===$sqliteHash&&is_file($legacy.'/job-2026-11.json')&&hash_file('sha256',$export)===$exportHash,'Legacy originals changed.');
echo "PASS: offline SQLite export, eleven-table verified import, rollback, missing-mount blocking, original job/receipt identity, idempotency and source retention without PHP SQLite.\n";
