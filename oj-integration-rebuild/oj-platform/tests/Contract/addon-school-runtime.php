<?php

declare(strict_types=1);

// D-013 phase 6a (Addon API 1.14): the school gateway bound to one addon, its
// fork banner and the oj_school_default_switch action, against in-memory stores.

use CodingPanda\OjPlatform\AddonApi\V1 as Api;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCatalogEntry;
use CodingPanda\OjPlatform\Kernel\Addon\AddonCorrelationIdFactory;
use CodingPanda\OjPlatform\Kernel\Addon\AddonManifest;
use CodingPanda\OjPlatform\Kernel\Addon\AddonRuntimeContext;
use CodingPanda\OjPlatform\Kernel\Addon\AddonSchoolServices;
use CodingPanda\OjPlatform\Kernel\Addon\RealAddonSchoolGateway;
use CodingPanda\OjPlatform\Kernel\Addon\UnavailableAddonSchoolGateway;
use CodingPanda\OjPlatform\Kernel\Addon\UnavailableAddonAiTaskGateway;
use CodingPanda\OjPlatform\Kernel\Addon\UnavailableAddonContextGateway;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract as Http;
use CodingPanda\OjPlatform\Modules\Auth\Application\ChangeLogService;
use CodingPanda\OjPlatform\Modules\Auth\Application\ContentSharingService;
use CodingPanda\OjPlatform\Modules\Auth\Application\SchoolDefaultsService;
use CodingPanda\OjPlatform\Modules\Auth\Contract as Auth;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ChangeRecord;
use CodingPanda\OjPlatform\Modules\Auth\Domain\ContentShare;
use CodingPanda\OjPlatform\Modules\Auth\Domain\School;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolMember;
use CodingPanda\OjPlatform\Modules\Auth\Domain\SchoolRole;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\Action\SchoolDefaultSwitchActionHandler;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\ContentSharingPanel;
use CodingPanda\OjPlatform\Modules\Auth\Presentation\SchoolDefaultBanner;
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Permission\Contract\PermissionContext;
use CodingPanda\OjPlatform\Ui\Message\UiMessage;

require_once dirname(__DIR__) . '/Fixtures/d013-learning-scope.php';

$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void {
    ++$checks;
    if (! $condition) {
        throw new RuntimeException($message);
    }
};
/** Expects AddonSchoolExceptionV1 with the given code. */
$refuses = static function (callable $call, string $code, string $message) use ($check): void {
    try {
        $call();
    } catch (Api\AddonSchoolExceptionV1 $error) {
        $check($error->problem()->code() === $code, $message . ' (코드: ' . $error->problem()->code() . ')');

        return;
    }
    $check(false, $message);
};
$invalid = static function (callable $call, string $message) use ($check): void {
    try {
        $call();
    } catch (InvalidArgumentException) {
        $check(true, $message);

        return;
    }
    $check(false, $message);
};

