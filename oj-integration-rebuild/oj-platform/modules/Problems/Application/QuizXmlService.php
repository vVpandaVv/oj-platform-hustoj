<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftStore;
use CodingPanda\OjPlatform\Modules\Jobs\Contract\FormDraftReference;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemNumberChangeLock;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizXmlRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemDraft;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlItem;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;
use DomainException;
use InvalidArgumentException;
use Throwable;

final class QuizXmlService
{
    public function __construct(
        private readonly QuizXmlCodec $codec,
        private readonly QuizRepository $quizzes,
        private readonly ProblemCatalogService $catalog,
        private readonly QuizAccessPolicy $access,
        private readonly FormDraftStore $drafts,
        private readonly ProblemNumberChangeLock $lock,
        private readonly ErrorReporter $errors
    ) {}

    public function assertAccess(int $actor): void
    {
        if ($actor < 1 || ! $this->access->canManageXml($actor)) {
            throw new DomainException('퀴즈 XML을 관리할 권한이 없습니다.');
        }
    }

    public function previewUpload(int $actor, string $name, string $path, int $size, bool $overwrite): array
    {
        $this->assertAccess($actor);
        if (strtolower(pathinfo($name, PATHINFO_EXTENSION)) !== 'xml' || $size < 1 || $size > QuizXmlCodec::MAX_BYTES
            || ! is_file($path) || is_link($path) || ! is_readable($path) || filesize($path) !== $size) {
            throw new DomainException('20MB 이하의 퀴즈 XML 파일을 선택해 주세요.');
        }
        $xml = file_get_contents($path, false, null, 0, QuizXmlCodec::MAX_BYTES + 1);
        if (! is_string($xml) || strlen($xml) !== $size) { throw new DomainException('퀴즈 XML 파일을 읽지 못했습니다.'); }
        return $this->createPreview($actor, $xml, $overwrite);
    }

    public function createPreview(int $actor, string $xml, bool $overwrite = false): array
    {
        $this->assertAccess($actor);
        $this->assertUnlocked();
        $document = $this->codec->decode($xml);
        [$rows, $baselines] = $this->rows($actor, $document['items'], $overwrite);
        $hash = hash('sha256', $xml);
        $reference = $this->drafts->store('quiz_xml_import', $actor, 'quiz_xml', $hash, [
            'version' => 1, 'xml' => $xml, 'xml_hash' => $hash, 'overwrite' => $overwrite, 'baselines' => $baselines,
        ], 3600);
        return ['reference' => $reference->value(), 'rows' => $rows, 'issues' => $document['issues']];
    }

    public function preview(int $actor, string $reference): array
    {
        $this->assertAccess($actor);
        $payload = $this->load($actor, $reference, 'quiz_xml_import');
        $document = $this->codec->decode($payload['xml']);
        [$rows] = $this->rows($actor, $document['items'], $payload['overwrite'], $payload['baselines']);
        return ['reference' => $reference, 'rows' => $rows, 'issues' => $document['issues']];
    }

    /** @param list<int> $selected */
    public function apply(int $actor, string $reference, array $selected): string
    {
        $this->assertAccess($actor);
        $this->assertUnlocked();
        if ($selected === [] || count($selected) > QuizXmlCodec::MAX_ITEMS) {
            throw new DomainException('가져올 퀴즈를 1개 이상 선택해 주세요.');
        }
        $payload = $this->load($actor, $reference, 'quiz_xml_import');
        $document = $this->codec->decode($payload['xml']);
        [$previewRows] = $this->rows($actor, $document['items'], $payload['overwrite'], $payload['baselines']);
        $items = [];
        $rows = [];
        foreach ($document['items'] as $index => $item) { $items[$item->index()] = $item; $rows[$item->index()] = $previewRows[$index]; }
        foreach ($selected as $index) {
            if (! is_int($index) || ! isset($items[$index])) { throw new DomainException('미리보기에 없는 퀴즈 항목이 선택되었습니다.'); }
        }
        if (! $this->quizzes instanceof QuizXmlRepository) { throw new DomainException('안전한 퀴즈 XML 저장 기능을 사용할 수 없습니다.'); }
        $results = [];
        foreach (array_unique($selected) as $index) {
            $item = $items[$index];
            $row = $rows[$index];
            $result = ['problem_id' => $item->problemId()->value(), 'title' => $item->definition()->title(), 'status' => 'failed', 'message' => ''];
            try {
                if ($row['blocked']) { throw new DomainException($row['message']); }
                $baseline = $payload['baselines'][$index];
                $this->lock->withExclusiveLock([$item->problemId()->value()], function () use ($actor, $item, $baseline): void {
                    $current = $this->state($actor, $item);
                    if (! hash_equals($baseline['problem'], $current['problem']) || ! hash_equals($baseline['quiz'], $current['quiz'])) {
                        throw new DomainException('미리보기 이후 문제 또는 퀴즈가 변경되었습니다. 다시 분석해 주세요.');
                    }
                    $this->quizzes->saveImportedDraft($item->problemId(), $item->definition(), $actor, new QuizXmlState($baseline['quiz']));
                });
                $result['status'] = 'saved';
                $result['message'] = '초안으로 저장했습니다.';
            } catch (DomainException | InvalidArgumentException $error) {
                $result['message'] = $error->getMessage();
            } catch (Throwable $error) {
                $this->errors->report($error);
                $result['message'] = '초안을 저장하지 못했습니다. 시스템 상태를 확인해 주세요.';
            }
            $results[] = $result;
        }
        $result = $this->drafts->store('quiz_xml_result', $actor, 'quiz_xml', $reference, ['version' => 1, 'rows' => $results], 3600);
        try { $this->drafts->discard(new FormDraftReference($reference), $actor); }
        catch (Throwable $error) { $this->errors->report($error); }
        return $result->value();
    }

