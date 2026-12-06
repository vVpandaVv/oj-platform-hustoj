<?php
declare(strict_types=1);
namespace CodingPanda\OjPlatform\Kernel\Integration\Learning;

use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\Classes\Application\ClassService;
use CodingPanda\OjPlatform\Modules\PlatformDb\Contract\ApplicationDatabase;
use DomainException;

/** Last explicit publication decision survives draft edits and new deployment versions. */
final class ClassWorkflowPublicationReader
{
    public function __construct(private readonly ApplicationDatabase $database,private readonly ClassService $classes,
        private readonly CurrentAccountProvider $accounts) {}

    public function read(int $actor,array $context):array
    {
        $account=$this->accounts->current(); $class=(int)($context['evaluation']??0); $student=(int)($context['student']??0);
        if (($context['source']??null)!=='core-classes' || $actor!==$student || $account->identity()?->userId()!==$actor
            || !$account->isActive() || $account->mustChangePassword() || !$this->classes->isActiveLearner($class,$student)) {
            throw new DomainException('현재 수업의 본인 공개 결과만 볼 수 있습니다.',403);
        }
        $offset=0;
        do {
            $rows=$this->database->rows('SELECT h.event_json,h.state_json FROM assessment_workflow_history h'
                .' INNER JOIN assessment_workflow_records r ON r.context_key=h.context_key'
                .' WHERE r.source_id=%s AND r.evaluation_id=%s AND r.student_id=%d ORDER BY h.id DESC LIMIT 100 OFFSET %d',
                ['core-classes',(string)$class,$student,$offset]);
            foreach ($rows as $row) {
                $event=json_decode($row['event_json'],true,32,JSON_THROW_ON_ERROR);
                if (($event['action']??null)!=='publication.save') { continue; }
                $state=json_decode($row['state_json'],true,64,JSON_THROW_ON_ERROR);
                if (($state['context']['source']??null)!=='core-classes' || ($state['context']['evaluation']??null)!==(string)$class
                    || ($state['context']['student']??null)!==$student) { throw new DomainException('평가 공개 이력의 문맥을 확인할 수 없습니다.'); }
                return ['publicationManaged'=>true,'publication'=>$state['publication']??null];
            }
            $offset+=count($rows);
        } while (count($rows)===100);
        return ['publicationManaged'=>false,'publication'=>null];
    }
}
