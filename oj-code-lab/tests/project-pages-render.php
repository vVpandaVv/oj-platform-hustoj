<?php
declare(strict_types=1);
/*
 * Renders the shipped project page handlers (and the normalized sample
 * templates) with minimal WordPress doubles, so the browser fixture
 * (tests/projects-browser-server.cjs) serves the real markup, not a copy.
 * Prints JSON: {pages: {list, workspace, console}, samples: [...]}.
 */

namespace {
    $platform = getenv('OJ_PLATFORM_PATH') ?: dirname(__DIR__, 2) . '/oj-integration-rebuild/oj-platform';
    $apiRoot = rtrim($platform, '/\\') . '/src/';
    spl_autoload_register(static function (string $class) use ($apiRoot): void {
        $prefix = 'CodingPanda\\OjPlatform\\';
        if (str_starts_with($class, $prefix)) {
            $file = $apiRoot . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
            if (is_file($file)) { require $file; }
        }
    });
    define('OJ_CODE_LAB_PATH', dirname(__DIR__) . '/');
    define('OJ_CODE_LAB_FILE', dirname(__DIR__) . '/oj-code-lab.php');
    define('OJ_CODE_LAB_VERSION', (require dirname(__DIR__) . '/plugin-package.php')['version']);
    require OJ_CODE_LAB_PATH . 'src/Core/Autoloader.php';
    \OjCodeLab\Core\Autoloader::register();

    class WP_Error {
        public function __construct(public string $code = '', public string $message = '', public array $data = array()) {}
        public function get_error_message(): string { return $this->message; }
    }
    function __(string $s, string $d = ''): string { return $s; }
    function esc_html(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
    function esc_attr(string $s): string { return htmlspecialchars($s, ENT_QUOTES, 'UTF-8'); }
    function esc_html_e(string $s, string $d = ''): void { echo esc_html($s); }
    function esc_attr_e(string $s, string $d = ''): void { echo esc_attr($s); }
    function esc_url(string $s): string { return esc_attr($s); }
    function esc_url_raw(string $s): string { return $s; }
    function home_url(string $path = ''): string { return $path; }
    function rest_url(string $path = ''): string { return '/api'; }
    function get_current_user_id(): int { return 10; }
    function wp_create_nonce(string $action): string { return 'local-only'; }
    function wp_json_encode(mixed $v, int $flags = 0): string|false { return json_encode($v, $flags | JSON_UNESCAPED_UNICODE); }
    function add_query_arg(array $args, string $url): string { return $url . '?' . http_build_query($args); }
    function wp_generate_uuid4(): string { return sprintf('%08x-0000-4000-8000-%012x', random_int(0, 0xffffffff), random_int(0, 0xffffffffffff)); }
    function is_wp_error(mixed $v): bool { return $v instanceof WP_Error; }

    use CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1;
    use OjCodeLab\Addon\Project_Pages;
    use OjCodeLab\Projects\Project_Cells;
    use OjCodeLab\Projects\Project_Schema;
    use OjCodeLab\Projects\Sample_Projects;

    if (($argv[1] ?? '') === '--layouts') {
        $id='00000000-0000-4000-8000-000000000001';
        $cases=[['lab',[],'standard'],['workspace',['id'=>$id],'standard'],['list',[],'standard'],
            ['console',[],'standard'],['console-templates',[],'standard'],['verify',['project'=>$id],'standard']];
        foreach (['editor'=>['overview','criteria','write','review'], 'assignment'=>['overview','submissions','grade','report','publish']] as $view=>$stages) {
            foreach ($stages as $stage) {
                $page=$view==='editor'?'console-templates':'console';
                $query=compact('view','id','stage');
                $cases[]=[$page,$query,'standard'];
                $cases[]=[$page,$query+['width'=>'wide'],'wide'];
            }
        }
        foreach ($cases as [$page,$query,$expected]) {
            $handler=$page==='lab'?new \OjCodeLab\Addon\Lab_Page_Handler():new Project_Pages($page);
            $request=new AddonPageRequestV1('addon.oj_code_lab.test',1,[],$query,'ko_KR','local');
            if ($handler->handle($request)->layout()!==$expected) throw new RuntimeException("Unexpected shell layout: {$page}");
        }
        echo 'PASS '.count($cases)." page responses: normal entries standard; only explicit teacher wide requests use wide.\n";
        return;
    }
    $pages = array();
    foreach (array('list' => array(), 'workspace' => array('id' => '00000000-0000-4000-8000-000000000001'), 'console' => array()) as $page => $query) {
        $request = new AddonPageRequestV1('addon.oj_code_lab.' . $page, 1, array(), $query, 'ko_KR', 'local');
        $pages[$page] = (new Project_Pages($page))->handle($request)->body();
    }
    // D-011: the 과제 템플릿 segment and an item page (grading workbench).
    $pages['consoleTemplates'] = (new Project_Pages('console-templates'))->handle(new AddonPageRequestV1('addon.oj_code_lab.project_templates_console', 1, array(), array(), 'ko_KR', 'local'))->body();
    $pages['consoleEditor'] = (new Project_Pages('console-templates'))->handle(new AddonPageRequestV1('addon.oj_code_lab.project_templates_console', 1, array(), ['view'=>'editor','id'=>'00000000-0000-4000-8000-000000000100'], 'ko_KR', 'local'))->body();
    $pages['consoleAssignment'] = (new Project_Pages('console'))->handle(new AddonPageRequestV1('addon.oj_code_lab.projects_console', 1, array(), array('view' => 'assignment', 'id' => '00000000-0000-4000-8000-000000000001'), 'ko_KR', 'local'))->body();
    $pages['verify'] =(new Project_Pages('verify'))->handle(new AddonPageRequestV1('addon.oj_code_lab.verify', 1, array(), array('project' => '00000000-0000-4000-8000-000000000001'), 'ko_KR', 'local'))->body();
    $pages['lab'] = (new \OjCodeLab\Addon\Lab_Page_Handler())->handle(new AddonPageRequestV1('addon.oj_code_lab.lab', 1, array(), array(), 'ko_KR', 'local'))->body();
    $samples = array();
    foreach (Sample_Projects::definitions() as $key => $definition) {
        $samples[] = array(
            'key' => $key,
            'title' => $definition['title'],
            'summary' => $definition['summary'],
            'brief' => Project_Schema::brief($definition['brief']),
            'rubric' => Project_Schema::rubric($definition['rubric']),
            'settings' => Project_Schema::settings($definition['settings']),
            'starter' => Project_Cells::sanitize_authored($definition['starter'], 'starter'),
            'solution' => Project_Cells::sanitize_authored($definition['solution'], 'solution'),
        );
    }
    echo json_encode(array('pages' => $pages, 'samples' => $samples), JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
}
