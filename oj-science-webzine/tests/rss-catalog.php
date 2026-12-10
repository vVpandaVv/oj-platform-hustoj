<?php
declare(strict_types=1);
if(!defined('CodingPanda\\ScienceWebzine\\VERSION'))require_once dirname(__DIR__).'/module.php';
require_once __DIR__.'/platform-api.php';

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\ScienceWebzine\{EditorialPulse,EditorialUi,FeedCatalog,Issues,Settings,Suggestions,Workflow};

function requireRss(bool $condition,string $message):void {if(!$condition)throw new RuntimeException($message);}
if(!function_exists('admin_url')){
    function admin_url(string $path):string{return 'https://wordpress.example/wp-admin/'.$path;}
    function wp_create_nonce(string $key):string{return hash('sha256',$key);}
    function wp_verify_nonce(string $value,string $key):bool{return hash_equals(wp_create_nonce($key),$value);}
}
function denied(callable $op,string $expected):void{
    try{$op();throw new RuntimeException('expected '.$expected);}catch(DomainException $e){requireRss($e->getMessage()===$expected,$e->getMessage());}
}
$db=$GLOBALS['webzine_test_database']??new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
$issues=new Issues($db);$issues->migrate();$flow=new Workflow($db,$issues,new Suggestions($db));$flow->migrate();
$catalog=$flow->feedCatalog();
requireRss(count(FeedCatalog::all())===17&&count($catalog->selection(12))===5,'wrong built-in choices');
$ui=new EditorialUi($flow,static fn(int $actor,string $cap):bool=>($actor===7&&in_array($cap,array_map(AddonCapabilityKeyV1::wordpress(...),[EditorialUi::REVIEW,Settings::CAP]),true))||($actor===8&&$cap===AddonCapabilityKeyV1::wordpress(EditorialUi::DRAFT)),
    static fn(string $key,array $params):string=>$key.'|'.($params['issue_key']??''),
    static fn(callable $op):mixed=>$op(),null,static fn(string $key):mixed=>match($key){
        'OJ_WEBZINE_SCHOOL'=>'12',default=>null});
$issue='2026-12';$now=(new DateTimeImmutable('2026-12-09T08:01:00+09:00'))->getTimestamp();
$body=['operation'=>'feeds','issue'=>$issue,'token'=>wp_create_nonce(EditorialUi::ACTION.':12:feeds:'.$issue),'feeds'=>['msit','etnews','nist']];
requireRss(str_contains($ui->feedSettings(7,12,$issue),'RSS 수집 출처 설정'),'missing console feed settings without draft');
requireRss(!str_contains($ui->editor(7,12,$issue),'RSS 수집 출처 설정'),'feed settings still in editorial workspace');
denied(fn()=>$ui->feedSettings(8,12,$issue),'denied');
denied(fn()=>$ui->submit(8,12,'POST',$body,$now),'denied');
denied(fn()=>$ui->submit(7,13,'POST',$body,$now),'denied');
denied(fn()=>$ui->submit(7,12,'POST',array_replace($body,['token'=>'bad']),$now),'denied');
denied(fn()=>$ui->submit(7,12,'POST',array_replace($body,['feeds'=>['https://anything.invalid']]),$now),'invalid_feed_selection');
denied(fn()=>$catalog->save(12,array_slice(array_keys(FeedCatalog::all()),0,9)),'invalid_feed_selection');
requireRss(str_ends_with($ui->submit(7,12,'POST',$body,$now),'settings|'),'save must return to console settings');
requireRss($catalog->selection(12)===['msit','etnews','nist']&&$catalog->selection(13)===FeedCatalog::DEFAULTS,'scope or selection');
$seen=[];$job=null;$all=FeedCatalog::all();
$xml=static fn(string $title,string $url,string $date):string=>'<item><title>'.$title.'</title><link>'.$url.'</link><pubDate>'.$date.'</pubDate><description>Public AI GPS research and evidence.</description></item>';
$download=static function(string $url)use(&$seen,$all,$xml):string{
    $seen[]=$url;
    if($url===$all['msit'][3])throw new DomainException('feed_http_failed');
    if($url===$all['etnews'][3])$items=$xml('인공지능 교육 소식','https://www.etnews.com/first','202612081715').$xml('AI 미등록 호스트','https://evil.example/wrong','202612081715');
    elseif($url===$all['nist'][3])$items=$xml('Satellite and GPS research','https://www.nist.gov/news/first','Tue, 08 Dec 2026 01:00:01 GMT');
    else throw new LogicException('unselected source fetched');
    return '<rss version="2.0"><channel>'.$items.'</channel></rss>';
};
$compose=static function(string $month,array $draft,int $at)use(&$job):array{$job=$draft;return ['issue'=>$month,'articles'=>$draft['articles']];};
$pulse=new EditorialPulse($db);
requireRss($pulse->tick(12,$now,$download,$compose)===['collect'=>'saved_2_partial','draft'=>'draft_saved'],'one failed source must not stop two good feeds');
requireRss(count($seen)===3&&count($job['sources'])===2,'wrong fetched feeds or accepted candidates');
requireRss($catalog->health(12)['msit']['status']==='error'&&(int)$catalog->health(12)['nist']['items']===1,'missing health statuses');
requireRss($catalog->health(13)===[],'health crossed school scopes');
$body['feeds']=[];
$ui->submit(7,12,'POST',$body,$now);
requireRss($catalog->selection(12)===[],'zero selection not persisted');
requireRss($pulse->tick(12,$now+2*86400,$download,$compose)===['collect'=>'saved_0_paused']&&count($seen)===3,'pause still contacted feeds');
$count=$db->prepare('SELECT COUNT(*) FROM webzine_feed_items');$count->execute();
requireRss((int)$count->fetchColumn()===2,'settings removed evidence');
echo "PASS: teacher-only list, nonce, scope, feed allowlist, locale dates, partial failure and pause.\n";
