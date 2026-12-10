(() => {
    'use strict';

    const statusNames = {
        assigned: '시작 전', active: '답변 중', processing: 'AI 처리 중',
        pending: 'AI 응답 대기', graded: '응시 완료',
    };
    const eventNames = {
        hidden: '평가 탭 숨김', visible: '평가 탭 복귀', blur: '평가 창 이탈',
        focus: '평가 창 복귀', fullscreen_exit: '전체화면 해제', fullscreen_enter: '전체화면 진입', paste: '붙여넣기',
    };

    function el(tag, className, content) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (['input','select','textarea'].includes(tag)) node.classList.add({input:'ojp-input',select:'ojp-select',textarea:'ojp-textarea'}[tag]);
        if (content !== undefined) node.textContent = content;
        return node;
    }
    function group(className, ...children) {
        const node = el('div', className);
        node.append(...children);
        return node;
    }
    function button(caption, click, primary = false) {
        const node = el('button', primary ? 'ojp-button ojp-button--primary' : 'ojp-button', caption);
        node.type = 'button';
        node.addEventListener('click', click);
        return node;
    }
    function field(caption, control) {
        const label = el('label', 'ojei-field');
        label.append(el('span', '', caption), control);
        return label;
    }
    function stamp(value) {
        const date = new Date(value);
        return isNaN(date.getTime()) ? '' : date.toLocaleString('ko-KR', {
            month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit',
        });
    }
    function getStored(key, fallback) {
        try { return JSON.parse(sessionStorage.getItem(key)) ?? fallback; } catch { return fallback; }
    }
    function store(key, value) {
        try {
            if (value === null) sessionStorage.removeItem(key);
            else sessionStorage.setItem(key, JSON.stringify(value));
        } catch { /* The current page still retains its draft and event queue. */ }
    }
    function statusLabel(status) { return statusNames[status] || '상태 확인 중'; }
    function readingText(value) {
        const text = String(value ?? '');
        const body = group('ojei-reading-text');
        const sentences = typeof Intl !== 'undefined' && typeof Intl.Segmenter === 'function'
            ? Array.from(new Intl.Segmenter('ko', {granularity:'sentence'}).segment(text), item => item.segment) : [text];
        for (const sentence of sentences) body.append(el('p', '', sentence));
        return body;
    }

    function questionText(value) {
        const text = String(value ?? '');
        const markers = Array.from(text.matchAll(/[①-⑳]/gu));
        if (!markers.length) return el('p', 'ojei-bubble-text', text);
        const body = group('ojei-bubble-text ojei-numbered-question');
        if (markers[0].index > 0) body.append(el('span', 'ojei-question-scenario', text.slice(0, markers[0].index)));
        markers.forEach((marker, index) => {
            body.append(el('span', 'ojei-question-point', text.slice(marker.index, markers[index + 1]?.index ?? text.length)));
        });
        return body;
    }
    function questionCount(record, turn = 0) {
        return record.mode === 'socratic' ? (turn ? '질문 ' + turn : '소크라테스 문답 · 질문 수 상한 없음')
            : turn ? '질문 ' + turn + ' / ' + record.limit : '최대 ' + record.limit + '문항';
    }
    function topicStatus(pacing) {
        if (pacing?.kind !== 'topic_time' || pacing.version !== 1 || !['topic','review','untimed'].includes(pacing.phase)
            || !Number.isSafeInteger(pacing.criterionIndex) || pacing.criterionIndex < 1
            || typeof pacing.criterionLabel !== 'string' || !pacing.criterionLabel.trim()) return '';
        return (pacing.phase === 'review' ? '마지막 재확인 · ' : '현재 주제 · ') + pacing.criterionLabel;
    }

    function mount(root) {
        const cfg = root.dataset.config ? JSON.parse(root.dataset.config) : window.ojEssayInterview;
        if (!cfg || !cfg.api) return;
        if (cfg.teacher && typeof window.OJEssayTeacher === 'function') {
            window.OJEssayTeacher(root, cfg);
            return;
        }
        root.classList.add('ojei-learner');
        const base = new URL(cfg.api, location.href);
        const storageKey = 'oj-essay:' + base.href + ':' + cfg.userId + ':';
        let page = '';
        let ticket = 0;
        let timer;
        let deadlineTimer;
        let deadlineLocal = null;
        let finalAnswerLocal = null;
        let closingForDeadline = false;
        let showingDeadline = false;
        let showingGrace = false;
        const clock = el('span', 'ojei-clock');
        clock.setAttribute('role', 'timer');
        clock.setAttribute('aria-live', 'off');
        let assignment;
        let session;
        let tracking = false;
        let participationCollector = null, participationCollectorId = '';
        function managedParticipation() { return session?.participation?.configured === true || session?.participation?.managed === true; }
        function participationPolicy() { return session?.participation?.participation?.policy || session?.participation?.policy || null; }
        function needsFullscreen() {
            if (managedParticipation()) return !['expired','released','ended'].includes(session?.participation?.participation?.status) && participationPolicy()?.fullscreen === 'required';
            return !windowedTest;
        }
        function syncParticipation() {
            const value = session?.participation?.participation;
            const id = tracking && value?.status === 'active' && ['active','pending','processing'].includes(session.status) ? value.id : '';
            if (id === participationCollectorId) return;
            participationCollector?.destroy(); participationCollector = null; participationCollectorId = '';
            if (id && window.OJP?.participation?.collect) {
                participationCollector = window.OJP.participation.collect({participation:value}); participationCollectorId = id;
            }
        }
        let windowedTest = false;
        let requestBusy = false;
        let answerDraft = '';
        let draftTurn = 0;
        let helpDraft = '';
        let helpRetry = null;
        let writingHelp = false;
        let helpBusy = false;
        let pendingAnswer = null;
        let recovery = null;
        let continuationCount = 0;
        // Each continuation does real AI work on the server (a bounded ~15 s slice), so it is sent right away.
        const CONTINUATION_LIMIT = 10, CONTINUATION_DELAY = 400;
        function continuing() { return session?.status === 'pending' && session.aiProgress?.state === 'queued' && continuationCount < CONTINUATION_LIMIT; }
        function awaitingAi() { return requestBusy || session?.status === 'processing' || continuing(); }
        let stopPending = null;
        let chat = null;
        let locked = false;
        let lastHidden = document.hidden;
        let lastBlur = false;
        let seenFullscreen = false;
        let fullscreenEntrySerial = 0;
        let draining = false;
        let retryTimer;
        let presenceTimer;
        let presenceKey = '';
        let presenceRequest = null;
        let presenceRefresh = false;
        // Each event has its own key so a second exam tab cannot overwrite an offline queue.
        // Only event metadata is retained here. Answer drafts stay in this tab's session storage.
        const eventPrefix = storageKey + 'event:';
        const events = [];
        try {
            for (let i = 0; i < localStorage.length; i++) {
                const key = localStorage.key(i);
                if (!key?.startsWith(eventPrefix)) continue;
                try {
                    const entry = JSON.parse(localStorage.getItem(key));
                    if (entry && key === eventPrefix + entry.eventId && Object.hasOwn(eventNames, entry.event)) events.push(entry);
                } catch { /* Ignore an unreadable record. */ }
            }
            events.sort((a,b) => Date.parse(a.occurredAt) - Date.parse(b.occurredAt));
        } catch { /* Private browsing can disable persistent storage. */ }
        const title = el('h1', 'ojei-title');
        const returns = group('ojei-actions ojei-student-return');
        const actions = group('ojei-actions');
        const notice = el('p', 'ojei-notice');
        notice.setAttribute('role', 'status');
        const noticeActions = group('ojei-actions ojei-notice-actions');
        noticeActions.hidden = true;
        const panel = el('section', 'ojei-content ojp-workspace__main');
        const bar = el('header','ojp-workspace__header ojei-header ojei-workbar');
        bar.append(group('ojp-workspace__identity ojei-workbar-identity',title),actions);
        const wrap = group('ojei-wrap', returns, bar, notice, noticeActions, panel);
        root.replaceChildren(wrap);

        function say(text, problem = false) {
            noticeActions.replaceChildren(); noticeActions.hidden = true;
            notice.textContent = text || '';
            notice.classList.toggle('ojei-problem', problem);
        }
        function showAccessError(error, retry) {
            say(error.message, true);
            const action = error.action;
            if (action && typeof action.label === 'string' && typeof action.href === 'string') {
                try {
                    const url = new URL(action.href, location.href);
                    if (url.origin === location.origin && !url.username && !url.password && /\/(user-settings|login)$/.test(url.pathname)) {
                        const link = el('a', 'ojp-button ojp-button--primary', action.label);
                        link.href = url.href; link.dataset.ojeiAccountAction = '';
                        noticeActions.append(link);
                    }
                } catch { /* Invalid navigation data cannot create an account action. */ }
            }
            if (retry) noticeActions.append(button('다시 불러오기', retry));
            noticeActions.hidden = !noticeActions.children.length;
        }
        function enter(name, caption) {
            stopPresence();
            page = name;
            ticket++;
            recovery = null; pendingAnswer = null; continuationCount = 0;
            chat = null; root.classList.remove('ojei-chat-live', 'ojei-windowed-test');
            clearTimeout(timer);
            clearTimeout(deadlineTimer);
            deadlineLocal = null; finalAnswerLocal = null; closingForDeadline = false; showingDeadline = false; showingGrace = false;
            actions.replaceChildren();
            returns.replaceChildren();
            panel.replaceChildren();
            panel.dataset.ojeiView=name;
            say('');
            title.textContent = caption;
            return ticket;
        }
        async function api(path, body, query = {}, keepalive = false, signal) {
            const url = new URL(base);
            if (url.searchParams.has('rest_route')) {
                url.searchParams.set('rest_route', url.searchParams.get('rest_route').replace(/\/?$/, '/') + path);
            } else {
                url.pathname = url.pathname.replace(/\/?$/, '/') + path;
            }
            for (const [key, value] of Object.entries(query)) url.searchParams.set(key, value);
            const options = {method: body === undefined ? 'GET' : 'POST', credentials: 'same-origin',
                cache: 'no-store', headers: {'X-WP-Nonce': cfg.nonce}, keepalive};
            const controller = new AbortController();
            const aborted = () => controller.abort();
            if (signal?.aborted) controller.abort(); else signal?.addEventListener('abort', aborted, {once:true});
            const timeout = setTimeout(() => controller.abort(), 45000);
            options.signal = controller.signal;
            if (cfg.participationAvailable) {
                options.headers['X-OJP-Fullscreen-Supported'] = String(typeof (root.requestFullscreen || root.webkitRequestFullscreen) === 'function');
                options.headers['X-OJP-Fullscreen-Ready'] = String(full());
            }
            if (body !== undefined) {
                options.headers['Content-Type'] = 'application/json';
                options.body = JSON.stringify(body);
            }
            let response, data;
            try { response = await fetch(url, options); data = await response.json().catch(() => null); }
            catch (error) { if (controller.signal.aborted) throw new Error('서버 응답을 확인하지 못했습니다. 저장 상태를 다시 확인해 주세요.'); throw error; }
            finally { clearTimeout(timeout); signal?.removeEventListener('abort', aborted); }
            if (!response.ok || data === null) {
                const error = new Error(data?.message || '서버에 연결할 수 없습니다. 잠시 후 다시 시도하세요.');
                error.http = response.status;error.status=response.status;
                if (typeof data?.code === 'string') error.code = data.code;
                if (data?.data?.action && typeof data.data.action === 'object') error.action = data.data.action;
                throw error;
            }
            return data;
        }
        function endpoint(name) { return 'assignments/' + assignment.id + '/' + name; }
        function listUrl(id = 0) {
            const url = new URL(location.href);
            if (id > 0) url.searchParams.set('assignment_id', id); else url.searchParams.delete('assignment_id');
            return url;
        }
        function listBack() {
            // Preserve the list URL and modified-click behavior in an independent return row.
            const link = el('a', 'ojp-button');
            const arrow = el('span', '', '←'); arrow.setAttribute('aria-hidden', 'true');
            link.append(arrow, ' 평가 목록'); link.href = listUrl().href;
            link.addEventListener('click', event => {
                if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                event.preventDefault();
                if (new URL(location.href).searchParams.has('assignment_id')) history.replaceState(history.state, '', listUrl());
                loadList();
            });
            returns.replaceChildren(link);
        }
        // D-015 S1: shared learner task card. State decides the tab (할 일 · 제출함 · 결과); the data is unchanged.
        function taskState(item) {
            if (item.status === 'graded' && item.publicationStatus === 'unavailable') return ['submitted', '결과 확인 지연', 'warning', '열기'];
            if (item.status === 'graded' && item.published) return ['result', '결과 공개', 'success', '내 결과 보기'];
            if (item.status === 'graded') return ['submitted', '채점 확인 중', 'info', '열기'];
            if (item.window === 'closed') return ['submitted', '마감', 'danger', '열기'];
            if (item.status === 'assigned') return ['todo', '시작 전', 'info', '시작하기'];
            return ['todo', '진행 중', 'warning', '이어서 하기'];
        }
        function taskFilter(bar, list, empty) {
            // The platform script only wires lists present at page load, so this list (built later) wires itself the same way.
            const cards = [...list.children];
            const count = key => cards.filter(card => key === 'all' || card.dataset.ojpTaskState === key).length;
            const chips = [...bar.querySelectorAll('[data-ojp-task-filter]')];
            function select(key) {
                let shown = 0;
                for (const card of cards) { card.hidden = key !== 'all' && card.dataset.ojpTaskState !== key; if (!card.hidden) shown++; }
                for (const chip of chips) chip.setAttribute('aria-pressed', String(chip.dataset.ojpTaskFilter === key));
                empty.hidden = shown > 0;
            }
            for (const chip of chips) {
                chip.querySelector('[data-ojp-task-count]').textContent = String(count(chip.dataset.ojpTaskFilter));
                chip.addEventListener('click', () => select(chip.dataset.ojpTaskFilter));
            }
            bar.hidden = false;
            select(['todo', 'submitted', 'result'].find(key => count(key) > 0) || 'all');
        }
        let linkedAssignment = Number(new URL(location.href).searchParams.get('assignment_id'));
        async function loadList() {
            tracking = false;
            const generation = enter('list', '나의 논술 평가');
            say('평가 목록을 불러오는 중입니다.');
            try {
                const list = await api('assignments', undefined, {view: 'student'});
                if (ticket !== generation) return;
                say('');
                if (linkedAssignment > 0) {
                    const linked = list.find(item => Number(item.id) === linkedAssignment);
                    linkedAssignment = 0;
                    if (linked) { assignment = linked; return studentHome(); }
                }
                if (!list.length) { panel.append(el('p', 'ojei-empty', '현재 배포된 평가가 없습니다.')); return; }
                if (list.some(item => item.publicationStatus === 'unavailable')) panel.append(publicationWarning(loadList));
                const bar = group('ojp-task-filter');
                bar.setAttribute('role', 'group'); bar.setAttribute('aria-label', '활동 구분'); bar.hidden = true;
                bar.dataset.ojpTaskFilters = '';
                for (const [key, label] of [['todo', '할 일'], ['submitted', '제출함'], ['result', '결과'], ['all', '전체']]) {
                    const chip = el('button', 'ojp-task-filter__chip', label + ' ');
                    chip.type = 'button'; chip.dataset.ojpTaskFilter = key; chip.setAttribute('aria-pressed', 'false');
                    const n = el('span'); n.dataset.ojpTaskCount = ''; chip.append(n); bar.append(chip);
                }
                const cards = el('ul', 'ojei-task-list');
                cards.setAttribute('aria-label', '나의 논술 평가'); cards.dataset.ojpTaskList = '';
                for (const item of list) {
                    const [state, label, tone, action] = taskState(item);
                    const card = el('li', 'ojp-task-card ojei-task'); card.dataset.ojpTaskState = state;
                    const due = item.closesAt ? stamp(item.closesAt) + ' 마감' : '마감 없음';
                    const time = item.durationMinutes ? '응시 ' + item.durationMinutes + '분' : '시간 제한 없음';
                    const open = el('a', 'ojp-button ojp-button--plain', action+' →');
                    open.href = listUrl(item.id).href;
                    open.setAttribute('aria-label', (item.title || item.topic) + ' · ' + action);
                    open.addEventListener('click', event => {
                        if (event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
                        event.preventDefault(); assignment = item; studentHome();
                    });
                    card.append(group('ojei-task-identity',el('span', 'ojp-badge ojp-badge--' + tone, label), el('h3', '', item.title || item.topic),
                        el('p','ojei-meta',questionCount(item) + ' · ' + time + ' · ' + due)), group('ojp-task-card__foot', open));
                    cards.append(card);
                }
                const empty = el('p', 'ojp-task-empty', '이 구분에 해당하는 활동이 없습니다.');
                empty.hidden = true; empty.dataset.ojpTaskEmpty = '';
                panel.append(bar, cards, empty);
                taskFilter(bar, cards, empty);
            } catch (err) {
                if (ticket === generation) {
                    showAccessError(err, loadList);
                }
            }
        }

        function publicationWarning(retry) {
            const action = button('다시 확인', retry);
            action.dataset.ojeiPublicationRetry = '';
            const warning = group('ojei-publication-warning', el('p', '', '일부 결과를 확인하지 못했습니다. 평가 참여와 제출 기록 확인은 계속할 수 있습니다.'), action);
            warning.dataset.ojeiPublicationWarning = '';
            warning.setAttribute('role', 'status');
            return warning;
        }
        async function retryPublication(event) {
            const generation = ticket, action = event.currentTarget;
            action.disabled = true;
            try {
                const data = await api(endpoint('session'));
                if (ticket !== generation) return;
                setSession(data); say(''); renderStudent();
                if (session.completion?.state === 'submitted') scheduleRefresh();
            } catch (err) { if (ticket === generation) say(err.message, true); }
            finally { action.disabled = false; }
        }

        function gradePanel(grade, teacherRubric) {
            const node = group('ojei-stack', group('ojei-score',
                el('h3', '', '내 결과'), grade.total === null ? el('strong', '', '총점 미완성 · 추가 확인 필요') : Number.isFinite(grade.total) && Number.isFinite(grade.max) ? el('strong', '', grade.total + ' / ' + grade.max + '점') : null));
            for (const item of grade.items) {
                const boxes = [['strength', '잘 설명한 점'], ['rethink', '다시 생각해 볼 점'], ['next', '다음에 해 볼 것']]
                    .filter(([key]) => item[key]).map(([key, label]) => group('ojei-feedback-box', el('strong', '', label), el('p', 'ojei-pre', item[key])));
                // D-017: when only the total was published, criteria carry no score.
                const scored = item.score !== undefined && item.score !== null;
                const deferred = item.score === null && ['unobserved','insufficient'].includes(item.assessmentState);
                if (!scored && !deferred && !boxes.length) continue;
                const result = group('ojei-grade-item', group('ojei-msg-head',
                    el('strong', '', item.label), scored ? el('strong', '', item.score + ' / ' + item.max + '점') : deferred ? el('strong', '', '판정 유보 · 추가 확인 필요') : null),
                    ...(boxes.length ? boxes : [el('p', 'ojei-pre', item.reason || '')]));
                if (item.baseScoreApplied) result.append(el('p', 'ojei-notice', '시간 내 확인 부족 · 기본점수 ' + item.score + '점 (성취 확인 점수가 아닙니다)'));
                if (teacherRubric && grade.rubricVersion === 2) {
                    const criterion = teacherRubric.find(row => row.label === item.label);
                    const level = criterion?.levels?.find(row => row.score === item.score);
                    if (level) result.append(el('p', 'ojei-meta', '적용한 판정 기준 · ' + level.description));
                }
                if (item.evidence) result.append(el('blockquote', 'ojei-pre', item.evidence));
                node.append(result);
            }
            // D-016: the approved feedback set. Unapproved feedback is never sent; the result then shows the score only.
            if (grade.summary) {
                const set = group('ojei-stack ojei-feedback-set');
                for (const [key, label] of [['feedback', '피드백'], ['strengths', '잘한 점'], ['nextSteps', '다음에 해볼 것'], ['overall', '종합 의견']]) {
                    const text = String(grade.summary[key] || '').trim();
                    set.append(group('ojei-feedback-box', el('strong', '', label), text ? el('p', 'ojei-pre', text) : el('p', 'ojei-meta', '작성하지 않음')));
                }
                node.append(set);
            } else if (grade.feedbackApproved === false && grade.feedbackShared !== false) {
                node.append(el('p', 'ojei-meta', '선생님이 피드백을 확인하고 있어요. 지금은 점수만 볼 수 있어요.'));
            }
            // D-017: 특기사항 appears only when the teacher approved it and included it in this publication.
            if (grade.note) {
                node.append(group('ojei-feedback-box ojei-note-result', el('strong', '', '특기사항'), el('p', 'ojei-pre', grade.note)));
            }
            if (grade.report) node.append(group('ojei-feedback-box', el('strong', '', '승인된 보고서'), el('p', 'ojei-pre', grade.report)));
            return node;
        }
        function draftKey() { return storageKey + assignment.id + ':draft'; }
        function stoppedDraftKey() { return storageKey + assignment.id + ':stopped-draft:' + session.attempt; }
        function setSession(value) {
            if (stopPending && (stopPending.assignment !== assignment.id || stopPending.payload.attempt !== value.attempt || stopPending.payload.turn !== value.turn)) stopPending = null;
            if (session && session.attempt !== value.attempt) {
                answerDraft = ''; helpDraft = ''; helpRetry = null; writingHelp = false;
                recovery = null; pendingAnswer = null; continuationCount = 0;
            }
            if (session && session.turn !== value.turn) { helpDraft = ''; helpRetry = null; writingHelp = false; continuationCount = 0; }
            session = value;
            syncParticipation();
            const serverNow = Date.parse(value.serverNow);
            const localTime = iso => Number.isFinite(Date.parse(iso)) && Number.isFinite(serverNow) ? performance.now() + Date.parse(iso) - serverNow : null;
            deadlineLocal = localTime(value.deadlineAt);
            finalAnswerLocal = localTime(value.finalAnswerUntil);
            if (!pastDeadline()) closingForDeadline = false;
            clearTimeout(deadlineTimer);
            if (session.status !== 'graded' && (deadlineLocal !== null || session.window === 'closed')) {
                deadlineTimer = setTimeout(tickDeadline, 0);
            }
            if (session.canTestWindowed !== true) windowedTest = false;
            if (!answerDraft || session.turn !== draftTurn || session.status !== 'active') {
                const saved = getStored(draftKey(), {});
                draftTurn = session.turn;
                answerDraft = session.status === 'active' && saved.turn === draftTurn && (saved.attempt ?? 1) === (session.attempt ?? 1) ? saved.text || '' : '';
                if (!answerDraft) store(draftKey(), null);
            }
            syncPresence();
        }
        function full() { return (document.fullscreenElement || document.webkitFullscreenElement) === root; }
        function regularTimeOver() { return ['closed', 'grace'].includes(session?.window) || (deadlineLocal !== null && performance.now() >= deadlineLocal); }
        function inGrace() {
            return regularTimeOver() && session.window !== 'closed' && session.status === 'active' && session.turn === session.finalAnswerTurn
                && finalAnswerLocal !== null && performance.now() < finalAnswerLocal;
        }
        function pastDeadline() { return regularTimeOver() && !inGrace(); }
        function mayAnswer() { return tracking && !pastDeadline() && (!needsFullscreen() || full()) && (managedParticipation() || (!document.hidden && !lastBlur)); }
        function tickDeadline() {
            clearTimeout(deadlineTimer);
            if (page !== 'student' || !session || session.status === 'graded') return;
            if (pastDeadline()) {
                if (!showingDeadline) renderStudent();
                if (session.status !== 'assigned' && !closingForDeadline) {
                    if (requestBusy || helpBusy) deadlineTimer = setTimeout(tickDeadline, 500);
                    else if (session.status === 'processing') { closingForDeadline = true; scheduleRefresh(); }
                    else if (!recovery && !['recoverable','error'].includes(session.aiProgress?.state)) advance(null, true, true);
                    else { closingForDeadline = true; renderStudent(); }
                }
                return;
            }
            const grace = inGrace();
            if (showingGrace !== grace) renderStudent();
            const end = grace ? finalAnswerLocal : deadlineLocal;
            if (end === null) return;
            const seconds = Math.max(0, Math.ceil((end - performance.now()) / 1000));
            clock.textContent = (grace ? '마지막 답변 ' : '남은 시간 ') + Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
            clock.title = (grace ? '마지막 답변 제출 마감 ' : '문답 마감 ') + stamp(grace ? session.finalAnswerUntil : session.deadlineAt);
            deadlineTimer = setTimeout(tickDeadline, Math.max(1, end - performance.now() - (seconds - 1) * 1000));
        }
        function details(label, contents) {
            const node = el('details');
            node.append(el('summary', '', label), contents);
            return node;
        }
        function criteriaList() {
            const list = el('ul', 'ojei-criteria');
            for (const item of assignment.rubric) list.append(el('li', '', item.label + ' · ' + item.max + '점'));
            return list;
        }
        async function studentHome() {
            const generation = enter('student', assignment.title || assignment.topic || '논술 문답 평가');
            if (stopPending && stopPending.assignment !== assignment.id) stopPending = null;
            tracking = false; windowedTest = false; session = null; requestBusy = false; answerDraft = ''; draftTurn = 0;
            helpDraft = ''; helpRetry = null; helpBusy = false; writingHelp = false; pendingAnswer = null;
            listBack(); say('평가를 불러오는 중입니다.');
            try {
                const data = await api(endpoint('session'));
                if (ticket !== generation) return;
                setSession(data); say(''); renderStudent();
            } catch (err) {
                if (ticket === generation) showAccessError(err, studentHome);
            }
        }
        function requestStop() {
            if (assignment.mode !== 'socratic' || requestBusy || helpBusy || recovery) return;
            if (stopPending) { sendStop(); return; }
            if (session.canStop !== true || session.status !== 'active' || !mayAnswer() || inGrace() || pastDeadline()) return;
            const generation = ticket, attempt = session.attempt, turn = session.turn;
            const saved = {answer:answerDraft, help:helpDraft};
            const sheet = el('dialog', 'ojei-dialog'); sheet.dataset.socraticStop = '';
            const heading = el('h2', '', '평가를 마칠까요?'); heading.id = 'ojei-stop-title'; sheet.setAttribute('aria-labelledby', heading.id);
            const cancel = button('계속 작성', () => sheet.close());
            const select = includeAnswer => {
                if (ticket !== generation || session.attempt !== attempt || session.turn !== turn || requestBusy || helpBusy) { sheet.close(); return; }
                stopPending = {assignment:assignment.id,path:endpoint('stop'),payload:{attempt,turn,...(includeAnswer ? {answer:saved.answer} : {})}};
                store(stoppedDraftKey(), {answer:includeAnswer ? '' : saved.answer,help:saved.help,attempt,turn});
                sheet.close(); sendStop();
            };
            const controls = group('ojei-dialog-foot', cancel, button('받은 답변만으로 마치기', () => select(false)));
            if (saved.answer.trim()) controls.append(button('현재 답변을 보내고 마치기', () => select(true), true));
            const explanation = group('ojei-dialog-body', el('p', '', '마치면 새 질문을 받지 않고 지금까지 서버가 받은 대화로 판정합니다. 확인하지 못한 항목은 추가 확인이 필요한 상태로 남을 수 있어요.'));
            if (saved.answer.trim() || saved.help.trim()) explanation.append(el('p', '', '아직 보내지 않은 작성 내용이 있어요. 답변을 함께 보내거나, 보내지 않고 이 탭에 보관할 수 있어요. 도움 질문 초안은 평가 답변으로 보내지 않습니다.'));
            sheet.append(group('ojei-dialog-head', heading), explanation, controls);
            root.append(sheet); sheet.addEventListener('close', () => { sheet.remove(); if (ticket === generation) chat?.stopButton?.focus({preventScroll:true}); }, {once:true});
            sheet.showModal(); cancel.focus({preventScroll:true});
        }
        async function sendStop() {
            if (!stopPending || requestBusy || helpBusy) return;
            const generation = ticket, pending = stopPending;
            if (pending.assignment !== assignment.id || pending.path !== endpoint('stop') || pending.payload.attempt !== session.attempt || pending.payload.turn !== session.turn) {
                stopPending = null; say('종료 요청의 평가·회차가 현재 화면과 다릅니다. 현재 평가 상태를 다시 확인하세요.', true); renderStudent(); return;
            }
            requestBusy = true; renderStudent();
            try {
                const updated = await api(pending.path, pending.payload);
                if (ticket !== generation || stopPending !== pending) return;
                if (updated?.attempt !== pending.payload.attempt || updated?.turn !== pending.payload.turn || updated?.status !== 'graded') throw new Error('종료 응답의 회차와 문항을 확인할 수 없습니다.');
                setSession(updated); stopPending = null; finish();
            } catch (err) {
                if (ticket !== generation) return;
                try {
                    const updated = await api(endpoint('session'));
                    if (ticket !== generation) return;
                    setSession(updated);
                    if (session.status === 'graded') { stopPending = null; finish(); return; }
                    if (session.attempt !== pending.payload.attempt || session.turn !== pending.payload.turn) stopPending = null;
                } catch { /* Keep the exact stop request and local drafts for an explicit result check. */ }
                say(err.message + ' 작성 내용은 이 탭에 보관되어 있습니다. 종료 결과를 다시 확인하세요.', true);
            } finally {
                if (ticket === generation) { requestBusy = false; renderStudent(); }
            }
        }
        async function start(useWindow = false) {
            if (requestBusy || page !== 'student' || session?.status === 'graded' || pastDeadline()) return;
            if (useWindow && session.canTestWindowed !== true) return;
            const generation = ticket;
            let enteredFullscreen = null;
            const entrySerialBefore = fullscreenEntrySerial;
            requestBusy = true;
            try {
                if (needsFullscreen() && !useWindow && !full()) {
                    const request = root.requestFullscreen || root.webkitRequestFullscreen;
                    if (!request) throw new Error('이 브라우저에서는 평가 전체화면을 열 수 없습니다. 전체화면을 지원하는 브라우저에서 접속하세요.');
                    await request.call(root);
                    if (!full()) throw new Error('전체화면 권한을 허용한 후 다시 시작하세요.');
                    if (fullscreenEntrySerial === entrySerialBefore) enteredFullscreen = {occurredAt:new Date().toISOString(), turn:session.turn, attempt:session.attempt,
                        state:{...eventState(), fullscreenRequired:true}};
                }
                if (ticket !== generation) return;
                windowedTest = useWindow;
                tracking = true; lastHidden = document.hidden; lastBlur = !document.hasFocus(); seenFullscreen = full();
                syncParticipation();
                say(''); renderStudent();
                syncPresence(true);
            } catch (err) {
                if (ticket === generation) say(err.name === 'TypeError' || err.name === 'NotAllowedError'
                    ? '전체화면을 열 수 없습니다. 브라우저 권한을 확인하고 다시 시도하세요.' : err.message, true);
                return;
            } finally {
                if (ticket === generation) requestBusy = false;
            }
            if (session.status === 'assigned' || session.status === 'pending') {
                await advance(null);
            } else {
                renderStudent(); scheduleRefresh();
            }
            if (ticket === generation && enteredFullscreen && tracking && session.status !== 'assigned') recordEvent('fullscreen_enter', null, enteredFullscreen);
        }
        function renderStudent() {
            if (page !== 'student' || !session) return;
            const needsRubric = session.needsRubric ?? assignment.needsRubric;
            const needsCore = session.needsCoreQuestions ?? assignment.needsCoreQuestions;
            const submitted = session.completion?.state === 'submitted';
            const live = session.status !== 'graded' && !submitted && !needsRubric && !needsCore && mayAnswer();
            returns.replaceChildren();
            showingDeadline = false;
            showingGrace = inGrace();
            root.classList.toggle('ojei-chat-live', live);
            root.classList.toggle('ojei-windowed-test', live && windowedTest);
            if (live) {
                locked = false;
                renderChat();
                return;
            }
            chat = null;
            actions.replaceChildren(); panel.replaceChildren();
            if (session.publicationStatus === 'unavailable') panel.append(publicationWarning(retryPublication));
            if (submitted) {
                panel.append(completionPanel());
                const history = group('ojei-chat-history'); updateBubbles(history, conversationEntries());
                panel.append(details('저장된 전체 문답', history));
                if (assignment.topic) panel.append(details('평가 안내', readingText(assignment.topic)));
                return;
            }
            if (session.status === 'graded') {
                tracking = false; stopPresence(); clearTimeout(timer); listBack();
                panel.append(completionPanel());
                const history = group('ojei-chat-history');
                updateBubbles(history, conversationEntries());
                if (session.grade) panel.append(gradePanel(session.grade));
                if(window.OJEssayDocuments && session.publicationStatus !== 'unavailable'){const documents=el('section','ojei-public-documents');panel.append(documents);window.OJEssayDocuments.studentReport(documents,{api,assignment:assignment.id});}
                if (session.reveal?.length) {
                    const list = el('ul', 'ojei-criteria');
                    for (const unit of session.reveal) list.append(el('li', '', unit.title + ' · ' + unit.statement));
                    panel.append(group('ojei-stack', el('h3', '', '이번 평가의 핵심 학습 내용'), list));
                }
                if (session.reflectionEnabled && !session.reflection) panel.append(reflectionBox());
                else if (session.reflection) panel.append(group('ojei-intro', el('strong', '', '나의 성찰'), el('p', 'ojei-pre', session.reflection)));
                panel.append(details('전체 문답 기록', history));
                const unsent = getStored(stoppedDraftKey(), null);
                if (unsent?.answer || unsent?.help) {
                    const saved = group('ojei-stack', el('p', 'ojei-meta', '이 탭에만 보관한 내용입니다. 서버에 제출하거나 점수·보고서에 포함하지 않았습니다.'));
                    if (unsent.answer) saved.append(group('ojei-stack', el('strong', '', '전송하지 않은 답변'), el('p', 'ojei-pre', unsent.answer)));
                    if (unsent.help) saved.append(group('ojei-stack', el('strong', '', '전송하지 않은 도움 질문'), el('p', 'ojei-pre', unsent.help)));
                    panel.append(details('전송하지 않은 작성 내용', saved));
                }
                return;
            }
            if (assignment.topic) panel.append(group('ojei-student-guide', el('h2', '', '평가 안내'), readingText(assignment.topic)));
            if (session.window === 'upcoming' || pastDeadline()) {
                showingDeadline = pastDeadline();
                tracking = false; stopPresence(); clearTimeout(timer); listBack();
                if (session.window === 'upcoming') {
                    panel.append(el('p', 'ojei-intro', '아직 시작 전입니다.' + (session.opensAt ? ' ' + stamp(session.opensAt) + '부터 응시할 수 있어요.' : '')));
                } else {
                    panel.append(el('p', 'ojei-intro', '응시 시간이 끝났습니다. 제출 기한 안에 서버에 도착한 답변으로 채점합니다.'));
                    if (session.status !== 'assigned' && closingForDeadline && !requestBusy) {
                        panel.append(button('채점 상태 확인', () => recovery ? verifyRecovery() : advance(null, true)));
                    }
                }
                return;
            }
            if (needsRubric || needsCore) {
                listBack();
                const pending = needsCore ? (needsRubric ? '점수별 판정 기준과 공통 질문' : '공통 질문') : '점수별 판정 기준';
                panel.append(el('p', 'ojei-intro', '교사가 등록할 항목 · ' + pending + '. 등록이 끝나면 평가를 진행할 수 있습니다.'),
                    group('ojei-actions', button('등록 상태 확인', studentHome)));
                return;
            }
            if (!tracking) {
                listBack();
                const instructions = el('ul', 'ojei-start-instructions');
                instructions.append(el('li', '', '정답을 맞히는 시험이 아니라 생각을 설명하는 대화예요. 단어나 짧은 문장으로 시작해도 좋아요.'),
                    el('li', '', '모르면 모른다고 말해도 돼요. 도움 질문은 점수에 들어가지 않아요.'));
                const intro = group('ojei-intro ojei-start-guide', el('h2', '', '진행 방법'), instructions,
                    el('h3', '', '기록과 응시 시간'),
                    readingText(managedParticipation()
                        ? '학교가 설정한 AI가 답을 보고 다음 질문을 정합니다. ' + (participationPolicy()?.monitoring ? '화면 이탈과 복귀는 선생님께 기록됩니다. ' : '이 평가의 화면 이탈 검사는 사용하지 않습니다. ') + (needsFullscreen() ? '전체화면에서 진행하세요.' : '현재 창에서 응시할 수 있습니다.')
                        : '학교가 설정한 AI가 답을 보고 다음 질문을 정합니다. 전체화면에서 진행하며, 전체화면 해제·창 전환·붙여넣기 시각은 선생님께 기록돼요.'));
                const duration = session.durationMinutes ?? assignment.durationMinutes;
                if (duration) {
                    intro.append(readingText('문답 시간이 끝날 때 이미 받은 마지막 질문에는 최대 2분 동안 답할 수 있어요. 이 답을 보내거나 제출 기한이 지나면 서버가 받은 답변으로 채점합니다.'));
                } else if (session.closesAt) {
                    intro.append(el('p', '', '마감 전에 서버에 도착한 답변으로 채점합니다.'));
                }
                const startActions = group('ojei-actions', button(
                    session.status === 'assigned' ? (needsFullscreen() ? '전체화면으로 시작' : '평가 시작') : (needsFullscreen() ? '전체화면으로 이어하기' : '평가 이어하기'), () => start(), true));
                if (session.canTestWindowed === true) {
                    intro.append(el('p', '', '본인에게만 배정한 관리자의 테스트는 현재 창에서도 진행할 수 있습니다. 문답과 점수는 이 평가에 저장됩니다.'));
                    startActions.append(button('현재 창에서 교사 테스트', () => start(true)));
                }
                if (session.practice === true && session.status === 'assigned') { const practiceButton = button('연습 문답 해 보기', () => { practiceButton.remove(); practice(startActions); }); startActions.prepend(practiceButton); }
                panel.append(el('p', 'ojei-meta', statusLabel(session.status) + ' · ' + questionCount(assignment)
                    + ' · ' + (duration ? '응시 시작부터 ' + duration + '분' : '응시 시간 제한 없음')
                    + (session.closesAt ? ' · ' + stamp(session.closesAt) + ' 마감' : '')),
                    intro, details('채점 기준', criteriaList()), startActions);
                if (deadlineLocal !== null && session.status !== 'assigned') intro.prepend(clock);
                return;
            }
            locked = true;
            panel.append(el('p', 'ojei-intro', windowedTest ? '교사 테스트가 일시 중지되었습니다. 평가 창으로 돌아와 이어가세요.'
                : '현재 답변 입력이 일시 중지되었습니다. 평가 창으로 돌아와 전체화면에서 이어가세요.'),
                group('ojei-actions', button(windowedTest ? '교사 테스트 이어하기' : '전체화면으로 복귀', () => start(windowedTest), true)));
            if (deadlineLocal !== null) actions.append(clock);
        }

        function completionPanel() {
            const complete = session.status === 'graded';
            const reason = ({question_limit:'예정된 마지막 질문의 답변까지 서버에 저장했습니다.',time_limit:'응시 시간이 끝나 문답을 마쳤습니다.',
                deadline:'평가 마감 시각이 되어 문답을 마쳤습니다.',student_stop:'평가 마치기를 선택해 문답을 마쳤습니다.',teacher_stop:'선생님이 응시를 종료해 지금까지의 문답으로 채점했습니다.',
                evidence_sufficient:'필요한 문답을 확인해 응시를 마쳤습니다.',review_required:'확인한 문답을 바탕으로 응시를 마쳤습니다.'})[session.completion?.reason] || '응시를 마쳤습니다.';
            const failed = ['error','recoverable'].includes(session.aiProgress?.state);
            const card = group('ojei-card ojei-stack ojei-completion'); card.dataset.ojeiCompletion = complete ? 'completed' : 'submitted';
            card.setAttribute('role','status');
            card.append(el('h2','',complete ? '평가 응시 완료' : '답변 제출 완료'),el('p','',reason),
                el('p','',complete ? (session.grade ? '교사가 공개한 결과를 아래에서 확인하세요.' : session.publicationStatus === 'unavailable'
                    ? '제출은 끝났습니다. 공개 결과는 연결이 복구되면 다시 확인할 수 있습니다.' : '제출은 끝났습니다. 선생님이 점수와 피드백을 확인한 뒤 결과를 공개합니다.')
                    : failed ? '답변은 저장됐지만 AI 채점을 완료하지 못했습니다. 제출 실패와는 다릅니다. 같은 답변을 다시 보내지 말고 선생님께 알려 주세요.'
                        : '추가로 답할 질문은 없습니다. AI 채점 결과를 확인하고 있습니다. 선생님이 확인한 뒤 결과를 공개합니다.'));
            if (!complete) {
                const refresh = button('채점 상태 확인', async () => {
                    if (requestBusy) return;
                    const generation=ticket; refresh.disabled=true;
                    try { await refreshSession(generation); say(''); scheduleRefresh(); }
                    catch (error) { if(ticket===generation)showAccessError(error); }
                    finally { refresh.disabled=false; }
                });
                card.append(group('ojei-actions',refresh));
                if (session.aiProgress?.state === 'recoverable' || session.aiProgress?.state === 'queued') {
                    const resume = button('채점 처리 이어가기', () => advance(null));
                    resume.disabled = requestBusy || helpBusy || Boolean(recovery);
                    card.lastElementChild.append(resume);
                }
                if (failed) card.append(el('p','ojei-meta','저장된 문답은 아래에서 확인할 수 있습니다. 이 화면을 다시 열어도 같은 회차의 저장 상태를 확인합니다.'));
            }
            return card;
        }

        function practice(anchor) {
            const box = group('ojei-intro ojei-practice');
            const answer = el('textarea'); answer.rows = 2; answer.maxLength = 500;
            answer.setAttribute('aria-label', '연습 답변');
            const reply = el('p', 'ojei-meta'); reply.setAttribute('role', 'status');
            const send = button('보내기', () => {
                if (!answer.value.trim()) { reply.textContent = '한 단어라도 적어 보세요.'; return; }
                reply.textContent = '좋아요! 실제 평가에서도 이렇게 생각을 적어 보내면 돼요. 질문이 어려우면 ‘질문을 다시 말해 주세요’, 생각이 안 나면 ‘모르겠어요’를 눌러도 괜찮아요. 연습은 점수와 기록에 들어가지 않아요.';
                send.disabled = true;
            }, true);
            box.append(el('strong', '', '연습 질문 · 점수에 들어가지 않아요'), el('p', '', '좋아하는 계절은 언제인가요? 왜 그 계절이 좋은지 말해 볼래요?'),
                answer, group('ojei-actions', send), reply);
            anchor.before(box);
            answer.focus({preventScroll: true});
        }
        function reflectionBox() {
            const box = group('ojei-intro');
            const text = el('textarea'); text.rows = 3; text.maxLength = 1000;
            text.setAttribute('aria-label', '성찰');
            const send = button('남기기', async () => {
                if (!text.value.trim()) return;
                send.disabled = true;
                try { setSession(await api(endpoint('reflection'), {text: text.value.trim()})); renderStudent(); }
                catch (err) { say(err.message, true); send.disabled = false; }
            }, true);
            box.append(el('strong', '', '마지막으로 한 가지만'), el('p', '', '오늘 대화에서 처음 생각과 달라진 점이 있나요? (점수에 들어가지 않아요)'), text, group('ojei-actions', send));
            return box;
        }
        async function rephrase() {
            if (requestBusy || helpBusy || !mayAnswer() || session.status !== 'active' || inGrace()) return;
            const generation = ticket;
            requestBusy = true; renderStudent();
            try {
                const updated = await api(endpoint('rephrase'), {turn: session.turn});
                if (ticket === generation) setSession(updated);
            } catch (err) { if (ticket === generation) say(err.message, true); }
            finally { if (ticket === generation) { requestBusy = false; renderStudent(); } }
        }
        function conversationEntries(live = false) {
            const entries = [];
            const help = session.help || [];
            let turn = 0;
            for (const msg of session.messages) {
                if (msg.role === 'student') {
                    entries.push({kind:'answer', label:'나', text:msg.text, at:msg.at});
                    continue;
                }
                turn++;
                const readings = (session.readings?.turns?.[turn] || []).map(id => session.readings.materials[id]);
                entries.push({kind:'question', label:'AI 면담 교사 · 질문 ' + turn, text:msg.text, at:msg.at, readings,
                    instructions: turn === 1 ? session.readings?.instructions : ''});
                const again = session.rephrases?.[turn];
                if (again) entries.push({kind:'question', label:'AI 면담 교사 · 다시 말하기', text:again, at:msg.at});
                for (const item of help.filter(record => record.turn === turn)) {
                    const retry = live && !inGrace() && !helpBusy && !requestBusy && !item.reply && session.status === 'active' && turn === session.turn;
                    entries.push({kind:'help-question', label:'나 · 도움 질문', text:item.question, at:item.at,
                        retry:retry ? item.requestId : null});
                    if (item.reply) entries.push({kind:'help-reply', label:'AI 도움말', text:item.reply, at:item.answeredAt || item.at});
                }
            }
            // Resolve cross-tab replies by recorded time. The insertion order settles same-second ties.
            entries.sort((a, b) => Date.parse(a.at) - Date.parse(b.at));
            if (live && helpRetry && helpRetry.turn === session.turn && !help.some(item => item.requestId === helpRetry.requestId)) {
                entries.push({kind:'help-question', label:helpBusy ? '나 · 도움 질문 전송 중' : '나 · 전송 확인 필요',
                    text:helpRetry.question, at:helpRetry.at, retry:helpBusy || inGrace() ? null : helpRetry.requestId});
            }
            if (live && pendingAnswer && pendingAnswer.turn === session.turn && session.status === 'active' &&
                session.messages.at(-1)?.role === 'assistant') {
                entries.push({kind:'answer', label:'나 · 전송 중', text:pendingAnswer.text, at:pendingAnswer.at});
            }
            if (live && (helpBusy || awaitingAi())) {
                let text = 'AI가 답변을 살펴보고 있어요…';
                if (helpBusy) text = '도움 답변을 준비하고 있어요…';
                else if (!turn) text = 'AI가 첫 질문을 준비하고 있어요…';
                entries.push({kind:'thinking', label:helpBusy ? 'AI 도움말' : 'AI 면담 교사', text});
            }
            return entries;
        }

        function updateBubbles(log, entries) {
            // Keep unchanged nodes in the log so scrolling, selections and announcements survive a reply.
            entries.forEach((entry, index) => {
                const previous = log.children[index];
                const signature = JSON.stringify(entry);
                if (previous?.ojeiSignature === signature) return;
                const bubble = group('ojei-bubble');
                bubble.dataset.kind = entry.kind;
                bubble.ojeiSignature = signature;
                const head = group('ojei-bubble-head', el('strong', '', entry.label));
                if (entry.at) {
                    const date = new Date(entry.at);
                    if (!isNaN(date.getTime())) {
                        const time = el('time', '', date.toLocaleTimeString('ko-KR', {hour:'2-digit', minute:'2-digit'}));
                        time.dateTime = entry.at; time.title = stamp(entry.at); head.append(time);
                    }
                }
                bubble.append(head);
                if (entry.instructions) bubble.append(el('p', 'ojei-reading-text', entry.instructions));
                for (const reading of entry.readings || []) {
                    const details = el('details', 'ojei-reading');
                    details.open = true;
                    details.append(el('summary', '', reading.title), el('p', 'ojei-reading-text', reading.text));
                    bubble.append(details);
                }
                bubble.append(entry.kind === 'question' ? questionText(entry.text) : el('p', 'ojei-bubble-text', entry.text));
                if (entry.retry) bubble.append(button('도움 답변 다시 받기', () => askHelp(entry.text, entry.retry)));
                if (previous) previous.replaceWith(bubble); else log.append(bubble);
            });
            while (log.children.length > entries.length) log.lastElementChild.remove();
        }

        function makeChat() {
            actions.replaceChildren();
            const count = el('span', 'ojei-meta');
            const topic = group('ojei-chat-topic', el('h3', '', '평가 안내'), count);
            const pacingNote = el('p', 'ojei-meta'); pacingNote.dataset.studentTopic = ''; pacingNote.hidden = true; topic.append(pacingNote);
            if (assignment.topic) {
                const guide = el('details', 'ojei-chat-guide');
                guide.append(el('summary', '', '평가 안내 보기'), readingText(assignment.topic));
                topic.append(guide);
            }
            const deadlineNote = el('p', 'ojei-meta ojei-deadline-note');
            if (session.figures?.length) {
                const viewer = el('details', 'ojei-materials');
                const list = group('ojei-materials-view');
                viewer.append(el('summary', '', '자료 보기 (' + session.figures.length + ')'), list);
                let loaded = false;
                viewer.addEventListener('toggle', () => {
                    if (!viewer.open || loaded) return;
                    loaded = true;
                    for (const figure of session.figures) {
                        const img = el('img'); img.alt = figure.label + ' · ' + figure.title; img.loading = 'lazy';
                        const caption = el('figcaption', '', figure.label + ' · ' + figure.title);
                        const item = el('figure'); item.append(img, caption); list.append(item);
                        api(endpoint('figures/' + figure.id)).then(r => { img.src = r.dataUrl; }).catch(() => { caption.textContent += ' (불러오지 못했습니다)'; });
                    }
                });
                topic.append(viewer);
            }
            if (windowedTest) actions.append(el('span', 'ojei-meta', '교사 테스트 · 창 모드'));
            if (deadlineLocal !== null) actions.append(clock);
            const stopButton = assignment.mode === 'socratic' ? button('평가 마치기', requestStop) : null;
            if (stopButton) actions.append(stopButton);
            const log = group('ojei-chat-scroll');
            log.setAttribute('role', 'log'); log.setAttribute('aria-label', '평가 대화');
            log.setAttribute('aria-relevant', 'additions text'); log.tabIndex = 0;
            const form = el('form', 'ojei-composer');
            const input = el('textarea'); input.rows = 2; input.enterKeyHint = 'send';
            const send = el('button', 'ojp-button ojp-button--primary', '보내기'); send.type = 'submit';
            function modeButton(text, useHelp) {
                return button(text, () => {
                    writingHelp = useHelp; renderChat(); input.focus({preventScroll:true});
                });
            }
            const answerMode = modeButton('답변하기', false), helpMode = modeButton('도움 질문', true);
            const againButton = button('질문을 다시 말해 주세요', () => rephrase());
            const unsureButton = button('모르겠어요', () => { writingHelp = false; advance('모르겠어요.'); });
            const modes = group('ojei-chat-modes', answerMode, helpMode, againButton, unsureButton);
            modes.setAttribute('role', 'group'); modes.setAttribute('aria-label', '메시지 종류');
            const helpNote = el('p', 'ojei-meta');
            const hint = el('span', 'ojei-meta ojei-shortcut', 'Enter 전송 · Shift+Enter 줄바꿈');
            const retry = button('AI 응답 다시 요청', () => recovery ? verifyRecovery() : advance(null), true);
            const footer = group('ojei-chat-tools', hint, send);
            input.addEventListener('input', () => {
                if (writingHelp) helpDraft = input.value;
                else {
                    draftTurn = session.turn; answerDraft = input.value;
                    store(draftKey(), {turn:draftTurn, text:answerDraft, attempt:session.attempt});
                }
                send.disabled = input.readOnly || !input.value.trim();
            });
            input.addEventListener('paste', event => {
                if (writingHelp) return;
                const text = event.clipboardData?.getData('text') || '';
                if (text) recordEvent('paste', Math.min([...text].length, 100000));
            });
            let composing = false;
            input.addEventListener('compositionstart', () => { composing = true; });
            input.addEventListener('compositionend', () => { composing = false; });
            input.addEventListener('keydown', event => {
                if (event.key !== 'Enter' || event.shiftKey || event.ctrlKey || event.altKey || event.metaKey ||
                    event.isComposing || event.keyCode === 229 || composing) return;
                event.preventDefault();
                if (!event.repeat && !send.disabled) form.requestSubmit();
            });
            form.addEventListener('submit', event => {
                event.preventDefault();
                const message = input.value.trim();
                if (!message || input.readOnly || !mayAnswer() || requestBusy || helpBusy || session.status !== 'active') return;
                input.focus({preventScroll:true});
                if (writingHelp) {
                    const previous = (session.help || []).find(item => item.turn === session.turn && !item.reply && item.question === message);
                    const id = previous?.requestId || (helpRetry?.question === message ? helpRetry.requestId : null) || newRequestId();
                    askHelp(message, id);
                } else advance(input.value);
            });
            form.append(modes, helpNote, input, footer);
            const context=el('aside','ojei-chat-context');context.setAttribute('aria-label','현재 평가와 공개 자료');context.append(topic,deadlineNote);
            const conversation=el('section','ojei-chat-conversation');conversation.setAttribute('aria-label','문답과 답변 작성');conversation.append(log,form,retry);
            const frame = group('ojei-chat-frame', context, conversation);
            panel.replaceChildren(frame);
            return {count, pacingNote, deadlineNote, log, form, input, send, answerMode, helpMode, modes, helpNote, retry, againButton, unsureButton, stopButton};
        }

        function renderChat() {
            const first = !chat;
            if (first) chat = makeChat();
            if (deadlineLocal !== null && !clock.isConnected) actions.append(clock);
            const {count, deadlineNote, log, form, input, send, answerMode, helpMode, modes, helpNote, retry, againButton, unsureButton} = chat;
            const follow = first || log.scrollHeight - log.clientHeight - log.scrollTop < 40;
            const busy = requestBusy || helpBusy || Boolean(stopPending) || Boolean(recovery);
            const active = session.status === 'active';
            const used = (session.help || []).filter(item => item.turn === session.turn).length;
            const grace = inGrace();
            const helpAllowed = !grace && (session.helpEnabled ?? assignment.helpEnabled);
            if (chat.stopButton) { chat.stopButton.textContent = stopPending ? '종료 결과 다시 확인' : '평가 마치기'; chat.stopButton.hidden = !stopPending && session.canStop !== true; chat.stopButton.disabled = requestBusy || helpBusy || Boolean(recovery) || (!stopPending && (!active || grace || pastDeadline())); }
            deadlineNote.hidden = deadlineLocal === null;
            if (!deadlineNote.hidden) {
                deadlineNote.textContent = '문답 마감 ' + stamp(session.deadlineAt)
                    + (session.finalAnswerUntil ? ' · 마지막 질문 제출 마감 ' + stamp(session.finalAnswerUntil) : '');
            }
            if (!helpAllowed || (used >= 3 && !helpBusy)) writingHelp = false;
            count.textContent = questionCount(assignment, session.turn);
            chat.pacingNote.textContent = topicStatus(session.currentPacing); chat.pacingNote.hidden = !chat.pacingNote.textContent;
            // Keep the composer in place (locked) while the AI is still answering, so it does not vanish and return.
            form.hidden = !active && !(session.messages?.length && awaitingAi());
            answerMode.hidden = !helpAllowed; helpMode.hidden = !helpAllowed;
            againButton.disabled = busy || !active || grace || Boolean(session.rephrases?.[session.turn]);
            unsureButton.disabled = busy || !active || writingHelp;
            answerMode.disabled = busy;
            helpMode.disabled = busy || used >= 3;
            answerMode.setAttribute('aria-pressed', String(!writingHelp));
            helpMode.setAttribute('aria-pressed', String(writingHelp));
            helpNote.textContent = grace ? '문답 시간이 끝났어요. ' + stamp(session.finalAnswerUntil) + '까지 이 질문의 답을 보내세요. 보내면 응시가 끝납니다.'
                : writingHelp ? '채점에 포함되지 않는 도움 질문 · 이번 질문 ' + used + '/3회'
                : '이번 질문 ' + used + '/3회 · 도움 질문 한도에 도달했습니다.';
            helpNote.hidden = !grace && (!helpAllowed || (!writingHelp && used < 3));
            input.readOnly = busy || !active;
            input.maxLength = writingHelp ? 1000 : 6000;
            input.setAttribute('aria-label', writingHelp ? '나의 도움 질문' : '나의 답변');
            input.placeholder = writingHelp ? '어려운 표현이나 답변 방법을 물어보세요.' : '내 생각을 메시지로 보내세요.';
            const draft = writingHelp ? helpDraft : answerDraft;
            const value = busy ? '' : draft;
            if (input.value !== value) input.value = value;
            send.disabled = input.readOnly || !value.trim();
            retry.textContent = recovery ? '저장 상태 다시 확인' : 'AI 응답 다시 요청';
            retry.hidden = requestBusy || helpBusy || Boolean(stopPending) || (!recovery && (!['assigned','pending'].includes(session.status) || continuing()));
            updateBubbles(log, conversationEntries(true));
            if (follow) log.scrollTop = log.scrollHeight;
            if (active && !busy && (document.activeElement === document.body || document.activeElement === root)) {
                input.focus({preventScroll:true});
            }
        }
        async function askHelp(question, requestId) {
            if (requestBusy || helpBusy || !mayAnswer() || session.status !== 'active' || inGrace()) return;
            const generation = ticket;
            const turn = session.turn;
            helpRetry = {question, requestId, turn, at:new Date().toISOString(), reply:null};
            helpBusy = true; writingHelp = true;
            say(''); renderStudent();
            try {
                const updated = await api(endpoint('help'), {turn,question,requestId});
                if (ticket !== generation) return;
                setSession(updated);
                helpRetry = null; helpDraft = ''; say('');
            } catch (err) {
                if (ticket !== generation) return;
                try { await refreshSession(generation); } catch { /* Retain the question and key for an explicit retry. */ }
                if (ticket === generation) {
                    const saved = (session.help || []).find(item => item.requestId === requestId);
                    if (saved?.reply) { helpRetry = null; helpDraft = ''; say(''); }
                    else say(err.message, true);
                }
            } finally {
                if (ticket === generation) { helpBusy = false; renderStudent(); }
            }
        }
        async function refreshSession(generation) {
            const data = await api(endpoint('session'));
            if (ticket !== generation) return;
            setSession(data);
            if (session.status === 'graded') finish();
            else renderStudent();
        }
        function finish() {
            recovery = null; pendingAnswer = null; continuationCount = 0;
            clearTimeout(timer); clearTimeout(deadlineTimer); tracking = false; stopPresence(); store(draftKey(), null);
            if (full()) {
                const exit = document.exitFullscreen || document.webkitExitFullscreen;
                if (exit) Promise.resolve(exit.call(document)).catch(() => {});
            }
            say(session.closedReason === 'time_limit' ? '응시 시간이 끝났습니다.' : '응시를 마쳤습니다.'); renderStudent();
        }
        function scheduleRefresh(immediate = false) {
            clearTimeout(timer);
            if (page !== 'student' || !session || requestBusy || helpBusy || document.hidden || session.status === 'graded') return;
            const generation = ticket;
            if (recovery) {
                if (recovery.checks >= 5) return;
                timer = setTimeout(() => verifyRecovery(false), immediate ? 0 : Math.min(12000, 1500 * 2 ** recovery.checks));
                return;
            }
            if (!tracking && !closingForDeadline && session.completion?.state !== 'submitted') return;
            if (session.aiProgress?.state === 'queued' && (session.status === 'pending' || (closingForDeadline && pastDeadline()))) {
                if (continuationCount >= CONTINUATION_LIMIT) { say('답변은 저장되어 있습니다. AI 응답을 더 확인하려면 다시 요청하세요.'); renderStudent(); return; }
                timer = setTimeout(() => advance(null, pastDeadline(), true), CONTINUATION_DELAY);
                return;
            }
            if (session.status !== 'processing') return;
            timer = setTimeout(async () => {
                if (ticket !== generation || requestBusy || helpBusy || document.hidden) return;
                requestBusy = true;
                try { await refreshSession(generation); }
                catch (err) {
                    if (ticket === generation) {
                        recovery = recoveryRequest(null, err.message);
                        say('연결을 다시 확인하고 있어요. 작성 내용은 이 탭에 보관되어 있어요.');
                    }
                }
                if (ticket === generation) { requestBusy = false; renderStudent(); scheduleRefresh(); }
            }, immediate ? 0 : 3500);
        }
        function recoveryRequest(answer, message) {
            return {assignment:assignment.id, attempt:session.attempt, turn:session.turn, answer, message, checks:0};
        }
        async function readRecovery(generation) {
            const pending = recovery;
            if (!pending || pending.assignment !== assignment.id) return;
            pending.checks++;
            const data = await api('assignments/' + pending.assignment + '/session');
            if (ticket !== generation || recovery !== pending || pending.assignment !== assignment.id) return;
            setSession(data);
            if (session.attempt !== pending.attempt) {
                recovery = null; pendingAnswer = null; say('응시 회차가 변경되어 현재 서버 상태를 불러왔습니다.');
            } else {
                const received = pending.answer === null || session.messages?.[2 * pending.turn - 1]?.text === pending.answer;
                if (!received && ['pending','processing'].includes(session.status)) {
                    say('답변 저장 상태를 확인하고 있어요. 같은 답변을 다시 보내지 마세요.'); return;
                }
                recovery = null; pendingAnswer = null;
                if (!received) say('답변 저장이 확인되지 않았습니다. 이 탭에 보관한 작성 내용을 확인한 뒤 보내세요.', true);
                else if (['recoverable','error'].includes(session.aiProgress?.state)) say(pending.message, true);
                else say('');
            }
            if (session.status === 'graded') finish();
        }
        async function verifyRecovery(manual = true) {
            if (!recovery || requestBusy || helpBusy || page !== 'student' || (!manual && document.hidden)) return;
            const generation = ticket;
            if (manual) recovery.checks = 0;
            requestBusy = true; clearTimeout(timer); renderStudent();
            try { await readRecovery(generation); }
            catch {
                if (ticket === generation) say(recovery?.checks >= 5
                    ? '서버 저장 상태를 확인할 수 없습니다. 연결을 확인한 뒤 저장 상태를 다시 확인하세요.'
                    : '연결을 다시 확인하고 있어요. 작성 내용은 이 탭에 보관되어 있어요.', Boolean(recovery?.checks >= 5));
            } finally {
                if (ticket === generation) { requestBusy = false; renderStudent(); scheduleRefresh(); }
            }
        }
        async function advance(answer, finalizeDeadline = false, automatic = false) {
            if (requestBusy || helpBusy || recovery || session.status === 'graded') return;
            if (automatic && (document.hidden || ['recoverable','error'].includes(session.aiProgress?.state))) return;
            if (finalizeDeadline) {
                if (!pastDeadline() || answer !== null || session.status === 'assigned') return;
                closingForDeadline = true;
            } else if (!mayAnswer() && !(answer === null && session.completion?.state === 'submitted')) return;
            const generation = ticket;
            if (automatic) continuationCount++; else continuationCount = 0;
            const sent = recoveryRequest(answer, 'AI 응답을 확인하지 못했습니다. 다시 요청하기 전에 저장 상태를 확인하세요.');
            pendingAnswer = answer === null ? null : {turn:session.turn, text:answer, at:new Date().toISOString()};
            requestBusy = true; clearTimeout(timer);
            say('');
            renderStudent();
            try {
                const updated = await api(endpoint('advance'), {turn:answer === null ? 0 : session.turn, answer, attempt:session.attempt});
                if (ticket !== generation) return;
                setSession(updated);
                if (session.status === 'graded') finish();
                else say('');
            } catch (err) {
                if (ticket !== generation) return;
                recovery = {...sent, message:err.message};
                try { await readRecovery(generation); }
                catch { if (ticket === generation) say('연결을 다시 확인하고 있어요. 작성 내용은 이 탭에 보관되어 있어요.'); }
            } finally {
                if (ticket === generation) {
                    requestBusy = false; pendingAnswer = null; renderStudent(); scheduleRefresh();
                    if (finalizeDeadline && session.status === 'processing') {
                        deadlineTimer = setTimeout(() => { closingForDeadline = false; tickDeadline(); }, 4000);
                    } else if (!finalizeDeadline && pastDeadline()) tickDeadline();
                }
            }
        }
        function newRequestId(observedAt) {
            const id = typeof crypto.randomUUID === 'function' ? crypto.randomUUID() : Date.now().toString(36) + Math.random().toString(36).slice(2);
            return observedAt === undefined ? id : 'f2_' + Date.parse(observedAt) + '_' + id;
        }
        function eventState() {
            return {hidden:document.hidden, focused:document.hasFocus(), fullscreen:full(), fullscreenRequired:!windowedTest};
        }
        function activePresenceKey() {
            return !managedParticipation() && page === 'student' && tracking && assignment && Number.isSafeInteger(session?.attempt) && session.attempt > 0
                && ['active','pending','processing'].includes(session.status) ? assignment.id + ':' + session.attempt + ':' + ticket : '';
        }
        function stopPresence() {
            if (!tracking) syncParticipation();
            clearTimeout(presenceTimer); presenceTimer = null; presenceKey = ''; presenceRefresh = false;
            const previous = presenceRequest; presenceRequest = null;
            if (previous) { clearTimeout(previous.timeout); previous.controller.abort(); }
        }
        function syncPresence(immediate = false) {
            const key = activePresenceKey();
            if (!key || document.hidden || navigator.onLine === false) { stopPresence(); return; }
            if (key !== presenceKey) { stopPresence(); presenceKey = key; immediate = true; }
            if (immediate) {
                clearTimeout(presenceTimer); presenceTimer = null;
                if (presenceRequest) presenceRefresh = true;
                else sendPresence();
            } else if (!presenceTimer && !presenceRequest) presenceTimer = setTimeout(sendPresence, 15000);
        }
        async function sendPresence() {
            presenceTimer = null;
            const key = activePresenceKey();
            if (!key || key !== presenceKey || document.hidden || navigator.onLine === false || presenceRequest) return;
            const pending = {key, controller:new AbortController()}; presenceRequest = pending;
            pending.timeout = setTimeout(() => pending.controller.abort(), 8000);
            const path = 'assignments/' + assignment.id + '/events';
            const occurredAt = new Date().toISOString();
            const body = {event:'heartbeat', eventId:newRequestId(occurredAt), occurredAt, turn:session.turn,
                attempt:session.attempt, state:eventState()};
            try { await api(path, body, {}, true, pending.controller.signal); }
            catch { /* Presence is best effort. Never enqueue it or block durable screen events. */ }
            finally {
                clearTimeout(pending.timeout);
                if (presenceRequest === pending && presenceKey === key && activePresenceKey() === key) {
                    presenceRequest = null;
                    const refresh = presenceRefresh; presenceRefresh = false; syncPresence(refresh);
                }
            }
        }
        function recordEvent(event, detail = null, captured = null) {
            if (!tracking || !assignment || session.status === 'graded') return;
            if (managedParticipation()) return;
            if (event === 'fullscreen_enter') fullscreenEntrySerial++;
            const occurredAt = captured?.occurredAt || new Date().toISOString();
            const eventId = newRequestId(occurredAt);
            const entry = {assignmentId:assignment.id, event, eventId, occurredAt, turn:captured?.turn ?? session.turn,
                attempt:captured?.attempt ?? session.attempt, state:captured?.state || eventState()};
            if (detail !== null) entry.detail = detail;
            events.push(entry);
            try { localStorage.setItem(eventPrefix + eventId, JSON.stringify(entry)); } catch { /* Keep retrying in memory. */ }
            drain();
        }
        async function drain() {
            if (draining) return;
            draining = true; clearTimeout(retryTimer);
            try {
                while (events.length) {
                    const {assignmentId, event, eventId, occurredAt, turn, detail, attempt, state} = events[0];
                    try { await api('assignments/' + assignmentId + '/events', {event,eventId,occurredAt,turn,...(detail === undefined ? {} : {detail}),
                        ...(attempt === undefined ? {} : {attempt}), ...(state === undefined ? {} : {state})}, {}, true); }
                    catch (err) {
                        if (err.http !== 404 && err.http !== 400 && !(err.http === 409 && err.code === 'essay_event_attempt')) {
                            retryTimer = setTimeout(drain, 5000); break;
                        }
                    }
                    events.shift();
                    try { localStorage.removeItem(eventPrefix + eventId); } catch { /* The server deduplicates acknowledged events. */ }
                }
            } finally { draining = false; }
        }
        function updatePause() {
            if (tracking && locked === mayAnswer()) renderStudent();
        }
        function fullChange() {
            if (!tracking || seenFullscreen === full()) return;
            seenFullscreen = full(); recordEvent(full() ? 'fullscreen_enter' : 'fullscreen_exit'); updatePause();
        }
        document.addEventListener('fullscreenchange', fullChange);
        document.addEventListener('webkitfullscreenchange', fullChange);
        document.addEventListener('visibilitychange', () => {
            if (tracking && lastHidden !== document.hidden) {
                lastHidden = document.hidden; recordEvent(lastHidden ? 'hidden' : 'visible'); updatePause(); syncPresence(!lastHidden);
            }
            if (document.hidden) clearTimeout(timer); else scheduleRefresh(true);
        });
        window.addEventListener('blur', () => {
            if (!tracking || lastBlur) return; lastBlur = true; recordEvent('blur', null, {state:{...eventState(), focused:false}}); updatePause(); syncPresence(true);
        });
        window.addEventListener('focus', () => {
            if (tracking) {
                if (lastBlur) { lastBlur = false; recordEvent('focus', null, {state:{...eventState(), focused:true}}); updatePause(); }
                syncPresence(true);
            }
            scheduleRefresh(true);
        });
        window.addEventListener('pagehide', () => {
            if (tracking && !lastHidden) { lastHidden = true; recordEvent('hidden', null, {state:{...eventState(), hidden:true}}); }
            stopPresence();
        });
        window.addEventListener('online', () => { drain(); syncPresence(true); scheduleRefresh(true); });
        window.addEventListener('offline', stopPresence);
        window.addEventListener('pageshow', () => {
            if (tracking) {
                lastHidden = document.hidden; lastBlur = !document.hasFocus(); seenFullscreen = full();
                updatePause(); syncPresence(true);
            }
            scheduleRefresh(true);
        });
        if (events.length) drain();
        loadList();
    }
    const boot = () => document.querySelectorAll('[data-ojei]').forEach(mount);
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot, {once:true});
    else boot();
})();
