<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\WordPress;

use CodingPanda\OjPlatform\Shared\Assessment\AssessmentArchive;
use CodingPanda\OjPlatform\Shared\Assessment\AssessmentRequirements;
use CodingPanda\OjPlatform\Shared\Assessment\ImportWrites;
use DomainException;
use RuntimeException;
use Throwable;

final class AssessmentSharing
{
    private const ACTION = 'oj_assessment_share_v2';

    public static function register(): void
    {
        add_action('admin_post_'.self::ACTION, [self::class, 'handle']);
        add_filter('oj_platform_assessment_share_head', [self::class, 'head']);
        add_action('oj_assessment_share_upload_button', static function (string $kind): void {
            echo self::button($kind);
        });
        add_action('oj_assessment_share_download_button', static function (string $kind, string|int $ref): void {
            echo self::button($kind, (string)$ref);
        }, 10, 2);
        add_action('oj_assessment_share_recover', static fn(string $key) => self::maintenance($key, false));
        add_action('oj_assessment_share_expire_receipt', static fn(string $key) => self::maintenance($key, true));
    }

    private static function button(string $kind, ?string $ref = null): string
    {
        return '<button type="button" class="ojp-button" data-oj-share-kind="'.esc_attr($kind).'"'
            .($ref === null ? '' : ' data-oj-share-ref="'.esc_attr($ref).'"').'>'
            .($ref === null ? '평가 업로드' : '평가 다운로드').'</button>';
    }

    public static function head(string $html): string
    {
        if (!is_user_logged_in()) {
            return $html;
        }
        return $html.'<script src="'.esc_url(plugins_url('resources/ui/js/assessment-share.js', OJ_PLATFORM_FILE))
            .'" data-endpoint="'.esc_url(admin_url('admin-post.php')).'" data-nonce="'.esc_attr(wp_create_nonce(self::ACTION)).'"></script>';
    }

