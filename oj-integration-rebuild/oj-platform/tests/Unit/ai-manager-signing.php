<?php

declare(strict_types=1);

require __DIR__ . '/ai-routing.php';

use CodingPanda\OjPlatform\Modules\Settings\Application\{AiManagerSettingsService, AiManagerRequestScope, AiManagerSigner, AiManagerDiagnostics, AiProviderProbeService, AiProviderCandidateService};
use CodingPanda\OjPlatform\Modules\Settings\Contract\{AiHttpTransport, AiHttpResponse, StreamingAiHttpTransport};
use CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai\{AiHttpJson, OpenAiCompatibleClient};
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;

function managerAssert(bool $value, string $label): void { if (!$value) { throw new RuntimeException($label); } $GLOBALS['managerChecks']++; }
function managerReject(callable $call, string $label): void { try { $call(); } catch (DomainException | InvalidArgumentException) { managerAssert(true, $label); return; } throw new RuntimeException($label); }
$GLOBALS['managerChecks'] = 0;
$managerStore = new AiRoutingSettings(); $managerVault = new AiRoutingVault();
$manager = new AiManagerSettingsService($managerStore, $managerVault);
$setup = ['enabled' => true, 'origin' => 'https://ai.example.com', 'issuer' => 'test-oj',
    'client_key_id' => '12345678-1234-4234-8234-123456789abc', 'task_map' => []];
managerAssert($manager->publicStatus()['enabled'] === false, 'Unsigned existing providers remain the initial default');
$manager->save($setup, 0); $public = $manager->publicStatus();
managerAssert($public['task_map'] === [] && (new \CodingPanda\OjPlatform\Modules\Settings\Application\AiManagerTaskCatalog())->descriptor(
    new AiTaskRequest('submission_feedback', '1', []))['category'] === 'code_feedback', 'Automatic classification does not inject legacy mapping overrides into the public state');
managerAssert(!isset($public['private_key_base64']) && !isset($public['subject_key_base64']), 'Never return secrets from the public status');
$profile = AiProviderProfile::tested('manager', 'Manager', 'openai_compatible_gateway', $setup['origin'], 'bearer',
    'ojai_' . $setup['client_key_id'] . '.synthetic-only', 'test-model', 'revision-1', ['submission_feedback'], true, 30, ['203.0.113.10']);
$scope = new AiManagerRequestScope(); $allowed = true; $seenActors = [];
$scope->configure(static function (?int $actor) use (&$allowed, &$seenActors): array {
    if (!$allowed) { throw new DomainException('Access revoked'); }
    $seenActors[] = $actor;
    return ['actor_id' => $actor ?? 7, 'role' => 'teacher', 'course_ids' => ['group:15']];
});
$signer = new AiManagerSigner($manager, $scope);
$task = new AiTaskRequest('submission_feedback', '1', ['role' => 'staff', 'actor_id' => 999, 'course_ids' => ['group:999']], [], 7);
$wire = '{"messages":[{"role":"user","content":"합성"}],"images":["bytes"]}';
$headers = $scope->run($task, fn () => $signer->headers($profile, '/v1/chat/completions', $wire, ['Accept' => 'application/json']));
[$claims64, $signature64] = explode('.', $headers['X-OJ-Delegation']);
$decode64 = static fn (string $value): string => (string) base64_decode(strtr($value, '-_', '+/') . str_repeat('=', (4 - strlen($value) % 4) % 4), true);
$claims = json_decode($decode64($claims64), true, 32, JSON_THROW_ON_ERROR);
managerAssert(sodium_crypto_sign_verify_detached($decode64($signature64), 'ojai-delegation-v2.' . $claims64, $decode64($public['public_key'])), 'Verify the actual detached signature with exported public key');
managerAssert($claims['role'] === 'teacher' && $claims['course_ids'] === ['group:15'] && $seenActors === [7], 'Only fresh server identity grants scope, never prompt role or course claims');
managerAssert($claims['v'] === 2 && $claims['task'] === 'submission_feedback' && $claims['task_category'] === 'code_feedback'
    && $claims['task_contract'] === (new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderCatalog())->taskContractFingerprint('submission_feedback')
    && $claims['catalog_hash'] === $signer->catalogPayload($profile)['catalog_hash']
    && $claims['body_sha256'] === hash('sha256', $wire) && $claims['method'] === 'POST' && $claims['path'] === '/v1/chat/completions', 'Bind exact transmitted body, route, actual task, category and current contract');
