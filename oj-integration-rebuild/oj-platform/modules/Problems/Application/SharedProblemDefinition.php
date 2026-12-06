<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Problems\Application;

use CodingPanda\OjPlatform\Modules\Problems\Domain\CodeEntryMode;
use CodingPanda\OjPlatform\Modules\Problems\Domain\DifficultyScore;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemDraft;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemVisibility;
use CodingPanda\OjPlatform\Modules\Problems\Domain\ProblemXmlItem;
use CodingPanda\OjPlatform\Shared\Judge\JudgeLanguageCatalog;
use DomainException;

final class SharedProblemDefinition
{
    public static function export(ProblemXmlItem $item): array
    {
        $p = $item->draft();
        $catalog = new JudgeLanguageCatalog();
        $enabled = $catalog->enabledIds($p->languageMask());
        $languages = array_map($catalog->label(...), $enabled);
        return ['title'=>$p->title(), 'description'=>$p->description(), 'input'=>$p->input(), 'output'=>$p->output(),
            'sampleInput'=>$p->sampleInput(), 'sampleOutput'=>$p->sampleOutput(), 'hint'=>$p->hint(), 'source'=>$p->source(),
            'time'=>$p->timeLimitSeconds(), 'memory'=>$p->memoryLimitMegabytes(), 'special'=>$p->specialJudge(),
            'forbidden'=>$p->forbiddenCode(), 'prefix'=>$p->prefixCode(), 'starter'=>$p->starterCode(), 'suffix'=>$p->suffixCode(),
            'languages'=>$languages, 'credits'=>$p->credits(), 'difficulty'=>$item->difficulty()?->value(), 'topics'=>$item->topicKeys(),
            'mode'=>$item->codeEntryMode()->value, 'completion'=>$item->completionSchema(), 'ordering'=>$item->orderingSchema()];
    }

    public static function restore(array $p): ProblemXmlItem
    {
        $catalog = new JudgeLanguageCatalog();
        if (!is_array($p['languages'] ?? null) || !array_is_list($p['languages']) || !$p['languages']) {
            throw new DomainException('평가에 필요한 프로그래밍 언어를 확인해 주세요.');
        }
        $catalogIds = array_flip($catalog->all());
        $languageIds = [];
        foreach ($p['languages'] as $label) {
            if (!is_string($label) || !isset($catalogIds[$label]) || isset($languageIds[$label])) {
                throw new DomainException('이 사이트에서 평가의 프로그래밍 언어를 복원할 수 없습니다.');
            }
            $languageIds[$label] = $catalogIds[$label];
        }
        $draft = new ProblemDraft($p['title'], $p['description'], $p['input'], $p['output'], $p['sampleInput'], $p['sampleOutput'],
            $p['hint'], $p['source'], $p['time'], $p['memory'], $p['special'], ProblemVisibility::Archived, $p['forbidden'],
            $p['prefix'], $p['starter'], $p['suffix'], $catalog->disabledMaskForEnabled($languageIds), $p['credits']);
        return new ProblemXmlItem(0, null, $draft, true, $p['difficulty'] === null ? null : new DifficultyScore($p['difficulty']),
            $p['topics'], CodeEntryMode::from($p['mode']), $p['completion'], [], $p['ordering']);
    }
}
