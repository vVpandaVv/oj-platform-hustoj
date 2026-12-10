<?php

declare(strict_types=1);

namespace OjPrimm\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use DomainException;
use InvalidArgumentException;
use OjPrimm\Core\Plugin;
use Throwable;
use WP_Error;
use WP_REST_Request;

final class RestController
{
    public static function assignDesign(WP_REST_Request $request): mixed
    {
        return self::call(fn()=>Plugin::assessmentShare()->assign((int)get_current_user_id(),(int)$request->get_param('id'),(string)$request->get_param('group')));
    }
    public static function registerRoutes(): void
    {
        WorkflowController::registerRoutes();
        $routes = [
            ['/teacher/designs/(?P<id>\d+)/assign', 'POST', 'assignDesign', 'teacher'],
            ['/teacher/contexts', 'GET', 'teacherContexts', 'teacher'],
            ['/teacher/groups', 'GET', 'teacherGroups', 'teacher'],
            ['/learner/contexts', 'GET', 'learnerContexts', 'student'],
            ['/problems', 'GET', 'problems', 'teacher'],
            ['/teacher/activities', 'GET', 'teacherActivities', 'teacher'],
            ['/teacher/activities', 'POST', 'saveActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/overview', 'GET', 'overview', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/originals/(?P<student>\d+)', 'GET', 'original', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/manage', 'GET', 'manageActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/design-review', 'POST', 'designReview', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/edit', 'POST', 'editActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/publish', 'POST', 'publishActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/withdraw', 'POST', 'withdrawActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/restore', 'POST', 'restoreActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/clone', 'POST', 'cloneActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/validate', 'POST', 'validateActivity', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/regenerate', 'POST', 'regenerateActivity', 'teacher'],
            ['/teacher/report', 'GET', 'report', 'teacher'],
            ['/teacher/report.csv', 'GET', 'exportReport', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/reports/(?P<student>\d+)', 'GET', 'readObservation', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/reports/(?P<student>\d+)', 'POST', 'saveObservation', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/report-states', 'GET', 'reportStates', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/report-sheets', 'GET', 'reportSheets', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/reports/bulk', 'POST', 'bulkReports', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/report-settings', 'GET', 'reportSettings', 'teacher'],
            ['/teacher/activities/(?P<id>\d+)/report-settings', 'POST', 'reportSettings', 'teacher'],
            ['/teacher/settings', 'GET', 'readSettings', 'teacher'],
            ['/teacher/settings', 'POST', 'saveSettings', 'teacher'],
            ['/teacher/generation-status', 'GET', 'generationStatus', 'teacher'],
            ['/teacher/generations', 'POST', 'startGeneration', 'teacher'],
            ['/teacher/generations/(?P<id>\d+)', 'GET', 'generation', 'teacher'],
            ['/teacher/generations/(?P<id>\d+)/retry', 'POST', 'retryGeneration', 'teacher'],
            ['/teacher/generations/(?P<id>\d+)/process', 'POST', 'processGeneration', 'teacher'],
            ['/teacher/generations/(?P<id>\d+)/cancel', 'POST', 'cancelGeneration', 'teacher'],
            ['/teacher/generations/(?P<id>\d+)/resume', 'POST', 'resumeGeneration', 'teacher'],
            ['/teacher/generations/(?P<id>\d+)/stop', 'POST', 'stopGeneration', 'admin'],
            ['/teacher/generations-summary', 'GET', 'generationSummary', 'teacher'],
            ['/activities', 'GET', 'activities', 'student'],
            ['/activities/(?P<id>\d+)', 'GET', 'activity', 'reader'],
            ['/activities/(?P<id>\d+)/start', 'POST', 'startParticipation', 'student'],
            ['/activities/(?P<id>\d+)/progress', 'POST', 'progress', 'student'],
            ['/activities/(?P<id>\d+)/submission-watch', 'POST', 'submissionWatch', 'student'],
            ['/activities/(?P<id>\d+)/submission-launch', 'POST', 'submissionLaunch', 'student'],
            ['/activities/(?P<id>\d+)/submission-check', 'POST', 'submissionCheck', 'student'],
            ['/activities/(?P<id>\d+)/support', 'GET', 'support', 'reader'],
            ['/activities/(?P<id>\d+)/support/assemble', 'POST', 'assemble', 'student'],
            ['/activities/(?P<id>\d+)/practice', 'POST', 'practice', 'student'],
        ];
        foreach ($routes as [$path, $method, $callback, $role]) {
            register_rest_route('oj-primm/v1', $path, [
                'methods' => $method, 'callback' => [self::class, $callback],
                'permission_callback' => static fn (WP_REST_Request $request): bool|WP_Error => self::authorize($request, $role),
            ]);
        }
        if(function_exists('add_filter')){add_filter('rest_pre_serve_request',[self::class,'serveCsv'],10,4);}
    }
    public static function serveCsv(bool $served,mixed $result,mixed $request,mixed $server): bool
    {
        if(!$served&&$request->get_route()==='/oj-primm/v1/teacher/report.csv'&&$result instanceof \WP_REST_Response
            &&str_starts_with((string)($result->get_headers()['Content-Type']??''),'text/csv')){echo (string)$result->get_data();return true;}return $served;
    }

