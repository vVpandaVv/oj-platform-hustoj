<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation\Action;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionAccessGuard;
use CodingPanda\OjPlatform\Modules\Auth\Contract\ActionResponse;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassProblemAssessment;
use CodingPanda\OjPlatform\Ui\Message\MessageTone;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;
use DomainException;
use Throwable;

final class ClassAssessmentAction implements ActionHandler
{
    public const NAME = 'oj_class_problem_assessment';

    public function __construct(
        private readonly ClassProblemAssessment $service,
        private readonly ActionAccessGuard $guard,
        private readonly ActionResponse $responses,
        private readonly ErrorReporter $errors,
        private readonly ?\CodingPanda\OjPlatform\Modules\Classes\Application\ClassTeacherAssessment $teacherGrades = null
    ) {}

    public function handle(HttpRequest $request): HttpResponse
    {
        $actor = 0;
        $classId = $request->bodyInt('class_id');
        $revision = $request->bodyInt('revision', -1);
        $return = self::returnTo($request);
        try {
            $actor = $this->guard->authenticatedActor(self::NAME, $request)->userId();
            $op = $request->bodyString('operation');
            if (in_array($op,['teacher_save','teacher_save_next','teacher_engine','teacher_confirm'],true)) {
                if (!$this->teacherGrades) { throw new DomainException('교사 직접 채점 서비스를 확인하세요.'); }
                $items=$request->body()['items']??[];
                if (!is_array($items)) { throw new DomainException('항목별 채점 입력을 확인하세요.'); }
                foreach ($items as &$item) { if (is_array($item) && ($item['level']??null)==='') { $item=['ungraded'=>true]; } } unset($item);
                $this->teacherGrades->save($actor,$classId,$request->bodyInt('student'),$revision,$request->bodyInt('result_revision',-1),
                    $request->bodyString('source_hash'),$items,$request->bodyString('teacher_reason'),$request->bodyString('command_id'),
                    $op==='teacher_confirm',$op==='teacher_engine',$request->bodyString('draft_hash'));
                $next=$op==='teacher_save_next'?$request->bodyInt('next_student'):$request->bodyInt('student');
                return $this->responses->redirect('/oj-console/classes/'.$classId.'/progress?assessment=grading&deployment='.$request->bodyInt('return_deployment').'&student='.$next.'#native-grade-student',
                    new UiMessage('classes.teacher_grade_saved',MessageTone::Success,'교사 루브릭 채점',$op==='teacher_confirm'?'점수를 확정했습니다. 학생 공개는 별도입니다.':'학생 채점 초안을 저장했습니다.'),$actor);
            } elseif (in_array($op, ['save','deploy'], true)) {
                $definition = json_decode($request->bodyString('definition'), true, 32);
                if (!is_array($definition)) { throw new DomainException('평가 문제와 루브릭 표를 확인하세요.'); }
                $this->service->save($actor, $classId, $revision, $definition,
                    $request->bodyString('start'), $request->bodyString('end'), $op === 'deploy',
                    $request->bodyString('correction_reason'), $request->bodyString('correction_scope') === 'selected' ? $request->bodyIntList('correction_students') : null);
            } elseif (in_array($op, ['confirm','publish'], true)) {
                $this->service->record($actor, $classId, $request->bodyInt('student'), $revision,
                    $request->bodyInt('result_revision', -1), $request->bodyString('fingerprint'), $op === 'publish', self::publishOptions($request));
            } elseif (in_array($op, ['feedback','feedback_approve'], true)) {
                $fields = [];
                foreach (array_keys(ClassProblemAssessment::FEEDBACK_FIELDS) as $key) { $fields[$key] = $request->bodyString('feedback_'.$key); }
                $this->service->saveFeedback($actor, $classId, $request->bodyInt('student'), $revision,
                    $request->bodyInt('result_revision', -1), $fields, $op === 'feedback_approve');
            } elseif (in_array($op, ['note','note_approve'], true)) {
                $this->service->saveNote($actor, $classId, $request->bodyInt('student'), $revision, $request->bodyInt('result_revision', -1),
                    $request->bodyString('note_basis'), $request->bodyString('note_text'), $op === 'note_approve');
            } elseif (in_array($op, ['bulk_confirm','bulk_feedback_approve','bulk_note_approve','bulk_publish'], true)) {
                $expected = [];
                $tokens = $request->body()['expect'] ?? [];
                foreach (is_array($tokens) ? $tokens : [] as $student=>$token) {
                    if (is_scalar($token) && preg_match('/^\d+$/', (string) $student) === 1) { $expected[(int) $student] = (string) $token; }
                }
                $results = $this->service->bulk($actor, $classId, substr($op, 5), $request->bodyIntList('students'), $expected,
                    $op === 'bulk_publish' ? self::publishOptions($request) : []);
                return $this->responses->redirect('/oj-console/classes/'.$classId.'/progress'.$return, self::bulkNotice($op, $results), $actor);
            } else { throw new DomainException('평가 작업을 선택하세요.'); }
            $notice = new UiMessage('classes.assessment_saved', MessageTone::Success, '문제 풀이 평가',
                ['save'=>'작업본을 저장했습니다.', 'deploy'=>'배포한 평가의 대상과 기준을 저장했습니다.',
                'confirm'=>'점수를 승인했습니다. 아직 학생에게는 보이지 않습니다.', 'publish'=>'승인한 결과를 학생에게 공개했습니다.',
                'feedback'=>'피드백을 저장했습니다. 내용을 바꾸면 피드백 승인이 해제됩니다.',
                'feedback_approve'=>'피드백을 승인했습니다. 결과를 다시 공개해야 학생에게 보입니다.',
                'note'=>'특기사항을 저장했습니다. 내용을 바꾸면 특기사항 승인이 해제됩니다.',
                'note_approve'=>'특기사항을 승인했습니다. 결과 공개 때 "특기사항도 공개"를 켜야 학생에게 보입니다.'][$op]);
        } catch (Throwable $error) {
            if (!$error instanceof DomainException) { $this->errors->report($error); }
            $notice = new UiMessage('classes.assessment_error', MessageTone::Danger, '문제 풀이 평가',
                $error instanceof DomainException ? $error->getMessage() : '평가를 저장하지 못했습니다.');
        }
        return $this->responses->redirect('/oj-console/classes/'.$classId.'/progress'.$return, $notice, $actor);
    }

