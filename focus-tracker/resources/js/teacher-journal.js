'use strict';
window.FocusJournal = (() => {
    function node(tag, text) {
        const el = document.createElement(tag);
        if (text) el.textContent = text;
        return el;
    }
    function command(parent, name, fn) {
        const button = node('button', name);
        button.type = 'button'; button.className = 'ojp-button ojp-button--small';
        parent.append(button); button.addEventListener('click', fn);
        return button;
    }
    function button(parent, name, api, activity, student, mode, studentName) {
        const opener = command(parent, name, () => open(opener, name, api, activity, Number(student), mode, studentName));
        opener.setAttribute('aria-haspopup', 'dialog');
    }
    function open(opener, name, api, activity, student, mode, studentName) {
        const dialog = node('dialog'), title = node('h2', name), body = node('div'), status = node('p'), tools = node('div');
        dialog.className = 'ftk-journal'; dialog.setAttribute('aria-label', name);
        status.setAttribute('role', 'status'); tools.className = 'ftk-journal-tools';
        const cancel = () => {
            if (busy) return;
            if (!dirty || discard.hidden === false) dialog.close();
            else { discard.hidden = false; status.textContent = '저장하지 않은 변경이 있습니다.'; }
        };
        let state, dirty = false, busy = false, editor;
        dialog.append(title, node('p', [activity.name, studentName, '교사 전용'].filter(Boolean).join(' · ')), body, tools, status);
        command(dialog, '닫기', cancel);
        const discard = command(dialog, '변경 버리고 닫기', () => dialog.close()); discard.hidden = true;
        dialog.addEventListener('cancel', event => { event.preventDefault(); cancel(); });
        dialog.addEventListener('close', () => { dialog.remove(); opener.focus(); });
        opener.closest('.ftk-console').append(dialog); dialog.showModal();
        const submit = (action, extra = {}) => api('/activities/' + activity.id + '/teacher-journal', 'POST',
            { action, student, revision: state?.revision, scope: state?.scope, source: state?.source, direction: state?.direction, ...extra });
        async function run(work, progress = '확인 중…') {
            if (busy) return;
            busy = true; body.inert = tools.inert = true; body.setAttribute('aria-busy','true'); status.textContent = progress;
            try { await work(); } catch (e) { status.textContent = e.message; }
            finally { busy = false; body.inert = tools.inert = false; body.setAttribute('aria-busy','false'); }
        }
        function field(label, element) { const wrap = node('label', label); wrap.append(element); body.append(wrap); return element; }
        function action(label, fn, disabled = false) { const b = command(tools, label, () => run(fn)); b.disabled = disabled; return b; }
        function changed() {
            dirty = true; discard.hidden = true; status.textContent = '저장하지 않은 변경';
            tools.querySelectorAll('[data-clean]').forEach(b => { b.disabled = true; });
        }
        function render(data) {
            state = data; body.replaceChildren(); tools.replaceChildren(); dirty = false; discard.hidden = true;
            if (mode === 'settings') {
                const check = (label, value) => { const el = node('input'); el.type = 'checkbox'; el.checked = value; return field(label, el); };
                const prepare = check('마감 시 특기사항 초안 준비', data.settings.prepare);
                const pages = check('관측된 페이지와 시간', data.settings.sources.includes('pages'));
                const actions = check('기록된 실행·제출', data.settings.sources.includes('actions'));
                const dir = field('작성 방향', node('select'));
                for (const [key, text] of [['pages','페이지 기록 먼저'],['actions','동작 기록 먼저']]) dir.add(new Option(text, key));
                dir.value = data.settings.direction;
                action('설정 저장', async () => render(await submit('settings', {settings: {prepare: prepare.checked,
                    sources: [pages.checked && 'pages', actions.checked && 'actions'].filter(Boolean), direction: dir.value}})));
                status.textContent = '설정 변경은 기존 문장을 덮어쓰지 않습니다.';
                return;
            }
            const note = mode === 'note';
            if (note) body.append(node('p', data.evidence || '선택한 관측 근거가 없습니다.'));
            editor = field(note ? '특기사항 문장' : '활동 결과와 교사 기록', node('textarea'));
            editor.rows = 7; editor.value = data.text;
            editor.disabled = note && (!data.source || !data.closed);
            action('활동 근거로 초안 채우기', async () => {
                const result = await submit('draft');
                if (state.revision !== result.revision || state.scope !== result.scope) throw Error('저장본이 변경되었습니다. 다시 열어 주세요.');
                state = result; editor.value = result.draft; changed();
            }, editor.disabled);
            action(note ? '특기사항 저장' : '보고서 저장', async () => render(await submit('save', {text: editor.value})), editor.disabled);
            if (note) {
                action(data.approved ? '승인 회수' : '교사 승인', async () => render(await submit(data.approved ? 'withdraw' : 'approve')),
                    !data.revision || data.stale || !data.closed).dataset.clean = '';
                action(data.included ? '보고서에서 제외' : '그룹 보고서에 포함', async () => render(await submit(data.included ? 'exclude' : 'include')),
                    !data.approved || data.stale).dataset.clean = '';
                status.textContent = data.stale ? '관측 근거 변경 · 재검토 필요 · 보고서 제외' : !data.closed ? '마감 전' :
                    [data.approved ? '승인됨' : '미승인', data.included ? '보고서 포함' : '보고서 제외'].join(' · ');
            } else {
                body.append(node('h3', '포함한 학생별 특기사항'), node('pre', data.included.join('\n') || '포함한 기록 없음'));
                action('저장본 내려받기', async () => {
                    const result = await submit('download');
                    if (result.revision !== state.revision) throw Error('저장본이 변경되었습니다. 다시 열어 주세요.');
                    const url = URL.createObjectURL(new Blob([result.download], {type:'text/plain;charset=utf-8'}));
                    const link = node('a'); link.href = url; link.download = '집중도-배포-' + activity.id + '.txt'; link.click();
                    setTimeout(() => URL.revokeObjectURL(url), 1000); render(result);
                }, !data.text).dataset.clean = '';
                status.textContent = data.text ? '서버 저장본' : '저장된 보고서 없음';
            }
        }
        body.addEventListener('input', changed);
        run(async () => render(await submit('open')), '교사 기록을 불러오는 중…');
    }
    return {button};
})();
