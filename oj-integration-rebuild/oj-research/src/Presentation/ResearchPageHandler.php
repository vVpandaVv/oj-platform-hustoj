<?php
declare(strict_types=1);

namespace CodingPanda\OjResearch\Presentation;

use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionSecurity;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\ActionUrlProvider;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpRequest;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\HttpResponse;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteHandler;
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\RouteMatch;
use CodingPanda\OjPlatform\Modules\AdminConsole\Contract\ConsoleResponder;
use CodingPanda\OjPlatform\Modules\Auth\Contract\CurrentAccountProvider;
use CodingPanda\OjPlatform\Modules\PublicUi\Contract\PageResponder;
use CodingPanda\OjResearch\Application\ResearchService;
use CodingPanda\OjResearch\Domain\ResearchProtocol;
use CodingPanda\OjPlatform\Ui\Component\SiteDateFormatter;
use DomainException;

final class ResearchPageHandler implements RouteHandler
{
    public function __construct(private readonly ResearchService $research, private readonly CurrentAccountProvider $accounts,
        private readonly ConsoleResponder $console, private readonly PageResponder $public,
        private readonly ActionUrlProvider $urls, private readonly ActionSecurity $security, private readonly ?PilotPages $pilot = null,
        private readonly SiteDateFormatter $dates = new SiteDateFormatter(), private readonly string $assets = '') {}

    public function handle(RouteMatch $route, HttpRequest $request): HttpResponse
    {
        $actor = $this->accounts->current()->identity()?->userId() ?? 0;
        $isPublic = $route->route()->key() === 'research.index';
        try {
            $notice = $request->queryString('notice') === 'saved' ? '<span role="status">저장했습니다.</span>' : '';
            if ($isPublic) { return $this->public->authenticated('오늘의 연구 활동', $this->assets . $this->workspace(str_replace(ResearchWorkbar::TOOLS, $notice, ($this->pilot?->hasLearner($actor) ? $this->pilot->learner($actor) : $this->learner($actor))), 'student').(\CodingPanda\OjResearch\Application\Participation::current()?->ui($actor)??''), $request); }
            $key = $route->route()->key();
            $id = (int) ($route->parameters()['study_id'] ?? 0);
            $content = match ($key) {
                'console.research.new' => $this->pilot?->edit($actor,null,$request->queryString('advanced')==='1',(int)$request->queryString('group_id','0')) ?? $this->index($actor),
                'console.research.report' => $this->pilot !== null && $this->pilot->isPilot($actor,$id) ? $this->pilot->report($actor,$id,$request->queryString('document'),$request->queryString('fragment')==='1') : $this->study($actor,$id),
                'console.research.rating' => $this->ratings($actor),
                'console.research.show' => $this->pilot !== null && $this->pilot->isPilot($actor,$id) ? $this->pilot->show($actor,$id,$request->queryString('tab','overview')) : $this->study($actor,$id),
                default => $this->pilot !== null && $request->queryString('legacy') !== '1' ? $this->pilot->index($actor) : $this->index($actor, $request->queryString('compose') === 'independent'),
            };
            if ($key==='console.research.report' && $request->queryString('fragment')==='1' && $request->queryString('document')!=='') { return HttpResponse::html($content); }
            if (function_exists('has_action') && has_action('oj_assessment_share_upload_button') && $this->research->canShare($actor)) {
                if ($key==='console.research.index' && $request->queryString('compose') !== 'independent') {
                    $notice.='<a class="ojp-button" href="#ojr-shared-designs">공유 연구 설계</a>';
                    $content.=$this->sharedDesigns($actor,(int)$request->queryString('shared_design','0'));
                } elseif ($key==='console.research.show') {
                    $notice.='<button type="button" class="ojp-button" data-oj-share-kind="research" data-oj-share-ref="'.$id.'">평가 다운로드</button>';
                }
            }
            $content=str_replace(ResearchWorkbar::TOOLS,$notice,$content);
            if($id>0&&$key==='console.research.show')$content.=\CodingPanda\OjResearch\Application\Participation::current()?->ui($actor,$id)??'';
            $family = match ($key) { 'console.research.rating' => 'review', 'console.research.report' => 'document', 'console.research.new' => 'form', 'console.research.show' => 'classroom', default => $request->queryString('compose') === 'independent' ? 'form' : 'list' };
            return $this->console->respond('수업 연구', $this->assets . $this->workspace($content, $family), 'learning_support.research', $request);
        } catch (DomainException $error) {
            $content = $this->workspace(ResearchWorkbar::render('연구 활동을 열 수 없습니다.', '', $isPublic ? '/research' : '/oj-console/research').'<div class="ojp-workspace__body"><section class="ojp-workspace__main ojp-empty-state" role="alert"><p>' . $this->e($error->getMessage()) . '</p><p>현재 계정의 참여·관리 권한과 연구 상태를 확인하세요.</p></section></div>', 'detail');
            return $isPublic ? $this->public->authenticated('연구 활동', $this->assets . $content, $request, 403)
                : $this->console->respond('수업 연구', $this->assets . $content, 'learning_support.research', $request, 403);
        }
    }