// School 5 (한빛중): admins 7, 8; teachers 11, 12; student 30. School 6: teacher 20. Site operator 1.
$scope = new class implements Auth\SchoolScope {
    private array $schools = [1 => [0], 7 => [5], 8 => [5], 11 => [5], 12 => [5], 30 => [5], 20 => [6]];
    public function isSiteOperator(int $userId): bool { return $userId === 1; }
    public function schoolKeysOf(int $userId): array { return $this->schools[$userId] ?? [0]; }
    public function adminSchoolKeysOf(int $userId): array { return in_array($userId, [7, 8], true) ? [5] : []; }
    public function belongsTo(int $userId, int $schoolKey): bool { return in_array($schoolKey, $this->schoolKeysOf($userId), true); }
    public function administers(int $userId, int $schoolKey): bool { return $userId === 1 || in_array($schoolKey, $this->adminSchoolKeysOf($userId), true); }
    public function userManagementSchoolKeysOf(int $userId): ?array { return null; }
    public function shareSchool(int $userId, int $otherUserId): bool { return array_intersect($this->schoolKeysOf($userId), $this->schoolKeysOf($otherUserId)) !== []; }
    public function homeSchoolKey(int $userId): int { return $this->schoolKeysOf($userId)[0]; }
    public function keyOf(?int $storedSchoolId): int { return (int) $storedSchoolId; }
    public function storedIdOf(int $schoolKey): ?int { return $schoolKey === 0 ? null : $schoolKey; }
    public function placeNewAccount(int $userId, int $schoolKey, bool $asTeacher, int $actorUserId): void {}
};
$defaultsStore = new class implements Auth\SchoolDefaultsRepository {
    public array $defaults = [];
    public array $variants = [];
    public function findDefault(string $owner, string $key, int $schoolKey): ?array { return $this->defaults["$owner|$key|$schoolKey"] ?? null; }
    public function saveDefault(string $owner, string $key, int $schoolKey, int $revision, string $value, int $actorUserId): void
    { $this->defaults["$owner|$key|$schoolKey"] = ['revision' => $revision, 'value' => $value, 'updated_by' => $actorUserId, 'updated_at' => '2026-11-25 09:00:00']; }
    public function findVariant(string $owner, string $key, int $schoolKey, int $userId): ?array { return $this->variants["$owner|$key|$schoolKey|$userId"] ?? null; }
    public function saveVariant(string $owner, string $key, int $schoolKey, int $userId, int $baseRevision, string $value, bool $active): void
    { $this->variants["$owner|$key|$schoolKey|$userId"] = ['base_revision' => $baseRevision, 'value' => $value, 'active' => $active, 'updated_at' => '2026-11-25 10:00:00']; }
    public function setVariantActive(string $owner, string $key, int $schoolKey, int $userId, bool $active): void
    { $this->variants["$owner|$key|$schoolKey|$userId"]['active'] = $active; }
    public function activeVariants(string $owner, string $key, int $schoolKey): array
    {
        $out = [];
        foreach ($this->variants as $id => $v) {
            [$o, $k, $s, $u] = explode('|', $id);
            if ($o === $owner && $k === $key && (int) $s === $schoolKey && $v['active']) { $out[] = ['user_id' => (int) $u] + $v; }
        }
        return $out;
    }
};
$log = new class implements Auth\ChangeLogRepository {
    public array $rows = [];
    public array $notices = [];
    public function record(array $row): int { $this->rows[] = $row; return count($this->rows); }
    public function notify(int $changeId, array $recipientUserIds): void { foreach ($recipientUserIds as $u) { $this->notices[] = [$changeId, $u]; } }
    public function find(int $changeId): ?ChangeRecord { return null; }
    public function recent(?array $schoolIds, int $limit, int $offset): array { return []; }
    public function inbox(int $userId, int $limit): array { return []; }
    public function unreadCount(int $userId): int { return count(array_filter($this->notices, static fn ($n) => $n[1] === $userId)); }
    public function markAllRead(int $userId): void {}
    public function usersWithCapability(array $capabilities): array { return [1, 2]; }
};
$schoolRows = new class implements Auth\SchoolRepository {
    public function all(): array { return []; }
    public function find(int $schoolId): ?School { return null; }
    public function defaultSchool(): ?School { return null; }
    public function create(string $name, bool $isDefault, int $actorUserId): int { return 0; }
    public function update(int $schoolId, string $name, string $status): void {}
    public function members(int $schoolId, int $limit, int $offset): array { return $schoolId === 5 ? [new SchoolMember(5, 7, SchoolRole::Admin), new SchoolMember(5, 8, SchoolRole::Admin)] : []; }
    public function memberCounts(): array { return []; }
    public function membershipsOf(int $userId): array { return []; }
    public function setMember(int $schoolId, int $userId, SchoolRole $role, int $actorUserId): void {}
    public function removeMember(int $schoolId, int $userId): void {}
};
$permissions = new class implements Authorization {
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool { return false; }
    public function canAny(int $userId, array $capabilities): bool { return false; }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$shareStore = new class implements Auth\ContentSharingRepository {
    public array $shares = [];
    public array $editors = [];
    public bool $fail = false;
    private function id(string $o, string $t, int $i): string { return "$o|$t|$i"; }
    public function find(string $owner, string $itemType, int $itemId): ?ContentShare
    {
        if ($this->fail) { throw new RuntimeException('SQLSTATE secret /var/lib/mysql'); }
        return $this->shares[$this->id($owner, $itemType, $itemId)] ?? null;
    }
    public function save(ContentShare $share): void { $this->shares[$this->id($share->owner(), $share->itemType(), $share->itemId())] = $share; }
    public function delete(string $owner, string $itemType, int $itemId): void { unset($this->shares[$this->id($owner, $itemType, $itemId)], $this->editors[$this->id($owner, $itemType, $itemId)]); }
    public function editors(string $owner, string $itemType, int $itemId): array { return array_values($this->editors[$this->id($owner, $itemType, $itemId)] ?? []); }
    public function addEditor(string $owner, string $itemType, int $itemId, int $userId, int $grantedBy): void { $this->editors[$this->id($owner, $itemType, $itemId)][$userId] = $userId; }
    public function removeEditor(string $owner, string $itemType, int $itemId, int $userId): void { unset($this->editors[$this->id($owner, $itemType, $itemId)][$userId]); }
    public function visibleItemIds(string $owner, string $itemType, int $userId, array $schoolKeys, int $limit, int $offset): array
    {
        $ids = [];
        foreach ($this->shares as $s) {
            if ($s->owner() !== $owner || $s->itemType() !== $itemType) { continue; }
            if ($s->creatorUserId() === $userId || in_array($userId, $this->editors($owner, $itemType, $s->itemId()), true)
                || $s->scope() === 'site' || ($s->scope() === 'school' && in_array($s->schoolKey(), $schoolKeys, true))) { $ids[] = $s->itemId(); }
        }
        rsort($ids);
        return array_slice($ids, $offset, $limit);
    }
    public function createdBy(int $userId, int $schoolKey, ?string $owner = null): array { return []; }
};
$urls = new class implements Http\ActionUrlProvider {
    public function actionUrl(): string { return '/wp-admin/admin-post.php'; }
    public function ajaxUrl(): string { return '/wp-admin/admin-ajax.php'; }
};
$security = new class implements Http\ActionSecurity {
    public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '"><input type="hidden" name="_oj_nonce" value="nonce-' . $actionKey . '">'; }
    public function verify(string $actionKey, Http\HttpRequest $request): bool { return $request->bodyString('_oj_nonce') === 'nonce-' . $actionKey; }
};
$users = new D013Users([7 => 'admin7', 11 => 'teacher11', 12 => 'teacher12', 20 => 'teacher20']);

