<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use CodingPanda\OjPlatform\AddonApi\V1\{AddonAssignmentRosterGatewayV1, AddonAssignmentRosterQueryV1, AddonContextAccessRequestV1,
    AddonContextGatewayV1, AddonTeachingContextQueryV1};
use OJ\EssayInterview\Core\Plugin;
use RuntimeException;

final class Roster
{
    private const UNAVAILABLE = '학급 명단을 조회하지 못했습니다. 명단을 다시 불러와 주세요.';

    private function __construct(private readonly int $teacher, private readonly AddonContextGatewayV1 $gateway,
        private readonly array $contexts) {}

    private static function forTeacher(int $teacher, array $types = ['class', 'group']): self
    {
        $gateway = Plugin::runtime()?->contexts();
        if (!$gateway instanceof AddonContextGatewayV1) {
            throw new RuntimeException('담당 학생 명단을 불러올 수 없습니다. 플랫폼 연결을 확인해 주세요.');
        }
        $contexts = [];
        $seen = [];
        $cursor = '';
        do {
            $page = $gateway->listTeachingContexts(new AddonTeachingContextQueryV1($teacher, $types, '', $cursor, 100));
            if (!$page->isSuccessful()) {
                throw new RuntimeException('담당 학급과 그룹을 조회하지 못했습니다.');
            }
            foreach ($page->items() as $context) {
                if ($context->lifecycleState() === 'active' && in_array($context->type(), $types, true)) {
                    $contexts[] = $context;
                }
            }
            $cursor = $page->nextCursor();
            if ($cursor !== '' && isset($seen[$cursor])) {
                throw new RuntimeException('명단 페이지를 확인하지 못했습니다. 다시 시도해 주세요.');
            }
            $seen[$cursor] = true;
        } while ($cursor !== '');
        return new self($teacher, $gateway, $contexts);
    }

    // A positive decision requires both teaching rights and this learner's active membership.
    // An unavailable context can never grant access or cancel a grant from another context.
    private function canAssign(int $learner): ?bool
    {
        $unavailable = false;
        foreach ($this->contexts as $context) {
            $decision = $this->gateway->authorize(new AddonContextAccessRequestV1($this->teacher,
                $context->type(), $context->id(), 'assign', $learner, $context->revision()));
            if ($decision->isAllowed() && $decision->snapshot()?->lifecycleState() === 'active') {
                return true;
            }
            if ($decision->code() === 'addon_context_unavailable') {
                $unavailable = true;
            }
        }
        return $unavailable ? null : false;
    }

    public static function allowsAll(int $teacher, array $learners): bool
    {
        $ids = [];
        foreach ($learners as $learner) {
            // wpdb returns numeric columns as strings; reject lossy casts and malformed IDs.
            if (is_string($learner) && preg_match('/\A[1-9][0-9]*\z/', $learner)
                && (string) (int) $learner === $learner) {
                $learner = (int) $learner;
            }
            if (!is_int($learner) || $learner < 1) {
                return false;
            }
            $ids[$learner] = $learner;
        }
        $roster = self::forTeacher($teacher);
        foreach ($ids as $learner) {
            $allowed = $roster->canAssign($learner);
            if ($allowed === null) {
                throw new RuntimeException(self::UNAVAILABLE);
            }
            if (!$allowed) {
                return false;
            }
        }
        return true;
    }

    /** All assignees must still be in scope. Share roster pages across targets in this read only. */
    public static function readableTargets(int $teacher, array $targets, array $members, bool $strictUnavailable = false): array
    {
        $cache = [];
        $learners = static function (string $type, string $id) use ($teacher, &$cache, $strictUnavailable): ?array {
            $key = $type . ':' . $id;
            if (!array_key_exists($key, $cache)) {
                try { $cache[$key] = array_fill_keys(self::expand($teacher,$type,$id)['learners'], true); }
                catch (RuntimeException $error) {
                    if ($strictUnavailable && $error->getCode() !== 403) { throw $error; }
                    $cache[$key] = null;
                }
            }
            return $cache[$key];
        };
        $visible = $individuals = $needed = [];
        foreach ($targets as $t) {
            $ids = array_fill_keys($members[$t['id']] ?? [], true);
            if ($t['context_type'] === 'individual') { $individuals[$t['id']] = $ids; $needed += $ids; continue; }
            $set = $learners($t['context_type'], $t['context_id']);
            if ($set !== null && !array_diff_key($ids,$set)) { $visible[$t['id']] = true; }
        }
        if ($individuals) {
            try { $contexts = self::forTeacher($teacher)->contexts; }
            catch (RuntimeException $error) {
                if ($strictUnavailable) { throw $error; }
                return $visible;
            }
            $authorized = [];
            foreach ($contexts as $context) {
                if (!$needed) { break; }
                $set = $learners($context->type(),$context->id()) ?? [];
                $authorized += array_intersect_key($needed,$set);
                $needed = array_diff_key($needed,$set);
            }
            foreach ($individuals as $id=>$ids) {
                if (!array_diff_key($ids,$authorized)) { $visible[$id] = true; }
            }
        }
        return $visible;
    }

