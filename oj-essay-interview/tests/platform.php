<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAiTaskRequestV1, AddonCapabilityKeyV1, AddonPageRequestV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AddonAiTaskContributions, AddonManifestValidator, AddonNamespaceLedger,
    AddonRegistrationGateway, CoreContributionSnapshot, CoreContributionSnapshotProvider};
use CodingPanda\OjPlatform\Kernel\Autoloader;
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\Settings\Application\AiTaskPromptFactory;
use CodingPanda\OjPlatform\Modules\Settings\Contract\{AiHttpResponse, AiHttpTransport};
use CodingPanda\OjPlatform\Modules\Settings\Domain\{AiProviderProfile, AiStructuredOutput};
use CodingPanda\OjPlatform\Modules\Settings\Infrastructure\Ai\{AiHttpJson, OllamaClient, OpenAiCompatibleClient};
use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
use OJ\EssayInterview\Core\Plugin;
use OJ\EssayInterview\InterviewAI;
use OJ\EssayInterview\Rest;

$root = dirname(__DIR__);
$platform = dirname($root) . '/oj-platform';
if (!is_file($platform . '/src/Kernel/Autoloader.php')) {
    $platform = dirname($root) . '/oj-integration-rebuild/oj-platform';
}
require $platform . '/src/Kernel/Autoloader.php';
Autoloader::register($platform);