managerAssert($claims['exp'] - $claims['iat'] === 300 && !str_contains(json_encode($claims), 'actor_id'), 'Bounded claims omit raw student IDs');
$again = $scope->run($task, fn () => $signer->headers($profile, '/v1/chat/completions', $wire, []));
managerAssert($again['X-OJ-Delegation'] !== $headers['X-OJ-Delegation'], 'Every attempt has a new nonce');
managerReject(fn () => $scope->request(), 'Scope is cleared after successful execution');
managerReject(fn () => $scope->run($task, fn () => $signer->headers($profile, '/admin/v1/models', $wire, [])), 'No signing of administrative routes');
managerReject(fn () => $scope->request(), 'Scope is also cleared after exceptions');
$allowed = false; managerReject(fn () => $scope->run($task, fn () => $signer->headers($profile, '/api/chat', $wire, [])), 'Revoked actors cannot send a request'); $allowed = true;
$other = AiProviderProfile::tested('other', 'Other', 'gemini', 'https://generativelanguage.googleapis.com/v1beta', 'x_api_key', 'not-manager', 'model', 'r', ['submission_feedback'], true, 30, ['203.0.113.10']);
managerAssert($signer->headers($other, '/models/test', $wire, ['existing' => 'kept']) === ['existing' => 'kept'], 'Other providers, including base URL paths, are unchanged');
$firstConfig = $manager->signingConfig($profile);
$manager->save($setup, 1);
managerAssert($manager->publicStatus()['public_key'] === $public['public_key'] && $manager->signingConfig($profile)['subject_key'] === $firstConfig['subject_key'], 'Saving does not rotate identity or signing keys');
managerReject(fn () => $manager->save($setup, 0), 'Stale settings save is rejected');
managerReject(fn () => $manager->save(array_replace($setup, ['origin' => 'https://ai.example.com/v1']), 2), 'No ambiguous /v1 or private route in configured origin');
$wrongKey = AiProviderProfile::tested('wrong', 'Wrong', 'openai_compatible_gateway', $setup['origin'], 'bearer', 'ojai_00000000-0000-0000-0000-000000000000.secret', 'm', 'r', ['submission_feedback'], true, 30, ['203.0.113.10']);
managerReject(fn () => $scope->run($task, fn () => $signer->headers($wrongKey, '/api/chat', $wire, [])), 'Service key and signer connection must match');
$scope->run($task, function () use ($scope, $signer, $profile, $wire): void {
    managerReject(fn () => $scope->run(new AiTaskRequest('unknown_job', '1', [], [], 8), fn () => $signer->headers($profile, '/api/chat', $wire, [])), 'Unknown jobs are not promoted to grading');
    managerAssert($scope->request()->actorUserId() === 7, 'Nested request restores original actor');
});

