<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\WordPress\{AssessmentImportJournal,AssessmentSharing};
use CodingPanda\OjPlatform\Shared\Assessment\ImportWrites;

require_once dirname(__DIR__,2).'/src/Shared/Assessment/ImportWrites.php';
require_once dirname(__DIR__,2).'/src/Kernel/WordPress/AssessmentImportJournal.php';
require_once dirname(__DIR__,2).'/src/Kernel/WordPress/AssessmentSharing.php';

const DAY_IN_SECONDS = 86400;
const ARRAY_A = 'ARRAY_A';
function add_action(string $name, callable $callback, int $priority=10, int $args=1): void { $GLOBALS['actions'][$name][]=$callback; }
function remove_action(string $name,callable $callback):void { foreach ($GLOBALS['actions'][$name]??[] as $i=>$fn) if ($fn===$callback) unset($GLOBALS['actions'][$name][$i]); }
function do_action(string $name,mixed ...$args):void { foreach ($GLOBALS['actions'][$name]??[] as $fn) $fn(...$args); }
function wp_upload_dir(...$args):array { return ['basedir'=>$GLOBALS['root']]; }
function wp_salt(string $scheme):string { return 'integration-secret-for-worker-restart'; }
function wp_next_scheduled(...$args):bool { return false; }
function wp_schedule_single_event(...$args):bool { return true; }
function wp_validate_redirect(string $value,string $default):string { return $value; }

function ensure(bool $condition,string $message):void { if (!$condition) throw new RuntimeException($message); }
function checkpoint(string $point):void {
    if (($GLOBALS['phase'] ?? '')!==$point) return;
    file_put_contents($GLOBALS['root'].'/ready',$point);
    for ($i=0;$i<300;$i++) { usleep(100000); }
    throw new RuntimeException('Test process was not terminated.');
}

final class RecoveryTestWpdb
{
    public string $options='options';
    public string $last_error='';
    public function __construct(public PDO $db) {}
    public function prepare(string $sql,string $key): string { return str_replace('%s',$this->db->quote($key),$sql); }
    public function query(string $sql):int|false {
        if ($sql==='START TRANSACTION') return (int)$this->db->beginTransaction();
        if ($sql==='ROLLBACK') return $this->db->inTransaction() ? (int)$this->db->rollBack() : 1;
        if ($sql==='COMMIT') { $this->db->commit(); checkpoint('committed'); return 1; }
        return $this->db->exec(str_replace(['INSERT INTO',' ON DUPLICATE KEY UPDATE option_name=VALUES(option_name)'],['INSERT OR IGNORE INTO',''],$sql));
    }
    public function get_row(string $sql,string $output):?array { $row=$this->db->query(str_replace(' FOR UPDATE','',$sql))->fetch(PDO::FETCH_ASSOC); return $row===false ? null : $row; }
    public function get_var(string $sql):?string { $row=$this->get_row($sql,ARRAY_A); return empty($row['option_value']) ? null : $row['option_value']; }
    public function update(string $table,array $value,array $where):int {
        $statement=$this->db->prepare('UPDATE options SET option_value=? WHERE option_name=?');
        $statement->execute([$value['option_value'],$where['option_name']]); return $statement->rowCount();
    }
}

function connections(string $root):void {
    $GLOBALS['root']=$root;
    $GLOBALS['wpdb']=new RecoveryTestWpdb(new PDO('sqlite:'.$root.'/wp.db'));
    $judge=new PDO('sqlite:'.$root.'/judge.db');
    $GLOBALS['judge']=$judge;
    ImportWrites::registerJudge('problem',static function(array $entry,bool $committed,?callable $file) use($judge):void {
        $row=$judge->query('SELECT title FROM problems WHERE id='.(int)$entry['id'])->fetchColumn();
        if ($row!==$entry['marker']) return;
        if ($file) { $file(); return; }
        $stmt=$judge->prepare($committed ? 'UPDATE problems SET title=? WHERE title=?' : 'DELETE FROM problems WHERE title=?');
        $stmt->execute($committed ? [$entry['title'],$entry['marker']] : [$entry['marker']]);
    });
}

function submit(string $key,string $digest):array {
    global $wpdb,$judge,$root;
    $provider=['import'=>static function() use($wpdb,$judge,$root):array {
        $wpdb->db->exec("INSERT INTO activities(title) VALUES('원본 복제')");
        $title=ImportWrites::judgeTitle('problem','실제 문제 제목',99,'local-judge');
        $judge->prepare('INSERT INTO problems (id,title) VALUES (99,?)')->execute([$title]);
        $bytes='private test data';
        $hash=hash('sha256',$bytes);
        ImportWrites::file($root.'/p99.in',$hash,false,99);
        file_put_contents($root.'/p99.in',$bytes);
        do_action('oj_assessment_share_plan_file',$root.'/asset.bin',$hash);
        file_put_contents($root.'/asset.bin',$bytes);
        do_action('oj_assessment_share_plan_file',$root.'/staging.part',$hash,true);
        file_put_contents($root.'/staging.part','part');
        checkpoint('pending');
        unlink($root.'/staging.part');
        return ['ref'=>'99','url'=>'/oj-console/problems/99/edit'];
    }];
    $method=new ReflectionMethod(AssessmentSharing::class,'restore');
    return $method->invoke(null,$key,$digest,17,$provider,['kind'=>'oj-problem','definition'=>[],'files'=>[]]);
}