$changes = new ChangeLogService($log, $schoolRows, $scope, $permissions);
$defaults = new SchoolDefaultsService($defaultsStore, $scope, $changes);
$sharing = new ContentSharingService($shareStore, $scope, $changes);
$banner = new SchoolDefaultBanner($urls, $security);
$services = new AddonSchoolServices(
    $scope,
    $changes,
    $defaults,
    $sharing,
    new ContentSharingPanel($sharing, $users, $urls, $security),
    $banner,
    static fn (int $key): string => [0 => School::DEFAULT_NAME, 5 => '한빛중학교'][$key] ?? ''
);
$correlations = new AddonCorrelationIdFactory();
$manifest = static fn (string $namespace): AddonManifest => new AddonManifest($namespace, '1.0.0', __FILE__, '^2.6', '^1.14', 'School test', '', [], [], [], [], [], [], []);

// Binding: the owner comes from the accepted manifest, never from the addon.
$games = $services->gatewayFor('edu-games', new AddonCatalogEntry('edu-games', $manifest('edu_games'), 'accepted', ''), $correlations);
$lab = $services->gatewayFor('oj-code-lab', new AddonCatalogEntry('oj-code-lab', $manifest('oj_code_lab'), 'accepted', ''), $correlations);
$check($games instanceof RealAddonSchoolGateway && $lab instanceof RealAddonSchoolGateway, '받아들인 애드온은 학교 연결을 받습니다.');
$check($services->gatewayFor('broken-addon', new AddonCatalogEntry('broken-addon', null, 'rejected', 'addon_manifest_invalid'), $correlations) instanceof UnavailableAddonSchoolGateway, '거부된 애드온은 학교 연결을 받지 못합니다.');
$check($services->gatewayFor('ghost', null, $correlations) instanceof UnavailableAddonSchoolGateway, '목록에 없는 애드온은 학교 연결을 받지 못합니다.');