final class ManagerWireTransport implements AiHttpTransport, StreamingAiHttpTransport
{
    public array $calls = [];
    public ?string $errorCode = null;
    public ?Closure $duringGeneration = null;
    public int $outputLimit = 2048;
    public bool $modelLimitsApplied = true;
    public int $configuredContext = 8192;
    public int $effectiveContext = 8192;
    public bool $badCatalogReceipt = false;
    public array $badDiagnostic = [];
    public function request(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps): AiHttpResponse
    {
        $this->calls[] = compact('method', 'url', 'headers', 'body', 'timeoutSeconds', 'expectedResolvedIps');
        if ($method === 'GET') { return new AiHttpResponse(200, [], '{"data":[{"id":"test-model","revision":"revision-1"}]}', 1); }
        [$encoded] = explode('.', $headers['X-OJ-Delegation'] ?? '');
        $claims = json_decode(base64_decode(strtr($encoded, '-_', '+/') . str_repeat('=', (4-strlen($encoded)%4)%4)), true);
        managerAssert($claims['body_sha256'] === hash('sha256', (string) $body), 'JSON and streaming sign actual transport bytes');
        if ($this->errorCode !== null) { return new AiHttpResponse(403, [], json_encode(['detail' => ['code' => $this->errorCode, 'message' => 'PRIVATE-DATA-DO-NOT-ECHO']]), 1); }
        if (str_ends_with($url, '/v1/task-catalog')) {
            $catalog = json_decode($body, true, 64, JSON_THROW_ON_ERROR);
            managerAssert($claims['task'] === 'catalog_sync' && $claims['task_category'] === 'catalog_sync'
                && $claims['catalog_hash'] === $catalog['catalog_hash'], 'Catalog control requests cannot impersonate a generation task.');
            return new AiHttpResponse(200, [], json_encode(['registered' => true, 'protocol_version' => 1,
                'catalog_hash' => $this->badCatalogReceipt ? str_repeat('0', 64) : $catalog['catalog_hash'], 'task_count' => count($catalog['tasks'])]), 1);
        }
        if (str_ends_with($url, '/v1/connection-test')) {
            $diagnosticBody = json_decode($body, true);
            $nonce = $diagnosticBody['nonce'];
            return new AiHttpResponse(200, [], json_encode(array_replace(['connected' => true, 'nonce' => $nonce, 'role' => 'teacher', 'task' => $claims['task'], 'issuer' => 'test-oj', 'task_catalog_protocol' => 1,
                'task_category' => $claims['task_category'], 'task_contract' => $claims['task_contract'],
                'catalog_hash' => $claims['catalog_hash'], 'operation' => $claims['operation'],
                'generation_performed' => false, 'capabilities' => ['protocol_version' => 1, 'max_output_tokens' => $this->outputLimit,
                    'model' => $diagnosticBody['model'] ?? '', 'model_limits_applied' => $this->modelLimitsApplied, 'runtime_limits_applied' => true,
                    'configured_context_tokens' => $this->configuredContext, 'max_context_tokens' => $this->effectiveContext, 'configuration_compatible' => true]], $this->badDiagnostic)), 1);
        }
        ($this->duringGeneration ?? static fn () => null)();
        return new AiHttpResponse(200, [], json_encode(['choices' => [['message' => ['content' => json_encode(['result_understanding' => '입출력 확인', 'step_hints' => ['입력값 확인'], 'review_question' => '어떤 값인가요?'])]]]]), 1);
    }
    public function requestStream(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps, callable $onChunk): AiHttpResponse
    {
        $this->request($method, $url, $headers, $body, $connectTimeoutSeconds, $timeoutSeconds, $expectedResolvedIps);
        $onChunk("data: {\"choices\":[{\"delta\":{\"content\":\"설명\"}}]}\n\ndata: [DONE]\n\n");
        return new AiHttpResponse(200, [], '', 1);
    }
}
$transport = new ManagerWireTransport(); $http = new AiHttpJson($transport, null, $signer);
$diagnostics = new AiManagerDiagnostics($manager, $scope, $http);
$receipt = $diagnostics->negotiate($profile, $task);
managerAssert($receipt['signature_verified'] && !$receipt['generation_verified'] && $receipt['capabilities']['max_output_tokens'] === 2048, 'Diagnostic receipt is separate from generation');
$events = [];
$scope->run($task, function () use ($http, $profile, &$events): void { $http->postEvents($profile, '/v1/chat/completions', ['stream' => true, 'messages' => [['role' => 'user', 'content' => '합성']]], true, static function ($event) use (&$events): void { $events[] = $event; }); });
managerAssert(count($events) === 1, 'Actual streaming decoder still receives the response');
managerAssert(count(array_filter($transport->calls, static fn ($c) => str_ends_with($c['url'], '/v1/task-catalog'))) === 1,
    'An unchanged catalog is reused by streaming without repeated registration.');
$probe = new AiProviderProbeService(new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderCatalog(),
    new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderClientRegistry([new OpenAiCompatibleClient($http)]), new AiRoutingEndpointPolicy(),
    new \CodingPanda\OjPlatform\Modules\Settings\Application\AiTaskPromptFactory(), null, $scope, $diagnostics);
