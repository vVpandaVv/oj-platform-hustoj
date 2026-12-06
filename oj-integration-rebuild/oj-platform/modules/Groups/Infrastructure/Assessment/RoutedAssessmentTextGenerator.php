<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Infrastructure\Assessment;

use CodingPanda\OjPlatform\Modules\Groups\Contract\AssessmentTextGenerator;
use CodingPanda\OjPlatform\Shared\Ai\AssessmentAiExecutor;
use DomainException;

final class RoutedAssessmentTextGenerator implements AssessmentTextGenerator
{
    public function __construct(private readonly AssessmentAiExecutor $executor) {}

    public function generate(string $kind,array $authorizedEvidence): array
    {
        if (!in_array($kind,['feedback','note','report'],true)) { throw new DomainException('생성할 평가 문서 종류가 올바르지 않습니다.'); }
        $result=$this->executor->generate('assessment_'.$kind,$authorizedEvidence);
        $fields=$result['output'];
        return ['fields'=>$fields,'body'=>$fields['body']??$fields['feedback']??'', 'engine'=>$result['engine'],'model'=>$result['model'],
            'sourceHash'=>$result['sourceHash'],'profileFingerprint'=>$result['profileFingerprint']];
    }
}
