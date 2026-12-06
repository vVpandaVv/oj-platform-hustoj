(function () {
    'use strict';

    window.HttAudience = {
        completed: function (root, path, data) {
            const config=JSON.parse(root.getAttribute('data-config')||'{}');
            const session=data.session||data;
            if(!session.participationScope&&(path==='/sessions'||/\/end$/.test(path))){const previous=root.querySelector('[data-htt-participation-monitor]');previous?.__ojpParticipationMonitor?.destroy();previous?.remove();}
            if(session.participationScope&&window.OJP?.participation){
                let monitor=root.querySelector('[data-htt-participation-monitor]');
                if(!monitor){monitor=document.createElement('section');monitor.className='ojp-workspace__section';monitor.dataset.httParticipationMonitor='';root.append(monitor);}
                const key=JSON.stringify(session.participationScope);
                if(monitor.dataset.scope!==key){monitor.__ojpParticipationMonitor?.destroy();const assets=document.querySelector('[data-htt-participation-assets]');if(assets){window.OJP.participation.mountMonitor(monitor,{...JSON.parse(assets.textContent),scope:session.participationScope});monitor.dataset.scope=key;}}
            }
            if(config.workflowAvailable&&session.sessionId&&session.state?.context?.type==='group' && (!session.hostRole || session.hostRole==='owner')&&['quiz','quickboard','timeattack','classroom'].includes(session.toolType)){
                root.__assessmentSession=String(session.sessionId);
                let open=root.querySelector('[data-workflow-workbench]');
                if(!open){
                    open=document.createElement('button');open.type='button';open.className='ojp-button';open.textContent='평가';open.dataset.workflowWorkbench='';
                    open.setAttribute('aria-expanded','false');root.querySelector('header').append(open);
                    open.addEventListener('click',()=>window.HttAudience.openAssessment(root));
                }
            }
            if(session.sessionId && (session.state?.context?.type!=='group'||(session.hostRole&&session.hostRole!=='owner')||!['quiz','quickboard','timeattack','classroom'].includes(session.toolType))){
                root.querySelector('[data-workflow-workbench]')?.remove();root.__assessmentSession=null;
            }
            var control = root.querySelector('[data-htt-audience]');
            if (!control) { return; }
            if (path === '/sessions' && data.joinCode) { control.hidden = true; }
            if (/^\/sessions\/[A-Za-z0-9]{6}\/end$/.test(path)) { control.hidden = false; }
        },
        openAssessment: function(root){
            if(!root.__assessmentSession||!window.HttAssessmentWorkspace)return;
            const config=JSON.parse(root.dataset.config||'{}'),id=root.__assessmentSession;
            let pane=root.querySelector('[data-native-assessment]');
            if(!pane){
                pane=document.createElement('section');pane.dataset.nativeAssessment='';pane.hidden=true;
                const back=document.createElement('button');back.type='button';back.className='ojp-button';back.textContent='수업 진행으로';back.dataset.workflowBack='';
                const host=document.createElement('div');host.dataset.nativeWorkflow='';pane.append(back,host);root.append(pane);
                back.addEventListener('click',()=>{
                    window.HttAssessmentWorkspace.close(host);pane.hidden=true;root.querySelector('[data-workflow-workbench]').setAttribute('aria-expanded','false');
                    for(const node of root.children)if(node.dataset.workflowWasVisible==='true'){node.hidden=false;delete node.dataset.workflowWasVisible;}
                    root.querySelector('[data-workflow-workbench]').focus({preventScroll:true});
                });
            }
            for(const node of root.children)if(node!==pane&&!node.matches('header')&&!node.hidden){node.dataset.workflowWasVisible='true';node.hidden=true;}
            pane.hidden=false;root.querySelector('[data-workflow-workbench]').setAttribute('aria-expanded','true');
            window.HttAssessmentWorkspace.open(pane.querySelector('[data-native-workflow]'),{context:{source:'teaching-tools',evaluation:id,assignment:id},step:'definition',resultUrl:config.workflowResultUrl,
                transport:async command=>{
                    const response=await fetch(config.restUrl+'/workflow/'+encodeURIComponent(id),{method:'POST',credentials:'same-origin',headers:{'X-WP-Nonce':config.nonce,'Content-Type':'application/json'},body:JSON.stringify({command})});
                    const result=await response.json();if(!response.ok)throw Error(result.message||'평가를 불러오지 못했습니다.');return result;
                }});
        },
        prepare: function (root, path, method, body) {
            if (path !== '/sessions' || method !== 'POST' || !body) {
                return body;
            }
            body=Object.assign({},body,{participationAssessment:Boolean(root.querySelector('[data-participation-assessment]')?.checked)});
            if(body.participationAssessment&&root.querySelector('[data-htt-participation-settings]')?.__ojpParticipationSettings?.isDirty())throw new Error('참여 규칙을 먼저 저장한 뒤 평가를 배정하세요.');
            var mode = root.querySelector('[data-field="audience-mode"]');
            if (!mode || mode.value !== 'context') {
                return body;
            }
            var select = root.querySelector('[data-field="audience-context"]');
            if (!select || !select.value) {
                throw new Error('배정할 그룹을 선택하세요.');
            }
            var context = JSON.parse(select.value);
            if (body.context && (body.context.type !== context.type || String(body.context.id) !== String(context.id))) {
                throw new Error('명단을 불러온 그룹과 배정 대상을 같게 선택하세요.');
            }
            var highlight = root.querySelector('[data-field="audience-highlight"]');
            return Object.assign({}, body, { mode: 'live', context: context, highlight: Boolean(highlight && highlight.checked) });
        },
    };

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-htt-host]');
        var control = root && root.querySelector('[data-htt-audience]');
        if (!control) {
            return;
        }
        var config = JSON.parse(root.getAttribute('data-config') || '{}');
        var mode = control.querySelector('[data-field="audience-mode"]');
        var target = control.querySelector('[data-field="audience-target"]');
        var select = control.querySelector('[data-field="audience-context"]');
        var status = control.querySelector('[data-field="audience-status"]');
        var refresh = control.querySelector('[data-action="audience-refresh"]');
        var openOption = control.querySelector('[data-field="audience-open-option"]');

        function loadContexts() {
            var previous = select.value;
            status.textContent = '그룹을 불러오고 있습니다.';
            return fetch(config.restUrl + '/contexts', {
                headers: { 'X-WP-Nonce': config.nonce }, credentials: 'same-origin',
            }).then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok) { throw new Error(data.message || '대상 목록을 불러오지 못했습니다.'); }
                    select.innerHTML = '';
                    select.add(new Option('그룹 선택', ''));
                    var items = (data.items || []).filter(function (item) { return item.type === 'group'; });
                    items.forEach(function (item) {
                        select.add(new Option(item.label, JSON.stringify(item)));
                    });
                    select.value = previous;
                    status.textContent = items.length ? '' : '배정할 그룹이 없습니다. 콘솔의 그룹 관리에서 그룹과 학생 명단을 먼저 준비하세요.';
                });
            }).catch(function (error) { status.textContent = error.message; });
        }

        function selectLiveMode() {
            Array.prototype.forEach.call(root.querySelectorAll('input[type="radio"][value="solo"]'), function (input) {
                input.disabled = mode.value === 'context';
            });
            Array.prototype.forEach.call(root.querySelectorAll('input[type="radio"][value="live"]'), function (input) {
                input.disabled = false;
                input.checked = true;
                input.dispatchEvent(new Event('change', { bubbles: true }));
            });
        }

        mode.addEventListener('change', function () {
            target.hidden = refresh.hidden = mode.value !== 'context';
            openOption.hidden = mode.value !== 'context';
            if (mode.value === 'context') {
                selectLiveMode();
                if (select.options.length < 2) { loadContexts(); }
            } else {
                Array.prototype.forEach.call(root.querySelectorAll('input[type="radio"][value="solo"]'), function (input) { input.disabled = false; });
                status.textContent = '';
            }
        });
        select.addEventListener('change', function () {
            if (!select.value) { return; }
            selectLiveMode();
            var selected = JSON.parse(select.value);
            var rosterSelect = root.querySelector('[data-field="context-select"]');
            var rosterButton = root.querySelector('[data-action="load-roster"]');
            if (rosterSelect && rosterButton) {
                var option = Array.prototype.find.call(rosterSelect.options, function (item) {
                    if (!item.value) { return false; }
                    var value = JSON.parse(item.value);
                    return value.type === selected.type && String(value.id) === String(selected.id);
                });
                if (!option) {
                    option = new Option(selected.label, JSON.stringify(selected));
                    rosterSelect.add(option);
                }
                rosterSelect.value = option.value;
                rosterButton.click();
            }
        });
        refresh.addEventListener('click', loadContexts);
    });
}());
