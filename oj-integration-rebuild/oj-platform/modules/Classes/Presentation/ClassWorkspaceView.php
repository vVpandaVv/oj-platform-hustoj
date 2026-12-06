<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\Classes\Presentation;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\Classes\Application\WorkspaceMaterials;
use CodingPanda\OjPlatform\Modules\Classes\Domain\LearningClass;

final class ClassWorkspaceView
{
    public function __construct(private readonly ClassHtml $html) {}

    public function editor(LearningClass $class, WorkspaceMaterials $catalog, array $problems, HttpRequest $request,
        string $actionUrl, string $securityFields, array $titles = [], array $groupNames = []): string
    {
        $base = '/oj-console/classes/' . $class->id() . '/edit';
        $provider = $request->queryString('provider');
        if ($provider === '') {
            $provider = (string) array_key_first($catalog->providers);
        }
        $requested = (int) $request->queryString('page', '1');
        $backward = $request->queryString('scan') === 'backward';
        $result = $catalog->pickerPage($provider, $requested, $backward);
        $url = $base . '?workspace=1&provider=' . rawurlencode($provider) . '&page=';
        $picker = '';
        if ($catalog->providers !== []) {
            $picker = '<nav class="ojp-ws-tools" aria-label="자료 제공 도구">';
            foreach ($catalog->providers as $id => $label) {
                $picker .= '<a class="ojp-tab" href="' . $base . '?workspace=1&amp;provider=' . rawurlencode((string) $id)
                    . '#catalog"' . ($id === $provider ? ' aria-current="page"' : '') . '>' . $this->html->escape($label) . '</a>';
            }
            $picker .= '</nav>';
            $link = fn(string $key, string $label): string => $result[$key] === null ? '' :
                '<a class="ojp-action-link" href="'.$this->html->escape($url.$result[$key].($key === 'previous_range' ? '&scan=backward' : '')).'#catalog">'.$label.'</a>';
            $before = array_filter([$link('first_page','첫 페이지'), $link('previous_page','이전'), $link('previous_range','이전 범위 확인')]);
            $after = array_filter([$link('next_page','다음'), $link('next_range','다음 범위 확인')]);
            if ($before || $after) $picker .= '<nav aria-label="자료 목록 페이지">'
                .implode(' ', [...$before, $result['page'].'쪽', ...$after]).'</nav>';
        }
        $linked = [];
        foreach ($problems as $problem) {
            $id = $problem->problemId();
            $linked[$id] = '문제 ' . $id . (isset($titles[$id]) ? ' · ' . $titles[$id] : '');
        }
        $sections = $class->workspaceSections();
        $fields = $targets = '';
        foreach ($sections as $s => $section) {
            $name = 'sections[' . $s . ']';
            $title = $this->html->escape($section['title']);
            $displayTitle = $title !== '' ? $title : '단원 없는 자료';
            $targets .= '<option value="' . $s . '">' . ($s + 1) . '. ' . $displayTitle . '</option>';
            $fields .= '<fieldset class="ojp-fieldset"><legend>' . ($s + 1) . '. ' . $displayTitle . '</legend>'
                . '<label>단원 이름 (선택) <input class="ojp-input" name="' . $name . '[title]" maxlength="100" value="'
                . $title . '"></label><div class="ojp-ws-actions">' . self::order($name, $s, '단원 순서', 's', count($sections))
                . ' <label><input type="checkbox" name="' . $name . '[remove]" value="1"> 단원 제외</label></div><ol class="ojp-ws-order">';
            foreach ($section['items'] as $i => $item) {
                $key = $name . '[items][' . $i . ']';
                $label = isset($item['problem'])
                    ? $this->html->escape($linked[$item['problem']] ?? '문제 ' . $item['problem'] . ' (수업 연결 해제)')
                    : $this->material($catalog, $item, true, $groupNames);
                $fields .= '<li><div>' . $label . '</div><div class="ojp-ws-actions">' . self::order($key, $i, '자료 순서', 'i' . $s, count($section['items']))
                    . ' <label><input type="checkbox" name="' . $key . '[remove]" value="1"> 제외</label></div></li>';
            }
            $fields .= '</ol></fieldset>';
        }
        $problemOptions = $materialOptions = '';
        foreach ($problems as $problem) {
            $id = $problem->problemId();
            $schedule = $problem->isVisible() ? '공개 설정' : '숨김';
            $schedule .= $problem->availableFrom() === null ? '' : ' · 공개 시작 ' . $problem->availableFrom();
            $schedule .= $problem->availableUntil() === null ? '' : ' · 공개 종료 ' . $problem->availableUntil();
            $problemOptions .= $this->choice('problems', (string) $id, $linked[$id], $schedule);
        }
        foreach ($result['choices'] as $row) {
            $materialOptions .= $this->choice('refs', $row['ref'], $row['title'], self::metadata($row, $groupNames));
        }
        return '<div class="ojp-class-workspace ojp-workspace ojp-workspace--editor"><header class="ojp-workspace__header"><div class="ojp-workspace__identity"><p class="ojp-eyebrow">' . $this->html->escape($class->name())
            . '</p><h1>수업 자료 구성</h1><p>자료를 고르고 수업 순서에 배치하세요.</p></div><div class="ojp-workspace__actions"><a class="ojp-button ojp-button--plain" href="' . $base . '">수업 설정</a></div></header>'
            . '<form class="ojp-class-authoring" data-ojp-native-form method="post" action="' . $this->html->escape($actionUrl) . '">' . $securityFields
            . '<input type="hidden" name="class_id" value="' . $class->id() . '">'
            . '<input type="hidden" name="workspace_edit" value="1">'
            . '<input type="hidden" name="workspace_revision" value="' . $class->workspaceRevision() . '">'
            . '<input type="hidden" name="provider" value="' . $this->html->escape($provider) . '">'
            . '<div class="ojp-editor-sticky-bar"><span data-ojp-form-status role="status">저장할 변경 사항이 없습니다.</span><button type="submit" class="ojp-button ojp-button--primary">자료 구성 저장</button></div>'
            . '<div class="ojp-class-authoring__layout"><aside class="ojp-class-authoring__catalog" aria-label="추가할 자료"><fieldset class="ojp-fieldset"><legend>수업에 연결된 문제</legend>'
            . ($problemOptions !== '' ? $problemOptions : '<p>연결된 문제가 없습니다.</p>') . '</fieldset>'
            . '<fieldset class="ojp-fieldset" id="catalog"><legend>활동 선택</legend>' . $picker
            . ($materialOptions !== '' ? $materialOptions : $this->pickerNotice($result, $url . $result['page'] . ($backward ? '&scan=backward' : '') . '#catalog')) . '</fieldset></aside>'
            . '<section class="ojp-class-authoring__sequence" aria-label="수업 순서"><h2>수업에 배치</h2><div class="ojp-form-grid"><label class="ojp-field">새 단원 이름 (선택) <input class="ojp-input" name="new_title" maxlength="100"></label>'
            . '<label class="ojp-field">추가할 위치 <select class="ojp-select" name="target"><option value="new">목록 끝 (단원 없이 또는 새 단원)</option>'
            . $targets . '</select></label>'
            . '</div>'
            . ($fields === '' ? '<p class="ojp-muted">자료를 선택하고 저장하면 수업 순서에 추가됩니다.</p>' : '<h2>단원과 자료 순서</h2>' . $fields)
            . '</section></div></form></div>';
    }

