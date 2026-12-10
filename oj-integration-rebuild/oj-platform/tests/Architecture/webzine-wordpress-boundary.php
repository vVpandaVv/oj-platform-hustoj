<?php

declare(strict_types=1);

namespace CodingPanda\ScienceWebzine {
    /** Contract double: the addon's nonce and editorial rules have their own integration suite. */
    final class EditorialUi
    {
        public const ACTION = 'oj_science_webzine_editorial';
        public array $calls = [];

        public function submit(int $actor, int $school, string $method, array $input, int $now): string
        {
            $this->calls[] = [$actor, $school, $method, $input, $now];
            return '/webzine/returned';
        }
    }
}

namespace {
    use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
    use CodingPanda\OjPlatform\Kernel\Addon\WordPressAddonHookPublisher;
    use CodingPanda\OjPlatform\Kernel\Addon\WordPressWebzineAdapter;
    use CodingPanda\OjPlatform\Kernel\Addon\WebzineHost;
    use CodingPanda\OjPlatform\Shared\Ai\AiTaskAssignmentSnapshot;
    use CodingPanda\OjPlatform\Shared\Ai\AiTaskRequest;
    use CodingPanda\OjPlatform\Shared\Ai\AiTaskResponse;
    use CodingPanda\OjPlatform\Shared\Ai\DestinationGuardedAiTaskRouter;
    use CodingPanda\ScienceWebzine\EditorialUi;

    $webzineCore = dirname(__DIR__, 2);
    require_once $webzineCore . '/src/Kernel/Autoloader.php';
    \CodingPanda\OjPlatform\Kernel\Autoloader::register($webzineCore);
    $webzineChecks = 0;
    function webzineBoundaryAssert(bool $value, string $message): void
    {
        ++$GLOBALS['webzineChecks'];
        if (! $value) {
            throw new RuntimeException($message);
        }
    }
    function webzineBoundaryFailure(string $message, callable $action): void
    {
        try {
            $action();
        } catch (Throwable $error) {
            webzineBoundaryAssert($error->getMessage() === $message, 'Unexpected Webzine failure: ' . $error->getMessage());
            return;
        }
        throw new RuntimeException('Expected Webzine failure: ' . $message);
    }

    define('WP_CLI', ! in_array('--cli-disabled', $argv, true));
    final class WP_CLI
    {
        public static array $commands = [];
        public static array $messages = [];
        public static function add_command(string $name, callable $command): void { self::$commands[$name] = $command; }
        public static function success(string $message): void { self::$messages[] = $message; }
        public static function line(string $message): void { self::$messages[] = $message; }
        public static function error(string $message): never { throw new RuntimeException($message); }
    }
    function add_action(string $name, callable $callback): void { $GLOBALS['webzineHooks'][$name] = $callback; }
    function apply_filters(string $name, mixed $value): mixed
    {
        webzineBoundaryAssert($name === 'oj_platform_webzine_upload_source', 'Unexpected upload source filter.');
        $GLOBALS['webzineEvents'][] = 'source';
        return $GLOBALS['webzineSource'] ?? $value;
    }
    function do_action(string $name, mixed ...$args): void { $GLOBALS['webzineEvents'][] = $name; }
    function wp_doing_cron(): bool { return $GLOBALS['webzineCron'] ?? false; }
    function get_current_user_id(): int { return $GLOBALS['webzineUser'] ?? 7; }
    function wp_unslash(array $input): array { return array_map(stripslashes(...), $input); }
    function wp_safe_redirect(string $url, int $status): bool { $GLOBALS['webzineRedirect'] = [$url, $status]; return false; }
    function wp_die(string $message, string $title, array $arguments): void { $GLOBALS['webzineNotice'] = [$message, $title, $arguments]; }
    function wp_safe_remote_get(string $url, array $arguments): array
    {
        $GLOBALS['webzineDownload'] = [$url, $arguments];
        return $GLOBALS['webzineHttpResponse'] ?? ['status' => 200, 'body' => 'public feed'];
    }
    function is_wp_error(array $response): bool { return $response['error'] ?? false; }
    function wp_remote_retrieve_response_code(array $response): int { return $response['status'] ?? 0; }
    function wp_remote_retrieve_body(array $response): string { return $response['body'] ?? ''; }

