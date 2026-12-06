<?php
declare(strict_types=1);
namespace OjPhysicalComputing\Support;

use InvalidArgumentException;
use OjPhysicalComputing\Storage\Installer;

final class Settings
{
    public const OPTION = 'oj_physical_computing_settings';
    public static function register(): void
    {
        // D-011: settings live only on the console page 실습 › 피지컬 컴퓨팅 › 설정 (no wp-admin settings screen).
        add_filter('site_status_tests', [self::class, 'healthTests']);
        add_filter('plugin_action_links_' . (function_exists('plugin_basename')?plugin_basename(OJ_PHYSICAL_COMPUTING_FILE):'oj-physical-computing/oj-physical-computing.php'), static function(array $links): array { if(PlatformAccess::canConfigure())array_unshift($links,'<a href="'.esc_url(self::consoleUrl()).'">설정</a>');return $links; });
        add_action('admin_notices',[self::class,'setupNotice']);
    }
    public static function consoleUrl(): string { return home_url('/oj-console/addons/oj-physical-computing/settings'); }
    public static function get(): array
    {
        $value = get_option(self::OPTION, []);
        return array_replace(['runnerUrl' => '', 'runnerToken' => '', 'retentionDays' => 365, 'deleteOnUninstall' => false], is_array($value) ? $value : []);
    }
    public static function connection(): array
    {
        $value = self::get();
        return [
            'url' => defined('OJ_PHYSICAL_COMPUTING_RUNNER_URL') ? (string) OJ_PHYSICAL_COMPUTING_RUNNER_URL : $value['runnerUrl'],
            'token' => defined('OJ_PHYSICAL_COMPUTING_RUNNER_TOKEN') ? (string) OJ_PHYSICAL_COMPUTING_RUNNER_TOKEN : $value['runnerToken'],
        ];
    }
    public static function configured(): bool
    {
        $value = self::connection();
        return $value['url'] !== '' && strlen($value['token']) >= 32;
    }
    public static function commands(): array {return self::installationCommands(dirname(OJ_PHYSICAL_COMPUTING_FILE),defined('ABSPATH')?(string)ABSPATH:'');}
    public static function adoptExistingRunnerConnection(): void
    {
        // Reuse installed infrastructure only. No exercise, lesson, score or feedback is imported.
        if(get_option(self::OPTION,null)!==null)return;
        $old=get_option('oj_microbit_settings',[]);if(!is_array($old))return;
        $url=defined('OJ_MICROBIT_RUNNER_URL')?(string)constant('OJ_MICROBIT_RUNNER_URL'):($old['runnerUrl']??'');
        $token=defined('OJ_MICROBIT_RUNNER_TOKEN')?(string)constant('OJ_MICROBIT_RUNNER_TOKEN'):($old['runnerToken']??'');
        try{if(!is_string($url)||!is_string($token)||$url===''||strlen($token)<32||strlen($token)>256||preg_match('/[^\x21-\x7e]/',$token))return;$url=self::validateUrl($url);
            add_option(self::OPTION,['runnerUrl'=>$url,'runnerToken'=>$token,'retentionDays'=>365,'deleteOnUninstall'=>false],'',false);
        }catch(\Throwable){/* Fresh setup remains available. */}
    }
    public static function setupNotice(): void
    {
        if(!PlatformAccess::canConfigure()||!function_exists('get_current_screen')||get_current_screen()?->id!=='plugins')return;
        echo '<div class="notice notice-info"><p><strong>피지컬 컴퓨팅</strong> · <a href="'.esc_url(self::consoleUrl()).'">실습 › 피지컬 컴퓨팅 › 설정에서 실행기 상태·설치·업데이트 명령 보기</a></p></div>';
    }
    /** D-013 site policy (one per site): labels for 운영 › 변경 기록; the token is recorded without its value. */
    public const POLICY_LABELS = ['runnerUrl' => '피지컬 컴퓨팅 실행기 주소', 'runnerToken' => '피지컬 컴퓨팅 실행기 인증키', 'retentionDays' => '피지컬 컴퓨팅 학생 기록 보관 기간', 'deleteOnUninstall' => '피지컬 컴퓨팅 삭제 시 데이터 삭제'];
    private const POLICY_KEYS = ['runnerUrl' => 'runner_url', 'runnerToken' => 'runner_token', 'retentionDays' => 'retention_days', 'deleteOnUninstall' => 'delete_on_uninstall'];
    /** Records changed settings through the Addon API 1.14 school gateway; older platforms: nothing. */
    public static function recordChanges(int $actor, array $before, array $after): void
    {
        $schools = \OjPhysicalComputing\Core\Plugin::schools();
        if ($schools === null || $actor < 1) { return; }
        foreach (self::POLICY_LABELS as $field => $label) {
            if (($before[$field] ?? null) === ($after[$field] ?? null)) { continue; }
            try { $schools->recordSiteChange($actor, self::POLICY_KEYS[$field], $label, $before[$field] ?? null, $after[$field] ?? null, $field === 'runnerToken'); }
            catch (\Throwable) { /* saved; the change log is best effort */ }
        }
    }
    public static function validateUrl(string $value): string
    {
        $value = rtrim(trim($value), '/');
        if ($value === '') { return ''; }
        $parts = parse_url($value);
        if (!is_array($parts) || !in_array($parts['scheme'] ?? '', ['http', 'https'], true)
            || empty($parts['host']) || isset($parts['user'], $parts['pass']) || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || preg_match('/[\x00-\x20\x7f]/', $value)) {
            throw new InvalidArgumentException('실행 서비스의 HTTP 또는 HTTPS 주소를 확인해 주세요.');
        }
        // Credentials are sent only to this administrator-selected origin; redirects are disabled.
        if ($parts['scheme'] === 'http' && !in_array(strtolower($parts['host']), ['localhost', '127.0.0.1', '[::1]', '::1', 'physical-computing-runner'], true)) {
            throw new InvalidArgumentException('원격 실행 서비스에는 HTTPS 주소를 사용해 주세요.');
        }
        return $value;
    }
    public static function sanitize(mixed $input): array
    {
        $old = self::get();
        if (!is_array($input)) { return $old; }
        try {
            $url = self::validateUrl(is_string($input['runnerUrl'] ?? null) ? $input['runnerUrl'] : '');
            $token = is_string($input['runnerToken'] ?? null) && $input['runnerToken'] !== '' ? trim($input['runnerToken']) : $old['runnerToken'];
            if ($token !== '' && (strlen($token) < 32 || strlen($token) > 256 || preg_match('/[^\x21-\x7e]/', $token))) {
                throw new InvalidArgumentException('서비스 인증키는 공백 없는 ASCII 32~256자로 설정해 주세요.');
            }
            $value = ['runnerUrl' => $url, 'runnerToken' => $token, 'retentionDays' => max(0, min(3650, (int) ($input['retentionDays'] ?? 365))),
                'deleteOnUninstall' => in_array($input['deleteOnUninstall'] ?? false, [true, 1, '1'], true)];
            if ($value !== $old) {
                do_action('oj_physical_computing_audit', 'settings_changed', get_current_user_id(), ['configured' => $url !== '' && $token !== '']);
                if (function_exists('oj_log_audit_event')) { oj_log_audit_event('physical_computing.settings_changed', '피지컬 컴퓨팅 실행기 설정 변경', ['actor_id' => get_current_user_id()]); }
            }
            return $value;
        } catch (InvalidArgumentException $e) { add_settings_error(self::OPTION, 'invalid', $e->getMessage()); return $old; }
    }
    private static function installationCommands(string $pluginRoot, string $wordpressRoot): array
    {
        $normalize = static function (string $path): string {
            if ($path === '' || preg_match('/[\x00-\x1f\x7f]/', $path)) { throw new InvalidArgumentException('설치 경로를 확인해 주세요.'); }
            $resolved = realpath($path);
            $path = str_replace('\\', '/', $resolved !== false ? $resolved : $path);
            if (!preg_match('~^(?:/|[A-Za-z]:/)~', $path)) { throw new InvalidArgumentException('절대 설치 경로를 확인해 주세요.'); }
            return $path === '/' || preg_match('~^[A-Za-z]:/$~', $path) ? $path : rtrim($path, '/');
        };
        // POSIX quoting is intentional: escapeshellarg follows the PHP host OS on Windows.
        $quote = static fn (string $path): string => "'" . str_replace("'", "'\"'\"'", $path) . "'";
        $pluginRoot = $normalize($pluginRoot); $wordpressRoot = $normalize($wordpressRoot);
        $install = 'sudo bash ' . $quote(rtrim($pluginRoot, '/') . '/runner/install.sh') . ' --wp-root ' . $quote($wordpressRoot);
        return ['install' => $install, 'check' => $install . ' --check'];
    }
    /** Console settings body (실습 › 피지컬 컴퓨팅 › 설정). Saving uses the admin REST route and the same option. */
    public static function consoleHtml(): string
    {
        if (!PlatformAccess::canConfigure()) { wp_die('설정을 변경할 권한이 없습니다.'); }
        $value = self::get(); $connection = self::connection();
        $lockedUrl = defined('OJ_PHYSICAL_COMPUTING_RUNNER_URL'); $lockedToken = defined('OJ_PHYSICAL_COMPUTING_RUNNER_TOKEN');
        $status = (new HttpRunner())->status();
        $html = '<section class="ojpc-section ojpc-settings-section"><div class="ojpc-section-heading"><h2>실행 서비스 상태</h2></div><div class="ojpc-section-body">'
            . '<p><strong data-pc-runner-state>' . (($status['ready'] ?? false) ? '연결됨' : '연결 필요') . '</strong> · <span data-pc-runner-message>' . esc_html($status['message']) . '</span></p>'
            . '<p class="ojpc-state">실행 버전: <span data-pc-runner-version>' . esc_html($status['runtimeVersion'] ?? '확인되지 않음') . '</span> · 데이터베이스: <span data-pc-database>'
            . (get_option('oj_physical_computing_schema_version') === Installer::SCHEMA_VERSION ? '준비됨' : '설치 상태 확인 필요') . '</span></p>'
            . '<div class="ojpc-toolbar" data-pc-runner-boards></div>'
            . '<div class="ojpc-actions"><button type="button" class="ojp-button" data-pc-runner-refresh>상태 새로고침</button><button type="button" class="ojp-button" data-pc-diagnostic>두 보드 실행 점검</button></div>'
            . '<div class="ojpc-diagnostics" data-pc-diagnostic-results aria-live="polite"></div></div></section>';
        $html .= '<section class="ojpc-section ojpc-settings-section"><div class="ojpc-section-heading"><h2>실행 서비스 연결 설정</h2></div><div class="ojpc-section-body">'
            . '<form class="ojpc-settings-form" data-pc-settings-form novalidate>'
            . '<div class="ojp-field"><label class="ojp-label" for="oj-physical-computing-url">실행 서비스 주소</label><input id="oj-physical-computing-url" class="ojp-input" type="url" name="' . self::OPTION . '[runnerUrl]" value="' . esc_attr($connection['url']) . '" placeholder="http://127.0.0.1:3038"' . ($lockedUrl ? ' disabled' : '') . ' data-pc-field="runnerUrl">'
            . '<p class="ojpc-state">같은 서버의 실행 서비스 또는 HTTPS 주소를 입력합니다. 학생에게 이 주소와 인증키를 전달하지 않습니다.' . ($lockedUrl ? ' wp-config.php 상수로 관리 중입니다.' : '') . '</p></div>'
            . '<div class="ojp-field"><label class="ojp-label" for="oj-physical-computing-token">실행 서비스 인증키</label><input id="oj-physical-computing-token" class="ojp-input" type="password" autocomplete="new-password" name="' . self::OPTION . '[runnerToken]" value="" placeholder="' . (strlen($connection['token']) >= 32 ? '저장된 인증키 유지' : '인증키') . '"' . ($lockedToken ? ' disabled' : '') . ' data-pc-field="runnerToken">'
            . '<p class="ojpc-state">32자 이상. 비워 두면 저장된 키를 유지합니다. wp-config.php 상수로도 설정할 수 있습니다.</p></div>'
            . '<div class="ojp-field"><label class="ojp-label" for="oj-physical-computing-retention">학생 기록 보관 기간(일)</label><input id="oj-physical-computing-retention" class="ojp-input" type="number" min="0" max="3650" required name="' . self::OPTION . '[retentionDays]" value="' . (int) $value['retentionDays'] . '" data-pc-field="retentionDays">'
            . '<p class="ojpc-state">기본 365일. 0은 기간 제한 없이 보관합니다. 과제는 보관 기간과 관계없이 유지합니다.</p></div>'
            . '<div class="ojp-field"><label><input type="checkbox" name="' . self::OPTION . '[deleteOnUninstall]" value="1"' . ($value['deleteOnUninstall'] ? ' checked' : '') . ' data-pc-field="deleteOnUninstall"> 플러그인 삭제 시 과제·프로젝트·채점 기록·설정도 제거</label></div>'
            . '<p class="ojpc-state" data-pc-settings-error role="alert"></p>'
            . '<div class="ojpc-actions"><button type="submit" class="ojp-button ojp-button--primary">저장</button></div></form></div></section>';
        $html .= '<section class="ojpc-section ojpc-settings-section"><div class="ojpc-section-heading"><h2>실행 서비스 설치·업데이트</h2></div><div class="ojpc-section-body">'
            . '<p>센서 시뮬레이션과 자동 채점에는 WordPress와 별도로 전용 실행 서비스가 필요합니다. WordPress와 같은 Ubuntu 24.04 amd64·systemd 서버의 관리자 SSH 터미널에서 아래 명령을 한 번 실행하세요.</p>'
            . '<p id="oj-physical-computing-install-help" class="ojpc-state">이 웹 화면은 복사할 명령만 표시합니다. 설치와 관리자 권한 명령은 서버 SSH에서 실행하며, 웹 요청으로 실행하지 않습니다.</p>';
        try {
            $commands = self::installationCommands(dirname(OJ_PHYSICAL_COMPUTING_FILE), defined('ABSPATH') ? (string) ABSPATH : '');
            $html .= '<div class="ojp-field ojpc-command"><label class="ojp-label" for="oj-physical-computing-install-command">설치·자동 연결 명령</label><input id="oj-physical-computing-install-command" type="text" class="ojp-input" readonly spellcheck="false" aria-describedby="oj-physical-computing-install-help" value="'
                . esc_attr($commands['install']) . '" data-pc-copy-source><p class="ojpc-state">의존성과 실행 서비스를 설치하고 이 WordPress에 연결합니다. 인증키는 설치 과정에서 자동으로 관리하며 명령에 입력하지 않습니다. WordPress 계정은 자동 판별하며 root 소유 파일은 www-data를 사용합니다. 실제 사이트 계정이 다르면 --wp-user 옵션으로 지정하세요.</p></div>'
                . '<div class="ojp-field ojpc-command"><label class="ojp-label" for="oj-physical-computing-check-command">설치 상태 진단 명령</label><input id="oj-physical-computing-check-command" type="text" class="ojp-input" readonly spellcheck="false" aria-describedby="oj-physical-computing-install-help" value="'
                . esc_attr($commands['check']) . '" data-pc-copy-source><p class="ojpc-state">명령 실행 뒤 상태 새로고침으로 실행 서비스 상태를 확인하세요. 다른 서버를 사용하거나 기존 연결을 직접 설정하려면 연결 설정을 사용합니다.</p></div>';
        } catch (InvalidArgumentException) { $html .= '<p>WordPress 설치 경로를 확인한 뒤 설치 안내서의 서버 명령을 사용해 주세요.</p>'; }
        return $html . '</div></section>';
    }
    public static function healthTests(array $tests): array
    {
        $tests['direct']['oj_physical_computing_runner'] = ['label' => '피지컬 컴퓨팅 실행기', 'test' => static function (): array {
            $status = (new HttpRunner())->status();
            return ['label' => '피지컬 컴퓨팅 실행기', 'status' => ($status['ready'] ?? false) ? 'good' : 'recommended',
                'badge' => ['label' => '피지컬 컴퓨팅', 'color' => 'blue'], 'description' => '<p>' . esc_html($status['message']) . '</p>',
                'actions' => '<p><a href="' . esc_url(self::consoleUrl()) . '">연결 설정</a></p>', 'test' => 'oj_physical_computing_runner'];
        }];
        $tests['direct']['oj_physical_computing_storage'] = ['label' => '피지컬 컴퓨팅 저장소와 정리 작업', 'test' => static function (): array {
            $ready = get_option('oj_physical_computing_schema_version') === Installer::SCHEMA_VERSION;
            $failed = get_option('oj_physical_computing_cleanup_error', false) || get_option('oj_physical_computing_privacy_cleanup_error', false) || get_option('oj_physical_computing_uninstall_error', false) || get_option('oj_physical_computing_pc_privacy_error', false);
            return ['label' => '피지컬 컴퓨팅 저장소와 정리 작업', 'status' => $ready && !$failed ? 'good' : 'recommended',
                'badge' => ['label' => '피지컬 컴퓨팅', 'color' => 'blue'],
                'description' => '<p>' . ($ready ? ($failed ? '자료 정리·개인정보 삭제 또는 플러그인 자료 제거에 오류가 있습니다. DB 권한과 WP-Cron을 확인해 주세요.' : '필수 스키마가 설치되어 있고 최근 정리 오류가 없습니다.') : '플러그인을 활성화하고 데이터베이스 스키마 업그레이드를 확인해 주세요.') . '</p>',
                'actions' => '', 'test' => 'oj_physical_computing_storage'];
        }];
        return $tests;
    }
}
