<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Shared\Assessment\ImportWrites;
use CodingPanda\OjPlatform\Modules\JudgeDb\Contract\{JudgeCredentials,JudgeConnectionSettings,JudgeConnectionSettingsProvider,JudgeConnector};
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\Judge\MysqliProblemGateway;
use CodingPanda\OjPlatform\Modules\Problems\Domain\{ProblemDraft,ProblemVisibility};
use CodingPanda\OjPlatform\Modules\Contests\Application\ContestSaveCommand;
use CodingPanda\OjPlatform\Modules\Contests\Infrastructure\Judge\MysqliContestJudgeRepository;

function check(bool $condition,string $label):void { if (!$condition) throw new RuntimeException($label); }
$site=(string)getenv('OJ_SHARE_WP_DIR');
$port=(int)getenv('OJ_SHARE_DB_PORT');
$secret=(string)getenv('OJ_SHARE_DB_SECRET');
check($port>0 && $secret!=='' && is_file(dirname($site).'/.oj-share-fixture'),'A disposable local acceptance instance is required.');
$roots=['standard'=>'oj-integration-rebuild/oj-platform','judge0'=>'oj-platform-judge0'];
if (!isset($argv[1])) {
    foreach (array_keys($roots) as $variant) {
        $process=proc_open([PHP_BINARY,'-c',php_ini_loaded_file(),'-d','zend.exception_ignore_args=1',__FILE__,$variant],
            [0=>STDIN,1=>STDOUT,2=>STDERR],$pipes);
        check(is_resource($process) && proc_close($process)===0,$variant.' native database checks failed.');
    }
    exit;
}
check(isset($roots[$argv[1]]),'Unknown platform.');
$root=dirname(__DIR__,2).'/'.$roots[$argv[1]];
require $root.'/src/Kernel/Autoloader.php';
Autoloader::register($root);
$judge0=$argv[1]==='judge0';
$admin=new mysqli('127.0.0.1','root',$secret,'',$port);
$database='assessment_recovery_'.bin2hex(random_bytes(12));
$admin->query('CREATE DATABASE '.$database.' CHARACTER SET utf8mb4');
try {
    $creds=new JudgeCredentials('root',$secret);
    $settings=new JudgeConnectionSettings('127.0.0.1',$port,'jol',$creds,$creds,false,null);
    $provider=new class($settings) implements JudgeConnectionSettingsProvider {
        public function __construct(private JudgeConnectionSettings $settings) {}
        public function current():?JudgeConnectionSettings { return $this->settings; }
    };
    $connector=new class($database,$judge0) implements JudgeConnector {
        public function __construct(private string $database,private bool $judge0) {}
        public function write(JudgeConnectionSettings $settings):mysqli {
            $class=$this->judge0 ? \CodingPanda\OjPlatform\Modules\JudgeDb\Infrastructure\Judge0\LocalConnection::class : mysqli::class;
            $connection=new $class('127.0.0.1',$settings->writeCredentials()->username(),$settings->writeCredentials()->password(),$this->database,$settings->port());
            $connection->set_charset('utf8mb4'); return $connection;
        }
        public function read(JudgeConnectionSettings $settings):mysqli { return $this->write($settings); }
    };
    $db=$connector->write($settings);
    // MyISAM exercises a legacy judge where WordPress transaction rollback cannot undo a partially saved contest.
    $db->query("CREATE TABLE problem(problem_id INT PRIMARY KEY,title VARCHAR(240),description TEXT,input TEXT,output TEXT,sample_input TEXT,sample_output TEXT,hint TEXT,source TEXT,time_limit INT,memory_limit INT,spj CHAR(1),defunct CHAR(1),accepted INT DEFAULT 0,submit INT DEFAULT 0,bann TEXT,front TEXT,body TEXT,rear TEXT,langmask INT) ENGINE=MyISAM");
    $db->query("CREATE TABLE solution(solution_id INT PRIMARY KEY,problem_id INT,contest_id INT) ENGINE=MyISAM");
    $db->query("CREATE TABLE contest(contest_id INT PRIMARY KEY AUTO_INCREMENT,title VARCHAR(240),start_time DATETIME,end_time DATETIME,defunct CHAR(1),description TEXT,private INT,langmask INT,password VARCHAR(80),user_id VARCHAR(80)) ENGINE=MyISAM");
    $db->query("CREATE TABLE contest_problem(contest_id INT,problem_id INT,num INT) ENGINE=MyISAM");
    $problems=new MysqliProblemGateway($provider,$connector);
    $contests=new MysqliContestJudgeRepository($provider,$connector);
    ImportWrites::registerJudge('problem',$problems->recoverAssessmentImport(...));
    ImportWrites::registerJudge('contest',$contests->recoverAssessmentImport(...));
    $draft=new ProblemDraft('문제 원제목','본문','','','','','','',1,128,false,ProblemVisibility::Archived,'','','','',null);
    $original=$problems->createNext($draft)->value();
    $read=static fn(string $sql)=>$db->query($sql)->fetch_row()[0]??null;
    foreach ([true,false] as $committed) {
        $entries=[];
        ImportWrites::begin(static function(array $entry) use(&$entries):void {$entries[]=$entry;});
        try {
            $id=$problems->createNext($draft)->value();
            $command=new ContestSaveCommand(0,'대회 원제목','본문','2027-01-01 09:00:00','2027-01-01 10:00:00','private',null,'after_end','after_end',0,0,'none','sum','score',0,null,false,'show','none',[$id],[$id=>5],[],false);
            $cid=$contests->save($command,'teacher');
            $contests->setArchived($cid,true);
        } finally { ImportWrites::finish(); }
        check(count($entries)===2,'Both inserts must have durable intents.');
        check($read("SELECT title FROM problem WHERE problem_id=$id")===$entries[0]['marker'],'Problem insert was not marked.');
        check($read("SELECT title FROM contest WHERE contest_id=$cid")===$entries[1]['marker'],'Contest insert was not marked.');
        foreach (array_reverse($entries) as $entry) { ImportWrites::reconcile($entry,$committed); ImportWrites::reconcile($entry,$committed); }
        check($read("SELECT title FROM problem WHERE problem_id=$id")===($committed?'문제 원제목':null),'Problem rename/cleanup.');
        check($read("SELECT title FROM contest WHERE contest_id=$cid")===($committed?'대회 원제목':null),'Contest rename/cleanup.');
        check((int)$read("SELECT COUNT(*) FROM contest_problem WHERE contest_id=$cid")===($committed?1:0),'Contest mapping cleanup.');
        check($read("SELECT title FROM problem WHERE problem_id=$original")==='문제 원제목','Original with identical title changed.');
    }
    $db->close();
    echo $argv[1]." native MariaDB/MyISAM problem allocation and contest mapping, rollback, final title and idempotent cleanup passed.\n";
} finally {
    $admin->query('DROP DATABASE '.$database);
    $admin->close();
}
