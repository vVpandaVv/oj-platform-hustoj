<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Infrastructure\WordPress;

use CodingPanda\OjPlatform\Modules\Permission\Contract\Authorization;
use CodingPanda\OjPlatform\Modules\Problems\Application\{ProblemAccessPolicy,ProblemBookService,ProblemXmlMaterializer,QuizAccessPolicy,SharedProblemAssets,SharedProblemDefinition,SharedQuizDefinition};
use CodingPanda\OjPlatform\Modules\Problems\Contract\{ProblemAssignmentRepository,ProblemBookRepository,ProblemFileManager,ProblemGateway,ProblemMetadataRepository,ProblemNumberChangeLock,ProblemTopicLinkRepository,QuizRepository};
use CodingPanda\OjPlatform\Modules\Problems\Domain\{CodeEntryMode,ProblemBookVisibility,ProblemId,ProblemMetadata,VisualGradingMode};
use CodingPanda\OjPlatform\Modules\Problems\Infrastructure\Filesystem\ProblemDataWorkspace;
use Closure;
use DomainException;

final class ProblemAssessmentShare
{
    public function __construct(
        private readonly Authorization $permissions,
        private readonly ProblemAccessPolicy $access,
        private readonly QuizAccessPolicy $quizAccess,
        private readonly ProblemXmlMaterializer $materializer,
        private readonly ProblemFileManager $files,
        private readonly ProblemDataWorkspace $workspace,
        private readonly ProblemNumberChangeLock $lock,
        private readonly ProblemGateway $problems,
        private readonly Closure $discardNewProblem,
        private readonly ProblemMetadataRepository $metadata,
        private readonly ProblemAssignmentRepository $owners,
        private readonly ProblemTopicLinkRepository $topics,
        private readonly QuizRepository $quizzes,
        private readonly ProblemBookRepository $books,
        private readonly ProblemBookService $bookService,
        private readonly ProblemPlatformDatabase $database
    ) {}

    public function providers(array $providers): array
    {
        foreach (['oj-problem','oj-quiz','oj-problem-book'] as $kind) {
            $providers[$kind] = [
                'can_import' => fn(int $actor): bool => $this->allowed($actor, $kind),
                'export' => fn(int $actor, string $ref): array => $this->export($actor, $kind, $ref),
                'import' => fn(int $actor, array $definition, array $files): array =>
                    $this->database->withinAssessmentImport(fn() => $this->restore($actor, $kind, $definition, $files)),
            ];
        }
        return $providers;
    }

    private function allowed(int $actor, string $kind): bool
    {
        return $actor > 0 && $this->access->canCreate($actor) && match ($kind) {
            'oj-quiz' => $this->permissions->can($actor, 'oj_manage_quizzes'),
            'oj-problem-book' => $this->permissions->can($actor, 'oj_manage_problem_books'),
            default => true,
        };
    }

