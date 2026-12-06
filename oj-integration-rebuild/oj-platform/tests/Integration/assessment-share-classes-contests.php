<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\Classes\Application\{ClassAssessmentShare,ClassProblemAssessment,ClassSaveCommand,ClassService,ClassStaffPolicy};
use CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\WordPressClassRepository;
use CodingPanda\OjPlatform\Modules\Contests\Application\{ContestAssessmentShare,ContestJudgeRepository,ContestRankingCalculator,ContestService,ContestStaffPolicy,ContestStatisticsCalculator,ContestSaveCommand};
use CodingPanda\OjPlatform\Modules\Contests\Domain\{Contest,ContestProblem};

require dirname(__DIR__).'/Unit/learning-access.php';
require dirname(__DIR__).'/Unit/addon-ai-ledger.php';

function apply_filters(string $hook,mixed $value): mixed { return $hook==='oj_assessment_share_providers_v2' ? $GLOBALS['fixtureProviders'] : $value; }
function do_action(string $hook,mixed ...$args):void {}
$next=9000;
$fixtureProviders=['oj-problem'=>['can_import'=>static fn($actor)=>$actor===1,
    'export'=>static fn($actor,$ref)=>['definition'=>['schema'=>1,'title'=>'P'.$ref], 'files'=>['cases/1.in'=>(string)$ref]],
    'import'=>static function($actor,$data,$files) use (&$next) {
        learningAccessAssert($data['title']==='P'.$files['cases/1.in'],'Scoped file resolves to the correct problem');
        return ['ref'=>(string)++$next,'url'=>'/fixture'];
    }]];
$pdo=new PDO('sqlite::memory:');
$pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
$pdo->exec('CREATE TABLE classes (id INTEGER PRIMARY KEY AUTOINCREMENT, name, slug, description, visibility, approval_required, progress_visibility, enabled, starts_at, ends_at, password_hash, blockly_profile_key, created_at, updated_at, owner_user_id, deleted_at, school_id, workspace_revision INTEGER DEFAULT 0, workspace_sections, assessment_revision INTEGER DEFAULT 0, assessment_config)');
$pdo->exec('CREATE TABLE class_problem_links (id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, problem_id INTEGER, sort_order, is_visible, available_from, available_until, created_by_user_id, created_at, updated_at)');
$pdo->exec('CREATE TABLE class_instructors (id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, user_id, created_at, created_by_user_id)');
$pdo->exec('CREATE TABLE class_group_links (id INTEGER PRIMARY KEY AUTOINCREMENT, class_id INTEGER, group_id, created_at, created_by_user_id)');
$pdo->exec('ALTER TABLE class_instructors ADD status TEXT');
$pdo->exec('CREATE TABLE class_enrollments (id INTEGER PRIMARY KEY, class_id INTEGER, user_id INTEGER, status TEXT)');
$db=new LedgerDatabaseFixture($pdo);
$clock=new LearningAccessClock();
$users=new LearningAccessUsers();
$problems=new LearningAccessProblems();
$subs=new LearningAccessSubmissions();
$groups=new LearningAccessGroups(true);
$repo=new WordPressClassRepository($db,$clock);
$classes=new ClassService($repo,new ClassStaffPolicy($repo,$authorization),$users,$problems,$subs,$groups,$clock);
$grade=new ClassProblemAssessment($db,$classes,$repo,$subs,$users,$clock);
$cmd=new ClassSaveCommand(0,'문제 풀이','assess','첫 수업','private','private',false,null,null,null,null,[],[],[1000,1001]);
$hasBlocks=method_exists($cmd,'withBlocks');
if ($hasBlocks) {
    $fixtureProviders['reading-fixture']=[
        'workspace_provider'=>'reader','from_workspace'=>static fn(int $actor,string $ref)=>$ref==='rc:lesson:13' ? '13' : null,
        'to_workspace'=>static fn(int $actor,array $result)=>'rc:lesson:'.$result['ref'],'can_import'=>static fn(int $actor)=>$actor===1,
        'export'=>static fn(int $actor,string $ref)=>['definition'=>['title'=>'레슨 원본'],'files'=>['figure.png'=>'figure-bytes']],
        'import'=>static function(int $actor,array $data,array $files):array {
            learningAccessAssert($files===['figure.png'=>'figure-bytes'],'Activity receives its own media');
            return ['ref'=>'301'];
        }];
    $cmd=$cmd->withBlocks(0,[['type'=>'unit','title'=>'디지털문화','items'=>[]],
        ['type'=>'problems','title'=>'적용','items'=>[['problem'=>1001]]],
        ['type'=>'activity','title'=>'읽기','items'=>[['provider'=>'reader','ref'=>'rc:lesson:13']]]]);
}
$course=$classes->save(1,$cmd);
$rubric=['mode'=>'whole','criteria'=>[['name'=>'적용','problems'=>[1000,1001],
    'levels'=>[['min'=>0,'max'=>0,'score'=>2,'label'=>'시작'],['min'=>1,'max'=>2,'score'=>5,'label'=>'확인']]]],'practice'=>[]];
