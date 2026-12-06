<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use OJ\EssayInterview\Core\Plugin;
use WP_Error;
use WP_REST_Request;

final class Rest
{
    public const NS = 'oj-essay-interview/v1';

    public static function register(): void
    {
        $assignment = '/assignments/(?P<id>[1-9][0-9]*)';
        self::route('/assignments', 'GET', 'listing', 'view');
        self::route('/assignments', 'POST', 'create', Plugin::TEACH);
        self::route('/roster', 'GET', 'roster', Plugin::TEACH);
        self::route('/contexts', 'GET', 'contexts', Plugin::TEACH);
        foreach(['GET','POST'] as $method){
            self::route($assignment.'/targets/(?P<target>[1-9][0-9]*)/students/(?P<student>[0-9]+)/workflow',$method,'workflow',Plugin::TEACH);
            self::route($assignment.'/workflow',$method,'publicWorkflow',Plugin::LEARN);
        }
        self::route($assignment . '/detail', 'GET', 'detail', Plugin::TEACH);
        self::route($assignment . '/submissions', 'GET', 'assessmentSubmissions', Plugin::TEACH);
        self::route($assignment . '/content', 'POST', 'content', Plugin::TEACH);
        self::route($assignment . '/criteria', 'POST', 'criteria', Plugin::TEACH);
        self::route($assignment . '/design', 'POST', 'design', Plugin::TEACH);
        self::route($assignment . '/copy', 'POST', 'copy', Plugin::TEACH);
        self::route($assignment . '/archive', 'POST', 'archive', Plugin::TEACH);
        self::route($assignment . '/preview', 'POST', 'preview', Plugin::TEACH);
        self::route($assignment . '/deploy', 'POST', 'deploy', Plugin::TEACH);
        self::route($assignment . '/targets/(?P<target>[1-9][0-9]*)', 'POST', 'target', Plugin::TEACH);
        $target = $assignment . '/targets/(?P<target>[1-9][0-9]*)';
        self::route($target . '/submissions', 'GET', 'submissions', Plugin::TEACH);
        self::route($target . '/report', 'GET', 'report', Plugin::TEACH);
        self::route($target . '/report', 'POST', 'saveReport', Plugin::TEACH);
        self::route($target . '/report/evidence', 'GET', 'reportEvidence', Plugin::TEACH);
        self::route($target . '/report/download', 'GET', 'downloadReport', Plugin::TEACH);
        self::route($assignment . '/note-options', 'GET', 'noteOptions', Plugin::TEACH);
        self::route($assignment . '/note-options', 'POST', 'saveNoteOptions', Plugin::TEACH);
        $note = $target . '/notes/(?P<student>[1-9][0-9]*)';
        self::route($target . '/notes/approve', 'POST', 'approveStudentNotes', Plugin::TEACH);
        self::route($note, 'GET', 'studentNote', Plugin::TEACH);
        self::route($note, 'POST', 'saveStudentNote', Plugin::TEACH);
        self::route($assignment . '/monitor', 'GET', 'monitor', Plugin::TEACH);
        self::route($assignment . '/grades', 'POST', 'grade', Plugin::TEACH);
        self::route($assignment . '/confirm', 'POST', 'confirm', Plugin::TEACH);
        self::route($assignment . '/publish', 'POST', 'publish', Plugin::TEACH);
        self::route($assignment . '/feedback-approval', 'POST', 'approveFeedback', Plugin::TEACH);
        self::route($assignment . '/feedback', 'POST', 'saveFeedback', Plugin::TEACH);
        self::route($assignment . '/report-sheets', 'GET', 'reportSheets', Plugin::TEACH);
        self::route($assignment . '/finalize', 'POST', 'finalize', Plugin::TEACH);
        self::route($assignment . '/retake', 'POST', 'retake', Plugin::TEACH);
        self::route($assignment . '/scores', 'GET', 'scores', Plugin::TEACH);
        self::route('/library', 'GET', 'library', Plugin::TEACH);
        self::route('/library', 'POST', 'saveLibrary', Plugin::TEACH);
        self::route('/library/(?P<item>[1-9][0-9]*)/remove', 'POST', 'removeLibrary', Plugin::TEACH);
        self::route('/library/(?P<item>[1-9][0-9]*)/sharing', 'GET', 'librarySharing', Plugin::TEACH);
        self::route($assignment . '/import', 'POST', 'import', Plugin::TEACH);
        self::route($assignment . '/settings', 'POST', 'settings', Plugin::TEACH);
        self::route($assignment . '/ai/(?P<kind>units|rubric|blueprint)', 'POST', 'draft', Plugin::TEACH);
        self::route($assignment . '/rehearse', 'POST', 'rehearse', Plugin::TEACH);
        self::route($assignment . '/persona-preview', 'POST', 'personaPreview', Plugin::TEACH);
        self::route($assignment . '/analysis', 'GET', 'analysis', Plugin::TEACH);
        self::route($assignment . '/summary', 'POST', 'summary', Plugin::TEACH);
        self::route($assignment . '/figures', 'POST', 'addFigure', Plugin::TEACH);
        self::route($assignment . '/figures/(?P<figure>[1-9][0-9]*)', 'POST', 'updateFigure', Plugin::TEACH);
        self::route($assignment . '/figures/(?P<figure>[1-9][0-9]*)/remove', 'POST', 'removeFigure', Plugin::TEACH);
        self::route($assignment . '/figures/(?P<figure>[1-9][0-9]*)/describe', 'POST', 'describeFigure', Plugin::TEACH);
        self::route($assignment . '/figures/(?P<figure>[1-9][0-9]*)', 'GET', 'figureImage', 'any');
        self::route($assignment . '/rephrase', 'POST', 'rephrase', Plugin::LEARN);
        self::route($assignment . '/reflection', 'POST', 'reflection', Plugin::LEARN);
        self::route($assignment . '/session', 'GET', 'session', Plugin::LEARN);
        self::route($assignment . '/help', 'POST', 'help', Plugin::LEARN);
        self::route($assignment . '/advance', 'POST', 'advance', Plugin::LEARN);
        self::route($assignment . '/stop', 'POST', 'stop', Plugin::LEARN);
        self::route($assignment . '/events', 'POST', 'event', Plugin::LEARN);
    }

