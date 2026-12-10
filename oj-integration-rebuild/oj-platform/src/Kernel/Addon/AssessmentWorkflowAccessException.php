<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Kernel\Addon;

use DomainException;
use InvalidArgumentException;

/** Fixed, content-free policy reasons; this exception never grants access. */
final class AssessmentWorkflowAccessException extends DomainException
{
    private const FAILURES = [
        'account_login_required' => ['로그인한 뒤 평가를 이용해 주세요.', 403],
        'account_identity_mismatch' => ['본인 계정으로 다시 로그인해 주세요.', 403],
        'account_profile_required' => ['계정 기본 정보를 완료한 뒤 평가를 이용해 주세요.', 403],
        'account_inactive' => ['계정 이용 상태를 확인해 주세요. 담당 교사나 관리자에게 문의해 주세요.', 403],
        'account_password_change_required' => ['비밀번호를 변경한 뒤 평가를 이용해 주세요.', 403],
        'catalog_not_ready' => ['평가 기능 연결을 준비 중입니다. 잠시 후 다시 시도해 주세요.', 503],
        'workflow_disabled' => ['공통 평가 결과 기능이 비활성화되어 있습니다. 관리자에게 문의해 주세요.', 403],
        'addon_bridge_disabled' => ['추가 기능 연결이 비활성화되어 있습니다. 관리자에게 문의해 주세요.', 403],
        'source_unavailable' => ['사용할 수 없는 평가 자료입니다.', 403],
        'permission_denied' => ['평가 작업 권한이 없습니다.', 403],
    ];

    public function __construct(private readonly string $reason)
    {
        [$message, $status] = self::FAILURES[$reason] ?? throw new InvalidArgumentException('Unknown assessment access reason');
        parent::__construct($message, $status);
    }

    public function reason(): string { return $this->reason; }
}