    /** @return array{scope:string,feedback:bool,notes:bool} 결과 공개 확인 창의 선택 (D-017) */
    private static function publishOptions(HttpRequest $request): array
    {
        return ClassProblemAssessment::publishOptions(['scope'=>$request->bodyString('publish_scope'),
            'feedback'=>$request->bodyString('publish_options') === '1' ? $request->bodyString('publish_feedback') === '1' : true,
            'notes'=>$request->bodyString('publish_notes') === '1']);
    }

    /** Back to the same step, deployment filter and selected student; only known phases and integers are carried. */
    private static function returnTo(HttpRequest $request): string
    {
        $phase = $request->bodyString('return_phase');
        if (!in_array($phase, ['grading','report'], true)) { return ''; }
        $query = '?assessment='.$phase;
        foreach (['deployment'=>'return_deployment','student'=>'return_student'] as $key=>$field) {
            $value = $request->bodyInt($field);
            if ($value > 0) { $query .= '&'.$key.'='.$value; }
        }
        $filter = $request->bodyString('return_filter');
        if (preg_match('/^[a-z]{1,12}$/', $filter) === 1) { $query .= '&filter='.$filter; }
        return $query.($phase === 'grading' ? '#assessment-grades' : '#assessment-report');
    }

    /** @param list<array{student:int,name:string,outcome:string,reason:string}> $results */
    private static function bulkNotice(string $op, array $results): UiMessage
    {
        $label = ['bulk_confirm'=>'점수 일괄 승인','bulk_feedback_approve'=>'피드백 일괄 승인','bulk_note_approve'=>'특기사항 일괄 승인',
            'bulk_publish'=>'결과 일괄 공개'][$op];
        $counts = ['done'=>0,'skipped'=>0,'failed'=>0];
        $details = [];
        foreach ($results as $result) {
            ++$counts[$result['outcome']];
            if ($result['outcome'] !== 'done') {
                $details[] = $result['name'].' '.($result['outcome'] === 'failed' ? '실패' : '건너뜀').'('.$result['reason'].')';
            }
        }
        $body = '성공 '.$counts['done'].'명 · 건너뜀 '.$counts['skipped'].'명 · 실패 '.$counts['failed'].'명';
        if ($details) {
            $body .= ' — '.implode(', ', array_slice($details, 0, 30)).(count($details) > 30 ? ' 외 '.(count($details) - 30).'명' : '');
        }
        $tone = $counts['failed'] ? MessageTone::Warning : ($details ? MessageTone::Info : MessageTone::Success);
        return new UiMessage('classes.assessment_bulk', $tone, $label, $body);
    }
}