    $adapter = new WordPressWebzineAdapter();
    $cliCalls = [];
    $registerCli = static function () use ($adapter, &$cliCalls): void {
        $adapter->registerCli(
            static function () use (&$cliCalls): void { $cliCalls[] = 'init'; },
            static function (string $key) use (&$cliCalls): array { $cliCalls[] = $key; return ['revision' => 3]; },
            static function () use (&$cliCalls): array { $cliCalls[] = 'pulse'; return ['pulse' => $GLOBALS['webzinePulseStatus'] ?? 'no_due_slot']; },
            static function () use (&$cliCalls): array { $cliCalls[] = 'monthly'; return ['monthly' => 'already_saved']; }
        );
    };
    $registerCli();
    if (! WP_CLI) {
        webzineBoundaryAssert(WP_CLI::$commands === [] && $cliCalls === [], 'Commands must not register outside WP-CLI.');
        echo "Webzine: non-WP-CLI guard passed.\n";
        return;
    }

    foreach (['WebzineHost.php', '../Composition/CompositionRoot.php'] as $path) {
        $code = (string) file_get_contents($webzineCore . '/src/Kernel/Addon/' . $path);
        if (str_contains($path, 'CompositionRoot')) {
            $start = strpos($code, 'new WordPressAddonHookPublisher(function');
            $end = $start === false ? false : strpos($code, 'new AddonManifestValidator(', $start);
            webzineBoundaryAssert($start !== false && $end !== false, 'Webzine registration composition must remain explicit.');
            $code = substr($code, $start, $end - $start);
        }
        webzineBoundaryAssert(preg_match('/\b(?:add_action|apply_filters|wp_[a-z_]+|get_current_user_id|is_wp_error)\s*\(/i', $code) !== 1,
            'Webzine WordPress calls must remain in the adapter: ' . $path);
        webzineBoundaryAssert(preg_match('/\b(?:WP_CLI|WP_PLUGIN_DIR|ABSPATH)\b/', $code) !== 1,
            'Webzine WordPress globals must remain in the adapter: ' . $path);
    }
    webzineBoundaryAssert(count(WP_CLI::$commands) === 4, 'All four guarded CLI commands must remain available.');
    $blocked = 'Webzine job blocked. Check the bundle, private job file, storage and AI assignment.';
    foreach (['init', 'pulse', 'monthly'] as $command) {
        webzineBoundaryFailure($blocked, static fn () => WP_CLI::$commands['oj-webzine ' . $command](['unexpected']));
    }
    webzineBoundaryFailure($blocked, static fn () => WP_CLI::$commands['oj-webzine draft']([]));
    webzineBoundaryAssert($cliCalls === [], 'Invalid CLI arguments must not call a job.');
    WP_CLI::$commands['oj-webzine init']([]);
    WP_CLI::$commands['oj-webzine draft'](['2026-11']);
    WP_CLI::$commands['oj-webzine pulse']([]);
    WP_CLI::$commands['oj-webzine monthly']([]);
    webzineBoundaryAssert($cliCalls === ['init', '2026-11', 'pulse', 'monthly'], 'CLI dispatch or issue argument changed.');
    $GLOBALS['webzinePulseStatus'] = 'feed_http_failed';
    webzineBoundaryFailure($blocked, static fn () => WP_CLI::$commands['oj-webzine pulse']([]));

