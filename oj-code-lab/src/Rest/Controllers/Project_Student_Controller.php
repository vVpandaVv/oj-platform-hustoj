<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Rest\Controllers;

use OjCodeLab\Projects\Project_Access;
use OjCodeLab\Projects\Project_Cells;
use OjCodeLab\Projects\Project_Repository;
use OjCodeLab\Projects\Project_Schema;
use OjCodeLab\Projects\Submission_Repository;
use OjCodeLab\Projects\Work_Repository;
use OjCodeLab\Support\Capabilities;
use OjCodeLab\Support\Database_Lock;
use WP_Error;
use WP_REST_Request;
use WP_REST_Response;
use WP_REST_Server;

/**
 * Learner side: assigned projects, the project notebook (format 3) and
 * submissions. Every route is scoped to the current user and re-checks the
 * learner's own class/group membership ("participate").
 */
final class Project_Student_Controller {
    public static function register_routes(): void {
        $ns = 'oj-code-lab/v1';
        $can = array(__CLASS__, 'can_use');
        register_rest_route($ns, '/my-projects', array(
            'methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'index'), 'permission_callback' => $can,
        ));
        register_rest_route($ns,'/my-projects/'.Project_Teacher_Controller::UUID.'/start',['methods'=>'POST','callback'=>[__CLASS__,'start'],'permission_callback'=>$can]);
        // Read and save share one path, like the free notebook's /notebook (lab.js uses one notebookPath).
        register_rest_route($ns, '/my-projects/' . Project_Teacher_Controller::UUID, array(
            array('methods' => WP_REST_Server::READABLE, 'callback' => array(__CLASS__, 'show'), 'permission_callback' => $can),
            array('methods' => 'PUT', 'callback' => array(__CLASS__, 'save'), 'permission_callback' => $can),
        ));
        register_rest_route($ns, '/my-projects/' . Project_Teacher_Controller::UUID . '/submissions', array(
            'methods' => 'POST', 'callback' => array(__CLASS__, 'submit'), 'permission_callback' => $can,
        ));
        register_rest_route($ns, '/my-projects/' . Project_Teacher_Controller::UUID . '/workflow', array(
            'methods'=>'GET, POST','callback'=>array(__CLASS__,'workflow'),'permission_callback'=>$can,
        ));
    }

    public static function can_use(): bool|WP_Error {
        return Capabilities::can_use() ?: new WP_Error('oj_code_lab_forbidden', '이용 권한이 없습니다.', array('status' => 403));
    }

    public static function index(): WP_REST_Response|WP_Error {
        if(!\OjCodeLab\Addon\Runtime_Bridge::publication_available())return new WP_Error('oj_code_lab_publication_unavailable','공개 결과 연결을 지원하는 플랫폼이 필요합니다.',['status'=>503]);
        $user = get_current_user_id();
        $candidates = Project_Repository::published_contexts();
        if (is_wp_error($candidates)) { return $candidates; }
        $contexts = Project_Access::learner_contexts($user, $candidates);
        $projects = Project_Repository::assignments_for_contexts($contexts, array('published'));
        if (is_wp_error($projects)) { return $projects; }
        $work = Work_Repository::for_user($user, array_map(static fn (array $p): int => $p['internalId'], $projects));
        if (is_wp_error($work)) { return $work; }
        try{$publications=\OjCodeLab\Addon\Runtime_Bridge::publications(array_column($projects,'id'),$user);}catch(\Throwable){return new WP_Error('oj_code_lab_publication_unavailable','공개 결과 연결을 확인하세요.',['status'=>503]);}
        $now = time();
        $items = array();
        foreach ($projects as $project) {
            $mine = $work[$project['internalId']] ?? null;
            $publication=$publications[$project['id']]??null;
            $managed=($publication['publicationManaged']??false)===true;
            $publicScore=$publication['publication']['score']['total']??null;
            $items[] = array(
                'id' => $project['id'],
                'title' => $project['title'],
                'participationRequired'=>\OjCodeLab\Addon\Participation::required($project),
                'participationScope'=>\OjCodeLab\Addon\Participation::scope($project),
                'summary' => $project['summary'],
                'context' => $project['context'],
                'difficulty' => $project['brief']['difficulty'] ?? 'beginner',
                'estimatedMinutes' => $project['brief']['estimatedMinutes'] ?? 0,
                'dueAt' => $project['settings']['dueAt'] ?? null,
                'pastDue' => Project_Schema::past_due($project['settings'], $now),
                'maxSubmissions' => $project['settings']['maxSubmissions'],
                'state' => $managed && ($mine['state']??'')==='released' ? 'submitted' : (null === $mine ? 'not_started' : $mine['state']),
                'submissionCount' => $mine['submissionCount'] ?? 0,
                'score' => $managed ? $publicScore : ('released' === ($mine['state'] ?? '') ? $mine['score'] : null),
                'maxScore' => Project_Schema::max_score($project['rubric']),
                'savedAt' => $mine['savedAt'] ?? null,
                'commonPublication' => $managed ? $publication : null,
            );
        }
        return rest_ensure_response(array('items' => $items));
    }

