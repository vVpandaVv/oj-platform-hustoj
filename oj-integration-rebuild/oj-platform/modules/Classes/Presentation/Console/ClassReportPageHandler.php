<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation\Console;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassHtml;
use CodingPanda\OjPlatform\Modules\Submissions\Contract\SubmissionRejudgeControlRenderer;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassAssessmentView;
use CodingPanda\OjPlatform\Modules\Classes\Presentation\ClassAssessmentReceipts;
use CodingPanda\OjPlatform\Ui\View\AssessmentShell;
use DomainException;

final class ClassReportPageHandler implements RouteHandler
{
    public function __construct(
        private readonly ConsoleResponder $pages,
        private readonly CurrentAccountProvider $accounts,
        private readonly ClassService $classes,
        private readonly ActionUrlProvider $actionUrls,
        private readonly ActionSecurity $security,
        private readonly SubmissionRejudgeControlRenderer $rejudgeControls,
        private readonly ClassHtml $html,
        private readonly ?\CodingPanda\OjPlatform\Modules\PublicUi\Contract\NativeLearningCatalog $nativeLearning = null,
        private readonly ?ClassProblemAssessment $assessment = null,
        private readonly ?\Closure $receiptSource = null,
        private readonly ?\Closure $workflowRead = null,
        private readonly array $workflowAssets = []
    ) {
    }

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $identity = $this->accounts->current()->identity();
        $actorId = $identity?->userId() ?? 0;
        $classId = (int) ($route->parameters()['class_id'] ?? 0);
        $submissions = str_ends_with($route->route()->key(), '.submissions');
        $library = $request->queryString('rubric_library');
        if ($library !== '' && !$submissions && $this->assessment) {
            try {
                $class = $this->classes->findManaged($classId,$actorId);
                if ($class->isDeleted() || !$this->classes->canManage($actorId,$class)) { throw new DomainException(); }
                $before = $request->queryString('before','0');
                if (!ctype_digit($before) || strlen($before) > 18) { throw new DomainException(); }
                if ($library === 'problems') {
                    $inventory = $this->assessment->editorInventory($actorId,$classId);
                    $titles = $this->classes->workspaceProblemTitles($classId,$actorId,array_keys($inventory['editorWindows']));
                    $page = ClassAssessmentView::catalogue($inventory,$titles);
                } elseif ($library === 'classes') {
                    $page = $this->assessment->rubricPage($actorId,$classId,(int)$before);
                } else {
                    $source = \CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\ClassAssessmentAssets::rubricSources($actorId)[$library] ?? null;
                    if ($source === null) { throw new DomainException(); }
                    $page = ($source['page'])($actorId,(int)$before);
                }
                return new HttpResponse(200,['Content-Type'=>'application/json; charset=utf-8','Cache-Control'=>'private, no-store',
                    'X-Content-Type-Options'=>'nosniff'], json_encode($page, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            } catch (DomainException) { return HttpResponse::forbidden('등록한 루브릭을 읽을 권한이 없습니다.'); }
        }
        $phase = $request->queryString('assessment');
        if ($request->queryString('student_work') === '1') {
            $headers = ['Content-Type'=>'application/json; charset=utf-8', 'Cache-Control'=>'private, no-store', 'X-Content-Type-Options'=>'nosniff'];
            $students = $request->queryString('students');
            $snapshotText = $request->queryString('snapshots');
            if ($phase !== 'report' || $route->route()->key() !== 'console.classes.progress' || !$this->assessment
                || preg_match('/^[1-9]\d{0,17}(,[1-9]\d{0,17}){0,99}$/', $students) !== 1
                || preg_match('/^[1-9]\d{0,17}:[a-f0-9]{64}(,[1-9]\d{0,17}:[a-f0-9]{64}){0,99}$/', $snapshotText) !== 1) {
                return new HttpResponse(400, $headers, '{"work":{}}');
            }
            try {
                $snapshots = [];
                foreach (explode(',', $snapshotText) as $pair) { [$student,$token] = explode(':',$pair); $snapshots[(int)$student] = $token; }
                $work = $this->assessment->reportStudentWork($actorId, $classId, array_map('intval', explode(',', $students)),
                    fn(int $sid, array $record): ?string => $this->receiptSource
                        ? ($this->receiptSource)($actorId, $identity?->userLogin() ?? '', $classId, $sid, $record) : null, $snapshots);
                return new HttpResponse(200, $headers, json_encode(['work'=>(object) $work,'snapshots'=>(object) $snapshots], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
            } catch (DomainException) { return new HttpResponse(403, $headers, '{"work":{}}'); }
        }
        // D-017: the rail starts at 평가 기준·배포; the old 개요 link opens that step.
        if ($phase === 'overview') { $phase = 'criteria'; }
        $base = '/oj-console/classes/'.$classId.'/progress?assessment=';
        $deployment = max(0, min(1000000, (int) $request->queryString('deployment', '0')));
        $view = ['deployment'=>$deployment, 'q'=>mb_substr($request->queryString('q'), 0, 100, 'UTF-8'),
            'filter'=>$request->queryString('filter'), 'student'=>max(0, (int) $request->queryString('student', '0')),
            'edit'=>$request->queryString('edit') === '1', 'style'=>\CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\ClassAssessmentAssets::style()];
        try {
            if ($phase !== '') {
                if (!$this->assessment || $route->route()->key() !== 'console.classes.progress'
                    || !in_array($phase,['criteria','receipts','grading','report'],true)) { throw new DomainException('평가를 볼 수 없습니다.'); }
                $class = $this->classes->findManaged($classId,$actorId);
                if ($class->isDeleted()) { throw new DomainException('보관된 수업입니다.'); }
                if ($phase === 'receipts') {
                    $state = $this->assessment->teacher($actorId,$classId,receipts:true);
                    $content = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item($class->name().' · 문제 풀이 평가',
                        '/oj-console/classes','수업 목록','학습 현황',$this->html->tabs($classId,'progress',true),actions:AssessmentShell::button($actorId))
                        .'<link rel="stylesheet" href="'.$this->html->escape($view['style']).'">'
                        .ClassAssessmentReceipts::phases($base,$phase,(bool)$state['rows'],$deployment)
                        .ClassAssessmentReceipts::render($state,$base,false,$request->queryString('received')==='1',
                            (int)$request->queryString('submission'),fn(int $sid,array $record): ?string =>
                                $this->receiptSource ? ($this->receiptSource)($actorId,$identity->userLogin(),$classId,$sid,$record) : null,
                            $view + ['classId'=>$classId,'className'=>$class->name()]);
                    return $this->pages->respond('문제 풀이 평가',$content,'classes.index',$request);
                }
            }
            $report = $this->classes->report(
                $actorId,
                $identity?->userLogin() ?? '',
                $classId
            );
        } catch (DomainException $error) {
            return $this->pages->respond(
                '수업 보고서',
                '<div class="ojp-empty-state"><h1>보고서를 볼 수 없습니다.</h1><p>'
                    . $this->html->escape($error->getMessage()) . '</p></div>',
                'classes.index',
                $request,
                403
            );
        }
        $title = $submissions ? '제출 현황' : '학습 현황';
        $sort = $request->queryString('sort', 'progress-desc');
        $content = $phase !== '' ? '' : \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item($report->class()->name(), '/oj-console/classes', '수업 목록', $title,
            $this->html->tabs($classId, $submissions ? 'submissions' : 'progress', true), '',
            '<form method="post" action="' . $this->html->escape($this->actionUrls->actionUrl()) . '">'
            . $this->security->hiddenFields('oj_class_export_progress')
            . '<input type="hidden" name="class_id" value="' . $classId . '">'
            . '<button class="ojp-button" type="submit">CSV 내보내기</button></form>')
            . ($this->nativeLearning?->classAssignments($request, $classId, true) ?? '')
            . ($submissions
                ? $this->rejudgeControls->render(
                    '/oj-console/classes/' . $classId . '/submissions'
                ) . $this->html->submissionTable($report, true, true)
                : $this->html->reportTable(
                    $report,
                    $sort,
                    '/oj-console/classes/' . $classId . '/progress'
                ));

        if (!$submissions && $this->assessment && !$report->class()->isDeleted() && $this->classes->canManage($actorId, $report->class())) {
            $state = $this->assessment->teacher($actorId, $classId,
                max(0,(int)$request->queryString('assessment_history_page','0')), max(0,(int)$request->queryString('assessment_student','0')));
            $state['rubricSources'] = ['classes'=>'내 수업 루브릭']
                + array_map(static fn(array $source):string => $source['label'],
                    \CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\ClassAssessmentAssets::rubricSources($actorId));
            if ($phase !== '') {
                $content = \CodingPanda\OjPlatform\Ui\View\WorkbenchBar::item($report->class()->name().' · 문제 풀이 평가',
                    '/oj-console/classes','수업 목록','학습 현황',$this->html->tabs($classId,'progress',true),actions:AssessmentShell::button($actorId))
                    .ClassAssessmentReceipts::phases($base,$phase,(bool)$state['rows'],$deployment);
            }
            if ($phase === 'grading' && $request->queryString('download') === 'csv') {
                return new HttpResponse(200, ['Content-Type'=>'text/csv; charset=utf-8','Cache-Control'=>'private, no-store',
                    'X-Content-Type-Options'=>'nosniff','Content-Disposition'=>'attachment; filename="class-'.$classId.'-assessment-scores.csv"'],
                    ClassAssessmentView::csv($state, $deployment));
            }
            if ($phase === 'report' && $this->workflowRead !== null && $state['rows']) {
                // A selected native deployment is the shared assignment; never mix versions in a batch roster.
                $rows=array_filter($state['rows'],static fn(array $row):bool=>$deployment===0||(int)$row['version']===$deployment);
                $selected=(int)$view['student'];
                if ($selected===0 || !isset($rows[$selected])) $selected=(int)(array_key_first($rows)??0);
                if ($selected>0) {
                    $version=(int)$rows[$selected]['version'];
                    $context=['source'=>'core-classes','evaluation'=>(string)$classId,'assignment'=>(string)$version,'student'=>$selected];
                    try {
                        $data=($this->workflowRead)($actorId,$context);
                        if (($data['source']['teacher']??false)!==true || ($data['context']??null)!==$context) throw new DomainException('현재 배포 판의 교사 평가 권한을 확인하세요.');
                        $assets=[];
                        foreach ($this->workflowAssets as $key=>$value) $assets[$key]=$value instanceof \Closure?$value():$value;
                        if (!is_string($assets['css']??null) || !is_string($assets['js']??null) || !is_string($assets['pdf']??null)) throw new DomainException('공통 평가 문서 도구의 연결을 확인하세요. 기존 수기 기록은 아래에 보존되어 있습니다.');
                        $view['workflow']=['actor'=>$actorId,'state'=>$data,'assets'=>$assets,
                            'actionUrl'=>$this->actionUrls->actionUrl(),'nonce'=>$this->security->hiddenFields('oj_assessment_workflow')];
                        $view['student']=$selected;$view['deployment']=$version;
                    } catch (DomainException $error) {
                        $view['workflowNotice']=$error->getMessage();
                    } catch (\Throwable) {
                        $view['workflowNotice']='공통 평가 문서를 불러오지 못했습니다. 기존 수기 기록을 보존했으며 연결을 확인한 뒤 다시 열어 주세요.';
                    }
                }
            }
            if(in_array($phase,['criteria','receipts'],true)){$content.=$this->assessment->participationPanel($actorId,$classId,true);}
            $content .= ClassAssessmentView::teacher($report, $state,
                $this->actionUrls->actionUrl(), $this->security->hiddenFields('oj_class_problem_assessment'),
                \CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\ClassAssessmentAssets::editor(), $phase,
                \CodingPanda\OjPlatform\Modules\Classes\Infrastructure\WordPress\ClassAssessmentAssets::report(), $view);
        }
        return $this->pages->respond(
            $title,
            $content,
            'classes.index',
            $request
        );
    }
}
