<?php
declare(strict_types=1);
namespace OjPrimm\Application;

use DomainException;
use OjPrimm\Generation\LessonSchema;
use OjPrimm\Storage\ManagementStore;
use OjPrimm\Storage\GenerationStore;
use OjPrimm\Storage\Repository;

/** Teacher operations create immutable content versions; learner attempts keep their activity ID. */
final class ActivityManagement
{
    public function __construct(private readonly Repository $records, private readonly ManagementStore $store,
        private readonly PlatformAccess $platform, private readonly ?GenerationStore $generations = null) {}

    public function manage(int $id): array { return $this->view($this->authorized($id)); }
    private function deployments(array $activity): array
    {
        $family = (int)(($activity['family_id'] ?? 0) ?: $activity['id']);
        $groups = []; $result = [];
        foreach ($this->store->deployments($family) as $row) { $groups[$row['context_type'] . '/' . $row['context_id']][] = $row; }
        foreach ($groups as $rows) {
            // D-017: one table lists every deployment of this activity across groups, plus work copies (reuse or edit) not yet deployed.
            $deployed = array_filter($rows, static fn(array $r): bool => in_array($r['status'], ['active','withdrawn'], true));
            $newest = $deployed ? max(array_map(static fn(array $r): int => (int) $r['id'], $deployed)) : 0;
            $rows = array_values(array_filter($rows, static fn(array $r): bool => in_array($r['status'], ['active','withdrawn'], true) || (int) $r['id'] > $newest));
            $type = $rows[0]['context_type']; $id = $rows[0]['context_id'];
            try { $context = $this->platform->authorize($type,$id,'report'); }
            catch (DomainException) { continue; }
            $counts = null; $target = null;
            if ($this->platform instanceof RosterAccess) {
                $members = array_column($this->platform->roster($type,$id),'user_id'); $target = count($members);
                $counts = $this->store->completedCounts(array_column($rows,'id'),$members);
            }
            $this->platform->authorize($type,$id,'report');
            foreach ($rows as $row) {
                $row['id'] = (int)$row['id'];
                $row['context_label'] = $context['label'] ?? $id;
                $row['completed_count'] = $counts === null || !in_array($row['status'], ['active','withdrawn'], true) ? null : (int)($counts[$row['id']] ?? 0);
                $row['target_count'] = $target; $row['revision'] = (int)($row['revision'] ?? 1); $row['content_version'] = (int)($row['content_version'] ?? 1);
                $result[] = $row;
            }
        }
        return $result;
    }
    public function overview(int $id, array $input): array
    {
        [$type,$scope] = $this->context($input);
        $this->platform->assertRole('teach');
        $this->platform->authorize($type,$scope,'report');
        $a = $this->records->findActivity($id);
        if (!$a || $a['context_type'] !== $type || $a['context_id'] !== $scope) { throw new DomainException('활동의 대상 그룹을 확인하세요.'); }
        $op = in_array($a['status'] ?? 'active',['active','withdrawn'],true) ? 'report' : 'assign';
        $this->platform->authorize($type,$scope,$op);
        $lesson = $a['lesson'] ?? [];
        $deployments = $this->deployments($a);
        $this->platform->authorize($type,$scope,$op);
        return ['deployments'=>$deployments,'activity'=>array_intersect_key($a,array_flip(['id','title','context_type','context_id','status','content_version','target_problem_id','target_title','support_kind'])),
            'objectives'=>$lesson['objectives'] ?? [], 'criteria'=>$a['assessment_criteria'] ?? [],
            'stages'=>array_map(static fn($s)=>array_intersect_key($s,array_flip(['key','label','prompt','task'])), $lesson['stages'] ?? PrimmService::STAGES)];
    }
    public function original(int $id, int $student, array $input): array
    {
        [$type,$scope] = $this->context($input);
        $this->platform->assertRole('teach');
        $this->platform->authorize($type,$scope,'report',$student);
        $a = $this->records->findActivity($id);
        if ($student < 1 || !$a || $a['context_type'] !== $type || $a['context_id'] !== $scope
            || !in_array($a['status'] ?? 'active',['active','withdrawn'],true) || !$this->platform instanceof RosterAccess
            || !in_array($student,array_map('intval',array_column($this->platform->roster($type,$scope),'user_id')),true)) {
            throw new DomainException('이 학생의 저장 원문을 열 수 없습니다.');
        }
        $attempt = $this->records->findAttempt($id,$student);
        if (!$attempt) { throw new DomainException('저장한 원문이 없습니다.'); }
        $this->platform->authorize($type,$scope,'report',$student);
        return ['activity_id'=>$id,'user_id'=>$student,'source_token'=>ObservationReport::sourceToken($attempt),
            'responses'=>array_filter(array_intersect_key($attempt['responses'] ?? [], ObservationReport::STAGES),'is_string'),
            'draft_code'=>$attempt['draft_code'] ?? ''];
    }
    public function reviewMaterial(int $id): array {
        $row=$this->authorized($id);$lesson=$row['lesson']??[];$criteria=[];
        foreach (($row['assessment_criteria']??[]) as $i=>$text) { $criteria[]=['id'=>$row['criterion_ids'][$i]??'criterion_'.($i+1),'title'=>$text]; }
        return ['revision'=>(int)($row['revision']??1),'title'=>$row['title'],'criteria'=>$criteria,
            'activity'=>['objectives'=>$lesson['objectives']??[],'targetTitle'=>$row['target_title']??'',
                'stageCriteria'=>$row['stage_criteria']??[],
                'publicDemo'=>array_intersect_key($lesson['demo']??[],array_flip(['code','input','explanation'])),
                'stages'=>array_map(static fn($s)=>array_intersect_key($s,array_flip(['key','label','prompt','questions','task'])),$lesson['stages']??PrimmService::STAGES)]];
    }
    public function edit(int $id, array $input): array
    {
        $base = $this->authorized($id);
        $this->revision($base, $input);
        $patch = $input['patch'] ?? null;
        if (! is_array($patch) || array_diff(array_keys($patch), ['title', 'lesson','assessment_criteria','stage_criteria','criterion_ids']) !== []) { throw new DomainException('수정할 제목과 수업 자료를 확인해 주세요.'); }
        $criteria=$patch['assessment_criteria']??($base['assessment_criteria']??[]);
        if (!is_array($criteria)||!array_is_list($criteria)||count($criteria)>12) { throw new DomainException('평가 기준은 최대 12개입니다.'); }
        $criteria=array_map(static fn($v)=>LessonSchema::text($v,500,'평가 기준'),$criteria);
        $ids=$patch['criterion_ids']??array_map(static fn($i)=>$base['criterion_ids'][$i]??'criterion_'.($i+1),array_keys($criteria));
        if(!is_array($ids)||!array_is_list($ids)||count($ids)!==count($criteria)||count(array_filter($ids,static fn($v)=>is_string($v)&&preg_match('/^criterion_[a-zA-Z0-9_-]{1,64}$/D',$v)))!==count($ids)||count(array_unique($ids))!==count($ids)||count(array_unique($criteria))!==count($criteria)){throw new DomainException('평가 기준 항목과 이름은 중복되지 않아야 합니다.');}
        $links = $patch['stage_criteria'] ?? ($base['stage_criteria'] ?? []);
        if (!is_array($links) || array_diff(array_keys($links),['predict','run','investigate','modify','make'])) { throw new DomainException('단계별 관찰 기준을 확인해 주세요.'); }
        foreach ($links as $stage=>$names) {
            if (!is_array($names) || !array_is_list($names) || count($names)>12 || count(array_filter($names,'is_string'))!==count($names)) { throw new DomainException('단계별 기준 선택을 확인해 주세요.'); }
            if (isset($patch['stage_criteria']) && array_diff($names,$criteria)) { throw new DomainException('평가 기준에 등록된 항목만 연결할 수 있습니다.'); }
            $links[$stage] = array_values(array_intersect($criteria,$names));
        }
        $title = LessonSchema::text($patch['title'] ?? $base['title'], 191, '수업 제목');
        $lesson = $patch['lesson'] ?? ($base['lesson'] ?? null);
        if (!is_array($base['lesson'] ?? null) && is_array($lesson)) { throw new DomainException('수동 활동에 다른 유형의 수업 자료를 지정할 수 없습니다.'); }
        if (!is_array($lesson) && (!array_key_exists('assessment_criteria',$patch) || $lesson!==null)) { throw new DomainException('수동 활동에서는 평가 기준만 수정할 수 있습니다.'); }
        // A browser may edit teaching content, never supply a successful execution certificate.
        if (is_array($lesson)) {
            $lesson['verification'] = ['status' => 'not_executed', 'note' => LessonSchema::NOTE];
            $lesson = LessonSchema::validateNormalized($lesson, $base['lesson']['language'], $base['support_kind']);
        }
        $data = array_replace($base, ['title' => $title, 'lesson' => $lesson,'assessment_criteria'=>$criteria,'criterion_ids'=>$ids,'stage_criteria'=>$links, 'status' => 'draft',
            'creator_user_id' => $this->platform->actorId(), 'created_at' => gmdate('Y-m-d H:i:s'),
            'updated_at' => gmdate('Y-m-d H:i:s'), 'quality' => ['status' => 'pending', 'notes' => ['편집한 내용은 전체 재검증 후 배포합니다.']]]);
        unset($data['id'], $data['generation_id'], $data['workflow_snapshot']);
        $data['quality'] = GenerationService::qualityForOrigin($data['quality'], $data['template_origin']);
        $this->fresh($base);
        $key = $this->requestKey($input, ['edit', $id, $input['expected_revision'] ?? 1, $patch]);
        $version = $this->store->version($base, $data, $key);
        $this->audit('version_created', $version);
        return $this->view($version);
    }
    public function publish(int $id, array $input): array
    {
        $activity = $this->authorized($id);
        $this->revision($activity, $input);
        if (isset($activity['lesson']) && (($activity['lesson']['verification']['status'] ?? '') !== 'verified'
            || ($activity['lesson']['verification']['engine'] ?? '') !== 'oj')) { throw new DomainException('OJ 검증을 통과한 수업만 공개할 수 있습니다. 먼저 전체 검증을 실행해 주세요.'); }
        if (in_array($activity['quality']['status'] ?? '', ['review_required', 'needs_review'], true) && ($input['acknowledge_review'] ?? false) !== true) {
            throw new DomainException('품질 검토 사유를 확인한 뒤 검토 완료를 선택해 주세요.');
        }
        $this->fresh($activity);
        if (isset($input['assessment_mode']) && !is_bool($input['assessment_mode'])) { throw new DomainException('평가 배포 여부를 확인해 주세요.'); }
        $assessmentMode = !empty($activity['assessment_mode']) || !empty($activity['workflow_snapshot']) || ($input['assessment_mode'] ?? false) === true;
        // Match the trusted source loader's stored authoring bytes, before display-only provenance decoration.
        $workflowSnapshot = $assessmentMode ? \OjPrimm\Addon\WorkflowSource::deploymentSnapshot($this->platform->actorId(),$this->records->findActivity($id) ?? $activity) : null;
        $required=$assessmentMode&&\OjPrimm\Addon\Participation::gateway()!==null;
        $update=$required&&method_exists($this->store,'updateAndPin')?'updateAndPin':'update';
        $saved = $this->store->$update($id, (int) ($activity['revision'] ?? 1), ['participation_required'=>$required,'status' => 'active','assessment_mode'=>$assessmentMode,'workflow_snapshot'=>$workflowSnapshot,
            'template_origin' => $activity['template_origin'], 'generation_kind' => $activity['generation_kind'] ?? '', 'quality' => $activity['quality'] ?? [],
            'reviewed_by' => $this->platform->actorId(), 'reviewed_at' => gmdate('Y-m-d H:i:s')]);
        $this->audit('published', $saved);
        return $this->view($saved);
    }
    public function withdraw(int $id, array $input): array
    {
        $activity = $this->authorized($id); $this->revision($activity, $input);
        $this->fresh($activity);
        $saved = $this->store->update($id, (int) ($activity['revision'] ?? 1), ['status' => 'withdrawn']);
        $this->audit('withdrawn', $saved);
        return $this->view($saved);
    }
    /** Restore the same deployment without repinning content, rubric, attempts or publication. */
    public function restore(int $id, array $input): array
    {
        $activity = $this->authorized($id); $this->revision($activity, $input);
        if (($activity['status'] ?? '') !== 'withdrawn') { throw new DomainException('회수된 활동만 복원할 수 있습니다.',409); }
        $this->platform->authorize($activity['context_type'], $activity['context_id'], 'assign');
        $saved = $this->store->update($id, (int) ($activity['revision'] ?? 1), ['status' => 'active']);
        $this->audit('restored', $saved);
        return $this->view($saved);
    }
    public function cloneActivity(int $id, array $input): array
    {
        $base = $this->authorized($id);
        [$type, $contextId] = $this->context($input);
        // 1.2.0: a reuse is a new deployment, so it targets a group (also how an older class activity reaches a group).
        PrimmService::assertGroupTarget($type);
        $context = $this->platform->authorize($type, $contextId, 'assign');
        $problem = $this->platform->problem($base['target_problem_id'], $type, $contextId)['problem'];
        if (! hash_equals($base['target_hash'], $problem['content_hash'])) { throw new DomainException('목표 문제가 변경되었습니다. 바뀐 문제로 새 자료를 생성해 주세요.'); }
        if ($base['support_problem_id'] !== null) { $this->freshSupport($base, $type, $contextId); }
        $data = array_replace($base, ['title' => LessonSchema::text($input['title'] ?? $base['title'], 191, '활동 제목'),
            'creator_user_id' => $this->platform->actorId(), 'context_type' => $type, 'context_id' => $contextId,
            'context_revision' => $context['revision'], 'status' => 'draft', 'reused_from' => $id,
            'created_at' => gmdate('Y-m-d H:i:s'), 'updated_at' => gmdate('Y-m-d H:i:s')]);
        unset($data['id'], $data['generation_id'], $data['workflow_snapshot']);
        // A new assignment reuses immutable verified content, never other learners' attempts.
        $this->platform->authorize($type, $contextId, 'assign');
        $copy = $this->store->version($base, $data, $this->requestKey($input, ['clone', $id, $type, $contextId, $data['title']]));
        $this->audit('reused', $copy);
        return $this->view($copy);
    }

