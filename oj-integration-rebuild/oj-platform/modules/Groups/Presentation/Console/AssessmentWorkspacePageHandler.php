<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteHandler,RouteMatch};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjPlatform\Modules\Groups\Application\{AssessmentLedger,ManualAssessmentService,IntegratedReportService};
use CodingPanda\OjPlatform\Modules\Groups\Presentation\AssessmentWorkspaceView as V;
use CodingPanda\OjPlatform\Modules\Groups\Presentation\Action\AssessmentWorkspaceAction;
use DomainException;

final class AssessmentWorkspacePageHandler implements RouteHandler
{
    public function __construct(private readonly AssessmentLedger $ledger,private readonly ManualAssessmentService $manual,
        private readonly IntegratedReportService $reports,private readonly CurrentAccountProvider $accounts,
        private readonly ConsoleResponder $console,private readonly PageResponder $public,
        private readonly ActionUrlProvider $urls,private readonly ActionSecurity $security,
        private readonly string|\Closure $stylesheetUrl='/resources/features/group-assessment/workspace.css',
        private readonly string|\Closure $scriptUrl='/resources/features/group-assessment/workspace.js',
        private readonly string|\Closure $pdfScriptUrl='/resources/features/assessment-workflow/report-pdf.js') {}

    public function handle(RouteMatch $route,HttpRequest $request):HttpResponse
    {
        $actor=$this->accounts->current()->identity()?->userId()??0;$key=$route->route()->key();$public=$key==='assessment_reports.student';
        try{
            $this->ledger->actor($actor);
            $reportId=(int)($route->parameters()['report_id']??0);
            if($request->queryString('download')==='pdf-data' && ($public || $key==='console.assessments.reports.show')) {
                $selected=$public?'published':$request->queryString('version');
                $expected=filter_var($request->queryString('reportVersion'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
                if($expected===false){throw new DomainException('선택한 보고서 판을 확인하세요.',409);}
                $snapshot=$this->reports->exportSnapshot($actor,$reportId,$selected,$public,$expected);
                return new HttpResponse(200,['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store','X-Content-Type-Options'=>'nosniff'],json_encode(['ok'=>true,'data'=>$snapshot],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
            }
            if($public){$content=V::student($this->reports->student($actor,$reportId),['js'=>$this->scriptUrl instanceof \Closure?($this->scriptUrl)():$this->scriptUrl,'pdf'=>$this->pdfScriptUrl instanceof \Closure?($this->pdfScriptUrl)():$this->pdfScriptUrl]);
                return $this->public->authenticated('내 통합 평가 보고서',$content,$request);}
            $groups=$this->ledger->managedGroups($actor);$group=(int)$request->queryString('group');
            if(!$group){$group=(int)(array_key_first($groups)??0);}
            $env=['action'=>$this->urls->actionUrl(),'nonce'=>$this->security->hiddenFields(AssessmentWorkspaceAction::NAME),
                'css'=>$this->stylesheetUrl instanceof \Closure?($this->stylesheetUrl)():$this->stylesheetUrl,
                'js'=>$this->scriptUrl instanceof \Closure?($this->scriptUrl)():$this->scriptUrl,
                'pdf'=>$this->pdfScriptUrl instanceof \Closure?($this->pdfScriptUrl)():$this->pdfScriptUrl];
            if($key==='console.assessments.manual.edit'){
                $id=(int)($route->parameters()['assessment_id']??0);$roster=$this->manual->roster($actor,$id);$group=$roster['activity']['group_id'];
                if($request->queryString('download')==='template'){return HttpResponse::download('manual-'.$id.'-template.csv','text/csv; charset=utf-8',$this->manual->csvTemplate($actor,$id));}
                if($request->queryString('download')==='marks'){return HttpResponse::download('manual-'.$id.'-confirmed.csv','text/csv; charset=utf-8',$this->manual->exportCsv($actor,$id));}
                $body=V::manual($roster,(int)$request->queryString('student'),$this->manual->sources($actor,$group),$env);$title='수기 점수 입력';
            }elseif($key==='console.assessments.reports.show'){
                $id=(int)($route->parameters()['report_id']??0);$row=$this->reports->read($actor,$id);$group=$row['group_id'];
                $body=V::report($row,$this->reports->history($actor,$id),$env);$title='교사 평가 보고서';
            }elseif($group<1){$body='<p>현재 관리하는 활성 그룹이 없습니다. 그룹을 생성하거나 담당 범위를 확인하세요.</p>';$title='통합 평가';}
            else{
                $this->ledger->group($actor,$group);$source=$this->manual->sources($actor,$group);
                if($key==='console.assessments.manual.index'){$body=V::manualList($group,$this->manual->activities($actor,$group),$source,$env);$title='외부·수기 평가';}
                elseif($key==='console.assessments.reports.index'){$body=V::reportList($group,$groups,$this->ledger->roster($actor,$group),$this->reports->listing($actor,$group),$source,(int)$request->queryString('student'),$env);$title='교사 평가 보고서';}
                else{throw new DomainException('평가 화면을 확인하세요.');}
            }
            $env['section']=str_contains($key,'.manual.')?'manual':'reports';
            return $this->console->respond($title,V::shell($title,$group,$groups,$body,$env),str_contains($key,'.manual.')?'assessments.manual':'assessments.reports',$request);
        }catch(DomainException $error){$content='<section class="ojp-empty-state"><h1>평가 자료를 확인할 수 없습니다.</h1><p>'.htmlspecialchars($error->getMessage(),ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8').'</p></section>';
            return $public?$this->public->authenticated('내 보고서',$content,$request,403):$this->console->respond('통합 평가',$content,str_contains($key,'.manual.')?'assessments.manual':'assessments.reports',$request,403);}
    }
}