    /** Student transport is publication-only, including PDF reauthorization after revocation. */
    public static function workflow(WP_REST_Request $request): WP_REST_Response|WP_Error {
        if(!\OjCodeLab\Addon\Runtime_Bridge::publication_available())return new WP_Error('oj_code_lab_publication_unavailable','공개 결과 연결을 지원하는 플랫폼이 필요합니다.',['status'=>503]);
        $actor=get_current_user_id();$project=self::load($request,$actor);if(is_wp_error($project))return $project;
        $gateway=\OjCodeLab\Addon\Runtime_Bridge::workflow_commands();
        if($gateway===null)return new WP_Error('oj_code_lab_workflow_unavailable','공개 보고서 연결을 확인하세요.',['status'=>503]);
        $context=['source'=>'oj-code-lab','evaluation'=>$project['id'],'assignment'=>$project['id'],'student'=>$actor];
        try{
            $command=$request->get_param('command');
            if($command===null)return rest_ensure_response($gateway->publishedResult($actor,$context)+['context'=>$context,'clientAssets'=>$gateway->assets()]);
            if(!is_array($command)||!in_array($command['action']??null,['read','report.read'],true))throw new \DomainException('학생은 본인 공개 결과만 읽을 수 있습니다.',403);
            foreach($context as $key=>$value)if(($command['context'][$key]??null)!==$value)throw new \DomainException('본인 공개 결과의 문맥을 확인하세요.',403);
            if($command['action']==='read')return rest_ensure_response($gateway->publishedResult($actor,$context)+['context'=>$context,'clientAssets'=>$gateway->assets()]);
            if(($command['version']??null)!=='published')throw new \DomainException('공개된 본인 보고서만 내려받을 수 있습니다.',403);
            return rest_ensure_response($gateway->reportSnapshot($actor,$context+array_intersect_key($command['context'],['reportRevision'=>true]),'published'));
        }catch(\DomainException $error){return new WP_Error('oj_code_lab_publication_rejected',$error->getMessage(),['status'=>in_array($error->getCode(),[403,404,409],true)?$error->getCode():400]);}
        catch(\Throwable){return new WP_Error('oj_code_lab_publication_unavailable','공개 결과를 확인하지 못했습니다. 현재 화면을 보존하고 다시 시도하세요.',['status'=>503]);}
    }