    private function workspace(string $body, string $family): string
    {
        $kind = match ($family) { 'review' => 'grade', 'student' => 'document', default => $family };
        return '<section class="ojp-workspace ojp-research-workspace ojp-workspace--'.$family.'" data-ui-rebuild="20261204" data-design-system="clean-workspace-v2" data-ojp-workspace-kind="'.$kind.'" data-research-family="'.$family.'">'.$body.'</section>';
    }

    private function sharedDesigns(int $actor,int $selected): string
    {
        $share = new \CodingPanda\OjResearch\Application\ResearchAssessmentShare($this->research);
        $html='<section id="ojr-shared-designs" class="ojp-workspace__section"><header class="ojp-workspace__section-heading"><h2>공유 연구 설계</h2><button type="button" class="ojp-button" data-oj-share-kind="research">평가 업로드</button></header><div class="ojr-shared-library"><nav class="ojp-navigation-list" aria-label="공유 설계 선택">';
        foreach ($share->list($actor) as $post) {
            $html.='<a class="ojp-navigation-item" href="?shared_design='.(int)$post->ID.'#ojr-shared-designs"'.($selected===(int)$post->ID?' aria-current="page"':'').'>'.$this->e($post->post_title).'</a>';
        }
        if (!$selected) { return $html.'</nav><div><p>공유된 설계를 선택하면 공통 과제와 배정 그룹을 확인할 수 있습니다.</p></div></div></section>'; }
        $design=$share->design($actor,$selected); $p=$design['protocol'];
        $html.='</nav><div class="ojp-workspace__main ojr-form"><header class="ojp-workspace__section-heading"><h3>'.$this->e($design['title']).'</h3><button type="button" class="ojp-button" data-oj-share-kind="research" data-oj-share-ref="design:'.$selected.'">평가 다운로드</button></header>';
        if (isset($p['type'])) {
            foreach (['practice'=>'수업 문제','pretest'=>'사전 문제','posttest'=>'사후 문제'] as $field=>$label) {
                $html.='<p>'.$label.' · '.implode(', ',$p[$field]).'</p>';
            }
            foreach (array_merge($p['before_items'] ?? [],$p['survey_items']) as $question) { $html.='<p>'.$this->e($question).'</p>'; }
        } else {
            foreach ($p['lessons'] as $index=>$lesson) {
                $html.='<p>'.($index+1).'차시 · '.implode(', ',$lesson['problems']).' · '.$this->e($lesson['check']).'</p>';
            }
            foreach ($p['forms'] as $question) { $html.='<p>'.$this->e($question).'</p>'; }
        }
        $html.=$this->form('assign_shared').'<input type="hidden" name="design_id" value="'.$selected.'"><fieldset><legend>배정할 그룹</legend>';
        foreach($this->research->managedGroups($actor) as $gid=>$name) {
            $html.='<label><input class="ojp-input" type="checkbox" name="groups[]" value="'.$gid.'">'.$this->e($name).'</label> ';
        }
        $html.='</fieldset>';
        if (!isset($p['type'])) {
            $html.=$this->field('평가자 1 계정 번호','rater_1','',true,'number').$this->field('평가자 2 계정 번호','rater_2','',true,'number')
                .$this->field('새 동의 문서 관리 번호','consent_reference','',true);
        }
        return $html.'<footer class="ojp-workspace__footer">'.$this->button('그룹 연구 작업본 만들기').'</footer></form></div></div></section>';
    }

