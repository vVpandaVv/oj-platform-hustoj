<?php

declare(strict_types=1);

require __DIR__ . '/learning-chat.php';

use CodingPanda\OjPlatform\AddonApi\V1\{AddonConsolePageDefinitionV1,AddonPageHandlerV1,AddonPageRequestV1,AddonPageResponseV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AcceptedAddonCatalog,AddonCatalogEntry,AddonManifest,AssessmentParticipationSources,ParticipationAiSupport};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Application\{ParticipationService,SourceRegistry};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Domain\{Context,Policy};
use CodingPanda\OjPlatform\Modules\AssessmentParticipation\Infrastructure\MemoryParticipationRepository;
use CodingPanda\OjPlatform\Modules\Auth\Application\CurrentAccountService;
use CodingPanda\OjPlatform\Modules\Auth\Contract\AccessStatus;
use CodingPanda\OjPlatform\Modules\Auth\Domain\UserProfile;
use CodingPanda\OjPlatform\Modules\AI\Application\{FeedbackOutputValidator,LearningAssistanceSettingsService,LearningChatService};
use CodingPanda\OjPlatform\Modules\AI\Domain\LearningAssistanceSettings;
use CodingPanda\OjPlatform\Modules\AI\Infrastructure\Filesystem\PrivateLearningAssistanceStore;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\PrivateDataRootProvider;
use CodingPanda\OjPlatform\Modules\Permission\Contract\{Authorization,PermissionContext};
use CodingPanda\OjPlatform\Modules\Settings\Contract\FeatureFlags;
use CodingPanda\OjPlatform\Shared\Ai\{AiTaskRequest,AiTaskRouterRegistry};

$actorChecks = 0;
$checkActor = static function (bool $ok, string $message) use (&$actorChecks): void {
    if (!$ok) { throw new RuntimeException($message); }
    ++$actorChecks;
};
$denyActor = static function (callable $run, string $message, ?string $reason = null) use ($checkActor): void {
    try { $run(); }
    catch (DomainException $error) {
        $checkActor($error->getCode() === 403 && ($reason === null || str_contains($error->getMessage(), $reason)), $message);
        return;
    }
    throw new RuntimeException($message);
};
$actorProfiles = new AuthMemoryProfiles();
$actorProfiles->create(new UserProfile($uid, null, null, AccessStatus::Active, false));
$teacherIdentity = $chatUsers->seed('actor-test-teacher', 'test-only');
$teacherId = $teacherIdentity->userId();
$actorProfiles->create(new UserProfile($teacherId, null, null, AccessStatus::Active, false));
$currentAccounts = new CurrentAccountService($chatUsers, $actorProfiles);
$actorPermissions = new class implements Authorization {
    public bool $allowed = true;
    public function can(int $userId, string $capability, ?PermissionContext $context = null): bool { return $this->allowed; }
    public function canAny(int $userId, array $capabilities): bool { return $this->allowed; }
    public function isSuperAdmin(int $userId): bool { return false; }
};
$actorFeatures = new class implements FeatureFlags {
    public function isEnabled(string $featureKey): bool { return true; }
};
$nativeState = 'not_started';
$nativeAllowed = true;
$nativeCalls = [];
$actorScope = ['source'=>'actor-test','assignment'=>'one','deployment'=>'one'];
$actorDraft = array_replace($actorScope, ['deployment'=>'draft']);
$page = new class implements AddonPageHandlerV1 {
    public function handle(AddonPageRequestV1 $request): AddonPageResponseV1 { throw new LogicException('No page rendering in this test.'); }
};
$manifest = new AddonManifest('actor_test', '1.0.0', 'actor-test.php', '^2.22.0', '^1.17.0', 'Actor test', '', [],
    [new AddonConsolePageDefinitionV1('addon.actor_test.page', '/actor-test', $page, 'read')], [], [], [], [], [],
    participationSource: static function (int $actor, array $context, string $operation, array $payload = []) use (
        $uid, $teacherId, $actorDraft, &$nativeState, &$nativeAllowed, &$nativeCalls
    ): array {
        $nativeCalls[] = [$actor, $operation];
        $essential = $operation === 'ai.authorize' && $nativeAllowed && ($payload['taskKey'] ?? '') === 'addon.actor_test.engine'
            && ($payload['mode'] ?? '') === 'question' && ($payload['request']['key'] ?? '') === '/actor-test/advance';
        return ['authorized'=>in_array($actor, [$uid,$teacherId], true), 'teacher'=>$actor === $teacherId,
            'scope'=>Context::scope($context), 'revision'=>'one', 'policyRequired'=>true, 'policyScope'=>$actorDraft,
            'durationSeconds'=>3600, 'returnUrl'=>'/actor-test', 'native'=>['student'=>$uid,'attempt'=>'one','state'=>$nativeState],
            'requestAllowed'=>($payload['request']['key'] ?? '') === '/actor-test/advance',
            'requestPurpose'=>$essential || ($payload['request']['key'] ?? '') === '/actor-test/advance' ? 'assessment_task' : '',
            'aiTaskAllowed'=>$essential];
    });
