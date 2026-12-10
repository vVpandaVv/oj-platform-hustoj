<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Modules\Migration\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\{CurrentAccountProvider,SchoolScope};
use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use DomainException;

/** Export authority is independent from permission to restore or administer an addon. */
final class BackupScopePolicy
{
    public function __construct(private CurrentAccountProvider $accounts, private SchoolScope $schools, private Authorization $permissions) {}

    public function choices(int $actor): array
    {
        $this->assertAccount($actor);
        $out=[['mode'=>'own','label'=>'내 자료·평가와 담당 학생의 제출·성적']];
        foreach ($this->schools->adminSchoolKeysOf($actor) as $school) {
            $out[]=['mode'=>'school','school'=>$school,'label'=>'담당 학교 전체 · 학교 '.($school===0?'기본':$school)];
        }
        if ($this->schools->isSiteOperator($actor) && $this->permissions->can($actor,'oj_manage_migration')) {
            $out[]=['mode'=>'global','label'=>'전체 학교의 플랫폼 데이터·첨부파일'];
        }
        return $out;
    }

    public function authorize(int $actor, string $mode, ?int $school=null): array
    {
        $this->assertAccount($actor);
        if (!in_array($mode,['own','school','global'],true) || ($mode!=='school' && $school!==null)) {
            throw new DomainException('백업 범위를 다시 선택하세요.');
        }
        if ($mode==='school' && ($school===null || $school<0 || !$this->schools->administers($actor,$school))) {
            throw new DomainException('해당 학교의 백업 권한이 없습니다.');
        }
        if ($mode==='global' && (!$this->schools->isSiteOperator($actor) || !$this->permissions->can($actor,'oj_manage_migration'))) {
            throw new DomainException('전체 학교 백업은 사이트 운영자만 실행할 수 있습니다.');
        }
        return ['mode'=>$mode,'global'=>$mode==='global','actor'=>$actor,'schoolKeys'=>$mode==='school'?[$school]:[]];
    }

    private function assertAccount(int $actor): void
    {
        $account=$this->accounts->current();
        if ($actor<1 || $account->identity()?->userId()!==$actor || $account->profile()?->userId()!==$actor
            || !$account->isActive() || $account->mustChangePassword() || !$this->permissions->can($actor,'oj_access_console')) {
            throw new DomainException('현재 계정의 백업 권한을 확인하세요.');
        }
    }
}
