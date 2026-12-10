<?php
declare(strict_types=1);
namespace CodingPanda\OjResearch\Presentation;

use CodingPanda\OjResearch\Application\{ResearchService,PilotService};
use CodingPanda\OjResearch\Domain\{ClassroomProtocol as C,ClassroomReport as R,PilotProtocol as P,PilotDesign,PilotReport};
use CodingPanda\OjPlatform\Modules\AccessRouter\Contract\{ActionUrlProvider,ActionSecurity};

final class ClassroomPages
{
    public function __construct(private readonly ResearchService $research,private readonly PilotService $pilot,
        private readonly ActionUrlProvider $urls,private readonly ActionSecurity $security) {}

    public function index(int $actor):string
    {
        $studies = $this->research->listFor($actor);
        $groups = $this->research->managedGroups($actor);
        $h = ResearchWorkbar::render('그룹별 수업', '담당 그룹 '.count($groups).'개', '', $groups === [] ? '' : '<a class="ojp-button ojp-button--primary" href="/oj-console/research/new">수업 만들기</a>');
        if ($groups === []) {
            return $h.'<section class="ojp-empty-state"><h2>먼저 그룹을 만들어 주세요</h2><p>관리하는 그룹에 수업과 학생을 연결합니다.</p><a class="ojp-button" href="/oj-console/groups">그룹 관리</a></section>';
        }
        $h .= '<div class="ojp-workspace__body ojr-classroom-index"><aside class="ojp-workspace__sidebar"><h2>담당 그룹</h2><nav class="ojp-navigation-list" aria-label="그룹별 수업 목록">';
        foreach ($groups as $id => $name) { $h .= '<a class="ojp-navigation-item" href="#research-group-'.$id.'">'.$this->e($name).'</a>'; }
        $h .= '</nav><section class="ojr-study-modes ojp-navigation-list"><h3>다른 연구 방식</h3><a class="ojp-navigation-item" href="/oj-console/research/new?advanced=1">평가·배정을 직접 진행하는 시범 연구</a><a class="ojp-navigation-item" href="/oj-console/research?legacy=1">독립 채점 연구</a></section></aside><div class="ojp-workspace__main">';
        foreach ($groups as $id => $name) {
            $items = array_filter($studies, static fn($s) => in_array($id, $s['data']['protocol']['groups'], true));
            $h .= '<section class="ojp-workspace__section ojp-classroom-group" id="research-group-'.$id.'"><header class="ojp-workspace__section-heading"><h2>'.$this->e($name).'</h2><a class="ojp-action-link" href="/oj-console/research/new?group_id='.$id.'">이 그룹에 수업 만들기</a></header>';
            if ($items === []) { $h .= '<p class="ojp-empty-state">아직 연결한 수업이 없습니다.</p>'; }
            else {
                $h .= '<div class="ojp-table-wrap" tabindex="0" role="region" aria-label="'.$this->e($name).' 수업"><table class="ojp-table"><thead><tr><th scope="col">수업</th><th scope="col">진행 단계</th><th scope="col">진행 차시</th><th scope="col">대상 범위</th></tr></thead><tbody>';
                foreach ($items as $s) {
                    $phase = C::is($s) ? C::phase($s) : (P::PHASES[$s['status']] ?? $s['status']);
                    $h .= '<tr class="ojp-classroom-session"><td><a class="ojp-table-title" href="/oj-console/research/'.$s['id'].'">'.$this->e($s['title']).'</a></td><td><span class="ojp-badge">'.$this->e($phase).'</span></td><td>'.$s['data']['lesson'].'차시</td><td>'.count($s['data']['protocol']['groups']).'개 그룹</td></tr>';
                }
                $h .= '</tbody></table></div>';
            }
            $h .= '</section>';
        }
        return $h.'</div></div>';
    }