    private function index(int $actor, bool $compose = false): string
    {
        $groups = $this->research->managedGroups($actor);
        if ($compose && $groups !== []) { return $this->createIndependent($groups); }
        $actions = $groups !== [] ? '<a class="ojp-button ojp-button--primary" href="/oj-console/research?legacy=1&amp;compose=independent">독립 채점 연구 만들기</a>' : '';
        $html = ResearchWorkbar::render('독립 채점 연구', '', '/oj-console/research', $actions);
        $html .= '<div class="ojp-workspace__toolbar"><p>동일 과제와 두 평가자의 가림 채점으로 진행하는 연구입니다.</p><nav class="ojp-workspace__actions" aria-label="독립 연구 업무"><a class="ojp-action-link" href="/oj-console/research/rating">가림 채점함</a><a class="ojp-action-link" href="/research">학생 활동</a></nav></div><section class="ojp-workspace__body"><div class="ojp-workspace__main">';
        $rows = '';
        foreach ($this->research->listFor($actor) as $study) {
            $rows .= '<tr><td><a class="ojp-table-title" href="/oj-console/research/' . $study['id'] . '">' . $this->e($study['title']) . '</a></td><td>' . $this->e(ResearchProtocol::PHASES[$study['status']] ?? $study['status']) . '</td><td>' . $study['data']['lesson'] . '</td></tr>';
        }
        $html .= $this->table(['연구', '진행 단계', '진행 차시'], $rows);
        return $html.'</div></section>';
    }

    private function createIndependent(array $groups): string
    {
        $html = ResearchWorkbar::render('독립 채점 연구 만들기', '', '/oj-console/research?legacy=1');
        $html .= '<div class="ojp-workspace__body"><div class="ojp-workspace__main ojr-form"><p>초기 수준과 연구 도구는 대상자 등록 시 고정합니다. 두 평가자는 학생과 비교 조건을 보지 않고 채점합니다.</p>'.$this->form('create');
        $html .= '<section class="ojp-workspace__section"><h2>연구와 참여 범위</h2>'.$this->field('연구 제목', 'title', '', true);
        $html .= '<fieldset class="ojp-classroom-fieldset"><legend>대상 그룹 · 필수</legend><div class="ojp-research-choices">';
        foreach ($groups as $id => $name) { $html .= '<label><input class="ojp-input" type="checkbox" name="groups[]" value="' . $id . '"> ' . $this->e($name) . '</label> '; }
        $html .= '</div></fieldset></section><section class="ojp-workspace__section"><h2>독립 평가자</h2>' . $this->field('평가자 1 계정 번호', 'rater_1', '', true, 'number') . $this->field('평가자 2 계정 번호', 'rater_2', '', true, 'number')
            . '<p class="ojp-field-help">연구 운영자·참여 학생과 다른 두 평가자를 지정합니다. 두 독립 평가 점수의 평균을 검사 점수로 사용합니다.</p></section><section class="ojp-workspace__section"><h2>수업과 공통 과제</h2>';
        $html .= $this->textarea('차시별 학습 문제 번호 (한 줄에 한 차시, 여러 문제는 쉼표로 구분)', 'practice_problems', '', 4);
        $html .= $this->textarea('차시별 혼자 풀 확인 문제 (학습 문제와 같은 줄 수)', 'check_prompts', '', 4);
        foreach (['pretest' => '사전검사 문제', 'posttest' => '사후검사 문제', 'delayed' => '지연검사 문제'] as $key => $label) { $html .= $this->textarea($label . ' · 코드와 풀이 설명을 요구하는 공통 과제', $key, '', 5); }
        $html .= $this->field('지연검사 간격 (일)', 'delay_days', '14', true, 'number').'</section><section class="ojp-workspace__section"><h2>분석·동의 계획</h2>';
        $html .= $this->textarea('공통 AI 피드백 지침', 'instructions', ResearchProtocol::instructions(), 7);
        $html .= $this->textarea('사전 분석계획 · 대상·주요 지표·결측 처리·교사 지원 규칙', 'analysis_plan', '', 5);
        $html .= $this->field('연구 참여·자료 수집 동의 문서의 관리 번호', 'consent_reference', '', true);
        $html .= '<p>검사 루브릭: 문제 이해 20 · 절차 설계 20 · 구현 40 · 수정 및 설명 20점. 독립 검사는 아래 연구 활동에서 코드와 설명을 제출하고 두 평가자가 채점합니다.</p></section><footer class="ojp-workspace__footer"><a class="ojp-button" href="/oj-console/research?legacy=1">취소</a>' . $this->button('연구 만들기') . '</footer></form></div></div>';
        return $html;
    }

