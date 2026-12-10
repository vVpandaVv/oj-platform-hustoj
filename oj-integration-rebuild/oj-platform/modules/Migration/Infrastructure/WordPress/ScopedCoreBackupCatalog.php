<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Migration\Infrastructure\WordPress;

use DomainException;

/** Native application-ledger selection only; callers authorize and freeze the roots. */
final class ScopedCoreBackupCatalog
{
    /** Local catalog names only; never infer owned tables from a name prefix. */
    public static function expectedTableNames(): array { return self::TABLES; }

    /** Extract this adapter's declarations from a multi-plugin column inventory. */
    public static function schemaColumnsSubset(array $columns): array
    { return array_intersect_key($columns, array_flip(array_merge(self::TABLES, self::JUDGE_TABLES))); }

    private const CONFIGS = ['auth', 'classes', 'groups', 'contests', 'problems', 'submissions', 'ai-feedback',
        'assessment-workflow', 'assessment-participation', 'messaging', 'settings', 'jobs'];
    private const TABLES = [
        'user_profiles', 'user_preferences', 'agreement_document_types', 'agreement_documents', 'guardian_verifications',
        'user_agreement_log', 'user_login_log', 'deleted_users', 'schools', 'school_members', 'change_log',
        'admin_notifications', 'school_defaults', 'teacher_variants', 'content_shares', 'content_editors',
        'classes', 'class_instructors', 'class_enrollments', 'class_group_links', 'class_problem_links',
        'class_assessment_results', 'class_assessment_history', 'learning_groups', 'group_managers', 'group_memberships',
        'group_assessment_manual', 'group_assessment_marks', 'group_assessment_reports', 'group_assessment_events',
        'contest_settings', 'contest_problem_settings', 'contest_managers', 'contest_participants', 'contest_ip_logs',
        'deleted_contests', 'problem_ownerships', 'problem_collaborators', 'problem_metadata', 'problem_topic_links',
        'quiz_revisions', 'quiz_question_bank', 'quiz_question_bank_choices', 'quiz_questions', 'quiz_choices',
        'quiz_attempt_summaries', 'quiz_attempt_items', 'quiz_attempt_item_choices', 'problem_book_categories',
        'problem_book_category_items', 'personal_problem_book_items', 'submission_contexts',
        'submission_language_settings_log', 'submission_events', 'submission_ai_feedback', 'learner_level_profiles',
        'assessment_workflow_records', 'assessment_workflow_history', 'assessment_workflow_commands',
        'assessment_participation_policies', 'assessment_participation_leases', 'assessment_participation_locks',
        'assessment_participation_events', 'assessment_participation_collectors', 'assessment_participation_handoffs',
        'assessment_participation_commands', 'assessment_participation_audit', 'assessment_participation_native_deployments',
        'assessment_participation_native_runs', 'assessment_participation_quiz_access_grants', 'messages', 'message_reports',
        'ai_usage_logs', 'addon_ai_requests', 'background_jobs', 'background_job_items', 'background_job_events', 'background_job_steps'];
    private const EPHEMERAL = ['assessment_participation_locks', 'assessment_participation_handoffs',
        'assessment_participation_commands', 'assessment_participation_quiz_access_grants'];
    private const JUDGE_TABLES = ['judge0_problem', 'judge0_solution', 'judge0_custominput', 'judge0_users',
        'judge0_contest', 'judge0_contest_problem', 'judge0_runs', 'judge0_source_code', 'judge0_source_code_user',
        'judge0_compileinfo', 'judge0_runtimeinfo'];
    private const ROOT_IDS = ['classIds', 'groupIds', 'contestIds', 'ownedProblemIds', 'submissionIds', 'quizAttemptIds', 'mediaIds'];
    private const SHARED = ['problem_ownerships', 'quiz_question_bank', 'problem_book_categories', 'agreement_documents',
        'background_jobs', 'messages'];
    private const JSON_COLUMNS = ['state_json', 'event_json', 'result_json', 'metadata', 'snapshot', 'config', 'value',
        'before_value', 'after_value', 'input_contract_summary', 'ai_contract_summary', 'target_summary', 'result_summary',
        'safe_result', 'safe_metadata', 'checkpoint', 'validation_result', 'compensation_result'];