    public function edit(int $actor,?array $s=null,int $groupId=0,bool $withBar=true):string
    {
        $groups = $this->research->managedGroups($actor);
        if ($groups === []) { return ResearchWorkbar::render('수업 만들기', '', '/oj-console/research').'<section class="ojp-empty-state"><h2>관리하는 그룹이 필요합니다</h2><a class="ojp-action-link" href="/oj-console/groups">그룹 관리</a></section>'; }
        $p = $s['data']['protocol'] ?? P::validate(['title'=>'수준별 AI 피드백 수업','design'=>'adaptation','groups'=>[array_key_first($groups)],'lessons_count'=>6]);
        if ($s === null) { $p['groups'] = isset($groups[$groupId]) ? [$groupId] : []; $p['before_items'] = C::BEFORE; $p['survey_items'] = C::AFTER; }
        $setup = \CodingPanda\OjResearch\Domain\ClassroomSettings::forForm($p, $s === null);
        $p['notes'] = $setup['notes'];
        foreach (['A','B'] as $arm) { $p['arms'][$arm]['conditions'] = $setup['arm_conditions'][$arm]; }
        $back = $s ? '/oj-console/research/'.$s['id'] : '/oj-console/research';
        $h = $withBar ? ResearchWorkbar::render($s ? $s['title'] : '수업 만들기', '수업과 비교 조건 설정', '/oj-console/research') : '';
        $h .= '<div class="ojp-workspace__body"><div class="ojp-workspace__main ojr-form">'.$this->form('pilot.classroom.save', $s, 'ojr-settings').'<input type="hidden" name="guided_settings" value="1">';
        $h .= '<section class="ojp-workspace__section"><h2>수업과 참여 범위</h2>'.$this->field('수업 이름', 'title', $p['title']).'<fieldset class="ojp-classroom-fieldset"><legend>대상 그룹 · 여러 그룹 선택 가능</legend><div class="ojp-research-choices">';
        foreach ($groups as $id => $name) { $h .= '<label><input class="ojp-input" type="checkbox" name="groups[]" value="'.$id.'"'.(in_array($id, $p['groups'], true) ? ' checked' : '').'>'.$this->e($name).'</label>'; }
        $h .= '</div></fieldset>'.$this->field('수업 문제 번호 · 쉼표로 구분', 'practice', implode(', ', $p['practice'])).$this->field('수업 차시 수', 'lessons_count', $p['lessons_count'], 'number').$this->field('문제별 풀이 제한 (분)', 'minutes', $p['arms']['A']['minutes'], 'number').'</section>';
        $comparison = match ($p['design']) { 'adaptation' => 'B는 공통 AI 피드백입니다. 수준에 맞춘 설명의 추가 효과를 살펴봅니다.', 'feedback' => 'B는 AI 없는 기존 수업입니다. 수준별 AI를 포함한 수업의 차이를 살펴봅니다.', default => '두 집단 조건을 세부 설정에서 직접 선택합니다.' };
        $h .= '<section class="ojp-workspace__section" data-oj-classroom-design><h2>어떤 차이를 확인할까요?</h2>'.$this->select('두 집단의 비교 조건', 'design', PilotDesign::LABELS, $p['design']).'<dl class="ojr-comparison"><div><dt>A · 실험집단</dt><dd>기본값은 기존 학생 수준에 맞는 AI 피드백입니다.</dd></div><div><dt>B · 비교 수업</dt><dd data-oj-classroom-comparison>'.$this->e($comparison).'</dd></div></dl><p class="ojp-field-help">기본 배정은 기존 수준별 층화 배정입니다. 수업 시작을 누르면 두 집단을 자동 구성합니다.</p></section>';
        $h .= '<section class="ojp-workspace__section"><h2>시작·종료 설문</h2><p>시작 '.count($p['before_items']).'문항 · 종료 '.count($p['survey_items']).'문항과 자유 의견. 해당 없음과 무응답은 점수에서 제외하고 따로 표시합니다.</p>';
        $h .= $this->area('시작 설문 · 한 줄에 한 문항', 'before_items', implode("\n", $p['before_items'])).$this->area('종료 설문 · 한 줄에 한 문항', 'survey_items', implode("\n", $p['survey_items'])).$this->select('설문 응답 척도', 'survey_max', array_combine(range(2,10), array_map(static fn($n) => $n.'점 척도', range(2,10))), $p['survey_max']);
        $h .= '<p class="ojp-field-help">현장용 초안이므로 전문가 검토와 학생의 문장 이해 확인이 필요합니다. 자기평가를 실제 성취 점수로 해석하지 않습니다. AI 미사용·미열람은 해당 없음으로 응답합니다. 기존 저장 설문은 자동 교체하지 않습니다.</p></section>';
        $h .= ClassroomSettingsFields::consent($setup);
        $h .= '<section class="ojp-workspace__section"><h2>수업 맥락·보고서 설명</h2>'.ClassroomSettingsFields::context($setup).'</section>';
        $h .= '<details class="ojr-settings-details"><summary>세부 배정·AI·성취·분석 조건</summary><section class="ojp-workspace__section"><h3>학생 배정과 AI 범위</h3>'.$this->select('학생 배정', 'allocation', ['stratified'=>'기존 수준별 층화 배정','random'=>'학생 무작위 배정','class'=>'그룹 단위 배정 (2그룹 이상)'], $p['allocation']).$this->select('피드백에서 참조할 수준', 'level_timing', ['baseline'=>'시작 시 저장한 기존 수준','current'=>'요청 시점의 기존 수준'], $p['level_timing']).$this->field('학생·활동별 AI 제출 한도 (0: 무제한)', 'request_limit', $p['request_limit'], 'number').'<p class="ojp-field-help">한도는 피드백을 생성한 서로 다른 제출 수입니다. 활성 수준별 지침과 AI 연결은 등록 시 고정됩니다.</p></section>';
        foreach (['A','B'] as $arm) {
            $a = $p['arms'][$arm];
            $h .= '<section class="ojp-workspace__section"><h3>'.$arm.' 집단 조건</h3>'.$this->field('집단 이름', 'arm_'.$arm.'_name', $a['name']).$this->select('목표 인원 비율', 'arm_'.$arm.'_weight', array_combine(range(1,10), range(1,10)), $a['weight']).$this->field('문제별 시간 · 직접 설계에서 적용', 'arm_'.$arm.'_minutes', $a['minutes'], 'number').$this->select('AI · 직접 설계에서 적용', 'arm_'.$arm.'_ai', P::AI, $a['ai']).$this->select('문제 제공 · 직접 설계에서 적용', 'arm_'.$arm.'_recommendation', P::REC, $a['recommendation']).$this->area('추가 조건 · 선택 (두 집단이 다르면 직접 설계)', 'arm_'.$arm.'_conditions', $a['conditions']).'</section>';
        }
        $h .= '<p class="ojp-field-help" data-oj-research-ratio role="status">목표 인원 비율 A:B = '.$p['arms']['A']['weight'].':'.$p['arms']['B']['weight'].'</p><p class="ojp-field-help">1:1은 비슷한 인원, 2:1은 A에 B의 약 두 배를 배정하려는 목표입니다. 수준별 소수 인원이나 그룹 단위 배정에서는 실제 비율이 달라질 수 있습니다. 점수·수준·AI 한도는 바뀌지 않습니다.</p>';
        $h .= '<section class="ojp-workspace__section"><h3>공통 AI 지침</h3>'.$this->area('공통 AI용 실제 프롬프트', 'common_instructions', $p['common_instructions']).'<p class="ojp-field-help">공통 AI를 선택한 집단·활동에만 전달합니다. 수준별 AI는 등록 시 보관한 기존 지침을 사용하고 AI 없음에서는 요청하지 않습니다. 등록 후 연구 조건과 함께 고정됩니다.</p></section>';
        $h .= '<section class="ojp-workspace__section"><h3>별도 성취 과제 · 선택</h3><p>시작·마무리 과제를 모두 지정하면 독립 성취 변화를 살펴볼 수 있습니다. 생략하면 수업 중 수행과 설문만 정리합니다.</p>'.$this->field('시작 과제 번호', 'pretest', implode(', ', $p['pretest'])).$this->field('마무리 과제 번호', 'posttest', implode(', ', $p['posttest'])).$this->field('과제별 제한 (분)', 'test_minutes', $p['test_minutes'], 'number').$this->select('과제 채점', 'scoring', ['ac'=>'정답 문항 비율','pass_rate'=>'테스트 통과 비율'], $p['scoring']).$this->select('풀이 시간', 'pause_time', ['exclude'=>'일시 중단 제외','include'=>'일시 중단 포함'], $p['pause_time']).'</section>';
        $h .= '<section class="ojp-workspace__section"><h3>평가 지원·분석 조건</h3>';
        foreach (['pretest'=>'시작','posttest'=>'마무리'] as $phase => $label) { foreach (['A','B'] as $arm) { $h .= $this->select($label.' '.$arm.' AI · 직접 설계에서 적용', 'support_'.$phase.'_'.$arm, P::AI, $p['support'][$phase][$arm]); } }
        $h .= $this->select('별도 평가 오류율 기준', 'errors', ['first'=>'최초 유효 제출','all'=>'모든 유효 제출'], $p['errors']).$this->select('별도 성취 분석의 표준오차', 'covariance', ['auto'=>'학급 구조에 따라 자동','hc3'=>'학생 단위 HC3','cluster'=>'학급 보정 CR1'], $p['covariance']).'</section></details>';
        return $h.'<footer class="ojp-workspace__footer"><a class="ojp-button" href="'.$this->e($back).'">취소</a>'.ResearchWorkbar::save('ojr-settings','설정 저장 · 학생 확인').'</footer></form></div></div>';
    }