    $child = proc_open([PHP_BINARY, __FILE__, '--cli-disabled'], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    if (! is_resource($child)) {
        throw new RuntimeException('Cannot verify the non-WP-CLI guard.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    webzineBoundaryAssert(proc_close($child) === 0 && str_contains($output, 'non-WP-CLI guard passed'), $output);

    webzineBoundaryAssert($adapter->downloadFeed('https://example.invalid/feed') === 'public feed', 'Feed body changed.');
    webzineBoundaryAssert($GLOBALS['webzineDownload'][1] === ['timeout' => 12, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 2_000_001],
        'RSS timeout, no-redirect, TLS or size protections changed.');
    foreach ([['status' => 503], ['error' => true]] as $response) {
        $GLOBALS['webzineHttpResponse'] = $response;
        try { $adapter->downloadFeed('https://example.invalid/feed'); throw new LogicException('Unsafe feed accepted.'); }
        catch (DomainException $error) { webzineBoundaryAssert($error->getMessage() === 'feed_http_failed', 'Feed error must stay safe.'); }
    }

    $ui = new EditorialUi();
    $schoolCalls = [];
    $school = static function (int $user) use (&$schoolCalls): int { $schoolCalls[] = $user; return 9; };
    $adapter->registerEditorialAction($ui, static fn (): int => 8, $school);
    ($GLOBALS['webzineHooks']['admin_post_' . EditorialUi::ACTION])();
    webzineBoundaryAssert($ui->calls === [] && $schoolCalls === [] && $GLOBALS['webzineNotice'][2]['response'] === 403,
        'A different WordPress session must not reach school lookup or editorial writes.');
    $adapter->registerEditorialAction($ui, static fn (): int => 7, static fn (int $user): never => throw new DomainException('denied'));
    ($GLOBALS['webzineHooks']['admin_post_' . EditorialUi::ACTION])();
    webzineBoundaryAssert($ui->calls === [] && $GLOBALS['webzineNotice'][2]['response'] === 403, 'School denial must block editorial writes.');
    $adapter->registerEditorialAction($ui, static fn (): int => 7, $school);
    $_SERVER['REQUEST_METHOD'] = 'POST'; $_POST = ['message' => "teacher\\'s draft"];
    ($GLOBALS['webzineHooks']['admin_post_' . EditorialUi::ACTION])();
    webzineBoundaryAssert(array_slice($ui->calls[0], 0, 4) === [7, 9, 'POST', ['message' => "teacher's draft"]],
        'Editorial action must preserve the current actor, school, method and unslashed input.');
    webzineBoundaryAssert($GLOBALS['webzineRedirect'] === ['/webzine/returned', 303], 'Editorial return must use a safe 303 redirect.');

    $temporary = sys_get_temp_dir() . '/oj-webzine-boundary-' . bin2hex(random_bytes(8));
    $legacyStorage = getenv('OJ_WEBZINE_STORAGE');
    mkdir($temporary . '/platform', 0700, true);
    mkdir($temporary . '/private', 0700, true);
    mkdir($temporary . '/public/plugins/oj-science-webzine', 0700, true);
    define('ABSPATH', $temporary . '/public');
    define('WP_PLUGIN_DIR', ABSPATH . '/plugins');
    $module = WP_PLUGIN_DIR . '/oj-science-webzine/module.php';
    file_put_contents($module, "<?php\ndeclare(strict_types=1);\n");
    putenv('OJ_WEBZINE_STORAGE');
    $router = new class implements DestinationGuardedAiTaskRouter {
        public function canRoute(string $taskType, bool $requiresSubmissionSource = false): bool { throw new LogicException('Unexpected AI call.'); }
        public function snapshot(string $taskType, bool $requiresSubmissionSource = false): AiTaskAssignmentSnapshot { throw new LogicException('Unexpected AI call.'); }
        public function routingDestination(AiTaskAssignmentSnapshot $assignment): array { throw new LogicException('Unexpected AI call.'); }
        public function execute(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request): AiTaskResponse { throw new LogicException('Unexpected AI call.'); }
        public function executeGuarded(AiTaskAssignmentSnapshot $assignment, AiTaskRequest $request, callable $authorize): AiTaskResponse { throw new LogicException('Unexpected AI call.'); }
    };
    $gateway = new class implements AddonRegistrationGatewayV1 {
        public int $registrations = 0;
        public function apiVersion(): string { return '1.17.0'; }
        public function register(string $addonId, callable $build): void { ++$this->registrations; }
    };
    $reported = [];
    $register = static function () use ($adapter, $gateway, $temporary, $router, &$reported): void {
        $adapter->registerHost($gateway, $temporary . '/platform', $router, static fn (): string => '/webzine',
            static fn (): int => 7, static fn (): bool => true, static function (Throwable $error) use (&$reported): void { $reported[] = $error; });
    };
    try {
        $GLOBALS['webzineSource'] = null;
        $GLOBALS['webzineEvents'] = [];
        (new WordPressAddonHookPublisher($register))->publishRegistration($gateway);
        webzineBoundaryAssert($GLOBALS['webzineEvents'] === ['source', 'oj_platform_register_addons'] && $gateway->registrations === 0,
            'Webzine must use the registration window without taking over ordinary addon hooks.');
        foreach (['invalid', ['storage' => '']] as $source) {
            $GLOBALS['webzineSource'] = $source;
            $register();
        }
        webzineBoundaryAssert($reported === [] && $gateway->registrations === 0, 'Missing upload configuration must stay inactive.');
        $settings = ['OJ_WEBZINE_SCHEDULE' => '0', 'OJ_WEBZINE_PULSE' => '0', 'OJ_WEBZINE_MONTHLY' => '0'];
        $source = ['storage' => $temporary . '/private', 'module' => $module,
            'setting' => static function (string $key) use (&$settings): string { return $settings[$key] ?? ''; }];
        $GLOBALS['webzineSource'] = $source;
        $register();
        webzineBoundaryAssert($reported === [] && $gateway->registrations === 0 && isset($GLOBALS['webzineHooks']['oj_science_webzine_editorial_tick']),
            'Missing SQLite must leave pages inactive while keeping guarded initialization and cron available.');
        $tick = $GLOBALS['webzineHooks']['oj_science_webzine_editorial_tick'];
        $settings['OJ_WEBZINE_PULSE'] = '1'; $settings['OJ_WEBZINE_MONTHLY'] = '1';
        $GLOBALS['webzineCron'] = true;
        $tick();
        webzineBoundaryAssert($reported === [] && ! $adapter->allowsScheduledExecution($source), 'Disabled scheduling must not run jobs.');
        $settings['OJ_WEBZINE_SCHEDULE'] = '1'; $GLOBALS['webzineCron'] = false;
        $tick();
        webzineBoundaryAssert($reported === [] && ! $adapter->allowsScheduledExecution($source), 'A normal web request must not run cron jobs.');
        $GLOBALS['webzineCron'] = true; $settings['OJ_WEBZINE_MONTHLY'] = '0';
        $tick();
        webzineBoundaryAssert(count($reported) === 1 && $reported[0]->getMessage() === 'editorial_job_not_ready',
            'Only an enabled job may run, and it must wait for the school runtime.');
        $settings['OJ_WEBZINE_MONTHLY'] = '1';
        $tick();
        webzineBoundaryAssert(count($reported) === 3, 'A blocked pulse must not suppress the independently guarded monthly job.');
        webzineBoundaryAssert(! $adapter->allowsScheduledExecution(null), 'Legacy sources must not acquire WordPress scheduling access.');
        $GLOBALS['webzineSource'] = array_replace($source, ['storage' => $temporary . '/public']);
        $register();
        webzineBoundaryAssert(end($reported)->getMessage() === 'webzine_storage_in_web_root', 'Upload storage in a web root must stay blocked.');
        $GLOBALS['webzineSource'] = array_replace($source, ['module' => $temporary . '/unexpected.php']);
        $register();
        webzineBoundaryAssert(end($reported)->getMessage() === 'webzine_upload_invalid', 'Arbitrary upload module paths must stay blocked.');

        $invoke = static fn (WebzineHost $host, string $method, mixed ...$arguments): mixed =>
            (new ReflectionMethod($host, $method))->invoke($host, ...$arguments);
        $legacyHost = new WebzineHost($temporary . '/platform', $router, source: $source, wordpress: $adapter);
        $legacyJob = "{\n  \"topic\": \"public science\"\n}\n";
        file_put_contents($temporary . '/private/job-2026-11.json', $legacyJob);
        webzineBoundaryAssert($invoke($legacyHost, 'draftJob', '2026-11') === [['topic' => 'public science'], hash('sha256', $legacyJob)],
            'Legacy job receipts must keep their original file digest.');
        file_put_contents($temporary . '/private/receipt-invalid.json', 'null');
        webzineBoundaryFailure('editorial_outcome_uncertain', static fn () => $invoke($legacyHost, 'receipt', 'invalid'));
        $legacyFiles = glob($temporary . '/private/*');

        $database = new stdClass();
        $runtimeCalls = [];
        $receipts = [];
        $job = ['topic' => 'public science', 'source' => 'https://example.invalid/feed'];
        $jobRaw = json_encode($job, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
        $jobEnvelope = ['payload' => $job, 'digest' => hash('sha256', $jobRaw)];
        $runtime = [
            'database' => static fn (): object => $database,
            'locked' => static function (callable $action) use (&$runtimeCalls): mixed {
                $runtimeCalls[] = 'lock';
                try { return $action(); } finally { $runtimeCalls[] = 'unlock'; }
            },
            'job' => static function (string $key) use (&$runtimeCalls, $jobEnvelope): array { $runtimeCalls[] = $key; return $jobEnvelope; },
            'receipt' => static function (string $key) use (&$receipts): ?array { return $receipts[$key] ?? null; },
            'start_receipt' => static function (string $key) use (&$receipts): void { $receipts[$key] = ['status' => 'started']; },
            'finish_receipt' => static function (string $key, array $receipt) use (&$receipts): void { $receipts[$key] = $receipt; },
        ];
        $runtimeSource = ['module' => $module, 'setting' => $source['setting'], 'runtime' => $runtime];
        $runtimeHost = new WebzineHost($temporary . '/platform', $router, source: $runtimeSource, wordpress: $adapter);
        webzineBoundaryAssert($invoke($runtimeHost, 'database') === $database,
            'Runtime sources must use the supplied database without a storage directory or SQLite driver.');
        webzineBoundaryAssert($invoke($runtimeHost, 'withLock', static fn (): string => 'done') === 'done' && $runtimeCalls === ['lock', 'unlock'],
            'Runtime locks must preserve callback results and release after use.');
        webzineBoundaryFailure('blocked', static fn () => $invoke($runtimeHost, 'withLock', static fn (): never => throw new DomainException('blocked')));
        webzineBoundaryAssert($runtimeCalls === ['lock', 'unlock', 'lock', 'unlock'], 'Runtime locks must preserve failures and release after them.');
        $jobInput = $invoke($runtimeHost, 'draftJob', '2026-11');
        webzineBoundaryAssert($jobInput === [$job, hash('sha256', $jobRaw)],
            'Runtime jobs must preserve the original input digest for imported receipt keys.');
        foreach ([['payload' => $job, 'digest' => 'invalid'], ['payload' => null, 'digest' => hash('sha256', $jobRaw)]] as $invalidJob) {
            $invalidRuntime = array_replace($runtime, ['job' => static fn (): array => $invalidJob]);
            $invalidHost = new WebzineHost($temporary . '/platform', $router,
                source: array_replace($runtimeSource, ['runtime' => $invalidRuntime]), wordpress: $adapter);
            webzineBoundaryFailure('editorial_job_input_invalid', static fn () => $invoke($invalidHost, 'draftJob', '2026-11'));
        }
        webzineBoundaryAssert($invoke($runtimeHost, 'receipt', 'test') === null, 'Missing runtime receipts must stay absent.');
        $invoke($runtimeHost, 'startReceipt', 'test');
        webzineBoundaryAssert($invoke($runtimeHost, 'receipt', 'test') === ['status' => 'started'],
            'The started marker must persist before a paid job.');
        $receipt = ['revision' => 3, 'hash' => 'saved'];
        $invoke($runtimeHost, 'finishReceipt', 'test', $receipt);
        webzineBoundaryAssert($invoke($runtimeHost, 'receipt', 'test') === $receipt, 'Completed runtime receipts must preserve their saved result.');
        webzineBoundaryFailure('webzine_private_file_unavailable', static fn () => $invoke($runtimeHost, 'file', 'issues.sqlite', true));
        webzineBoundaryAssert(glob($temporary . '/private/*') === $legacyFiles,
            'The runtime source must not create database, lock, job or receipt files.');

        foreach (array_keys($runtime) as $callback) {
            $GLOBALS['webzineSource'] = array_replace($runtimeSource, ['runtime' => array_replace($runtime, [$callback => null])]);
            $register();
            webzineBoundaryAssert(end($reported)->getMessage() === 'webzine_upload_invalid', 'Incomplete runtime callbacks must be rejected: ' . $callback);
        }
        $GLOBALS['webzineSource'] = array_replace($runtimeSource, ['module' => $temporary . '/unexpected.php']);
        $register();
        webzineBoundaryAssert(end($reported)->getMessage() === 'webzine_upload_invalid', 'Runtime sources must keep the pinned upload module path.');
        $reachedRuntime = array_replace($runtime, ['database' => static fn (): never => throw new DomainException('runtime_database_reached')]);
        $GLOBALS['webzineSource'] = array_replace($runtimeSource, ['runtime' => $reachedRuntime]);
        $register();
        webzineBoundaryAssert(end($reported)->getMessage() === 'runtime_database_reached', 'The adapter must accept a complete runtime source without legacy storage.');
    } finally {
        putenv($legacyStorage === false ? 'OJ_WEBZINE_STORAGE' : 'OJ_WEBZINE_STORAGE=' . $legacyStorage);
        $resolved = realpath($temporary);
        if ($resolved !== false && dirname($resolved) === realpath(sys_get_temp_dir()) && preg_match('/^oj-webzine-boundary-[0-9a-f]{16}$/D', basename($resolved))) {
            $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
            foreach ($files as $file) {
                if ($file->isDir() && ! $file->isLink()) { rmdir($file->getPathname()); }
                else { unlink($file->getPathname()); }
            }
            rmdir($resolved);
        }
    }
    printf("Webzine WordPress boundary: %d checks passed (registration, cron, CLI, session, school, HTTP and private paths).\n", $webzineChecks);
}
