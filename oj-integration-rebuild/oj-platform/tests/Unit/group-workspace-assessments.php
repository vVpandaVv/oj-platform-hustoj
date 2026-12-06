<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Modules\AdminConsole\Dashboard\AssessmentTodayDashboardProvider;
use CodingPanda\OjPlatform\Modules\AdminConsole\Domain\DashboardContext;
use CodingPanda\OjPlatform\Modules\Auth\Contract\UserIdentity;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccount;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\Auth\Infrastructure\WordPress\WordPressUserApiGateway;
use CodingPanda\OjPlatform\Modules\Groups\Application\GroupWorkspaceAssessments;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupContextAccess;
use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\WorkspaceAssessmentView;
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;

$root = dirname(__DIR__, 2);
require_once $root.'/src/Kernel/Autoloader.php';
Autoloader::register($root);
$count = 0;
$ok = static function (bool $test, string $why) use (&$count): void {
    if (!$test) { throw new RuntimeException($why); }
    ++$count;
};
function get_users(array $q): array {
    return array_map(static fn($id) => (object)['ID'=>$id, 'user_login'=>'student'.$id, 'display_name'=>'이름'.$id], $q['include']);
}
$groups = new class implements GroupContextAccess {
    public array $rosterReads = [], $failedGroups = [], $roster = [20,21];
    public int $membershipReads = 0;
    public function findById(int $groupId): ?LearningGroup {
        return LearningGroup::fromRow(['id'=>$groupId, 'name'=>'그룹'.$groupId, 'enabled'=>$groupId !== 4 ? 1 : 0,
            'deleted_at'=>$groupId === 5 ? '2026-01-01' : null, 'school_id'=>$groupId === 3 ? 2 : 1]);
    }
    public function canManage(int $userId, LearningGroup $group): bool { return $userId === 10 && $group->id() !== 3; }
    public function managedBy(int $userId): array { return array_map($this->findById(...), [1,2,3,4,5]); }
    public function learningBy(int $userId): array { return $this->managedBy($userId); }
    public function activeLearnerUserIds(int $groupId): array {
        $this->rosterReads[] = $groupId;
        if (in_array($groupId, $this->failedGroups, true)) { throw new RuntimeException('private DB failure'); }
        return in_array($groupId, [1,2], true) ? $this->roster : [];
    }
    public function isActiveMember(int $groupId, int $userId): bool {
        ++$this->membershipReads;
        return in_array($groupId, [1,2], true) && in_array($userId, [20,21], true);
    }
    public function relationOf(int $userId, LearningGroup $group): string { return $this->canManage($userId,$group) ? 'owner' : 'none'; }
};
$catalog = new class implements WorkspaceCatalog {
    public array $calls = [], $rows = [], $tools = ['lab'=>'코드랩','broken'=>'장애 도구'];
    public array $byProvider = [];
    public function providers(bool $teacher, bool $assessmentsOnly = false): array { return $this->tools; }
    public function query(string $provider, array $q, ?int &$sourceCount = null): array {
        $this->calls[] = [$provider,$q];
        if ($provider === 'broken') { throw new RuntimeException('sensitive internal details'); }
        $batch = array_slice($this->byProvider[$provider] ?? $this->rows, $q['offset'], $q['limit']);
        $sourceCount = count($batch);
        return array_values(array_filter($batch, static fn($r) => empty($r['inaccessible'])));
    }
};
$flags = new class implements FeatureFlags { public bool $enabled = true; public function isEnabled(string $featureKey): bool { return $this->enabled && $featureKey === 'groups'; } };
$clock = new class implements Clock { public function now(): DateTimeImmutable { return new DateTimeImmutable('2026-06-01 12:00:00', new DateTimeZone('Asia/Seoul')); } };
$accounts = new class implements CurrentAccountProvider {
    public int $id=20;
    public AccessStatus $status=AccessStatus::Active;
    public function current(): CurrentAccount {
        return new CurrentAccount(new UserIdentity($this->id,'wp'.$this->id,'','WP'),new UserProfile($this->id,null,null,$this->status,false));
    }
};
$feed = new GroupWorkspaceAssessments($catalog, $groups, $flags, new WordPressUserApiGateway(), $clock, $accounts);
$view = new WorkspaceAssessmentView($feed);
$provider = new AssessmentTodayDashboardProvider($feed);
$teacher = new DashboardContext(new UserIdentity(10,'teacher','','teacher'), $clock->now());
$base = ['group_id'=>1,'student_id'=>20,'state'=>'published','title'=>'=SUM(3)','url'=>'/oj-addons/lab/task','kind'=>'실습',
    'score'=>0,'max_score'=>10,'rubric'=>[['label'=>'구현','score'=>0,'max_score'=>5]],'metrics'=>[['label'=>'타수','value'=>125,'unit'=>'타/분']]];
