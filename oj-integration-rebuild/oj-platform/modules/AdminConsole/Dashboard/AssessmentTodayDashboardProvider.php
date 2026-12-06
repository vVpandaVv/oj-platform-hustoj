<?php

declare(strict_types=1);

namespace CodingPanda\OjPlatform\Modules\AdminConsole\Dashboard;

use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\DashboardBlockProvider;
use CodingPanda\OjPlatform\Modules\AdminConsole\Domain\DashboardBlock;
use CodingPanda\OjPlatform\Modules\AdminConsole\Domain\DashboardContext;
use CodingPanda\OjPlatform\Modules\AdminConsole\Domain\DashboardItem;
use CodingPanda\OjPlatform\Modules\Groups\Contract\GroupAssessmentReader;
use CodingPanda\OjPlatform\Ui\View\RouteTarget;

final class AssessmentTodayDashboardProvider implements DashboardBlockProvider
{
    public function __construct(private readonly GroupAssessmentReader $feed) {}
    public function key(): string { return 'groups.assessment_today'; }
    public function title(): string { return '그룹 평가 · 오늘 할 일'; }
    public function kind(): string { return 'tasks'; }
    public function priority(): int { return 25; }

    public function load(DashboardContext $context): ?DashboardBlock
    {
        $page = $this->feed->teacherToday($context->userId());
        if (!$page['enabled'] || (!$page['rows'] && !$page['warnings'] && !$page['more'])) { return null; }
        $report = RouteTarget::internalPath('/groups?assessment_view=review');
        $items = [];
        $activities = [];
        foreach ($page['rows'] as $r) {
            $key = implode('|', [$r['group_id'], $r['provider_id'], $r['ref'], $r['due']]);
            $activities[$key] ??= ['row'=>$r, 'states'=>[]];
            $activities[$key]['states'][$r['task']] = 1 + ($activities[$key]['states'][$r['task']] ?? 0);
        }
        foreach (array_slice($activities, 0, 6) as $a) {
            $r = $a['row'];
            $counts = [];
            foreach ($a['states'] as $label=>$n) { $counts[] = $label.' '.$n.'명'; }
            $review = $r['priority'] === 0;
            $target = '/oj-console/groups/'.$r['group_id'].($review ? '/gradebook#assessment-matrix' : '/submissions#group-submission-status');
            $items[] = new DashboardItem($r['title'], $r['group'].' · '.$r['deadline'].' · '.implode(', ', $counts),
                RouteTarget::internalPath($target), null, $r['task'], $review ? 'warning' : 'neutral');
        }
        if ($page['warnings']) {
            $items[] = new DashboardItem('일부 평가 조회 불가', implode(', ', $page['warnings']), $report, null, '확인 필요', 'warning');
        }
        $items[] = new DashboardItem('전체 평가 활동 보기', '담당 그룹별 평가 기록과 검토할 제출', $report);
        return new DashboardBlock($this->key(), $this->title(),
            '도구별 첫 페이지에 있는 학생 기록을 그룹·배포·마감별로 묶습니다. 인원은 현재 조회 범위 기준입니다.', $this->kind(), $items);
    }
}
