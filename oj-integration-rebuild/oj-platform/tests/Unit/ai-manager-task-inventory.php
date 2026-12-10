<?php

declare(strict_types=1);

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAiTaskDefinitionV1, AddonAiTaskRequestV1, AddonManifestBuilderV1};
use CodingPanda\OjPlatform\Kernel\Addon\{AddonAiTaskContributions, AddonAiTaskContributor, AddonAiTaskRuntimeGateway, AddonCorrelationIdFactory, AddonManifestValidator, AddonNamespaceLedger, AddonRegistrationGateway, CoreContributionSnapshot, CoreContributionSnapshotProvider};
use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\Settings\Application\{AiManagerTaskCatalog, AiProviderCatalog, AiProviderSettingsService};
use CodingPanda\OjPlatform\Shared\Ai\{ActorAiAccessPolicy, AiTaskAssignmentSnapshot, AiTaskRequest, AiTaskResponse, AiTaskRouter};

// Standalone, offline inventory: load declarations, never plugin boot/onReady or WP.
$platform = dirname(__DIR__, 2);
$root = dirname($platform, 2);
define('ABSPATH', __DIR__ . '/synthetic-wordpress/');
function __(string $text, string $domain = ''): string { return $text; }
require_once $platform . '/src/Kernel/Autoloader.php';
\CodingPanda\OjPlatform\Kernel\Autoloader::register($platform);

$checks = 0;
function inventoryCheck(bool $ok, string $message): void
{
    ++$GLOBALS['checks'];
    if (!$ok) { throw new RuntimeException($message); }
}

function inventorySet(array $actual, array $expected, string $message): void
{
    sort($actual, SORT_STRING);
    sort($expected, SORT_STRING);
    inventoryCheck($actual === $expected, $message . ': ' . json_encode([
        'missing' => array_values(array_diff($expected, $actual)),
        'extra' => array_values(array_diff($actual, $expected)),
    ], JSON_THROW_ON_ERROR));
}

function inventoryDenied(callable $call, string $message): void
{
    try { $call(); } catch (DomainException) { inventoryCheck(true, $message); return; }
    inventoryCheck(false, $message);
}