    /**
     * columnsByTable is the trusted native schema registry, not user input.
     * workflowScopes contains authorized {source,evaluation,assignment} tuples;
     * direct workflowContextKeys and participationScopeKeys are also supported.
     * Original judge problem/source_code rows belong to a separate source adapter.
     */
    public static function plan(array $rootSets, array $columnsByTable): array
    {
        $roots = self::roots($rootSets);
        $definitions = self::definitions();
        if (array_diff(array_keys($columnsByTable), array_merge(self::TABLES, self::JUDGE_TABLES)) || array_diff(self::TABLES, array_keys($columnsByTable))) {
            throw new DomainException('공통 플랫폼 백업 표 목록에 누락되거나 검토되지 않은 표가 있습니다.');
        }
        $judgeTables = array_values(array_intersect(array_keys($columnsByTable), self::JUDGE_TABLES));
        if ($judgeTables) {
            $file = dirname(__DIR__, 4) . '/config/judge0-schema.php';
            if (!is_file($file)) { throw new DomainException('로컬 Judge 원장의 선언 스키마를 확인할 수 없습니다.'); }
            $judgeDefinitions = [];
            foreach (require $file as $definition) { $judgeDefinitions[$definition['name']] = array_column($definition['columns'], 'name'); }
            foreach ($judgeTables as $name) {
                if (!isset($judgeDefinitions[$name]) || !is_array($columnsByTable[$name])
                    || array_diff($columnsByTable[$name], $judgeDefinitions[$name]) || array_diff($judgeDefinitions[$name], $columnsByTable[$name])) {
                    throw new DomainException('로컬 Judge 백업 adapter와 선언 열이 다릅니다.');
                }
            }
        }
        foreach ($definitions as $name => $definition) {
            $columns = array_column($definition['columns'], 'name');
            if (!is_array($columnsByTable[$name]) || !array_is_list($columnsByTable[$name])
                || array_diff($columns, $columnsByTable[$name]) || array_diff($columnsByTable[$name], $columns)) {
                throw new DomainException('공통 플랫폼 백업 열과 실제 스키마가 다릅니다: ' . $name);
            }
        }
        $where = self::conditions($roots);
        $tables = [];
        foreach ($definitions as $name => $definition) {
            $columns = array_column($definition['columns'], 'name');
            $replacements = self::replacements($name);
            if (array_diff(array_keys($replacements), $columns)) {
                throw new DomainException('공통 플랫폼 비밀값 제거 규칙을 확인하세요: ' . $name);
            }
            $projection = array_values(array_diff($columns, array_keys($replacements)));
            if ($name === 'user_profiles') {
                $projection = ['user_id', 'affiliation', 'created_at', 'updated_at'];
                $columns = $projection;
            }
            $tables[$name] = ['table' => $name, 'where' => $where[$name]['sql'], 'params' => $where[$name]['params'],
                'sanitizer' => 'core',
                'projection' => $projection, 'columns' => $columns, 'replacements' => $replacements,
                'jsonColumns' => array_values(array_intersect($projection, self::JSON_COLUMNS)),
                'primary_key' => self::primary($definition)];
        }
        $exclusions = [];
        foreach (self::EPHEMERAL as $name) {
            $exclusions[$name] = '진행 중 접근 잠금·일회용 허용 키·재시도 명령은 백업에서 제외합니다.';
        }
        if ($roots['mode'] !== 'global') {
            foreach (['guardian_verifications', 'deleted_users', 'ai_usage_logs'] as $name) {
                $exclusions[$name] = '학교/평가 귀속이 없는 전역 운영·계정 자료입니다.';
            }
            if ($roots['mode'] === 'school') {
                foreach (['messages', 'message_reports', 'personal_problem_book_items', 'user_preferences',
                    'learner_level_profiles', 'user_login_log'] as $name) {
                    $exclusions[$name] = '학교 귀속 원장이 없는 개인 또는 여러 학교에 걸친 집계 자료는 추정해서 포함하지 않습니다.';
                }
            }
        }
        return ['tables' => $tables, 'guards' => self::guards($where, $roots), 'files' => [
            'kind' => 'wordpress_attachments', 'attachment_ids' => $roots['mediaIds'],
            'schema' => 'oj_platform.wordpress_attachment_files.v1', 'resolver' => 'get_attached_file',
            'metadata_resolver' => 'wp_get_attachment_metadata', 'include_generated_sizes' => true,
            'source_references_must_be_authorized' => true, 'path_kind' => 'uploads-root-relative'],
            'identities' => self::identities($roots, $where), 'metadata' => ['version' => 1, 'mode' => $roots['mode'],
                'resume_jobs' => false, 'restore_credentials_or_capabilities' => false, 'exclusions' => $exclusions,
                'redactions' => array_map(static fn (array $scope): array => array_keys($scope['replacements']), $tables),
                'nonReplayTables' => ['school_members', 'content_editors', 'class_instructors', 'group_managers',
                    'contest_managers', 'guardian_verifications', 'user_agreement_log', 'user_login_log', 'deleted_users',
                    'change_log', 'admin_notifications', 'assessment_workflow_commands', 'assessment_participation_leases',
                    'assessment_participation_collectors', 'assessment_participation_native_runs', 'addon_ai_requests',
                    'background_jobs', 'background_job_items', 'background_job_events', 'background_job_steps'],
                'unresolvedScopes' => $roots['mode'] === 'global' ? [] : [
                    'workflow' => '애드온 평가는 source별 권한을 확인한 workflowScopes 또는 workflowContextKeys가 필요합니다.',
                    'participation' => '참여 원장은 source별 권한을 확인한 participationScopeKeys가 필요합니다.',
                    'quiz_attempts' => '타 학생 퀴즈 응시는 quizAttemptIds로 확정합니다. 문제 작성자라는 이유로 모든 응시를 포함하지 않습니다.'],
                'externalStores' => ['judge_source' => '문제 본문·대회 본문·학생 소스·채점 출력은 별도 Judge 저장소 adapter에서 같은 확정 루트로 수집해야 합니다.',
                    'wordpress_users' => '아래 identities의 ID에 대해 ID/user_login/display_name만 WordPress API로 조회합니다.',
                    'addon_materials' => '읽기자료·교재·노트북·게임 원문은 각 플러그인의 범위 선택기로 수집합니다.'],
                'externalStoreTables' => $judgeTables,
                'guards_required' => true, 'file_root_and_hash_validation_required' => true]];
    }