// The runtime context exposes the optional extension.
$context = new AddonRuntimeContext('edu-games', null, '2.6.0', '1.14.0', '', new UnavailableAddonContextGateway('edu-games', $correlations), new UnavailableAddonAiTaskGateway('edu-games', $correlations), $correlations, null, null, null, null, null, null, null, null, $games);
$check($context instanceof Api\AddonSchoolRuntimeContextV1 && $context->schools() === $games, '실행 맥락은 이 애드온의 학교 연결을 줍니다.');
$legacyContext = new AddonRuntimeContext('edu-games', null, '2.6.0', '1.14.0', '', new UnavailableAddonContextGateway('edu-games', $correlations), new UnavailableAddonAiTaskGateway('edu-games', $correlations), $correlations);
$check($legacyContext->schools() instanceof UnavailableAddonSchoolGateway, '학교 연결이 없으면 대체 연결을 줍니다.');

// School facts.
$check($games->schoolKeysOf(11) === [5] && $games->homeSchoolKey(20) === 6 && $games->schoolKeysOf(99) === [0], '소속 학교와 기본 학교를 알려 줍니다.');
$check($games->isSchoolAdmin(7, 5) && $games->isSchoolAdmin(1, 5) && ! $games->isSchoolAdmin(11, 5) && ! $games->isSchoolAdmin(0, 0), '학교 관리자(사이트 운영자 포함)를 구별합니다.');
$check($games->isSiteOperator(1) && ! $games->isSiteOperator(7), '사이트 운영자를 구별합니다.');
$check($games->belongsTo(11, 5) && ! $games->belongsTo(20, 5) && ! $games->belongsTo(0, 0), '로그인하지 않은 사람은 어느 학교에도 속하지 않습니다.');
$check($games->schoolName(5) === '한빛중학교' && $games->schoolName(0) === '기본 학교' && $games->schoolName(77) === '', '학교 이름을 알려 줍니다.');

// Change log: the source is the addon's owner.
$games->recordSiteChange(7, 'realtime_server', '실시간 서버', 'ws://old', 'ws://new');
$games->recordSiteChange(7, 'realtime_token', '실시간 서버 토큰', 'old-secret', 'new-secret', true);
$check(count($log->rows) === 2 && $log->rows[0]['source'] === 'addon:edu_games' && $log->rows[0]['scope'] === 'site', '사이트 정책 변경은 애드온 이름으로 기록됩니다.');
$check($log->rows[1]['before_value'] === null && $log->rows[1]['is_sensitive'] === 1 && ! str_contains(json_encode($log->rows), 'secret'), '민감한 값은 기록에 남기지 않습니다.');
$check($log->unreadCount(1) === 2 && $log->unreadCount(2) === 2 && $log->unreadCount(7) === 0, '다른 사이트 관리자에게 알립니다.');
$lab->recordSchoolChange(7, 5, 'templates.catalog', '학교 템플릿 목록', [], ['loop']);
$check(end($log->rows)['source'] === 'addon:oj_code_lab' && end($log->rows)['scope'] === 'school' && $log->unreadCount(8) === 1, '학교 범위 변경은 그 학교의 다른 관리자에게 알립니다.');
$invalid(static fn () => $games->recordSiteChange(0, 'k', '라벨', 1, 2), '행위자가 없으면 거부합니다.');
$invalid(static fn () => $games->recordSiteChange(7, 'Bad Key', '라벨', 1, 2), '잘못된 키를 거부합니다.');
$invalid(static fn () => $games->recordSiteChange(7, 'k', '<b>라벨</b>', 1, 2), 'HTML 라벨을 거부합니다.');
$invalid(static fn () => $games->recordSiteChange(7, 'k', '라벨', new stdClass(), 2), 'JSON으로 저장할 수 없는 값을 거부합니다.');