    private static function route(string $path, string $method, string $callback, string $cap): void
    {
        register_rest_route(self::NS, $path, [
            'methods' => $method,
            'permission_callback' => static function (WP_REST_Request $request) use ($cap) {
                if (!is_user_logged_in()) {
                    return new WP_Error('essay_login', '로그인한 후 다시 열어 주세요.', ['status' => 401]);
                }
                if (!wp_verify_nonce($request->get_header('X-WP-Nonce') ?? '', 'wp_rest')) {
                    return new WP_Error('essay_nonce', '로그인 상태가 만료되었습니다. 페이지를 새로고침해 주세요.', ['status' => 403]);
                }
                if (!Plugin::databaseReady()) {
                    return new WP_Error('essay_schema', '평가 기록 저장소를 준비하지 못했습니다. 사이트 관리자에게 알려 주세요.', ['status' => 503]);
                }
                if (!Plugin::runtime()) {
                    return new WP_Error('essay_platform', '논술 평가 애드온 연결을 확인해 주세요.', ['status' => 503]);
                }
                if ($cap === 'any') {
                    return current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::TEACH)) || current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::LEARN));
                }
                $required = $cap === 'view' ? ($request->get_param('view') === 'teacher' ? Plugin::TEACH : Plugin::LEARN) : $cap;
                return current_user_can(AddonCapabilityKeyV1::wordpress($required));
            },
            'callback' => [self::class, $callback],
        ]);
    }

    private static function invalid(string $message): WP_Error
    {
        return new WP_Error('essay_invalid', $message, ['status' => 400]);
    }

    private static function assignment(WP_REST_Request $request): int
    {
        return (int) $request->get_url_params()['id'];
    }

    private static function body(WP_REST_Request $request): array
    {
        $body = $request->get_json_params();
        return is_array($body) ? $body : [];
    }

    private static function positive(mixed $value): ?int
    {
        return is_scalar($value) && ctype_digit((string) $value) ? (int) $value : null;
    }

    public static function listing(WP_REST_Request $request): mixed
    {
        if ($request->get_param('view') === 'teacher') {
            return Authoring::listing(get_current_user_id(), $request->get_param('archived') === '1');
        }
        $items = Store::studentListing(get_current_user_id());
        if (is_wp_error($items) || !class_exists(Participation::class)) { return $items; }
        try {
            $state = Participation::gateway()?->state(get_current_user_id());
            $active = $state['participation'] ?? null;
            if (is_array($active) && ($active['policy']['access'] ?? 'unrestricted') !== 'unrestricted') {
                $scope = $active['context'] ?? [];
                return ($scope['source'] ?? '') === 'oj-essay-interview'
                    ? array_values(array_filter($items, static fn(array $item): bool => (string) $item['id'] === (string) ($scope['assignment'] ?? ''))) : [];
            }
        } catch (\Throwable $error) { return Participation::error($error); }
        return $items;
    }

    public static function workflow(WP_REST_Request $request): mixed {
        try{$params=$request->get_url_params();return WorkflowCommands::teacher(get_current_user_id(),self::assignment($request),(int)$params['target'],(int)$params['student'],self::body($request)['command']??null);}
        catch(\DomainException $error){return new WP_Error('essay_workflow',$error->getMessage(),['status'=>in_array($error->getCode(),[403,404,409,503],true)?$error->getCode():400]);}
        catch(\Throwable){return new WP_Error('essay_workflow_unavailable','평가 문서 연결을 확인하세요. 현재 입력은 유지했습니다.',['status'=>503]);}
    }
    public static function publicWorkflow(WP_REST_Request $request): mixed {
        try{return WorkflowCommands::student(get_current_user_id(),self::assignment($request),self::body($request)['command']??null);}
        catch(\DomainException $error){return new WP_Error('essay_public_workflow',$error->getMessage(),['status'=>in_array($error->getCode(),[403,404,409,503],true)?$error->getCode():400]);}
        catch(\Throwable){return new WP_Error('essay_public_workflow_unavailable','공개 결과 연결을 확인하세요.',['status'=>503]);}
    }

    public static function roster(WP_REST_Request $request): mixed
    {
        $search = $request->get_param('search') ?? '';
        if (!is_string($search) || mb_strlen($search, 'UTF-8') > 120) {
            return self::invalid('검색어를 확인해 주세요.');
        }
        try {
            return Roster::search(get_current_user_id(), trim($search));
        } catch (\RuntimeException $e) {
            return new WP_Error('essay_roster', $e->getMessage(), ['status' => 503]);
        }
    }

    public static function contexts(WP_REST_Request $request): mixed
    {
        return Deployment::contexts(get_current_user_id());
    }

    public static function create(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        $title = $body['title'] ?? null;
        $library = $body['library'] ?? null;
        $persona = array_key_exists('persona', $body) ? $body['persona'] : AssignmentInput::DEFAULT_PERSONA;
        if (is_string($library) && preg_match('/\A(?:[1-9][0-9]*|builtin-[0-9]+)\z/', $library)) {
            return Authoring::createFrom(get_current_user_id(), is_string($title) ? trim($title) : '', $library, $persona);
        }
        return is_string($title) ? Authoring::create(get_current_user_id(), $title, $persona) : self::invalid('평가 이름을 입력해 주세요.');
    }

    public static function library(WP_REST_Request $request): mixed
    {
        return Library::listing(get_current_user_id());
    }

    public static function saveLibrary(WP_REST_Request $request): mixed
    {
        return Library::save(get_current_user_id(), self::body($request));
    }

    public static function removeLibrary(WP_REST_Request $request): mixed
    {
        return Library::remove(get_current_user_id(), (int) $request->get_url_params()['item']);
    }

    public static function librarySharing(WP_REST_Request $request): mixed
    {
        return Library::sharing(get_current_user_id(), (int) $request->get_url_params()['item']);
    }

    public static function import(WP_REST_Request $request): mixed
    {
        $library = self::body($request)['library'] ?? null;
        return is_string($library) && preg_match('/\A(?:[1-9][0-9]*|builtin-[0-9]+)\z/', $library)
            ? Authoring::import(self::assignment($request), get_current_user_id(), $library) : self::invalid('가져올 항목을 다시 골라 주세요.');
    }

    public static function settings(WP_REST_Request $request): mixed
    {
        return Authoring::saveSettings(self::assignment($request), get_current_user_id(), self::body($request)['settings'] ?? null);
    }

    public static function draft(WP_REST_Request $request): mixed
    {
        return Authoring::draft(self::assignment($request), get_current_user_id(), (string) $request->get_url_params()['kind'], self::body($request));
    }

    public static function rehearse(WP_REST_Request $request): mixed
    {
        return Authoring::rehearse(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function personaPreview(WP_REST_Request $request): mixed
    {
        return Authoring::personaPreview(self::assignment($request), get_current_user_id(), self::body($request)['questions'] ?? null);
    }

    public static function analysis(WP_REST_Request $request): mixed
    {
        $target = self::positive($request->get_param('target') ?? 0);
        return Grading::analysis(self::assignment($request), get_current_user_id(), $target ?? 0);
    }

    public static function summary(WP_REST_Request $request): mixed
    {
        return Grading::summary(self::assignment($request), get_current_user_id());
    }

    private static function reportScope(WP_REST_Request $request): array
    {
        return [self::assignment($request), get_current_user_id(), (int) $request->get_url_params()['target']];
    }

    public static function noteOptions(WP_REST_Request $request): mixed
    {
        return StudentNotes::settings(self::assignment($request), get_current_user_id(), null);
    }

    public static function saveNoteOptions(WP_REST_Request $request): mixed
    {
        return StudentNotes::settings(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function studentNote(WP_REST_Request $request): mixed
    {
        return StudentNotes::record(...[...self::reportScope($request), (int) $request->get_url_params()['student'], null]);
    }

    public static function saveStudentNote(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        if (!in_array($body['action'] ?? '', ['save', 'approve', 'include', 'exclude'], true)) {
            return self::invalid('특기사항 작업을 확인해 주세요.');
        }
        return StudentNotes::record(...[...self::reportScope($request), (int) $request->get_url_params()['student'], $body]);
    }

    /** 특기사항 일괄 승인: per-student results; the note's revision and evidence key are checked for each student. */
    public static function approveStudentNotes(WP_REST_Request $request): mixed
    {
        return StudentNotes::approveMany(...[...self::reportScope($request), self::body($request)['students'] ?? null]);
    }

    public static function submissions(WP_REST_Request $request): mixed
    {
        $student = self::positive($request->get_param('student') ?? 0);
        $attempt = $request->get_param('attempt');
        if ($student === null || ($attempt !== null && (!$student || !self::positive($attempt)))) {
            return self::invalid('학생과 회차를 확인해 주세요.');
        }
        return DeploymentReport::activity(...[...self::reportScope($request), false, $student, $attempt === null ? null : (int) $attempt]);
    }

    public static function assessmentSubmissions(WP_REST_Request $request): mixed
    {
        $target = self::positive($request->get_param('target') ?? 0);
        return $target === null ? self::invalid('배포본을 확인해 주세요.')
            : DeploymentReport::submissions(self::assignment($request), get_current_user_id(), $target);
    }

    public static function report(WP_REST_Request $request): mixed
    {
        return DeploymentReport::read(...self::reportScope($request));
    }

    public static function saveReport(WP_REST_Request $request): mixed
    {
        return DeploymentReport::save(...[...self::reportScope($request), self::body($request)]);
    }

    public static function reportEvidence(WP_REST_Request $request): mixed
    {
        $student = self::positive($request->get_param('student') ?? 0);
        return $student === null ? self::invalid('학생 번호를 확인해 주세요.')
            : DeploymentReport::activity(...[...self::reportScope($request), true, $student]);
    }

    public static function downloadReport(WP_REST_Request $request): mixed
    {
        return DeploymentReport::download(...self::reportScope($request));
    }

    private static function figure(WP_REST_Request $request): int
    {
        return (int) $request->get_url_params()['figure'];
    }

    public static function addFigure(WP_REST_Request $request): mixed
    {
        return Figures::add(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function updateFigure(WP_REST_Request $request): mixed
    {
        return Figures::update(self::assignment($request), get_current_user_id(), self::figure($request), self::body($request));
    }

    public static function removeFigure(WP_REST_Request $request): mixed
    {
        return Figures::remove(self::assignment($request), get_current_user_id(), self::figure($request));
    }

    public static function describeFigure(WP_REST_Request $request): mixed
    {
        return Figures::describe(self::assignment($request), get_current_user_id(), self::figure($request), self::body($request));
    }

    public static function figureImage(WP_REST_Request $request): mixed
    {
        return Figures::image(self::assignment($request), self::figure($request), get_current_user_id());
    }

    public static function rephrase(WP_REST_Request $request): mixed
    {
        $turn = self::body($request)['turn'] ?? null;
        return self::validTurn($request, $turn)
            ? Store::rephrase(self::assignment($request), get_current_user_id(), $turn) : self::invalid('문항 번호를 확인해 주세요.');
    }

    public static function reflection(WP_REST_Request $request): mixed
    {
        $text = self::body($request)['text'] ?? null;
        return is_string($text) ? Store::reflect(self::assignment($request), get_current_user_id(), $text) : self::invalid('성찰을 적어 주세요.');
    }

    public static function detail(WP_REST_Request $request): mixed
    {
        return Authoring::detail(self::assignment($request), get_current_user_id(), true);
    }

    public static function content(WP_REST_Request $request): mixed
    {
        return Authoring::saveContent(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function criteria(WP_REST_Request $request): mixed
    {
        return Authoring::saveCriteria(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function design(WP_REST_Request $request): mixed
    {
        return Authoring::saveDesign(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function copy(WP_REST_Request $request): mixed
    {
        return Authoring::copy(self::assignment($request), get_current_user_id());
    }

    public static function archive(WP_REST_Request $request): mixed
    {
        $archived = self::body($request)['archived'] ?? null;
        return is_bool($archived) ? Authoring::archive(self::assignment($request), get_current_user_id(), $archived)
            : self::invalid('보관 여부를 확인해 주세요.');
    }

    public static function preview(WP_REST_Request $request): mixed
    {
        return Deployment::preview(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function deploy(WP_REST_Request $request): mixed
    {
        return Deployment::deploy(self::assignment($request), get_current_user_id(), self::body($request));
    }

    public static function target(WP_REST_Request $request): mixed
    {
        return Deployment::updateTarget(self::assignment($request), get_current_user_id(),
            (int) $request->get_url_params()['target'], self::body($request));
    }

    public static function monitor(WP_REST_Request $request): mixed
    {
        $student = self::positive($request->get_param('student') ?? 0);
        $attempt = $request->get_param('attempt');
        if ($student === null || ($attempt !== null && self::positive($attempt) === null)) {
            return self::invalid('기록을 확인할 학생을 다시 선택해 주세요.');
        }
        $query = ['student' => $student];
        $rosterScope = $request->get_param('rosterScope');
        if ($rosterScope !== null) {
            if ($rosterScope !== 'current') { return self::invalid('명단 조회 범위를 확인해 주세요.'); }
            $query['rosterScope'] = 'current';
        }
        $target=$request->get_param('target');
        if ($target !== null) {
            if (!self::positive($target)) { return self::invalid('배포본을 확인해 주세요.'); }
            $query['target']=(int)$target;
        }
        if ($attempt !== null) {
            $query['attempt'] = (int) $attempt;
        }
        return Grading::progress(self::assignment($request), get_current_user_id(), $query);
    }

    public static function grade(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        $student = $body['student'] ?? null;
        if (!is_int($student) || $student < 1) {
            return self::invalid('채점할 학생을 다시 선택해 주세요.');
        }
        $approve = $body['approveFeedback'] ?? null;
        if ($approve !== null && !is_bool($approve)) {
            return self::invalid('피드백 승인 여부를 확인해 주세요.');
        }
        return Grading::save(self::assignment($request), get_current_user_id(), $student, $body['items'] ?? null, self::writeTarget($body),
            $body['summary'] ?? null, $approve);
    }

    public static function approveFeedback(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        return Grading::approveFeedback(self::assignment($request), get_current_user_id(), $body['students'] ?? null, self::writeTarget($body));
    }

    /** D-017 보고서 단계: one student's feedback set, saved (and optionally approved) apart from the score. */
    public static function saveFeedback(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        $student = $body['student'] ?? null;
        $approve = $body['approve'] ?? false;
        if (!is_int($student) || $student < 1 || !is_bool($approve)) {
            return self::invalid('피드백을 저장할 학생을 다시 선택해 주세요.');
        }
        return Grading::saveFeedback(self::assignment($request), get_current_user_id(), $student, self::writeTarget($body),
            $body['summary'] ?? null, $body['criteria'] ?? null, $approve);
    }

    public static function reportSheets(WP_REST_Request $request): mixed
    {
        $target = self::positive($request->get_param('target') ?? 0);
        $students = $request->get_param('students');
        if ($target === null || ($students !== null && (!is_string($students) || strlen($students) > 12000 || !preg_match('/\A[1-9][0-9]*(?:,[1-9][0-9]*)*\z/', $students)))) {
            return self::invalid('출력할 학생을 다시 선택해 주세요.');
        }
        return Grading::sheets(self::assignment($request), get_current_user_id(), $target,
            $students === null ? null : array_map('intval', explode(',', $students)));
    }

    public static function confirm(WP_REST_Request $request): mixed
    {
        $body=self::body($request);
        return Grading::confirm(self::assignment($request), get_current_user_id(), $body['students'] ?? null,self::writeTarget($body));
    }

    public static function publish(WP_REST_Request $request): mixed
    {
        $body=self::body($request);
        return Grading::publish(self::assignment($request), get_current_user_id(), $body['students'] ?? null,self::writeTarget($body), $body['options'] ?? null);
    }

    private static function writeTarget(array $body): int
    {
        if (!array_key_exists('target',$body)) { return 0; } // Existing assignment-level clients.
        return is_int($body['target']) && $body['target']>0 ? $body['target'] : -1;
    }

    public static function finalize(WP_REST_Request $request): mixed
    {
        return Grading::finalize(self::assignment($request), get_current_user_id(), self::body($request)['students'] ?? null);
    }

    public static function retake(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        $student = $body['student'] ?? null;
        if (!is_int($student) || $student < 1) {
            return self::invalid('재응시를 열 학생을 다시 선택해 주세요.');
        }
        return Deployment::retake(self::assignment($request), get_current_user_id(), $student, $body);
    }

    public static function scores(WP_REST_Request $request): mixed
    {
        $target = self::positive($request->get_param('target') ?? 0);
        return Grading::scores(self::assignment($request), get_current_user_id(), $request->get_param('confirmed') === '1', $target ?? 0);
    }

    public static function session(WP_REST_Request $request): mixed
    {
        return Store::session(self::assignment($request), get_current_user_id());
    }

    public static function advance(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        $turn = $body['turn'] ?? null;
        $answer = $body['answer'] ?? null;
        $attempt = $body['attempt'] ?? null;
        if ($attempt !== null && (!is_int($attempt) || $attempt < 1)) {
            return self::invalid('현재 응시 회차를 확인해 주세요.');
        }
        if (!self::validTurn($request, $turn, 0)
            || ($answer !== null && !AssignmentInput::validText($answer, 6000))) {
            return self::invalid('문항 번호를 확인하고 답변을 6,000자 이내로 입력해 주세요.');
        }
        return Store::advance(self::assignment($request), get_current_user_id(), $turn, $answer, $attempt);
    }

    private static function validTurn(WP_REST_Request $request, mixed $turn, int $minimum = 1): bool
    {
        if (!is_int($turn) || $turn < $minimum || $turn > 65535) { return false; }
        if ($turn <= AssignmentInput::MAX_QUESTIONS) { return true; }
        $row = Store::row(self::assignment($request), get_current_user_id());
        return !is_wp_error($row) && Store::isSocratic($row);
    }

    public static function stop(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        $attempt = $body['attempt'] ?? null;
        $turn = $body['turn'] ?? null;
        $answer = $body['answer'] ?? null;
        if (is_string($answer) && trim($answer) === '') { $answer = null; }
        if (!is_int($attempt) || $attempt < 1 || !self::validTurn($request, $turn)
            || ($answer !== null && !AssignmentInput::validText($answer, 6000))) {
            return self::invalid('현재 회차·문항과 선택한 최종 답변을 확인해 주세요.');
        }
        return Store::stop(self::assignment($request), get_current_user_id(), $attempt, $turn, $answer);
    }

    public static function help(WP_REST_Request $request): mixed
    {
        $body = self::body($request);
        $turn = $body['turn'] ?? null;
        $question = $body['question'] ?? null;
        $requestId = $body['requestId'] ?? null;
        if (!self::validTurn($request, $turn) || !AssignmentInput::validText($question, 1000)
            || !is_string($requestId) || !preg_match('/\A[A-Za-z0-9_-]{8,64}\z/', $requestId)) {
            return self::invalid('현재 문항에서 도움 질문을 1,000자 이내로 입력해 주세요.');
        }
        return Store::help(self::assignment($request), get_current_user_id(), $turn, $question, $requestId);
    }

    public static function event(WP_REST_Request $request): mixed
    {
        if (class_exists(Participation::class)) {
            $row = Store::row(self::assignment($request), get_current_user_id(), studentView: true);
            if (is_wp_error($row)) { return $row; }
            try {
                if (Participation::view($row) !== null) { return ['stored' => false, 'collectorOwner' => 'core']; }
            } catch (\Throwable $error) { return Participation::error($error); }
        }
        $body = self::body($request);
        if (!is_string($body['event'] ?? null) || !is_string($body['eventId'] ?? null)) {
            return self::invalid('화면 상태 기록을 확인해 주세요.');
        }
        $occurredAt = $body['occurredAt'] ?? null;
        $turn = $body['turn'] ?? null;
        $detail = $body['detail'] ?? null;
        $attempt = $body['attempt'] ?? null;
        $state = $body['state'] ?? null;
        if (($occurredAt !== null && (!is_string($occurredAt) || strlen($occurredAt) > 40))
            || ($turn !== null && !self::validTurn($request, $turn, 0))
            || ($detail !== null && !is_int($detail)) || ($attempt !== null && (!is_int($attempt) || $attempt < 1))
            || ($state !== null && !FocusSignals::validState($state))) {
            return self::invalid('화면 상태의 관측 시각과 문항 번호를 확인해 주세요.');
        }
        return Store::focus(self::assignment($request), get_current_user_id(),
            $body['event'], $body['eventId'], $occurredAt, $turn, $detail, $attempt, $state);
    }
}
