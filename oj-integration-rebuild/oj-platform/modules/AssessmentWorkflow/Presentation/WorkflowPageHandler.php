<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Presentation;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionSecurity,ActionUrlProvider,HttpRequest,HttpResponse,RouteHandler,RouteMatch,RouteUrlProvider};
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Application\WorkflowService;
use CodingPanda\OjPlatform\Modules\AssessmentWorkflow\Presentation\Action\WorkflowActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use DomainException;

final class WorkflowPageHandler implements RouteHandler
{
    public function __construct(private readonly WorkflowService $service, private readonly CurrentAccountProvider $accounts,
        private readonly ConsoleResponder $console, private readonly PageResponder $public,
        private readonly ActionUrlProvider $urls, private readonly ActionSecurity $security, private readonly RouteUrlProvider $routes,
        private readonly string|\Closure $stylesheetUrl='/resources/features/assessment-workflow/workspace.css',
        private readonly string|\Closure $scriptUrl='/resources/features/assessment-workflow/workspace.js',
        private readonly string|\Closure $pdfScriptUrl='/resources/features/assessment-workflow/report-pdf.js') {}

    public function handle(RouteMatch $route,HttpRequest $request): HttpResponse
    {
        $account=$this->accounts->current(); $actor=$account->identity()?->userId()??0;
        $teacher=$route->route()->key()==='console.assessment_workflow.workbench';
        try {
            if (!$actor || !$account->isActive() || $account->mustChangePassword()) { throw new DomainException('이용 가능한 계정으로 로그인하세요.'); }
            $context=['source'=>$request->queryString('source'),'evaluation'=>$request->queryString('evaluation'),
                'assignment'=>$request->queryString('assignment'),'student'=>$teacher?(int)$request->queryString('student'):$actor];
            $data=$this->service->read($actor,$context);
            if ($teacher && !($data['source']['teacher']??false)) { throw new DomainException('교사 평가 권한이 필요합니다.'); }
            $content=$teacher?$this->workbench($actor,$data):$this->published($data);
        } catch (DomainException) {
            $content='<section class="ojp-empty-state"><h1>평가 자료를 확인할 수 없습니다.</h1><p>원래 도구에서 평가와 학생을 선택해 다시 열어 주세요. 담당 범위와 계정 상태를 확인하세요.</p></section>';
            return $teacher?$this->console->respond('평가 자료',$content,'classes.groups',$request,403):$this->public->authenticated('평가 결과',$content,$request,403);
        }
        return $teacher?$this->console->respond('평가',$content,'classes.groups',$request):$this->public->authenticated('내 평가 결과',$content,$request);
    }

    private function workbench(int $actor,array $data): string
    {
        $title=(string)($data['source']['metadata']['title']??'평가 워크스페이스');
        $initial=json_encode(['actor'=>$actor,'state'=>$data,'workbenchUrl'=>$this->routes->path('console.assessment_workflow.workbench'),
            'resultUrl'=>$this->routes->path('assessment_workflow.result'),
            'assets'=>['pdfScript'=>$this->asset($this->pdfScriptUrl)]],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE);
        return '<link rel="stylesheet" href="'.self::escape($this->stylesheetUrl instanceof \Closure?($this->stylesheetUrl)():$this->stylesheetUrl).'">'
            .'<section class="ojp-af ojp-workspace ojp-workspace--review" data-af-root data-ojp-density="compact">'
            .'<header class="ojp-af__heading ojp-workspace__header"><div class="ojp-af__identity ojp-workspace__identity"><p class="ojp-eyebrow">평가 작업 공간</p><h1>'.self::escape($title).'</h1><p data-af-summary></p></div><div class="ojp-workspace__actions"><button type="button" class="ojp-button" data-af-save-next>저장 후 다음 학생</button></div></header>'
            .'<form hidden data-af-transport action="'.self::escape($this->urls->actionUrl()).'">'.$this->security->hiddenFields(WorkflowActionHandler::NAME).'</form>'
            .'<div class="ojp-af__toolbar"><button class="ojp-button" type="button" data-af-roster-toggle aria-expanded="true" aria-controls="af-roster">학생 명단 접기</button>'
            .'<nav class="ojp-tabs" aria-label="평가 단계"><button type="button" data-af-step="definition">과제·기준</button><button type="button" data-af-step="grading">채점</button><button type="button" data-af-step="feedback">피드백</button><button type="button" data-af-step="note">특기사항</button><button type="button" data-af-step="report">보고서</button><button type="button" data-af-step="publication">공개</button></nav></div>'
            .'<p class="ojp-notice" data-af-status role="status" aria-live="polite"></p>'
            .'<div class="ojp-af__mobile" role="group" aria-label="평가 영역"><button type="button" class="ojp-button" data-af-pane="roster">학생</button><button type="button" class="ojp-button" data-af-pane="evidence">제출·근거</button><button type="button" class="ojp-button" data-af-pane="review">루브릭·문서</button></div>'
            .'<div class="ojp-af__body"><aside id="af-roster" class="ojp-af__roster" data-af-roster aria-label="학생 명단"></aside><section class="ojp-af__evidence" data-af-evidence aria-label="선택 학생 제출·평가 근거"></section><section class="ojp-af__review" data-af-review aria-label="루브릭 채점과 평가 문서"></section></div>'
            .'<section class="ojp-af__batch" data-af-batch aria-label="선택 학생 일괄 작업"></section>'
            .'<script type="application/json" data-af-initial>'.$initial.'</script><noscript><p>평가 초안 작성과 저장에는 JavaScript가 필요합니다. 원래 도구의 제출 자료는 그대로 보존됩니다.</p></noscript></section>'
            .'<script src="'.self::escape($this->scriptUrl instanceof \Closure?($this->scriptUrl)():$this->scriptUrl).'" defer></script>';
    }

