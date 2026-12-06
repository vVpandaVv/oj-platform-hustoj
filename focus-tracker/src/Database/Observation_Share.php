<?php
declare(strict_types=1);

namespace FocusTracker\Database;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentProblemsV1;
use FocusTracker\Addon\Context_Resolver;
use FocusTracker\Rest\Controllers\Activities_Controller;
use FocusTracker\Support\Capabilities;
use FocusTracker\Support\School_Defaults;
use FocusTracker\Tracking\Page_Context;
use DomainException;

final class Observation_Share {
    private const POLICY_FIELDS = ['activity_window_seconds','checks_enabled','check_cooldown_seconds','check_daily_limit'];

    public static function providers(array $providers): array {
        $providers['focus-tracker'] = ['can_import'=>[self::class,'allowed'],'export'=>[self::class,'download'],'import'=>[self::class,'restore']];
        return $providers;
    }

    public static function allowed(int $actor): bool {
        return $actor > 0 && get_current_user_id() === $actor && Capabilities::can_manage();
    }

    public static function download(int $actor, string $ref): array {
        if (!self::allowed($actor)) throw new DomainException('관찰 설계 관리 권한이 필요합니다.');
        if (preg_match('/^activity:([1-9][0-9]*)$/D', $ref, $m)) {
            $row = Activity_Repository::find((int)$m[1]);
            if (!$row || $row['owner_user_id'] !== $actor || $row['status'] === Activity_Repository::STATUS_DELETED ||
                Context_Resolver::authorize($actor, $row['context_type'], $row['context_id'], Context_Resolver::OPERATION_MANAGE) === null)
                throw new DomainException('이 관찰 활동을 공유할 수 없습니다.');
            $scope = array_intersect_key($row, array_flip(['name','problem_ids','weight_focus','weight_selfreg','weight_activity']));
            $scope['target_pages'] = array_column($row['target_pages'], 'path');
            $policy = School_Defaults::for_activity($row);
        } else {
            $scope = Observation_Design::read($actor, $ref)['scope'] ?? null;
            if (!$scope) throw new DomainException('관찰 설계를 찾을 수 없습니다.');
            $policy = $scope['policy'] ?? School_Defaults::for_teacher($actor);
        }
        $scope['policy'] = array_intersect_key($policy, array_flip(self::POLICY_FIELDS));
        $files = [];
        $ids = self::problem_ids($scope);
        $problems = AddonAssessmentProblemsV1::export($actor,$ids,$files);
        Observation_Targets::requireQuizzes($scope['target_pages'],$problems);
        $targets = Observation_Targets::export($actor,$scope['target_pages'],$files);
        return ['title'=>$scope['name'],'definition'=>['title'=>$scope['name'],'scope'=>$scope,'problems'=>$problems,'targets'=>$targets],'files'=>$files];
    }

    public static function restore(int $actor, array $definition, array $files): array {
        if (!self::allowed($actor)) throw new DomainException('관찰 설계 관리 권한이 필요합니다.');
        $input = $definition['scope'] ?? null;
        if (!is_array($input) || !is_array($definition['problems'] ?? null)) throw new DomainException('관찰 설계와 문제 목록을 확인해 주세요.');
        foreach (['problem_ids','target_pages','weight_focus','weight_selfreg','weight_activity'] as $key)
            if (!array_key_exists($key, $input)) throw new DomainException('관찰 범위 또는 가중치가 빠졌습니다.');
        $scope = Activities_Controller::design_scope($input);
        if ($scope instanceof \WP_Error) throw new DomainException($scope->get_error_message());
        $policy = $input['policy'] ?? [];
        if (!is_array($policy) || array_diff(self::POLICY_FIELDS, array_keys($policy)) ||
            array_diff(array_keys($policy), self::POLICY_FIELDS) || !is_bool($policy['checks_enabled']) ||
            !is_int($policy['activity_window_seconds']) || !is_int($policy['check_cooldown_seconds']) || !is_int($policy['check_daily_limit']))
            throw new DomainException('관찰 및 자동 확인 규칙이 올바르지 않습니다.');
        $valid = School_Defaults::sanitize($policy, School_Defaults::for_teacher($actor));
        foreach (self::POLICY_FIELDS as $key) if ($valid[$key] !== $policy[$key]) throw new DomainException('관찰 규칙의 범위를 확인해 주세요.');
        $scope['policy'] = $policy;
        Observation_Targets::requireQuizzes($scope['target_pages'],$definition['problems']);
        $targets = Observation_Targets::restore($actor,$scope['target_pages'],$definition['targets'] ?? [],$files);
        $map = AddonAssessmentProblemsV1::restore($actor, self::problem_ids($scope), $definition['problems'], $files);
        if ($files) throw new DomainException('관찰 설계에 연결되지 않은 파일이 있습니다.');
        if ($scope['problem_ids'] !== null) $scope['problem_ids'] = array_map(static fn($id) => $map[$id], $scope['problem_ids']);
        foreach ($scope['target_pages'] as &$path) {
            if (isset($targets[$path])) { $path=$targets[$path]; continue; }
            if (($quiz=Observation_Targets::quiz($path))!==null) {
                $path=preg_replace('~^/quizzes/[0-9]+~','/quizzes/'.$map[$quiz],$path,1);
                continue;
            }
            $id = Page_Context::classify($path)['problemId'];
            if ($id !== null) $path = preg_replace_callback('~^(/(?:problems|submit)/)[0-9]+~', static fn($m) => $m[1].$map[$id], $path, 1);
        }
        unset($path);
        $ref = bin2hex(random_bytes(12));
        if (!Observation_Design::save($actor, '', $scope, $ref)) throw new DomainException('새 관찰 설계를 저장하지 못했습니다.');
        return ['ref'=>$ref,'url'=>add_query_arg('design', $ref, home_url('/oj-console/addons/focus-tracker'))];
    }

    private static function problem_ids(array $scope): array {
        $ids = $scope['problem_ids'] ?? [];
        Observation_Targets::embedded($scope['target_pages']);
        foreach ($scope['target_pages'] as $path) {
            $page = Page_Context::classify($path);
            if ($page === null) throw new DomainException('대상 페이지를 확인해 주세요.');
            if ($page['problemId'] !== null) $ids[] = $page['problemId'];
            elseif (($quiz=Observation_Targets::quiz($path))!==null) $ids[]=$quiz;
        }
        return array_values(array_unique($ids));
    }
}
