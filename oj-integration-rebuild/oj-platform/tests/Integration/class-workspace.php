<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassWorkspace;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\Console\ClassManagementPageHandler;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceCatalog;
use CodingPanda\OjPlatform\Shared\Learning\WorkspaceSelectionDenied;
use CodingPanda\OjPlatform\Ui\Component\PaginationView;

require dirname(__DIR__) . '/Fixtures/class-workspace-ui.php';
$save = static function (int $rev, array $patch, bool $ok=true, int $actor=3) use ($post,$ui): void {
    $ui->user=$actor;
    $result=$post->handle(new HttpRequest('POST','/action',[],$patch + ['class_id'=>'205','workspace_edit'=>'1',
        'workspace_revision'=>(string)$rev,'nonce'=>'fixture']))->body();
    d013Check($result === ($ok ? 'classes.workspace_saved' : 'classes.save_failed'), 'Actual POST must return the expected save result: '.$result);
};
$legacy = $view(5);
d013Check($catalog->queries === [] && str_contains($legacy,'/submit/301?class_id=205'), 'Untouched class is unchanged; no catalog call.');
$submissionChecks = static function () use ($classes): void {
    $classes->validateSubmission(5,205,301);
    $classes->validateSubmission(5,205,304);
    foreach ([302,303,999] as $id) {
        d013Fails(fn () => $classes->validateSubmission(5,205,$id),'공개된 문제','Hidden, scheduled and unlinked problems stay closed.');
    }
    d013Fails(fn () => $classes->validateSubmission(6,205,301),'수업 참여자','A nonparticipant cannot submit.');
};
$submissionChecks();
$ui->user=3;
$picker=$editor(['group_ids'=>[102],'teacher'=>'0']);
d013Check(str_contains($picker,'type="checkbox" name="refs[]"') && str_contains($picker,'aria-label="자료 제공 도구"') && substr_count($picker,'value="r1"')===1 && !str_contains($picker,'value="foreign"'), 'Distinct activity checkboxes and live provider links respect school scope.');
d013Check($catalog->queries[0]['group_ids']===[101,103] && $catalog->queries[0]['actor_id']===3 && $catalog->queries[0]['teacher'], 'Both saved in-school groups, never request IDs.');
$editor(['page'=>'2']);
d013Check(end($catalog->queries)['offset']===20 && end($catalog->queries)['limit']===20,'Picker pages at source.');

$paged = new class implements WorkspaceCatalog {
    public int $total = 25;
    public array $omit = [1], $foreign = [];
    public ?array $visiblePages = null;
    public array $windows = [];
    public ?Throwable $error = null;
    public bool $discoveryBroken = false;
    public function providers(bool $teacher, bool $assessmentsOnly = false): array {
        if ($this->discoveryBroken) { throw new RuntimeException('private discovery detail'); }
        return ['studio' => '실습'];
    }
    public function query(string $provider, array $q, ?int &$sourceCount = null): array {
        if ($this->error) { throw $this->error; }
        $rows = [];
        $sourceCount = max(0, min($this->total - $q['offset'], $q['limit']));
        $this->windows[] = $at = intdiv($q['offset'],$q['limit']) + 1;
        if ($this->visiblePages !== null && !in_array($at, $this->visiblePages, true)) return [];
        for ($n = $q['offset']; $n < $q['offset'] + $sourceCount; ++$n) {
            if (in_array($n, $this->omit, true)) { continue; } // Already filtered by the catalog.
            $rows[] = ['ref'=>'item:'.$n, 'kind'=>'자료', 'title'=>'자료 '.$n, 'url'=>'/items/'.$n,
                'group_id'=>in_array($n, $this->foreign, true) ? 102 : 0];
        }
        return $rows;
    }
};
$loggedFailures = [];
$logger = static function (string $trace, Throwable $error) use (&$loggedFailures): void { $loggedFailures[$trace] = $error; };
$pickerHandler = new ClassManagementPageHandler($ui,$ui,$classes,$ui,$ui,$html,$ui,new PaginationView(),
    workspace:new ClassWorkspace($classes,$store,$paged,$logger));
$getPicker = static fn (array $query) => $pickerHandler->handle($route('console.classes.edit','console',205),
    new HttpRequest('GET','/edit',$query));