    private function study(int $actor, int $id): string
    {
        $s = $this->research->managed($actor, $id);
        $p = $s['data']['protocol'];
        $participants = $this->research->participants($actor, $id);
        $roster = $this->research->roster($actor, $id);
        $names = static fn (array $member): string => $roster[$member['user_id']]['name'] ?? '계정 ' . $member['user_id'];
        $html = ResearchWorkbar::render($s['title'],ResearchProtocol::PHASES[$s['status']].' · '.$s['data']['lesson'].' / '.count($p['lessons']).'차시','/oj-console/research?legacy=1','<a class="ojp-button" href="/research">학생 활동</a>');
        $html .= ResearchWorkbar::archiveControls($this->research,$this->urls,$this->security,$actor,$s);
        $plan = '<details data-oj-research-modal><summary>연구 계획과 공통 과제 확인</summary><p>지연검사 간격 ' . $p['delay_days']
            . '일 · 독립 평가자 계정 ' . implode(', ', $p['raters']) . ' · 차시당 최대 3개 제출에 AI 피드백 생성</p>';
        foreach ($p['lessons'] as $index => $lesson) { $plan .= '<h3>' . ($index + 1) . '차시 · 학습 문제 ' . implode(', ', $lesson['problems']) . '</h3><p>' . nl2br($this->e($lesson['check'])) . '</p>'; }
        foreach (['pretest' => '사전검사', 'posttest' => '사후검사', 'delayed' => '지연검사'] as $key => $label) { $plan .= '<h3>' . $label . '</h3><p>' . nl2br($this->e($p['forms'][$key])) . '</p>'; }
        $plan .= '<h3>공통 AI 지침</h3><p>' . nl2br($this->e($p['instructions'])) . '</p><h3>분석·운영 계획</h3><p>' . nl2br($this->e($p['analysis_plan']))
            . '</p><p>동의 문서: ' . $this->e($p['consent_reference']) . '</p></details>';
        $html .= '<div class="ojp-workspace__body ojr-classroom-operation"><main class="ojp-workspace__main">';
        if ($s['status'] === 'draft') {
            $html .= '<section class="ojp-workspace__section"><h2>연구 대상자와 초기 수준 저장</h2><p>동의를 확인한 학생만 선택합니다. 기존 수준 평가 결과를 그대로 저장하며, 사전검사는 그 이후에 시작합니다.</p>' . $this->form('enroll', $s).'<div class="ojp-research-choices">';
            foreach ($roster as $member) { $html .= '<label><input class="ojp-input" type="checkbox" name="participants[]" value="' . $member['user_id'] . '"> ' . $this->e($member['name']) . '</label>'; }
            $html .= '</div><p><label><input class="ojp-input" type="checkbox" name="consent_confirmed" value="1" required> 선택 학생의 연구 참여·코드/응답 자료 수집·외부 AI 사용 범위에 대한 동의를 확인했습니다.</label></p><footer class="ojp-workspace__footer">' . $this->button('초기 자료 고정') . '</footer></form></section>';
        }
        $next = ['baseline' => ['pretest'], 'pretest' => ['allocation_ready'], 'allocated' => ['practice'], 'practice' => ['feedback'], 'feedback' => ['check'],
            'check' => ['between_lessons'], 'between_lessons' => [$s['data']['lesson'] < count($p['lessons']) ? 'practice' : 'posttest'],
            'posttest' => ['waiting_delay'], 'waiting_delay' => ['delayed'], 'delayed' => ['completed'], 'completed' => ['locked'], 'locked' => ['archived'], 'cancelled' => ['archived']];
        if ($s['status'] === 'allocation_ready') { $html .= $this->form('allocate', $s) . '<p>사전검사 두 평가자 채점과 미응시 사유를 완료한 뒤, 그룹·초기 수준·사전 점수를 기준으로 한 번 배정합니다.</p>' . $this->button('실험·비교 조건 배정') . '</form>'; }
        $options = $next[$s['status']] ?? [];
        if ($s['status'] === 'paused') { $options = [$s['data']['resume_phase']]; }
        elseif (! in_array($s['status'], ['draft', 'locked', 'archived', 'cancelled'], true)) { $options[] = 'paused'; }
        if (! in_array($s['status'], ['locked', 'archived', 'cancelled'], true)) { $options[] = 'cancelled'; }
        if ($options !== []) {
            $html .= '<section class="ojp-workspace__section"><h2>다음 단계</h2>' . $this->form('transition', $s) . '<label class="ojr-field">진행 단계 <select class="ojp-select" name="next_phase">';
            foreach ($options as $phase) { $html .= '<option value="' . $phase . '">' . $this->e($phase==='archived'?'연구 종료·익명화 보관(학생 참여 복원 불가)':ResearchProtocol::PHASES[$phase]) . '</option>'; }
            $html .= '</select></label>' . $this->field('중단·재개 사유', 'reason') . $this->button('단계 적용') . '</form><p>첫 풀이·독립 검사·중단 중에는 학생의 제출 AI가 제한됩니다. 모든 연결 그룹이 같은 단계를 진행합니다.</p></section>';
        }
        $rows = '';
        foreach ($participants as $member) {
            $level = ['beginner' => '초급', 'intermediate' => '중급', 'advanced' => '고급'][$member['baseline']['level'] ?? ''] ?? '미판정';
            $rows .= '<tr><td>' . $this->e($names($member)) . '</td><td>' . $this->e($member['pseudonym']) . '</td><td>' . $this->e($member['arm'] ?? '미배정') . '</td><td>' . $level . '</td><td>' . ($member['consent'] === 'granted' ? '동의' : '철회') . '</td>';
            foreach (['pretest', 'posttest', 'delayed'] as $assessment) {
                $outcome = $this->research->outcome($s, $member, $assessment);
                $rows .= '<td>' . ($outcome['score'] !== null ? (string) $outcome['score'] : $this->e($outcome['reason'] ?? '대기')) . '</td>';
            }
            $rows .= '</tr>';
        }
        $html .= '<section class="ojp-workspace__section"><h2>연구 원장</h2><p>학생 이름은 연구 운영자에게만 표시합니다. 원배정과 초기 수준은 고정되며 미응시는 0점과 구분합니다.</p>' . $this->table(['학생', '연구 번호', '원배정', '초기 수준', '자료 동의', '사전', '사후', '지연'], $rows) . '</section>';
        $samples = $this->research->feedbackSamples($actor, $id);
        if ($samples !== []) {
            $html .= '<section class="ojp-workspace__section"><h2>생성된 피드백 확인</h2><p>최근 생성 응답 20개입니다. 수준에 맞는 도움인지, 정답을 과도하게 제공하지 않는지 운영자가 확인합니다. 생성 기록은 학생이 읽었다는 뜻이 아닙니다.</p>';
            foreach ($samples as $sample) {
                $html .= '<details><summary>' . $this->e($sample['participant']) . ' · ' . $sample['lesson'] . '차시 · 원배정 ' . $this->e($sample['arm'] ?? '')
                    . ' · ' . ($sample['policy'] === 'level_adaptive' ? '수준 반영' : '공통') . '</summary><p>'
                    . $this->e($this->dates->format((string) $sample['at'])) . '</p>';
                $content = $sample['content'];
                $html .= '<p>' . nl2br($this->e($content['result_understanding'] ?? '')) . '</p><ol>';
                foreach ($content['step_hints'] ?? [] as $hint) { $html .= '<li>' . $this->e($hint) . '</li>'; }
                $html .= '</ol><p>' . nl2br($this->e($content['review_question'] ?? '')) . '</p></details>';
            }
            $html .= '</section>';
        }
        $html .= '</main><aside class="ojp-workspace__inspector ojr-operation-tools"><h2>연구 근거와 운영</h2>'.$plan;
        if ($participants !== []) {
            $choices = '<label>학생 <select class="ojp-select" name="participant_id">';
            foreach ($participants as $member) { $choices .= '<option value="' . $member['id'] . '">' . $this->e($names($member) . ' · ' . $member['pseudonym']) . '</option>'; }
            $choices .= '</select></label>';
            if (! in_array($s['status'], ['locked', 'archived', 'cancelled'], true)) {
                $html .= '<details data-oj-research-modal><summary>미응시 사유 기록</summary>' . $this->form('missing', $s) . $choices
                    . '<label>검사 <select class="ojp-select" name="assessment"><option value="pretest">사전검사</option><option value="posttest">사후검사</option><option value="delayed">지연검사</option></select></label>'
                    . '<label>미응시 사유 <select class="ojp-select" name="reason"><option value="absent">결석</option><option value="system_failure">시스템 장애</option><option value="not_submitted">미제출</option><option value="withdrawn">참여 철회</option></select></label>' . $this->button('결측 사유 기록') . '</form></details>';
            }
            $html .= '<details data-oj-research-modal><summary>연구자료 사용 철회</summary><p>원배정 기록을 유지하고 향후 연구 수집과 내보내기에서 제외합니다. 보관 자료 삭제는 기관의 정해진 처리 절차를 따릅니다.</p>'
                . $this->form('withdraw', $s) . $choices . $this->field('처리 사유', 'reason', '', true) . $this->button('자료 사용 철회 기록') . '</form></details>';
            $html .= '<details data-oj-research-modal><summary>가명 연구자료 내려받기</summary><p>CSV는 결과표, JSON은 프로토콜·피드백 노출·채점 기록을 포함합니다. 학생 실명과 답안 코드 전문은 포함하지 않습니다.</p>'
                . $this->form('export', $s) . '<label class="ojr-field">파일 형식 <select class="ojp-select" name="format"><option value="csv">결과표 CSV</option><option value="json">연구자료 JSON</option></select></label>' . $this->button('내려받기') . '</form></details>';
        }
        return $html.'</aside></div>';
    }

