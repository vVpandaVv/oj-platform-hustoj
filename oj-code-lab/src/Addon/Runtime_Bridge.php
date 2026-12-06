<?php
/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
declare(strict_types=1);

namespace OjCodeLab\Addon;

use CodingPanda\OjPlatform\AddonApi\V1\AddonAssignmentRosterGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonContextGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonRuntimeContextV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonEditorRuntimeContextV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolGatewayV1;
use CodingPanda\OjPlatform\AddonApi\V1\AddonSchoolRuntimeContextV1;

/**
 * Holds the AddonRuntimeContextV1 handed to this addon's onReady() callback
 * for the lifetime of the current request, mirroring focus-tracker's
 * Addon\Runtime_Bridge. Used by Context_Resolver to resolve class/group
 * rosters and authorize a teacher against a specific context before
 * returning any student's notebook.
 */
final class Runtime_Bridge {
    private static ?AddonRuntimeContextV1 $runtime = null;

    public static function connect(AddonRuntimeContextV1 $runtime): void {
        self::$runtime = 'accepted' === $runtime->snapshot()->status() ? $runtime : null;
    }

    public static function contexts(): ?AddonContextGatewayV1 {
        return self::$runtime?->contexts();
    }

    public static function review_gateway(): ?object { return self::$runtime?->aiTasks(); }

    /** Optional API 1.17 participation gateway; a missing gateway never means a managed policy is off. */
    public static function participation(): ?object {
        if (!self::$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonParticipationRuntimeContextV1) { return null; }
        return self::$runtime->participation();
    }

    /** Public optional command extension; official native scores remain addon-owned. */
    public static function workflow_commands(): ?object {
        if (!self::$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1) { return null; }
        $gateway=self::$runtime->assessmentWorkflow();
        return $gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1 ? $gateway : null;
    }

    public static function publication_available(): bool {
        try {return self::$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1 && self::$runtime->assessmentWorkflow() instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowGatewayV1;}catch(\Throwable){return false;}
    }

    /** One authorized detail lookup. Lists use the platform's bounded batch contract. */
    public static function publication(string $assignment, int $student): ?array {
        if (!self::$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1) { throw new \DomainException('공개 결과 연결을 지원하는 플랫폼이 필요합니다.',503); }
        try {
            $context=['source'=>'oj-code-lab','evaluation'=>$assignment,'assignment'=>$assignment,'student'=>$student];
            $gateway=self::$runtime->assessmentWorkflow();$result=$gateway->publishedResult(get_current_user_id(),$context);if(!is_bool($result['publicationManaged']??null))throw new \DomainException('공개 결과 관리 상태를 확인하지 못했습니다.',503);
            return $result+['context'=>$context]+($gateway instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowCommandGatewayV1?['clientAssets'=>$gateway->assets()]:[]);
        } catch (\Throwable) {
            throw new \DomainException('공개 결과 연결을 확인하지 못했습니다. 이전 점수로 대체하지 않았습니다.',503);
        }
    }

    /** One bounded gateway request per page, never one request per project. */
    public static function publications(array $assignments, int $student): array {
        if(!$assignments)return [];if (!self::$runtime instanceof \CodingPanda\OjPlatform\AddonApi\V1\AddonAssessmentWorkflowRuntimeContextV1) { throw new \DomainException('공개 결과 일괄 조회를 지원하는 플랫폼이 필요합니다.',503); }
        $results=[];
        foreach (array_chunk(array_values(array_unique($assignments)),100) as $page) {
            $contexts=array_map(static fn($id)=>['source'=>'oj-code-lab','evaluation'=>$id,'assignment'=>$id,'student'=>$student],$page);
            try { $rows=self::$runtime->assessmentWorkflow()->publishedResults(get_current_user_id(),$contexts); }
            catch (\Throwable) { throw new \DomainException('공개 결과를 확인하지 못했습니다. 이전 점수로 대체하지 않았습니다.',503); }
            if(count($rows)!==count($contexts))throw new \DomainException('공개 결과 범위가 다릅니다.',503);foreach ($rows as $i=>$row) { if(($row['context']??null)!==$contexts[$i]||!is_bool($row['publicationManaged']??null))throw new \DomainException('공개 결과 범위를 확인하세요.',503);$results[$row['context']['assignment']]=$row; }
        }
        return $results;
    }

    /** Current account's submission editor settings, through the optional public API. */
    public static function editor_config(): array {
        if (!(self::$runtime instanceof AddonEditorRuntimeContextV1)) {
            return array('available' => false);
        }
        $editor = self::$runtime->editor()->current();
        return array(
            'available' => $editor->isAvailable(),
            'theme' => $editor->theme(),
            'fontSize' => $editor->fontSize(),
            'coreUrl' => $editor->coreUrl(),
            'baseUrl' => $editor->baseUrl(),
        );
    }

    /** Addon API 1.1+: the learner's own classes and groups. Null on older platforms. */
    public static function learning_contexts(): ?object {
        $contexts = self::contexts();
        $interface = 'CodingPanda\\OjPlatform\\AddonApi\\V1\\AddonLearningContextGatewayV1';

        return interface_exists($interface) && $contexts instanceof $interface ? $contexts : null;
    }

    /** Addon API 1.14 (D-013) school gateway. Null on older platforms: the old rules stay. */
    public static function schools(): ?AddonSchoolGatewayV1 {
        return self::$runtime instanceof AddonSchoolRuntimeContextV1 ? self::$runtime->schools() : null;
    }

    public static function roster_gateway(): ?AddonAssignmentRosterGatewayV1 {
        $contexts = self::contexts();

        return $contexts instanceof AddonAssignmentRosterGatewayV1 ? $contexts : null;
    }
}
