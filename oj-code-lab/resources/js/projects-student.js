/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
/** Learner project list: assigned projects with state, deadline and released score. */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-ocl-projects]');
        if (!root || !window.OclProject) { return; }
        var P = window.OclProject;
        var h = P.h;
        var config = JSON.parse(root.getAttribute('data-config') || '{}');
        var request = P.api(config);
        var statusEl = root.querySelector('[data-field="status"]');
        var listEl = root.querySelector('[data-field="list"]');

        function card(item) {
            var url = config.workspaceUrl + '?id=' + encodeURIComponent(item.id);
            var left = item.maxSubmissions - item.submissionCount;
            var meta = [
                P.difficultyLabel(item.difficulty),
                item.estimatedMinutes ? '약 ' + item.estimatedMinutes + '분' : null,
                item.dueAt ? '마감 ' + P.formatDate(item.dueAt) + (item.pastDue ? ' (마감됨)' : '') : '마감 없음',
            ].filter(Boolean).join(' · ');
            var result = item.score !== null && item.score !== undefined
                ? h('p', { className: 'ocl-project-score', text: '점수 ' + P.formatPoints(item.score) + ' / ' + P.formatPoints(item.maxScore) })
                : null;
            return h('article', { className: 'ocl-project-card ocl-project-task' }, [
                h('div', { className:'ocl-project-task-copy' },[
                    h('div', { className: 'ocl-project-card-head' }, [h('span', { className: 'ojp-status-badge ocl-state ocl-state--' + item.state, text: P.stateLabel(item.state) }),item.context ? h('span', { className:'ocl-project-context',text:item.context.label }):null]),
                    h('h2', { text: item.title }),item.summary ? h('p', { className:'ocl-project-summary',text:item.summary }):null,h('p', { className:'ocl-project-meta',text:meta })
                ]),
                h('div', { className:'ocl-project-task-progress' },[h('p', { className:'ocl-project-meta',text:'제출 ' + item.submissionCount + ' / ' + item.maxSubmissions + '회' + (left<=0?' · 남은 제출 없음':'') }),result]),
                h('a', { className:'ojp-button ojp-button--tinted',href:url,text:item.state==='not_started'?'시작하기':'이어서 하기' })
            ]);
        }

        request('/my-projects').then(function (data) {
            var items = (data && data.items) || [];
            statusEl.textContent = items.length ? '' : '아직 배정된 프로젝트가 없습니다.';
            statusEl.hidden = !!items.length;
            items.forEach(function (item) { listEl.appendChild(card(item)); });
        }).catch(function (error) {
            statusEl.textContent = error.message || '프로젝트 목록을 불러오지 못했습니다.';
        });
    });
})();