    /** Invoked inside GenerationStore::complete's transaction and lease fence. */
    public function acceptGenerated(array $job, array $lesson, array $quality): array
    {
        $this->platform->assertRole('teach');
        if ($this->platform->actorId() !== $job['creator_user_id']) { throw new DomainException('생성 요청자가 변경되었습니다.'); }
        $context = $this->platform->authorize($job['context_type'], $job['context_id'], 'assign');
        $problem = $this->platform->problem($job['target_problem_id'], $job['context_type'], $job['context_id'])['problem'];
        if (! hash_equals($job['target_hash'], $problem['content_hash'])) { throw new DomainException('목표 문제가 변경되어 자료를 배포하지 않았습니다.'); }
        $templateOrigin = GenerationService::templateOriginForJob($job, $this->records, $this->generations);
        $quality = GenerationService::qualityForOrigin($quality, $templateOrigin);
        $review = in_array($quality['status'] ?? '', ['review_required', 'needs_review'], true);
        $profile = $job['profile'] ?? [];
        $publish = $profile['auto_publish'] ?? true;
        $status = $review ? 'review' : ($publish ? 'active' : 'draft');
        if(\OjPrimm\Addon\WorkflowSource::requiresWorkflowReview($profile)){$status='review';} // Only explicitly selected assessments require the shared review snapshot.
        $changes = ['lesson' => $lesson, 'quality' => $quality, 'status' => $status,
            'generation_id' => $job['id'], 'profile' => $profile, 'practice_required' => true,
            'template_origin' => $templateOrigin, 'generation_kind' => $templateOrigin ? 'template' : 'ai'];
        if (! empty($job['draft_activity_id'])) {
            $draft = $this->authorized((int) $job['draft_activity_id']);
            if (! in_array($draft['status'], ['draft', 'review'], true)
                || (int) ($draft['revision'] ?? 1) !== (int) ($job['draft_revision'] ?? 0)) { throw new DomainException('검증 중 편집 버전이 변경되었습니다. 새 버전을 검증해 주세요.'); }
            return $this->store->update($draft['id'], (int) $job['draft_revision'], $changes);
        }
        $parentId = (int) ($job['parent_activity_id'] ?? 0);
        $parent = $parentId > 0 ? $this->authorized($parentId) : null;
        $now = gmdate('Y-m-d H:i:s');
        $data = $changes + ['creator_user_id' => $job['creator_user_id'],
            'title' => $job['title'] !== '' ? $job['title'] : $lesson['title'], 'context_type' => $job['context_type'],
            'context_id' => $job['context_id'], 'context_revision' => $context['revision'],
            'target_problem_id' => $job['target_problem_id'], 'target_title' => $problem['title'], 'target_hash' => $problem['content_hash'],
            'support_kind' => $job['support_kind'], 'support_problem_id' => null, 'support_title' => 'AI 생성 수정 도움 활동',
            'support_hash' => '', 'support_is_target' => false, 'demo_code' => 'ai_generated',
            'created_at' => $now, 'updated_at' => $now];
        return $this->store->version($parent, $data, 'generation:' . $job['id'], true);
    }