    public function show(int $actor,array $s):string
    {
        $id = $s['id']; $p = $s['data']['protocol'];
        $people = $this->research->participants($actor, $id); $roster = $this->research->roster($actor, $id);
        $groups = $this->research->managedGroups($actor);
        $r = R::build($s, $people, $this->pilot->reportRecords($actor, $id)); $t = $r['total'];
        $h = ResearchWorkbar::study($s, C::phase($s), 'overview');
        $h .= ResearchWorkbar::archiveControls($this->research,$this->urls,$this->security,$actor,$s);
        $h .= '<div class="ojp-workspace__body ojr-classroom-operation"><div class="ojp-workspace__main"><section class="ojp-workspace__section ojp-research-next"><p class="ojp-eyebrow">지금 할 일</p>';
        if ($s['status'] === 'draft') {
            $h .= '<h2>동의를 확인한 학생에게 설문을 열어 주세요</h2><p>기존 수준과 AI 설정을 보관합니다. 등록 후에는 수업 조건이 고정됩니다.</p>'.$this->form('pilot.enroll', $s);
            foreach ($p['groups'] as $gid) {
                $h .= '<fieldset class="ojp-classroom-fieldset"><legend>'.$this->e($groups[$gid] ?? '그룹').'</legend><div class="ojp-research-choices">';
                foreach ($roster as $member) { if ($member['group_id'] === $gid) { $h .= '<label><input class="ojp-input" type="checkbox" name="participants[]" value="'.$member['user_id'].'">'.$this->e($member['name']).'</label>'; } }
                $h .= '</div></fieldset>';
            }
            $h .= '<label><input class="ojp-input" type="checkbox" name="consent_confirmed" value="1" required> 선택 학생의 참여·자료 수집 동의를 확인했습니다.</label><footer class="ojp-workspace__footer">'.$this->button('시작 설문 열기').'</footer></form>';
        } else {
            $h .= '<h2>'.$this->e(C::phase($s)).'</h2>';
            $next = C::next($s);
            if($next&&$next[0]==='archived')$next[1]='수업 종료·익명화 보관';
            if ($next) {
                $h .= '<p>'.($s['status'] === 'baseline' ? '시작 설문 '.$t['before_responded'].' / '.$t['n'].'명 응답. 미응답은 결측으로 남기고 진행할 수 있습니다.' : '현재 활동을 마치면 다음 단계로 진행하세요. 제출 판정과 설문은 결과 화면에 반영됩니다.').'</p>'.$this->form('pilot.transition', $s).'<input type="hidden" name="next_phase" value="'.$next[0].'">'.$this->button($next[1]).'</form>';
            } elseif ($s['status'] === 'completed') {
                $h .= '<p>종료 설문 '.$t['after_responded'].' / '.$t['n'].'명 응답. 학생에게 종료 설문을 안내하고 결과를 확인하세요.</p>';
            } elseif ($s['status'] === 'paused') {
                $h .= $this->form('pilot.transition', $s).'<input type="hidden" name="next_phase" value="'.$this->e($s['data']['resume_phase']).'">'.$this->field('재개 사유', 'reason', '').$this->button('수업 재개').'</form>';
            } else { $h .= '<p>수업 기록과 보고서를 확인할 수 있습니다.</p>'; }
            $h .= '<p class="ojp-field-help">학생 참여 주소 <a href="/research">/research</a>에서 설문 응답과 풀이를 시작합니다.</p>';
        }
        $h .= '</section><section class="ojp-workspace__section ojp-research-card"><header class="ojp-workspace__section-heading"><h2>그룹별 진행</h2><p>참여 '.$t['n'].'명 · '.$s['data']['lesson'].' / '.$p['lessons_count'].'차시</p></header><div class="ojp-table-wrap" tabindex="0" role="region" aria-label="그룹별 수업 진행"><table class="ojp-table"><thead><tr><th scope="col">그룹</th><th scope="col">참여</th><th scope="col">시작 / 종료 설문</th><th scope="col">학습 단위</th><th scope="col">제출 / 채점 대기</th><th scope="col">집단 구성</th></tr></thead><tbody>';
        foreach ($p['groups'] as $gid) {
            $g = $r['groups'][R::groupCode($s, $gid)];
            $h .= '<tr><th scope="row">'.$this->e($groups[$gid] ?? '그룹').'</th><td>'.$g['n'].'명</td><td>'.$g['before_responded'].' / '.$g['after_responded'].'명</td><td>해결 '.$g['solved_units'].' / 시도 '.$g['attempted_units'].'</td><td>'.$g['submissions'].' / '.$g['pending'].'건</td><td>';
            foreach (['A','B'] as $arm) {
                $count = count(array_filter($people, static fn($member) => $member['group_id'] === $gid && $member['arm'] === $arm && $member['consent'] === 'granted'));
                $h .= '<p><span class="ojp-badge">'.$arm.' · '.$count.'명</span> '.$this->e($p['arms'][$arm]['name']).' · '.$this->e(P::AI[$p['arms'][$arm]['ai']]).'</p>';
            }
            $h .= '</td></tr>';
        }
        $h .= '</tbody></table></div></section>';
        if ($s['status'] !== 'draft') { $h .= $this->resultCards($r); }
        $h .= '</div><aside class="ojp-workspace__inspector ojr-operation-tools"><section class="ojp-workspace__section"><h2>수업 자료와 대상</h2><nav class="ojp-navigation-list"><a class="ojp-navigation-item" href="?tab=materials">문제 자료 준비</a><a class="ojp-navigation-item" href="?tab=students">학생별 참여·배정 확인</a><a class="ojp-navigation-item" href="/oj-console/research/'.$id.'/report">보고서·첨부자료</a><a class="ojp-navigation-item" href="?tab=settings">수업 조건 확인</a></nav></section>';
        if (!in_array($s['status'], ['draft','archived','cancelled'], true)) {
            $options = ['' => '학생 선택'];
            foreach ($people as $member) { if ($member['consent'] === 'granted') { $options[$member['id']] = $roster[$member['user_id']]['name'] ?? $member['pseudonym']; } }
            $h .= '<section class="ojp-workspace__section"><details data-oj-research-modal><summary>교사 관찰 남기기 · 선택</summary><p>관찰한 내용만 기록하세요. 기존 학생 수준은 변경되지 않습니다.</p>'.$this->form('pilot.classroom.observation', $s).'<input type="hidden" name="request_id" value="'.bin2hex(random_bytes(16)).'">'.$this->select('관찰한 학생', 'participant_id', $options, '');
            foreach (['level_match'=>['초기 수준과 실제 수행',['unobserved','matches','higher','lower']], 'teacher_help'=>['교사 도움',['unobserved','none','some','much']], 'feedback_use'=>['피드백 활용',['unobserved','understood','difficult','unused']], 'issue'=>['운영 문제',['unobserved','none','ai_delay','ai_error','submission','other']]] as $key => [$label, $keys]) {
                $h .= $this->select($label, $key, array_combine($keys, array_map(R::observationLabel(...), $keys)), 'unobserved');
            }
            $h .= $this->area('구체적인 장면·교사 도움·반복 연습 등', 'note', '').$this->button('관찰 저장').'</form></details></section>';
        }
        $h .= '<section class="ojp-workspace__section"><h2>운영 관리</h2>';
        if (in_array($s['status'], ['completed','cancelled'], true)) {
            $h .= '<p>보관하면 학생 설문 입력이 닫히고 결과가 고정됩니다. 대기 중인 채점은 완료 후 보관하세요.</p>'.$this->form('pilot.transition', $s).'<input type="hidden" name="next_phase" value="archived">'.$this->button('수업 보관').'</form>';
        } elseif (!in_array($s['status'], ['archived','paused'], true)) {
            $h .= '<details><summary>일시 중단·수업 중단</summary>'.$this->form('pilot.transition', $s).$this->select('운영 상태', 'next_phase', in_array($s['status'], P::ACTIVE, true) ? ['paused'=>'일시 중단','cancelled'=>'수업 중단'] : ['cancelled'=>'수업 중단'], 'cancelled').$this->field('변경 사유', 'reason', '').$this->button('상태 변경').'</form></details>';
        } else { $h .= '<p>현재 '.$this->e(C::phase($s)).' 상태입니다.</p>'; }
        return $h.'</section></aside></div>';
    }

