<?php
declare(strict_types=1);
if(!defined('CodingPanda\\ScienceWebzine\\VERSION'))require_once dirname(__DIR__).'/module.php';
use CodingPanda\ScienceWebzine\{Issue,Issues,Schedule,Feed,Suggestions,Render};

function same(mixed $a,mixed $b):void { if($a!==$b)throw new RuntimeException(var_export([$a,$b],true));}
function throws(string $name,callable $fn):void{try{$fn();}catch(DomainException $e){same($e->getMessage(),$name);return;}throw new RuntimeException('Expected '.$name);}
function article(string $kind,string $slug,?string $date,int $len):array{
    $section=array_fill(0,$kind==='student'?3:2,['heading'=>'작동 원리','body'=>str_repeat('가',$len),'source_ids'=>['official']]);
    return ['id'=>$slug,'slug'=>$slug,'kind'=>$kind,'event_key'=>$slug,'event_date'=>$date,'title'=>'합성 시험 기사','summary'=>'실제 발행물이 아닌 인수 시험 자료','category'=>'데이터','sections'=>$section,'visual'=>['template'=>'process','labels'=>['관찰','해석'],'alt'=>'절차를 나타낸 그림']];
}
$db=$GLOBALS['webzine_test_database']??new PDO('sqlite::memory:');
$store=new Issues($db);$store->migrate();
$route='/oj-addons/oj-science-webzine/issues/2026-11/articles/';
$key='2026-11';$due=Issue::due($key);$scope=7;$checks=array_fill_keys(Issue::CHECKS,true);
$hash=hash('sha256','synthetic');
$source=['official'=>['url'=>'https://example.org/source','title'=>'합성 출처','digest'=>$hash]];
$mk=[article('cover','fixture-cover','2026-11',230),article('brief','fixture-brief','2026-11-12',100),article('student','fixture-humanoid',null,125)];
throws('invalid_issue_mix',fn()=>$store->stage($scope,$key,[$mk[0],$mk[2]],$source,$due-900));
$bad=$mk;$bad[1]['event_date']='2026-12-01';
throws('invalid_event_month',fn()=>$store->stage($scope,$key,$bad,$source,$due-900));
$one=$store->stage($scope,$key,$mk,$source,$due-900);
same($store->stage($scope,$key,$mk,$source,$due-800)['revision'],1);
same($store->published($scope,$key),null);
same($store->publish($scope,$key,$due,$due,['official'=>$hash]),null);
throws('review_required',fn()=>$store->approve($scope,$key,1,$one['hash'],12,[],$due-300));
$store->approve($scope,$key,1,$one['hash'],12,$checks,$due-300);
$mk[1]['title']='수정 기사';
$two=$store->stage($scope,$key,$mk,$source,$due-200);
throws('stale_revision',fn()=>$store->approve($scope,$key,1,$one['hash'],12,$checks,$due-100));
$store->approve($scope,$key,2,$two['hash'],12,$checks,$due-100);
same($store->publish($scope,$key,$due-1,$due-1,['official'=>$hash]),null);
same($store->publish($scope,$key,$due,$due-90100,['official'=>$hash]),null);
same($store->publish($scope,$key,$due,$due,['official'=>$hash])['revision'],2);
same($store->publish($scope,$key,$due+1,$due,['official'=>$hash]),null);
same($store->published(8,$key),null);
same($store->latest($scope)['revision'],2);
$old=$store->published($scope,$key);
same(Issue::detail($old,'fixture-brief')['next'],'fixture-humanoid');
same(Issue::detail($old,'not-found'),null);
same(str_contains(Render::issue($old),$route.'fixture-brief'),true);
same(str_contains(Render::issue($old),str_repeat('가',30)),false);
same(str_contains(Render::article($old,'fixture-brief'),'https://example.org/source'),true);
same(str_contains(Render::article($old,'fixture-brief'),str_repeat('가',30)),true);
$topic=new Suggestions($db);$topic->migrate();
$x=$topic->submit(7,1,$key,'휴머노이드','로봇·컴퓨팅 과학',true,$due);
same($topic->submit(7,1,$key,'인간형 로봇','로봇·컴퓨팅 과학',true,$due)['id'],$x['id']);
$y=$topic->submit(7,2,$key,'인간형 로봇','로봇·컴퓨팅 과학',true,$due);
same(count($topic->topics(7,$key)),1);
same($topic->withdraw(7,2,$x['id']),false);
same($topic->withdraw(7,1,$x['id']),true);
same(count($topic->topics(7,$key)),1);
same($topic->withdraw(7,2,$y['id']),true);
same(count($topic->topics(7,$key)),0);
same(in_array('publish',array_column(Schedule::slots($due-60,$due),'kind'),true),true);
$feed='<rss><channel><item><title>자료</title><link>https://example.org/story</link><pubDate>Thu, 12 Nov 2026 07:05:00 +0000</pubDate></item></channel></rss>';
same(count(Feed::parse($feed,['example.org'])),1);
same(Feed::parse($feed,['other.example']),[]);
echo "PASS: issue mix, month, approval/revision, single publish, isolation, cover/detail, topic aliases, scheduling, feed parser\n";
