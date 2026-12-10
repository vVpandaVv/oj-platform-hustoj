<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Rest\Controllers;

use OjCodeLab\Addon\Context_Resolver;
use OjCodeLab\Database\Dataset_Repository;
use OjCodeLab\Projects\Ai_Assessment;
use OjCodeLab\Projects\Verification;
use OjCodeLab\Projects\Draft_Grade;
use OjCodeLab\Projects\Deployment_Report;
use OjCodeLab\Projects\Special_Notes;
use OjCodeLab\Projects\Project_Access;
use OjCodeLab\Projects\Project_Cells;
use OjCodeLab\Projects\Project_Repository;
use OjCodeLab\Projects\Project_Schema;
use OjCodeLab\Projects\Submission_Repository;
use OjCodeLab\Projects\Work_Repository;
use OjCodeLab\Support\Capabilities;
use OjCodeLab\Support\Shared_Content;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Teacher side of project assignments: templates, assigning to a class or
 * group, the progress roster, one learner's work and grading. Grading is
 * manual and complete on its own; optional checks (server run, AI draft)
 * are later additions that never gate this flow.
 */
final class Project_Teacher_Controller {
    public const UUID = '(?P<id>[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12})';

    public static function register_routes(): void {
        $ns = 'oj-code-lab/v1';
        $can = array(__CLASS__, 'can_manage');
        register_rest_route($ns, '/projects', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'index'), 'permission_callback' => $can),
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'create'), 'permission_callback' => $can),
        ));
        register_rest_route($ns, '/projects/' . self::UUID, array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'show'), 'permission_callback' => $can),
            array('methods' => 'PUT', 'callback' => array(__CLASS__, 'update'), 'permission_callback' => $can),
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/design-review', [
            'methods'=>'POST','callback'=>[self::class,'design_review'],'permission_callback'=>$can,
        ]);
        register_rest_route($ns, '/projects/' . self::UUID . '/status', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'status'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/assign', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'assign'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/learners', array(
            'methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'roster'), 'permission_callback' => $can,
        ));
        foreach (['report' => ['GET' => 'read', 'PUT' => 'save'], 'report/draft' => ['GET' => 'draft'], 'report/summary' => ['GET' => 'summary']] as $path => $methods) {
            $routes = [];
            foreach ($methods as $method => $action) {
                $routes[] = ['methods' => $method, 'permission_callback' => $can, 'callback' => static function (WP_REST_Request $request) use ($action) {
                    $project = self::load((string) $request->get_url_params()['id']);
                    if (is_wp_error($project)) { return $project; }
                    $user = get_current_user_id();
                    $scope = Project_Access::authorize($project, $user, Project_Access::REPORT);
                    if (is_wp_error($scope)) { return $scope; }
                    if ($project['context']['type'] !== 'group') {
                        return new WP_Error('oj_code_lab_report_group', '그룹 배포본에서 보고서를 작성할 수 있습니다.', ['status' => 409]);
                    }
                    $edit = !is_wp_error(Project_Access::authorize($project, $user, Project_Access::EVALUATE));
                    if (!$edit && $action === 'save') {
                        return new WP_Error('oj_code_lab_report_denied', '이 그룹의 보고서를 수정할 권한이 없습니다.', ['status' => 403]);
                    }
                    $result = match ($action) {
                        'read' => Deployment_Report::read($project),
                        'save' => Deployment_Report::save($project, (array) $request->get_json_params()),
                        default => Deployment_Report::draft($project, $user, $scope, $action === 'draft'),
                    };
                    if (is_wp_error($result)) { return $result; }
                    if ($action === 'read') {
                        $appendix = Special_Notes::included($project, $user, $scope);
                        if (is_wp_error($appendix)) { return $appendix; }
                        $result['includedNotes'] = $appendix;
                    }
                    $response = rest_ensure_response($result + ['canEdit' => $edit]);
                    $response->header('Cache-Control', 'private, no-store');
                    return $response;
                }];
            }
            register_rest_route($ns, '/projects/' . self::UUID . '/' . $path, $routes);
        }
        // D-016: one printable sheet per learner (latest submissions picked on the roster).
        register_rest_route($ns, '/projects/' . self::UUID . '/report-sheets', [
            'methods'=>WP_REST_Server::READABLE,'callback'=>[self::class,'report_sheets'],'permission_callback'=>$can,
        ]);
        // D-016: which checked learners' saved special notes a bulk approval would approve (read only).
        register_rest_route($ns, '/projects/' . self::UUID . '/special-notes', [
            'methods'=>WP_REST_Server::READABLE,'callback'=>[self::class,'special_notes_preview'],'permission_callback'=>$can,
        ]);
        register_rest_route($ns, '/projects/' . self::UUID . '/publication-preview', [
            'methods'=>WP_REST_Server::READABLE,'callback'=>[self::class,'publication_preview'],'permission_callback'=>$can,
        ]);
        register_rest_route($ns, '/projects/' . self::UUID . '/learners/(?P<user_id>\d+)/special-note', [
            'methods'=>'GET, PUT','callback'=>[self::class,'special_note'],'permission_callback'=>$can,
        ]);
        register_rest_route($ns, '/projects/' . self::UUID . '/close', [
            'methods'=>'POST','callback'=>[self::class,'close_assignment'],'permission_callback'=>$can,
        ]);
        register_rest_route($ns, '/projects/' . self::UUID . '/learners/(?P<user_id>\d+)', array(
            'methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'learner'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/learners/(?P<user_id>\d+)/workflow', array(
            'methods'=>'GET, POST','callback'=>array(__CLASS__,'workflow'),'permission_callback'=>$can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/submissions/(?P<submission_id>\d+)/grade', array(
            'methods' => 'PUT', 'callback' => array(__CLASS__, 'grade'), 'permission_callback' => $can,
        ));
        // D-017: feedback is written on the report stage, apart from the score.
        register_rest_route($ns, '/projects/' . self::UUID . '/submissions/(?P<submission_id>\d+)/feedback', array(
            'methods' => 'PUT', 'callback' => array(__CLASS__, 'save_feedback'), 'permission_callback' => $can,
        ));
        // P2 (1.7.0): teacher-browser execution check.
        register_rest_route($ns, '/projects/datasets', array(
            'methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'datasets'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/verification', array(
            'methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'verification'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/verification/datasets/(?P<dataset_id>\d+)', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'verification_dataset'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/submissions/(?P<submission_id>\d+)/snapshot', array(
            'methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'snapshot'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/projects/' . self::UUID . '/submissions/(?P<submission_id>\d+)/check', array(
            'methods' => 'PUT', 'callback' => array(__CLASS__, 'save_check'), 'permission_callback' => $can,
        ));
        // 1.7.0 grading workbench: one action over the checked learners' latest submissions.
        register_rest_route($ns, '/projects/' . self::UUID . '/bulk', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'bulk'), 'permission_callback' => $can,
        ));
        // P3: optional AI draft through OJ AI Dashboard; teacher-only, never shown to learners.
        register_rest_route($ns, '/projects/' . self::UUID . '/submissions/(?P<submission_id>\d+)/ai', array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'ai_status'), 'permission_callback' => $can),
            array('methods' => 'POST', 'callback' => array(__CLASS__, 'ai_request'), 'permission_callback' => $can),
        ));
    }

    /**
     * Bulk actions over up to 100 submissions of one assignment. Each item is
     * authorized and processed on its own and reported as done or skipped
     * with a reason; one failure never stops the rest.
     *
     * - ai_request: queue AI drafts after one explicit consent (AI Dashboard runs them in order)
     * - approve: save the combined suggestion (check rule + AI exact levels) as a private grade,
     *   only where every criterion has one and the submission is not graded yet
     * - release: make saved grades visible to learners
     *
     * D-016: approve_score is the same as approve (score approval). approve_feedback
     * approves the feedback bundle of score-approved submissions only. The three
     * actions never change each other's state.
     *
     * approve_note approves saved special notes exactly as the per-learner
     * approval does (report and evaluate rights, latest submission, evidence
     * token and note revision the teacher confirmed). It never touches grades,
     * feedback, release or report inclusion.
     */
    public static function bulk(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $action = (string) $request->get_param('action');
        if (! in_array($action, array('ai_request', 'approve', 'approve_score', 'approve_feedback', 'release', 'approve_note'), true)) {
            return new WP_Error('oj_code_lab_bulk_invalid', '알 수 없는 일괄 작업입니다.', array('status' => 400));
        }
        $ids = array_values(array_unique(array_map('intval', is_array($request->get_param('submissionIds')) ? $request->get_param('submissionIds') : array())));
        if (array() === $ids || count($ids) > 100) {
            return new WP_Error('oj_code_lab_bulk_invalid', '학생을 1~100명 선택해 주세요.', array('status' => 400));
        }
        if ('ai_request' === $action && (true !== $request->get_param('approved') || ! is_string($request->get_param('routingFingerprint')))) {
            return new WP_Error('oj_code_lab_ai_consent_required', '외부 AI 전송에 동의해야 요청할 수 있습니다.', array('status' => 400));
        }
        $notes = $request->get_param('notes');
        if ('approve_note' === $action) {
            if ('group' !== $project['context']['type']) { return self::note_not_group(); }
            if (true !== $request->get_param('verified') || ! is_array($notes)) {
                return new WP_Error('oj_code_lab_bulk_invalid', '저장된 초안을 원문·확정 평가와 대조했다는 확인이 필요합니다.', array('status' => 400));
            }
            if ($project['revision'] !== $request->get_param('projectRevision')) {
                return new WP_Error('oj_code_lab_special_note', '배포 설정이 바뀌었습니다. 다시 확인하세요.', array('status' => 409));
            }
        }
        $config = $project['settings']['verification'] ?? Verification::off();
        $results = array();
        foreach ($ids as $id) {
            $submission = Submission_Repository::find_with_snapshot($id);
            if (! is_array($submission) || $submission['projectId'] !== $project['internalId']) {
                $results[] = array('id' => $id, 'outcome' => 'skipped', 'reason' => '제출을 찾을 수 없습니다.');
                continue;
            }
            if (is_wp_error(Project_Access::authorize($project, $user, Project_Access::EVALUATE, $submission['userId']))) {
                $results[] = array('id' => $id, 'outcome' => 'skipped', 'reason' => '이 학생을 평가할 권한이 없습니다.');
                continue;
            }
            if (in_array($action, array('ai_request', 'approve', 'approve_score'), true) && ($project['settings']['specialNotes']['gradeHints'] ?? true) === false) {
                $results[] = ['id'=>$id,'outcome'=>'skipped','reason'=>'세부 설정에서 점수 제안이 꺼져 있습니다.'];
                continue;
            }
            $results[] = array('id' => $id) + match ($action) {
                'ai_request' => self::bulk_ai($project, $submission, $user, (string) $request->get_param('routingFingerprint')),
                'approve', 'approve_score' => self::bulk_approve($project, $submission, $config, $user),
                'approve_feedback' => self::bulk_feedback($submission, $user),
                'approve_note' => self::bulk_note($project, $submission, $user, $notes[$id] ?? null),
                default => self::bulk_release($project, $submission, $user, true === $request->get_param('includeNote'),
                    'total' === $request->get_param('scoreScope') ? 'total' : 'criteria'),
            };
        }
        $done = count(array_filter($results, static fn (array $item): bool => 'done' === $item['outcome']));
        return rest_ensure_response(array('action' => $action, 'done' => $done, 'skipped' => count($results) - $done, 'results' => $results));
    }

    private static function note_not_group(): WP_Error {
        return new WP_Error('oj_code_lab_report_group', '그룹 배포본에서 특기사항을 승인할 수 있습니다.', array('status' => 409));
    }

    /**
     * D-016: the per-learner checks of special_note() for one bulk item. Returns
     * the note state when it may be approved, otherwise the reason it is skipped.
     */
    private static function note_target(array $project, array $submission, int $user): array|string {
        if (is_wp_error(Project_Access::authorize($project, $user, Project_Access::REPORT, $submission['userId']))
            || is_wp_error(Project_Access::authorize($project, $user, Project_Access::EVALUATE, $submission['userId']))) {
            return '이 학생의 특기사항을 승인할 권한이 없습니다.';
        }
        $latest = Submission_Repository::latest($project['internalId'], $submission['userId']);
        if (! is_array($latest) || $latest['id'] !== $submission['id']) {
            return '최근 제출이 바뀌었습니다. 다시 불러오세요.';
        }
        $note = Special_Notes::inspect($project, $submission['userId']);
        if (is_wp_error($note)) { return $note->get_error_message(); }
        $why = Special_Notes::approval_block($note);
        return '' === $why ? $note : $why;
    }

    /** @return array{outcome: string, reason: string} */
    private static function bulk_note(array $project, array $submission, int $user, mixed $seen): array {
        $note = self::note_target($project, $submission, $user);
        if (is_string($note)) { return array('outcome' => 'skipped', 'reason' => $note); }
        if (! is_array($seen) || ($seen['revision'] ?? null) !== $note['revision'] || ! is_string($seen['token'] ?? null) || ! hash_equals($note['token'], $seen['token'])) {
            return array('outcome' => 'skipped', 'reason' => '확인한 뒤 특기사항이 바뀌었습니다. 다시 확인하세요.');
        }
        $result = Special_Notes::change($project, $submission['userId'], array('action' => 'approve', 'revision' => $note['revision'],
            'token' => $note['token'], 'projectRevision' => $project['revision'], 'verified' => true), $user);
        return is_wp_error($result) ? array('outcome' => 'skipped', 'reason' => $result->get_error_message()) : array('outcome' => 'done', 'reason' => '');
    }

    /** D-016: read-only plan for 특기사항 일괄 승인 (target or skipped with a reason per learner). */
    public static function special_notes_preview(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $allowed = Project_Access::authorize($project, $user, Project_Access::REPORT);
        if (is_wp_error($allowed)) { return $allowed; }
        if ('group' !== $project['context']['type']) { return self::note_not_group(); }
        $raw = $request->get_param('submissionIds');
        $raw = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : array());
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)));
        if (array() === $ids || count($ids) > 100) {
            return new WP_Error('oj_code_lab_bulk_invalid', '학생을 1~100명 선택해 주세요.', array('status' => 400));
        }
        $items = array();
        foreach ($ids as $id) {
            $submission = Submission_Repository::find($id);
            $note = is_array($submission) && $submission['projectId'] === $project['internalId']
                ? self::note_target($project, $submission, $user) : '제출을 찾을 수 없습니다.';
            $items[] = is_string($note) ? array('id' => $id, 'outcome' => 'skipped', 'reason' => $note)
                : array('id' => $id, 'outcome' => 'ready', 'reason' => '', 'revision' => $note['revision'], 'token' => $note['token']);
        }
        $response = rest_ensure_response(array('projectRevision' => $project['revision'], 'items' => $items));
        if ($response instanceof WP_REST_Response && method_exists($response, 'header')) { $response->header('Cache-Control', 'private, no-store'); }
        return $response;
    }

    /** @return array{outcome: string, reason: string} */
    private static function bulk_ai(array $project, array $submission, int $user, string $fingerprint): array {
        $reply = Ai_Assessment::enqueue($project, $submission, $user, array('approved' => true, 'routingFingerprint' => $fingerprint));
        if (empty($reply['installed']) || '' !== ($reply['reason'] ?? '') || empty($reply['routingReady'])) {
            return array('outcome' => 'skipped', 'reason' => 'AI 초안을 요청할 수 없습니다.');
        }
        $state = $reply['run']['state'] ?? null;
        return in_array($state, array('queued', 'running', 'ready', 'needs_review'), true)
            ? array('outcome' => 'done', 'reason' => '')
            : array('outcome' => 'skipped', 'reason' => '' !== ($reply['code'] ?? '') ? (string) $reply['code'] : 'AI 요청이 접수되지 않았습니다.');
    }

    /** @return array{outcome: string, reason: string} */
    private static function bulk_approve(array $project, array $submission, array $config, int $user): array {
        if (null !== $submission['gradedAt']) {
            return array('outcome' => 'skipped', 'reason' => '이미 평가한 제출입니다. 바꾸려면 개별로 수정하세요.');
        }
        $check = Verification::suggest($config, $submission['checkStatus'], is_array($submission['checkResult'] ?? null) ? $submission['checkResult'] : array());
        $ai = Ai_Assessment::status($project, $submission, $user);
        $draft = Draft_Grade::compose($project['rubric'], $check, is_array($ai['draft'] ?? null) ? $ai['draft'] : null);
        if (null === $draft['grade']) {
            return array('outcome' => 'skipped', 'reason' => '제안이 없는 항목: ' . implode(', ', $draft['missing']));
        }
        $graded = Project_Schema::grade($draft['grade'], $project['rubric']);
        if (is_wp_error($graded)) {
            return array('outcome' => 'skipped', 'reason' => $graded->get_error_message());
        }
        // D-016: the AI text fills the feedback bundle as a draft; it still needs feedback approval.
        $grade = Submission_Repository::compose_grade($graded['grade'], self::ai_details($project['rubric'], is_array($ai['draft'] ?? null) ? $ai['draft'] : null), false, null, null);
        if (! Submission_Repository::save_grade($submission['id'], $grade, mb_substr($draft['summary'], 0, 5000), $graded['score'], $user, false, current_time('mysql'))) {
            return array('outcome' => 'skipped', 'reason' => '저장하지 못했습니다.');
        }
        self::sync_work_state($project, $submission, false, $graded['score']);
        return array('outcome' => 'done', 'reason' => '');
    }

    /**
     * Per-criterion AI comments: top-level criteria become 잘한 점, the rest 다음에 해볼 것.
     *
     * @return array<string, string>
     */
    private static function ai_details(array $rubric, ?array $draft): array {
        $out = array('strengths' => array(), 'next' => array());
        foreach (is_array($draft['criteria'] ?? null) ? $draft['criteria'] : array() as $item) {
            $text = trim((string) ($item['feedback'] ?? ''));
            if ('' === $text || 'levels' !== ($rubric['mode'] ?? '') || ! is_int($item['level'] ?? null)) { continue; }
            $out[0 === $item['level'] ? 'strengths' : 'next'][] = $item['title'] . ': ' . $text;
        }
        return array('strengths' => mb_substr(implode("\n", $out['strengths']), 0, 2000), 'next' => mb_substr(implode("\n", $out['next']), 0, 2000), 'overall' => '');
    }

    /** @return array{outcome: string, reason: string} */
    private static function bulk_feedback(array $submission, int $user): array {
        if (null === $submission['gradedAt'] || ! is_array($submission['grade'])) {
            return array('outcome' => 'skipped', 'reason' => '점수를 먼저 승인해야 합니다.');
        }
        if ($submission['feedbackApproved']) {
            return array('outcome' => 'skipped', 'reason' => '이미 피드백을 승인했습니다.');
        }
        if ('' === trim($submission['feedback'] . implode('', $submission['feedbackDetails']))) {
            return array('outcome' => 'skipped', 'reason' => '승인할 피드백이 없습니다. 학생별 평가에서 작성하세요.');
        }
        return Submission_Repository::approve_feedback($submission, $user, current_time('mysql'))
            ? array('outcome' => 'done', 'reason' => '')
            : array('outcome' => 'skipped', 'reason' => '평가가 바뀌었습니다. 다시 불러온 뒤 승인하세요.');
    }

    /**
     * D-017: release, or re-release when what the learner would see changed (feedback or
     * special note approved since, note inclusion or score scope chosen differently).
     * The special note is included only when asked for and approved for the latest submission.
     *
     * @return array{outcome: string, reason: string}
     */
    private static function release_plan(array $project, array $submission, bool $include_note, string $scope): array {
        if (null === $submission['gradedAt'] || ! is_array($submission['grade'])) {
            return array('outcome' => 'skipped', 'reason' => '아직 평가하지 않은 제출입니다.');
        }
        $note = $include_note ? Special_Notes::releasable($project, $submission['userId'], $submission['id']) : null;
        $view = Submission_Repository::release_view($submission, $note, $scope, current_time('mysql'));
        if (null !== $submission['releasedAt']) {
            $shown = $submission['published'] ?? Submission_Repository::release_view($submission, null, 'criteria', (string) $submission['releasedAt']);
            if (! Submission_Repository::release_differs($shown, $view)) {
                return array('outcome' => 'skipped', 'reason' => '이미 공개했습니다. 바뀐 내용이 없습니다.');
            }
        }
        return array('outcome' => 'ready', 'reason' => '', 'view' => $view, 'republish' => null !== ($submission['publicResult'] ?? null));
    }

    /** The preview and write path use the same effective learner-visible snapshot comparison. */
    public static function publication_preview(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $allowed = Project_Access::authorize($project, $user, Project_Access::REPORT);
        if (is_wp_error($allowed)) { return $allowed; }
        $raw = $request->get_param('submissionIds');
        $raw = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : array());
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)));
        $scope = $request->get_param('scoreScope') ?? 'criteria';
        $include = $request->get_param('includeNote') ?? false;
        if (!$ids || count($ids) > 100 || !in_array($scope, ['total', 'criteria'], true) || !in_array($include, [true, false, '1', '0'], true)) {
            return new WP_Error('oj_code_lab_bulk_invalid', '학생 1~100명과 공개 범위를 확인하세요.', ['status' => 400]);
        }
        $items = [];
        foreach ($ids as $id) {
            $submission = Submission_Repository::find($id);
            if (!is_array($submission) || $submission['projectId'] !== $project['internalId']) {
                $items[] = ['id'=>$id, 'outcome'=>'skipped', 'reason'=>'제출을 찾을 수 없습니다.'];
                continue;
            }
            if (is_wp_error(Project_Access::authorize($project, $user, Project_Access::EVALUATE, $submission['userId']))) {
                $items[] = ['id'=>$id, 'outcome'=>'skipped', 'reason'=>'이 학생을 평가할 권한이 없습니다.'];
                continue;
            }
            $plan = self::release_plan($project, $submission, in_array($include, [true, '1'], true), $scope);
            $item = ['id'=>$id, 'outcome'=>$plan['outcome'], 'reason'=>$plan['reason']];
            if ($plan['outcome'] === 'ready') {
                $item += ['republish'=>$plan['republish'], 'feedbackApproved'=>$plan['view']['feedbackApproved'], 'noteIncluded'=>$plan['view']['note'] !== null];
            }
            $items[] = $item;
        }
        $response = rest_ensure_response(['items'=>$items]);
        if ($response instanceof WP_REST_Response && method_exists($response, 'header')) { $response->header('Cache-Control', 'private, no-store'); }
        return $response;
    }

    private static function bulk_release(array $project, array $submission, int $user, bool $include_note = false, string $scope = 'criteria'): array {
        $plan = self::release_plan($project, $submission, $include_note, $scope);
        if ($plan['outcome'] !== 'ready') { return ['outcome'=>'skipped', 'reason'=>$plan['reason']]; }
        $view = $plan['view'];
        if (! Submission_Repository::publish($submission, $view)) {
            return array('outcome' => 'skipped', 'reason' => '저장하지 못했습니다.');
        }
        self::sync_work_state($project, $submission, true, (float) $submission['score']);
        $parts = array();
        if (! $submission['feedbackApproved']) { $parts[] = '피드백 미승인 · 점수만 공개'; }
        if ($include_note && null === $view['note']) { $parts[] = '특기사항 미승인 · 제외'; }
        if (null !== $view['note']) { $parts[] = '특기사항 포함'; }
        if ($plan['republish']) { array_unshift($parts, '다시 공개'); }
        return array('outcome' => 'done', 'reason' => implode(' · ', $parts));
    }

    /**
     * D-017: the report stage saves feedback on its own; the score, grade revision and
     * release stay. Changed text clears only the feedback approval; the learner keeps
     * seeing the last release until the next one.
     */
    public static function save_feedback(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $submission = Submission_Repository::find((int) $request->get_param('submission_id'));
        if (is_wp_error($submission)) { return $submission; }
        if (null === $submission || $submission['projectId'] !== $project['internalId']) {
            return self::not_found();
        }
        $allowed = Project_Access::authorize($project, $user, Project_Access::EVALUATE, $submission['userId']);
        if (is_wp_error($allowed)) { return $allowed; }
        if (null === $submission['gradedAt'] || ! is_array($submission['grade'])) {
            return new WP_Error('oj_code_lab_feedback_score', '점수를 먼저 승인해야 피드백을 저장할 수 있습니다.', array('status' => 409));
        }
        $expected = $request->get_param('gradeRevision');
        if (null !== $expected && $expected !== $submission['gradeRevision']) {
            return new WP_Error('oj_code_lab_feedback_conflict', '점수가 바뀌었습니다. 다시 불러온 뒤 저장하세요.', array('status' => 409));
        }
        $feedback = Project_Schema::feedback($request->get_param('feedback'));
        if (is_wp_error($feedback)) { return $feedback; }
        $details = Project_Schema::feedback_details($request->get_param('strengths'), $request->get_param('next'), $request->get_param('overall'));
        if (is_wp_error($details)) { return $details; }
        $same = $feedback === $submission['feedback'] && $details === $submission['feedbackDetails'];
        if (! $same && ! Submission_Repository::save_feedback($submission, $feedback, $details)) {
            return new WP_Error('oj_code_lab_feedback_conflict', '평가가 바뀌었습니다. 다시 불러온 뒤 저장하세요.', array('status' => 409));
        }
        $saved = Submission_Repository::find($submission['id']);
        return is_wp_error($saved) ? $saved : rest_ensure_response($saved);
    }

    /** Keeps the learner's work row in step when the latest attempt changes. */
    private static function sync_work_state(array $project, array $submission, bool $released, float $score): void {
        $latest = Submission_Repository::latest($project['internalId'], $submission['userId']);
        if (is_array($latest) && $latest['id'] === $submission['id']) {
            Work_Repository::set_result($project['internalId'], $submission['userId'], $released ? 'released' : 'graded', $released ? $score : null);
        }
    }

    /** Recommended datasets a template may load before its execution check. */
    public static function datasets(): WP_REST_Response|WP_Error {
        $rows = Dataset_Repository::all();
        if (is_wp_error($rows)) { return $rows; }
        return rest_ensure_response(array_map(static fn (array $row): array => array('id' => (int) $row['id'], 'label' => (string) $row['label'], 'fileName' => (string) ($row['fileName'] ?? '')), $rows));
    }

    /** Check configuration and the submissions still to run, for the teacher's check page. */
    public static function verification(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $allowed = Project_Access::authorize($project, $user, Project_Access::EVALUATE);
        if (is_wp_error($allowed)) { return $allowed; }
        $config = $project['settings']['verification'] ?? Verification::off();
        if ('browser' !== $config['mode']) {
            return new WP_Error('oj_code_lab_check_off', '이 과제는 실행 확인을 쓰지 않습니다. 템플릿에서 실행 확인을 켜고 다시 배정해 주세요.', array('status' => 409));
        }
        $queue = Submission_Repository::check_queue($project['internalId'], '1' === (string) $request->get_param('retry'));
        if (is_wp_error($queue)) { return $queue; }
        $counts = Submission_Repository::check_counts($project['internalId']);
        if (is_wp_error($counts)) { return $counts; }
        $datasets = array();
        foreach ($config['datasets'] as $dataset_id) {
            $row = Dataset_Repository::find($dataset_id);
            $datasets[] = is_array($row) ? array('id' => $dataset_id, 'label' => (string) $row['label'], 'fileName' => (string) ($row['fileName'] ?? '')) : array('id' => $dataset_id, 'label' => '', 'fileName' => '', 'missing' => true);
        }
        foreach ($queue as &$item) {
            $learner = get_userdata($item['userId']);
            $item['displayName'] = $learner ? $learner->display_name : ('#' . $item['userId']);
        }
        unset($item);
        return rest_ensure_response(array(
            'project' => array('id' => $project['id'], 'title' => $project['title'], 'context' => $project['context']),
            'verification' => array('setup' => $config['setup'], 'checks' => $config['checks'], 'datasets' => $datasets, 'configHash' => Verification::config_hash($config)),
            'queue' => $queue,
            'counts' => $counts,
        ));
    }

    /** Loads one configured recommended dataset for the check page (teachers may lack the learner capability). */
    public static function verification_dataset(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $allowed = Project_Access::authorize($project, get_current_user_id(), Project_Access::EVALUATE);
        if (is_wp_error($allowed)) { return $allowed; }
        $dataset_id = (int) $request->get_param('dataset_id');
        if (! in_array($dataset_id, $project['settings']['verification']['datasets'] ?? array(), true)) {
            return self::not_found();
        }
        $forward = clone $request;
        $forward->set_param('id', $dataset_id);
        return Dataset_Controller::import_recommended($forward);
    }

    public static function snapshot(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $loaded = self::submission_context($request);
        if (is_wp_error($loaded)) { return $loaded; }
        return rest_ensure_response(array('id' => $loaded[1]['id'], 'contentHash' => $loaded[1]['contentHash'], 'cells' => $loaded[1]['snapshot']));
    }

    /** Stores the teacher browser's re-run of exactly this snapshot. */
    public static function save_check(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $loaded = self::submission_context($request);
        if (is_wp_error($loaded)) { return $loaded; }
        [$project, $submission] = $loaded;
        $config = $project['settings']['verification'] ?? Verification::off();
        if ('browser' !== $config['mode']) {
            return new WP_Error('oj_code_lab_check_off', '이 과제는 실행 확인을 쓰지 않습니다.', array('status' => 409));
        }
        if (! is_string($request->get_param('contentHash')) || ! hash_equals($submission['contentHash'], $request->get_param('contentHash'))) {
            return new WP_Error('oj_code_lab_check_stale', '실행한 제출 내용이 서버의 제출과 다릅니다. 다시 실행해 주세요.', array('status' => 409));
        }
        $status = 'done' === $request->get_param('status') ? 'done' : 'failed';
        $result = Verification::result($request->get_param('result'), $config);
        if (is_wp_error($result)) { return $result; }
        if (! Submission_Repository::save_check($submission['id'], $submission['contentHash'], $status, $result)) {
            return new WP_Error('oj_code_lab_check_failed', '확인 결과를 저장하지 못했습니다. 다시 시도해 주세요.', array('status' => 500));
        }
        return rest_ensure_response(Verification::present($config, $status, $result));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>}|WP_Error */
    private static function submission_context(WP_REST_Request $request): array|WP_Error {
        return self::ai_context($request);
    }

    public static function ai_status(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $loaded = self::ai_context($request);
        if (is_wp_error($loaded)) { return $loaded; }
        return rest_ensure_response(Ai_Assessment::status($loaded[0], $loaded[1], get_current_user_id()));
    }

    /** Queues one AI draft after the teacher's explicit consent for the current routing. */
    public static function ai_request(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $loaded = self::ai_context($request);
        if (is_wp_error($loaded)) { return $loaded; }
        if (($loaded[0]['settings']['specialNotes']['gradeHints'] ?? true) === false) {
            return new WP_Error('oj_code_lab_hints_disabled','세부 설정에서 점수 제안이 꺼져 있습니다.',['status'=>409]);
        }
        if (true !== $request->get_param('approved') || ! is_string($request->get_param('routingFingerprint'))) {
            return new WP_Error('oj_code_lab_ai_consent_required', '외부 AI 전송에 동의해야 요청할 수 있습니다.', array('status' => 400));
        }
        return rest_ensure_response(Ai_Assessment::enqueue($loaded[0], $loaded[1], get_current_user_id(), array(
            'approved' => true,
            'routingFingerprint' => (string) $request->get_param('routingFingerprint'),
        )));
    }

    /** @return array{0: array<string, mixed>, 1: array<string, mixed>}|WP_Error Project and submission with snapshot. */
    private static function ai_context(WP_REST_Request $request): array|WP_Error {
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $submission = Submission_Repository::find_with_snapshot((int) $request->get_param('submission_id'));
        if (is_wp_error($submission)) { return $submission; }
        if (null === $submission || $submission['projectId'] !== $project['internalId']) {
            return self::not_found();
        }
        $allowed = Project_Access::authorize($project, get_current_user_id(), Project_Access::EVALUATE, $submission['userId']);
        if (is_wp_error($allowed)) { return $allowed; }
        return array($project, $submission);
    }

    public static function can_manage(): bool|WP_Error {
        return Capabilities::can_manage_projects() ?: new WP_Error('oj_code_lab_forbidden', '프로젝트 과제를 관리할 권한이 없습니다.', array('status' => 403));
    }

    public static function index(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $archived = '1' === (string) $request->get_param('archived');
        $only_archived = 'only' === $request->get_param('archived');
        if ('assignments' === $request->get_param('view')) {
            $contexts = Project_Access::teaching_contexts($user);
            $projects = Project_Repository::assignments_for_contexts($contexts, $only_archived ? ['archived'] : ($archived ? ['published','archived'] : ['published']));
            if (is_wp_error($projects)) { return $projects; }
            $counts = self::scoped_counts($projects, $user);
            if (is_wp_error($counts)) { return $counts; }
            $items = array_map(static function (array $project) use ($counts, $user): array {
                $item = self::present($project, $user);
                $item['counts'] = $counts[$project['internalId']] ?? array();
                return $item;
            }, $projects);
            return rest_ensure_response(array('items' => $items, 'contexts' => $contexts, 'groups' => Project_Access::assignable_groups($user)));
        }
        $templates = Project_Repository::templates_for($user, $archived, $only_archived);
        if (is_wp_error($templates)) { return $templates; }
        if (Shared_Content::available()) {
            // D-013: add registered templates whose scope reaches this teacher,
            // then apply the per-template rule (legacy private ones of others drop out).
            $known = array_column($templates, 'internalId');
            $shared = Project_Repository::templates_by_ids(array_values(array_diff(
                Shared_Content::visible_ids($user, Shared_Content::TEMPLATE), $known)), $archived, $only_archived);
            if (is_wp_error($shared)) { return $shared; }
            $templates = array_values(array_filter(array_merge($templates, $shared),
                static fn (array $p): bool => Project_Access::can_view_template($p, $user)));
        }
        return rest_ensure_response(array(
            'items' => array_map(static fn (array $p): array => self::present($p, $user), $templates),
            'contexts' => Project_Access::teaching_contexts($user),
            'groups' => Project_Access::assignable_groups($user),
        ));
    }

    /** Authorize and page each distinct roster once. Denied siblings never enter the result or count query. */
    private static function scoped_counts(array $projects, int $user, bool $omit_denied = false): array|WP_Error {
        $scopes = $denied = $visible = [];
        foreach ($projects as $project) {
            $scope = $project['context'];
            $key = $scope['type'].'|'.$scope['id'];
            if (isset($denied[$key])) { continue; }
            if (!isset($scopes[$key])) {
                $revision = Project_Access::authorize($project, $user, Project_Access::REPORT);
                if (is_wp_error($revision)) {
                    if (!$omit_denied) { return $revision; }
                    $denied[$key] = true;
                    continue;
                }
                $learners = $seen = [];
                $cursor = ''; $rosterRevision = null;
                do {
                    $seen[$cursor] = true;
                    $page = Context_Resolver::learner_page($user, $scope['type'], $scope['id'], $revision, $cursor, $rosterRevision);
                    if (is_wp_error($page)) { return $page; }
                    foreach ($page['ids'] as $uid) { $learners[$uid] = $uid; }
                    $cursor = $page['nextCursor'];
                    if (($cursor !== '' && isset($seen[$cursor])) || ($rosterRevision !== null && $rosterRevision !== $page['rosterRevision'])) {
                        return new WP_Error('oj_code_lab_roster_changed', '명단을 다시 불러와 주세요.', ['status'=>409]);
                    }
                    $rosterRevision = $page['rosterRevision'];
                } while ($cursor !== '');
                $scopes[$key] = ['projects'=>[], 'learners'=>array_values($learners)];
            }
            $scopes[$key]['projects'][] = $project['internalId'];
            $visible[$project['internalId']] = [];
        }
        $batches = [];
        foreach ($scopes as $scope) {
            foreach (array_chunk($scope['projects'], 250) as $ids) {
                $batches[] = ['projects'=>$ids, 'learners'=>$scope['learners']];
            }
        }
        $counts = Submission_Repository::receipt_counts($batches);
        if (is_wp_error($counts)) { return $counts; }
        $counts += $visible;
        // D-017: 대상 N명 on the deployment table.
        foreach ($scopes as $scope) {
            foreach ($scope['projects'] as $pid) { $counts[$pid]['targets'] = count($scope['learners']); }
        }
        return $counts;
    }

    /** A blank template, or a private copy of a visible template or an assignment the teacher can view. */
    public static function create(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $source_id = $request->get_param('sourceId');
        if (is_string($source_id) && '' !== $source_id) {
            $source = self::load($source_id);
            if (is_wp_error($source)) { return $source; }
            if ('template' === $source['kind'] && ! Project_Access::can_view_template($source, $user)) {
                return self::not_found();
            }
            if ('assignment' === $source['kind']) {
                $allowed = Project_Access::authorize($source, $user, Project_Access::REPORT);
                if (is_wp_error($allowed)) { return $allowed; }
            }
            $title = Project_Schema::title(mb_substr($source['title'] . ' (복사본)', 0, 120));
            if (is_wp_error($title)) { return $title; }
            $settings = $source['settings'];
            $settings['solutionReleased'] = false;
            $created = Project_Repository::create(array(
                'kind' => 'template', 'sourceId' => $source['internalId'], 'ownerUserId' => $user, 'visibility' => 'private', 'status' => 'active',
                'title' => $title, 'summary' => $source['summary'], 'brief' => $source['brief'], 'starter' => $source['starter'],
                'rubric' => $source['rubric'], 'solution' => $source['solution'], 'settings' => $settings,
            ));
        } else {
            $title = Project_Schema::title($request->get_param('title') ?? '새 프로젝트');
            if (is_wp_error($title)) { return $title; }
            $created = Project_Repository::create(array(
                'kind' => 'template', 'ownerUserId' => $user, 'visibility' => 'private', 'status' => 'active',
                'title' => $title, 'summary' => '',
                'brief' => Project_Schema::brief(array()),
                'starter' => array(array('id' => 'work-main', 'type' => 'code', 'role' => 'work', 'locked' => false, 'code' => "# 여기에 코드를 작성하세요.\n", 'outputs' => array())),
                'rubric' => Project_Schema::rubric(array('mode' => 'points', 'maxPoints' => 100)),
                'solution' => array(),
                'settings' => Project_Schema::settings(array()),
            ));
        }
        if (is_wp_error($created)) { return $created; }
        // D-013: new templates (blank or copies) are shared materials, default 학교 내부.
        Shared_Content::register($user, Shared_Content::TEMPLATE, (int) $created['internalId']);
        return rest_ensure_response(self::present($created, $user, true));
    }

    public static function show(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $allowed = self::can_view($project, $user);
        if (is_wp_error($allowed)) { return $allowed; }
        if ('deployments' === $request->get_param('view')) {
            $family = Project_Repository::deployments($project);
            if (is_wp_error($family)) { return $family; }
            $counts = self::scoped_counts($family, $user, true);
            if (is_wp_error($counts)) { return $counts; }
            $items = [];
            foreach ($family as $row) {
                $key = $row['internalId'];
                if (!isset($counts[$key])) { continue; }
                unset($row['internalId'], $row['kind']);
                $row['counts'] = $counts[$key];
                $row['legacyClassTarget'] = 'class' === ($row['context']['type'] ?? '');
                $items[] = $row;
            }
            return rest_ensure_response(['items'=>$items]);
        }
        if ('overview' === $request->get_param('view')) {
            $item = array_intersect_key($project, array_flip(['id','kind','title','summary','status','context','revision']));
            $item['legacyClassTarget'] = 'class' === ($project['context']['type'] ?? '');
            $item['brief'] = array_intersect_key($project['brief'], array_flip(['description','goals','estimatedMinutes']));
            $item['brief']['steps'] = array_column($project['brief']['steps'] ?? [], 'title');
            $item['criteria'] = array_column($project['rubric']['criteria'] ?? [], 'title');
            $item['maxScore'] = Project_Schema::max_score($project['rubric']);
            $item['settings'] = array_intersect_key($project['settings'], array_flip(['dueAt','maxSubmissions']));
            return rest_ensure_response($item);
        }
        if ('submissions' === $request->get_param('view') && 'assignment' === $project['kind']) {
            $item = array_intersect_key($project, array_flip(['id','kind','title','status','context','revision']));
            $item['legacyClassTarget'] = 'class' === ($project['context']['type'] ?? '');
            $item['brief'] = ['checklist' => $project['brief']['checklist'] ?? []];
            $item['settings'] = array_intersect_key($project['settings'], array_flip(['dueAt','maxSubmissions','reflection']));
            return rest_ensure_response($item);
        }
        $item = self::present($project, $user, true);
        if ('assignment' === $project['kind'] && null !== $project['sourceId']) {
            // D-017: the deploy stage of a deployment offers 「새 배포」 from its template when the teacher may use it.
            $source = Project_Repository::find_by_id((int) $project['sourceId']);
            $item['template'] = is_array($source) && 'template' === $source['kind'] && Project_Access::can_view_template($source, $user)
                ? array('id' => $source['id'], 'title' => $source['title'], 'revision' => $source['revision'], 'settings' => $source['settings'])
                : null;
            $item['groups'] = Project_Access::assignable_groups($user);
        }
        if ($item['kind'] === 'template' || $item['legacyClassTarget']) {
            // The editor is a direct-entry page and does not load the template list.
            $item['assignableGroups'] = Project_Access::assignable_groups($user);
        }
        return rest_ensure_response($item);
    }

    /**
     * Templates: everything. Published assignments: title, summary and
     * settings only (max submissions can grow, never shrink).
     */
    public static function update(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $revision = $request->get_param('revision');
        if (! is_int($revision) || $revision < 1) {
            return new WP_Error('oj_code_lab_revision_required', '프로젝트를 다시 불러온 뒤 저장해 주세요.', array('status' => 428));
        }
        $title = Project_Schema::title($request->get_param('title'));
        $summary = Project_Schema::summary($request->get_param('summary'));
        if (is_wp_error($title)) { return $title; }
        if (is_wp_error($summary)) { return $summary; }

        if ('assignment' === $project['kind']) {
            $allowed = Project_Access::authorize($project, $user, Project_Access::ASSIGN);
            if (is_wp_error($allowed)) { return $allowed; }
            $settings = Project_Schema::settings($request->get_param('settings'), $project['settings']);
            if (is_wp_error($settings)) { return $settings; }
            $fields = array('title' => $title, 'summary' => $summary, 'settings' => $settings);
            $target = self::retarget_fields($request, $project, $user);
            if (is_wp_error($target)) { return $target; }
            $updated = Project_Repository::update($project['id'], $revision, $fields + $target);
            return is_wp_error($updated) ? $updated : rest_ensure_response(self::present($updated, $user, true));
        }

        if (! Project_Access::can_edit_template($project, $user)) {
            return new WP_Error('oj_code_lab_forbidden', '이 템플릿은 수정할 수 없습니다. 복제한 뒤 수정해 주세요.', array('status' => 403));
        }
        $rubric = Project_Schema::rubric($request->get_param('rubric'));
        if (is_wp_error($rubric)) { return $rubric; }
        $brief = Project_Schema::brief($request->get_param('brief'), $rubric);
        $settings = Project_Schema::settings($request->get_param('settings'));
        $starter = Project_Cells::sanitize_authored($request->get_param('starter'), '스타터');
        $solution = Project_Cells::sanitize_authored($request->get_param('solution') ?? array(), '예시 답안');
        foreach (array($brief, $rubric, $settings, $starter, $solution) as $value) {
            if (is_wp_error($value)) { return $value; }
        }
        // The correctness criterion must exist in this rubric with one threshold per level.
        $raw_settings = $request->get_param('settings');
        $verification = Verification::config(is_array($raw_settings) ? ($raw_settings['verification'] ?? null) : null, $rubric);
        if (is_wp_error($verification)) { return $verification; }
        $settings['verification'] = $verification;
        $visibility = $request->get_param('visibility');
        $fields = array('title' => $title, 'summary' => $summary, 'brief' => $brief, 'rubric' => $rubric, 'settings' => $settings, 'starter' => $starter, 'solution' => $solution);
        // Registered templates: the platform sharing panel owns the scope.
        if (in_array($visibility, array('private', 'site'), true) && ! Project_Access::is_shared_template($project)) {
            $fields['visibility'] = $visibility;
        }
        $updated = Project_Repository::update($project['id'], $revision, $fields);
        return is_wp_error($updated) ? $updated : rest_ensure_response(self::present($updated, $user, true));
    }

    /** Archive or restore. Nothing is deleted: learners' work and grades stay. */
    public static function status(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $archive = (bool) $request->get_param('archived');
        if ('assignment' === $project['kind']) {
            $allowed = Project_Access::authorize($project, $user, Project_Access::ASSIGN);
            if (is_wp_error($allowed)) { return $allowed; }
            $status = $archive ? 'archived' : 'published';
        } else {
            if (! Project_Access::can_edit_template($project, $user)) {
                return new WP_Error('oj_code_lab_forbidden', '이 템플릿을 보관할 권한이 없습니다.', array('status' => 403));
            }
            $status = $archive ? 'archived' : 'active';
        }
        if ($project['status'] === $status) { return rest_ensure_response(self::present($project, $user, true)); }
        $fields = ['status'=>$status];
        if ('assignment' === $project['kind']) {
            $contentRevision = Project_Schema::content_revision($project);
            if (is_wp_error($contentRevision)) { return $contentRevision; }
            $fields['settings'] = array_replace($project['settings'], ['_lifecycleRevisionOffset'=>$project['revision']-$contentRevision+1]);
        }
        $updated = Project_Repository::update($project['id'], $project['revision'], $fields);
        return is_wp_error($updated) ? $updated : rest_ensure_response(self::present($updated, $user, true));
    }

    /**
     * 그룹으로 다시 배정 (1.11.0): an assignment made for a class (수업) earlier
     * may be moved to a group the teacher can assign. Only the target changes;
     * notebooks, submissions and grades stay. Never automatic, never group→class.
     *
     * @param array<string, mixed> $project
     * @return array<string, string>|WP_Error
     */
    private static function retarget_fields(WP_REST_Request $request, array $project, int $user): array|WP_Error {
        $type = $request->get_param('contextType');
        $context_id = $request->get_param('contextId');
        if (null === $type && null === $context_id) {
            return array();
        }
        $type = (string) $type;
        $context_id = (string) $context_id;
        if ($type === $project['context']['type'] && $context_id === $project['context']['id']) {
            return array();
        }
        $group = Project_Access::require_group_target($type);
        if (null !== $group) { return $group; }
        if ('class' !== $project['context']['type']) {
            return new WP_Error('oj_code_lab_retarget_unavailable', '이전에 수업에 배정한 과제만 그룹으로 다시 배정할 수 있습니다.', array('status' => 409));
        }
        $allowed = Project_Access::authorize_context($user, $type, $context_id, Project_Access::ASSIGN);
        if (is_wp_error($allowed)) { return $allowed; }
        return array('context_type' => $type, 'context_id' => $context_id, 'context_label' => mb_substr(self::group_label($user, $context_id), 0, 191));
    }

    private static function group_label(int $user, string $context_id): string {
        foreach (Project_Access::assignable_groups($user) as $context) {
            if ($context['id'] === $context_id) {
                return $context['label'];
            }
        }
        return $context_id;
    }

    /** Publishes a frozen copy of a template to one group (1.11.0: groups only). */
    public static function assign(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $template = self::load((string) $request->get_param('id'));
        if (is_wp_error($template)) { return $template; }
        if ('template' !== $template['kind'] || ! Project_Access::can_view_template($template, $user)) {
            return self::not_found();
        }
        $type = (string) $request->get_param('contextType');
        $context_id = (string) $request->get_param('contextId');
        $group = Project_Access::require_group_target($type);
        if (null !== $group) { return $group; }
        $allowed = Project_Access::authorize_context($user, $type, $context_id, Project_Access::ASSIGN);
        if (is_wp_error($allowed)) { return $allowed; }
        $expected = $request->get_param('templateRevision');
        if ($expected !== null && $expected !== $template['revision']) {
            return new WP_Error('oj_code_lab_project_conflict', '확인한 템플릿이 변경되었습니다. 다시 열어 배포해 주세요.', ['status'=>409]);
        }
        $label = self::group_label($user, $context_id);
        $overrides = is_array($request->get_param('settings')) ? $request->get_param('settings') : array();
        $settings = Project_Schema::settings(array_merge($template['settings'], $overrides, array('reflection' => $template['settings']['reflection'] ?? null)));
        if (is_wp_error($settings)) { return $settings; }
        $created = Project_Repository::create(array(
            'kind' => 'assignment', 'sourceId' => $template['internalId'], 'ownerUserId' => $user, 'visibility' => 'private', 'status' => 'published',
            'contextType' => $type, 'contextId' => $context_id, 'contextLabel' => mb_substr($label, 0, 191),
            'title' => $template['title'], 'summary' => $template['summary'], 'brief' => $template['brief'], 'starter' => $template['starter'],
            'rubric' => $template['rubric'], 'solution' => $template['solution'], 'settings' => $settings,
        ));
        return is_wp_error($created) ? $created : rest_ensure_response(self::present($created, $user, true));
    }

    /** 50 learners per page; summary columns only. */
    public static function roster(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $revision = Project_Access::authorize($project, $user, Project_Access::REPORT);
        if (is_wp_error($revision)) { return $revision; }
        $cursor = (string) ($request->get_param('cursor') ?? '');
        $roster_revision = $request->get_param('rosterRevision');
        if (('' === $cursor) !== (null === $roster_revision)) {
            return new WP_Error('oj_code_lab_invalid_page', '페이지 커서와 명단 버전을 함께 전달해 주세요.', array('status' => 400));
        }
        $page = Context_Resolver::learner_page($user, $project['context']['type'], $project['context']['id'], $revision, $cursor, null === $roster_revision ? null : (string) $roster_revision);
        if (is_wp_error($page)) { return $page; }
        $status_only = $request->get_param('view') === 'submissions';
        $work = $status_only ? [] : Work_Repository::summaries($project['internalId'], $page['ids']);
        if (is_wp_error($work)) { return $work; }
        $latest = Submission_Repository::latest_for_learners($project['internalId'], $page['ids'], $status_only);
        if (is_wp_error($latest)) { return $latest; }
        if ($status_only) {
            // D-017: 진행 중 = a saved notebook without a submission (work rows only, no notebook bodies).
            $work = Work_Repository::summaries($project['internalId'], $page['ids']);
            if (is_wp_error($work)) { return $work; }
        }
        $notes = ! $status_only && 'group' === ($project['context']['type'] ?? '')
            ? Special_Notes::list_states($project['internalId'], $page['ids'], $latest) : array();
        if (is_wp_error($notes)) { return $notes; }
        $rows = array();
        $names = $page['ids'] ? array_column(get_users([
            'blog_id'=>0, 'include'=>$page['ids'], 'fields'=>['ID','display_name'], 'count_total'=>false,
        ]), 'display_name', 'ID') : [];
        foreach ($page['ids'] as $learner_id) {
            $name = $names[$learner_id] ?? '#'.$learner_id;
            $item = $work[$learner_id] ?? null;
            $submission = $latest[$learner_id] ?? null;
            if ($status_only) {
                $rows[] = ['userId'=>$learner_id, 'displayName'=>$name,
                    'submissionId'=>$submission['id'] ?? null, 'submittedAt'=>$submission['submittedAt'] ?? null,
                    'started'=>isset($work[$learner_id])];
                continue;
            }
            $note = $notes[$learner_id] ?? null;
            $rows[] = array(
                'userId' => $learner_id,
                'displayName' => $name,
                'state' => self::roster_state($item, $submission),
                'savedAt' => $item['savedAt'] ?? null,
                'submissionCount' => $item['submissionCount'] ?? 0,
                'submittedAt' => $submission['submittedAt'] ?? null,
                'score' => $submission['score'] ?? null,
                'released' => null !== ($submission['releasedAt'] ?? null),
                'hasError' => $item['hasError'] ?? false,
                'checkStatus' => $submission['checkStatus'] ?? null,
                'submissionId' => $submission['id'] ?? null,
                // D-016: null until the score is approved.
                'feedbackApproved' => null !== ($submission['gradedAt'] ?? null) ? $submission['feedbackApproved'] : null,
                // D-017: report-stage badges (feedback, special note, release).
                'feedbackStatus' => self::feedback_status($submission),
                'noteStatus' => null === $note ? null : $note['state'],
                'releaseStatus' => self::release_status($submission, $note),
            );
        }
        if ($status_only) { return rest_ensure_response(['rows'=>$rows,'nextCursor'=>$page['nextCursor'],'rosterRevision'=>$page['rosterRevision']]); }
        return rest_ensure_response(array('rows' => $rows, 'nextCursor' => $page['nextCursor'], 'rosterRevision' => $page['rosterRevision'], 'maxScore' => Project_Schema::max_score($project['rubric']),
            'aiAvailable' => null !== Ai_Assessment::gateway()));
    }

    public static function close_assignment(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $p = self::load($request->get_url_params()['id']);
        if (is_wp_error($p)) { return $p; }
        $actor = get_current_user_id();
        $allowed = Project_Access::authorize($p,$actor,Project_Access::ASSIGN);
        if (is_wp_error($allowed)) { return $allowed; }
        if ($p['context']['type'] !== 'group') { return self::not_found(); }
        $rev = $request->get_json_params()['revision'] ?? null;
        if ($rev !== $p['revision']) { return new WP_Error('oj_code_lab_project_conflict','배포 설정이 변경되었습니다. 다시 열어 확인하세요.',['status'=>409]); }
        if (!Project_Schema::past_due($p['settings'],time())) {
            $settings=$p['settings']; $settings['dueAt']=current_time('mysql');
            $p=Project_Repository::update($p['id'],$rev,['settings'=>$settings]);
            if (is_wp_error($p)) { return $p; }
        }
        return rest_ensure_response(['revision'=>$p['revision'],'dueAt'=>$p['settings']['dueAt']]);
    }

    public static function special_note(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $route = $request->get_url_params();
        $project = self::load($route['id']);
        if (is_wp_error($project)) { return $project; }
        $actor = get_current_user_id(); $uid = (int) $route['user_id'];
        $read = Project_Access::authorize($project,$actor,Project_Access::REPORT,$uid);
        if (is_wp_error($read)) { return $read; }
        if ($project['context']['type'] !== 'group') { return self::not_found(); }
        $edit = Project_Access::authorize($project,$actor,Project_Access::EVALUATE,$uid);
        if ($request->get_method() === 'PUT') {
            if (is_wp_error($edit)) { return $edit; }
            $result = Special_Notes::change($project,$uid,(array)$request->get_json_params(),$actor);
        } else {
            $result = Special_Notes::inspect($project,$uid,$request->get_param('prepare') === '1');
        }
        if (is_wp_error($result)) { return $result; }
        $res = rest_ensure_response($result + ['canEdit'=>!is_wp_error($edit), 'projectRevision'=>$project['revision']]);
        $res->header('Cache-Control','private, no-store');
        return $res;
    }

    /**
     * D-016: teacher-only data for the per-learner report sheets. Includes
     * private (unreleased, unapproved) content with its state; each learner is
     * re-authorized and anything not shown is counted, never silently dropped.
     */
    public static function report_sheets(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $allowed = Project_Access::authorize($project, $user, Project_Access::REPORT);
        if (is_wp_error($allowed)) { return $allowed; }
        $raw = $request->get_param('submissionIds');
        $raw = is_string($raw) ? explode(',', $raw) : (is_array($raw) ? $raw : array());
        $ids = array_values(array_unique(array_filter(array_map('intval', $raw), static fn (int $id): bool => $id > 0)));
        if (array() === $ids || count($ids) > 100) {
            return new WP_Error('oj_code_lab_bulk_invalid', '학생을 1~100명 선택해 주세요.', array('status' => 400));
        }
        $found = array();
        $skipped = 0;
        foreach ($ids as $id) {
            $submission = Submission_Repository::find($id);
            if (! is_array($submission) || $submission['projectId'] !== $project['internalId']
                || is_wp_error(Project_Access::authorize($project, $user, Project_Access::REPORT, $submission['userId']))) {
                $skipped++;
                continue;
            }
            $found[] = $submission;
        }
        $users = array_values(array_unique(array_column($found, 'userId')));
        $names = $users ? array_column(get_users(array('blog_id' => 0, 'include' => $users, 'fields' => array('ID', 'display_name'), 'count_total' => false)), 'display_name', 'ID') : array();
        $group = 'group' === ($project['context']['type'] ?? '');
        $sheets = array_map(static function (array $s) use ($names, $project, $group): array {
            $graded = null !== $s['gradedAt'];
            // D-017: the teacher sheet carries the special note whatever its state, and says whether a release included it.
            $note = array('note' => '', 'noteStatus' => 'none', 'noteReleased' => null !== $s['releasedAt'] && is_string($s['published']['note'] ?? null));
            if ($group) {
                $n = Special_Notes::inspect($project, $s['userId']);
                if (! is_wp_error($n)) {
                    // An unsaved automatic proposal is not the teacher's note.
                    $text = 'draft' === $n['status'] ? '' : (string) ($n['text'] ?? $n['previousText'] ?? '');
                    $current = 'saved' === $n['status'] && ($n['submission'] ?? null) === $s['id'];
                    $note['note'] = $text;
                    $note['noteStatus'] = '' === trim($text) ? 'none' : ($current ? ($n['approved'] ? 'approved' : 'draft') : ('stale' === $n['status'] ? 'stale' : 'draft'));
                }
            }
            return $note + array(
                'submissionId' => $s['id'], 'userId' => $s['userId'], 'displayName' => $names[$s['userId']] ?? ('#' . $s['userId']),
                'attemptNo' => $s['attemptNo'], 'submittedAt' => $s['submittedAt'], 'gradedAt' => $s['gradedAt'],
                'score' => $graded ? $s['score'] : null, 'grade' => $graded ? $s['grade'] : null,
                'feedback' => $s['feedback'], 'feedbackApproved' => $graded && $s['feedbackApproved'], 'releasedAt' => $s['releasedAt'],
            ) + $s['feedbackDetails'];
        }, $found);
        $criteria = 'levels' === ($project['rubric']['mode'] ?? '') ? array_map(static fn (array $c): array => array(
            'id' => $c['id'], 'title' => $c['title'],
            'levels' => array_map(static fn (array $l): array => array('label' => $l['label'], 'points' => $l['points']), $c['levels']),
        ), $project['rubric']['criteria']) : array();
        $response = rest_ensure_response(array(
            'title' => $project['title'], 'contextLabel' => (string) ($project['context']['label'] ?? ''),
            'maxScore' => Project_Schema::max_score($project['rubric']), 'criteria' => $criteria,
            'sheets' => $sheets, 'skipped' => $skipped,
        ));
        if ($response instanceof WP_REST_Response && method_exists($response, 'header')) { $response->header('Cache-Control', 'private, no-store'); }
        return $response;
    }

    public static function learner(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $learner_id = (int) $request->get_param('user_id');
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $allowed = Project_Access::authorize($project, $user, Project_Access::REPORT, $learner_id);
        if (is_wp_error($allowed)) { return $allowed; }
        if ($request->get_param('view') === 'submissions') {
            $sources = Submission_Repository::sources($project['internalId'], $learner_id);
            return is_wp_error($sources) ? $sources : rest_ensure_response(['submissions'=>$sources]);
        }
        $work = Work_Repository::find($project['internalId'], $learner_id);
        if (is_wp_error($work)) { return $work; }
        $submissions = Submission_Repository::for_learner($project['internalId'], $learner_id, true);
        if (is_wp_error($submissions)) { return $submissions; }
        $learner = get_userdata($learner_id);
        return rest_ensure_response(array(
            'userId' => $learner_id,
            'displayName' => $learner ? $learner->display_name : ('#' . $learner_id),
            'work' => $work,
            'submissions' => array_map(static function (array $submission) use ($project): array {
                $submission['check'] = Verification::present($project['settings']['verification'] ?? Verification::off(), $submission['checkStatus'], $submission['checkResult'] ?? null);
                unset($submission['checkResult']);
                return $submission;
            }, $submissions),
            'canEvaluate' => ! is_wp_error(Project_Access::authorize($project, $user, Project_Access::EVALUATE, $learner_id)),
            // Only whether the optional AI Dashboard bridge exists; no snapshot is sent here.
            'aiAvailable' => null !== Ai_Assessment::gateway(),
        ));
    }

    /** The original teacher context and REST nonce also protect the common draft/document client. */
    public static function workflow(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $project=self::load((string)$request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $actor=get_current_user_id();$student=(int)$request->get_param('user_id');
        $allowed=Project_Access::authorize($project,$actor,Project_Access::EVALUATE,$student?:null);
        if (is_wp_error($allowed)) { return $allowed; }
        $gateway=\OjCodeLab\Addon\Runtime_Bridge::workflow_commands();
        if ($gateway===null) { return new WP_Error('oj_code_lab_workflow_unavailable','공통 평가 연결을 지원하는 플랫폼으로 업데이트하세요. 원본 확정 점수는 유지됩니다.',['status'=>503]); }
        $context=['source'=>'oj-code-lab','evaluation'=>$project['id'],'assignment'=>$project['id'],'student'=>$student];
        try {
            $command=$request->get_param('command');
            if ($command===null) { return rest_ensure_response($gateway->read($actor,$context)+['clientAssets'=>$gateway->assets(),'actor'=>$actor]); }
            if (!is_array($command) || array_is_list($command)) { throw new \DomainException('평가 요청 형식을 확인하세요.'); }
            $action=$command['action']??'';
            if (!is_string($action) || $action==='') { throw new \DomainException('평가 작업을 선택하세요.'); }
            foreach ($action==='bulk'?($command['payload']['items']??[]):[$command] as $item) {
                $scope=$item['context']??[];
                foreach (['source','evaluation','assignment'] as $key) if (($scope[$key]??null)!==$context[$key]) { throw new \DomainException('현재 프로젝트의 평가 문맥을 확인하세요.',403); }
                if ($action!=='bulk' && ($scope['student']??null)!==$student) { throw new \DomainException('선택한 학생의 평가 문맥을 확인하세요.',403); }
            }
            if ($action==='read') { return rest_ensure_response($gateway->read($actor,$context+array_intersect_key($command,array_flip(['rosterCursor','rosterRevision'])))+['clientAssets'=>$gateway->assets(),'actor'=>$actor]); }
            if ($action==='ai.routing') { return rest_ensure_response($gateway->aiRouting($actor,$context,(string)($command['task']??''))); }
            if (in_array($action,['report.read','report.snapshot'],true)) { return rest_ensure_response($gateway->reportSnapshot($actor,$context+array_intersect_key($command['context']??[],['reportRevision'=>true]),(string)($command['version']??'approved'))); }
            return rest_ensure_response($gateway->execute($actor,$command));
        } catch (\DomainException $error) {
            return new WP_Error('oj_code_lab_workflow_rejected',$error->getMessage(),['status'=>in_array($error->getCode(),[403,409],true)?$error->getCode():400]);
        } catch (\Throwable) {
            return new WP_Error('oj_code_lab_workflow_unavailable','평가 연결을 확인하지 못했습니다. 입력을 보존하고 다시 불러오세요.',['status'=>503]);
        }
    }

    /** Saves an official native grade; release makes it visible to the learner, otherwise it stays private. */
    public static function grade(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        $submission = Submission_Repository::find((int) $request->get_param('submission_id'));
        if (is_wp_error($submission)) { return $submission; }
        if (null === $submission || $submission['projectId'] !== $project['internalId']) {
            return self::not_found();
        }
        $allowed = Project_Access::authorize($project, $user, Project_Access::EVALUATE, $submission['userId']);
        if (is_wp_error($allowed)) { return $allowed; }
        $expected=$request->get_param('gradeRevision');
        if($expected!==null && (!is_int($expected)||$expected<0))return new WP_Error('oj_code_lab_grade_revision','현재 채점 판을 확인하세요.',['status'=>400]);
        if($expected!==null && $expected!==$submission['gradeRevision'])return new WP_Error('oj_code_lab_grade_conflict','다른 교사가 점수를 변경했습니다. 입력을 보존하고 현재 판을 확인하세요.',['status'=>409]);
        $graded = Project_Schema::grade($request->get_param('grade'), $project['rubric']);
        if (is_wp_error($graded)) { return $graded; }
        $release = (bool) $request->get_param('release');
        $now = current_time('mysql');
        // D-017: the evaluation stage sends the score only. Feedback, its approval and
        // the last release snapshot are kept as they are (the report stage owns them).
        $score_only = null === $request->get_param('feedback') && null === $request->get_param('strengths')
            && null === $request->get_param('next') && null === $request->get_param('overall');
        if ($score_only) {
            $feedback = $submission['feedback'];
            $details = $submission['feedbackDetails'];
            $approved = null !== $submission['gradedAt'] && $submission['feedbackApproved'];
            $unchanged = $approved;
        } else {
            $feedback = Project_Schema::feedback($request->get_param('feedback'));
            if (is_wp_error($feedback)) { return $feedback; }
            $details = Project_Schema::feedback_details($request->get_param('strengths'), $request->get_param('next'), $request->get_param('overall'));
            if (is_wp_error($details)) { return $details; }
            // D-016: saving here approves the score. The feedback bundle is approved when the
            // client says so; clients from before D-016 send no flag and keep the single confirmation.
            $flag = $request->get_param('feedbackApproved');
            $approved = is_bool($flag) ? $flag : true;
            $unchanged = null !== $submission['gradedAt'] && $submission['feedbackApproved'] && $feedback === $submission['feedback'] && $details === $submission['feedbackDetails'];
        }
        $grade = Submission_Repository::compose_grade($graded['grade'], $details, $approved,
            $unchanged ? $submission['feedbackApprovedAt'] : $now, $unchanged ? $submission['feedbackApprovedBy'] : $user);
        if ($release) {
            // A release from this older path also records what the learner sees (no special note).
            $shown = $submission;
            $shown['feedback'] = $feedback; $shown['feedbackDetails'] = $details; $shown['feedbackApproved'] = $approved;
            $grade['published'] = Submission_Repository::release_view($shown, null, 'criteria', $now);
        }
        if (! Submission_Repository::save_grade($submission['id'], $grade, $feedback, $graded['score'], $user, $release, $now, $expected)) {
            $fresh=Submission_Repository::find($submission['id']);
            if($expected!==null && is_array($fresh) && $fresh['gradeRevision']!==$expected)return new WP_Error('oj_code_lab_grade_conflict','채점 판이 바뀌었습니다. 현재 입력을 보존하고 다시 확인하세요.',['status'=>409]);
            return new WP_Error('oj_code_lab_grade_failed', '평가를 저장하지 못했습니다. 입력 내용을 유지한 채 다시 시도해 주세요.', array('status' => 500));
        }
        $latest = Submission_Repository::latest($project['internalId'], $submission['userId']);
        if (is_array($latest) && $latest['id'] === $submission['id']) {
            $visible = $latest['publicResult'];
            Work_Repository::set_result($project['internalId'], $submission['userId'], $visible ? 'released' : 'graded', $visible['score'] ?? null);
        }
        $saved = Submission_Repository::find($submission['id']);
        return is_wp_error($saved) ? $saved : rest_ensure_response($saved);
    }

    /** @return array<string, mixed>|WP_Error */
    private static function load(string $uuid): array|WP_Error {
        $project = Project_Repository::find($uuid);
        if (is_wp_error($project)) { return $project; }
        return null === $project ? self::not_found() : $project;
    }

    public static function design_review(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $actor = get_current_user_id();
        $id = (string)$request['id'];
        $load = static function() use ($actor,$id): array {
            $p = self::load($id);
            if (is_wp_error($p) || $p['kind'] !== 'template' || !Project_Access::can_view_template($p,$actor)) {
                throw new \DomainException('검토할 템플릿에 접근할 권한이 없습니다.',403);
            }
            if (($p['settings']['specialNotes']['review'] ?? true) === false) {
                throw new \DomainException('세부 설정에서 활동 설계 검토가 꺼져 있습니다.',409);
            }
            return ['revision'=>(int)$p['revision'],'title'=>$p['title'],'criteria'=>$p['rubric']['criteria']??[],
                'activity'=>['mission'=>$p['brief']['description'],'goals'=>$p['brief']['goals'],'steps'=>$p['brief']['steps'],
                    'checklist'=>$p['brief']['checklist'],'reflection'=>$p['settings']['reflection']??[]]];
        };
        try {
            $result = \OjCodeLab\Projects\DesignReview::run(\OjCodeLab\Addon\Runtime_Bridge::review_gateway(),$actor,$id,(array)$request->get_json_params(),$load);
            $res=rest_ensure_response($result);$res->header('Cache-Control','private, no-store');return $res;
        } catch (\DomainException $e) { return new WP_Error('oj_code_lab_design_review',$e->getMessage(),['status'=>$e->getCode()===403?403:409]); }
        catch (\Throwable) { return new WP_Error('oj_code_lab_design_unavailable','AI 검토 서비스를 확인할 수 없습니다.',['status'=>503]); }
    }

    /** @param array<string, mixed> $project */
    private static function can_view(array $project, int $user): bool|WP_Error {
        if ('template' === $project['kind']) {
            return Project_Access::can_view_template($project, $user) ?: self::not_found();
        }
        $allowed = Project_Access::authorize($project, $user, Project_Access::REPORT);
        return is_wp_error($allowed) ? $allowed : true;
    }

    /** D-017: none / draft / approved once the score is approved, otherwise null. */
    private static function feedback_status(?array $submission): ?string {
        if (null === $submission || null === $submission['gradedAt']) { return null; }
        if ($submission['feedbackApproved']) { return 'approved'; }
        return '' === trim($submission['feedback'] . implode('', $submission['feedbackDetails'])) ? 'none' : 'draft';
    }

    /**
     * D-017: unreleased, released, or changed (the learner still sees an earlier
     * release: the score was re-approved, or feedback / a released note changed).
     *
     * @param array{state: string, text: string}|null $note
     */
    private static function release_status(?array $submission, ?array $note): ?string {
        if (null === $submission) { return null; }
        if (null === $submission['releasedAt']) {
            return null !== $submission['publicResult'] ? 'changed' : 'unreleased';
        }
        $shown = $submission['published'] ?? Submission_Repository::release_view($submission, null, 'criteria', (string) $submission['releasedAt']);
        $released_note = $shown['note'] ?? null;
        $current_note = null !== $released_note && null !== $note && 'approved' === $note['state'] ? trim($note['text']) : null;
        $next = Submission_Repository::release_view($submission, $released_note === null ? null : $current_note, (string) ($shown['scope'] ?? 'criteria'), '');
        return Submission_Repository::release_differs($shown, $next) ? 'changed' : 'released';
    }

    /**
     * @param array<string, mixed>|null $work
     * @param array<string, mixed>|null $submission
     */
    private static function roster_state(?array $work, ?array $submission): string {
        if (null === $submission) {
            return null === $work ? 'not_started' : 'in_progress';
        }
        if (null !== $submission['releasedAt']) {
            return 'released';
        }
        return null !== $submission['gradedAt'] ? 'graded' : 'submitted';
    }

    /**
     * @param array<string, mixed> $project
     * @return array<string, mixed>
     */
    private static function present(array $project, int $user, bool $full = false): array {
        $item = $project;
        unset($item['internalId'], $item['sourceId'], $item['sampleKey']);
        if($full&&\OjCodeLab\Addon\Participation::gateway())$item['participationScope']=\OjCodeLab\Addon\Participation::scope($project);
        $item['isOwner'] = $project['ownerUserId'] === $user;
        $item['canEdit'] = 'template' === $project['kind'] ? Project_Access::can_edit_template($project, $user) : true;
        $shared = 'template' === $project['kind'] && 'sample' !== $project['visibility']
            ? Shared_Content::item(Shared_Content::TEMPLATE, (int) $project['internalId']) : null;
        // D-013: registered templates show their platform scope instead of the old visibility toggle.
        $item['sharedScope'] = null !== $shared ? $shared->scope() : null;
        $item['maxScore'] = Project_Schema::max_score($project['rubric']);
        if ($full && $project['kind'] === 'assignment') {
            $item['closed'] = Project_Schema::past_due($project['settings'],time());
            $item['canClose'] = !is_wp_error(Project_Access::authorize($project,$user,Project_Access::ASSIGN));
        }
        // 1.11.0: assignments made for a class earlier are shown as "이전 수업 대상".
        $item['legacyClassTarget'] = 'assignment' === $project['kind'] && is_array($project['context'] ?? null) && 'class' === $project['context']['type'];
        unset($item['ownerUserId']);
        if (! $full) {
            unset($item['starter'], $item['solution']);
        }
        return $item;
    }

    private static function not_found(): WP_Error {
        return new WP_Error('oj_code_lab_project_not_found', '프로젝트를 찾을 수 없습니다.', array('status' => 404));
    }
}