    public function pickerNotice(array $result, string $retryUrl): string
    {
        return match ($result['status']) {
            'range' => '<p>이 범위에는 선택할 자료가 없습니다.</p>',
            'denied' => '<p>이 도구의 수업 자료를 선택할 권한이 없습니다. 관리자에게 도구 관리 권한을 요청하세요.</p>',
            'unavailable' => '<p role="status">자료 목록을 불러오지 못했습니다. 추적 ID: '
                . $this->html->escape($result['trace_id']) . '</p><a class="ojp-action-link" href="' . $this->html->escape($retryUrl) . '">다시 조회</a>',
            default => '<p>선택할 자료가 없습니다. 도구에서 자료를 만들거나 수업에 연결된 그룹을 확인하세요.</p>',
        };
    }

    private function choice(string $name, string $value, string $title, string $meta): string
    {
        return '<label class="ojp-check ojp-ws-choice"><input type="checkbox" name="' . $name . '[]" value="'
            . $this->html->escape($value) . '"><span><strong>' . $this->html->escape($title)
            . '</strong><small>' . $this->html->escape($meta) . '</small></span></label>';
    }

    private static function order(string $name, int $index, string $label, string $list, int $count): string
    {
        return '<label>' . $label . ' <input type="number" name="' . $name . '[order]" value="' . ($index + 1)
            . '" min="1" max="999" required></label>'
            . self::step($list, $index, $label, 'up', '앞으로 이동', '&#8593;', $index === 0)
            . self::step($list, $index, $label, 'down', '뒤로 이동', '&#8595;', $index + 1 === $count);
    }