    private function learner(int $actor): string
    {
        $data = $this->research->learner($actor);
        if ($data === null) { return ResearchWorkbar::render('오늘의 연구 활동').'<div class="ojp-empty-state"><p>현재 배정된 연구 활동이 없습니다.</p></div>'; }
        $lesson=(int)($data['lesson']??0);
        $html = ResearchWorkbar::render($data['title'],ResearchProtocol::PHASES[$data['phase']].($lesson?' · '.$lesson.'차시':'')).ResearchWorkbar::consent();
        $html .= '<div class="ojp-workspace__body"><div class="ojp-workspace__main">';
        if ($data['problems'] !== []) {
            $html .= '<section class="ojp-workspace__section"><h2>이번 차시의 학습 문제</h2><ul class="ojr-student-problems">';
            foreach ($data['problems'] as $id) { $html .= '<li class="ojr-student-problem"><span>학습 문제 '.$id.'</span><a class="ojp-button" href="/problems/'.$id.'">문제 풀기</a></li>'; }
            $html .= '</ul></section>';
        }
        if ($data['assessment'] === null) { return $html.'<p>선생님의 안내에 따라 활동을 진행하세요.</p></div></div>'; }
        $participation=\CodingPanda\OjResearch\Application\Participation::current();
        if(!$data['submitted']&&$participation&&!$participation->started($actor,$data['study_id']))return $html.'<section class="ojp-workspace__section"><h2>연구 평가 시작</h2><p>평가 참여 규칙을 확인한 뒤 시작합니다. 기존 동의·검사 단계와 답안 원문은 바꾸지 않습니다.</p>'.$this->form('participation.start',['id'=>$data['study_id'],'revision'=>$data['revision']]).$this->button('평가 시작').'</form></section></div></div>';
        $html .= '<section class="ojp-workspace__section"><h2>혼자 해결하기</h2><div class="ojr-assessment-prompt">'.nl2br($this->e($data['prompt'])).'</div><p class="ojp-notice">AI 도움 없이 작성하세요. 코드와 설명에 이름·학번을 넣지 마세요.</p>';
        if ($data['submitted']) { return $html.'<p role="status"><strong>최종 답안을 제출했습니다.</strong></p></section></div></div>'; }
        $html .= $this->form('answer', ['id' => $data['study_id'], 'revision' => $data['revision']]).'<div class="ojr-independent-answer"><section class="ojr-answer-code"><h3>코드 작성</h3>'.$this->textarea('코드', 'code', '', 16).'</section><section><h3>풀이 설명</h3>'.$this->textarea('문제 이해 · 해결 절차 · 오류 수정 및 설명', 'explanation', '', 7).'</section></div><footer class="ojp-workspace__footer"><p>제출 후 수정할 수 없습니다. 작성한 내용을 확인한 뒤 제출하세요.</p>'.$this->button('최종 답안 제출').'</footer></form></section>';
        return $html.'</div></div>';
    }