/** Significant PHP tokens only: comments, docblocks and arbitrary string content are not code. */
function inventoryTokens(string $source): array
{
    return array_values(array_filter(PhpToken::tokenize($source, TOKEN_PARSE),
        static fn (PhpToken $token): bool => !in_array($token->id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
}

function inventoryLiteral(?PhpToken $token): ?string
{
    if ($token?->id !== T_CONSTANT_ENCAPSED_STRING) { return null; }
    $body = substr($token->text, 1, -1);
    return $token->text[0] === "'" ? str_replace(["\\\\", "\\'"], ["\\", "'"], $body) : stripcslashes($body);
}

function inventoryBasename(string $name): string
{
    $parts = explode('\\', $name);
    return end($parts);
}

function inventoryVersion(string $file, string $constant): string
{
    $tokens = inventoryTokens(file_get_contents($file));
    foreach ($tokens as $i => $token) {
        if ($token->id === T_STRING && $token->text === 'define' && ($tokens[$i + 1]->text ?? '') === '('
            && inventoryLiteral($tokens[$i + 2] ?? null) === $constant && ($tokens[$i + 3]->text ?? '') === ',') {
            $version = inventoryLiteral($tokens[$i + 4] ?? null);
            if ($version !== null) { return $version; }
        }
    }
    throw new RuntimeException('No literal production version declaration: ' . $constant);
}

/** Identify AI contracts/calls structurally, not text mentioning an AI task. */
function inventoryAiSignals(array $tokens): array
{
    $signals = [];
    foreach ($tokens as $i => $token) {
        $name = inventoryBasename($token->text);
        if (in_array($token->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)
            && in_array($name, ['AddonAiTaskDefinitionV1', 'AddonAiTaskRequestV1', 'AiTaskRequest'], true)) {
            $signals[] = $name . ':' . $token->line;
        }
        if ($token->id === T_STRING && in_array($token->text, ['aiTask', 'aiTasks', 'ai_tasks'], true)
            && in_array($tokens[$i - 1]->id ?? null, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON], true)
            && ($tokens[$i + 1]->text ?? '') === '(') {
            $signals[] = $token->text . ':' . $token->line;
        }
    }
    return $signals;
}

/** Production PHP in each release source, excluding tests, dependencies and build tools. */
function inventorySourceFiles(string $directory): array
{
    $skip = ['tests', 'vendor', 'node_modules', '.git', 'docs', 'tools', 'scripts', 'dist', '_notes',
        '.venv', '.cache', '.pytest_cache', '.phpunit.cache', 'build', 'tmp', 'assets', 'resources',
        'playground-src', 'realtime-server', 'game-server', 'runner'];
    $filter = new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($directory,
        FilesystemIterator::SKIP_DOTS), static fn (SplFileInfo $file): bool => !$file->isDir() || !in_array($file->getFilename(), $skip, true));
    $files = [];
    foreach (new RecursiveIteratorIterator($filter) as $file) {
        if ($file->isFile() && strtolower($file->getExtension()) === 'php') { $files[] = $file->getPathname(); }
    }
    sort($files, SORT_STRING);
    return $files;
}

/** Ask literals everywhere; legacy direct mode enumeration only in InterviewAI, not UI engine modes. */
function inventoryEssayModes(array $tokens, bool $legacy): array
{
    $modes = [];
    foreach ($tokens as $i => $token) {
        if ($token->id === T_STRING && $token->text === 'ask'
            && ($tokens[$i - 1]->id ?? null) === T_DOUBLE_COLON && ($tokens[$i + 1]->text ?? '') === '(') {
            $mode = inventoryLiteral($tokens[$i + 2] ?? null);
            inventoryCheck($mode !== null, 'Every essay ask call must expose its mode to inventory: line ' . $token->line);
            $modes[] = $mode;
        }
        if (!$legacy) { continue; }
        if (inventoryLiteral($token) === 'mode' && ($tokens[$i + 1]->id ?? null) === T_DOUBLE_ARROW) {
            $mode = inventoryLiteral($tokens[$i + 2] ?? null);
            if ($mode !== null) { $modes[] = $mode; }
        }
        if ($token->id === T_VARIABLE && $token->text === '$mode'
            && in_array($tokens[$i + 1]->id ?? null, [T_IS_IDENTICAL, T_IS_NOT_IDENTICAL, T_IS_EQUAL, T_IS_NOT_EQUAL], true)) {
            $mode = inventoryLiteral($tokens[$i + 2] ?? null);
            if ($mode !== null) { $modes[] = $mode; }
        }
    }
    return array_values(array_unique($modes));
}

inventoryCheck(inventoryAiSignals(inventoryTokens('<?php /* new AddonAiTaskDefinitionV1(); */ $text = "aiTasks()";')) === [],
    'Scanner must ignore comments and strings.');
inventoryCheck(inventoryAiSignals(inventoryTokens('<?php new \\Vendor\\AddonAiTaskRequestV1();')) !== [],
    'Scanner detects a new qualified AI consumer.');
inventorySet(inventoryEssayModes(inventoryTokens('<?php InterviewAI::ask("new_mode", [], []);'), false), ['new_mode'],
    'Scanner detects a newly added ask mode.');
inventorySet(inventoryEssayModes(inventoryTokens('<?php if ($mode === "legacy_mode") {}'), true), ['legacy_mode'],
    'Scanner detects a direct legacy mode comparison.');

$registry = json_decode(file_get_contents($root . '/_release-kit/plugins.json'), true, flags: JSON_THROW_ON_ERROR);
$expectedCounts = ['oj-ai-dashboard' => 4, 'oj-ml-playgrounds' => 3, 'oj-primm' => 2,
    'oj-code-lab' => 1, 'oj-physical-computing' => 1, 'oj-essay-interview' => 1];
$sources = [];
$detected = [];
$sourceTokens = [];
$scannedFiles = 0;
foreach ($registry['plugins'] as $plugin) {
    // These are alternative core products, not installed addons of this core.
    if (in_array($plugin['id'], ['oj-platform', 'oj-platform-judge0', 'oj-platform-standalone'], true)
        || strtolower(pathinfo($plugin['mainFile'], PATHINFO_EXTENSION)) !== 'php') { continue; }
    $directory = $root . '/' . $plugin['source'];
    inventoryCheck(is_dir($directory), 'Registered release source exists: ' . $plugin['id']);
    $sources[$plugin['id']] = $plugin;
    foreach (inventorySourceFiles($directory) as $file) {
        ++$scannedFiles;
        $tokens = inventoryTokens(file_get_contents($file));
        if (inventoryAiSignals($tokens) !== []) { $detected[$plugin['id']][] = substr($file, strlen($directory) + 1); }
        if ($plugin['id'] === 'oj-essay-interview') { $sourceTokens[$file] = $tokens; }
    }
}
inventorySet(array_keys($detected), array_keys($expectedCounts),
    'Every AI-producing release addon needs an actual builder/factory loader; detected=' . json_encode($detected, JSON_THROW_ON_ERROR));

foreach ($expectedCounts as $id => $_) {
    $plugin = $sources[$id];
    $directory = $root . '/' . $plugin['source'] . '/';
    $prefix = strtoupper(str_replace('-', '_', $id));
    $version = inventoryVersion($directory . $plugin['mainFile'], $prefix . '_VERSION');
    foreach (['_VERSION' => $version, '_FILE' => $directory . $plugin['mainFile'],
        '_DIR' => $directory, '_PATH' => $directory, '_URL' => 'https://example.test/plugins/' . $id . '/'] as $suffix => $value) {
        define($prefix . $suffix, $value);
    }
    require_once $directory . 'src/Core/Autoloader.php';
}
(new \OJAI\Dashboard\Core\Autoloader(OJ_AI_DASHBOARD_DIR . 'src'))->register();
(new \OJML\Playgrounds\Core\Autoloader(OJ_ML_PLAYGROUNDS_DIR . 'src'))->register();
\OjPrimm\Core\Autoloader::register();
\OjCodeLab\Core\Autoloader::register();
\OjPhysicalComputing\Core\Autoloader::register();
\OJ\EssayInterview\Core\Autoloader::register();

$gateway = new AddonRegistrationGateway('1.17.0', new class implements ErrorReporter {
    public function report(Throwable $error): void { throw $error; }
});
// Dashboard's full builder needs unrelated page services. Invoke its actual contract factory.
$gateway->register('oj-ai-dashboard', static function (AddonManifestBuilderV1 $builder): void {
    $builder->manifest('oj_ai_dashboard', OJ_AI_DASHBOARD_VERSION, OJ_AI_DASHBOARD_FILE,
        \OJAI\Dashboard\Platform\Addon_Integration::PLATFORM_RANGE,
        \OJAI\Dashboard\Platform\Addon_Integration::ADDON_API_RANGE, 'Dashboard inventory', 'inventory/dashboard');
    foreach ((new ReflectionMethod(\OJAI\Dashboard\Platform\Addon_Manifest::class, 'ai_tasks'))->invoke(null) as $definition) {
        $builder->aiTask($definition);
    }
});
$gateway->register('oj-ml-playgrounds', static function (AddonManifestBuilderV1 $builder): void {
    \OJML\Playgrounds\Platform\Addon_Manifest::build($builder, new \OJML\Playgrounds\Platform\Addon_Runtime_Bridge());
});
\OjPrimm\Addon\Registration::build($gateway);
\OjCodeLab\Addon\Oj_Platform_Registration::build($gateway);
\OjPhysicalComputing\Addon\Registration::build($gateway);
\OJ\EssayInterview\Core\Plugin::register($gateway);
$candidates = $gateway->close();

$core = new class implements CoreContributionSnapshotProvider {
    public function snapshot(): CoreContributionSnapshot
    {
        return new CoreContributionSnapshot([], [], [], ['learning_support', 'practice', 'operations', 'classes'],
            ['learning_support', 'practice', 'operations', 'classes'], [], [], AiProviderCatalog::TASK_TYPES);
    }
};
$ledger = new class implements AddonNamespaceLedger {
    private array $owners = [];
    public function ownerOf(string $namespace): string { return $this->owners[$namespace] ?? ''; }
    public function bind(string $namespace, string $addonId): void { $this->owners[$namespace] = $addonId; }
};
$version = inventoryVersion($platform . '/oj-platform.php', 'OJ_PLATFORM_VERSION');
$validator = new AddonManifestValidator($version, '1.17.0', $core, $ledger);
$accepted = $validator->validate($candidates);
$manifests = [];
$definitions = [];
foreach ($accepted as $entry) {
    inventoryCheck($entry->isAccepted(), $entry->addonId() . ' must pass real manifest validation: ' . $entry->code());
    $manifest = $entry->manifest();
    $manifests[$entry->addonId()] = $manifest;
    inventoryCheck(count($manifest->aiTasks()) === $expectedCounts[$entry->addonId()], 'Actual manifest task count: ' . $entry->addonId());
    foreach ($manifest->aiTasks() as $definition) {
        inventoryCheck(!isset($definitions[$definition->key()]), 'Manifest task keys are globally unique: ' . $definition->key());
        $definitions[$definition->key()] = $definition;
    }
}
inventorySet(array_keys($manifests), array_keys($expectedCounts), 'Every real loader produced an accepted manifest.');

function inventoryCatalog(array $manifests): AiManagerTaskCatalog
{
    $contributions = new AddonAiTaskContributions();
    $contributor = new AddonAiTaskContributor($contributions);
    foreach ($manifests as $manifest) { $contributor->contribute($manifest); }
    return new AiManagerTaskCatalog(new AiProviderCatalog($contributions));
}

$catalog = inventoryCatalog($manifests);
$payload = $catalog->payload();
$entries = $payload['tasks'];
$indexed = array_column($entries, null, 'id');
inventoryCheck(count(AiProviderCatalog::TASK_TYPES) === 13, '13 core base tasks.');
inventoryCheck(count(AiManagerTaskCatalog::CATEGORIES) === 18, '18 explicit categories.');
inventoryCheck(count($definitions) === 12, '12 actual registered addon base tasks.');
inventoryCheck(count($entries) === 62, '62 entries after dashboard 3 / essay 36 expansion.');
inventoryCheck(count($indexed) === count($entries), 'All catalog entry IDs are unique.');
inventorySet(array_values(array_unique(array_column($entries, 'task_key'))),
    array_merge(AiProviderCatalog::TASK_TYPES, array_keys($definitions)), 'All and only actual registered base tasks are covered.');
inventorySet(array_values(array_unique(array_column($entries, 'category'))), array_values(array_diff(array_keys(AiManagerTaskCatalog::CATEGORIES), ['extension'])),
    'Every declared category has real installed-task coverage except extension.');
inventoryCheck(!in_array('extension', array_column($entries, 'category'), true), 'No known job uses extension fallback.');

$dashboardKey = \OJAI\Dashboard\Platform\Addon_Manifest::TASK_STUDENT_ASSESSMENT;
$essayKey = \OJ\EssayInterview\InterviewAI::TASK_KEY;
$dashboardOperations = ['score' => 'grading', 'feedback_draft' => 'feedback', 'special_note_draft' => 'special_note'];
inventorySet(array_column(array_filter($entries, static fn (array $entry): bool => $entry['task_key'] === $dashboardKey), 'operation'),
    array_keys($dashboardOperations), 'Exactly three dashboard operations.');
$essayModes = [];
foreach ($sourceTokens as $file => $tokens) {
    $essayModes = array_merge($essayModes, inventoryEssayModes($tokens, basename($file) === 'InterviewAI.php'));
}
inventorySet(array_values(array_unique($essayModes)), array_values(array_diff(array_keys(AiManagerTaskCatalog::INTERVIEW_OPERATIONS), ['probe'])),
    'Actual essay ask callsites and legacy mode enumeration match explicit operations both ways.');
inventoryCheck(count(AiManagerTaskCatalog::INTERVIEW_OPERATIONS) === 36, '36 explicit essay operations including connectivity probe.');
inventorySet(array_column(array_filter($entries, static fn (array $entry): bool => $entry['task_key'] === $essayKey), 'operation'),
    array_keys(AiManagerTaskCatalog::INTERVIEW_OPERATIONS), 'Every essay operation appears exactly once.');
inventoryCheck($catalog->descriptor(new AiTaskRequest($essayKey, $definitions[$essayKey]->inputContractVersion(),
    ['probe' => 'addon-task-connectivity-check']))['id'] === $essayKey . ':probe', 'Real connectivity probe resolves to its explicit operation.');

$coreCatalog = new AiProviderCatalog();
foreach ($entries as $entry) {
    $key = $entry['task_key'];
    $definition = $definitions[$key] ?? null;
    $instruction = $definition?->instruction();
    $fingerprint = $definition === null ? $coreCatalog->taskContractFingerprint($key) : hash('sha256', implode('|', [
        'addon-task-contract-v1', $key, $definition->inputContractVersion(), $definition->sourceKind(),
        $instruction?->contractVersion() ?? '', $instruction === null ? '' : hash('sha256', $instruction->content()),
    ]));
    inventoryCheck($entry['id'] === $key . ($entry['operation'] === '' ? '' : ':' . $entry['operation']), 'ID follows actual task key: ' . $entry['id']);
    inventoryCheck($entry['source_kind'] === ($definition?->sourceKind() ?? $coreCatalog->taskSourceKind($key)), 'Source kind matches manifest: ' . $entry['id']);
    inventoryCheck($entry['contract_hash'] === $fingerprint && strlen($fingerprint) === 64, 'Contract hash matches actual manifest instruction: ' . $entry['id']);
    inventoryCheck($entry['enabled'] === true && $entry['label'] !== '', 'Enabled labeled entry: ' . $entry['id']);
    $baseLabel = $definition?->label() ?? $coreCatalog->taskLabel($key);
    inventoryCheck($entry['operation'] === '' ? $entry['label'] === $baseLabel : str_starts_with($entry['label'], $baseLabel . ' '),
        'Label comes from the actual manifest: ' . $entry['id']);
    if ($key === $dashboardKey || $key === $essayKey) {
        $category = $key === $dashboardKey ? $dashboardOperations[$entry['operation']]
            : AiManagerTaskCatalog::INTERVIEW_OPERATIONS[$entry['operation']][0];
        inventoryCheck($entry['category'] === $category, 'Operation has its explicit category: ' . $entry['id']);
    } else {
        inventoryCheck($entry['operation'] === '', 'Ordinary base task is not spuriously expanded: ' . $key);
    }
    $input = $key === $essayKey ? ['mode' => $entry['operation']] : ($key === $dashboardKey ? ['operation' => $entry['operation']] : []);
    $request = new AiTaskRequest($key, $definition?->inputContractVersion() ?? 'inventory.v1', $input);
    inventoryCheck($catalog->descriptor($request) === $entry, 'Real descriptor resolves each inventory entry: ' . $entry['id']);
    inventoryDenied(static fn () => $catalog->descriptor($request, [$entry['id'] => '']), 'Disabled descriptor is rejected: ' . $entry['id']);
}

inventoryCheck($payload['protocol_version'] === 1 && $payload['catalog_hash'] === hash('sha256', AiManagerTaskCatalog::canonical($entries)),
    'Payload hash covers real generated canonical entries.');
$reversed = inventoryCatalog(array_reverse($manifests, true))->payload();
inventoryCheck($reversed === $payload, 'Registration order does not change entries or catalog hash.');

foreach ($manifests as $id => $manifest) {
    $without = $manifests;
    unset($without[$id]);
    $deactivated = inventoryCatalog($without);
    $remaining = array_values(array_filter($entries, static fn (array $entry): bool => !in_array($entry['task_key'],
        array_map(static fn (AddonAiTaskDefinitionV1 $task): string => $task->key(), $manifest->aiTasks()), true)));
    inventoryCheck($deactivated->entries() === $remaining, 'Deactivation removes only this addon in fresh contributions: ' . $id);
    inventoryCheck($deactivated->payload()['catalog_hash'] !== $payload['catalog_hash'], 'Deactivation changes hash: ' . $id);
    foreach ($manifest->aiTasks() as $definition) {
        $input = $definition->key() === $essayKey ? ['mode' => 'question'] : ($definition->key() === $dashboardKey ? ['operation' => 'score'] : []);
        inventoryDenied(static fn () => $deactivated->descriptor(new AiTaskRequest($definition->key(), $definition->inputContractVersion(), $input)),
            'Removed addon task is not routable through descriptor: ' . $definition->key());
    }
    $without[$id] = $manifest;
    inventoryCheck(inventoryCatalog($without)->payload() === $payload, 'Reactivation of same definitions restores entries and hash: ' . $id);
}

foreach ([$dashboardKey => $dashboardOperations, $essayKey => AiManagerTaskCatalog::INTERVIEW_OPERATIONS] as $key => $operations) {
    $disabled = array_filter($catalog->entries([$key => '']), static fn (array $entry): bool => $entry['task_key'] === $key);
    inventoryCheck(count($disabled) === count($operations) && array_filter($disabled, static fn (array $entry): bool => $entry['enabled']) === [],
        'Explicit disabled base applies to every suboperation: ' . $key);
    $legacyMap = [$key => ''];
    foreach ($operations as $operation => $_) { $legacyMap[$key . ':' . $operation] = 'grading'; }
    inventoryCheck(array_filter($catalog->entries($legacyMap), static fn (array $entry): bool => $entry['task_key'] === $key && $entry['enabled']) === [],
        'Legacy nonempty categories cannot override an explicitly disabled parent: ' . $key);
    foreach ($operations as $operation => $_) {
        $input = $key === $essayKey ? ['mode' => $operation] : ['operation' => $operation];
        $request = new AiTaskRequest($key, $definitions[$key]->inputContractVersion(), $input);
        inventoryDenied(static fn () => $catalog->descriptor($request, [$key => '']), 'Base disable enforced for ' . $operation);
        $operationMap = [$key => 'auto', $key . ':' . $operation => ''];
        inventoryDenied(static fn () => $catalog->descriptor($request, $operationMap), 'Operation disable overrides enabled base for ' . $operation);
        $disabledIds = array_column(array_filter($catalog->entries($operationMap), static fn (array $entry): bool => !$entry['enabled']), 'id');
        inventoryCheck($disabledIds === [$key . ':' . $operation], 'Operation disable leaves all siblings and other addons enabled: ' . $operation);
    }
}
inventoryDenied(static fn () => $catalog->descriptor(new AiTaskRequest($essayKey, 'inventory.v1', ['mode' => 'not_registered'])), 'Unknown essay mode is rejected.');
inventoryDenied(static fn () => $catalog->descriptor(new AiTaskRequest($dashboardKey, 'inventory.v1', ['operation' => 'not_registered'])), 'Unknown dashboard operation is rejected.');

// A new accepted addon is inventory-visible, but inventory is not an execution permission.
$newGateway = new AddonRegistrationGateway('1.17.0', new class implements ErrorReporter {
    public function report(Throwable $error): void { throw $error; }
});
$newGateway->register('ai-inventory-fixture', require __DIR__ . '/../Fixtures/ai-inventory-fixture/manifest.php');
$newEntries = $validator->validate($newGateway->close());
inventoryCheck($newEntries[0]->isAccepted(), 'Synthetic new addon passes real manifest acceptance.');
$newManifest = $newEntries[0]->manifest();
$newDefinition = $newManifest->aiTasks()[0];
$extended = inventoryCatalog([...$manifests, $newManifest]);
$newEntry = $extended->descriptor(new AiTaskRequest($newDefinition->key(), 'inventory.v1', []));
inventoryCheck(count($extended->entries()) === 63 && $newEntry['category'] === 'extension', 'New addon automatically appears in extension category.');
inventoryCheck(array_values(array_filter($extended->entries(), static fn (array $entry): bool => $entry['task_key'] !== $newDefinition->key())) === $entries,
    'New addon leaves every installed task descriptor unchanged.');
inventoryCheck($extended->payload()['catalog_hash'] !== $payload['catalog_hash'], 'New addon changes inventory hash.');
$collisionTasks = new AddonAiTaskContributions();
foreach (['worksheet_quality_assessment', 'student_feedback', 'design_review', 'special_note', 'generate_lesson', 'interview'] as $suffix) {
    $collision = new AddonAiTaskDefinitionV1('addon.ai_inventory_fixture.' . $suffix, '합성 충돌 업무', 'inventory.v1', 'addon_payload');
    $collisionTasks->add($collision);
    $collisionCatalog = new AiManagerTaskCatalog(new AiProviderCatalog($collisionTasks));
    inventoryCheck($collisionCatalog->descriptor(new AiTaskRequest($collision->key(), 'inventory.v1', []))['category'] === 'extension',
        'Unknown addon cannot inherit a privileged or student-enabled category by matching a known suffix: ' . $suffix);
}
$router = new class implements AiTaskRouter {
    public int $calls = 0;
    public function canRoute(string $taskType, bool $requiresSubmissionSource = false): bool { ++$this->calls; throw new LogicException('No routing expected.'); }
    public function snapshot(string $taskType, bool $requiresSubmissionSource = false): AiTaskAssignmentSnapshot { ++$this->calls; throw new LogicException('No routing expected.'); }
    public function execute(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request): AiTaskResponse { ++$this->calls; throw new LogicException('No model calls allowed.'); }
};
$access = new class implements ActorAiAccessPolicy {
    public int $calls = 0;
    public function assertAiAccess(int $actorUserId): void { ++$this->calls; throw new DomainException('Synthetic actor has no AI permission.'); }
};
// This dependency is never reached: the real gateway must stop at the denied actor.
$unusedProviders = (new ReflectionClass(AiProviderSettingsService::class))->newInstanceWithoutConstructor();
$runtime = new AddonAiTaskRuntimeGateway('ai-inventory-fixture', $newEntries[0], $router, $unusedProviders, new AddonCorrelationIdFactory(), $access);
$result = $runtime->execute(new AddonAiTaskRequestV1($newDefinition->key(), 'inventory.v1', 7, 'inventory-denied', []));
inventoryCheck(!$result->isSuccessful() && $access->calls === 1 && $router->calls === 0, 'Catalog presence grants no actor permission and makes no model call.');

$arguments = array_slice($argv, 1);
inventoryCheck($arguments === [] || (count($arguments) === 2 && $arguments[0] === '--export' && $arguments[1] !== ''),
    'Usage: php ai-manager-task-inventory.php [--export PATH]');
if ($arguments !== []) {
    $json = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    inventoryCheck(file_put_contents($arguments[1], $json) === strlen($json), 'Export the real generated production catalog payload.');
    inventoryCheck(json_decode(file_get_contents($arguments[1]), true, flags: JSON_THROW_ON_ERROR) === $payload, 'Exported fixture round-trips exactly.');
}
echo 'AI Manager installed-addon inventory: ' . $checks . ' checks passed; ' . count($sources) . ' release addons / '
    . $scannedFiles . ' PHP sources scanned; 6 AI addons, 12 addon + 13 core base tasks, 62 entries, '
    . '18 categories (17 used, zero extension fallback), dashboard 3, essay 36; synthetic extension 63. No WP/DB/model calls.' . "\n";
