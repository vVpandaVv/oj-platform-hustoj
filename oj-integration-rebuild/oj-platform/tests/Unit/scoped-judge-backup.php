<?php
declare(strict_types=1);
use CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress\{ScopedJudgeBackupCatalog as Catalog,ScopedBackupDatabase};
$root=dirname(__DIR__,2);require $root.'/src/Kernel/Autoloader.php';CodingPanda\OjPlatform\Kernel\Autoloader::register($root);
$checks=0;$check=static function(bool $ok,string $case)use(&$checks):void{if(!$ok)throw new RuntimeException($case);++$checks;};
$deny=static function(callable $call,string $case)use($check):void{try{$call();}catch(DomainException){$check(true,$case);return;}throw new RuntimeException($case);};
$ddl=[
    'problem'=>'problem_id INTEGER PRIMARY KEY,title TEXT,description TEXT,front TEXT,body TEXT,rear TEXT,spj INTEGER,defunct TEXT',
    'solution'=>'solution_id INTEGER PRIMARY KEY,problem_id INTEGER,user_id TEXT,contest_id INTEGER,result INTEGER,ip TEXT,judge0_plan TEXT,judge0_generation TEXT',
    'source_code'=>'solution_id INTEGER,source TEXT','source_code_user'=>'solution_id INTEGER,source TEXT',
    'compileinfo'=>'solution_id INTEGER,error TEXT','runtimeinfo'=>'solution_id INTEGER,error TEXT',
    'custominput'=>'solution_id INTEGER,input_text TEXT',
    'contest'=>'contest_id INTEGER PRIMARY KEY,title TEXT,description TEXT,password TEXT,user_id TEXT',
    'contest_problem'=>'contest_id INTEGER,problem_id INTEGER,num INTEGER',
];
foreach([''=>'HUSTOJ','judge0_'=>'Judge0'] as $prefix=>$backend){
    $pdo=new PDO('sqlite::memory:');$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);$names=$columns=[];
    foreach($ddl as $name=>$definition){$physical=$prefix.$name;$names[$name]=$physical;$pdo->exec('CREATE TABLE `'.$physical.'`('.$definition.')');$columns[$physical]=array_column($pdo->query('PRAGMA table_info(`'.$physical.'`)')->fetchAll(PDO::FETCH_ASSOC),'name');}
    foreach([[100,'내 문제','MY_PRIVATE'],[999,'다른 교사의 문제','FOREIGN_PRIVATE']] as [$id,$title,$body]){$stmt=$pdo->prepare('INSERT INTO `'.$names['problem'].'`(problem_id,title,body) VALUES(?,?,?)');$stmt->execute([$id,$title,$body]);}
    foreach([[101,999,'student-A',0],[202,999,'student-B',0],[303,100,'teacher',0],[404,100,'contest-A',7],[505,100,'contest-B',8]] as $row){
        $stmt=$pdo->prepare('INSERT INTO `'.$names['solution'].'`(solution_id,problem_id,user_id,contest_id,result,ip,judge0_plan,judge0_generation) VALUES(?,?,?,?,4,?,?,?)');$stmt->execute([...$row,'SENSITIVE_IP','WORKER_SECRET','LEASE_SECRET']);
        foreach(['source_code','source_code_user'] as $table)$pdo->exec('INSERT INTO `'.$names[$table].'` VALUES('.$row[0].',\'code-'.$row[0].'\')');
        $pdo->exec('INSERT INTO `'.$names['compileinfo'].'` VALUES('.$row[0].',\'compiler-'.$row[0].'\')');
    }
    $pdo->exec('INSERT INTO `'.$names['contest'].'` VALUES(7,\'내 대회\',\'description\',\'SECRET_PASSWORD\',\'teacher\'),(8,\'다른 학교 대회\',\'description\',\'OTHER_PASSWORD\',\'other\')');
    $pdo->exec('INSERT INTO `'.$names['contest_problem'].'` VALUES(7,100,0),(8,999,0)');
    $query=static function(array $scope)use($pdo):array{$stmt=$pdo->prepare('SELECT '.implode(',',array_map(ScopedBackupDatabase::identifier(...),$scope['projection'])).' FROM `'.$scope['table'].'` WHERE '.$scope['where']);$stmt->execute($scope['params']);return $stmt->fetchAll(PDO::FETCH_ASSOC);};
    foreach(['own','school','global'] as $mode){
        $plan=Catalog::plan(['mode'=>$mode,'submissionIds'=>['101'],'contestIds'=>['7'],'ownedProblemIds'=>['100']],'teacher',$names,$columns);
        $ids=array_map('intval',array_column($query($plan['tables']['solution']),'solution_id'));sort($ids);
        $expected=match($mode){'own'=>[101,303,404],'school'=>[101,404],default=>[101,202,303,404,505]};
        $check($ids===$expected,$backend.' '.$mode.' exports exact supervised/own contest scope');
        foreach(['source_code','source_code_user','compileinfo'] as $table){$id=array_map('intval',array_column($query($plan['tables'][$table]),'solution_id'));sort($id);$check($id===$expected,$backend.' '.$mode.' source and compiler records cannot cross scope');}
        $serialized='';foreach($plan['tables'] as $scope)$serialized.=json_encode($query($scope),JSON_THROW_ON_ERROR);
        foreach(['SENSITIVE_IP','WORKER_SECRET','LEASE_SECRET','SECRET_PASSWORD','OTHER_PASSWORD'] as $secret)$check(!str_contains($serialized,$secret),$backend.' never reads '.$secret);
        $check(count($query($plan['tables']['problem']))===($mode==='global'?2:1),$backend.' borrowed private problem stays outside scope');
        if($mode!=='global'){$anchor=$plan['anchors'][0];$stmt=$pdo->prepare($anchor['sql']);$stmt->execute($anchor['params']);$check($stmt->fetchColumn()===999,$backend.' referenced borrowed problem is explicit external anchor');}
    }
    $deny(fn()=>Catalog::plan(['mode'=>'own','submissionIds'=>['101) OR 1=1']],'teacher',$names,$columns),$backend.' injection ID denied');
    $bad=$columns;unset($bad[$names['source_code']]);$deny(fn()=>Catalog::plan(['mode'=>'global'],'teacher',$names,$bad),$backend.' missing source storage cannot produce partial success');
}
echo json_encode(['passed'=>true,'checks'=>$checks,'boundary'=>'Actual fixed judge selector with HUSTOJ/Judge0-shaped SQLite fixtures; no operational connection, account, source or grade.'],JSON_UNESCAPED_UNICODE|JSON_PRETTY_PRINT)."\n";