    public static function start(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $actor=get_current_user_id();$p=self::load($request,$actor);if(is_wp_error($p))return $p;
        if(Project_Schema::past_due($p['settings'],time()))return new WP_Error('oj_code_lab_project_closed','마감된 평가입니다.',['status'=>409]);
        if(!\OjCodeLab\Addon\Participation::required($p))return rest_ensure_response(['managed'=>false]);
        $lock='submit-'.$p['internalId'].'-'.$actor;
        if(!Database_Lock::acquire($lock))return new WP_Error('oj_code_lab_busy','다른 창에서 평가를 시작하고 있습니다.',['status'=>409]);
        try{
            $work=Work_Repository::find($p['internalId'],$actor);if(is_wp_error($work))return $work;
            if(($work['participation']['state']??'')==='active')return rest_ensure_response(\OjCodeLab\Addon\Participation::requireStarted($p,$actor));
            $prepared=\OjCodeLab\Addon\Participation::prepare($p,$actor,(string)$p['id'].':'.(string)($work['submissionCount']??0),is_array($request->get_param('participation'))?$request->get_param('participation'):[]);
            if(empty($prepared['managed']))throw new \DomainException('새 평가의 정책 고정 상태를 확인하세요.',503);
            $generation=(string)$prepared['reservationId'];
            $work=Work_Repository::start_participation($p,$actor,$generation);if(is_wp_error($work))return $work;
            return rest_ensure_response(\OjCodeLab\Addon\Participation::bind($p,$actor,$work['participation']['generation'],$prepared));
        }catch(\Throwable $e){return \OjCodeLab\Addon\Participation::error($e);}finally{Database_Lock::release($lock);}
    }

    public static function show(WP_REST_Request $request): WP_REST_Response|WP_Error {
        if(!\OjCodeLab\Addon\Runtime_Bridge::publication_available())return new WP_Error('oj_code_lab_publication_unavailable','공개 결과 연결을 지원하는 플랫폼이 필요합니다.',['status'=>503]);
        $user = get_current_user_id();
        $project = self::load($request, $user);
        if (is_wp_error($project)) { return $project; }
        $work = Work_Repository::find($project['internalId'], $user);
        if (is_wp_error($work)) { return $work; }
        $submissions = Submission_Repository::for_learner($project['internalId'], $user, false);
        if (is_wp_error($submissions)) { return $submissions; }
        try{$publication = \OjCodeLab\Addon\Runtime_Bridge::publication($project['id'], $user);}catch(\Throwable){return new WP_Error('oj_code_lab_publication_unavailable','공개 결과 연결을 확인하세요.',['status'=>503]);}
        if (($publication['publicationManaged'] ?? false) === true) {
            foreach ($submissions as &$submission) { unset($submission['publicResult']); }
            unset($submission);
        }
        $now = time();
        $settings = $project['settings'];
        return rest_ensure_response(array(
            'project' => array(
                'id' => $project['id'],
                'title' => $project['title'],
                'summary' => $project['summary'],
                'context' => $project['context'],
                'brief' => $project['brief'],
                'rubric' => $project['rubric'],
                'maxScore' => Project_Schema::max_score($project['rubric']),
                'settings' => array(
                    'dueAt' => $settings['dueAt'],
                    'maxSubmissions' => $settings['maxSubmissions'],
                    'solutionRelease' => $settings['solutionRelease'],
                    'reflection' => $settings['reflection'],
                ),
                'pastDue' => Project_Schema::past_due($settings, $now),
                'solution' => Project_Schema::solution_visible($settings, $now) ? $project['solution'] : null,
            ),
            'participationStarted'=>($work['participation']['state']??'')==='active',
            'participationRequired'=>\OjCodeLab\Addon\Participation::required($project),
            'participationScope'=>\OjCodeLab\Addon\Participation::scope($project),
            'formatVersion' => Project_Cells::FORMAT_VERSION,
            'cells' => null === $work ? Project_Cells::from_starter($project['starter']) : $work['cells'],
            'revision' => null === $work ? 0 : $work['revision'],
            'updatedAt' => $work['savedAt'] ?? null,
            'checklist' => $work['checklist'] ?? array(),
            'state' => $work['state'] ?? 'not_started',
            'submissions' => array_map(array(__CLASS__, 'present_submission'), $submissions),
        ) + (($publication['publicationManaged'] ?? false) ? ['commonPublication'=>$publication] : []));
    }

