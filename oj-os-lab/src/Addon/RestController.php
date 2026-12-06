<?php
declare(strict_types=1);
namespace OjOsLab\Addon;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;
use OjOsLab\Core\Plugin;
use OjOsLab\Storage\Projects;
use OjOsLab\Storage\ProjectValidator;
final class RestController
{
    public static function registerRoutes(): void
    {
        foreach ([['/projects', 'GET', 'listing'], ['/projects', 'POST', 'save'], ['/projects/(?P<id>\d+)', 'GET', 'read'], ['/projects/(?P<id>\d+)', 'PUT', 'save'], ['/projects/(?P<id>\d+)', 'DELETE', 'delete'], ['/examples', 'GET', 'examples'], ['/examples/(?P<id>\d+)', 'GET', 'example'], ['/examples/(?P<id>\d+)', 'POST', 'publish']] as [$path, $method, $handler]) {
            register_rest_route('oj-os-lab/v1', $path, ['methods' => $method, 'permission_callback' => [self::class, 'authorize'], 'callback' => static fn (\WP_REST_Request $request) => self::dispatch($handler, $request)]);
        }
    }
    public static function authorize(\WP_REST_Request $request): bool|\WP_Error
    {
        if (!is_user_logged_in()) { return new \WP_Error('ojos_login', '로그인 후 이용해 주세요.', ['status' => 401]); }
        if (!wp_verify_nonce($request->get_header('X-WP-Nonce'), 'wp_rest')) { return new \WP_Error('ojos_nonce', '로그인 상태를 확인하려면 페이지를 새로고침하세요.', ['status' => 403]); }
        if (!class_exists(AddonCapabilityKeyV1::class) || Plugin::$runtime?->snapshot()->status() !== 'accepted') { return new \WP_Error('ojos_platform', '플랫폼의 운영체제 실습 애드온 상태를 확인하세요.', ['status' => 503]); }
        if (!current_user_can(AddonCapabilityKeyV1::wordpress(Registration::LEARN)) && !current_user_can(AddonCapabilityKeyV1::wordpress(Registration::TEACH))) { return new \WP_Error('ojos_forbidden', '운영체제 실습 권한이 없습니다.', ['status' => 403]); }
        if (get_option('oj_os_lab_schema', '') !== '2') { return new \WP_Error('ojos_storage', '저장소 준비가 필요합니다. 관리자에서 활성화 상태를 확인하세요.', ['status' => 503]); }
        if (strlen((string) $request->get_body()) > \OjOsLab\Support\Settings::bytes() + 65536) { return new \WP_Error('ojos_size', '요청 크기를 초과했습니다.', ['status' => 413]); }
        return true;
    }
    public static function dispatch(string $handler, \WP_REST_Request $request): mixed
    {
        $auth = self::authorize($request); if ($auth !== true) { return $auth; }
        global $wpdb; $store = new Projects($wpdb); $owner = get_current_user_id(); $id = (int) $request->get_param('id');
        try {
            $guard=ParticipationResources::gateway()?ParticipationResources::guard(['kind'=>'rest','key'=>$request->get_route(),'path'=>$request->get_route(),'method'=>$request->get_method(),'parameters'=>$request->get_url_params(),'query'=>$request->get_query_params(),'body'=>$request->get_json_params()]):['allowed'=>true,'managed'=>false];
            $participationParent=ParticipationResources::parentKey($guard);
            if ($handler === 'examples') {
                $result = ['examples' => $wpdb->get_results('SELECT id,title,updated_at FROM ' . \OjOsLab\Storage\Installer::table() . ' WHERE published=1 ORDER BY updated_at DESC LIMIT 100', ARRAY_A) ?? []];
            }
            elseif ($handler === 'example') {
                $item = $wpdb->get_row($wpdb->prepare('SELECT title,project_json FROM ' . \OjOsLab\Storage\Installer::table() . ' WHERE id=%d AND published=1', $id), ARRAY_A);
                if (!is_array($item)) { throw new \OutOfBoundsException('공개된 예제가 없습니다.'); }
                $project = json_decode($item['project_json'], false, 64, JSON_THROW_ON_ERROR);
                $result = ['project' => ['schema' => 1, 'engine' => ProjectValidator::ENGINE_VERSION, 'title' => $item['title'], 'definition' => $project->definition, 'overrides' => $project->overrides ?? new \stdClass()]];
                if (($project->presentation->labMode ?? '') === 'hardware' && isset($project->hardware->options)) {
                    $result['project']['hardware'] = ['schema' => 1, 'engine' => ProjectValidator::HARDWARE_ENGINE_VERSION, 'options' => $project->hardware->options];
                    $result['project']['presentation'] = ['labMode' => 'hardware', 'hardwareDevice' => 'system'];
                }
                if (($project->presentation->labMode ?? '') === 'hardware' && ($project->presentation->mode ?? '') === 'intro' && isset($project->intro->example)) {
                    $result['project']['intro'] = ['example' => $project->intro->example, 'cursor' => 0];
                    if ($project->intro->example === 'flow' && isset($project->intro->expression)) { $result['project']['intro']['expression'] = $project->intro->expression; }
                    if (isset($project->intro->expression) && property_exists($project->intro, 'variables')) { $result['project']['intro']['variables'] = $project->intro->variables; }
                    if ($project->intro->example === 'flow' && isset($project->intro->values)) { $result['project']['intro']['values'] = $project->intro->values; }
                    if ($project->intro->example === 'flow' && isset($project->intro->operations)) { $result['project']['intro']['operations'] = $project->intro->operations; }
                    if ($project->intro->example === 'flow' && isset($project->intro->grouping)) { $result['project']['intro']['grouping'] = $project->intro->grouping; }
                    if ($project->intro->example === 'flow' && isset($project->introComparison)) {
                        $comparison = $project->introComparison;
                        $result['project']['introComparison'] = isset($comparison->expressions)
                            ? ['expressions' => $comparison->expressions, 'cursor' => 0, 'selected' => $comparison->selected]
                            : ['values' => $comparison->values, 'operations' => $comparison->operations, 'cursor' => 0];
                    }
                    if (isset($result['project']['introComparison']) && isset($project->introComparison->groupings)) { $result['project']['introComparison']['groupings'] = $project->introComparison->groupings; }
                    if (isset($project->introComparison->expressions) && isset($result['project']['introComparison']) && property_exists($project->introComparison, 'variables')) { $result['project']['introComparison']['variables'] = $project->introComparison->variables; }
                    $result['project']['presentation'] = ['labMode' => 'hardware', 'hardwareDevice' => 'system', 'mode' => 'intro'];
                }
            }
            elseif ($handler === 'publish') {
                if (!current_user_can(AddonCapabilityKeyV1::wordpress(Registration::TEACH))) { return new \WP_Error('ojos_teacher', '예제 공개에는 교사 권한이 필요합니다.', ['status' => 403]); }
                $row = $store->read($owner, $id); $input = $request->get_json_params();
                if (!is_array($input) || !is_bool($input['published'] ?? null) || ($input['revision'] ?? null) !== (int) $row['revision']) { throw new \InvalidArgumentException('공개할 프로젝트 버전과 상태를 확인하세요.'); }
                $changed = $wpdb->query($wpdb->prepare('UPDATE ' . \OjOsLab\Storage\Installer::table() . ' SET published=%d,revision=revision+1,updated_at=%s WHERE id=%d AND user_id=%d AND revision=%d', $input['published'] ? 1 : 0, gmdate('Y-m-d H:i:s'), $id, $owner, $input['revision']));
                if ($changed !== 1) { throw new \RuntimeException('프로젝트가 바뀌었습니다. 새로 불러오세요.', 409); }
                Plugin::audit('publish', $id); $result = ['published' => $input['published'], 'revision' => (int) $row['revision'] + 1];
            }
            elseif ($handler === 'listing') { $result = ['projects' => $store->list($owner,$participationParent)]; }
            elseif ($handler === 'read') { $result = Projects::response($store->read($owner, $id)); }
            elseif ($handler === 'save') {
                $input = $request->get_json_params(); if (!is_array($input)) { throw new \InvalidArgumentException('JSON 형식이 필요합니다.'); }
                $native = json_decode($request->get_body(), false, 64, JSON_THROW_ON_ERROR); $nativeProject = ($native instanceof \stdClass && ($native->project ?? null) instanceof \stdClass) ? $native->project : null;
                foreach (['intro', 'introComparison'] as $section) {
                    $nativeIntro = $nativeProject?->{$section} ?? null;
                    if ($nativeIntro instanceof \stdClass && property_exists($nativeIntro, 'variables') && !($nativeIntro->variables instanceof \stdClass)) { throw new \InvalidArgumentException('변수는 JSON 객체로 입력해야 합니다.'); }
                    if ($nativeIntro instanceof \stdClass && ($nativeIntro->variables ?? null) instanceof \stdClass) {
                        foreach (get_object_vars($nativeIntro->variables) as $binding) {
                            if (is_object($binding)) { throw new \InvalidArgumentException('리스트는 JSON 객체가 아닌 숫자 배열로 입력해야 합니다.'); }
                            if (is_array($binding)) { foreach ($binding as $item) { if (is_array($item) || is_object($item)) { throw new \InvalidArgumentException('리스트에는 숫자만 넣을 수 있습니다.'); } } }
                        }
                    }
                    if ($nativeIntro instanceof \stdClass && property_exists($nativeIntro, 'values') && !is_array($nativeIntro->values)) { throw new \InvalidArgumentException('전체 흐름의 입력값은 세 정수의 배열이어야 합니다.'); }
                    if ($nativeIntro instanceof \stdClass && property_exists($nativeIntro, 'operations') && !is_array($nativeIntro->operations)) { throw new \InvalidArgumentException('전체 흐름의 연산은 두 연산의 배열이어야 합니다.'); }
                    if ($section === 'introComparison' && $nativeIntro instanceof \stdClass && property_exists($nativeIntro, 'groupings') && !is_array($nativeIntro->groupings)) { throw new \InvalidArgumentException('비교할 두 괄호는 배열이어야 합니다.'); }
                    if ($section === 'introComparison' && $nativeIntro instanceof \stdClass && property_exists($nativeIntro, 'expressions') && !is_array($nativeIntro->expressions)) { throw new \InvalidArgumentException('비교할 두 수식은 배열이어야 합니다.'); }
                }
                $result = $store->save($owner, $id, $input, $nativeProject,$participationParent); Plugin::audit('save', $result['id']);
            }
            elseif ($handler === 'delete') { $input = $request->get_json_params(); if (!is_array($input) || !is_int($input['revision'] ?? null)) { throw new \InvalidArgumentException('삭제할 버전을 확인하세요.'); } $store->delete($owner, $id, $input['revision']); Plugin::audit('delete', $id); $result = ['deleted' => true]; }
            else { throw new \InvalidArgumentException('지원하지 않는 요청입니다.'); }
            $response = rest_ensure_response($result); $response->header('Cache-Control', 'private, no-store'); return $response;
        } catch (\InvalidArgumentException $error) { return new \WP_Error('ojos_input', $error->getMessage(), ['status' => 400]); }
        catch (\DomainException $error) {return new \WP_Error('participation_rejected',$error->getMessage(),['status'=>in_array($error->getCode(),[400,403,409,423,503],true)?$error->getCode():503]);}
        catch (\OutOfBoundsException $error) { return new \WP_Error('ojos_missing', $error->getMessage(), ['status' => 404]); }
        catch (\RuntimeException $error) { $status = in_array($error->getCode(), [409, 429], true) ? $error->getCode() : 503; return new \WP_Error('ojos_save', $status === 503 ? '저장소에 연결하지 못했습니다. 로컬 초안 또는 파일 내보내기를 이용하세요.' : $error->getMessage(), ['status' => $status]); }
        catch (\Throwable) { return new \WP_Error('ojos_unavailable', '요청을 처리하지 못했습니다. 로컬 초안을 보관하고 다시 시도하세요.', ['status' => 503]); }
    }
}