// Capture WordPress boot callbacks; registration and validation below use the platform itself.
define('ABSPATH', __DIR__ . '/');
function add_action(string $hook, callable $callback): void { $GLOBALS['hooks'][$hook] = $callback; }
function add_filter(string $hook, callable $callback): void { $GLOBALS['hooks'][$hook] = $callback; }
function register_activation_hook(string $file, callable $callback): void { $GLOBALS['hooks']['activate'] = $callback; }
function rest_url(string $path): string { return '/wp-json/' . $path; }
function wp_create_nonce(string $action): string { return $action === 'wp_rest' ? 'test-nonce' : ''; }
function get_current_user_id(): int { return 27; }
function wp_json_encode(mixed $value): string { return json_encode($value, JSON_THROW_ON_ERROR); }
function esc_attr(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
function check(bool $success, string $message): void {
    if (!$success) { throw new RuntimeException($message); }
}
require $root . '/oj-essay-interview.php';
$gateway = new AddonRegistrationGateway('1.17.0', new class implements ErrorReporter {
    public function report(Throwable $error): void { throw $error; }
});
($GLOBALS['hooks']['oj_platform_register_addons'])($gateway);
$candidates = $gateway->close();
$core = new class implements CoreContributionSnapshotProvider {
    public function snapshot(): CoreContributionSnapshot {
        return new CoreContributionSnapshot([], [], [], ['classes'], ['classes'], [], [], []);
    }
};
$ledger = new class implements AddonNamespaceLedger {
    private array $owners = [];
    public function ownerOf(string $namespace): string { return $this->owners[$namespace] ?? ''; }
    public function bind(string $namespace, string $addonId): void { $this->owners[$namespace] = $addonId; }
};
$incompatible = (new AddonManifestValidator('2.17.7', '1.17.0', $core, $ledger))->validate($candidates);
check(count($incompatible) === 1 && !$incompatible[0]->isAccepted()
    && $incompatible[0]->code() === 'addon_platform_incompatible', 'Older platform must be rejected');
$apiIncompatible = (new AddonManifestValidator('2.18.0', '1.16.0', $core, $ledger))->validate($candidates);
check(count($apiIncompatible) === 1 && !$apiIncompatible[0]->isAccepted() && $apiIncompatible[0]->code() === 'addon_api_incompatible', 'The new participation API is required');
$entries = (new AddonManifestValidator('2.18.0', '1.17.0', $core, $ledger))->validate($candidates);
check(count($entries) === 1 && $entries[0]->isAccepted(), 'Catalog acceptance: ' . ($entries[0]->code() ?? 'no entry'));
$manifest = $entries[0]->manifest();
check($manifest->namespace() === 'oj_essay_interview' && is_callable($entries[0]->onReadyCallback()), 'Runtime registration');
$bundle = $manifest->assetBundles()[0];
check($bundle->styles() === ['assets/app.css'] && $bundle->scripts() === ['assets/workflow.js', 'assets/teacher.js', 'assets/app.js'], 'Assets must ship with both pages');
$learner = ($GLOBALS['hooks']['oj_platform_unprivileged_addon_capabilities'])([]);
check($learner === [AddonCapabilityKeyV1::wordpress(Plugin::LEARN)], 'Only learner scope can be unprivileged');
$pages = [[$manifest->consolePages()[0], true], [$manifest->publicPages()[0], false]];
foreach ($pages as [$page, $teacher]) {
    check($page->assetBundles() === [$bundle->key()], 'Page must load app bundle');
    check($page->capability() === ($teacher ? Plugin::TEACH : Plugin::LEARN), 'Separate actor capabilities');
    $request = new AddonPageRequestV1($page->key(), get_current_user_id(), [], [], 'ko_KR', 'essay-test');
    $response = $page->handler()->handle($request);
    check($response->kind() === 'html' && $response->status() === 200 && $response->supportsDarkMode(), 'Page response');
    check(preg_match('/data-config="([^"]+)"/', $response->body(), $match) === 1, 'Page config exists');
    $config = json_decode(htmlspecialchars_decode($match[1], ENT_QUOTES), true, flags: JSON_THROW_ON_ERROR);
    check($config['teacher'] === $teacher && $config['student'] === !$teacher, 'Page render scope');
    check($config['api'] === rest_url(Rest::NS . '/') && $config['nonce'] === 'test-nonce' && $config['userId'] === 27, 'REST binding');
    $header = preg_match('/<header\b[^>]*class="[^"]*\bojp-workspace__header\b[^"]*"[^>]*data-ojei-header\b/', $response->body()) === 1;
    check($teacher ? $header && str_contains($response->body(), '<h1 data-ojei-title>논술 문답 평가</h1>')
        && str_contains($response->body(), 'class="ojp-workspace__actions"') : !$header, 'Teacher console starts with the platform page header');
    check($response->layout() === ($teacher ? 'standard' : 'wide'), 'Assessment list uses the standard width');
    if ($teacher) {
        $item = $page->handler()->handle(new AddonPageRequestV1($page->key(), 27, [], ['assignment_id' => '5', 'step' => 'grading'], 'ko_KR', 'essay-item'));
        check($item->layout() === 'standard', 'Opening an assessment or grading never widens the teacher shell');
        // D-015: the old ?essay_width=wide switch is gone; only the platform width button widens the console.
        foreach ([[], ['assignment_id'=>'5','step'=>'report']] as $q) {
            $old=$page->handler()->handle(new AddonPageRequestV1($page->key(),27,[],$q+['essay_width'=>'wide'],'ko_KR','essay-width'));
            check($old->layout()==='standard' && !str_contains($old->body(),'essay_width'),'Legacy width parameter is ignored');
        }
    }
}
check($manifest->consoleMenus()[0]->anchor() === 'classes' && $manifest->publicMenus()[0]->parent() === 'classes', 'Menus belong to class tools');

// Exercise both platform payload limits with 12 full-length supplementary Unicode answers.
$task = $manifest->aiTasks()[0];
$transcript = [];
for ($i = 1; $i <= 12; ++$i) {
    $transcript[] = ['role'=>'assistant', 'text'=>str_repeat('?', 3200)];
    $transcript[] = ['role'=>'student', 'answer'=>$i, 'text'=>str_repeat('🌱', 6000)];
}
$limits = [];
for ($i = 1; $i <= 8; ++$i) {
    $levels = [];
    foreach (range(1, 10) as $score) {
        $levels[] = ['score'=>$score, 'description'=>str_repeat('🌱', 500)];
    }
    $limits[] = ['id'=>$i, 'label'=>str_repeat('🌱', 119) . $i, 'max'=>10, 'unobservedScore'=>1, 'levels'=>$levels];
}
$input = ['topic'=>str_repeat('🌱', 2000), 'material'=>str_repeat('🌱', 24000), 'criteria'=>$limits,
    'transcript'=>$transcript, 'limit'=>12, 'mode'=>'grade'];
$modeGuide = new ReflectionMethod(InterviewAI::class, 'modeGuide');
$input['modeGuide'] = $modeGuide->invoke(null, $input);
$answerTexts = array_column(array_filter($transcript, static fn ($line) => $line['role'] === 'student'), 'text', 'answer');
$passages = (new ReflectionMethod(InterviewAI::class, 'evidencePassages'))->invoke(null, $answerTexts);
$input['evidenceRefs'] = (new ReflectionMethod(InterviewAI::class, 'evidenceAnchors'))->invoke(null, $passages);
check(count($input['evidenceRefs']) === 180 && isset($input['evidenceRefs']['12.15']), 'Maximum transcripts retain selectable evidence from the last answer');
$schema = (new ReflectionMethod(InterviewAI::class, 'responseSchema'))->invoke(null, $input);
$input['output_contract'] = ['json_schema' => $schema];
$sdkRequest = new AddonAiTaskRequestV1(InterviewAI::TASK_KEY, $task->inputContractVersion(), 27, 'test-interview', $input);
$request = new AiTaskRequest($sdkRequest->taskKey(), $sdkRequest->contractVersion(), $sdkRequest->input());
$tasks = new AddonAiTaskContributions();
$tasks->add($task);
$messages = (new AiTaskPromptFactory($tasks))->messages($request);
check(array_column($messages, 'role') === ['system','system','user'], 'Provider message roles');
check($messages[1]['content'] === $task->instruction()->content(), 'Registered system instruction');
check(json_decode($messages[2]['content'], true, flags: JSON_THROW_ON_ERROR)['input'] === $input, 'Whole transcript in provider input');

// Mock only HTTP. The shipped provider client serializes the request and normalizes the model response.
$transport = new class implements AiHttpTransport {
    public array $body;
    public array $reply;
    public function request(string $method, string $url, array $headers, ?string $body,
        int $connectTimeoutSeconds, int $timeoutSeconds, array $expectedResolvedIps): AiHttpResponse {
        $this->body = json_decode($body, true, flags: JSON_THROW_ON_ERROR);
        $message = ['content'=>json_encode($this->reply, JSON_THROW_ON_ERROR)];
        $reply = str_ends_with($url, '/api/chat') ? ['done'=>true, 'message'=>$message] : ['choices'=>[['message'=>$message]]];
        return new AiHttpResponse(200, [], json_encode($reply, JSON_THROW_ON_ERROR), 1);
    }
};
$transport->reply = ['items'=>array_map(static fn (array $row): array =>
    ['criterion'=>$row['id'], 'score'=>10, 'evidenceRef'=>'1.1'], $limits),
    'topRequirements'=>array_fill_keys(array_map(static fn (array $row): string => 'c' . $row['id'], $limits), [])];
$profile = new AiProviderProfile('test', '테스트', 'openai_compatible', 'https://example.test', 'bearer',
    'test-only', 'test-model', 'v1', [InterviewAI::TASK_KEY], false, 30, ['192.0.2.1'], str_repeat('a', 64));
$normalized = (new OpenAiCompatibleClient(new AiHttpJson($transport)))->generate($profile, $messages, 2048);
check($transport->body['messages'] === $messages && $normalized === $transport->reply, 'Actual provider output shape');
$ollamaProfile = new AiProviderProfile('test', '테스트', 'ollama', 'https://example.test', 'bearer',
    'test-only', 'test-model', 'v1', [InterviewAI::TASK_KEY], false, 60, ['192.0.2.1'], str_repeat('a', 64));
$wireSchema = AiStructuredOutput::fromInput($request->input());
check($wireSchema === $schema, 'The rubric-specific schema survives both gateway envelopes at maximum input size');
$ollama = (new OllamaClient(new AiHttpJson($transport)))->generateStructured($ollamaProfile, $messages, 1200, $wireSchema, []);
check($transport->body['format'] === $schema && $transport->body['options']['num_predict'] === 1200
    && $transport->body['messages'][1] === $messages[1] && $ollama === $normalized,
    'Native Ollama format and trusted addon instruction reach the provider together');

$followInput = ['mode'=>'question', 'topic'=>'사진을 어디에 게시하겠어요?', 'material'=>'',
    'criteria'=>[['id'=>1, 'label'=>'공유 판단', 'max'=>2, 'levels'=>[
        ['score'=>0, 'description'=>'공유 범위를 설명하지 못함'], ['score'=>2, 'description'=>'공유 범위를 고려해 행동을 정함'],
    ], 'unobservedScore'=>0]], 'requiredCriteria'=>[1], 'questions'=>['choose_action'=>'행동 선택'],
    'transcript'=>[['role'=>'assistant', 'text'=>'사진을 어디에 게시하겠어요?'],
        ['role'=>'student', 'answer'=>1, 'text'=>'다른 곳에도 올릴래요.']], 'limit'=>3];
$followInput['modeGuide'] = $modeGuide->invoke(null, $followInput);
$followSchema = (new ReflectionMethod(InterviewAI::class, 'responseSchema'))->invoke(null, $followInput);
$followInput['output_contract'] = ['json_schema'=>$followSchema];
$followRequest = new AiTaskRequest(InterviewAI::TASK_KEY, $task->inputContractVersion(), $followInput);
$followMessages = (new AiTaskPromptFactory($tasks))->messages($followRequest);
$transport->reply = ['question'=>'choose_action', 'criterion'=>1, 'score'=>2, 'materialQuote'=>'', 'aim'=>'application',
    'demonstrated'=>'choice', 'gap'=>'audience'];
$reply = (new OllamaClient(new AiHttpJson($transport)))->generateStructured($ollamaProfile, $followMessages, 1200,
    AiStructuredOutput::fromInput($followRequest->input()), []);
$sentPlan = $transport->body['format']['anyOf'][0];
check(in_array('demonstrated', $sentPlan['required'], true) && in_array('gap', $sentPlan['required'], true)
    && in_array('audience', $sentPlan['properties']['gap']['enum'], true) && $reply === $transport->reply,
    'Native Ollama follow-up format can express both what the learner showed and what needs to be clarified');

$audit = $input;
unset($audit['limit'], $audit['output_contract']);
$audit['mode'] = 'verify_grade';
$audit['modeGuide'] = $modeGuide->invoke(null, $audit);
$audit['checks'] = array_map(static fn (array $row): array => ['criterion' => $row['id'], 'description' => $row['levels'][2]['description'],
    'score' => 3, 'answer' => 12, 'studentQuote' => $passages['12.15']], $audit['criteria']);
$auditSchema = (new ReflectionMethod(InterviewAI::class, 'responseSchema'))->invoke(null, $audit);
$audit['output_contract'] = ['json_schema' => $auditSchema];
$sdkAudit = new AddonAiTaskRequestV1(InterviewAI::TASK_KEY, $task->inputContractVersion(), 27, 'test-grade-review', $audit);
$auditRequest = new AiTaskRequest($sdkAudit->taskKey(), $sdkAudit->contractVersion(), $sdkAudit->input());
$auditMessages = (new AiTaskPromptFactory($tasks))->messages($auditRequest);
$auditWire = AiStructuredOutput::fromInput($auditRequest->input());
$transport->reply = ['checks'=>array_map(static fn (array $row): array =>
    ['criterion'=>$row['id'], 'verdict'=>'contradicted', 'evidenceRef'=>'12.15'], $audit['criteria'])];
$auditReply = (new OllamaClient(new AiHttpJson($transport)))->generateStructured($ollamaProfile, $auditMessages, 1200, $auditWire, []);
check($auditWire === $auditSchema && $transport->body['format'] === $auditSchema && $auditReply === $transport->reply,
    'Independent rubric review at full input size can reject a contrary statement and return an exact last-answer reference');
$probeInput = $input;
$probeInput['mode'] = 'core_probe';
$probeInput['checks'] = [];
foreach (range(1, 12) as $id) {
    $probeInput['checks']['q' . $id] = ['criterion' => $limits[($id - 1) % 8]['label'],
        'question' => str_repeat('🌱', 500), 'followUp' => str_repeat('🌱', 500)];
}
$probeInput['modeGuide'] = $modeGuide->invoke(null, $probeInput);
$probeSchema = (new ReflectionMethod(InterviewAI::class, 'responseSchema'))->invoke(null, $probeInput);
$probeInput['output_contract'] = ['json_schema' => $probeSchema];
$wireRequest = new AddonAiTaskRequestV1(InterviewAI::TASK_KEY, $task->inputContractVersion(), 27, 'test-common-probe', $probeInput);
$probeRequest = new AiTaskRequest($wireRequest->taskKey(), $wireRequest->contractVersion(), $wireRequest->input());
check(AiStructuredOutput::fromInput($probeRequest->input()) === $probeSchema
    && $probeSchema['required'] === array_keys($probeInput['checks']) && in_array('12.15', $probeSchema['properties']['q12']['enum'], true),
    'All twelve teacher probes and maximum-length school materials fit the real provider envelope with the original answer references');
echo "Platform manifest, pages, assets, scopes and provider wire contract OK\n";
