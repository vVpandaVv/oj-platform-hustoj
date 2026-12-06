<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftReference;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftStore;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobDispatcher;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobEnqueueResult;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\JobTarget;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizPublicationRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizDefinition;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;
use DomainException;

final class QuizBulkPublicationService
{
    public function __construct(
        private readonly QuizRepository $quizzes,
        private readonly QuizService $service,
        private readonly QuizPublicationService $publication,
        private readonly QuizAccessPolicy $access,
        private readonly FormDraftStore $drafts,
        private readonly JobDispatcher $jobs
    ) {}

    public function createPreview(int $actor): array
    {
        $this->assertAccess($actor);
        if (! $this->quizzes instanceof QuizPublicationRepository) { throw new DomainException('전체 초안 조회를 지원하지 않습니다.'); }
        $rows = [];
        $targets = [];
        $cursor = 0;
        while (($candidates = $this->quizzes->publicationCandidates($cursor, 100)) !== []) {
            $next = end($candidates)->problemId()->value();
            if ($next <= $cursor) { throw new DomainException('초안 목록을 안전하게 순회하지 못했습니다.'); }
            foreach ($this->service->managedOverviews($actor, $candidates) as $item) {
                $overview = $item['quiz'];
                $draft = $overview->draft();
                if ($draft === null) { continue; }
                $definition = $draft->definition();
                $published = $overview->published();
                $id = $overview->problemId()->value();
                $status = ! $definition->isEnabled() ? 'blocked'
                    : ($published !== null && $definition->hasSameContent($published->definition()) ? 'unchanged' : 'ready');
                $rows[] = ['problem_id' => $id, 'title' => $definition->title(), 'questions' => $definition->questionCount(),
                    'status' => $status, 'message' => match ($status) {
                        'blocked' => '학습자 제공이 꺼진 초안입니다.',
                        'unchanged' => '같은 내용이 이미 게시되어 있습니다.',
                        default => '저장된 초안을 게시합니다. 기존 응시는 유지합니다.',
                    }];
                if ($status === 'ready') {
                    $targets[$id] = ['problem_id' => $id, 'state' => QuizXmlState::capture($draft, $published)->fingerprint(),
                        'definition_hash' => $this->definitionHash($definition)];
                }
            }
            $cursor = $next;
        }
        $reference = $this->drafts->store('quiz_bulk_publication', $actor, 'quiz_publication',
            hash('sha256', json_encode($targets, JSON_THROW_ON_ERROR)), ['version' => 1, 'rows' => $rows, 'targets' => $targets], 3600);
        return $this->preview($actor, $reference->value());
    }

    public function preview(int $actor, string $reference, int $page = 1): array
    {
        $payload = $this->load($actor, $reference);
        $pages = max(1, (int) ceil(count($payload['rows']) / 100));
        $page = max(1, min($pages, $page));
        return ['reference' => $reference, 'total' => count($payload['rows']),
            'rows' => array_slice($payload['rows'], ($page - 1) * 100, 100),
            'ready' => count($payload['targets']),
            'unchanged' => count(array_filter($payload['rows'], fn ($row) => $row['status'] === 'unchanged')),
            'blocked' => count(array_filter($payload['rows'], fn ($row) => $row['status'] === 'blocked')),
            'page' => $page, 'pages' => $pages];
    }

    public function enqueue(int $actor, string $reference): JobEnqueueResult
    {
        $payload = $this->load($actor, $reference);
        if ($payload['targets'] === []) { throw new DomainException('새로 게시할 활성 초안이 없습니다.'); }
        $targets = [];
        foreach ($payload['targets'] as $id => $target) {
            if (! $this->access->canManage($actor, new ProblemId((int) $id))) {
                throw new DomainException('게시 확인 이후 관리 권한이 변경되었습니다. 다시 검토해 주세요.');
            }
            $targets[] = new JobTarget('problem', (string) $id, $target, $target['state']);
        }
        return $this->jobs->enqueue('quiz_draft_publish', 'bulk_publish', $actor, $targets,
            ['snapshot' => hash('sha256', json_encode($payload['targets'], JSON_THROW_ON_ERROR)), 'target_count' => count($targets)],
            ['problem_ids' => array_map('intval', array_keys($payload['targets'])), 'target_count' => count($targets)],
            'problems.quiz_draft_publish');
    }

