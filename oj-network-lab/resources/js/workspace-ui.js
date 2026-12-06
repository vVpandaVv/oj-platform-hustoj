import {speedOptions, mediaOptions} from './hardware-ui.js?ver=2.2.0-rc.1';
import {CAPACITY_PRESETS} from './capacity-config.js?ver=2.0.0-rc.5';
import {iconMarkup} from './topology-icons.js?ver=2.0.0-rc.5';

// Presentation only. Existing forms, worker messages and persistence stay in app.js.
export function createWorkspace(root, {sharing, types, getNode, getSelection, discard, renderDevice, cancelConnection, commandFocus, exitMap}) {
    const $ = selector => root.querySelector(selector);
    let view = '', section = '', opener = null, returning = false;
    const header = $('.nl-header');
    const title = $('[data-title]').closest('label'), toolbar = $('.nl-toolbar');
    const lessonLabel = $('[data-scenario]').closest('label'), lessonButton = $('[data-action="lesson"]');
    const addType = $('[data-add-type]'), addProfile = $('[data-add-profile]'), addButton = $('[data-action="add-node"]');
    const inspector = $('.nl-inspector'), projects = $('[data-projects]'), help = $('[data-help]');
    const dialog = document.createElement('dialog'); dialog.className = 'nl-sheet'; dialog.dataset.workspaceDialog = '';
    dialog.setAttribute('aria-labelledby', 'nl-sheet-title');
    dialog.innerHTML = `<header class="nl-sheet-header"><button class="ojp-button" type="button" data-ui-back aria-label="이전 설정으로">‹ 뒤로</button><h2 id="nl-sheet-title" data-sheet-title></h2><button class="ojp-button" type="button" data-ui-close aria-label="창 닫기">완료</button></header><p class="nl-sheet-notice" data-sheet-notice role="status" hidden></p><div class="nl-sheet-body"><section data-view="device"></section><section data-view="links"></section><section data-view="project"></section><section data-view="lesson"></section><section data-view="add"></section><section data-view="projects"></section><section data-view="help"></section><section data-view="goal"></section></div>`;
    root.append(dialog);
    $('[data-view="device"]').append(inspector);
    $('[data-view="links"]').append(document.createElement('div'));
    $('[data-view="project"]').append(toolbar, $('.nl-storage'));
    if(sharing)$('[data-view="project"]').append(sharing);
    $('[data-view="lesson"]').append(lessonLabel, lessonButton);
    const intro = document.createElement('p'); intro.className = 'nl-muted'; intro.textContent = '예제를 열면 현재 작업은 복구 사본으로 보관합니다.'; $('[data-view="lesson"]').prepend(intro);
    $('[data-view="add"]').innerHTML = `<div class="nl-device-gallery">${Object.entries(types).map(([type, label]) => `<button type="button" data-add-choice="${type}">${iconMarkup(type)}<span>${label}</span></button>`).join('')}</div><div class="nl-add-options"><label>장비 종류</label><label>명령 환경</label></div>`;
    $('[data-view="add"] .nl-add-options label').append(addType);
    $('[data-view="add"] .nl-add-options label + label').append(addProfile); $('[data-view="add"]').append(addButton);
    $('[data-view="add"] .nl-add-options').insertAdjacentHTML('beforeend', `<label>물리 포트 수<input class="ojp-input" data-add-count type="number" min="1" max="52" value="1" required></label><label data-add-role-label>스위치 지원 역할<select class="ojp-select" data-add-role><option value="l2">L2 · Ethernet/VLAN 전달</option><option value="l3">L3 · IPv4 라우팅 지원</option></select></label><label>포트 최대 속도<select class="ojp-select" data-add-speed>${speedOptions(1000)}</select></label><label>포트 매체<select class="ojp-select" data-add-media>${mediaOptions('copper')}</select></label>`);
    $('[data-view="add"] .nl-add-options').insertAdjacentHTML('beforeend', `<label>처리 용량 사양<select class="ojp-select" data-add-capacity>${Object.entries(CAPACITY_PRESETS).map(([k,p])=>`<option value="${k}">${p.name}</option>`).join('')}</select></label>`);
    $('[data-view="projects"]').append(projects); projects.hidden = false;
    $('[data-view="help"]').append(help); help.open = true;
    $('[data-view="goal"]').append($('[data-goal]'));
    const actions = document.createElement('div'); actions.className = 'nl-main-actions';
    actions.innerHTML = '<button class="ojp-button" type="button" data-ui-view="project">프로젝트</button>';
    header.append(actions); title.classList.add('nl-project-title'); header.querySelector('[data-project-heading]').append(title);
    title.insertAdjacentHTML('afterend','<button class="ojp-button" type="button" data-ui-view="lesson">예제</button>');
    header.insertBefore($('[data-status]'),actions);
    // Saving remains one click away; other file and storage actions are in the project sheet.
    actions.prepend($('[data-action="save"]'));
    const mapTools = $('.nl-map-panel .nl-section-title > div');
    mapTools.replaceChildren(); mapTools.innerHTML = '<button class="ojp-button" type="button" data-ui-view="add">＋ 장비 추가</button><button class="ojp-button" type="button" data-select-mode aria-pressed="false" title="영역 선택 · Shift/Ctrl/⌘+클릭으로도 여러 장비 선택">여러 선택</button><button class="ojp-button" type="button" data-connect-mode aria-pressed="false">연결</button><button class="ojp-button" type="button" data-action="links" aria-label="케이블 목록과 포트 선택">케이블</button>';
    mapTools.insertAdjacentHTML('beforeend','<button class="ojp-button" type="button" data-ui-view="goal">실습 안내</button>');
    $('[data-view="project"]').insertAdjacentHTML('beforeend','<button class="ojp-button" type="button" data-ui-view="help">명령어 도움말</button>');
    $('.nl-map-hint').textContent = 'Shift+클릭으로 여러 선택 · 선택 도구로 영역 선택 · 드래그로 함께 이동';
    const selection = document.createElement('div'); selection.className = 'nl-selection'; selection.dataset.selection = ''; selection.hidden = true;
    selection.innerHTML = '<span data-selection-label></span><button class="ojp-button" type="button" data-ui-view="device">설정</button><button class="ojp-button" type="button" data-open-terminal>터미널</button><button class="ojp-button" type="button" data-connect-selected>연결</button><button class="ojp-button" type="button" data-clear-selection>해제</button><button class="ojp-button" type="button" data-delete-selected>삭제</button>';
    $('.nl-map-panel').append(selection);
    const dock = $('.nl-bottom'); dock.dataset.dock = ''; dock.hidden = false; dock.dataset.active = 'terminal';
    const dockBar = document.createElement('div'); dockBar.className = 'nl-dock-bar';
    dockBar.innerHTML = '<div class="nl-segmented ojp-tabs" role="group" aria-label="실습 도구"><button type="button" class="ojp-button ojp-button--plain" data-dock-tab="terminal" aria-pressed="true">터미널</button><button type="button" class="ojp-button ojp-button--plain" data-dock-tab="trace" aria-pressed="false">패킷 타임라인</button></div><button type="button" class="ojp-button ojp-button--plain" data-dock-close aria-label="실습 도구 접기">접기 ⌄</button>';
    dock.before(dockBar);
    $('.nl-trace-scroll').tabIndex=0; $('.nl-trace-scroll').setAttribute('aria-label','패킷 타임라인 표');
    async function dockOpen(kind = 'terminal', focus = false) {
        await exitMap();
        dock.hidden = false; dock.dataset.active = kind;
        $('.nl-terminal-panel').hidden = kind !== 'terminal'; $('.nl-trace-panel').hidden = kind !== 'trace';
        root.querySelectorAll('[data-dock-tab]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.dockTab === kind)));
        $('[data-dock-close]').hidden = false;
        if (focus) { if (kind === 'terminal') commandFocus(); else $('.nl-trace-scroll').focus({preventScroll:true}); }
    }
    const titles = {device: '장비 설정', links: '케이블', project: '프로젝트', lesson: '예제 선택', add: '장비 추가', projects: '내 프로젝트', help: '도움말', goal: '실습 안내'};
    async function close() {
        if (!await discard()) return false;
        returning = true; dialog.close(); returning = false; view = ''; section = ''; cancelConnection();
        const target = opener?.isConnected ? opener : $('[data-map] [data-node].is-selected') || $('[data-ui-view="add"]');
        target?.focus({preventScroll: true}); return true;
    }
    async function open(next, focusTarget) {
        if (dialog.open && next !== view && !await discard()) return false;
        if (!dialog.open) opener = focusTarget || document.activeElement;
        view = next; section = ''; $('[data-sheet-notice]').hidden = true;
        root.querySelectorAll('[data-view]').forEach(el => el.hidden = el.dataset.view !== next);
        // Move the single inspector between device and cable tasks; no duplicated controls.
        if (next === 'device' || next === 'links') { $(`[data-view="${next}"]`).append(inspector); renderDevice(next === 'links' ? 'links' : 'device'); }
        $('[data-sheet-title]').textContent = next === 'device' ? getNode()?.name || titles[next] : titles[next];
        if (next === 'help' && $('[data-help-topics]')) { $('[data-help-topics]').hidden = false; $('[data-help-content]').hidden = true; }
        $('[data-ui-back]').hidden = true;
        if (!dialog.open) dialog.showModal();
        $('[data-ui-close]').focus({preventScroll: true});
        return true;
    }
    function selectionChanged() {
        const n = getNode(), ids = getSelection(); selection.hidden = !ids.length;
        $('[data-selection-label]').textContent = ids.length > 1 ? `${ids.length}개 장비 선택` : n ? `${n.name} · ${types[n.type]}` : '';
        selection.querySelectorAll('[data-ui-view], [data-open-terminal], [data-connect-selected]').forEach(el => el.hidden = ids.length !== 1);
        selection.querySelector('[data-clear-selection]').hidden = ids.length < 2;
    }
    function decorate() {
        selectionChanged();
        const panel = $('[data-inspector]'), n = getNode();
        if (!n || panel.querySelector('[data-link-form], [data-link-nodes-form], [data-runtime]')) return;
        const form = panel.querySelector('form'); if (!form) return;
        const previous = section, groups = [];
        function group(key, label, nodes, summary = '') {
            const part = document.createElement('div'); part.dataset.settingPart = key; part.className = 'nl-setting-part';
            part.append(...nodes); form.insertBefore(part, form.querySelector('button[type="submit"]'));
            groups.push({key, label, part, summary});
        }
        const fields = [...form.children];
        group('general', '기본 정보', fields.filter(el => el.tagName === 'LABEL'), `${n.name} · ${types[n.type]}`);
        fields.filter(el => el.tagName === 'FIELDSET').forEach((el, i) => group(`port-${i}`, el.querySelector('legend')?.textContent || `포트 ${i + 1}`, [el], n.interfaces[i]?.address || '주소 없음'));
        fields.filter(el => el.tagName === 'DETAILS').forEach((el, i) => {
            if(el.hasAttribute('data-operations')){el.open=true;group('operations','운영과 서비스',[el]);return;}
            if (el.hasAttribute('data-capacity') || el.hasAttribute('data-capacity-tables') || el.hasAttribute('data-loadtest')) { el.open=true; group(el.hasAttribute('data-loadtest')?'loadtest':el.hasAttribute('data-capacity-tables')?'capacity-tables':'capacity',el.querySelector('summary').textContent,[el]);return; }
            if (el.hasAttribute('data-hardware') || el.hasAttribute('data-capabilities')) { el.open = true; group(el.hasAttribute('data-hardware') ? 'hardware' : 'capabilities', el.querySelector('summary').textContent, [el]); return; }
            if (el.hasAttribute('data-ipv6')) { el.open = true; group('ipv6', 'IPv6 주소와 경로', [el]); return; }
            const children = [...el.children].filter(child => child.tagName !== 'SUMMARY');
            for (const [key, label] of [['routes', '정적 경로'], ['http', '웹 서비스'], ['dns', 'DNS 서비스'], ['dhcp', 'DHCP 서비스']]) {
                const nodes = children.filter(child => { const name = child.querySelector('[name]')?.name || ''; return key === 'routes' ? name === 'routes' : name.startsWith(`${key}-`); });
                if (nodes.length) group(key, label, nodes);
            }
            el.remove();
        });
        const extras = [...panel.children].filter(el => el !== form && el.tagName !== 'H3');
        // Profile changes and removal are deliberately one level deeper.
        group('management', '명령 환경과 장비 관리', extras, 'CLI 프로필 · 장비 삭제');
        const home = document.createElement('div'); home.className = 'nl-setting-home'; home.dataset.settingHome = '';
        const ports = groups.filter(g => g.key.startsWith('port-')), paged = ports.length > 8;
        const row = g => `<button class="ojp-button" type="button" data-setting="${g.key}"><span><strong>${escapeText(g.label)}</strong>${g.summary ? `<small>${escapeText(g.summary)}</small>` : ''}</span><span aria-hidden="true">›</span></button>`;
        home.innerHTML = `<div class="nl-device-overview">${iconMarkup(n)}<div><strong>${escapeText(n.name)}</strong><span>${escapeText(types[n.type])} · ${escapeText(n.profile)}${n.type === 'switch' ? ` · ${n.hardware.role.toUpperCase()} 지원` : ''}</span></div></div><div class="nl-settings-list">${groups.filter(g => !paged || !g.key.startsWith('port-')).map(row).join('')}${paged ? row({key:'ports', label:`포트 설정 · ${ports.length}개`, summary:'이름 검색 · 8개씩 보기'}) : ''}</div><div class="nl-device-quick"><button class="ojp-button" type="button" data-open-terminal>터미널 열기</button><button class="ojp-button" type="button" data-connect-selected>케이블 연결</button><button class="ojp-button" type="button" data-device-state>실행 상태</button></div>`;
        const portMenu = document.createElement('div'); portMenu.dataset.portMenu = ''; portMenu.hidden = true;
        portMenu.innerHTML = '<label>포트 검색<input class="ojp-input" data-port-search type="search" placeholder="포트 이름 또는 주소"></label><div class="nl-settings-list" data-port-list></div><div class="nl-port-pages"><button class="ojp-button" type="button" data-port-page="-1">이전</button><span data-port-page-label></span><button class="ojp-button" type="button" data-port-page="1">다음</button></div>';
        let portPage = 0;
        function renderPortMenu() { const query = portMenu.querySelector('input').value.toLowerCase(), list = ports.filter(g => `${g.label} ${g.summary}`.toLowerCase().includes(query)), pages = Math.max(1, Math.ceil(list.length / 8)); portPage = Math.min(portPage, pages - 1); portMenu.querySelector('[data-port-list]').innerHTML = list.slice(portPage * 8, (portPage + 1) * 8).map(row).join('') || '<p>일치하는 포트가 없습니다.</p>'; portMenu.querySelector('[data-port-page-label]').textContent = `${portPage + 1} / ${pages}`; portMenu.querySelector('[data-port-page="-1"]').disabled = portPage === 0; portMenu.querySelector('[data-port-page="1"]').disabled = portPage >= pages - 1; }
        portMenu.addEventListener('input', () => { portPage = 0; renderPortMenu(); });
        portMenu.addEventListener('click', event => { const b = event.target.closest('button'); if (b?.hasAttribute('data-port-page')) { portPage += Number(b.dataset.portPage); renderPortMenu(); } else if (b?.hasAttribute('data-setting')) step(b.dataset.setting); });
        panel.prepend(portMenu);
        panel.prepend(home); panel.querySelector(':scope > h3')?.remove();
        function step(key) {
            section = key; const match = groups.find(g => g.key === key);
            home.hidden = !!match || key === 'ports'; form.hidden = !match; portMenu.hidden = key !== 'ports'; if (key === 'ports') renderPortMenu();
            groups.forEach(g => { g.part.hidden = g !== match; if(g.key==='loadtest')g.part.querySelectorAll('input').forEach(input=>input.disabled=g!==match); });
            const submit = form.querySelector('button[type="submit"]'); submit.hidden = !match || ['management', 'capabilities', 'loadtest', 'operations'].includes(key);
            $('[data-ui-back]').hidden = !match && key !== 'ports';
            $('[data-sheet-title]').textContent = key === 'ports' ? '포트 선택' : match ? match.label : n.name;
            $('.nl-sheet-body').scrollTop = 0;
        }
        home.addEventListener('click', event => { const b = event.target.closest('[data-setting]'); if (b) step(b.dataset.setting); });
        panel._step = step; step(previous);
        form.addEventListener('invalid', event => {
            const part = event.target.closest('[data-setting-part]'); if (part) { step(part.dataset.settingPart); event.target.focus(); }
        }, true);
    }
    function escapeText(value) { const s = document.createElement('span'); s.textContent = value; return s.innerHTML; }
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    dialog.addEventListener('close', () => { if (!returning) { view = ''; section = ''; } });
    // Backdrop dismissal only starts and ends outside the sheet.
    let backdrop = false;
    dialog.addEventListener('pointerdown', event => { backdrop = event.target === dialog && outside(event); });
    dialog.addEventListener('pointerup', event => { if (backdrop && event.target === dialog && outside(event)) close(); backdrop = false; });
    function outside(event) { const r = dialog.getBoundingClientRect(); return event.clientX < r.left || event.clientX > r.right || event.clientY < r.top || event.clientY > r.bottom; }
    root.addEventListener('click', async event => {
        const b = event.target.closest('button'); if (!b) return;
        if (b.hasAttribute('data-ui-view')) { await open(b.dataset.uiView, b); if (b.dataset.uiView === 'projects') $('[data-action="projects"]').click(); }
        else if (b.hasAttribute('data-ui-close')) await close();
        else if (b.hasAttribute('data-ui-back')) { if (await discard(false)) { const back = section.startsWith('port-') && getNode()?.interfaces.length > 8 ? 'ports' : ''; section = back; if (view === 'help') { $('[data-help-topics]').hidden = false; $('[data-help-content]').hidden = true; $('[data-ui-back]').hidden = true; $('[data-sheet-title]').textContent = '도움말'; } else if ($('[data-runtime]')) renderDevice('device'); else $('[data-inspector]')._step?.(back); } }
        else if (b.hasAttribute('data-dock-tab')) dockOpen(b.dataset.dockTab, true);
        else if (b.hasAttribute('data-dock-close')) { dock.hidden = true; $('[data-dock-close]').hidden = true; root.querySelectorAll('[data-dock-tab]').forEach(el => el.setAttribute('aria-pressed', 'false')); }
        else if (b.hasAttribute('data-open-terminal')) { if (!dialog.open || await close()) dockOpen('terminal', true); }
        else if (b.hasAttribute('data-device-state')) { if (!await discard()) return; section = ''; renderDevice('state'); $('[data-ui-back]').hidden = false; $('[data-sheet-title]').textContent = '실행 상태'; }
        else if (b.hasAttribute('data-add-choice')) { addType.value = b.dataset.addChoice; updateAddChoices(true); addProfile.focus(); }
    });
    function updateAddChoices(reset = false) {
        const type = addType.value, allowed = type === 'pc' || type === 'server' ? ['linux', 'windows'] : type === 'router' || type === 'switch' ? ['linux', 'ios'] : type === 'firewall' ? ['linux', 'fortios'] : ['linux'];
        $('[data-add-role-label]').hidden = type !== 'switch';
        if (reset) { $('[data-add-count]').value = ['hub','switch'].includes(type) ? 6 : ['router','firewall'].includes(type) ? 3 : 1; $('[data-add-role]').value = 'l2'; $('[data-add-capacity]').value='basic'; $('[data-add-speed]').value = '1000'; $('[data-add-media]').value = 'copper'; }
        for (const opt of addProfile.options) opt.disabled = opt.value !== 'auto' && !allowed.includes(opt.value);
        if (addProfile.selectedOptions[0]?.disabled) addProfile.value = 'auto';
        root.querySelectorAll('[data-add-choice]').forEach(b => b.setAttribute('aria-pressed', String(b.dataset.addChoice === type)));
    }
    addType.addEventListener('change', () => updateAddChoices(true));
    function notice(message, error = false) { if (!dialog.open) return; const el = $('[data-sheet-notice]'); el.textContent = message; el.hidden = false; el.classList.toggle('is-error', error); }
    function setHelp(topics) {
        const pre = $('[data-help-text]'), limits = pre.nextElementSibling;
        const menu = document.createElement('div'); menu.className = 'nl-settings-list'; menu.dataset.helpTopics = '';
        const content = document.createElement('div'); content.dataset.helpContent = ''; content.hidden = true; content.append(pre, limits); help.append(menu, content);
        topics.forEach(topic => { const button = Object.assign(document.createElement('button'),{className:'ojp-button'}); button.type = 'button'; button.textContent = topic.title; menu.append(button); button.addEventListener('click', () => { menu.hidden = true; content.hidden = false; pre.textContent = topic.text; limits.hidden = !topic.limits; $('[data-sheet-title]').textContent = topic.title; $('[data-ui-back]').hidden = false; }); });
    }
    return {open, close, decorate, dockOpen, selectionChanged, notice, setHelp, resetSection: () => { section = ''; }, get view() { return view; }, get isOpen() { return dialog.open; }, updateAddChoices};
}