    public function result(int $actor, string $reference): array
    {
        $this->assertAccess($actor);
        $payload = $this->load($actor, $reference, 'quiz_xml_result');
        if (! is_array($payload['rows'] ?? null) || count($payload['rows']) > QuizXmlCodec::MAX_ITEMS) {
            throw new DomainException('퀴즈 가져오기 결과 형식이 올바르지 않습니다.');
        }
        foreach ($payload['rows'] as $row) {
            if (! is_array($row) || ! is_int($row['problem_id'] ?? null) || $row['problem_id'] < 1
                || ! is_string($row['title'] ?? null) || ! is_string($row['message'] ?? null)
                || ! in_array($row['status'] ?? null, ['saved', 'failed'], true)) {
                throw new DomainException('퀴즈 가져오기 결과 행이 올바르지 않습니다.');
            }
        }
        return $payload['rows'];
    }

    public function export(int $actor, string $selection, string $source): string
    {
        $this->assertAccess($actor);
        if (! in_array($source, ['latest', 'published'], true)) { throw new DomainException('내보낼 퀴즈 버전을 선택해 주세요.'); }
        $ids = $this->selection($selection);
        return $this->lock->withExclusiveLock($ids, function () use ($actor, $ids, $source): string {
            $items = [];
            foreach ($ids as $index => $id) {
                $problem = new ProblemId($id);
                if (! $this->access->canManage($actor, $problem) || $this->catalog->findManaged($actor, $problem) === null) {
                    throw new DomainException('내보낼 퀴즈를 찾을 수 없거나 관리 권한이 없습니다.');
                }
                $revision = $source === 'published' ? $this->quizzes->published($problem)
                    : ($this->quizzes->draft($problem) ?? $this->quizzes->published($problem));
                if ($revision === null) { throw new DomainException($id . '번 문제에 내보낼 퀴즈 버전이 없습니다.'); }
                $items[] = new QuizXmlItem($index, $problem, $revision->definition());
            }
            return $this->codec->encode($items);
        });
    }

    /** @param list<QuizXmlItem> $items @return array{0:list<array>,1:array<int,array>} */
    private function rows(int $actor, array $items, bool $overwrite, ?array $expected = null): array
    {
        $counts = [];
        foreach ($items as $item) { $id = $item->problemId()->value(); $counts[$id] = ($counts[$id] ?? 0) + 1; }
        $rows = [];
        $baselines = [];
        foreach ($items as $item) {
            $state = null;
            $message = '';
            try {
                if ($counts[$item->problemId()->value()] > 1) { throw new DomainException('같은 문제 번호의 퀴즈가 XML에 중복되어 있습니다.'); }
                $state = $this->state($actor, $item);
                if ($state['exists'] && ! $overwrite) { throw new DomainException('이미 퀴즈가 있습니다. 초안 덮어쓰기를 허용한 뒤 다시 분석해 주세요.'); }
                if ($expected !== null) {
                    $baseline = $expected[$item->index()] ?? null;
                    if (! is_array($baseline) || ($baseline['blocked'] ?? true)
                        || ! hash_equals((string) ($baseline['quiz'] ?? ''), $state['quiz'])
                        || ! hash_equals((string) ($baseline['problem'] ?? ''), $state['problem'])) {
                        throw new DomainException('미리보기 이후 문제 또는 퀴즈가 변경되었습니다. 다시 분석해 주세요.');
                    }
                }
            } catch (DomainException | InvalidArgumentException $error) { $message = $error->getMessage(); }
            catch (Throwable $error) { $this->errors->report($error); $message = '대상 퀴즈를 확인하지 못했습니다. 시스템 상태를 확인해 주세요.'; }
            $blocked = $message !== '';
            $baselines[$item->index()] = ['quiz' => $state['quiz'] ?? '', 'problem' => $state['problem'] ?? '', 'blocked' => $blocked];
            $rows[] = ['index' => $item->index(), 'problem_id' => $item->problemId()->value(), 'title' => $item->definition()->title(),
                'questions' => count($item->definition()->questions()), 'score' => $item->definition()->maxScore(),
                'existing' => $state['exists'] ?? false, 'blocked' => $blocked, 'message' => $message];
        }
        return [$rows, $baselines];
    }

