'use strict';
window.FocusWorkspace = (() => {
    function mount(root, {request, config, hideReports, showScores, showReceipts, loadActivities, notify, parseProblems, iso, windowLabel, contextLabel}) {
        const field = key => root.querySelector('[data-field="'+key+'"]');
        const action = key => root.querySelector('[data-action="'+key+'"]');
        const form = field('create-form'), dialog = field('deploy-dialog'), opener = action('open-deploy');
        const targets = root.querySelector('[data-target-pages="create"]');
        const weights = ['focus','selfreg','activity'];
        const initial = new URLSearchParams(window.location.search);
        let ref = initial.get('design') || 'primary', scoped = false, assignmentTicket = 0, assignmentKey = '', assignments = [], designEpoch = 0;
        const listUrl = new URL(window.location.href);
        for (const key of ['design','view','activity']) listUrl.searchParams.delete(key);
        action('activity-list').href = listUrl.href;
        let receiptView = false;
        const picker = field('assignment'), refresh = action('refresh-status');
        const wide = field('wide'), widthKey = 'focus-tracker.teacher.wide';
        try { wide.checked = window.localStorage.getItem(widthKey) === '1'; } catch (_) {}
        function width() { root.dataset.width = wide.checked ? 'wide' : 'standard'; }
        width();
        wide.addEventListener('change',()=>{width(); try { window.localStorage.setItem(widthKey,wide.checked?'1':'0'); } catch (_) {}});
        async function refreshDesigns() {
            const list = field('shared-observations');
            if (!list) return;
            try {
                const response = await request('/observation-design?list=1');
                list.replaceChildren();
                for (const item of response.designs) {
                    const row = document.createElement('li'), link = document.createElement('a');
                    const url = new URL(listUrl);
                    url.searchParams.set('design', item.ref);
                    url.searchParams.set('view', 'review');
                    link.href = url.href; link.textContent = item.name;
                    const download = document.createElement('button');
                    download.className = 'ojp-button ojp-button--plain';
                    download.type = 'button'; download.textContent = '평가 다운로드';
                    download.dataset.ojShareKind = 'focus-tracker'; download.dataset.ojShareRef = item.ref;
                    row.append(link); if (window.OJAssessmentShare) row.append(' ',download); list.append(row);
                }
                if (!response.designs.length) { const row=document.createElement('li'); row.textContent='저장한 관찰 설계가 없습니다.'; list.append(row); }
            } catch (error) { notify(error.message, 'error'); }
        }
        let design = null, selected = null, loaded = false, loading = null, saving = false, sending = false, pending = null, view = 'list';
        root.addEventListener('click',event=>{
            const host=root.querySelector('[data-focus-participation]');
            if(host?.__ojpParticipationSettings?.isDirty()&&!host.contains(event.target)){event.preventDefault();event.stopImmediatePropagation();notify('참여 규칙을 먼저 저장한 뒤 다른 작업을 선택하세요.','error');}
        },true);
        function useRef(value) {
            if (ref === value) return;
            ++designEpoch; ref=value; design=null; loaded=false; loading=null; fill(null);
        }
        function selectActivity(activity) {
            scoped=true; useRef(activity.designRef || null); selected=activity;
        }
        function locationTitle() {
            const leaf = field('stage').querySelector('[aria-current="step"]')?.textContent || '';
            const editing = ['criteria','design','review','deploy'].includes(view) && ref;
            field('current-title').textContent = view === 'list' ? '관찰 목록' : (editing && design?.scope?.name) || selected?.name || design?.scope?.name || (scoped ? '관찰 설계' : '관찰 목록');
            field('crumb-divider').hidden = action('activity-list').hidden = view === 'list';
            const crumb = field('current-stage'); crumb.hidden = view === 'list';
            crumb.textContent = view==='overview' ? '활동 개요' : leaf;
        }
        function updateUrl() {
            const url = new URL(listUrl);
            if (scoped) {
                if (ref) url.searchParams.set('design',ref);
                if (selected) url.searchParams.set('activity',String(selected.id));
                url.searchParams.set('view',view);
            }
            window.history.replaceState(null,'',url);
        }
        function options() {
            const choice=field('assignment-choice');
            choice.hidden = !assignments.length || (selected && assignments.length===1);
            choice.open = !choice.hidden && !selected;
            field('assignment-context').textContent=selected ? contextLabel(selected)+' · '+windowLabel(selected)
                : assignments.length ? '연결된 배정을 선택하세요.' : '연결된 배정 없음';
            picker.replaceChildren();
            if (!selected) picker.add(new Option(assignments.length ? '배정을 선택하세요' : '연결된 배정 없음',''));
            for (const a of assignments) picker.add(new Option(contextLabel(a)+' · '+windowLabel(a)+' · #'+a.id,String(a.id)));
            picker.value=selected ? String(selected.id) : '';
            picker.disabled=!assignments.length;
        }
        async function syncAssignments() {
            field('assignment-bar').hidden=!scoped;
            refresh.hidden=!(['roster','receipts'].includes(view) && selected);
            if (!scoped) { assignmentKey=''; ++assignmentTicket; assignments=[]; picker.replaceChildren(); return; }
            const key=ref || 'activity:'+selected.id;
            if (assignmentKey===key) { options(); return; }
            assignmentKey=key; const ticket=++assignmentTicket;
            assignments=selected ? [selected] : []; options();
            if (!ref) return;
            try {
                const rows=await request('/activities?design_ref='+encodeURIComponent(ref));
                if (ticket !== assignmentTicket) return;
                assignments=rows;
                if (selected && !rows.some(a=>a.id===selected.id)) { await stage('list'); notify('이 배정을 더 이상 열 수 없습니다.','error'); return; }
                if (!selected && rows.length===1) {
                    selectActivity(rows[0]); updateUrl();
                    if (['deploy','roster','receipts','report'].includes(view)) return stage(view);
                }
                options();
            } catch(e) {
                if (ticket !== assignmentTicket) return;
                assignmentKey=''; picker.replaceChildren(new Option('배정 조회 실패','')); picker.disabled=true; notify(e.message,'error');
            }
        }
        picker.addEventListener('change',()=>{
            const choice=assignments.find(a=>String(a.id)===picker.value);
            if (!choice || saving || sending) return;
            selectActivity(choice);
            if (view==='overview') overview(choice);
            else stage(view);
        });
        refresh.addEventListener('click',async()=>{
            if (!selected || !['roster','receipts'].includes(view) || refresh.disabled) return;
            refresh.disabled=true;
            try { await (receiptView ? showReceipts : showScores)(selected,true); }
            finally { refresh.disabled=false; }
        });
        function navigate(next) {
            view = next; hideReports(); field('edit-panel').hidden = true;
            field('list-panel').hidden = !(next === 'list' || (!scoped && ['receipts','roster','report'].includes(next)));
            if (field('designs-list')) field('designs-list').hidden = next !== 'list';
            field('list-heading').textContent = next === 'report' ? '보고서를 열 관찰 활동' : ['roster','receipts'].includes(next) ? '현황을 열 관찰 활동' : '배포한 관찰 활동';
            field('design-panel').hidden = !['criteria','design'].includes(next);
            field('design-heading').textContent = next === 'criteria' ? '평가 기준 · 관찰 지표' : '관찰 설계 · 관찰 범위';
            field('scope-fields').hidden = next !== 'design';
            field('criteria-fields').hidden = next !== 'criteria';
            field('review-panel').hidden = !['review','deploy'].includes(next);
            field('report-panel').hidden = next !== 'report' || !selected;
            field('overview-panel').hidden = next !== 'overview';
            for (const step of field('stage').querySelectorAll('[data-stage]')) {
                if (step.dataset.stage === (next === 'overview' ? 'list' : next)) step.setAttribute('aria-current','step');
                else step.removeAttribute('aria-current');
            }
            const deployStep=field('stage').querySelector('[data-stage="deploy"]');
            if (deployStep) { deployStep.disabled=scoped && !ref; deployStep.title=deployStep.disabled ? '작업본 연결이 없는 이전 배정입니다.' : ''; }
            updateUrl(); locationTitle(); syncAssignments(); syncWorkflow(next);
        }
        function syncWorkflow(next) {
            syncParticipation(next);
            if(!config.workflowAvailable||!window.FocusAssessmentWorkspace)return;
            let host=root.querySelector('[data-native-workflow]');
            if(!host){host=document.createElement('section');host.dataset.nativeWorkflow='';host.setAttribute('aria-label','관찰 근거 루브릭·문서·공개');field('scores-panel').before(host);}
            const key=selected?String(selected.id):(ref&&design?'focus.design:'+ref:null);
            if(!key||!['roster','report','review'].includes(next)){window.FocusAssessmentWorkspace.close(host);return;}
            window.FocusAssessmentWorkspace.open(host,{context:{source:'focus-tracker',evaluation:key,assignment:key},step:next==='review'?'definition':next==='report'?'report':'grading',resultUrl:config.workflowResultUrl,
                transport:command=>request('/workflow/'+encodeURIComponent(key),'POST',{command})});
        }
        function syncParticipation(next) {
            let host=root.querySelector('[data-focus-participation]');
            if(!host){host=document.createElement('section');host.className='ojp-workspace__section';host.dataset.focusParticipation='';field('scores-panel').before(host);}
            const assets=document.querySelector('[data-ftk-participation-assets]');
            const monitor=selected?.participationManaged&&['roster','receipts'].includes(next);
            const settings=!selected&&ref&&design&&['review','deploy'].includes(next);
            host.hidden=!monitor&&!settings;
            if(host.hidden){host.__ojpParticipationSettings?.destroy();host.__ojpParticipationMonitor?.destroy();delete host.dataset.scope;return;}
            if(host.hidden||!assets||!window.OJP?.participation)return;
            const scope=monitor?{source:'focus-tracker',assignment:`activity:${selected.id}`,deployment:`activity:${selected.id}`}:{source:'focus-tracker',assignment:`design:${ref}`,deployment:'draft'};
            const key=JSON.stringify([scope,monitor]);if(host.dataset.scope===key)return;
            host.__ojpParticipationSettings?.destroy();host.__ojpParticipationMonitor?.destroy();
            host.replaceChildren();const options={...JSON.parse(assets.textContent),scope};
            if(monitor)window.OJP.participation.mountMonitor(host,options);else window.OJP.participation.mountSettings(host,options);
            host.dataset.scope=key;
        }
        function fill(scope) {
            field('name').value = scope?.name || '';
            field('problem-ids').value = (scope?.problem_ids || []).join(', ');
            targets.innerHTML = window.FocusObservation.picker(scope?.target_pages || []);
            weights.forEach(k => { field('weight-'+k).value = scope?.['weight_'+k] ?? ''; });
        }
        function version() { return design ? '내 작업본 v'+design.version : '새 작업본'; }
        function lockDesign(locked) {
            form.inert = locked;
            form.setAttribute('aria-busy', String(locked));
            for (const control of form.querySelectorAll('input, textarea, button')) control.disabled = locked;
        }
        async function loadDesign() {
            if (loaded) return;
            if (loading) return loading;
            lockDesign(true); field('design-version').textContent = '불러오는 중…';
            const requestedRef=ref, epoch=designEpoch;
            loading = (async () => {
                try {
                    const result = await request('/observation-design'+(requestedRef === 'primary' ? '' : '?design_ref='+encodeURIComponent(requestedRef)));
                    if (epoch!==designEpoch) return;
                    design = result.design;
                    fill(design?.scope); loaded = true;
                    field('design-version').textContent = version(); locationTitle();
                } catch (e) { if (epoch===designEpoch) {field('design-version').textContent = '작업본을 열지 못했습니다.'; notify(e.message,'error');} }
                finally { if (epoch===designEpoch) {loading = null; lockDesign(!loaded);} }
            })();
            return loading;
        }
        function summary(el, pairs) {
            el.replaceChildren();
            pairs.forEach(([label,value]) => {
                const dt = document.createElement('dt'), dd = document.createElement('dd');
                dt.textContent = label; dd.textContent = value;
                el.append(dt,dd);
            });
        }
        function scopeRows(problems, pages, signals) {
            return [['대상 문제', problems?.length ? problems.join(', ') : '모든 문제'],
                ['목표 페이지',pages.length ? pages.join(', ') : '지정하지 않음'],
                ['화면 활성 / 복귀 / 입력·제출 가중치',signals.join(' / ')]];
        }
        function activityScope(activity) {
            return [['배포 대상',contextLabel(activity)],['설계 버전',activity.designVersion ? 'v'+activity.designVersion : '이전 일정'],['관찰 기간',windowLabel(activity)],
                ...scopeRows(activity.problemIds,(activity.targetPages || []).map(p=>p.path),
                    [activity.weightFocus,activity.weightSelfreg,activity.weightActivity])];
        }
        function overview(activity) {
            selectActivity(activity); navigate('overview');
            summary(field('overview-scope'), activityScope(activity));
            const receipts = action('overview-receipts');
            receipts.disabled = !Number.isSafeInteger(activity.participantCount);
            receipts.textContent = receipts.disabled ? '참여 인원 확인 불가' : '참여 기록 '+activity.participantCount+'명';
            root.querySelector('#ftk-overview-title').focus();
        }
        function roster(activity, receipts=false) {
            selectActivity(activity); receiptView=receipts;
            navigate(receipts ? 'receipts' : 'roster');
            summary(field('roster-scope'), activityScope(activity));
            const tools = field('roster-tools'); tools.replaceChildren();
            if (window.OJAssessmentShare && config.teacherJournal) {
                const download = document.createElement('button');
                download.className = 'ojp-button ojp-button--plain';
                download.type = 'button'; download.textContent = '평가 다운로드';
                download.dataset.ojShareKind = 'focus-tracker'; download.dataset.ojShareRef = 'activity:'+activity.id;
                tools.append(download);
            }
            if (config.teacherJournal) {
                window.FocusJournal.button(tools,'배포 보고서',request,activity,0,'report');
                window.FocusJournal.button(tools,'세부 설정',request,activity,0,'settings');
            }
        }
        function report(activity) {
            selectActivity(activity); navigate('report');
            field('report-title').textContent = activity.name+' · '+contextLabel(activity);
            summary(field('report-scope'), [['관찰 기간',windowLabel(activity)],['참여 기록',
                Number.isSafeInteger(activity.participantCount) ? activity.participantCount+'명' : '인원 확인 필요']]);
            const tools = field('report-tools'); tools.replaceChildren();
            window.FocusJournal.button(tools,'교사 전용 배포 보고서',request,activity,0,'report');
            window.FocusJournal.button(tools,'세부 설정',request,activity,0,'settings');
        }
        async function stage(next) {
            if (saving || sending) return;
            if(root.querySelector('[data-focus-participation]')?.__ojpParticipationSettings?.isDirty()){notify('참여 규칙을 먼저 저장한 뒤 다른 단계를 선택하세요.','error');return;}
            if (next === 'list') {
                selected=null; scoped=false; receiptView=false; useRef('primary');
                window.history.replaceState(null,'',listUrl);
            }
            if (['design','criteria','review','deploy'].includes(next)) scoped=true;
            if (next === 'receipts' && selected) return showReceipts(selected);
            if (next === 'roster' && selected) return showScores(selected);
            if (next === 'report' && selected) return report(selected);
            navigate(next);
            if (['list','receipts','roster','report'].includes(next)) { if (!scoped) {loadActivities(true); if(next==='list') refreshDesigns();} return; }
            if (selected && !ref) {
                field('design-panel').hidden=true; field('review-panel').hidden=false;
                field('review-heading').textContent='배포 당시 관찰 설계';
                field('review-version').textContent='원본 작업본 연결이 없는 배정입니다.';
                summary(field('review-summary'),activityScope(selected)); opener.hidden=true; return;
            }
            opener.hidden=false;
            if (['review','deploy'].includes(next)) {
                field('review-heading').textContent = next === 'review' ? '검토 · 저장된 관찰 설계' : '배포 · 관찰 일정';
                field('review-version').textContent = '불러오는 중…'; opener.disabled = true;
                field('review-summary').replaceChildren();
            }
            await loadDesign();
            syncWorkflow(next);
            if (view !== next || !['review','deploy'].includes(next)) return;
            const scope = design?.scope;
            opener.disabled = !loaded || !scope;
            opener.textContent = selected ? '같은 설계로 추가 배포' : '그룹 배포';
            field('review-version').textContent = !loaded ? '작업본을 열지 못했습니다.' : scope ? scope.name+' · '+version() : '활동 설계에서 관찰 작업본을 먼저 저장해 주세요.';
            if (selected && next==='deploy') summary(field('review-summary'),activityScope(selected));
            else if (scope) summary(field('review-summary'),scopeRows(scope.problem_ids,scope.target_pages,weights.map(k=>scope['weight_'+k])));
        }
        function openDeploy() {
            if (!design || !loaded || dialog.open) return;
            navigate('deploy');
            field('review-heading').textContent = '배포 · 관찰 일정';
            reviewStep(false); field('deploy-design').textContent = design.scope.name+' · '+version();
            dialog.showModal(); field('context').focus();
        }
        let reviewRequest = 0;
        function reviewStep(confirm) {
            ++reviewRequest; field('deploy-inputs').inert = false; action('review-deploy').disabled = false;
            field('deploy-inputs').hidden = confirm; field('deploy-summary').hidden = !confirm;
            action('review-deploy').hidden = confirm;
            action('back-deploy').hidden = action('confirm-deploy').hidden = !confirm;
            field('deploy-error').textContent = '';
            if (!confirm) pending = null;
        }
        async function save(open) {
            if (!loaded || saving || dialog.open) return;
            const name = field('name');
            if (!name.reportValidity()) return;
            const payload = {revision:design?.revision || '', name:name.value.trim(), target_pages:window.FocusObservation.read(targets)};
            try {
                payload.problem_ids = parseProblems(field('problem-ids').value);
                for (const k of weights) {
                    const input = field('weight-'+k);
                    if (!input.reportValidity()) return;
                    if (input.value !== '') payload['weight_'+k] = Number(input.value);
                }
                saving = true; lockDesign(true);
                if (ref !== 'primary') payload.design_ref = ref;
                design = (await request('/observation-design','POST',payload)).design;
                locationTitle();
                fill(design.scope); field('design-version').textContent = version()+' · 저장됨';
                if (open) { saving = false; await stage('review'); }
            } catch (e) {
                if (e.status === 409) loaded = false;
                notify(e.message,'error');
            } finally { lockDesign(!loaded); saving = false; }
        }
        async function review() {
            const group = field('context'), start = field('starts-at'), end = field('ends-at');
            const ticket = ++reviewRequest;
            try {
                if (![group,start,end].every(input=>input.reportValidity())) return;
                const startsAt = iso(start.value), endsAt = iso(end.value);
                if (Date.parse(endsAt) <= Date.parse(startsAt)) throw Error('종료 시각은 시작 시각보다 뒤여야 합니다.');
                if (!group.value.startsWith('group:')) throw Error('대상 그룹을 선택해 주세요.');
                const groupName = group.selectedOptions[0].textContent;
                const scope = design.scope;
                const groupId = group.value.slice(6);
                field('deploy-inputs').inert = true; action('review-deploy').disabled = true;
                field('deploy-error').textContent = '그룹 명단 확인 중…';
                const preview = await request('/contexts?scope=review&context_id='+encodeURIComponent(groupId));
                if (ticket !== reviewRequest || !dialog.open) return;
                if (!Number.isSafeInteger(preview.learnerCount) || preview.learnerCount < 0) throw Error('그룹 인원을 확인할 수 없습니다.');
                summary(field('deploy-summary'), [['대상 그룹',groupName],['현재 인원',preview.learnerCount+'명'],['관찰 기간',windowLabel({startsAt, endsAt})],
                    ['배포 방식',field('assessment-mode')?.checked?'공통 루브릭 평가':'일반 관찰'],
                    ...scopeRows(scope.problem_ids,scope.target_pages,weights.map(k=>scope['weight_'+k]))]);
                pending = {design_revision:design.revision, ...(ref === 'primary' ? {} : {design_ref:ref}), context_type:'group', context_id:groupId,
                    starts_at:startsAt, ends_at:endsAt, assessment_mode:!!field('assessment-mode')?.checked};
                reviewStep(true); action('back-deploy').focus();
            } catch (e) { if (ticket === reviewRequest) field('deploy-error').textContent = e.message; }
            finally { if (ticket === reviewRequest) { field('deploy-inputs').inert = false; action('review-deploy').disabled = false; } }
        }
        async function deploy() {
            if (!pending || sending) return;
            if(root.querySelector('[data-focus-participation]')?.__ojpParticipationSettings?.isDirty()){field('deploy-error').textContent='참여 규칙을 먼저 저장한 뒤 배포하세요.';return;}
            sending = true; dialog.setAttribute('aria-busy','true');
            const buttons = ['cancel-deploy','back-deploy','confirm-deploy'].map(action);
            buttons.forEach(b=>{ b.disabled = true; });
            try {
                const activity = await request('/activities','POST',pending);
                activity.contextLabel = field('context').selectedOptions[0].textContent;
                dialog.close(); reviewStep(false);
                field('context').value = field('starts-at').value = field('ends-at').value = '';
                assignmentKey=''; showReceipts(activity); notify('관찰 활동을 배포했습니다.','success');
            } catch (e) {
                field('deploy-error').textContent = e.message;
                if (e.status === 409) { loaded = false; dialog.close(); sending=false; stage('list'); notify(e.message,'error'); }
            } finally { sending = false; dialog.removeAttribute('aria-busy'); buttons.forEach(b=>{ b.disabled = false; }); }
        }
        field('stage').addEventListener('click',event=>{const button=event.target.closest('button[data-stage]'); if (button) stage(button.dataset.stage);});
        action('overview-receipts').addEventListener('click',()=>showReceipts(selected));
        action('view-scores').addEventListener('click',()=>showScores(selected));
        action('activity-list').addEventListener('click',e=>{
            if (e.metaKey || e.ctrlKey || e.altKey || e.shiftKey || e.button!==0) return;
            e.preventDefault(); stage('list');
        });
        const settings = root.querySelector('.ftk-options');
        settings?.addEventListener('keydown',event=>{if(event.key==='Escape'){settings.open=false;settings.querySelector('summary').focus();}});
        opener.addEventListener('click',openDeploy);
        action('save-design').addEventListener('click',()=>save(false));
        form.addEventListener('submit',e=>{ e.preventDefault(); if (!dialog.open) save(true); else if (!pending) review(); });
        form.addEventListener('input',e=>{
            if (!dialog.contains(e.target)) field('design-version').textContent = version()+' · 저장하지 않은 변경';
        });
        action('review-deploy').addEventListener('click',review);
        action('confirm-deploy').addEventListener('click',deploy);
        action('back-deploy').addEventListener('click',()=>{ reviewStep(false); field('context').focus(); });
        action('cancel-deploy').addEventListener('click',()=>dialog.close());
        dialog.addEventListener('cancel',e=>{ if (sending) e.preventDefault(); });
        dialog.addEventListener('close',()=>{ pending = null; if (view === 'deploy') opener.focus({preventScroll:true}); });
        const entry=initial.get('view');
        const permitted=entry && Array.from(field('stage').querySelectorAll('[data-stage]')).some(b=>b.dataset.stage===entry);
        if (initial.has('activity')) {
            scoped=true;
            const ticket=++assignmentTicket, id=initial.get('activity');
            const query=initial.has('design') ? '?design_ref='+encodeURIComponent(ref) : '';
            request('/activities'+query).then(rows=>{
                if (ticket!==assignmentTicket) return;
                const match=rows.find(a=>String(a.id)===id);
                if (!match) throw Error('이 배정을 열 수 없습니다.');
                selectActivity(match); assignments=rows; assignmentKey=ref || 'activity:'+id;
                if (permitted) stage(entry); else overview(match);
            }).catch(e=>{if(ticket===assignmentTicket){stage('list');notify(e.message,'error');}});
        } else if (permitted) { scoped=initial.has('design'); stage(entry); }
        else if (ref !== 'primary' && config.canManage) stage('design');
        else refreshDesigns();
        return {roster,overview,isScoped:()=>scoped};
    }
    return {mount};
})();
