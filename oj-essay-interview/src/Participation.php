<?php
declare(strict_types=1);

namespace OJ\EssayInterview;

use DomainException;
use OJ\EssayInterview\Core\Plugin;
use CodingPanda\OjPlatform\AddonApi\V1\AddonCapabilityKeyV1;

/** Native attempt authority for the platform participation policy. */
final class Participation
{
    public static function gateway(): ?object
    {
        $runtime = Plugin::runtime();
        return $runtime && method_exists($runtime, 'participation') ? $runtime->participation() : null;
    }

    public static function scope(int $assignment, int|string $deployment = 'draft'): array
    {
        return ['source' => 'oj-essay-interview', 'assignment' => (string) $assignment, 'deployment' => (string) $deployment];
    }

    public static function source(int $actor, array $context, string $operation, array $payload = []): array
    {
        global $wpdb;
        if ($actor < 1 || $actor !== get_current_user_id() || ($context['source'] ?? '') !== 'oj-essay-interview') {
            throw new DomainException('논술 평가의 로그인과 출처를 확인하세요.', 403);
        }
        $assignment = self::positive($context['assignment'] ?? null);
        $deployment = (string) ($context['deployment'] ?? '');
        $draft = $deployment === 'draft';
        $target = $draft ? null : $wpdb->get_row($wpdb->prepare(
            'SELECT * FROM ' . $wpdb->prefix . 'oj_essay_targets WHERE assignment_id=%d AND id=%d',
            $assignment, self::positive($deployment)), ARRAY_A);
        if (!$draft && !$target) { throw new DomainException('논술 평가의 배포를 확인하세요.', 403); }
        $own = Authoring::own($assignment, $actor);
        $teacher = current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::TEACH)) && !is_wp_error($own);
        if ($teacher && $target) {
            $verified = DeploymentReport::scope($assignment, $actor, (int) $target['id']);
            if (is_wp_error($verified)) { throw new DomainException('현재 담당 배포 권한을 확인하세요.', 403); }
        }
        $student = (int) ($context['student'] ?? $actor);
        $session = null;
        $studentOperation = in_array($operation, ['prepare', 'begin', 'resume', 'end', 'prepare.cancel', 'request', 'ai.authorize'], true);
        $teacherControl = $teacher && in_array($operation, ['release', 'ack'], true);
        if ($teacherControl && isset($context['student'])) {
            $sql = 'SELECT id FROM ' . $wpdb->prefix . 'oj_essay_sessions WHERE assignment_id=%d AND target_id=%d AND student_id=%d';
            $values = [$assignment, (int) $deployment, $student];
            if (isset($context['attempt'])) { $sql .= ' AND attempt=%d'; $values[] = self::positive($context['attempt']); }
            $exists = $wpdb->get_var($wpdb->prepare($sql, ...$values));
            if (!$exists) { throw new DomainException('관리할 원래 응시 기록을 확인하세요.', 403); }
        }
        if (!$draft && (!$teacher || $studentOperation || isset($context['student']) || isset($context['attempt'])) && !$teacherControl) {
            if (($studentOperation || !$teacher) && ($student !== $actor || !current_user_can(AddonCapabilityKeyV1::wordpress(Plugin::LEARN)))) {
                throw new DomainException('본인의 응시만 열 수 있습니다.', 403);
            }
            $session = Store::row($assignment, $student, false, $studentOperation || !$teacher);
            if (is_wp_error($session) || (string) $session['target_id'] !== $deployment
                || (isset($context['attempt']) && (string) $session['attempt'] !== (string) $context['attempt'])) {
                throw new DomainException('현재 배포와 응시 회차를 확인하세요.', 409);
            }
        }
        if (!$teacher && !$session) { throw new DomainException('논술 평가 권한을 확인하세요.', 403); }
        if (in_array($operation, ['policy.save', 'policy.freeze', 'monitor', 'release', 'extend', 'ack'], true) && !$teacher) {
            throw new DomainException('담당 교사만 설정과 현황을 관리할 수 있습니다.', 403);
        }
        $scope = self::scope($assignment, $deployment);
        $result = ['authorized' => true, 'teacher' => $teacher, 'scope' => $scope,
            'revision' => $draft ? (string) $own['revision'] : $deployment . ':' . (string) $target['created_at'],
            'policyRequired' => !$draft && !empty($target['participation_policy_revision'])];
        $result['returnUrl'] = '/oj-addons/oj-essay-interview/learn?assignment_id=' . $assignment;
        $result['title'] = (string) ($teacher ? ($own['title'] ?? '논술 문답 평가') : ($session['title'] ?? '논술 문답 평가'));
        $duration = Store::policy($teacher ? $own : $session)['durationMinutes'] ?? 0;
        $result['durationSeconds'] = $duration > 0 ? $duration * 60 + Store::FINAL_ANSWER_GRACE : null;
        if (!empty($target['closes_at'])) { $result['restrictionExpiresAt'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($target['closes_at'] . ' UTC') + Store::FINAL_ANSWER_GRACE); }
        if (!$draft) { $result['policyScope'] = self::scope($assignment); }
        if ($session) {
            $state = self::nativeState($session);
            if ($operation === 'prepare' && $state === 'not_started'
                && ($session['assignment_status'] !== 'deployed' || Store::window($session) !== 'open')) {
                throw new DomainException('응시 가능한 기간과 배포 상태를 확인하세요.', 409);
            }
            $result['native'] = ['student' => $student, 'attempt' => (string) $session['attempt'], 'state' => $state];
            if (!empty($session['participation_reservation_id'])) {
                $result['native']['reservationId']=$session['participation_reservation_id'];
                if ($operation==='begin' && ($payload['reservation']['id']??null)!==$session['participation_reservation_id']) { throw new DomainException('원래 논술 응시의 시작 준비가 다릅니다.',409); }
            }
            $duration = Store::policy($session)['durationMinutes'] ?? 0;
            $result['durationSeconds'] = $duration > 0 ? $duration * 60 + Store::FINAL_ANSWER_GRACE : null;
            $expires = $session['deadline_at'] ?: ($target['closes_at'] ?? null);
            if ($expires) { $result['restrictionExpiresAt'] = gmdate('Y-m-d\TH:i:s\Z', strtotime($expires . ' UTC') + Store::FINAL_ANSWER_GRACE); }
            if ($operation === 'prepare.cancel' && $state !== 'not_started') { throw new DomainException('이미 시작한 응시는 취소할 수 없습니다.', 409); }
        }
        if ($operation === 'monitor') {
            $cursor = (string) ($payload['query']['nativeCursor'] ?? '');
            if ($cursor !== '' && !preg_match('/^[1-9][0-9]{0,17}$/D', $cursor)) { throw new DomainException('참여 명단의 조회 위치를 확인하세요.', 400); }
            $fields = 's.student_id,s.attempt,s.status,s.turn,s.closed_reason,s.started_at,s.deadline_at,s.last_question_at';
            $limit = Store::questionLimit($own);
            if ($limit !== null && $limit > 0) {
                // Unlimited dialogue needs no transcript projection. Only a reached finite final turn
                // needs its durable answer checked; no rubric, grade or transcript leaves this callback.
                $fields .= ', CASE WHEN s.turn >= ' . $limit . " AND s.status IN ('active','pending','processing') THEN s.transcript ELSE NULL END AS transcript";
            }
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT ' . $fields . ' FROM ' . $wpdb->prefix . 'oj_essay_sessions s WHERE s.assignment_id=%d AND s.target_id=%d AND '
                . Store::latestAttemptSql() . ' AND s.student_id>%d ORDER BY s.student_id LIMIT 101', $assignment, (int) $deployment, (int) $cursor), ARRAY_A);
            if (!is_array($rows) || $wpdb->last_error) {
                throw new DomainException('참여 대상 명단을 확인하지 못했습니다.', 503);
            }
            $result['students'] = array_map(static fn(array $row): array => ['student' => (int) $row['student_id'],
                'attempt' => (string) $row['attempt'],
                'nativeState' => self::nativeState($row + $own + ['closes_at' => $target['closes_at'] ?? null])], array_slice($rows, 0, 100));
            if (function_exists('get_userdata')) {
                if (function_exists('cache_users')) { cache_users(array_column($result['students'], 'student')); }
                foreach ($result['students'] as &$student) { $user = get_userdata($student['student']); $student['name'] = $user ? (string) $user->display_name : '학생 #' . $student['student']; }
                unset($student);
            }
            $result['nextCursor'] = count($rows) > 100 ? (string) $rows[99]['student_id'] : '';
        }
        if ($operation === 'request') {
            $result['requestAllowed'] = self::nativeRequest($payload['request'] ?? [], $assignment, $session);
            if ($result['requestAllowed']) { $result['requestPurpose'] = 'assessment_task'; }
        }
        if ($operation === 'ai.authorize') {
            $request = $payload['request'] ?? [];
            $path = (string) ($request['path'] ?? '');
            $mode = (string) ($payload['mode'] ?? '');
            $base = '/' . Rest::NS . '/assignments/' . $assignment;
            $engineModes = ['question', 'decide', 'grade', 'scope', 'core_coverage', 'verify_core', 'core_probe',
                'verify_grade', 'verify_performances', 'verify_recovered_origin', 'read_final_comparisons',
                'confirm_final_comparisons', 'find_grade_evidence', 'confirm_grade_evidence', 'recover_grade_evidence',
                'verify_cross_claims', 'plan_grade_roles', 'read_grade_roles', 'read_lower_levels',
                'adaptive_turn', 'verify_target_coverage', 'verify_current_target', 'feedback',
                'socratic_observe', 'socratic_verify', 'socratic_question', 'socratic_question_review'];
            $allowedModes = match ($path) {
                $base . '/advance', $base . '/stop' => $engineModes,
                $base . '/help' => ['help'],
                $base . '/rephrase' => ['rephrase'],
                default => [],
            };
            $result['aiTaskAllowed'] = $session && $student === $actor
                && in_array($session['status'], ['active', 'pending', 'processing'], true)
                && ($payload['taskKey'] ?? '') === InterviewAI::TASK_KEY
                && strtoupper((string) ($request['method'] ?? '')) === 'POST'
                && ($request['kind'] ?? '') === 'rest' && in_array($mode, $allowedModes, true);
            if ($result['aiTaskAllowed']) { $result['requestPurpose'] = 'assessment_task'; }
        }
        return $result;
    }

    private static function nativeRequest(array $request, int $assignment, ?array $session): bool
    {
        if (!$session) { return false; }
        $path = (string) ($request['path'] ?? '');
        $method = strtoupper((string) ($request['method'] ?? 'GET'));
        if (($request['kind'] ?? '') === 'rest') {
            if ($method === 'GET' && $path === '/' . Rest::NS . '/assignments'
                && ($request['query']['view'] ?? '') === 'student') { return true; }
            $base = '/' . Rest::NS . '/assignments/' . $assignment;
            $allowed = ['GET' => ['/session'], 'POST' => ['/advance', '/stop', '/rephrase', '/reflection', '/events']];
            if (in_array(substr($path, strlen($base)), $allowed[$method] ?? [], true) && str_starts_with($path, $base . '/')) { return true; }
            if ($method === 'GET' && preg_match('~^' . preg_quote($base, '~') . '/figures/[1-9][0-9]*$~D', $path)) { return true; }
            // This endpoint is the assessment's own question/clarification engine, not general AI assistance.
            return $method === 'POST' && $path === $base . '/help';
        }
        return $method === 'GET' && rtrim($path, '/') === '/oj-addons/oj-essay-interview/learn'
            && (string) ($request['query']['assignment_id'] ?? '') === (string) $assignment;
    }

    public static function draft(int $assignment, int $teacher): ?array
    {
        return self::gateway()?->policy($teacher, self::scope($assignment));
    }

    /** Called inside the native publication transaction; the marker cannot disappear on pin failure. */
    public static function freeze(int $assignment, int $target, int $teacher, ?array $draft): ?string
    {
        if ($draft === null) { return null; }
        $gateway = self::gateway();
        if (!$gateway) { throw new DomainException('공통 응시 설정 연결을 확인하세요.', 503); }
        $policy = $gateway->policy($teacher, self::scope($assignment, $target));
        $trusted = self::source($teacher, self::scope($assignment, $target), 'policy.read');
        $p = $policy['policy'];
        $controlled = $p['monitoring'] || $p['access'] !== 'unrestricted' || !$p['aiHelp'] || $p['fullscreen'] === 'required';
        if ($controlled && empty($p['restrictionExpiresAt']) && empty($trusted['restrictionExpiresAt']) && empty($trusted['durationSeconds'])) {
            throw new DomainException('응시 시간이나 배포 마감을 지정하거나 공통 응시 설정에 통제 해제 기한을 저장한 뒤 배포하세요.', 409);
        }
        $frozen = $gateway->freezePolicy($teacher, self::scope($assignment, $target), (int) ($policy['revision'] ?? 0), 'essay-publish-' . $target);
        $revision = $frozen['pinnedRevision'] ?? null;
        if (!is_scalar($revision) || (string) $revision === '') { throw new DomainException('배포의 응시 설정을 고정하지 못했습니다.', 503); }
        return (string) $revision;
    }

    public static function prepare(array $row): ?array
    {
        $gateway = self::gateway();
        if (!$gateway) { return null; }
        if (!in_array($row['status'], ['assigned', 'active', 'pending', 'processing'], true)) { return null; }
        if (!self::source((int) $row['student_id'], self::context($row), 'resume')['policyRequired']) { return null; }
        if (!empty($row['started_at']) && !empty($row['participation_reservation_id'])) { return $gateway->resume((int)$row['student_id'],self::context($row)); }
        return $gateway->prepare((int) $row['student_id'], self::scope((int) $row['assignment_id'], (int) $row['target_id']),
            'essay-start-' . $row['id'] . '-' . $row['attempt']);
    }

    public static function begun(array $row, ?array $reservation): void
    {
        if (self::nativeState($row) === 'finished') { self::finishAfterCommit($row); return; }
        if (!($reservation['managed'] ?? false)) { return; }
        self::gateway()?->begin((int) $row['student_id'], self::context($row), (string) $reservation['reservationId'], 'essay-begin-' . $row['id']);
    }

    public static function view(array $row): ?array
    {
        $gateway = self::gateway();
        if (!$gateway) { return null; }
        $trusted = self::source((int) $row['student_id'], self::context($row), 'resume');
        if (!$trusted['policyRequired']) { return null; }
        $finished = $trusted['native']['state'] === 'finished';
        if ($row['status'] === 'assigned') {
            $policy = $gateway->policy((int) $row['student_id'], self::scope((int) $row['assignment_id'], (int) $row['target_id']));
            return ($policy['managed'] ?? false) ? ['configured' => true] + $policy : null;
        }
        try {
            if ($finished) { $gateway->end((int) $row['student_id'], self::context($row), 'essay-end-' . $row['id']); }
            $result = $gateway->resume((int) $row['student_id'], self::context($row));
        } catch (DomainException $error) {
            if ($error->getCode() !== 409 || !$finished) { throw $error; }
            // A native absence/deadline finalization can legitimately exist without any student start.
            $policy = $gateway->policy((int) $row['student_id'], self::scope((int) $row['assignment_id'], (int) $row['target_id']));
            return ['configured' => true, 'managed' => false, 'participation' => null, 'endedWithoutParticipation' => true] + $policy;
        }
        return ['configured' => true] + $result;
    }

    /** The native answer/stop transaction is already committed; never impersonate a cron/teacher actor. */
    public static function finishAfterCommit(array $row): void
    {
        if ((int) get_current_user_id() !== (int) $row['student_id'] || self::nativeState($row) !== 'finished') { return; }
        self::view($row);
    }

    /** Submission completion is independent of optional/failed AI grading. */
    private static function nativeState(array $row): string
    {
        if ($row['status'] === 'assigned') { return 'not_started'; }
        if (!in_array($row['status'], ['active', 'pending', 'processing'], true)) { return 'finished'; }
        if (($row['closed_reason'] ?? '') === 'student_stop' || Store::window($row) === 'closed') { return 'finished'; }
        $limit = Store::questionLimit($row); $turn = (int) ($row['turn'] ?? 0);
        if ($limit === null || $limit < 1 || $turn < $limit) { return 'active'; }
        $messages = json_decode((string) ($row['transcript'] ?? ''), true);
        $last = is_array($messages) && array_is_list($messages) && count($messages) === 2 * $turn ? end($messages) : null;
        return is_array($last) && ($last['role'] ?? null) === 'student' && is_string($last['text'] ?? null)
            && trim($last['text']) !== '' ? 'finished' : 'active';
    }

    private static function context(array $row): array
    {
        return self::scope((int) $row['assignment_id'], (int) $row['target_id'])
            + ['student' => (int) $row['student_id'], 'attempt' => (string) $row['attempt']];
    }

    public static function error(\Throwable $error): \WP_Error
    {
        return new \WP_Error('essay_participation', $error instanceof DomainException ? $error->getMessage() : '공통 응시 설정을 확인하지 못했습니다. 답안은 유지했습니다.',
            ['status' => in_array($error->getCode(), [400, 403, 409, 423, 503], true) ? $error->getCode() : 503]);
    }

    private static function positive(mixed $value): int
    {
        if ((!is_string($value) && !is_int($value)) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string) $value)) {
            throw new DomainException('논술 평가 식별자를 확인하세요.', 400);
        }
        return (int) $value;
    }
}