$jsonPage = static function (int $page = 1, int $expected = 200, string $scan = '') use ($getPicker): array {
    $response = $getPicker(['class_picker'=>'1','provider'=>'studio','page'=>(string)$page,'scan'=>$scan]);
    d013Check($response->status() === $expected && $response->headers()['Cache-Control'] === 'private, no-store',
        'Private picker response has expected HTTP status.');
    return json_decode($response->body(), true, flags: JSON_THROW_ON_ERROR);
};
$oldPage = static fn (int $page) => $getPicker(['workspace'=>'1','provider'=>'studio','page'=>(string)$page])->body();
$first = $jsonPage();
d013Check(count($first['choices']) === 19 && $first['next_page'] === 2 && count($jsonPage(2)['choices']) === 5,
    'A filtered row is not the end of the source.');
$paged->total = 20; $paged->omit = [];
d013Check(!$jsonPage()['more'] && !str_contains($oldPage(1), '>다음</a>'), 'Exactly twenty items have no empty next page.');
$paged->total = 46; $paged->omit = range(20,29); $paged->foreign = range(30,39);
d013Check($jsonPage()['next_page'] === 3 && $jsonPage(3)['previous_page'] === 1
    && array_column($jsonPage(2)['choices'],'ref') === array_map(static fn ($i) => 'item:'.$i, range(40,45)),
    'Both catalog and local filters apply during lookahead, even across an entirely filtered window.');
d013Check(str_contains($oldPage(1), 'page=3#catalog">다음') && str_contains($oldPage(3), 'page=1#catalog">이전')
    && !str_contains($oldPage(2), 'value="item:30"'), 'Legacy navigation skips the same hidden window in both directions.');
$paged->total = 40;
d013Check(!$jsonPage()['more'], 'An entirely filtered tail is not a next page.');
$paged->omit = range(0,39);
d013Check($jsonPage()['status'] === 'empty' && !str_contains($oldPage(1), '추적 ID'), 'All hidden looks like no material.');
$paged->total = 2000000; $paged->visiblePages = [];
$bounded = static function (int $page, string $scan = '') use ($paged,$jsonPage): array {
    $paged->windows = [];
    $result = $jsonPage($page,200,$scan);
    d013Check(count($paged->windows) <= 8 && count(array_unique($paged->windows)) === count($paged->windows),
        'Forward and backward probes share one eight-window budget, with no duplicate reads.');
    return $result;
};
$gap = $bounded(1);
d013Check($paged->windows === range(1,8) && $gap['status'] === 'range' && $gap['choices'] === []
    && !$gap['more'] && $gap['next_page'] === null && $gap['next_range'] === 9, 'Long invisible catalog returns the first unexamined window, not a promised next page.');
$middle = $bounded($gap['next_range']);
d013Check($paged->windows === range(9,16) && $middle['next_range'] === 17 && $middle['previous_page'] === null
    && $middle['previous_range'] === 8, 'Contiguous search slices advance without re-reading or skipping hidden rows.');
$end = $bounded(100000);
d013Check($end['next_range'] === null && $end['previous_range'] === 99992 && count($paged->windows) === 8,
    'Deep backward lookaround also stops at the shared budget.');
$legacyGap = $oldPage(9);
d013Check(str_contains($legacyGap,'page=17#catalog">다음 범위 확인') && str_contains($legacyGap,'page=8&amp;scan=backward#catalog">이전 범위 확인')
    && str_contains($legacyGap,'이 범위에는') && !str_contains($legacyGap,'>다음</a>'), 'Legacy picker distinguishes both search ranges from verified links.');
$paged->omit = []; $paged->visiblePages = [1,20];
$found = $bounded($middle['next_range']);
d013Check($found['page'] === 20 && $found['choices'][0]['ref'] === 'item:380' && $found['next_page'] === null
    && $found['next_range'] === 25, 'A later visible page is returned without promising another visible page.');
$back = $bounded($found['previous_range'],'backward');
d013Check($paged->windows === range(16,9) && !$back['choices'] && $back['previous_range'] === 8,
    'An unverified previous range is actually scanned in reverse.');