    /** Active groups available for a new deployment. */
    public static function contexts(int $teacher): array
    {
        $roster = self::forTeacher($teacher, ['group']);
        return array_map(static fn ($context): array => [
            'type' => $context->type(), 'id' => $context->id(), 'label' => $context->label(),
        ], $roster->contexts);
    }

    /**
     * Expands one class or group into its current learners. The whole roster is read under one roster revision,
     * so a membership change during paging cannot produce a partial assignment.
     *
     * @return array{label:string,contextRevision:string,rosterRevision:string,learners:list<int>}
     */
    public static function expand(int $teacher, string $type, string $id): array
    {
        $gateway = Plugin::runtime()?->contexts();
        if (!$gateway instanceof AddonAssignmentRosterGatewayV1 || !in_array($type, ['class', 'group'], true)) {
            throw new RuntimeException('학급·그룹 명단을 가져올 수 없습니다. 플랫폼 연결을 확인해 주세요.');
        }
        $decision = $gateway->authorize(new AddonContextAccessRequestV1($teacher, $type, $id, 'assign'));
        $snapshot = $decision->snapshot();
        if (!$decision->isAllowed() || !$snapshot || $snapshot->lifecycleState() !== 'active') {
            throw new RuntimeException($decision->code() === 'addon_context_unavailable' ? self::UNAVAILABLE
                : '배정 권한이 있는 활성 학급·그룹만 선택할 수 있습니다.', $decision->code() === 'addon_context_unavailable' ? 503 : 403);
        }
        $learners = [];
        $revision = null;
        $cursor = '';
        $seen = [];
        for ($page = 0; $page < 60; $page++) {
            $result = $gateway->listAssignmentLearners(new AddonAssignmentRosterQueryV1($teacher, $type, $id,
                $snapshot->revision(), $revision, $cursor, 100));
            if (!$result->isSuccessful()) {
                throw new RuntimeException(self::UNAVAILABLE);
            }
            $pageRevision = $result->rosterRevision();
            if (!is_string($pageRevision) || $pageRevision === '' || ($revision !== null && $pageRevision !== $revision)) {
                throw new RuntimeException('명단을 읽는 중에 구성원이 바뀌었습니다. 다시 시도해 주세요.', 409);
            }
            $revision = $pageRevision;
            foreach ($result->items() as $learner) {
                $learners[$learner->learnerUserId()] = $learner->learnerUserId();
            }
            $cursor = $result->nextCursor();
            if ($cursor === '') {
                return ['label' => $snapshot->label(), 'contextRevision' => $snapshot->revision(),
                    'rosterRevision' => $revision, 'learners' => array_values($learners)];
            }
            if (isset($seen[$cursor])) {
                throw new RuntimeException(self::UNAVAILABLE);
            }
            $seen[$cursor] = true;
        }
        throw new RuntimeException('명단이 너무 깁니다. 학급·그룹을 나누어 배정해 주세요.', 413);
    }

    public static function search(int $teacher, string $search): array
    {
        $roster = self::forTeacher($teacher);
        if (!$roster->contexts) {
            return [];
        }
        $query = ['number' => 50, 'orderby' => ['display_name' => 'ASC', 'ID' => 'ASC'],
            'fields' => ['ID', 'user_login', 'display_name']];
        if ($search !== '') {
            $query['search'] = '*' . $search . '*';
            $query['search_columns'] = ['user_login', 'display_name'];
        }
        $matches = [];
        $unavailable = false;
        $offset = 0;
        do {
            $users = get_users($query + ['offset' => $offset]);
            foreach ($users as $user) {
                $allowed = $roster->canAssign((int) $user->ID);
                if ($allowed === true) {
                    $matches[] = ['login' => $user->user_login, 'name' => $user->display_name];
                    if (count($matches) === 50) {
                        return $matches;
                    }
                } elseif ($allowed === null) {
                    $unavailable = true;
                }
            }
            $offset += count($users);
        } while (count($users) === $query['number']);
        if (!$matches && $unavailable) {
            throw new RuntimeException(self::UNAVAILABLE);
        }
        return $matches;
    }
}