// School defaults and teacher forks, bound to the addon.
$K = 'game_visibility';
$builtIn = ['binary' => true, 'cipher' => true, 'device' => true];
$check($games->schoolDefault($K, 5, $builtIn)->revision() === 0 && $games->schoolDefault($K, 5, $builtIn)->value() === $builtIn, '저장 전에는 기본값을 씁니다.');
$refuses(static fn () => $games->saveSchoolDefault(11, $K, '게임 공개', 5, $builtIn), 'addon_access_denied', '교사는 학교 기본값을 바꿀 수 없습니다.');
$check($games->saveSchoolDefault(7, $K, '게임 공개', 5, ['binary' => true, 'cipher' => true, 'device' => false]) === 1, '학교 관리자가 v1을 저장합니다.');
$check($lab->schoolDefault($K, 5, 'lab-default')->revision() === 0 && $lab->schoolDefault($K, 5, 'lab-default')->value() === 'lab-default', '다른 애드온은 같은 키의 학교 기본값을 읽지 못합니다.');
$check(isset($defaultsStore->defaults["addon:edu_games|$K|5"]) && count($defaultsStore->defaults) === 1, '저장은 이 애드온의 owner로만 됩니다.');

$games->saveTeacherDefault(11, $K, 5, ['binary' => true, 'cipher' => false, 'device' => false]);
$own = $games->teacherDefault($K, 11, 5, $builtIn);
$check($own->usingOwn() && $own->hasOwn() && $own->baseRevision() === 1 && $own->changedKeys() === ['cipher'] && $own->effectiveValue()['cipher'] === false, '교사 저장은 v1에서 갈라진 내 버전입니다.');
$check($lab->teacherDefault($K, 11, 5, null)->hasOwn() === false, '다른 애드온은 이 교사 버전을 보지 못합니다.');
$refuses(static fn () => $lab->restoreTeacherDefault(11, $K, 5), 'addon_access_denied', '다른 애드온은 이 교사 버전을 되살리지 못합니다.');
$refuses(static fn () => $games->saveTeacherDefault(20, $K, 5, []), 'addon_access_denied', '다른 학교 교사는 이 학교 설정을 바꿀 수 없습니다.');
$games->saveSchoolDefault(8, $K, '게임 공개', 5, ['binary' => false, 'cipher' => true, 'device' => false]);
$own = $games->teacherDefault($K, 11, 5, $builtIn);
$check($own->schoolChangedSinceFork() && $own->schoolRevision() === 2 && $own->effectiveValue()['binary'] === true, '학교 기본값이 바뀌어도 내 버전은 그대로입니다.');
$check($log->unreadCount(11) === 1, '분기한 교사에게 학교 기본값 변경을 알립니다.');
$status = $games->defaultForkStatus(7, $K, 5);
$check($status === [['userId' => 11, 'baseRevision' => 1, 'changedKeys' => ['binary', 'cipher'], 'updatedAt' => '2026-11-25 10:00:00']], '학교 관리자는 분기 현황을 봅니다.');
$refuses(static fn () => $games->defaultForkStatus(11, $K, 5), 'addon_access_denied', '교사는 분기 현황을 보지 못합니다.');
$invalid(static fn () => $games->schoolDefault(str_repeat('k', 121), 5, null), '120자를 넘는 키를 거부합니다.');
$invalid(static fn () => $games->schoolDefault($K, -1, null), '음수 학교를 거부합니다.');
$invalid(static fn () => $games->saveTeacherDefault(11, $K, 5, str_repeat('가', 100000)), '너무 큰 값을 거부합니다.');
$invalid(static fn () => $games->saveSchoolDefault(7, $K, '', 5, []), '빈 라벨을 거부합니다.');

