<?php
declare(strict_types=1);

if(!defined('CodingPanda\\ScienceWebzine\\VERSION'))require_once dirname(__DIR__).'/module.php';
require_once __DIR__.'/platform-api.php';

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use CodingPanda\ScienceWebzine\{EditorialUi,Issue,Issues,Settings,Suggestions,Workflow};

if(!function_exists('admin_url')){
    function admin_url(string $path):string{return '/wp-admin/'.$path;}
    function wp_create_nonce(string $key):string{return hash('sha256',$key);}
    function wp_verify_nonce(string $value,string $key):bool{return hash_equals(wp_create_nonce($key),$value);}
}

/** Synthetic public article text; this fixture never reads production settings or data. */
function webzineUiFixture():array
{
    $db=$GLOBALS['webzine_test_database']??new PDO('sqlite::memory:',null,null,[PDO::ATTR_ERRMODE=>PDO::ERRMODE_EXCEPTION]);
    $issues=new Issues($db);$issues->migrate();
    $flow=new Workflow($db,$issues,new Suggestions($db));$flow->migrate();
    $key='2026-11';$now=Issue::due($key)-3600;
    $sources=['official'=>['url'=>'https://example.org/research','title'=>'검증용 공개 연구자료','digest'=>hash('sha256','ui-fixture')]];
    $specs=[
        ['cover','signals','신호는 어떻게 데이터가 될까','AI·데이터','process',240,2],
        ['brief','satellite','우주에서 시간을 맞추는 방법','컴퓨터·프로그래밍','timeline',110,2],
        ['student','robot','휴머노이드에게 균형이 어려운 이유','로봇·컴퓨팅 과학','comparison',130,3],
    ];
    $articles=[];
    foreach($specs as [$kind,$slug,$title,$category,$template,$length,$sections]){
        $body=mb_substr(str_repeat('센서가 관찰한 신호를 숫자로 바꾸면 컴퓨터가 비교하고 해석할 수 있어요. 같은 자료도 관찰 방법에 따라 결과가 달라질 수 있으니 근거를 함께 살펴봐요. ',8),0,$length);
        $articles[]=['id'=>$slug,'slug'=>$slug,'kind'=>$kind,'event_key'=>$slug,'event_date'=>$kind==='student'?null:$key,
            'title'=>$title,'summary'=>'관찰한 현상을 데이터와 연결해 보고, 기술이 작동하는 원리를 차근차근 알아봐요.','category'=>$category,
            'sections'=>array_map(static fn(int $i):array=>['heading'=>['무엇을 관찰할까요','원리를 연결해 볼까요','더 생각해 볼까요'][$i],'body'=>$body,'source_ids'=>['official']],range(0,$sections-1)),
            'visual'=>['template'=>$template,'labels'=>['관찰하기','비교하기','해석하기'],'alt'=>'관찰과 비교에서 해석으로 이어지는 과정']];
    }
    $revision=$issues->stage(12,$key,$articles,$sources,$now);
    $authorize=static fn(int $actor,string $cap):bool=>($actor===7&&in_array($cap,array_map(AddonCapabilityKeyV1::wordpress(...),[EditorialUi::REVIEW,EditorialUi::DRAFT,Settings::CAP,EditorialUi::SUGGEST]),true))
        ||($actor===8&&$cap===AddonCapabilityKeyV1::wordpress(EditorialUi::DRAFT))||($actor===9&&$cap===AddonCapabilityKeyV1::wordpress(EditorialUi::SUGGEST));
    $route=static fn(string $route,array $params):string=>match(substr($route,strlen('addon.oj_science_webzine.'))){
        'article'=>'article.html','issue','index'=>'issue.html','suggest'=>'student.html','settings'=>'settings.html',default=>'editor.html'};
    $ui=new EditorialUi($flow,$authorize,$route,static fn(callable $operation):mixed=>$operation(),static fn():array=>[],
        static fn(string $setting):mixed=>$setting==='OJ_WEBZINE_SCHOOL'?'12':null);
    return compact('db','issues','flow','key','now','revision','ui','route');
}