$tested = $probe->inspect('manager', 'Manager', 'openai_compatible_gateway', $setup['origin'], 'bearer', $profile->secret(), 'test-model', ['submission_feedback'], true, 30, 7);
$calls = array_values(array_filter($transport->calls, static fn ($c) => str_ends_with($c['url'], '/v1/chat/completions') && !str_contains($c['body'], '"stream":true')));
managerAssert(json_decode(end($calls)['body'], true)['max_tokens'] === 2048, 'Candidate uses negotiated 2048, not hard-coded 4096');
managerAssert($probe->managerDiagnostics()[0]['generation_verified'] === true, 'Candidate records generation only after output contract validation');
$transport->outputLimit = 400;
$probe->inspect('manager', 'Manager', 'openai_compatible_gateway', $setup['origin'], 'bearer', $profile->secret(), 'test-model', ['submission_feedback'], true, 30, 7);
$modelCalls = array_values(array_filter($transport->calls, static fn ($c) => str_ends_with($c['url'], '/v1/chat/completions') && !str_contains($c['body'], '"stream":true')));
managerAssert(json_decode(end($modelCalls)['body'], true)['max_tokens'] === 400, 'Candidate respects the selected model/runtime cap, not just the role cap.');
$transport->modelLimitsApplied = false;
managerReject(fn () => $diagnostics->negotiate($profile, $task), 'Role-only negotiation cannot pretend to be an effective model limit.');
$transport->modelLimitsApplied = true;
$transport->effectiveContext = 4096;
managerReject(fn () => $diagnostics->negotiate($profile, $task), 'A stored model context above current limits is not silently negotiated down.');
$transport->effectiveContext = 8192;
$transport->outputLimit = 2048;
$signerAfter = new AiManagerSigner(new AiManagerSettingsService($managerStore, $managerVault), $scope);
$restarted = $scope->run($task, fn () => $signerAfter->headers($profile, '/api/chat', $wire, []));
[$restart64] = explode('.', $restarted['X-OJ-Delegation']);
managerAssert(json_decode($decode64($restart64), true)['sub'] === $claims['sub'], 'Restart retains pseudonym and private key');
foreach (['invalid_delegation', 'delegation_replayed', 'authorization_revoked', 'task_forbidden', 'task_catalog_required', 'task_not_registered', 'task_catalog_changed', 'task_contract_mismatch', 'task_category_mismatch', 'task_disabled', 'task_catalog_invalid', 'task_catalog_conflict', 'role_model_forbidden', 'role_output_limit', 'role_images_forbidden', 'role_stream_forbidden', 'server_limit_exceeded', 'model_images_unsupported', 'image_hash_mismatch', 'output_validation_failed', 'mixed_content_order_unsupported'] as $code) {
    $transport->errorCode = $code;
    try { $scope->run($task, fn () => $http->post($profile, '/api/chat', [])); throw new RuntimeException('Expected policy rejection.'); }
    catch (\CodingPanda\OjPlatform\Modules\Settings\Contract\AiProviderException $error) {
        managerAssert($error->safeCode() === 'manager_' . $code && !$error->isTransient(), 'Specific policy error is not retried as a generic provider outage.');
        managerAssert(!str_contains($error->getMessage(), 'PRIVATE-DATA'), 'Raw provider error content stays private.');
    }
}
$transport->errorCode = null;
$transport->duringGeneration = fn () => $manager->save($setup, $manager->snapshot()->revision());
managerReject(fn () => $probe->inspect('manager', 'Manager', 'openai_compatible_gateway', $setup['origin'], 'bearer', $profile->secret(), 'test-model', ['submission_feedback'], true, 30, 7), 'Configuration changes during generation invalidate the candidate.');
$transport->duringGeneration = null;
$proofStore = new class implements \CodingPanda\OjPlatform\Modules\Settings\Contract\CandidateProofStore {
    private array $items = [];
    public function remember(string $scope, \CodingPanda\OjPlatform\Modules\Settings\Contract\CandidateProof $proof): void { $this->items[$scope] = $proof; }
    public function find(string $scope, int $actorUserId): ?\CodingPanda\OjPlatform\Modules\Settings\Contract\CandidateProof { return $this->items[$scope] ?? null; }
    public function consume(string $scope, int $actorUserId): ?\CodingPanda\OjPlatform\Modules\Settings\Contract\CandidateProof { $proof = $this->find($scope, $actorUserId); unset($this->items[$scope]); return $proof; }
    public function forget(string $scope, int $actorUserId): void { unset($this->items[$scope]); }
};
$candidateProfiles = new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderSettingsService($managerStore, $managerVault);
$candidateService = new AiProviderCandidateService($probe, $candidateProfiles, $proofStore, $managerVault);
$proof = $candidateService->test('manager', 'Manager', 'openai_compatible_gateway', $setup['origin'], 'bearer', $profile->secret(), 'test-model', ['submission_feedback'], true, 30, 7);
$manager->save($setup, $manager->snapshot()->revision());
managerReject(fn () => $candidateService->saveTested('manager', 7, $candidateProfiles->snapshot()->revision()), 'Changing signer settings after a probe requires a fresh probe.');
managerAssert($candidateProfiles->find('manager') === null, 'Stale proof never saves the profile.');