$make = static fn(string $ref,array $fields=[]) => ['ref'=>$ref]+$fields+$base;
$catalog->rows = [
    $make('zero'), $make('review',['state'=>'draft','title'=>'비공개 평가','score'=>91,'rubric'=>[['label'=>'비밀','score'=>91]]]),
    $make('closed',['state'=>'not_submitted','due_at'=>'2026-06-01 11:59:59']),
    $make('today',['state'=>'not_started','due_at'=>'2026-06-01 19:00:00','group_id'=>2]),
    $make('other',['student_id'=>21,'title'=>'다른 학생']), $make('former',['student_id'=>22]),
    $make('foreign',['group_id'=>3]), $make('console',['url'=>'/oj-console/addons/lab/t']),
    $make('wrong',['url'=>'/oj-addons/other/t']), $make('escape',['url'=>'//example.invalid/oj-addons/lab']),
    $make('traverse',['url'=>'/oj-addons/lab/%2e%2e/other']), $make('unavailable',['state'=>'unavailable']),
];
$data = $feed->page(20,false,null,0,25);
$ok($catalog->calls[0][1] === ['scope'=>'assessments','actor_id'=>20,'teacher'=>false,'class_id'=>0,'group_ids'=>[1,2],'ref'=>'','offset'=>0,'limit'=>26], 'scope from current group relation, never client ids');
$index = array_column($data['rows'],null,'ref');
$ok(count($index) === 5 && !isset($index['other'],$index['console']), 'discard other students, groups, console paths and foreign URLs');
$ok($index['review']['state']==='submitted' && $index['review']['score']==='' && $index['review']['rubric']==='' && $index['review']['metrics']==='', 'unpublished grade, rubric and metrics removed');
$ok($index['zero']['score']==='0' && $index['zero']['rubric']==='구현: 0/5' && $index['zero']['metrics']==='타수: 125타/분','public zero is real; metrics are not grades');
$ok($index['closed']['task']==='마감 · 미완료' && str_contains($index['today']['deadline'],'오늘 마감') && $index['zero']['deadline']==='마감 없음','closed, today and undated use site-local time');
$ok($data['warnings']===['장애 도구'] && $index['unavailable']['score']==='', 'provider outage does not manufacture missing submissions or scores');
$studentHtml=$view->report($data,false,0,'/groups?assessment_view=all');
$ok(str_contains($studentHtml,'조회 불가') && !str_contains($studentHtml,'sensitive') && !str_contains($studentHtml,'다른 학생') && !str_contains($studentHtml,'비밀') && !str_contains($studentHtml,'assessment_excel'), 'private fields, peer, download controls and exceptions absent in learner view');
$ok(str_contains($view->studentToday(20),'/groups?assessment_view=all'), 'learner dashboard links to complete assessment report');
$ok(!$groups->rosterReads, 'student reads own membership only, never the group roster');
$n=count($catalog->calls);
$ok(!$feed->page(10,true,1,0,25)['enabled'],'cannot claim another current WP actor');
foreach ([[20,true,1],[10,true,3],[20,false,4],[20,false,5],[0,false,null],[77,false,1]] as [$who,$staff,$group]) {
    $accounts->id=max(1,$who);
    $ok(!$feed->page($who,$staff,$group,0,9)['enabled'],'reject wrong actor, school, disabled/deleted group, guest or inactive member');
}
$accounts->id=10; $accounts->status=AccessStatus::Suspended;
$ok(!$feed->page(10,true,1,0,25)['enabled'],'suspended teacher cannot inspect cached data');
$accounts->status=AccessStatus::Active;
$ok(count($catalog->calls)===$n,'unauthorized scopes make no provider query');
$staff=$feed->page(10,true,1,0,25);
$staffRows=array_column($staff['rows'],null,'ref');
$ok(isset($staffRows['other'],$staffRows['console']) && !isset($staffRows['former']) && !isset($staffRows['today']) && $staffRows['review']['task']==='평가 검토','teacher gets current roster only, scoped to one group');
$ok($staffRows['other']['student']==='이름21' && $staffRows['review']['score']==='91','names from WP actor directory, including authorized draft evidence');
$status=$feed->submissions(10,1,0,25);
$statusHtml=$view->submissionStatus($status,0,'/oj-console/groups/1/submissions');
$ok(!isset($status['matrixRoster']) && !array_intersect(['score','max','rubric','metrics','state','url'],array_keys($status['rows'][0]))
    && !str_contains($statusHtml,'비밀') && !str_contains($statusHtml,'91') && !str_contains($statusHtml,'assessment_excel'),
    'submission status removes grading data, provisional score sentinel, private evaluator link, and export');