    public static function sanitizeRow(array $scope, array $row): array
    {
        if (array_diff(array_keys($row), $scope['projection']) || array_diff($scope['projection'], array_keys($row))) {
            throw new DomainException('공통 플랫폼 안전 조회 열과 결과가 다릅니다.');
        }
        $row = array_replace($row, $scope['replacements']);
        if ($scope['table'] === 'change_log' && (int) ($row['is_sensitive'] ?? 0) === 1) {
            $row['before_value'] = $row['after_value'] = null;
        }
        foreach ($scope['jsonColumns'] as $column) {
            if ($row[$column] !== null && $row[$column] !== '') {
                try {
                    $json = json_decode((string) $row[$column], false, 128, JSON_THROW_ON_ERROR);
                    $row[$column] = json_encode(self::redact($json), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                } catch (\JsonException) {
                    throw new DomainException('공통 플랫폼 백업의 구조화 자료를 확인하세요: ' . $column);
                }
            }
        }
        if ($scope['table'] === 'assessment_participation_leases') {
            $row['status'] = 'finished';
            $row['expires_epoch'] = 0;
            $state = json_decode((string) $row['state_json'], false, 128, JSON_THROW_ON_ERROR);
            if (!$state instanceof \stdClass) { throw new DomainException('참여 상태의 구조를 확인하세요.'); }
            $state->status = 'finished'; $state->expiresAt = 0; $state->handoffs = [];
            $row['state_json'] = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if ($scope['table'] === 'assessment_participation_native_runs') {
            $row['status'] = 'finished';
            $state = json_decode((string) $row['state_json'], false, 128, JSON_THROW_ON_ERROR);
            if (!$state instanceof \stdClass) { throw new DomainException('원본 응시 상태의 구조를 확인하세요.'); }
            $state->status = 'finished'; $state->finishReason = 'backup_restored';
            $row['state_json'] = json_encode($state, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE);
        }
        if (isset($row['status']) && in_array($row['status'], ['queued', 'running', 'reserved', 'claimed', 'active', 'prepared', 'pending'], true)
            && in_array($scope['table'], ['assessment_workflow_commands', 'assessment_participation_native_runs',
                'addon_ai_requests', 'background_jobs', 'background_job_items', 'background_job_steps'], true)) {
            $row['status'] = 'failed';
        }
        $out = [];
        foreach ($scope['columns'] as $column) { $out[$column] = $row[$column]; }
        return $out;
    }

    private static function definitions(): array
    {
        $out = [];
        foreach (self::CONFIGS as $file) {
            foreach (require dirname(__DIR__, 4) . '/config/' . $file . '-schema.php' as $definition) {
                $out[$definition['name']] = $definition;
            }
        }
        if (array_diff(array_keys($out), self::TABLES) || array_diff(self::TABLES, array_keys($out))) {
            throw new DomainException('새 공통 플랫폼 표의 백업 범위 검토가 필요합니다.');
        }
        return $out;
    }

    private static function roots(array $input): array
    {
        $allowed = array_merge(self::ROOT_IDS, ['mode', 'global', 'actorId', 'schoolKeys', 'defaultSchoolId',
            'sharedItems', 'workflowContextKeys', 'participationScopeKeys', 'workflowScopes',
            'participationRestrictedScopes', 'participationActorPairs', 'participationContextRestrictedScopes',
            'participationContextKeys']);
        if (array_diff(array_keys($input), $allowed)) { throw new DomainException('지원하지 않는 공통 백업 범위 입력입니다.'); }
        $mode = $input['mode'] ?? (($input['global'] ?? false) ? 'global' : 'own');
        if (!in_array($mode, ['own', 'school', 'global'], true) || (isset($input['global'])
            && (!is_bool($input['global']) || $input['global'] !== ($mode === 'global')))) {
            throw new DomainException('공통 백업 범위 종류를 확인하세요.');
        }
        $actor = $input['actorId'] ?? 0;
        if (!is_int($actor) || $actor < 1) { throw new DomainException('검증한 공통 백업 사용자가 필요합니다.'); }
        $out = ['mode' => $mode, 'actorId' => $actor];
        foreach (self::ROOT_IDS as $key) { $out[$key] = self::validIds($input[$key] ?? []); }
        $out['schoolKeys'] = self::validIds($input['schoolKeys'] ?? [], true);
        $out['defaultSchoolId'] = isset($input['defaultSchoolId']) ? self::validIds([$input['defaultSchoolId']])[0] : null;
        if ($mode === 'school' && !$out['schoolKeys']) { throw new DomainException('승인된 학교 백업 범위가 필요합니다.'); }
        if ($mode === 'own' && $out['schoolKeys']) { throw new DomainException('개인 범위와 학교 전체 범위를 섞을 수 없습니다.'); }
        $out['sharedItems'] = [];
        if (isset($input['sharedItems']) && (!is_array($input['sharedItems']) || array_diff(array_keys($input['sharedItems']), self::SHARED))) {
            throw new DomainException('검토되지 않은 공통 자료 소유권 표입니다.');
        }
        foreach (self::SHARED as $table) { $out['sharedItems'][$table] = self::validIds($input['sharedItems'][$table] ?? []); }
        foreach (['workflowContextKeys', 'participationScopeKeys', 'participationRestrictedScopes',
            'participationContextRestrictedScopes', 'participationContextKeys'] as $key) {
            $values = $input[$key] ?? [];
            if (!is_array($values) || !array_is_list($values) || count($values) > 10000) { throw new DomainException('평가 범위 키 목록을 확인하세요.'); }
            foreach ($values as $value) {
                if (!is_string($value) || !preg_match('/^[a-f0-9]{64}$/D', $value)) { throw new DomainException('평가 범위 키가 올바르지 않습니다.'); }
            }
            $out[$key] = array_values(array_unique($values));
        }
        if (array_diff($out['participationRestrictedScopes'], $out['participationScopeKeys'])
            || array_diff($out['participationContextRestrictedScopes'], $out['participationScopeKeys'])) {
            throw new DomainException('제한된 참여 scope가 승인된 정책 범위에 없습니다.');
        }
        $out['participationActorPairs'] = $input['participationActorPairs'] ?? [];
        if (!is_array($out['participationActorPairs']) || !array_is_list($out['participationActorPairs'])
            || count($out['participationActorPairs']) > 10000) { throw new DomainException('참여 학생 범위 목록을 확인하세요.'); }
        foreach ($out['participationActorPairs'] as $pair) {
            if (!is_array($pair) || array_diff(['scopeKey', 'actorId'], array_keys($pair))
                || array_diff(array_keys($pair), ['scopeKey', 'actorId']) || !is_string($pair['scopeKey'])
                || !in_array($pair['scopeKey'], $out['participationRestrictedScopes'], true)
                || !is_int($pair['actorId']) || $pair['actorId'] < 1) {
                throw new DomainException('참여 정책과 담당 학생의 고정 연결을 확인하세요.');
            }
        }
        $out['workflowScopes'] = $input['workflowScopes'] ?? [];
        if (!is_array($out['workflowScopes']) || !array_is_list($out['workflowScopes']) || count($out['workflowScopes']) > 5000) {
            throw new DomainException('평가 원본 범위 목록을 확인하세요.');
        }
        foreach ($out['workflowScopes'] as $scope) {
            if (!is_array($scope) || array_diff(['source', 'evaluation', 'assignment'], array_keys($scope))
                || array_diff(array_keys($scope), ['source', 'evaluation', 'assignment'])) { throw new DomainException('평가 원본 범위가 불완전합니다.'); }
            foreach ($scope as $key => $value) {
                if ((!is_string($value) && !is_int($value)) || (string) $value === '' || strlen((string) $value) > 160
                    || preg_match('/[\x00-\x1f\x7f]/', (string) $value)) { throw new DomainException('평가 원본 식별자를 확인하세요.'); }
            }
        }
        return $out;
    }

    private static function conditions(array $roots): array
    {
        $global = $roots['mode'] === 'global';
        $own = $roots['mode'] === 'own';
        $where = array_fill_keys(self::TABLES, self::literal($global ? '1=1' : '0=1'));
        if (!$global) {
            foreach (['classes' => 'classIds', 'learning_groups' => 'groupIds', 'contest_settings' => 'contestIds',
                'problem_ownerships' => 'ownedProblemIds'] as $table => $root) {
                $key = $table === 'contest_settings' ? 'contest_id' : ($table === 'problem_ownerships' ? 'problem_id' : 'id');
                $scope = $own ? self::either(self::ids($table, $key, $roots[$root]), self::actor($table, 'owner_user_id', $roots))
                    : self::school($table, 'school_id', $roots, true);
                if ($table === 'problem_ownerships' && $own) {
                    $scope = self::either($scope, self::ids($table, $key, $roots['sharedItems'][$table]));
                }
                if ($table === 'classes' || $table === 'learning_groups') {
                    $scope = self::both($scope, self::literal(self::col($table, 'deleted_at') . ' IS NULL'));
                }
                $where[$table] = $scope;
            }
            foreach ([['class_instructors', 'class_id', 'classes', 'id'], ['class_enrollments', 'class_id', 'classes', 'id'],
                ['class_group_links', 'class_id', 'classes', 'id'], ['class_problem_links', 'class_id', 'classes', 'id'],
                ['class_assessment_results', 'class_id', 'classes', 'id'], ['class_assessment_history', 'class_id', 'classes', 'id'],
                ['group_managers', 'group_id', 'learning_groups', 'id'], ['group_memberships', 'group_id', 'learning_groups', 'id'],
                ['group_assessment_manual', 'group_id', 'learning_groups', 'id'], ['group_assessment_marks', 'group_id', 'learning_groups', 'id'],
                ['group_assessment_reports', 'group_id', 'learning_groups', 'id'], ['group_assessment_events', 'group_id', 'learning_groups', 'id'],
                ['contest_problem_settings', 'contest_id', 'contest_settings', 'contest_id'], ['contest_managers', 'contest_id', 'contest_settings', 'contest_id'],
                ['contest_participants', 'contest_id', 'contest_settings', 'contest_id'], ['contest_ip_logs', 'contest_id', 'contest_settings', 'contest_id'],
                ['deleted_contests', 'contest_id', 'contest_settings', 'contest_id'], ['problem_collaborators', 'problem_id', 'problem_ownerships', 'problem_id'],
                ['problem_metadata', 'problem_id', 'problem_ownerships', 'problem_id'], ['problem_topic_links', 'problem_id', 'problem_ownerships', 'problem_id'],
                ['quiz_revisions', 'problem_id', 'problem_ownerships', 'problem_id'], ['quiz_questions', 'revision_id', 'quiz_revisions', 'id'],
                ['quiz_choices', 'question_id', 'quiz_questions', 'id']] as [$table, $column, $parent, $parentKey]) {
                $where[$table] = self::parent($table, $column, $parent, $parentKey, $where);
            }
            foreach (['quiz_question_bank' => 'created_by_user_id', 'problem_book_categories' => 'created_by_user_id',
                'agreement_documents' => 'created_by_user_id', 'background_jobs' => 'created_by_user_id'] as $table => $owner) {
                $where[$table] = self::either(self::ids($table, 'id', $roots['sharedItems'][$table]),
                    $own ? self::actor($table, $owner, $roots) : self::literal('0=1'));
            }
            $where['quiz_question_bank_choices'] = self::parent('quiz_question_bank_choices', 'bank_question_id', 'quiz_question_bank', 'id', $where);
            $where['problem_book_category_items'] = self::parent('problem_book_category_items', 'category_id', 'problem_book_categories', 'id', $where);
            $where['personal_problem_book_items'] = $own ? self::actor('personal_problem_book_items', 'user_id', $roots) : self::literal('0=1');
            $where['agreement_document_types'] = self::parent('agreement_document_types', 'id', 'agreement_documents', 'type_id', $where);
            $where['quiz_attempt_summaries'] = self::either(self::ids('quiz_attempt_summaries', 'id', $roots['quizAttemptIds']),
                $own ? self::actor('quiz_attempt_summaries', 'user_id', $roots) : self::literal('0=1'));
            $where['quiz_attempt_items'] = self::parent('quiz_attempt_items', 'attempt_id', 'quiz_attempt_summaries', 'id', $where);
            $where['quiz_attempt_item_choices'] = self::parent('quiz_attempt_item_choices', 'attempt_item_id', 'quiz_attempt_items', 'id', $where);
            // Selected attempts may use another author's frozen revision. Include
            // its questions, not every attempt ever made on the author's quiz.
            $where['quiz_revisions'] = self::either($where['quiz_revisions'], self::parent('quiz_revisions', 'id', 'quiz_attempt_summaries', 'quiz_revision_id', $where));
            $where['quiz_questions'] = self::parent('quiz_questions', 'revision_id', 'quiz_revisions', 'id', $where);
            $where['quiz_choices'] = self::parent('quiz_choices', 'question_id', 'quiz_questions', 'id', $where);
            $where['submission_contexts'] = self::either(self::parent('submission_contexts', 'class_id', 'classes', 'id', $where),
                self::parent('submission_contexts', 'group_id', 'learning_groups', 'id', $where),
                self::ids('submission_contexts', 'submission_id', $roots['submissionIds']));
            foreach (['submission_events', 'submission_ai_feedback'] as $table) {
                $where[$table] = self::parent($table, 'submission_id', 'submission_contexts', 'submission_id', $where);
            }
            $workflow = [self::ids('assessment_workflow_records', 'context_key', $roots['workflowContextKeys'])];
            foreach ($roots['workflowScopes'] as $scope) {
                $workflow[] = ['sql' => '`assessment_workflow_records`.`source_id`=? AND `assessment_workflow_records`.`evaluation_id`=? AND `assessment_workflow_records`.`assignment_id`=?',
                    'params' => [(string) $scope['source'], (string) $scope['evaluation'], (string) $scope['assignment']]];
            }
            // The native provider keys its evaluation by class, assignment by
            // frozen assessment revision. Every revision of managed classes is retained.
            $workflow[] = self::both(self::literal("`assessment_workflow_records`.`source_id`='core-classes'"),
                ['sql' => '`assessment_workflow_records`.`evaluation_id` IN (SELECT CAST(`classes`.`id` AS CHAR) FROM `classes` WHERE '
                    . $where['classes']['sql'] . ')', 'params' => $where['classes']['params']]);
            $where['assessment_workflow_records'] = self::either(...$workflow);
            foreach (['assessment_workflow_history', 'assessment_workflow_commands'] as $table) {
                $where[$table] = self::parent($table, 'context_key', 'assessment_workflow_records', 'context_key', $where);
            }
            foreach (['assessment_participation_policies', 'assessment_participation_leases', 'assessment_participation_native_deployments',
                'assessment_participation_native_runs'] as $table) {
                $where[$table] = self::ids($table, 'scope_key', $roots['participationScopeKeys']);
                if (in_array($table, ['assessment_participation_leases', 'assessment_participation_native_runs'], true)
                    && $roots['participationRestrictedScopes']) {
                    $restricted = self::ids($table, 'scope_key', $roots['participationRestrictedScopes']);
                    $parts = [self::both($where[$table], ['sql' => 'NOT (' . $restricted['sql'] . ')', 'params' => $restricted['params']])];
                    foreach ($roots['participationActorPairs'] as $pair) {
                        $parts[] = ['sql' => self::col($table, 'scope_key') . '=? AND ' . self::col($table, 'actor_id') . '=?',
                            'params' => [$pair['scopeKey'], $pair['actorId']]];
                    }
                    $where[$table] = self::either(...$parts);
                }
                if (in_array($table, ['assessment_participation_leases', 'assessment_participation_native_runs'], true)
                    && $roots['participationContextRestrictedScopes']) {
                    $restricted = self::ids($table, 'scope_key', $roots['participationContextRestrictedScopes']);
                    $where[$table] = self::both($where[$table], self::either(
                        ['sql' => 'NOT (' . $restricted['sql'] . ')', 'params' => $restricted['params']],
                        self::ids($table, 'context_key', $roots['participationContextKeys'])));
                }
            }
            foreach (['assessment_participation_events', 'assessment_participation_collectors', 'assessment_participation_audit'] as $table) {
                $where[$table] = self::parent($table, 'participation_id', 'assessment_participation_leases', 'participation_id', $where);
            }
            $where['content_shares'] = $own ? self::actor('content_shares', 'creator_user_id', $roots)
                : self::school('content_shares', 'school_key', $roots);
            $selectedShare = $where['content_shares'];
            $where['content_editors'] = ['sql' => 'EXISTS (SELECT 1 FROM content_shares WHERE (' . $selectedShare['sql']
                . ') AND content_shares.owner=`content_editors`.`owner` AND content_shares.item_type=`content_editors`.`item_type` AND content_shares.item_id=`content_editors`.`item_id`)',
                'params' => $selectedShare['params']];
            $where['schools'] = $own ? self::literal('0=1') : self::school('schools', 'id', $roots, true);
            $where['school_members'] = $own ? self::actor('school_members', 'user_id', $roots) : self::school('school_members', 'school_id', $roots, true);
            $where['school_defaults'] = $own ? self::literal('0=1') : self::school('school_defaults', 'school_key', $roots);
            $where['teacher_variants'] = $own ? self::actor('teacher_variants', 'user_id', $roots) : self::school('teacher_variants', 'school_key', $roots);
            $where['change_log'] = $own ? self::actor('change_log', 'actor_user_id', $roots) : self::school('change_log', 'school_id', $roots, true);
            $where['admin_notifications'] = $own ? self::actor('admin_notifications', 'recipient_user_id', $roots) : self::literal('0=1');
            $where['user_preferences'] = $own ? self::actor('user_preferences', 'user_id', $roots) : self::literal('0=1');
            $where['learner_level_profiles'] = $own ? self::actor('learner_level_profiles', 'user_id', $roots) : self::literal('0=1');
            $where['user_login_log'] = $own ? self::actor('user_login_log', 'user_id', $roots) : self::literal('0=1');
            $where['user_agreement_log'] = $own ? self::actor('user_agreement_log', 'user_id', $roots) : self::literal('0=1');
            $where['submission_language_settings_log'] = $own ? self::actor('submission_language_settings_log', 'created_by_user_id', $roots) : self::literal('0=1');
            $where['addon_ai_requests'] = $own ? self::actor('addon_ai_requests', 'actor_user_id', $roots) : self::literal('0=1');
            $where['messages'] = $own ? self::either(self::actor('messages', 'sender_user_id', $roots), self::actor('messages', 'recipient_user_id', $roots))
                : self::ids('messages', 'id', $roots['sharedItems']['messages']);
            $where['message_reports'] = $own ? self::both(self::actor('message_reports', 'reporter_user_id', $roots),
                self::parent('message_reports', 'message_id', 'messages', 'id', $where)) : self::literal('0=1');
        }
        foreach ([['background_job_items', 'job_id', 'background_jobs', 'id'], ['background_job_events', 'job_id', 'background_jobs', 'id'],
            ['background_job_steps', 'job_id', 'background_jobs', 'id']] as [$table, $column, $parent, $key]) {
            if (!$global) { $where[$table] = self::parent($table, $column, $parent, $key, $where); }
        }
        foreach (self::EPHEMERAL as $table) { $where[$table] = self::literal('0=1'); }
        if (!$global) {
            $identity = self::identities($roots, $where);
            $where['user_profiles'] = ['sql' => '`user_profiles`.`user_id` IN (' . $identity['sql'] . ')', 'params' => $identity['params']];
        }
        return $where;
    }

    private static function identities(array $roots, array $where): array
    {
        $parts = ['SELECT ? AS user_id']; $params = [$roots['actorId']];
        foreach (['class_enrollments' => 'user_id', 'class_instructors' => 'user_id', 'group_memberships' => 'user_id',
            'group_managers' => 'user_id', 'contest_participants' => 'user_id', 'assessment_workflow_records' => 'student_id',
            'class_assessment_results' => 'user_id', 'group_assessment_marks' => 'user_id', 'school_members' => 'user_id',
            'assessment_participation_leases' => 'actor_id', 'quiz_attempt_summaries' => 'user_id'] as $table => $column) {
            $parts[] = "SELECT `$table`.`$column` AS user_id FROM `$table` WHERE (" . $where[$table]['sql'] . ") AND `$table`.`$column`>0";
            array_push($params, ...$where[$table]['params']);
        }
        return ['sql' => 'SELECT DISTINCT user_id FROM (' . implode(' UNION ALL ', $parts) . ') backup_identities WHERE user_id>0',
            'params' => $params, 'wordpress_projection' => ['ID', 'user_login', 'display_name'], 'restore_accounts' => false];
    }

    private static function guards(array $where, array $roots): array
    {
        $guards = [];
        foreach ([['class_instructors', 'class_id', 'classes', 'id', ''], ['class_enrollments', 'class_id', 'classes', 'id', ''],
            ['class_group_links', 'class_id', 'classes', 'id', ''], ['class_group_links', 'group_id', 'learning_groups', 'id',
                'EXISTS (SELECT 1 FROM classes x WHERE x.id=c.class_id AND COALESCE(x.school_id,0)=COALESCE(p.school_id,0))'],
            ['class_assessment_results', 'class_id', 'classes', 'id', ''], ['class_assessment_history', 'class_id', 'classes', 'id', ''],
            ['class_problem_links', 'class_id', 'classes', 'id', ''], ['group_managers', 'group_id', 'learning_groups', 'id', ''],
            ['group_memberships', 'group_id', 'learning_groups', 'id', ''], ['group_assessment_manual', 'group_id', 'learning_groups', 'id', ''],
            ['group_assessment_marks', 'assessment_id', 'group_assessment_manual', 'id', 'p.group_id=c.group_id'],
            ['group_assessment_reports', 'group_id', 'learning_groups', 'id', ''], ['group_assessment_events', 'group_id', 'learning_groups', 'id', ''],
            ['contest_problem_settings', 'contest_id', 'contest_settings', 'contest_id', ''], ['contest_managers', 'contest_id', 'contest_settings', 'contest_id', ''],
            ['contest_participants', 'contest_id', 'contest_settings', 'contest_id', ''], ['contest_ip_logs', 'contest_id', 'contest_settings', 'contest_id', ''],
            ['problem_collaborators', 'problem_id', 'problem_ownerships', 'problem_id', ''],
            ['quiz_question_bank_choices', 'bank_question_id', 'quiz_question_bank', 'id', ''], ['quiz_questions', 'revision_id', 'quiz_revisions', 'id', ''],
            ['quiz_choices', 'question_id', 'quiz_questions', 'id', ''], ['quiz_attempt_summaries', 'quiz_revision_id', 'quiz_revisions', 'id', 'p.problem_id=c.problem_id'],
            ['quiz_attempt_items', 'attempt_id', 'quiz_attempt_summaries', 'id', ''], ['quiz_attempt_items', 'question_id', 'quiz_questions', 'id',
                'EXISTS (SELECT 1 FROM quiz_attempt_summaries x WHERE x.id=c.attempt_id AND x.quiz_revision_id=p.revision_id)'],
            ['quiz_attempt_items', 'choice_id', 'quiz_choices', 'id', 'p.question_id=c.question_id'],
            ['quiz_attempt_item_choices', 'attempt_item_id', 'quiz_attempt_items', 'id', ''],
            ['quiz_attempt_item_choices', 'choice_id', 'quiz_choices', 'id', 'EXISTS (SELECT 1 FROM quiz_attempt_items x WHERE x.id=c.attempt_item_id AND x.question_id=p.question_id)'],
            ['quiz_attempt_summaries', 'parent_attempt_id', 'quiz_attempt_summaries', 'id', 'p.user_id=c.user_id AND p.problem_id=c.problem_id'],
            ['problem_book_category_items', 'category_id', 'problem_book_categories', 'id', ''],
            ['agreement_documents', 'type_id', 'agreement_document_types', 'id', ''],
            ['assessment_workflow_history', 'context_key', 'assessment_workflow_records', 'context_key', ''],
            ['assessment_workflow_commands', 'context_key', 'assessment_workflow_records', 'context_key', ''],
            ['message_reports', 'message_id', 'messages', 'id', ''], ['background_job_items', 'job_id', 'background_jobs', 'id', ''],
            ['background_job_events', 'job_id', 'background_jobs', 'id', ''], ['background_job_steps', 'job_id', 'background_jobs', 'id', ''],
            ['background_job_events', 'item_id', 'background_job_items', 'id', 'p.job_id=c.job_id'],
            ['background_job_steps', 'item_id', 'background_job_items', 'id', 'p.job_id=c.job_id']]
            as [$child, $column, $parent, $parentKey, $extra]) {
            $extraParams = [];
            if ($child === 'class_group_links' && $column === 'group_id') {
                $extra = "EXISTS (SELECT 1 FROM classes x WHERE x.id=c.class_id AND COALESCE(NULLIF(x.school_id,?),'0')=COALESCE(NULLIF(p.school_id,?),'0'))";
                $extraParams = [$roots['defaultSchoolId'] ?? '0', $roots['defaultSchoolId'] ?? '0'];
            }
            self::guard($guards, $where, $child, $column, $parent, $parentKey, $extra, $extraParams);
        }
        foreach (['assessment_participation_events', 'assessment_participation_collectors', 'assessment_participation_audit'] as $table) {
            self::guard($guards, $where, $table, 'participation_id', 'assessment_participation_leases', 'participation_id', '');
        }
        foreach (['class_id' => ['classes', 'id'], 'group_id' => ['learning_groups', 'id']] as $column => [$parent, $key]) {
            self::guard($guards, $where, 'submission_contexts', $column, $parent, $key, '', [], true);
        }
        $selected = str_replace('`submission_contexts`.', '`c`.', $where['submission_contexts']['sql']);
        $guards[] = ['sql' => 'SELECT 1 FROM submission_contexts c JOIN classes x ON x.id=c.class_id'
            . ' JOIN learning_groups p ON p.id=c.group_id WHERE (' . $selected . ') AND c.class_id>0 AND c.group_id>0'
            . " AND COALESCE(NULLIF(x.school_id,?),'0')<>COALESCE(NULLIF(p.school_id,?),'0') LIMIT 1",
            'params' => array_merge($where['submission_contexts']['params'], [$roots['defaultSchoolId'] ?? '0', $roots['defaultSchoolId'] ?? '0']),
            'reason' => 'submission_contexts.cross_school'];
        self::guard($guards, $where, 'contest_settings', 'group_id', 'learning_groups', 'id',
            "COALESCE(NULLIF(c.school_id,?),'0')=COALESCE(NULLIF(p.school_id,?),'0')",
            [$roots['defaultSchoolId'] ?? '0', $roots['defaultSchoolId'] ?? '0'], true);
        return $guards;
    }

    private static function guard(array &$guards, array $where, string $child, string $column, string $parent, string $key,
        string $extra, array $extraParams = [], bool $optionalZero = false): void
    {
        $selected = str_replace('`' . $child . '`.', '`c`.', $where[$child]['sql']);
        $optional = $optionalZero || in_array($column, ['parent_attempt_id', 'choice_id', 'item_id'], true) ? " AND c.`$column`<>0" : '';
        $guards[] = ['sql' => "SELECT 1 FROM `$child` c WHERE ($selected) AND c.`$column` IS NOT NULL$optional"
            . " AND NOT EXISTS (SELECT 1 FROM `$parent` p WHERE p.`$key`=c.`$column`" . ($extra === '' ? '' : ' AND (' . $extra . ')') . ') LIMIT 1',
            'params' => array_merge($where[$child]['params'], $extraParams), 'reason' => $child . '.' . $column];
    }

    private static function replacements(string $table): array
    {
        return match ($table) {
            'classes' => ['password_hash' => null], 'learning_groups' => ['join_code_hash' => null],
            'guardian_verifications' => ['token_hash' => null, 'code_hash' => null, 'status' => 'expired'],
            'deleted_users', 'deleted_contests' => ['snapshot' => '{}'],
            'school_defaults', 'teacher_variants' => ['value' => '{}'],
            'assessment_workflow_commands' => ['lease_until' => null, 'result_json' => null],
            'background_jobs' => ['coordinator_lease_token' => null, 'coordinator_lease_expires_at' => null,
                'input_contract_summary' => '{}', 'ai_contract_summary' => '{}'],
            'background_job_items' => ['lease_token' => null, 'lease_expires_at' => null, 'claimed_by' => null, 'payload_ref' => ''],
            'addon_ai_requests' => ['lease_token' => null, 'lease_expires_at' => null],
            default => [],
        };
    }

    private static function redact(mixed $value): mixed
    {
        if ($value instanceof \stdClass) {
            foreach (get_object_vars($value) as $key => $item) {
                if (self::sensitiveKey($key)) { unset($value->{$key}); }
                else { $value->{$key} = self::redact($item); }
            }
            return $value;
        }
        if (!is_array($value)) { return $value; }
        foreach ($value as $key => $item) {
            if (is_string($key) && self::sensitiveKey($key)) {
                unset($value[$key]);
            } else { $value[$key] = self::redact($item); }
        }
        return $value;
    }
    private static function sensitiveKey(string $key): bool
    {
        $normalized = strtolower((string) preg_replace('/[^a-z0-9]/i', '', $key));
        return preg_match('/(?:password|secret|credential|apikey|accesstoken|refreshtoken|leasetoken|approvaltoken|authorizationenvelope|nonce|cookie|capabilities|sessiontokens)/', $normalized) === 1
            || in_array($normalized, ['token', 'handoffs', 'authorization', 'userpass'], true);
    }

    private static function primary(array $definition): array
    {
        foreach ($definition['indexes'] as $index) { if (!empty($index['primary'])) { return $index['columns']; } }
        throw new DomainException('공통 백업 표의 기본 키를 확인하세요.');
    }

    private static function validIds(mixed $ids, bool $zero = false): array
    {
        if (!is_array($ids) || !array_is_list($ids) || count($ids) > 10000) { throw new DomainException('공통 백업 식별자 목록을 확인하세요.'); }
        $out = [];
        foreach ($ids as $id) {
            if ((!is_int($id) && !is_string($id)) || !preg_match($zero ? '/^(?:0|[1-9][0-9]{0,19})$/D' : '/^[1-9][0-9]{0,19}$/D', (string) $id)
                || (strlen((string) $id) === 20 && strcmp((string) $id, '18446744073709551615') > 0)) {
                throw new DomainException('공통 백업 식별자가 올바르지 않습니다.');
            }
            $out[(string) $id] = (string) $id;
        }
        return array_values($out);
    }

    private static function actor(string $table, string $column, array $roots): array
    { return ['sql' => self::col($table, $column) . '=?', 'params' => [$roots['actorId']]]; }
    private static function school(string $table, string $column, array $roots, bool $stored = false): array
    {
        $keys = $roots['schoolKeys'];
        if ($stored && in_array('0', $keys, true) && $roots['defaultSchoolId'] !== null) { $keys[] = $roots['defaultSchoolId']; }
        return $keys ? ['sql' => 'COALESCE(' . self::col($table, $column) . ",'0') IN (" . implode(',', array_fill(0, count($keys), '?')) . ')', 'params' => $keys] : self::literal('0=1');
    }
    private static function ids(string $table, string $column, array $ids): array
    { return $ids ? ['sql' => self::col($table, $column) . ' IN (' . implode(',', array_fill(0, count($ids), '?')) . ')', 'params' => $ids] : self::literal('0=1'); }
    private static function parent(string $table, string $column, string $parent, string $key, array $where): array
    { return ['sql' => self::col($table, $column) . " IN (SELECT `$parent`.`$key` FROM `$parent` WHERE " . $where[$parent]['sql'] . ')', 'params' => $where[$parent]['params']]; }
    private static function col(string $table, string $column): string { return "`$table`.`$column`"; }
    private static function literal(string $sql): array { return ['sql' => $sql, 'params' => []]; }
    private static function either(array ...$parts): array { return self::combine(' OR ', $parts); }
    private static function both(array ...$parts): array { return self::combine(' AND ', $parts); }
    private static function combine(string $operator, array $parts): array
    { return ['sql' => '(' . implode($operator, array_map(static fn (array $p): string => '(' . $p['sql'] . ')', $parts)) . ')', 'params' => array_merge(...array_column($parts, 'params'))]; }
}
