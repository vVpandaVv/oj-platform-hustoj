<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemNumberChangeLock;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizPublicationAudit;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizPublicationRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;
use DomainException;
use Throwable;

final class QuizPublicationService
{
    public function __construct(
        private readonly QuizRepository $quizzes,
        private readonly ProblemCatalogService $catalog,
        private readonly QuizAccessPolicy $access,
        private readonly ProblemNumberChangeLock $lock,
        private readonly ErrorReporter $errors,
        private readonly QuizPublicationAudit $audit
    ) {}

    /** @param array<int|string,mixed> $selected @return list<array{problem_id:int,title:string,state:string,questions:int,status:string,message:string}> */
    public function process(int $actor, array $selected, bool $apply): array
    {
        if ($actor < 1 || ! $this->access->canManageXml($actor)) {
            throw new DomainException('퀴즈를 게시할 권한이 없습니다.');
        }
        if ($selected === [] || count($selected) > 50) {
            throw new DomainException('현재 페이지에서 게시할 퀴즈를 1~50개 선택해 주세요.');
        }
        foreach ($selected as $id => $state) {
            if (preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id) !== 1 || (int) $id > 2147483647
                || ! is_string($state) || preg_match('/^[a-f0-9]{64}$/D', $state) !== 1) {
                throw new DomainException('퀴즈 게시 선택값이 올바르지 않습니다.');
            }
        }
        $results = [];
        foreach ($selected as $id => $fingerprint) {
            $row = ['problem_id' => (int) $id, 'title' => '', 'state' => $fingerprint,
                'questions' => 0, 'status' => 'blocked', 'message' => ''];
            try {
                $problemId = new ProblemId((int) $id);
                if (! $this->access->canManage($actor, $problemId) || $this->catalog->findManaged($actor, $problemId) === null) {
                    throw new DomainException('이 문제의 퀴즈를 관리할 권한이 없습니다.');
                }
                $draft = $this->quizzes->draft($problemId);
                $published = $this->quizzes->published($problemId);
                $expected = new QuizXmlState($fingerprint);
                if (! $expected->equals(QuizXmlState::capture($draft, $published))) {
                    throw new DomainException('선택 이후 퀴즈가 변경되었습니다. 목록에서 다시 선택해 주세요.');
                }
                if ($draft === null) { throw new DomainException('게시할 초안이 없습니다.'); }
                $row['title'] = $draft->definition()->title();
                $row['questions'] = $draft->definition()->questionCount();
                if (! $draft->definition()->isEnabled()) {
                    throw new DomainException('학습자 제공이 꺼진 초안입니다. 편집 화면에서 설정을 확인해 주세요.');
                }
                if ($published !== null && $draft->definition()->hasSameContent($published->definition())) {
                    $row['status'] = 'unchanged';
                    $row['message'] = '같은 내용이 이미 게시되어 새 버전을 만들지 않습니다.';
                } elseif ($apply) {
                    if (! $this->quizzes instanceof QuizPublicationRepository) {
                        throw new DomainException('안전한 퀴즈 일괄 게시를 지원하지 않습니다.');
                    }
                    $revision = $this->lock->withExclusiveLock([(int) $id],
                        fn () => $this->quizzes->publishStoredDraft($problemId, $expected, $actor));
                    $row['status'] = 'published';
                    $row['message'] = 'v' . $revision->revisionNumber() . '을 게시했습니다. 기존 응시 기록은 유지했습니다.';
                    try { $this->audit->record($actor, $revision); }
                    catch (Throwable $error) { $this->errors->report($error); }
                } else {
                    $row['status'] = 'ready';
                    $row['message'] = '저장된 초안을 새 버전으로 게시합니다. 기존 응시에는 재적용하지 않습니다.';
                }
            } catch (DomainException $error) {
                $row['message'] = $error->getMessage();
            } catch (Throwable $error) {
                $this->errors->report($error);
                $row['message'] = '퀴즈를 게시하지 못했습니다. 시스템 상태를 확인해 주세요.';
            }
            $results[] = $row;
        }
        return $results;
    }
}