    public function activities(array $input): array
    {
        [$type, $id] = $this->context($input); $this->platform->assertRole('teach');
        $this->platform->authorize($type, $id, 'report');
        $limit = max(1, min(100, (int) ($input['limit'] ?? 25)));
        $cursor = (int) ($input['cursor'] ?? 0);
        $items = $this->store->page($type, $id, $cursor, $limit);
        return ['items' => array_map($this->summary(...), $items), 'next_cursor' => count($items) === $limit ? (string) end($items)['id'] : ''];
    }
    public function report(array $input): array
    {
        [$type, $contextId] = $this->context($input); $this->platform->assertRole('teach');
        $this->platform->authorize($type, $contextId, 'report');
        if (! $this->platform instanceof RosterAccess) { throw new DomainException('전체 학생 명단 조회를 사용할 수 없습니다.'); }
        $sourceOnly = ($input['view'] ?? '') === 'submissions';
        $assessment = ($input['view'] ?? '') === 'assessment';
        $reportOnly = ($input['view'] ?? '') === 'report';
        if (($sourceOnly || $assessment || $reportOnly) && (!is_scalar($input['activity_id'] ?? null) || !preg_match('/^[1-9][0-9]{0,17}$/D', (string)$input['activity_id']))) {
            throw new DomainException('제출 현황을 확인할 활동을 선택하세요.');
        }
        $activityId = (int) ($input['activity_id'] ?? 0);
        if ($activityId < 1) { $page = $this->store->page($type, $contextId, 0, 1); $activityId = (int) ($page[0]['id'] ?? 0); }
        $activity = $activityId > 0 ? $this->authorized($activityId, 'report') : null;
        if ($activity !== null && ($activity['context_type'] !== $type || $activity['context_id'] !== $contextId)) { throw new DomainException('보고서의 수업 범위가 다릅니다.'); }
        if ($activity !== null && in_array($input['view'] ?? '', ['submissions','assessment','report'], true)
            && !in_array($activity['status'] ?? 'active', ['active','withdrawn'], true)) { throw new DomainException('배포된 활동만 현황을 열 수 있습니다.'); }
        $roster = $this->platform->roster($type, $contextId);
        $attempts = $activity === null ? [] : array_column($sourceOnly ? $this->store->receiptStates($activityId) : $this->store->attempts($activityId), null, 'user_id');
        $items = []; $counts = ['not_started' => 0, 'in_progress' => 0, 'process_complete' => 0, 'accepted' => 0];
        $search = LessonSchema::text($input['search'] ?? '', 120, '검색어', true);
        $filter = $input['status'] ?? '';
        if (!in_array($filter,['','not_started','in_progress','process_complete'],true)) { throw new DomainException('과정 상태를 확인하세요.'); }
        foreach ($roster as $learner) {
            $actor = (int) $learner['user_id'];
            $attempt = $attempts[$actor] ?? null;
            if ($attempt !== null) { unset($attempt['last_request_hash'], $attempt['make_submission_watch'], $attempt['make_submission_linked'], $attempt['make_submission_recent']); }
            $status = $attempt === null ? 'not_started' : (($attempt['status'] ?? '') === 'process_complete' ? 'process_complete' : 'in_progress');
            ++$counts[$status]; if ($attempt['is_accepted'] ?? false) { ++$counts['accepted']; }
            if ($filter !== '' && $status !== $filter) { continue; }
            $item = $learner + ['attempt' => $attempt, 'status' => $status, 'current_stage' => $attempt['current_stage'] ?? '',
                'process_complete' => $status === 'process_complete', 'is_accepted' => $attempt['is_accepted'] ?? false,
                'verified_at' => $attempt['verified_at'] ?? null];
            if ($sourceOnly) {
                $item = array_intersect_key($item, array_flip(['user_id','display_name','status','current_stage','process_complete']));
                $item['has_original'] = $attempt !== null;
                $item['last_saved_at'] = $attempt['updated_at'] ?? null;
            } elseif ($assessment || $reportOnly) {
                $item = array_intersect_key($item, array_flip(['user_id','display_name','status','current_stage','process_complete','verified_at','is_accepted']));
                $item['has_original'] = $attempt !== null;
            }
            if ($search === '' || stripos($actor . ' ' . $learner['display_name'] . ' ' . ($learner['management_name'] ?? ''), $search) !== false) { $items[] = $item; }
        }
        usort($items, static fn (array $a, array $b): int => $a['user_id'] <=> $b['user_id']);
        $binding = hash('sha256', json_encode([$type, $contextId, $activityId, $search, $filter, $sourceOnly, $assessment, $reportOnly, array_column($roster, 'user_id')], JSON_THROW_ON_ERROR));
        $offset = 0;
        if (($input['cursor'] ?? '') !== '') {
            $cursor = json_decode(base64_decode((string) $input['cursor'], true) ?: '', true);
            if (! is_array($cursor) || ($cursor['binding'] ?? '') !== $binding || ! is_int($cursor['offset'] ?? null) || $cursor['offset'] < 0) { throw new DomainException('명단 또는 보고서가 변경되었습니다. 첫 페이지를 다시 열어 주세요.'); }
            $offset = $cursor['offset'];
        }
        $limit = max(1, min(100, (int) ($input['limit'] ?? 50))); $total = count($items);
        $page = array_slice($items, $offset, $limit);
        if ($sourceOnly) { unset($counts['accepted']); }
        $next = $offset + $limit < $total ? base64_encode(json_encode(['binding' => $binding, 'offset' => $offset + $limit], JSON_THROW_ON_ERROR)) : '';
        $this->platform->authorize($type, $contextId, 'report');
        return ['items' => $page, 'total' => $total, 'next_cursor' => $next, 'counts' => $counts, 'activity_id' => $activityId,
            'activity_title' => $activity['title'] ?? ''] + ($assessment ? ['criteria'=>$activity['assessment_criteria'] ?? [], 'stage_criteria'=>$activity['stage_criteria'] ?? []] : []);
    }
    /** Scope is derived from the deployed activity, never from a caller-supplied group. */
    public function authorizeReportSettings(int $id): void
    {
        $this->authorized($id,'assign');
    }
    public function reportScope(int $id, int $student, bool $withEvidence, ?array $policy=null): array
    {
        $activity = $this->authorized($id, 'report');
        if (($activity['status'] ?? '') === 'draft' || ! $this->platform instanceof RosterAccess) {
            throw new DomainException('배포된 활동과 학생 명단을 확인해 주세요.');
        }
        $roster = $this->platform->roster($activity['context_type'], $activity['context_id']);
        $learners = [];
        foreach ($roster as $row) {
            $uid = (int) $row['user_id'];
            if ($student === 0 || $student === $uid) { $learners[$uid] = (string) $row['display_name']; }
        }
        if ($student !== 0 && ! isset($learners[$student])) { throw new DomainException('현재 명단에 없는 학생의 보고서에는 접근할 수 없습니다.'); }
        ksort($learners, SORT_NUMERIC);
        $scope = ['activity' => $id, 'teacher' => $this->platform->actorId(), 'student' => $student,
            'title' => $activity['title'], 'members' => array_keys($learners), 'label' => $student ? $learners[$student] : '전체 그룹'];
        $scope['policy']=$policy??ObservationReport::defaults();
        $scope['labels']=$learners;
        $attempts = $student ? array_filter([$this->records->findAttempt($id, $student)]) : $this->store->attempts($id);
        $scope['sources']=[];
        foreach($attempts as $a){$uid=(int)$a['user_id'];if(isset($learners[$uid])){$scope['sources'][$uid]=ObservationReport::fingerprints($a);
            $scope['results'][$uid]=['result'=>ObservationReport::result($a),'token'=>ObservationReport::resultToken($a),'source_token'=>ObservationReport::sourceToken($a)];}}
        if ($withEvidence || ($student && $scope['policy']['prepare'])) {
            $scope['draft'] = ObservationReport::compose($activity, $learners, $attempts);
            if ($student && $scope['policy']['write_draft']) { $scope['suggested'] = ObservationReport::individual($activity, reset($attempts) ?: [],$scope['policy']); }
        }
        $this->platform->authorize($activity['context_type'], $activity['context_id'], 'report');
        return $scope;
    }
    /**
     * D-016 bulk scopes: one authorization, one roster and one attempt read for up to 100 students.
     * Students outside the current roster are returned in 'missing' instead of failing the whole batch.
     */
    public function reportScopes(int $id, array $students, ?array $policy=null): array
    {
        if (count($students) > 100) { throw new DomainException('한 번에 100명까지 처리할 수 있습니다.'); }
        $activity = $this->authorized($id, 'report');
        if (($activity['status'] ?? '') === 'draft' || ! $this->platform instanceof RosterAccess) {
            throw new DomainException('배포된 활동과 학생 명단을 확인해 주세요.');
        }
        $context = $this->platform->authorize($activity['context_type'], $activity['context_id'], 'report');
        $learners = [];
        foreach ($this->platform->roster($activity['context_type'], $activity['context_id']) as $row) { $learners[(int) $row['user_id']] = (string) $row['display_name']; }
        ksort($learners, SORT_NUMERIC);
        $attempts = array_column($this->store->attempts($id), null, 'user_id');
        $wanted = $students === [] ? array_keys($learners) : array_values(array_unique(array_map('intval', $students)));
        $scopes = []; $missing = [];
        foreach ($wanted as $uid) {
            if (! isset($learners[$uid])) { $missing[] = $uid; continue; }
            $attempt = $attempts[$uid] ?? null;
            $scopes[$uid] = ['activity' => $id, 'teacher' => $this->platform->actorId(), 'student' => $uid, 'title' => $activity['title'],
                'members' => [$uid], 'label' => $learners[$uid], 'policy' => $policy ?? ObservationReport::defaults(), 'labels' => [$uid => $learners[$uid]],
                'sources' => $attempt ? [$uid => ObservationReport::fingerprints($attempt)] : [],
                'results' => $attempt ? [$uid => ['result' => ObservationReport::result($attempt), 'token' => ObservationReport::resultToken($attempt), 'source_token'=>ObservationReport::sourceToken($attempt)]] : []];
            if ($attempt && ($policy['write_draft'] ?? true)) { $scopes[$uid]['suggested'] = ObservationReport::individual($activity, $attempt, $scopes[$uid]['policy']); }
        }
        $this->platform->authorize($activity['context_type'], $activity['context_id'], 'report');
        return ['scopes' => $scopes, 'missing' => $missing, 'title' => (string) $activity['title'],
            'group' => (string) ($context['label'] ?? $activity['context_id'])];
    }
    public function exportCsv(array $input): string
    {
        $input['cursor'] = ''; $input['limit'] = 100;
        $receipts = ($input['view'] ?? '') === 'submissions';
        $rows = [$receipts ? ['학습자 번호','표시 이름','진행 상태','현재 단계','과정 완료'] : ['학습자 번호', '표시 이름', '관리용 이름', '진행 상태', '현재 단계', '과정 완료', '최종 정답', '정답 확인 시각']];
        do {
            $page = $this->report($input);
            foreach ($page['items'] as $item) { $rows[] = $receipts ? [$item['user_id'],$item['display_name'],$item['status'],$item['current_stage'],$item['process_complete'] ? '예' : '아니오'] : [$item['user_id'], $item['display_name'], $item['management_name'] ?? '',
                $item['status'], $item['current_stage'], $item['process_complete'] ? '예' : '아니오', $item['is_accepted'] ? '예' : '아니오', $item['verified_at'] ?? '']; }
            $input['cursor'] = $page['next_cursor'];
        } while ($input['cursor'] !== '');
        $stream = fopen('php://temp', 'w+');
        foreach ($rows as $row) {
            $safe = array_map(static function ($value): string { $value = (string) $value; return preg_match('/^[\s]*[=+@-]/u', $value) ? "'" . $value : $value; }, $row);
            fputcsv($stream, $safe, ',', '"', '', "\r\n");
        }
        rewind($stream); $csv = stream_get_contents($stream); fclose($stream); return $csv;
    }
    private function view(array $activity): array
    {
        $family = (int) (($activity['family_id'] ?? 0) ?: $activity['id']); $versions = [];
        foreach ($this->store->versions($family) as $version) {
            // A reused family can span classes: never reveal another class's private metadata.
            try { $this->platform->authorize($version['context_type'], $version['context_id'], 'report'); }
            catch (DomainException) { continue; }
            $versions[] = $this->summary($version);
        }
        return ['activity' => $this->summary($activity), 'lesson' => $activity['lesson'] ?? null,'assessment_criteria'=>$activity['assessment_criteria']??[],
            'manual_stages' => isset($activity['lesson']) ? [] : PrimmService::STAGES,
            'revision' => (int) ($activity['revision'] ?? 1), 'state' => $activity['status'], 'versions' => $versions];
    }
    private function authorized(int $id, string $operation = 'assign'): array
    {
        $this->platform->assertRole('teach');
        $activity = $this->records->findActivity($id) ?? throw new DomainException('수업 자료를 찾을 수 없습니다.');
        $this->platform->authorize($activity['context_type'], $activity['context_id'], $operation);
        return $this->provenance($activity);
    }
    private function fresh(array $activity): void
    {
        $this->platform->authorize($activity['context_type'], $activity['context_id'], 'assign');
        $problem = $this->platform->problem($activity['target_problem_id'], $activity['context_type'], $activity['context_id'])['problem'];
        if (! hash_equals($activity['target_hash'], $problem['content_hash'])) { throw new DomainException('목표 문제가 변경되었습니다. 새 자료를 생성해 주세요.'); }
        if ($activity['support_problem_id'] !== null) { $this->freshSupport($activity, $activity['context_type'], $activity['context_id']); }
    }
    private function freshSupport(array $activity, string $type, string $contextId): void
    {
        $this->platform->assertSupport($activity['support_problem_id'], $activity['support_kind'], $type, $contextId);
        $support = $this->platform->problem($activity['support_problem_id'], $type, $contextId)['problem'];
        if (! hash_equals($activity['support_hash'], $support['content_hash'])) { throw new DomainException('지원 문제가 변경되었습니다. 바뀐 템플릿으로 새 활동을 만들어 주세요.'); }
    }
    private function revision(array $activity, array $input): void
    {
        if ((int) ($input['expected_revision'] ?? 0) !== (int) ($activity['revision'] ?? 1)) { throw new DomainException('수업 버전이 변경되었습니다. 다시 불러와 주세요.'); }
    }
    private function context(array $input): array
    {
        $type = $input['context_type'] ?? ''; $id = (string) ($input['context_id'] ?? '');
        if (! in_array($type, ['class', 'group'], true)) { throw new DomainException('그룹을 선택해 주세요.'); }
        $id = str_starts_with($id, $type . ':') ? substr($id, strlen($type) + 1) : $id;
        if (preg_match('/^[1-9][0-9]{0,17}$/D', $id) !== 1) { throw new DomainException('그룹 번호를 확인해 주세요.'); }
        return [$type, $type . ':' . $id];
    }
    private function requestKey(array $input, array $fallback): string
    {
        $key = $input['request_key'] ?? hash('sha256', json_encode($fallback, JSON_THROW_ON_ERROR));
        if (! is_string($key) || preg_match('/^[a-zA-Z0-9_.:-]{8,160}$/D', $key) !== 1) { throw new DomainException('작업 요청 키가 올바르지 않습니다.'); }
        return $this->platform->actorId() . ':' . $fallback[0] . ':' . $fallback[1] . ':' . $key;
    }
    private function summary(array $activity): array
    {
        $activity = $this->provenance($activity);
        unset($activity['lesson'], $activity['request_key_hash'], $activity['request_payload_hash']); return $activity;
    }
    private function provenance(array $activity): array
    {
        $activity['template_origin'] = GenerationService::templateOriginForActivity($activity, $this->records, $this->generations);
        if ($activity['template_origin']) { $activity['generation_kind'] = 'template'; }
        $activity['quality'] = GenerationService::qualityForOrigin($activity['quality'] ?? [], $activity['template_origin']);
        return $activity;
    }
    private function audit(string $operation, array $activity): void
    {
        if (function_exists('do_action')) { do_action('oj_primm_activity_management', $operation, $activity['id'], $this->platform->actorId()); }
    }
}