$ok(!str_contains($view->report($staff,true,0,'/oj-console/groups/1/submissions',true),'assessment_excel'), 'failure blocks partial excel download');
try { $view->excel($staff); $ok(false,'must refuse incomplete export'); } catch (DomainException) { $ok(true,'failure refused'); }
$block=$provider->load($teacher);
$todo=$feed->teacherToday(10);
$ok(end($catalog->calls)[1]['view']==='teacher_today' && !in_array('published',array_column($todo['rows'],'state'),true)
    && !array_intersect(['student','score','rubric','metrics'],array_keys($todo['rows'][0])), 'teacher tasks omit directory names, grade details and already published work');
$ok($block && count($block->items())<=8 && in_array('전체 평가 활동 보기',array_map(fn($i)=>$i->title(),$block->items()),true), 'bounded teacher dashboard and full report link');
$saved=$catalog->rows;
$catalog->rows=[$make('shared',['student_id'=>20,'state'=>'not_submitted','title'=>'공통 배포']),
    $make('shared',['student_id'=>21,'state'=>'not_submitted','title'=>'공통 배포'])];
$activityItems=array_values(array_filter($provider->load($teacher)->items(),static fn($i)=>$i->title()==='공통 배포'));
$ok(count($activityItems)===1 && str_contains($activityItems[0]->description(),'제출 예정 2명'), 'teacher tasks aggregate authorized learners in the same deployment once');
$catalog->rows=$saved;
$catalog->tools=['lab'=>'코드랩'];
$staff=$feed->page(10,true,1,0,25);
$csv=$view->excel($staff);
$ok(str_contains($csv,"'=SUM(3)") && str_contains($csv,'이름21') && str_contains($csv,'구현: 0/5') && str_contains($csv,'미제출') && str_contains($csv,'조회 불가'), 'Excel neutralizes formulas and preserves zero, rubric, missing, outage and metrics');
$ok(str_contains($view->report($staff,true,0,'/oj-console/groups/1/submissions',true),'Excel 미리보기'), 'preview and export share the same cells');
$savedRows=$catalog->rows;
$groups->roster=range(20,59);
$catalog->rows=[];
foreach (['copyright','culture'] as $activity) {
    foreach ($groups->roster as $sid) {
        $catalog->rows[]=$make($activity,['title'=>$activity,'student_id'=>$sid,'state'=>'confirmed','score'=>$sid===20?0:8]);
    }
}
$catalog->calls=[];
$matrix=$feed->page(10,true,1,0,4);
$ok(count($catalog->calls)===1 && count($matrix['rows'])===80 && !$matrix['more'], 'one 100-row provider batch for 40 learners and two worksheets');
$matrixHtml=$view->report($matrix,true,0,'/groups/1',true);
$ok(substr_count($matrixHtml,'0/10점')===2 && substr_count($matrixHtml,'8/10점')===38
    && str_contains($matrixHtml,'copyright') && str_contains($matrixHtml,'culture'), 'teacher sees both deployment columns including confirmed zero');
$second=$feed->page(10,true,1,0,4,1);
$ok(count($second['matrixRoster']['students'])===20 && count($second['rows'])===80 && $view->excel($second)===$view->excel($matrix), 'next roster window and CSV retain both whole deployments');
// An entirely filtered source batch must not end traversal. Interleave the subsequent deployments.
$catalog->rows=array_fill(0,100,$make('denied',['inaccessible'=>true]));
foreach ($groups->roster as $sid) {
    foreach (['a','b','c','d','e'] as $activity) { $catalog->rows[]=$make($activity,['student_id'=>$sid]); }
}
$catalog->calls=[];
$firstPage=$feed->page(10,true,1,0,4);
$nextPage=$feed->page(10,true,1,1,4);
$ok($firstPage['more'] && !$nextPage['more'] && count($firstPage['rows'])===160 && count($nextPage['rows'])===40
    && array_unique(array_column($nextPage['rows'],'ref'))===['e'], 'deployment pages do not split students or stop at a filtered source page');
$groups->roster=[20,21]; $catalog->rows=$savedRows;
$catalog->tools['second-lab']='다른 표시 이름';
$url='/oj-console/addons/second-lab/tasks/42?view=grades#result';
$catalog->byProvider['second-lab']=[
    $make('second:1',['url'=>$url,'student_id'=>21]),
    $make('second:2',['url'=>$url,'group_id'=>2]),
    $make('second:3',['url'=>'/oj-console/addons/second-lab-copy/tasks/42']),
];
$before=$groups->membershipReads; $groups->rosterReads=[];
$multi=$feed->page(10,true,null,0,25); $byRef=array_column($multi['rows'],null,'ref');
$ok($groups->rosterReads===[1,2] && $groups->membershipReads===$before, 'one roster read per represented group across two providers, no per-student reads');
$ok($byRef['second:1']['url']===$url && !isset($byRef['second:3']), 'hyphenated manifest ID, not label or activity ref; original query/fragment retained, lookalike slug rejected');
$groups->failedGroups=[1]; $groups->rosterReads=[];
$failed=$feed->page(10,true,null,0,25);
$ok($groups->rosterReads===[1,2] && $failed['warnings']===['구성원 명단 · 그룹1']
    && array_unique(array_column($failed['rows'],'group_id'))===[2], 'failed roster read is not retried per provider, withholds only the affected group and warns');
