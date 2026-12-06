(function () {
    'use strict';
    const OJP = window.OJP = window.OJP || {};
    if (OJP.participation && OJP.participation.version === 1) return;
    const controllers = new Map();
    const toolFrames = new Map();
    const subscribers = new Set();
    const listeners = [];
    let defaults = {}, current = null, refreshTicket = 0, pendingHandoff = null;
    const random = () => window.crypto && crypto.randomUUID ? crypto.randomUUID() : 'p-' + Date.now() + '-' + Math.random().toString(36).slice(2);
    let tab;
    try { if (/^ojp-participation-[A-Za-z0-9_-]+$/.test(window.name)) tab = window.name.slice(18); else { tab = random().replace(/[^A-Za-z0-9_-]/g, ''); if (!window.name) window.name = 'ojp-participation-' + tab; } } catch (_) { tab = random().replace(/[^A-Za-z0-9_-]/g, ''); }
    const node = (tag, text, classes) => { const n = document.createElement(tag); if (text !== undefined) n.textContent = text; if (classes) n.className = classes; return n; };
    const button = (text, fn, kind) => { const n = node('button', text, 'ojp-button ' + (kind || 'ojp-button--secondary')); n.type = 'button'; if (fn) n.addEventListener('click', fn); return n; };
    const config = c => Object.assign({}, defaults, c || {});
    async function api(action, payload, c) {
        c = config(c);
        const source = c.source || payload && payload.scope && payload.scope.source || current && current.context && current.context.source || 'oj-platform';
        const response = await fetch(c.api || '/wp-json/oj-platform/v1/participation', { method: 'POST', credentials: 'same-origin', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': c.nonce || '' }, body: JSON.stringify({ source, action, payload: payload || {} }) });
        let data; try { data = await response.json(); } catch (_) { throw new Error('참여 상태를 확인하지 못했습니다. 원래 평가 화면에서 다시 확인하세요.'); }
        if (!response.ok) { const e = new Error(data.message || '참여 요청에 실패했습니다.'); e.status = response.status; e.code = data.code; throw e; }
        return data;
    }
    const outboxKey = 'ojp-participation-outbox:v1'; let draining = false;
    function outboxes() { try { const v = JSON.parse(localStorage.getItem(outboxKey) || '[]'); return Array.isArray(v) ? v.filter(r => r && Number.isInteger(r.actor) && typeof r.storage === 'string' && typeof r.id === 'string' && typeof r.source === 'string' && typeof r.collector === 'string') : []; } catch (_) { return []; } }
    function indexOutbox(record, queued) { try { const list = outboxes().filter(r => r.storage !== record.storage); if (queued) list.push(record); if (list.length) localStorage.setItem(outboxKey, JSON.stringify(list)); else localStorage.removeItem(outboxKey); } catch (_) {} }
    async function drainOutboxes(c) {
        const settings = config(c), actor = settings.actor || current && current.context.student;
        if (draining || !Number.isInteger(actor) || actor < 1 || !navigator.onLine) return; draining = true; let more = false;
        try { for (const record of outboxes().filter(r => r.actor === actor).slice(0, 8)) {
            if (controllers.has(record.id + ':' + record.collector)) continue;
            let values; try { values = JSON.parse(localStorage.getItem(record.storage) || '[]'); } catch (_) { continue; }
            if (!Array.isArray(values) || !values.length) { indexOutbox(record, false); continue; }
            try { const batch = values.slice(0, 100); await api('events', { participationId: record.id, batch: { collector: record.collector, events: batch } }, Object.assign({}, settings, { source: record.source }));
                // Re-read because another tab may still append. Remove only the acknowledged original IDs.
                const sent = new Set(batch.map(v => v.id)); values = JSON.parse(localStorage.getItem(record.storage) || '[]').filter(v => !sent.has(v.id));
                if (values.length) { localStorage.setItem(record.storage, JSON.stringify(values)); more = true; } else localStorage.removeItem(record.storage); indexOutbox(record, values.length > 0);
            } catch (_) { /* Keep unacknowledged facts locally; never attach them to a newer participation. */ }
        } } finally { draining = false; if (more && navigator.onLine) setTimeout(() => drainOutboxes(settings), 1500); }
    }
    const snapshot = () => ({ hidden: document.hidden, focused: document.hasFocus(), fullscreen: Boolean(document.fullscreenElement || document.webkitFullscreenElement), fullscreenRequired: false });
    let observationOrder = 0;
    function nextOrder() { try { observationOrder = Math.max(observationOrder, Number(localStorage.getItem('ojp-participation-order:' + tab)) || 0); localStorage.setItem('ojp-participation-order:' + tab, String(++observationOrder)); } catch (_) { ++observationOrder; } return observationOrder; }
    function publish(kind, axis) {
        const state = Object.assign(snapshot(), axis || {});
        const event = { kind, id: random(), occurredAt: new Date().toISOString(), order: nextOrder(), state };
        subscribers.forEach(fn => { try { fn(event); } catch (e) { console.error(e); } });
    }
    function listen(target, name, fn) { target.addEventListener(name, fn); listeners.push(() => target.removeEventListener(name, fn)); }
    function installHub() {
        if (listeners.length) return;
        listen(document, 'visibilitychange', () => publish(document.hidden ? 'hidden' : 'visible', { hidden: document.hidden }));
        listen(window, 'blur', () => publish('blur', { focused: false }));
        listen(window, 'focus', () => publish('focus', { focused: true }));
        listen(document, 'fullscreenchange', () => publish(document.fullscreenElement ? 'fullscreen_enter' : 'fullscreen_exit'));
        listen(window, 'pagehide', () => publish('hidden', { hidden: true }));
        listen(window, 'pageshow', () => publish('snapshot'));
        listen(window, 'online', () => publish('snapshot'));
    }
    const observations = {
        subscribe(fn) { if (typeof fn !== 'function') throw new TypeError('관측 구독 함수가 필요합니다.'); subscribers.add(fn); installHub(); return () => observations.unsubscribe(fn); },
        unsubscribe(fn) { subscribers.delete(fn); if (!subscribers.size) listeners.splice(0).forEach(off => off()); },
        snapshot
    };
    function sameRef(a, b) { return a && b && a.source === b.source && a.kind === b.kind && a.id === b.id && a.revision === b.revision && JSON.stringify(a.operations) === JSON.stringify(b.operations); }
    function registerToolFrame(frame, options) {
        if (!(frame instanceof HTMLIFrameElement) || !options || typeof options.validateMessage !== 'function' || typeof options.participationId !== 'string') throw new TypeError('인가된 도구 frame과 원 protocol 검증 함수가 필요합니다.');
        const record = { frame, options, verified: false };
        const origin = options.origin === 'self' ? location.origin : options.origin;
        const receive = event => { if (event.source !== frame.contentWindow || event.origin !== origin) return; let valid = false; try { valid = options.validateMessage(event.data, event) === true; } catch (_) {} if (valid) { record.verified = true; publish('snapshot'); } };
        window.addEventListener('message', receive); toolFrames.set(frame, record);
        const observer = new MutationObserver(() => { if (!frame.isConnected) controller.destroy(); }); observer.observe(document.documentElement, { childList: true, subtree: true });
        const controller = { destroy() { window.removeEventListener('message', receive); observer.disconnect(); if (toolFrames.get(frame) === record) toolFrames.delete(frame); } }; return controller;
    }
    function currentTool(p) {
        const record = toolFrames.get(document.activeElement); if (!record || !record.verified || !record.frame.isConnected || record.options.participationId !== p.id) return null;
        const allowed = (p.toolFrames || []).find(t => sameRef(t.resource, record.options.resource) && (t.origin === record.options.origin || t.origin === 'self' && record.options.origin === location.origin));
        return allowed ? { resource: allowed.resource, origin: allowed.origin } : null;
    }
    function localStamp(value) { if (!value) return '확인 불가'; const date = new Date(value); return Number.isNaN(date.getTime()) ? '확인 불가' : new Intl.DateTimeFormat('ko-KR', { dateStyle: 'short', timeStyle: 'medium' }).format(date); }
    function lock(container) {
        const values = Array.from(container.querySelectorAll('button,input,select,textarea')).map(n => [n, n.disabled]);
        values.forEach(([n]) => { n.disabled = true; }); container.setAttribute('aria-busy', 'true');
        return () => { values.forEach(([n, previous]) => { n.disabled = previous; }); container.removeAttribute('aria-busy'); };
    }
    function dialog(title) {
        const d = node('dialog', undefined, 'ojp-participation-dialog'); const header = node('header', undefined, 'ojp-participation-dialog__header');
        const h = node('h2', title); h.id = 'participation-' + random(); d.setAttribute('aria-labelledby', h.id);
        header.append(h, button('닫기', () => d.close())); const body = node('div', undefined, 'ojp-participation-dialog__body'); const footer = node('footer', undefined, 'ojp-participation-dialog__footer');
        d.append(header, body, footer); document.body.append(d); const previous = document.activeElement;
        d.addEventListener('close', () => { d.remove(); if (previous && previous.isConnected) previous.focus(); }, { once: true });
        d.showModal(); return { dialog: d, body, footer };
    }
    function field(label, input) { const wrap = node('label', undefined, 'ojp-participation-field'); input.setAttribute('aria-label', label); wrap.append(node('span', label), input); return wrap; }
    function input(type, value) { const n = node('input', undefined, 'ojp-input'); n.type = type; if (type === 'checkbox') n.checked = Boolean(value); else n.value = value || ''; return n; }
    function select(options, value) { const n = node('select', undefined, 'ojp-input'); options.forEach(([v, text]) => { const o = node('option', text); o.value = v; n.append(o); }); n.value = value; return n; }
    function mountSettings(host, settings) {
        if (!host || host.__ojpParticipationSettings) return host && host.__ojpParticipationSettings;
        settings = config(settings); const scope = settings.scope; const status = node('p', '참여 규칙을 읽는 중입니다.', 'ojp-form-note'); status.setAttribute('role', 'status');
        host.classList.add('ojp-participation-settings'); host.replaceChildren(status);
        let revision = 0, saved = '', selected = [], destroyed = false, dirty = false; const resourceNames = new Map();
        const disconnect = new MutationObserver(() => { if (!host.isConnected && host.__ojpParticipationSettings) host.__ojpParticipationSettings.destroy(); }); disconnect.observe(document.documentElement, { childList: true, subtree: true });
        const controls = node('div', undefined, 'ojp-participation-settings__fields'); const monitoring = input('checkbox', true);
        const access = select([['unrestricted', '접근 자유'], ['required', '평가 필수 페이지와 도구만'], ['selected', '필수 페이지와 교사가 허용한 자료']], 'selected');
        const ai = input('checkbox', false), full = select([['off', '사용하지 않음'], ['optional', '선택 사용'], ['required', '지원 환경에서 전체화면으로 시작']], 'optional');
        const expires = input('datetime-local', ''), resourceList = node('div', undefined, 'ojp-participation-resources');
        const readValue = () => ({ version: 1, monitoring: monitoring.checked, access: access.value, resources: access.value === 'selected' ? selected : [], aiHelp: ai.checked, fullscreen: full.value, restrictionExpiresAt: expires.value ? new Date(expires.value).toISOString().replace('.000Z', 'Z') : null });
        const summary = () => { resourceList.hidden = access.value !== 'selected'; dirty = saved !== JSON.stringify(readValue()); if (dirty) status.textContent = '저장하지 않은 참여 규칙이 있습니다. 기존 배포본은 바뀌지 않습니다.'; };
        controls.addEventListener('input', summary); controls.addEventListener('change', summary);
        const resourceRows = () => { resourceList.replaceChildren(); selected.forEach((r, i) => { const row = node('div', undefined, 'ojp-participation-resource'); row.append(node('span', resourceNames.get(JSON.stringify(r)) || r.title || r.id), button('제외', () => { selected.splice(i, 1); resourceRows(); summary(); })); resourceList.append(row); }); };
        const choose = button('허용 자료·도구 선택', async () => {
            const box = dialog('이 평가에 허용할 자료와 도구'); box.body.append(node('p', '원래 이용 권한이 있는 자료만 사용할 수 있습니다. 외부 사이트 방문은 확인했다고 표시하지 않습니다.'));
            const out = node('div'), provider = select([], ''), search = input('search', ''), browse = node('div', undefined, 'ojp-participation-actions'); let cursor = '', loadTicket = 0;
            browse.append(field('자료 종류', provider), field('이름 또는 번호', search)); box.body.append(browse, out);
            const names = { 'oj-platform': '문제·퀴즈', 'readcontents-library': '읽기자료', 'learning-materials': '학습자료', 'oj-concept-lab': '개념 실습', 'oj-logic-lab': '논리 실습', 'oj-os-lab': '운영체제 실습', 'oj-network-lab': '네트워크 실습', 'oj-physical-computing': '피지컬 컴퓨팅', 'teaching-tools': '교실 도구', 'edu-games': '교육 게임' };
            const next = button('다음 자료', () => load(cursor));
            async function load(nextCursor) { const t = ++loadTicket; out.textContent = '자료를 읽는 중입니다.'; try { const result = await api('resources', { scope, query: { source: provider.value, q: search.value, id: /^[1-9][0-9]*$/.test(search.value) ? Number(search.value) : undefined, cursor: nextCursor || '' } }, settings); if (t !== loadTicket || !box.dialog.isConnected) return; out.replaceChildren(); result.items.forEach(item => { const r = ref(item); resourceNames.set(JSON.stringify(r), item.title || item.id); const check = input('checkbox', selected.some(v => JSON.stringify(v) === JSON.stringify(r))); check.addEventListener('change', () => { if (check.checked) selected.push(r); else selected = selected.filter(v => JSON.stringify(v) !== JSON.stringify(r)); resourceRows(); summary(); }); out.append(field(item.title || item.id, check)); }); cursor = result.nextCursor || ''; next.hidden = !cursor; if (!result.items.length) out.textContent = '선택할 수 있는 자료가 없습니다.'; resourceRows(); } catch (e) { if (t === loadTicket) out.textContent = e.message; } }
            provider.addEventListener('change', () => load('')); browse.append(button('찾기', () => load(''))); box.footer.append(next);
            try { const result = await api('resources', { scope, query: { providersOnly: true } }, settings); result.providers.forEach(id => { const option = node('option', names[id] || id); option.value = id; provider.append(option); }); if (provider.value) await load(''); else out.textContent = '사용 가능한 자료 제공자가 없습니다.'; } catch (e) { out.textContent = e.message; }
            box.footer.append(button('선택 마치기', () => box.dialog.close(), 'ojp-button--primary'));
        });
        const save = button('참여 규칙 저장', async () => {
            const restore = lock(controls);
            try { const result = await api('savePolicy', { scope, policy: readValue(), expectedRevision: revision, requestId: random() }, settings); apply(result); status.textContent = '참여 규칙을 저장했습니다. 이미 배포한 평가의 고정 규칙은 그대로입니다.'; if (settings.onSaved) settings.onSaved(result); }
            catch (e) { status.textContent = e.message; } finally { restore(); }
        }, 'ojp-button--primary');
        controls.append(field('이탈 관찰', monitoring), node('p', '관찰을 꺼도 허용 페이지 제한은 따로 적용할 수 있습니다.', 'ojp-form-note'), field('평가 중 접근 범위', access), field('허용한 화면에서 AI 도움 사용', ai), node('p', 'AI 도움 허용은 페이지 접근 범위나 원래 AI 이용 권한을 넓히지 않습니다.', 'ojp-form-note'), field('전체화면', full), node('p', '브라우저가 제공하는 화면 상태만 관찰하며 다른 앱이나 강제 종료를 확정할 수 없습니다.', 'ojp-form-note'), field('통제 해제 기한', expires), choose, resourceList, save);
        host.append(controls); controls.hidden = true;
        function apply(result) { if (destroyed) return; revision = result.revision; const p = result.policy; monitoring.checked = p.monitoring; access.value = p.access; ai.checked = p.aiHelp; full.value = p.fullscreen; selected = p.resources.map(ref); expires.value = p.restrictionExpiresAt ? localDate(p.restrictionExpiresAt) : ''; resourceRows(); saved = JSON.stringify(readValue()); dirty = false; resourceList.hidden = access.value !== 'selected'; controls.hidden = false; status.textContent = result.pinnedRevision ? '배포 시 고정된 참여 규칙입니다.' : '새 배포에 적용할 참여 규칙입니다.'; if (result.pinnedRevision) Array.from(controls.querySelectorAll('button,input,select')).forEach(n => { n.disabled = true; }); }
        const before = e => { if (dirty) { e.preventDefault(); e.returnValue = ''; } }; window.addEventListener('beforeunload', before);
        api('policy', { scope }, settings).then(apply).catch(e => { status.textContent = e.message; });
        const controller = { refresh: () => api('policy', { scope }, settings).then(apply), isDirty: () => dirty, destroy() { destroyed = true; disconnect.disconnect(); window.removeEventListener('beforeunload', before); delete host.__ojpParticipationSettings; } };
        host.__ojpParticipationSettings = controller; return controller;
    }
    function ref(r) { return { source: r.source, kind: r.kind, id: r.id, revision: r.revision, operations: r.operations.slice() }; }
    function localDate(value) { const date = new Date(value); return new Date(date.getTime() - date.getTimezoneOffset() * 60000).toISOString().slice(0, 16); }
    function mountMonitor(host, settings) {
        if (!host || host.__ojpParticipationMonitor) return host && host.__ojpParticipationMonitor;
        settings = config(settings); host.classList.add('ojp-participation-monitor');
        const status = node('p', '', 'ojp-form-note'), list = node('div', undefined, 'ojp-participation-monitor__list'); status.setAttribute('role', 'status'); host.replaceChildren(status, list);
        let stopped = false, ticket = 0, timer = null; const rows = new Map();
        const scopes = Array.isArray(settings.scopes) ? settings.scopes : [{ scope: settings.scope, label: '' }];
        async function readScopes(generation) {
            if (scopes.length > 50) throw new Error('평가 범위를 50개 이하로 좁혀 확인해 주세요.');
            const batches = new Array(scopes.length); let index = 0, count = 0, calls = 0, limited = false, checkedAt = '';
            async function worker() {
                while (!stopped && generation === ticket && index < scopes.length && count < 1000 && calls < 64) {
                    const i = index++, item = scopes[i]; if (!item || !item.scope) throw new Error('참여 현황의 평가 범위를 확인하세요.');
                    const collected = []; let nativeCursor = '', cursor = '', pages = 0;
                    do {
                        if (count >= 1000 || ++calls > 64 || ++pages > 10) { limited = true; break; }
                        const result = await api('monitor', { scope: item.scope, query: Object.assign({}, settings.query || {}, { cursor, nativeCursor }) }, Object.assign({}, settings, { source: item.scope.source }));
                        result.items.forEach(row => { collected.push(Object.assign({}, row, { scopeLabel: item.label || '' })); }); count += result.items.length; checkedAt = result.serverCheckedAt;
                        cursor = result.nextCursor || ''; if (!cursor) nativeCursor = result.nativeCursor || '';
                    } while (!stopped && generation === ticket && (cursor || nativeCursor));
                    batches[i] = collected;
                }
            }
            await Promise.all([worker(), worker()]); if (index < scopes.length || count > 1000) limited = true;
            return { items: batches.flat().filter(Boolean).slice(0, 1000), serverCheckedAt: checkedAt, limited };
        }
        async function refresh() {
            clearTimeout(timer);
            if (!host.isConnected) { if (host.__ojpParticipationMonitor) host.__ojpParticipationMonitor.destroy(); return; }
            const t = ++ticket;
            try { const result = await readScopes(t); if (stopped || t !== ticket) return;
                const live = new Set(); result.items.forEach(item => {
                    live.add(item.participation.id);
                    const existing = rows.get(item.participation.id); if (existing) { Object.assign(existing.p, item.participation); Object.assign(existing.f, item.focus); paint(existing, item); return; }
                    const p = item.participation, f = item.focus, row = node('section', undefined, 'ojp-participation-monitor__row');
                    const heading = node('h3'), stateLine = node('p'), identity = node('div', undefined, 'ojp-participation-monitor__identity'), count = node('span', undefined, 'ojp-participation-monitor__count'), warning = node('span', undefined, 'ojp-participation-warning'); identity.append(heading, stateLine); row.append(identity, count, warning); count.title = '원래 응시 식별자: ' + p.context.attempt;
                    const commands = node('div', undefined, 'ojp-participation-actions');
                    commands.append(button('관측 기록', () => { const box = dialog('평가 참여 관측'); box.body.append(node('p', '화면 상태와 연결 관측은 부정행위의 확정 증거가 아닙니다.')); const dl = node('dl'); [['마지막 이탈', f.lastDepartureAt], ['마지막 복귀', f.lastReturnAt], ['마지막 연결', f.lastSeenAt], ['지연 수신', f.delayedEvents]].forEach(([k, v]) => { const value = node('dd', typeof v === 'number' ? v + '개' : localStamp(v)); if (typeof v === 'string') value.title = v; dl.append(node('dt', k), value); }); box.body.append(dl); }));
                    if (['active', 'prepared'].includes(p.status)) commands.append(button('통제 해제·연장', () => { const box = dialog('이 학생의 참여 통제 변경'); const reason = input('text', ''), until = input('datetime-local', p.restrictionExpiresAt ? localDate(p.restrictionExpiresAt) : ''); box.body.append(node('p', '원래 답안·평가 시간·점수는 바꾸지 않습니다.'), field('변경 사유', reason), field('연장 기한', until)); const result = node('p'); box.body.append(result); const send = async op => { const restore = lock(box.dialog); try { await api('command', { operation: op, participationId: p.id, reason: reason.value, restrictionExpiresAt: until.value ? new Date(until.value).toISOString().replace('.000Z', 'Z') : null, requestId: random() }, Object.assign({}, settings, { source: p.context.source })); box.dialog.close(); refresh(); } catch (e) { result.textContent = e.message; } finally { restore(); } }; box.footer.append(button('통제 해제', () => send('release')), button('기한 연장', () => send('extend'), 'ojp-button--primary')); }));
                    row.append(commands); const record = { row, p, f, heading, stateLine, count, warning }; rows.set(p.id, record); paint(record, item); list.append(row);
                }); rows.forEach((record, id) => { if (!live.has(id)) { record.row.remove(); rows.delete(id); } }); status.textContent = (result.items.length ? '서버 확인 ' + localStamp(result.serverCheckedAt) : '현재 인가된 참여 기록이 없습니다.') + (result.limited ? ' · 표시 한도에 도달했습니다. 배포 범위를 좁혀 나머지 학생을 확인하세요.' : ''); status.title = result.serverCheckedAt || '';
            } catch (e) { if (!stopped && t === ticket) status.textContent = e.message; }
            finally { if (!stopped && t === ticket) timer = setTimeout(refresh, 3000); }
        }
        function paint(record, item) { const f = record.f; record.heading.textContent = (item.studentName || item.name || '학생 ' + item.student) + (item.scopeLabel ? ' · ' + item.scopeLabel : ''); record.stateLine.textContent = f.state === 'disabled' ? '이탈 관찰 꺼짐' : f.state === 'allowed_resource' ? '허용 자료 이용' : f.state === 'tool_pending' ? '도구 포커스 · 확인 필요' : f.state === 'away' ? '마지막 확인: 평가 화면 이탈' : f.state === 'present' ? '평가 화면 확인' : '현재 화면 확인 불가'; record.count.hidden = f.departures === null; record.count.textContent = f.departures === null ? '' : '이탈 관측 ' + f.departures + '회'; record.warning.hidden = f.connection !== 'delayed'; record.warning.textContent = f.connection === 'delayed' ? '연결 확인 지연 · 앱 강제 종료 여부는 알 수 없습니다.' : ''; record.row.querySelectorAll('.ojp-participation-actions button').forEach(b => { if (b.textContent === '통제 해제·연장') b.disabled = !['active', 'prepared'].includes(record.p.status); }); }
        const controller = { refresh, destroy() { stopped = true; ++ticket; clearTimeout(timer); delete host.__ojpParticipationMonitor; } }; host.__ojpParticipationMonitor = controller; refresh(); return controller;
    }
    function collect(settings) {
        settings = config(settings); const p = settings.participation; if (!p || !['active', 'prepared'].includes(p.status) || !p.policy) return { destroy() {}, refresh() {} };
        const key = p.id + ':' + tab; if (controllers.has(key)) { controllers.get(key).update(p); return controllers.get(key); }
        const storage = 'ojp-participation-events:' + p.context.student + ':' + key;
        const outbox = { actor: p.context.student, storage, id: p.id, source: p.context.source, collector: tab };
        let queue = [], stopped = false, sending = false, heartbeatPending = false, heartbeatTimer, retryTimer, expiryTimer;
        let serverOffset = p.serverCheckedAt ? Date.parse(p.serverCheckedAt) - Date.now() : 0;
        try { const saved = JSON.parse(localStorage.getItem(storage) || '[]'); if (Array.isArray(saved)) queue = saved.filter(v => v && v.state && typeof v.id === 'string'); } catch (_) {}
        const save = () => { try { if (queue.length) localStorage.setItem(storage, JSON.stringify(queue)); else localStorage.removeItem(storage); indexOutbox(outbox, queue.length > 0); } catch (_) {} };
        const state = s => Object.assign({}, s, { fullscreenRequired: p.policy.fullscreen === 'required' });
        async function flush() {
            if (stopped || p.status !== 'active' || !p.policy.monitoring || sending || !queue.length || !navigator.onLine) return;
            sending = true; const part = queue.slice(0, 100);
            try { const result = await api('events', { participationId: p.id, batch: { collector: tab, events: part } }, Object.assign({}, settings, { source: p.context.source })); queue.splice(0, part.length); save(); if (result.participation) controller.update(result.participation); }
            catch (e) { if (e.status === 403 || e.status === 409) { stopped = true; banner.textContent = '참여 회차 또는 권한을 다시 확인해 주세요. 저장되지 않은 답안은 원래 평가 화면에서 확인하세요.'; } }
            finally { sending = false; if (!stopped && queue.length) retryTimer = setTimeout(flush, 2500); }
        }
        async function heartbeat() {
            if (stopped || p.status !== 'active' || !p.policy.monitoring || heartbeatPending || document.hidden || !navigator.onLine) return;
            heartbeatPending = true;
            try { const result = await api('events', { participationId: p.id, batch: { collector: tab, events: [], heartbeat: Object.assign({ id: random(), occurredAt: new Date().toISOString(), order: nextOrder(), state: state(snapshot()), handoff: pendingHandoff && pendingHandoff.hash || null }, currentTool(p) ? { tool: currentTool(p) } : {}) } }, Object.assign({}, settings, { source: p.context.source })); if (result.participation) controller.update(result.participation); } catch (_) {} finally { heartbeatPending = false; }
        }
        const off = p.policy.monitoring && p.status === 'active' ? observations.subscribe(e => { if (stopped) return; const value = Object.assign({}, e, { state: state(e.state), handoff: pendingHandoff && pendingHandoff.hash || null }); const tool = currentTool(p); if (tool) value.tool = tool; queue.push(value); save(); flush(); if (['focus', 'visible', 'snapshot', 'fullscreen_enter'].includes(e.kind)) heartbeat(); }) : () => {};
        const banner = node('aside', undefined, 'ojp-participation-banner'); banner.setAttribute('aria-label', '평가 참여 규칙'); banner.append(node('span', (p.status === 'prepared' ? '평가 시작 준비 중' : p.policy.monitoring ? '이탈 관찰 중' : '이탈 관찰 꺼짐') + ' · 허용 범위 ' + (p.policy.access === 'unrestricted' ? '접근 자유' : p.policy.access === 'required' ? '필수 도구만' : '교사 지정 자료')));
        const back = node('a', '평가로 돌아가기', 'ojp-button ojp-button--secondary'); back.href = p.returnUrl; banner.append(back, button('상태 다시 확인', () => refreshCurrent().catch(e => { banner.append(node('span', e.message)); })), button('참여 복구·관리', async () => {
            const box = dialog('현재 평가 참여 복구'); box.body.append(node('p', '이 작업은 원래 답안·응시 시간·점수·공개 상태를 바꾸지 않습니다.'));
            const message = node('p'); box.body.append(message);
            try { const r = await api('recovery', { participationId: p.id }, Object.assign({}, settings, { source: p.context.source })); const reason = input('text', ''), until = input('datetime-local', r.restrictionExpiresAt ? localDate(r.restrictionExpiresAt) : '');
                if (r.actions.length) box.body.append(field('변경 사유', reason)); if (r.actions.includes('extend')) box.body.append(field('연장 기한', until));
                const send = async operation => { const restore = lock(box.dialog); try { await api('command', { operation, participationId: p.id, reason: reason.value || (operation === 'prepare.cancel' ? '시작 전 준비 취소' : ''), restrictionExpiresAt: until.value ? new Date(until.value).toISOString().replace('.000Z', 'Z') : null, requestId: random() }, Object.assign({}, settings, { source: p.context.source })); box.dialog.close(); await refreshCurrent(); } catch (e) { message.textContent = e.message; } finally { restore(); } };
                if (r.actions.includes('release')) box.footer.append(button('참여 통제 해제', () => send('release')));
                if (r.actions.includes('extend')) box.footer.append(button('통제 기한 연장', () => send('extend')));
                if (r.actions.includes('prepare.cancel')) box.footer.append(button('시작 전 준비 취소', () => send('prepare.cancel')));
                if (!r.actions.length) message.textContent = '본인 평가로 돌아가 계속하거나 담당 교사에게 참여 규칙 확인을 요청해 주세요.';
            } catch (e) { message.textContent = e.message; }
        }));
        const resources = (p.requiredResources || []).concat(p.policy.access === 'selected' ? p.policy.resources || [] : []);
        if (resources.length && p.status === 'active') banner.append(button('허용 자료·도구', () => { const box = dialog('이 평가에서 사용할 수 있는 자료'); resources.forEach(r => box.body.append(button(r.title || r.id, async () => { const popup = window.open('about:blank', '_blank'); try { const result = await api('handoff', { participationId: p.id, resource: Object.assign({}, r, { collector: tab }), requestId: random() }, Object.assign({}, settings, { source: p.context.source })); pendingHandoff = { hash: result.handoff }; if (popup) popup.location.href = result.url; else location.assign(result.url); box.dialog.close(); setTimeout(() => { if (pendingHandoff && pendingHandoff.hash === result.handoff) pendingHandoff = null; }, 30000); } catch (e) { if (popup) popup.close(); box.body.append(node('p', e.message)); } }))); }));
        (document.querySelector('[data-ojp-participation-anchor]') || document.querySelector('main') || document.body).prepend(banner); if (p.policy.monitoring) heartbeatTimer = setInterval(heartbeat, 15000); heartbeat(); flush();
        function checkExpiry() { clearTimeout(expiryTimer); if (stopped || !p.restrictionExpiresAt) return; const remaining = Date.parse(p.restrictionExpiresAt) - (Date.now() + serverOffset); if (remaining <= 0) { controller.destroy(); refreshCurrent().catch(() => {}); return; } expiryTimer = setTimeout(checkExpiry, Math.min(remaining + 25, 60000)); }
        const controller = { refresh: heartbeat, update(next) { if (next.id !== p.id) return; Object.assign(p, next); if (next.serverCheckedAt) serverOffset = Date.parse(next.serverCheckedAt) - Date.now(); if (p.status !== 'active') controller.destroy(); else checkExpiry(); }, destroy() { stopped = true; off(); clearInterval(heartbeatTimer); clearTimeout(retryTimer); clearTimeout(expiryTimer); banner.remove(); controllers.delete(key); } }; controllers.set(key, controller); checkExpiry(); return controller;
    }
    async function refreshCurrent(c) {
        defaults = config(c); const t = ++refreshTicket; const result = await api('state', {}, defaults); if (t !== refreshTicket) return result;
        current = result.participation || null;
        controllers.forEach((value, key) => { if (!current || !key.startsWith(current.id + ':') || current.status !== 'active') value.destroy(); });
        if (current) collect(Object.assign({}, defaults, { participation: current })); drainOutboxes(defaults); return result;
    }
    async function handoff(resource, options) {
        const c = config(options); const p = c.participation || current;
        if (!p || p.status !== 'active') throw new Error('현재 평가 참여를 먼저 확인해 주세요.');
        const result = await api('handoff', { participationId: p.id, resource: Object.assign({}, ref(resource), { collector: tab }), requestId: random() }, Object.assign({}, c, { source: p.context.source }));
        pendingHandoff = { hash: result.handoff }; setTimeout(() => { if (pendingHandoff && pendingHandoff.hash === result.handoff) pendingHandoff = null; }, 30000);
        return Object.assign({}, result, { handoffToken: result.external ? null : new URL(result.url, location.origin).searchParams.get('_ojp_handoff') });
    }
    async function preflight(scope, c) {
        const p = await api('policy', { scope }, c); const supported = typeof document.documentElement.requestFullscreen === 'function';
        if (p.policy.fullscreen === 'required' && !document.fullscreenElement) {
            if (!supported) throw new Error('이 환경은 전체화면 평가를 지원하지 않습니다. 아직 평가 시간은 시작하지 않았습니다. 교사에게 대체 응시 방법을 문의하세요.');
            // Browser activation may have expired while reading policy. A fresh explicit click supplies it.
            await new Promise((resolve, reject) => { const box = dialog('전체화면으로 평가 시작 준비'); box.body.append(node('p', '브라우저 전체화면 사용에 동의한 뒤 원래 평가 시작을 진행합니다.')); let ready = false; box.dialog.addEventListener('close', () => { if (!ready) reject(new Error('시작 준비를 취소했습니다. 평가 시간은 시작하지 않았습니다.')); }); box.footer.append(button('전체화면 준비', async () => { try { await document.documentElement.requestFullscreen(); ready = true; box.dialog.close(); resolve(); } catch (_) { box.body.append(node('p', '전체화면을 열지 못했습니다. 평가 시간은 시작하지 않았습니다.')); } }, 'ojp-button--primary')); });
        }
        return { fullscreenSupported: supported, fullscreenReady: Boolean(document.fullscreenElement) };
    }
    function bootstrap() {
        document.querySelectorAll('[data-ojp-participation-native]').forEach(host => {
            if (host.dataset.ojpNativeMounted) return; host.dataset.ojpNativeMounted = 'true';
            const c = JSON.parse(host.getAttribute('data-ojp-participation-native')), submit = host.querySelector('[data-native-participation-submit]'), status = host.querySelector('[data-native-participation-status]');
            if (!submit) return;
            submit.addEventListener('click', async () => {
                let restore;
                try {
                    if (c.operation === 'finish') { const accepted = await new Promise(resolve => { const box = dialog('평가를 마칠까요?'); let agreed = false; box.body.append(node('p', '이미 접수된 제출과 점수는 유지됩니다. 마친 뒤에는 이 평가에 새 풀이를 제출할 수 없습니다.')); box.footer.append(button('평가 마치기', () => { agreed = true; box.dialog.close(); }, 'ojp-button--primary')); box.dialog.addEventListener('close', () => resolve(agreed), { once: true }); }); if (!accepted) return; }
                    restore = lock(host); const options = c.operation === 'start' ? await preflight(c.scope) : {};
                    await api('native', { scope: c.scope, operation: c.operation, options, requestId: random() }, Object.assign({}, defaults, { source: c.scope.source }));
                    await refreshCurrent(); location.reload();
                } catch (e) { status.textContent = e.message; } finally { if (restore) restore(); if (submit.isConnected && document.activeElement === document.body) submit.focus(); }
            });
        });
        document.querySelectorAll('[data-ojp-participation-collector]').forEach(n => { if (n.dataset.ojpMounted) return; n.dataset.ojpMounted = 'true'; try { const c = JSON.parse(n.textContent); defaults = config(c); current = c.participation || null; if (current) collect(c); } catch (e) { console.error(e); } });
        document.querySelectorAll('[data-ojp-participation-settings],[data-ojp-participation-monitor]').forEach(n => { try { const isSettings = n.hasAttribute('data-ojp-participation-settings'); const attribute = isSettings ? 'data-ojp-participation-settings' : 'data-ojp-participation-monitor'; const c = JSON.parse(n.tagName === 'SCRIPT' ? n.textContent : n.getAttribute(attribute)); let host = n; if (n.tagName === 'SCRIPT') { host = node('section'); n.replaceWith(host); } if (isSettings) mountSettings(host, c); else mountMonitor(host, c); } catch (e) { console.error(e); } });
        drainOutboxes(defaults);
    }
    OJP.participation = { version: 1, observations, mountSettings, mountMonitor, collect, refreshCurrent, preflight, registerToolFrame, handoff, request: api };
    document.addEventListener('ojp:participation:changed', () => refreshCurrent().catch(() => {}));
    window.addEventListener('online', () => drainOutboxes(defaults));
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', bootstrap, { once: true }); else bootstrap();
    document.dispatchEvent(new CustomEvent('ojp:participation:ready'));
}());
