<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\{AddonContextAccessRequestV1, AddonLearningContextQueryV1};
use CodingPanda\OjPlatform\Kernel\Composition\CompositionRoot;
use CodingPanda\OjPlatform\Kernel\Environment\PluginEnvironment;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Kernel\Hook\HookRegistrar;
use CodingPanda\OjPlatform\Kernel\Module\ModuleCatalog;
use CodingPanda\OjPlatform\Kernel\Registry\DefinitionRegistry;
use CodingPanda\OjPlatform\Modules\Auth\Contract\{AccessStatus, CurrentAccount};
use CodingPanda\OjPlatform\Modules\Groups\Infrastructure\WordPress\WordPressVisibleGroupLabelsHookHandler;
use CodingPanda\OjPlatform\Modules\Groups\Module;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\SchemaTableDefinition;

// Official unit execution uses a small registration shim. Setting this optional
// path re-runs the identical assertions through actual WordPress WP_Hook.
$wordpress = getenv('OJ_VISIBLE_GROUP_LABELS_WORDPRESS');
if (is_string($wordpress) && $wordpress !== '') {
    require rtrim($wordpress, '/\\') . '/wp-includes/plugin.php';
}
if (! function_exists('add_filter')) {
    function add_filter(string $hook, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
    {
        $GLOBALS['visible_labels_filters'][$hook][] = compact('callback', 'priority', 'acceptedArgs');
        return true;
    }
}
function visibleLabelsApply(mixed $initial, mixed $actor, mixed $candidates): array
{
    if (function_exists('apply_filters')) {
        return apply_filters(WordPressVisibleGroupLabelsHookHandler::FILTER, $initial, $actor, $candidates);
    }
    $value = $initial;
    foreach ($GLOBALS['visible_labels_filters'][WordPressVisibleGroupLabelsHookHandler::FILTER] ?? [] as $filter) {
        $value = ($filter['callback'])(...array_slice([$value, $actor, $candidates], 0, $filter['acceptedArgs']));
    }
    return $value;
}
function visibleLabelsCallbacks(): array
{
    if (class_exists('WP_Hook', false)) {
        return array_map(static fn (array $item): array => ['callback' => $item['function']],
            array_values($GLOBALS['wp_filter'][WordPressVisibleGroupLabelsHookHandler::FILTER]->callbacks[10] ?? []));
    }
    return $GLOBALS['visible_labels_filters'][WordPressVisibleGroupLabelsHookHandler::FILTER] ?? [];
}
require dirname(__DIR__) . '/Fixtures/visible-group-labels.php';
$checks = 0;
$assert = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) { throw new RuntimeException($message); }
};
$f = visibleGroupLabelsFixture();
extract($f);
$before = $pdo->query('SELECT total_changes()')->fetchColumn();
$membershipBefore = $pdo->query('SELECT * FROM group_memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$managerBefore = $pdo->query('SELECT * FROM group_managers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$learningBefore = array_map(static fn ($item) => $item->id(), $gateway->listLearningContexts(new AddonLearningContextQueryV1(5, ['group']))->items());
$managementBefore = d013Ids($groups->managedBy(5));
$authorization = static function () use ($gateway): array {
    $result = [];
    foreach ([101,103,104] as $id) {
        foreach (['view','participate','assign','evaluate','report','manage'] as $operation) {
            $result[$id . ':' . $operation] = $gateway->authorize(new AddonContextAccessRequestV1(5, 'group', 'group:' . $id, $operation))->isAllowed();
        }
    }
    return $result;
};
$permissionsBefore = $authorization();
$reads = $database->reads;
$module = new Module(new DefinitionRegistry('schema.tables', SchemaTableDefinition::class), [], $handler->connect(...));
$module->connect();
$module->connect();
$assert(count(visibleLabelsCallbacks()) === 1, '모듈 connect는 필터를 정확히 한 번 등록해야 합니다.');
$assert($database->reads === $reads && $database->writes === 0, '등록 자체는 원장을 읽거나 쓰지 않습니다.');
$candidates = array_map(static fn (int $id): string => 'group:' . $id, range(101,115));
$labels = visibleLabelsApply(['group:104'=>'위조 이름'], 5, $candidates);
$assert(array_keys($labels) === ['group:111','group:110','group:106','group:103','group:102','group:101'], 'A 학생에게 실제 visibleFor 요청 그룹만 표시합니다.');
$assert($labels['group:101'] === 'A 공개 학급' && $labels['group:102'] === 'A 코드 학급', '같은 학교 public/code의 원장 이름을 제공합니다.');
$assert($labels['group:103'] === 'A 가입 비공개' && $labels['group:106'] === '내 비공개 그룹', '비공개 가입/소유 그룹 이름을 유지합니다.');
$assert(!isset($labels['group:104'],$labels['group:105'],$labels['group:107'],$labels['group:108'],$labels['group:109'],$labels['group:112']), '미가입·타학교·비활성·삭제·빈 이름·대기는 제외합니다.');
$assert($labels['group:110'] === str_repeat('긴그룹명',50), '원장의 200자 이름을 80자로 임의 축약하지 않습니다.');
$assert($labels['group:111'] === '한빛 학급 이름', '태그·제어문자·공백을 정규화합니다.');
$assert($database->reads === $reads + 1, '요청마다 실제 visibleFor SQL은 한 번만 실행합니다.');
$assert(!str_contains(json_encode($labels, JSON_UNESCAPED_UNICODE), 'secret'), '코드·joinCode·설명·원장 객체를 반환하지 않습니다.');
$assert(visibleLabelsApply([],5,['group:102','group:102']) === ['group:102'=>'A 코드 학급'], '중복 요청은 한 키로 합칩니다.');
foreach ([[],['group:9999'],['group:0'],['group:01'],['group:-1'],['class:101'],[101],['group:1x'],['group:99999999999999999999999999'],['bad'=>'group:101'],array_fill(0,201,'group:101')] as $invalid) {
    $assert(visibleLabelsApply(['group:101'=>'신뢰하지 않는 이전 값'],5,$invalid) === [], '잘못된/빈/범위 초과 후보는 빈 결과입니다.');
}
$assert(visibleLabelsApply([],5,array_fill(0,200,'group:101')) === ['group:101'=>'A 공개 학급'], '200개 입력 경계를 지원합니다.');
foreach ([0,-1,'5',6,null] as $actor) { $assert(visibleLabelsApply([], $actor, ['group:101']) === [], 'guest/다른 actor/형식 오류는 닫힙니다.'); }
foreach ([AccessStatus::Pending,AccessStatus::Suspended] as $status) {
    $accounts->select(5,$status);
    $assert(visibleLabelsApply([],5,['group:101']) === [], '비활성 플랫폼 계정은 이름을 받지 않습니다.');
}
$accounts->select(5,AccessStatus::Active,true);
$assert(visibleLabelsApply([],5,['group:101']) === [], '비밀번호 변경이 필요한 계정은 닫힙니다.');
$accounts->account = new CurrentAccount($users->findById(5),null);
$assert(visibleLabelsApply([],5,['group:101']) === [], '플랫폼 프로필이 없는 계정은 닫힙니다.');
$accounts->select(0);
$assert(visibleLabelsApply([],5,['group:101']) === [], '로그아웃 계정은 닫힙니다.');
$accounts->select(5);
$accounts->fail = true;
$assert(visibleLabelsApply([],5,['group:101']) === [], '현재 계정 조회 예외는 닫힙니다.');
$accounts->fail = false;
$database->failReads = true;
$assert(visibleLabelsApply(['group:101'=>'이전 값'],5,['group:101']) === [], '원장 조회 예외 시 이전 이름을 돌려주지 않습니다.');
$database->failReads = false;
foreach ([3=>104,4=>114,7=>115] as $actor=>$id) {
    $accounts->select($actor);
    $assert(isset(visibleLabelsApply([],$actor,['group:'.$id])['group:'.$id]), '교사·관리자의 실제 소유/운영 이름을 유지합니다.');
}
$accounts->select(4);
$assert(visibleLabelsApply([],4,['group:104','group:113']) === [], '관리자라도 visibleFor 밖의 그룹 이름을 추가하지 않습니다.');
$accounts->select(6);
$assert(visibleLabelsApply([],6,['group:101','group:105']) === ['group:105'=>'B 다른 학교 공개'], '현재 사용자 학교 범위를 적용합니다.');
$accounts->select(5);
$assert($authorization() === $permissionsBefore && !$permissionsBefore['101:view'] && !$permissionsBefore['101:participate'] && $permissionsBefore['103:participate'], '이름 조회는 SDK view·참여·평가·관리 권한을 넓히지 않습니다.');
$assert(array_map(static fn ($item) => $item->id(), $gateway->listLearningContexts(new AddonLearningContextQueryV1(5,['group']))->items()) === $learningBefore, 'SDK 학습 목록은 가입 관계를 그대로 유지합니다.');
$assert(d013Ids($groups->managedBy(5)) === $managementBefore, '관리 범위를 변경하지 않습니다.');
$assert($pdo->query('SELECT * FROM group_memberships ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $membershipBefore, '참여/가입 원장 불변입니다.');
$assert($pdo->query('SELECT * FROM group_managers ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) === $managerBefore, '운영 원장 불변입니다.');
$assert($database->writes === 0 && $pdo->query('SELECT total_changes()')->fetchColumn() === $before, '등록·필터 조회 전 과정 DB 쓰기 0입니다.');
$pdo->exec('UPDATE learning_groups SET enabled=0 WHERE id=101');
$assert(visibleLabelsApply([],5,['group:101']) === [], '후속 조회는 변경된 비활성 원장을 재검사합니다.');

// Exercise actual GroupsComposition through the real build container, without a
// WordPress DB boot. This proves registration is wired, not just a test callback.
if (function_exists('remove_all_filters')) { remove_all_filters(WordPressVisibleGroupLabelsHookHandler::FILTER); }
else { $GLOBALS['visible_labels_filters'][WordPressVisibleGroupLabelsHookHandler::FILTER] = []; }
$hooks = new class implements HookRegistrar { public function addAction(string $hook, callable $callback, int $priority=10, int $acceptedArguments=0): void {} };
$errors = new class implements ErrorReporter { public function report(Throwable $error): void { throw $error; } };
$root = dirname(__DIR__,2);
$environment = PluginEnvironment::fromPluginFile($root.'/oj-platform.php','2.17.2','6.6','8.3');
$container = (new CompositionRoot($environment,$hooks,$errors))->build();
$catalog = $container->get(ModuleCatalog::class);
$catalog->module('groups')->connect();
$callbacks = visibleLabelsCallbacks();
$assert(count($callbacks) === 1 && $callbacks[0]['callback'][0] === $container->get(WordPressVisibleGroupLabelsHookHandler::class), '실제 composition의 서비스가 Groups lifecycle에 등록됩니다.');
(new Module(new DefinitionRegistry('schema.tables',SchemaTableDefinition::class),[]))->connect();
$assert(count(visibleLabelsCallbacks()) === 1, '기존 2인자 Module 호출자의 connect는 호환됩니다.');
echo '그룹 표시명 필터 검사 통과: '.$checks.'개 ('.(class_exists('WP_Hook',false)?'실제 WP_Hook':'등록 shim').", 실제 SQL·권한/원장 불변)\n";
