<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity, ActionUrlProvider, HttpRequest};
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupAssessmentReader;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\WorkspaceAssessmentView;

$root = dirname(__DIR__, 2);
require_once $root.'/src/Kernel/Autoloader.php';
Autoloader::register($root);
$feed = new class implements GroupAssessmentReader {
    public function page(int $actor, bool $teacher, ?int $groupId, int $page, int $size, int $rosterPage = 0, int $rosterSize = self::MATRIX_STUDENTS): array { return []; }
    public function studentToday(int $actor): array { return []; }
    public function teacherToday(int $actor): array { return []; }
    public function submissions(int $actor, int $groupId, int $page, int $size): array { return []; }
};
$view = new WorkspaceAssessmentView($feed, null, new class implements ActionUrlProvider {
    public function actionUrl(): string { return '/action'; }
    public function ajaxUrl(): string { return '/ajax'; }
}, new class implements ActionSecurity {
    public function hiddenFields(string $key): string { return '<input type="hidden" name="action" value="'.$key.'"><input type="hidden" name="nonce" value="fixture-csrf">'; }
    public function verify(string $key, HttpRequest $request): bool { return true; }
});
$available = $rows = [];
foreach (['a'=>'단원 평가', 'b'=>'프로젝트 발표', 'c'=>'단원 평가'] as $ref=>$title) {
    $key = hash('sha256', 'lab|'.$ref);
    $available[] = ['key'=>$key, 'title'=>$title, 'provider'=>'코드 실습', 'deadline'=>'마감 없음'];
    $rows[] = ['provider_id'=>'lab','ref'=>$ref,'group_id'=>7,'student_id'=>2,'title'=>$title,'provider'=>'코드 실습',
        'group'=>'검증 그룹','student'=>'학생 2','deadline'=>'마감 없음','state'=>'published','label'=>'공개','task'=>'공개',
        'score'=>'0','max'=>'10','rubric'=>'','metrics'=>'','url'=>'/oj-console/addons/lab/entry'];
}
$keys = array_column($available, 'key');
$render = static function (string $mode, array $selection, bool $complete = true, bool $noStudents = false) use ($view, $available, $rows): string {
    $positions = array_flip($selection);
    $chosen = $mode === 'all' ? $rows : array_values(array_filter($rows, static fn(array $row): bool => isset($positions[hash('sha256', $row['provider_id'].'|'.$row['ref'])])));
    if ($mode === 'selected') { usort($chosen, static fn(array $a, array $b): int => $positions[hash('sha256', $a['provider_id'].'|'.$a['ref'])] <=> $positions[hash('sha256', $b['provider_id'].'|'.$b['ref'])]); }
    return $view->report(['enabled'=>true,'warnings'=>$complete ? [] : ['일시 장애 도구'],'more'=>false,'rows'=>$chosen,
        'matrixActor'=>3,'matrixGroup'=>7,'matrixColumnOrder'=>$mode === 'all' ? [] : $selection,
        'matrixRoster'=>['page'=>0,'size'=>20,'total'=>$noStudents ? 0 : 1,'students'=>$noStudents ? [] : [2=>'학생 2']],
        'gradebookLayout'=>['revision'=>3,'mode'=>$mode,'columns'=>$selection,'available'=>$available,'complete'=>$complete,'unavailableCount'=>$complete ? 0 : 1]],
        true,0,'/oj-console/groups/7/gradebook',true);
};
$candidateAvailable = [];
foreach ($available as $index=>$item) {
    $candidateAvailable[] = $item + ['provider_id'=>'lab', 'ref'=>['a','b','c'][$index], 'defaultIncluded'=>true, 'url'=>'/oj-console/addons/lab/entry?assignment='.$index];
}
$worksheetKeys = [];
foreach (['worksheet-a'=>'정보 윤리 활동지', 'worksheet-b'=>'자료 분석 활동지'] as $ref=>$title) {
    $key = hash('sha256', 'worksheets|'.$ref);
    $worksheetKeys[] = $key;
    $candidateAvailable[] = ['key'=>$key, 'provider_id'=>'worksheets', 'ref'=>$ref, 'title'=>$title, 'provider'=>'활동지', 'deadline'=>'마감 없음', 'defaultIncluded'=>false, 'url'=>'/oj-console/addons/worksheets/entry?assessment='.$ref];
}
$renderCandidates = static function (string $mode, array $selection, string $kind='normal') use ($view, $candidateAvailable, $rows, $worksheetKeys): string {
    $complete = $kind !== 'unavailable';
    $availableCandidates = $complete ? $candidateAvailable : array_slice($candidateAvailable, 0, 3);
    if ($kind === 'source-note') {
        $availableCandidates[] = ['key'=>hash('sha256', 'contests|contest-a'), 'provider_id'=>'contests', 'ref'=>'contest-a',
            'title'=>'그룹 대회 검증', 'provider'=>'대회', 'deadline'=>'마감 없음', 'defaultIncluded'=>false,
            'url'=>'/oj-console/contests/7', 'note'=>'대회 결과는 원본에서 확인하세요. 확정 평가 기록이 없으면 점수를 표시하지 않습니다. <검증>'];
    }
    $byKey = array_column($availableCandidates, null, 'key');
    $displayKeys = $mode === 'all' ? array_column(array_filter($availableCandidates, static fn(array $item): bool=>$item['defaultIncluded']), 'key') : $selection;
    $columns = [];
    foreach ($displayKeys as $key) { if (isset($byKey[$key])) { $columns[] = $byKey[$key]; } }
    $positions = array_flip($displayKeys);
    $records = array_values(array_filter($rows, static fn(array $row): bool=>isset($positions[hash('sha256', $row['provider_id'].'|'.$row['ref'])])));
    if ($kind === 'current-page-empty') {
        $records = [array_replace($rows[0], ['provider_id'=>'worksheets', 'ref'=>'worksheet-a', 'title'=>'정보 윤리 활동지', 'provider'=>'활동지',
            'student_id'=>22, 'student'=>'뒤 페이지 학생', 'score'=>'9', 'url'=>'/oj-console/addons/worksheets/entry'])];
    }
    return $view->report(['enabled'=>true, 'warnings'=>$complete ? [] : ['활동지'], 'more'=>false, 'rows'=>$records,
        'matrixActor'=>3, 'matrixGroup'=>7, 'matrixColumnOrder'=>$displayKeys, 'matrixColumns'=>$columns,
        'matrixRoster'=>['page'=>0, 'size'=>20, 'total'=>2, 'students'=>[2=>'학생 2']],
        'gradebookLayout'=>['revision'=>3, 'mode'=>$mode, 'columns'=>$selection, 'available'=>$availableCandidates, 'complete'=>$complete,
            'unavailableCount'=>$complete ? 0 : count($worksheetKeys), 'providers'=>[
                ['id'=>'lab', 'label'=>'코드 실습', 'status'=>'ready', 'count'=>3],
                ['id'=>'worksheets', 'label'=>'활동지', 'status'=>$complete ? 'ready' : 'unavailable', 'count'=>$complete ? 2 : 0],
                ['id'=>'ml', 'label'=>'ML 실습', 'status'=>'empty', 'count'=>0],
            ]]], true, 0, '/oj-console/groups/7/gradebook', true);
};

echo json_encode(['keys'=>$keys, 'worksheetKeys'=>$worksheetKeys,
    'candidateAutomatic'=>$renderCandidates('all',[]),
    'candidateSelected'=>$renderCandidates('selected',[$worksheetKeys[1],$worksheetKeys[0]]),
    'candidateEmpty'=>$renderCandidates('selected',[]),
    'candidatePageEmpty'=>$renderCandidates('selected',[$worksheetKeys[0]],'current-page-empty'),
    'candidateUnavailable'=>$renderCandidates('selected',$worksheetKeys,'unavailable'),
    'candidateNote'=>$renderCandidates('selected',[hash('sha256', 'contests|contest-a')],'source-note'),
    'automatic'=>$render('all',[]),'selected'=>$render('selected',[$keys[2],$keys[0]]),
    'empty'=>$render('selected',[]),'incomplete'=>$render('selected',[$keys[0]],false),'noStudents'=>$render('all',[],true,true),
    'noStudentsEmpty'=>$render('selected',[],true,true)], JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
