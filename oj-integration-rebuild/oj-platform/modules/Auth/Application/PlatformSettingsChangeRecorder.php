<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Auth\Application;

use CodingPanda\OjPlatform\Modules\Settings\Contract\SecretReference;
use CodingPanda\OjPlatform\Modules\Settings\Contract\SettingsSaveObserver;

/**
 * D-013 phase 3: records saves of the platform settings an admin edits.
 * Internal state (install state, route signature, last error …) is not a
 * policy change and is not recorded. Secret settings record only that they
 * changed, never their values.
 */
final class PlatformSettingsChangeRecorder implements SettingsSaveObserver
{
    public const LABELS = [
        'site' => '사이트 기본 정보',
        'public_menu' => '학생 메뉴',
        'home' => '홈 화면',
        'feature_flags' => '기능 켜기·끄기',
        'judge_database' => '채점 DB 연결',
        'smtp' => '메일 발송(SMTP)',
        'ai_provider' => 'AI 연결 프로필',
        'ai_task_routing' => '작업별 AI 배정',
        'registration' => '회원가입',
        'login_security' => '로그인 보안',
        'problem_test_data' => '테스트 데이터',
        'submission' => '제출 설정',
        'submission_display' => '제출 화면',
        'submission_rules' => '제출 규칙',
        'private_execution' => '코드 실행',
        'blockly' => '블록 코딩',
        'ai_feedback' => 'AI 피드백',
        'learning_assistance' => '학습 도우미',
        'board' => '게시판·공지',
        'messaging' => '쪽지',
        'system' => '시스템 설정',
    ];

    /** @param \Closure(): int $currentUserId */
    public function __construct(
        private readonly ChangeLogService $changes,
        private readonly \Closure $currentUserId
    ) {
    }

    public function saved(string $key, mixed $before, mixed $after): void
    {
        if (! isset(self::LABELS[$key])) {
            return;
        }
        $sensitive = $before instanceof SecretReference || $after instanceof SecretReference;
        if ($before instanceof SecretReference && $after instanceof SecretReference && $before->value() === $after->value()) {
            return;
        }
        $this->changes->recordSite(($this->currentUserId)(), 'platform', $key, self::LABELS[$key], $before, $after, $sensitive);
    }
}