$manager->save(array_replace($setup, ['task_map' => ['learning_chat' => '']]), $manager->snapshot()->revision());
managerAssert($manager->publicStatus()['task_map']['learning_chat'] === '', 'An explicit disabled mapping is rendered disabled.');
$manager->save($setup, $manager->snapshot()->revision());
managerReject(fn () => $scope->run(new AiTaskRequest('learning_chat', '1', [], [], 7), fn () => $signer->headers($profile, '/api/chat', '{}', [])), 'Absent form fields do not reactivate a disabled or temporarily unregistered task.');
$legacyPath = tempnam(sys_get_temp_dir(), 'oj-manager-test-');
if ($legacyPath === false) { throw new RuntimeException('Cannot allocate the synthetic legacy fixture.'); }
define('OJAI_BRIDGE_CONFIG', $legacyPath);
try {
    $legacyConfig = $setup + ['version' => 1, 'private_key_base64' => base64_encode($firstConfig['private'])];
    file_put_contents($legacyPath, json_encode($legacyConfig, JSON_THROW_ON_ERROR));
    chmod($legacyPath, 0600);
    $imported = new AiManagerSettingsService(new AiRoutingSettings(), new AiRoutingVault());
    $imported->importLegacy(0);
    managerAssert($imported->publicStatus()['public_key'] === $public['public_key'], 'One-time file import retains the old signing key.');
    managerAssert($imported->signingConfig($profile)['subject_key'] === substr($firstConfig['private'], 0, 32), 'Legacy import preserves the original pseudonym derivation.');
    managerReject(fn () => $imported->importLegacy(1), 'Legacy import never replaces already stored keys.');
} finally { unlink($legacyPath); }

$manager->save(array_replace($setup, ['task_map' => ['problem_authoring_generate' => 'code_feedback']]), $manager->snapshot()->revision());
$authoringHeaders = $scope->run(new AiTaskRequest('problem_authoring_generate', '1', [], [], 7),
    fn () => $signer->headers($profile, '/api/chat', '{}', []));
[$authoring64] = explode('.', $authoringHeaders['X-OJ-Delegation']);
$authoringClaims = json_decode($decode64($authoring64), true);
managerAssert($authoringClaims['task'] === 'problem_authoring_generate' && $authoringClaims['task_category'] === 'problem_authoring',
    'Legacy manual categories are retained but cannot relabel a problem-authoring job as student code feedback.');
$sharedReceipts = new class implements \CodingPanda\OjPlatform\Modules\Settings\Contract\AiManagerCatalogReceiptStore {
    public array $hashes = [];
    public int $writes = 0;
    public function has(string $key, string $catalogHash): bool { return ($this->hashes[$key] ?? '') === $catalogHash; }
    public function remember(string $key, string $catalogHash): void { $this->hashes[$key] = $catalogHash; ++$this->writes; }
};
$catalogCalls = static fn (): int => count(array_filter($transport->calls, static fn ($c) => str_ends_with($c['url'], '/v1/task-catalog')));
$beforeRegistration = $catalogCalls();
for ($i = 0; $i < 40; ++$i) {
    $freshHttp = new AiHttpJson($transport, null, $signer, $sharedReceipts);
    $scope->run($task, fn () => $freshHttp->post($profile, '/api/chat', []));
}
managerAssert($catalogCalls() === $beforeRegistration + 1 && $sharedReceipts->writes === 1,
    '40 fresh request services share one unchanged registration receipt, not 40 full catalog uploads.');
$manager->save(array_replace($setup, ['task_map' => ['problem_authoring_generate' => '']]), $manager->snapshot()->revision());
$freshHttp = new AiHttpJson($transport, null, $signer, $sharedReceipts);
$scope->run($task, fn () => $freshHttp->post($profile, '/api/chat', []));
managerAssert($catalogCalls() === $beforeRegistration + 2, 'Changing an enabled task immediately replaces the cached catalog.');
$transport->badCatalogReceipt = true;
$failingHttp = new AiHttpJson($transport, null, $signer);
$beforeRejected = count($transport->calls);
managerReject(fn () => $scope->run($task, fn () => $failingHttp->post($profile, '/api/chat', [])), 'A wrong catalog receipt blocks generation.');
managerAssert(count($transport->calls) === $beforeRejected + 1 && str_ends_with(end($transport->calls)['url'], '/v1/task-catalog'),
    'Registration failure makes no inference call and never falls back to an arbitrary task category.');