    public function export(int $actor, string $kind, string $ref): array
    {
        $revisionId = null;
        if ($kind === 'oj-quiz' && preg_match('/\Apublished:([1-9][0-9]{0,9}):([1-9][0-9]{0,9})\z/D',$ref,$match)) {
            $ref = $match[1];
            $revisionId = (int)$match[2];
        }
        if ($actor < 1 || !preg_match('/\A[1-9][0-9]{0,9}\z/D', $ref)) { throw new DomainException('평가 번호를 확인해 주세요.'); }
        $files = [];
        $book = null;
        if ($kind === 'oj-problem-book') {
            $book = $this->books->find((int)$ref);
            if (!$book || !$this->permissions->can($actor, 'oj_manage_problem_books')
                || (method_exists($this->bookService,'canEditBook') && !$this->bookService->canEditBook($actor,$book))) {
                throw new DomainException('문제집을 공유할 권한이 없습니다.');
            }
            $ids = $book->problemIds();
        } else {
            $ids = [new ProblemId((int)$ref)];
        }
        $numbers = array_map(static fn(ProblemId $id): int => $id->value(), $ids);
        $collect = function () use ($actor, $kind, $ids, $book, $revisionId, &$files): array {
            $items = [];
            $byteCount = 0;
            foreach ($ids as $i => $id) {
                if (!$this->access->canEdit($actor, $id) || !$this->access->canManageTestData($actor,$id)) {
                    throw new DomainException('연결된 문제와 비공개 채점 자료를 공유할 권한이 없습니다.');
                }
                $item = $this->materializer->exportItem($id, false);
                $problem = SharedProblemDefinition::export($item);
                $problem['visual'] = ($this->metadata->find($id)?->visualGradingMode() ?? VisualGradingMode::None)->value;
                if ($revisionId !== null) {
                    $quiz = $this->quizzes->revision($revisionId);
                    if (!$quiz || !$quiz->problemId()->equals($id) || $quiz->status() !== 'published') {
                        throw new DomainException('선택한 퀴즈 게시본을 찾을 수 없습니다.');
                    }
                } else {
                    $quiz = $kind === 'oj-quiz' ? ($this->quizzes->draft($id) ?? $this->quizzes->published($id))
                        : ($this->quizzes->published($id) ?? $this->quizzes->draft($id));
                }
                if ($kind === 'oj-quiz' && !$quiz) { throw new DomainException('공유할 퀴즈가 없습니다.'); }
                if ($quiz && !$this->quizAccess->canManage($actor,$id)) { throw new DomainException('연결된 퀴즈의 정답을 공유할 권한이 없습니다.'); }
                $problem['quiz'] = $quiz ? SharedQuizDefinition::export($quiz->definition()) : null;
                $cases = [];
                foreach ($this->files->files($id) as $file) {
                    $name = $file->name();
                    if (!SharedProblemAssets::allowedName($name, $item->draft()->specialJudge())) {
                        if (in_array(strtolower(pathinfo($name,PATHINFO_EXTENSION)),['in','out','ans'],true)) {
                            throw new DomainException('가져올 수 없는 이름의 필수 채점 파일이 있습니다.');
                        }
                        continue;
                    }
                    $byteCount += $file->size();
                    if ($file->size() > 16777216 || $byteCount > 33554432 || count($files) >= 2046) {
                        throw new DomainException('공유 파일 크기 또는 파일 수의 허용 범위를 초과합니다.');
                    }
                    $bytes = $this->files->readBinary($id, $name);
                    if (!hash_equals($file->sha256(),hash('sha256',$bytes))) { throw new DomainException('채점 파일이 변경되었습니다. 다시 시도해 주세요.'); }
                    $cases[$name] = $bytes;
                    $files['problems/'.$i.'/cases/'.$name] = $bytes;
                }
                SharedProblemAssets::validateCases($cases, $item->draft()->specialJudge(), $item->codeEntryMode() === CodeEntryMode::CodeOrdering || $quiz !== null);
                $problem['caseNames'] = array_keys($cases);
                $items[] = $this->images($problem, $files, false);
                $byteCount = array_sum(array_map('strlen',$files));
                if ($byteCount > 33554432) { throw new DomainException('공유 파일 크기의 허용 범위를 초과합니다.'); }
            }
            $title = $book?->name() ?? ($kind === 'oj-quiz' ? $items[0]['quiz']['title'] : $items[0]['title']);
            return ['title'=>$title,'definition'=>['title'=>$title,'schema'=>1,'problems'=>$items,
                'sort'=>$book?->sortOrder() ?? 0, 'description'=>$book?->description() ?? ''], 'files'=>$files];
        };
        return $numbers === [] ? $collect() : $this->lock->withExclusiveLock($numbers,$collect);
    }

    private function images(array $item, array &$files, bool $import): array
    {
        $parts = array_intersect_key($item, array_flip(['description','input','output','hint','quiz']));
        return AssessmentProblemImages::transfer($parts,$files,$import) + $item;
    }

