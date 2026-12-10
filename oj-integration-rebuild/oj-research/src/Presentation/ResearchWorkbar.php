<?php
declare(strict_types=1);
namespace CodingPanda\OjResearch\Presentation;

final class ResearchWorkbar
{
    public const TOOLS = '<!--oj-research-page-tools-->';

    public static function render(string $title, string $state = '', string $back = '', string $actions = '', string $mode = '', array $links = [], string $backLabel = '상위 목록으로'): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $h = '<header class="ojp-workspace__header ojr-workbar" data-oj-workbar aria-label="연구 작업줄"><div class="ojp-workspace__identity">';
        if ($back !== '') { $h .= '<a class="ojp-button ojp-button--plain ojp-back-link ojr-back" data-ojp-return href="'.$e($back).'" aria-label="'.$e($backLabel).'" title="'.$e($backLabel).'">←</a>'; }
        $h .= '<div><h1>'.$e($title).'</h1>';
        if ($state !== '') { $h .= '<p class="ojr-state">'.$e($state).'</p>'; }
        $h .= '</div></div><div class="ojp-workspace__actions ojr-tools">'.self::TOOLS.$actions.'</div></header>';
        if ($links !== []) {
            $h .= '<nav class="ojp-tabs ojr-context-navigation" aria-label="연구 관리">';
            foreach ($links as $label=>$url) {
                $h .= '<a href="'.$e($url).'"'.($label === $mode ? ' aria-current="page"' : '').'>'.$e($label).'</a>';
            }
            $h .= '</nav>';
        }
        return $h;
    }

    public static function study(array $s, string $phase, string $tab, string $action=''): string
    {
        $url = '/oj-console/research/'.(int)$s['id'];
        $labels = ['overview'=>'수업 운영','materials'=>'문제 자료','students'=>'학생·집단','settings'=>'연구 조건','report'=>'보고서·첨부자료'];
        $links = [];
        foreach ($labels as $key=>$label) { $links[$label] = $key === 'report' ? $url.'/report' : $url.'?tab='.$key; }
        $lesson=(int)$s['data']['lesson'];
        $state=$phase.($lesson>0?' · '.$lesson.'차시':'').' · 대상 '.count($s['data']['protocol']['groups']).'개 그룹';
        return self::render($s['title'], $state, $tab === 'report' ? $url : '/oj-console/research', $action, $labels[$tab], $links, $tab === 'report' ? '수업 관리로 돌아가기' : '연구 목록');
    }

    public static function save(string $form, string $label): string
    {
        return '<button class="ojp-button ojp-button--primary" form="'.$form.'" type="submit">'.$label.'</button>';
    }

    public static function archiveControls(\CodingPanda\OjResearch\Application\ResearchService $research,
        \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider $urls,
        \CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity $security,int $actor,array $study): string
    {
        if(!$research->archiveSupported())return '';
        if(in_array($study['status'],['archived','cancelled'],true))return '<p class="ojp-notice">종료·익명화된 연구 기록입니다. 기존 참여 연결을 다시 만들지 않으며 교사 기록은 유지합니다.</p>';
        $state=$research->archiveState($actor,(int)$study['id']);$hidden=$state['archived'];
        $e=static fn(string $v):string=>htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');
        return '<section class="ojp-workspace__toolbar ojr-archive-controls" aria-label="평가 보관"><p role="status">'
            .($hidden?'보관됨 · 학생에게 평가·답안·결과를 숨겼습니다.':'학생 공개는 현재 평가 단계·동의·그룹 권한을 따릅니다.')
            .'</p><form class="ojp-workspace__actions" data-ojp-native-form method="post" action="'.$e($urls->actionUrl()).'">'.$security->hiddenFields('oj_research_command')
            .'<input type="hidden" name="operation" value="visibility.set"><input type="hidden" name="study_id" value="'.(int)$study['id'].'">'
            .'<input type="hidden" name="archive_revision" value="'.(int)$state['revision'].'"><input type="hidden" name="archived" value="'.($hidden?'0':'1').'">'
            .'<input type="hidden" name="command_id" value="research-archive-'.bin2hex(random_bytes(16)).'">'
            .'<button type="submit" class="ojp-button">'.($hidden?'보관 해제':'평가 보관').'</button></form></section>';
    }

    public static function consent(): string
    {
        return '<p class="ojp-notice ojr-consent" role="status"><strong>참여·자료 수집 동의 확인됨</strong> · 참여 철회를 원하면 담당 교사에게 알려 주세요.</p>';
    }
}