$transport->badCatalogReceipt = false;
$ordinary = AiProviderProfile::tested('ordinary', 'Ordinary', 'ollama', 'https://other.example.com', 'bearer', 'synthetic-only',
    'test-model', 'revision-1', ['submission_feedback'], true, 30, ['203.0.113.10']);
managerAssert($signer->catalogPayload($ordinary) === null, 'Existing non-Manager providers never upload a task catalog.');
foreach (['task_category' => 'grading', 'task_contract' => str_repeat('0', 64), 'catalog_hash' => str_repeat('0', 64), 'operation' => 'wrong'] as $field => $value) {
    $transport->badDiagnostic = [$field => $value];
    managerReject(fn () => $diagnostics->negotiate($profile, $task), 'Candidate rejects a mismatched diagnostic ' . $field . '.');
}
$transport->badDiagnostic = [];
managerAssert($managerStore->read('ai_provider')->revision() === 0 && $managerStore->read('ai_task_routing')->revision() === 0,
    'Signer settings, catalog registration and failed proofs never rewrite existing provider profiles or task assignments.');
$baseKey = 'addon.oj_ai_dashboard.student_submission_assessment';
$manager->save(array_replace($setup, ['task_map' => [$baseKey => '']]), $manager->snapshot()->revision());
$dashboardTasks = new \CodingPanda\OjPlatform\Kernel\Addon\AddonAiTaskContributions();
$dashboardTasks->add(new \CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskDefinitionV1($baseKey, '합성 학생 평가', 'assessment.v1', 'addon_payload'));
$dashboardCatalog = new \CodingPanda\OjPlatform\Modules\Settings\Application\AiManagerTaskCatalog(
    new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderCatalog($dashboardTasks));
$rawMap = $manager->signingConfig($profile)['task_map'];
$displayMap = $manager->publicStatus()['task_map'];
managerAssert($rawMap === $displayMap && $dashboardCatalog->payload($rawMap) === $dashboardCatalog->payload($displayMap),
    'A disabled parent has exactly the same signed, diagnostic and public catalog.');
managerAssert(count(array_filter($dashboardCatalog->entries($displayMap), static fn ($entry) => $entry['task_key'] === $baseKey && !$entry['enabled'])) === 3,
    'Legacy child defaults cannot re-enable any operation under an explicitly disabled parent.');
$dashboardSigner = new AiManagerSigner($manager, $scope, $dashboardCatalog);
$dashboardHttp = new AiHttpJson($transport, null, $dashboardSigner);
$dashboardDiagnostics = new AiManagerDiagnostics($manager, $scope, $dashboardHttp, $dashboardCatalog);
managerAssert($dashboardDiagnostics->negotiate($profile, $task)['signature_verified'],
    'Disabling an addon parent never breaks diagnostics for an unrelated enabled task.');
$manager->save(array_diff_key($setup, ['task_map' => true]), $manager->snapshot()->revision());
managerAssert(($manager->publicStatus()['task_map'][$baseKey] ?? null) === '', 'Saving without mapping fields does not reactivate a disabled parent.');

if (($argv[1] ?? '') === '--render' && isset($argv[2])) {
    $urls = new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider {
        public function actionUrl(): string { return '/oj-action'; }
        public function ajaxUrl(): string { return '/oj-ajax'; }
    };
    $security = new class implements \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity {
        public function hiddenFields(string $actionKey): string { return '<input type="hidden" name="action" value="' . $actionKey . '">'; }
        public function verify(string $actionKey, \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest $request): bool { return true; }
    };
    $html = \CodingPanda\OjPlatform\Modules\Settings\Presentation\Console\AiManagerSettingsView::render($manager,
        new \CodingPanda\OjPlatform\Modules\Settings\Application\AiProviderCatalog(), $urls, $security);
    managerAssert(!str_contains($html, 'private_key') && !str_contains($html, 'subject_key') && !str_contains($html, 'synthetic-only'), 'Rendered controls contain only public signer configuration.');
    $css = file_get_contents($pluginRoot . '/resources/ui/css/oj-ui-system.css');
    file_put_contents($argv[2], '<!doctype html><html lang="ko"><meta charset="UTF-8"><meta name="viewport" content="width=device-width,initial-scale=1"><title>AI Manager 설정 검증</title><style>' . $css . '</style><body class="ojp-app"><main class="ojp-shell"><h1>공통 AI 연결</h1>' . $html . '</main></body></html>');
}

echo 'AI Manager signing and connection tests passed: ' . $GLOBALS['managerChecks'] . " checks.\n";