    public function report(int $actor,array $s,string $document='',bool $fragment=false):string
    {
        $r=R::build($s,$this->research->participants($actor,$s['id']),$this->pilot->reportRecords($actor,$s['id']));
        $pages=new ClassroomDocumentPages($this->urls,$this->security);
        if($document!==''){return $pages->document($s,$r,$document,$fragment);}
        return ResearchWorkbar::study($s,C::phase($s),'report').$this->resultCards($r).$pages->library($s);
    }

    public function learner(int $actor,array $ctx):string
    {
        $s = $ctx['study']; $person = $ctx['participant']; $p = $s['data']['protocol'];
        $h = ResearchWorkbar::render($s['title'], C::phase($s).($s['data']['lesson'] ? ' · '.$s['data']['lesson'].'차시' : '')).ResearchWorkbar::consent();
        if (in_array($s['status'], ['baseline','completed'], true)) {
            $stage = $s['status'] === 'baseline' ? 'before' : 'after'; $saved = false;
            foreach ($this->pilot->learnerRecords($actor) as $entry) { if ($entry['kind'] === 'classroom.survey' && $entry['data']['stage'] === $stage) { $saved = true; } }
            if ($saved) { return $h.'<section class="ojp-empty-state"><h2>설문 응답을 저장했어요</h2><p>'.($stage === 'before' ? '선생님의 수업 시작 안내를 기다려 주세요. 새로고침하면 현재 활동을 확인할 수 있어요.' : '수업에 참여해 주셔서 감사합니다.').'</p></section>'; }
            $h .= '<div class="ojp-workspace__body"><section class="ojp-workspace__main ojr-form"><h2>'.($stage === 'before' ? '수업 전에 알려 주세요' : '이번 수업은 어땠나요?').'</h2><p>'.$this->e(C::surveyGuidance($stage)).'</p><p class="ojp-field-help">응답은 한 번 저장합니다. 해당 없음과 판단 어려움을 구분해 선택하세요.</p>'.$this->form('pilot.classroom.survey', $s).'<input type="hidden" name="survey_stage" value="'.$stage.'">';
            $options = ['' => '선택하세요'] + C::scaleOptions($p['survey_max']); $options['na'] = '해당 없음 / 판단 어려움';
            foreach ($stage === 'before' ? $p['before_items'] : $p['survey_items'] as $index => $item) { $h .= $this->select(($index + 1).'. '.$item, 'answer_'.$index, $options, '', true); }
            return $h.$this->area('더 하고 싶은 말 (선택) · 이름 등 개인 정보는 쓰지 마세요', 'comment', '').'<footer class="ojp-workspace__footer">'.$this->button('설문 저장').'</footer></form></section></div>';
        }
        if (!in_array($s['status'], P::ACTIVE, true)) { return $h.'<section class="ojp-empty-state"><h2>선생님의 안내를 기다려 주세요</h2><p>활동이 시작되면 여기에 문제가 표시됩니다.</p></section>'; }
        $ids = $this->pilot->problemIds($s); $ordered = $this->pilot->recommendationIds($actor);
        if ($ordered !== null && $ordered !== []) { $ids = $ordered; }
        $catalog = $this->pilot->catalog($actor, $ids); $sessions = $this->pilot->sessions($s, $person); $finished = $this->pilot->assessmentFinished($s, $person);
        $h .= '<div class="ojp-workspace__toolbar"><p>'.($this->pilot->aiMode($s, $person) === 'off' ? '이번 활동은 AI 도움 없이 진행합니다.' : '이번 활동에서는 제출 후 AI 피드백을 받을 수 있습니다.').'</p></div><div class="ojp-workspace__body"><section class="ojp-workspace__main"><h2>이번 활동의 문제</h2><p>풀이 시작을 누르면 OJ 문제 화면으로 이동합니다. 문제를 바꾸거나 잠시 멈출 때는 이 화면을 이용하세요.</p><ol class="ojr-student-problems">';
        foreach (array_values($ids) as $index => $id) {
            $session = $sessions[$this->pilot->activityKey($s).':'.$id] ?? null;
            $running = $session !== null && $session['running_at'] !== null;
            $h .= '<li class="ojr-student-problem"><div><span class="ojp-badge">'.($finished ? '과제 완료' : ($running ? '풀이 중' : '준비')).'</span><h3>#'.$id.' '.$this->e($catalog[$id]['title'] ?? '문제').'</h3></div><div class="ojp-workspace__actions">';
            if (!$finished) {
                $h .= $this->form('pilot.timer', $s).'<input type="hidden" name="problem_id" value="'.$id.'"><input type="hidden" name="timer_action" value="'.($running ? 'pause' : 'start').'"><button class="ojp-button'.(!$running && $index === 0 ? ' ojp-button--primary' : '').'" type="submit">'.($running ? '일시 중단' : ($session ? '이어서 풀기' : '풀이 시작')).'</button></form>';
                if ($running) { $h .= '<a class="ojp-button ojp-button--primary" href="/problems/'.$id.'">문제 화면으로</a>'; }
            }
            $h .= '</div></li>';
        }
        $h .= '</ol>';
        if (in_array($s['status'], ['pretest','posttest'], true) && !$finished) {
            $h .= '<section class="ojp-workspace__section"><h2>과제를 모두 마쳤나요?</h2><p>완료 확인 후에는 이 과제를 다시 제출할 수 없습니다. 미시도 문제는 0점으로 계산됩니다.</p>'.$this->form('pilot.finish', $s).'<footer class="ojp-workspace__footer">'.$this->button('과제 완료 확인').'</footer></form></section>';
        }
        return $h.'</section></div>';
    }

