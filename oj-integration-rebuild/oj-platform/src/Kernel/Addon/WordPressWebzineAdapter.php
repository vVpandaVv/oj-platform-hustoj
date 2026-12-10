<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use Closure;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRegistrationGatewayV1;
use CodingPanda\OjPlatform\Shared\Ai\DestinationGuardedAiTaskRouter;
use CodingPanda\ScienceWebzine\EditorialUi;
use DomainException;
use Throwable;

/** WordPress hooks, transport and WP-CLI for the otherwise host-managed Webzine runtime. */
final class WordPressWebzineAdapter
{
    public function registerHost(
        AddonRegistrationGatewayV1 $gateway,
        string $platformDir,
        DestinationGuardedAiTaskRouter $ai,
        Closure $routePath,
        Closure $actor,
        Closure $permissions,
        Closure $report
    ): void {
        try {
            $source = function_exists('apply_filters') ? \apply_filters('oj_platform_webzine_upload_source', null) : null;
            $legacy = defined('OJ_WEBZINE_STORAGE') ? constant('OJ_WEBZINE_STORAGE') : getenv('OJ_WEBZINE_STORAGE');
            if ($source === null && (! is_string($legacy) || $legacy === '')) {
                return;
            }
            if ($source !== null) {
                if (! is_array($source)) {
                    return;
                }
                if (array_key_exists('runtime', $source)) {
                    if (! is_array($source['runtime'])) {
                        throw new DomainException('webzine_upload_invalid');
                    }
                    foreach (['database', 'locked', 'job', 'receipt', 'start_receipt', 'finish_receipt'] as $callback) {
                        if (! is_callable($source['runtime'][$callback] ?? null)) {
                            throw new DomainException('webzine_upload_invalid');
                        }
                    }
                } elseif (! is_string($source['storage'] ?? null) || $source['storage'] === '') {
                    return;
                }
            }

            $host = new WebzineHost($platformDir, $ai, $routePath, $actor, $permissions, $source, $this);
            $host->register($gateway);
            if ($source !== null && function_exists('add_action')) {
                \add_action('oj_science_webzine_editorial_tick', function () use ($host, $source, $report): void {
                    if (! $this->allowsScheduledExecution($source)) {
                        return;
                    }
                    foreach (['runPulse' => 'OJ_WEBZINE_PULSE', 'runMonthly' => 'OJ_WEBZINE_MONTHLY'] as $job => $flag) {
                        if ((string) ($source['setting'])($flag) !== '1') {
                            continue;
                        }
                        try {
                            $host->{$job}(time());
                        } catch (Throwable $error) {
                            $report($error);
                        }
                    }
                });
            }
        } catch (Throwable $error) {
            $report($error);
        }
    }

    /** @return list<string> */
    public function webRoots(): array
    {
        return [defined('ABSPATH') ? (string) constant('ABSPATH') : '', $_SERVER['DOCUMENT_ROOT'] ?? ''];
    }

    public function pluginDirectory(): string|false
    {
        return defined('WP_PLUGIN_DIR') ? realpath((string) constant('WP_PLUGIN_DIR')) : false;
    }

    public function allowsScheduledExecution(?array $source): bool
    {
        return $source !== null
            && is_callable($source['setting'] ?? null)
            && (string) ($source['setting'])('OJ_WEBZINE_SCHEDULE') === '1'
            && $this->isDoingCron();
    }

    public function isDoingCron(): bool
    {
        return function_exists('wp_doing_cron') && \wp_doing_cron();
    }

    public function supportsEditorialActions(): bool
    {
        return function_exists('add_action');
    }