    public function execute(int $actor, mixed $payload): array
    {
        $this->assertAccess($actor);
        if (! is_array($payload) || ! is_int($payload['problem_id'] ?? null) || $payload['problem_id'] < 1
            || ! is_string($payload['state'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $payload['state']) !== 1
            || ! is_string($payload['definition_hash'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $payload['definition_hash']) !== 1) {
            throw new DomainException('퀴즈 게시 작업의 입력이 올바르지 않습니다.');
        }
        $managed = $this->service->managed($actor, new ProblemId($payload['problem_id']));
        if ($managed['draft'] !== null && $managed['published'] !== null
            && hash_equals($payload['definition_hash'], $this->definitionHash($managed['draft']->definition()))
            && hash_equals($payload['definition_hash'], $this->definitionHash($managed['published']->definition()))) {
            return ['problem_id' => $payload['problem_id'], 'status' => 'unchanged', 'message' => '확인한 내용이 이미 게시되어 있습니다.'];
        }
        $result = $this->publication->process($actor, [$payload['problem_id'] => $payload['state']], true)[0];
        if (! in_array($result['status'], ['published', 'unchanged'], true)) { throw new DomainException($result['message']); }
        return ['problem_id' => $result['problem_id'], 'status' => $result['status'], 'message' => $result['message']];
    }

    private function load(int $actor, string $reference): array
    {
        $this->assertAccess($actor);
        $draft = $this->drafts->find(new FormDraftReference($reference), $actor);
        $payload = $draft?->payload();
        if ($draft === null || $draft->draftType() !== 'quiz_bulk_publication' || $draft->expiresAt() <= time()
            || ! is_array($payload) || ($payload['version'] ?? null) !== 1
            || ! is_array($payload['rows'] ?? null) || ! array_is_list($payload['rows']) || ! is_array($payload['targets'] ?? null)) {
            throw new DomainException('게시 확인 정보가 없거나 만료되었습니다. 전체 초안을 다시 검토해 주세요.');
        }
        $readyIds = [];
        $seenIds = [];
        foreach ($payload['rows'] as $row) {
            if (! is_array($row) || ! is_int($row['problem_id'] ?? null) || $row['problem_id'] < 1
                || $row['problem_id'] > 2147483647 || isset($seenIds[$row['problem_id']])
                || ! is_string($row['title'] ?? null) || ! is_int($row['questions'] ?? null) || $row['questions'] < 1
                || ! in_array($row['status'] ?? null, ['ready', 'unchanged', 'blocked'], true) || ! is_string($row['message'] ?? null)) {
                throw new DomainException('게시 확인 목록이 손상되었습니다.');
            }
            $seenIds[$row['problem_id']] = true;
            if ($row['status'] === 'ready') { $readyIds[$row['problem_id']] = true; }
        }
        if (count($readyIds) !== count($payload['targets'])) { throw new DomainException('게시 확인 대상이 손상되었습니다.'); }
        foreach ($payload['targets'] as $id => $target) {
            if (! isset($readyIds[$id]) || ! is_array($target) || ($target['problem_id'] ?? null) !== (int) $id
                || ! is_string($target['state'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $target['state']) !== 1
                || ! is_string($target['definition_hash'] ?? null) || preg_match('/^[a-f0-9]{64}$/D', $target['definition_hash']) !== 1) {
                throw new DomainException('게시 확인 대상이 손상되었습니다.');
            }
        }
        return $payload;
    }

    private function assertAccess(int $actor): void
    {
        if ($actor < 1 || ! $this->access->canManageXml($actor)) { throw new DomainException('퀴즈를 게시할 권한이 없습니다.'); }
    }

    private function definitionHash(QuizDefinition $definition): string
    {
        return hash('sha256', json_encode([$definition->contentHash(),
            array_map(fn ($question) => $question->acceptedAnswers(), $definition->questions())], JSON_THROW_ON_ERROR));
    }
}