$grade->save(1,$course,0,$rubric,'','',false);
$share=(new ClassAssessmentShare($classes,$grade,static fn($op)=>$op()))->providers([])['oj-class'];
$file=$share['export'](1,(string)$course);
$copy=$share['import'](1,$file['definition'],$file['files']);
$cid=(int)$copy['ref'];
$new=$grade->exportDefinition(1,$cid);
if ($hasBlocks) {
    $blocks=$classes->findManaged($cid,1)->workspaceSections();
    learningAccessAssert($blocks[1]['items'][0]['problem']===9002 && $blocks[2]['items'][0]===['provider'=>'reader','ref'=>'rc:lesson:301'],
        'Course block order and both native and external references remap');
}
learningAccessAssert($cid!==$course && $new['criteria'][0]['problems']===[9001,9002]
    && $new['criteria'][0]['levels']===$grade->exportDefinition(1,$course)['criteria'][0]['levels'],
    'Private new class restores identical rubric with two fresh problem references');
learningAccessAssert(!$classes->findManaged($cid,1)->isEnabled() && $classes->participantUserIds($cid)===[],'No learners or active class');

$judge=new class implements ContestJudgeRepository {
    public array $items=[];
    public array $links=[];
    public function find(int $id):?Contest{return $this->items[$id]??null;}
    public function all():array{return array_values($this->items);}
    public function problems(int $id):array{return $this->links[$id]??[];}
    public function save(ContestSaveCommand $c,string $login):int {
        $id=$c->contestId() ?: count($this->items)+20;
        $this->items[$id]=new Contest($id,$c->title(),$c->description(),$c->startsAt(),$c->endsAt(),false,$c->visibility()!=='public');
        $this->links[$id]=[];
        foreach ($c->problemIds() as $i=>$p) { $this->links[$id][]=new ContestProblem($p,$i,$c->problemScores()[$p]); }
        return $id;
    }
    public function setArchived(int $id,bool $state):void{
        $c=$this->items[$id]; $this->items[$id]=new Contest($id,$c->title(),$c->description(),$c->startsAt(),$c->endsAt(),$state,$c->isPrivate());
    }
    public function remove(int $id):void{unset($this->items[$id],$this->links[$id]);}
};
$platform=new LearningAccessContestPlatform();
$contests=new ContestService($judge,$platform,new ContestStaffPolicy($platform,$authorization),$users,$problems,$subs,
    new ContestRankingCalculator(),new ContestStatisticsCalculator(),$clock,$groups);
$id=100;
$judge->items[$id]=new Contest($id,'설계 대회','설명','2026-06-01 09:00:00','2026-06-01 10:30:00',false,false);
$judge->links[$id]=[new ContestProblem(1000,0,30.0),new ContestProblem(1001,1,70.0)];
$platform->settings[$id]=learningAccessContestSettings($id,['wrong_penalty_points'=>7]);
$share=(new ContestAssessmentShare($contests,$judge,static fn($op)=>$op(),$clock,static fn($id)=>'admin'))->providers([])['oj-contest'];
$file=$share['export'](1,(string)$id);
$copy=$share['import'](1,$file['definition'],$file['files']);
$c=$contests->findManaged((int)$copy['ref'],1);
learningAccessAssert($c->id()!==$id && $c->isArchived() && $c->isPrivate(),'Contest restores as a new archived, private record');
learningAccessAssert($contests->settings($c->id())->wrongPenaltyPoints()===$contests->settings($id)->wrongPenaltyPoints(),'Penalty survives');
learningAccessAssert(array_column($file['definition']['items'],'score')===array_map(static fn($p)=>$p->score(),$contests->problems($c->id())),'Contest per-problem score survives');
echo "Native class and contest sharing passed.\n";