    private function ratings(int $actor): string
    {
        $html = ResearchWorkbar::render('독립 채점함', '학생·조건 정보 비공개', '/oj-console/research');
        $tasks = $this->research->ratingTasks($actor);
        if ($tasks === []) { return $html . '<section class="ojp-empty-state"><h2>채점할 답안이 없습니다</h2><p>배정된 답안의 독립 채점을 모두 마쳤습니다.</p></section>'; }
        $tasks = array_values(array_slice($tasks, 0, 30));
        $html .= '<div class="ojp-workspace__toolbar"><p>학생 정보·비교 조건·다른 평가자의 점수는 표시하지 않습니다.</p><span>현재 배정 답안 '.count($tasks).'개</span><button class="ojp-button ojp-button--plain" type="button" data-rating-roster-toggle aria-expanded="true" aria-controls="research-rating-roster">답안 목록 접기</button></div><div class="ojp-workspace__body ojr-rating-workbench" data-research-ratings data-rating-actor="'.$actor.'"><aside class="ojp-workspace__sidebar" id="research-rating-roster"><h2>배정 답안</h2><ol class="ojr-rating-roster">';
        foreach ($tasks as $index => $task) {
            $html .= '<li><button type="button" class="ojp-button ojp-button--plain" data-rating-open="'.$index.'" aria-controls="research-rating-'.$index.'" aria-pressed="'.($index === 0 ? 'true' : 'false').'">답안 '.$this->e($task['blind_id']).'</button></li>';
        }
        $html .= '</ol></aside><div class="ojp-workspace__main ojr-rating-cases">';
        $labels = ['understanding' => '문제 이해', 'design' => '해결 절차', 'implementation' => '코드 구현', 'explanation' => '수정 및 설명'];
        foreach ($tasks as $index => $task) {
            $html .= '<article id="research-rating-'.$index.'" class="ojr-rating-case" data-rating-case="'.$index.'" aria-labelledby="research-rating-title-'.$index.'"><section class="ojr-rating-evidence"><header class="ojp-workspace__section-heading"><h2 id="research-rating-title-'.$index.'">답안 '.$this->e($task['blind_id']).'</h2><p>가림 처리된 제출 원문</p></header><section><h3>공통 과제</h3><p>'.nl2br($this->e($task['prompt'])).'</p></section><section><h3>제출 코드</h3><pre class="ojp-code-block">'.$this->e($task['code']).'</pre></section><section><h3>학생 설명</h3><p>'.nl2br($this->e($task['explanation'])).'</p></section></section><aside class="ojp-workspace__inspector ojr-rating-rubric"><h2>루브릭 채점</h2><p>미입력과 0점을 구분합니다. 각 항목은 0.5점 단위로 입력하세요.</p>'
                .$this->form('rate', ['id' => $task['study_id'], 'revision' => 0]).'<input type="hidden" name="blind_id" value="'.$this->e($task['blind_id']).'">';
            foreach (ResearchProtocol::RUBRIC as $key => $max) {
                $html .= '<label class="ojr-field">'.$labels[$key].'<span class="ojp-field-help">0~'.$max.'점 · 0.5점 단위</span><input class="ojp-input" type="number" name="'.$key.'" min="0" max="'.$max.'" step="0.5" required></label>';
            }
            $html .= '<footer class="ojp-workspace__footer"><p data-rating-draft-status role="status">저장 전 · 다른 답안과 점수를 공유하지 않습니다.</p><p>독립 점수 저장 후 다시 수정할 수 없습니다.</p>'.$this->button('독립 점수 저장').'</footer></form></aside></article>';
        }
        return $html.'</div></div>';
    }