    private static function step(string $list, int $index, string $label, string $dir, string $action, string $icon, bool $disabled): string
    {
        return '<button class="ojp-button ojp-button--small" type="submit" name="workspace_move" value="'
            . $list . ':' . $index . ':' . $dir . '" aria-label="' . $label . ' ' . ($index + 1) . ' ' . $action
            . '" title="' . $action . ' 후 저장"' . ($disabled ? ' disabled' : '') . '>' . $icon . '</button>';
    }

    /** Consume only existing, audience-filtered problem rows, leaving all unbundled rows in original order. */
    public function sections(array $sections, ?WorkspaceMaterials $catalog, bool $teacher, array &$rows, callable $table): string
    {
        $output = '';
        foreach ($sections as $section) {
            $content = $bundle = '';
            foreach ($section['items'] as $item) {
                if (isset($item['problem'])) {
                    $bundle .= $rows[$item['problem']] ?? '';
                    unset($rows[$item['problem']]);
                } else {
                    $material = $catalog !== null ? $this->material($catalog, $item, $teacher) : '';
                    if ($material !== '') {
                        $content .= ($bundle !== '' ? $table($bundle) : '') . '<p>' . $material . '</p>';
                        $bundle = '';
                    }
                }
            }
            $content .= $bundle !== '' ? $table($bundle) : '';
            if ($section['title'] === '') {
                $output .= $content;
            } elseif ($content !== '' || $teacher) {
                $output .= '<section class="ojp-section"><h2>' . $this->html->escape($section['title'])
                    . '</h2>' . $content . '</section>';
            }
        }
        return $output;
    }

    private function material(WorkspaceMaterials $catalog, array $item, bool $teacher, array $groups = []): string
    {
        $row = $catalog->resolve($item['provider'], $item['ref']);
        if ($row === null) {
            return $teacher ? '<span class="ojp-status-badge">사용할 수 없는 자료</span> '
                . $this->html->escape($item['provider'] . ' · ' . $item['ref']) : '';
        }
        return '<a class="ojp-row-link" href="' . $this->html->escape($row['url']) . '">'
            . $this->html->escape($row['title']) . '</a><small class="ojp-ws-meta">' . $this->html->escape(self::metadata($row, $groups)) . '</small>';
    }