// Banner: own version, difference, return button → switch action.
$html = $games->teacherDefaultBannerHtml(11, $K, 5, $builtIn, '/oj-console/edu-games?tab=visibility');
$check(str_contains($html, 'ojp-fork-banner--own') && str_contains($html, '내 버전 사용 중') && str_contains($html, '학교 기본값 v1에서 분기') && str_contains($html, 'v2로 바뀌었습니다'), '분기 상태를 한 줄로 보여 줍니다.');
$check(str_contains($html, '<summary class="ojp-button ojp-button--small ojp-button--tinted">차이 보기</summary>') && str_contains($html, '<code>binary</code>') && str_contains($html, '<code>cipher</code>'), '차이 보기는 바뀐 항목을 나열합니다.');
$check(str_contains($html, 'name="owner" value="addon:edu_games"') && str_contains($html, 'value="nonce-oj_school_default_switch"') && str_contains($html, 'name="operation" value="return"') && str_contains($html, 'value="/oj-console/edu-games?tab=visibility"'), '돌아가기 단추는 이 애드온 owner와 확인 정보로 플랫폼에 보냅니다.');
$check($games->teacherDefaultBannerHtml(20, $K, 5, $builtIn, '/x') === '' && $games->teacherDefaultBannerHtml(0, $K, 5, $builtIn, '/x') === '', '학교 밖 사람에게는 표시하지 않습니다.');
$invalid(static fn () => $games->teacherDefaultBannerHtml(11, $K, 5, $builtIn, 'https://evil.example/'), '다른 사이트로 돌아가는 주소를 거부합니다.');
$invalid(static fn () => $games->teacherDefaultBannerHtml(11, $K, 5, $builtIn, '//evil.example/'), '프로토콜 상대 주소를 거부합니다.');
$followHtml = $games->teacherDefaultBannerHtml(12, $K, 5, $builtIn, '/oj-console/edu-games');
$check(str_contains($followHtml, '학교 기본값 v2를 따르는 중') && ! str_contains($followHtml, '<form'), '내 버전이 없으면 단추 없이 따르는 판만 보여 줍니다.');

// Switch action: nonce, operation, own variant only.
$responses = new class implements Auth\ActionResponse {
    public array $sent = [];
    public function redirect(string $path, UiMessage $message, int $userId = 0): Http\HttpResponse
    {
        $this->sent[] = [$path, $message->code(), $userId];
        return Http\HttpResponse::redirect($path);
    }
};
$guard = new class($security) implements Auth\ActionAccessGuard {
    public int $actor = 11;
    public function __construct(private Http\ActionSecurity $security) {}
    public function verifyNonce(string $actionKey, Http\HttpRequest $request): void { if (! $this->security->verify($actionKey, $request)) { throw new DomainException('요청 확인 정보가 만료되었습니다.'); } }
    public function actor(string $actionKey, Http\HttpRequest $request, string $capability): Auth\UserIdentity { throw new LogicException('Unused'); }
    public function authenticatedActor(string $actionKey, Http\HttpRequest $request): Auth\UserIdentity
    {
        $this->verifyNonce($actionKey, $request);
        return new Auth\UserIdentity($this->actor, 'u' . $this->actor, 'u@example.test', 'u');
    }
    public function throttle(string $scope, string $identifier, int $limit, int $windowSeconds): void {}
};
$handler = new SchoolDefaultSwitchActionHandler($defaults, $guard, $responses);
$post = static fn (array $body): Http\HttpRequest => new Http\HttpRequest('POST', '/wp-admin/admin-post.php', [], $body + ['_oj_nonce' => 'nonce-' . SchoolDefaultBanner::ACTION]);
$form = ['owner' => 'addon:edu_games', 'key' => $K, 'school_key' => '5', 'return' => '/oj-console/edu-games?tab=visibility'];

$response = $handler->handle($post($form + ['operation' => 'return']));
$state = $defaults->stateFor('addon:edu_games', $K, 11, 5, $builtIn);
$check($response->status() === 302 && ! $state->usingOwn() && $state->hasOwn() && end($responses->sent)[0] === '/oj-console/edu-games?tab=visibility' && end($responses->sent)[1] === 'auth.school_default_switched', '돌아가기는 학교 기본값을 따르고 내 버전은 남깁니다.');
$check(str_contains($games->teacherDefaultBannerHtml(11, $K, 5, $builtIn, '/x'), 'name="operation" value="restore"'), '돌아간 뒤에는 되살리기 단추를 보여 줍니다.');
$handler->handle($post($form + ['operation' => 'restore']));
$check($defaults->stateFor('addon:edu_games', $K, 11, 5, $builtIn)->usingOwn(), '되살리기는 이전 내 버전을 다시 씁니다.');