$home = $bounded($back['previous_range'],'backward');
d013Check($home['page'] === 1 && $home['choices'][0]['ref'] === 'item:0' && $home['previous_range'] === null,
    'Reverse continuation recovers the earlier visible page without skipping or looping.');
$paged->visiblePages = null;
$paged->total = 0;
$stale = $bounded(100000);
d013Check($paged->windows === [100000] && $stale['first_page'] === 1 && $stale['previous_page'] === null,
    'An out-of-range bookmark can restart without pretending the first page is known to contain rows.');
d013Check($jsonPage()['status'] === 'empty' && str_contains($oldPage(1),'선택할 자료가 없습니다.')
    && !str_contains($oldPage(1),'다시 조회'), 'Real empty catalog shows creation/group guidance, no retry.');
$paged->error = new WorkspaceSelectionDenied('private denial detail');
$denied = $jsonPage(1,403); $oldDenied = $oldPage(1);
d013Check($denied['status'] === 'denied' && $denied['choices'] === [] && !isset($denied['trace_id'])
    && str_contains($oldDenied,'권한을 요청') && !str_contains($oldDenied,'다시 조회') && !str_contains($oldDenied,'private') && !$loggedFailures,
    'Teacher selection denial does not expose data or suggest retry.');
$paged->error = new RuntimeException('private provider detail');
$failed = $jsonPage(3,503); $oldFailed = $oldPage(3);
d013Check($failed['status'] === 'unavailable' && preg_match('/^[0-9a-f]{16}$/D',$failed['trace_id'])
    && ($loggedFailures[$failed['trace_id']] ?? null) === $paged->error
    && !str_contains(json_encode($failed),'private provider') && !str_contains($oldFailed,'private provider')
    && str_contains($oldFailed,'추적 ID: ') && str_contains($oldFailed,'provider=studio&amp;page=3#catalog">다시 조회'),
    'Provider failure exposes only an opaque trace and retry on the same provider/page.');
$paged->error = null; $paged->total = 46; $paged->omit = range(0,39);
d013Check(count($jsonPage(3)['choices']) === 6, 'Retry reaches the recovered provider at the requested offset.');
$paged->discoveryBroken = true;
d013Check($jsonPage(1,503)['status'] === 'unavailable' && str_contains($oldPage(1),'다시 조회')
    && str_contains($getPicker([])->body(),'추적 ID: '), 'Discovery failure is actionable even before a tool can be selected.');
$paged->discoveryBroken = false;
d013Check(str_contains($getPicker(['workspace'=>'1','provider'=>''])->body(), 'value="item:40"'),
    'Retry after initial discovery failure selects the first recovered tool and skips hidden leading windows.');
$save(0,['new_title'=>'첫 단원','nonce'=>'invalid'],false);
$save(0,['new_title'=>'첫 단원'],false,9);
foreach ([['refs'=>['foreign']],['refs'=>['wrong-ref']],['refs'=>['bad-url']],['problems'=>[999]],['new_title'=>'<b>단원</b>']] as $bad) {
    $save(0,$bad+['new_title'=>'첫 단원','provider'=>'studio','group_ids'=>[102]],false);
}
$save(0,['new_title'=>'첫 단원','problems'=>[301,302,303],'provider'=>'studio','refs'=>['r1','r2','r1'],'url'=>'/forged','group_ids'=>[102]]);
$snap=fn () => $repository->find(205)->workspaceSections();
$expected=[['problem'=>301],['problem'=>302],['problem'=>303],['provider'=>'studio','ref'=>'r1'],['provider'=>'studio','ref'=>'r2']];
d013Check($snap()===[['title'=>'첫 단원','items'=>$expected]], 'Store only authorized stable references, once, without link metadata.');
$save(1,['new_title'=>'둘째 단원','provider'=>'other','refs'=>['r1']]);
$save(1,['sections'=>[['remove'=>'1']]],false);
d013Check(!$store->saveSections(205,1,[]), 'Database must atomically reject a stale revision.');
$student=$view(5);
d013Check(str_contains($student,'/one/studio/r1') && str_contains($student,'/one/other/r1') && !str_contains($student,'/studio/r2'), 'Same ref in distinct providers; student only sees own groups.');
d013Check(!str_contains($student,'/302') && !str_contains($student,'/303') && substr_count($student,'/submit/301?class_id=205')===1 && !str_contains($student,'/submit/304?class_id=205')
    && str_contains($view(5,205,['type'=>'problems']),'/submit/304?class_id=205'), 'Keep unbundled rows in the original problem list, not the outline.');
