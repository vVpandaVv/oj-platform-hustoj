<?php
declare(strict_types=1);
require __DIR__.'/backend.php';
$chatDb=new MemoryRecords();$chatHost=new FakePlatform();$chatService=new \OjPrimm\Application\PrimmService($chatDb,$chatHost);
$chatActivity=$chatService->saveActivity(['context_type'=>'group','context_id'=>1,'target_problem_id'=>100,'title'=>'챗봇 단계 검사']);
$chatHost->actor=20;
$chatView=$chatService->learningChatView($chatActivity['id']);
check(!isset($chatView['demo']['expected_output'])&&!isset($chatView['demo']['explanation']),'챗봇 뷰는 예측 정답·해설을 숨김');
check(count($chatDb->attempts)===0,'챗봇 자료 조회는 학생 진행 기록을 생성하지 않음');
$chatService->progress($chatActivity['id'],['expected_version'=>0,'stage'=>'predict','responses'=>['predict'=>'예측 응답'],'advance'=>true]);
check(isset($chatService->learningChatView($chatActivity['id'])['demo']['expected_output']),'실행 비교에 진입한 뒤에만 예측 결과 공개');
$chatHost->actor=21;
check(!isset($chatService->learningChatView($chatActivity['id'])['demo']['expected_output']),'다른 학생은 이전 학생의 단계·정답 공개를 상속하지 않음');
$chatDb->activities[$chatActivity['id']]['status']='withdrawn';
rejects(fn()=>$chatService->learningChatView($chatActivity['id']),'회수된 PRIMM 활동은 챗봇에서도 거부');
$chatDb->activities[$chatActivity['id']]['status']='active';$chatHost->actor=99;
rejects(fn()=>$chatService->learningChatView($chatActivity['id']),'비소속 사용자의 챗봇 자료 조회 차단');
echo "PRIMM chat projection: {$checks} checks passed (includes backend regressions).\n";