$guard->actor = 12;
$handler->handle($post($form + ['operation' => 'restore']));
$check(end($responses->sent)[1] === 'auth.school_default_switch_failed' && $defaults->stateFor('addon:edu_games', $K, 11, 5, $builtIn)->usingOwn(), '다른 교사는 내 버전이 없어 되살리지 못하고 남의 버전도 바꾸지 못합니다.');
$guard->actor = 20;
$handler->handle($post($form + ['operation' => 'return']));
$check(end($responses->sent)[1] === 'auth.school_default_switch_failed', '학교 밖 사람의 요청은 거부합니다.');
$guard->actor = 11;
$handler->handle(new Http\HttpRequest('POST', '/wp-admin/admin-post.php', [], $form + ['operation' => 'return', '_oj_nonce' => 'forged']));
$check(end($responses->sent)[1] === 'auth.school_default_switch_failed' && $defaults->stateFor('addon:edu_games', $K, 11, 5, $builtIn)->usingOwn(), '확인 정보가 없으면 아무것도 바꾸지 않습니다.');
foreach ([['owner' => 'edu_games'], ['owner' => 'addon:Edu'], ['key' => '../x'], ['school_key' => '-1']] as $bad) {
    $handler->handle($post(array_replace($form, $bad) + ['operation' => 'return']));
    $check(end($responses->sent)[1] === 'auth.school_default_switch_failed' && $defaults->stateFor('addon:edu_games', $K, 11, 5, $builtIn)->usingOwn(), '잘못된 owner·키·학교는 거부합니다.');
}
$handler->handle($post($form + ['operation' => 'delete']));
$check(end($responses->sent)[1] === 'auth.school_default_switch_failed', '알 수 없는 작업은 거부합니다.');
foreach (['https://evil.example/', '//evil.example/', "/x\nLocation: y", ''] as $return) {
    $handler->handle($post(array_replace($form, ['return' => $return]) + ['operation' => 'restore']));
    $check(end($responses->sent)[0] === '/oj-console', '바깥 주소로는 돌려보내지 않습니다.');
}

// Sharing: legacy null, registration, rules, other addons isolated.
$T = 'template';
$check($lab->sharedItem($T, 100) === null && $lab->canViewShared(12, $T, 100) === null && $lab->canEditShared(12, $T, 100) === null, '등록하지 않은 자료는 null(기존 규칙)입니다.');
$check($lab->sharingPanelHtml(11, $T, 100, '/x') === '', '등록하지 않은 자료에는 패널이 없습니다.');
$item = $lab->registerShared(11, $T, 100);
$check($item->schoolKey() === 5 && $item->creatorUserId() === 11 && $item->scope() === 'school' && $item->itemType() === $T && $item->itemId() === 100, '새 자료는 만든 사람의 학교, 학교 내부로 시작합니다.');
$check($lab->registerShared(12, $T, 100, 'site')->creatorUserId() === 11, '이미 등록된 자료는 바뀌지 않습니다.');
$check($lab->canViewShared(30, $T, 100) === true && $lab->canViewShared(20, $T, 100) === false && $lab->canViewShared(0, $T, 100) === false, '학교 내부 자료는 같은 학교만 봅니다(비로그인 제외).');
$check($lab->canEditShared(11, $T, 100) === true && $lab->canEditShared(12, $T, 100) === false && $lab->canEditShared(7, $T, 100) === false, '만든 사람만 고칩니다.');
$check($games->sharedItem($T, 100) === null && $games->canEditShared(11, $T, 100) === null, '다른 애드온은 이 자료를 보지 못합니다.');
$games->forgetShared($T, 100);
$check($lab->sharedItem($T, 100) !== null, '다른 애드온은 이 자료 등록을 지우지 못합니다.');
$refuses(static fn () => $games->transferShared(7, $T, 100, 12), 'addon_access_denied', '다른 애드온은 이 자료를 넘기지 못합니다.');
$lab->registerShared(12, $T, 101, 'site');
$lab->registerShared(12, $T, 102, 'private');
$check($lab->visibleSharedIds(20, $T) === [101] && $lab->visibleSharedIds(30, $T) === [101, 100] && $lab->visibleSharedIds(12, $T, 2, 0) === [102, 101] && $lab->visibleSharedIds(0, $T) === [], '볼 수 있는 자료 목록을 돌려줍니다.');
$check($lab->canViewShared(0, $T, 101) === true && $lab->canViewShared(0, $T, 102) === false, '비로그인은 사이트 공개 자료만 봅니다.');
$refuses(static fn () => $lab->registerShared(20, $T, 103, null, 5), 'addon_access_denied', '다른 학교에 자료를 만들 수 없습니다.');
$invalid(static fn () => $lab->registerShared(11, $T, 104, 'public'), '알 수 없는 공개 범위를 거부합니다.');
$invalid(static fn () => $lab->registerShared(11, 'Bad Type', 104), '잘못된 자료 종류를 거부합니다.');
$invalid(static fn () => $lab->visibleSharedIds(11, $T, 0), '0개 목록 요청을 거부합니다.');
$invalid(static fn () => $lab->visibleSharedIds(11, $T, 501), '너무 큰 목록 요청을 거부합니다.');

