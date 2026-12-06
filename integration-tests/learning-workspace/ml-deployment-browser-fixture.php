<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1 {
    interface AddonPageHandlerV1 {}
    final class AddonCapabilityKeyV1 {
        public static function wordpress(string $key): string { return $key; }
    }
}
namespace OJML\Playgrounds\Application {
    function get_option(string $key, mixed $fallback=false): mixed {
        return $key===\OJML\Playgrounds\Database\Installer::DB_VERSION_OPTION ? \OJML\Playgrounds\Database\Installer::DB_VERSION : $fallback;
    }
}
namespace {
    use OJML\Playgrounds\Application\SubmissionService;
    use OJML\Playgrounds\Rest\Routes;

    define('ABSPATH', __DIR__);
    class WP_REST_Request extends ArrayObject {
        public function get_param(string $key): mixed { return $this[$key] ?? null; }
        public function get_json_params(): array { return $this['body'] ?? []; }
    }
    class WP_REST_Response {
        public function __construct(public array $data, public int $status) {}
        public function header(string $key, string $value): void {}
    }
    function sanitize_key(string $key): string { return $key; }
    function get_current_user_id(): int { return 7; }
    function current_user_can(string $key): bool { return !empty($GLOBALS['browserTeacher']) && in_array($key,['oj_ml_playgrounds_review','oj_ml_playgrounds_report'],true); }
    function get_userdata(int $id): object { return (object)['display_name'=>'연습 학생 '.$id]; }
    function wp_timezone(): DateTimeZone { return new DateTimeZone('Asia/Seoul'); }
    function home_url(string $path): string {return $path;}
    function do_action(string $action, mixed ...$args): void {
        if ($action==='oj_ml_playgrounds_rest_exception') fwrite(STDERR,(string)$args[0]);
    }

    // Only CLI stdin can drive this per-browser in-memory database.
    if (PHP_SAPI !== 'cli') exit(1);
    ob_start();
    require dirname(__DIR__,2).'/oj-ml-playgrounds/tests/manual-learner-grade-regression.php';
    ob_end_clean();
    $browserTeacher=true;
    $context->members=range(21,49);
    $db->table('oj_ml_deployment_reports',['id'=>0,'version'=>0,'evidence'=>'','observation'=>'','next_lesson'=>'','updated_at'=>'']);
    $source=$repository->createAssignment(array_replace($assignment,[
        'title'=>'두 모델 비교 실습','description'=>'두 모델의 예측 결과를 비교하세요.','context_type'=>'working','context_id'=>'7','learners'=>[],'targets'=>[],
        'policy'=>['allowedAlgorithms'=>['decision_tree','knn']],'rubric'=>$rubric,
    ]));
    $routes=new Routes($service,(new ReflectionClass(SubmissionService::class))->newInstanceWithoutConstructor(),$context,$presenter);
    $draft=$presenter->assignment($source,true);
    $deployed=null;
    $uuid='33111111-1111-4111-8111-111111111111';
    while (($line=fgets(STDIN))!==false) {
        try {
            $cmd=json_decode($line,true,32,JSON_THROW_ON_ERROR);
            $request=new WP_REST_Request($cmd['params']??[]);
            switch ($cmd['op']) {
                case 'draft': $result=$draft; break;
                case 'header':
                    $handler=new \OJML\Playgrounds\Platform\Addon_Page_Handler(
                        (new ReflectionClass(\OJML\Playgrounds\Platform\Addon_Runtime_Bridge::class))->newInstanceWithoutConstructor(),
                        'fixture',$request['results']?'console-results':'console-assignments','ML','fixture');
                    $result=(new ReflectionMethod($handler,'page_header'))->invoke($handler,$request['item']?'assignment':'',true);
                    break;
                case 'list': $result=$routes->teacherAssignments($request)->data['data']; break;
                case 'options': $result=$routes->reportAssignmentOptions($request)->data['data']; break;
                case 'report':
                    if ((int)$request['id']!==$deployed['id']) throw new LogicException('Wrong report');
                    $reports=new \OJML\Playgrounds\Application\DeploymentReport($repository,$service,
                        (new ReflectionClass(\OJML\Playgrounds\Application\ArtifactPreviewService::class))->newInstanceWithoutConstructor());
                    $result=$reports->handle((int)$request['id'],7,['action'=>'load'],'browser-read'); break;
                case 'publish':
                    if ((int)$request['id']!==$draft['id']) throw new LogicException('Wrong working copy');
                    $result=$routes->publishAssignment($request)->data['data'];
                    if (isset($result['assignment'])) $deployed=$result['assignment'];
                    break;
                case 'seed':
                    if (!$deployed) throw new LogicException('No deployment');
                    $id=$deployed['id'];
                    $db->insert('oj_ml_deployment_reports',['id'=>$id,'version'=>1,'evidence'=>'REPORT_DEPLOYMENT_'.$id,'observation'=>'','next_lesson'=>'','updated_at'=>'2026-11-28 00:00:00']);
                    $item=array_replace($attempt,['uuid'=>$uuid,'assignment_id'=>$id,'user_id'=>21,'artifact_id'=>901,'status'=>'accepted']);
                    unset($item['id']);
                    $db->insert('oj_ml_attempts',$item);
                    $db->insert('oj_ml_attempts',array_replace($item,['user_id'=>23,'uuid'=>'pending-attempt-23','artifact_id'=>null,'received_at'=>null,'status'=>'uploading']));
                    $result=true; break;
                case 'private-review':
                    $service->review($uuid,7,array_replace($criterionInput,['expectedVersion'=>0,'feedback'=>'PRIVATE_ML_GRADE_21']),'browser-seed');
                    $result=true; break;
                case 'results':
                    if ((int)$request['id']!==($deployed['id']??0)) throw new LogicException('Wrong deployment');
                    $result=$routes->teacherResults($request)->data['data']; break;
                case 'preview':
                    $record=$service->teacherResult($request['uuid'],7,'evaluate');
                    if ($record['uuid']!==$uuid || (int)$record['assignment_id']!==$deployed['id']) throw new LogicException('Wrong preview');
                    // The file contents are synthetic; use the ordinary read-only DTO projection.
                    $result=['content'=>(new \OJML\Playgrounds\Inspection\MlpxReadOnlyProjector())->project(
                        ['name'=>'ML_SOURCE_21','formatVersion'=>2,'taskType'=>'classification','dataType'=>'tabular'],
                        [],[],[])]; break;
                case 'review':
                case 'release':
                    if ($request['uuid']!==$uuid) throw new LogicException('Wrong submission');
                    $result=$routes->{$cmd['op']}($request)->data['data']; break;
                case 'published': $result=$repository->getAttemptResult($uuid)['released_review']; break;
                default: throw new LogicException('Unexpected operation');
            }
            echo json_encode(['ok'=>$result],JSON_THROW_ON_ERROR)."\n";
        } catch (Throwable $e) { echo json_encode(['error'=>$e->getMessage()],JSON_THROW_ON_ERROR)."\n"; }
    }
}