    public static function authorize(WP_REST_Request $request, string $role): bool|WP_Error
    {
        if (!is_user_logged_in() || !class_exists(AddonCapabilityKeyV1::class)) {
            return new WP_Error('oj_primm_login_required', '로그인 후 다시 시도해 주세요.', ['status' => 401]);
        }
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')) {
            return new WP_Error('oj_primm_nonce_expired', '로그인 상태를 확인하려면 페이지를 새로고침해 주세요.', ['status' => 403]);
        }
        $teach = current_user_can(AddonCapabilityKeyV1::wordpress(Registration::TEACH));
        $learn = current_user_can(AddonCapabilityKeyV1::wordpress(Registration::LEARN));
        if (($role === 'teacher' && $teach) || ($role === 'student' && $learn)
            || ($role === 'admin' && \OjPrimm\Support\Settings::canOperate())
            || ($role === 'reader' && ($teach || $learn))) {
            return true;
        }
        return new WP_Error('oj_primm_forbidden', '이 PRIMM 활동을 이용할 권한이 없습니다.', ['status' => 403]);
    }

    public static function teacherContexts(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->teachingContexts()); }
    public static function teacherGroups(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->creationGroups()); }
    public static function learnerContexts(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->learningContexts()); }
    public static function problems(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->searchProblems((string) $request->get_param('search'))); }
    public static function teacherActivities(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->teacherActivities((string) $request->get_param('context_type'), (string) $request->get_param('context_id'),(string)($request->get_param('cursor')??''),(int)($request->get_param('limit')??25),$request->get_param('view')==='catalog')); }
    public static function saveActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->saveActivity(self::input($request))); }
    public static function generationStatus(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->availability()); }
    public static function startGeneration(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->start(self::input($request))); }
    public static function generation(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->job((int) $request->get_param('id'))); }
    public static function retryGeneration(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->retry((int) $request->get_param('id'))); }
    public static function processGeneration(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->processForTeacher((int) $request->get_param('id'))); }
    public static function cancelGeneration(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->cancel((int) $request->get_param('id'))); }
    public static function resumeGeneration(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->resume((int) $request->get_param('id'))); }
    public static function stopGeneration(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->stop((int) $request->get_param('id'))); }
    public static function generationSummary(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->overview(\OjPrimm\Support\Settings::canOperate())); }
    public static function manageActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::management()->manage((int) $request->get_param('id'))); }
    public static function designReview(WP_REST_Request $request): mixed {
        $id=(int)$request->get_url_params()['id'];
        return self::call(static function() use ($id,$request){
            global $wpdb; $m=Plugin::management();$m->authorizeReportSettings($id);
            if(!(new \OjPrimm\Storage\ReportJournal($wpdb))->settings($id)['design_review']){throw new \DomainException('세부 설정에서 활동 설계 AI 검토가 꺼져 있습니다.');}
            return \OjPrimm\Application\DesignReview::run(Plugin::runtime()?->aiTasks(),get_current_user_id(),(string)$id,
                self::input($request),fn()=>$m->reviewMaterial($id));
        });
    }
    public static function editActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::management()->edit((int) $request->get_param('id'),self::input($request))); }
    public static function publishActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::management()->publish((int) $request->get_param('id'),self::input($request))); }
    public static function withdrawActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::management()->withdraw((int) $request->get_param('id'),self::input($request))); }
    public static function restoreActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::management()->restore((int) $request->get_param('id'),self::input($request))); }
    public static function cloneActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::management()->cloneActivity((int) $request->get_param('id'),self::input($request))); }
    public static function validateActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->validateActivity((int) $request->get_param('id'),self::input($request))); }
    public static function regenerateActivity(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::generation()->regenerate((int) $request->get_param('id'),self::input($request))); }
    private static function query(WP_REST_Request $request): array
    {
        $input=[];foreach(['context_type','context_id','activity_id','search','cursor','limit','status','view'] as $key){$value=$request->get_param($key);if($value!==null){$input[$key]=$value;}}return $input;
    }
    public static function report(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::management()->report(self::query($request))); }
    public static function overview(WP_REST_Request $request): mixed { return self::call(fn()=>Plugin::management()->overview((int)$request->get_url_params()['id'], self::query($request))); }
    public static function original(WP_REST_Request $request): mixed {
        $path = $request->get_url_params();
        return self::call(fn()=>Plugin::management()->original((int)$path['id'], (int)$path['student'], self::query($request)));
    }
    public static function exportReport(WP_REST_Request $request): mixed
    {
        return self::call(static function() use($request): mixed {
            $response=new \WP_REST_Response(Plugin::management()->exportCsv(self::query($request)),200);
            $response->header('Content-Type','text/csv; charset=UTF-8');
            $response->header('Content-Disposition','attachment; filename="primm-progress.csv"');return $response;
        });
    }
    public static function readObservation(WP_REST_Request $request): mixed
    {
        return self::call(static function() use ($request) {
            global $wpdb;
            $path=$request->get_url_params();
            $journal=new \OjPrimm\Storage\ReportJournal($wpdb);
            $scope=Plugin::management()->reportScope((int)$path['id'], (int)$path['student'], $request->get_param('draft') === '1',$journal->settings((int)$path['id']));
            return $journal->read($scope) + ['draft'=>$scope['draft'] ?? null,'suggested'=>$scope['suggested']??null];
        });
    }
    public static function reportSettings(WP_REST_Request $request): mixed
    {
        return self::call(static function() use ($request) {
            global $wpdb;
            $id=(int)$request->get_url_params()['id']; Plugin::management()->authorizeReportSettings($id);
            $journal=new \OjPrimm\Storage\ReportJournal($wpdb);
            return $request->get_method()==='POST' ? $journal->saveSettings($id,self::input($request)) : $journal->settings($id);
        });
    }
    public static function saveObservation(WP_REST_Request $request): mixed
    {
        return self::call(static function() use ($request) {
            global $wpdb;
            $path=$request->get_url_params();
            $journal=new \OjPrimm\Storage\ReportJournal($wpdb);
            $scope=Plugin::management()->reportScope((int)$path['id'], (int)$path['student'], false,$journal->settings((int)$path['id']));
            return $journal->save($scope,self::input($request));
        });
    }
    /** D-016: an explicit student list (at most 100); an empty list means the whole current roster for read-only views. */
    private static function students(mixed $value, bool $required): array
    {
        if (is_string($value)) { $value = $value === '' ? [] : explode(',', $value); }
        if (!is_array($value) || count($value) > 100 || ($required && $value === [])) { throw new DomainException('처리할 학생을 1명에서 100명 사이로 선택하세요.'); }
        foreach ($value as $id) { if ((!is_int($id) && !is_string($id)) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string) $id)) { throw new DomainException('학생 번호를 확인하세요.'); } }
        return array_map('intval', $value);
    }
    private static function reportBundle(WP_REST_Request $request, array $students): array
    {
        global $wpdb;
        $id = (int) $request->get_url_params()['id'];
        return Plugin::management()->reportScopes($id, $students, (new \OjPrimm\Storage\ReportJournal($wpdb))->settings($id));
    }
    public static function reportStates(WP_REST_Request $request): mixed
    {
        return self::call(static function () use ($request) {
            global $wpdb; $bundle = self::reportBundle($request, []);
            return ['title' => $bundle['title'], 'group' => $bundle['group'], 'items' => (new \OjPrimm\Storage\ReportJournal($wpdb))->summaries($bundle)];
        });
    }
    public static function reportSheets(WP_REST_Request $request): mixed
    {
        return self::call(static function () use ($request) {
            global $wpdb;
            return (new \OjPrimm\Storage\ReportJournal($wpdb))->sheets(self::reportBundle($request, self::students($request->get_param('students') ?? '', true)));
        });
    }
    public static function bulkReports(WP_REST_Request $request): mixed
    {
        return self::call(static function () use ($request) {
            global $wpdb; $input = self::input($request);
            $bundle = self::reportBundle($request, self::students($input['students'] ?? null, true));
            return ['action' => (string) ($input['action'] ?? ''), 'results' => (new \OjPrimm\Storage\ReportJournal($wpdb))->bulk($bundle, (string) ($input['action'] ?? ''),
                array_intersect_key($input, ['include_feedback'=>1, 'include_note'=>1]))];
        });
    }
    public static function readSettings(WP_REST_Request $request): mixed { return self::call(fn()=>Plugin::curriculum()->get((string)$request->get_param('context_type'),(string)$request->get_param('context_id'))); }
    public static function saveSettings(WP_REST_Request $request): mixed { return self::call(fn()=>Plugin::curriculum()->save((string)$request->get_param('context_type'),(string)$request->get_param('context_id'),self::input($request))); }
    public static function startParticipation(WP_REST_Request $request): mixed {return self::call(fn()=>Plugin::service()->startParticipation((int)$request->get_param('id'),is_array($request->get_param('participation'))?$request->get_param('participation'):[]));}
    public static function activities(WP_REST_Request $request): mixed
    {
        return self::call(static function () {
            $items = Plugin::service()->studentActivities();
            return Plugin::releasedCards($items, (int) get_current_user_id());
        });
    }
    public static function activity(WP_REST_Request $request): mixed
    {
        return self::call(static function () use ($request) {
            $view = Plugin::service()->activity((int) $request->get_param('id'), is_string($request->get_param('stage')) ? $request->get_param('stage') : null);
            // D-016: a learner sees only a released result; feedback only when the teacher approved it.
            if (empty($view['read_only'])) {
                global $wpdb;
                $view['teacher_result'] = (new \OjPrimm\Storage\ReportJournal($wpdb))->released((int) $view['activity']['id'], (int) get_current_user_id(),
                    Plugin::repository()->findAttempt((int) $view['activity']['id'], (int) get_current_user_id()));
                $policy=WorkflowPublication::project(WorkflowPublication::one((int)$view['activity']['id'],(int)get_current_user_id()),(int)$view['activity']['id'],(int)get_current_user_id());
                if($policy){$view['workflow_result']=$policy;$view['teacher_result']=null;}
            }
            return $view;
        });
    }
    public static function practice(WP_REST_Request $request): mixed { return self::call(fn()=>Plugin::practice()->run((int)$request->get_param('id'),self::input($request))); }
    public static function progress(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->progress((int) $request->get_param('id'), self::input($request))); }
    public static function submissionWatch(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->submissionWatch((int) $request->get_param('id'), self::input($request))); }
    public static function submissionLaunch(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->submissionLaunch((int) $request->get_param('id'), self::input($request))); }
    public static function submissionCheck(WP_REST_Request $request): mixed { return self::call(fn () => Plugin::service()->submissionCheck((int) $request->get_param('id'), self::input($request))); }

    public static function support(WP_REST_Request $request): mixed
    {
        return self::call(fn () => Plugin::service()->support((int) $request->get_param('id')));
    }

    public static function assemble(WP_REST_Request $request): mixed
    {
        return self::call(fn () => Plugin::service()->assembleSupport((int) $request->get_param('id'), self::input($request)));
    }

    private static function input(WP_REST_Request $request): array
    {
        if (strlen($request->get_body()) > 262144) { throw new InvalidArgumentException('저장할 내용이 너무 큽니다.'); }
        $input = $request->get_json_params();
        if (!is_array($input)) { throw new InvalidArgumentException('저장할 요청을 확인해 주세요.'); }
        return $input;
    }

    private static function call(callable $operation): mixed
    {
        try {
            $response = rest_ensure_response($operation());
            $response->header('Cache-Control', 'private, no-store');
            return $response;
        } catch (DomainException|InvalidArgumentException $error) {
            $message = $error->getMessage();
            $status = in_array($error->getCode(),[400,403,409,423,503],true)?$error->getCode():(preg_match('/권한|접근|소속/', $message) ? 403
                : (preg_match('/버전|최신|변경|다른 창/', $message) ? 409 : 400));
            return new WP_Error('oj_primm_request_rejected', $message, ['status' => $status]);
        } catch (Throwable) {
            return new WP_Error('oj_primm_unavailable', 'PRIMM 활동을 불러오지 못했습니다. 잠시 후 다시 시도해 주세요.', ['status' => 503]);
        }
    }
}