    public static function save(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        if (Project_Cells::FORMAT_VERSION !== $request->get_param('formatVersion')) {
            return new WP_Error('oj_code_lab_notebook_format_changed', '프로젝트 편집기가 업데이트되었습니다. 현재 내용을 다운로드한 뒤 새로고침해 주세요.', array('status' => 409));
        }
        $revision = $request->get_param('revision');
        if (! is_int($revision) || $revision < 0 || $revision > 9007199254740990) {
            return new WP_Error('oj_code_lab_revision_required', '최신 내용을 불러온 후 저장해 주세요.', array('status' => 428));
        }
        $project = self::load($request, $user);
        if (is_wp_error($project)) { return $project; }
        try{\OjCodeLab\Addon\Participation::requireStarted($project,$user);}catch(\Throwable $e){return \OjCodeLab\Addon\Participation::error($e);}
        $cells = Project_Cells::sanitize_work($request->get_param('cells'), $project['starter']);
        if (is_wp_error($cells)) { return $cells; }
        $checklist = Project_Schema::checklist_state($request->get_param('checklist'), $project['brief']);
        $saved = Work_Repository::save($project['internalId'], $user, $cells, $checklist, $revision);
        if (is_wp_error($saved)) { return $saved; }
        return rest_ensure_response(array('revision' => $saved['revision'], 'updatedAt' => $saved['updatedAt'], 'formatVersion' => Project_Cells::FORMAT_VERSION));
    }