$catalog = new AcceptedAddonCatalog();
$catalog->commitAndFreeze([new AddonCatalogEntry('actor-test', $manifest, 'accepted', '')]);
$nativeActors = new AssessmentParticipationSources($catalog, $currentAccounts, $actorPermissions, $actorFeatures, $chatUsers, $actorProfiles);
$actorSources = new SourceRegistry($nativeActors->load(...), $nativeActors->resource(...), $nativeActors->resourceSources(...));
$actorStore = new MemoryParticipationRepository();
$oldGuard = new ParticipationService($actorStore, $actorSources, null, $nativeActors->actor(...));
$actorService = new ParticipationService($actorStore, $actorSources, null, $nativeActors->actor(...), $nativeActors->aiActor(...));
$chatUsers->currentUserId = null;
$denyActor(fn()=>$oldGuard->assertAiTask($uid, 'learning_chat'), 'Reproduced the browser-only guard rejecting the actual queued owner.', '사용 가능한 본인 계정');
$actorService->assertAiTask($uid, 'learning_chat');
$checkActor($chatUsers->currentUser() === null, 'The worker does not establish or impersonate a browser session.');
$denyActor(fn()=>$actorService->state($uid), 'Interactive participation still requires the current browser account.');
$denyActor(fn()=>$nativeActors->load('actor-test', $uid, $actorScope, 'policy.read'), 'The AI owner check does not open interactive addon reads.');
$chatUsers->currentUserId = $uid;
$nativeActors->actor($uid);
$denyActor(fn()=>$nativeActors->actor($teacherId), 'Another logged-in account cannot replace the original interactive actor.');

// Exercise enqueue with a session, then the real chat worker and router without one.
$directory = dirname($pluginRoot, 2) . '/_notes/tmp/chat-background-actors-' . bin2hex(random_bytes(5));
mkdir($directory, 0700, true);
$actorRoots = new class($directory) implements PrivateDataRootProvider {
    public function __construct(private string $path) {}
    public function root(): string { return $this->path; }
};
$actorChatStore = new PrivateLearningAssistanceStore($actorRoots);
$actorChatSettings = new LearningAssistanceSettingsService(new AiFeedbackTestSettings((new LearningAssistanceSettings(true, false, false))->toArray()));
$chatRouter->calls = 0; $chatRouter->onExecute = null; $chatRouter->bad = false; $chatRouter->customText = null; $chatRouter->contextFailures = 0;
$chatProblems->problem = $chatProblem; $chatSubmissions->allowed = true; $chatPages->allowed = true; $chatJobs->calls = [];
$actorRouter = new AiTaskRouterRegistry();
$actorRouter->register($chatRouter);
$actorRouter->attachExecutionGuard(static function (AiTaskRequest $request) use ($actorService, $currentAccounts): void {
    $actor = $request->actorUserId() ?? $currentAccounts->current()->identity()?->userId() ?? 0;
    if ($actor > 0) { $actorService->assertAiTask($actor, $request->taskType(), $request->input()['mode'] ?? null); }
});
$actorChat = new LearningChatService($actorChatSettings, $actorChatStore, $contexts, $actorRouter, new FeedbackOutputValidator(),
    $chatJobs, new AiFeedbackTestJobQuery([]), new AiFeedbackTestJobController(), $chatUsers);