    private function form(string $operation, ?array $study = null): string
    {
        return '<form class="ojp-form-stack"'.($operation !== 'export' ? ' data-ojp-native-form' : '').' method="post" action="' . $this->e($this->urls->actionUrl()) . '">' . $this->security->hiddenFields('oj_research_command')
            . ($operation !== 'export' ? '<span data-ojp-form-status role="status" aria-live="polite"></span>' : '')
            . '<input type="hidden" name="operation" value="' . $this->e($operation) . '">'
            . ($study !== null ? '<input type="hidden" name="study_id" value="' . (int) $study['id'] . '"><input type="hidden" name="revision" value="' . (int) $study['revision'] . '">' : '');
    }
    private function field(string $label, string $name, string $value = '', bool $required = false, string $type = 'text'): string
    {
        return '<label class="ojr-field"><span>' . $this->e($label) . ($required ? ' · 필수' : '') . '</span><input class="ojp-input" type="' . $type . '" name="' . $name . '" value="' . $this->e($value) . '"' . ($required ? ' required' : '') . '></label>';
    }
    private function textarea(string $label, string $name, string $value, int $rows): string
    {
        return '<label class="ojr-field"><span>' . $this->e($label) . ' · 필수</span><textarea class="ojp-textarea" name="' . $name . '" rows="' . $rows . '" required>' . $this->e($value) . '</textarea></label>';
    }
    private function table(array $headings, string $rows): string
    {
        return '<div class="ojp-table-wrap"><table class="ojp-table"><thead><tr>' . implode('', array_map(fn ($h) => '<th>' . $this->e($h) . '</th>', $headings))
            . '</tr></thead><tbody>' . ($rows !== '' ? $rows : '<tr><td colspan="' . count($headings) . '">표시할 자료가 없습니다.</td></tr>') . '</tbody></table></div>';
    }
    private function button(string $label): string { return '<button class="ojp-button ojp-button--primary" type="submit">' . $this->e($label) . '</button>'; }
    private function e(string $s): string { return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
}