    private function resultCards(array $r):string
    {
        $t = $r['total'];
        return '<section class="ojp-workspace__section ojp-classroom-results"><h2>지금까지 모인 결과</h2><dl class="ojr-result-summary"><div><dt>시스템 작동</dt><dd>AI 생성 '.$t['feedback_generated'].'건 · 전달 '.$t['feedback_delivered'].'건 · 채점 대기 '.$t['pending'].'건</dd><dd class="ojp-field-help">전달 기록은 실제 읽기·이해를 뜻하지 않습니다.</dd></div><div><dt>학생 경험</dt><dd>종료 설문 '.$t['after_responded'].' / '.$t['n'].'명</dd><dd class="ojp-field-help">이해도와 만족도는 문항별로 정리하며 무응답과 해당 없음을 구분합니다.</dd></div><div><dt>학습 수행</dt><dd>해결 '.$t['solved_units'].' / 시도 '.$t['attempted_units'].'단위 · 재제출 '.$t['resubmissions'].'회 · 해결 평균 '.PilotReport::number($t['solve_seconds']).'초</dd><dd class="ojp-field-help">학생×차시×문제 기준. 인과적 학습 효과로 단정하지 않습니다.</dd></div></dl></section>';
    }
    private function stat(string $label,string $value):string {return '<div><span>'.$this->e($label).'</span><strong>'.$this->e($value).'</strong></div>';}
    private function form(string $op,?array $s=null,string $id=''):string {return '<form'.($id!==''?' id="'.$id.'"':'').' class="ojp-form-stack" data-ojp-native-form method="post" action="'.$this->e($this->urls->actionUrl()).'">'.$this->security->hiddenFields('oj_research_command').'<span data-ojp-form-status role="status" aria-live="polite"></span><input type="hidden" name="operation" value="'.$op.'"><input type="hidden" name="study_id" value="'.($s['id']??0).'"><input type="hidden" name="revision" value="'.($s['revision']??0).'">';}
    private function field(string $label,string $name,mixed $v,string $type='text'):string {return '<label class="ojp-research-field">'.$this->e($label).'<input class="ojp-input" name="'.$name.'" type="'.$type.'" value="'.$this->e((string)$v).'"'.($type==='number'?' min="0" step="1"':'').'></label>';}
    private function area(string $label,string $name,string $v):string {return '<label class="ojp-research-field">'.$this->e($label).'<textarea class="ojp-textarea" name="'.$name.'" rows="3">'.$this->e($v).'</textarea></label>';}
    private function select(string $label,string $name,array $options,mixed $v,bool $required=false):string {$h='<label class="ojp-research-field">'.$this->e($label).'<select class="ojp-select" name="'.$name.'"'.($required?' required':'').'>';foreach($options as$key=>$text){$h.='<option value="'.$this->e((string)$key).'"'.((string)$key===(string)$v?' selected':'').'>'.$this->e((string)$text).'</option>';}return $h.'</select></label>';}
    private function button(string $label):string {return '<button class="ojp-button ojp-button--primary" type="submit">'.$this->e($label).'</button>';}
    private function e(string $v):string {return htmlspecialchars($v,ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
}