    private function restore(int $actor, string $kind, array $definition, array $files): array
    {
        if (!$this->allowed($actor,$kind)) { throw new DomainException('평가를 가져올 권한이 없습니다.'); }
        $items = $definition['problems'] ?? null;
        if (($definition['schema'] ?? null) !== 1 || !is_string($definition['title'] ?? null) || trim($definition['title']) === ''
            || !is_array($items) || !array_is_list($items) || count($items) > 500 || ($kind !== 'oj-problem-book' && count($items) !== 1)) {
            throw new DomainException('평가의 문제 목록이 올바르지 않습니다.');
        }
        if ($this->lock->hasActiveChange()) { throw new DomainException('문제 번호 변경이 끝난 뒤 다시 시도해 주세요.'); }
        $problemIds = [];
        foreach ($items as $i => $p) {
            $p = $this->images($p, $files, true);
            $item = SharedProblemDefinition::restore($p);
            $quiz = $p['quiz'] === null ? null : SharedQuizDefinition::restore($p['quiz']);
            if (($kind === 'oj-quiz' && !$quiz) || ($quiz && !$this->permissions->can($actor,'oj_manage_quizzes'))) {
                throw new DomainException('연결된 퀴즈를 가져올 수 없습니다.');
            }
            $this->materializer->validateImport($item, '', true);
            $visual = VisualGradingMode::from($p['visual']);
            if ($visual->isEnabled() && (!$item->draft()->specialJudge() || $item->codeEntryMode() !== CodeEntryMode::FullCode
                || $p['languages'] !== ['Python 3'])) { throw new DomainException('이미지 채점에 필요한 조건을 확인해 주세요.'); }
            $cases = [];
            if (!is_array($p['caseNames'] ?? null) || !array_is_list($p['caseNames'])) { throw new DomainException('채점 파일 목록이 필요합니다.'); }
            foreach ($p['caseNames'] as $name) {
                if (!is_string($name) || isset($cases[$name]) || !isset($files['problems/'.$i.'/cases/'.$name])) {
                    throw new DomainException('필수 채점 파일이 빠지거나 중복되었습니다.');
                }
                $cases[$name] = $files['problems/'.$i.'/cases/'.$name];
            }
            SharedProblemAssets::validateCases($cases, $item->draft()->specialJudge(), $item->codeEntryMode() === CodeEntryMode::CodeOrdering || $quiz !== null);
            $id = $this->problems->createNext($item->draft());
            $journalled = \CodingPanda\OjPlatform\Shared\Assessment\ImportWrites::active();
            if (!$journalled) { do_action('oj_assessment_share_on_rollback', fn() => ($this->discardNewProblem)($id)); }
            if ($this->files->files($id) !== []) { throw new DomainException('새 문제 번호의 채점 폴더가 이미 사용 중입니다.'); }
            $this->owners->assignOwner($id,$actor,$actor);
            if ($this->problems instanceof \CodingPanda\OjPlatform\Modules\Problems\Application\ScopedProblemGateway) {
                $this->problems->applyScope($id, $this->access->homeStoredSchoolId($actor), 'private', $actor, false);
            }
            $meta = $this->materializer->metadataFor($id, $actor, $item, '', true);
            $this->metadata->save(new ProblemMetadata($id,$meta->difficulty(),$meta->topicKeys(),$meta->codeEntryMode(),
                $meta->completionSchema(),$meta->completionHash(),'xml_import','',$actor,$meta->dictionaryVersion(),
                $meta->difficultySource(),$visual,$meta->orderingSchema(),$meta->orderingHash()));
            $this->topics->replace($id,$meta->topicKeys(),(string)$meta->dictionaryVersion());
            foreach ($cases as $name => $bytes) {
                $this->workspace->write($id,$name,$bytes,null,$name === 'image-spj-settings.txt' ? 0644 : 0640);
                $hash = hash('sha256',$bytes);
                if (!$journalled) { do_action('oj_assessment_share_on_rollback', fn() => $this->workspace->deleteMany($id,[$name=>$hash])); }
            }
            if ($quiz) { $this->quizzes->saveDraft($id, $quiz, $actor); }
            $problemIds[] = $id->value();
        }
        if ($kind === 'oj-problem-book') {
            $book = $this->bookService->save($actor,null,null,$definition['title'],'shared-'.bin2hex(random_bytes(8)),
                $definition['description'],ProblemBookVisibility::Private,$definition['sort'],$problemIds);
            return ['ref'=>(string)$book->id(),'url'=>'/oj-console/problem-books?book_id='.$book->id()];
        }
        $id = $problemIds[0];
        return ['ref'=>(string)$id,'url'=>'/oj-console/'.($kind === 'oj-quiz' ? 'quizzes/' : 'problems/').$id.'/edit'];
    }
}
