<?php
declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation;

use CodingPanda\OjPlatform\Modules\Classes\Application\WorkspaceMaterials;
use CodingPanda\OjPlatform\Modules\Classes\Domain\ClassBlocks;
use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;

final class ClassBlockEditor
{
    public static function render(?LearningClass $class, ?WorkspaceMaterials $materials, array $titles, array $groups, ?callable $assetUrl): string
    {
        $assetUrl ??= static fn (string $name): string => '/resources/features/class-blocks/'.$name;
        $blocks = ClassBlocks::fromSections($class?->workspaceSections() ?? []);
        $labels = [];
        foreach ($blocks as $block) {
            foreach ($block['items'] as $item) {
                if (!isset($item['provider'])) { continue; }
                $row = $materials?->resolve($item['provider'],$item['ref']);
                $labels[$item['provider']][$item['ref']] = $row === null ? null : self::choice($row,$groups);
            }
        }
        $seed = htmlspecialchars(json_encode(['blocks'=>$blocks,'labels'=>$labels,'titles'=>$titles,
            'providers'=>$materials?->providers ?? []], JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
        return '<link rel="stylesheet" href="'.htmlspecialchars($assetUrl('editor.css'),ENT_QUOTES,'UTF-8').'">'
            .'<section class="ojp-form-section" data-class-blocks data-seed="'.$seed.'">'
            .'<h2>문제·활동 구성</h2><div class="ojp-command-group" data-block-tools hidden>'
            .'<button type="button" class="ojp-button" data-block-rules>수업 문제 관리</button>'
            .'<button type="button" class="ojp-button" data-block-bundle>문제 묶음 만들기</button>'
            .'<button type="button" class="ojp-button ojp-button--primary" data-block-add>활동 추가</button>'
            .'<button type="button" class="ojp-button" data-block-unit>차시 구분 추가</button></div>'
            .'<ol data-block-list></ol><p data-block-notice role="status"></p>'
            .'<input type="hidden" name="workspace_revision" value="'.($class?->workspaceRevision() ?? 0).'">'
            .'<input type="hidden" name="class_blocks" disabled>'
            .'<dialog aria-labelledby="ojp-block-title"><header><h3 id="ojp-block-title"></h3>'
            .'<button type="button" class="ojp-button" data-block-close aria-label="닫기">닫기</button></header>'
            .'<div data-block-body></div><p data-block-error role="status"></p></dialog>'
            .'<noscript>활동 블록 편집에는 JavaScript가 필요합니다. 기존 구성은 유지됩니다.</noscript>'
            .'</section><script defer src="'.htmlspecialchars($assetUrl('editor.js'),ENT_QUOTES,'UTF-8').'"></script>';
    }

    public static function choice(array $row, array $groups): array
    {
        return array_intersect_key($row,array_flip(['ref','title','kind','context','group_id','due_at','browse_ref']))
            + ['group'=>$row['group_id'] ? ($groups[$row['group_id']] ?? '그룹 '.$row['group_id']) : '공통 자료'];
    }
}
