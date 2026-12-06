/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
/**
 * Teacher console for project assignments: assigned projects, templates,
 * the template editor, assigning, the progress roster and manual rubric
 * grading. Views are kept in the URL (?view=…&id=…) so reload and the
 * browser back button keep the teacher's place.
 *
 * D-011: 프로젝트 과제 and 과제 템플릿 are two console routes (platform
 * local segments), so moving between a list and one item is a page load:
 * the server then draws the back link and hides the list segments.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-ocl-projects-admin]');
        if (!root || !window.OclProject) { return; }
        var P = window.OclProject;
        var h = P.h;
        var config = JSON.parse(root.getAttribute('data-config') || '{}');
        var request = P.api(config);
        var workflowScript;
        async function mountDocuments(host,projectId,studentId,step) {
            host.textContent='평가 문서를 불러오는 중…';
            function path(id){return '/projects/'+projectId+'/learners/'+Math.max(0,Number(id)||0)+'/workflow';}
            try {
                var state=await request(path(studentId)),assets=state.clientAssets;
                if(!assets||!assets.script)throw Error('공통 평가 화면 자산을 확인하세요.');
                if(!window.OJP||!window.OJP.assessmentWorkflow){
                    if(!workflowScript)workflowScript=new Promise(function(resolve,reject){var script=document.createElement('script');script.src=assets.script;script.onload=resolve;script.onerror=function(){workflowScript=null;reject(Error('평가 문서 도구를 불러오지 못했습니다.'));};document.head.appendChild(script);});
                    await workflowScript;
                }
                if(!host.isConnected)return;
                host.__workflowController=window.OJP.assessmentWorkflow.mount(host,{actor:state.actor,state:state,assets:assets,step:step||'report',steps:['feedback','note','report','publication'],transport:function(command){return request(path(command.context.student),{method:'POST',body:{command:command}});},onStudentChange:rememberStudent});
            } catch(problem) {
                host.textContent='';host.appendChild(h('p',{className:'ocl-form-error',role:'alert',text:problem.message}));host.appendChild(button('문서 다시 불러오기',function(){mountDocuments(host,projectId,studentId,step);}));
            }
        }
        var app = root.querySelector('[data-field="app"]');
        var messages = root.querySelector('[data-field="messages"]');
        var sheet = P.sheet(root.querySelector('dialog[data-sheet="admin"]'));
        var sheetTitle = root.querySelector('[data-field="sheet-title"]');
        var contexts = [];
        // 1.11.0: new assignments go to groups only (a 수업 is a bundle of problems).
        var groups = [];
        var editorDirty = false;
        // Only template-editor controls mark unsaved edits. Controls built for a
        // sheet (assign, assignment settings) capture false, so choosing a group
        // after saving no longer triggers the "unsaved changes" prompt on navigation.
        var trackDirty = true;
        function markDirty(track) { if (track) { editorDirty = true; } }

        window.addEventListener('beforeunload', function (event) {
            if (editorDirty) { event.preventDefault(); event.returnValue = ''; }
        });

        function message(text, type) {
            messages.textContent = '';
            if (!text) { return; }
            messages.appendChild(h('p', { className: 'ojp-notice' + (type === 'error' ? ' ojp-notice--error' : ''), role: type === 'error' ? 'alert' : 'status', text: text }));
            if (type !== 'error') { P.toast(text, type || 'success'); }
        }

        function fail(error) { message((error && error.message) || '요청을 처리하지 못했습니다.', 'error'); }

        function button(label, onClick, variant, attrs) {
            return h('button', Object.assign({ type: 'button', className: 'ojp-button ojp-button--small' + (variant ? ' ojp-button--' + variant : ''), text: label, onclick: onClick }, attrs || {}));
        }

        function field(label, control, help) {
            var id = control.id || ('ocl-f-' + Math.random().toString(36).slice(2, 9));
            control.id = id;
            return h('div', { className: 'ojp-field' }, [h('label', { for: id, text: label }), control, help ? h('p', { className: 'ocl-help', text: help }) : null]);
        }

        function input(value, attrs, onInput) {
            var el = h('input', Object.assign({ className: 'ojp-input', type: 'text' }, attrs || {}));
            el.value = value === null || value === undefined ? '' : value;
            var track = trackDirty;
            el.addEventListener('input', function () { onInput(el.value); markDirty(track); });
            return el;
        }

        function textarea(value, attrs, onInput) {
            var el = h('textarea', Object.assign({ className: 'ojp-input', rows: '4' }, attrs || {}));
            el.value = value || '';
            var track = trackDirty;
            el.addEventListener('input', function () { onInput(el.value); markDirty(track); });
            return el;
        }

        function select(value, options, onChange) {
            var el = h('select', { className: 'ojp-select' }, options.map(function (option) {
                return h('option', { value: option[0], text: option[1] });
            }));
            el.value = value;
            var track = trackDirty;
            el.addEventListener('change', function () { onChange(el.value); markDirty(track); });
            return el;
        }

        function checkbox(label, checked, onChange) {
            var id = 'ocl-c-' + Math.random().toString(36).slice(2, 9);
            var el = h('input', { type: 'checkbox', id: id });
            el.checked = !!checked;
            var track = trackDirty;
            el.addEventListener('change', function () { onChange(el.checked); markDirty(track); });
            return h('span', { className: 'ocl-check' }, [el, h('label', { for: id, text: label })]);
        }

        function lines(value) { return String(value || '').split('\n').map(function (line) { return line.trim(); }).filter(Boolean); }

        // ---- Navigation ---------------------------------------------------

        function retainWidth(href) {
            if (new URLSearchParams(location.search).get('width') !== 'wide') return href;
            var url = new URL(href, location.href);
            url.searchParams.set('width','wide');
            return url.href;
        }
        var widthControl = root.querySelector('[data-ocl-width]');
        if (widthControl) widthControl.addEventListener('click', function () {
            var url = new URL(location.href);
            if (url.searchParams.get('width') === 'wide') url.searchParams.delete('width');
            else url.searchParams.set('width','wide');
            location.assign(url.href);
        });

        function go(view, id, replace) {
            if (editorDirty) {
                P.confirm({ title: '저장하지 않은 변경 내용이 있습니다.', message: '이동하면 변경 내용이 사라집니다.', confirmLabel: '이동', destructive: true }).then(function (ok) {
                    if (ok) { editorDirty = false; go(view, id, replace); }
                });
                return;
            }
            // Templates and the template editor live on the 과제 템플릿 route,
            // assignments and the grading workbench on 프로젝트 과제.
            var base = (view === 'templates' || view === 'editor') ? config.templatesUrl : config.assignmentsUrl;
            var url = String(base || window.location.pathname);
            if (replace && (view === 'templates' || view === 'assignments')) {
                var current = new URLSearchParams(window.location.search);
                var target = new URL(url, window.location.href);
                if (current.getAll('archived').length === 1 && current.get('archived') === '1') {
                    target.searchParams.set('archived', '1');
                }
                url = target.href;
            }
            if (view === 'editor' || view === 'assignment') {
                var params = new URLSearchParams();
                params.set('view', view);
                if (id) { params.set('id', id); }
                url += (url.indexOf('?') < 0 ? '?' : '&') + params.toString();
            }
            if (replace) { window.location.replace(retainWidth(url)); } else { window.location.assign(retainWidth(url)); }
        }

        var listView = config.listView === 'templates' ? 'templates' : 'assignments';
        var headerActions = root.querySelector('[data-field="header-actions"]');
        var newTemplate = root.querySelector('[data-action="new-template"]');
        if (newTemplate) {
            newTemplate.addEventListener('click', function () {
                newTemplate.disabled = true;
                request('/projects', { method: 'POST', body: { title: '새 프로젝트' } }).then(function (project) { go('editor', project.id); }).catch(function (error) { newTemplate.disabled = false; fail(error); });
            });
        }

        function route() {
            var params = new URLSearchParams(window.location.search);
            var view = params.get('view') || listView;
            var id = params.get('id');
            message('');
            if (view === 'editor' && id) { return params.get('stage')==='overview' ? showTemplateOverview(id) : showEditor(id); }
            if (view === 'assignment' && id) { return showAssignment(id); }
            // Links saved before D-011 (?view=templates on the 프로젝트 과제 route).
            if ((view === 'templates' || view === 'assignments') && view !== listView) { return go(view, null, true); }
            root.querySelector('[data-field="heading"]').textContent = config.listHeading || '프로젝트 과제';
            app.textContent = '';
            app.appendChild(h('p', { className: 'ocl-empty', text: '불러오는 중…' }));
            return showList(listView);
        }
        window.addEventListener('popstate', function () { editorDirty = false; route(); });

        // ---- Lists ----------------------------------------------------------

        function showList(kind) {
            var params = new URLSearchParams(location.search), archived = params.get('archived') === '1', archive = params.get('section') === 'archive';
            var kinds = archive ? ['templates','assignments'] : [kind];
            var nav = h('nav', {className:'ocl-list-sections ojp-tabs','aria-label':'평가 목록'});
            [['작업본·템플릿',config.templatesUrl,'templates'],['배포본',config.assignmentsUrl,'assignments'],['보관함',config.assignmentsUrl+'?section=archive','archive']].forEach(function (tab) {
                nav.appendChild(h('a',{href:retainWidth(tab[1]),'aria-current':tab[2]===(archive?'archive':kind)?'page':null,text:tab[0]}));
            });
            var tools = [nav,button('새로고침',function(){route();},'plain')];
            if (window.OJAssessmentShare) tools.push(button('평가 업로드', function () { window.OJAssessmentShare.upload('oj-code-lab'); }));
            var toolbar=h('div',{className:'ocl-list-tools','data-assessment-toolbar':''},tools);
            app.replaceChildren(toolbar);
            if (archive) root.querySelector('[data-field="heading"]').textContent='보관함';
            var pending=h('p',{className:'ocl-empty',text:'불러오는 중…'});app.appendChild(pending);
            Promise.all(kinds.map(function(k){return request('/projects?view='+k+(archive?'&archived=only':archived?'&archived=1':''));})).then(function (results) {
                if (!toolbar.isConnected) return;
                pending.remove();
                var data = results[0];
                contexts = data.contexts || [];
                groups = data.groups || [];
                if (archived && !archive) toolbar.appendChild(checkbox('보관한 항목 포함', true, function (checked) {
                    var params = new URLSearchParams(window.location.search);
                    params.set('view', kind);
                    if (checked) { params.set('archived', '1'); } else { params.delete('archived'); }
                    window.history.replaceState({}, '', window.location.pathname + '?' + params.toString());
                    route();
                }));
                results.forEach(function(data,i){
                    if (archive) {
                        app.appendChild(h('h2',{text:kinds[i]==='templates'?'보관한 템플릿':'보관한 배포본'}));
                        if (!data.items.length) { app.appendChild(h('p',{text:'보관한 항목이 없습니다.'}));return; }
                    }
                    if(kinds[i]==='assignments') renderAssignments(data.items); else renderTemplates(data.items);
                });
            }).catch(function (error) { if(toolbar.isConnected){pending.remove();fail(error);} });
        }

        function renderAssignments(items) {
            if (!items.length) {
                app.appendChild(h('p', { className: 'ocl-empty', text: '배포한 프로젝트가 없습니다. 템플릿에서 「배포」를 눌러 그룹에 배포하세요.' }));
                return;
            }
            var rows = items.map(function (item) {
                var counts = item.counts || {};
                var submitted = (counts.submitted || 0) + (counts.graded || 0) + (counts.released || 0);
                return h('tr', {}, [
                    h('td', {}, [h('a', { className:'ojp-table-title', href: assignmentUrl(item.id, 'overview'), text: item.title }),
                        item.isOwner && window.OJAssessmentShare ? button('평가 다운로드', function () { window.OJAssessmentShare.download('oj-code-lab', String(item.id)); }) : null]),
                    h('td', {}, [
                        document.createTextNode(item.context ? item.context.label : '-'),
                        item.legacyClassTarget ? h('span', { className: 'ojp-status-badge ocl-legacy-target', text: '이전 수업 대상' }) : null,
                    ]),
                    h('td', { text: item.settings.dueAt ? P.formatDate(item.settings.dueAt) : '없음' }),
                    h('td', {}, [h('a', {className:'ojp-action-link',href:assignmentUrl(item.id, 'submissions'), text:'제출 '+submitted+'명 · '+(counts.attempts || 0)+'건'}),
                        document.createTextNode(' · 공개 '+(counts.released || 0)+'명')]),
                    h('td', {}, h('span', { className: 'ojp-status-badge', text: item.status === 'archived' ? '보관됨' : '배포 중' })),
                ]);
            });
            app.appendChild(h('div', { className: 'ojp-table-wrap' }, h('table', { className: 'ojp-table' }, [
                h('thead', {}, h('tr', {}, ['프로젝트', '배포 그룹', '마감', '진행', '상태'].map(function (label) { return h('th', { text: label }); }))),
                h('tbody', {}, rows),
            ])));
        }

        function badgeFor(item) {
            if (item.visibility === 'sample') { return '예시'; }
            if (item.sharedScope) {
                // D-013: scope set in the platform sharing panel.
                var scope = { site: '사이트 공개', school: '학교 내부', private: '나만' }[item.sharedScope] || '';
                return item.isOwner ? scope : (item.canEdit ? '공동 편집 · ' + scope : scope);
            }
            if (item.visibility === 'site') { return item.isOwner ? '공유 중' : '공유됨'; }
            return '내 템플릿';
        }

        function copy(item) {
            return request('/projects', { method: 'POST', body: { sourceId: item.id } }).then(function (project) {
                message('「' + item.title + '」을(를) 복제했습니다.');
                go('editor', project.id);
            }).catch(fail);
        }

        function renderTemplates(items) {
            if (!items.length) {
                app.appendChild(h('p', { className: 'ocl-empty', text: '템플릿이 없습니다. 「새 템플릿」으로 시작하세요.' }));
                return;
            }
            app.appendChild(h('div', { className: 'ocl-project-grid' }, items.map(function (item) {
                var actions = [button('배포', function (e) { openAssign(item, e.currentTarget); }, 'tinted')];
                if (item.isOwner && window.OJAssessmentShare) actions.push(button('평가 다운로드', function () { window.OJAssessmentShare.download('oj-code-lab', item.id); }));
                if (item.canEdit) {
                    actions.push(button('편집', function () { go('editor', item.id); }));
                    actions.push(button(item.status === 'archived' ? '복원' : '보관', function () {
                        request('/projects/' + item.id + '/status', { method: 'POST', body: { archived: item.status !== 'archived' } }).then(function () { route(); }).catch(fail);
                    }, 'plain'));
                }
                actions.push(button(item.canEdit ? '복제' : '복제해서 편집', function () { copy(item); }, item.canEdit ? 'plain' : null));
                return h('article', { className: 'ocl-project-card' }, [
                    h('div', { className: 'ocl-project-card-head' }, [
                        h('span', { className: 'ojp-status-badge', text: badgeFor(item) }),
                        item.status === 'archived' ? h('span', { className: 'ojp-status-badge', text: '보관됨' }) : null,
                    ]),
                    h('h2', {}, h('a', { className:'ojp-table-title', href: retainWidth(config.templatesUrl+'?view=editor&id=' + encodeURIComponent(item.id)+'&stage=overview'), text: item.title })),
                    item.summary ? h('p', { className: 'ocl-project-summary', text: item.summary }) : null,
                    h('p', { className: 'ocl-project-meta', text: [P.difficultyLabel(item.brief.difficulty), item.brief.estimatedMinutes ? '약 ' + item.brief.estimatedMinutes + '분' : null, '만점 ' + P.formatPoints(item.maxScore)].filter(Boolean).join(' · ') }),
                    h('div', { className: 'ocl-card-actions' }, actions),
                ]);
            })));
        }

        // ---- Assign -----------------------------------------------------------

        function toLocalInput(value) { return value ? String(value).replace(' ', 'T').slice(0, 16) : ''; }

        function assignmentUrl(id, stage,studentId) {
            var query=new URLSearchParams({view:'assignment',id:id,stage:stage}),current=new URLSearchParams(location.search),student=studentId||((current.get('id')===id)&&Number(current.get('user_id')));
            if(student>0)query.set('user_id',student);
            return retainWidth((config.assignmentsUrl || location.pathname)+'?'+query.toString());
        }
        function rememberStudent(student){var url=new URL(location.href);url.searchParams.set('user_id',student);history.replaceState(history.state,'',url);root.querySelectorAll('[data-ojp-teacher-phases] a[href]').forEach(function(link){var target=new URL(link.href,location.href);if(target.searchParams.get('id')===url.searchParams.get('id')){target.searchParams.set('user_id',student);link.href=target.href;}});}


        function activityOverview(project) {
            var brief=project.brief, box=h('section', {className:'ocl-activity-overview','aria-label':'활동 개요'}, h('h2',{text:'활동 개요'}));
            if (project.summary) box.appendChild(h('p',{text:project.summary}));
            if (brief.description) {
                var description=h('p',{text:brief.description});
                box.appendChild(brief.description.length<=260 ? description : h('details',{},[h('summary',{text:'미션 설명'}),description]));
            }
            var info=h('dl');
            function line(label, values) {
                if(values.length) info.append(h('dt',{text:label}),h('dd',{text:values.join(' · ')}));
            }
            if (brief.estimatedMinutes) line('예상 시간',[brief.estimatedMinutes+'분']);
            line('학습 목표',brief.goals || []);
            line('실습 순서',(brief.steps || []).map(function(s){return typeof s==='string'?s:s.title;}));
            line('평가 기준',project.criteria.length ? project.criteria : ['총점 '+P.formatPoints(project.maxScore)+'점']);
            box.appendChild(info);
            return box;
        }

        function deploymentInventory(id, destination) {
            var box=h('section',{className:'ocl-deployments','aria-label':'활동별 배포 현황'});
            var content=h('div',{'aria-live':'polite'});
            var refresh=button('새로고침',load,'plain');
            box.append(h('div',{className:'ocl-deployments-title'},[h('h2',{text:'활동별 배포 현황'}),refresh]),content);
            function load() {
                refresh.disabled=true;content.textContent='배포본을 불러오는 중…';
                request('/projects/'+id+'?view=deployments').then(function(data){
                    content.replaceChildren();
                    if(!data.items.length){content.textContent='열람할 수 있는 배포본이 없습니다.';return;}
                    var rows=h('ul',{className:'ocl-deployment-list'});
                    data.items.forEach(function(item){
                        var counts=item.counts, n=(counts.submitted||0)+(counts.graded||0)+(counts.released||0);
                        var links=h('div',{className:'ocl-deployment-links'});
                        [['submissions','제출 '+n+'명 · '+(counts.attempts||0)+'건'],['grade','평가'],['report','보고서']].forEach(function(link){
                            if(destination && destination!==link[0])return;
                            if(link[0]==='report' && item.context.type!=='group')return;
                            links.appendChild(h('a',{className:'ojp-action-link',href:assignmentUrl(item.id,link[0]),text:link[1]}));
                        });
                        rows.appendChild(h('li',{},[h('div',{},[h('strong',{text:item.context.label || item.context.id}),h('p',{text:item.title})]),
                            h('span',{className:'ojp-status-badge',text:item.status==='archived'?'보관됨':'배포 중'}),links]));
                    });
                    content.appendChild(rows);
                }).catch(function(error){content.textContent=error.message || '배포 현황을 불러오지 못했습니다.';}).finally(function(){refresh.disabled=false;});
            }
            load();return box;
        }

        function showTemplateOverview(id) {
            request('/projects/'+id+'?view=overview').then(function(project){
                if(project.kind!=='template'){location.replace(assignmentUrl(id,'overview'));return;}
                var prefix='?view=editor&id='+encodeURIComponent(id)+'&stage=';
                root.querySelector('[data-field="heading"]').textContent=project.title;
                app.replaceChildren(stageLinks(Object.entries(phaseNames).map(function(entry){return [entry[1],prefix+entry[0]];}),'개요'),
                    activityOverview(project),deploymentInventory(id));
            }).catch(function(error){app.replaceChildren();fail(error);});
        }

        function stageLinks(items, current) {
            var nav = h('nav', {className:'ojp-assessment-steps', 'aria-label':'평가 단계', 'data-assessment-steps':'', 'data-ojp-teacher-phases':'v1'});
            function select(tab) {
                nav.querySelectorAll('[aria-current]').forEach(function (n) { n.removeAttribute('aria-current'); n.classList.remove('is-active'); });
                tab.setAttribute('aria-current','step'); tab.classList.add('is-active');
            }
            items.forEach(function (entry) {
                var label=entry[0];
                var link=typeof entry[1]==='string';
                var tab = h(link?'a':'button', {href:link?retainWidth(entry[1]):null,type:link?null:'button', className:'ojp-tab', 'data-stage':label, disabled:!entry[1], text:label});
                if(!link) tab.addEventListener('click', function () {
                    if (entry[1](tab) !== false) select(tab);
                });
                nav.appendChild(tab);
                if (entry[0] === (current || items[0][0])) select(tab);
            });
            var slot=root.querySelector('[data-ocl-stage-slot]');
            if(slot){slot.replaceChildren(nav);return document.createDocumentFragment();}
            return nav;
        }

        var phaseNames = {criteria:'평가 기준',write:'활동 설계',review:'검토',deploy:'배포',submissions:'제출 현황',grade:'평가',report:'보고서'};
        /**
         * D-017: 새 배포 sheet. Several groups can be checked at once; a group that already has a
         * live deployment of this activity is marked 「배포 중」 (deploying again makes another copy).
         * Each group is assigned with the existing single-group request, one after another.
         */
        function openAssign(template, trigger, after) {
            var body = sheet.body;
            var dialog = body.closest('dialog');
            if(dialog) dialog.dataset.assessmentDialog = '';
            var nav = root.querySelector('[data-assessment-steps]');
            var previous = nav && nav.querySelector('[aria-current=step]');
            var deploy = nav && nav.querySelector('[data-stage="배포"]');
            if(dialog && previous && deploy && previous !== deploy) { previous.removeAttribute('aria-current'); previous.classList.remove('is-active'); deploy.setAttribute('aria-current','step');deploy.classList.add('is-active'); }
            if(dialog) dialog.addEventListener('close', function () {
                delete dialog.dataset.assessmentDialog;
                if(previous && deploy && previous !== deploy) { deploy.removeAttribute('aria-current');deploy.classList.remove('is-active');previous.setAttribute('aria-current','step');previous.classList.add('is-active'); }
            }, {once:true});
            body.textContent = '';
            sheetTitle.textContent = '「' + template.title + '」 새 배포';
            if(window.OJP&&window.OJP.participation&&template.participationScope){var policy=h('section',{className:'ocl-editor-section'},[h('h3',{text:'평가 참여 · 허용 자료'})]),policyBody=h('div');policy.appendChild(policyBody);body.appendChild(policy);var policyController=window.OJP.participation.mountSettings(policyBody,{scope:Object.assign({},template.participationScope,{deployment:'draft'})});if(dialog)dialog.addEventListener('close',function(){policyController.destroy();},{once:true});}
            if (!groups.length) {
                body.appendChild(h('p', { className: 'ojp-notice', text: '배포할 그룹이 없습니다. OJ 콘솔의 그룹 관리에서 그룹을 만들거나 담당 그룹을 확인하세요.' }));
                sheet.open(trigger);
                return;
            }
            var settings = Object.assign({}, template.settings);
            trackDirty = false;
            var choices = h('fieldset', { className: 'ocl-group-choices' }, h('legend', { text: '배포할 그룹 (여러 개 선택 가능)' }));
            var picks = groups.map(function (g, index) {
                var id = 'ocl-deploy-group-' + index;
                var box = h('input', { type: 'checkbox', id: id });
                var live = h('span', { className: 'ojp-status-badge', text: '배포 중', hidden: true });
                choices.appendChild(h('span', { className: 'ocl-check' }, [box, h('label', { for: id, text: g.label }), live]));
                return { group: g, input: box, live: live };
            });
            request('/projects/' + template.id + '?view=deployments').then(function (data) {
                (data.items || []).forEach(function (item) {
                    if (item.status !== 'published') { return; }
                    picks.forEach(function (p) { if (p.group.type === item.context.type && p.group.id === item.context.id) { p.live.hidden = false; } });
                });
            }).catch(function () {});
            var due = h('input', { type: 'datetime-local', className: 'ojp-input' });
            var max = h('input', { type: 'number', className: 'ojp-input', min: '1', max: '10' });
            max.value = settings.maxSubmissions || 3;
            var solution = select(settings.solutionRelease || 'never', [['never', '공개하지 않음'], ['after_due', '마감 후 자동 공개'], ['manual', '교사가 직접 공개']], function () {});
            trackDirty = true;
            var error = h('p', { className: 'ocl-form-error', role: 'alert', hidden: true });
            var submit = h('button', { type: 'submit', className: 'ojp-button ojp-button--primary', text: '다음' });
            var fields = h('div', { className: 'ocl-form' }, [
                choices,
                h('p', { className: 'ocl-help', text: '그룹(학급)에 속한 학생이 이 과제를 받습니다. 「배포 중」인 그룹에 다시 배포하면 배포본이 하나 더 만들어집니다.' }),
                field('마감 시각', due, '비워 두면 마감 없이 제출할 수 있습니다.'),
                field('최대 제출 횟수', max, '게시한 뒤에는 늘릴 수만 있습니다.'),
                field('예시 답안 공개', solution),
                h('p', { className: 'ocl-help', text: '배포하면 미션·스타터·루브릭이 고정된 사본이 그룹마다 만들어집니다. 템플릿을 고쳐도 이미 배포한 과제는 바뀌지 않습니다.' }),
            ]);
            var review = h('dl', {'data-assessment-review':'', hidden:true});
            var back = button('이전', function () {
                review.hidden = true; fields.hidden = false; back.hidden = true; error.hidden = true;
                submit.textContent = '다음'; picks[0].input.focus();
            });
            back.hidden = true;
            var form = h('form', { className: 'ocl-form' }, [fields, review, error,
                h('div', {className:'ocl-form-actions','data-assessment-actions':''}, [back, submit])]);
            function chosen() { return picks.filter(function (p) { return p.input.checked; }); }
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                if (submit.disabled) return;
                var targets = chosen();
                if (!targets.length) { error.textContent = '배포할 그룹을 하나 이상 고르세요.'; error.hidden = false; return; }
                error.hidden = true;
                if (review.hidden) {
                    review.replaceChildren();
                    [['활동',template.title + ' · v' + template.revision],['대상 그룹',targets.map(function (p) { return p.group.label + (p.live.hidden ? '' : ' (배포 중)'); }).join(', ')],['마감',due.value.replace('T',' ') || '마감 없음'],
                        ['최대 제출',max.value+'회'],['예시 답안 공개',solution.selectedOptions[0].textContent]].forEach(function (row) {
                        review.append(h('dt',{text:row[0]}),h('dd',{text:row[1]}));
                    });
                    fields.hidden = true; review.hidden = false; back.hidden = false; submit.textContent = targets.length + '개 그룹에 배포';
                    review.tabIndex = -1; review.focus(); return;
                }
                submit.disabled = true; back.disabled = true;
                var created = [];
                targets.reduce(function (chain, p) {
                    return chain.then(function () {
                        return request('/projects/' + template.id + '/assign', { method: 'POST', body: {
                            contextType: p.group.type, contextId: p.group.id, templateRevision: template.revision,
                            settings: { dueAt: due.value || null, maxSubmissions: Number(max.value), solutionRelease: solution.value },
                        } }).then(function (project) { created.push(project); });
                    });
                }, Promise.resolve()).then(function () {
                    sheet.close();
                    message('「' + template.title + '」을(를) ' + created.map(function (p) { return p.context.label; }).join(', ') + '에 배포했습니다.');
                    if (after) { after(created); } else { location.assign(assignmentUrl(created[0].id, 'deploy')); }
                }).catch(function (problem) {
                    submit.disabled = false; back.disabled = false;
                    error.textContent = (created.length ? created.map(function (p) { return p.context.label; }).join(', ') + '에는 배포했습니다. ' : '') + problem.message;
                    error.hidden = false;
                    if (created.length && after) { after(created); }
                });
            });
            body.appendChild(form);
            sheet.open(trigger);
        }

        function pastDue(value) { return !!value && new Date(String(value).replace(' ', 'T')).getTime() <= Date.now(); }

        /**
         * D-017: one table of every deployment of this activity across the teacher's groups,
         * like 활동지 평가: 활동 | 배포 그룹 | 상태 | 대상 | 제출 | 일정 | 작업.
         */
        function deploymentTable(anchorId, template) {
            var count = h('span', { className: 'ocl-help', text: '배포를 불러오는 중…' });
            var content = h('div', { 'aria-live': 'polite' });
            var refresh = button('새로고침', function () { load(); }, 'plain');
            var add = template ? button('새 배포', function (e) { openAssign(template, e.currentTarget, function () { load(); }); }, 'primary') : null;
            var box = h('section', { className: 'ocl-deploy', 'aria-labelledby': 'ocl-deploy-title' }, [
                h('div', { className: 'ocl-stage-head' }, [
                    h('div', { className: 'ocl-stage-head__title' }, [h('h2', { id: 'ocl-deploy-title', text: '배포' }), count]),
                    h('div', { className: 'ocl-card-actions' }, [refresh, add]),
                ]),
                content,
            ]);
            function stateOf(item) { return item.status === 'archived' ? '보관됨' : (pastDue(item.dueAt) ? '종료' : '진행'); }
            function closeButton(item) {
                return button('배포 종료', async function (e) {
                    var control = e.currentTarget;
                    if (!await P.confirm({ title: item.context.label + ' 배포를 종료할까요?', message: '마감 시각을 지금으로 바꿔 추가 제출을 닫습니다. 제출·평가 기록은 그대로입니다.', confirmLabel: '배포 종료', destructive: true })) { return; }
                    control.disabled = true;
                    try { await request('/projects/' + item.id + '/close', { method: 'POST', body: { revision: item.revision } }); load(); }
                    catch (problem) { control.disabled = false; fail(problem); }
                }, 'plain');
            }
            function retargetButton(item) {
                return button('배포 대상 바꾸기', function (e) {
                    var trigger = e.currentTarget;
                    request('/projects/' + item.id).then(function (full) { openAssignmentSettings(full, trigger); }).catch(fail);
                }, 'plain');
            }
            function load() {
                refresh.disabled = true;
                request('/projects/' + anchorId + '?view=deployments').then(function (data) {
                    var items = data.items || [];
                    count.textContent = '조회된 배포 ' + items.length + '건';
                    if (!items.length) { content.replaceChildren(h('p', { className: 'ocl-empty', text: '아직 배포하지 않았습니다. 「새 배포」로 그룹에 배포하세요.' })); return; }
                    var rows = items.map(function (item) {
                        var c = item.counts || {}, targets = c.targets || 0;
                        var submitted = (c.submitted || 0) + (c.graded || 0) + (c.released || 0);
                        var work = [h('a', { className: 'ojp-button ojp-button--small', href: assignmentUrl(item.id, 'grade'), text: '평가' })];
                        if (item.legacyClassTarget) { work.push(retargetButton(item)); }
                        else if (item.status === 'published' && !pastDue(item.dueAt)) { work.push(closeButton(item)); }
                        return h('tr', { 'aria-current': item.id === anchorId ? 'true' : null }, [
                            h('td', {}, h('a', { className:'ojp-table-title', href: assignmentUrl(item.id, 'submissions'), text: item.title })),
                            h('td', {}, [document.createTextNode(item.context.label || item.context.id),
                                item.legacyClassTarget ? h('span', { className: 'ojp-status-badge ocl-legacy-target', text: '이전 수업 대상' }) : null]),
                            h('td', {}, h('span', { className: 'ojp-status-badge', text: stateOf(item) })),
                            h('td', { text: targets + '명' }),
                            h('td', {}, h('a', { className:'ojp-action-link', href: assignmentUrl(item.id, 'submissions'), text: submitted + ' / ' + targets })),
                            h('td', { text: (item.publishedAt ? '배포 ' + P.formatDate(item.publishedAt) + ' · ' : '') + (item.dueAt ? '마감 ' + P.formatDate(item.dueAt) : '마감 없음') }),
                            h('td', {}, h('div', { className: 'ocl-row-actions' }, work)),
                        ]);
                    });
                    content.replaceChildren(h('div', { className: 'ojp-table-wrap' }, h('table', { className: 'ojp-table ocl-deploy-table' }, [
                        h('thead', {}, h('tr', {}, ['활동', '배포 그룹', '상태', '대상', '제출', '일정', '작업'].map(function (label) { return h('th', { scope: 'col', text: label }); }))),
                        h('tbody', {}, rows),
                    ])));
                }).catch(function (problem) {
                    count.textContent = '';
                    content.replaceChildren(h('p', { className: 'ocl-form-error', role: 'alert', text: problem.message || '배포 현황을 불러오지 못했습니다.' }));
                }).finally(function () { refresh.disabled = false; });
            }
            load();
            return box;
        }

        /** D-017: 배포본 선택 — every deployment of this activity; the choice stays in the URL (id=) across stages. */
        function deploymentPicker(project, stage) {
            var label = function (item) { return (item.context ? (item.context.label || item.context.id) : '-') + ' · ' + item.title + (item.status === 'archived' ? ' (보관됨)' : ''); };
            var pick = h('select', { className: 'ojp-select', id: 'ocl-deployment-picker' }, h('option', { value: project.id, text: label(project) }));
            pick.addEventListener('change', function () { if (pick.value !== project.id) { location.assign(assignmentUrl(pick.value, stage)); } });
            request('/projects/' + project.id + '?view=deployments').then(function (data) {
                var items = data.items || [];
                if (!items.some(function (item) { return item.id === project.id; })) { items.unshift(project); }
                pick.replaceChildren.apply(pick, items.map(function (item) { return h('option', { value: item.id, text: label(item) }); }));
                pick.value = project.id;
            }).catch(function () {});
            return h('div', { className: 'ocl-deployment-picker' }, [h('label', { for: pick.id, text: '배포본' }), pick]);
        }

        // ---- Template editor ----------------------------------------------------

        function listEditor(title, items, renderItem, createItem, limit) {
            var section = h('section', { className: 'ocl-editor-section' });
            function render() {
                section.textContent = '';
                section.appendChild(h('h3', { text: title }));
                items.forEach(function (item, index) {
                    var controls = h('div', { className: 'ocl-row-tools' }, [
                        button('위로', function () { if (index > 0) { items.splice(index - 1, 0, items.splice(index, 1)[0]); editorDirty = true; render(); } }, 'plain', { disabled: index === 0, 'aria-label': title + ' ' + (index + 1) + '번 위로' }),
                        button('아래로', function () { if (index < items.length - 1) { items.splice(index + 1, 0, items.splice(index, 1)[0]); editorDirty = true; render(); } }, 'plain', { disabled: index === items.length - 1, 'aria-label': title + ' ' + (index + 1) + '번 아래로' }),
                        button('삭제', function () { items.splice(index, 1); editorDirty = true; render(); }, 'plain', { 'aria-label': title + ' ' + (index + 1) + '번 삭제' }),
                    ]);
                    section.appendChild(h('div', { className: 'ocl-editor-row' }, [renderItem(item, index), controls]));
                });
                if (items.length < limit) {
                    section.appendChild(button('+ 추가', function () { items.push(createItem()); editorDirty = true; render(); }));
                }
            }
            render();
            return section;
        }

        function cellsEditor(title, cells, withRoles) {
            return listEditor(title, cells, function (cell) {
                var parts = [
                    select(cell.type, [['code', '코드'], ['text', '텍스트']], function (value) { cell.type = value; }),
                ];
                if (withRoles) {
                    parts.push(select(cell.role || 'work', [['guide', '안내(항상 고정)'], ['work', '작성'], ['check', '점검(참고용)']], function (value) { cell.role = value; }));
                    parts.push(checkbox('학생 수정 금지', cell.locked, function (value) { cell.locked = value; }));
                }
                return h('div', { className: 'ocl-cell-editor' }, [
                    h('div', { className: 'ocl-inline' }, parts),
                    textarea(cell.code, { className: 'ojp-input ocl-code-input', rows: '6', spellcheck: 'false', 'aria-label': '셀 내용' }, function (value) { cell.code = value; }),
                ]);
            }, function () { return { id: 'c' + Math.random().toString(36).slice(2, 12), type: 'code', role: 'work', locked: false, code: '' }; }, 100);
        }

        function rubricEditor(model) {
            var section = h('section', { className: 'ocl-editor-section' });
            function render() {
                section.textContent = '';
                section.appendChild(h('h3', { text: '평가 기준' }));
                section.appendChild(field('평가 방식', select(model.rubric.mode, [['points', '총점만 입력'], ['levels', '항목별 등급(루브릭)']], function (value) {
                    if (value === 'levels' && !model.rubric.criteria) {
                        model.rubric = { mode: 'levels', criteria: [{ id: '', title: '기능 완성도', levels: [{ label: '충분히 충족', points: 50, description: '' }, { label: '일부 충족', points: 25, description: '' }, { label: '미충족', points: 0, description: '' }] }] };
                    } else if (value === 'points') {
                        model.rubric = { mode: 'points', maxPoints: model.rubric.maxPoints || 100 };
                    } else {
                        model.rubric.mode = value;
                    }
                    render();
                })));
                if (model.rubric.mode !== 'levels') {
                    section.appendChild(field('총점', input(model.rubric.maxPoints || 100, { type: 'number', min: '1', max: '1000' }, function (value) { model.rubric.maxPoints = Number(value); })));
                    return;
                }
                section.appendChild(listEditor('항목', model.rubric.criteria, function (criterion) {
                    return h('div', {}, [
                        field('항목 이름', input(criterion.title, { maxlength: '120' }, function (value) { criterion.title = value; })),
                        listEditor('등급', criterion.levels, function (level) {
                            return h('div', { className: 'ocl-inline ocl-level' }, [
                                input(level.label, { maxlength: '60', 'aria-label': '등급 이름', placeholder: '등급 이름' }, function (value) { level.label = value; }),
                                input(level.points, { type: 'number', min: '0', max: '1000', step: '0.5', 'aria-label': '점수', placeholder: '점수' }, function (value) { level.points = Number(value); }),
                                input(level.description, { maxlength: '500', 'aria-label': '판단 기준', placeholder: '판단 기준' }, function (value) { level.description = value; }),
                            ]);
                        }, function () { return { label: '', points: 0, description: '' }; }, 10),
                    ]);
                }, function () { return { id: '', title: '', levels: [{ label: '충족', points: 10, description: '' }, { label: '미충족', points: 0, description: '' }] }; }, 10));
            }
            render();
            return section;
        }

        /** 1.7.0 execution check settings: hidden checks re-run in the teacher's browser. */
        function verificationEditor(model) {
            var v = model.settings.verification = Object.assign({ mode: 'off', datasets: [], setup: '', checks: '', correctness: { criterionId: '', thresholds: [] } }, model.settings.verification || {});
            v.correctness = Object.assign({ criterionId: '', thresholds: [] }, v.correctness || {});
            var section = h('section', { className: 'ocl-editor-section' });
            var body = h('div');
            function render() {
                body.textContent = '';
                if (v.mode !== 'browser') {
                    body.appendChild(h('p', { className: 'ocl-help', text: '켜면 과제 화면의 「제출물 확인 실행」으로 교사 브라우저에서 제출물을 차례로 다시 실행하고, 숨은 검증 코드의 결과를 실행 정확성 제안과 AI 초안의 근거로 씁니다.' }));
                    return;
                }
                var datasetBox = h('div', { className: 'ocl-inline' }, h('span', { className: 'ocl-help', text: '추천 데이터를 불러오는 중…' }));
                request('/projects/datasets').then(function (list) {
                    datasetBox.textContent = '';
                    if (!list.length) { datasetBox.appendChild(h('span', { className: 'ocl-help', text: '추천 데이터가 없습니다.' })); }
                    list.forEach(function (dataset) {
                        datasetBox.appendChild(checkbox(dataset.label + (dataset.fileName ? ' (' + dataset.fileName + ')' : ''), v.datasets.indexOf(dataset.id) >= 0, function (on) {
                            v.datasets = v.datasets.filter(function (id) { return id !== dataset.id; });
                            if (on) { v.datasets.push(dataset.id); }
                        }));
                    });
                }).catch(function () { datasetBox.textContent = '추천 데이터 목록을 불러오지 못했습니다.'; });
                body.appendChild(h('div', { className: 'ojp-field' }, [h('span', { className: 'ocl-help', text: '실행 전에 불러올 데이터 (학생이 추천 데이터로 가져오는 파일과 같은 이름으로 준비됩니다)' }), datasetBox]));
                body.appendChild(field('준비 코드 (선택)', textarea(v.setup, { className: 'ojp-input ocl-code-input', rows: '3', spellcheck: 'false' }, function (value) { v.setup = value; }),
                    '학생 코드보다 먼저 실행합니다. 예: import random; random.seed(1)'));
                body.appendChild(field('검증 코드', textarea(v.checks, { className: 'ojp-input ocl-code-input', rows: '8', spellcheck: 'false' }, function (value) { v.checks = value; }),
                    '학생 코드 뒤에 실행합니다. expect(이름, 조건, 배점=1, 메시지="")로 결과를 남깁니다. 조건에 lambda를 쓰면 오류도 실패로 기록됩니다. 예: expect("평균 계산", lambda: abs(mean - 3.5) < 0.01, 2). 학생에게 보이지 않습니다.'));
                var levelsCriteria = model.rubric.mode === 'levels' ? model.rubric.criteria.filter(function (c) { return c.id; }) : [];
                if (!levelsCriteria.length) {
                    body.appendChild(h('p', { className: 'ocl-help', text: '정확성 등급 제안을 쓰려면 등급 루브릭을 저장한 뒤 항목을 고르세요.' }));
                    return;
                }
                var thresholds = h('div', { className: 'ocl-inline' });
                function renderThresholds() {
                    thresholds.textContent = '';
                    var criterion = levelsCriteria.filter(function (c) { return c.id === v.correctness.criterionId; })[0];
                    if (!criterion) { v.correctness.thresholds = []; return; }
                    v.correctness.thresholds = criterion.levels.map(function (level, index) {
                        var value = v.correctness.thresholds[index];
                        return value === undefined || value === null ? (index === criterion.levels.length - 1 ? 0 : 100 - Math.round(100 * index / criterion.levels.length)) : value;
                    });
                    criterion.levels.forEach(function (level, index) {
                        thresholds.appendChild(field(level.label + ' 최소 통과율(%)', input(v.correctness.thresholds[index], { type: 'number', min: '0', max: '100' }, function (value) { v.correctness.thresholds[index] = Number(value); })));
                    });
                }
                body.appendChild(field('실행 정확성 항목', select(v.correctness.criterionId, [['', '사용 안 함']].concat(levelsCriteria.map(function (c) { return [c.id, c.title]; })), function (value) {
                    v.correctness.criterionId = value;
                    v.correctness.thresholds = [];
                    renderThresholds();
                }), '검증 통과율로 이 항목의 등급을 제안합니다(교사가 확인 후 저장). 다른 항목은 AI 초안이 제안합니다.'));
                body.appendChild(thresholds);
                renderThresholds();
            }
            section.appendChild(h('h3', { text: '실행 확인' }));
            section.appendChild(field('확인 방법', select(v.mode, [['off', '사용 안 함'], ['browser', '교사 브라우저에서 다시 실행']], function (value) { v.mode = value; render(); })));
            section.appendChild(body);
            render();
            return section;
        }

        function showEditor(id) {
            request('/projects/' + id).then(function (project) {
                if (project.kind !== 'template') { go('assignment', id, true); return; }
                groups = project.assignableGroups || [];
                var model = JSON.parse(JSON.stringify(project));
                editorDirty = false;
                app.textContent = '';
                if (!project.canEdit) {
                    app.appendChild(h('p', { className: 'ojp-notice', text: '이 템플릿은 수정할 수 없습니다. 복제한 뒤 수정하세요.' }));
                }
                var brief = model.brief;
                function syncLinks(step) {
                    var choices = model.rubric.criteria || [];
                    choices.forEach(function (c) { if (!c.id) c.id = 'r' + (window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID().replace(/-/g,'').slice(0,16) : Date.now().toString(36) + Math.random().toString(36).slice(2,8)); });
                    step.criterionIds = (step.criterionIds || []).filter(function (id) { return choices.some(function(c){return c.id===id;}); });
                    return choices;
                }
                function stepLinks(step) {
                    var box = h('fieldset', {'data-step-criteria':''});
                    box.refreshLinks = function () {
                        var choices = syncLinks(step);
                        box.replaceChildren(h('legend',{text:'연결할 평가 기준'}));
                        choices.forEach(function (c) {
                            box.appendChild(checkbox(c.title || '새 기준', step.criterionIds.includes(c.id), function (on) {
                                step.criterionIds = step.criterionIds.filter(function(id){return id!==c.id;});
                                if(on)step.criterionIds.push(c.id);
                            }));
                        });
                        if (!choices.length) box.appendChild(h('p',{text:'총점 방식 · 제출 전체를 평가합니다.'}));
                    };
                    box.refreshLinks();
                    return box;
                }
                var form = h('form', { className: 'ocl-editor' });
                form.appendChild(h('h2',{text:'노트북 설계'}));
                form.appendChild(h('section', { className: 'ocl-editor-section' }, [
                    h('h3', { text: '기본 정보' }),
                    field('제목', input(model.title, { maxlength: '120', required: true }, function (v) { model.title = v; })),
                    field('한 줄 소개', input(model.summary, { maxlength: '300' }, function (v) { model.summary = v; })),
                    h('div', { className: 'ocl-inline' }, [
                        field('난이도', select(brief.difficulty, [['beginner', '초급'], ['intermediate', '중급'], ['advanced', '심화']], function (v) { brief.difficulty = v; })),
                        field('예상 시간(분)', input(brief.estimatedMinutes || '', { type: 'number', min: '0', max: '6000' }, function (v) { brief.estimatedMinutes = Number(v); })),
                    ]),
                    project.isOwner && !project.sharedScope ? checkbox('사이트의 다른 선생님과 공유 (복제·배정 가능, 수정은 나만)', model.visibility === 'site', function (v) { model.visibility = v ? 'site' : 'private'; }) : null,
                ]));
                form.appendChild(h('section', { className: 'ocl-editor-section' }, [
                    h('h3', { text: '미션' }),
                    field('미션 설명 (마크다운)', textarea(brief.description, { rows: '6', maxlength: '20000' }, function (v) { brief.description = v; })),
                    field('학습 목표 (한 줄에 하나)', textarea((brief.goals || []).join('\n'), { rows: '3' }, function (v) { brief.goals = lines(v); })),
                ]));
                form.appendChild(listEditor('단계와 힌트', brief.steps, function (step) {
                    return h('div', {}, [
                        field('단계 제목', input(step.title, { maxlength: '120' }, function (v) { step.title = v; })),
                        field('설명 (마크다운)', textarea(step.body, { rows: '3' }, function (v) { step.body = v; })),
                        field('힌트 (한 줄에 하나, 학생이 차례로 엽니다)', textarea((step.hints || []).join('\n'), { rows: '2' }, function (v) { step.hints = lines(v); })),
                        stepLinks(step),
                    ]);
                }, function () { return { id: '', title: '', body: '', hints: [] }; }, 10));
                form.appendChild(listEditor('체크리스트', brief.checklist, function (item) {
                    return h('div', { className: 'ocl-inline' }, [
                        input(item.text, { maxlength: '300', 'aria-label': '체크리스트 항목' }, function (v) { item.text = v; }),
                        checkbox('필수', item.required, function (v) { item.required = v; }),
                    ]);
                }, function () { return { id: '', text: '', required: true }; }, 20));
                form.appendChild(listEditor('참고 링크', brief.links, function (link) {
                    return h('div', { className: 'ocl-inline' }, [
                        input(link.label, { maxlength: '120', 'aria-label': '링크 이름', placeholder: '이름' }, function (v) { link.label = v; }),
                        input(link.url, { type: 'url', 'aria-label': '주소', placeholder: 'https://' }, function (v) { link.url = v; }),
                    ]);
                }, function () { return { label: '', url: '' }; }, 10));
                form.appendChild(cellsEditor('스타터 노트북', model.starter, true));
                var rubricSection = rubricEditor(model);
                form.appendChild(rubricSection);
                form.appendChild(cellsEditor('예시 답안', model.solution, false));
                var settings = model.settings;
                if (headerActions) {
                    headerActions.textContent = '';
                    headerActions.appendChild(button('세부 설정', function (event) {
                        sheetTitle.textContent = '세부 설정 · 학생별 특기사항';
                        sheet.body.replaceChildren(noteSettings(settings, function () { editorDirty = true; }, !project.canEdit));
                        sheet.open(event.currentTarget);
                    }));
                }
                form.appendChild(h('section', { className: 'ocl-editor-section' }, [
                    h('h3', { text: '제출 기본값' }),
                    h('div', { className: 'ocl-inline' }, [
                        field('최대 제출 횟수', input(settings.maxSubmissions, { type: 'number', min: '1', max: '10' }, function (v) { settings.maxSubmissions = Number(v); })),
                        field('예시 답안 공개', select(settings.solutionRelease, [['never', '공개하지 않음'], ['after_due', '마감 후 자동 공개'], ['manual', '교사가 직접 공개']], function (v) { settings.solutionRelease = v; })),
                    ]),
                ]));
                form.appendChild(verificationEditor(model));
                form.appendChild(listEditor('회고 문항', settings.reflection, function (item) {
                    return h('div', { className: 'ocl-inline' }, [
                        input(item.prompt, { maxlength: '300', 'aria-label': '회고 문항' }, function (v) { item.prompt = v; }),
                        checkbox('필수', item.required, function (v) { item.required = v; }),
                    ]);
                }, function () { return { id: '', prompt: '', required: false }; }, 5));
                var error = h('p', { className: 'ocl-form-error', role: 'alert', hidden: true });
                var save = h('button', { type: 'submit', className: 'ojp-button ojp-button--primary', text: '저장', disabled: !project.canEdit });
                form.appendChild(error);
                var formActions=h('div', { className: 'ocl-form-actions ocl-sticky-actions' }, [save]);
                form.appendChild(formActions);
                if(headerActions && root.querySelector('[data-ocl-stage-slot]')){
                    form.id='ocl-project-editor'; save.setAttribute('form',form.id);
                    var primary=root.querySelector('[data-field="primary-actions"]') || headerActions;
                    var oldSave=primary.querySelector('button[form="ocl-project-editor"]');if(oldSave)oldSave.remove();
                    primary.prepend(save);
                }
                form.addEventListener('submit', function (event) {
                    event.preventDefault();
                    if (!project.canEdit) { return; }
                    brief.steps.forEach(syncLinks);
                    save.disabled = true;
                    error.hidden = true;
                    request('/projects/' + model.id, { method: 'PUT', body: {
                        revision: model.revision, title: model.title, summary: model.summary, visibility: model.visibility,
                        brief: brief, starter: model.starter, solution: model.solution, rubric: model.rubric, settings: settings,
                    } }).then(function (saved) {
                        editorDirty = false;
                        message('저장했습니다.');
                        save.disabled = false;
                        showEditorReload(saved.id);
                    }).catch(function (problem) {
                        save.disabled = false;
                        error.textContent = problem.message;
                        error.hidden = false;
                    });
                });
                var review = h('section', {className:'ocl-editor-section',hidden:true});
                var delivery = h('section',{hidden:true});
                function pane(key) {
                    var editing=key==='criteria'||key==='write';
                    save.hidden=!editing;
                    if(key==='write') form.querySelectorAll('[data-step-criteria]').forEach(function(box){box.refreshLinks();});
                    Array.from(form.children).forEach(function(n) {
                        if(n===error || n===formActions)return;
                        n.hidden=key==='criteria'?n!==rubricSection:n===rubricSection;
                    });
                    form.hidden=!editing;review.hidden=key!=='review';
                    delivery.hidden=editing || key==='review';
                    if(!delivery.hidden) {
                        delivery.replaceChildren();
                        if(key==='deploy') delivery.appendChild(deploymentTable(id, project));
                        else delivery.appendChild(deploymentInventory(id,key));
                    }
                    if(key==='review') {
                        review.replaceChildren();
                        review.appendChild(h('h3',{text:'저장된 설계 · v'+project.revision}));
                            (project.rubric.criteria || []).forEach(function(c){
                                var linked=project.brief.steps.filter(function(s){return (s.criterionIds||[]).includes(c.id);});
                                review.appendChild(h('section',{},[h('h4',{text:c.title}),linked.length ?
                                    h('ul',{},linked.map(function(s){return h('li',{text:s.title+(s.body?' · '+s.body:'')});})) :
                                    h('p',{text:'연결된 단계 없음'})]));
                            });
                            if (!(project.rubric.criteria || []).length) {
                                review.appendChild(h('p',{text:'총점 방식 · 제출 전체 / '+project.maxScore+'점'}));
                                review.appendChild(h('ol',{},project.brief.steps.map(function(s){return h('li',{text:s.title});})));
                            }
                        if ((settings.specialNotes || {}).review === false) {
                            review.appendChild(h('p',{text:'세부 설정에서 활동 설계 검토가 꺼져 있습니다.'}));
                        } else if(window.OJActivityDesignReviewV1) {
                            var tools=h('div');review.appendChild(tools);
                            window.OJActivityDesignReviewV1(tools,{revision:project.revision,dirty:function(){return editorDirty;},
                                post:function(payload){return request('/projects/'+id+'/design-review',{method:'POST',body:payload});}});
                        }
                    }
                }
                var paneLabels=phaseNames;
                var entryPane=new URLSearchParams(location.search).get('stage');
                if(!Object.hasOwn(paneLabels,entryPane))entryPane='criteria';
                function switchPane(key){pane(key);var url=new URL(location.href);url.searchParams.set('stage',key);history.replaceState(history.state,'',url);}
                pane(entryPane);
                app.appendChild(stageLinks(Object.entries(paneLabels).map(function(entry){return [entry[1],function(){
                    if(editorDirty && !['criteria','write'].includes(entry[0])){message('먼저 작업본을 저장하세요.','error');return false;}
                    switchPane(entry[0]);
                }];}),paneLabels[entryPane]));
                app.appendChild(form);
                app.appendChild(review);
                app.appendChild(delivery);
                var heading = root.querySelector('[data-field="heading"]');
                heading.textContent = project.title + ' · 작업본 v' + project.revision;
            }).catch(function (error) { app.textContent = ''; fail(error); });
        }

        function showEditorReload(id) {
            // Re-read so normalized values (ids, sorted levels) and the new revision are shown.
            var scroll = window.scrollY;
            showEditor(id);
            window.setTimeout(function () { window.scrollTo(0, scroll); }, 0);
        }

        // ---- Assignment: roster and grading --------------------------------------

        // ---- D-016: separate bulk approvals and per-learner report sheets ----
        /** The platform confirm sheet; without it an own <dialog>, never window.confirm. */
        function confirmSheet(opts) {
            if (window.OJP && typeof window.OJP.confirm === 'function') { return window.OJP.confirm(opts); }
            return new Promise(function (resolve) {
                var back = document.activeElement;
                var cancel = h('button', { type: 'button', className: 'ojp-button', text: '취소' });
                var ok = h('button', { type: 'button', className: 'ojp-button ojp-button--primary', text: opts.confirmLabel || '확인' });
                var dialog = h('dialog', { className: 'ocl-sheet ocl-confirm', role: 'alertdialog', 'aria-labelledby': 'ocl-confirm-title' }, [
                    h('div', { className: 'ocl-sheet-body' }, [h('h2', { id: 'ocl-confirm-title', text: opts.title }), opts.message ? h('p', { text: opts.message }) : null,
                        h('div', { className: 'ocl-form-actions' }, [cancel, ok])]),
                ]);
                var result = false;
                function finish(value) { result = value; dialog.close(); }
                cancel.addEventListener('click', function () { finish(false); });
                ok.addEventListener('click', function () { finish(true); });
                dialog.addEventListener('close', function () {
                    dialog.remove();
                    if (back && document.contains(back)) { back.focus({ preventScroll: true }); }
                    resolve(result);
                });
                root.appendChild(dialog);
                dialog.showModal();
                cancel.focus({ preventScroll: true });
            });
        }
        var BULK_ACTIONS = {
            approve_score: { title: '점수 일괄 승인', skip: function (r) { return r.state === 'graded' || r.state === 'released' ? '이미 점수 승인' : ''; } },
            approve_feedback: { title: '피드백 일괄 승인', skip: function (r) { return r.state !== 'graded' && r.state !== 'released' ? '점수 미승인' : (r.feedbackApproved ? '이미 피드백 승인' : ''); } },
        };
        function publicationOptions(project) {
            var scope = h('select', {className:'ojp-select', 'aria-label':'점수 공개 범위'}, [h('option', {value:'criteria',text:'총점과 기준별 점수'}),h('option', {value:'total',text:'총점'})]);
            var include = h('input', {type:'checkbox'});
            var node = h('span', {className:'ocl-card-actions'}, [scope]);
            if (!project.legacyClassTarget) { node.appendChild(h('label', {className:'ocl-check'}, [include,'특기사항도 공개 (승인된 학생만)'])); }
            return {node:node, values:function(){return {scoreScope:scope.value,includeNote:include.checked};}};
        }
        function releaseFlow(project, rows, chosen, trigger, after, options) {
            var title = '결과 일괄 공개', base = bulkBase(rows, chosen), byId = {}, targets = [], skipped = [], plans = [];
            options = Object.assign({scoreScope:'criteria',includeNote:false}, options || {});
            base.forEach(function(r){byId[r.submissionId]=r;});
            if (!base.length) { showBulkResults(title, [], [], trigger); return Promise.resolve(); }
            return chunks(base.map(function(r){return r.submissionId;})).reduce(function(chain, ids){
                return chain.then(function(){
                    return request('/projects/'+project.id+'/publication-preview?'+new URLSearchParams({submissionIds:ids.join(','),scoreScope:options.scoreScope,includeNote:options.includeNote?'1':'0'})).then(function(data){
                        data.items.forEach(function(item){
                            if(item.outcome==='ready'){targets.push(byId[item.id]);plans.push(item);}
                            else skipped.push({row:byId[item.id],reason:item.reason});
                        });
                    });
                });
            }, Promise.resolve()).then(function(){
                if(!targets.length){showBulkResults(title,[],skipped,trigger);return;}
                var reasons={},republish=plans.filter(function(p){return p.republish;}).length,scoreOnly=plans.filter(function(p){return !p.feedbackApproved;}).length;
                skipped.forEach(function(s){reasons[s.reason]=(reasons[s.reason]||0)+1;});
                var reasonText=Object.keys(reasons).map(function(k){return k+' '+reasons[k]+'명';}).join(', ');
                var note=(chosen.length?'선택한 학생':'전체 학생')+' 기준입니다. '+(reasonText?'건너뜀: '+reasonText+'. ':'')
                    +(republish?'이미 공개한 '+republish+'명은 선택한 범위로 다시 공개합니다. ':'')
                    +(scoreOnly?scoreOnly+'명은 피드백이 승인되지 않아 점수만 공개합니다. ':'승인한 점수와 피드백을 공개합니다. ')
                    +'점수 범위: '+(options.scoreScope==='total'?'총점':'총점과 기준별 점수')+'. '
                    +(options.includeNote?'승인된 특기사항을 포함합니다. 미승인 특기사항은 제외합니다.':'특기사항은 공개하지 않습니다.');
                return confirmSheet({title:title+' · 대상 '+targets.length+'명, 건너뜀 '+skipped.length+'명',confirmLabel:title,message:note}).then(function(ok){
                    if(!ok)return;
                    var results=[];
                    return chunks(targets.map(function(r){return r.submissionId;})).reduce(function(chain,ids){
                        return chain.then(function(){
                            return request('/projects/'+project.id+'/bulk',{method:'POST',body:Object.assign({action:'release',submissionIds:ids},options)}).then(function(data){
                                data.results.forEach(function(item){results.push({row:byId[item.id],outcome:item.outcome,reason:item.reason});});
                            }).catch(function(e){ids.forEach(function(id){results.push({row:byId[id],outcome:'failed',reason:e.message});});});
                        });
                    },Promise.resolve()).then(function(){showBulkResults(title,results,skipped,trigger);if(after)return after();});
                });
            });
        }
        /** Checked learners, or every learner with a submission when nothing is checked. */
        function bulkBase(rows, chosen) {
            return (chosen.length ? chosen : rows).filter(function (r) { return !!r.submissionId; });
        }
        function chunks(list) { var out = []; for (var i = 0; i < list.length; i += 100) { out.push(list.slice(i, i + 100)); } return out; }
        /** Plan, confirm (target N, skipped N with reasons), run in 100-learner requests, then list each learner's outcome. */
        function bulkFlow(project, action, rows, chosen, trigger, after, options) {
            if (action === 'release') { return releaseFlow(project, rows, chosen, trigger, after, options); }
            var spec = BULK_ACTIONS[action];
            var targets = [], skipped = [];
            bulkBase(rows, chosen).forEach(function (r) { var why = spec.skip(r); (why ? skipped : targets).push(why ? { row: r, reason: why } : r); });
            var reasons = {};
            skipped.forEach(function (s) { reasons[s.reason] = (reasons[s.reason] || 0) + 1; });
            var reasonText = Object.keys(reasons).map(function (k) { return k + ' ' + reasons[k] + '명'; }).join(', ');
            var note = '';
            if (action === 'approve_feedback') {
                var live = targets.filter(function (r) { return r.state === 'released'; }).length;
                note = '피드백·잘한 점·다음에 해볼 것·종합 의견을 확정합니다.' + (live ? ' 이미 결과를 공개한 ' + live + '명은 결과를 다시 공개해야 학생 화면에 반영됩니다.' : '');
            } else {
                note = '실행 확인 규칙과 AI 초안의 등급이 모든 항목에 있는 제출만 점수를 저장합니다. 피드백은 승인 전 초안으로 남고 학생에게는 보이지 않습니다.';
            }
            var scope = chosen.length ? '선택한 학생' : '전체 학생';
            if (!targets.length) {
                showBulkResults(spec.title, [], skipped, trigger);
                return Promise.resolve();
            }
            return confirmSheet({ title: spec.title + ' · 대상 ' + targets.length + '명, 건너뜀 ' + skipped.length + '명', confirmLabel: spec.title,
                message: scope + ' 기준입니다. ' + (reasonText ? '건너뜀: ' + reasonText + '. ' : '') + note }).then(function (ok) {
                if (!ok) { return; }
                var results = [];
                var byId = {};
                targets.forEach(function (r) { byId[r.submissionId] = r; });
                return chunks(targets.map(function (r) { return r.submissionId; })).reduce(function (chain, ids) {
                    return chain.then(function () {
                        return request('/projects/' + project.id + '/bulk', { method: 'POST', body: { action: action, submissionIds: ids } }).then(function (data) {
                            data.results.forEach(function (item) { results.push({ row: byId[item.id], outcome: item.outcome, reason: item.reason }); });
                        }).catch(function (e) {
                            ids.forEach(function (id) { results.push({ row: byId[id], outcome: 'failed', reason: e.message }); });
                        });
                    });
                }, Promise.resolve()).then(function () {
                    showBulkResults(spec.title, results, skipped, trigger);
                    if (after) { after(); }
                });
            });
        }
        /**
         * 특기사항 일괄 승인: the server plans each learner first (saved, current, unapproved notes only),
         * then approves after one confirmation with the revision and evidence token it planned on.
         */
        function noteBulkFlow(project, rows, chosen, trigger, after) {
            var title = '특기사항 일괄 승인';
            var base = bulkBase(rows, chosen);
            var byId = {};
            base.forEach(function (r) { byId[r.submissionId] = r; });
            var targets = [], skipped = [], seen = {}, projectRevision = null;
            if (!base.length) { showBulkResults(title, [], [], trigger); return Promise.resolve(); }
            return chunks(base.map(function (r) { return r.submissionId; })).reduce(function (chain, ids) {
                return chain.then(function () {
                    return request('/projects/' + project.id + '/special-notes?submissionIds=' + ids.join(',')).then(function (data) {
                        projectRevision = data.projectRevision;
                        data.items.forEach(function (item) {
                            if (item.outcome === 'ready') { targets.push(byId[item.id]); seen[item.id] = { revision: item.revision, token: item.token }; }
                            else { skipped.push({ row: byId[item.id], reason: item.reason }); }
                        });
                    });
                });
            }, Promise.resolve()).then(function () {
                if (!targets.length) { showBulkResults(title, [], skipped, trigger); return; }
                var reasons = {};
                skipped.forEach(function (s) { reasons[s.reason] = (reasons[s.reason] || 0) + 1; });
                var reasonText = Object.keys(reasons).map(function (k) { return k + ' ' + reasons[k] + '명'; }).join(', ');
                return confirmSheet({ title: title + ' · 대상 ' + targets.length + '명, 건너뜀 ' + skipped.length + '명', confirmLabel: title,
                    message: (chosen.length ? '선택한 학생' : '전체 학생') + ' 기준입니다. ' + (reasonText ? '건너뜀: ' + reasonText + '. ' : '')
                        + '교사가 저장한 초안만 승인하며, 승인하면 각 초안의 원문과 확정 평가를 대조한 것으로 기록합니다. 점수·피드백 승인과 결과 공개는 바뀌지 않고, 특기사항은 학생에게 공개되지 않습니다. 교사 보고서 포함은 학생별로 따로 정합니다.' }).then(function (ok) {
                    if (!ok) { return; }
                    var results = [];
                    return chunks(targets.map(function (r) { return r.submissionId; })).reduce(function (chain, ids) {
                        return chain.then(function () {
                            var notes = {};
                            ids.forEach(function (id) { notes[id] = seen[id]; });
                            return request('/projects/' + project.id + '/bulk', { method: 'POST', body: { action: 'approve_note', submissionIds: ids, notes: notes, verified: true, projectRevision: projectRevision } }).then(function (data) {
                                data.results.forEach(function (item) { results.push({ row: byId[item.id], outcome: item.outcome, reason: item.reason }); });
                            }).catch(function (e) {
                                ids.forEach(function (id) { results.push({ row: byId[id], outcome: 'failed', reason: e.message }); });
                            });
                        });
                    }, Promise.resolve()).then(function () {
                        showBulkResults(title, results, skipped, trigger);
                        if (after) { after(); }
                    });
                });
            });
        }
        function showBulkResults(title, results, skipped, trigger) {
            var done = results.filter(function (r) { return r.outcome === 'done'; }).length;
            var failed = results.filter(function (r) { return r.outcome === 'failed'; }).length;
            var all = results.concat(skipped.map(function (s) { return { row: s.row, outcome: 'skipped', reason: s.reason }; }));
            sheetTitle.textContent = title + ' 결과';
            sheet.body.textContent = '';
            sheet.body.appendChild(h('p', { text: '성공 ' + done + '명 · 건너뜀 ' + (all.length - done - failed) + '명' + (failed ? ' · 실패 ' + failed + '명' : '') }));
            if (!all.length) { sheet.body.appendChild(h('p', { className: 'ocl-help', text: '처리할 학생이 없습니다.' })); }
            var labels = { done: '성공', skipped: '건너뜀', failed: '실패' };
            if (all.length) {
                sheet.body.appendChild(h('ul', { className: 'ocl-bulk-skipped' }, all.map(function (item) {
                    return h('li', {}, [h('strong', { text: (item.row ? item.row.displayName : '?') + ': ' }), labels[item.outcome] + (item.reason ? ' — ' + item.reason : '')]);
                })));
            }
            sheet.open(trigger);
        }
        function today() {
            var d = new Date();
            return d.getFullYear() + '-' + String(d.getMonth() + 1).padStart(2, '0') + '-' + String(d.getDate()).padStart(2, '0');
        }
        /** One standard D-016 sheet. Teacher print includes private content; the foot names its state. */
        function reportSheet(data, s) {
            var graded = !!s.gradedAt;
            var parts = [
                h('header', { className: 'ojp-report-sheet__head' }, [
                    h('div', {}, [h('p', { className: 'ojp-report-sheet__meta', text: '코드 실습실' + (data.contextLabel ? ' · ' + data.contextLabel : '') }), h('h2', { text: data.title })]),
                    h('div', { className: 'ojp-report-sheet__student', text: s.displayName }),
                ]),
                h('div', { className: 'ojp-report-sheet__score' }, [h('span', { text: '점수' }), h('strong', { text: graded ? P.formatPoints(s.score) + ' / ' + P.formatPoints(data.maxScore) : '점수 미승인' })]),
            ];
            if (data.criteria.length) {
                parts.push(h('table', {}, [
                    h('thead', {}, h('tr', {}, ['평가 기준', '수준', '점수'].map(function (t) { return h('th', { text: t }); }))),
                    h('tbody', {}, data.criteria.map(function (c) {
                        var level = graded && s.grade && s.grade.levels ? c.levels[s.grade.levels[c.id]] : null;
                        return h('tr', {}, [h('td', { text: c.title }), h('td', { text: level ? level.label : '-' }),
                            h('td', { text: level ? P.formatPoints(level.points) + ' / ' + P.formatPoints(c.levels[0].points) : '-' })]);
                    })),
                ]));
            }
            [['피드백', s.feedback], ['잘한 점', s.strengths], ['다음에 해볼 것', s.next], ['종합 의견', s.overall]].forEach(function (pair) {
                parts.push(h('section', { className: 'ojp-report-sheet__section' }, [h('h3', { text: pair[0] }),
                    pair[1] ? h('p', { text: pair[1] }) : h('p', { className: 'ojp-report-sheet__empty', text: '작성하지 않음' })]));
            });
            var noteApproved = s.noteStatus === 'approved' && typeof s.note === 'string' && s.note.trim() !== '';
            var noteEmpty = s.noteStatus === 'stale' ? '근거 변경 · 재확인 필요' : s.noteStatus === 'draft' ? '승인 전' : '작성하지 않음';
            parts.push(h('section', { className: 'ojp-report-sheet__section' }, [h('h3', { text: '특기사항' }),
                noteApproved ? h('p', { text: s.note }) : h('p', { className: 'ojp-report-sheet__empty', text: noteEmpty })]));
            parts.push(h('footer', { className: 'ojp-report-sheet__foot' }, [h('span', { text: '작성일 ' + today() }),
                h('span', { text: [graded ? '점수 승인' : '점수 미승인', graded ? (s.feedbackApproved ? '피드백 승인' : '피드백 미승인') : null, s.releasedAt ? '공개됨' : '비공개'].filter(Boolean).join(' · ') }),
                h('span', { text: '특기사항 ' + (noteApproved ? '승인' : '미승인') + ' · ' + (s.noteReleased ? '공개 포함' : '공개 미포함') })]));
            return h('article', { className: 'ojp-report-sheet' }, parts);
        }
        var PRINT_CSS = '@page{size:A4;margin:14mm}body{margin:0;font-family:system-ui,sans-serif;color:black;background:white}'
            + '.ojp-report-sheet{break-after:page;page-break-after:always;overflow-wrap:anywhere}.ojp-report-sheet:last-child{break-after:auto;page-break-after:auto}'
            + '.ojp-report-sheet__head{display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;padding-bottom:8px;border-bottom:2px solid black}'
            + '.ojp-report-sheet__head h2{margin:0;font-size:20px}.ojp-report-sheet__meta{margin:0}.ojp-report-sheet__meta,.ojp-report-sheet__foot,.ojp-report-sheet__empty{color:dimgray}'
            + '.ojp-report-sheet__student{font-weight:700;font-size:17px}.ojp-report-sheet__score{display:flex;gap:8px;align-items:baseline;margin:16px 0 8px}.ojp-report-sheet__score strong{font-size:28px}'
            + '.ojp-report-sheet table{width:100%;border-collapse:collapse;font-size:14px}.ojp-report-sheet th,.ojp-report-sheet td{border:1px solid gray;padding:6px 8px;text-align:left;vertical-align:top}'
            + '.ojp-report-sheet thead th{background:gainsboro}.ojp-report-sheet__section{margin-top:16px}.ojp-report-sheet__section h3{margin:0 0 4px;font-size:15px}'
            + '.ojp-report-sheet__section p{margin:0;white-space:pre-wrap}.ojp-report-sheet__foot{display:flex;justify-content:space-between;gap:12px;margin-top:20px;padding-top:8px;border-top:1px solid gray;font-size:12px}';
        function studentWorkSheet(project, student, sections) {
            var data = { student: student, activity: project.title, sections: sections };
            if (window.OJP && typeof window.OJP.reportStudentWork === 'function') { return window.OJP.reportStudentWork(data); }
            var article = h('article', { className: 'ojp-report-sheet ojp-report-sheet--student-work' }, [
                h('header', { className: 'ojp-report-sheet__head' }, [h('div', {}, [h('p', { className: 'ojp-report-sheet__meta', text: data.activity }), h('h2', { text: '학생 작성 내용' })]), h('div', { className: 'ojp-report-sheet__student', text: student })]),
            ]);
            article.style.cssText = 'height:auto;max-height:none;overflow:visible;break-before:page;break-inside:auto';
            sections.forEach(function (part) {
                var text = h('pre', { text: part.text });
                text.style.cssText = 'white-space:pre-wrap;overflow-wrap:anywhere;word-break:break-word;max-height:none;overflow:visible';
                article.appendChild(h('section', { className: 'ojp-report-sheet__section' }, [h('h3', { text: part.label }), text]));
            });
            return article;
        }
        function studentWorkSections(project, report) {
            return request('/projects/' + project.id + '/learners/' + report.userId + '?view=submissions').then(function (data) {
                var original = (data.submissions || []).find(function (s) { return Number(s.id) === Number(report.submissionId); });
                if (!original) { throw new Error('Missing original'); }
                if ((original.userId !== undefined && Number(original.userId) !== Number(report.userId))
                    || (report.attemptNo !== undefined && original.attemptNo !== report.attemptNo)
                    || (report.submittedAt !== undefined && original.submittedAt !== report.submittedAt)
                    || (report.contentHash !== undefined && original.contentHash !== undefined && original.contentHash !== report.contentHash)) {
                    var changed = new Error('보고서와 제출 원문이 달라 출력하지 않았습니다. 새로고침 후 다시 출력하세요.');
                    changed.sourceChanged = true; throw changed;
                }
                var starter = new Map((project.starter || []).map(function (cell) { return [cell.id, cell]; })), sections = [];
                (original.snapshot || []).forEach(function (cell, index) {
                    var origin = starter.get(cell.id), role = origin ? origin.role : cell.role;
                    if ((role || 'work') !== 'work' || cell.locked || (origin && (origin.locked || origin.code === cell.code)) || !['code', 'text'].includes(cell.type) || typeof cell.code !== 'string' || !cell.code.trim()) { return; }
                    sections.push({ label: (cell.type === 'code' ? '코드 셀 ' : '작성 셀 ') + (index + 1), text: cell.code });
                });
                (project.settings.reflection || []).forEach(function (question, index) {
                    var answer = (original.reflection || {})[question.id];
                    if (typeof answer === 'string' && answer.trim()) { sections.push({ label: '회고 응답 ' + (index + 1), text: answer }); }
                });
                return sections.length ? sections : [{ label: '학생 작성 내용', text: '이 제출에 저장된 학생 작성 내용이 없습니다.' }];
            }).catch(function (error) { if (error.sourceChanged) { throw error; } return [{ label: '학생 작성 내용', text: '학생 작성 원문을 불러오지 못했습니다. 권한 또는 제출 기록을 다시 확인하세요.' }]; });
        }
        function printWorkOption() {
            var input = h('input', { type: 'checkbox' });
            return { input: input, label: h('label', { className: 'ocl-check' }, [input, '학생 작성 내용 포함']) };
        }
        /** OJP.printReports when the platform has it; otherwise a print window with the same classes. */
        function printSheets(nodes, title) {
            if (window.OJP && typeof window.OJP.printReports === 'function') { return window.OJP.printReports(nodes, { title: title }); }
            var win = window.open('', '_blank');
            if (!win) { message('인쇄 창이 차단되었습니다. 팝업을 허용한 뒤 다시 누르세요.', 'error'); return false; }
            var doc = win.document;
            doc.open();
            doc.write('<!doctype html><html lang="ko"><head><meta charset="utf-8"><title></title><style>' + PRINT_CSS + '</style></head><body></body></html>');
            doc.close();
            doc.title = title;
            nodes.forEach(function (node) { doc.body.appendChild(doc.importNode(node, true)); });
            win.focus();
            win.print();
            return true;
        }
        /** 학생별 보고서 출력: checked learners, or everyone with a submission record. One A4 page each. */
        function printStudentReports(project, rows, chosen, trigger, includeStudentWork) {
            var base = bulkBase(rows, chosen);
            if (!base.length) { message('출력할 제출·평가 기록이 없습니다.', 'error'); return Promise.resolve(); }
            if (trigger) { trigger.disabled = true; }
            var meta = null, sheets = [], skipped = 0;
            return chunks(base.map(function (r) { return r.submissionId; })).reduce(function (chain, ids) {
                return chain.then(function () {
                    return request('/projects/' + project.id + '/report-sheets?submissionIds=' + ids.join(',')).then(function (data) {
                        meta = meta || data; sheets = sheets.concat(data.sheets); skipped += data.skipped;
                    });
                });
            }, Promise.resolve()).then(async function () {
                var nodes = [];
                for (var report of sheets) {
                    nodes.push(reportSheet(meta, report));
                    if (includeStudentWork) { nodes.push(studentWorkSheet(project, report.displayName, await studentWorkSections(project, report))); }
                }
                if (skipped) { message(skipped + '명은 권한이 없거나 기록이 바뀌어 출력하지 않았습니다.', 'error'); }
                printSheets(nodes, meta.title + ' · 학생별 보고서');
            }).catch(fail).finally(function () { if (trigger) { trigger.disabled = false; } });
        }
        /** Every roster page (report stage: no table to pick from). */
        function loadRoster(project) {
            var all = [];
            function page(cursor, rosterRevision) {
                var query = cursor ? '?cursor=' + encodeURIComponent(cursor) + '&rosterRevision=' + encodeURIComponent(rosterRevision) : '';
                return request('/projects/' + project.id + '/learners' + query).then(function (data) {
                    all = all.concat(data.rows);
                    return data.nextCursor ? page(data.nextCursor, data.rosterRevision) : all;
                });
            }
            return page('', null);
        }

        var ROSTER_LABELS = { not_started: '시작 전', in_progress: '작성 중', submitted: '채점 대기', graded: '채점 완료(비공개)', released: '결과 공개' };
        var CHECK_LABELS = { off: '미확인', outdated: '다시 확인', done: '확인함', failed: '확인 실패' };

        function deployedRubric(project) {
            var heading = h('h2', {id:'ocl-deployed-rubric-title', text:'평가 기준 · 배포본'});
            var box = h('section', {className:'ocl-deployed-rubric'}, heading);
            var criteria = project.rubric.criteria || [];
            if (!criteria.length) {
                box.appendChild(h('dl', {}, [h('dt', {text:'총점'}), h('dd', {text:P.formatPoints(project.maxScore)+'점'})]));
                return box;
            }
            var table = h('table', {'aria-labelledby':heading.id},
                h('thead', {}, h('tr', {}, [h('th', {scope:'col', text:'수행 수준'}), h('th', {scope:'col', text:'점수'})])));
            criteria.forEach(function (criterion) {
                var group = h('tbody', {}, h('tr', {}, h('th', {scope:'rowgroup',colspan:'2',text:criterion.title})));
                criterion.levels.forEach(function (level) {
                    var label = h('th', {scope:'row',text:level.label});
                    if (level.description) label.appendChild(h('span', {className:'ocl-rubric-description',text:level.description}));
                    group.appendChild(h('tr', {}, [label, h('td', {text:level.points+'점'})]));
                });
                table.appendChild(group);
            });
            box.appendChild(table);
            return box;
        }

        /**
         * Grading workbench (1.7.0): checked learners on the left, the selected
         * learner's submission on the right, bulk actions on top — the same
         * shape as the AI Dashboard evaluation screen.
         */
        function showAssignment(id) {
            var stages = Object.assign({overview:'활동 개요',publish:'공개'},phaseNames);
            var stage = new URLSearchParams(location.search).get('stage');
            if (!Object.hasOwn(stages, stage)) { stage = 'submissions'; }
            request('/projects/' + id + (stage === 'submissions' || stage === 'overview' ? '?view='+stage : '')).then(function (project) {
                if (project.kind !== 'assignment') { go('editor', id, true); return; }
                root.querySelector('[data-field="heading"]').textContent = project.title;
                app.textContent = '';
                var settings = project.settings;
                if(window.OJP&&window.OJP.participation&&project.participationScope&&headerActions){var monitor=button('참여 현황 · 이탈/연결 확인',function(e){var trigger=e.currentTarget;sheetTitle.textContent='평가 참여 현황';sheet.body.replaceChildren();var node=h('div');sheet.body.appendChild(node);var controller=window.OJP.participation.mountMonitor(node,{scope:project.participationScope});var dialog=sheet.body.closest('dialog');if(dialog)dialog.addEventListener('close',function(){controller.destroy();},{once:true});sheet.open(trigger);});setTimeout(function(){if(headerActions.isConnected)headerActions.appendChild(monitor);},0);}
                var checkOn = !!(settings.verification && settings.verification.mode === 'browser');
                // Item actions sit at the right of the page header (D-011).
                if (headerActions) {
                    headerActions.textContent = '';
                    [
                        button('세부 설정', function (e) { var trigger=e.currentTarget; request('/projects/'+id).then(function(full){openAssignmentSettings(full,trigger);}).catch(fail); }),
                        button(project.status === 'archived' ? '복원' : '보관', function () {
                            request('/projects/' + project.id + '/status', { method: 'POST', body: { archived: project.status !== 'archived' } }).then(function () { route(); }).catch(fail);
                        }, 'plain'),
                        button('템플릿으로 복제', function () { copy(project); }, 'plain'),
                    ].forEach(function (el) { headerActions.appendChild(el); });
                }
                var meta=h('p', { className: 'ocl-project-meta', text: [
                    project.context ? project.context.label + (project.legacyClassTarget ? ' (이전 수업 대상)' : '') : null,
                    settings.dueAt ? '마감 ' + P.formatDate(settings.dueAt) : '마감 없음',
                    '최대 제출 ' + settings.maxSubmissions + '회',
                    stage !== 'submissions' ? '만점 ' + P.formatPoints(project.maxScore) : null,
                    checkOn ? '실행 확인 사용' : null,
                    project.status === 'archived' ? '보관됨 (학생 목록에서 숨김)' : null,
                ].filter(Boolean).join(' · ') });

                trackDirty = false;
                app.appendChild(stageLinks(Object.keys(phaseNames).map(function (key) {
                    return [stages[key],key==='report' && project.legacyClassTarget ? null : assignmentUrl(id,key)];
                }), stage==='publish'?stages.grade:stages[stage]));
                if(stage==='deploy'){
                    app.append(h('h2',{text:'배포된 프로젝트'}),meta);
                    if(project.canClose) app.appendChild(button('배포 설정',function(e){openAssignmentSettings(project,e.currentTarget);}));
                    return;
                }
                if(stage==='criteria'){app.appendChild(deployedRubric(project));return;}
                if(stage==='write'||stage==='review'){
                    app.appendChild(h('h2',{text:(stage==='write'?'노트북 설계':phaseNames[stage])+' · 배포본'}));
                    var criteria=project.rubric.criteria||[], steps=project.brief.steps||[];
                    if(stage==='write'){
                        app.appendChild(h('p',{text:project.brief.description}));
                        steps.forEach(function(s){app.appendChild(h('section',{},[h('h3',{text:s.title}),h('p',{text:s.body})]));});
                        (project.starter||[]).forEach(function(cell){app.appendChild(h('pre',{},h('code',{text:cell.code})));});
                    }else{
                        if(!criteria.length)app.appendChild(h('p',{text:'총점 '+P.formatPoints(project.maxScore)+'점'}));
                        criteria.forEach(function(c){app.appendChild(h('section',{},[h('h3',{text:c.title}),
                            h('p',{text:steps.filter(function(s){return (s.criterionIds||[]).includes(c.id);}).map(function(s){return s.title;}).join(' · ')||'연결된 단계 없음'})]));});
                        if(stage==='review') {
                            if(!criteria.length) app.appendChild(h('ol',{},steps.map(function(s){return h('li',{text:s.title});})));
                            app.appendChild(meta);
                        }
                    }
                    return;
                }
                if(stage==='grade' || stage==='publish')app.appendChild(h('a',{className:'ojp-action-link',href:assignmentUrl(id,stage==='publish'?'grade':'publish'),text:stage==='publish'?'학생별 평가로':'학생 결과 공개 관리'}));
                if(stage==='overview'){ app.append(activityOverview(project),deploymentInventory(id));return; }
                var nativeHost=app;
                if(stage==='publish') {
                    var publicHost=h('section',{className:'ocl-common-documents','aria-label':'학생 결과 공개'});
                    app.appendChild(publicHost);
                    mountDocuments(publicHost,id,Number(new URL(location.href).searchParams.get('user_id'))||0,'publication');
                    nativeHost=h('details',{className:'ocl-legacy-publication'},h('summary',{text:'기존 점수 공개 도구'}));
                    app.appendChild(nativeHost);
                }
                if (stage === 'report') {
                    var commonHost=h('section',{className:'ocl-common-documents','aria-label':'피드백·특기사항·보고서'});app.appendChild(commonHost);mountDocuments(commonHost,id,Number(new URL(location.href).searchParams.get('user_id'))||0,'report');
                    var legacyReport=h('details',{className:'ocl-legacy-report'},h('summary',{text:'기존 수업 보고서·특기사항 도구'}));app.appendChild(legacyReport);
                    if (project.legacyClassTarget) {
                        legacyReport.appendChild(h('p', {text: '이전 수업 대상입니다. 그룹에 다시 배정한 뒤 보고서를 작성할 수 있습니다.'}));
                    } else {
                        // D-016: the report stage acts on every learner with a record (no table to check here).
                        var reportRows = null;
                        var count = h('span', { className: 'ocl-help ojp-bulk-approve__count', text: '전체 명단 확인 중…' });
                        var withRoster = function (trigger, work) {
                            trigger.disabled = true;
                            (reportRows ? Promise.resolve(reportRows) : loadRoster(project)).then(function (all) { reportRows = all; return work(all); })
                                .catch(fail).finally(function () { trigger.disabled = false; });
                        };
                        var refreshRows = function () { reportRows = null; loadRoster(project).then(function (all) { reportRows = all; count.textContent = '전체 ' + all.length + '명 · 제출 ' + bulkBase(all, []).length + '명'; }).catch(function () { count.textContent = ''; }); };
                        var reportPrintWork = printWorkOption(), reportPublication = publicationOptions(project);
                        legacyReport.appendChild(h('div', { className: 'ocl-workbench-bar ojp-bulk-approve', role: 'toolbar', 'aria-label': '일괄 처리' }, [
                            count,
                            h('div', { className: 'ocl-card-actions' }, [
                                button('특기사항 일괄 승인', function (e) { var t = e.currentTarget; withRoster(t, function (all) { return noteBulkFlow(project, all, [], t, refreshRows); }); }),
                                reportPublication.node,
                                button('결과 일괄 공개', function (e) { var t = e.currentTarget, options = reportPublication.values(); withRoster(t, function (all) { return bulkFlow(project, 'release', all, [], t, refreshRows, options); }); }, 'primary'),
                                h('span', { className: 'ocl-card-actions' }, [reportPrintWork.label, button('학생별 보고서 출력', function (e) { var t = e.currentTarget, include = reportPrintWork.input.checked; withRoster(t, function (all) { return printStudentReports(project, all, [], null, include); }); })]),
                            ]),
                        ]));
                        refreshRows();
                        showReport(project,legacyReport);
                    }
                    return;
                }
                var submissionsOnly = stage === 'submissions';
                var publishing = stage === 'publish';
                var receiptLabels = ['학생', '제출 상태', '최근 제출 시각', '제출 원문'];
                nativeHost.appendChild(h('h2',{text: submissionsOnly ? '학생별 제출 현황' : publishing ? '학생 결과 공개' : '학생별 평가'}));
                var rows = [];
                var selected = {};
                var current = null;
                var aiAvailable = false;
                var listEl = h('ul', { className: 'ocl-workbench-items', 'aria-label': '학생 목록' });
                var detail = h('section', { className: 'ocl-workbench-detail', 'aria-live': 'polite' }, h('p', { className: 'ocl-empty', text: '왼쪽 목록에서 학생을 고르세요.' }));
                var counter = h('span', { className: 'ocl-help', text: '선택 0명' });
                var selectAll = h('input', { type: 'checkbox', id: 'ocl-select-all', 'aria-label': '보이는 학생 모두 선택' });
                var filter = select('', [['', '전체'], ['submitted', '채점 대기'], ['graded', '채점 완료(비공개)'], ['released', '결과 공개'], ['in_progress', '작성 중'], ['not_started', '시작 전'], ['check_failed', '확인 실패'], ['check_off', '미확인']], function () { renderList(); });
                if (submissionsOnly) {
                    filter = select('', [['','전체'],['yes','제출'],['no','미제출']], renderList);
                }
                filter.setAttribute('aria-label', '상태로 거르기');
                var search = h('input', { type: 'search', className: 'ojp-input', placeholder: '학생 찾기', 'aria-label': '학생 찾기' });
                search.addEventListener('input', function () { renderList(); });
                var aiButton = button('AI 초안 요청', function (e) { bulkAi(e.currentTarget); }, null, { hidden: true });
                var summary = h('div', { className: 'ocl-summary-chips', 'aria-live': 'polite' });

                function visibleRows() {
                    var term = search.value.trim().toLowerCase();
                    return rows.filter(function (row) {
                        if (term && row.displayName.toLowerCase().indexOf(term) < 0) { return false; }
                        if (submissionsOnly) { return !filter.value || (filter.value === 'yes') === !!row.submissionId; }
                        if (filter.value === 'check_failed') { return row.checkStatus === 'failed'; }
                        if (filter.value === 'check_off') { return !!row.submissionId && (row.checkStatus === 'off' || row.checkStatus === 'outdated'); }
                        return !filter.value || row.state === filter.value;
                    });
                }
                function selectedIds() {
                    return rows.filter(function (row) { return selected[row.userId] && row.submissionId; }).map(function (row) { return row.submissionId; });
                }
                function eligible(row) { return !!row.submissionId; }
                function chosenRows() { return rows.filter(function (row) { return selected[row.userId] && row.submissionId; }); }
                function updateCounter() {
                    var count = selectedIds().length;
                    counter.textContent = '선택 ' + count + '명 / 전체 ' + rows.length + '명';
                    var visible = visibleRows().filter(eligible);
                    selectAll.checked = visible.length > 0 && visible.every(function (row) { return selected[row.userId]; });
                }
                function renderSummary() {
                    var counts = {};
                    rows.forEach(function (row) { counts[row.state] = (counts[row.state] || 0) + 1; });
                    summary.textContent = '';
                    if (submissionsOnly) {
                        var n = rows.filter(function (r) { return !!r.submissionId; }).length;
                        summary.textContent = '제출 ' + n + '명 · 미제출 ' + (rows.length - n) + '명';
                        return;
                    }
                    Object.keys(ROSTER_LABELS).forEach(function (key) {
                        summary.appendChild(h('span', { className: 'ojp-status-badge ocl-state ocl-state--' + key, text: ROSTER_LABELS[key] + ' ' + (counts[key] || 0) }));
                    });
                }
                function receiptFor(row) {
                    var submitted=!!row.submissionId, stamp=submitted && row.submittedAt;
                    var original, evidence;
                    if(submitted){
                        original=h('section',{id:'ocl-original-'+row.userId,hidden:true,'aria-label':row.displayName+' 제출 원문',className:'ocl-receipt-original'});
                        evidence=button('원문 열기',function(){
                            var opening=original.hidden;
                            original.hidden=!opening;
                            evidence.textContent=opening?'원문 닫기':'원문 열기';
                            evidence.setAttribute('aria-label',row.displayName+' '+evidence.textContent);
                            evidence.setAttribute('aria-expanded',String(opening));
                            if(opening) renderLearner(original,project,row,null,true,false);
                            else original.replaceChildren();
                        },'plain',{'aria-expanded':'false','aria-controls':original.id,'aria-label':row.displayName+' 원문 열기'});
                    }
                    var values=[
                        h('strong',{text:row.displayName}),
                        h('span',{className:'ojp-status-badge',text:submitted?'제출':'미제출'}),
                        stamp ? h('time',{datetime:stamp.replace(' ','T'),title:stamp,text:stamp.slice(0,16).replace('T',' ')}) : '기록 없음',
                        evidence || '제출본 없음'
                    ];
                    return h('li',{className:'ocl-receipt-row'},[
                        h('dl',{className:'ocl-receipt-fields'},values.map(function(value,i){
                            return h('div',{},[h('dt',{text:receiptLabels[i]}),h('dd',{},value)]);
                        })),original
                    ]);
                }
                function itemFor(row) {
                    if (submissionsOnly) return receiptFor(row);
                    var box = h('input', { type: 'checkbox', 'aria-label': row.displayName + ' 선택', disabled: !eligible(row) });
                    box.checked = !!selected[row.userId];
                    box.addEventListener('change', function () { selected[row.userId] = box.checked; updateCounter(); });
                    var badges = [h('span', { className: 'ojp-status-badge ocl-state ocl-state--' + row.state, text: ROSTER_LABELS[row.state] || row.state })];
                    if(row.draftSaved)badges.push(h('span',{className:'ojp-status-badge',text:'초안 저장'}));
                    if (checkOn && row.submissionId) {
                        badges.push(h('span', { className: 'ojp-status-badge ocl-check-state ocl-check-state--' + row.checkStatus, text: CHECK_LABELS[row.checkStatus] || row.checkStatus }));
                    }
                    var open = h('button', { type: 'button', className: 'ocl-workbench-row' + (current === row.userId ? ' is-current' : ''), 'aria-current': current === row.userId ? 'true' : null,'data-ocl-student':String(row.userId) }, [
                        h('span', { className: 'ocl-workbench-name', text: row.displayName }),
                        h('span', { className: 'ocl-workbench-badges' }, badges),
                        h('span', { className: 'ocl-workbench-score', text: row.score === null || row.score === undefined ? '-' : P.formatPoints(row.score) + (row.released ? '' : ' (비공개)') }),
                    ]);
                    open.addEventListener('click', async function () {
                        var existing=detail.querySelector('[data-native-grade]');
                        if(current!==row.userId&&existing&&existing.dataset.gradeDirty==='1'){var decision=await gradeLeaveChoice();if(decision==='cancel')return;if(decision==='save'){try{await existing.__saveGradeDraft();if(existing.dataset.gradeDirty==='1')throw Error('저장 중 바뀐 입력이 있습니다. 다시 저장하세요.');}catch(problem){message(problem.message,'error');return;}}}
                        current = row.userId;rememberStudent(row.userId);
                        Array.prototype.forEach.call(listEl.querySelectorAll('.ocl-workbench-row'), function (el) { el.classList.remove('is-current'); el.removeAttribute('aria-current'); });
                        open.classList.add('is-current');
                        open.setAttribute('aria-current', 'true');
                        renderLearner(detail, project, row, function (updated) {
                            Object.assign(row, updated);
                            renderSummary();
                            var fresh = itemFor(row);
                            li.replaceWith(fresh);
                            li = fresh;
                        }, publishing, publishing, load, function(){var order=visibleRows().filter(eligible),at=order.findIndex(function(r){return r.userId===current;}),next=order[at+1];if(!next){message('명단의 마지막 학생입니다.');return;}var target=listEl.querySelector('[data-ocl-student="'+next.userId+'"]');if(target){target.click();detail.querySelector('h2')?.focus({preventScroll:true});}});
                    });
                    var li = h('li', { className: 'ocl-workbench-item' }, [box, open]);
                    return li;
                }
                function renderList() {
                    listEl.textContent = '';
                    var visible = visibleRows();
                    if (!visible.length) { listEl.appendChild(h('li', { className: 'ocl-empty', text: rows.length ? '조건에 맞는 학생이 없습니다.' : '배정 대상에 학생이 없습니다.' })); }
                    visible.forEach(function (row) { listEl.appendChild(itemFor(row)); });
                    updateCounter();
                }
                selectAll.addEventListener('change', function () {
                    visibleRows().forEach(function (row) { if (eligible(row)) { selected[row.userId] = selectAll.checked; } });
                    renderList();
                });
                var rosterLoading = false;
                function load() {
                    if (rosterLoading) return Promise.resolve();
                    rosterLoading = true;
                    rows = []; selected = {};
                    function page(cursor, rosterRevision) {
                        var query = cursor ? '?cursor=' + encodeURIComponent(cursor) + '&rosterRevision=' + encodeURIComponent(rosterRevision) : '';
                        if (submissionsOnly) query += (query ? '&' : '?') + 'view=submissions';
                        return request('/projects/' + project.id + '/learners' + query).then(function (data) {
                            rows = rows.concat(data.rows);
                            aiAvailable = data.aiAvailable === true && (project.settings.specialNotes || {}).gradeHints !== false;
                            return data.nextCursor ? page(data.nextCursor, data.rosterRevision) : null;
                        });
                    }
                    return page('', null).then(function () {
                        aiButton.hidden = !aiAvailable;
                        renderSummary();
                        renderList();
                        var wanted=current || Number(new URLSearchParams(location.search).get('user_id'));
                        var opener=listEl.querySelector('[data-ocl-student="'+wanted+'"]');if(opener)opener.click();
                    }).catch(fail).finally(function(){rosterLoading=false;});
                }
                function requireSelection() {
                    var ids = selectedIds();
                    if (!ids.length) { message('먼저 목록에서 제출한 학생을 선택하세요.', 'error'); }
                    return ids;
                }
                function showResults(title, data, trigger) {
                    sheetTitle.textContent = title;
                    sheet.body.textContent = '';
                    sheet.body.appendChild(h('p', { text: '처리 ' + data.done + '건, 건너뜀 ' + data.skipped + '건' }));
                    var skipped = data.results.filter(function (item) { return item.outcome !== 'done'; });
                    if (skipped.length) {
                        var names = {};
                        rows.forEach(function (row) { if (row.submissionId) { names[row.submissionId] = row.displayName; } });
                        sheet.body.appendChild(h('ul', { className: 'ocl-bulk-skipped' }, skipped.map(function (item) {
                            return h('li', {}, [h('strong', { text: (names[item.id] || ('#' + item.id)) + ': ' }), item.reason]);
                        })));
                    }
                    sheet.open(trigger);
                    load();
                }
                function bulk(action, extra, title, trigger) {
                    var ids = requireSelection();
                    if (!ids.length) { return Promise.resolve(); }
                    return request('/projects/' + project.id + '/bulk', { method: 'POST', body: Object.assign({ action: action, submissionIds: ids }, extra || {}) })
                        .then(function (data) { showResults(title, data, trigger); })
                        .catch(fail);
                }
                function bulkAi(trigger) {
                    var ids = requireSelection();
                    if (!ids.length) { return; }
                    request('/projects/' + project.id + '/submissions/' + ids[0] + '/ai').then(function (st) {
                        sheetTitle.textContent = 'AI 초안 요청 (' + ids.length + '명)';
                        sheet.body.textContent = '';
                        if (!st.installed || st.reason || !st.routingReady) {
                            sheet.body.appendChild(h('p', { className: 'ocl-help', text: st.reason ? (AI_REASONS[st.reason] || AI_REASONS.gateway_failed) : aiMessage(st.code || 'assessment_routing_required') }));
                            sheet.open(trigger);
                            return;
                        }
                        var agree = h('input', { type: 'checkbox', id: 'ocl-bulk-ai-agree' });
                        var send = h('button', { type: 'button', className: 'ojp-button ojp-button--primary', text: ids.length + '명 AI 초안 요청', disabled: true });
                        agree.addEventListener('change', function () { send.disabled = !agree.checked; });
                        send.addEventListener('click', function () {
                            send.disabled = true;
                            sheet.close();
                            bulk('ai_request', { approved: true, routingFingerprint: st.consentFingerprint }, 'AI 초안 요청 결과', trigger);
                        });
                        sheet.body.appendChild(h('p', { text: '선택한 학생의 최근 제출마다 과제 설명과 단계, 코드·텍스트 셀, ' + (checkOn ? '교사 환경 재실행 결과, ' : '텍스트 실행 출력, ') + '회고를 AI 활동지를 거쳐 외부 AI로 보냅니다.' }));
                        sheet.body.appendChild(h('p', { className: 'ocl-help', text: '학생 이름·계정, 그래프 이미지, 힌트, 예시 답안은 보내지 않습니다. 코드와 회고 본문은 그대로 전송됩니다. AI 활동지가 차례대로 처리하며, 이미 같은 내용으로 요청한 제출은 다시 보내지 않습니다.' }));
                        sheet.body.appendChild(h('span', { className: 'ocl-check' }, [agree, h('label', { for: 'ocl-bulk-ai-agree', text: '위 내용을 외부 AI로 보내는 데 동의합니다' })]));
                        sheet.body.appendChild(h('div', { className: 'ocl-form-actions' }, [send]));
                        sheet.open(trigger);
                    }).catch(fail);
                }
                function runBulk(action, trigger) {
                    trigger.disabled = true;
                    bulkFlow(project, action, rows, chosenRows(), trigger, load, action === 'release' ? publishPublication.values() : undefined).catch(fail).finally(function () { trigger.disabled = false; });
                }

                var actions = [];
                if (checkOn) {
                    actions.push(button('제출물 확인 실행', function () {
                        var ids = selectedIds();
                        window.open(config.verifyUrl + '?project=' + encodeURIComponent(project.id) + (ids.length ? '&ids=' + ids.join(',') : ''), '_blank', 'noopener');
                    }, 'tinted'));
                }
                actions.push(aiButton);
                // D-016: score approval (suggestions only, so it follows the 점수 제안 setting), feedback approval, release.
                if ((project.settings.specialNotes || {}).gradeHints !== false) { actions.push(button('점수 일괄 승인', function (e) { runBulk('approve_score', e.currentTarget); })); }
                actions.push(button('피드백 일괄 승인', function (e) { runBulk('approve_feedback', e.currentTarget); }));
                actions.push(button('새로고침', function () { load(); }, 'plain'));
                var publishPrintWork = printWorkOption(), publishPublication = publicationOptions(project);
                var publishActions = [
                    publishPublication.node,
                    button('결과 일괄 공개', function (e) { runBulk('release', e.currentTarget); }, 'primary'),
                    h('span', { className: 'ocl-card-actions' }, [publishPrintWork.label, button('학생별 보고서 출력', function (e) { printStudentReports(project, rows, chosenRows(), e.currentTarget, publishPrintWork.input.checked); })]),
                ];
                counter.className = 'ocl-help ojp-bulk-approve__count';

                nativeHost.appendChild(summary);
                if (!submissionsOnly) { nativeHost.appendChild(h('div', { className: 'ocl-workbench-bar ojp-bulk-approve', role: 'toolbar', 'aria-label': '일괄 처리' }, [
                    h('span', { className: 'ocl-check' }, [selectAll, h('label', { for: 'ocl-select-all', text: '모두 선택' })]),
                    counter,
                    h('div', { className: 'ocl-card-actions' }, publishing ? publishActions : actions),
                ])); }
                if (!submissionsOnly) { nativeHost.appendChild(h('p', { className: 'ocl-help', text: '체크한 학생이 없으면 처리할 수 있는 전체 학생에게 적용합니다. 점수 승인 → 피드백 승인 → 결과 공개는 각각 따로 실행합니다.' })); }
                if(submissionsOnly) nativeHost.appendChild(h('section',{className:'ocl-receipts','aria-label':'제출 명단','data-ojp-teacher-receipts':''},[
                    h('div',{className:'ocl-workbench-filters'},[filter,search,button('새로고침',function(event){
                        var refresh=event.currentTarget;refresh.disabled=true;message('');listEl.replaceChildren();summary.replaceChildren();
                        load().finally(function(){refresh.disabled=false;});
                    },'plain')]),
                    h('div',{className:'ocl-receipt-head','aria-hidden':'true'},receiptLabels.map(function(label){return h('span',{text:label});})),
                    listEl
                ]));
                else {var workbench=h('div', { className: 'ocl-workbench'+(root.dataset.gradingRosterCollapsed==='true'?' is-roster-collapsed':''), 'data-native-grading':publishing?'publication':'grading' }, [
                    h('aside', { className: 'ocl-workbench-list' }, [h('div', { className: 'ocl-workbench-filters' }, [filter, search]), listEl]),
                    detail,
                ]);var fold=button('학생 명단 접기',function(){var closed=workbench.classList.toggle('is-roster-collapsed');root.dataset.gradingRosterCollapsed=String(closed);workbench.querySelector('aside').hidden=closed;fold.textContent=closed?'학생 명단 펼치기':'학생 명단 접기';fold.setAttribute('aria-expanded',String(!closed));},'plain',{'aria-expanded':'true'});if(root.dataset.gradingRosterCollapsed==='true'){workbench.querySelector('aside').hidden=true;fold.textContent='학생 명단 펼치기';fold.setAttribute('aria-expanded','false');}nativeHost.append(fold,workbench);}
                load();
            }).catch(function (error) { app.textContent = ''; fail(error); });
        }

        function showReport(project, reportHost) {
            reportHost=reportHost||app;
            var path = '/projects/' + project.id + '/report';
            var labels = {evidence:'활동 결과와 근거', observations:'관찰한 점', nextSteps:'다음 수업에서 보완할 점'};
            var inputs = {}, revision = 0, canEdit = false, busy = false;
            var status = h('p', {className:'ocl-help', role:'status', text:'저장본을 확인하는 중…'});
            var panel = h('section', {className:'ocl-deployment-report','data-ojp-teacher-report':''}, [h('h2', {text:'배포 보고서 · 교사 전용'}), status]);
            reportHost.appendChild(panel);
            var appendix = h('section', {'aria-label':'교사 보고서에 포함한 세특'});
            if (project.canClose && !project.closed) {
                var closeActivity=button('활동 마감',async function(){
                    if (!await P.confirm({title:'이 그룹의 활동을 마감할까요?',message:'추가 제출을 닫습니다. 확정 평가와 선택한 근거가 있는 학생만 기록을 준비할 수 있습니다. 점수는 공개하지 않습니다.',confirmLabel:'활동 마감'})) { return; }
                    closeActivity.disabled=true;
                    try {
                        var closed=await request('/projects/'+project.id+'/close',{method:'POST',body:{revision:project.revision}});
                        project.closed=true;project.revision=closed.revision;project.settings.dueAt=closed.dueAt;
                        closeActivity.replaceWith(h('p',{text:'활동 마감 · '+P.formatDate(closed.dueAt)}));
                        refreshAppendix();
                    } catch(e){closeActivity.disabled=false;fail(e);}
                });
                panel.appendChild(closeActivity);
            }
            var picker = h('div', {hidden:true});
            var choose = button('세특 · 교사 전용', async function () {
                if (picker.childElementCount) { picker.hidden = !picker.hidden; return; }
                choose.disabled = true;
                try {
                    var students = [], query = '', seen = new Set();
                    do {
                        if (seen.has(query)) { throw new Error('명단을 다시 불러오세요.'); }
                        seen.add(query);
                        var page = await request('/projects/'+project.id+'/learners'+query);
                        students.push.apply(students, page.rows);
                        query = page.nextCursor ? '?cursor='+encodeURIComponent(page.nextCursor)+'&rosterRevision='+encodeURIComponent(page.rosterRevision) : '';
                    } while (query);
                    if (students.length) {
                        var who = h('select', {className:'ojp-select'}, students.map(function (s) {
                            return h('option',{value:s.userId,text:s.displayName+' · '+(!s.submissionId?'미제출':s.score==null?'평가 미확정':'평가 확정')});
                        }));
                        picker.append(field('학생',who), button('학생별 특기사항',function (e) {
                            var student = students.find(function (s) { return String(s.userId) === who.value; });
                            openSpecialNote(project,student,e.currentTarget,refreshAppendix);
                        }));
                    } else { picker.textContent='이 그룹에 학생이 없습니다.'; }
                    picker.hidden=false;
                } catch (e) { fail(e); } finally { choose.disabled=false; }
            });
            panel.append(choose, picker, appendix);
            function showAppendix(notes) {
                appendix.replaceChildren();
                if (notes.length) {
                    appendix.appendChild(h('h3',{text:'교사 보고서에 포함한 세특'}));
                    notes.forEach(function (n) { appendix.append(h('h4',{text:n.name}),h('p',{text:n.text})); });
                }
            }
            function refreshAppendix() {
                request(path).then(function (data) { showAppendix(data.includedNotes || []); }).catch(function (e) { appendix.textContent=e.message; });
            }
            var summary = h('div', {'aria-label':'최근 제출 집계'});
            panel.appendChild(summary);
            request(path + '/summary').then(function (data) {
                summary.appendChild(h('h3', {text:'최근 제출 집계'}));
                summary.appendChild(h('ul', {}, data.summary.map(function (line) { return h('li', {text:line}); })));
            }).catch(function (error) { summary.textContent = error.message; });
            var fill = button('활동 근거로 초안 채우기', async function () {
                if (inputs.evidence.value && !await P.confirm({title:'활동 근거를 다시 채울까요?', message:'활동 결과와 근거만 바뀝니다. 관찰과 보완 기록은 유지됩니다.', confirmLabel:'초안 채우기'})) { return; }
                act(async function () {
                    inputs.evidence.value = (await request(path + '/draft')).evidence;
                    editorDirty = true;
                    status.textContent = '근거 초안 · 아직 저장하지 않음';
                });
            }, 'tinted');
            panel.appendChild(fill);
            Object.keys(labels).forEach(function (key) {
                var el = h('textarea', {className:'ojp-input', rows:key === 'evidence' ? 10 : 3, maxlength:key === 'evidence' ? 150000 : 6000});
                inputs[key] = el;
                el.addEventListener('input', function () { editorDirty = true; status.textContent = '수정 중 · 아직 저장하지 않음'; });
                panel.appendChild(field(labels[key], el));
            });
            var save = button('보고서 저장', function () {
                act(async function () {
                    var body = {revision:revision};
                    Object.keys(labels).forEach(function (k) { body[k] = inputs[k].value; });
                    apply(await request(path, {method:'PUT', body:body}));
                });
            }, 'primary');
            var download = button('저장본 내려받기', function () {
                act(async function () {
                    var data = await request(path), doc = data.document;
                    if (!doc) { throw new Error('내려받을 저장본이 없습니다.'); }
                    var lines = [doc.title + ' · ' + doc.group, '교사 전용 · 저장본 ' + data.revision + ' · ' + doc.savedAt];
                    Object.keys(labels).forEach(function (key) { lines.push(labels[key] + '\n' + doc[key]); });
                    if (data.includedNotes && data.includedNotes.length) {
                        lines.push('학생별 특기사항 · 교사 전용');
                        data.includedNotes.forEach(function (note) { lines.push(note.name+'\n'+note.text); });
                    }
                    var url = URL.createObjectURL(new Blob([lines.join('\n\n')], {type:'text/plain;charset=utf-8'}));
                    var link = h('a', {href:url, download:'코드랩-보고서-' + project.id + '-v' + data.revision + '.txt'});
                    document.body.appendChild(link); link.click(); link.remove();
                    window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
                });
            });
            var reopen = button('저장본 다시 열기', async function () {
                if (editorDirty && !await P.confirm({title:'서버 저장본을 다시 열까요?', message:'저장하지 않은 입력은 사라집니다.', confirmLabel:'다시 열기'})) { return; }
                act(async function () { apply(await request(path)); });
            }, 'plain');
            panel.appendChild(h('div', {className:'ocl-form-actions'}, [save, download, reopen]));
            function apply(data) {
                revision = data.revision; canEdit = data.canEdit; editorDirty = false;
                if (data.includedNotes) { showAppendix(data.includedNotes); }
                Object.keys(labels).forEach(function (key) { inputs[key].value = data.document ? data.document[key] : ''; });
                status.textContent = data.document ? '저장본 ' + revision + ' · ' + data.document.savedAt : '저장된 보고서 없음';
            }
            function toggle() {
                fill.disabled = save.disabled = busy || !canEdit; reopen.disabled = busy; download.disabled = busy || !revision;
                Object.values(inputs).forEach(function (el) { el.readOnly = busy || !canEdit; });
            }
            async function act(work) {
                if (busy) { return; }
                busy = true; toggle();
                try { await work(); } catch (e) { status.textContent = e.message; }
                finally { busy = false; toggle(); }
            }
            act(async function () { apply(await request(path)); });
        }

        function noteSettings(settings, changed, disabled) {
            var p = Object.assign({onClose:true,writeDraft:true,review:true,gradeHints:true,sources:['code','output','reflection'],direction:'process'},settings.specialNotes);
            p.sources = p.sources.slice();
            var box = h('fieldset',{disabled:disabled},h('legend',{text:'학생별 특기사항 · 교사 전용'}));
            function flag(label, value, set) {
                var el=h('input',{type:'checkbox'}); el.checked=value;
                el.addEventListener('change',function () { set(el.checked); settings.specialNotes=p; changed(); });
                box.appendChild(h('label',{className:'ocl-check'},[el,label]));
            }
            flag('마감 후 확정한 학생의 기록 자동 준비',p.onClose,function(v){p.onClose=v;});
            flag('선택한 근거로 초안 문장 작성',p.writeDraft,function(v){p.writeDraft=v;});
            flag('활동 설계 검토 예시 사용',p.review,function(v){p.review=v;});
            flag('평가 화면에 점수 제안 표시',p.gradeHints,function(v){p.gradeHints=v;});
            var sources={code:'제출한 코드 셀',output:'학생의 실행 출력',reflection:'제출한 회고'};
            Object.keys(sources).forEach(function(k){
                flag(sources[k],p.sources.includes(k),function(v){p.sources=p.sources.filter(function(s){return s!==k;});if(v)p.sources.push(k);});
            });
            var direction=h('select',{className:'ojp-select'},[['process','실행 과정 먼저'],['implementation','코드 구현 먼저'],['reflection','회고 먼저']].map(function(x){return h('option',{value:x[0],text:x[1]});}));
            direction.value=p.direction;
            direction.addEventListener('change',function(){p.direction=direction.value;settings.specialNotes=p;changed();});
            box.appendChild(field('기록 방향',direction));
            return box;
        }

        function openSpecialNote(project, student, trigger, afterChange) {
            var path='/projects/'+project.id+'/learners/'+student.userId+'/special-note';
            var host=h('div',{className:'ocl-form'}), error=h('p',{role:'alert',className:'ocl-form-error'});
            sheetTitle.textContent=student.displayName+' · 학생별 특기사항';
            sheet.body.replaceChildren(host,error); sheet.open(trigger);
            async function loadNote(prepare) {
                host.textContent='학생 기록을 확인하는 중…'; error.textContent='';
                try { render(await request(path+(prepare?'?prepare=1':''))); } catch(e){error.textContent=e.message;}
            }
            function render(s) {
                host.replaceChildren(); error.textContent='';
                var reasons={missing:'미제출 · 제출한 노트북이 없습니다.',open:'활동 진행 중 · 마감 시각 이후에 작성합니다.',
                    ungraded:'평가 미확정 · 최근 제출의 교사 평가를 먼저 확정하세요.',noEvidence:'선택한 종류의 학생 근거가 없습니다.',
                    waiting:'자동 준비 꺼짐',stale:'재검토 필요 · 이전 근거 또는 평가가 바뀌어 보고서에서 제외했습니다.'};
                if (reasons[s.status]) {
                    host.appendChild(h('p',{text:reasons[s.status]}));
                    if (s.previousText) { host.appendChild(h('details',{},[h('summary',{text:'이전 기록'}),h('p',{text:s.previousText})])); }
                    if (s.status==='waiting'||s.status==='stale') { host.appendChild(button('현재 근거로 기록 준비',function(){loadNote(true);})); }
                    return;
                }
                host.append(h('h3',{text:'학생의 수행 근거'}),h('p',{text:s.attempt+'번째 제출 · 교사 확정 평가: '+s.evaluation}));
                s.proof.forEach(function(ev){host.append(h('strong',{text:ev.label}),h('pre',{className:'ocl-note-proof',text:ev.text}));});
                var controls=h('fieldset',{disabled:!s.canEdit}), text=h('textarea',{className:'ojp-input',rows:5,maxlength:2400,readonly:s.approved}),
                    memo=h('textarea',{className:'ojp-input',rows:2,maxlength:1200,readonly:s.approved});
                text.value=s.text;memo.value=s.observation;
                controls.append(field('활동별 세특 초안',text),field('추가 관찰 메모 (선택)',memo));
                var verified=h('input',{type:'checkbox'}), actions=h('div',{className:'ocl-form-actions'}), dirty=false;
                async function write(action) {
                    controls.disabled=true;error.textContent='';
                    try {
                        var data=await request(path,{method:'PUT',body:{action:action,revision:s.revision,token:s.token,projectRevision:s.projectRevision,
                            text:text.value,observation:memo.value,verified:verified.checked}});
                        render(data); if(afterChange)afterChange();
                    } catch(e){controls.disabled=!s.canEdit;error.textContent=e.message;}
                }
                if (s.approved) {
                    actions.append(button(s.included?'보고서에서 제외':'교사 보고서에 포함',function(){write(s.included?'exclude':'include');}),
                        button('승인 회수',function(){write('withdraw');},'plain'));
                } else {
                    var approve=button('교사 승인',function(){write('approve');},'primary',{disabled:true});
                    function gate(){approve.disabled=dirty||s.status!=='saved'||!verified.checked||!text.value.trim();}
                    [text,memo].forEach(function(el){el.addEventListener('input',function(){dirty=true;gate();});});
                    verified.addEventListener('change',gate);
                    controls.appendChild(h('label',{className:'ocl-check'},[verified,'원문과 확정 평가를 대조했습니다.']));
                    actions.append(button('초안 저장',function(){write('save');}),approve);
                }
                host.appendChild(h('p',{role:'status',text:s.included?'교사 보고서에 포함됨':s.approved?'교사 승인 · 보고서 미포함':s.status==='saved'?'저장된 초안':'아직 저장하지 않은 초안'}));
                controls.appendChild(actions);host.appendChild(controls);
            }
            loadNote(false);
        }

        function openAssignmentSettings(project, trigger) {
            var body = sheet.body;
            body.textContent = '';
            sheetTitle.textContent = '세부 설정';
            var model = { title: project.title, summary: project.summary, settings: Object.assign({}, project.settings) };
            trackDirty = false;
            var due = h('input', { type: 'datetime-local', className: 'ojp-input' });
            due.value = toLocalInput(model.settings.dueAt);
            var error = h('p', { className: 'ocl-form-error', role: 'alert', hidden: true });
            var release = null;
            var solution = select(model.settings.solutionRelease, [['never', '공개하지 않음'], ['after_due', '마감 후 자동 공개'], ['manual', '교사가 직접 공개']], function (v) {
                model.settings.solutionRelease = v;
                release.hidden = v !== 'manual';
            });
            release = checkbox('지금 학생에게 예시 답안 공개', model.settings.solutionReleased, function (v) { model.settings.solutionReleased = v; });
            release.hidden = model.settings.solutionRelease !== 'manual';
            // 1.11.0: an assignment made for a 수업 earlier may move to a group. Never automatic.
            var retarget = null;
            var retargetField = null;
            if (project.legacyClassTarget) {
                var choices = project.assignableGroups || [];
                if (choices.length) {
                    retarget = select('', [['', '바꾸지 않음 (이전 수업 대상 유지)']].concat(choices.map(function (c) { return [c.id, c.label]; })), function () {});
                    retargetField = field('그룹으로 다시 배정', retarget, '선택한 그룹의 학생이 이 과제를 보게 됩니다. 이미 저장·제출한 기록과 점수는 그대로 남습니다.');
                } else {
                    retargetField = h('p', { className: 'ojp-notice', text: '이전 수업 대상 과제입니다. 그룹으로 다시 배정하려면 OJ 콘솔의 그룹 관리에서 담당 그룹을 먼저 확인하세요.' });
                }
            }
            var submit = h('button', { type: 'submit', className: 'ojp-button ojp-button--primary', text: '저장' });
            var form = h('form', { className: 'ocl-form' }, [
                field('제목', input(model.title, { maxlength: '120', required: true }, function (v) { model.title = v; })),
                field('한 줄 소개', input(model.summary, { maxlength: '300' }, function (v) { model.summary = v; })),
                field('마감 시각', due, '마감을 늦추면 그동안 제출할 수 있습니다.'),
                field('최대 제출 횟수', input(model.settings.maxSubmissions, { type: 'number', min: String(project.settings.maxSubmissions), max: '10' }, function (v) { model.settings.maxSubmissions = Number(v); }), '줄일 수는 없습니다.'),
                field('예시 답안 공개', solution),
                release,
                project.legacyClassTarget ? null : noteSettings(model.settings,function(){},false),
                retargetField,
                h('p', { className: 'ocl-help', text: '미션·스타터·루브릭·회고 문항은 게시 후 바뀌지 않습니다. 바꾸려면 템플릿으로 복제해 새로 배정하세요.' }),
                error,
                h('div', { className: 'ocl-form-actions' }, [submit]),
            ]);
            trackDirty = true;
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                model.settings.dueAt = due.value || null;
                submit.disabled = true;
                var payload = { revision: project.revision, title: model.title, summary: model.summary, settings: model.settings };
                if (retarget && retarget.value) { payload.contextType = 'group'; payload.contextId = retarget.value; }
                request('/projects/' + project.id, { method: 'PUT', body: payload }).then(function () {
                    sheet.close();
                    message(payload.contextId ? '과제 설정을 저장하고 그룹으로 다시 배정했습니다.' : '과제 설정을 저장했습니다.');
                    route();
                }).catch(function (problem) {
                    submit.disabled = false;
                    error.textContent = problem.message;
                    error.hidden = false;
                });
            });
            body.appendChild(form);
            sheet.open(trigger);
        }

        // ---- P3: optional AI draft (OJ AI Dashboard common assessment API) ----

        var AI_MESSAGES = {
            assessment_routing_required: '관리자가 OJ 콘솔 › 운영 › 작업별 AI 배정에서 「공통 답안 평가」에 AI 모델을 배정해야 쓸 수 있습니다.',
            assessment_consent_required: 'AI 연결 설정이 바뀌어 다시 동의해야 합니다.',
            assessment_consent_changed: 'AI 연결 설정이 바뀌어 이전 결과를 쓸 수 없습니다. 다시 요청하세요.',
            assessment_source_changed: '제출물이나 평가 기준이 바뀌어 이전 결과를 쓸 수 없습니다. 다시 요청하세요.',
            assessment_result_unavailable: 'AI 결과를 찾을 수 없습니다(보관 기간 30일). 다시 요청하세요.',
            assessment_source_unavailable: '이 제출을 AI에 보낼 수 없습니다. 권한이나 과제 상태를 확인하세요.',
        };
        var AI_REASONS = {
            not_installed: 'AI 활동지(OJ AI Dashboard)가 설치·준비되어 있지 않아 수동 채점만 사용합니다.',
            too_large: '제출물이 너무 커서 AI에 보낼 수 없습니다. 수동으로 채점하세요.',
            unsupported_rubric: '0점이 최고점인 평가 항목이 있어 AI 초안을 쓸 수 없습니다.',
            gateway_failed: 'AI 활동지와 연결하지 못했습니다. 잠시 뒤 다시 열어 보세요.',
        };

        function aiMessage(code) {
            if (!code) { return ''; }
            if (AI_MESSAGES[code]) { return AI_MESSAGES[code]; }
            if (code.indexOf('assessment_provider') === 0) { return 'AI 호출이 실패했습니다. 잠시 뒤 다시 요청하세요.'; }
            return '요청을 처리하지 못했습니다. 다시 요청하세요.';
        }

        function aiPanel(project, submission, applyDraft) {
            var path = '/projects/' + project.id + '/submissions/' + submission.id + '/ai';
            var details = h('details', { className: 'ocl-ai-draft' }, [h('summary', { text: 'AI 초안 (선택)' })]);
            var body = h('div', { className: 'ocl-ai-body', 'aria-live': 'polite' });
            details.appendChild(body);
            var loaded = false;
            var polls = 0;
            function alive() { return document.contains(details) && details.open; }
            function load() {
                body.textContent = '';
                body.appendChild(h('p', { className: 'ocl-help', text: '확인하는 중…' }));
                request(path).then(render).catch(function (error) {
                    body.textContent = '';
                    body.appendChild(h('p', { className: 'ocl-form-error', role: 'alert', text: error.message }));
                });
            }
            function consentForm(st) {
                var sent = st.sent || {};
                var agree = h('input', { type: 'checkbox', id: 'ocl-ai-agree-' + submission.id });
                var ask = h('button', { type: 'button', className: 'ojp-button ojp-button--tinted ojp-button--small', text: 'AI 초안 요청', disabled: true });
                agree.addEventListener('change', function () { ask.disabled = !agree.checked; });
                ask.addEventListener('click', function () {
                    ask.disabled = true;
                    request(path, { method: 'POST', body: { approved: true, routingFingerprint: st.consentFingerprint } }).then(render).catch(function (error) {
                        ask.disabled = false;
                        body.appendChild(h('p', { className: 'ocl-form-error', role: 'alert', text: error.message }));
                    });
                });
                return h('div', { className: 'ocl-ai-consent' }, [
                    h('p', { text: '보낼 내용: 과제 설명과 단계, 학생의 코드·텍스트 셀 ' + (sent.cells || 0) + '개와 텍스트 실행 출력, 회고 ' + (sent.reflections || 0) + '개.' }),
                    h('p', { className: 'ocl-help', text: '학생 이름·계정, 그래프 이미지, 힌트, 예시 답안은 보내지 않습니다. 코드와 회고 본문에 적힌 내용은 그대로 전송됩니다.'
                        + ((sent.answers_trimmed || sent.outputs_trimmed) ? ' 길이 때문에 일부는 앞부분만 보냅니다.' : '') }),
                    h('span', { className: 'ocl-check' }, [agree, h('label', { for: 'ocl-ai-agree-' + submission.id, text: '위 내용을 외부 AI로 보내는 데 동의합니다' })]),
                    h('div', { className: 'ocl-form-actions' }, [ask]),
                ]);
            }
            function draftView(draft) {
                var list = h('div', { className: 'ocl-ai-criteria' }, draft.criteria.map(function (item) {
                    var level = project.rubric.mode === 'levels'
                        ? (item.levelLabel ? ' · 제안 등급: ' + item.levelLabel : ' · 제안 등급 없음 — 교사 확인 필요') : '';
                    return h('section', { className: 'ocl-ai-criterion' + (item.needsReview ? ' is-review' : '') }, [
                        h('h4', { text: item.title }),
                        h('p', { className: 'ocl-project-score', text: 'AI 점수 ' + (item.score === null ? '없음' : P.formatPoints(item.score)) + ' / ' + P.formatPoints(item.maxScore) + level }),
                        item.feedback ? h('p', { className: 'ocl-feedback', text: item.feedback }) : null,
                        item.evidence ? h('p', { className: 'ocl-help', text: '근거(AI 작성, 확인 필요): ' + item.evidence }) : null,
                    ]);
                }));
                var apply = h('button', { type: 'button', className: 'ojp-button ojp-button--tinted ojp-button--small', text: '이 초안을 채점에 반영' });
                var applied = h('p', { className: 'ocl-help', role: 'status' });
                apply.addEventListener('click', function () {
                    var count = applyDraft(draft);
                    applied.textContent = count + '개 항목을 반영했습니다. 아래 입력을 확인한 뒤 저장하세요.';
                });
                return h('div', {}, [
                    draft.needsReview ? h('p', { className: 'ocl-warning', text: '일부 항목은 AI가 등급을 정하지 못했습니다. 그 항목은 직접 고르세요.' }) : null,
                    list,
                    draft.summary ? h('p', { className: 'ocl-feedback', text: '종합: ' + draft.summary }) : null,
                    h('p', { className: 'ocl-help', text: 'AI 초안은 참고용입니다. 반영하면 아래 입력란만 채워지며, 확인한 뒤 저장해야 평가에 쓰입니다.' }),
                    h('div', { className: 'ocl-form-actions' }, [apply]),
                    applied,
                ]);
            }
            function render(st) {
                body.textContent = '';
                if (!st.installed || st.reason) {
                    body.appendChild(h('p', { className: 'ocl-help', text: AI_REASONS[st.reason] || AI_REASONS.gateway_failed }));
                    return;
                }
                if (!st.routingReady) {
                    body.appendChild(h('p', { className: 'ocl-help', text: aiMessage(st.code || 'assessment_routing_required') }));
                    return;
                }
                var run = st.run;
                var state = run ? run.state : null;
                if (state === 'queued' || state === 'running') {
                    body.appendChild(h('p', { text: state === 'queued' ? 'AI 평가를 기다리는 중입니다. 앞선 요청이 끝나면 차례로 처리됩니다.' : 'AI가 평가하고 있습니다.' }));
                    body.appendChild(button('새로고침', load, 'plain'));
                    // Light polling only while this panel is open: every 15 s, at most 10 minutes.
                    if (polls < 40) {
                        polls += 1;
                        window.setTimeout(function () { if (alive()) { load(); } }, 15000);
                    }
                    return;
                }
                polls = 0;
                if (st.draft) {
                    body.appendChild(draftView(st.draft));
                    return;
                }
                if (run && run.errorCode) {
                    body.appendChild(h('p', { className: 'ocl-warning', text: aiMessage(run.errorCode) }));
                }
                body.appendChild(consentForm(st));
            }
            details.addEventListener('toggle', function () {
                if (details.open && !loaded) { loaded = true; load(); }
            });
            return details;
        }

        /** Teacher-browser execution check result and its rule-based correctness level. */
        function checkPanel(project, check, canEvaluate, setLevel) {
            var box = h('section', { className: 'ocl-check-panel' }, [h('h4', { text: '실행 확인 (교사 환경 재실행)' })]);
            if (check.status === 'done' && check.summary) {
                var s = check.summary;
                box.appendChild(h('p', { className: 'ocl-project-score', text: '검사 통과 ' + s.passed + ' / ' + s.total + (s.rate === null ? '' : ' · ' + P.formatPoints(s.rate) + '%') }));
                box.appendChild(h('ul', { className: 'ocl-check-tests' }, check.tests.map(function (test) {
                    return h('li', { className: test.passed ? 'is-pass' : 'is-fail' }, [(test.passed ? '✓ ' : '✗ ') + test.name + (test.message ? ' — ' + test.message : '')]);
                })));
                if (check.error) { box.appendChild(h('p', { className: 'ocl-warning', text: check.error })); }
                if (check.suggestion && (project.settings.specialNotes || {}).gradeHints !== false) {
                    var criterion = project.rubric.criteria.filter(function (item) { return item.id === check.suggestion.criterionId; })[0];
                    if (criterion) {
                        var level = criterion.levels[check.suggestion.level];
                        var apply = button('제안 반영', function () { setLevel(criterion.id, check.suggestion.level); applied.textContent = '반영했습니다. 확인한 뒤 저장하세요.'; }, 'tinted', { disabled: !canEvaluate });
                        var applied = h('span', { className: 'ocl-help', role: 'status' });
                        box.appendChild(h('p', { text: '정확성 제안: ' + criterion.title + ' → ' + level.label + ' (' + P.formatPoints(level.points) + '점)' }));
                        box.appendChild(h('div', { className: 'ocl-form-actions' }, [apply, applied]));
                    }
                }
            } else if (check.status === 'failed') {
                box.appendChild(h('p', { className: 'ocl-warning', text: '확인 실패: ' + (check.error || '원인을 알 수 없습니다.') + ' 「제출물 확인 실행」에서 다시 실행할 수 있습니다.' }));
            } else {
                box.appendChild(h('p', { className: 'ocl-help', text: check.status === 'outdated' ? '검증 코드가 바뀌어 다시 확인해야 합니다.' : '아직 확인하지 않았습니다. 위의 「제출물 확인 실행」으로 확인하세요.' }));
            }
            return box;
        }

        function gradeLeaveChoice(){return new Promise(function(resolve){
            var outcome='cancel',dialog=h('dialog',{className:'ocl-sheet ocl-confirm','aria-labelledby':'ocl-grade-leave-title'},[
                h('h2',{id:'ocl-grade-leave-title',text:'채점 초안을 어떻게 할까요?'}),h('p',{text:'점수 확정과 학생 공개는 실행하지 않습니다.'})
            ]),actions=h('div',{className:'ocl-actions'});dialog.appendChild(actions);
            [['cancel','계속 편집'],['discard','입력 버리고 이동'],['save','초안 저장 후 이동']].forEach(function(item){var control=button(item[1],function(){outcome=item[0];dialog.close();},item[0]==='save'?'primary':'');actions.appendChild(control);});
            var opener=document.activeElement;dialog.addEventListener('close',function(){dialog.remove();if(opener?.isConnected)opener.focus({preventScroll:true});resolve(outcome);},{once:true});document.body.appendChild(dialog);dialog.showModal();actions.firstChild.focus({preventScroll:true});
        });}

        function gradingForm(project, submission, canEvaluate, onSaved, aiAvailable, studentId, onNext, onDraftSaved) {
            var rubric = project.rubric;
            var grade = submission.grade ? JSON.parse(JSON.stringify(submission.grade)) : (rubric.mode === 'levels' ? { levels: {} } : { points: '' });
            var form = h('form', { className: 'ocl-grade-form', 'data-native-grade':'', 'aria-label':'항목별 교사 채점' });
            grade.evidence=grade.evidence||{};var evidenceInputs={},workflow=null,pendingDraft=null,edited=0,draftBusy=false,nativeFeedbackDirty=false;
            var workflowPath='/projects/'+project.id+'/learners/'+studentId+'/workflow';
            var total = h('p', { className: 'ocl-project-score', 'aria-live': 'polite' });
            function updateTotal() {
                if (rubric.mode !== 'levels') { total.textContent = '점수 ' + (grade.points === '' ? '-' : P.formatPoints(grade.points)) + ' / ' + P.formatPoints(project.maxScore); return; }
                var sum = 0; var done = 0;
                rubric.criteria.forEach(function (criterion) {
                    var index = grade.levels[criterion.id];
                    if (index !== undefined && criterion.levels[index]) { sum += Number(criterion.levels[index].points); done += 1; }
                });
                total.textContent = !done ? '평가 미입력' : (done < rubric.criteria.length ? '선택한 항목 소계 ' : '합계 ') + P.formatPoints(sum) + ' / ' + P.formatPoints(project.maxScore) + (done < rubric.criteria.length ? ' (' + (rubric.criteria.length - done) + '개 항목 미선택)' : '');
            }
            if (rubric.mode === 'levels') {
                rubric.criteria.forEach(function (criterion) {
                    var name = 'ocl-grade-' + criterion.id;
                    form.appendChild(h('fieldset', { className: 'ocl-criterion' }, [h('legend', { text: criterion.title })].concat(criterion.levels.map(function (level, index) {
                        var id = name + '-' + index;
                        var radio = h('input', { type: 'radio', name: name, id: id, value: String(index), disabled: !canEvaluate });
                        radio.checked = grade.levels[criterion.id] === index;
                        radio.addEventListener('change', function () { grade.levels[criterion.id] = index; updateTotal(); });
                        return h('div', { className: 'ocl-level-option' }, [radio, h('label', { for: id }, [h('strong', { text: level.label + ' · ' + P.formatPoints(level.points) + '점' }), level.description ? h('span', { text: level.description }) : null])]);
                    }))));
                });
            } else {
                var points = h('input', { type: 'number', className: 'ojp-input', min: '0', max: String(rubric.maxPoints), step: '0.5', disabled: !canEvaluate });
                points.value = grade.points === undefined ? '' : grade.points;
                points.addEventListener('input', function () { grade.points = points.value === '' ? '' : Number(points.value); updateTotal(); });
                form.appendChild(field('점수 (0~' + P.formatPoints(rubric.maxPoints) + ')', points));
            }
            (rubric.mode==='levels'?rubric.criteria:[{id:'total',title:'총점'}]).forEach(function(c){
                var reason=h('textarea',{className:'ojp-input',rows:'2',maxlength:'2000','data-grade-evidence':c.id,'aria-label':c.title+' 판단 근거',disabled:!canEvaluate});
                reason.value=grade.evidence[c.id]||'';reason.addEventListener('input',function(){grade.evidence[c.id]=reason.value;});evidenceInputs[c.id]=reason;form.appendChild(field(c.title+' 판단 근거',reason));
            });
            form.addEventListener('input',function(){edited++;form.dataset.gradeDirty='1';});form.addEventListener('change',function(){edited++;form.dataset.gradeDirty='1';});
            form.appendChild(total);
            var feedback = h('textarea', { className: 'ojp-input', rows: '4', maxlength: '5000', disabled: !canEvaluate });
            feedback.value = submission.feedback || '';
            var nativeFeedbackPanel=h('details',{className:'ocl-native-feedback-actions'},h('summary',{text:'기존 피드백 편집'}));
            nativeFeedbackPanel.appendChild(field('피드백',feedback));
            // D-016: 잘한 점·다음에 해볼 것·종합 의견 and a separate feedback approval.
            var details = submission.feedbackDetails || {};
            var extra = {};
            [['strengths', '잘한 점'], ['next', '다음에 해볼 것'], ['overall', '종합 의견']].forEach(function (pair) {
                extra[pair[0]] = h('textarea', { className: 'ojp-input', rows: '2', maxlength: '2000', disabled: !canEvaluate });
                extra[pair[0]].value = details[pair[0]] || '';
                nativeFeedbackPanel.appendChild(field(pair[1], extra[pair[0]]));
            });
            var wasApproved = !!(submission.gradedAt && submission.feedbackApproved);
            var approveBox = h('input', { type: 'checkbox', id: 'ocl-feedback-approve-' + submission.id, disabled: !canEvaluate });
            approveBox.checked = submission.gradedAt ? !!submission.feedbackApproved : true;
            var approveNote = h('span', { className: 'ocl-help', role: 'status' });
            nativeFeedbackPanel.appendChild(h('span', { className: 'ocl-check' }, [approveBox, h('label', { for: approveBox.id, text: '피드백 승인 (승인해야 결과 공개 때 학생에게 보입니다)' }), approveNote]));
            [feedback, extra.strengths, extra.next, extra.overall].forEach(function (el) {
                el.addEventListener('input', function () {
                    nativeFeedbackDirty=true;
                    if (wasApproved && approveBox.checked) { approveBox.checked = false; approveNote.textContent = '피드백을 고쳐 승인이 해제되었습니다. 확인한 뒤 다시 승인하세요.'; }
                });
            });
            function setLevel(criterionId, level) {
                grade.levels[criterionId] = level;
                var radio = form.querySelector('[id="ocl-grade-' + criterionId + '-' + level + '"]');
                if (radio) { radio.checked = true; }
                updateTotal();
            }
            // Fills the inputs only; nothing is saved until the teacher presses a save button.
            // The execution-check rule, when present, owns the correctness criterion.
            function applyDraft(draft) {
                var applied = 0;
                var ruled = submission.check && submission.check.suggestion ? submission.check.suggestion.criterionId : null;
                draft.criteria.forEach(function (item) {
                    if (rubric.mode === 'levels') {
                        if (item.level === null || item.level === undefined || item.id === ruled) { return; }
                        setLevel(item.id, item.level);
                        applied += 1;
                    } else if (item.score !== null) {
                        grade.points = item.score;
                        var input = form.querySelector('input[type="number"]');
                        if (input) { input.value = item.score; }
                        applied += 1;
                    }
                });
                if (!feedback.value.trim() && draft.summary) { feedback.value = draft.summary; }
                // Same split as the bulk score approval: top level → 잘한 점, others → 다음에 해볼 것.
                if (rubric.mode === 'levels') {
                    var split = { strengths: [], next: [] };
                    draft.criteria.forEach(function (item) {
                        if (item.feedback && typeof item.level === 'number') { split[item.level === 0 ? 'strengths' : 'next'].push(item.title + ': ' + item.feedback); }
                    });
                    ['strengths', 'next'].forEach(function (key) { if (!extra[key].value.trim() && split[key].length) { extra[key].value = split[key].join('\n'); } });
                }
                if (wasApproved) { approveBox.checked = false; approveNote.textContent = 'AI 초안을 반영해 피드백 승인이 해제되었습니다.'; }
                updateTotal();if(applied){edited++;form.dataset.gradeDirty='1';}
                return applied;
            }
            if (aiAvailable && canEvaluate && (project.settings.specialNotes || {}).gradeHints !== false) { form.insertBefore(aiPanel(project, submission, applyDraft), form.firstChild); }
            var check = submission.check || { enabled: false };
            if (check.enabled) { form.insertBefore(checkPanel(project, check, canEvaluate, setLevel), form.firstChild); }
            var error = h('p', { className: 'ocl-form-error', role: 'alert', hidden: true });
            function stateText(s) {
                if (!s.gradedAt) { return '아직 평가하지 않았습니다.'; }
                return ['점수 승인', s.feedbackApproved ? '피드백 승인' : '피드백 미승인', s.releasedAt ? '학생에게 공개됨 · ' + P.formatDate(s.releasedAt) : '비공개'].join(' · ');
            }
            var status = h('p', { className: 'ocl-help', text: stateText(submission) });
            var saveButton=h('button',{type:'button',className:'ojp-button ojp-button--primary',text:'점수 확정',disabled:!canEvaluate,'data-native-grade-action':'confirm'});
            var draftButton=h('button',{type:'button',className:'ojp-button',text:'초안 저장',disabled:true,'data-native-grade-action':'save'});
            var nextButton=h('button',{type:'button',className:'ojp-button',text:'저장 후 다음 학생',disabled:true,'data-native-grade-action':'save-next'});
            var restoreButton=h('button',{type:'button',className:'ojp-button',text:'보관 초안 확인',hidden:true});
            function items(){var out={};(rubric.mode==='levels'?rubric.criteria:[{id:'total'}]).forEach(function(c){var value=rubric.mode==='levels'?grade.levels[c.id]:grade.points;out[c.id]=value===undefined||value===''?{ungraded:true}:Object.assign({evidence:evidenceInputs[c.id].value},rubric.mode==='levels'?{level:'L'+value}:{score:Number(value)});});return out;}
            function sameBasis(d){return d&&d.basis&&d.basis.sourceRevision===workflow.source.sourceRevision&&d.basis.rubricRevision===workflow.source.rubricRevision;}
            function applyStored(d){
                Object.keys(evidenceInputs).forEach(function(id){var item=d.items[id]||{},reason=item.evidence||'';evidenceInputs[id].value=reason;grade.evidence[id]=reason;
                    if(rubric.mode==='levels'){delete grade.levels[id];form.querySelectorAll('[name="ocl-grade-'+id+'"]').forEach(function(radio){radio.checked=false;});if(typeof item.level==='string'&&/^L\d+$/.test(item.level))setLevel(id,Number(item.level.slice(1)));}
                    else{grade.points=typeof item.score==='number'?item.score:'';form.querySelector('input[type=number]').value=grade.points;}
                });form.dataset.gradeDirty='0';updateTotal();status.textContent='서버의 학생별 채점 초안을 복원했습니다. 점수 확정·문서 승인·학생 공개는 실행하지 않았습니다.';
            }
            function updateDraftControls(){var current=workflow&&String(workflow.source.metadata.submissionVersion)===String(submission.id);draftButton.disabled=!canEvaluate||!current||draftBusy;nextButton.disabled=draftButton.disabled;saveButton.disabled=!canEvaluate||draftBusy;}
            async function readWorkflow(){
                var before=edited;workflow=await request(workflowPath);if(!form.isConnected)return;updateDraftControls();
                if(String(workflow.source.metadata.submissionVersion)!==String(submission.id)){status.textContent='과거 제출판입니다. 원본 점수 확정은 유지하며 서버 초안은 최신 제출판에서 저장합니다.';return;}
                var d=workflow.gradeDraft;if(!d)return;
                if(sameBasis(d)&&edited===before&&!form.dataset.gradeDirty){applyStored(d);}else{restoreButton.hidden=false;restoreButton.onclick=function(){P.confirm({title:'보관 초안을 확인할까요?',message:sameBasis(d)?'현재 입력을 보관 초안으로 바꿉니다. 확정 점수는 유지합니다.':'제출·루브릭 판이 다른 이전 초안입니다. 현재 배포 기준과 일치하는 항목만 입력에 복원하고 다시 저장해야 합니다.',confirmLabel:'입력에 복원'}).then(function(ok){if(ok){applyStored(d);form.dataset.gradeDirty='1';restoreButton.hidden=true;}});};status.textContent='이 학생의 보관 초안이 있습니다. 현재 입력을 자동으로 덮지 않았습니다.';}
            }
            async function saveDraft(){
                if(!workflow||String(workflow.source.metadata.submissionVersion)!==String(submission.id))throw Error('최신 제출판과 공통 평가 연결을 먼저 확인하세요.');
                var captured=JSON.stringify(items());
                if(!pendingDraft)pendingDraft={action:'grade.save',context:workflow.context,expectedRevision:workflow.revision,sourceRevision:workflow.source.sourceRevision,rubricRevision:workflow.source.rubricRevision,commandId:'code-draft-'+Date.now()+'-'+Math.random().toString(36).slice(2),payload:{mode:'teacher',items:JSON.parse(captured)}};
                draftBusy=true;updateDraftControls();
                try{var sent=pendingDraft;workflow=await request(workflowPath,{method:'POST',body:{command:sent}});pendingDraft=null;if(JSON.stringify(items())===JSON.stringify(sent.payload.items)&&!nativeFeedbackDirty)form.dataset.gradeDirty='0';status.textContent='교사 초안을 저장했습니다. 확정 점수·승인 문서·학생 공개는 그대로입니다.';if(onDraftSaved)onDraftSaved();return workflow;}
                catch(problem){if(problem.status===400||problem.status===403||problem.status===409)pendingDraft=null;throw problem;}finally{draftBusy=false;updateDraftControls();}
            }
            form.__saveGradeDraft=saveDraft;
            function handleProblem(problem){error.textContent=problem.message;error.hidden=false;}
            draftButton.addEventListener('click',function(){error.hidden=true;saveDraft().catch(handleProblem);});
            nextButton.addEventListener('click',async function(){try{await saveDraft();if(form.dataset.gradeDirty==='1')throw Error('저장 중 바뀐 입력이 있습니다. 현재 입력을 다시 저장하세요.');if(onNext)onNext();}catch(problem){handleProblem(problem);}});
            async function confirmGrade(){
                error.hidden=true;
                if(pendingDraft){handleProblem(Error('이전 초안 저장 결과를 먼저 확인하세요. 같은 초안 저장 요청으로 재시도할 수 있습니다.'));return;}
                for(var id of Object.keys(evidenceInputs)){if(!evidenceInputs[id].value.trim()){handleProblem(Error('각 항목의 판단 근거를 입력하세요.'));evidenceInputs[id].focus({preventScroll:true});return;}grade.evidence[id]=evidenceInputs[id].value;}
                if(!await P.confirm({title:'이 점수를 확정할까요?',message:'현재 제출본의 루브릭 점수를 확정합니다. 피드백·특기사항·보고서 승인과 학생 공개는 별도입니다.',confirmLabel:'점수 확정'}))return;
                saveButton.disabled=true;
                try{var saved=await request('/projects/'+project.id+'/submissions/'+submission.id+'/grade',{method:'PUT',body:{grade:grade,gradeRevision:submission.gradeRevision,release:false}});Object.assign(submission,saved);form.dataset.gradeDirty=nativeFeedbackDirty?'1':'0';status.textContent=stateText(saved);message('교사 점수를 확정했습니다. 문서 승인과 학생 공개는 실행하지 않았습니다.');onSaved(saved);workflow=null;await readWorkflow().catch(function(problem){status.textContent=stateText(saved)+' · 초안 연결 확인 필요: '+problem.message;});}
                catch(problem){handleProblem(problem);}finally{updateDraftControls();}
            }
            saveButton.addEventListener('click',confirmGrade);
            // Preserve the native feedback editor as a separate explicit document action.
            var nativeFeedback=button('원본 피드백 저장',async function(){try{var saved=await request('/projects/'+project.id+'/submissions/'+submission.id+'/feedback',{method:'PUT',body:{gradeRevision:submission.gradeRevision,feedback:feedback.value,strengths:extra.strengths.value,next:extra.next.value,overall:extra.overall.value}});Object.assign(submission,saved);if(approveBox.checked&&!saved.feedbackApproved)await request('/projects/'+project.id+'/bulk',{method:'POST',body:{action:'approve_feedback',submissionIds:[submission.id]}});nativeFeedbackDirty=false;form.dataset.gradeDirty='0';status.textContent='원본 피드백을 저장했습니다. 공통 문서 승인·학생 공개는 별도입니다.';}catch(problem){handleProblem(problem);}});
            form.addEventListener('submit',function(event){event.preventDefault();});form.appendChild(status);form.appendChild(error);
            if(!canEvaluate)form.appendChild(h('p',{className:'ocl-help',text:'이 학생의 평가를 수정할 권한이 없습니다.'}));
            form.appendChild(h('div',{className:'ocl-form-actions'},[draftButton,nextButton,saveButton,restoreButton]));
            nativeFeedbackPanel.appendChild(nativeFeedback);form.appendChild(nativeFeedbackPanel);
            if(canEvaluate)readWorkflow().catch(function(problem){status.textContent=problem.message+' 초안은 입력에 보존됩니다.';updateDraftControls();});
            updateTotal();
            return form;
        }

        /** One learner's submissions and grading form, inside the workbench detail pane. */
        function renderLearner(container, project, row, onUpdated, readOnly, publishing, reload, onNext) {
            container.textContent = '';
            if (!readOnly || publishing) container.appendChild(h('h2', { className: 'ocl-workbench-title', text: row.displayName }));
            if (!readOnly || publishing) container.appendChild(h('a',{className:'ojp-button ojp-button--tinted',href:assignmentUrl(project.id,'report')+'&user_id='+encodeURIComponent(row.userId),text:'피드백·특기사항·보고서'}));
            var body = h('div');
            container.appendChild(body);
            body.appendChild(h('p', { className: 'ocl-empty', text: '불러오는 중…' }));
            var sourceOnly = readOnly && !publishing;
            request('/projects/' + project.id + '/learners/' + row.userId + (sourceOnly ? '?view=submissions' : '')).then(function (data) {
                body.textContent = '';
                var options = data.submissions.map(function (submission) {
                    return [String(submission.id), submission.attemptNo + '번째 제출 · ' + P.formatDate(submission.submittedAt) + (readOnly ? '' : submission.releasedAt ? ' · 공개' : (submission.gradedAt ? ' · 채점' : ''))];
                });
                if (!project.legacyClassTarget && !readOnly) {
                    body.appendChild(button('학생별 특기사항',function(e){openSpecialNote(project,row,e.currentTarget);}));
                }
                if (!readOnly && data.work) { options.push(['work', '현재 작업(마지막 저장 ' + P.formatDate(data.work.savedAt) + ')']); }
                if (!options.length) {
                    body.appendChild(h('p', { className: 'ocl-empty', text: readOnly ? '제출된 노트북이 없습니다.' : '아직 프로젝트를 시작하지 않았습니다.' }));
                    return;
                }
                var cellsView = h('div', { className: 'ocl-grading-cells', 'data-grade-pane':'evidence','aria-label':'제출 노트북과 학생 기록' });
                var side = h('div', { className: 'ocl-grading-side', 'data-grade-pane':'rubric','aria-label':'루브릭 채점' });
                var picker = select(options[0][0], options, function (value) { show(value); });
                function show(value) {
                    side.textContent = '';
                    if (value === 'work') {
                        P.renderCells(cellsView, data.work.cells, '셀이 없습니다.');
                        side.appendChild(h('p', { className: 'ocl-help', text: '제출하지 않은 현재 저장본입니다. 평가는 제출본에서 합니다.' }));
                        return;
                    }
                    var submission = data.submissions.filter(function (item) { return String(item.id) === value; })[0];
                    P.renderCells(cellsView, submission.snapshot, '셀이 없습니다.');
                    var checks = project.brief.checklist || [];
                    if (checks.length) {
                        cellsView.appendChild(h('h3', { text: '학생 자기 점검' }));
                        cellsView.appendChild(h('ul', { className: 'ocl-checklist-view' }, checks.map(function (item) {
                            return h('li', { text: (submission.checklist[item.id] ? '✓ ' : '· ') + item.text });
                        })));
                    }
                    var reflection = project.settings.reflection || [];
                    if (reflection.length) {
                        cellsView.appendChild(h('h3', { text: '회고' }));
                        reflection.forEach(function (question) {
                            cellsView.appendChild(h('div', { className: 'ocl-reflection-answer' }, [h('h4', { text: question.prompt }), h('p', { text: submission.reflection[question.id] || '(응답 없음)' })]));
                        });
                    }
                    if (publishing) {
                        var pub = submission.publicResult;
                        side.appendChild(h('h3', {text:'현재 학생 공개본'}));
                        side.appendChild(h('p', {text:pub ? P.formatPoints(pub.score) + ' · ' + pub.feedback : '공개 전'}));
                        side.appendChild(h('h3', {text:'교사 확정본'}));
                        side.appendChild(h('p', {text:submission.gradedAt ? P.formatPoints(submission.score) + ' · ' + submission.feedback : '평가 미확정'}));
                        if (data.canEvaluate && submission.gradedAt) {
                            var onePublication = publicationOptions(project);
                            side.appendChild(onePublication.node);
                            side.appendChild(button(submission.publicResult || submission.releasedAt ? '이 제출 결과 다시 공개' : '이 제출 결과 공개', async function (event) {
                                var control = event.currentTarget;
                                control.disabled = true;
                                try {
                                    await releaseFlow(project, [Object.assign({},row,{submissionId:submission.id})], [], control, async function(){
                                        await reload();renderLearner(container, project, row, onUpdated, readOnly, publishing, reload);
                                    }, onePublication.values());
                                } catch (e) { fail(e); } finally { control.disabled = false; }
                            }, 'primary'));
                        }
                    }
                    if (readOnly) { return; }
                    side.appendChild(h('h3', { text: '평가' }));
                    side.appendChild(gradingForm(project, submission, data.canEvaluate, function (saved) {
                        if (saved.id === data.submissions[0].id) {
                            onUpdated({ state: saved.releasedAt ? 'released' : 'graded', score: saved.score, released: !!saved.releasedAt, feedbackApproved: !!saved.feedbackApproved });
                        }
                    }, data.aiAvailable === true, row.userId, onNext, function(){onUpdated({draftSaved:true});}));
                }
                body.appendChild(field('볼 내용', picker));
                var grading=h('div',{className:'ocl-grading','data-native-pane':root.dataset.nativeGradePane||'evidence'},[cellsView,side]);
                var panes=h('div',{className:'ocl-native-pane-tabs','aria-label':'채점 작업 영역'});['evidence','rubric'].forEach(function(name){var control=button(name==='evidence'?'제출물':'루브릭',function(){root.dataset.nativeGradePane=name;grading.dataset.nativePane=name;panes.querySelectorAll('button').forEach(function(b){b.setAttribute('aria-pressed',String(b===control));});},'plain',{'aria-pressed':String(grading.dataset.nativePane===name)});panes.appendChild(control);});body.append(panes,grading);
                show(options[0][0]);
            }).catch(function (error) {
                body.textContent = '';
                body.appendChild(h('p', { className: 'ocl-form-error', role: 'alert', text: error.message }));
            });
        }

        route();
    });
})();
