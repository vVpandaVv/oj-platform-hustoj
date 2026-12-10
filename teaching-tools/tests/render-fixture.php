<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\AddonApi\V1 {
    interface AddonPageHandlerV1 { public function handle(AddonPageRequestV1 $request): AddonPageResponseV1; }
    final class AddonPageRequestV1 { public function query(): array { return ['code' => $GLOBALS['argv'][2] ?? '']; } }
    final class AddonActivityQueryV1 { public function __construct(mixed ...$values) {} }
    final class AddonPageResponseV1 {
        public function __construct(public string $body) {}
        public static function page(string $title, string $body, string $layout, bool $dark): self { return new self($body); }
    }
}
namespace TeachingTools\Addon\Seating {
    final class Runtime_Bridge {
        public static function participation():?object{return null;}
        public static function integrations(): object {
            return new class {
                public function searchActivities(mixed $query): object {
                    return new class {
                        public function isSuccessful(): bool { return true; }
                        public function items(): array {
                            return array(new class {
                                public function key(): string { return 'material:1'; }
                                public function title(): string { return '수업 자료 A'; }
                                public function url(): string { return '/wp-admin/admin-post.php?action=learning_materials_view&material_id=1'; }
                                public function contentType(): string { return 'application/pdf'; }
                            });
                        }
                    };
                }
            };
        }
    }
}
namespace {
    function __(string $value, string $domain = ''): string { return $value; }
    function esc_html(string $value): string { return htmlspecialchars($value, ENT_QUOTES); }
    function esc_attr(string $value): string { return esc_html($value); }
    function esc_html__(string $value, string $domain = ''): string { return esc_html($value); }
    function esc_attr__(string $value, string $domain = ''): string { return esc_attr($value); }
    function esc_html_e(string $value, string $domain = ''): void { echo esc_html($value); }
    function esc_attr_e(string $value, string $domain = ''): void { echo esc_attr($value); }
    function esc_url_raw(string $value): string { return $value; }
    function esc_url(string $value): string { return htmlspecialchars($value, ENT_QUOTES, 'UTF-8'); }
    function wp_json_encode(mixed $value): string { return json_encode($value, JSON_UNESCAPED_UNICODE); }
    function wp_create_nonce(string $value): string { return 'fixture'; }
    function rest_url(string $value): string { return '/api'; }
    function home_url(string $value): string { return $value; }
    function get_current_user_id(): int { return 2; }
    function sanitize_text_field(string $value): string { return $value; }
    function admin_url(string $value): string { return '/wp-admin/' . $value; }
    function wp_nonce_url(string $value, string $action): string { return $value . '&_wpnonce=fixture'; }

