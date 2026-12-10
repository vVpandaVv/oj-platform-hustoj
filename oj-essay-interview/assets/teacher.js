(() => {
    'use strict';

    // pdf.js ships with this addon and is imported only when a teacher opens a PDF.
    const PDF_BASE = document.currentScript ? new URL('vendor/pdfjs/', document.currentScript.src).href : null;

    const STEPS = [
        ['goals', '평가 기준'], ['design', '활동 설계'], ['review', '검토'], ['deploy', '배포'],
        ['submissions', '제출 현황'], ['grading', '평가'], ['report', '보고서'],
    ];
    const STEP_LABEL = {...Object.fromEntries(STEPS), overview:'개요', content:'학습 내용', progress:'진행·마감 관리', release:'결과 공개', teacherReport:'배포 보고서', history:'배포별 응시 이력'};
    // D-015: 결과 공개 is the report phase's primary action, not a phase of its own.
    // D-017: the group-level teacher report (배포 보고서) is a secondary view of the report phase.
    const PARENT_STEP = {content:'goals',progress:'submissions',history:'submissions',release:'report',teacherReport:'report'};
    const LEVEL = {draft: 0, content_confirmed: 1, criteria_confirmed: 2, design_approved: 3, deployed: 4};
    const REQUIRES = {overview: 0, content: 0, goals: 1, design: 2, review: 2, deploy: 3, submissions: 4, history:4, progress: 4, grading: 4, report: 4, release: 4, teacherReport: 4};
    const STATUS = {draft: '작성 중', content_confirmed: '학습 내용 확정', criteria_confirmed: '기준 확정', design_approved: '설계 승인', deployed: '배포됨'};
    const KINDS = {concept: '개념', principle: '원리·인과', process: '과정', example: '사례', term: '용어', misconception: '흔한 오개념'};
    const SESSION = {assigned: '시작 전', missed: '미응시', active: '응시 중', pending: '처리 대기', processing: 'AI 처리 중', graded: '응시 완료'};
    const RELEASE = {none: '', proposed: 'AI 제안', saved: '저장됨', published: '공개됨', stale: '재공개 필요'};
    const FLAGS = {deadline: '마감 종료', time_limit: '응시 시간 종료', short: '짧은 응시', signals: '응시 신호', evidence: '근거 부족', support: '단서 반영 감점', offtask: '무관한 응답', grade_review: '채점 근거 확인', teacher_stop: '교사 종료'};
    const RESPONSES = {correct: '정확한 이해', no_reason: '근거 부족', partial: '부분적 이해', misconception: '오개념', no_prior: '아직 설명하지 못함', unclear: '응답 불명확', slip: '단순 실수', asks_back: '질문을 되물음', off_task: '질문과 무관한 응답'};
    const QTYPES = {clarify: '명료화', assumption: '가정 탐색', evidence: '근거 탐색', perspective: '관점 탐색', consequence: '결과·영향 탐색', meta: '자기 점검', transfer: '전이', reconstruct: '재구성'};
    const STAGES = {explore: '사전 지식 탐색', clarify: '사고 명료화', verify: '사고 검증', conflict: '인지적 갈등', reconstruct: '지식 재구성', transfer: '전이·성찰'};
    const SUPPORTS = {1: '개방형', 2: '범위 좁히기', 3: '구체적 단서', 4: '부분 설명'};
    const SCOPES = {private: '나만', school: '학교 내부', site: '사이트 공개'};
    // D-016: the per-student feedback set, in the order every report sheet and result screen shows it.
    const FEEDBACK = [['feedback', '피드백'], ['strengths', '잘한 점'], ['nextSteps', '다음에 해볼 것'], ['overall', '종합 의견']];
    // D-017: 특기사항 writing guide (ML 실습 기준), shown next to the 특기사항 field.
    const NOTE_GUIDE = [
        '학생참여형 수업과 수업 연계 수행평가에서 교사가 관찰·평가한 내용만 기록합니다.',
        '성취기준에 따른 성취 특성, 참여 정도, 자기주도적 학습의 변화와 성장을 근거가 있는 범위에서 서술합니다.',
        '실제로 이해·수행한 내용과 학습 특성을 적습니다. 보고서의 자기 진술만으로 참여 태도나 성장을 단정하지 않습니다.',
        '명사형으로 종결합니다. 예: 설명함. 비교하여 분석함. 오류를 찾아 수정함. 문제 해결 과정이 체계적임.',
        '‘하였음’, ‘할 수 있음’을 일괄 금지하지 않습니다. 실제 관찰·평가 근거가 있어야 합니다.',
        '한글 표기를 원칙으로 하고 아라비아 숫자를 사용합니다. 총 500자 안에서 이 활동의 분량만 배정합니다.',
    ];
    const NOTE_MAX = 500;
    const NOTE_STATE = {none: '없음', draft: '초안', approved: '승인', stale: '재확인 필요'};
    const FEEDBACK_STATE = {none: '없음', draft: '초안', approved: '승인'};
    const BULK_SIZE = 100;
    const TOOL_NAME = 'OJ 논술 문답 평가';
    // Used only when the platform has no OJP.printReports (platform before 2.15.0): a print window with the same classes.
    const PRINT_CSS = '@page{size:A4;margin:14mm}body{margin:0;font-family:system-ui,sans-serif;color:black;background:white}'
        + '.ojp-report-sheet{break-after:page;page-break-after:always;break-inside:avoid-page;overflow-wrap:anywhere}'
        + '.ojp-report-sheet:last-child{break-after:auto;page-break-after:auto}'
        + '.ojp-report-sheet__head{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;padding-bottom:10px;border-bottom:2px solid black}'
        + '.ojp-report-sheet__head h2{margin:0;font-size:20px}.ojp-report-sheet__meta{margin:0;color:dimgray;font-size:12px}'
        + '.ojp-report-sheet__student{font-weight:700;font-size:17px}.ojp-report-sheet__score{display:flex;align-items:baseline;gap:8px;margin:16px 0 8px}'
        + '.ojp-report-sheet__score strong{font-size:28px}.ojp-report-sheet table{width:100%;border-collapse:collapse;margin:8px 0;font-size:14px}'
        + '.ojp-report-sheet th,.ojp-report-sheet td{padding:6px 8px;border:1px solid gray;text-align:start;vertical-align:top}'
        + '.ojp-report-sheet thead th{background:gainsboro}.ojp-report-sheet__section{margin-top:16px}.ojp-report-sheet__section h3{margin:0 0 4px;font-size:15px}'
        + '.ojp-report-sheet__section p{margin:0;white-space:pre-wrap}.ojp-report-sheet__empty{color:dimgray}'
        + '.ojp-report-sheet__foot{display:flex;justify-content:space-between;gap:12px;margin-top:20px;padding-top:8px;border-top:1px solid gray;color:dimgray;font-size:12px}';
    const SUBJECTS = ['교과 공통', '국어', '도덕', '사회', '역사', '수학', '과학', '실과', '기술·가정', '정보', '체육', '음악', '미술', '영어'];
    const TONES = {calm: '차분한 해요체', formal: '격식 있는 존댓말', friendly: '친근한 반말'};
    const EVENTS = {
        hidden: '평가 탭 숨김', visible: '평가 탭 복귀', blur: '평가 창 이탈', focus: '평가 창 복귀',
        fullscreen_exit: '전체화면 해제', fullscreen_enter: '전체화면 진입', paste: '붙여넣기',
        presence_return: '평가 화면 복귀 확인', presence_away: '평가 화면 이탈 확인',
    };

    function el(tag, className, content) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (['input','select','textarea'].includes(tag)) node.classList.add({input:'ojp-input',select:'ojp-select',textarea:'ojp-textarea'}[tag]);
        if (content !== undefined && content !== null) node.textContent = content;
        return node;
    }
    function group(className, ...children) {
        const node = el('div', className);
        node.append(...children.filter(child => child !== null && child !== undefined && child !== false));
        return node;
    }
    function button(caption, click, kind = '') {
        const node = el('button', kind === 'primary' ? 'ojp-button ojp-button--primary' : 'ojp-button', caption);
        node.type = 'button';
        if (click) node.addEventListener('click', click);
        return node;
    }
    function field(caption, control, hint) {
        const label = el('label', 'ojei-field');
        label.append(el('span', '', caption), control);
        if (hint) label.append(el('small', 'ojei-meta', hint));
        return label;
    }
    function input(value = '', max = 200) {
        const node = el('input');
        node.value = value; node.maxLength = max;
        return node;
    }
    function area(value = '', rows = 3, max = 2000) {
        const node = el('textarea');
        node.value = value; node.rows = rows; node.maxLength = max;
        return node;
    }
    function personaFields(saved = {}) {
        const subject = el('select');
        subject.setAttribute('aria-label', '교과');
        for (const label of SUBJECTS) subject.add(new Option(label, label));
        subject.add(new Option('직접 입력', 'custom'));
        const selected = saved.subject || SUBJECTS[0];
        const isCustom = !SUBJECTS.includes(selected);
        subject.value = isCustom ? 'custom' : selected;
        const custom = input(isCustom ? selected : '', 40);
        const customField = field('교과 이름', custom);
        customField.hidden = !isCustom;
        subject.addEventListener('change', () => {
            customField.hidden = subject.value !== 'custom';
            if (!customField.hidden) custom.focus();
        });
        const tone = el('select');
        tone.setAttribute('aria-label', '교사 말투');
        for (const [key, label] of Object.entries(TONES)) tone.add(new Option(label, key));
        tone.value = Object.hasOwn(TONES, saved.tone) ? saved.tone : 'calm';
        const node = group('ojei-grid-2', field('교과', subject), field('교사 말투', tone), customField);
        return {node, read: () => ({subject: subject.value === 'custom' ? custom.value.trim() : subject.value, tone: tone.value})};
    }
    function check(caption, checked) {
        const box = el('input'); box.type = 'checkbox'; box.checked = Boolean(checked);
        const label = el('label', 'ojei-check');
        label.append(box, el('span', '', caption));
        return {label, box};
    }
    function stamp(value, seconds = false) {
        const date = new Date(value);
        return isNaN(date.getTime()) ? '' : date.toLocaleString('ko-KR', {
            month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', ...(seconds ? {second: '2-digit'} : {}),
        });
    }
    const BADGE_TONE = {accent: 'info', warning: 'warning', success: 'success', danger: 'danger'};
    function badge(text, tone = '') {
        return el('span', 'ojp-badge' + (BADGE_TONE[tone] ? ' ojp-badge--' + BADGE_TONE[tone] : ''), text);
    }
    function backLabel(link, caption) {
        const arrow = el('span', '', '←'); arrow.setAttribute('aria-hidden', 'true');
        link.replaceChildren(arrow, ' ' + caption);
        return link;
    }
    function localValue(iso) {
        if (!iso) return '';
        const date = new Date(iso);
        if (isNaN(date.getTime())) return '';
        const pad = n => String(n).padStart(2, '0');
        return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate()) + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes());
    }
    function isoValue(local) {
        if (!local) return null;
        const date = new Date(local);
        return isNaN(date.getTime()) ? null : date.toISOString();
    }
    function dateInput(iso) {
        const node = el('input'); node.type = 'datetime-local'; node.value = localValue(iso);
        return node;
    }
    function ask(title, message, confirmLabel) {
        if (window.OJP && typeof window.OJP.confirm === 'function') {
            return Promise.resolve(window.OJP.confirm({title, message, confirmLabel}));
        }
        return Promise.resolve(window.confirm(title + '\n' + message));
    }
    function nextId(units) {
        let max = 0;
        for (const unit of units) max = Math.max(max, Number(String(unit.id).slice(1)) || 0);
        return 'u' + (max + 1);
    }

    function mountTeacher(root, cfg) {
        root.dataset.ojpTeacherWorkspace = 'compact';
        const base = new URL(cfg.api, location.href);
        // The platform page header comes from the server; build the same markup when it is missing.
        let header = root.querySelector('[data-ojei-header]');
        if (!header) {
            header = el('header', 'ojp-workspace__header ojei-workbar');
            header.dataset.ojeiHeader = ''; header.dataset.ojpReturn = '';
            const back = backLabel(el('a', 'ojp-button'), '평가 목록'); back.dataset.ojeiBack = ''; back.hidden = true;
            const h1 = el('h1', '', '논술 문답 평가'); h1.dataset.ojeiTitle = '';
            const tools = el('div', 'ojp-workspace__actions'); tools.dataset.ojeiActions = '';
            const status = el('span','ojp-badge'); status.dataset.ojeiState = '';
            const secondary = el('div', 'ojei-header-secondary'); secondary.dataset.ojpWorkbarSecondary = '';
            header.append(group('ojei-header-return', back, status), group('ojp-workspace__identity ojei-workbar-identity', h1), group('ojei-header-tools', tools, secondary));
        }
        const title = header.querySelector('[data-ojei-title]');
        const stateLabel = header.querySelector('[data-ojei-state]') || header.querySelector('.ojp-eyebrow');
        const backLink = header.querySelector('[data-ojei-back]');
        const actions = header.querySelector('[data-ojei-actions]');
        header.dataset.ojeiHeader = ''; header.dataset.ojpReturn = '';
        backLink.classList.remove('ojp-back-link'); backLink.classList.add('ojp-button');
        const returnRow = header.querySelector('.ojei-header-return') || group('ojei-header-return');
        const identity = title.closest('.ojp-workspace__identity') || group('ojp-workspace__identity ojei-workbar-identity');
        const toolsRow = header.querySelector('.ojei-header-tools') || group('ojei-header-tools');
        const secondarySlot = header.querySelector('[data-ojp-workbar-secondary]') || el('div'); secondarySlot.dataset.ojpWorkbarSecondary = ''; secondarySlot.classList.add('ojei-header-secondary');
        returnRow.append(backLink, stateLabel); identity.append(title); toolsRow.append(actions, secondarySlot);
        header.append(returnRow, identity, toolsRow);
        if (!header.closest('.ojp-addon-workbench')) header.dataset.ojeiStandaloneHeader = '';
        const notice = el('p', 'ojei-notice'); notice.setAttribute('role', 'status');
        const nav = el('nav', 'ojp-assessment-steps'); nav.setAttribute('aria-label', '평가 단계');
        nav.dataset.ojpTeacherPhases='v1';
        nav.hidden = true;
        const stepHint = el('p', 'ojei-meta ojei-step-hint', '학습 내용 확인 → 목표·루브릭 → 문답설계 순으로 준비합니다. 잠긴 단계를 누르면 검토 위치를 안내합니다.');
        stepHint.id = 'ojei-step-lock-hint'; stepHint.hidden = true;
        const panel = el('section', 'ojei-content ojp-workspace__main');
        const dialog = el('dialog', 'ojei-dialog');
        // D-015 T3: deployment uses the platform side sheet (right on wide screens, bottom sheet at 600px and below).
        const sheet = el('dialog', 'ojp-side-sheet ojei-deploy-sheet');
        sheet.id = 'ojei-deploy-sheet'; sheet.setAttribute('aria-labelledby', 'ojei-deploy-sheet-title');
        const workbar = header.closest('.ojp-addon-workbench') || header;
        const wrap = group('ojei-wrap ojei-console', workbar, nav, stepHint, notice, panel, dialog, sheet);
        root.replaceChildren(wrap);
        const params = new URL(location.href).searchParams;
        const startId = Number(params.get('assignment_id'));
        let listView = params.get('assessment_view') === 'archived' ? 'archived' : 'active';
        const inItem = startId > 0;
        function pageUrl(id, wanted, target = 0) {
            const url = new URL(location.href);
            url.searchParams.delete('assignment_id'); url.searchParams.delete('step'); url.searchParams.delete('target_id'); url.searchParams.delete('student');
            for (const key of ['source','evaluation','assignment']) url.searchParams.delete(key);
            if (listView === 'archived') url.searchParams.set('assessment_view', 'archived');
            else url.searchParams.delete('assessment_view');
            if (id) { url.searchParams.set('assignment_id', id); if (wanted) url.searchParams.set('step', wanted); }
            if (id && target > 0) url.searchParams.set('target_id', target);
            return url.href;
        }
        backLink.href = pageUrl();
        backLink.addEventListener('click', event => { event.preventDefault(); showList(); });
        let ticket = 0;
        let timer = null;
        let liveRefresh = null;
        const focusMemory = new Map();
        document.addEventListener('visibilitychange', () => {
            if (document.hidden) clearTimeout(timer);
            else liveRefresh?.();
        });
        window.addEventListener('focus', () => { if (!document.hidden) liveRefresh?.(); });
        let current = null;
        let step = 'content';
        let dirty = false;
        let gradingLeave = null;
        let gradingCanLeave = null, reportCanLeave = null;
        let listCache = [];
        const listFilters = {term:'',kind:'all'};
        let dialogReturn = null;
        let targetFocus = Number(params.get('target_id')) || 0;let selectedStudent=Number(params.get('student'))||0;
        let canonicalError = '';
        if (['source','evaluation','assignment'].some(key=>params.has(key))) {
            const match=/^essay\.target:([1-9][0-9]*)$/.exec(params.get('evaluation') || '');
            const target=match?Number(match[1]):0;
            if (params.get('source')!=='oj-essay-interview' || params.get('assignment')!=='essay.design:'+startId
                || !Number.isSafeInteger(target) || target<1 || !Number.isSafeInteger(selectedStudent) || selectedStudent<0
                || (params.has('target_id') && Number(params.get('target_id'))!==target)) {
                canonicalError='평가 주소의 평가·배포·학생 범위가 일치하지 않습니다. 평가 목록에서 다시 열어 주세요.';
            } else if (!params.has('target_id')) targetFocus=target;
        }
        window.addEventListener('beforeunload', event => {
            if (dirty || hasPendingWork()) { event.preventDefault(); event.returnValue = ''; }
        });

        function say(text, problem = false) {
            notice.textContent = text || '';
            notice.classList.toggle('ojei-problem', problem);
        }
        async function api(path, body, query = {}) {
            const url = new URL(base);
            if (url.searchParams.has('rest_route')) {
                url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/?$/, '/') + path);
            } else {
                url.pathname = url.pathname.replace(/\/?$/, '/') + path;
            }
            for (const [key, value] of Object.entries(query)) url.searchParams.set(key, value);
            const options = {method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin', cache: 'no-store', headers: {'X-WP-Nonce': cfg.nonce}};
            if (body !== undefined) {
                options.headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(body);
            }
            const response = await fetch(url, options);
            const data = await response.json().catch(() => null);
            if (!response.ok || data === null) {
                const error = new Error(data?.message || '서버에 연결할 수 없습니다. 잠시 후 다시 시도하세요.');
                error.http = response.status;error.status=response.status;
                throw error;
            }
            return data;
        }
        function endpoint(name) { return 'assignments/' + current.id + '/' + name; }
        function setUrl() {
            if (!window.history?.replaceState) return;
            const selectedUrl=new URL(pageUrl(current?.id, step, targetFocus));if(current&&selectedStudent>0)selectedUrl.searchParams.set('student',selectedStudent);history.replaceState(null, '', selectedUrl);
            backLink.href = pageUrl();
        }
        function begin(caption) {
            ticket++;
            gradingLeave = null;
            gradingCanLeave = null;reportCanLeave = null;
            clearTimeout(timer);
            liveRefresh = null;
            dirty = false;
            panel.removeAttribute('data-ojp-teacher-report');
            panel.dataset.ojeiView=current?step:'list';
            panel.querySelector('.ojei-common-documents')?.workflowController?.destroy();
            panel.replaceChildren(); actions.replaceChildren(); say('');
            title.textContent = caption;
            returnRow.hidden = backLink.hidden && !stateLabel.textContent.trim();
            // D-015: width comes only from the platform "넓게 보기" button (AssessmentShell), never from this addon.
            return ticket;
        }
        async function leaveOk() {
            if (gradingCanLeave && !gradingCanLeave() || reportCanLeave && !reportCanLeave()) {
                say('저장 중이거나 결과를 확인하지 못한 요청이 있습니다. 현재 학생과 입력을 유지했습니다.',true);
                return false;
            }
            const documents=panel.querySelector('.ojei-common-documents');
            if (documents?.workflowCanLeave && !documents.workflowCanLeave()) {
                say('진행 중이거나 결과가 불확실한 문서 요청을 먼저 확인하세요. 현재 학생과 요청을 유지했습니다.',true);
                return false;
            }
            if (dirty && gradingLeave) return gradingLeave();
            return !dirty || ask('저장하지 않은 변경을 버릴까요?', '저장한 내용은 그대로 남습니다. 이 화면에서 바꾼 내용만 사라집니다.', '변경 버리기');
        }
        function hasPendingWork() {
            const documents=panel.querySelector('.ojei-common-documents');
            return Boolean(gradingCanLeave&&!gradingCanLeave() || reportCanLeave&&!reportCanLeave()
                || documents?.workflowCanLeave&&!documents.workflowCanLeave());
        }
        function markDirty() { dirty = true; }
        // Only the authoring steps keep unsaved input. Search boxes and filters elsewhere never block navigation.
        panel.addEventListener('input', () => { if (current && ['content', 'goals', 'design'].includes(step) && !locked()) markDirty(); });
        function openDialog(heading, body, footer) {
            dialogReturn = document.activeElement;
            const close = button('닫기', closeDialog);
            close.className = 'ojp-button ojei-dialog-close';
            dialog.replaceChildren(group('ojei-dialog-head', el('h3', '', heading), close), group('ojei-dialog-body', body),
                ...(footer ? [group('ojei-actions ojei-dialog-foot', ...footer)] : []));
            dialog.setAttribute('aria-label', heading);
            if (typeof dialog.showModal === 'function') dialog.showModal(); else dialog.setAttribute('open', '');
            (dialog.querySelector('input, textarea, select, .ojei-dialog-body button') || close).focus();
        }
        function closeDialog() {
            if (typeof dialog.close === 'function' && dialog.open) dialog.close(); else dialog.removeAttribute('open');
        }
        dialog.addEventListener('close', () => {
            // A queued close from the previous dialog must not clear a newly opened result.
            if (dialog.open) return;
            dialog.replaceChildren();
            if (dialogReturn && document.contains(dialogReturn)) dialogReturn.focus({preventScroll: true});
            dialogReturn = null;
        });

        // ---------------- D-016: bulk approval and per-student report sheets ----------------
        // Confirmation lists the students who will be processed and those skipped (with reasons). Without the
        // platform sheet this uses the addon's own <dialog>, never window.confirm.
        function bulkAsk(title, lines, confirmLabel) {
            if (window.OJP && typeof window.OJP.confirm === 'function') {
                return Promise.resolve(window.OJP.confirm({title, message: lines.join(' '), confirmLabel}));
            }
            return new Promise(resolve => {
                let answer = false;
                const ok = button(confirmLabel, () => { answer = true; closeDialog(); }, 'primary');
                openDialog(title, group('ojei-stack', ...lines.map(line => el('p', '', line))), [button('취소', closeDialog), ok]);
                dialog.addEventListener('close', () => resolve(answer), {once: true});
            });
        }
        // Splits a selection into the students the action applies to and the skipped ones with their reasons.
        function partition(rows, reasonOf) {
            const targets = [], skipped = {};
            for (const s of rows) {
                const reason = reasonOf(s);
                if (reason) (skipped[reason] ||= []).push(s); else targets.push(s);
            }
            const skipCount = Object.values(skipped).reduce((n, list) => n + list.length, 0);
            const skipText = skipCount ? '건너뜀 ' + skipCount + '명(' + Object.entries(skipped).map(([reason, list]) => reason + ' ' + list.length + '명').join(', ') + ')' : '건너뜀 0명';
            return {targets, skipText};
        }
        // Existing per-assignment bulk endpoints, called in order with at most 100 students per request.
        async function runBulk(name, ids, extra = {}) {
            const results = [];
            const groups = new Map();
            for (const id of ids) {
                const target = targetForStudent(id);
                if (!groups.has(target)) groups.set(target, []);
                groups.get(target).push(id);
            }
            for (const [target, students] of groups) {
                for (let i = 0; i < students.length; i += BULK_SIZE) {
                    const data = await api(endpoint(name), {...extra, target, students: students.slice(i, i + BULK_SIZE)});
                    if (Array.isArray(data.results)) results.push(...data.results);
                }
            }
            return results;
        }
        function bulkReport(title, results, names) {
            const RESULT = {done: '완료', skipped: '건너뜀', failed: '실패'};
            const count = key => results.filter(r => r.result === key).length;
            const list = el('ul', 'ojei-bulk-results');
            for (const r of results) {
                const item = el('li', '', (names.get(r.studentId) || '학생 ' + r.studentId) + ' · ' + (RESULT[r.result] || r.result)
                    + (r.reason ? ' · ' + r.reason : '') + (r.result === 'done' && r.feedback === false ? ' · 피드백 미포함' : '')
                    + (r.result === 'done' && r.note === true ? ' · 특기사항 포함' : ''));
                item.dataset.result = r.result;
                list.append(item);
            }
            const summary = '완료 ' + count('done') + '명 · 건너뜀 ' + count('skipped') + '명 · 실패 ' + count('failed') + '명';
            say(title + ' · ' + summary, count('failed') > 0);
            openDialog(title + ' 결과', group('ojei-stack', el('p', 'ojei-meta', summary), list), [button('닫기', closeDialog, 'primary')]);
        }
        function sheetSection(heading, text) {
            const section = el('section', 'ojp-report-sheet__section');
            section.append(el('h3', '', heading), text && String(text).trim() ? el('p', '', text) : el('p', 'ojp-report-sheet__empty', '작성하지 않음'));
            return section;
        }
        // One student's sheet (article.ojp-report-sheet). Everything goes through textContent.
        function reportSheet(sheet, assessmentTitle, today, rubric = current.rubric) {
            const article = el('article', 'ojp-report-sheet');
            const head = el('header', 'ojp-report-sheet__head');
            head.append(group('', el('p', 'ojp-report-sheet__meta', TOOL_NAME + ' · ' + (sheet.target || '배포 대상')), el('h2', '', assessmentTitle)),
                el('div', 'ojp-report-sheet__student', sheet.name));
            const score = el('div', 'ojp-report-sheet__score');
            score.append(el('span', '', sheet.scoreApproved ? '점수' : '점수 (AI 제안)'),
                el('strong', '', sheet.total === null || sheet.total === undefined ? current.mode === 'socratic' ? '총점 미완성 · 추가 확인 필요' : '채점 전' : sheet.total + ' / ' + sheet.max));
            article.append(head, score);
            if (sheet.items.length) {
                const table = el('table');
                const row = table.createTHead().insertRow();
                for (const label of ['평가 기준', '수준', '점수']) { const th = el('th', '', label); th.scope = 'col'; row.append(th); }
                const body = table.createTBody();
                for (const item of sheet.items) {
                    const level = rubric.find(c => c.label === item.label)?.levels?.find(l => l.score === item.score);
                    const tr = body.insertRow();
                    tr.append(el('td', '', item.label), el('td', '', item.baseScoreApplied ? '시간 내 확인 부족 · 기본점수 (성취 확인 아님)' : level ? level.description : ''), el('td', '', item.score === null ? '판정 유보' : item.score + ' / ' + item.max));
                }
                article.append(table);
            }
            for (const [key, label] of FEEDBACK) article.append(sheetSection(label, sheet.summary?.[key]));
            // D-017: the teacher sheet shows 특기사항 whatever its approval; the foot states approval and publication.
            const note = sheet.note || {};
            article.append(sheetSection('특기사항', note.text));
            const published = sheet.release === 'published' ? (sheet.publishedFeedback ? '공개됨' : '공개됨(점수만)') : sheet.release === 'stale' ? '재공개 필요' : '미공개';
            const foot = el('footer', 'ojp-report-sheet__foot');
            foot.append(el('span', '', '작성일 ' + today),
                el('span', '', [sheet.scoreApproved ? '점수 승인' : '점수 미승인', sheet.feedbackApproved ? '피드백 승인' : '피드백 미승인', published,
                    note.approved ? '특기사항 승인' : '특기사항 미승인', note.published ? '특기사항 공개 포함' : '특기사항 공개 미포함'].join(' · ')));
            article.append(foot);
            return article;
        }
        // 학생별 보고서 출력: picked students, or every student with a submission or grade. One A4 page per student.
        function studentWorkSheet(entry) {
            if (window.OJP && typeof window.OJP.reportStudentWork === 'function') return window.OJP.reportStudentWork(entry);
            const article = el('article', 'ojp-report-sheet ojp-report-sheet--student-work');
            article.style.cssText = 'break-inside:auto;page-break-inside:auto;height:auto;max-height:none;overflow:visible;overflow-wrap:anywhere';
            article.append(group('ojp-report-sheet__head', el('h2', '', entry.activity + ' · 학생 작성 내용'), el('div', 'ojp-report-sheet__student', entry.student)));
            for (const item of entry.sections) {
                const section = el('section', 'ojp-report-sheet__section'); section.style.breakInside = 'auto';
                const text = el('pre', 'ojp-report-sheet__student-text', item.text);
                text.style.cssText = 'white-space:pre-wrap;overflow-wrap:anywhere;word-break:normal;font:inherit;max-height:none;overflow:visible;break-inside:auto';
                section.append(el('h3', '', item.label), text); article.append(section);
            }
            return article;
        }
        async function printSheets(ids, control, includeStudentWork = false) {
            if (control) control.disabled = true;
            const assignmentId = current.id, target = targetFocus, rubric = current.rubric;
            const printEndpoint = name => 'assignments/' + assignmentId + '/' + name;
            try {
                const data = await api(printEndpoint('report-sheets'), undefined, {target, ...(ids.length ? {students: ids.join(',')} : {})});
                if (!data.sheets.length) { say('출력할 학생 보고서가 없습니다. 제출하거나 채점한 학생이 있어야 합니다.', true); return; }
                const date = new Date(), pad = n => String(n).padStart(2, '0');
                const today = date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate());
                const sheets = [];
                for (const sheet of data.sheets) {
                    sheets.push(reportSheet(sheet, data.title, today, rubric));
                    if (includeStudentWork) {
                        const result = sheet.status === 'graded'
                            ? await api(printEndpoint('monitor'), undefined, {target, student: sheet.studentId, attempt: sheet.attempt}) : {};
                        const detail = result.detail;
                        if (detail && (detail.studentId !== sheet.studentId || detail.attempt !== sheet.attempt)) throw new Error('학생 작성 내용의 대상을 확인하지 못했습니다. 다시 조회해 주세요.');
                        const sections = (detail?.messages || []).filter(m => m.role === 'student' && typeof m.text === 'string' && m.text.trim() !== '')
                            .map((m, index) => ({label: '학생 답변 ' + (index + 1), text: m.text}));
                        if (typeof detail?.reflection === 'string' && detail.reflection.trim() !== '') sections.push({label: '학생 성찰', text: detail.reflection});
                        if (!sections.length) sections.push({label: '학생 작성 내용', text: sheet.status === 'graded' ? '저장된 학생 답변 원문이 없습니다.' : '완료된 제출의 학생 답변 원문이 없습니다.'});
                        sheets.push(studentWorkSheet({student: sheet.name, activity: data.title, sections}));
                    }
                }
                if (includeStudentWork) {
                    const latest = await api(printEndpoint('report-sheets'), undefined, {target, ...(ids.length ? {students: ids.join(',')} : {})});
                    if (latest.title !== data.title || JSON.stringify(latest.sheets) !== JSON.stringify(data.sheets)) throw new Error('보고서의 제출 또는 평가가 바뀌었습니다. 다시 조회한 뒤 출력해 주세요.');
                }
                if (current.id !== assignmentId || targetFocus !== target) throw new Error('출력할 배포본이 바뀌었습니다. 다시 조회한 뒤 출력해 주세요.');
                const title = data.title + ' · 학생별 보고서';
                if (window.OJP && typeof window.OJP.printReports === 'function') {
                    window.OJP.printReports(sheets, {title});
                } else {
                    const popup = window.open('', '_blank');
                    if (!popup) { say('인쇄 창을 열지 못했습니다. 브라우저의 팝업 차단을 해제해 주세요.', true); return; }
                    const doc = popup.document;
                    doc.open();
                    doc.write('<!doctype html><html lang="ko"><head><meta charset="utf-8"><title></title><style>' + PRINT_CSS + '</style></head><body></body></html>');
                    doc.close();
                    doc.title = title;
                    for (const sheet of sheets) doc.body.append(doc.importNode(sheet, true));
                    popup.focus(); popup.print();
                }
                say(data.sheets.length + '명의 보고서를 인쇄 화면으로 보냈습니다.');
            } catch (err) { say(err.message, true); }
            finally { if (control) control.disabled = false; }
        }
        function bulkBar(...controls) {
            const bar = el('div', 'ojp-bulk-approve');
            bar.setAttribute('role', 'toolbar'); bar.setAttribute('aria-label', '일괄 처리');
            const count = el('span', 'ojp-bulk-approve__count'); count.setAttribute('aria-live', 'polite');
            bar.append(...controls, count);
            return {bar, count};
        }

        // ---------------- List ----------------
        function labelArchiveButton(control, archived) {
            control.textContent = archived ? '복원' : '평가 보관';
            control.title = archived ? '같은 평가를 복원하고 기존 학생 공개 설정을 다시 적용합니다.' : '학생에게 평가·제출물·공개 결과를 숨깁니다. 교사 문답과 점수는 유지됩니다.';
        }
        function archiveButton(item, saved) {
            const control = button('', async () => {
                control.disabled = true;
                try {
                    const result = await api('assignments/' + item.id + '/archive', {archived: !item.archived});
                    item.archived = result.archived;
                    saved(result);
                } catch (err) {
                    if (control.isConnected) say(err.message, true);
                } finally {
                    control.disabled = false;
                }
            });
            control.dataset.ojeiArchive = '';
            labelArchiveButton(control, item.archived);
            return control;
        }
        async function showList() {
            if (!(await leaveOk())) return;
            if (inItem) { dirty = false; location.assign(pageUrl()); return; }
            current = null; setUrl(); renderNav(); backLink.hidden = true; stateLabel.textContent = '';
            const generation = begin('논술 문답 평가');
            const seg = group('ojei-segmented');
            seg.setAttribute('role', 'group'); seg.setAttribute('aria-label', '목록 보기');
            for (const [key, label] of [['active', '현재 평가'], ['archived', '보관된 평가']]) {
                const b = button(label, () => { if (listView !== key) { listView = key; showList(); } });
                b.setAttribute('aria-pressed', String(listView === key));
                seg.append(b);
            }
            const search = el('input'); search.type = 'search'; search.placeholder = '평가 이름 검색'; search.classList.add('ojei-search');
            search.setAttribute('aria-label', '평가명 또는 그룹 검색'); search.placeholder = '평가명 또는 그룹 검색';
            const kind = el('select', 'ojei-compact'); kind.setAttribute('aria-label','평가 구분');
            for (const [key,name] of [['all','전체'],['draft','작성 중'],['deployed','배포된 평가']]) kind.add(new Option(name,key));
            search.value=listFilters.term; kind.value=listFilters.kind;
            const secondary = group('ojei-actions',button('자료·루브릭 보관함', libraryDialog));
            secondary.querySelector('button').classList.add('ojp-button--plain');
            if (window.OJAssessmentShare) secondary.append(button('평가 업로드', () => window.OJAssessmentShare.upload('oj-essay-interview')));
            actions.append(button('새 평가', newDialog, 'primary'),button('새로고침',showList), secondary);
            const table = el('table', 'ojp-table ojp-table--categories');
            table.setAttribute('aria-label', listView === 'archived' ? '보관된 평가 목록' : '평가 목록');
            const headRow = table.createTHead().insertRow();
            for (const label of ['평가', '그룹', '제출 현황', '상태', '관리']) {
                const th = el('th', '', label); th.scope = 'col'; headRow.append(th);
            }
            const list = table.createTBody();
            const toolbar = group('ojei-toolbar ojp-workspace__toolbar', seg, group('ojei-list-search',search,kind));
            toolbar.dataset.assessmentToolbar = '';
            panel.append(toolbar, group('ojp-table-wrap ojei-assessments', table));
            say('평가 목록을 불러오는 중입니다.');
            try {
                const loaded = await api('assignments', undefined, {view: 'teacher', archived: listView === 'archived' ? '1' : '0'});
                if (generation !== ticket) return;
                listCache = loaded;
                say('');
                const render = () => {
                    listFilters.term=search.value;listFilters.kind=kind.value;
                    const term = search.value.trim().toLowerCase();
                    list.replaceChildren();
                    const items = listCache.filter(item => (kind.value==='all'||(item.status==='deployed')===(kind.value==='deployed'))
                        && [item.title,...item.targets].join(' ').toLowerCase().includes(term));
                    if (!items.length) {
                        const empty = list.insertRow().insertCell(); empty.colSpan = 5; empty.className = 'ojp-empty-cell';
                        empty.textContent = term || kind.value !== 'all' ? '검색 조건에 맞는 평가가 없습니다.'
                            : listView === 'archived' ? '보관한 평가가 없습니다.' : '현재 평가가 없습니다.';
                        return;
                    }
                    for (const item of items) list.append(listRow(item, result => {
                        if (generation !== ticket) {
                            if (!current) showList();
                            return;
                        }
                        listCache = listCache.filter(row => row.id !== result.id);
                        render();
                        say(result.title + (result.archived ? ' 평가를 보관했습니다.' : ' 평가를 복원했습니다.'));
                        seg.querySelector('[aria-pressed="true"]').focus({preventScroll: true});
                    }));
                };
                search.addEventListener('input', render); kind.addEventListener('change',render);
                render();
            } catch (err) {
                if (generation === ticket) { say(err.message, true); panel.append(button('다시 불러오기', showList)); }
            }
        }
        function listRow(item, onArchive) {
            const c = item.counts;
            const meta = item.status === 'deployed'
                ? ['기존 기록 기준', '응시 ' + (c.students - c.notStarted) + '/' + c.students, c.toGrade ? '평가 대기 ' + c.toGrade : '', c.toPublish ? '공개 대기 ' + c.toPublish : '',
                    c.published ? '공개 ' + c.published : ''].filter(Boolean).join(' · ')
                : '다음 단계 · ' + STEP_LABEL[item.nextStep];
            const open = el('a', 'ojei-link ojp-table-title', item.title); open.href = pageUrl(item.id, 'overview');
            const links = group('ojei-actions');
            if (item.status === 'deployed') {
                const a = el('a', 'ojp-action-link', '제출 현황');
                a.href = pageUrl(item.id, 'submissions');
                a.setAttribute('aria-label', item.title + ' · 전체 학생 제출 현황');
                links.append(a);
            }
            const more = group('ojei-row-tools',
                button('복제', async () => {
                    try { const copy = await api('assignments/' + item.id + '/copy', {}); say('복제했습니다.'); openAssessment(copy.id, 'content'); }
                    catch (err) { say(err.message, true); }
                }),
                archiveButton(item, onArchive));
            if (window.OJAssessmentShare) more.append(button('평가 다운로드', () => window.OJAssessmentShare.download('oj-essay-interview', String(item.id))));
            more.querySelectorAll('button,a').forEach(control => control.classList.add('ojp-menu-item'));
            const row = el('tr', 'ojei-row');
            const cell = (label, ...children) => {
                const td = el('td'); if (label) td.dataset.label = label;
                td.append(...children.filter(Boolean)); row.append(td);
            };
            const labels = item.groups || item.targets;
            cell('', group('ojei-row-title', open,el('small','ojei-meta',item.status==='deployed'?'진행·결과 확인':'작성 중인 평가')));
            cell('그룹', el('span', labels.length ? '' : 'ojei-meta', labels.join(', ') || (item.status==='deployed'?'표시할 그룹 없음':'배포 전')));
            cell('제출 현황', el('p', 'ojei-meta', meta), links.childElementCount ? links : null);
            cell('상태', badge(item.status === 'deployed' ? '배포됨' : '작성 중', item.status === 'deployed' ? 'accent' : ''),
                item.status === 'deployed' ? null : el('span', 'ojei-meta', ' ' + (STATUS[item.status] || item.status)));
            const menu=el('details','ojei-row-menu'),summary=el('summary','','관리');summary.setAttribute('aria-label',item.title+' 평가 관리');menu.append(summary,more);
            menu.addEventListener('keydown',event=>{if(event.key==='Escape'&&menu.open){event.preventDefault();menu.open=false;summary.focus({preventScroll:true});}});cell('',menu);
            return row;
        }
        // ---------------- Workspace ----------------
        function allowed(key) { return current && LEVEL[current.status] >= REQUIRES[key]; }
        function explainLockedStep(key) {
            if (!current || allowed(key)) return;
            const generation = ticket, assessment = current.id, origin = step;
            const level = LEVEL[current.status];
            const required = level < 1
                ? {step:'content', action:'학습 내용 검토', reason:'학습 내용을 확인하고 확정해야 목표·루브릭을 검토할 수 있습니다.'}
                : level < 2
                    ? {step:'goals', action:'목표·루브릭 검토', reason:'평가 목표와 루브릭을 확인하고 평가 기준을 확정해야 문답설계를 진행할 수 있습니다.'}
                    : level < 3
                        ? {step:'design', action:'문답설계 검토', reason:'질문과 운영 설정을 검토하고 설계를 승인해야 배포할 수 있습니다.'}
                        : {step:'deploy', action:'배포 설정', reason:'참여 대상과 일정을 확인해 배포한 뒤 제출 현황·평가·보고서를 사용할 수 있습니다.'};
            openDialog(STEP_LABEL[key] + ' 단계 안내', group('ojei-stack',
                el('p', '', required.reason),
                el('p', 'ojei-meta', '학습 내용 확인 → 확정·목표로 → 목표·루브릭 확인 → 문답설계 검토 순서입니다. 이 안내는 내용을 자동으로 확정하거나 저장·배포하지 않습니다.')),
                [button('닫기', closeDialog), button(required.action, async () => {
                    if (!current || current.id !== assessment || ticket !== generation || step !== origin) { closeDialog(); return; }
                    closeDialog();
                    await go(required.step);
                }, 'primary')]);
        }
        function renderNav() {
            nav.hidden = !current;
            stepHint.hidden = true;
            nav.replaceChildren();
            if (!current) return;
            for (const [key,label] of STEPS) {
                const destination=key==='goals' && !allowed('goals')?'content':key;
                const b = button(label, () => {
                    if (key === 'goals' && !allowed('goals') && step === 'content') { explainLockedStep('goals'); return; }
                    if (!allowed(destination)) { explainLockedStep(key); return; }
                    go(destination);
                });
                b.className='ojp-tab';
                b.dataset.step = key;
                if (!allowed(destination)) {
                    b.dataset.stepLocked = 'true';
                    b.setAttribute('aria-haspopup', 'dialog');
                    b.title = '선행 단계 검토·확정이 필요합니다. 누르면 안내를 엽니다.';
                    b.setAttribute('aria-describedby', stepHint.id);
                    stepHint.hidden = false;
                } else if (key === 'goals' && !allowed('goals')) {
                    b.title = '학습 내용을 먼저 확인하고 확정하면 목표·루브릭이 열립니다.';
                    b.setAttribute('aria-describedby', stepHint.id);
                    if (step === 'content') b.setAttribute('aria-haspopup', 'dialog');
                }
                if (key === (PARENT_STEP[step] || step)) b.setAttribute('aria-current','step');
                nav.append(b);
            }
            stateLabel.textContent = (current.archived?'보관됨 · ':'')+(locked()?'배포본':'작업본')+' v'+current.revision;
        }
        async function openAssessment(id, wanted) {
            if (!inItem) { location.assign(pageUrl(id, wanted)); return; }
            if (current && current.id !== id) targetFocus = 0;
            backLink.hidden = false; stateLabel.textContent = '';
            const generation = begin('평가를 여는 중');
            try {
                const saved = await api('assignments/' + id + '/detail');
                if (generation !== ticket) return;
                current = saved;
                if (wanted === 'release') wanted = 'report';
                step = Object.hasOwn(REQUIRES, wanted) && allowed(wanted) ? wanted : 'overview';
                show();
            } catch (err) {
                if (generation === ticket) { say(err.message, true); panel.append(button('평가 목록', showList)); }
            }
        }
        function firstOpen() {
            if (current.status === 'deployed') return 'submissions';
            if (current.status === 'content_confirmed') return 'goals';
            if (current.status === 'criteria_confirmed') return 'design';
            if (current.status === 'design_approved') return 'review';
            return 'content';
        }
        async function go(key) {
            if (key === step || !allowed(key)) return;
            const generation = ticket, assessment = current.id;
            if (!(await leaveOk()) || !current || current.id !== assessment || ticket !== generation || !allowed(key)) return;
            const fromNav = nav.contains(document.activeElement);
            step = key; show();
            if (fromNav) nav.querySelector('[aria-current="step"]')?.focus({preventScroll:true});
        }
        async function reload(nextStep) {
            current = await api(endpoint('detail'));
            if (nextStep) step = nextStep;
            show();
        }
        function accept(saved, nextStep, message) {
            current = saved; dirty = false;
            if (nextStep && allowed(nextStep)) step = nextStep;
            show();
            if (message) say(message);
        }
        function show() {
            listView = current.archived ? 'archived' : 'active';
            setUrl();
            const generation = begin(current.title);
            renderNav();
            const more = el('details','ojei-more');
            const trigger = el('summary','','평가 옵션');
            more.addEventListener('keydown',event=>{if(event.key==='Escape' && more.open){more.open=false;trigger.focus();}});
            const options = group('ojei-more-items', archiveButton(current, saved => {
                if (current?.id !== saved.id) return;
                current.archived = saved.archived;
                listView = saved.archived ? 'archived' : 'active';
                setUrl();
                renderNav();
                const control = actions.querySelector('[data-ojei-archive]');
                if (control) labelArchiveButton(control, saved.archived);
                for (const action of panel.querySelectorAll('[data-ojei-active-only]')) action.disabled = saved.archived;
                say(saved.archived ? '평가를 보관했습니다. 학생의 평가·제출물·공개 결과를 숨기고 교사 기록은 유지합니다.' : '같은 평가를 복원했습니다. 기존 학생 공개 설정이 다시 적용됩니다.');
            }), button('설정', () => noteSettings(generation)));
            options.querySelectorAll('button,a').forEach(control => control.classList.add('ojp-menu-item'));
            more.append(trigger, options);
            actions.append(more);
            const secondary = (key,label) => {
                const control=button(label,()=>go(key));control.dataset.step=key;
                panel.append(control);
            };
            if(step==='goals')secondary('content','기준에 연결한 학습 내용');
            // D-017: 결과 일괄 공개 and 학생별 보고서 출력 live in the report step's bulk bar, next to the students they act on.
            if (['overview','progress'].includes(step)) {
                actions.append(button('새로고침',async event=>{
                    const control=event.currentTarget;
                    if (!(await leaveOk()) || generation!==ticket) return;
                    if(control) control.disabled=true;
                    try{
                        const saved=await api(endpoint('detail'));
                        if(generation===ticket){current=saved;dirty=false;show();}
                    }catch(err){if(generation===ticket){say(err.message,true);if(control)control.disabled=false;}}
                }));
            }
            ({overview: stepOverview, content: stepContent, goals: stepGoals, design: stepDesign, review: stepReview, deploy: stepDeploy, progress: stepProgress,
                grading: stepGrading, submissions: stepDeploymentRecords, history:stepDeploymentRecords, report: stepReport, release: stepReport, teacherReport: stepDeploymentRecords})[step](generation);
        }
        function deploymentDirectory(generation) {
            return button('배포·재응시 이력', async () => {
                const body=group('ojei-stack',el('p','ojei-meta','배포별 기록과 개인 재응시를 확인합니다. 기본 제출 현황은 평가 전체 학생의 최신 회차입니다.'));
                const targets=current.targets || [];
                if (!targets.length) body.append(el('p','ojei-meta','조회할 수 있는 배포 이력이 없습니다.'));
                for(const t of [...targets].sort((a,b)=>b.id-a.id)) {
                    const links=group('ojei-row-tools');
                    for(const [key,label] of [['history','응시 이력·원문'],['teacherReport','배포 보고서']]) {
                        const link=el('a','ojp-action-link',label);link.href=pageUrl(current.id,key,t.id);links.append(link);
                    }
                    body.append(group('ojei-history-row',group('ojei-grow',el('strong','',t.type==='individual'?'개인 재응시':t.label),
                        el('p','ojei-meta','대상 '+t.students+'명 · 배포 #'+t.id)),links));
                }
                if (generation===ticket) openDialog('배포·재응시 이력',body,[button('닫기',closeDialog,'primary')]);
            });
        }
        function stepOverview(generation) {
            const info = group('ojei-stack', el('h3','','활동 개요'));
            const excerpt = value => {
                const chars = Array.from(value.trim());
                return chars.length > 160 ? chars.slice(0,160).join('') + '…' : value;
            };
            if (current.topic && current.topic !== current.title) info.append(el('p','',excerpt(current.topic)));
            const mode = Object.fromEntries(MODES)[current.mode];
            info.append(el('p','ojei-meta',[mode, current.mode === 'socratic' ? '질문 수 상한 없음' : '최대 질문 ' + current.limit + '개',
                current.durationMinutes ? '응시 ' + current.durationMinutes + '분' : '', STATUS[current.status]].filter(Boolean).join(' · ')));
            for (const [label,values] of [['학습 목표',current.learningGoals],['학습 내용',current.units?.map(u=>u.title)],
                ['평가 기준',current.rubric?.map(r=>r.label)]]) {
                if (values?.length) info.append(group('',el('strong','',label),el('p','',excerpt(values.slice(0,3).join(' · ')) + (values.length>3?' 외 '+(values.length-3)+'개':''))));
            }
            const question = current.mode === 'adaptive' ? current.blueprint?.criteria?.flatMap(p=>p.openers || []).find(Boolean)
                : current.rubric?.flatMap(c=>c.coreQuestions || []).find(q=>q.question)?.question;
            if (question) info.append(group('',el('strong','','저장된 질문 예시'),el('p','',excerpt(question))));
            if (locked()) {
                const counts=current.counts || {};
                info.prepend(group('ojei-assessment-summary',el('h3','','평가 진행 요약'),
                    el('p','ojei-meta','기존 기록 기준 · 전체 '+(counts.students ?? 0)+'명 · 평가 대기 '+(counts.toGrade ?? 0)+'명 · 공개 대기 '+(counts.toPublish ?? 0)+'명'),
                    group('ojei-actions',...['submissions','grading','report'].map(key=>button(STEP_LABEL[key],async()=>{
                        if (!(await leaveOk()) || generation!==ticket) return;
                        targetFocus=0;step=key;show();
                    },key==='submissions'?'primary':'')))));
                info.append(deploymentDirectory(generation));
            }
            else info.append(button(STEP_LABEL[firstOpen()]+' 열기',()=>go(firstOpen())));
            panel.append(info);
        }
        function locked() { return current.status === 'deployed'; }
        function lockNote() {
            return locked() ? group('ojei-intro', el('p', '', '배포한 평가는 고칠 수 없습니다. 고치려면 복제해서 새 평가로 만드세요.'),
                button('복제해서 고치기', async () => {
                    try { const copy = await api(endpoint('copy'), {}); openAssessment(copy.id, step); } catch (err) { say(err.message, true); }
                })) : null;
        }
        function footer(...buttons) { return group('ojei-actions ojei-step-foot', ...buttons); }
        async function submit(path, body, nextStep, message, control) {
            if (control) control.disabled = true;
            try {
                const saved = await api(endpoint(path), {...body, revision: current.revision});
                accept(saved, nextStep, message);
            } catch (err) {
                say(err.message, true);
                if (control) control.disabled = false;
                if (err.http === 409) dirty = true;
            }
        }

        async function libraryItems() {
            try { return await api('library'); } catch (err) { say(err.message, true); return []; }
        }
        async function newDialog() {
            const name = input('', 200); name.required = true;
            const persona = personaFields();
            const source = el('select');
            source.append(new Option('빈 평가에서 시작', ''));
            const library = await libraryItems();
            for (const item of library.filter(i => i.kind === 'content')) source.append(new Option('보관함 · ' + item.title + ' (' + item.summary + ')', 'library:' + item.id));
            for (const item of listCache) source.append(new Option('복제 · ' + item.title, 'copy:' + item.id));
            const error = el('p', 'ojei-meta ojei-error');
            const create = button('만들기', async () => {
                error.textContent = '';
                try {
                    let made;
                    const [kind, id] = source.value.split(':');
                    if (kind === 'copy') made = await api('assignments/' + id + '/copy', {});
                    else {
                        if (!name.value.trim() && kind !== 'library') { error.textContent = '평가 이름을 입력하세요.'; name.focus(); return; }
                        const teacher = persona.read();
                        if (!teacher.subject) { error.textContent = '교과 이름을 입력하세요.'; return; }
                        made = await api('assignments', {title: name.value.trim(), persona: teacher, ...(kind === 'library' ? {library: id} : {})});
                    }
                    closeDialog(); openAssessment(made.id, 'content');
                } catch (err) { error.textContent = err.message; }
            }, 'primary');
            const hint = el('small', 'ojei-meta');
            source.addEventListener('change', () => {
                name.disabled = source.value.startsWith('copy:');
                persona.node.hidden = name.disabled;
                hint.textContent = name.disabled ? '원본의 교과와 말투를 가져옵니다. 복제 후 학습 내용 단계에서 바꿀 수 있어요.'
                    : source.value.startsWith('library:') ? '비우면 보관함 이름을 씁니다.' : '';
            });
            name.addEventListener('keydown', event => { if (event.key === 'Enter') { event.preventDefault(); create.click(); } });
            openDialog('새 평가', group('ojei-stack', field('시작 방법', source), field('평가 이름', name, '예: 열의 이동 구술 평가'), hint, persona.node, error),
                [button('취소', closeDialog), create]);
        }
        async function libraryDialog() {
            const list = group('ojei-list');
            async function render(items) {
                list.replaceChildren();
                if (!items.length) list.append(group('ojei-empty', el('p', '', '보관한 항목이 없습니다. 1·2단계에서 보관함에 저장할 수 있습니다.')));
                for (const item of items) {
                    const tools = group('ojei-row-tools');
                    if (item.owner && item.scope) tools.append(button('공유 설정', () => sharingDialog(item)));
                    if (item.owner) tools.append(button('삭제', async () => {
                        if (!(await ask('보관함에서 지울까요?', item.title + '을(를) 지웁니다. 이미 만든 평가는 바뀌지 않습니다.', '삭제'))) return;
                        try { render(await api('library/' + item.id + '/remove', {})); } catch (err) { say(err.message, true); }
                    }));
                    list.append(group('ojei-row', group('ojei-grow', group('ojei-row-title', el('strong', '', item.title),
                        badge(item.kind === 'content' ? '학습 내용' : '루브릭'),
                        item.builtin ? badge('기본안') : item.scope ? badge(SCOPES[item.scope] || '') : item.shared ? badge('공유') : null),
                        el('p', 'ojei-meta', item.summary)), tools));
                }
            }
            openDialog('자료·루브릭 보관함', list, [button('닫기', closeDialog)]);
            render(await libraryItems());
        }
        // The platform panel (공개 범위 · 편집 권한) saves through its own form and returns to this console page.
        async function sharingDialog(item) {
            const body = group('ojei-stack ojei-sharing', el('p', 'ojei-meta', '공유 설정을 불러오는 중입니다.'));
            openDialog(item.title + ' 공유 설정', body, [button('닫기', closeDialog)]);
            try {
                const data = await api('library/' + item.id + '/sharing');
                body.innerHTML = data.html || '';
                if (!body.childElementCount) body.replaceChildren(el('p', 'ojei-meta', '공유 설정을 표시할 수 없습니다.'));
            } catch (err) { body.replaceChildren(el('p', 'ojei-meta ojei-error', err.message)); }
        }
        function saveToLibrary(kind) {
            const name = input(kind === 'content' ? current.title + ' 학습 내용' : current.title + ' 루브릭', 120);
            const error = el('p', 'ojei-meta ojei-error');
            let sharing;
            let value;
            if (cfg.sharing) {
                // D-013 sharing scopes: 학교 내부 by default; only the creator and co-editors change or delete the item.
                const scope = el('select');
                for (const [key, caption] of Object.entries(SCOPES)) scope.append(new Option(caption, key, key === 'school', key === 'school'));
                sharing = field('공개 범위', scope, '다른 교사는 가져오기만 할 수 있습니다. 저장한 뒤 보관함의 공유 설정에서 바꾸거나 공동 편집자를 지정합니다.');
                value = () => ({scope: scope.value});
            } else {
                const shared = check('사이트의 다른 교사와 공유 (가져오기만 가능)', false);
                sharing = shared.label;
                value = () => ({shared: shared.box.checked});
            }
            openDialog('보관함에 저장', group('ojei-stack', el('p', 'ojei-meta', '저장한 내용의 복사본을 보관합니다. 마지막으로 저장한 상태가 들어갑니다.'),
                field('이름', name), sharing, error), [button('취소', closeDialog), button('저장', async () => {
                try { await api('library', {kind, title: name.value.trim(), assignment: current.id, ...value()}); closeDialog(); say('보관함에 저장했습니다.'); }
                catch (err) { error.textContent = err.message; }
            }, 'primary')]);
        }

        // ---------------- PDF import ----------------
        let pdfLibrary = null;
        function loadPdf() {
            if (!PDF_BASE) return Promise.reject(new Error('PDF 도구를 불러올 수 없습니다. 페이지를 새로고침해 주세요.'));
            pdfLibrary ??= import(PDF_BASE + 'build/pdf.js').then(lib => { lib.GlobalWorkerOptions.workerSrc = PDF_BASE + 'build/pdf.worker.js'; return lib; });
            return pdfLibrary;
        }
        function objectOf(page, name) {
            return new Promise(resolve => {
                const timer = setTimeout(() => resolve(null), 3000);
                try { (String(name).startsWith('g_') ? page.commonObjs : page.objs).get(name, value => { clearTimeout(timer); resolve(value); }); }
                catch { clearTimeout(timer); resolve(null); }
            });
        }
        function toImage(img) {
            if (!img || !img.width || !img.height || img.width < 80 || img.height < 80) return null;
            const scale = Math.min(1, 1024 / Math.max(img.width, img.height));
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(img.width * scale); canvas.height = Math.round(img.height * scale);
            const ctx = canvas.getContext('2d');
            ctx.fillStyle = '#fff'; ctx.fillRect(0, 0, canvas.width, canvas.height);
            if (img.bitmap) ctx.drawImage(img.bitmap, 0, 0, canvas.width, canvas.height);
            else if (img.data) {
                const source = document.createElement('canvas'); source.width = img.width; source.height = img.height;
                const sctx = source.getContext('2d'); const out = sctx.createImageData(img.width, img.height); const n = img.width * img.height;
                if (img.data.length === n * 4) out.data.set(img.data);
                else if (img.data.length === n * 3) { for (let i = 0, j = 0; i < n * 3; i += 3, j += 4) { out.data[j] = img.data[i]; out.data[j + 1] = img.data[i + 1]; out.data[j + 2] = img.data[i + 2]; out.data[j + 3] = 255; } }
                else return null;
                sctx.putImageData(out, 0, 0); ctx.drawImage(source, 0, 0, canvas.width, canvas.height);
            } else return null;
            return {url: canvas.toDataURL('image/jpeg', 0.85), width: canvas.width, height: canvas.height};
        }
        async function renderPage(page) {
            const base = page.getViewport({scale: 1});
            const viewport = page.getViewport({scale: Math.min(2, 1400 / base.width)});
            const canvas = document.createElement('canvas');
            canvas.width = Math.round(viewport.width); canvas.height = Math.round(viewport.height);
            const ctx = canvas.getContext('2d');
            await page.render({canvas, canvasContext: ctx, viewport}).promise;
            return {url: canvas.toDataURL('image/jpeg', 0.8), width: canvas.width, height: canvas.height};
        }
        /** Text as written in the PDF, embedded images, and a guess of which pages draw tables or graphs. */
        async function readPdf(file, progress) {
            const lib = await loadPdf();
            const doc = await lib.getDocument({data: new Uint8Array(await file.arrayBuffer()), cMapUrl: PDF_BASE + 'cmaps/', cMapPacked: true,
                standardFontDataUrl: PDF_BASE + 'standard_fonts/', wasmUrl: PDF_BASE + 'wasm/', isEvalSupported: false}).promise;
            const total = Math.min(doc.numPages, 30);
            const pages = [];
            for (let number = 1; number <= total; number++) {
                progress(number, total);
                const page = await doc.getPage(number);
                const content = await page.getTextContent();
                let text = ''; let lastY = null;
                for (const item of content.items) {
                    if (typeof item.str !== 'string') continue;
                    const y = Math.round(item.transform[5]);
                    if (lastY !== null && Math.abs(y - lastY) > 2 && !text.endsWith('\n')) text += '\n';
                    text += item.str + (item.hasEOL ? '\n' : '');
                    lastY = y;
                }
                text = text.replace(/[ \t]+\n/g, '\n').replace(/\n{3,}/g, '\n\n').trim();
                const ops = await page.getOperatorList();
                let paths = 0; const names = [];
                ops.fnArray.forEach((fn, index) => {
                    if (fn === lib.OPS.constructPath) paths++;
                    if (fn === lib.OPS.paintImageXObject) names.push(ops.argsArray[index][0]);
                });
                const images = [];
                for (const name of names.slice(0, 6)) {
                    const image = toImage(await objectOf(page, name));
                    if (image) images.push(image);
                }
                pages.push({number, text, images, page, scanned: text.length < 40, drawn: paths > 25});
            }
            return {pages, totalPages: doc.numPages};
        }
        async function pdfDialog(file, onMaterial, onFigures) {
            const status = el('p', 'ojei-meta'); status.setAttribute('role', 'status');
            const body = group('ojei-stack', status);
            openDialog('PDF 가져오기 · ' + file.name, body, [button('취소', closeDialog)]);
            let result;
            try { result = await readPdf(file, (n, total) => { status.textContent = n + ' / ' + total + '쪽을 읽고 있습니다.'; }); }
            catch (err) { status.textContent = 'PDF를 읽지 못했습니다. 암호가 걸렸거나 손상된 파일인지 확인해 주세요. (' + err.message + ')'; return; }
            const name = input(file.name.replace(/\.pdf$/i, '').slice(0, 80), 80);
            const takeText = check('PDF의 글을 자료로 추가 (AI를 거치지 않고 그대로)', true);
            const rows = [];
            const list = group('ojei-stack ojei-pdf-pages');
            for (const p of result.pages) {
                const asPage = check('이 쪽을 그림으로 읽기' + (p.scanned ? ' (글이 거의 없음: 스캔 쪽으로 보입니다)' : p.drawn ? ' (표·그래프가 있어 보입니다)' : ''), p.scanned || p.drawn);
                const picks = p.images.map((image, index) => {
                    const c = check('그림 ' + (index + 1), true);
                    const thumb = el('img', 'ojei-thumb'); thumb.src = image.url; thumb.alt = p.number + '쪽 그림 ' + (index + 1);
                    return {image, box: c.box, node: group('ojei-pick', thumb, c.label)};
                });
                rows.push({p, asPage, picks});
                list.append(group('ojei-card', el('strong', '', p.number + '쪽 · 글 ' + p.text.length.toLocaleString('ko-KR') + '자 · 그림 ' + p.images.length + '개'),
                    asPage.label, picks.length ? group('ojei-picks', ...picks.map(x => x.node)) : null));
            }
            status.textContent = '글은 그대로 가져오고, 표·그래프가 있는 쪽과 그림만 AI가 읽습니다. 그림으로 읽을 쪽과 가져올 그림을 확인하세요.'
                + (result.totalPages > result.pages.length ? ' (앞 ' + result.pages.length + '쪽만 읽었습니다. 긴 PDF는 나누어 가져오세요.)' : '');
            body.append(group('ojei-grid-2', field('자료 이름', name), takeText.label), list);
            const go = button('가져오기', async () => {
                go.disabled = true;
                try {
                    if (takeText.box.checked) {
                        let text = result.pages.filter(r => r.text).map(r => '[' + r.number + '쪽]\n' + r.text).join('\n\n');
                        if ([...text].length > 60000) { text = [...text].slice(0, 60000).join(''); say('글이 60,000자를 넘어 앞부분만 넣었습니다.', true); }
                        if (text) onMaterial({name: name.value.trim() || file.name, text});
                    }
                    const uploads = [];
                    for (const row of rows) {
                        for (const [index, pick] of row.picks.entries()) if (pick.box.checked) uploads.push({kind: 'image', page: row.p.number, title: row.p.number + '쪽 그림 ' + (index + 1), ...pick.image, text: row.p.text});
                        if (row.asPage.box.checked) uploads.push({kind: 'page', page: row.p.number, title: row.p.number + '쪽 표·그래프', render: row.p.page, text: row.p.text});
                    }
                    let figures = current.figures;
                    for (const [index, upload] of uploads.entries()) {
                        status.textContent = '그림을 올리는 중입니다 · ' + (index + 1) + ' / ' + uploads.length;
                        const image = upload.render ? await renderPage(upload.render) : upload;
                        const saved = await api(endpoint('figures'), {kind: upload.kind, page: upload.page, title: upload.title, data: image.url, width: image.width, height: image.height});
                        pageTexts.set(saved.id, upload.text);
                        figures = saved.figures;
                    }
                    closeDialog();
                    onFigures(figures, uploads.length);
                } catch (err) { status.textContent = err.message; go.disabled = false; }
            }, 'primary');
            dialog.querySelector('.ojei-dialog-foot').append(go);
        }
        const pageTexts = new Map();
        function figurePanel(ro, addUnitFromFigure) {
            const box = group('ojei-stack');
            const grid = group('ojei-figure-grid');
            const readAll = button('모든 그림 AI로 읽기', async () => {
                readAll.disabled = true;
                for (const card of [...grid.children]) { if (!card.ojeiDescription.value.trim()) await card.ojeiRead(); }
                readAll.disabled = false;
            });
            function render(figures) {
                grid.replaceChildren();
                heading.textContent = '그림·도표 (' + figures.length + ')';
                readAll.hidden = ro || !current.imageAi || !figures.length;
                for (const figure of figures) {
                    const thumb = el('img', 'ojei-thumb'); thumb.alt = figure.title; thumb.loading = 'lazy';
                    api(endpoint('figures/' + figure.id)).then(r => { thumb.src = r.dataUrl; }).catch(() => { thumb.alt = '그림을 불러오지 못했습니다'; });
                    const title = input(figure.title, 120);
                    const description = area(figure.description, 4, 2000);
                    description.placeholder = '그림·표·그래프가 보여 주는 사실을 적어 주세요. AI는 이 설명을 근거로 묻고 채점합니다(학생에게는 보이지 않음).';
                    const show = check('학생 화면 ‘자료 보기’에 보이기', figure.public);
                    const note = el('p', 'ojei-meta');
                    async function save() {
                        try {
                            const result = await api(endpoint('figures/' + figure.id), {title: title.value.trim(), description: description.value.trim(), public: show.box.checked});
                            current.figures = result.figures; note.textContent = '저장했습니다.';
                            if (result.status !== current.status) { current.status = result.status; renderNav(); say('그림 설명이 바뀌어 학습 내용 확정이 풀렸습니다. 1단계를 다시 확정해 주세요.'); }
                        } catch (err) { note.textContent = err.message; }
                    }
                    async function read() {
                        note.textContent = 'AI가 그림을 읽고 있습니다.';
                        try {
                            const result = await api(endpoint('figures/' + figure.id + '/describe'), {pageText: pageTexts.get(figure.id) || ''});
                            title.value = result.title; description.value = result.description;
                            result.units.forEach(addUnitFromFigure);
                            note.textContent = result.units.length ? '설명과 학습 내용 ' + result.units.length + '개를 제안했습니다. 확인한 뒤 저장하세요.' : '설명을 넣었습니다. 확인한 뒤 저장하세요.';
                        } catch (err) { note.textContent = err.message; }
                    }
                    const card = group('ojei-card ojei-figure', thumb, el('p', 'ojei-meta', figure.page + '쪽 · ' + (figure.kind === 'page' ? '쪽 전체' : '그림')),
                        field('제목', title), field('설명 (비공개)', description), show.label, note,
                        ro ? null : group('ojei-actions', current.imageAi ? button('AI로 읽기', read) : null, button('저장', save),
                            button('삭제', async () => {
                                if (!(await ask('그림을 지울까요?', figure.title + '을(를) 지웁니다.', '삭제'))) return;
                                try { const result = await api(endpoint('figures/' + figure.id + '/remove'), {}); current.figures = result.figures; render(result.figures); }
                                catch (err) { say(err.message, true); }
                            })));
                    card.ojeiDescription = description; card.ojeiRead = read;
                    if (ro) card.querySelectorAll('input, textarea').forEach(n => { n.disabled = true; });
                    grid.append(card);
                }
            }
            const heading = el('h3', '');
            box.append(group('ojei-toolbar', heading, readAll),
                el('p', 'ojei-meta', current.imageAi ? 'AI로 읽으면 그림의 내용을 글로 정리하고 학습 내용을 제안합니다. 설명을 확인해 저장하세요.'
                    : 'OJ Platform 2.5.31 이상이고 AI 작업이 배정되어 있으면 AI가 그림을 읽을 수 있습니다. 지금은 설명을 직접 적어 주세요.'), grid);
            render(current.figures || []);
            return {node: box, render};
        }

        // ---------------- 1. Content ----------------
        function stepContent() {
            const ro = locked();
            const name = input(current.title, 200);
            const persona = personaFields(current.persona);
            const topic = area(current.topic, 2, 2000);
            topic.placeholder = '학생에게 보일 주제와 상황을 한두 문장으로 적어 주세요.';
            const materials = [];
            const materialList = group('ojei-stack');
            const total = el('p', 'ojei-meta');
            function updateTotal() {
                const sum = materials.reduce((n, m) => n + [...m.text.value].length, 0);
                total.textContent = '자료 ' + materials.length + '개 · ' + sum.toLocaleString('ko-KR') + ' / 60,000자';
                total.classList.toggle('ojei-error', sum > 60000);
            }
            function addMaterial(saved = {name: '', text: ''}) {
                const mName = input(saved.name, 80); mName.placeholder = '자료 이름 (예: 교과서 3단원)';
                const mText = area(saved.text, 6, 60000);
                const remove = button('자료 삭제', () => { materials.splice(materials.indexOf(item), 1); card.remove(); updateTotal(); markDirty(); });
                const item = {name: mName, text: mText};
                const card = group('ojei-card', group('ojei-card-head', field('자료 이름', mName), ro ? null : remove), field('내용', mText));
                materials.push(item); materialList.append(card);
                mText.addEventListener('input', updateTotal); updateTotal();
                return item;
            }
            const file = el('input'); file.type = 'file'; file.accept = '.txt,.md,text/plain,text/markdown'; file.className = 'ojei-file';
            file.addEventListener('change', async () => {
                const chosen = file.files[0]; file.value = '';
                if (!chosen) return;
                try {
                    if (chosen.size > 240000) throw new Error('자료 파일이 너무 큽니다. 60,000자 이내로 나누어 주세요.');
                    const text = new TextDecoder('utf-8', {fatal: true}).decode(await chosen.arrayBuffer());
                    addMaterial({name: chosen.name.replace(/\.(txt|md)$/i, '').slice(0, 80), text}); markDirty();
                } catch (err) { say(err instanceof TypeError ? 'UTF-8 텍스트 파일을 선택하세요.' : err.message, true); }
            });
            const fileLabel = el('label', 'ojp-button ojei-file-button', '파일에서 자료 추가');
            fileLabel.append(file);
            const units = [];
            const unitList = group('ojei-stack');
            const summary = el('p', 'ojei-meta');
            function updateSummary() {
                const kinds = units.map(u => u.kind.value);
                const core = units.filter(u => u.core.box.checked && u.kind.value !== 'term').length;
                const unchecked = units.filter(u => !u.checked.box.checked).length;
                summary.textContent = '핵심 ' + core + ' · 보조 ' + (units.length - core - kinds.filter(k => k === 'term').length)
                    + ' · 오개념 ' + kinds.filter(k => k === 'misconception').length + ' · 공개 용어 ' + units.filter(u => u.public.box.checked && u.kind.value === 'term').length
                    + (unchecked ? ' · 확인 필요 ' + unchecked : '');
                summary.classList.toggle('ojei-error', unchecked > 0);
            }
            function addUnit(saved) {
                const kind = el('select');
                for (const [key, label] of Object.entries(KINDS)) kind.add(new Option(label, key));
                kind.value = saved.kind || 'concept';
                const uTitle = input(saved.title || '', 120); uTitle.placeholder = '짧은 제목';
                const statement = area(saved.statement || '', 2, 500);
                const core = check('핵심', saved.core);
                const pub = check('학생 도움말로 공개', saved.public);
                const checkedBox = check('확인함', saved.checked !== false);
                const remove = button('삭제', () => { units.splice(units.indexOf(item), 1); card.remove(); updateSummary(); markDirty(); });
                const item = {id: saved.id, kind, title: uTitle, statement, core, public: pub, checked: checkedBox, source: saved.source || null, sourceMissing: Boolean(saved.sourceMissing)};
                const statementLabel = field('확인 문장', statement);
                const origin = el('p', 'ojei-meta ojei-source');
                if (item.source) origin.textContent = '출처 · ' + item.source.material + ': “' + item.source.quote + '”';
                else if (item.sourceMissing) { origin.textContent = '자료에서 출처를 찾지 못했습니다. 내용을 확인하고 고치거나 지우세요.'; origin.classList.add('ojei-error'); }
                function sync() {
                    const term = kind.value === 'term';
                    core.label.hidden = term; pub.label.hidden = !term;
                    statementLabel.firstChild.textContent = term && pub.box.checked ? '학생에게 보일 설명' : '확인 문장 (비공개)';
                    card.classList.toggle('ojei-unchecked', !checkedBox.box.checked);
                    updateSummary();
                }
                const card = group('ojei-card ojei-unit', group('ojei-unit-head', field('종류', kind), field('제목', uTitle), ro ? null : remove),
                    statementLabel, origin.textContent ? origin : null, group('ojei-actions', core.label, pub.label, checkedBox.label));
                kind.addEventListener('change', sync); core.box.addEventListener('change', sync); pub.box.addEventListener('change', sync);
                checkedBox.box.addEventListener('change', () => { sync(); markDirty(); });
                units.push(item); unitList.append(card); sync();
                return item;
            }
            current.materials.forEach(addMaterial);
            current.units.forEach(addUnit);
            const scope = area(current.outOfScope, 2, 1000);
            scope.placeholder = '예: 대류의 수식 표현은 다루지 않았습니다.';
            const help = check('학생 도움 질문 허용 (공개 용어 설명과 답하는 방법 안내)', current.helpEnabled);
            function read() {
                return {title: name.value.trim(), topic: topic.value.trim(), persona: persona.read(),
                    materials: materials.map(m => ({name: m.name.value.trim(), text: m.text.value.trim()})).filter(m => m.name || m.text),
                    units: units.map(u => ({id: u.id, kind: u.kind.value, title: u.title.value.trim(), statement: u.statement.value.trim(),
                        core: u.core.box.checked, public: u.public.box.checked, checked: u.checked.box.checked,
                        ...(u.source ? {source: u.source} : {}), sourceMissing: u.sourceMissing})),
                    outOfScope: scope.value.trim(), helpEnabled: help.box.checked};
            }
            const saveDraft = button('임시 저장', () => submit('content', read(), null, '저장했습니다.', saveDraft));
            const confirm = button('학습 내용 확정 · 목표로', () => submit('content', {...read(), confirm: true}, 'goals', '학습 내용을 확정했습니다.', confirm), 'primary');
            const addUnitButton = button('학습 내용 추가', () => {
                const added = addUnit({id: nextId(units.map(u => ({id: u.id}))), kind: 'concept', core: true, checked: true});
                added.title.focus(); markDirty();
            });
            const aiButton = button('AI로 정리', async () => {
                if (!materials.length) { say('먼저 학습 자료를 넣으세요.', true); return; }
                aiButton.disabled = true; say('자료를 저장하고 학습 내용을 정리하고 있습니다. 잠시 기다려 주세요.');
                try {
                    current = await api(endpoint('content'), {...read(), revision: current.revision});
                    const result = await api(endpoint('ai/units'), {});
                    for (const proposal of result.units) addUnit({...proposal, id: nextId(units.map(u => ({id: u.id})))});
                    dirty = true;
                    say(result.units.length ? result.units.length + '개의 학습 내용을 제안했습니다. 하나씩 읽고 ‘확인함’을 표시한 뒤 저장하세요.' : '새로 제안할 학습 내용이 없습니다.');
                } catch (err) { say(err.message, true); }
                aiButton.disabled = false;
            });
            const addMaterialButton = button('자료 붙여넣기', () => { addMaterial().name.focus(); markDirty(); });
            const figures = figurePanel(ro, proposal => { addUnit({...proposal, id: nextId(units.map(u => ({id: u.id})))}); markDirty(); });
            const pdfInput = el('input'); pdfInput.type = 'file'; pdfInput.accept = '.pdf,application/pdf'; pdfInput.className = 'ojei-file';
            pdfInput.addEventListener('change', () => {
                const chosen = pdfInput.files[0]; pdfInput.value = '';
                if (!chosen) return;
                if (chosen.size > 60 * 1024 * 1024) { say('PDF는 60MB 이하만 가져올 수 있습니다.', true); return; }
                pdfDialog(chosen, material => { addMaterial(material); markDirty(); }, (list, count) => {
                    current.figures = list; figures.render(list);
                    say('PDF를 가져왔습니다.' + (count ? ' 그림 ' + count + '개를 올렸습니다. 아래 ‘그림·도표’에서 설명을 확인하세요.' : '') + ' 자료를 저장하려면 임시 저장을 누르세요.');
                });
            });
            const pdfLabel = el('label', 'ojp-button ojei-file-button', 'PDF 가져오기');
            pdfLabel.append(pdfInput);
            const unitTools = group('ojei-actions', addUnitButton, current.aiAvailable ? aiButton : null);
            if (!ro) actions.append(button('보관함에 저장', () => saveToLibrary('content')));
            panel.append(lockNote() || el('p', 'ojei-meta', 'AI는 여기서 확정한 자료와 학습 내용을 근거로 묻고 채점합니다. 확인 문장은 학생에게 보이지 않습니다.'),
                group('ojei-grid-2', field('평가 이름', name), field('학생에게 보일 주제', topic)),
                group('ojei-card', el('h3', '', '평가를 진행할 교사'), persona.node,
                    el('p', 'ojei-meta', '선택한 교과의 교사가 질문하고 피드백합니다. 말투를 바꿔도 질문의 난이도와 힌트 수준, 루브릭 배점은 같습니다.')),
                group('ojei-columns',
                    group('ojei-column', group('ojei-column-head', el('h3', '', '자료'), total), materialList,
                        ro ? null : group('ojei-actions', addMaterialButton, fileLabel, pdfLabel)),
                    group('ojei-column', group('ojei-column-head', el('h3', '', '학습 내용'), summary),
                        el('p', 'ojei-meta', '학생이 이해해야 할 내용을 단위로 적고 핵심을 표시하세요. 흔한 오개념도 적어 두면 문답과 채점에 쓰입니다. AI가 제안한 내용은 직접 읽고 ‘확인함’을 표시해야 확정할 수 있습니다.'),
                        unitList, ro ? null : unitTools)),
                figures.node,
                field('수업에서 다루지 않은 내용 (선택)', scope), help.label,
                ro ? footer(button('목표·루브릭 보기', () => go('goals'), 'primary')) : footer(saveDraft, confirm));
            if (ro) panel.querySelectorAll('input, textarea, select').forEach(node => { node.disabled = true; });
        }

        // ---------------- 2. Goals and rubric ----------------
        function stepGoals() {
            const ro = locked();
            const cards = [];
            const list = group('ojei-stack');
            const coverage = group('ojei-intro');
            const totalLine = el('strong', 'ojei-total');
            const units = current.units.filter(unit => unit.kind !== 'term' || !unit.public);
            function listEditor(title, values, make, read, placeholder) {
                const rows = group('ojei-stack');
                const items = [];
                function add(value) {
                    const control = make(value);
                    const remove = button('삭제', () => { items.splice(items.indexOf(entry), 1); line.remove(); markDirty(); });
                    const entry = {control, read: () => read(control)};
                    const line = group('ojei-list-line', ...control.nodes, ro ? null : remove);
                    items.push(entry); rows.append(line);
                }
                values.forEach(add);
                if (ro && !values.length) rows.append(el('p', 'ojei-meta', '입력하지 않았습니다.'));
                const addButton = button(placeholder, () => { if (items.length < 20) { add(null); markDirty(); items.at(-1).control.nodes.at(-1).focus(); } });
                return {node: group('ojei-column', el('h3', '', title), rows, ro ? null : addButton), read: () => items.map(i => i.read())};
            }
            const goalList = listEditor('학습 목표', current.learningGoals || [], value => {
                const text = input(value || '', 300); text.setAttribute('aria-label', '학습 목표'); text.placeholder = '예: 그늘과 양지의 온도 차이가 생기는 까닭을 설명할 수 있다.';
                return {nodes: [text]};
            }, control => control.nodes[0].value.trim(), '학습 목표 추가');
            const standardList = listEditor('성취기준', current.standards || [], value => {
                const code = input(value?.code || '', 40); code.setAttribute('aria-label', '성취기준 코드'); code.placeholder = '[6과05-01]'; code.classList.add('ojei-code');
                const text = input(value?.text || '', 300); text.setAttribute('aria-label', '성취기준 내용');
                return {nodes: [code, text]};
            }, control => ({code: control.nodes[0].value.trim(), text: control.nodes[1].value.trim()}), '성취기준 추가');
            function renumber() {
                cards.forEach((card, index) => { card.heading.textContent = '평가 항목 ' + (index + 1) + ' (학생에게 공개)'; });
                const total = cards.reduce((sum, card) => sum + Math.max(0, ...card.levels.map(l => Number(l.score.value) || 0)), 0);
                totalLine.textContent = '평가 항목 ' + cards.length + '개 · 총점 ' + total + '점';
            }
            function updateCoverage() {
                const linked = new Set(cards.flatMap(card => card.units.filter(u => u.box.checked).map(u => u.id)));
                const missing = current.units.filter(unit => unit.core && !linked.has(unit.id));
                coverage.replaceChildren(el('strong', '', '연결 점검'));
                coverage.append(el('p', 'ojei-meta', !current.units.length ? '1단계에 학습 내용이 없어 연결할 내용이 없습니다.'
                    : missing.length ? '어느 항목에도 연결되지 않은 핵심 내용 · ' + missing.map(u => u.title).join(', ')
                        : '핵심 내용이 모두 항목에 연결되었습니다.'));
                add.disabled = cards.length >= 8;
                for (const card of cards) card.remove.disabled = cards.length <= 1;
                renumber();
            }
            function addCriterion(saved) {
                const label = input(saved.label || '', 120);
                const goal = area(saved.goal || '', 2, 300);
                goal.placeholder = '이 항목에서 학생이 문답으로 보여야 할 수행 (예: 온도 차이의 까닭을 자기 말로 설명한다)';
                const levels = [];
                const levelList = group('ojei-stack');
                const unobserved = el('select');
                function updateLevels() {
                    const chosen = unobserved.value;
                    unobserved.replaceChildren(new Option('점수를 선택하세요', ''));
                    const scores = [...new Set(levels.map(l => l.score.value).filter(v => v !== ''))].sort((a, b) => a - b);
                    for (const value of scores) unobserved.add(new Option(value + '점', value));
                    unobserved.value = scores.includes(chosen) ? chosen : '';
                    addLevel.disabled = levels.length >= 10;
                    for (const level of levels) level.remove.disabled = levels.length <= 2;
                    renumber();
                }
                function addScore(score, description, achievementLevel = '') {
                    const s = el('input'); s.type = 'number'; s.min = 0; s.max = 100; s.value = score;
                    const d = area(description, 2, 500);
                    const achievement = input(achievementLevel, 40);
                    const remove = button('삭제', () => { levels.splice(levels.indexOf(level), 1); line.remove(); updateLevels(); markDirty(); });
                    const level = {score: s, description: d, achievement, remove};
                    const line = group('ojei-level ojei-grade-level ojei-grade-level--achievement', field('성취수준 이름', achievement), field('수행 기준', d), field('점수', s), ro ? null : remove);
                    levels.push(level); levelList.append(line); s.addEventListener('input', updateLevels); updateLevels();
                }
                const addLevel = button('단계 추가', () => { addScore('', ''); markDirty(); });
                const unitChecks = units.map(unit => {
                    const c = check(KINDS[unit.kind] + ' · ' + unit.title + (unit.core ? ' (핵심)' : ''), (saved.units || []).includes(unit.id));
                    c.box.addEventListener('change', updateCoverage);
                    return {id: unit.id, ...c};
                });
                const remove = button('항목 삭제', () => { cards.splice(cards.indexOf(card), 1); node.remove(); updateCoverage(); markDirty(); });
                const labelField = field('평가 항목', label);
                const standardCodes = new Set(saved.standardCodes || []);
                const standardBox = el('fieldset', 'ojei-units');
                function syncStandards() {
                    const standards = standardList.read().filter(s => s.code);
                    const byCode = new Map(standards.map(s => [s.code, s.text]));
                    for (const code of standardCodes) if (!byCode.has(code)) byCode.set(code, '현재 성취기준 목록에 없음');
                    standardBox.replaceChildren(el('legend', '', '연결 성취기준'));
                    for (const [code, text] of byCode) {
                        const choice = check(code + ' · ' + text, standardCodes.has(code));
                        choice.box.addEventListener('change', () => { if (choice.box.checked) standardCodes.add(code); else standardCodes.delete(code); markDirty(); });
                        standardBox.append(choice.label);
                    }
                    if (!byCode.size) standardBox.append(el('p', 'ojei-meta', '위 성취기준에 코드와 내용을 추가하세요. 소크라테스 문답은 항목마다 성취기준 연결이 필요합니다.'));
                }
                const card = {label, goal, levels, unobserved, standardCodes, syncStandards, units: unitChecks, remove, heading: labelField.firstChild};
                const unitBox = el('fieldset', 'ojei-units');
                unitBox.append(el('legend', '', '다루는 학습 내용'), ...(unitChecks.length ? unitChecks.map(c => c.label)
                    : [el('p', 'ojei-meta', '1단계에 적은 학습 내용이 없습니다.')]));
                const node = group('ojei-card', group('ojei-card-head', labelField, ro ? null : remove),
                    field('평가 방법', goal), standardBox, unitBox, el('strong', '', '등급별 수행 기준'), levelList, ro ? null : addLevel,
                    field(current.mode === 'socratic' ? '시간 종료 시 기본점수' : '답변 근거가 없을 때의 점수', unobserved),
                    current.mode === 'socratic' ? el('p', 'ojei-meta', '응시 시간이나 배포 마감으로 종료될 때 확인이 부족하거나 판독이 충돌한 항목에는 선택한 기본점수를 적용합니다. 시간 종료 전 자발적으로 마친 경우의 미관찰·충돌은 판정을 유보합니다.') : null);
                cards.push(card); list.append(node);
                syncStandards();
                if (saved.levels?.length) for (const level of saved.levels) addScore(level.score, level.description, level.achievementLevel || '');
                else { addScore(10, ''); addScore(5, ''); addScore(0, '학생의 답변에서 이 기준에 해당하는 수행이 아직 드러나지 않았다.'); }
                if (Number.isInteger(saved.unobservedScore)) unobserved.value = String(saved.unobservedScore);
                updateCoverage();
            }
            function clear() { cards.splice(0); list.replaceChildren(); }
            const add = button('평가 항목 추가', () => { addCriterion({}); markDirty(); });
            const aiDraft = button('AI 초안', async () => {
                if (cards.some(c => c.label.value.trim()) && !(await ask('AI 초안으로 바꿀까요?', '지금 화면의 항목을 AI 초안으로 바꿉니다. 저장 전까지는 되돌릴 수 있습니다.', '바꾸기'))) return;
                aiDraft.disabled = true; say('학습 내용으로 루브릭 초안을 만들고 있습니다.');
                try {
                    const result = await api(endpoint('ai/rubric'), {learningGoals:goalList.read().filter(Boolean),standards:standardList.read().filter(item => item.text)});
                    clear(); result.rubric.forEach(addCriterion); dirty = true;
                    say('초안을 넣었습니다. 항목·목표·점수 조건을 읽고 고친 뒤 저장하세요.');
                } catch (err) { say(err.message, true); }
                aiDraft.disabled = false;
            });
            const templates = button('기본안·보관함', async () => {
                const items = (await libraryItems()).filter(i => i.kind === 'rubric');
                const list2 = group('ojei-list');
                for (const item of items) list2.append(group('ojei-row', group('ojei-grow', group('ojei-row-title', el('strong', '', item.title), item.builtin ? badge('기본안') : badge('보관함')),
                    el('p', 'ojei-meta', item.summary)), button('가져오기', async () => {
                    if (dirty && !(await ask('저장하지 않은 변경을 버릴까요?', '가져오면 지금 화면의 루브릭이 바뀝니다.', '가져오기'))) return;
                    try { current = await api(endpoint('import'), {library: String(item.id)}); closeDialog(); dirty = false; show(); say(item.title + '을(를) 가져왔습니다.'); }
                    catch (err) { say(err.message, true); }
                })));
                openDialog('루브릭 가져오기', items.length ? list2 : group('ojei-empty', el('p', '', '가져올 루브릭이 없습니다.')), [button('닫기', closeDialog)]);
            });
            current.rubric.forEach(addCriterion);
            standardList.node.addEventListener('input', () => cards.forEach(card => card.syncStandards()));
            standardList.node.addEventListener('click', () => queueMicrotask(() => cards.forEach(card => card.syncStandards())));
            function read() {
                return cards.map(card => {
                    const levels = card.levels.map(l => ({score: Number(l.score.value), description: l.description.value.trim(), ...(l.achievement.value.trim() ? {achievementLevel:l.achievement.value.trim()} : {})}));
                    if (!card.label.value.trim() || levels.some(l => !l.description || isNaN(l.score))) {
                        throw new Error('평가 항목 이름과 등급별 수행 기준·점수를 모두 입력하세요.');
                    }
                    if (card.unobserved.value === '') throw new Error(card.label.value.trim() + ' 항목에서 근거가 없을 때의 점수를 고르세요.');
                    return {label: card.label.value.trim(), goal: card.goal.value.trim(), units: card.units.filter(u => u.box.checked).map(u => u.id),
                        levels, unobservedScore: Number(card.unobserved.value), ...(card.standardCodes.size ? {standardCodes:[...card.standardCodes]} : {})};
                });
            }
            const send = (confirm, control) => {
                let rubric;
                try { rubric = read(); } catch (err) { say(err.message, true); return; }
                submit('criteria', {rubric, confirm, learningGoals: goalList.read().filter(Boolean), standards: standardList.read().filter(item => item.text)},
                    confirm ? 'design' : null, confirm ? '기준을 확정했습니다.' : '저장했습니다.', control);
            };
            const saveDraft = button('임시 저장', () => send(false, saveDraft));
            const confirm = button('기준 확정 · 문답 설계로', () => send(true, confirm), 'primary');
            if (!ro) actions.append(templates, button('보관함에 저장', () => saveToLibrary('rubric')));
            panel.append(lockNote() || el('p', 'ojei-meta', '평가 항목 이름은 학생에게 공개됩니다. 평가 방법과 등급별 수행 기준은 교사와 AI만 봅니다.'),
                group('ojei-columns', goalList.node, standardList.node),
                group('ojei-toolbar', el('h3', '', '평가 기준'), group('ojei-actions', totalLine, ro ? null : add, !ro && current.aiAvailable ? aiDraft : null)),
                list, coverage,
                ro ? footer(button('문답 설계 보기', () => go('design'), 'primary')) : footer(saveDraft, confirm));
            if (!current.rubric.length) addCriterion({});
            if (ro) panel.querySelectorAll('input, textarea, select').forEach(node => { node.disabled = true; });
            dirty = false;
        }

        // ---------------- 3. Design ----------------
        const AIMS = {explain: '설명', justify: '근거', mechanism: '과정', example: '사례', counter: '반례·한계', transfer: '다른 상황 적용', compare: '비교', decide: '선택과 이유', revise: '다시 설명'};
        const MODES = [['socratic', '소크라테스 문답'], ['fixed', '공통 질문'], ['hybrid', '혼합'], ['adaptive', '적응형']];
        const MODE_NOTE = {
            fixed: '모든 학생에게 같은 핵심 질문에 답할 기회를 줍니다. 답에서 더 확인할 내용이 있으면 남은 횟수 안에서 학생이 한 말에 맞춰 이어 묻습니다. 교사가 작성한 보충 질문도 사용할 수 있습니다.',
            hybrid: '항목마다 교사 질문으로 시작하고, 꼬리질문은 AI가 학생의 답에 맞춰 이어 갑니다. 모든 학생이 같은 확인 목표를 거칩니다.',
            adaptive: '교사가 승인한 시작 질문으로 열고, AI가 확인 목표를 따라 학생의 답에 맞춰 묻습니다. 질문 문장은 학생마다 달라도 확인 목표는 같습니다.',
            socratic: '미리 정한 문항이나 질문 수 상한 없이, 학생이 한 말과 아직 확인하지 못한 수행을 바탕으로 첫 질문부터 생성합니다. 성취기준·성취수준과 루브릭에 연결된 계획을 교사가 검토합니다.',
        };
        function hasTopicPacing(plan) {
            return plan?.pacing?.kind === 'topic_time' && plan.pacing.version === 1 && plan.pacing.reviewPercent === 10;
        }
        function topicPacingMarker() { return {kind:'topic_time',version:1,reviewPercent:10}; }
        function topicPacingText(minutes, criteria, enabled) {
            if (!enabled) return '기존 배포본은 주제별 시간배분 없이 원래 진행 방식을 유지합니다.';
            if (!minutes || !criteria) return '시간 제한 없이 근거를 따라 이어 묻고, 필요한 주제를 다시 확인합니다.';
            const number = value => new Intl.NumberFormat('ko-KR',{maximumFractionDigits:1}).format(value);
            return '주제별 권장 약 ' + number(minutes * .9 / criteria) + '분 · 마지막 재확인 약 ' + number(minutes * .1)
                + '분. 주제 시간은 질문이 나온 뒤 답을 제출할 때까지 셉니다. 전체 마감 전에는 주제 권장시간이 지나도 작성 중인 답변을 끊지 않습니다. 답변을 받은 뒤 다음 주제로 넘어갈지 정합니다. AI 응답을 기다리는 동안에도 전체 마감 시각은 유지됩니다.';
        }
        function stepSocraticDesign() {
            const ro = locked();
            const seg = group('ojei-segmented'); seg.setAttribute('role', 'group'); seg.setAttribute('aria-label', '문답 방식');
            for (const [key, label] of MODES) {
                const control = button(label, async () => {
                    if (ro || key === 'socratic') return;
                    if (dirty && !(await ask('저장하지 않은 변경을 버릴까요?', '다른 방식으로 이동하면 현재 화면의 계획 입력은 저장하지 않습니다.', '방식 바꾸기'))) return;
                    panel.replaceChildren(); stepDesign(key); dirty = true;
                });
                control.dataset.mode = key; control.setAttribute('aria-pressed', String(key === 'socratic')); control.disabled = ro;
                seg.append(control);
            }
            const rows = [];
            const plan = group('ojei-stack');
            const pacingEnabled = !ro || hasTopicPacing(current.blueprint);
            const pacingNote = el('p', 'ojei-meta'); pacingNote.dataset.topicPacingDescription = '';
            const saved = current.blueprint?.kind === 'socratic' ? current.blueprint.criteria : [];
            for (const [index, criterion] of current.rubric.entries()) {
                const evidence = area(saved[index]?.evidence || '', 3, 600);
                const publicContext = area(saved[index]?.publicContext || '', 4, 1200);
                evidence.placeholder = '어떤 설명·판단·적용이 나타나면 수행을 확인할 수 있나요?';
                publicContext.placeholder = '학생에게 제공해도 되는 상황과 자료만 적으세요. 정답이나 비공개 판정 문장은 넣지 마세요.';
                evidence.disabled = publicContext.disabled = ro;
                rows.push({evidence, publicContext});
                const mapping = group('ojei-stack', el('p', 'ojei-meta', '성취기준 · ' + ((criterion.standardCodes || []).join(', ') || '연결하지 않았습니다. 평가 기준에서 추가하세요.')),
                    el('p', 'ojei-meta', '성취수준 · ' + criterion.levels.map(level => (level.achievementLevel || '이름 미입력') + ' · ' + level.score + '점').join(' / ')));
                const rubric = el('details'); rubric.append(el('summary', '', '루브릭 수행 기준'), ...criterion.levels.map(level => el('p', '', (level.achievementLevel || '이름 미입력') + ' · ' + level.score + '점 · ' + level.description)));
                plan.append(group('ojei-card', group('ojei-card-head', el('h3', '', (index + 1) + '. ' + criterion.label), badge(criterion.max + '점')),
                    mapping, rubric, field('확인할 수행과 근거', evidence), field('학생에게 공개할 맥락', publicContext)));
            }
            const timed = check('응시 시간 제한 사용', current.durationMinutes > 0);
            const minutes = el('input'); minutes.type = 'number'; minutes.min = 1; minutes.max = 1440; minutes.value = current.durationMinutes || 40; minutes.required = true;
            const duration = field('학생 한 명의 응시 시간 (분)', minutes);
            const showTime = () => { duration.hidden = !timed.box.checked; pacingNote.textContent = topicPacingText(timed.box.checked ? Number(minutes.value) : 0, current.rubric.length, pacingEnabled); };
            timed.box.addEventListener('change', showTime); minutes.addEventListener('input', showTime); showTime();
            timed.box.disabled = minutes.disabled = ro;
            function readDesign() {
                return {mode:'socratic', limit:null, durationMinutes:timed.box.checked ? Number(minutes.value) : 0,
                    blueprint:{kind:'socratic',version:1,...(pacingEnabled ? {pacing:topicPacingMarker()} : {}),criteria:rows.map(row => ({evidence:row.evidence.value.trim(),publicContext:row.publicContext.value.trim()}))}};
            }
            function save(toReview) {
                if (timed.box.checked && !minutes.reportValidity()) return;
                submit('design', {...readDesign(),approve:false}, toReview ? 'review' : null, '수행 확인 계획을 저장했습니다.', toReview ? review : draft);
            }
            const draft = button('임시 저장', () => save(false));
            const review = button('저장 후 검토', () => save(true), 'primary');
            const rehearse = button('직접 해 보기', () => { if (!timed.box.checked || minutes.reportValidity()) rehearsal(readDesign()); });
            rehearse.disabled = !current.aiAvailable;
            panel.append(el('h2', '', '문답 설계'), group('ojei-toolbar', seg, rehearse), el('p', 'ojei-meta', MODE_NOTE.socratic),
                ...(!current.standards?.some(s => s.code) ? [group('ojei-notice', el('p', '', '성취기준 코드와 항목별 성취수준 이름을 먼저 연결하세요.'), button('평가 기준 검토', () => go('goals')))] : []),
                pacingNote, plan, group('ojei-card', timed.label, duration, el('p', 'ojei-meta', '질문 수로 종료하지 않습니다. 시간·배포 마감 시 확인 부족과 판독 충돌에는 루브릭 기본점수를 구분 표시합니다. 학생이 그전에 평가 마치기를 선택하면 미관찰·불확실 항목의 판정을 유보합니다.')),
                settingsCard('socratic'), ro ? footer(button('검토 보기', () => go('review'), 'primary')) : footer(draft, review));
            dirty = false;
        }
        function stepDesign(modeOverride = null) {
            if ((typeof modeOverride === 'string' ? modeOverride : current.mode) === 'socratic') { stepSocraticDesign(); return; }
            const ro = locked();
            panel.append(el('h2','','문답 설계'));
            const profile=current.persona||{};
            panel.append(group('ojei-toolbar',el('strong','',(profile.subject||SUBJECTS[0])+' · '+(TONES[profile.tone]||TONES.calm)),
                ro?null:button('교과·말투 수정',async()=>{await go('content');if(step==='content')panel.querySelector('[aria-label="교과"]')?.focus();})));
            let mode = typeof modeOverride === 'string' ? modeOverride : current.mode || 'fixed';
            const unitTitle = Object.fromEntries(current.units.map(unit => [unit.id, unit.title]));
            const privateUnits = current.units.filter(u => !u.public);
            const misconceptionUnits = current.units.filter(u => u.kind === 'misconception');
            const maxQuestions = 32;
            const limit = el('input'); limit.type = 'number'; limit.min = 2; limit.max = maxQuestions; limit.value = current.limit; limit.required = true;
            const timed = check('응시 시간 제한 사용', current.durationMinutes > 0);
            const minutes = el('input'); minutes.type = 'number'; minutes.min = 1; minutes.max = 1440; minutes.required = true;
            minutes.value = current.durationMinutes || 50;
            const durationField = field('학생 한 명의 응시 시간 (분)', minutes);
            durationField.hidden = !timed.box.checked;
            const timeNote = el('p', 'ojei-meta');
            function showTimeSetting() {
                durationField.hidden = !timed.box.checked;
                timeNote.textContent = timed.box.checked
                    ? '응시 시작부터 남은 시간에 맞춰 다음 확인 목표로 넘어갑니다. 시간 종료 전에 제시한 마지막 질문은 최대 2분 더 답할 수 있습니다.'
                    : '학생별 시간 제한 없이 진행합니다. 배포할 때 정한 마감 시각은 적용됩니다.';
            }
            timed.box.addEventListener('change', showTimeSetting);
            showTimeSetting();
            const count = el('p', 'ojei-meta');
            let customLimit = current.limit !== 8 || current.blueprint || current.rubric.some(c => c.coreQuestions?.length)
                || ['design_approved', 'deployed'].includes(current.status);
            limit.addEventListener('input', () => { customLimit = true; update(); });
            const seg = group('ojei-segmented');
            seg.setAttribute('role', 'group'); seg.setAttribute('aria-label', '문답 방식');
            const note = el('p', 'ojei-meta');
            const questionArea = group('ojei-stack');
            const blueprintArea = group('ojei-stack');
            const blocks = [];
            const plans = [];
            const oral = current.oralTasks;
            const oralFields = new Map();
            if (oral) {
                panel.append(group('ojei-card', el('h3', '', '학생 안내'), el('p', 'ojei-pre', oral.instructions),
                    el('h3', '', '교사용 도움 범위'), el('p', 'ojei-pre', oral.answerPolicy)));
            }
            function update() {
                const pairs = blocks.flatMap(b => b.pairs);
                const questions = pairs.filter(p => p.question.value.trim()).length;
                const follow = pairs.filter(p => p.followUp.value.trim()).length
                    + [...oralFields.values()].flatMap(fields => fields.extra).filter(node => node.value.trim()).length;
                const targets = plans.reduce((n, p) => n + p.targets.length, 0);
                const needed = mode === 'fixed' ? questions : targets;
                // Each question or target needs room for at least one follow-up when the first answer falls short.
                if (!customLimit) limit.value = Math.min(maxQuestions, Math.max(current.limit, needed * 2));
                const spare = Number(limit.value) - needed;
                count.textContent = (mode === 'fixed' ? '공통 질문 ' + questions + '개 · 보충 질문 ' + follow + '개' : '확인 목표 ' + targets + '개')
                    + ' · 최대 ' + limit.value + '문항';
                if (needed > 0) {
                    const core = mode === 'fixed' ? '공통 질문을 모두 물으면' : '확인 목표를 하나씩 물으면';
                    if (spare < 0) count.textContent += ' · 모든 학생에게 질문할 기회를 주려면 상한을 늘리거나 목표를 줄여 주세요.';
                    else if (spare === 0) count.textContent += ' · ' + core + ' 후속 질문은 0회입니다. 첫 답이 “모르겠어요”여도 다음 목표로 넘어갈 수 있습니다.';
                    else count.textContent += ' · ' + core + ' 전체 상한까지 ' + spare + '문항의 여유가 있습니다. 한 목표의 평가 질문은 첫 질문을 포함해 최대 4문항입니다. 답변 내용과 남은 시간에 따라 다음 목표로 넘어갑니다.';
                }
                count.classList.toggle('ojei-error', needed > 0 && spare <= 0);
                for (const block of blocks) {
                    block.add.disabled = pairs.length >= maxQuestions;
                    for (const pair of block.pairs) pair.remove.disabled = block.pairs.length <= 1;
                }
            }
            function renderMode() {
                seg.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.mode === mode)));
                note.textContent = MODE_NOTE[mode] + (mode !== 'fixed' && !current.aiAvailable ? ' AI 작업이 배정되지 않아 승인할 수 없습니다.' : '');
                questionArea.hidden = mode === 'adaptive';
                blueprintArea.hidden = mode === 'fixed';
                rehearse.hidden = !current.aiAvailable || (ro && mode === 'fixed' && (current.settings.engine || 1) < 2);
                questionArea.querySelectorAll('.ojei-question-hint').forEach(n => { n.textContent = mode === 'hybrid' ? '항목을 여는 교사 질문 (보충 질문은 쓰지 않고 AI가 이어 묻습니다)' : ''; });
                update();
            }
            for (const [key, label] of MODES) {
                const b = button(label, async () => {
                    if (ro || mode === key) return;
                    if (key === 'socratic') {
                        if (dirty && !(await ask('저장하지 않은 변경을 버릴까요?', '다른 방식으로 이동하면 현재 화면의 질문 입력은 저장하지 않습니다.', '방식 바꾸기'))) return;
                        panel.replaceChildren(); stepSocraticDesign(); dirty = true; return;
                    }
                    mode = key; markDirty(); renderMode();
                });
                b.dataset.mode = key;
                seg.append(b);
            }
            current.rubric.forEach((criterion, index) => {
                const pairs = [];
                const list = group('ojei-stack');
                function addPair(saved = {}) {
                    const question = area(saved.question || '', 2, 500);
                    question.placeholder = '모든 학생에게 물을 질문';
                    const followUp = area(saved.followUp || '', 2, 500);
                    followUp.placeholder = '답이 불분명할 때 한 번 더 묻는 질문 (선택)';
                    const remove = button('질문 삭제', () => { pairs.splice(pairs.indexOf(pair), 1); box.remove(); update(); markDirty(); });
                    const pair = {question, followUp, remove};
                    const box = group('ojei-core', field('공통 질문', question), field('보충 질문', followUp), ro ? null : remove);
                    const target = 'c' + (index + 1) + 't' + (pairs.length + 1);
                    const task = oral?.problems.find(item => item.target === target);
                    if (task) {
                        const extra = task.followUps.slice(1).map((text, n) => {
                            const node = area(text, 2, 500);
                            box.append(field('보충 질문 후보 ' + (n + 2), node));
                            node.addEventListener('input', update);
                            return node;
                        });
                        for (const id of task.materialIds) {
                            const m = oral.materials.find(item => item.id === id);
                            if (m) box.append(el('p', 'ojei-meta', (m.visibility === 'student' ? '학생에게 표시 · ' : '교사용 · ') + m.title));
                        }
                        oralFields.set(task.target, {question, followUp, extra});
                    }
                    pairs.push(pair); list.append(box);
                    question.addEventListener('input', update); followUp.addEventListener('input', update);
                }
                const add = button('질문 추가', () => { addPair(); update(); markDirty(); });
                (criterion.coreQuestions?.length ? criterion.coreQuestions : [{}]).forEach(addPair);
                blocks.push({pairs, add});
                const linked = (criterion.units || []).map(id => unitTitle[id]).filter(Boolean);
                questionArea.append(group('ojei-card', group('ojei-card-head', el('h3', '', (index + 1) + '. ' + criterion.label), badge(criterion.max + '점')),
                    criterion.goal ? el('p', 'ojei-meta', '학습 목표 · ' + criterion.goal) : null,
                    linked.length ? el('p', 'ojei-meta', '확인할 학습 내용 · ' + linked.join(', ')) : null,
                    el('p', 'ojei-meta ojei-question-hint'), list, ro ? null : add));
            });
            function planEditor(criterion, index, saved) {
                const plan = {targets: [], openers: [], misconceptions: []};
                const targetList = group('ojei-stack');
                function addTarget(t = {aim: 'explain', units: criterion.units || [], evidence: ''}) {
                    const aim = el('select');
                    for (const [key, label] of Object.entries(AIMS)) aim.add(new Option(label, key));
                    aim.value = t.aim;
                    const evidence = input(t.evidence || '', 200); evidence.placeholder = '학생 발언에서 무엇이 보이면 충족인가요?';
                    const unitChecks = privateUnits.map(u => ({id: u.id, ...check(u.title, (t.units || []).includes(u.id))}));
                    const unitBox = el('details'); unitBox.append(el('summary', '', '확인할 학습 내용'), group('ojei-checklist', ...unitChecks.map(c => c.label)));
                    const remove = button('삭제', () => { plan.targets.splice(plan.targets.indexOf(target), 1); row.remove(); update(); markDirty(); });
                    const target = {aim, evidence, units: unitChecks, remove};
                    const row = group('ojei-card ojei-target', group('ojei-unit-head', field('확인 목표', aim), field('충족 기준', evidence), ro ? null : remove), unitBox);
                    plan.targets.push(target); targetList.append(row);
                    unitChecks.forEach(c => c.box.addEventListener('change', markDirty));
                    update();
                }
                const openerList = group('ojei-stack');
                function addOpener(text = '') {
                    const q = area(text, 2, 300); q.placeholder = '공개 주제의 상황만 쓰고 정답이나 자료 문장을 넣지 마세요.';
                    const remove = button('삭제', () => { plan.openers.splice(plan.openers.indexOf(q), 1); line.remove(); markDirty(); });
                    const line = group('ojei-level ojei-opener', field('질문 ' + (plan.openers.length + 1), q), ro ? null : remove);
                    plan.openers.push(q); openerList.append(line);
                }
                const misconceptionChecks = misconceptionUnits.map(u => ({id: u.id, ...check(u.title, (saved.misconceptions || []).includes(u.id))}));
                (saved.targets?.length ? saved.targets : [{aim: 'explain', units: criterion.units || [], evidence: ''}]).forEach(addTarget);
                (saved.openers?.length ? saved.openers : ['']).forEach(addOpener);
                const addT = button('확인 목표 추가', () => { if (plan.targets.length < 4) { addTarget(); markDirty(); } });
                const addO = button('시작 질문 추가', () => { if (plan.openers.length < 3) { addOpener(); markDirty(); } });
                plan.read = () => ({
                    targets: plan.targets.map(t => ({aim: t.aim.value, evidence: t.evidence.value.trim(), units: t.units.filter(u => u.box.checked).map(u => u.id)})),
                    openers: plan.openers.map(q => q.value.trim()).filter(Boolean),
                    misconceptions: misconceptionChecks.filter(c => c.box.checked).map(c => c.id),
                });
                const node = group('ojei-card', group('ojei-card-head', el('h3', '', (index + 1) + '. ' + criterion.label), badge(criterion.max + '점')),
                    criterion.goal ? el('p', 'ojei-meta', '학습 목표 · ' + criterion.goal) : null,
                    el('strong', '', '확인 목표'), targetList, ro ? null : addT,
                    el('strong', 'ojei-adaptive-only', '시작 질문'), openerList, ro ? null : addO,
                    misconceptionChecks.length ? group('ojei-stack', el('strong', '', '되물어 볼 오개념'), group('ojei-checklist', ...misconceptionChecks.map(c => c.label))) : null);
                return {plan, node};
            }
            function renderPlans(blueprint) {
                plans.splice(0);
                const nodes = current.rubric.map((criterion, index) => {
                    const {plan, node} = planEditor(criterion, index, blueprint?.criteria?.[index] || {});
                    plans.push(plan);
                    return node;
                });
                planList.replaceChildren(...nodes);
                update();
            }
            const planList = group('ojei-stack');
            const makePlan = button('설계도 만들기', async () => {
                if (!(await ask('AI 설계도로 바꿀까요?', '지금 화면의 확인 목표와 시작 질문을 AI 설계도로 바꿉니다. 저장 전까지는 되돌릴 수 있습니다.', '바꾸기'))) return;
                makePlan.disabled = true; say('학습 내용과 루브릭으로 설계도를 만들고 있습니다.');
                try {
                    const result = await api(endpoint('ai/blueprint'), {mode});
                    renderPlans(result.blueprint); dirty = true; say('설계도를 넣었습니다. 확인 목표와 시작 질문을 읽고 고친 뒤 승인하세요.');
                } catch (err) { say(err.message, true); }
                makePlan.disabled = false;
            });
            blueprintArea.append(group('ojei-toolbar', el('h3', '', '설계도'), current.aiAvailable && !ro ? makePlan : null),
                el('p', 'ojei-meta', '항목마다 모든 학생이 거쳐야 할 확인 목표를 정합니다. 남은 질문 수와 응시 시간에 맞춰 다음 목표로 넘어갑니다.'),
                planList);
            renderPlans(current.blueprint);
            function readQuestions() {
                return current.rubric.map((criterion, index) => blocks[index].pairs.map(p => ({question: p.question.value.trim(), followUp: p.followUp.value.trim()})));
            }
            function readBlueprint() { return {criteria: plans.map(p => p.read())}; }
            function readDesign() {
                return {mode, questions: readQuestions(), limit: Number(limit.value), durationMinutes: timed.box.checked ? Number(minutes.value) : 0,
                    ...(mode === 'fixed' ? {} : {blueprint: readBlueprint()}),
                    ...(oral ? {oralTasks: {...oral, problems: oral.problems.map(task => {
                        const fields = oralFields.get(task.target);
                        return fields ? {...task, prompt: fields.question.value.trim(),
                            followUps: [fields.followUp, ...fields.extra].map(node => node.value.trim()).filter(Boolean)} : task;
                    })}} : {})};
            }
            async function previewQuestions() {
                const design = readDesign();
                const entries = [];
                current.rubric.forEach((criterion, index) => {
                    const add = (kind, question) => { if (question) entries.push({label: criterion.label, kind, question}); };
                    if (mode !== 'adaptive') for (const [qi, pair] of design.questions[index].entries()) {
                        add('공통 질문', pair.question);
                        if (mode === 'fixed') {
                            const task = design.oralTasks?.problems.find(item => item.target === 'c' + (index + 1) + 't' + (qi + 1));
                            for (const prompt of task?.followUps || [pair.followUp]) add('보충 질문', prompt);
                        }
                    }
                    if (mode !== 'fixed') for (const q of design.blueprint.criteria[index].openers) add('시작 질문', q);
                });
                if (!entries.length) { say('미리 볼 공통 질문이나 시작 질문을 먼저 입력하세요.', true); return; }
                const result = group('ojei-stack', el('p', 'ojei-meta', '학생에게 표시할 질문을 불러오고 있습니다.'));
                const profile = current.persona || {};
                openDialog('학생에게 보일 질문', group('ojei-stack', el('p', 'ojei-meta', (profile.subject || SUBJECTS[0]) + ' · ' + (TONES[profile.tone] || TONES.calm)), result),
                    [button('닫기', closeDialog)]);
                try {
                    const {questions} = await api(endpoint('persona-preview'), {questions: entries.map(entry => entry.question)});
                    if (!Array.isArray(questions) || questions.length !== entries.length || questions.some(q => typeof q !== 'string' || !q.trim())) {
                        throw new Error('질문 문구를 확인할 수 없습니다. 다시 시도하세요.');
                    }
                    result.replaceChildren(...entries.map((entry, index) => group('ojei-core',
                        el('small', 'ojei-meta', entry.label + ' · ' + entry.kind), el('p', 'ojei-pre', questions[index]))));
                } catch (err) { result.replaceChildren(el('p', 'ojei-meta ojei-error', err.message)); }
            }
            function saveDesign(toReview) {
                if (!limit.reportValidity() || (timed.box.checked && !minutes.reportValidity())) return;
                submit('design', {...readDesign(), approve: false}, toReview ? 'review' : null,
                    '저장했습니다.', toReview ? approve : saveDraft);
            }
            const saveDraft = button('임시 저장', () => saveDesign(false));
            const approve = button('저장 후 검토', () => saveDesign(true), 'primary');
            const rehearse = button('직접 해 보기', () => {
                if (limit.reportValidity()) rehearsal(readDesign());
            });
            const preview = button('학생 질문 미리보기', previewQuestions);
            if (ro) panel.append(lockNote());
            panel.append(group('ojei-card', group('ojei-toolbar', seg, group('ojei-actions', preview, rehearse)), note),
                questionArea, blueprintArea, group('ojei-card', field('최대 질문 수 (2~32)', limit), count, timed.label, durationField, timeNote), settingsCard(mode),
                ro ? footer(button('검토 보기', () => go('review'), 'primary')) : footer(saveDraft, approve));
            renderMode();
            if (ro) panel.querySelectorAll('.ojei-card input:not(.ojei-setting), .ojei-card textarea, .ojei-card select:not(.ojei-setting)').forEach(node => { if (!node.closest('[data-ojei-participation-settings]')) node.disabled = true; });
            dirty = false;
        }
        function settingsCard(mode = current.mode) {
            const s = current.settings;
            const practice = check('시작 전 연습 문답 보여 주기', s.practice);
            const reflection = check('끝난 뒤 성찰 질문 하기 (채점하지 않음)', s.reflection);
            const socratic = mode === 'socratic' || current.mode === 'socratic';
            const publish = check(socratic ? '자동 공개 사용 안 함 · 교사 검토 후 직접 공개' : '채점 직후 학생에게 자동 공개 (채점 근거가 엇갈리면 교사 확인 후 공개)', socratic ? false : s.publishImmediately);
            publish.box.disabled = socratic;
            const reveal = check('모든 대상이 마감되면 결과와 함께 핵심 학습 내용 공개', s.revealAfterClose);
            const threshold = el('input'); threshold.type = 'number'; threshold.min = 1; threshold.max = 20; threshold.value = s.signalThreshold;
            [practice, reflection, publish, reveal].forEach(c => c.box.classList.add('ojei-setting'));
            threshold.classList.add('ojei-setting');
            const save = button('저장', async () => {
                try {
                    current = await api(endpoint('settings'), {settings: {practice: practice.box.checked, reflection: reflection.box.checked,
                        publishImmediately: publish.box.checked, revealAfterClose: reveal.box.checked, signalThreshold: Number(threshold.value)}});
                    say('응시 설정을 저장했습니다.');
                } catch (err) { say(err.message, true); }
            });
            const card = group('ojei-card ojei-settings', group('ojei-toolbar', el('h3', '', '응시 설정'), save),
                el('p', 'ojei-meta', '배포한 뒤에도 바꿀 수 있습니다.'), practice.label, reflection.label, publish.label,
                ...(socratic ? [el('p', 'ojei-meta', s.publishImmediately ? '기존 자동 공개 저장값은 이 방식에서 사용하지 않습니다. 응시 설정을 직접 저장하면 사용 안 함으로 정리됩니다.' : '소크라테스 문답의 점수와 문서는 교사가 검토·승인한 뒤 직접 공개합니다.')] : []), reveal.label,
                field('이탈 신호 확인 기준 (회)', threshold));
            if (cfg.participationAvailable && window.OJP?.participation?.mountSettings) {
                const shared = group('ojei-card');
                shared.dataset.ojeiParticipationSettings = '';
                card.append(shared);
                window.OJP.participation.mountSettings(shared, {scope:{source:'oj-essay-interview',assignment:String(current.id),deployment:'draft'}});
            }
            return card;
        }
        function rehearsal(design) {
            const messages = [];
            let ledger = null;
            const log = group('ojei-stack ojei-rehearsal');
            const inputBox = area('', 2, 6000); inputBox.placeholder = '학생처럼 답해 보세요.';
            const sendButton = button('보내기', () => turn(), 'primary');
            const status = el('p', 'ojei-meta');
            function bubble(role, text, extra) {
                const message = group('ojei-rehearse-' + role, el('strong', '', role === 'assistant' ? 'AI 질문' : '나'), el('p', 'ojei-pre', text), extra || null);
                log.append(message);
                return message;
            }
            function analysisNote(result) {
                const b = result.basis;
                if (!b) return null;
                if (b.mode === 'socratic') {
                    const purposes = {diagnose:'현재 이해 확인',clarify:'뜻과 근거 명료화',compare:'비교',apply:'상황 적용',verify:'수행 확인'};
                    return group('ojei-stack', b.publicContext ? el('p', 'ojei-pre', b.publicContext) : null,
                        el('p', 'ojei-meta', (b.criterion || '성취 수행') + ' · ' + (purposes[b.purpose] || '추가 확인') + (b.gap ? ' · 확인할 부분: ' + b.gap : '')));
                }
                return el('p', 'ojei-meta', (b.response ? '직전 답 · ' + (RESPONSES[b.response] || b.response) + ' L' + b.level + ' → ' : '')
                    + AIMS[b.aim] + ' (' + b.criterion + ') · ' + (STAGES[b.action] || b.action) + ' · ' + (QTYPES[b.questionType] || '') + ' 질문 · 지원 ' + (b.support || 1) + '단계');
            }
            async function turn() {
                const text = inputBox.value.trim();
                if (messages.length && !text) return;
                let answer;
                if (text) { messages.push({role: 'student', text}); answer = bubble('student', text); inputBox.value = ''; }
                sendButton.disabled = true; status.textContent = 'AI가 답을 읽고 있습니다.';
                try {
                    const result = await api(endpoint('rehearse'), {mode: design.mode, blueprint: design.blueprint, questions: design.questions, messages, ledger, limit: design.limit});
                    ledger = result.ledger;
                    if (result.finish) { status.textContent = design.mode === 'socratic' ? '현재 문답의 근거로 판정합니다. 실제 응시는 시간·배포 마감 시 확인 부족과 판독 충돌에 루브릭 기본점수를 적용하며, 그전에 자발적으로 마친 경우에는 판정을 유보합니다.' : '모든 확인 목표를 다뤘거나 질문 수를 채웠습니다. 실제 응시라면 여기서 채점합니다.'; inputBox.disabled = true; return; }
                    messages.push({role: 'assistant', text: result.canonicalQuestion || result.question}); bubble('assistant', result.question, analysisNote(result));
                    status.textContent = '질문 ' + messages.filter(m => m.role === 'assistant').length + (design.mode === 'socratic' ? '' : ' / 최대 ' + design.limit);
                } catch (err) {
                    if (answer) { messages.pop(); answer.remove(); inputBox.value = text; }
                    status.textContent = err.message;
                } finally { sendButton.disabled = inputBox.disabled; if (!inputBox.disabled) inputBox.focus(); }
            }
            openDialog('직접 해 보기 · 저장되지 않음', group('ojei-stack', el('p', 'ojei-meta', '지금 화면의 설계(저장 전 포함)로 문답합니다. 각 질문 아래에 AI가 답을 어떻게 읽었는지 교사에게만 보여 줍니다.' + (design.durationMinutes > 0 ? ' 연습에서는 응시 타이머가 작동하지 않습니다.' : '')),
                log, status, inputBox), [button('닫기', closeDialog), sendButton]);
            turn();
        }

        function stepReview() {
            const list = el('dl', 'ojei-dl');
            for (const [label, value] of [['문답 방식', MODES.find(([key]) => key === current.mode)?.[1] || '공통 질문'],
                ['질문 상한', current.mode === 'socratic' ? '없음' : current.limit + '문항'], ['응시 시간', current.durationMinutes ? current.durationMinutes + '분' : '시간 제한 없음']]) {
                list.append(el('dt', '', label), el('dd', '', value));
            }
            const criteria = el('ul', 'ojei-stack');
            const reviewedBlueprint = current.mode === 'socratic' && current.blueprint && !locked() ? {...current.blueprint,pacing:topicPacingMarker()} : current.blueprint;
            const design = {mode:current.mode,limit:current.limit,durationMinutes:current.durationMinutes,
                ...(current.mode === 'socratic' ? {} : {questions:current.rubric.map(c=>c.coreQuestions || [])}),...(current.mode==='fixed'?{}:{blueprint:reviewedBlueprint})};
            if (current.mode === 'socratic') list.append(el('dt', '', '주제별 권장 시간'), el('dd', '', topicPacingText(current.durationMinutes,current.rubric.length,hasTopicPacing(reviewedBlueprint))));
            current.rubric.forEach((c, i) => {
                const item = el('li'); item.append(el('strong', '', c.label + ' · ' + c.max + '점'));
                if(c.goal)item.append(el('p','ojei-meta',c.goal));
                for(const level of c.levels || [])item.append(el('p','ojei-meta',(level.achievementLevel ? level.achievementLevel + ' · ' : '')+level.score+'점 · '+level.description));
                if (current.mode === 'socratic') {
                    item.append(el('p', 'ojei-meta', '연결 성취기준 · ' + ((c.standardCodes || []).join(', ') || '미연결')),
                        el('p', '', '확인할 수행과 근거 · ' + (current.blueprint?.criteria?.[i]?.evidence || '미입력')),
                        el('p', 'ojei-pre', '학생 공개 맥락 · ' + (current.blueprint?.criteria?.[i]?.publicContext || '미입력')));
                    criteria.append(item); return;
                }
                const plan=current.blueprint?.criteria?.[i], questions=[];
                if(current.mode!=='adaptive')for(const [qi,q] of (c.coreQuestions || []).entries()){
                    if(q.question)questions.push('공통 질문 · '+q.question);
                    if(current.mode==='fixed'){
                        const task=current.oralTasks?.problems.find(p=>p.target==='c'+(i+1)+'t'+(qi+1));
                        for(const probe of task?.followUps || [q.followUp])if(probe)questions.push('보충 질문 · '+probe);
                    }
                }
                if(current.mode!=='fixed') {
                    for(const text of plan?.openers || [])questions.push('시작 질문 · '+text);
                    for(const t of plan?.targets || [])item.append(el('p','ojei-meta',(AIMS[t.aim]||t.aim)+' · '+t.evidence));
                }
                for(const question of questions)item.append(el('blockquote','ojei-pre',question));
                if(!questions.length)item.append(el('p','ojei-meta','연결된 발문이 없습니다. 활동 설계에서 확인하세요.'));
                criteria.append(item);
            });
            const approve=button('검토 확정 · 배포로',()=>submit('design',{...design,approve:true},'deploy','검토한 문답 설계를 승인했습니다.',approve),'primary');
            list.append(el('dt','','평가 기준'),el('dd','',current.rubric.length+'개'));
            if(current.updatedAt) list.append(el('dt','','최근 저장'),el('dd','',stamp(current.updatedAt)));
            const details=el('details','ojei-review-details');
            details.append(el('summary','',current.mode === 'socratic' ? '성취기준·루브릭·수행 확인 계획' : '평가 기준·문항 상세'),criteria);
            panel.append(el('h3', '', (locked()?'배포본 검토':'배포 전 검토')+' · v'+current.revision), list, details, footer(button('활동 설계', () => go('design')),
                button('저장본 문답 리허설',()=>rehearsal(design)),allowed('deploy')?button('배포로', () => go('deploy'), 'primary'):approve));
        }
        // ---------------- 4. Deploy ----------------
        function picker(onChange) {
            // D-015: several groups can be checked. The server still takes one group per request, so the sheet sends them in order.
            const box = el('fieldset', 'ojei-stack');
            const contextList = group('ojei-checklist');
            const rows = [];
            box.append(el('legend', '', '그룹'), el('p', 'ojei-meta', '여러 그룹을 고르면 그룹마다 차례로 배포합니다.'), contextList);
            contextList.append(el('p', 'ojei-meta', '담당 그룹을 불러오는 중입니다.'));
            api('contexts').then(contexts => {
                contextList.replaceChildren();
                const groups = contexts.filter(context => context.type === 'group');
                if (!groups.length) contextList.append(el('p', 'ojei-meta', '배포할 수 있는 담당 그룹이 없습니다.'));
                const deployedIds = new Set((current?.targets || []).filter(t => t.type === 'group').map(t => t.contextId));
                for (const context of groups) {
                    const c = check(context.label, false);
                    // Existing rule: a deployed group can be chosen again to add students who joined later.
                    if (deployedIds.has(context.id)) c.label.append(badge('배포 중'));
                    c.box.addEventListener('change', onChange);
                    rows.push({c, context});
                    contextList.append(c.label);
                }
                onChange();
            }).catch(err => { contextList.replaceChildren(el('p', 'ojei-meta ojei-error', err.message)); });
            return {box,
                read: () => rows.filter(r => r.c.box.checked && !r.c.box.disabled).map(r => ({type: r.context.type, id: r.context.id, label: r.context.label})),
                markDone: id => {
                    for (const r of rows) if (r.context.id === id && !r.c.box.disabled) { r.c.box.checked = false; r.c.box.disabled = true; r.c.label.append(badge('이번에 배포함', 'success')); }
                }};
        }
        // D-017: one table lists every deployment of this activity across the teacher's groups.
        function stepDeploy(generation) {
            const deployed = locked();
            const launch = button('새 배포', () => startDeployment(deployed), 'primary');
            launch.dataset.ojeiActiveOnly = '';
            launch.disabled = current.archived === true;
            launch.title = '현재 평가에서 배포할 수 있습니다.';
            const count = current.targets.length;
            const head = group('ojei-section-head', group('ojei-section-title', el('h3', '', '배포'), el('p', 'ojei-meta', '조회된 배포 ' + count + '건')),
                group('ojei-actions', refreshControl(generation), launch));
            panel.append(head, deployed && count ? targetTable() : group('ojei-empty', el('p', '', '아직 배포하지 않았습니다. 새 배포로 그룹과 기간을 고르세요.')));
            dirty = false;
        }
        function startDeployment(deployed) {
            const opens = dateInput(null);
            const closes = dateInput(null);
            const summary = group('ojei-summary');
            const go4 = button('배포', null, 'primary');
            const verb = deployed ? '추가 배포' : '배포';
            let previewId = 0;
            let plans = [];
            let sending = false;
            // Kept while the sheet is open: a retry after a partial failure skips groups that were already deployed.
            const done = new Map();
            const choose = picker(() => { next.disabled = !choose.read().length; });
            const period = el('fieldset', 'ojei-stack');
            period.append(el('legend', '', '기간'), group('ojei-grid-2', field('시작 (비우면 즉시)', opens), field('마감 (비우면 없음)', closes)));
            const inputs = group('ojei-stack', choose.box, period);
            const back = button('이전', () => {
                ++previewId; plans = []; inputs.hidden = false; summary.hidden = true;
                back.hidden = go4.hidden = true; next.hidden = false; next.disabled = !choose.read().length; next.focus();
            });
            const next = button('다음', () => {
                if (opens.value && closes.value && opens.value >= closes.value) {
                    closes.setCustomValidity('마감은 시작보다 늦어야 합니다.'); closes.reportValidity(); return;
                }
                inputs.hidden = next.hidden = true; summary.hidden = back.hidden = go4.hidden = false;
                summary.tabIndex = -1; summary.focus(); preview();
            }, 'primary');
            for (const input of [opens, closes]) input.addEventListener('input', () => closes.setCustomValidity(''));
            next.disabled = back.hidden = go4.hidden = summary.hidden = true;
            const total = current.rubric.reduce((n, c) => n + c.max, 0);
            function summaryRows(rows) {
                const list = el('dl', 'ojei-dl');
                list.dataset.assessmentReview = '';
                for (const [key, value] of rows) list.append(el('dt', '', key), el('dd', '', value));
                return list;
            }
            const ready = () => plans.filter(p => p.result && p.result.new > 0 && !done.has(p.group.id));
            function planLine(p) {
                const item = el('li', 'ojei-deploy-group');
                item.dataset.group = p.group.id;
                item.append(el('strong', '', p.group.label));
                if (done.has(p.group.id)) item.append(' ', badge('배포 완료', 'success'));
                else if (!p.result) item.append(' ', el('span', 'ojei-error', '명단 확인 실패 · ' + p.error + ' · 배포에서 제외'));
                else {
                    const r = p.result, t = r.targets?.[0] || {};
                    item.append(' ' + (t.students ?? r.total) + '명 · ', r.new > 0 ? '새로 배포 ' + r.new + '명' + (r.already ? ' (이미 배포 ' + r.already + '명 제외)' : '')
                        : el('span', 'ojei-meta', '새로 배정할 학생이 없어 제외'));
                    if (p.error) item.append(' ', el('span', 'ojei-error', '배포 실패 · ' + p.error));
                }
                return item;
            }
            function render() {
                const list = el('ul', 'ojei-deploy-groups');
                for (const p of plans) list.append(planLine(p));
                const rest = ready();
                const people = rest.reduce((n, p) => n + p.result.new, 0);
                const nodes = [summaryRows([
                    ['평가', current.title + ' · v' + current.revision],
                    ['그룹', plans.length + '개'],
                    ['문답', (MODES.find(([key]) => key === current.mode)?.[1] || '공통 질문') + (current.mode === 'socratic' ? ' · 질문 수 상한 없음' : ' · 최대 ' + current.limit + '문항')],
                    ['응시 시간', current.durationMinutes ? current.durationMinutes + '분' : '시간 제한 없음'], ['평가', current.rubric.length + '개 항목 · ' + total + '점'],
                    ['기간', (opens.value ? stamp(isoValue(opens.value)) : '즉시') + ' ~ ' + (closes.value ? stamp(isoValue(closes.value)) : '마감 없음')]]), list];
                if (rest.length > 1) nodes.push(el('p', 'ojei-meta', '그룹마다 차례로 배포합니다. 여러 그룹에 함께 속한 학생은 먼저 배포한 그룹에 한 번만 배정됩니다.'));
                if (plans.some(p => !done.has(p.group.id) && !rest.includes(p))) nodes.push(el('p', 'ojei-meta', '제외한 그룹은 배포하지 않습니다. 나머지 그룹만 배포하려면 아래 버튼을 누르세요.'));
                summary.replaceChildren(...nodes);
                go4.disabled = !rest.length;
                const retry = done.size > 0 || rest.some(p => p.error);
                go4.textContent = !rest.length ? verb : retry ? '남은 ' + rest.length + '개 그룹 다시 ' + verb
                    : rest.length === 1 ? people + '명에게 ' + verb : rest.length + '개 그룹에 ' + verb;
            }
            async function preview() {
                const groups = choose.read();
                const id = ++previewId;
                plans = [];
                if (!groups.length) {
                    summary.replaceChildren(el('p', 'ojei-meta', '배포할 그룹을 선택하세요.'));
                    go4.disabled = true; go4.textContent = verb;
                    return;
                }
                summary.replaceChildren(el('p', 'ojei-meta', '명단을 확인하는 중입니다.'));
                go4.disabled = true;
                // One preview per group, in order (never in parallel).
                const found = [];
                for (const g of groups) {
                    const body = {targets: [{type: g.type, id: g.id}], revision: current.revision, opensAt: isoValue(opens.value), closesAt: isoValue(closes.value)};
                    const plan = {group: g, body, result: null, error: ''};
                    try { plan.result = await api(endpoint('preview'), body); }
                    catch (err) { plan.error = err.message; }
                    if (id !== previewId || !bodyIsOpen()) return;
                    found.push(plan);
                }
                plans = found;
                render();
            }
            function bodyIsOpen() { return sheet.open && sheet.contains(summary); }
            const heading = el('h2', '', deployed ? '추가 배포' : '새 배포'); heading.id = 'ojei-deploy-sheet-title';
            const close = el('button', 'ojp-icon-button', '✕');
            close.type = 'button'; close.dataset.ojpDialogClose = ''; close.setAttribute('aria-label', '닫기');
            const cancel = button('취소'); cancel.dataset.ojpDialogClose = '';
            function closeSheet() { if (!sending && sheet.open) sheet.close(); }
            // The platform script also closes [data-ojp-dialog-close]; this handler keeps old platforms working.
            for (const control of [close, cancel]) control.addEventListener('click', closeSheet);
            let finished = false;
            function finish(message) {
                finished = true;
                // One group keeps the old landing; several land on the first group that was deployed.
                targetFocus = 0;
                dirty = false; step = 'submissions'; show(); say(message);
            }
            go4.addEventListener('click', async () => {
                const queue = ready();
                if (sending || go4.disabled || !queue.length || !bodyIsOpen()) return;
                sending = go4.disabled = back.disabled = close.disabled = cancel.disabled = true;
                const assignmentId = current.id;
                let revision = current.revision, stopped = '';
                // Groups are deployed one after another. Each deployment raises the revision, so the next request carries the new one.
                for (const plan of queue) {
                    if (stopped) { plan.error = stopped; continue; }
                    plan.error = '';
                    try {
                        const t = plan.result.targets?.[0] || {};
                        const updated = await api(endpoint('deploy'), {...plan.body, revision, contextRevision: t.contextRevision, rosterRevision: t.rosterRevision});
                        if (!current || current.id !== assignmentId || updated.id !== assignmentId) { sending = false; return; }
                        const oldTargets = new Set(current.targets.map(x => x.id));
                        done.set(plan.group.id, updated.targets.find(x => !oldTargets.has(x.id))?.id || 0);
                        choose.markDone(plan.group.id);
                        // A jump of more than one means another window changed the assessment in between: stop and ask for a new check.
                        if (updated.revision > revision + 1) stopped = '배포 중에 평가가 바뀌었습니다. 이전으로 돌아가 다시 확인해 주세요.';
                        revision = updated.revision; current = updated;
                    } catch (err) { plan.error = err.message; }
                }
                sending = back.disabled = close.disabled = cancel.disabled = false;
                if (!bodyIsOpen()) return;
                const failed = queue.filter(p => !done.has(p.group.id));
                if (!failed.length) {
                    finished = true; sheet.close();
                    finish(done.size > 1 ? done.size + '개 그룹에 배포했습니다. 학생 화면에 평가가 나타납니다.' : '배포했습니다. 학생 화면에 평가가 나타납니다.');
                    return;
                }
                render();
                say(failed.length + '개 그룹을 배포하지 못했습니다. 다시 누르면 실패한 그룹만 다시 보냅니다.', true);
            });
            const opener = document.activeElement;
            // Content order: 그룹 → 기간 → 확인 (the summary replaces the inputs after 다음).
            sheet.replaceChildren(group('ojp-side-sheet__head', heading, close), group('ojp-side-sheet__body', inputs, summary),
                group('ojp-side-sheet__foot', cancel, back, next, go4));
            sheet.dataset.assessmentDialog = '';
            const preventPendingClose = event => { if (sending) event.preventDefault(); };
            sheet.addEventListener('cancel', preventPendingClose);
            sheet.addEventListener('close', () => {
                ++previewId; delete sheet.dataset.assessmentDialog; sheet.removeEventListener('cancel', preventPendingClose);
                sheet.replaceChildren();
                if (finished) return;
                // Closed after a partial deployment: show what was deployed.
                if (done.size) { finish(done.size + '개 그룹에 배포했습니다. 배포하지 못한 그룹은 추가 배포로 다시 보낼 수 있습니다.'); return; }
                if (opener && document.contains(opener)) opener.focus({preventScroll: true});
                else nav.querySelector('[aria-current="step"]')?.focus({preventScroll: true});
            }, {once:true});
            if (typeof sheet.showModal === 'function') sheet.showModal(); else sheet.setAttribute('open', '');
            (sheet.querySelector('.ojp-side-sheet__body input') || close).focus();
        }
        function targetTable() {
            const STATE = {upcoming: ['예약', ''], open: ['진행', 'accent'], closed: ['종료', '']};
            const submitted = new Map((current.receipts || []).map(t => [t.id, t.submitted]));
            const table = el('table', 'ojp-table ojp-table--categories ojei-deploy-table');
            table.setAttribute('aria-label', '배포 목록');
            const headRow = table.createTHead().insertRow();
            for (const label of ['활동(버전)', '배포 그룹', '상태', '대상', '제출', '일정', '작업']) { const th = el('th', '', label); th.scope = 'col'; headRow.append(th); }
            const body = table.createTBody();
            // Newest deployment first, the same order as the 배포본 selector.
            for (const target of [...current.targets].sort((a, b) => b.id - a.id)) {
                const [state, tone] = STATE[target.window] || [target.window, ''];
                const opens = dateInput(target.opensAt); const closes = dateInput(target.closesAt);
                const edit = group('ojei-inline-edit', field('시작', opens), field('마감', closes),
                    button('저장', async () => {
                        try { current = await api(endpoint('targets/' + target.id), {opensAt: isoValue(opens.value), closesAt: isoValue(closes.value)}); show(); say('기간을 바꿨습니다.'); }
                        catch (err) { say(err.message, true); }
                    }));
                edit.hidden = true;
                const row = body.insertRow();
                row.className = 'ojei-row'; row.dataset.target = String(target.id);
                const cell = (label, ...children) => { const td = el('td'); td.dataset.label = label; td.append(...children.filter(Boolean)); row.append(td); return td; };
                cell('활동(버전)', el('strong', '', current.title), el('span', 'ojei-meta', ' v' + current.revision));
                cell('배포 그룹', el('span', '', target.label), el('span', 'ojei-meta', ' · 배포 #' + target.id));
                cell('상태', badge(state, tone));
                cell('대상', el('span', '', target.students + '명'));
                cell('제출', el('span', submitted.has(target.id) ? '' : 'ojei-meta', submitted.has(target.id) ? submitted.get(target.id) + ' / ' + target.students : '확인 불가'));
                cell('일정', el('span', '', (target.opensAt ? stamp(target.opensAt) : '즉시') + ' ~ ' + (target.closesAt ? stamp(target.closesAt) : '마감 없음')));
                const tools = cell('작업', group('ojei-row-tools',
                    button('평가', async () => { if (!(await leaveOk())) return; targetFocus = target.id; gradingFocus = null; step = 'grading'; show(); }),
                    button('기간 변경', () => { edit.hidden = !edit.hidden; }),
                    target.window === 'closed' ? null : button('배포 종료', async () => {
                        if (!(await ask('배포를 종료할까요?', target.label + '의 응시를 지금 마감합니다. 응시 중이던 학생은 그때까지의 대화로 채점합니다.', '배포 종료'))) return;
                        try { current = await api(endpoint('targets/' + target.id), {close: true}); show(); say('배포를 종료했습니다.'); }
                        catch (err) { say(err.message, true); }
                    })));
                tools.append(edit);
            }
            return group('ojp-table-wrap ojei-assessments ojei-deploy-wrap', table);
        }

        // ---------------- 5-7 shared ----------------
        let progress = null;
        function usesCommonParticipation(student) {
            return (current.targets || []).some(target => Number(target.id) === Number(student.targetId) && Boolean(target.participationPolicyRevision));
        }
        // D-017: the assessment-wide latest roster is the default for submissions, grading and reports.
        // Deployment filtering is optional; history and teacher reports require an explicit target_id.
        function refreshControl(generation) {
            return button('새로고침', async event => {
                const control = event.currentTarget;
                if (!(await leaveOk()) || generation !== ticket) return;
                control.disabled = true;
                try {
                    const saved = await api(endpoint('detail'));
                    if (generation === ticket) { current = saved; dirty = false; show(); }
                } catch (err) { if (generation === ticket) { say(err.message, true); control.disabled = false; } }
            });
        }
        function deploymentFilter(generation, requireTarget = false) {
            const targets = [...(current.receipts ?? current.targets)].sort((a, b) => b.id - a.id);
            const bar = group('ojei-filter-row');
            bar.dataset.ojeiDeployment = '';
            bar.setAttribute('role', 'group'); bar.setAttribute('aria-label', '참여 학생 범위와 거르기');
            const select = el('select', 'ojei-compact');
            select.setAttribute('aria-label','배포 범위 거르기');
            select.add(new Option(requireTarget ? '배포를 선택하세요' : '전체 참여 학생 · 최신 회차', '0'));
            for (const t of targets) {
                const target = current.targets.find(item => item.id === t.id) || t;
                if (target.type !== 'individual' || target.id === targetFocus) {
                    select.add(new Option(target.type === 'individual' ? '개인 재응시 · 배포 #' + t.id : t.label + ' · 배포 #' + t.id, String(t.id)));
                }
            }
            select.value = String(targetFocus);
            select.addEventListener('change', async () => {
                const next = Number(select.value); select.value = String(targetFocus);
                if (await leaveOk() && generation === ticket) { targetFocus = next; gradingFocus = null; selectedStudent=0; show(); }
            });
            bar.append(field(requireTarget ? '배포 범위' : '배포 범위 (선택)', select), deploymentDirectory(generation));
            panel.append(bar);
            if (targetFocus && !targets.some(t => t.id === targetFocus)) {
                panel.append(group('ojei-empty',el('p','','이 배포 범위를 확인할 수 없습니다. 다른 기록으로 자동 전환하지 않았습니다.'),button('전체 참여 학생 보기',()=>{targetFocus=0;selectedStudent=0;show();})));
                return null;
            }
            if (requireTarget && !targetFocus) {
                panel.append(el('p','ojei-meta','배포별 기록은 조회할 배포를 명시적으로 선택해야 합니다.'));
                return null;
            }
            return {bar, target: targets.find(t => t.id === targetFocus), refresh: refreshControl(generation)};
        }
        function scopedProgress(data) {
            return targetFocus && ['grading','report','release'].includes(step)?{...data,students:data.students.filter(s=>s.targetId===targetFocus)}:data;
        }
        function targetForStudent(student) {
            const row=progress?.students.find(s=>s.studentId===Number(student));
            if (!row || !Number.isInteger(row.targetId) || row.targetId<1) throw Error('학생의 실제 배포 범위를 확인하세요. 다시 불러온 뒤 처리해 주세요.');
            return row.targetId;
        }
        async function loadProgress(query = {}) {
            const generation=ticket;
            const currentScope=['grading','report','release'].includes(step);
            const data = await api(endpoint('monitor'), undefined, {...query,...(targetFocus?{target:targetFocus}:{}),...(currentScope?{rosterScope:'current'}:{})});
            if(generation!==ticket)return data;
            progress = scopedProgress(data);
            current = {...current,...data.assignment};
            return progress;
        }
        function statusText(s) {
            return SESSION[s.status] || s.status;
        }
        function transcriptView(detail) {
            const list = el('ol', 'ojei-transcript');
            let number = 0;
            for (const message of detail.messages || []) {
                const student = message.role === 'student';
                if (!student) number++;
                const item = el('li', student ? 'ojei-student-msg' : 'ojei-question-msg');
                item.append(group('ojei-msg-head', el('strong', '', student ? '학생 답변' : '질문 ' + number), el('time', 'ojei-meta', stamp(message.at, true))),
                    el('p', 'ojei-pre', message.text));
                const basis = message.basis;
                if (!student && basis) {
                    const lines = group('ojei-stack');
                    if (basis.mode === 'socratic') {
                        const purposes = {diagnose:'현재 이해 확인',clarify:'뜻과 근거 명료화',compare:'비교',apply:'상황 적용',verify:'수행 확인'};
                        lines.append(el('p', 'ojei-meta', basis.criterion + ' · ' + (purposes[basis.purpose] || '추가 확인')));
                        if (basis.gap) lines.append(el('p', 'ojei-meta', '확인할 부분 · ' + basis.gap));
                        if (basis.publicContext) lines.append(el('p', 'ojei-pre', '학생에게 제공한 맥락 · ' + basis.publicContext));
                    } else if (basis.kind === 'adaptive') {
                        lines.append(el('p', 'ojei-meta', basis.criterion + ' · 확인 목표 ' + (AIMS[basis.aim] || basis.aim) + ' · ' + (STAGES[basis.action] || ACTIONS[basis.action] || basis.action)
                            + (basis.questionType ? ' · ' + (QTYPES[basis.questionType] || basis.questionType) + ' 질문' : '') + (basis.support ? ' · 지원 ' + basis.support + '단계(' + SUPPORTS[basis.support] + ')' : '')));
                        if (basis.response) lines.append(el('p', 'ojei-meta', '직전 답 판단 · ' + (RESPONSES[basis.response] || basis.response) + ' · 이해 수준 L' + basis.level + ' (AI 잠정 판단)'));
                        const titles = (basis.units || []).map(id => current.units.find(u => u.id === id)?.title).filter(Boolean);
                        if (titles.length) lines.append(el('p', 'ojei-meta', '학습 내용 · ' + titles.join(', ')));
                        if (basis.rephrase) lines.append(el('p', 'ojei-meta', '다시 말한 질문 · ' + basis.rephrase));
                    } else if (basis.kind === 'core' || basis.kind === 'followUp') {
                        lines.append(el('p', 'ojei-meta', basis.criterion + ' · 공통 질문 ' + basis.coreId + (basis.kind === 'followUp' ? '의 보충 질문' : '')));
                    } else if (basis.criterion) {
                        lines.append(el('p', 'ojei-meta', '확인하려는 기준 · ' + basis.criterion + (basis.score !== undefined ? ' (' + basis.score + '점 단계)' : '')));
                        if (basis.materialQuote) lines.append(el('blockquote', 'ojei-pre', basis.materialQuote));
                    }
                    const d = el('details'); d.append(el('summary', '', '출제 근거'), lines);
                    item.append(d);
                }
                list.append(item);
            }
            if (!number) list.append(el('li', 'ojei-meta', '아직 문답이 없습니다.'));
            return list;
        }
        function eventsView(detail) {
            const box = group('ojei-stack');
            if (detail.help?.length) {
                const help = el('ul', 'ojei-events');
                for (const item of detail.help) help.append(el('li', '', '질문 ' + item.turn + ' 도움 · ' + item.question + (item.reply ? ' → ' + item.reply : '')));
                box.append(el('h4', '', '도움 질문'), help);
            }
            if (detail.events?.length) {
                const log = el('ul', 'ojei-events');
                for (const event of detail.events) {
                    const turn = event.clientTurn ?? event.turn;
                    log.append(el('li', '', (EVENTS[event.event] || event.event) + (event.event === 'paste' && event.detail ? ' ' + event.detail + '자' : '')
                        + ' · ' + (turn > 0 ? '질문 ' + turn : '첫 질문 전') + ' · ' + stamp(event.occurredAt || event.at, true) + (event.delayed ? ' · 채점 후 수신' : '')));
                }
                box.append(el('h4', '', '응시 기록'), log);
            }
            return box;
        }
        const ACTIONS = {open: '항목 시작', next: '다음 목표', deepen: '더 묻기', challenge: '오개념 되묻기', clarify: '쉽게 다시 묻기'};
        const VERDICTS = {correct: '맞음', partial: '부분', misconception: '오개념', out_of_scope: '범위 밖', none: '근거 없음'};
        const BOXES = [['strength', '잘 설명한 점'], ['rethink', '다시 생각해 볼 점'], ['next', '다음에 해 볼 것']];
        function gradeView(grade, heading) {
            const node = group('ojei-stack', group('ojei-score', el('h4', '', heading), el('strong', '', grade.total === null ? '총점 미완성 · 추가 확인 필요' : grade.total + ' / ' + grade.max + '점')));
            for (const item of grade.items) {
                const boxes = BOXES.filter(([key]) => item[key]).map(([key, label]) => group('ojei-feedback-box', el('strong', '', label), el('p', 'ojei-pre', item[key])));
                node.append(group('ojei-grade-item', group('ojei-msg-head', el('strong', '', item.label), el('strong', '', item.score === null ? '판정 유보 · 추가 확인 필요' : item.score + ' / ' + item.max + '점')),
                    item.baseScoreApplied ? el('p', 'ojei-notice', '시간 내 확인 부족 · 기본점수 ' + item.score + '점 (성취 확인 점수가 아닙니다)') : null,
                    ...(boxes.length ? boxes : [item.reason ? el('p', 'ojei-pre', item.reason) : null]), item.evidence ? el('blockquote', 'ojei-pre', item.evidence) : null));
            }
            // D-016: the saved feedback set, with the same headings the student sees.
            for (const [key, label] of FEEDBACK) {
                if (typeof grade[key] === 'string' && grade[key].trim()) node.append(group('ojei-feedback-box', el('strong', '', label), el('p', 'ojei-pre', grade[key])));
            }
            return node;
        }
        function gradeReviewView(detail, index) {
            const ai = detail.grade?.items?.[index];
            const targets = detail.ledger?.scoreReviewTargets?.[index] || [];
            const review = ai?.evidenceReview;
            if (!ai || (!ai.holdForReview && !ai.teacherReview && !targets.length && !review?.levels?.length && !review?.maximumCheck)) return null;
            const box = group('ojei-stack');
            if (Number.isFinite(review?.confirmedLower) && Number.isFinite(review?.pendingMaximum)) {
                box.append(el('strong', '', '원문으로 확인한 점수 ' + review.confirmedLower + '점 · ' + review.pendingMaximum + '점 충족 여부는 교사 확인 필요'));
            }
            if (ai.baseScoreApplied) box.append(el('p', '', '시간 내 확인 부족으로 루브릭 기본점수 ' + ai.score + '점을 적용했습니다. 해당 성취가 확인된 점수는 아닙니다. 학생의 원문과 적용 사유를 검토하세요.'));
            else if (ai.score === null && current.mode === 'socratic') box.append(el('p', '', '판정 근거가 부족하거나 서로 일치하지 않아 유보했습니다. 확인한 발언과 아직 확인하지 못한 수행을 구분해 검토하세요.'));
            else if (ai.holdForReview) box.append(el('p', '', '학생의 답을 어느 점수 단계로 볼지 판단이 엇갈렸습니다. 학생이 실제로 한 말과 점수 기준을 대조해 주세요.'));
            else if (ai.teacherReview) box.append(el('p', '', '이 항목은 채점 근거를 한 번 더 확인해 주세요. 다른 질문에서 학생이 설명한 내용까지 살펴보고 점수 단계를 결정하세요.'));
            if (ai.evidence) box.append(el('strong', '', ai.score === null ? '판정 유보 근거' : 'AI 제안 ' + ai.score + '점의 근거'), el('blockquote', 'ojei-pre', ai.evidence));
            if (review?.levels?.length || review?.maximumCheck) {
                const panel = el('details', 'ojei-stack');
                panel.append(el('summary', '', '점수 단계별 근거 보기'));
                panel.append(el('p', 'ojei-meta', '추가 검토 전 ' + review.previousScore + '점 · 검토 후 ' + review.finalScore + '점'));
                const verdicts = {shown:'근거 확인', absent:'근거를 찾지 못함', missing:'수행을 확인하지 못함', uncertain:'판단 보류',
                    unavailable:'검토 응답 없음', invalid:'근거 확인 실패', not_checked:'추가 판독 없음', disputed:'판정이 엇갈림',
                    supported:'학생의 설명이 기준과 일치', contradicted:'학생의 설명이 기준과 반대'};
                for (const level of review.levels || []) {
                    for (const check of level.checks) {
                        const stages = ['원문 탐색 · ' + (verdicts[check.search] || '기록 없음')];
                        if (check.secondSearch) {
                            const source = check.finalComparison ? '마지막 답에서 두 대상 대조' : '다른 답변 재탐색';
                            stages.push(source + ' · ' + (verdicts[check.secondSearch] || '기록 없음'));
                        }
                        if (check.crossCheck) stages.push('다른 항목의 인용과 대조');
                        stages.push('독립 확인 · ' + (verdicts[check.verification] || '기록 없음'));
                        if (check.crossVerification) stages.push('학생 주장 대조 · ' + (verdicts[check.crossVerification] || '기록 없음'));
                        panel.append(el('strong', '', level.score + '점 · ' + check.requirement), el('p', 'ojei-meta', stages.join(' / ')));
                        if (check.answer && check.quote) panel.append(el('blockquote', 'ojei-pre', check.answer + '번 답변 · ' + check.quote));
                        for (const other of check.additionalEvidence || []) {
                            panel.append(el('blockquote', 'ojei-pre', other.answer + '번 답변 · ' + other.quote));
                        }
                        const compared = check.crossEvidence;
                        if (compared?.answer && compared.quote && (compared.answer !== check.answer || compared.quote !== check.quote)) {
                            panel.append(el('blockquote', 'ojei-pre', compared.answer + '번 답변 · ' + compared.quote));
                        }
                    }
                }
                const maximum = review.maximumCheck;
                if (maximum) {
                    panel.append(el('strong', '', '최고점 조건 대조 · ' + (verdicts[maximum.status] || '기록 없음')));
                    for (const role of maximum.roles || []) {
                        if (role.question || role.requirement) panel.append(el('p', '', role.question || role.requirement));
                        if (!(role.answers || []).length) panel.append(el('p', 'ojei-meta', '이 조건에 연결된 학생 원문 인용을 확인하지 못했습니다. 위 문답 기록에서 확인하세요.'));
                        for (const evidence of role.answers || []) {
                            const part = role.role === 'comparison' ? ({first:'첫 번째 대상 · ', second:'두 번째 대상 · '}[evidence.slot] || '') : '';
                            if (evidence.answer && evidence.quote) {
                                panel.append(el('blockquote', 'ojei-pre', part + evidence.answer + '번 답변 · ' + evidence.quote));
                            } else if (evidence.answer === 0) {
                                panel.append(el('p', 'ojei-meta', part + '해당 설명을 학생 답변에서 찾지 못함'));
                            }
                        }
                    }
                    for (const lower of maximum.lowerLevels || []) {
                        panel.append(el('p', 'ojei-meta', lower.score + '점 기준 재확인 · ' + (verdicts[lower.status] || '기록 없음')));
                        if (lower.answer && lower.quote) panel.append(el('blockquote', 'ojei-pre', lower.answer + '번 답변 · ' + lower.quote));
                    }
                }
                box.append(panel);
            }
            if (targets.length) box.append(el('strong', '', '수행 목표 확인과 점수 제안 대조'));
            for (const id of targets) {
                const plan = current.blueprint?.criteria?.[index]?.targets?.find(t => t.id === id);
                const target = plan?.evidence || plan?.question;
                if (target) box.append(el('p', 'ojei-meta', target));
                for (const {answer, quote} of detail.ledger.targets[id].completionEvidence) {
                    box.append(el('blockquote', 'ojei-pre', answer + '번 답변 · ' + quote));
                }
            }
            return box;
        }
        function ledgerView(detail) {
            const ledger = detail.ledger;
            const box = group('ojei-stack');
            if (detail.reflection) box.append(el('h4', '', '성찰'), el('p', 'ojei-pre', detail.reflection));
            if (!ledger) return box;
            const table = el('table', 'ojei-thinking');
            table.append(el('caption', 'ojei-meta', '확인 목표별 사고 변화 (AI 잠정 판단, 교사 확인 필요)'));
            const headRow = el('tr');
            for (const label of ['확인 목표', '첫 응답', '이 목표의 마지막 판정', '후속 질문', '최대 지원', '오개념 수정', '전이']) headRow.append(el('th', '', label));
            table.append(headRow);
            const exchanges = [];
            for (const message of detail.messages || []) {
                if (message.role === 'assistant') exchanges.push({question: message, number: exchanges.length + 1});
                else if (message.role === 'student' && exchanges.length) exchanges[exchanges.length - 1].answer = message.text;
            }
            for (const [id, state] of Object.entries(ledger.targets || {})) {
                if (state.status === 'open') continue;
                const plan = current.blueprint?.criteria?.flatMap(c => c.targets).find(t => t.id === id);
                const turns = exchanges.filter(turn => (turn.question.basis?.target || ledger.answers?.[turn.number]?.target) === id);
                const supports = Object.values(ledger.answers || {}).filter(a => a.target === id).map(a => a.support);
                const first = turns[0]?.question;
                const targetLabel = plan?.evidence || first?.basis?.criterion || current.rubric?.find(c => c.coreQuestions?.some(q => q.question === first?.text))?.label || (plan ? AIMS[plan.aim] : id);
                const followCount = Math.max(0, (turns.length || state.probes || 0) - 1);
                const row = el('tr');
                const targetCell = el('td', '', targetLabel + (state.status === 'done' ? ' · 완료' : state.status === 'closed' ? ' · 미완료' : ''));
                if (turns.length) {
                    const record = el('details');
                    record.append(el('summary', '', '이 목표의 문답 보기'));
                    for (const turn of turns) {
                        const response = ledger.answers?.[turn.number]?.response;
                        record.append(el('strong', '', '질문 ' + turn.number), el('p', 'ojei-pre', turn.question.text),
                            el('strong', '', '학생 답변' + (RESPONSES[response] ? ' · ' + RESPONSES[response] + ' (AI 잠정 판단)' : '')),
                            el('p', 'ojei-pre', turn.answer || '제출된 답변이 없습니다.'));
                    }
                    targetCell.append(record);
                }
                row.append(targetCell);
                for (const text of [state.initial ? (RESPONSES[state.initial.response] || state.initial.response) + ' L' + state.initial.level : '-',
                    'L' + (state.level ?? 0), followCount ? followCount + '회' : '없음', supports.length ? Math.max(...supports) + '단계' : '-',
                    state.misconception ? (state.revised ? '스스로 수정' : '남아 있음') : '-', state.transferred ? '독립 적용' : state.transferAsked ? '시도' : '-']) row.append(el('td', '', text));
                table.append(row);
            }
            const units = Object.entries(ledger.units || {}).map(([id, v]) => (current.units.find(u => u.id === id)?.title || id) + ' ' + (VERDICTS[v.verdict] || v.verdict));
            box.append(el('h4', '', '사고 변화'), table, el('p', 'ojei-meta', '이 표는 각 목표를 물었을 때의 응답을 보여 줍니다. 루브릭 점수에는 다른 질문에서 학생이 드러낸 이해도 반영됩니다.'));
            if (units.length) box.append(el('p', 'ojei-meta', units.join(' · ')));
            return box;
        }
        function bar(counts) {
            const total = Object.values(counts).reduce((n, v) => n + v, 0) || 1;
            const node = group('ojei-bar');
            node.setAttribute('role', 'img');
            node.setAttribute('aria-label', Object.entries(counts).map(([k, v]) => VERDICTS[k] + ' ' + v + '명').join(', '));
            for (const key of ['correct', 'partial', 'misconception', 'out_of_scope', 'none']) {
                if (!counts[key]) continue;
                const part = el('span', 'ojei-bar-' + key);
                part.style.width = (counts[key] / total * 100) + '%';
                part.title = VERDICTS[key] + ' ' + counts[key] + '명';
                node.append(part);
            }
            return node;
        }
        function legend() {
            return group('ojei-legend', ...['correct', 'partial', 'misconception', 'out_of_scope', 'none'].map(key => {
                const item = el('span', '', VERDICTS[key]); item.prepend(el('i', 'ojei-bar-' + key)); return item;
            }));
        }
        function analysisView(data, large = false) {
            const node = group('ojei-stack' + (large ? ' ojei-presentation' : ''));
            const units = [...data.units].sort((a, b) => {
                const ratio = u => { const t = Object.values(u.counts).reduce((n, v) => n + v, 0); return t ? u.counts.correct / t : 1; };
                return ratio(a) - ratio(b);
            });
            node.append(el('h3', '', '학습 내용 이해도'), legend());
            if (!data.students.confirmed) node.append(el('p', 'ojei-meta', '교사가 확정한 결과가 아직 없습니다. 채점 단계에서 점수를 저장하면 집계됩니다.'));
            for (const unit of units) {
                node.append(group('ojei-analysis-row', el('span', 'ojei-analysis-label', unit.title + (unit.core ? ' (핵심)' : '')), bar(unit.counts),
                    large ? null : el('span', 'ojei-meta', unit.pending ? '미확정 ' + unit.pending : '')));
            }
            if (data.targets?.length) {
                node.append(el('h3', '', '확인 목표별 사고 변화'));
                for (const t of data.targets) {
                    node.append(group('ojei-card', group('ojei-card-head', el('strong', '', t.label + ' · ' + (AIMS[t.aim] || t.aim)), badge(t.students + '명')),
                        el('p', 'ojei-meta', '근거 있는 설명(L3 이상) ' + t.level3 + '명 · 독립 적용 ' + t.transferred + '명 · 오개념 ' + t.misconception + '명 중 스스로 수정 ' + t.revised + '명 · 평균 최대 지원 ' + (t.averageSupport ?? '-') + '단계')));
                }
            }
            node.append(el('h3', '', '자주 나온 오개념'));
            if (!data.misconceptions.length) node.append(el('p', 'ojei-meta', '확정된 결과에서 드러난 오개념이 없습니다.'));
            for (const item of data.misconceptions) {
                node.append(group('ojei-card', group('ojei-card-head', el('strong', '', item.title), badge(item.students + '명', 'warning')),
                    ...item.samples.map(text => el('blockquote', 'ojei-pre', '“' + text + '”'))));
            }
            if (data.candidates.length) {
                node.append(el('h3', '', '새 오개념 후보'), el('p', 'ojei-meta', '1단계에 없던 오해가 여러 학생에게서 나왔습니다. 다음 평가의 학습 내용에 추가할지 검토하세요.'));
                for (const item of data.candidates) node.append(el('p', '', item.text + ' · ' + item.students + '명'));
            }
            if (large) return node;
            node.append(el('h3', '', '항목별 점수'));
            for (const item of data.criteria) {
                node.append(group('ojei-card', group('ojei-card-head', el('strong', '', item.label), badge(item.average === null ? '-' : '평균 ' + item.average + ' / ' + item.max)),
                    el('p', 'ojei-meta', item.distribution.map(d => d.score + '점 ' + d.count + '명').join(' · '))));
            }
            if (data.groups.length > 1) {
                node.append(el('h3', '', '대상 비교'));
                for (const item of data.groups) node.append(el('p', '', item.label + ' · ' + item.students + '명 · 평균 ' + (item.average ?? '-') + ' / ' + data.max));
            }
            if (data.reflections.length) {
                const d = el('details'); d.append(el('summary', '', '성찰 모아 보기 · ' + data.reflections.length + '개 (이름 없음)'), el('ul', 'ojei-events'));
                for (const text of data.reflections) d.lastChild.append(el('li', 'ojei-pre', text));
                node.append(d);
            }
            return node;
        }
        function analysisCsv(data) {
            const cell = v => '"' + String(v ?? '').replace(/"/g, '""') + '"';
            const lines = [['학습 내용', '핵심', ...Object.values(VERDICTS), '미확정'].map(cell).join(',')];
            for (const u of data.units) lines.push([u.title, u.core ? '예' : '', u.counts.correct, u.counts.partial, u.counts.misconception, u.counts.out_of_scope, u.counts.none, u.pending].map(cell).join(','));
            lines.push('', ['오개념', '학생 수'].map(cell).join(','));
            for (const m of data.misconceptions) lines.push([m.title, m.students].map(cell).join(','));
            const link = el('a'); link.href = URL.createObjectURL(new Blob([lines.join('\r\n') + '\r\n'], {type: 'text/csv;charset=utf-8'}));
            link.download = current.title + '_분석.csv'; document.body.append(link); link.click(); link.remove();
            setTimeout(() => URL.revokeObjectURL(link.href), 1000);
        }

        async function noteSettings(generation) {
            try {
                const path = endpoint('note-options'), data = await api(path);
                if (generation !== ticket) return;
                const opts = data.options;
                const onClose = check('활동 마감 시 학생별 기록 준비', opts.onClose);
                const draft = check('수행 근거로 초안 문장 작성', opts.writeDraft);
                const first = check('학생 첫 답변', opts.first), follow = check('학생 후속 답변', opts.follow);
                const direction = el('select');
                direction.add(new Option('답변 내용 중심','responses')); direction.add(new Option('답변 순서 중심','sequence'));
                direction.value = opts.direction;
                const message = el('p','ojei-error'); message.setAttribute('role','alert');
                const save = button('저장', async () => {
                    if (!first.box.checked && !follow.box.checked) { message.textContent = '학생 답변을 한 가지 이상 선택해 주세요.'; return; }
                    save.disabled = true;
                    try {
                        await api(path, {revision:data.revision,options:{onClose:onClose.box.checked,writeDraft:draft.box.checked,
                            first:first.box.checked,follow:follow.box.checked,direction:direction.value}});
                        if (!dialog.contains(save)) return;
                        closeDialog(); say('설정을 저장했습니다.');
                    } catch (err) { message.textContent = err.message; }
                    finally { save.disabled = false; }
                }, 'primary');
                openDialog('설정',group('ojei-stack',el('h4','','학생별 특기사항 · 교사 전용'),onClose.label,draft.label,
                    el('h4','','특기사항에 사용할 근거'),first.label,follow.label,field('초안 작성 방향',direction),
                    el('p','ojei-meta','이 평가에서 앞으로 준비할 기록에 적용합니다. 기존 학생별 문장은 바뀌지 않습니다.'),message),[save]);
            } catch (err) { if (generation === ticket) say(err.message,true); }
        }

        function focusWatcher(redraw) {
            const warningText = el('p', 'ojei-focus-summary');
            warningText.tabIndex = -1;
            const warningHint = el('p', 'ojei-meta', '이탈·연결 확인용 · 점수 자동 변경 없음');
            const warningLive = el('p', 'ojei-focus-announcement');
            warningLive.setAttribute('role', 'status'); warningLive.setAttribute('aria-live', 'polite'); warningLive.setAttribute('aria-atomic', 'true');
            const ackAll = button('경고 확인', () => {
                for (const s of watchedRows) acknowledge(s);
                redraw();
            });
            ackAll.title = '확인해도 원기록은 남습니다.';
            ackAll.addEventListener('blur', () => { if (ackAll.getAttribute('aria-disabled') === 'true') ackAll.hidden = true; });
            const warningBox = group('ojei-focus-watch', group('ojei-focus-heading', warningText, ackAll), warningHint, warningLive);
            warningBox.dataset.ojeiFocusWatch = '';
            let watchedRows = [], refreshProblem = '', announcement = '';
            function focusKey(s) {
                return 'ojei-focus-v1:' + [Number(cfg.userId) || 0, current.id, s.student ?? s.studentId, s.attempt, s.targetId].join(':');
            }
            function focusState(s) {
                if (usesCommonParticipation(s)) return null;
                const source = s.focus;
                if (!source || !['away','present','unknown'].includes(source.state)) return null;
                const key = focusKey(s);
                let saved = focusMemory.get(key);
                if (!saved) {
                    try { if (Number(cfg.userId) > 0) saved = JSON.parse(sessionStorage.getItem(key)); } catch (_) { /* Storage is optional; the record is never changed. */ }
                    if (!saved || typeof saved !== 'object') saved = {};
                    focusMemory.set(key, saved);
                }
                const eventId = /^\d+$/.test(String(source.lastEventId ?? '')) ? String(source.lastEventId).replace(/^0+(?=\d)/, '') : null;
                const older = eventId && saved.eventId && (eventId.length < saved.eventId.length || (eventId.length === saved.eventId.length && eventId < saved.eventId));
                if (!older || !saved.focus) {
                    saved.focus = {...source, departures: Math.max(0, Number.isSafeInteger(source.departures) ? source.departures : 0)};
                    if (s.submitted || ['graded','missed'].includes(s.status)) saved.focus = {...saved.focus,state:'unknown',connection:'unknown'};
                    if (eventId) saved.eventId = eventId;
                }
                const f = saved.focus;
                const token = f.departures + ':' + (f.lastDepartureAt || '');
                if (!saved.initialized) {
                    // First load does not replay returned history. An ongoing departure remains visible.
                    saved.ack = f.state === 'away' ? '' : token;
                    saved.initialized = true;
                }
                const divider = typeof saved.ack === 'string' ? saved.ack.indexOf(':') : -1;
                const acknowledgedCount = divider > 0 ? Number(saved.ack.slice(0,divider)) : -1;
                const acknowledgedAt = divider > 0 ? Date.parse(saved.ack.slice(divider+1)) : NaN;
                const departureAt = Date.parse(f.lastDepartureAt || '');
                // A late return can merge previously counted episodes. Correcting that count is not a new departure.
                if (f.departures < acknowledgedCount && (!f.lastDepartureAt || (Number.isFinite(acknowledgedAt) && Number.isFinite(departureAt) && departureAt <= acknowledgedAt))) {
                    saved.ack = token;
                    try { if (Number(cfg.userId) > 0) sessionStorage.setItem(key,JSON.stringify({initialized:true,ack:token})); } catch (_) { /* Optional tab-local acknowledgement. */ }
                }
                saved.token = token;
                saved.unseen = f.departures > 0 && saved.ack !== token;
                return saved;
            }
            function acknowledge(s) {
                const saved = focusState(s);
                if (!saved) return;
                saved.ack = saved.token; saved.unseen = false;
                try {
                    if (Number(cfg.userId) > 0) sessionStorage.setItem(focusKey(s), JSON.stringify({initialized: true, ack: saved.ack}));
                } catch (_) { /* Acknowledgement remains in memory when session storage is unavailable. */ }
            }
            function updateWarnings() {
                warningBox.hidden = !watchedRows.some(s => !usesCommonParticipation(s)) && !refreshProblem;
                const states = watchedRows.map(s => ({row:s, saved:focusState(s)}));
                const unseen = states.filter(s => s.saved?.unseen);
                const away = states.filter(s => s.saved?.focus.state === 'away' && s.saved.focus.connection === 'recent').length;
                const delayed = states.filter(s => s.saved?.focus.connection === 'delayed').length;
                const messages = [...(refreshProblem?['연결 지연 · 갱신 실패']:[]),'새 이탈 ' + unseen.length + '명','이탈 중 ' + away + '명','연결 지연 ' + delayed + '명'];
                const summary = messages.join(' · ');
                if (warningText.textContent !== summary) warningText.replaceChildren(...messages.flatMap((text,index)=>[...(index?[' · ']:[]),el('span','',text)]));
                warningText.title = refreshProblem || '';
                warningBox.classList.toggle('has-warning', !!(unseen.length || delayed || refreshProblem));
                const acknowledging = !unseen.length && document.activeElement === ackAll;
                ackAll.hidden = !unseen.length && !acknowledging;
                ackAll.setAttribute('aria-disabled',String(!unseen.length));
                ackAll.textContent = acknowledging ? '확인됨' : '경고 확인 (' + unseen.length + '명)';
                const changed = states.filter(s => s.saved?.unseen || s.saved?.focus.connection === 'delayed')
                    .map(s => [s.row.student ?? s.row.studentId,s.row.attempt,s.saved.token,s.saved.unseen,s.saved.focus.state,s.saved.focus.connection].join(':')).join('|') + refreshProblem;
                if (changed !== announcement) {
                    announcement = changed;
                    warningLive.textContent = changed ? summary : '새로 확인할 이탈·연결 지연 경고가 없습니다.';
                }
            }
            function focusView(s) {
                if (usesCommonParticipation(s)) return document.createDocumentFragment();
                const saved = focusState(s), f = saved?.focus;
                const node = group('ojei-focus-state');
                const labels = group('ojei-focus-labels'); node.append(labels);
                if (!f) {
                    labels.append(el('span','ojei-meta',(s.departures ? '이탈 기록 ' + s.departures + '회 · ' : '') + '현재 상태 미확인'));
                    return node;
                }
                const prefix = f.connection === 'delayed' ? '연결 확인 지연 · ' : '';
                const presence = f.state === 'away' ? (f.connection === 'recent' ? '이탈 중' : '마지막 확인: 이탈')
                    : f.state === 'present' ? (f.connection === 'recent' ? (f.departures?'복귀 확인':'평가 화면 확인') : '마지막 확인: 복귀') : '현재 상태 미확인';
                labels.append(badge(prefix + presence,f.state==='away'?'danger':f.connection==='delayed'?'warning':''));
                if (saved.unseen) labels.append(badge('새 이탈 · 확인 필요','warning'));
                if (f.departures) labels.append(el('span','ojei-meta','이탈 ' + f.departures + '회' + (f.lastReturnAt && f.state === 'present' ? ' · 복귀 ' + stamp(f.lastReturnAt,true) : '')));
                if (f.connection === 'unknown') labels.append(el('span','ojei-meta','연결 상태 미확인'));
                if (f.delayedEvents > 0) labels.append(el('span','ojei-meta','지연 수신 기록 ' + f.delayedEvents + '개'));
                if (saved.unseen) {
                    const ack = button('경고 확인', () => {
                        const focused = document.activeElement === ack;
                        acknowledge(s); redraw();
                        if (focused && !document.contains(ack)) warningText.focus({preventScroll:true});
                    });
                    ack.title = '확인해도 원기록은 남습니다.';
                    ack.setAttribute('aria-label',s.name + ' · 경고 확인'); node.append(ack);
                }
                return node;
            }
            return {node:warningBox,state:focusState,view:focusView,update(rows,problem='') { watchedRows=rows.filter(s => !usesCommonParticipation(s));refreshProblem=problem;updateWarnings(); }};
        }

        function stepDeploymentRecords(generation) {
            // D-017: 'teacherReport' is the group-level 배포 보고서 reached from the report step; 'submissions' is 제출 현황.
            const isReport = step === 'teacherReport';
            const isHistory = step === 'history';
            const filters = deploymentFilter(generation, isReport || isHistory);
            if (!filters) return;
            if (isReport) panel.setAttribute('data-ojp-teacher-report','');
            const body = group('ojei-stack');
            const summaryLine = el('p', 'ojei-meta ojei-summary-line'); summaryLine.setAttribute('aria-live', 'polite');
            if (isReport) {
                filters.bar.append(filters.refresh);
                panel.append(group('ojei-section-head', group('ojei-section-title', el('h3', '', '배포 보고서 · 교사 전용'),
                    el('p', 'ojei-meta', '활동 결과와 근거, 관찰한 점, 다음 수업에서 보완할 점을 그룹 단위로 기록합니다.')),
                    group('ojei-actions', button('학생별 보고서로', () => go('report')))), body);
            } else {
                const manage = button('진행·마감 관리', () => go('progress')); manage.dataset.step = 'progress';
                const actions=group('ojei-actions', manage);
                if(isHistory)actions.prepend(button('최신 제출 현황',async()=>{if(!(await leaveOk()))return;targetFocus=0;selectedStudent=0;step='submissions';show();}));
                panel.append(group('ojei-section-head', group('ojei-section-title', el('h3', '', isHistory?'배포별 응시 이력':'제출 현황'), summaryLine), actions), body);
            }
            const path = isReport || isHistory ? endpoint('targets/' + targetFocus + '/') : endpoint('');
            const live = () => generation === ticket;
            const watching = !isReport && !isHistory;
            if (watching && cfg.participationAvailable && window.OJP?.participation?.mountMonitor) {
                const targets = targetFocus ? current.targets.filter(target => Number(target.id) === Number(targetFocus)) : current.targets;
                if (targets.length) {
                    const shared = group('ojei-card'); body.before(shared);
                    window.OJP.participation.mountMonitor(shared, {scopes:targets.map(target => ({scope:{source:'oj-essay-interview',assignment:String(current.id),deployment:String(target.id)},label:target.label || '배포 #' + target.id}))});
                }
            }
            let watchedRows = [], activeRoster = null, refreshProblem = '';
            const watcher = watching ? focusWatcher(() => activeRoster?.updateRows(watchedRows)) : null;
            const focusState = s => watcher?.state(s);
            const focusView = s => watcher?.view(s);
            const updateWarnings = () => watcher?.update(watchedRows,refreshProblem);
            if (watcher) body.before(watcher.node);
            let refreshNotes;
            async function openRecord(s, inline, visible = live) {
                try {
                    const gradingEvidence = isReport && !inline;
                    const target = isReport || isHistory ? targetFocus : s.targetId;
                    if (!Number.isInteger(target) || target<1) throw Error('학생 원문의 실제 배포 범위를 확인하세요.');
                    const recordPath=endpoint('targets/' + target + '/');
                    const record = await api(recordPath + (gradingEvidence ? 'report/evidence' : 'submissions'), undefined,
                        {student:s.student,...(!gradingEvidence && s.attempt?{attempt:s.attempt}:{})});
                    if (!visible()) return;
                    const list = el('ol', 'ojei-transcript');
                    for (const m of record.messages) {
                        const item = el('li', m.label.startsWith('학생') ? 'ojei-student-msg' : 'ojei-question-msg');
                        item.append(el('strong', '', m.turn + '번 ' + m.label), el('p', 'ojei-pre', m.text));
                        list.append(item);
                    }
                    if (!list.childElementCount) list.append(el('li', 'ojei-meta', '저장된 문답이 없습니다.'));
                    const detail = group('ojei-stack', list);
                    for (const score of (gradingEvidence && record.confirmedItems) || []) {
                        detail.append(el('h4', '', '확정 평가 · ' + score.label + ' ' + score.score + '/' + score.max + '점'));
                        for (const [key, label] of Object.entries({reason:'판단 근거',evidence:'답변 근거',strength:'잘한 점',rethink:'다시 생각할 점',next:'다음 단계'})) {
                            if (score[key]) detail.append(el('p','ojei-pre',label + ': ' + score[key]));
                        }
                    }
                    if (inline) inline.replaceChildren(el('strong','',s.name + ' · ' + record.attempt + '회차 원문'),detail);
                    else openDialog(s.name + ' · 확정 평가 근거', detail, [button('닫기', closeDialog)]);
                } catch (err) { if (visible()) { if (inline) inline.textContent = err.message; else say(err.message, true); } }
            }
            // 제출 여부: 제출 = finished with answers, 진행 중 = answers without a finished submission, 미제출 = no answer yet.
            const submitState = s => s.submitted ? 'submitted' : s.answers > 0 ? 'progress' : 'open';
            const SUBMIT_LABEL = {submitted: '제출', progress: '진행 중', open: '미제출'};
            function roster(rows) {
                const box = group('ojei-stack');
                const search = el('input'); search.type = 'search'; search.placeholder = '학생 이름 검색'; search.setAttribute('aria-label', search.placeholder);
                const filter = el('select'); filter.setAttribute('aria-label', '제출 여부');
                for (const [key,label] of [['all','전체'],['submitted','제출'],['progress','진행 중'],['open','미제출']]) filter.add(new Option(label,key));
                const attention = el('select'); attention.setAttribute('aria-label', '응시 신호 거르기');
                attention.add(new Option('모든 응시 신호','all')); attention.add(new Option('확인 필요','attention'));
                const entries = new Map();
                const columns = isReport ? ['학생', '제출 상태', '회차·응답 수', '제출 시각', '원문', '교사 기록'] : ['학생', '제출 여부', '제출 시각', '원문'];
                const table = el('table', 'ojei-receipts-table');
                if (!isReport) table.setAttribute('data-ojp-teacher-receipts','');
                table.setAttribute('role', 'table');
                table.setAttribute('aria-label', isReport ? '학생별 보고서 기록' : '학생별 제출 현황');
                const head = table.createTHead(), heading = head.insertRow();
                head.setAttribute('role','rowgroup'); heading.setAttribute('role','row');
                for (const label of columns) {
                    const th = el('th','',label); th.scope = 'col'; th.setAttribute('role','columnheader'); heading.append(th);
                }
                const frame = group('ojei-receipts-frame',table);
                const empty = el('p','ojei-meta','해당하는 학생이 없습니다.');
                function cell(index, value) {
                    const node = el(index === 0 ? 'th' : 'td');
                    node.setAttribute('role',index === 0 ? 'rowheader' : 'cell');
                    if (index === 0) node.scope = 'row';
                    const label = el('span','ojei-receipt-label',columns[index]);
                    label.setAttribute('aria-hidden','true');
                    node.append(label,value);
                    return node;
                }
                function draw() {
                    const shown = rows.filter(s => s.name.includes(search.value.trim()) && (filter.value === 'all' || submitState(s) === filter.value)
                        && (!watching || attention.value === 'all' || focusState(s)?.unseen || focusState(s)?.focus.connection === 'delayed'));
                    if (!isReport) {
                        const n = key => rows.filter(s => submitState(s) === key).length;
                        const summary = '전체 ' + rows.length + '명 · 제출 ' + n('submitted') + '명 · 진행 중 ' + n('progress') + '명 · 미제출 ' + n('open') + '명 · 표시 ' + shown.length + '명';
                        if (summaryLine.textContent !== summary) summaryLine.textContent = summary;
                    }
                    const present = new Set();
                    for (const value of rows) {
                        const key = [value.student,value.targetId,value.attempt].join(':'); present.add(key);
                        let item = entries.get(key);
                        if (item) { item.update(value); item.entry.hidden = !shown.includes(value); continue; }
                        let s = value;
                        const state = isReport ? s.state : SUBMIT_LABEL[submitState(s)];
                        const entry = table.createTBody(); entry.className = 'ojei-receipt'; entry.setAttribute('role','rowgroup');
                        const row = entry.insertRow(); row.className = 'ojei-receipt-summary'; row.setAttribute('role','row');
                        const inline = group('ojei-original'); inline.hidden = true;
                        const detail = entry.insertRow(); detail.className = 'ojei-receipt-detail'; detail.hidden = true; detail.setAttribute('role','row');
                        const detailCell = detail.insertCell(); detailCell.colSpan = columns.length; detailCell.setAttribute('role','cell');
                        detailCell.append(inline);
                        let sequence = 0;
                        const original = button('문답 원문', () => {
                            const version = ++sequence; detail.hidden = inline.hidden = !inline.hidden;
                            original.setAttribute('aria-expanded', String(!inline.hidden));
                            if (inline.hidden) { inline.replaceChildren(); return; }
                            inline.textContent = '문답을 불러오는 중입니다.';
                            openRecord(s, inline, () => live() && inline.isConnected && sequence === version);
                        });
                        inline.id = 'ojei-original-' + current.id + '-' + (s.targetId || targetFocus) + '-' + s.student;
                        original.setAttribute('aria-label',s.name + ' · 문답 원문');
                        original.setAttribute('aria-controls', inline.id); original.setAttribute('aria-expanded','false');
                        const name = cell(0,el('strong','',s.name));
                        name.id = inline.id + '-name'; detailCell.headers = name.id;
                        const time = s.at && stamp(s.at) ? el('time','',stamp(s.at)) : el('span','ojei-meta','기록 없음');
                        if (time.tagName === 'TIME') time.dateTime = s.at;
                        if (isReport) {
                            row.append(name,cell(1,badge(state,s.submitted?'accent':'')),
                                cell(2,el('span','',s.attempt + '회차 · 응답 ' + s.answers + '개')),cell(3,time),cell(4,original));
                            // 특기사항 is written and approved per student in the report step; this table only shows its state.
                            row.append(cell(5,group('ojei-actions',s.total != null ? el('strong','','확정 ' + s.total + '점') : null,
                                s.total != null ? button('확정 평가 근거',()=>openRecord(s)) : null,badge('특기사항 · ' + s.noteStatus))));
                        } else {
                            row.append(name,cell(1,group('ojei-submit-state',badge(state,s.submitted?'accent':''),
                                el('span','ojei-meta',s.attempt + '회차 · 응답 ' + s.answers + '개'),watching?focusView(s):null)),cell(2,time),cell(3,group('ojei-row-tools',original,
                                    watching?button('기록 보기',()=>recordDialog({...s,studentId:s.student,status:s.status || (s.submitted?'graded':'active')},s.attempt)):null)));
                        }
                        entry.dataset.student = String(s.student); entry.dataset.attempt = String(s.attempt);
                        item = {entry, update(next) {
                            if (JSON.stringify(next) === JSON.stringify(s) && !watching) return;
                            s = next;
                            name.querySelector('strong').textContent = s.name;
                            if (!isReport) {
                                const stateBox = row.cells[1].querySelector('.ojei-submit-state');
                                // Keep record/original buttons and expanded transcript nodes intact during polling.
                                const fresh = group('ojei-submit-state',badge(SUBMIT_LABEL[submitState(s)],s.submitted?'accent':''),
                                    el('span','ojei-meta',s.attempt + '회차 · 응답 ' + s.answers + '개'));
                                if (watching) fresh.append(focusView(s));
                                if (stateBox.innerHTML !== fresh.innerHTML) {
                                    // A focused acknowledgement is kept until its action finishes; no auto-focus on refresh.
                                    if (!stateBox.contains(document.activeElement)) stateBox.replaceChildren(...fresh.childNodes);
                                    else {
                                        const oldLabels = stateBox.querySelector('.ojei-focus-labels'), newLabels = fresh.querySelector('.ojei-focus-labels');
                                        if (oldLabels && newLabels) oldLabels.replaceChildren(...newLabels.childNodes);
                                        const ack = stateBox.querySelector('.ojei-focus-state button');
                                        if (ack && !focusState(s)?.unseen) { ack.textContent = '확인됨'; ack.setAttribute('aria-disabled','true'); }
                                    }
                                }
                                const timeCell = row.cells[2];
                                const text = s.at && stamp(s.at) ? stamp(s.at) : '기록 없음';
                                const oldTime = timeCell.querySelector('time,span:not(.ojei-receipt-label)');
                                if (oldTime && oldTime.textContent !== text) oldTime.textContent = text;
                            }
                        }};
                        entries.set(key,item); entry.hidden = !shown.includes(value);
                    }
                    for (const [key,item] of entries) if (!present.has(key)) { item.entry.remove(); entries.delete(key); }
                    empty.hidden = shown.length > 0;
                    updateWarnings();
                }
                search.addEventListener('input', draw); filter.addEventListener('change', draw); attention.addEventListener('change',draw); draw();
                box.updateRows = fresh => { rows = fresh; watchedRows = fresh; draw(); };
                if (isReport) box.append(group('ojei-toolbar', search, filter), frame, empty);
                else {
                    // 제출 현황: 배포본 · 학생 검색 · 제출 여부 · 새로고침 share one filter row.
                    filters.bar.querySelectorAll('[data-ojei-roster-filter]').forEach(node => node.remove());
                    const controls = [search,filter,...(watching?[attention]:[])];
                    for (const control of controls) control.dataset.ojeiRosterFilter = '';
                    filters.bar.append(...controls, filters.refresh);
                    box.append(frame, empty);
                }
                return box;
            }
            function editor(saved, activity) {
                const evidence = area(saved.fields.evidence, 9, 160000);
                const observation = area(saved.fields.observation, 3, 160000);
                const nextLesson = area(saved.fields.nextLesson, 3, 160000);
                const fields = () => ({evidence: evidence.value, observation: observation.value, nextLesson: nextLesson.value});
                let saving = false, included = saved.includedNotes || [];
                const refs = () => included.map(n => n.ref);
                const appendix = group('ojei-stack');
                function drawNotes() {
                    appendix.replaceChildren();
                    if (included.length) appendix.append(el('h4','','교사 보고서에 포함할 특기사항'),
                        ...included.map(n => group('ojei-stack',el('strong','',n.name),el('p','ojei-pre',n.text))));
                }
                refreshNotes = async () => {
                    const latest = await api(path + 'report');
                    if (live()) { included = latest.includedNotes || []; drawNotes(); update(); }
                };
                const status = el('p', 'ojei-meta'); status.setAttribute('role', 'status');
                const save = button('보고서 저장', async () => {
                    const sent = fields(); saving = save.disabled = true;
                    try {
                        const result = await api(path + 'report', {revision: saved.revision, fields: sent, noteRefs:refs()});
                        if (!live()) return;
                        saved = result; say('');
                    } catch (err) { if (live()) say(err.message, true); }
                    finally { saving = false; if (live()) update(); }
                }, 'primary');
                const download = button('저장본 내려받기', async () => {
                    try {
                        const file = await api(path + 'report/download');
                        if (!live()) return;
                        const link = el('a'); link.href = URL.createObjectURL(new Blob([file.content], {type:'text/plain;charset=utf-8'}));
                        link.download = file.filename; document.body.append(link); link.click(); link.remove();
                        setTimeout(() => URL.revokeObjectURL(link.href), 1000);
                    } catch (err) { if (live()) say(err.message, true); }
                });
                function update() {
                    dirty = Object.entries(fields()).some(([key, value]) => value !== saved.fields[key]);
                    const notesChanged = JSON.stringify(refs()) !== JSON.stringify(saved.noteRefs || []);
                    save.disabled = saving || (!dirty && !notesChanged); download.disabled = !saved.revision;
                    status.textContent = (saved.revision ? '저장본 ' + saved.revision + ' · ' + stamp(saved.savedAt) : '아직 저장본 없음')
                        + (dirty ? ' · 저장하지 않은 변경' : '') + (notesChanged ? ' · 특기사항 포함 목록 변경' : '');
                }
                for (const control of [evidence, observation, nextLesson]) control.addEventListener('input', update);
                const fill = button('활동 근거로 초안 채우기', async () => {
                    if (evidence.value && !(await ask('활동 결과와 근거를 다시 채울까요?', '관찰한 점과 다음 수업 기록은 유지됩니다.', '다시 채우기'))) return;
                    if (!live()) return;
                    fill.disabled = evidence.readOnly = true;
                    try {
                        const fresh = await api(path + 'report/evidence');
                        if (!live()) return;
                        evidence.value = fresh.draft; counts.textContent = fresh.counts;
                        records.lastElementChild.replaceWith(roster(fresh.students)); update(); evidence.focus();
                    } catch (err) { if (live()) say(err.message, true); }
                    finally { fill.disabled = evidence.readOnly = false; }
                });
                update();
                const records = el('details');
                records.append(el('summary', '', '학생별 제출·확정 상태와 문답 원문'), roster(activity.students));
                const counts = el('p','ojei-meta',activity.counts);
                drawNotes();
                body.append(counts, records, group('ojei-actions',fill),
                    field('활동 결과와 근거', evidence), field('관찰한 점', observation), field('다음 수업에서 보완할 점', nextLesson),
                    appendix, status, group('ojei-actions',save, download, button('저장본 다시 열기', async () => { if (await leaveOk() && live()) show(); })));
            }
            let loading = false, refreshAgain = false;
            async function load() {
                if (loading) { refreshAgain = true; return; }
                if (!live()) return;
                loading = true; clearTimeout(timer);
                if (!activeRoster) body.textContent = '불러오는 중입니다.';
                try {
                    const activity = await api(path + (isReport ? 'report/evidence' : 'submissions'),undefined,
                        !isReport && !isHistory && targetFocus ? {target:targetFocus} : {});
                    if (!live()) return;
                    const saved = isReport ? await api(path + 'report') : null;
                    if (!live()) return;
                    refreshProblem = '';
                    if (isReport) { body.replaceChildren(); editor(saved, activity); }
                    else {
                        watchedRows = activity.students;
                        if (activeRoster) activeRoster.updateRows(watchedRows);
                        else { activeRoster = roster(watchedRows); body.replaceChildren(activeRoster); }
                    }
                } catch (err) {
                    if (live()) {
                        refreshProblem = err.message;
                        updateWarnings();
                        if (!activeRoster) body.replaceChildren(el('p', 'ojei-error', err.message), button('다시 불러오기', load));
                    }
                } finally {
                    loading = false;
                    if (watching && live() && !document.hidden) {
                        timer = setTimeout(load,refreshAgain?0:2000); refreshAgain = false;
                    }
                }
            }
            if (watching) {
                liveRefresh = load;
                filters.refresh = button('새로고침',load);
            }
            load();
        }

        // ---------------- Progress ----------------
        function stepProgress(generation) {
            let filter = 'all';
            let target = String(targetFocus);
            const chips = group('ojei-segmented ojei-filter');
            chips.setAttribute('role', 'group'); chips.setAttribute('aria-label', '상태로 거르기');
            const targetSelect = el('select'); targetSelect.classList.add('ojei-compact'); targetSelect.setAttribute('aria-label', '대상');
            targetSelect.add(new Option('전체 대상', '0'));
            for (const t of current.receipts ?? current.targets) targetSelect.add(new Option(t.label, String(t.id)));
            targetSelect.value = target;
            if(targetFocus && !targetSelect.value){panel.append(deploymentDirectory(generation));return;}
            targetSelect.addEventListener('change', () => { targetFocus=Number(targetSelect.value);show(); });
            const banner = group('ojei-banner');
            const table = group('ojei-list');
            const checked = el('p', 'ojei-meta');
            const watcher = focusWatcher(() => render());
            const progressEntries = new Map();
            let view = 'students';
            const viewSeg = group('ojei-segmented');
            viewSeg.setAttribute('role', 'group'); viewSeg.setAttribute('aria-label', '보기');
            const studentArea = group('ojei-stack', watcher.node, group('ojei-toolbar', chips, checked), banner, table);
            const analysisArea = group('ojei-stack');
            analysisArea.hidden = true;
            let analysisData = null;
            async function loadAnalysis() {
                analysisArea.replaceChildren(el('p', 'ojei-meta', '집계하는 중입니다.'));
                try {
                    analysisData = await api(endpoint('analysis'), undefined, {target});
                    if (generation !== ticket) return;
                    drawAnalysis();
                } catch (err) { analysisArea.replaceChildren(el('p', 'ojei-error', err.message)); }
            }
            function drawAnalysis() {
                const data = analysisData;
                const summaryCard = group('ojei-card ojei-summary-card', group('ojei-toolbar', el('h3', '', '다음 수업 요약'),
                    current.aiAvailable ? button(data.summary ? '다시 만들기' : '요약 만들기', async event => {
                        event.currentTarget.disabled = true;
                        try { analysisData = await api(endpoint('summary'), {}); drawAnalysis(); } catch (err) { say(err.message, true); event.currentTarget.disabled = false; }
                    }) : null));
                if (data.summary) {
                    const list = el('ul', 'ojei-events');
                    for (const line of data.summary.lines) list.append(el('li', '', line));
                    summaryCard.append(list, el('p', 'ojei-meta', stamp(data.summary.at) + ' · 확정 ' + data.summary.students + '명 기준' + (data.summary.students !== data.students.confirmed ? ' · 새 결과가 있어 다시 만들 수 있습니다' : '')));
                } else summaryCard.append(el('p', 'ojei-meta', current.aiAvailable ? '집계 숫자만 AI에 보내 다섯 줄로 정리합니다. 학생 이름과 답변은 보내지 않습니다.' : 'AI 작업이 배정되지 않아 요약을 만들 수 없습니다.'));
                analysisArea.replaceChildren(group('ojei-toolbar', el('p', 'ojei-meta', '확정 ' + data.students.confirmed + '명 · 응시 완료 ' + data.students.graded + '명 · 대상 ' + data.students.total + '명'),
                    group('ojei-actions', button('발표용 보기', () => openDialog('발표용 보기', analysisView(data, true), [button('닫기', closeDialog)])),
                        button('분석 다운로드', () => analysisCsv(data)))), summaryCard, analysisView(data));
            }
            for (const [key, label] of [['students', '학생별'], ['content', '학습 내용별']]) {
                const b = button(label, () => {
                    view = key;
                    viewSeg.querySelectorAll('button').forEach(x => x.setAttribute('aria-pressed', String(x === b)));
                    studentArea.hidden = view !== 'students'; analysisArea.hidden = view !== 'content';
                    if (view === 'content') loadAnalysis();
                });
                b.setAttribute('aria-pressed', String(key === view));
                viewSeg.append(b);
            }
            actions.append(targetSelect);
            panel.append(viewSeg, studentArea, analysisArea);
            const groups = {
                all: ['전체', () => true], notStarted: ['미응시', s => s.status === 'assigned' || s.status === 'missed'],
                active: ['응시 중', s => ['active', 'pending', 'processing'].includes(s.status)],
                toGrade: ['채점 대기', s => s.status === 'graded' && ['proposed', 'none'].includes(s.release)],
                saved: ['저장·공개', s => ['saved', 'published', 'stale'].includes(s.release)],
                attention: ['확인 필요', s => watcher.state(s)?.unseen || watcher.state(s)?.focus.connection === 'delayed'],
            };
            function render() {
                if (!progress) return;
                const rows = progress.students.filter(s => target === '0' || String(s.targetId) === target);
                watcher.update(rows);
                chips.replaceChildren(...Object.entries(groups).map(([key, [label, test]]) => {
                    const b = button(label + ' ' + rows.filter(test).length, () => { filter = key; render(); });
                    b.setAttribute('aria-pressed', String(filter === key));
                    return b;
                }));
                const pending = rows.filter(s => s.needsFinalize);
                banner.replaceChildren();
                if (pending.length) {
                    banner.append(el('p', '', '마감으로 끝난 응시 ' + pending.length + '명을 그때까지의 대화로 채점해야 합니다.'),
                        button('마감 채점 실행', () => finalize(pending.map(s => s.studentId)), 'primary'));
                }
                if (progress.roster === 'unavailable') banner.append(el('p', 'ojei-meta', '그룹 명단을 확인하지 못해 새로 들어온 학생은 반영하지 못했습니다.'));
                const shown = rows.filter(groups[filter][1]);
                table.querySelector('.ojei-empty')?.remove();
                if (!shown.length) table.append(group('ojei-empty', el('p', '', '해당하는 학생이 없습니다.')));
                const present = new Set();
                for (const s of shown) {
                    const key = [s.studentId,s.targetId,s.attempt].join(':'); present.add(key);
                    const previous = progressEntries.get(key);
                    const focus = watcher.state(s);
                    const signature = JSON.stringify([s,focus?.unseen]);
                    if (previous?.signature === signature) continue;
                    const latestRow = () => progress.students.find(r=>r.studentId===s.studentId && r.targetId===s.targetId && r.attempt===s.attempt) || s;
                    const tools = group('ojei-row-tools', button('기록 보기', () => recordDialog(latestRow(),s.attempt)));
                    if (s.status === 'graded' || s.status === 'missed' || s.needsFinalize) {
                        const grade=button('채점하기', () => { targetFocus=s.targetId; gradingFocus = s.studentId; go('grading'); });grade.dataset.ojeiGradeAction='';tools.append(grade);
                    }
                    tools.querySelectorAll('button').forEach(b => { b.dataset.student = String(s.studentId); });
                    const signals = [s.departures ? '이탈 ' + s.departures : '', s.pastes ? '붙여넣기 ' + s.pastes : ''].filter(Boolean).join(' · ');
                    const content = group('ojei-grow', group('ojei-row-title', el('strong', '', s.name), badge(statusText(s), s.status === 'active' ? 'accent' : ''),
                        s.release && RELEASE[s.release] ? badge(RELEASE[s.release]) : null),
                        el('p', 'ojei-meta', [s.target, s.attempt > 1 ? s.attempt + '회차' : '', s.turn ? '질문 ' + s.turn : '', signals,
                            s.teacherTotal !== null ? '확정 ' + s.teacherTotal + '/' + s.max : s.aiTotal !== null ? 'AI ' + s.aiTotal + '/' + s.max : ''].filter(Boolean).join(' · ')),watcher.view(s));
                    if (previous) {
                        const oldGrade=previous.node.querySelector('[data-ojei-grade-action]'),newGrade=tools.querySelector('[data-ojei-grade-action]');
                        if(oldGrade&&!newGrade)oldGrade.remove();else if(!oldGrade&&newGrade)previous.node.lastElementChild.append(newGrade);
                        if (!previous.node.firstElementChild.contains(document.activeElement)) {
                            previous.node.firstElementChild.replaceWith(content); previous.signature = signature;
                        } else {
                            const labels=previous.node.querySelector('.ojei-focus-labels'), fresh=content.querySelector('.ojei-focus-labels');
                            if (labels && fresh) labels.replaceChildren(...fresh.childNodes);
                            const ack=previous.node.querySelector('.ojei-focus-state button');
                            if (ack && !focus?.unseen) { ack.textContent='확인됨';ack.setAttribute('aria-disabled','true'); }
                        }
                    } else {
                        const node=group('ojei-row',content,tools);node.dataset.student=String(s.studentId);node.dataset.attempt=String(s.attempt);
                        table.append(node);progressEntries.set(key,{node,signature});
                    }
                }
                for(const [key,item] of progressEntries) if(!present.has(key)){item.node.remove();progressEntries.delete(key);}
                checked.textContent = stamp(progress.checkedAt, true) + ' 확인';
            }
            let polling = false, pollAgain = false;
            async function poll() {
                if (polling) { pollAgain = true; return; }
                if (generation !== ticket) return;
                polling = true;
                clearTimeout(timer);
                try {
                    const signature = JSON.stringify(progress?.students || []);
                    await loadProgress();
                    if (generation !== ticket) return;
                    if (JSON.stringify(progress.students) !== signature || !table.childElementCount) render();
                    else { watcher.update(progress.students.filter(s=>target==='0'||String(s.targetId)===target));checked.textContent = stamp(progress.checkedAt, true) + ' 확인'; }
                } catch (err) { if (generation === ticket) watcher.update((progress?.students || []).filter(s=>target==='0'||String(s.targetId)===target),err.message); }
                finally {
                    polling = false;
                    if (generation === ticket && !document.hidden) { timer = setTimeout(poll,pollAgain?0:2000);pollAgain=false; }
                }
            }
            async function finalize(ids) {
                say('마감 채점을 진행하고 있습니다.');
                let remaining = ids, rounds = 0;
                let failed = 0;
                try {
                    while (remaining.length) {
                        const result = await api(endpoint('finalize'), {students: remaining});
                        const queued = result.results.filter(r => r.result === 'queued').map(r => r.studentId);
                        failed += result.results.filter(r => r.result === 'failed').length + (rounds >= 8 ? queued.length : 0);
                        if (queued.length) rounds++;
                        remaining = [...(rounds > 8 ? [] : queued), ...result.remaining];
                    }
                    say(failed ? '일부(' + failed + '명)는 AI 채점에 실패했습니다. 채점 단계에서 직접 채점하세요.' : '마감 채점을 마쳤습니다.', failed > 0);
                } catch (err) { say(err.message, true); }
                poll();
            }
            say('진행 상황을 불러오는 중입니다.');
            liveRefresh = poll;
            poll().then(() => { if (generation === ticket && notice.textContent.startsWith('진행 상황')) say(''); });
        }
        async function recordDialog(s, attempt) {
            const version=ticket;
            try {
                const target = s.targetId || targetFocus;
                const data = await api(endpoint('monitor'), undefined, {student:s.studentId,...(target?{target}:{}),...(attempt?{attempt}:{})});
                if(version!==ticket)return;
                const detail = data.detail;
                const body = group('ojei-stack', el('p', 'ojei-meta', [s.target, statusText(s), detail.attempts.length > 1 ? detail.attempt + '회차' : ''].filter(Boolean).join(' · ')),
                    transcriptView(detail), eventsView(detail));
                openDialog(s.name + ' · 기록', body, [button('닫기', closeDialog)]);
            } catch (err) { say(err.message, true); }
        }

        // ---------------- 6. Grading ----------------
        let gradingFocus = selectedStudent||null;
        function stepGrading(generation) {
            // D-017: the 평가 step approves scores only. Feedback and 특기사항 are written in the report step.
            const filters = deploymentFilter(generation);
            if (!filters) return;
            let filter = 'review';
            let selected = gradingFocus||selectedStudent||null;
            let detailRequest=0;
            let activeDraftSave = null;
            gradingLeave = () => new Promise(resolve => {
                let result=false;
                const error=el('p','ojei-error');
                openDialog('채점 초안을 저장할까요?',group('ojei-stack',el('p','','현재 학생의 입력만 처리합니다. 점수 승인과 학생 공개는 별도입니다.'),error),[
                    button('변경 버리기',()=>{dirty=false;result=true;closeDialog();}),
                    button('초안 저장 후 이동',async()=>{try{if(!activeDraftSave)throw Error('초안 연결을 먼저 확인하세요.');await activeDraftSave();if(dirty)throw Error('저장 중 바뀐 입력이 있습니다. 다시 저장하세요.');result=true;closeDialog();}catch(err){error.textContent=err.message;}}),
                    button('계속 편집',closeDialog,'primary')]);
                dialog.addEventListener('close',()=>resolve(result),{once:true});
            });
            gradingFocus = null;
            const picked = new Set();
            const list = el('aside','ojei-grade-list');list.id='ojei-grading-roster';list.setAttribute('aria-label','채점 학생 명단');
            const middle = el('section','ojei-grade-main');middle.setAttribute('aria-label','선택 학생의 응시 근거');
            const side = el('aside','ojei-grade-side');side.setAttribute('aria-label','공식 루브릭과 교사 점수');
            const gradingBody=group('ojei-grade-layout',list,middle,side);
            const panes=group('ojei-review-panes');panes.setAttribute('role','group');panes.setAttribute('aria-label','채점 영역');
            function selectPane(key){gradingBody.dataset.pane=key;for(const b of panes.children)b.setAttribute('aria-pressed',String(b.dataset.pane===key));if(key==='roster'){list.hidden=false;gradingBody.classList.remove('is-roster-collapsed');rosterToggle.setAttribute('aria-expanded','true');rosterToggle.textContent='학생 명단 접기';}}
            for(const [key,label] of [['roster','학생'],['evidence','제출·근거'],['rubric','루브릭']]){const b=button(label,()=>selectPane(key));b.dataset.pane=key;panes.append(b);}
            const rosterToggle=button('학생 명단 접기',()=>{list.hidden=!list.hidden;rosterToggle.setAttribute('aria-expanded',String(!list.hidden));rosterToggle.textContent=list.hidden?'학생 명단 열기':'학생 명단 접기';gradingBody.classList.toggle('is-roster-collapsed',list.hidden);});
            rosterToggle.setAttribute('aria-controls',list.id);rosterToggle.setAttribute('aria-expanded','true');selectPane(selected?'evidence':'roster');
            const filterSelect = el('select'); filterSelect.classList.add('ojei-compact'); filterSelect.setAttribute('aria-label', '학생 거르기');
            for (const [key, label] of [['review', '채점할 학생'], ['flagged', '확인 필요'], ['proposed', 'AI 채점'], ['saved', '점수 승인'], ['all', '전체']]) filterSelect.add(new Option(label, key));
            filterSelect.addEventListener('change', () => { filter = filterSelect.value; renderList(); });
            const search = el('input'); search.type = 'search'; search.placeholder = '학생 이름 검색'; search.setAttribute('aria-label', search.placeholder);
            search.addEventListener('input', () => renderList());
            filters.bar.append(search, filterSelect);
            const scoreBulk = button('점수 일괄 승인', event => bulkScores(event.currentTarget));
            const aiBulk = button('AI 채점 요청', event => requestAi(event.currentTarget, picked.size ? scope().filter(s => picked.has(s.studentId)) : scope()));
            aiBulk.dataset.ojeiActiveOnly = '';
            const {bar, count: bulkCount} = bulkBar(aiBulk, scoreBulk, button('점수 다운로드', downloadDialog), filters.refresh);
            const meta = el('p', 'ojei-meta');
            panel.append(group('ojei-section-head', group('ojei-section-title', el('h3', '', '학생 제출 평가'), meta), bar),
                group('ojei-grading-tools',rosterToggle,el('span','ojei-meta','학생 선택 → 원문 확인 → 루브릭 점수 승인')),panes,gradingBody);
            const tests = {
                review: s => s.status === 'graded' || s.status === 'missed' || s.needsFinalize,
                flagged: s => s.flags.length > 0 && (s.status === 'graded' || s.needsFinalize),
                proposed: s => s.release === 'proposed', saved: s => ['saved', 'published', 'stale'].includes(s.release), all: () => true,
            };
            function order(s) { return s.release === 'proposed' ? (s.flags.length ? 0 : 1) : s.release === 'none' ? 0 : 2; }
            function scoreBadge(s) {
                const confirmed = typeof s.scoreConfirmed === 'boolean' ? s.scoreConfirmed : s.scoreApproved;
                return confirmed ? badge('점수 승인', 'success') : s.pendingCriteria > 0 ? badge('판정 유보 · ' + s.pendingCriteria + '항목') : s.release === 'proposed' ? badge('AI 채점', 'accent') : badge('평가 전');
            }
            function visibleRows() {
                const term = search.value.trim();
                return progress.students.filter(tests[filter]).filter(s => !term || s.name.includes(term))
                    .sort((a, b) => order(a) - order(b) || a.name.localeCompare(b.name, 'ko'));
            }
            function renderList() {
                const rows = visibleRows();
                const all = scope();
                meta.textContent = (filters.target?.label || '') + ' · 전체 ' + all.length + '명 · 제출 ' + all.filter(s => s.submitted).length + '명';
                list.replaceChildren(el('p', 'ojei-meta', rows.length + '명 표시 · 체크한 학생 ' + picked.size + '명'));
                for (const s of rows) {
                    const c = el('input'); c.type = 'checkbox'; c.checked = picked.has(s.studentId);
                    c.setAttribute('aria-label', s.name + ' 선택');
                    // Bulk score approval skips flagged AI proposals (reported per student); they are opened one by one.
                    if (s.flags.length && s.release === 'proposed') c.title = '확인이 필요한 학생은 점수 일괄 승인에서 건너뜁니다. 열어서 채점하세요.';
                    c.addEventListener('change', () => { if (c.checked) picked.add(s.studentId); else picked.delete(s.studentId); renderList(); });
                    const open = button('', async () => { if(selected===s.studentId){selectPane('evidence');return;}if(!(await leaveOk()))return;dirty=false;selected = s.studentId;selectPane('evidence'); renderList(); loadDetail(); });
                    open.className = 'ojei-grade-pick';open.setAttribute('aria-label',s.name+' 채점 근거 확인');
                    if (s.studentId === selected) open.setAttribute('aria-current', 'true');
                    const total = s.teacherTotal ?? s.aiTotal;
                    const waitingReview = ['proposed', 'none'].includes(s.release);
                    open.append(group('ojei-pick-head', el('strong', '', s.name), scoreBadge(s)),
                        el('span', 'ojei-meta', [s.submitted ? '제출' : statusText(s), total !== null && total !== undefined ? total + ' / ' + s.max + '점' : '',
                            s.baseScoreCount > 0 ? '시간 기본점수 ' + s.baseScoreCount + '항목' : '',
                            waitingReview && s.flags.length ? s.flags.map(f => FLAGS[f]).join(' · ') : ''].filter(Boolean).join(' · ')));
                    list.append(group('ojei-grade-row', c, open));
                }
                bulkCount.textContent = '선택 ' + picked.size + '명 / 전체 ' + scope().length + '명';
            }
            function scope() { return progress.students.filter(s => !targetFocus || s.targetId === targetFocus); }
            // Checked students, or every student with a submission or a grade when nothing is checked.
            function bulkRows() {
                const rows = scope();
                return picked.size ? rows.filter(s => picked.has(s.studentId)) : rows.filter(s => s.status === 'graded' || s.release !== 'none');
            }
            async function bulkScores(control) {
                const title = '점수 일괄 승인';
                const {targets, skipText} = partition(bulkRows(), s => s.release === 'none' ? (s.status === 'graded' ? 'AI 제안 없음' : '제출 기록 없음')
                    : s.release !== 'proposed' ? '이미 점수 승인됨' : s.flags.length ? '확인 필요' : '');
                if (!targets.length) { say(title + ' 대상이 없습니다. ' + skipText, true); return; }
                const lines = ['대상 ' + targets.length + '명, ' + skipText + '.',
                    'AI 제안 점수를 교사 점수로 저장합니다. 피드백·특기사항은 보고서 단계에서 따로 승인하며, 학생에게 공개되지 않습니다.',
                    picked.size ? '체크한 학생만 처리합니다.' : '체크한 학생이 없어 처리할 수 있는 전체 학생을 처리합니다.'];
                if (!(await bulkAsk(title + '을 할까요?', lines, title))) return;
                control.disabled = true;
                try {
                    const results = await runBulk('confirm', targets.map(s => s.studentId));
                    picked.clear();
                    await loadProgress();
                    if (generation !== ticket) return;
                    renderList(); if (selected) loadDetail();
                    bulkReport(title, results, new Map(progress.students.map(s => [s.studentId, s.name])));
                } catch (err) { say(err.message, true); }
                finally { control.disabled = false; }
            }
            // AI grading on request: closed attempts are graded as they are; unfinished ones only after the teacher
            // explicitly ends them, so an assessment without a deadline can still be graded.
            function aiState(s) {
                if (s.status === 'graded' || s.status === 'assigned' || s.status === 'missed') return null;
                return s.needsFinalize || s.window === 'closed' ? 'closed' : 'open';
            }
            function requestAi(control, rows) {
                const title = 'AI 채점 요청';
                const {targets, skipText} = partition(rows, s => s.status === 'graded' ? '이미 채점됨' : ['assigned', 'missed'].includes(s.status) ? '응시 기록 없음' : '');
                if (!targets.length) { say(title + ' 대상이 없습니다. ' + skipText, true); return; }
                const open = targets.filter(s => aiState(s) === 'open');
                const closeBox = open.length ? check('응시 중인 학생 ' + open.length + '명의 응시를 종료하고 지금까지의 대화로 채점합니다.', false) : null;
                const error = el('p', 'ojei-meta ojei-error');
                const lines = [el('p', '', '대상 ' + targets.length + '명, ' + skipText + '.'),
                    el('p', 'ojei-meta', 'AI 채점 결과는 교사에게만 보이는 제안입니다. 점수 승인과 학생 공개는 따로 합니다.'),
                    el('p', 'ojei-meta', rows.length === 1 ? '이 학생만 처리합니다.' : picked.size ? '체크한 학생만 처리합니다.' : '체크한 학생이 없어 현재 범위의 전체 학생을 처리합니다.')];
                if (closeBox) lines.push(closeBox.label, el('p', 'ojei-meta', '종료한 응시는 학생이 이어서 답할 수 없습니다. 필요하면 재응시를 열어 주세요. 체크하지 않으면 응시 중인 학생은 건너뜁니다.'));
                openDialog(title, group('ojei-stack', ...lines, error), [button('취소', closeDialog), button('AI 채점 시작', async () => {
                    const close = closeBox?.box.checked === true;
                    const ids = targets.filter(s => close || aiState(s) === 'closed').map(s => s.studentId);
                    if (!ids.length) { error.textContent = '바로 채점할 학생이 없습니다. 응시 중인 학생을 종료하려면 체크하세요.'; return; }
                    closeDialog(); control.disabled = true; say('AI 채점을 진행하고 있습니다. 학생 ' + ids.length + '명');
                    const results = targets.filter(s => !ids.includes(s.studentId)).map(s => ({studentId: s.studentId, result: 'skipped', reason: '응시 중'}));
                    try {
                        // A grading that needs more than one server slice comes back as queued and is resumed.
                        let remaining = ids, rounds = 0;
                        while (remaining.length) {
                            const data = await api(endpoint('finalize'), {students: remaining, close});
                            const queued = [];
                            for (const r of data.results) {
                                if (r.result === 'queued' && rounds < 8) { queued.push(r.studentId); continue; }
                                results.push(r.result === 'graded' ? {studentId: r.studentId, result: 'done'}
                                    : r.result === 'failed' ? {studentId: r.studentId, result: 'failed', reason: 'AI 채점 실패 · 다시 요청하거나 직접 채점'}
                                    : {studentId: r.studentId, result: 'skipped', reason: r.result === 'busy' ? '처리 중 · 잠시 뒤 다시 요청' : r.result === 'queued' ? '처리가 길어짐 · 다시 요청하면 이어서 채점' : '채점할 응시 아님'});
                            }
                            if (queued.length) rounds++;
                            remaining = [...queued, ...data.remaining];
                            say('AI 채점을 진행하고 있습니다. 남은 학생 ' + remaining.length + '명');
                        }
                        picked.clear();
                        await loadProgress();
                        if (generation !== ticket) return;
                        renderList(); if (selected) loadDetail();
                        bulkReport(title, results, new Map(progress.students.map(s => [s.studentId, s.name])));
                    } catch (err) { say(err.message, true); }
                    finally { control.disabled = false; }
                }, 'primary')]);
            }
            async function loadDetail(attempt) {
                const request=++detailRequest,student=selected;
                activeDraftSave=null;
                gradingCanLeave=null;
                middle.replaceChildren(el('p', 'ojei-meta', '불러오는 중입니다.'));
                side.replaceChildren();
                if (!selected) { middle.replaceChildren(group('ojei-empty', el('p', '', '왼쪽에서 학생을 고르세요.'))); return; }
                try {
                    const data = await api(endpoint('monitor'), undefined, {student:selected,rosterScope:'current',...(targetFocus?{target:targetFocus}:{}),...(attempt?{attempt}:{})});
                    if (generation !== ticket || request!==detailRequest || student!==selected) return;
                    progress = scopedProgress(data);
                    const scoped=progress.students.find(s => s.studentId === student);
                    if(scoped && data.detail.studentId===student) renderDetail(data.detail,scoped);
                } catch (err) { if(generation===ticket && request===detailRequest)middle.replaceChildren(el('p', 'ojei-error', err.message)); }
            }
            function neighbour(delta) {
                const rows = visibleRows();
                const index = rows.findIndex(r => r.studentId === selected);
                return rows[index + delta] || null;
            }
            async function move(delta) {
                const next = neighbour(delta);
                if (!next || !(await leaveOk())) return;
                dirty = false; selected = next.studentId; renderList(); loadDetail();
            }
            function renderDetail(detail, s) {
                selectedStudent=s.studentId;setUrl();
                const flags = s.flags.filter(f => f !== 'grade_review');
                if (detail.grade?.items?.some(i => i.holdForReview || i.teacherReview) || Object.keys(detail.ledger?.scoreReviewTargets || {}).length) flags.push('grade_review');
                const head = group('ojei-row-title', el('h3', '', s.name), badge(statusText(s)), ...flags.map(f => badge(FLAGS[f], 'warning')));
                const attemptPick = el('select'); attemptPick.classList.add('ojei-compact'); attemptPick.setAttribute('aria-label', '회차');
                for (const a of detail.attempts) attemptPick.add(new Option(a + '회차', String(a)));
                attemptPick.value = String(detail.attempt);
                attemptPick.addEventListener('change', async () => {const value=Number(attemptPick.value);if(!(await leaveOk())){attemptPick.value=String(detail.attempt);return;}dirty=false;loadDetail(value);});
                const retake = button('재응시 허용', () => retakeDialog(s));
                retake.dataset.ojeiActiveOnly = '';
                retake.disabled = current.archived === true;
                retake.title = '현재 평가에서 재응시를 열 수 있습니다.';
                const aiOne = detail.latest && aiState(s) ? button('AI 채점 요청', event => requestAi(event.currentTarget, [s])) : null;
                if (aiOne) { aiOne.dataset.ojeiActiveOnly = ''; aiOne.disabled = current.archived === true; }
                middle.replaceChildren(group('ojei-toolbar', head, group('ojei-actions', detail.attempts.length > 1 ? attemptPick : null, aiOne, detail.latest ? retake : null)),
                    el('p', 'ojei-meta', [s.target, s.departures ? '이탈 ' + s.departures + '회' : '', s.pastes ? '붙여넣기 ' + s.pastes + '회 (' + s.pastedChars + '자)' : ''].filter(Boolean).join(' · ')),
                    ...(detail.engineIssue ? [group('ojei-intro', el('strong', '', 'AI 처리 멈춤'),
                        el('p', 'ojei-meta', [detail.engineIssue.state === 'recoverable' ? 'AI 답변이 검증을 통과하지 못함' : 'AI 연결 오류',
                            '단계 ' + (detail.engineIssue.operation || '-'), '원인 ' + (detail.engineIssue.stage || '-'),
                            detail.engineIssue.providerCode ? '응답 코드 ' + detail.engineIssue.providerCode : ''].filter(Boolean).join(' · ')))] : []),
                    transcriptView(detail), ledgerView(detail), eventsView(detail));
                if (!detail.latest) {
                    side.replaceChildren(group('ojei-intro', el('p', '', '지난 회차 기록입니다. 채점은 마지막 회차에서 합니다.')));
                    detail.grade?.items?.forEach((item, index) => {
                        const review = gradeReviewView(detail, index);
                        if (review) side.append(group('ojei-card', el('strong', '', item.label), review));
                    });
                    return;
                }
                const base = detail.teacherGrade || detail.grade;
                const scores = [];
                const form = group('ojei-stack');
                current.rubric.forEach((criterion, index) => {
                    const item = base?.items?.find(i => i.label === criterion.label);
                    const ai = detail.grade?.items?.find(i => i.label === criterion.label);
                    const review = gradeReviewView(detail, index);
                    let value = item ? item.score : null;
                    const buttons = group('ojei-score-levels');
                    buttons.setAttribute('role', 'radiogroup'); buttons.setAttribute('aria-label', criterion.label + ' 점수');
                    const description = el('p', 'ojei-meta');
                    const reason=el('textarea');reason.rows=2;reason.value=detail.teacherGrade ? item?.reason || '' : '';reason.setAttribute('aria-label',criterion.label+' 판단 근거');reason.addEventListener('input',()=>{dirty=true;});
                    // Every level shows its criterion so the teacher compares them without clicking each score.
                    function paint() {
                        buttons.querySelectorAll('button').forEach(b => { const on = Number(b.dataset.score) === value; b.setAttribute('aria-checked', String(on)); b.tabIndex = on || (value === null && b === buttons.firstElementChild) ? 0 : -1; });
                        description.textContent = criterion.levels.some(l => l.score === value) ? '' : current.mode === 'socratic' ? '판정 유보 · 학생 원문을 확인하고 루브릭 점수를 선택하세요.' : '점수를 고르세요.';
                        description.hidden = description.textContent === '';
                    }
                    for (const level of [...criterion.levels].sort((a, b) => b.score - a.score)) {
                        const b = button('', () => { value = level.score; paint(); dirty = true; });
                        b.className = 'ojei-score-level'; b.dataset.score = String(level.score); b.setAttribute('role', 'radio');
                        const marks = [];
                        if (ai && ai.score === level.score) marks.push(el('span', 'ojei-score-level__mark', ai.baseScoreApplied ? '기본점수' : 'AI 제안'));
                        b.append(el('strong', 'ojei-score-level__score', level.score + '점'),
                            el('span', 'ojei-score-level__text', (level.achievementLevel ? level.achievementLevel + ' · ' : '') + level.description), ...marks);
                        b.addEventListener('keydown', event => {
                            const step = {ArrowDown: 1, ArrowRight: 1, ArrowUp: -1, ArrowLeft: -1}[event.key];
                            if (!step) return;
                            event.preventDefault();
                            const all = [...buttons.children], next = all[(all.indexOf(b) + step + all.length) % all.length];
                            next.focus({preventScroll: true}); next.click();
                        });
                        buttons.append(b);
                    }
                    paint();
                    // Criterion feedback is edited in the report step; the saved (or AI draft) wording is sent back unchanged.
                    scores.push({get: () => ({score: value, reason: reason.value, ...Object.fromEntries(BOXES.map(([key]) => [key, String(item?.[key] || '')]))}),set:(score,evidence)=>{value=score;reason.value=evidence||'';paint();},label: criterion.label});
                    form.append(group('ojei-card', group('ojei-card-head', el('strong', '', criterion.label), ai ? badge(ai.baseScoreApplied ? '시간 기본점수 ' + ai.score + '점' : ai.score === null ? 'AI 판정 유보' : 'AI 제안 ' + ai.score + '점') : null),
                        buttons, description, field('교사 판단 근거',reason), review || (ai?.evidence ? el('blockquote', 'ojei-pre', ai.evidence) : null)));
                });
                let workflow=null,pendingDraft=null,draftBusy=false,confirmBusy=false;
                gradingCanLeave=()=>!draftBusy&&!pendingDraft&&!confirmBusy;
                const actualTarget=targetForStudent(s.studentId);
                const gradeAssignment=current.id;
                const workflowPath='assignments/'+gradeAssignment+'/targets/'+actualTarget+'/students/'+s.studentId+'/workflow';
                const draftStatus=el('p','ojei-meta');draftStatus.setAttribute('role','status');
                const draftButton=button('초안 저장',()=>saveDraft().catch(err=>say(err.message,true)));
                const confirmControl=button('점수 승인',confirmScore,'primary');
                const saveNext=button('저장 후 다음 학생',async()=>{try{await saveDraft();if(dirty)throw Error('저장 중 바뀐 입력이 있습니다. 다시 저장하세요.');const next=neighbour(1);if(next){selected=next.studentId;renderList();loadDetail();}}catch(err){say(err.message,true);}});
                const restore=button('보관 초안 확인',()=>{});restore.hidden=true;
                function items(){const out={};scores.forEach((score,index)=>{const criterion=workflow?.source.rubric.criteria[index],item=score.get();if(!criterion)return;if(item.score===null){out[criterion.id]={ungraded:true};return;}const level=criterion.levels?.find(level=>level.score===item.score);out[criterion.id]={...(criterion.rule==='fixed'?{level:level?.id}:{score:item.score}),evidence:item.reason};});return out;}
                function checkedWorkflow(state){const context={source:'oj-essay-interview',evaluation:'essay.target:'+actualTarget,assignment:'essay.design:'+gradeAssignment,student:s.studentId};if(!state?.context||Object.keys(context).some(key=>state.context[key]!==context[key])||!state.source?.metadata||!Array.isArray(state.source.rubric?.criteria))throw Error('채점 초안의 평가·배포·학생 응답을 확인할 수 없습니다. 입력과 원래 점수 승인은 유지됩니다.');return state;}
                function controls(){draftButton.disabled=saveNext.disabled=!workflow||draftBusy||confirmBusy||String(workflow.source.metadata.attempt)!==String(detail.attempt);confirmControl.disabled=draftBusy||confirmBusy||!!pendingDraft;}
                function applyDraft(draft){workflow.source.rubric.criteria.forEach((criterion,index)=>{const item=draft.items[criterion.id]||{},level=criterion.levels?.find(level=>level.id===item.level);scores[index]?.set(item.ungraded?null:criterion.rule==='fixed'?(level?.score??null):(typeof item.score==='number'?item.score:null),item.evidence||'');});dirty=false;draftStatus.textContent='학생별 서버 초안을 복원했습니다. 점수 승인·문서 승인·공개는 그대로입니다.';}
                async function readDraft(){
                    const state=checkedWorkflow(await api(workflowPath));if(!form.isConnected||selected!==s.studentId||generation!==ticket)return;
                    workflow=state;controls();const draft=state.gradeDraft;if(!draft)return;
                    const same=draft.basis?.sourceRevision===state.source.sourceRevision&&draft.basis?.rubricRevision===state.source.rubricRevision&&String(state.source.metadata.attempt)===String(detail.attempt);
                    if(same&&!dirty)applyDraft(draft);else{
                        restore.hidden=false;restore.onclick=()=>{const body=group('ojei-stack',el('p','','제출·루브릭 판 또는 현재 입력과 다른 보관 초안입니다. 자동으로 덮지 않았습니다.'));
                            for(const criterion of state.source.rubric.criteria){const item=draft.items[criterion.id]||{},level=criterion.levels?.find(level=>level.id===item.level);body.append(el('p','',criterion.title+' · '+(item.ungraded?'미채점':level?.score??item.score??'미채점')+' · '+(item.evidence||'근거 없음')));}
                            openDialog('보관 초안 확인',body,[button('닫기',closeDialog,'primary')]);};
                        draftStatus.textContent='다른 판의 초안 또는 편집 중인 입력이 있어 자동 복원하지 않았습니다. 보관 초안을 확인하고 현재 기준으로 채점하세요.';
                    }
                }
                async function saveDraft(){
                    if(!workflow||String(workflow.source.metadata.attempt)!==String(detail.attempt))throw Error('현재 회차의 초안 연결을 확인하세요.');
                    if(draftBusy)throw Error('초안을 저장하는 중입니다.');
                    if(!pendingDraft)pendingDraft={action:'grade.save',context:workflow.context,expectedRevision:workflow.revision,sourceRevision:workflow.source.sourceRevision,rubricRevision:workflow.source.rubricRevision,commandId:'essay-draft-'+Date.now()+'-'+Math.random().toString(36).slice(2),payload:{mode:'teacher',items:items()}};
                    draftBusy=true;controls();try{const sent=pendingDraft;const saved=checkedWorkflow(await api(workflowPath,{command:sent}));pendingDraft=null;
                        if(generation!==ticket||selected!==s.studentId||!form.isConnected)throw Error('이전 학생의 저장 응답입니다. 현재 입력은 바꾸지 않았습니다.');
                        workflow=saved;if(JSON.stringify(items())===JSON.stringify(sent.payload.items))dirty=false;draftStatus.textContent='교사 초안을 저장했습니다. 공식 점수·문서 승인·학생 공개는 실행하지 않았습니다.';}
                    catch(err){if(err.http>=400&&err.http<500)pendingDraft=null;throw err;}finally{draftBusy=false;controls();}
                }
                activeDraftSave=saveDraft;
                async function confirmScore() {
                    const items=scores.map(s=>s.get()),missing=scores.find((s,i)=>items[i].score===null);
                    if(missing){say(missing.label+' 항목의 점수를 고르세요.',true);return;}
                    if(pendingDraft||draftBusy){say('이전 초안 저장 결과를 먼저 확인하세요.',true);return;}
                    if(confirmBusy)return;
                    confirmBusy=true;
                    const locked=[...form.querySelectorAll('button,input,textarea,select')].map(control=>({control,disabled:control.disabled}));
                    for(const {control} of locked)control.disabled=true;
                    controls();
                    try {
                        await api(endpoint('grades'),{target:actualTarget,student:s.studentId,items,approveFeedback:false});
                        if(generation!==ticket||selected!==s.studentId||!form.isConnected)return;
                        dirty=false;say(s.name+' 점수를 승인해 비공개로 저장했습니다. 문서 승인과 학생 공개는 별도입니다.');
                        await loadProgress();renderList();loadDetail();
                    } catch(err){if(generation===ticket&&form.isConnected)say(err.message,true);}
                    finally{confirmBusy=false;for(const {control,disabled} of locked)if(control.isConnected)control.disabled=disabled;controls();}
                }
                const state = detail.publishedAt ? (s.release === 'stale' ? '공개 후 수정됨 · 다시 공개해야 학생에게 보입니다.' : '학생에게 공개됨 · ' + stamp(detail.publishedAt))
                    : detail.teacherGrade ? (detail.teacherGrade.complete === false ? '교사 부분채점 · 총점 미완성 · 비공개' : '점수 승인 · 비공개') : detail.grade?.items?.some(i => i.holdForReview) ? '공개 보류 · 점수를 확인하고 승인한 뒤 공개하세요.'
                    : detail.grade ? 'AI 채점 · 아직 승인하지 않았습니다.' : 'AI 채점 결과가 없습니다. 직접 채점하세요.';
                const prev = button('이전 학생', () => move(-1)), nextStudent = button('다음 학생', () => move(1));
                prev.disabled = !neighbour(-1); nextStudent.disabled = !neighbour(1);
                side.replaceChildren(group('ojei-score', el('h4', '', '점수'), el('span', 'ojei-meta', state)), form,
                    draftStatus,footer(draftButton,saveNext,confirmControl,restore),
                    group('ojei-actions', prev, nextStudent));
                controls();readDraft().catch(err=>{draftStatus.textContent=err.message+' 입력은 현재 화면에 보존됩니다.';controls();});
            }
            function retakeDialog(s) {
                const closes = dateInput(null);
                const error = el('p', 'ojei-meta ojei-error');
                openDialog(s.name + ' · 재응시 허용', group('ojei-stack', el('p', '', '새 회차를 엽니다. 지금 회차의 기록과 점수는 그대로 남고, 새 회차를 마치면 그 결과로 채점합니다.'),
                    field('새 회차 마감 (비우면 없음)', closes), error), [button('취소', closeDialog), button('재응시 열기', async () => {
                    try { await api(endpoint('retake'), {student: s.studentId, closesAt: isoValue(closes.value)}); closeDialog(); say(s.name + '에게 재응시를 열었습니다.'); await loadProgress(); renderList(); loadDetail(); }
                    catch (err) { error.textContent = err.message; }
                }, 'primary')]);
            }
            say('채점할 학생을 불러오는 중입니다.');
            loadProgress().then(() => {
                if (generation !== ticket) return;
                say('');
                if (!selected) selected = progress.students.filter(tests.review).sort((a, b) => order(a) - order(b))[0]?.studentId || null;
                renderList(); loadDetail();
            }).catch(err => say(err.message, true));
        }
        function downloadDialog() {
            const confirmed = check('교사 확정 점수만', false);
            const target = el('select');
            target.add(new Option('전체 대상', '0'));
            for (const t of current.targets) target.add(new Option(t.label, String(t.id)));
            if(targetFocus)target.value=String(targetFocus);
            const error = el('p', 'ojei-meta ojei-error');
            openDialog('점수 다운로드', group('ojei-stack', el('p', 'ojei-meta', 'CSV(UTF-8)로 받습니다. 학생 답변은 넣지 않으며, 다운로드해도 점수를 저장하거나 공개하지 않습니다.'),
                field('대상', target), confirmed.label, error), [button('취소', closeDialog), button('받기', async () => {
                try {
                    const file = await api(endpoint('scores'), undefined, {confirmed: confirmed.box.checked ? '1' : '0', target: target.value});
                    const link = el('a'); link.href = URL.createObjectURL(new Blob([file.content], {type: 'text/csv;charset=utf-8'}));
                    link.download = file.filename; document.body.append(link); link.click(); link.remove();
                    setTimeout(() => URL.revokeObjectURL(link.href), 1000); closeDialog();
                } catch (err) { error.textContent = err.message; }
            }, 'primary')]);
        }

        // ---------------- 7. Report (D-017) ----------------
        // Per student: 피드백 (four fields + criterion wording) and 특기사항 are saved and approved apart from each other
        // and from the score. 결과 공개 shares the score and, as chosen in the dialog, feedback and 특기사항.
        function stepReport(generation) {
            const filters = deploymentFilter(generation);
            if (!filters) return;
            if (step === 'release') { step = 'report'; setUrl(); }
            let selected = gradingFocus||selectedStudent||null;
            gradingFocus = null;
            let detailRequest = 0;
            let reportSwitchBusy=false,reportWriteBusy=0,synchronizingDocuments=false,committedStudent=0,reportSyncFailed=false;
            reportCanLeave=()=>!reportSwitchBusy&&!reportWriteBusy&&!reportSyncFailed;
            const picked = new Set();
            const search = el('input'); search.type = 'search'; search.placeholder = '학생 이름 검색'; search.setAttribute('aria-label', search.placeholder);
            search.addEventListener('input', () => renderList());
            filters.bar.append(search, filters.refresh);
            const list = group('ojei-grade-list ojei-report-list');
            const side = group('ojei-report-detail');
            const meta = el('p', 'ojei-meta');
            const feedbackBulk = button('피드백 일괄 승인', event => bulkFeedback(event.currentTarget));
            const noteBulk = button('특기사항 일괄 승인', event => bulkNotes(event.currentTarget));
            const publish = button('결과 일괄 공개', () => publishDialog(), 'primary');
            const includeStudentWork = check('학생 작성 내용 포함', false);
            includeStudentWork.box.dataset.includeStudentWork = '';
            const print = button('학생별 보고서 출력', event => printSheets([...picked], event.currentTarget, includeStudentWork.box.checked));
            const teacherReport = button('배포 보고서', () => go('teacherReport'));
            teacherReport.title = '그룹 단위 교사용 보고서(활동 결과와 근거, 관찰한 점, 다음 수업에서 보완할 점)';
            const {bar, count} = bulkBar(feedbackBulk, noteBulk, publish, print, includeStudentWork.label, teacherReport);
            const documents=el('section','ojei-common-documents');documents.setAttribute('aria-label','피드백·특기사항·보고서');
            const native=el('details','ojei-legacy-reports');native.dataset.legacyReport='';native.append(el('summary','','기존 보고서·특기사항 도구'));
            native.append(group('ojei-section-head',group('ojei-section-title',el('h3','','보고서'),meta),bar),group('ojei-report-layout',list,side));panel.append(documents,native);
            const documentsReady=window.OJEssayDocuments?window.OJEssayDocuments.mount(documents,{api,assignment:current.id,target:targetFocus,student:selectedStudent,
                workbenchUrl:pageUrl(current.id,'report'),canChangeStudent:()=>synchronizingDocuments||(!dirty&&!reportSwitchBusy&&!reportWriteBusy),
                onStudentChange:id=>{if(!synchronizingDocuments)loadDetail(id);}}):Promise.resolve();
            if(!window.OJEssayDocuments)documents.append(el('p','ojei-error','공통 문서 자산 연결을 확인하세요.'));

            const live = () => generation === ticket;
            const notePath = id => endpoint('targets/' + targetForStudent(id) + '/notes/' + id);
            function scope() { return progress.students.filter(s => !targetFocus || s.targetId === targetFocus); }
            function publishLabel(s) {
                if (s.release === 'stale' || (s.release === 'published' && s.note?.republish)) return ['공개 후 수정', 'warning'];
                return s.release === 'published' ? ['공개', 'success'] : ['미공개', ''];
            }
            function badges(s) {
                const note = s.note || {state: 'none'};
                const [published, tone] = publishLabel(s);
                return group('ojei-report-badges',
                    badge(s.scoreApproved ? '점수 승인' : '점수 미승인', s.scoreApproved ? 'success' : ''),
                    badge('피드백 ' + FEEDBACK_STATE[s.feedbackState || 'none'], s.feedbackState === 'approved' ? 'success' : ''),
                    badge('특기사항 ' + NOTE_STATE[note.state], note.state === 'approved' ? 'success' : note.state === 'stale' ? 'warning' : ''),
                    badge(published, tone));
            }
            function visibleRows() {
                const term = search.value.trim();
                return scope().filter(s => !term || s.name.includes(term)).sort((a, b) => a.name.localeCompare(b.name, 'ko'));
            }
            function renderList() {
                const rows = visibleRows(), all = scope();
                meta.textContent = (filters.target?.label || '') + ' · 전체 ' + all.length + '명 · 점수 승인 ' + all.filter(s => s.scoreApproved).length
                    + '명 · 공개 ' + all.filter(s => s.release === 'published').length + '명';
                list.replaceChildren(el('p', 'ojei-meta', rows.length + '명 표시 · 체크한 학생 ' + picked.size + '명'));
                if (!rows.length) list.append(group('ojei-empty', el('p', '', '해당하는 학생이 없습니다.')));
                for (const s of rows) {
                    const c = el('input'); c.type = 'checkbox'; c.checked = picked.has(s.studentId);
                    c.setAttribute('aria-label', s.name + ' 선택');
                    c.addEventListener('change', () => { if (c.checked) picked.add(s.studentId); else picked.delete(s.studentId); renderList(); });
                    const open = button('', async () => {
                        if (s.studentId === selected || !(await leaveOk())) return;
                        await loadDetail(s.studentId);
                    });
                    open.className = 'ojei-grade-pick';
                    if (s.studentId === selected) open.setAttribute('aria-current', 'true');
                    open.append(el('strong', '', s.name), badges(s));
                    list.append(group('ojei-grade-row', c, open));
                }
                count.textContent = '선택 ' + picked.size + '명 / 전체 ' + all.length + '명';
            }
            function bulkRows(test) {
                const rows = scope();
                return picked.size ? rows.filter(s => picked.has(s.studentId)) : rows.filter(test);
            }
            const pickedLine = () => picked.size ? '체크한 학생만 처리합니다.' : '체크한 학생이 없어 처리할 수 있는 전체 학생을 처리합니다.';
            async function afterBulk(title, results) {
                picked.clear();
                await loadProgress();
                if (!live()) return;
                renderList(); if (selected) loadDetail();
                bulkReport(title, results, new Map(progress.students.map(s => [s.studentId, s.name])));
            }
            async function bulkFeedback(control) {
                const title = '피드백 일괄 승인';
                const {targets, skipText} = partition(bulkRows(s => s.scoreApproved && !s.feedbackApproved),
                    s => !s.scoreApproved ? '점수 미승인' : s.feedbackApproved ? '이미 피드백 승인됨' : s.feedbackState === 'none' ? '피드백 없음' : '');
                if (!targets.length) { say(title + ' 대상이 없습니다. ' + skipText, true); return; }
                const lines = ['대상 ' + targets.length + '명, ' + skipText + '.',
                    '저장된 피드백·잘한 점·다음에 해볼 것·종합 의견을 승인합니다. 점수와 특기사항은 바뀌지 않으며, 이미 공개한 학생은 다시 공개해야 보입니다.', pickedLine()];
                if (!(await bulkAsk(title + '을 할까요?', lines, title)) || !live()) return;
                control.disabled = true;
                try { await afterBulk(title, await runBulk('feedback-approval', targets.map(s => s.studentId))); }
                catch (err) { say(err.message, true); }
                finally { control.disabled = false; }
            }
            async function bulkNotes(control) {
                const title = '특기사항 일괄 승인';
                const {targets, skipText} = partition(bulkRows(s => (s.note?.revision || 0) > 0), s => s.note?.skip ?? '특기사항 없음');
                if (!targets.length) { say(title + ' 대상이 없습니다. ' + skipText, true); return; }
                const lines = ['대상 ' + targets.length + '명, ' + skipText + '.',
                    '교사가 저장한 특기사항 초안만 승인합니다. 점수·피드백 승인과 결과 공개는 바뀌지 않으며, 결과 공개에서 "특기사항도 공개"를 골라야 학생에게 보입니다.', pickedLine()];
                if (!(await bulkAsk(title + '을 할까요?', lines, title)) || !live()) return;
                control.disabled = true;
                try {
                    const results = [];
                    const groups = new Map();
                    for (const student of targets) {
                        const target=targetForStudent(student.studentId);
                        if (!groups.has(target)) groups.set(target,[]);
                        groups.get(target).push(student);
                    }
                    for (const [target, students] of groups) {
                        for (let i = 0; i < students.length; i += BULK_SIZE) {
                            const data = await api(endpoint('targets/' + target + '/notes/approve'), {students: students.slice(i, i + BULK_SIZE)
                                .map(s => ({student: s.studentId, revision: s.note.revision, key: s.note.key}))});
                            if (Array.isArray(data.results)) results.push(...data.results);
                        }
                    }
                    await afterBulk(title, results);
                } catch (err) { say(err.message, true); }
                finally { control.disabled = false; }
            }
            // 결과 공개 confirmation: target count and skipped reasons follow the chosen options.
            function publishDialog(only) {
                const rows = only ? [only] : bulkRows(s => s.scoreApproved);
                const scoreScope = el('select'); scoreScope.add(new Option('총점 + 기준별 점수', 'items')); scoreScope.add(new Option('총점만', 'total'));
                const feedback = check('피드백 공개 (피드백 승인된 학생만)', true);
                const notes = check('특기사항도 공개 (특기사항 승인된 학생만)', false);
                notes.box.dataset.ojeiPublishNotes = '';
                const summary = el('p', ''), detailLine = el('p', 'ojei-meta');
                summary.setAttribute('aria-live', 'polite');
                const confirm = button('결과 공개', null, 'primary');
                function reasonOf(s) {
                    if (!s.scoreApproved) return '점수 미승인';
                    if (s.release !== 'published') return '';
                    const note = s.note || {};
                    const notesChange = notes.box.checked ? note.state === 'approved' && (!note.published || note.republish) : note.published;
                    return notesChange ? '' : '이미 공개됨';
                }
                function plan() {
                    const result = partition(rows, reasonOf);
                    const withFeedback = feedback.box.checked ? result.targets.filter(s => s.feedbackApproved).length : 0;
                    const withNotes = notes.box.checked ? result.targets.filter(s => s.note?.state === 'approved').length : 0;
                    summary.textContent = '대상 ' + result.targets.length + '명, ' + result.skipText + '.';
                    detailLine.textContent = '피드백 포함 ' + withFeedback + '명 · 특기사항 포함 ' + withNotes + '명. 승인되지 않은 피드백·특기사항은 공개하지 않습니다.';
                    confirm.disabled = !result.targets.length;
                    return result;
                }
                for (const box of [feedback.box, notes.box]) box.addEventListener('change', plan);
                plan();
                confirm.addEventListener('click', async () => {
                    const {targets} = plan();
                    if (!targets.length) return;
                    const options = {scores: scoreScope.value, feedback: feedback.box.checked, notes: notes.box.checked};
                    confirm.disabled = true;
                    closeDialog();
                    publish.disabled = true;
                    try { await afterBulk(only ? only.name + ' 결과 공개' : '결과 일괄 공개', await runBulk('publish', targets.map(s => s.studentId), {options})); }
                    catch (err) { say(err.message, true); }
                    finally { publish.disabled = false; }
                });
                openDialog(only ? only.name + ' · 결과 공개' : '결과 일괄 공개', group('ojei-stack', summary, field('점수 공개 범위', scoreScope), feedback.label, notes.label, detailLine,
                    el('p', 'ojei-meta', only ? '이 학생만 공개합니다. 공개한 뒤 고친 내용은 다시 공개해야 학생에게 보입니다.'
                        : pickedLine() + ' 공개한 뒤 고친 내용은 다시 공개해야 학생에게 보입니다.')), [button('취소', closeDialog), confirm]);
            }
            async function loadDetail(wanted=selected) {
                if(reportSwitchBusy)return;
                const request = ++detailRequest, student = wanted;
                if (!student) { side.replaceChildren(group('ojei-empty', el('p', '', '왼쪽에서 학생을 고르세요.'))); return; }
                const previous=committedStudent||documents.workflowController?.getState().context.student||selected;
                const locked=[...side.querySelectorAll('button,input,textarea,select')].map(control=>({control,disabled:control.disabled}));
                for(const {control} of locked)control.disabled=true;
                reportSwitchBusy=true;side.setAttribute('aria-busy','true');
                say('선택한 학생의 보고서를 연결하는 중입니다.');
                if(!side.childElementCount)side.append(el('p','ojei-meta','불러오는 중입니다.'));
                try {
                    const [data, note] = await Promise.all([api(endpoint('monitor'), undefined, {student,rosterScope:'current',...(targetFocus?{target:targetFocus}:{})}),
                        api(notePath(student)).catch(err => ({error: err.message}))]);
                    if (!live() || request !== detailRequest) return;
                    const next=scopedProgress(data),s=next.students.find(row=>row.studentId===student);
                    if(!s||data.detail?.studentId!==student||data.detail.targetId!==s.targetId||data.detail.attempt!==s.attempt)throw Error('학생과 응시 원문 범위가 일치하지 않아 전환하지 않았습니다.');
                    await documentsReady;
                    if(!live()||request!==detailRequest)return;
                    const controller=documents.workflowController;
                    if(!controller)throw Error('평가 문서를 먼저 다시 연결해 주세요. 학생을 바꾸지 않았습니다.');
                    if(controller.getState().context.student!==student){
                        synchronizingDocuments=true;
                        try{const changed=await controller.selectStudent(student);if(changed===false||controller.getState().context.student!==student)throw Error('더 최근 학생 전환이 있어 이 응답을 적용하지 않았습니다.');}finally{synchronizingDocuments=false;}
                    }
                    if(!live()||request!==detailRequest)return;
                    progress=next;selected=committedStudent=selectedStudent=student;dirty=false;setUrl();renderList();renderDetail(data.detail,s,note);say('');
                } catch (err) {
                    if(live()&&request===detailRequest){
                        const controller=documents.workflowController;
                        if(controller&&previous>0&&controller.getState().context.student!==previous){
                            synchronizingDocuments=true;
                            try{const restored=await controller.selectStudent(previous);if(restored===false||controller.getState().context.student!==previous)throw Error('이전 학생 연결을 확인하지 못했습니다.');}catch(restoreError){
                                reportSyncFailed=true;side.inert=true;controller.destroy();documents.workflowController=null;
                                documents.replaceChildren(el('p','ojei-error','학생 문서 연결을 복원하지 못해 쓰기를 중지했습니다.'),button('보고서 다시 연결',async()=>{
                                    if(dirty&&!(await ask('보고서를 다시 연결할까요?','저장하지 않은 기존 입력을 버리고 현재 학생을 다시 읽습니다.','다시 연결')))return;
                                    dirty=false;show();
                                }));
                            }finally{synchronizingDocuments=false;}
                        }
                        if(previous>0){selected=selectedStudent=previous;setUrl();renderList();}
                        say(err.message+' 이전 학생과 입력을 유지했습니다.',true);
                    }
                } finally {
                    if(live()&&request===detailRequest){reportSwitchBusy=false;side.removeAttribute('aria-busy');if(!reportSyncFailed)for(const {control,disabled} of locked)if(control.isConnected)control.disabled=disabled;}
                }
            }
            async function refreshAfterSave() {
                dirty = false;
                await loadProgress();
                if (!live()) return;
                renderList(); loadDetail();
            }
            function feedbackSection(detail, s) {
                const section = el('section', 'ojei-card ojei-report-section');
                section.setAttribute('aria-labelledby', 'ojei-feedback-heading');
                const heading = el('h4', '', '피드백'); heading.id = 'ojei-feedback-heading';
                const state = s.feedbackState || 'none';
                section.append(group('ojei-card-head', heading, badge(FEEDBACK_STATE[state], state === 'approved' ? 'success' : '')),
                    el('p', 'ojei-meta', '학생이 읽는 글입니다. 학생에게 직접 말하듯 씁니다. 고치면 피드백 승인만 풀립니다.'));
                if (!detail.teacherGrade) {
                    section.append(el('p', 'ojei-meta', '평가 단계에서 점수를 먼저 승인하면 피드백을 저장·승인할 수 있습니다.'));
                    for (const [key, label] of FEEDBACK) if (detail.feedbackDraft?.[key]) section.append(group('', el('strong', '', label + ' (AI 초안)'), el('p', 'ojei-pre', detail.feedbackDraft[key])));
                    return section;
                }
                const draft = detail.feedbackDraft || {};
                const boxes = Object.fromEntries(FEEDBACK.map(([key]) => [key, area(draft[key] || '', key === 'overall' ? 3 : 2, 1000)]));
                const items = detail.teacherGrade.items || [];
                const criterion = items.map(item => Object.fromEntries(BOXES.map(([key]) => [key, area(item[key] || '', 2, 300)])));
                const more = el('details', 'ojei-review-details');
                more.append(el('summary', '', '기준별 피드백 (학생 결과의 기준 아래에 보임)'),
                    ...items.flatMap((item, index) => [el('strong', '', item.label), ...BOXES.map(([key, label]) => field(label, criterion[index][key]))]));
                const message = el('p', 'ojei-error'); message.setAttribute('role', 'alert');
                const read = () => ({summary: Object.fromEntries(FEEDBACK.map(([key]) => [key, boxes[key].value])),
                    criteria: criterion.map(texts => Object.fromEntries(BOXES.map(([key]) => [key, texts[key].value])))});
                const save = button('저장', () => run(false));
                const approve = button('피드백 승인', () => run(true), 'primary');
                approve.disabled = s.feedbackApproved;
                section.addEventListener('input', () => { dirty = true; approve.disabled = false; });
                async function run(approveIt) {
                    save.disabled = approve.disabled = true;
                    reportWriteBusy++;
                    try {
                        const result = await api(endpoint('feedback'), {target: targetForStudent(s.studentId), student: s.studentId, ...read(), approve: approveIt});
                        if (!live()) return;
                        say(s.name + (result.feedbackApproved ? ' 피드백을 승인했습니다.' : ' 피드백을 저장했습니다. 승인 전입니다.')
                            + (s.release !== 'none' && s.release !== 'saved' ? ' 이미 공개한 결과는 다시 공개해야 학생에게 보입니다.' : ''));
                        await refreshAfterSave();
                    } catch (err) { message.textContent = err.message; save.disabled = false; approve.disabled = false; }
                    finally{reportWriteBusy--;}
                }
                section.append(...FEEDBACK.map(([key, label]) => field(label, boxes[key])), more, message, group('ojei-actions', save, approve));
                return section;
            }
            function noteSection(state, s) {
                const section = el('section', 'ojei-card ojei-report-section');
                section.setAttribute('aria-labelledby', 'ojei-note-heading');
                const heading = el('h4', '', '특기사항'); heading.id = 'ojei-note-heading';
                if (state.error) { section.append(heading, el('p', 'ojei-error', state.error)); return section; }
                const noteState = s.note?.state || 'none';
                section.append(group('ojei-card-head', heading, badge(NOTE_STATE[noteState], noteState === 'approved' ? 'success' : noteState === 'stale' ? 'warning' : ''),
                    s.note?.published ? badge('공개에 포함됨') : null));
                const blocked = !state.eligible;
                if (blocked) section.append(el('p', 'ojei-meta', '지금은 쓸 수 없습니다 · ' + state.blocked + '. 특기사항은 배포가 마감되고 점수를 승인한 뒤 작성합니다.'));
                if (state.stale) section.append(el('p', 'ojei-meta', '근거(답변·확정 점수)가 바뀌었습니다. 현재 근거와 대조한 뒤 다시 저장·승인하세요.'));
                const memo = area(state.memo || '', 3, 4000);
                const text = area(state.text || (!state.revision && state.options?.onClose && state.options?.writeDraft ? state.draft : ''), 5, 20000);
                const counter = el('span', 'ojei-meta'); counter.setAttribute('aria-live', 'polite');
                const proof = el('details', 'ojei-review-details');
                const proofBody = group('ojei-stack');
                for (const p of state.proof || []) proofBody.append(el('strong', '', p.number + '번 학생 답변'), el('p', 'ojei-pre', p.text));
                for (const item of state.marks || []) proofBody.append(el('p', 'ojei-pre', '교사 확정 · ' + item.label + ' ' + item.score + '/' + item.max + '점' + (item.reason ? '\n판단 근거: ' + item.reason : '')));
                proof.append(el('summary', '', '학생 답변과 확정 평가'), proofBody);
                const guide = el('details', 'ojei-review-details ojei-note-guide');
                const guideList = el('ul');
                for (const line of NOTE_GUIDE) guideList.append(el('li', '', line));
                guide.append(el('summary', '', '특기사항 작성 방법'), guideList);
                const message = el('p', 'ojei-error'); message.setAttribute('role', 'alert');
                memo.disabled = text.disabled = blocked;
                const fill = button('근거로 문장 채우기', async () => {
                    if (text.value && !(await ask('특기사항 문장을 바꿀까요?', '현재 입력 대신 확인한 근거로 채웁니다.', '채우기'))) return;
                    text.value = state.draft; dirty = true; update();
                });
                const save = button('저장', () => run('save'));
                const approve = button('특기사항 승인', () => run('approve'), 'primary');
                const include = button(state.included ? '배포 보고서 포함 해제' : '배포 보고서에 포함', () => run(state.included ? 'exclude' : 'include'));
                function update() {
                    const length = Array.from(text.value).length;
                    counter.textContent = length + ' / ' + NOTE_MAX + '자' + (length > NOTE_MAX ? ' · 500자 안으로 줄여 주세요' : '');
                    counter.classList.toggle('ojei-error', length > NOTE_MAX);
                    const edited = text.value !== (state.text || '') || memo.value !== (state.memo || '');
                    save.disabled = blocked || length > NOTE_MAX || (!edited && !state.stale && !!state.revision);
                    approve.disabled = edited || blocked || !state.revision || state.stale || state.approved || !text.value.trim() || length > NOTE_MAX;
                    include.disabled = edited || !state.approved;
                    fill.disabled = blocked;
                }
                async function run(action) {
                    for (const control of [save, approve, include, fill]) control.disabled = true;
                    reportWriteBusy++;
                    try {
                        await api(notePath(s.studentId), {action, revision: state.revision, key: state.key, ...(action === 'save' ? {text: text.value, memo: memo.value} : {})});
                        if (!live()) return;
                        say(s.name + ({save: ' 특기사항을 저장했습니다. 승인 전입니다.', approve: ' 특기사항을 승인했습니다. 결과 공개에서 "특기사항도 공개"를 골라야 학생에게 보입니다.',
                            include: ' 특기사항을 배포 보고서에 포함했습니다.', exclude: ' 특기사항을 배포 보고서에서 뺐습니다.'})[action]);
                        await refreshAfterSave();
                    } catch (err) { message.textContent = err.message; update(); }
                    finally{reportWriteBusy--;}
                }
                for (const control of [text, memo]) control.addEventListener('input', () => { dirty = true; update(); });
                update();
                section.append(proof, field('교사 관찰·평가 근거', memo, '수업에서 직접 관찰·평가한 내용을 적습니다. 근거가 바뀌면 다시 확인합니다.'),
                    field('특기사항', text), counter, guide, message, group('ojei-actions', fill, save, approve, include));
                return section;
            }
            function renderDetail(detail, s, note) {
                const total = s.teacherTotal ?? s.aiTotal;
                const [published, tone] = publishLabel(s);
                const single = button('결과 공개', () => publishDialog(s));
                single.disabled = !s.scoreApproved;
                if (!s.scoreApproved) single.title = '점수를 승인한 학생만 공개할 수 있습니다.';
                const rows = visibleRows(), index = rows.findIndex(r => r.studentId === s.studentId);
                const moveBy = async delta => {
                    const next = rows[index + delta];
                    if (!next || !(await leaveOk())) return;
                    await loadDetail(next.studentId);
                };
                const prev = button('이전 학생', () => moveBy(-1)), nextStudent = button('다음 학생', () => moveBy(1));
                prev.disabled = index <= 0; nextStudent.disabled = index < 0 || index >= rows.length - 1;
                side.replaceChildren(
                    group('ojei-toolbar', group('ojei-row-title', el('h3', '', s.name), badge(s.scoreApproved ? '점수 승인' : '점수 미승인', s.scoreApproved ? 'success' : ''), badge(published, tone)),
                        el('strong', '', total !== null && total !== undefined ? total + ' / ' + s.max + '점' + (s.scoreApproved ? '' : ' (AI 제안)') : '채점 전')),
                    feedbackSection(detail, s), noteSection(note, s),
                    group('ojei-actions ojei-step-foot', prev, nextStudent, single));
            }
            say('보고서를 불러오는 중입니다.');
            loadProgress().then(() => {
                if (!live()) return;
                say('');
                const rows = visibleRows();
                if (!rows.some(r => r.studentId === selected)) selected = (rows.find(r => r.scoreApproved) || rows[0])?.studentId || null;
                renderList(); loadDetail();
            }).catch(err => say(err.message, true));
        }

        window.addEventListener('beforeunload', event => { if (dirty || hasPendingWork()) { event.preventDefault(); event.returnValue = ''; } });
        if (canonicalError) {
            begin('평가 주소 확인');say(canonicalError,true);panel.append(button('평가 목록',()=>location.assign(pageUrl())));
        } else if (startId > 0) openAssessment(startId, params.get('step') || ''); else showList();
    }

    window.OJEssayTeacher = mountTeacher;
})();
