<?php

declare(strict_types=1);

/** CLI-only cross-language fixture. Input and keys are synthetic; no network is used. */
if (PHP_SAPI !== 'cli') { exit(1); }
require_once dirname(__DIR__, 2) . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register(dirname(__DIR__, 2));

use CodingPanda\OjPlatform\Modules\Settings\Contract\{SettingsManager, SettingsSnapshot, SecretReference, SecretVault, AiHttpTransport, AiHttpResponse};
use CodingPanda\OjPlatform\Modules\Settings\Application\{AiManagerSettingsService, AiManagerRequestScope, AiManagerSigner, AiManagerDiagnostics, AiManagerTaskCatalog, AiProviderCatalog};
use CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai\{AiHttpJson, OpenAiCompatibleClient};
use CodingPanda\OjPlatform\Modules\Settings\Domain\AiProviderProfile;
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;

$store = new class implements SettingsManager {
    private array $values = [];
    public function read(string $key, mixed $default = null): SettingsSnapshot { return $this->values[$key] ?? new SettingsSnapshot(0, $default); }
    public function save(string $key, mixed $value, int $expectedRevision): SettingsSnapshot {
        if ($this->read($key)->revision() !== $expectedRevision) { throw new DomainException('conflict'); }
        return $this->values[$key] = new SettingsSnapshot($expectedRevision + 1, $value);
    }
};
$vault = new class implements SecretVault {
    private array $values = [];
    public function store(mixed $value): SecretReference { $ref = new SecretReference('secret:v2:12345678-1234-4234-8234-' . bin2hex(random_bytes(6))); $this->values[$ref->value()] = $value; return $ref; }
    public function reveal(SecretReference $reference): mixed { return $this->values[$reference->value()]; }
    public function discard(SecretReference $reference): void { unset($this->values[$reference->value()]); }
};
$manager = new AiManagerSettingsService($store, $vault);
$clientId = '12345678-1234-4234-8234-123456789abc';
$manager->save(['enabled' => true, 'origin' => 'https://ai.example.com', 'issuer' => 'interop-oj', 'client_key_id' => $clientId], 0);
$scope = new AiManagerRequestScope();
$scope->configure(static fn (?int $actor): array => ['actor_id' => $actor, 'role' => 'teacher', 'course_ids' => ['group:15']]);
$addonTasks = new \CodingPanda\OjPlatform\Kernel\Addon\AddonAiTaskContributions();
$addonTasks->add(new \CodingPanda\OjPlatform\AddonApi\V1\AddonAiTaskDefinitionV1(
    'addon.oj_ai_dashboard.student_submission_assessment', '합성 제출 평가', 'interop-v1', 'addon_payload'));
$transport = new class implements AiHttpTransport {
    public array $record = [];
    public array $catalog = [];
    public function request(string $method, string $url, array $headers, ?string $body, int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps): AiHttpResponse {
        $this->record = ['method' => $method, 'path' => parse_url($url, PHP_URL_PATH), 'body' => $body, 'delegation' => $headers['X-OJ-Delegation']];
        if (str_ends_with($url, '/v1/task-catalog')) {
            $this->catalog = ['body' => $body, 'delegation' => $headers['X-OJ-Delegation']];
            $input = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
            return new AiHttpResponse(200, [], json_encode(['registered' => true, 'protocol_version' => 1,
                'catalog_hash' => $input['catalog_hash'], 'task_count' => count($input['tasks'])]), 1);
        }
        if (str_ends_with($url, '/v1/connection-test')) {
            $input = json_decode($body, true, 16, JSON_THROW_ON_ERROR);
            $claimToken = explode('.', $headers['X-OJ-Delegation'])[0];
            $claims = json_decode(base64_decode(strtr($claimToken, '-_', '+/') . str_repeat('=', (4 - strlen($claimToken) % 4) % 4)), true, 32, JSON_THROW_ON_ERROR);
            return new AiHttpResponse(200, [], json_encode(['connected' => true, 'nonce' => $input['nonce'], 'model' => $input['model'],
                'role' => 'teacher', 'task' => 'addon.oj_ai_dashboard.student_submission_assessment:score', 'task_catalog_protocol' => 1,
                'task_category' => $claims['task_category'], 'task_contract' => $claims['task_contract'], 'catalog_hash' => $claims['catalog_hash'], 'operation' => $claims['operation'],
                'issuer' => 'interop-oj', 'generation_performed' => false,
                'capabilities' => ['protocol_version' => 1, 'model' => $input['model'], 'model_limits_applied' => true,
                    'runtime_limits_applied' => true, 'configuration_compatible' => true, 'max_output_tokens' => 400,
                    'max_context_tokens' => 8192, 'configured_context_tokens' => 8192]], JSON_THROW_ON_ERROR), 1);
        }
        return new AiHttpResponse(200, [], '{"choices":[{"message":{"content":"{\"score\":1}"}}]}', 1);
    }
};
$http = new AiHttpJson($transport, null, new AiManagerSigner($manager, $scope, new AiManagerTaskCatalog(new AiProviderCatalog($addonTasks))));
$profile = AiProviderProfile::tested('interop', 'Interop', 'openai_compatible_gateway', 'https://ai.example.com', 'bearer',
    'ojai_' . $clientId . '.synthetic-only', 'interop-model', 'r1', ['addon.oj_ai_dashboard.student_submission_assessment'], true, 30, ['203.0.113.10']);
$incoming = json_decode(stream_get_contents(STDIN), true, 16, JSON_THROW_ON_ERROR);
$diagnostic = ($incoming['mode'] ?? '') === 'diagnostic';
$images = $incoming['images'] ?? [];
if (!$diagnostic && count($images) !== 2) { throw new InvalidArgumentException('Supply exactly two synthetic image records.'); }
$input = ['operation' => 'score', 'questions' => [['id' => 'q1', 'text' => '첫 그림의 조건과 학생 설명을 함께 평가'], ['id' => 'q2', 'text' => '두 번째 답안의 근거 확인']],
    'rubric' => ['criterion' => '설명과 그림의 일치'], 'output_contract' => ['json_schema' => ['type' => 'object', 'properties' => ['score' => ['type' => 'integer']], 'required' => ['score'], 'additionalProperties' => false]]];
$request = new AiTaskRequest('addon.oj_ai_dashboard.student_submission_assessment', 'interop-v1', $input, $images, 7);
if ($diagnostic) {
    (new AiManagerDiagnostics($manager, $scope, $http, new AiManagerTaskCatalog(new AiProviderCatalog($addonTasks))))->negotiate($profile, $request);
} else {
    $scope->run($request, fn () => (new OpenAiCompatibleClient($http))->generate($profile,
        [['role' => 'user', 'content' => json_encode($input, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), 'images' => $request->images()]], 512));
}
echo json_encode($transport->record + ['catalog' => $transport->catalog, 'public_key' => $manager->publicStatus()['public_key'], 'issuer' => 'interop-oj', 'client_key_id' => $clientId], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