    public function registerEditorialAction(EditorialUi $ui, Closure $actor, Closure $school): void
    {
        \add_action('admin_post_' . EditorialUi::ACTION, static function () use ($ui, $actor, $school): void {
            try {
                $user = $actor();
                if (! is_int($user) || $user < 1 || $user !== (int) \get_current_user_id()) {
                    throw new DomainException('denied');
                }
                $scope = $school($user);
                $url = $ui->submit($user, $scope, (string) ($_SERVER['REQUEST_METHOD'] ?? ''), \wp_unslash($_POST), time());
            } catch (Throwable $error) {
                $code = $error instanceof DomainException ? $error->getMessage() : 'unavailable';
                $label = match ($code) {
                    'denied' => '권한이 없거나 세션이 끝났어요. 웹진 화면을 다시 열어 주세요.',
                    'invalid_topic' => '개인정보나 링크 없이 주제만 적어 주세요.',
                    'suggestion_limit' => '이번 추천 가능 횟수를 모두 사용했어요.',
                    'stale_revision' => '검토본이 바뀌었어요. 새로고침하고 다시 확인해 주세요.',
                    'review_required' => '검토 항목을 모두 확인해 주세요.',
                    'rewrite_limit', 'rewrite_already_attempted' => '이 검토본의 같은 기사 재작성 요청은 반복할 수 없어요. 직접 수정해 주세요.',
                    'invalid_feedback' => '개인정보·링크 없이 수정 의견을 2~220자로 적어 주세요.',
                    'rewrite_evidence_missing' => '이 기사에 저장된 공개 근거를 확인할 수 없어요. 기존 원고를 유지했어요.',
                    'invalid_text', 'invalid_body_length' => '제목·요약·본문의 글자 수를 확인해 주세요. 기존 원고를 유지했어요.',
                    default => '처리하지 못했어요. 웹진 화면을 다시 열어 확인해 주세요.',
                };
                \wp_die($label, '이달의 발견', ['response' => $code === 'denied' ? 403 : 422]);
                return;
            }
            if (\wp_safe_redirect($url, 303)) {
                exit;
            }
            \wp_die('처리는 완료했어요. 웹진을 다시 열어 확인해 주세요.', '이달의 발견', ['response' => 200]);
        });
    }

    public function downloadFeed(string $url): string
    {
        if (! function_exists('wp_safe_remote_get')) {
            throw new DomainException('feed_http_failed');
        }
        $response = \wp_safe_remote_get($url, ['timeout' => 12, 'redirection' => 0, 'sslverify' => true, 'limit_response_size' => 2_000_001]);
        if (\is_wp_error($response) || (int) \wp_remote_retrieve_response_code($response) !== 200) {
            throw new DomainException('feed_http_failed');
        }
        return (string) \wp_remote_retrieve_body($response);
    }

    public function registerCli(Closure $initialize, Closure $draft, Closure $pulse, Closure $monthly): void
    {
        if (PHP_SAPI !== 'cli' || ! defined('WP_CLI') || ! WP_CLI || ! class_exists('WP_CLI')) {
            return;
        }
        \WP_CLI::add_command('oj-webzine init', function (array $args) use ($initialize): void {
            $this->cli($args, static function () use ($initialize): void {
                $initialize();
                \WP_CLI::success('Webzine storage initialized.');
            });
        });
        \WP_CLI::add_command('oj-webzine draft', function (array $args) use ($draft): void {
            $this->cli($args, static function (string $key) use ($draft): void {
                $result = $draft($key);
                \WP_CLI::success('Review revision ' . (int) $result['revision'] . ' is ready; not published.');
            }, 1);
        });
        \WP_CLI::add_command('oj-webzine pulse', function (array $args) use ($pulse): void {
            $this->cli($args, static function () use ($pulse): void {
                $report = $pulse();
                if (is_callable(['WP_CLI', 'line'])) {
                    \WP_CLI::line(json_encode($report, JSON_THROW_ON_ERROR));
                }
                foreach ($report as $result) {
                    if (! str_starts_with($result, 'saved_') && ! in_array($result, ['no_due_slot', 'draft_saved', 'already_saved'], true)) {
                        \WP_CLI::error('One or more Webzine pulse steps are blocked; see the preceding status.');
                    }
                }
                \WP_CLI::success('Webzine pulse completed without staging or publishing an issue.');
            });
        });
        \WP_CLI::add_command('oj-webzine monthly', function (array $args) use ($monthly): void {
            $this->cli($args, static function () use ($monthly): void {
                $report = $monthly();
                if (is_callable(['WP_CLI', 'line'])) {
                    \WP_CLI::line(json_encode($report, JSON_THROW_ON_ERROR));
                }
                \WP_CLI::success('Webzine monthly slot processed.');
            });
        });
    }

    private function cli(array $args, callable $action, int $count = 0): void
    {
        try {
            if (count($args) !== $count) {
                throw new DomainException('invalid_cli_args');
            }
            $action(...$args);
        } catch (Throwable) {
            \WP_CLI::error('Webzine job blocked. Check the bundle, private job file, storage and AI assignment.');
        }
    }
}
