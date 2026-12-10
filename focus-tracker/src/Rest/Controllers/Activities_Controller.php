<?php
declare(strict_types=1);

namespace FocusTracker\Rest\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use Exception;
use FocusTracker\Addon\Context_Resolver;
use FocusTracker\Database\Activity_Repository;
use FocusTracker\Database\Observation_Design;
use FocusTracker\Database\Observation_Receipts;
use FocusTracker\Database\Score_Repository;
use FocusTracker\Database\Participation_Repository;
use FocusTracker\Support\Capabilities;
use FocusTracker\Support\School_Defaults;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * CRUD for teacher-created "활동" (activity) rows: name, target group,
 * time window, per-activity scoring weights (see docs/DESIGN.md §4, §7).
 * Every write authorizes the specific context via the Context Gateway
 * (Context_Resolver::authorize) — Capabilities::can_manage() alone only
 * proves the *feature* is enabled for this user, not that they own this
 * particular group. New schedules target groups only; older schedules that
 * target a class (수업) keep working unchanged and are flagged legacyTarget.
 */
final class Activities_Controller {
    public static function register_routes(): void {
        \FocusTracker\Addon\Assessment_Participation::registerRoutes();
        register_rest_route('focus-tracker/v1', '/observation-design', array(
            array('methods'=>WP_REST_Server::READABLE,'callback'=>[__CLASS__, 'read_design'],'permission_callback'=>[__CLASS__, 'can_manage']),
            array('methods'=>WP_REST_Server::CREATABLE,'callback'=>[__CLASS__, 'save_design'],'permission_callback'=>[__CLASS__, 'can_manage']),
        ));
        register_rest_route('focus-tracker/v1', '/activities', array(
            array(
                'methods' => WP_REST_Server::READABLE,
                'callback' => array(__CLASS__, 'index'),
                'permission_callback' => array(__CLASS__, 'can_view'),
            ),
            array(
                'methods' => WP_REST_Server::CREATABLE,
                'callback' => array(__CLASS__, 'create'),
                'permission_callback' => array(__CLASS__, 'can_manage'),
            ),
        ));

        register_rest_route('focus-tracker/v1', '/activities/(?P<id>\d+)/archive', ['methods'=>WP_REST_Server::CREATABLE, 'callback'=>[__CLASS__,'archive'], 'permission_callback'=>[__CLASS__,'authorize_delete']]);
        register_rest_route('focus-tracker/v1', '/activities/(?P<id>\d+)/receipts', [
            'methods'=>WP_REST_Server::READABLE, 'callback'=>[__CLASS__, 'receipts'], 'permission_callback'=>[__CLASS__, 'can_view'],
        ]);
        register_rest_route('focus-tracker/v1', '/activities/(?P<id>\d+)', array(
            array('methods' => WP_REST_Server::EDITABLE, 'callback' => array(__CLASS__, 'update'), 'permission_callback' => array(__CLASS__, 'can_manage')),
            array('methods' => WP_REST_Server::DELETABLE, 'callback' => array(__CLASS__, 'delete'), 'permission_callback' => array(__CLASS__, 'authorize_delete')),
        ));
    }

    public static function archive(WP_REST_Request $request): WP_REST_Response|WP_Error {
        if (true !== ($allowed=self::authorize_delete($request))) return $allowed;
        try { return rest_ensure_response(\FocusTracker\Database\Assessment_Archive::change(get_current_user_id(),(int)$request->get_param('id'),self::json_body($request))); }
        catch (\DomainException $error) { return new WP_Error('focus_tracker_archive_denied',$error->getMessage(),['status'=>$error->getCode()?:403]); }
        catch (\Throwable) { return new WP_Error('focus_tracker_archive_unavailable','보관 상태를 저장하지 못했습니다. 선택 내용은 유지되므로 다시 시도하세요.',['status'=>503]); }
    }

    public static function can_view(): bool|WP_Error {
        return Capabilities::can_view() ?: new WP_Error('focus_tracker_forbidden', __('열람 권한이 없습니다.', 'focus-tracker'), array('status' => 403));
    }

    public static function can_manage(): bool|WP_Error {
        return Capabilities::can_manage() ?: new WP_Error('focus_tracker_forbidden', __('관리 권한이 없습니다.', 'focus-tracker'), array('status' => 403));
    }

    public static function authorize_delete(WP_REST_Request $request): bool|WP_Error {
        $allowed = self::can_manage();
        if ($allowed !== true) { return $allowed; }
        $nonce = (string) $request->get_header('X-WP-Nonce');
        if ($nonce === '') { $nonce = (string) $request->get_param('_wpnonce'); }
        return wp_verify_nonce($nonce, 'wp_rest') !== false ? true : new WP_Error('focus_tracker_bad_nonce', __('요청을 검증할 수 없습니다.', 'focus-tracker'), array('status' => 403));
    }