    private function state(int $actor, QuizXmlItem $item): array
    {
        if (! $this->access->canManage($actor, $item->problemId())) { throw new DomainException('연결 문제를 관리할 권한이 없습니다.'); }
        $problem = $this->catalog->findManaged($actor, $item->problemId());
        if ($problem === null) { throw new DomainException('연결할 문제 번호가 없습니다. 기존 문제 번호를 지정해 주세요.'); }
        $draft = $this->quizzes->draft($item->problemId());
        $published = $this->quizzes->published($item->problemId());
        return ['quiz' => QuizXmlState::capture($draft, $published)->fingerprint(),
            'problem' => hash('sha256', serialize(ProblemDraft::fromProblem($problem))), 'exists' => $draft !== null || $published !== null];
    }

    private function load(int $actor, string $reference, string $type): array
    {
        try { $key = new FormDraftReference($reference); }
        catch (InvalidArgumentException) { throw new DomainException('퀴즈 XML 작업 참조가 올바르지 않습니다.'); }
        $draft = $this->drafts->find($key, $actor);
        if ($draft === null || $draft->draftType() !== $type || $draft->targetType() !== 'quiz_xml'
            || $draft->ownerUserId() !== $actor || $draft->expiresAt() <= time()) {
            throw new DomainException('퀴즈 XML 작업을 찾을 수 없거나 만료되었습니다. 다시 업로드해 주세요.');
        }
        $payload = $draft->payload();
        if (($payload['version'] ?? null) !== 1) { throw new DomainException('퀴즈 XML 작업 버전이 올바르지 않습니다.'); }
        if ($type === 'quiz_xml_import' && (! is_string($payload['xml'] ?? null) || ! is_string($payload['xml_hash'] ?? null)
            || ! hash_equals($payload['xml_hash'], hash('sha256', $payload['xml'])) || $draft->targetKey() !== $payload['xml_hash']
            || ! is_bool($payload['overwrite'] ?? null) || ! is_array($payload['baselines'] ?? null)
            || count($payload['baselines']) > QuizXmlCodec::MAX_ITEMS)) {
            throw new DomainException('퀴즈 XML 작업 내용이 변경되었거나 올바르지 않습니다.');
        }
        if ($type === 'quiz_xml_import') {
            foreach ($payload['baselines'] as $index => $baseline) {
                if (! is_int($index) || $index < 0 || $index >= QuizXmlCodec::MAX_ITEMS || ! is_array($baseline)
                    || ! is_bool($baseline['blocked'] ?? null) || ! is_string($baseline['quiz'] ?? null)
                    || ! is_string($baseline['problem'] ?? null)
                    || (! $baseline['blocked'] && (preg_match('/^[a-f0-9]{64}$/D', $baseline['quiz']) !== 1
                        || preg_match('/^[a-f0-9]{64}$/D', $baseline['problem']) !== 1))) {
                    throw new DomainException('퀴즈 XML의 저장 기준 정보가 올바르지 않습니다. 다시 업로드해 주세요.');
                }
            }
        }
        return $payload;
    }

    private function assertUnlocked(): void
    {
        if ($this->lock->hasActiveChange()) { throw new DomainException('문제 번호 변경 중에는 퀴즈 XML을 가져올 수 없습니다.'); }
    }

    /** @return list<int> */
    private function selection(string $text): array
    {
        if (strlen($text) > 4096) { throw new DomainException('내보낼 문제 번호 목록이 너무 깁니다.'); }
        $ids = [];
        foreach (preg_split('/[\s,]+/', trim($text), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
            if (preg_match('/^([1-9][0-9]{0,9})(?:-([1-9][0-9]{0,9}))?$/D', $part, $matches) !== 1) {
                throw new DomainException('문제 번호는 쉼표·공백 또는 시작-끝 범위로 입력해 주세요.');
            }
            $start = (int) $matches[1]; $end = isset($matches[2]) ? (int) $matches[2] : $start;
            if ($start > 2147483647 || $end > 2147483647 || $end < $start || $end - $start >= QuizXmlCodec::MAX_ITEMS) {
                throw new DomainException('내보낼 문제 번호 범위가 올바르지 않거나 50개를 초과합니다.');
            }
            for ($id = $start; $id <= $end; $id++) { $ids[$id] = $id; }
            if (count($ids) > QuizXmlCodec::MAX_ITEMS) { throw new DomainException('한 번에 내보낼 수 있는 퀴즈는 최대 50개입니다.'); }
        }
        if ($ids === []) { throw new DomainException('내보낼 퀴즈의 문제 번호를 입력해 주세요.'); }
        return array_values($ids);
    }
}