    $base = dirname(__DIR__);
    require $base . '/src/Sessions/Participation.php';
    require $base . '/src/Addon/Ui.php';
    $is_host = ($argv[1] ?? 'host') === 'host';
    $tool = $argv[1] ?? '';
    $share = in_array($tool, ['quiz', 'timeattack', 'operations'], true);
    if ($share) {
        function has_action($key): bool { return $key === 'oj_assessment_share_upload_button'; }
        function do_action($key, $kind): void { echo '<button type="button" class="ojp-button" data-oj-share-kind="'.esc_attr($kind).'">평가 업로드</button>'; }
        $name = ucfirst($tool);
        require $base.'/src/Sessions/Assessment_Designs.php';
        require $base.'/src/Addon/'.$name.'/'.$name.'_Host_Page_Handler.php';
        $class = 'TeachingTools\\Addon\\'.$name.'\\'.$name.'_Host_Page_Handler';
        $handler = new $class();
        $scripts = ['host-audience', 'student-identities', 'assessment-design', 'host-'.$tool];
    } elseif ($tool === 'quickboard') {
        require $base . '/src/Addon/Quickboard/Quickboard_Host_Page_Handler.php';
        $handler = new TeachingTools\Addon\Quickboard\Quickboard_Host_Page_Handler();
        $scripts = ['host-audience', 'whiteboard-render', 'host-quickboard'];
    } elseif ($tool === 'hub') {
        require $base . '/src/Addon/Console_Hub_Page_Handler.php';
        $handler = new TeachingTools\Addon\Console_Hub_Page_Handler();
        $scripts = ['hub'];
    } elseif ($tool === 'timer') {
        require $base . '/src/Addon/Timer/Timer_Host_Page_Handler.php';
        $handler = new TeachingTools\Addon\Timer\Timer_Host_Page_Handler();
        $scripts = ['host-audience', 'usage-modal', 'timer-sound', 'host-timer'];
    } elseif (($argv[1] ?? '') === 'seating') {
        require $base . '/src/Addon/Seating/Seating_Host_Page_Handler.php';
        $handler = new TeachingTools\Addon\Seating\Seating_Host_Page_Handler();
        $scripts = array('host-audience', 'student-identities', 'seating-engine', 'host-seating');
    } elseif (in_array($tool, ['classroom', 'picker', 'grouping', 'ladder'], true)) {
        $name = ucfirst($tool);
        require $base . '/src/Addon/' . $name . '/' . $name . '_Host_Page_Handler.php';
        $class = 'TeachingTools\\Addon\\' . $name . '\\' . $name . '_Host_Page_Handler';
        $handler = new $class();
        $scripts = ['host-audience', 'student-identities', $tool . '-engine', 'host-' . $tool];
        if ($tool === 'classroom') $scripts = ['student-identities', 'host-classroom'];
    } elseif ($is_host) {
        require $base . '/src/Sessions/Session_State_Policy.php';
        require $base . '/src/Addon/Whiteboard/Whiteboard_Host_Page_Handler.php';
        $handler = new TeachingTools\Addon\Whiteboard\Whiteboard_Host_Page_Handler();
        $scripts = array('host-audience', 'pdf-pages', 'whiteboard-render', 'realtime-client', 'host-whiteboard', 'qr-code');
    } else {
        require $base . '/src/Addon/Public_Join_Page_Handler.php';
        $handler = new TeachingTools\Addon\Public_Join_Page_Handler();
        $scripts = array('pdf-pages', 'whiteboard-render', 'whiteboard-viewer', 'realtime-client', 'activity-navigation', 'join');
    }
    $response = $handler->handle(new CodingPanda\OjPlatform\AddonApi\V1\AddonPageRequestV1());
    echo '<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">';
    echo '<link rel="stylesheet" href="/oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css">';
    // Read the styles from the actual registered bundles so the fixture cannot silently keep the retired UI.
    $registration = (string) file_get_contents($base . '/src/Addon/Oj_Platform_Registration.php');
    $fixture_tool = $tool === 'host' ? 'whiteboard' : $tool;
    $bundle_ids = $fixture_tool === 'hub' ? ['console_assets']
        : (in_array($fixture_tool, ['timer','seating','quickboard','quiz','timeattack','operations','whiteboard','classroom','picker','grouping','ladder'], true)
            ? [$fixture_tool . '_host_assets'] : ['join_base_assets','join_assets','join_quickboard_assets']);
    $styles = [];
    foreach ($bundle_ids as $bundle_id) {
        $key = "'addon.teaching_tools." . $bundle_id . "'";
        $offset = strpos($registration, $key);
        if ($offset === false || !preg_match('/array\(([^)]*)\)/s', substr($registration, $offset), $array)) {
            throw new \RuntimeException('Registered fixture style bundle missing: ' . $bundle_id);
        }
        preg_match_all("/'(resources\/css\/[^']+\.css)'/", $array[1], $paths);
        foreach ($paths[1] as $path) {
            if (!is_file($base . '/' . $path)) throw new \RuntimeException('Registered fixture style missing: ' . $path);
            $styles[$path] = true;
        }
    }
    foreach (array_keys($styles) as $path) echo '<link rel="stylesheet" href="/teaching-tools/' . esc_attr($path) . '">';
    if ($is_host) { echo '<script defer src="/teaching-tools/resources/vendor/qrcode-generator/qrcode.js"></script>'; }
    if ($share) echo '<script src="/share.js" data-endpoint="/action" data-nonce="fixture-nonce"></script>';
    foreach ($scripts as $script) { echo '<script defer src="/teaching-tools/resources/js/' . $script . '.js"></script>'; }
    echo '</head><body class="ojp-app"><main class="ojp-shell">' . $response->body . '</main></body></html>';
}