    /** Number only visible lessons and activities; never resolve material as another learner. */
    public function blocks(array $blocks, ?WorkspaceMaterials $catalog, bool $preview, array $rows, callable $table,
        array $solveStatus, bool $allowResults, bool $allowActivities): string
    {
        $out = $items = $unitTitle = '';
        $unitNumber = 0;
        $flush = function () use (&$out, &$items, &$unitTitle, &$unitNumber): void {
            if ($items === '') { return; }
            $heading = $unitTitle === '' ? '수업 순서' : $unitTitle;
            if ($unitTitle !== '') {
                ++$unitNumber;
                if (!preg_match('/^\s*\d+\s*차시/u', $heading)) { $heading = $unitNumber . '차시 · ' . $heading; }
            }
            $out .= '<section class="ojp-lesson"><h2>' . $this->html->escape($heading)
                . '</h2><ol class="ojp-lesson-list">' . $items . '</ol></section>';
            $items = '';
        };
        foreach ($blocks as $block) {
            $type = $block['type'];
            if ($type === 'unit') { $flush(); $unitTitle = $block['title']; continue; }
            $title = $this->html->escape($block['title']);
            $body = '';
            if ($type === 'problems') {
                $inBundle = [];
                foreach ($block['items'] as $item) {
                    if (isset($rows[$item['problem']])) { $inBundle[] = $rows[$item['problem']]; }
                }
                if ($inBundle) {
                    $body = '<details><summary>' . $title . ' · 문제 ' . count($inBundle) . '개 보기</summary>'
                        . $table(implode('', $inBundle)) . '</details>';
                }
                $kind = '문제 묶음';
            } elseif ($type === 'activity' && $allowActivities) {
                $links = '';
                foreach ($block['items'] as $item) {
                    $row = $catalog?->resolve($item['provider'], $item['ref']);
                    if ($row === null) { continue; }
                    $kindLabel = trim($row['kind']) ?: '자료';
                    $meta = $kindLabel . (empty($row['context']) ? '' : ' · ' . $row['context'])
                        . (empty($row['due_at']) ? '' : ' · 마감 ' . $row['due_at']);
                    $label = '<strong>' . $this->html->escape($row['title']) . '</strong>';
                    $action = $preview ? '미리보기' : '열기';
                    $links .= '<li>' . ($row['url'] === null ? $label
                        : '<a class="ojp-lesson-link" href="' . $this->html->escape($row['url']) . '">' . $label . '<span>' . $action . '</span></a>')
                        . '<small>' . $this->html->escape($meta) . '</small></li>';
                }
                if ($links !== '') {
                    $body = ($title === '' ? '' : '<h3>' . $title . '</h3>') . '<ul class="ojp-lesson-materials">' . $links . '</ul>';
                }
                $kind = '학습 자료';
            } elseif ($type === 'results' && ($allowResults || ($preview && $allowActivities))) {
                $kind = '결과 확인';
                foreach ($blocks as $bundle) {
                    if ($bundle['type'] !== 'problems') { continue; }
                    $statuses = array_intersect_key($solveStatus,array_flip(array_column($bundle['items'],'problem')));
                    if ($statuses) { $body .= '<li>'.$this->html->escape($bundle['title']).' · '
                        .count(array_keys($statuses,'solved',true)).'/'.count($statuses).' 해결</li>'; }
                }
                if (!$body && $solveStatus) {
                    $body = '<li>수업 문제 · '.count(array_keys($solveStatus,'solved',true)).'/'.count($solveStatus).' 해결</li>';
                }
                if ($body !== '') { $body = '<details><summary>'.$title.' · 내 풀이 결과</summary><ul>'.$body.'</ul></details>'; }
                elseif ($preview) { $body = '<strong>' . ($title ?: '내 풀이 결과') . '</strong><p>학생 본인의 결과만 표시됩니다.</p>'; }
            }
            if ($body !== '') {
                $items .= '<li><div class="ojp-lesson-step"><small>' . $kind . '</small>' . $body . '</div></li>';
            }
        }
        $flush();
        return $out;
    }

    private static function metadata(array $row, array $groups): string
    {
        $label = $row['kind'];
        if (is_string($row['context'] ?? null) && $row['context'] !== '') {
            $label .= ' · ' . $row['context'];
        }
        $label .= $row['group_id'] > 0 ? ' · 대상: ' . ($groups[$row['group_id']] ?? '그룹 ' . $row['group_id']) : ' · 공통 자료';
        return $label . (is_string($row['due_at'] ?? null) && $row['due_at'] !== '' ? ' · 마감 ' . $row['due_at'] : '');
    }
}
