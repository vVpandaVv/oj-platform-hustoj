<?php
declare(strict_types=1);

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{HttpRequest,HttpResponse};
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider,CurrentAccount};
use CodingPanda\OjPlatform\Modules\Board\Presentation\Route\{BoardPageHandler,NoticePageHandler};

$root=getenv('OJ_PLATFORM_ROOT')?:dirname(__DIR__,2);
ob_start();try{require $root.'/tests/Unit/community.php';}finally{ob_end_clean();}
$data=get_defined_vars();
$pages=new class implements PageResponder {
    public function guest(string $title,string $content,HttpRequest $request,int $status=200):HttpResponse{return HttpResponse::html($content,$status);}
    public function authenticated(string $title,string $content,HttpRequest $request,int $status=200):HttpResponse{return HttpResponse::html($content,$status);}
};
$account=new class implements CurrentAccountProvider {public function current():CurrentAccount{return new CurrentAccount(null,null);}};
$board=new BoardPageHandler($pages,$account,$data['queries'],$data['contexts'],$data['attachments'],$data['featurePolicy'],$data['authorLinkHtml']);
$notice=new NoticePageHandler($pages,$account,$data['queries'],$data['access'],$data['featurePolicy'],$data['authorLinkHtml']);
$result=[];
foreach(['student'=>1,'teacher'=>2] as $role=>$actor){
    foreach(['board'=>$board,'notices'=>$notice] as $kind=>$handler){
        $method=new ReflectionMethod($handler,'index');
        $result[$kind.'-'.$role]=$method->invoke($handler,$actor,new HttpRequest('GET','/'.$kind))->body();
    }
}
echo 'OJ_BOARD_CHAT_FIXTURE:'.json_encode(['pages'=>$result,'limits'=>'Production route index/queries/access/context/HTML with original isolated community repository and identity collaborators; no operating WordPress.'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES);