$groups->failedGroups=[]; $catalog->tools=['lab'=>'코드랩'];
$catalog->rows=array_map(fn($i)=>$make('task'.$i),range(1,115));
$accounts->id=20;
$a=$feed->page(20,false,null,0,1000); $b=$feed->page(20,false,null,1,1000);
$ok($a['more'] && !$b['more'] && count($a['rows'])===99 && count($b['rows'])===16 && !array_intersect(array_column($a['rows'],'ref'),array_column($b['rows'],'ref')), 'bounded source pages plus lookahead, no lost or duplicate row');
$ok(end($catalog->calls)[1]['limit']===100 && end($catalog->calls)[1]['offset']===99,'maximum source limit 100');
$ok(str_contains($view->report($a,false,0,'/groups?assessment_view=all'),'assessment_page=1'),'all tasks reachable via next page');
$catalog->rows=array_map(fn($n)=>$make('later'.$n,['state'=>'not_started','title'=>'활동 '.$n,
    'due_at'=>$n===9 ? '2026-06-01 12:01:00' : '2026-12-01 18:00:00']),range(1,9));
$first=$view->studentToday(20);
$ok(end($catalog->calls)[1] === ['scope'=>'assessments','actor_id'=>20,'teacher'=>false,'class_id'=>0,
    'group_ids'=>[1,2],'ref'=>'','offset'=>0,'limit'=>9,'view'=>'today'], 'sample and authorization scope unchanged for old providers');
$ok(substr_count($first,'<li class="ojp-task-card"')===6, 'today shows six rows maximum after merging providers');
$ok(str_contains($first,'도구별 첫 페이지') && !str_contains($first,'활동 9') && str_contains($first,'내 평가 활동 모두 보기'),
    'earlier deadline on a later source page does not turn a bounded learner preview into a global deadline ranking');
$accounts->id=10; $sample=$provider->load($teacher);
$ok(str_contains($sample->description(),'도구별 첫 페이지') && !in_array('활동 9',array_map(fn($i)=>$i->title(),$sample->items()),true),'teacher preview also declares the sample boundary');
$all=$feed->page(10,true,null,1,8);
$ok(array_column($all['rows'],'ref')===['later9'] && str_contains($view->report($all,true,1,'/groups?assessment_view=review'),'도구별 2페이지'),'later activity reachable on the explicitly page-local report');
$accounts->id=20;
$catalog->rows=[
    $make('duplicate',['state'=>'submitted']), $make('duplicate',['state'=>'not_started']),
    $make('miss',['state'=>'unavailable']), $make('later',['state'=>'not_started','due_at'=>'2026-06-01 19:00:00']),
    $make('a',['student_id'=>21,'state'=>'not_started']), $make('b',['group_id'=>3,'state'=>'not_submitted']),
    $make('c',['url'=>'/oj-console/addons/lab/t','state'=>'not_started']), $make('d',['state'=>'confirmed']),
    $make('lookahead',['state'=>'not_started']),
];
$full=$feed->page(20,false,null,0,8);
$preview=$feed->studentToday(20);
$expected=array_filter($full['rows'], static fn($r)=>in_array($r['state'],['not_started','not_submitted','unavailable'],true));
$ok(array_column($preview['rows'],'ref')===array_column($expected,'ref') && array_column($expected,'ref')===['later','miss']
    && !array_key_exists('score',$preview['rows'][0]), 'preserve de-duplication, deadline order, unavailable, lookahead and identity boundaries');
$n=count($catalog->calls);
$ok(!$feed->studentToday(21)['enabled'] && count($catalog->calls)===$n, 'today cannot query for a different actor');
$catalog->tools=[]; $n=count($catalog->calls);
$ok($view->studentToday(20)==='','no providers: preserve student dashboard');
$accounts->id=10;
$ok($provider->load($teacher)===null && count($catalog->calls)===$n,'no providers: preserve teacher dashboard');
$catalog->tools=['lab'=>'코드랩']; $flags->enabled=false;
$ok($provider->load($teacher)===null && count($catalog->calls)===$n,'disabled groups feature: no teacher provider query');
$accounts->id=20;
$ok($view->studentToday(20)==='' && count($catalog->calls)===$n,'disabled groups feature: no student provider query');
echo "Group assessment workspace: {$count} checks passed.\n";
