<?php
declare(strict_types=1);
if(PHP_SAPI!=='cli'){exit;}
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteDefinition,RouteMatch};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Console\AssessmentWorkspacePageHandler;
// Reuse the actual migrations, SQLite ledger, manual scoring, report approval and account fixture.
ob_start();require dirname(__DIR__).'/Unit/assessment-ledger.php';ob_end_clean();
$row=$reports->read(10,$r['id']);$reports->publish(10,$r['id'],$row['revision'],['score'=>true,'report'=>true],'visual-publication-0001');
$ui=new class implements ConsoleResponder,PageResponder,ActionSecurity,ActionUrlProvider{
    public function hiddenFields(string $key):string{return '<input name="_oj_nonce" type="hidden" value="fixture">';}
    public function verify(string $key,HttpRequest $request):bool{return $request->bodyString('_oj_nonce')==='fixture';}
    public function actionUrl():string{return '/action';}public function ajaxUrl():string{return '/ajax';}
    public function respond(string $title,string $content,string $menu,HttpRequest $r,int $status=200):HttpResponse{return $this->authenticated($title,$content,$r,$status);}
    public function authenticated(string $title,string $content,HttpRequest $r,int $status=200):HttpResponse{return HttpResponse::html('<!doctype html><html lang="ko" data-ojp-scheme="light"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/resources/features/group-assessment/workspace.css"></head><body class="ojp-app"><main style="max-width:1440px;margin:auto;padding:16px">'.$content.'</main></body></html>',$status);}
    public function guest(string $title,string $content,HttpRequest $r,int $status=200):HttpResponse{return $this->authenticated($title,$content,$r,$status);}
};
$handler=new AssessmentWorkspacePageHandler($ledger,$manual,$reports,$accounts,$ui,$ui,$ui,$ui);
while(($line=fgets(STDIN))!==false){try{$input=json_decode($line,true,32,JSON_THROW_ON_ERROR);$accounts->id=(int)($input['actor']??10);$path=parse_url($input['url'],PHP_URL_PATH);parse_str(parse_url($input['url'],PHP_URL_QUERY)??'',$query);
    if(($input['control']??'')==='revoke'){$accounts->id=10;$current=$reports->read(10,$r['id']);$reports->publish(10,$r['id'],$current['revision'],[],'visual-revocation-0001',true);echo "{}\n";continue;}
    if($path==='/action'){
        if(($input['nonce']??'')!=='fixture'){throw new DomainException('요청을 검증할 수 없습니다.',403);}
        $p=json_decode($input['payload']??'{}',true,32,JSON_THROW_ON_ERROR);$op=$input['operation']??'';
        if(!in_array($op,['manual.archive','manual.restore'],true)){throw new DomainException('지원하지 않는 테스트 명령입니다.');}
        try{$result=$manual->setArchived($accounts->id,(int)$p['id'],(int)$p['revision'],$op==='manual.archive',$p['commandId']);
            echo json_encode(['status'=>200,'headers'=>['Content-Type'=>'application/json'],'body'=>json_encode(['ok'=>true,'result'=>$result],JSON_UNESCAPED_UNICODE)],JSON_UNESCAPED_UNICODE)."\n";
        }catch(DomainException $error){echo json_encode(['status'=>403,'headers'=>['Content-Type'=>'application/json'],'body'=>json_encode(['ok'=>false,'message'=>$error->getMessage()],JSON_UNESCAPED_UNICODE)],JSON_UNESCAPED_UNICODE)."\n";}continue;
    }
    $manualPage=str_starts_with($path,'/oj-console/assessments/manual/');
    $public=str_starts_with($path,'/assessments/');$name=$public?'assessment_reports.student':($manualPage?'console.assessments.manual.edit':'console.assessments.reports.show');
    preg_match('~/([0-9]+)$~',$path,$selected);$reportId=$selected[1]??(string)$r['id'];
    $route=new RouteMatch(RouteDefinition::fromArray(['name'=>$name,'owner_module'=>'groups','feature_key'=>'groups','path'=>$path,'area'=>$public?'public':'console','methods'=>['GET'],'authentication'=>'authenticated','response_type'=>'html']),[$manualPage?'assessment_id':'report_id'=>$reportId]);
    $response=$handler->handle($route,new HttpRequest('GET',$path,$query));echo json_encode(['status'=>$response->status(),'headers'=>$response->headers(),'body'=>$response->body()],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)."\n";
}catch(Throwable $e){fwrite(STDERR,(string)$e."\n");echo json_encode(['status'=>500,'body'=>'Fixture failed'])."\n";}}