    private function published(array $data): string
    {
        $snapshot=$data['publication']??null;
        $html='<article class="ojp-report-sheet"><header class="ojp-report-sheet__head"><h1>내 평가 결과</h1></header>';
        if(!empty($data['summaryMetrics'])) { $html.=$this->measurements($data['summaryMetrics']); }
        if (!$snapshot) { return $html.'<p>아직 공개된 평가 결과가 없습니다.</p></article>'; }
        if (isset($snapshot['score'])) { $html.='<section class="ojp-report-sheet__section"><h2>점수</h2><p><strong>'.self::escape((string)$snapshot['score']['total']).'</strong> / '.self::escape((string)$snapshot['score']['maximum']).'</p></section>'; }
        if (isset($snapshot['rubric'])) {
            $html.='<section class="ojp-report-sheet__section"><h2>루브릭</h2><dl>';
            foreach ($snapshot['rubric'] as $item) { $html.='<dt>'.self::escape((string)($item['title']??$item['id']??'항목')).'</dt><dd>'.self::escape(isset($item['score'])?(string)$item['score']:'미채점').' / '.self::escape((string)($item['maximum']??'')).'<p>'.nl2br(self::escape((string)($item['evidence']??''))).'</p></dd>'; }
            $html.='</dl></section>';
        }
        foreach (['feedback'=>'피드백','note'=>'특기사항','report'=>'보고서'] as $field=>$label) {
            if (isset($snapshot[$field]['body'])) {
                $html.='<section class="ojp-report-sheet__section"><h2>'.$label.'</h2><p>'.nl2br(self::escape((string)$snapshot[$field]['body'])).'</p>';
                if ($field==='report'&&($snapshot[$field]['includeSubmission']??false)&&isset($snapshot[$field]['submissionSnapshot']['payload'])) {
                    $html.='<h3>학생 제출물</h3><pre>'.self::escape(json_encode($snapshot[$field]['submissionSnapshot']['payload'],JSON_THROW_ON_ERROR|JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE)).'</pre>';
                }
                $html.='</section>';
            }
        }
        $html.='<footer class="ojp-report-sheet__foot">공개일 '.self::escape((string)($snapshot['at']??'')).'</footer>';
        if (isset($snapshot['report']['body'])) {
            $initial=json_encode(['context'=>$data['context'],'reportRevision'=>$snapshot['report']['revision'],
                'assets'=>['pdfScript'=>$this->asset($this->pdfScriptUrl)]],JSON_THROW_ON_ERROR|JSON_HEX_TAG|JSON_HEX_AMP|JSON_HEX_APOS|JSON_HEX_QUOT|JSON_UNESCAPED_UNICODE);
            $html.='<section data-af-public-root><form hidden data-af-transport action="'.self::escape($this->urls->actionUrl()).'">'.$this->security->hiddenFields(WorkflowActionHandler::NAME).'</form>'
                .'<button type="button" class="ojp-button" data-af-public-pdf>보고서 PDF 다운로드</button><p role="status" data-af-status></p>'
                .'<script type="application/json" data-af-public-initial>'.$initial.'</script></section>'
                .'<script src="'.self::escape($this->asset($this->scriptUrl)).'" defer></script>';
        }
        return $html.'</article>';
    }

    private function asset(string|\Closure $value):string { return $value instanceof \Closure?$value():$value; }

    private function measurements(array $metrics):string
    {
        $html='<section class="ojp-report-sheet__section"><h2>활동 측정값</h2><p>도구에 저장된 수행 기록입니다. 교사가 승인·공개하는 점수와 문서는 아래에서 별도로 확인합니다.</p><dl class="ojp-measurement-summary">';
        foreach($metrics as $metric){
            $value=$metric['value']===null?'미측정':number_format($metric['value'],$metric['precision'],'.',',').' '.$metric['unit'];
            $detail=$metric['state']==='provisional'?'잠정 측정':($metric['state']==='unmeasured'?'완료된 측정값 없음':'저장된 측정값');
            if($metric['attempt']!==null){$detail.=' · '.$metric['attempt'].'회';}
            if($metric['version']!==null){$detail.=' · '.$metric['version'];}
            $html.='<div data-measurement-key="'.self::escape($metric['key']).'"><dt>'.self::escape($metric['label']).'</dt><dd><strong>'.self::escape($value).'</strong><small>'.self::escape($detail).'</small></dd></div>';
        }
        return $html.'</dl></section>';
    }

    private static function escape(string $value): string { return htmlspecialchars($value,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8'); }
}