    /**
     * Submits the notebook exactly as last saved on the server: the client
     * sends the revision it saved, so unsaved edits never slip into a snapshot.
     */
    public static function submit(WP_REST_Request $request): WP_REST_Response|WP_Error {
        $user = get_current_user_id();
        $project = self::load($request, $user);
        if (is_wp_error($project)) { return $project; }
        try{\OjCodeLab\Addon\Participation::requireStarted($project,$user);}catch(\Throwable $e){return \OjCodeLab\Addon\Participation::error($e);}
        $settings = $project['settings'];
        if (Project_Schema::past_due($settings, time())) {
            return new WP_Error('oj_code_lab_project_closed', '마감 시각이 지나 제출할 수 없습니다. 선생님께 문의해 주세요.', array('status' => 409));
        }
        $reflection = Project_Schema::reflection_answers($request->get_param('reflection'), $settings);
        if (is_wp_error($reflection)) { return $reflection; }
        $revision = $request->get_param('revision');
        if (! is_int($revision) || $revision < 1) {
            return new WP_Error('oj_code_lab_project_unsaved', '먼저 노트북을 저장한 뒤 제출해 주세요.', array('status' => 409));
        }
        $lock = 'submit-' . $project['internalId'] . '-' . $user;
        if (! Database_Lock::acquire($lock)) {
            return new WP_Error('oj_code_lab_busy', '제출을 처리하는 중입니다. 잠시 뒤 다시 시도해 주세요.', array('status' => 429));
        }
        try {
            $work = Work_Repository::find($project['internalId'], $user);
            if (is_wp_error($work)) { return $work; }
            if (null === $work || $work['revision'] !== $revision) {
                return new WP_Error('oj_code_lab_project_unsaved', '저장하지 않은 변경 내용이 있습니다. 저장한 뒤 다시 제출해 주세요.', array('status' => 409));
            }
            if ($work['submissionCount'] >= (int) $settings['maxSubmissions']) {
                return new WP_Error('oj_code_lab_project_limit', '최대 제출 횟수(' . (int) $settings['maxSubmissions'] . '회)를 모두 사용했습니다.', array('status' => 409));
            }
            $hash = Project_Cells::content_hash($work['cells']);
            $latest = Submission_Repository::latest($project['internalId'], $user);
            if (is_wp_error($latest)) { return $latest; }
            if (null !== $latest && hash_equals($latest['contentHash'], $hash)) {
                return new WP_Error('oj_code_lab_project_unchanged', '직전 제출과 코드가 같습니다. 고친 뒤 다시 제출해 주세요.', array('status' => 409));
            }
            $checklist = Project_Schema::checklist_state($request->get_param('checklist') ?? $work['checklist'], $project['brief']);
            $now = current_time('mysql');
            global $wpdb;
            $wpdb->query('START TRANSACTION');
            if (! Work_Repository::mark_submitted($project['internalId'], $user, $revision, $work['submissionCount'], $now)) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('oj_code_lab_project_unsaved', '노트북이 방금 바뀌었습니다. 저장한 뒤 다시 제출해 주세요.', array('status' => 409));
            }
            $id = Submission_Repository::insert($project['internalId'], $user, $work['submissionCount'] + 1, $work['cells'], $hash, $checklist, $reflection, $now,$work['participation']['generation']??null);
            if (false === $id) {
                $wpdb->query('ROLLBACK');
                return new WP_Error('oj_code_lab_submission_failed', '제출하지 못했습니다. 노트북은 그대로 있습니다. 다시 시도해 주세요.', array('status' => 500));
            }
            $wpdb->query('COMMIT');
            try{\OjCodeLab\Addon\Participation::finish($project,$user);}catch(\Throwable $e){return \OjCodeLab\Addon\Participation::error($e);}
            $saved = Submission_Repository::find($id);
            if (is_wp_error($saved) || null === $saved) {
                return new WP_Error('oj_code_lab_submission_failed', '제출은 저장되었지만 결과를 확인하지 못했습니다. 새로고침해 주세요.', array('status' => 500));
            }
            return rest_ensure_response(array('submission' => self::present_submission($saved), 'submissionCount' => $work['submissionCount'] + 1));
        } finally {
            Database_Lock::release($lock);
        }
    }

    /**
     * Learners see their reflection, and the grade only once released.
     *
     * @param array<string, mixed> $submission
     * @return array<string, mixed>
     */
    public static function present_submission(array $submission): array {
        $public = $submission['publicResult'] ?? null;
        return array(
            'id' => $submission['id'],
            'attemptNo' => $submission['attemptNo'],
            'submittedAt' => $submission['submittedAt'],
            'reflection' => $submission['reflection'],
            'checklist' => $submission['checklist'],
            'status' => $public ? 'released' : 'submitted',
            'grade' => $public['grade'] ?? null,
            'score' => $public['score'] ?? null,
            'feedback' => $public['feedback'] ?? '',
            // D-016: present (possibly empty) only when the feedback bundle was approved before release.
            'feedbackApproved' => (bool) ($public['feedbackApproved'] ?? false),
            'strengths' => $public['strengths'] ?? '',
            'next' => $public['next'] ?? '',
            'overall' => $public['overall'] ?? '',
            // D-017: only when approved and the teacher chose to include it in this release.
            'specialNote' => $public['specialNote'] ?? '',
            'releasedAt' => $public['releasedAt'] ?? null,
        );
    }

    /** @return array<string, mixed>|WP_Error A published assignment of the learner's own class or group. */
    private static function load(WP_REST_Request $request, int $user): array|WP_Error {
        $project = Project_Repository::find((string) $request->get_param('id'));
        if (is_wp_error($project)) { return $project; }
        if (null === $project || 'assignment' !== $project['kind'] || 'published' !== $project['status']) {
            return new WP_Error('oj_code_lab_project_not_found', '프로젝트를 찾을 수 없습니다.', array('status' => 404));
        }
        $allowed = Project_Access::authorize($project, $user, Project_Access::PARTICIPATE, $user);
        return is_wp_error($allowed) ? $allowed : $project;
    }
}
