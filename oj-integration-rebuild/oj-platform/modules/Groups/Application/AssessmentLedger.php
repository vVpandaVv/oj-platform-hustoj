<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Application;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Auth\Contract\WordPressUserGateway;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupContextAccess;
use CodingPanda\OjPlatform\Modules\Groups\Domain\LearningGroup;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use CodingPanda\OjPlatform\Shared\Assessment\RubricGrading;
use CodingPanda\OjPlatform\Shared\Clock\Clock;
use DateTimeZone;
use DomainException;
use Throwable;

/** One authorization, idempotency and immutable event boundary for assessment writes. */
final class AssessmentLedger
{
    public function __construct(
        public readonly ApplicationDatabase $db,
        private readonly GroupContextAccess $groups,
        private readonly CurrentAccountProvider $accounts,
        private readonly WordPressUserGateway $users,
        private readonly Clock $clock
    ) {}

    public function actor(int $actor): void
    {
        $account = $this->accounts->current();
        if ($actor < 1 || $account->identity()?->userId() !== $actor || $account->profile()?->userId() !== $actor || !$account->isActive()
            || $account->mustChangePassword()) {
            throw new DomainException('로그인 상태와 계정 사용 권한을 확인하세요.');
        }
    }

    public function group(int $actor, int $id, bool $lock = false): LearningGroup
    {
        $this->actor($actor);
        if ($lock) {
            $row = $this->db->row('SELECT id, enabled, deleted_at FROM learning_groups WHERE id = %d FOR UPDATE', [$id]);
            if (!$row || !(int) $row['enabled'] || $row['deleted_at'] !== null) { throw new DomainException('사용할 수 없는 그룹입니다.'); }
        }
        $group = $this->groups->findById($id);
        if (!$group || !$group->isEnabled() || $group->isDeleted() || !$this->groups->canManage($actor, $group)) {
            throw new DomainException('이 그룹의 평가를 관리할 권한이 없습니다.');
        }
        return $group;
    }

    public function student(int $actor, int $group, int $student): void
    {
        $this->group($actor, $group);
        if ($student < 1 || !$this->groups->isActiveMember($group, $student)
            || !in_array($student, $this->groups->activeLearnerUserIds($group), true)) {
            throw new DomainException('현재 그룹의 활성 학생을 선택하세요.');
        }
    }

    public function self(int $actor, int $group, int $student): void
    {
        $this->actor($actor);
        $g = $this->groups->findById($group);
        if ($actor !== $student || !$g || !$g->isEnabled() || $g->isDeleted() || !$this->groups->isActiveMember($group, $actor)) {
            throw new DomainException('본인에게 공개된 보고서만 확인할 수 있습니다.');
        }
    }

    public function roster(int $actor, int $group): array
    {
        $this->group($actor, $group);
        $ids = $this->groups->activeLearnerUserIds($group);
        if (count($ids) > 5000) { throw new DomainException('대상 학생이 너무 많습니다. 그룹 범위를 나누어 주세요.'); }
        $names = [];
        foreach ($this->users->findMany($ids) as $user) { $names[$user->userId()] = $user->displayName(); }
        $rows = [];
        foreach ($ids as $id) { $rows[$id] = $names[$id] ?? '#'.$id; }
        return $rows;
    }

    public function managedGroups(int $actor): array
    {
        $this->actor($actor); $rows = [];
        foreach ($this->groups->managedBy($actor) as $group) {
            if ($group->isEnabled() && !$group->isDeleted() && $this->groups->canManage($actor, $group)) { $rows[$group->id()] = $group->name(); }
        }
        return $rows;
    }

    public function now(): string
    {
        return $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
    }

    public static function json(array $data): string
    {
        return json_encode($data, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION);
    }

    public static function data(?string $data): array
    {
        if ($data === null || $data === '') { return []; }
        $value = json_decode($data, true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($value)) { throw new DomainException('보관된 평가 자료를 확인할 수 없습니다.'); }
        return $value;
    }

    public function replay(int $actor, int $group, string $command, string $operation, array $request): ?array
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{11,159}$/D', $command)) { throw new DomainException('저장 요청의 식별자를 확인하세요.'); }
        $this->group($actor, $group);
        $prior = $this->db->row('SELECT request_hash, payload FROM group_assessment_events WHERE actor_id = %d AND command_key = %s', [$actor,$command]);
        if (!$prior) { return null; }
        $hash = RubricGrading::hash(['group'=>$group,'operation'=>$operation,'request'=>$request]);
        if (!hash_equals((string) $prior['request_hash'], $hash)) { throw new DomainException('같은 요청 식별자의 내용이 바뀌었습니다.'); }
        return self::data($prior['payload'])['response'] ?? [];
    }

    public function write(int $actor, int $group, string $command, string $operation, array $request, callable $execute): array
    {
        if (!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.:-]{11,159}$/D', $command)) { throw new DomainException('저장 요청의 식별자를 확인하세요.'); }
        $this->group($actor, $group);
        $hash = RubricGrading::hash(['group'=>$group, 'operation'=>$operation, 'request'=>$request]);
        $this->db->beginTransaction();
        try {
            $this->group($actor, $group, true);
            $prior = $this->db->row('SELECT request_hash, payload FROM group_assessment_events WHERE actor_id = %d AND command_key = %s FOR UPDATE', [$actor, $command]);
            if ($prior) {
                if (!hash_equals((string) $prior['request_hash'], $hash)) { throw new DomainException('같은 저장 요청에 다른 내용이 포함되었습니다. 새 요청으로 다시 확인하세요.'); }
                $result = self::data($prior['payload'])['response'] ?? [];
                $this->db->commit();
                return $result;
            }
            $result = $execute();
            if (!is_array($result)) { throw new DomainException('평가 처리 결과를 저장하지 못했습니다.'); }
            $entity = str_starts_with($operation, 'gradebook_') ? 'gradebook'
                : (str_starts_with($operation, 'report_') ? 'report' : 'manual');
            if ($this->db->insert('group_assessment_events', ['group_id'=>$group, 'actor_id'=>$actor,
                'entity_type'=>$entity,'entity_id'=>(int) ($result['activity'] ?? $result['id'] ?? 0),'user_id'=>(int) ($result['student'] ?? 0),
                'command_key'=>$command, 'operation'=>$operation, 'request_hash'=>$hash,
                'payload'=>self::json(['request'=>$request, 'response'=>$result]), 'created_at'=>$this->now()]) < 1) {
                throw new DomainException('평가 변경 이력을 저장하지 못했습니다.');
            }
            $this->db->commit();
            return $result;
        } catch (Throwable $error) {
            $this->db->rollBack();
            throw $error;
        }
    }
}
