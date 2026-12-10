<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Groups\Presentation;

/** Configure only the group's gradebook projection; original assessments stay intact. */
final class GradebookLayoutView
{
    public static function render(array $layout, int $group, string $action, string $nonce): string
    {
        $id = 'ojp-gradebook-layout-'.$group;
        $mode = $layout['mode'];
        $available = $layout['available'];
        $selected = array_fill_keys($layout['columns'], true);
        $items = $titles = $providerCounts = $providers = [];
        foreach ($layout['providers'] ?? [] as $provider) {
            $providers[$provider['id']] = $provider;
        }
        foreach ($available as $item) {
            $items[$item['key']] = $item;
            $titleKey = $item['provider'].'|'.$item['title'];
            $titles[$titleKey] = ($titles[$titleKey] ?? 0) + 1;
            $providerId = self::providerId($item);
            $providerCounts[$providerId] = ($providerCounts[$providerId] ?? 0) + 1;
            if (!isset($providers[$providerId])) {
                $providers[$providerId] = ['id'=>$providerId, 'label'=>$item['provider'], 'status'=>'ready'];
            }
        }
        $ordered = [];
        foreach ($layout['columns'] as $key) {
            if (isset($items[$key])) { $ordered[$key] = $items[$key]; }
        }
        foreach ($items as $key => $item) { $ordered[$key] = $item; }
        $rows = '';
        foreach ($ordered as $key => $item) {
            $defaultIncluded = $item['defaultIncluded'] ?? true;
            $checked = $mode === 'all' ? $defaultIncluded : isset($selected[$key]);
            $note = is_string($item['note'] ?? null) ? trim($item['note']) : '';
            $rows .= '<li class="ojp-gradebook-layout__item" data-layout-item data-key="'.self::e($key).'" data-provider="'.self::e(self::providerId($item)).'" data-default-included="'.($defaultIncluded ? '1' : '0').'">'
                .'<label class="ojp-gradebook-layout__choice"><input type="checkbox" name="columns[]" value="'.self::e($key).'"'
                .($checked ? ' checked' : '').'><span><strong>'.self::e($item['title']).'</strong><small>'
                .self::e($item['provider'].' · '.$item['deadline'].($titles[$item['provider'].'|'.$item['title']] > 1 ? ' · 구분 '.substr($key, 0, 8) : '')).'</small>'
                .(!$defaultIncluded ? '<small>직접 선택해서 추가</small>' : '')
                .($note !== '' ? '<small>'.self::e($note).'</small>' : '').'</span></label>'
                .'<div class="ojp-gradebook-layout__move"><button class="ojp-button" type="button" data-layout-move="up" aria-label="'.self::e($item['title'].' 위로').'">↑</button>'
                .'<button class="ojp-button" type="button" data-layout-move="down" aria-label="'.self::e($item['title'].' 아래로').'">↓</button></div></li>';
        }
        $complete = $layout['complete'];
        $missing = (int) ($layout['unavailableCount'] ?? 0);
        $providerOptions = '<option value="">모든 평가 도구</option>';
        foreach ($providers as $providerId => $provider) {
            $status = $provider['status'] ?? 'ready';
            $count = max(0, (int) ($provider['count'] ?? $providerCounts[$providerId] ?? 0));
            $providerOptions .= '<option value="'.self::e((string) $providerId).'" data-status="'.self::e($status).'" data-count="'.$count.'">'
                .self::e($provider['label'].' · '.($status === 'unavailable' ? '조회 불가' : $count.'개')).'</option>';
        }
        return '<div class="ojp-gradebook-layout" data-ojp-gradebook-layout>'
            .'<button class="ojp-button" type="button" hidden data-layout-open>성적표 구성</button>'
            .'<noscript><span class="ojp-form-note">성적표 구성에는 자바스크립트가 필요합니다.</span></noscript>'
            .'<dialog class="ojp-dialog ojp-gradebook-layout__dialog" id="'.$id.'" aria-labelledby="'.$id.'-title" aria-describedby="'.$id.'-description" data-layout-dialog>'
            .'<form method="post" action="'.self::e($action).'" data-layout-form data-group="'.$group.'" data-revision="'.(int) $layout['revision'].'" data-complete="'.($complete ? '1' : '0').'">'
            .$nonce.'<input type="hidden" name="operation" value="gradebook.save"><input type="hidden" name="payload">'
            .'<header class="ojp-dialog__header"><h2 id="'.$id.'-title">성적표 구성</h2><button class="ojp-button" type="button" data-layout-close aria-label="성적표 구성 닫기">닫기</button></header>'
            .'<div class="ojp-dialog__body"><p id="'.$id.'-description">표·상세·CSV에 표시할 평가와 순서를 저장합니다.</p>'
            .'<p class="ojp-form-note">원본 평가·답안·점수와 배포·공개 범위는 유지됩니다.</p>'
            .'<label class="ojp-field"><span>표시 방식</span><select class="ojp-select" data-layout-mode><option value="all"'.($mode === 'all' ? ' selected' : '').'>전체 자동 표시</option>'
            .'<option value="selected"'.($mode === 'selected' ? ' selected' : '').'>선택한 평가만 표시</option></select></label>'
            .'<p class="ojp-form-note">자동 범위 밖의 활동지 등은 직접 선택해 추가하세요.</p>'
            .'<div class="ojp-gradebook-layout__filters"><label class="ojp-field"><span>평가 도구</span><select class="ojp-select" data-layout-provider>'.$providerOptions.'</select></label>'
            .'<label class="ojp-field"><span>평가 찾기</span><input class="ojp-input" type="search" placeholder="평가 이름 또는 도구 검색" data-layout-search></label></div>'
            .'<p class="ojp-form-note" hidden data-layout-provider-status></p>'
            .'<div class="ojp-gradebook-layout__tools"><span role="status" data-layout-count></span><div class="ojp-command-group"><span class="ojp-form-note">현재 목록</span>'
            .'<button class="ojp-button" type="button" data-layout-select="all" aria-label="표시된 평가 모두 선택">모두 선택</button><button class="ojp-button" type="button" data-layout-select="none" aria-label="표시된 평가 모두 해제">모두 해제</button></div></div>'
            .'<p class="ojp-form-note">필터를 해제하면 ↑↓로 순서를 바꿀 수 있습니다.</p>'
            .($missing > 0 ? '<p class="ojp-form-note">현재 조회할 수 없는 기존 선택 '.$missing.'개는 보존됩니다.</p>' : '')
            .(!$complete ? '<p class="ojp-notice ojp-notice--warning">일부 평가를 확인할 수 없어 지금은 구성을 저장할 수 없습니다. 기존 선택은 보존됩니다.</p>' : '')
            .'<ul class="ojp-gradebook-layout__list" aria-label="성적표에 표시할 평가" data-layout-list>'.$rows.'</ul>'
            .'<p class="ojp-form-note" hidden data-layout-empty>검색 조건에 맞는 평가가 없습니다.</p>'
            .(!$rows ? '<p class="ojp-form-note">현재 이 그룹에서 선택할 수 있는 평가가 없습니다.</p>' : '')
            .'<p class="ojp-form-note" role="status" hidden data-layout-status></p></div>'
            .'<footer class="ojp-dialog__footer"><button class="ojp-button" type="button" data-layout-close>취소</button>'
            .'<button class="ojp-button ojp-button--primary" type="submit"'.(!$complete ? ' disabled' : '').' data-layout-save>구성 저장</button></footer>'
            .'</form></dialog></div>';
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }

    private static function providerId(array $item): string
    {
        return (string) ($item['provider_id'] ?? $item['provider']);
    }
}
