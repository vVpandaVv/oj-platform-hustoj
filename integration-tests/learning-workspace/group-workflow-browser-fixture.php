<?php
declare(strict_types=1);

// Exercise the production handlers with synthetic accounts. No WordPress database is used.
ob_start();
require dirname(__DIR__, 2).'/oj-integration-rebuild/oj-platform/tests/Unit/group-workspace-routes.php';
ob_end_clean();
$repository->managers[7] = [3];
$repository->members[7] = [2=>'active', 20=>'active'];
$catalog->tools = ['lab'=>'실습'];
$catalog->rows = [
    $make('task', ['group_id'=>7, 'student_id'=>2, 'title'=>'예시 실험', 'state'=>'confirmed',
        'score'=>17, 'rubric'=>[['label'=>'비공개-루브릭-검사', 'score'=>17, 'max_score'=>20]]]),
    $make('task', ['group_id'=>7, 'student_id'=>20, 'title'=>'예시 실험', 'state'=>'not_submitted']),
];
$accounts->id = 3;
$pages = ['status'=>$visit('console.groups.submissions')->body(), 'gradebook'=>$visit('console.groups.gradebook')->body()];
$accounts->id = 2;
$pages['student'] = $visit('groups.show')->body();
$pages['denied'] = $visit('console.groups.gradebook')->status();
echo json_encode($pages, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