$prior=count($catalog->queries);
d013Check(!str_contains($view(6),'첫 단원') && count($catalog->queries)===$prior, 'Another school cannot even query the catalog from this class.');
$catalog->on=false;
$ui->user=3;
d013Check(str_contains($editor(),'사용할 수 없는 자료'), 'Teacher sees unavailable placeholders.');
$save(2,['sections'=>[0=>['title'=>'고친 단원','order'=>'2','items'=>[3=>['order'=>'6'],4=>['order'=>'5']]],1=>['order'=>'1']]]);
$offline=$snap();
d013Check(array_column($offline,'title')===['둘째 단원','고친 단원'] && array_slice($offline[1]['items'],3)===[$expected[4],$expected[3]], 'Real edit and save with provider OFF preserves references and new order.');
d013Check(!str_contains($view(5),'둘째 단원') && !str_contains($view(5),'studio') && !str_contains($view(5),'사용할 수 없는 자료'), 'No inaccessible material, identifier, empty section or placeholder for students.');
$catalog->on=true;
$catalog->version='two';
$restored=$view(5);
d013Check(strpos($restored,'/two/other/r1') < strpos($restored,'/two/studio/r1') && !str_contains($restored,'/one/'), 'Re-enabled material resolves to current link in edited order.');
$catalog->broken=true;
d013Check(!str_contains($view(5),'studio') && !str_contains($view(3),'studio'),'A throwing provider exposes no ref in either public view.');
$catalog->broken=false;
$pdo->exec('DELETE FROM group_memberships WHERE user_id=5');
d013Check(!str_contains($view(5),'고친 단원'), 'Revoked class membership removes access.');
d013Check($pdo->query('SELECT * FROM class_problem_links')->fetchAll()===$originalLinks,'Workspace POST never rewrites problem publication or order.');
$save(3,['sections'=>[['remove'=>'1'],['remove'=>'1']]]);
d013Check($snap()===[], 'Explicit section removal restores the default layout.');
$pdo->exec("INSERT INTO group_memberships(group_id,user_id,status) VALUES (101,5,'active')");
$save(4,['provider'=>'studio','refs'=>['r1'],'problems'=>[301]]);
$save(5,['problems'=>[304]]);
$loose=$snap();
d013Check($loose===[['title'=>'','items'=>[['problem'=>301],['provider'=>'studio','ref'=>'r1'],['problem'=>304]]]], 'Loose problem bundles and activities need no section title; additional loose items append.');
$loosePage=$view(5);
d013Check(str_contains($loosePage,'/two/studio/r1') && str_contains($loosePage,'/submit/304?class_id=205')
    && !str_contains($loosePage,'단원 없는 자료') && !str_contains($loosePage,'<h2></h2>'), 'Group-only access to ordered loose content without a fabricated heading.');
$ui->user=3;
$catalog->on=false;
$settings=$post->handle(new HttpRequest('POST','/action',[],['nonce'=>'fixture','class_id'=>'205','name'=>'고친 수업',
    'slug'=>'a-group-only','visibility'=>'group_only','enabled'=>'1','group_ids'=>[101,103],
    'class_problem_ids'=>[301,302,303,304]]))->body();
d013Check($settings==='classes.saved' && $repository->find(205)->name()==='고친 수업', 'Standard class settings POST still saves while the provider is inactive.');
d013Check($snap()===$loose && $repository->find(205)->workspaceRevision()===6, 'Standard class save does not touch loose layout or its revision.');
$submissionChecks();
echo 'Classes workspace integration: '.($d013Checks-$baseline)." checks passed.\n";

$ui->user=3; $ui->groupNames=[101=>'A',103=>'A2']; $catalog->on=true;
$default=$edit->handle($route('console.classes.edit','console',205),new HttpRequest('GET','/edit'))->body();
d013Check(str_contains($default,'data-class-blocks') && str_contains($default,'data-block-add') &&
    !str_contains($default,'edit?workspace=1') && substr_count($default,'<form ')===1,'Default edit form owns the editor and one save.');