$key='oj_share_receipt_'.hash('sha256','same-request');
$digest=hash('sha256','identical-archive');
if (($argv[1]??'')==='worker') {
    connections($argv[2]); $GLOBALS['phase']=$argv[3];
    submit($key,$digest); exit;
}

$base=sys_get_temp_dir().'/oj-recovery-test-'.bin2hex(random_bytes(10));
mkdir($base);
try {
    foreach (['pending','committed','reused-number'] as $case) {
        $dir=$base.'/'.$case;
        mkdir($dir);
        connections($dir);
        $wpdb->db->exec("CREATE TABLE options(option_name TEXT PRIMARY KEY, option_value TEXT, autoload TEXT); CREATE TABLE activities(title TEXT);");
        $judge->exec("CREATE TABLE problems(id INTEGER PRIMARY KEY,title TEXT); INSERT INTO problems VALUES(42,'기존 문제');");
        $run=proc_open([PHP_BINARY,'-n','-d','extension_dir='.ini_get('extension_dir'),'-d','extension=openssl','-d','extension=pdo_sqlite',
            'assessment-import-recovery.php','worker',$dir,$case==='committed'?'committed':'pending'],[0=>['pipe','r'],1=>['file',$dir.'/worker.log','a'],2=>['file',$dir.'/worker.log','a']],$pipes,__DIR__);
        ensure(is_resource($run),'Could not launch import worker.');
        fclose($pipes[0]);
        try {
            for ($wait=0;$wait<200 && !is_file($dir.'/ready') && proc_get_status($run)['running'];$wait++) { usleep(50000); clearstatcache(); }
            ensure(is_file($dir.'/ready'),'Worker failed: '.file_get_contents($dir.'/worker.log'));
            $journal=null;
            try { $journal=AssessmentImportJournal::open($key); } catch (RuntimeException) {}
            ensure($journal===null,'Concurrent recovery acquired an active import.');
        } finally { proc_terminate($run,9); proc_close($run); }
        if ($case==='reused-number') {
            $judge->exec("UPDATE problems SET title='다른 평가의 문제' WHERE id=99");
        }
        $journal=AssessmentImportJournal::open($key);
        try {
            try { $journal->recover(static function(): never { throw new RuntimeException('database unavailable'); }); }
            catch (RuntimeException $e) { ensure($e->getMessage()==='database unavailable','Unexpected recovery error'); }
            ensure(is_file($dir.'/p99.in') && is_file($dir.'/asset.bin'),'Unknown commit status discarded an import.');
            $journal->recover(static function($key) use($wpdb):?array {
                $receipt=$wpdb->get_var($wpdb->prepare('SELECT option_value FROM options WHERE option_name=%s',$key));
                return $receipt===null ? null : json_decode($receipt,true,flags:JSON_THROW_ON_ERROR);
            });
        } finally { $journal->close(); }
        ensure($judge->query('SELECT title FROM problems WHERE id=42')->fetchColumn()==='기존 문제','Original record changed.');
        ensure(!file_exists($dir.'/staging.part'),'Partially written temporary file survived recovery.');
        $row=$judge->query('SELECT title FROM problems WHERE id=99')->fetchColumn();
        if ($case==='reused-number') {
            ensure($row==='다른 평가의 문제' && is_file($dir.'/p99.in'),'Reused judge number lost its record or file.');
            continue;
        }
        ensure(($row==='실제 문제 제목')===($case==='committed'),'Recovered wrong external title.');
        ensure(is_file($dir.'/p99.in')===($case==='committed') && is_file($dir.'/asset.bin')===($case==='committed'),'Wrong recovered file set.');
        $first=submit($key,$digest);
        ensure($first===submit($key,$digest),'Retry did not return the original receipt.');
        ensure((int)$wpdb->db->query('SELECT COUNT(*) FROM activities')->fetchColumn()===1,'Duplicate or missing assessment.');
        ensure((int)$judge->query('SELECT COUNT(*) FROM problems')->fetchColumn()===2,'Duplicate or missing judge problem.');
        try { submit($key,hash('sha256','other-archive')); throw new RuntimeException('Different archive accepted.'); } catch (DomainException) {}
    }
    echo "Assessment recovery verified across terminated workers, lost commit acknowledgement, guarded files, reused judge numbers and idempotent retry.\n";
} finally {
    ImportWrites::registerJudge('problem',static function():void {});
    unset($GLOBALS['judge'],$GLOBALS['wpdb'],$judge,$wpdb,$journal);
    $files=new RecursiveIteratorIterator(new RecursiveDirectoryIterator($base,FilesystemIterator::SKIP_DOTS),RecursiveIteratorIterator::CHILD_FIRST);
    foreach ($files as $file) { if ($file->isDir()) rmdir($file->getPathname()); else unlink($file->getPathname()); }
    rmdir($base);
}
