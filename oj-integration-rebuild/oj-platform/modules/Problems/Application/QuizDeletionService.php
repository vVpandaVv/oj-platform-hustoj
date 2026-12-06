<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Kernel\Error\ErrorReporter;
use CodingPanda\OjPlatform\Modules\Problems\Contract\ProblemNumberChangeLock;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizDeletionRepository;
use CodingPanda\OjPlatform\Modules\Problems\Contract\QuizRepository;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemId;
use CodingPanda\OjPlatform\Modules\Problems\Domain\QuizXmlState;
use DomainException;
use Throwable;

final class QuizDeletionService
{
    public function __construct(
        private readonly QuizRepository $quizzes,
        private readonly ProblemCatalogService $catalog,
        private readonly QuizAccessPolicy $access,
        private readonly ProblemNumberChangeLock $lock,
        private readonly ErrorReporter $errors,
        private readonly \CodingPanda\OjPlatform\Modules\Problems\Contract\QuizDeletionAudit $audit
    ) {}

    /** @param array<int|string, mixed> $selected @return list<array{problem_id:int,title:string,state:string,status:string,message:string}> */
    public function process(int $actor, array $selected, string $mode, bool $apply): array
    {
        if (! $this->access->canManageXml($actor) || $actor < 1) {
            throw new DomainException('퀴즈를 삭제할 권한이 없습니다.');
        }
        if (! in_array($mode, ['draft', 'unused'], true) || $selected === [] || count($selected) > 50) {
            throw new DomainException('현재 페이지에서 삭제할 퀴즈를 1~50개 선택해 주세요.');
        }
        foreach ($selected as $id => $state) {
            if (preg_match('/^[1-9][0-9]{0,9}$/D', (string) $id) !== 1 || (int) $id > 2147483647
                || ! is_string($state) || preg_match('/^[a-f0-9]{64}$/D', $state) !== 1) {
                throw new DomainException('퀴즈 삭제 선택값이 올바르지 않습니다.');
            }
        }
        $results = [];
        foreach ($selected as $id => $fingerprint) {
            $row = ['problem_id' => (int) $id, 'title' => '', 'state' => $fingerprint, 'status' => 'blocked', 'message' => ''];
            try {
                $problemId = new ProblemId((int) $id);
                if (! $this->access->canManage($actor, $problemId) || $this->catalog->findManaged($actor, $problemId) === null) {
                    throw new DomainException('이 문제의 퀴즈를 관리할 권한이 없습니다.');
                }
                $draft = $this->quizzes->draft($problemId);
                $published = $this->quizzes->published($problemId);
                if (! (new QuizXmlState($fingerprint))->equals(QuizXmlState::capture($draft, $published))) {
                    throw new DomainException('선택 이후 퀴즈가 변경되었습니다. 목록에서 다시 선택해 주세요.');
                }
                if ($draft === null && ($mode === 'draft' || $published === null)) {
                    throw new DomainException('삭제할 퀴즈 초안 또는 게시 버전이 없습니다.');
                }
                $row['title'] = ($draft ?? $published)->definition()->title();
                if ($apply) {
                    if (! $this->quizzes instanceof QuizDeletionRepository) { throw new DomainException('안전한 퀴즈 삭제를 지원하지 않습니다.'); }
                    $this->lock->withExclusiveLock([(int) $id], fn () => $this->quizzes->deleteUnused($problemId, new QuizXmlState($fingerprint), $mode === 'draft'));
                    $row['status'] = 'deleted';
                    try { $this->audit->record($actor, (int) $id, $mode === 'draft'); }
                    catch (Throwable $auditError) { $this->errors->report($auditError); }
                    $row['message'] = $mode === 'draft' ? '초안을 삭제했습니다. 게시 버전과 응시 기록은 유지했습니다.' : '응시 기록이 없는 퀴즈를 삭제했습니다.';
                } else {
                    $row['status'] = 'ready';
                    $row['message'] = $mode === 'draft' ? '초안만 삭제합니다. 게시 버전과 응시 기록은 유지합니다.' : '전체 버전을 삭제합니다. 응시 기록이 있으면 삭제하지 않습니다.';
                }
            } catch (DomainException $error) {
                $row['message'] = $error->getMessage();
            } catch (Throwable $error) {
                $this->errors->report($error);
                $row['message'] = '퀴즈를 삭제하지 못했습니다. 시스템 상태를 확인해 주세요.';
            }
            $results[] = $row;
        }
        return $results;
    }
}