$pick=json_decode($edit->handle($route('console.classes.edit','console',205),new HttpRequest('GET','/edit',
    ['class_picker'=>'1','provider'=>'studio','group_ids'=>[102]]))->body(),true,flags:JSON_THROW_ON_ERROR);
$refs=array_column($pick['choices'],'ref');
d013Check(in_array('r1',$refs,true) && !in_array('foreign',$refs,true),'Read-only picker derives scope from the class.');
$blocks=[
    ['type'=>'unit','title'=>'자료 해석','items'=>[]],
    ['type'=>'activity','title'=>'','items'=>[['provider'=>'studio','ref'=>'r1'],['provider'=>'studio','ref'=>'r2']]],
    ['type'=>'problems','title'=>'조건 묶음','items'=>[['problem'=>301],['problem'=>302],['problem'=>303]]],
    ['type'=>'results','title'=>'풀이 확인','items'=>[]],
];
$body=['nonce'=>'fixture','class_id'=>'205','slug'=>'a-group-only','visibility'=>'group_only','enabled'=>'1','group_ids'=>[101,103],
    'class_problem_ids'=>[301,302,303,304],'class_editor_form'=>'1','class_form_complete'=>'1'];
$send=static function ($rev,$layout,$name,$extra=[]) use($post,$body) {
    return $post->handle(new HttpRequest('POST','/action',[],$extra+['workspace_revision'=>$rev,'name'=>$name,
        'class_blocks'=>json_encode($layout,JSON_THROW_ON_ERROR)]+$body))->body();
};
$pdo->exec("UPDATE class_problem_links SET available_until='2099-12-02 10:00:23' WHERE problem_id=301");
$linksBefore=$pdo->query('SELECT * FROM class_problem_links ORDER BY id')->fetchAll();
$groupsBefore=$pdo->query('SELECT * FROM class_group_links ORDER BY id')->fetchAll();
$membersBefore=$pdo->query('SELECT * FROM class_enrollments ORDER BY id')->fetchAll();
$catalog->on=true;
$catalog->archived=['r1','r2'];
d013Check($send(6,$blocks,'보관된 새 자료')==='classes.save_failed' && $snap()===$loose,
    'A selection archived after opening the picker is rejected without changing the existing layout.');
$catalog->archived=['r1'];
d013Check($send(6,$blocks,'블록 수업')==='classes.saved' && $snap()===$blocks,'One POST stores the ordered typed blocks and class settings.');
$catalog->archived=[];
$filtered=$view(5);
d013Check(str_contains($filtered,'수업 활동') && str_contains($filtered,'조건 묶음') && str_contains($filtered,'내 풀이 결과')
    && !str_contains($filtered,'그 밖의 수업 문제') && !str_contains($filtered,'/submit/304') && str_contains($filtered,'/two/studio/r1') && !str_contains($filtered,'studio/r2')
    && !str_contains($filtered,'/302') && !str_contains($filtered,'/303'),'Student consumes mixed blocks with only their own group and released problems.');
$staff=$view(3);
d013Check(str_contains($staff,'현재 studio r1') && !str_contains($staff,'/two/studio/r1')
    && !str_contains($staff,'/submit/301'), 'Authorized staff see a label, never an unverified provider URL or a learner attempt.');