$actorChat->attachParticipationPolicy(new ParticipationAiSupport($actorService, $chatProblems));
try {
    $actorChat->send($uid, 'chat-student', ['problem_id'=>1101], 'input 문법을 설명해 주세요.', hash('sha256', 'background-cookie-test'));
    $job = end($chatJobs->calls)['targets'][0]->payload();
    $chatUsers->currentUserId = null;
    $actorChat->run($uid, $job);
    $result = $actorChat->status($uid);
    $checkActor(($result['active']['status'] ?? '') === 'completed' && $chatRouter->calls === 1, 'The original owner receives a completed streamed chat without a worker login cookie.');
    $checkActor(!str_contains(json_encode($result, JSON_UNESCAPED_UNICODE), '사용 가능한 본인 계정'), 'The worker no longer stores the false login error.');
    $checkActor($chatUsers->currentUser() === null, 'Chat completion leaves the worker session anonymous.');

    $chatUsers->currentUserId = $teacherId;
    $policy = Policy::defaults();
    $actorService->savePolicy($teacherId, $actorDraft, $policy, 0, 'actor-policy');
    $actorService->freezePolicy($teacherId, $actorScope, 1, 'actor-freeze');
    $chatUsers->currentUserId = $uid;
    $reservation = $actorService->prepare($uid, $actorScope, 'actor-prepare');
    $nativeState = 'active';
    $actorService->begin($uid, $actorScope + ['student'=>$uid,'attempt'=>'one'], $reservation['reservationId'], 'actor-begin');
    $actorService->guard($uid, ['kind'=>'rest','key'=>'/actor-test/advance','method'=>'POST']);
    $chatUsers->currentUserId = null;
    $denyActor(fn()=>$actorService->assertAiTask($uid, 'learning_chat'), 'An assessment with AI help disabled still denies background chat.', '별도 AI 학습 도움');
    $actorService->assertAiTask($uid, 'addon.actor_test.engine', 'question');
    $checkActor(end($nativeCalls) === [$uid, 'ai.authorize'], 'Essential native AI uses the original owner and fresh source authorization without a browser cookie.');
    $nativeAllowed = false;
    $denyActor(fn()=>$actorService->assertAiTask($uid, 'addon.actor_test.engine', 'question'), 'Revoked native AI authorization is not reused.');
    $nativeAllowed = true; $actorPermissions->allowed = false;
    $denyActor(fn()=>$actorService->assertAiTask($uid, 'addon.actor_test.engine', 'question'), 'Current addon capability removal still blocks the worker.');
    $actorPermissions->allowed = true;

    foreach (AccessStatus::cases() as $status) {
        if ($status === AccessStatus::Active) { continue; }
        $actorProfiles->save(new UserProfile($uid, null, null, $status, false));
        $denyActor(fn()=>$actorService->assertAiTask($uid, 'learning_chat'), 'Non-active owners are denied: ' . $status->value, 'AI 요청자의');
    }
    $actorProfiles->save(new UserProfile($uid, null, null, AccessStatus::Active, false));
    $identity = $chatUsers->identities[$uid];
    unset($chatUsers->identities[$uid]);
    $denyActor(fn()=>$actorService->assertAiTask($uid, 'learning_chat'), 'Deleted owners are not accepted from old jobs.', 'AI 요청자의');
    $chatUsers->identities[$uid] = $teacherIdentity;
    $denyActor(fn()=>$nativeActors->aiActor($uid), 'A mismatched identity cannot replace the original job owner.');
    $chatUsers->identities[$uid] = $identity;
    unset($actorProfiles->profiles[$uid]);
    $denyActor(fn()=>$nativeActors->aiActor($uid), 'A missing platform profile is not treated as an active account.');
    $actorProfiles->profiles[$uid] = $actorProfiles->find($teacherId);
    $denyActor(fn()=>$nativeActors->aiActor($uid), 'A different profile cannot supply the original owner status.');
    $denyActor(fn()=>$actorService->assertAiTask(0, 'learning_chat'), 'Anonymous actor IDs are denied.');
    $composition = file_get_contents($pluginRoot . '/src/Kernel/Composition/AssessmentParticipationComposition.php');
    $checkActor(str_contains($composition, '$native->actor(...),$native->aiActor(...)'), 'Production composition keeps interactive and AI actor guards separate.');
    echo "Participation AI account guards: {$actorChecks} checks passed (real owner lookup, registry, queued chat and no browser cookie).\n";
} finally {
    foreach (glob($directory . '/learning-assistance/*') ?: [] as $file) { if (is_file($file)) { unlink($file); } }
    @rmdir($directory . '/learning-assistance'); @rmdir($directory);
}