$panel = $lab->sharingPanelHtml(11, $T, 100, '/oj-console/code-lab/templates/100');
$check(str_contains($panel, 'name="owner" value="addon:oj_code_lab"') && str_contains($panel, '공개 범위 저장') && str_contains($panel, 'value="/oj-console/code-lab/templates/100"'), '만든 사람에게 공유 패널을 보여 줍니다.');
$check(str_contains($lab->sharingPanelHtml(12, $T, 100, '/x'), '복제해서 내 자료로 쓸 수 있습니다'), '다른 교사에게는 읽기 안내만 보여 줍니다.');

$refuses(static fn () => $lab->transferShared(11, $T, 100, 12), 'addon_access_denied', '교사는 소유권을 넘기지 못합니다.');
$refuses(static fn () => $lab->transferShared(7, $T, 100, 20), 'addon_access_denied', '다른 학교 교사에게는 넘기지 못합니다.');
$lab->transferShared(7, $T, 100, 12);
$check($lab->sharedItem($T, 100)?->creatorUserId() === 12 && $lab->canEditShared(12, $T, 100) === true && end($log->rows)['source'] === 'addon:oj_code_lab', '학교 관리자가 넘기면 기록됩니다.');
$refuses(static fn () => $lab->transferShared(7, $T, 999, 12), 'addon_access_denied', '등록되지 않은 자료는 넘기지 못합니다.');
$lab->forgetShared($T, 100);
$check($lab->sharedItem($T, 100) === null, '자료를 지우면 등록을 잊습니다.');

// Runtime failures do not leak storage details.
$shareStore->fail = true;
try {
    $lab->sharedItem($T, 101);
    $check(false, '저장소 오류는 예외가 되어야 합니다.');
} catch (Api\AddonSchoolExceptionV1 $error) {
    $check($error->problem()->code() === 'addon_runtime_unavailable' && $error->problem()->retryable() && ! str_contains($error->getMessage(), 'SQLSTATE') && $error->getPrevious() instanceof RuntimeException, '저장소 오류는 내부 정보 없이 다시 시도 가능한 오류가 됩니다.');
}
$shareStore->fail = false;

// Unavailable gateway: legacy-safe reads, refused writes.
$none = new UnavailableAddonSchoolGateway('edu-games', $correlations);
$check($none->schoolKeysOf(11) === [0] && $none->schoolDefault($K, 5, $builtIn)->value() === $builtIn && $none->teacherDefault($K, 11, 5, $builtIn)->effectiveValue() === $builtIn, '학교 연결이 없으면 기본값으로 동작합니다.');
$check($none->sharedItem($T, 1) === null && $none->canViewShared(1, $T, 1) === null && $none->teacherDefaultBannerHtml(11, $K, 5, null, '/x') === '' && $none->sharingPanelHtml(11, $T, 1, '/x') === '', '학교 연결이 없으면 기존 규칙과 빈 화면 부품을 씁니다.');
$refuses(static fn () => $none->saveSchoolDefault(7, $K, '게임 공개', 5, []), 'addon_runtime_unavailable', '학교 연결이 없으면 저장을 거부합니다.');
$refuses(static fn () => $none->registerShared(11, $T, 1), 'addon_runtime_unavailable', '학교 연결이 없으면 공유 등록을 거부합니다.');

fwrite(STDOUT, "Addon API 1.14 학교 연결 검사 통과: {$checks}개 확인\n");