    /** Hide a schedule and stop its authorization, retaining historical records. */
    public static function delete(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $allowed = self::authorize_delete($request);
        if ($allowed !== true) { return $allowed; }
        $id = filter_var($request->get_param('id'), FILTER_VALIDATE_INT, array('options' => array('min_range' => 1)));
        if ($id === false) { return self::validation_error(__('활동 번호가 올바르지 않습니다.', 'focus-tracker')); }
        global $wpdb;
        if (false === $wpdb->query('START TRANSACTION')) { return self::delete_failed(); }
        try {
            if (! Activity_Repository::lock_mutations()) { throw new \RuntimeException('activity_mutation_lock'); }
            // Do not acquire learner privacy/quota locks after this activity
            // lock. Ingestion/checks already take those before activity locks.
            $activity = Activity_Repository::find($id, true);
            if ('' !== (string) $wpdb->last_error) { throw new \RuntimeException('activity_read'); }
            if ($activity === null || $activity['owner_user_id'] !== get_current_user_id()) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('focus_tracker_not_found', __('활동을 찾을 수 없습니다.', 'focus-tracker'), array('status' => 404));
            }
            try { $revision = Context_Resolver::authorize(get_current_user_id(), $activity['context_type'], $activity['context_id'], Context_Resolver::OPERATION_MANAGE); }
            catch (\Throwable $error) { $revision = null; }
            if ($revision === null) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('focus_tracker_context_denied', __('이 활동의 대상을 관리할 권한이 없습니다.', 'focus-tracker'), array('status' => 403));
            }
            if ($activity['status'] === Activity_Repository::STATUS_DELETED) {
                if (false === $wpdb->query('COMMIT')) { $wpdb->query('ROLLBACK'); return self::delete_failed(); }
                return rest_ensure_response(array('id' => $id, 'deleted' => true));
            }
            $end = min($activity['ends_at'], current_time('mysql', true));
            if ($activity['status'] === Activity_Repository::STATUS_CLOSED) { $end = min($end, $activity['updated_at']); }
            $end = max($activity['starts_at'], $end); // An unstarted deleted schedule has an empty historical window.
            if (! Activity_Repository::update($id, array('status' => Activity_Repository::STATUS_DELETED, 'ends_at' => $end))
                || ! \FocusTracker\Checks\Check_Service::reconcile_activity_windows($id)) { throw new \RuntimeException('activity_delete'); }
            Score_Repository::invalidate_activity($id);
            if ('' !== (string) $wpdb->last_error) { throw new \RuntimeException('score_delete'); }
            if (false === $wpdb->delete(\FocusTracker\Database\Installer::journal_table(), ['activity_id' => $id])) { throw new \RuntimeException('journal_delete'); }
            if ('' !== (string) $wpdb->last_error || false === $wpdb->query('COMMIT')) { throw new \RuntimeException('activity_commit'); }
        } catch (\Throwable $error) { $wpdb->query('ROLLBACK'); return self::delete_failed(); }
        \FocusTracker\Support\Audit_Log::record('activity_deleted', $id, array('status', 'ends_at'));
        return rest_ensure_response(array('id' => $id, 'deleted' => true));
    }

    private static function delete_failed(): WP_Error { return new WP_Error('focus_tracker_delete_failed', __('활동을 삭제하지 못했습니다. 다시 시도해 주세요.', 'focus-tracker'), array('status' => 503)); }

    public static function index(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $status = $request->get_param('status');
        $ref = $request->get_param('design_ref');
        $type = $request->get_param('context_type');
        $id = $request->get_param('context_id');
        if (($ref !== null && (!is_string($ref) || ($ref !== 'primary' && !preg_match('/^[a-f0-9]{24}$/D', $ref))))
            || (null !== $status && (! is_string($status) || ! in_array($status, array('scheduled', 'active', 'closed'), true)))
            || ((null === $type) !== (null === $id))
            || (null !== $type && (! is_string($type) || ! in_array($type, array('class', 'group'), true) || ! is_string($id) || ! self::valid_context_id($id)))) {
            return self::validation_error(__('활동 조회 조건이 올바르지 않습니다.', 'focus-tracker'));
        }
        if (null !== $type && null === Context_Resolver::authorize(get_current_user_id(), $type, $id, Context_Resolver::OPERATION_REPORT)) {
            return new WP_Error('focus_tracker_context_denied', __('해당 대상의 활동을 열람할 권한이 없습니다.', 'focus-tracker'), array('status' => 403));
        }
        $activities = Activity_Repository::list_for_owner(get_current_user_id(), $status, $type, $id, $ref);
        $contexts = array();
        foreach (Context_Resolver::list_teaching_contexts(get_current_user_id()) as $context) { $contexts[$context['type'] . ':' . $context['id']] = $context['label']; }
        $presented = $visible = $revisions = $rosters = [];
        foreach ($activities as $activity) {
            $key = $activity['context_type'] . ':' . $activity['context_id'];
            if (!array_key_exists($key, $revisions)) {
                $revisions[$key] = Context_Resolver::authorize(get_current_user_id(), $activity['context_type'], $activity['context_id'], Context_Resolver::OPERATION_REPORT);
                if ($revisions[$key] !== null) {
                    try { $ids = Context_Resolver::verified_learner_ids(get_current_user_id(), $activity['context_type'], $activity['context_id'], $revisions[$key]); }
                    catch (\Throwable $error) { $ids = null; }
                    $rosters[$key] = $ids === null ? null : array_fill_keys($ids, true);
                }
            }
            if ($revisions[$key] === null) { continue; }
            $visible[] = $activity;
        }
        try { $members = Observation_Receipts::members($visible, $rosters); } catch (\Throwable $error) { $members = []; }
        $archives=\FocusTracker\Database\Assessment_Archive::states(array_column($visible,'id'));
        foreach ($visible as $activity) {
            $item = self::present($activity,$archives[$activity['id']]);
            $item['participantCount'] = isset($members[$activity['id']]) ? count($members[$activity['id']]) : null;
            $item['contextLabel'] = $contexts[$activity['context_type'] . ':' . $activity['context_id']] ?? $activity['context_id'];
            $presented[] = $item;
        }
        return rest_ensure_response($presented);
    }

    public static function receipts(WP_REST_Request $request): WP_REST_Response|WP_Error {
        if (true !== ($allowed = self::can_view())) { return $allowed; }
        $actor = get_current_user_id();
        $a = Activity_Repository::find((int)$request->get_param('id'));
        if (!$a || $a['status'] === Activity_Repository::STATUS_DELETED || $a['owner_user_id'] !== $actor) {
            return new WP_Error('focus_tracker_not_found', '활동을 찾을 수 없습니다.', ['status'=>404]);
        }
        $revision = Context_Resolver::authorize($actor, $a['context_type'], $a['context_id'], Context_Resolver::OPERATION_REPORT);
        if ($revision === null) { return new WP_Error('focus_tracker_context_denied', '열람 권한이 없습니다.', ['status'=>403]); }
        try {
            $ids = Context_Resolver::verified_learner_ids($actor, $a['context_type'], $a['context_id'], $revision);
            if ($ids === null) { throw new \RuntimeException('receipt_roster'); }
            $members = Observation_Receipts::members([$a], [$a['context_type'].':'.$a['context_id']=>array_fill_keys($ids, true)], true);
            $rows = [];
            $users = array_keys($members[$a['id']]);
            sort($users, SORT_NUMERIC);
            foreach (array_chunk($users, 100) as $chunk) {
                if (function_exists('cache_users')) { cache_users($chunk); }
                foreach ($chunk as $id) { $rows[] = ['userId'=>$id, 'displayName'=>get_userdata($id)->display_name ?? (string)$id] + $members[$a['id']][$id]; }
            }
            return rest_ensure_response(['rows'=>$rows]);
        } catch (\Throwable $e) { return new WP_Error('focus_tracker_receipts_unavailable', '참여 기록을 확인할 수 없습니다.', ['status'=>503]); }
    }

    public static function read_design(?WP_REST_Request $request = null): WP_REST_Response|WP_Error {
        if (true !== ($allowed = self::can_manage())) { return $allowed; }
        try {
            $actor = get_current_user_id();
            if ($request?->get_param('list') === '1') return rest_ensure_response(['designs'=>Observation_Design::listing($actor)]);
            return rest_ensure_response(['design'=>Observation_Design::read($actor, $request?->get_param('design_ref') ?? 'primary')]);
        }
        catch (\Throwable $e) { return self::design_unavailable(); }
    }

    private static function design_unavailable(): WP_Error {
        return new WP_Error('focus_tracker_design_unavailable', __('관찰 작업본을 읽거나 저장하지 못했습니다.', 'focus-tracker'), ['status'=>503]);
    }

    private static function design_conflict(): WP_Error {
        return new WP_Error('focus_tracker_design_conflict', __('다른 창에서 작업본이 바뀌었습니다. 목록에서 작업본을 다시 열어 주세요.', 'focus-tracker'), ['status'=>409]);
    }

    public static function save_design(WP_REST_Request $request): WP_REST_Response|WP_Error {
        if (true !== ($allowed = self::can_manage())) { return $allowed; }
        $p = self::json_body($request);
        if (!is_string($p['revision'] ?? null)) return self::design_conflict();
        $scope = self::design_scope($p);
        if ($scope instanceof WP_Error) return $scope;
        try {
            $ref = $p['design_ref'] ?? 'primary';
            // Retain the policy captured with an imported observation when the teacher edits it.
            $existing = Observation_Design::read(get_current_user_id(), $ref);
            if (isset($existing['scope']['policy'])) $scope['policy'] = $existing['scope']['policy'];
            $design = Observation_Design::save(get_current_user_id(), $p['revision'], $scope, $ref);
        } catch (\Throwable $e) { return self::design_unavailable(); }
        return $design === null ? self::design_conflict() : rest_ensure_response(['design'=>$design]);
    }

    public static function design_scope(array $p): array|WP_Error {
        $name = is_string($p['name'] ?? null) ? sanitize_text_field($p['name']) : '';
        if (!self::valid_name($name)) { return self::validation_error(__('관찰 이름을 확인해 주세요.', 'focus-tracker')); }
        $problems = self::sanitize_problem_ids($p['problem_ids'] ?? null);
        $targets = self::target_pages($p['target_pages'] ?? []);
        if ($problems instanceof WP_Error) { return $problems; }
        if ($targets instanceof WP_Error) { return $targets; }
        if (!self::targets_in_problem_scope($targets, $problems)) { return self::validation_error(__('목표 문제를 대상 문제 번호에 포함해 주세요.', 'focus-tracker')); }
        $scope = ['name'=>$name, 'problem_ids'=>$problems,'target_pages'=>array_column($targets, 'path')];
        $defaults = School_Defaults::for_teacher(get_current_user_id());
        foreach (['weight_focus','weight_selfreg','weight_activity'] as $key) {
            $value = $p[$key] ?? $defaults[$key];
            if (!self::valid_weight($value)) { return self::validation_error(__('가중치는 0 이상 100 이하의 숫자여야 합니다.', 'focus-tracker')); }
            $scope[$key] = round((float)$value, 1);
        }
        return $scope;
    }

    public static function create(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $params = self::json_body($request);
        $user_id = get_current_user_id();
        if (array_key_exists('design_revision', $params)) {
            try { $design = Observation_Design::read($user_id, $params['design_ref'] ?? 'primary'); }
            catch (\Throwable $e) { return self::design_unavailable(); }
            if ($design === null || $params['design_revision'] !== $design['revision']) { return self::design_conflict(); }
            $params = array_merge($params, $design['scope']);
        }

        foreach (array('name', 'context_type', 'context_id', 'starts_at', 'ends_at') as $field) {
            if (! isset($params[$field]) || ! is_string($params[$field])) { return self::validation_error(__('활동 입력 형식이 올바르지 않습니다.', 'focus-tracker')); }
        }

        $name = isset($params['name']) ? sanitize_text_field((string) $params['name']) : '';
        $context_type = isset($params['context_type']) ? sanitize_key((string) $params['context_type']) : '';
        $context_id = isset($params['context_id']) ? sanitize_text_field((string) $params['context_id']) : '';
        $starts_at = self::to_mysql_utc(isset($params['starts_at']) ? (string) $params['starts_at'] : '');
        $ends_at = self::to_mysql_utc(isset($params['ends_at']) ? (string) $params['ends_at'] : '');
        $problem_ids = self::sanitize_problem_ids($params['problem_ids'] ?? null);
        if ($problem_ids instanceof WP_Error) { return $problem_ids; }
        $targets = self::target_pages($params['target_pages'] ?? array());
        if ($targets instanceof WP_Error) { return $targets; }
        if (! self::targets_in_problem_scope($targets, $problem_ids)) { return self::validation_error(__('목표 문제를 대상 문제 번호에 포함해 주세요.', 'focus-tracker')); }

        if (! self::valid_name($name)) {
            return self::validation_error(__('활동 이름을 입력해 주세요.', 'focus-tracker'));
        }

        if ('class' === $context_type) {
            // A 수업 is a bundle of problems, not a cohort: schedules go to groups.
            return new WP_Error('focus_tracker_group_required', __('새 활동은 그룹을 선택해 만들어 주세요. 기존 수업 대상 활동은 그대로 열람·관리할 수 있습니다.', 'focus-tracker'), array('status' => 400));
        }
        if ('group' !== $context_type || ! self::valid_context_id($context_id)) {
            return self::validation_error(__('대상 그룹을 선택해 주세요.', 'focus-tracker'));
        }

        if (null === $starts_at || null === $ends_at || $ends_at <= $starts_at) {
            return self::validation_error(__('종료 시각은 시작 시각보다 뒤여야 합니다.', 'focus-tracker'));
        }

        $context_revision = Context_Resolver::authorize($user_id, $context_type, $context_id, Context_Resolver::OPERATION_MANAGE);
        if (null === $context_revision) {
            return new WP_Error('focus_tracker_context_denied', __('해당 그룹을 관리할 권한이 없습니다.', 'focus-tracker'), array('status' => 403));
        }

        // D-013: the creating teacher's default (own version or school default).
        $settings = School_Defaults::for_teacher($user_id);
        foreach (array('weight_focus', 'weight_selfreg', 'weight_activity') as $key) {
            if (isset($params[$key]) && ! self::valid_weight($params[$key])) {
                return self::validation_error(__('가중치는 0 이상 100 이하의 숫자여야 합니다.', 'focus-tracker'));
            }
        }
        $data = array(
            'name' => $name,
            'owner_user_id' => $user_id,
            'design_version' => $design['version'] ?? null,
            'design_ref' => isset($design) ? ($params['design_ref'] ?? 'primary') : null,
            'observation_policy' => $design['scope']['policy'] ?? null,
            'context_type' => $context_type,
            'context_id' => $context_id,
            'problem_ids' => $problem_ids,
            'target_pages' => $targets,
            'starts_at' => $starts_at,
            'ends_at' => $ends_at,
            'weight_focus' => isset($params['weight_focus']) ? (float) $params['weight_focus'] : $settings['weight_focus'],
            'weight_selfreg' => isset($params['weight_selfreg']) ? (float) $params['weight_selfreg'] : $settings['weight_selfreg'],
            'weight_activity' => isset($params['weight_activity']) ? (float) $params['weight_activity'] : $settings['weight_activity'],
        );

        if(isset($params['assessment_mode'])&&!is_bool($params['assessment_mode']))return self::validation_error('평가 배포 여부를 확인해 주세요.');
        if(($params['assessment_mode']??false)===true){
            if(!isset($design))return self::validation_error('저장한 관찰 설계에서 평가를 배포해 주세요.');
            try{$data['workflow_snapshot']=\FocusTracker\Addon\Workflow_Source::deploymentSnapshot($user_id,$params['design_ref']??'primary',$design);}catch(\Throwable $e){return new WP_Error('focus_tracker_workflow_snapshot',$e instanceof \DomainException?$e->getMessage():'평가 기준과 검토 판을 고정하지 못했습니다.',['status'=>409]);}
            if(\FocusTracker\Addon\Assessment_Participation::gateway())$data['workflow_snapshot']['participationPolicyVersion']=1;
        }
        $result = isset($design) ? Activity_Repository::deploy($data) : ['id'=>Activity_Repository::create($data),'new'=>true];
        if(($result['conflict']??null)==='assessment_mode')return new WP_Error('focus_tracker_assessment_mode','이미 평가로 배포한 관찰입니다. 평가 선택을 해제해 검토를 우회할 수 없습니다.',['status'=>409]);
        if (!isset($result['id'])) {
            return new WP_Error('focus_tracker_create_failed', __('활동을 만들지 못했습니다.', 'focus-tracker'), array('status' => 500));
        }

        $created = Activity_Repository::find($result['id']);
        try{\FocusTracker\Addon\Assessment_Participation::freeze($created);}
        catch(\DomainException $error){return \FocusTracker\Addon\Assessment_Participation::failure($error);}
        if ($result['new']) {
            \FocusTracker\Support\Audit_Log::record('activity_created', $result['id']);
            self::reconcile($created, $context_revision);
        }
        return rest_ensure_response(self::present($created));
    }

    public static function update(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $id = (int) $request->get_param('id');
        $activity = Activity_Repository::find($id);

        if (null === $activity || $activity['status'] === Activity_Repository::STATUS_DELETED || (int) $activity['owner_user_id'] !== get_current_user_id()) {
            return new WP_Error('focus_tracker_not_found', __('활동을 찾을 수 없습니다.', 'focus-tracker'), array('status' => 404));
        }

        $params = self::json_body($request);
        $update = array();

        foreach (array('name', 'starts_at', 'ends_at', 'status') as $field) {
            if (array_key_exists($field, $params) && ! is_string($params[$field])) { return self::validation_error(__('활동 입력 형식이 올바르지 않습니다.', 'focus-tracker')); }
        }
        if (array_key_exists('context_type', $params) || array_key_exists('context_id', $params) || array_key_exists('owner_user_id', $params)) {
            return self::validation_error(__('활동의 대상과 소유자는 변경할 수 없습니다. 새 활동을 만들어 주세요.', 'focus-tracker'));
        }

        $context_revision = Context_Resolver::authorize(get_current_user_id(), (string) $activity['context_type'], (string) $activity['context_id'], Context_Resolver::OPERATION_MANAGE);
        if (null === $context_revision) {
            return new WP_Error('focus_tracker_context_denied', __('이 활동의 대상을 관리할 권한이 없습니다.', 'focus-tracker'), array('status' => 403));
        }
        if ($activity['status'] === Activity_Repository::STATUS_CLOSED) {
            return new WP_Error('focus_tracker_activity_closed', __('종료한 활동은 변경할 수 없습니다. 새 활동을 만들어 주세요.', 'focus-tracker'), array('status' => 409));
        }
        $scoring_fields = array('starts_at', 'ends_at', 'problem_ids', 'weight_focus', 'weight_selfreg', 'weight_activity', 'status');
        if (array_intersect($scoring_fields, array_keys($params)) && Activity_Repository::has_archived_scores($id)) {
            return new WP_Error('focus_tracker_activity_archived', __('원시 기록 보관 기간이 끝난 활동의 평가 범위는 변경할 수 없습니다.', 'focus-tracker'), array('status' => 409));
        }

        if (isset($params['name'])) {
            $update['name'] = sanitize_text_field((string) $params['name']);
            if (! self::valid_name($update['name'])) {
                return self::validation_error(__('활동 이름을 입력해 주세요.', 'focus-tracker'));
            }
        }
        if (isset($params['starts_at'])) {
            $converted = self::to_mysql_utc((string) $params['starts_at']);
            if (null === $converted) {
                return self::validation_error(__('시작 시각이 올바르지 않습니다.', 'focus-tracker'));
            }
            $update['starts_at'] = $converted;
        }
        if (isset($params['ends_at'])) {
            $converted = self::to_mysql_utc((string) $params['ends_at']);
            if (null === $converted) {
                return self::validation_error(__('종료 시각이 올바르지 않습니다.', 'focus-tracker'));
            }
            $update['ends_at'] = $converted;
        }
        if (isset($params['status'])) {
            if (! in_array($params['status'], array(Activity_Repository::STATUS_SCHEDULED, Activity_Repository::STATUS_ACTIVE, Activity_Repository::STATUS_CLOSED), true)) {
                return self::validation_error(__('활동 상태가 올바르지 않습니다.', 'focus-tracker'));
            }
            $update['status'] = $params['status'];
        }
        foreach (array('weight_focus', 'weight_selfreg', 'weight_activity') as $key) {
            if (isset($params[$key])) {
                if (! self::valid_weight($params[$key])) {
                    return self::validation_error(__('가중치는 0 이상 100 이하의 숫자여야 합니다.', 'focus-tracker'));
                }
                $update[$key] = (float) $params[$key];
            }
        }
        if (array_key_exists('problem_ids', $params)) {
            $update['problem_ids'] = self::sanitize_problem_ids($params['problem_ids']);
            if ($update['problem_ids'] instanceof WP_Error) { return $update['problem_ids']; }
        }

        if (array_key_exists('target_pages', $params)) {
            $targets = self::target_pages($params['target_pages']);
            if ($targets instanceof WP_Error) { return $targets; }
            $update['target_pages'] = $targets;
        }

        // Closing an activity early also closes its observation window.
        if (($update['status'] ?? '') === Activity_Repository::STATUS_CLOSED && $activity['status'] !== Activity_Repository::STATUS_CLOSED) {
            $update['ends_at'] = min($update['ends_at'] ?? $activity['ends_at'], current_time('mysql', true));
        }
        if (($update['ends_at'] ?? $activity['ends_at']) <= ($update['starts_at'] ?? $activity['starts_at'])) {
            return self::validation_error(__('종료 시각은 시작 시각보다 뒤여야 합니다.', 'focus-tracker'));
        }
        global $wpdb;
        if (false === $wpdb->query('START TRANSACTION')) {
            return new WP_Error('focus_tracker_update_failed', __('활동을 저장하지 못했습니다.', 'focus-tracker'), array('status' => 503));
        }
        if (! Activity_Repository::lock_mutations()) { $wpdb->query('ROLLBACK'); return new WP_Error('focus_tracker_update_failed', __('활동을 저장하지 못했습니다.', 'focus-tracker'), array('status' => 503)); }
        $locked = Activity_Repository::find($id, true);
        if ('' !== (string) $wpdb->last_error) { $wpdb->query('ROLLBACK'); return new WP_Error('focus_tracker_update_failed', __('활동을 저장하지 못했습니다.', 'focus-tracker'), array('status' => 503)); }
        if ($locked === null || $locked['status'] === Activity_Repository::STATUS_DELETED || $locked['owner_user_id'] !== get_current_user_id()) {
            $wpdb->query('ROLLBACK'); return new WP_Error('focus_tracker_not_found', __('활동을 찾을 수 없습니다.', 'focus-tracker'), array('status' => 404));
        }
        if ($locked['status'] === Activity_Repository::STATUS_CLOSED) {
            $wpdb->query('ROLLBACK'); return new WP_Error('focus_tracker_activity_closed', __('종료한 활동은 변경할 수 없습니다.', 'focus-tracker'), array('status' => 409));
        }
        if (isset($locked['design_version']) && array_intersect(array_keys($update), ['name','problem_ids','target_pages','weight_focus','weight_selfreg','weight_activity'])) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('focus_tracker_design_locked', __('배포한 관찰 설계는 바꿀 수 없습니다. 작업본을 수정해 새로 배포해 주세요.', 'focus-tracker'), ['status'=>409]);
        }
        if (($update['ends_at'] ?? $locked['ends_at']) <= ($update['starts_at'] ?? $locked['starts_at'])) {
            $wpdb->query('ROLLBACK'); return self::validation_error(__('종료 시각은 시작 시각보다 뒤여야 합니다.', 'focus-tracker'));
        }
        if (! self::targets_in_problem_scope($update['target_pages'] ?? $locked['target_pages'], array_key_exists('problem_ids', $update) ? $update['problem_ids'] : $locked['problem_ids'])) {
            $wpdb->query('ROLLBACK');
            return self::validation_error(__('목표 문제를 대상 문제 번호에 포함해 주세요.', 'focus-tracker'));
        }
        if (isset($update['target_pages']) && $update['target_pages'] !== $locked['target_pages']
            && $locked['starts_at'] <= current_time('mysql', true)) {
            $wpdb->query('ROLLBACK');
            return self::validation_error(__('관찰이 시작된 뒤에는 목표 페이지를 바꿀 수 없습니다. 새 활동을 만들어 주세요.', 'focus-tracker'));
        }
        if (! Activity_Repository::update($id, $update)
            || ! \FocusTracker\Checks\Check_Service::reconcile_activity_windows($id)) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('focus_tracker_update_failed', __('활동을 저장하지 못했습니다.', 'focus-tracker'), array('status' => 500));
        }
        Score_Repository::invalidate_activity($id);
        if (false === $wpdb->query('COMMIT')) {
            $wpdb->query('ROLLBACK');
            return new WP_Error('focus_tracker_update_failed', __('활동을 저장하지 못했습니다.', 'focus-tracker'), array('status' => 503));
        }

        $updated = Activity_Repository::find($id);
        if (isset($update['ends_at'])) { Teacher_Journal_Controller::schedule($id); }
        \FocusTracker\Support\Audit_Log::record('activity_updated', $id, array_keys($update));
        self::reconcile($updated, $context_revision);
        return rest_ensure_response(self::present($updated));
    }

    /** @return array<string, mixed> */
    private static function present(?array $activity,?array $archive=null): array {
        if (null === $activity) {
            return array();
        }

        $archive=$archive??\FocusTracker\Database\Assessment_Archive::state((int)$activity['id']);
        return array(
            'id' => $activity['id'],
            'archived' => $archive['archived'],
            'archiveRevision' => $archive['revision'],
            'name' => $activity['name'],
            'contextType' => $activity['context_type'],
            'contextId' => $activity['context_id'],
            // Older schedules may target a class (수업); they keep working as before.
            'legacyTarget' => 'group' !== $activity['context_type'],
            'problemIds' => $activity['problem_ids'],
            'targetPages' => $activity['target_pages'] ?? array(),
            'designVersion' => isset($activity['design_version']) ? (int)$activity['design_version'] : null,
            'designRef' => $activity['design_ref'] ?? null,
            'participationManaged' => \FocusTracker\Addon\Assessment_Participation::required($activity),
            // Stored values are always UTC (converted on write by to_mysql_utc()).
            'startsAt' => str_replace(' ', 'T', (string) $activity['starts_at']) . 'Z',
            'endsAt' => str_replace(' ', 'T', (string) $activity['ends_at']) . 'Z',
            'weightFocus' => $activity['weight_focus'],
            'weightSelfreg' => $activity['weight_selfreg'],
            'weightActivity' => $activity['weight_activity'],
            'status' => $activity['status'],
            'effectiveStatus' => Activity_Repository::effective_status($activity),
            'canEditSchedule' => $activity['status'] !== Activity_Repository::STATUS_CLOSED && !(isset($activity['has_archived_scores']) ? (bool)$activity['has_archived_scores'] : Activity_Repository::has_archived_scores($activity['id'])),
        );
    }

    private static function to_mysql_utc(string $input): ?string {
        $input = trim($input);
        if ('' === $input) {
            return null;
        }

        // Accept an actual calendar date, never relative dates or PHP's rollover
        // of an invalid date. Naive API values retain the site's timezone.
        if (! preg_match('/^(\d{4})-(\d{2})-(\d{2})[T ](\d{2}):(\d{2})(?::(\d{2})(?:\.\d{1,6})?)?(?:[zZ]|[+-]\d{2}:?\d{2})?$/D', $input, $parts)
            || ! checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])
            || (int) $parts[4] > 23 || (int) $parts[5] > 59 || (int) ($parts[6] ?? 0) > 59) { return null; }
        if (preg_match('/[+-](\d{2}):?(\d{2})$/D', $input, $offset)
            && ((int) $offset[1] > 14 || (int) $offset[2] > 59 || ((int) $offset[1] === 14 && (int) $offset[2] !== 0))) { return null; }

        try {
            // <input type="datetime-local"> submits a naive string with no
            // offset — treat that as the site's configured timezone rather
            // than the server process's default one.
            $has_offset = (bool) preg_match('/[zZ]|[+-]\d{2}:?\d{2}$/', $input);
            $date = $has_offset ? new DateTimeImmutable($input) : new DateTimeImmutable($input, wp_timezone());
            $errors = DateTimeImmutable::getLastErrors();
            if (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) { return null; }
            if (! $has_offset) {
                $wall = substr(str_replace(' ', 'T', $input), 0, 19);
                $format = strlen($wall) === 16 ? 'Y-m-d\TH:i' : 'Y-m-d\TH:i:s';
                if ($date->format($format) !== $wall) { return null; }
            }
        } catch (Exception $e) {
            return null;
        }

        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    /** @return list<int>|WP_Error|null */
    private static function targets_in_problem_scope(array $targets, ?array $problems): bool {
        if ($problems === null) { return true; }
        foreach ($targets as $target) {
            $page = \FocusTracker\Tracking\Page_Context::classify($target['path']);
            if ($page !== null && $page['problemId'] !== null && ! in_array($page['problemId'], $problems, true)) { return false; }
        }
        return true;
    }

    private static function target_pages(mixed $paths): array|WP_Error {
        $error = static fn () => self::validation_error(__('인식 가능한 내부 학습 페이지 경로를 최대 30개까지 선택하세요. URL 매개변수는 저장하지 않습니다.', 'focus-tracker'));
        if (! is_array($paths) || ! array_is_list($paths) || count($paths) > 30) { return $error(); }
        $targets = array();
        foreach ($paths as $path) {
            if (! is_string($path) || strlen($path) > 200 || ! str_starts_with($path, '/')) { return $error(); }
            $page = \FocusTracker\Tracking\Page_Context::classify($path);
            if ($page === null) { return $error(); }
            $targets[$page['key']] = array('key' => $page['key'], 'path' => rtrim($path, '/') ?: '/');
        }
        ksort($targets);
        return array_values($targets);
    }

    private static function sanitize_problem_ids($value): array|WP_Error|null {
        if (null === $value || $value === array()) {
            return null;
        }
        if (! is_array($value) || ! array_is_list($value) || count($value) > 1000) { return self::validation_error(__('대상 문제 번호가 올바르지 않습니다.', 'focus-tracker')); }
        $ids = array();
        foreach ($value as $item) {
            if ((! is_int($item) && ! is_string($item)) || false === ($id = filter_var($item, FILTER_VALIDATE_INT, array('options' => array('min_range' => 1))))) {
                return self::validation_error(__('대상 문제 번호는 양의 정수여야 합니다.', 'focus-tracker'));
            }
            $ids[] = $id;
        }
        return array_values(array_unique($ids));
    }

    private static function validation_error(string $message): WP_Error {
        return new WP_Error('focus_tracker_invalid_payload', $message, array('status' => 400));
    }

    private static function valid_weight($value): bool {
        return is_numeric($value) && is_finite((float) $value) && (float) $value >= 0.0 && (float) $value <= 100.0;
    }

    private static function valid_context_id(string $id): bool {
        return strlen($id) <= 160 && preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:@-]*$/D', $id) === 1;
    }

    private static function valid_name(string $name): bool {
        return trim($name) !== '' && preg_match('/^.{1,191}$/usD', $name) === 1;
    }

    private static function reconcile(?array $activity, string $revision): void {
        if (null === $activity) { return; }
        $learner_ids = Context_Resolver::list_all_learner_ids(get_current_user_id(), (string) $activity['context_type'], (string) $activity['context_id'], $revision);
        Participation_Repository::link_matching_sessions($activity, $learner_ids);
    }

    /** @return array<string, mixed> */
    private static function json_body(WP_REST_Request $request): array {
        $params = $request->get_json_params();

        return is_array($params) ? $params : array();
    }
}