$pdo->beginTransaction();
try {
    $pdo->exec('UPDATE classes SET enabled=0 WHERE id=205');
    $before=count($catalog->queries);
    foreach ([[],['type'=>'problems']] as $query) {
        $response=$show->handle($route('classes.show','public',205),new HttpRequest('GET','/classes/205',$query));
        d013Check($response->status()===403 && !str_contains($response->body(),'현재 studio') && count($catalog->queries)===$before,
            'Disabled managed classroom returns a safe 403 before material resolution, on either public view.');
    }
} finally { $pdo->rollBack(); }
$pdo->beginTransaction();
try {
    $pdo->prepare('UPDATE classes SET workspace_sections=? WHERE id=205')->execute([json_encode([$blocks[0],$blocks[1]], JSON_THROW_ON_ERROR)]);
    d013Check(str_contains($view(5),'?type=problems') && str_contains($view(5,205,['type'=>'problems']),'문제 304'),
        'Activity-only lesson keeps a problem tab when historical visible links still exist.');
    $pdo->exec('UPDATE class_problem_links SET is_visible=0 WHERE class_id=205');
    foreach (['only hidden','no links'] as $case) {
        if ($case==='no links') { $pdo->exec('DELETE FROM class_problem_links WHERE class_id=205'); }
        foreach ([3,5] as $actor) {
            $activityPage=$view($actor);
            $emptyPage=$view($actor,205,['type'=>'problems']);
            d013Check(!str_contains($activityPage,'?type=problems') && !str_contains($emptyPage,'?type=problems')
                && str_contains($emptyPage,'공개된 문제가 없습니다.') && !str_contains($emptyPage,'/submit/'),
                'No empty problem tab or leaked hidden link, including direct historical URL: '.$case);
        }
    }
} finally { $pdo->rollBack(); }
$preview=static fn (string $url,int $group): ?string =>
    \CodingPanda\OjPlatform\Modules\Classes\Application\ClassStaffPreview::project('oj-ai-dashboard',[
        'title'=>'학습 안내','kind'=>'활동지','ref'=>'worksheet:'.str_repeat('0',26),'group_id'=>$group,'url'=>$url],3)['url'];
$ai='/oj-addons/oj-ai-dashboard/';
$dedicated=$ai.'assignment-previews/101/'.str_repeat('0',26);
d013Check($preview($dedicated,101)===$dedicated && $preview($dedicated,103)===null && $preview($dedicated.'?mode=student',101)===null
    && $preview($ai.'reports',101)===null && $preview($ai.'assignments/'.str_repeat('0',26),101)===null,
    'Only an exact, own-group AI learning guide can become a teacher link; never a report or attempt.');
$ui->user=3;
$catalog->on=false;
$reordered=[$blocks[2],$blocks[0],$blocks[1],$blocks[3]];
d013Check($send(7,$reordered,'순서 변경')==='classes.saved' && $snap()===$reordered,'Offline links persist through combined reorder.');
$invalid=$reordered; $invalid[2]['items'][]=['provider'=>'studio','ref'=>'generic'];
foreach ([[7,$blocks,[]],[8,$invalid,[]],[8,$blocks,['nonce'=>'bad']],[8,$blocks,['class_form_complete'=>'0']],
    [8,$blocks,['class_problem_ids'=>[304]]]] as [$rev,$layout,$extra]) {
    d013Check($send($rev,$layout,'저장되면 안 됨',$extra)==='classes.save_failed' && $snap()===$reordered &&
        $repository->find(205)->name()==='순서 변경','Invalid, unauthorized, incomplete or stale draft makes no partial change.');
}
d013Check($linksBefore===$pdo->query('SELECT * FROM class_problem_links ORDER BY id')->fetchAll() &&
    $groupsBefore===$pdo->query('SELECT * FROM class_group_links ORDER BY id')->fetchAll() &&
    $membersBefore===$pdo->query('SELECT * FROM class_enrollments ORDER BY id')->fetchAll(),'Reordering preserves link IDs, windows, membership and creation metadata.');
$catalog->on=true;$catalog->version='three';
d013Check(str_contains($view(5),'/three/studio/r1'),'Reactivation resolves the original ref at the current URL.');
$ui->user=3;
$only=[['type'=>'problems','title'=>'전체 묶음','items'=>array_map(static fn($n)=>['problem'=>$n],[301,302,303,304])]];
d013Check($send(8,$only,'문제 수업')==='classes.saved','Save all-problem layout.');
$classic=$view(5);
d013Check(str_contains($classic,'전체 묶음') && str_contains($classic,'문제 3개 보기') && !str_contains($classic,'그 밖의 수업 문제')
    && substr_count($classic,'/submit/301?class_id=205')===1,'Explicit all-problem bundles retain their configured title and rows.');
$submissionChecks();
echo 'In-place class blocks and legacy workspace: '.($d013Checks-$baseline)." checks passed.\n";