    public static function handle(): void
    {
        $actor = get_current_user_id();
        if (!$actor || ($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST' || !check_ajax_referer(self::ACTION, 'nonce', false)) {
            wp_send_json_error(['message'=>'로그인한 교사 화면을 다시 열어 주세요.'], 403);
        }
        $temp = null;
        try {
            $providers = apply_filters('oj_assessment_share_providers_v2', []);
            $mode = $_POST['operation'] ?? '';
            if ($mode === 'export') {
                $kind = AssessmentArchive::kind($_POST['kind'] ?? null);
                $ref = $_POST['ref'] ?? null;
                if (!is_string($ref) || !preg_match('/^[a-zA-Z0-9._:-]{1,160}$/D', $ref)) {
                    throw new DomainException('다운로드할 평가를 선택해 주세요.');
                }
                $provider = self::provider($providers, $kind, $actor);
                $versions = [$kind=>AssessmentRequirements::schema($provider['share_schema'] ?? 1)];
                $item = self::trackExport($provider['export'], $actor, $ref, $versions);
                if (!is_array($item) || !is_string($item['title'] ?? null) || !is_array($item['definition'] ?? null)
                    || !is_array($item['files'] ?? null)) {
                    throw new DomainException('평가를 파일로 저장할 수 없습니다.');
                }
                $temp = tempnam(get_temp_dir(), 'oj-eval-');
                if (!$temp) {
                    throw new RuntimeException('temporary file');
                }
                register_shutdown_function(static function (string $path): void {
                    if (is_file($path)) unlink($path);
                }, $temp);
                foreach (AssessmentRequirements::links($kind, $item['definition']) as $dependency => $links) {
                    $adapter = self::provider($providers, $dependency, $actor);
                    $versions[$dependency] = AssessmentRequirements::schema($adapter['share_schema'] ?? 1);
                }
                AssessmentArchive::write($temp, $kind, $item['definition'], $item['files'], $versions);
                $name = sanitize_file_name($item['title']) ?: '평가';
                nocache_headers();
                header('Content-Type: application/zip');
                header('X-Content-Type-Options: nosniff');
                header("Content-Disposition: attachment; filename=\"assessment.ojeval.zip\"; filename*=UTF-8''".rawurlencode($name.'.ojeval.zip'));
                readfile($temp);
                unlink($temp);
                $temp = null;
                exit;
            }
            if ($mode !== 'import') {
                throw new DomainException('평가 공유 요청을 확인해 주세요.');
            }
            self::provider($providers, AssessmentArchive::kind($_POST['kind'] ?? null), $actor);
            $file = $_FILES['assessment'] ?? null;
            $id = $_POST['request_id'] ?? null;
            if (!is_string($id) || !preg_match('/^[0-9a-f-]{36}$/Di', $id) || !is_array($file)
                || ($file['error'] ?? null) !== UPLOAD_ERR_OK || !is_string($file['tmp_name'] ?? null) || !is_uploaded_file($file['tmp_name'])) {
                throw new DomainException('평가 파일 하나를 선택해 주세요. 서버의 파일 업로드 한도도 확인해 주세요.');
            }
            $package = AssessmentArchive::read($file['tmp_name']);
            $provider = self::provider($providers, $package['kind'], $actor);
            $links = AssessmentRequirements::links($package['kind'], $package['definition']);
            foreach ($package['requires'] as $dependency => $schema) {
                $adapter = self::provider($providers, $dependency, $actor);
                AssessmentRequirements::checkAdapter($dependency, $schema, $adapter, $links[$dependency] ?? []);
            }
            $key = 'oj_share_receipt_'.hash('sha256', $actor.':'.$id);
            $result = self::restore($key, hash_file('sha256', $file['tmp_name']), $actor, $provider, $package);
            wp_send_json_success($result);
        } catch (DomainException $e) {
            wp_send_json_error(['message'=>$e->getMessage()], 422);
        } catch (Throwable $e) {
            error_log('OJ assessment share: '.get_class($e));
            wp_send_json_error(['message'=>'평가 파일 처리에 실패했습니다. 서버 저장소와 평가 도구 상태를 확인해 주세요.'], 500);
        } finally {
            if (is_string($temp) && is_file($temp)) {
                unlink($temp);
            }
        }
    }

    /** Observe nested adapter calls in this export, including third-party providers. */
    private static function trackExport(callable $export, int $actor, string $ref, array &$versions): array
    {
        $observe = static function (array $registered) use (&$versions): array {
            foreach ($registered as $kind => &$adapter) {
                if (!is_callable($adapter['export'] ?? null)) { continue; }
                $original = $adapter['export'];
                $schema = $adapter['share_schema'] ?? 1;
                $adapter['export'] = static function (int $owner, string $source) use ($kind, $original, $schema, &$versions): array {
                    $item = $original($owner, $source);
                    $versions[AssessmentArchive::kind($kind)] = AssessmentRequirements::schema($schema);
                    return $item;
                };
            }
            unset($adapter);
            return $registered;
        };
        add_filter('oj_assessment_share_providers_v2', $observe, PHP_INT_MAX);
        try {
            return self::exportSnapshot($export, $actor, $ref);
        } finally {
            remove_filter('oj_assessment_share_providers_v2', $observe, PHP_INT_MAX);
        }
    }

    private static function exportSnapshot(callable $export, int $actor, string $ref): array
    {
        global $wpdb;
        // One committed view covers the parent assessment and every linked activity on this connection.
        if ($wpdb->query('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ') === false
            || $wpdb->query('START TRANSACTION WITH CONSISTENT SNAPSHOT') === false) {
            throw new RuntimeException('Could not start the assessment snapshot.');
        }
        try {
            $item = $export($actor, $ref);
            if (!is_array($item) || $wpdb->query('COMMIT') === false) {
                throw new RuntimeException('Could not complete the assessment snapshot.');
            }
            return $item;
        } catch (Throwable $error) {
            $wpdb->query('ROLLBACK');
            throw $error;
        }
    }

    private static function provider(array $providers, string $kind, int $actor): array
    {
        $provider = $providers[$kind] ?? null;
        if (!is_array($provider) || !is_callable($provider['can_import'] ?? null) || !is_callable($provider['export'] ?? null)
            || !is_callable($provider['import'] ?? null)) {
            throw new DomainException('이 평가에 필요한 도구가 활성화되어 있지 않습니다 ('.$kind.').');
        }
        if (!($provider['can_import'])($actor)) {
            throw new DomainException('이 평가를 관리할 권한이 필요합니다.');
        }
        return $provider;
    }

    private static function maintenance(string $key, bool $expire): void
    {
        if (!preg_match('/^oj_share_receipt_[a-f0-9]{64}$/D', $key)) { return; }
        try {
            $journal = AssessmentImportJournal::open($key);
            try {
                $journal->recover(self::readReceipt(...));
                if ($expire) {
                    delete_option($key);
                } elseif (self::readReceipt($key) !== null && !wp_next_scheduled('oj_assessment_share_expire_receipt', [$key])) {
                    wp_schedule_single_event(time() + 2 * DAY_IN_SECONDS, 'oj_assessment_share_expire_receipt', [$key]);
                }
            } finally { $journal->close(); }
        } catch (Throwable $error) {
            error_log('OJ assessment recovery pending: '.get_class($error));
            wp_schedule_single_event(time() + 900, $expire ? 'oj_assessment_share_expire_receipt' : 'oj_assessment_share_recover', [$key]);
        }
    }

    private static function readReceipt(string $key): ?array
    {
        global $wpdb;
        // A locking read on the primary waits even when a lost COMMIT acknowledgement leaves the outcome unclear.
        $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", $key), ARRAY_A);
        if (!empty($wpdb->last_error) || ($row !== null && (!is_array($row) || empty($row['option_value'])))) {
            throw new RuntimeException('Assessment commit status is unknown.');
        }
        return $row === null ? null : json_decode($row['option_value'],true,flags:JSON_THROW_ON_ERROR);
    }

    private static function restore(string $key, string $digest, int $actor, array $provider, array $package): array
    {
        $journal = AssessmentImportJournal::open($key);
        try {
            $journal->recover(self::readReceipt(...));
            if (!wp_next_scheduled('oj_assessment_share_recover', [$key])) {
                $scheduled = wp_schedule_single_event(time() + 900, 'oj_assessment_share_recover', [$key]);
                if ($scheduled === false) { throw new RuntimeException('Could not schedule assessment recovery.'); }
            }
            return self::importTransaction($journal,$key,$digest,$actor,$provider,$package);
        } finally { $journal->close(); }
    }

    private static function importTransaction(AssessmentImportJournal $journal, string $key, string $digest, int $actor, array $provider, array $package): array
    {
        global $wpdb;
        $committing = false;
        $recordFile = ImportWrites::file(...);
        $undo = [];
        $finish = [];
        $registerUndo = static function (callable $fn) use (&$undo): void { $undo[] = $fn; };
        $registerFinish = static function (callable $fn) use (&$finish): void { $finish[] = $fn; };
        if ($wpdb->query('START TRANSACTION') === false) {
            throw new RuntimeException('begin');
        }
        add_action('oj_assessment_share_on_rollback', $registerUndo);
        add_action('oj_assessment_share_on_finish', $registerFinish);
        try {
            $insert = $wpdb->query($wpdb->prepare("INSERT INTO {$wpdb->options} (option_name,option_value,autoload) VALUES (%s,'','no') ON DUPLICATE KEY UPDATE option_name=VALUES(option_name)", $key));
            if ($insert === false) {
                throw new RuntimeException('reserve');
            }
            // wpdb::get_var() maps an existing empty option_value to null on a first upload.
            $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name=%s FOR UPDATE", $key), ARRAY_A);
            if (!is_array($row) || !is_string($row['option_value'] ?? null)) { throw new RuntimeException('receipt'); }
            $saved = $row['option_value'];
            if ($saved !== '') {
                $receipt = json_decode($saved, true, flags: JSON_THROW_ON_ERROR);
                if (($receipt['digest'] ?? null) !== $digest) {
                    throw new DomainException('같은 업로드 요청에 다른 파일이 선택되었습니다.');
                }
                $result = $receipt['result'];
            } else {
                $attempt = $journal->start($digest);
                ImportWrites::begin($journal->append(...));
                add_action('oj_assessment_share_plan_file', $recordFile, 10, 3);
                $result = ($provider['import'])($actor, $package['definition'], $package['files']);
                if (!is_array($result) || !is_scalar($result['ref'] ?? null) || !is_string($result['url'] ?? null)
                    || !wp_validate_redirect($result['url'], '')) {
                    throw new RuntimeException('invalid result');
                }
                $result = ['kind'=>$package['kind'], 'ref'=>(string)$result['ref'], 'url'=>$result['url']];
                $receipt = json_encode(['digest'=>$digest,'attempt'=>$attempt,'result'=>$result], JSON_THROW_ON_ERROR);
                if (!$wpdb->update($wpdb->options, ['option_value'=>$receipt], ['option_name'=>$key])) {
                    throw new RuntimeException('save receipt');
                }
            }
            $committing = true;
            if ($wpdb->query('COMMIT') === false) {
                throw new RuntimeException('commit');
            }
        } catch (Throwable $e) {
            $rolledBack = $wpdb->query('ROLLBACK') !== false;
            if ($rolledBack && (!$committing || self::readReceipt($key) === null)) {
                foreach (array_reverse($undo) as $fn) {
                    try { $fn(); } catch (Throwable $cleanup) { error_log('OJ assessment import cleanup: '.get_class($cleanup)); }
                }
            }
            if ($rolledBack) { $journal->recover(self::readReceipt(...)); }
            throw $e;
        } finally {
            remove_action('oj_assessment_share_plan_file', $recordFile);
            ImportWrites::finish();
            remove_action('oj_assessment_share_on_rollback', $registerUndo);
            remove_action('oj_assessment_share_on_finish', $registerFinish);
            foreach (array_reverse($finish) as $fn) {
                try { $fn(); } catch (Throwable $cleanup) { error_log('OJ assessment finalization: '.get_class($cleanup)); }
            }
        }
        $confirmed = self::readReceipt($key);
        if (($confirmed['digest'] ?? '') !== $digest || ($confirmed['result'] ?? null) !== $result) {
            throw new RuntimeException('Could not confirm the assessment commit. Retry the upload.');
        }
        $journal->recover(self::readReceipt(...));
        if (!wp_next_scheduled('oj_assessment_share_expire_receipt', [$key])) {
            wp_schedule_single_event(time() + 2 * DAY_IN_SECONDS, 'oj_assessment_share_expire_receipt', [$key]);
        }
        return $result;
    }
}
