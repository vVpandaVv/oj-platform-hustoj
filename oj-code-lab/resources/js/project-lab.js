/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
/**
 * Project workspace around the notebook (lab.js in format 3).
 *
 * 1.5.1: the mission guide sits beside the notebook instead of in a modal,
 * so instructions and work stay on one screen. It shows one step at a time
 * (단계 n / N with previous/next), hints open in place one by one, and the
 * checklist is part of the guide. Only the rubric, submission history and
 * submit form open as sheets; each returns focus to the button that opened it.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-ocl-project]');
        if (!root || !window.OclProject) { return; }
        var P = window.OclProject;
        var h = P.h;
        var config = JSON.parse(root.getAttribute('data-config') || '{}');
        var request = P.api(config);
        var project = null;
        var checklist = {};
        var submissions = [];
        var commonPublication = null;
        var stepIndex = 0;
        var shownHints = {};
        var sheets = {};
        Array.prototype.forEach.call(root.querySelectorAll('dialog[data-sheet]'), function (dialog) {
            sheets[dialog.getAttribute('data-sheet')] = P.sheet(dialog);
        });
        var field = function (name) { return root.querySelector('[data-field="' + name + '"]'); };
        var guide = field('guide');
        var layout = field('layout');
        var guideToggle = root.querySelector('[data-action="toggle-guide"]');

        // Per-viewer conveniences only (the learner's place in the guide); never required.
        function remember(key, value) {
            try { window.localStorage.setItem('ocl-project-' + key + ':' + config.projectId, String(value)); } catch (e) { /* storage unavailable */ }
        }
        function recall(key) {
            try { return window.localStorage.getItem('ocl-project-' + key + ':' + config.projectId); } catch (e) { return null; }
        }

        // The notebook save also stores the checklist state.
        root.oclLabExtras = { payload: function () { return { checklist: checklist }; } };

        function attemptsLeft() {
            return project ? project.settings.maxSubmissions - submissions.length : 0;
        }

        function latestReleased() {
            for (var i = 0; i < submissions.length; i++) {
                if (submissions[i].status === 'released') { return submissions[i]; }
            }
            return null;
        }

        function checklistProgress() {
            var items = (project && project.brief.checklist) || [];
            var done = items.filter(function (item) { return checklist[item.id]; }).length;
            return { done: done, total: items.length };
        }

        function renderBar() {
            field('project-title').textContent = project.title;
            field('project-context').textContent = project.context ? project.context.label : '프로젝트';
            document.title = project.title;
            if (config.userId && !root.querySelector('[data-workflow-result-link]')) {
                var link=h('button',{type:'button',className:'ojp-button ojp-button--tinted',text:'공개된 평가 결과'});link.addEventListener('click',function(){renderPublication();sheets.publication.open(link);});
                link.dataset.workflowResultLink='';field('result').parentNode.appendChild(link);
            }
            field('due').textContent = project.settings.dueAt ? P.formatDate(project.settings.dueAt) + (project.pastDue ? ' (마감됨)' : '') : '없음';
            var progress = checklistProgress();
            field('check-progress').textContent = progress.total ? progress.done + ' / ' + progress.total : '-';
            field('submit-count').textContent = submissions.length + ' / ' + project.settings.maxSubmissions + '회';
            var released = latestReleased();
            field('result').textContent = released ? P.formatPoints(released.score) + ' / ' + P.formatPoints(project.maxScore) + '점' : (submissions.length ? '채점 대기' : '-');
            if (commonPublication && commonPublication.publicationManaged) {
                var score=commonPublication.publication&&commonPublication.publication.score;
                field('result').textContent=commonPublication.unavailable?'공개 여부 확인 필요':score?P.formatPoints(score.total)+' / '+P.formatPoints(score.maximum)+'점':commonPublication.published?'공개된 평가 문서':'현재 공개 결과 없음';
            }
        }

        var publicationScript;
        async function renderPublication(){
            var body=sheets.publication.body;body.textContent='공개 결과를 확인하는 중…';
            try{
                commonPublication=await request('/my-projects/'+project.id+'/workflow');var pub=commonPublication.publication;renderBar();body.textContent='';
                if(!pub){body.appendChild(h('p',{text:'현재 공개된 공통 평가 결과가 없습니다. 기존 제출 기록은 내 제출에서 확인할 수 있습니다.'}));return;}
                body.appendChild(h('p',{className:'ocl-help',text:(pub.metadata?.studentName||'본인')+' · 교사가 선택한 공개 범위'}));
                if(pub.score)body.appendChild(h('p',{className:'ocl-project-score',text:P.formatPoints(pub.score.total)+' / '+P.formatPoints(pub.score.maximum)+'점'}));
                if(pub.rubric)body.appendChild(h('dl',{},pub.rubric.flatMap(function(c){return [h('dt',{text:c.title}),h('dd',{text:P.formatPoints(c.score)+' / '+P.formatPoints(c.maximum)})];})));
                [['feedback','피드백'],['note','특기사항'],['report','보고서']].forEach(function(pair){var doc=pub[pair[0]];if(!doc)return;var section=h('section',{},[h('h3',{text:pair[1]}),h('p',{className:'ocl-feedback',text:doc.body})]);body.appendChild(section);
                    if(pair[0]==='report'){
                        if(doc.includeSubmission&&doc.submissionSnapshot?.payload)section.appendChild(h('pre',{className:'ocl-code-view',tabindex:'0','aria-label':'공개 보고서에 포함한 학생 원문',text:JSON.stringify(doc.submissionSnapshot.payload,null,2)}));
                        var download=h('button',{type:'button',className:'ojp-button',text:'공개 보고서 PDF 다운로드'}),status=h('p',{className:'ocl-help',role:'status'});section.append(download,status);
                        download.onclick=async function(){download.disabled=true;try{var assets=commonPublication.clientAssets;if(!assets?.script)throw Error('공개 보고서 도구를 지원하는 플랫폼으로 업데이트하세요.');if(!window.OJP?.assessmentWorkflow){if(!publicationScript)publicationScript=new Promise(function(resolve,reject){var script=document.createElement('script');script.src=assets.script;script.onload=resolve;script.onerror=function(){publicationScript=null;reject(Error('PDF 도구를 불러오지 못했습니다.'));};document.head.appendChild(script);});await publicationScript;}
                            await window.OJP.assessmentWorkflow.exportReport({context:commonPublication.context,version:'published',reportRevision:doc.revision,assets:assets,transport:function(command){return request('/my-projects/'+project.id+'/workflow',{method:'POST',body:{command:command}});}});status.textContent='선택한 공개 보고서를 내려받았습니다.';
                        }catch(error){status.textContent=error.message;if([403,404,409].includes(error.status)){section.replaceChildren(h('p',{role:'alert',text:'공개 상태 또는 보고서 판이 바뀌었습니다. 다시 확인하세요.'}));}}finally{download.disabled=false;}};
                    }
                });
            }catch(error){body.textContent='';body.appendChild(h('p',{className:'ocl-form-error',role:'alert',text:error.message}));var retry=h('button',{type:'button',className:'ojp-button',text:'다시 확인'});retry.onclick=renderPublication;body.appendChild(retry);}
        }

        // ---- Guide panel ------------------------------------------------------

        function setGuideVisible(visible) {
            layout.setAttribute('data-guide', visible ? 'shown' : 'hidden');
            guide.hidden = !visible;
            if (guideToggle) {
                guideToggle.setAttribute('aria-expanded', visible ? 'true' : 'false');
                guideToggle.textContent = visible ? '가이드 숨기기' : '가이드 보기';
            }
            remember('guide', visible ? 'shown' : 'hidden');
        }

        function hintList(step) {
            var key = step.id;
            var wrap = h('div', { className: 'ocl-hints' });
            var count = Math.min(shownHints[key] || 0, step.hints.length);
            for (var i = 0; i < count; i++) {
                wrap.appendChild(P.markdown(h('div', { className: 'ocl-hint' }), step.hints[i]));
            }
            if (count < step.hints.length) {
                wrap.appendChild(h('button', {
                    type: 'button', className: 'ojp-button ojp-button--plain ojp-button--small',
                    text: '힌트 ' + (count + 1) + ' 보기' + (step.hints.length > 1 ? ' (' + (count + 1) + '/' + step.hints.length + ')' : ''),
                    onclick: function () {
                        shownHints[key] = count + 1;
                        var next = hintList(step);
                        wrap.replaceWith(next);
                        var opened = next.querySelectorAll('.ocl-hint');
                        var target = opened[opened.length - 1];
                        target.setAttribute('tabindex', '-1');
                        target.focus({ preventScroll: true });
                    },
                }));
            }
            return wrap;
        }

        function stepCard() {
            var steps = project.brief.steps;
            var step = steps[stepIndex];
            var card = h('section', { className: 'ocl-step', 'aria-labelledby': 'ocl-step-title' });
            card.appendChild(h('div', { className: 'ocl-step-head' }, [
                h('span', { className: 'ocl-step-count', text: '단계 ' + (stepIndex + 1) + ' / ' + steps.length }),
                h('ol', { className: 'ocl-step-dots', 'aria-hidden': 'true' }, steps.map(function (item, index) {
                    return h('li', { className: index === stepIndex ? 'is-current' : (index < stepIndex ? 'is-done' : '') });
                })),
            ]));
            card.appendChild(h('h3', { id: 'ocl-step-title', tabindex: '-1', text: step.title }));
            if (step.body) { card.appendChild(P.markdown(h('div', { className: 'ocl-step-body' }), step.body)); }
            if (step.hints.length) { card.appendChild(hintList(step)); }
            var prev = h('button', { type: 'button', className: 'ojp-button ojp-button--small', text: '이전 단계', disabled: stepIndex === 0, onclick: function () { goStep(stepIndex - 1); } });
            var next = h('button', { type: 'button', className: 'ojp-button ojp-button--tinted ojp-button--small', text: '다음 단계', disabled: stepIndex >= steps.length - 1, onclick: function () { goStep(stepIndex + 1); } });
            card.appendChild(h('div', { className: 'ocl-step-nav' }, [prev, next]));
            return card;
        }

        function goStep(index) {
            stepIndex = Math.max(0, Math.min(index, project.brief.steps.length - 1));
            remember('step', stepIndex);
            var current = guide.querySelector('.ocl-step');
            var card = stepCard();
            if (current) { current.replaceWith(card); } else { renderGuide(); return; }
            // Keep the learner's place: move focus to the new step title without scrolling the page.
            card.querySelector('#ocl-step-title').focus({ preventScroll: true });
        }

        function checklistSection() {
            var items = project.brief.checklist;
            if (!items.length) { return null; }
            var progress = checklistProgress();
            var heading = h('h3', { text: '스스로 점검 ' + progress.done + ' / ' + progress.total });
            return h('section', { className: 'ocl-guide-checklist' }, [
                heading,
                h('ul', { className: 'ocl-checklist' }, items.map(function (item) {
                    var input = h('input', { type: 'checkbox', id: 'ocl-check-' + item.id });
                    input.checked = !!checklist[item.id];
                    input.addEventListener('change', function () {
                        checklist[item.id] = input.checked;
                        if (root.oclLab) { root.oclLab.markDirty(); }
                        var now = checklistProgress();
                        heading.textContent = '스스로 점검 ' + now.done + ' / ' + now.total;
                        renderBar();
                    });
                    return h('li', {}, [input, h('label', { for: 'ocl-check-' + item.id }, [item.text, item.required ? h('span', { className: 'ocl-required', text: ' 필수' }) : null])]);
                })),
            ]);
        }

        function renderGuide() {
            var brief = project.brief;
            guide.textContent = '';
            var intro = h('section', { className: 'ocl-guide-intro' }, [
                h('h2', { text: '미션' }),
                h('p', { className: 'ocl-project-meta', text: [P.difficultyLabel(brief.difficulty), brief.estimatedMinutes ? '약 ' + brief.estimatedMinutes + '분' : null].filter(Boolean).join(' · ') }),
                project.summary ? h('p', { className: 'ocl-guide-summary', text: project.summary }) : null,
            ]);
            // The full description and goals stay one click away; the current step is the focus.
            var details = h('details', { className: 'ocl-guide-details' }, [h('summary', { text: brief.steps.length ? '전체 설명과 학습 목표' : '설명과 학습 목표' })]);
            if (brief.description) { details.appendChild(P.markdown(h('div'), brief.description)); }
            if (brief.goals.length) {
                details.appendChild(h('h4', { text: '학습 목표' }));
                details.appendChild(h('ul', {}, brief.goals.map(function (goal) { return h('li', { text: goal }); })));
            }
            if (!brief.steps.length) { details.open = true; }
            intro.appendChild(details);
            guide.appendChild(intro);
            if (brief.steps.length) { guide.appendChild(stepCard()); }
            var checks = checklistSection();
            if (checks) { guide.appendChild(checks); }
            var footer = [];
            if (brief.links.length) {
                footer.push(h('ul', { className: 'ocl-guide-links' }, brief.links.map(function (link) {
                    return h('li', {}, h('a', { href: link.url, target: '_blank', rel: 'noopener noreferrer', text: link.label }));
                })));
            }
            footer.push(h('button', { type: 'button', className: 'ojp-button ojp-button--plain ojp-button--small', text: '평가 기준 보기', onclick: function (event) { renderRubric(); sheets.rubric.open(event.currentTarget); } }));
            guide.appendChild(h('div', { className: 'ocl-guide-footer' }, footer));
        }

        // ---- Sheets -------------------------------------------------------------

        function renderRubric() {
            var body = sheets.rubric.body;
            var rubric = project.rubric;
            body.textContent = '';
            if (rubric.mode !== 'levels') {
                body.appendChild(h('p', { text: '총점 ' + P.formatPoints(rubric.maxPoints) + '점으로 평가합니다.' }));
                return;
            }
            body.appendChild(h('div', { className: 'ocl-rubric-view' }, rubric.criteria.map(function (criterion) {
                return h('section', {}, [
                    h('h4', { text: criterion.title + ' (' + P.formatPoints(criterion.levels[0].points) + '점)' }),
                    h('ul', {}, criterion.levels.map(function (level) {
                        return h('li', {}, [h('strong', { text: level.label + ' · ' + P.formatPoints(level.points) + '점' }), level.description ? ' ' + level.description : '']);
                    })),
                ]);
            })));
        }

        function gradeView(submission) {
            var rubric = project.rubric;
            var parts = [h('p', { className: 'ocl-project-score', text: '점수 ' + P.formatPoints(submission.score) + ' / ' + P.formatPoints(project.maxScore) })];
            if (rubric.mode === 'levels' && submission.grade && submission.grade.levels) {
                parts.push(h('ul', { className: 'ocl-grade-list' }, rubric.criteria.map(function (criterion) {
                    var level = criterion.levels[submission.grade.levels[criterion.id]];
                    return h('li', {}, [h('strong', { text: criterion.title + ': ' }), level ? level.label + ' (' + P.formatPoints(level.points) + '점)' : '-']);
                })));
            }
            // D-016: the feedback bundle appears only when the teacher approved it; otherwise the score alone.
            if (submission.feedbackApproved) {
                [['피드백', submission.feedback], ['잘한 점', submission.strengths], ['다음에 해볼 것', submission.next], ['종합 의견', submission.overall]].forEach(function (pair) {
                    parts.push(h('h4', { text: pair[0] }));
                    parts.push(pair[1] ? h('p', { className: 'ocl-feedback', text: pair[1] }) : h('p', { className: 'ocl-help', text: '작성하지 않음' }));
                });
            }
            // D-017: the special note appears only when approved and included in this release.
            if (submission.specialNote) {
                parts.push(h('h4', { text: '특기사항' }));
                parts.push(h('p', { className: 'ocl-feedback', text: submission.specialNote }));
            }
            return parts;
        }

        function renderHistory() {
            var body = sheets.history.body;
            body.textContent = '';
            if (!submissions.length) {
                body.appendChild(h('p', { className: 'ocl-empty', text: '아직 제출한 기록이 없습니다.' }));
            }
            submissions.forEach(function (submission) {
                var answers = project.settings.reflection.map(function (question) {
                    var answer = submission.reflection[question.id];
                    return answer ? h('div', { className: 'ocl-reflection-answer' }, [h('h5', { text: question.prompt }), h('p', { text: answer })]) : null;
                });
                body.appendChild(h('section', { className: 'ocl-history-item' }, [
                    h('h3', { text: submission.attemptNo + '번째 제출 · ' + P.formatDate(submission.submittedAt) }),
                    h('span', { className: 'ojp-status-badge ocl-state ocl-state--' + submission.status, text: submission.status === 'released' ? '결과 공개' : '채점 대기' }),
                ].concat(submission.status === 'released' ? gradeView(submission) : []).concat(answers)));
            });
            if (project.solution) {
                body.appendChild(h('h3', { text: '예시 답안' }));
                var solution = h('div', { className: 'ocl-solution' });
                P.renderCells(solution, project.solution, '예시 답안이 비어 있습니다.');
                body.appendChild(solution);
            }
        }

        function renderSubmit() {
            var body = sheets.submit.body;
            body.textContent = '';
            var left = attemptsLeft();
            if (project.pastDue) {
                body.appendChild(h('p', { className: 'ojp-notice', role: 'alert', text: '마감 시각이 지나 제출할 수 없습니다. 노트북 작업과 저장은 계속할 수 있습니다.' }));
                return;
            }
            if (left <= 0) {
                body.appendChild(h('p', { className: 'ojp-notice', role: 'alert', text: '최대 제출 횟수를 모두 사용했습니다.' }));
                return;
            }
            var progress = checklistProgress();
            var missing = project.brief.checklist.filter(function (item) { return item.required && !checklist[item.id]; });
            body.appendChild(h('p', { text: '현재 저장된 노트북을 제출합니다. 남은 제출 ' + left + '회' + (project.settings.dueAt ? ' · 마감 ' + P.formatDate(project.settings.dueAt) : '') }));
            if (progress.total) {
                body.appendChild(h('p', { className: missing.length ? 'ocl-warning' : 'ocl-description', text: '스스로 점검 ' + progress.done + ' / ' + progress.total + (missing.length ? ' · 아직 표시하지 않은 필수 항목이 ' + missing.length + '개 있습니다.' : '') }));
            }
            var form = h('form', { className: 'ocl-submit-form' });
            project.settings.reflection.forEach(function (question) {
                var id = 'ocl-reflect-' + question.id;
                form.appendChild(h('div', { className: 'ojp-field' }, [
                    h('label', { for: id, text: question.prompt + (question.required ? ' (필수)' : '') }),
                    h('textarea', { id: id, className: 'ojp-input', rows: '3', name: question.id, required: question.required, maxlength: '3000' }),
                ]));
            });
            var error = h('p', { className: 'ocl-form-error', role: 'alert', hidden: true });
            var submit = h('button', { type: 'submit', className: 'ojp-button ojp-button--primary', text: '제출하기' });
            form.appendChild(error);
            form.appendChild(h('div', { className: 'ocl-form-actions' }, [submit]));
            form.addEventListener('submit', function (event) {
                event.preventDefault();
                var reflection = {};
                project.settings.reflection.forEach(function (question) {
                    reflection[question.id] = form.querySelector('[name="' + question.id + '"]').value;
                });
                submit.disabled = true;
                error.hidden = true;
                submit.textContent = '저장 후 제출하는 중…';
                root.oclLab.flush().then(function (revision) {
                    return request('/my-projects/' + config.projectId + '/submissions', { method: 'POST', body: { revision: revision, reflection: reflection, checklist: checklist } });
                }).then(function (data) {
                    if(window.OJP&&window.OJP.participation)window.OJP.participation.refreshCurrent().catch(function(){});
                    submissions.unshift(data.submission);
                    renderBar();
                    renderHistory();
                    sheets.submit.close();
                    root.oclLab.setStatus(data.submission.attemptNo + '번째 제출을 완료했습니다.');
                    P.toast('제출했습니다.', 'success');
                    if(project.participationRequired&&attemptsLeft()>0){var resume=h('button',{type:'button',className:'ojp-button',text:'다음 제출 편집 시작'});resume.onclick=async function(){resume.disabled=true;try{var options=window.OJP&&window.OJP.participation?await window.OJP.participation.preflight(project.participationScope):{};await request('/my-projects/'+config.projectId+'/start',{method:'POST',body:{participation:options}});if(window.OJP&&window.OJP.participation)await window.OJP.participation.refreshCurrent();resume.remove();root.oclLab.setStatus('새 편집 세대에서 이어서 작성할 수 있습니다.');}catch(error){root.oclLab.setStatus(error.message);resume.disabled=false;}};field('result').parentNode.appendChild(resume);}
                }).catch(function (problem) {
                    error.textContent = problem.message || '제출하지 못했습니다.';
                    error.hidden = false;
                    submit.disabled = false;
                    submit.textContent = '제출하기';
                });
            });
            body.appendChild(form);
        }

        var renderers = { history: renderHistory, submit: renderSubmit };
        Array.prototype.forEach.call(root.querySelectorAll('[data-sheet-open]'), function (button) {
            button.disabled = true;
            button.addEventListener('click', function () {
                var name = button.getAttribute('data-sheet-open');
                if (!project || !sheets[name]) { return; }
                renderers[name]();
                sheets[name].open(button);
            });
        });
        if (guideToggle) {
            guideToggle.addEventListener('click', function () { setGuideVisible(guide.hidden); });
        }

        root.addEventListener('ocl:loaded', function (event) {
            var data = event.detail || {};
            project = data.project;
            submissions = data.submissions || [];
            commonPublication = data.commonPublication || null;
            checklist = data.checklist && typeof data.checklist === 'object' ? Object.assign({}, data.checklist) : {};
            var savedStep = parseInt(recall('step') || '0', 10);
            stepIndex = isNaN(savedStep) ? 0 : Math.max(0, Math.min(savedStep, Math.max(0, project.brief.steps.length - 1)));
            renderBar();
            renderGuide();
            setGuideVisible(recall('guide') !== 'hidden');
            Array.prototype.forEach.call(root.querySelectorAll('[data-sheet-open]'), function (button) { button.disabled = false; });
        });
    });
})();
