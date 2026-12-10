/**
 * Teacher console dashboard behind [data-ftk-dashboard]
 * (Addon\Console_Dashboard_Page_Handler): create an activity, list
 * activities, show a roster+score table, drill into one learner's timeline.
 * Normal cookie-authenticated fetch() with an X-WP-Nonce header — unlike
 * tracker.js this never uses sendBeacon, so there's no query-string nonce
 * workaround needed here.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-ftk-dashboard]');
        if (!root) {
            return;
        }

        var config = JSON.parse(root.getAttribute('data-config') || '{}');

        var messagesEl = root.querySelector('[data-field="messages"]');
        var contextSelect = root.querySelector('[data-field="context"]');
        var activityListEl = root.querySelector('[data-field="activity-list"]');
        var scoresPanel = root.querySelector('[data-field="scores-panel"]');
        var scoresTitle = root.querySelector('[data-field="scores-title"]');
        var scoresBody = root.querySelector('[data-field="scores-body"]');
        var timelinePanel = root.querySelector('[data-field="timeline-panel"]');
        var timelineTitle = root.querySelector('[data-field="timeline-title"]');
        var timelineChart = root.querySelector('[data-field="timeline-chart"]');
        var closeTimelineButton = root.querySelector('[data-action="close-timeline"]');
        var activityFilter = root.querySelector('[data-field="activity-context-filter"]');
        var contextHelp = root.querySelector('[data-field="context-help"]') || document.createElement('p');
        var editPanel = root.querySelector('[data-field="edit-panel"]');
        var editForm = root.querySelector('[data-field="edit-form"]');
        var editingActivity = null;
        var activityRequest = 0;
        var scoreRequest = 0;
        var timelineRequest = 0;
        var timelineOpener = null;
        var detailRow = null;
        var receiptsPanel = root.querySelector('[data-field="receipts-panel"]');
        var receiptsBody = root.querySelector('[data-field="receipts-body"]');
        var scheduleRows = [];
        var createTargets = root.querySelector('[data-target-pages="create"]');
        var editTargets = root.querySelector('[data-target-pages="edit"]');
        if (createTargets) createTargets.innerHTML = window.FocusObservation.picker();
        var pendingDeletes = Object.create(null);
        var pendingArchives = Object.create(null);
        var boundaryTimer = null;
        var clockStart = Number(config.serverNowMs) || Date.now();
        var monoStart = window.performance && window.performance.now ? window.performance.now() : null;
        var wallStart = Date.now();

        function clockNow() {
            return clockStart + (monoStart === null ? Date.now() - wallStart : window.performance.now() - monoStart);
        }

        // Only the presentation changes at a known boundary. No collection,
        // activity mutation or background database polling is needed here.
        function updateSchedules() {
            clearTimeout(boundaryTimer);
            var clock = clockNow();
            var next = Infinity;
            scheduleRows.forEach(function (entry) {
                var activity = entry.activity;
                var start = Date.parse(activity.startsAt);
                var end = Date.parse(activity.endsAt);
                var status = activity.status === 'closed' || end <= clock ? 'closed' : start > clock ? 'scheduled' : 'active';
                entry.badge.className = 'ojp-status-badge ojp-status-badge--' + (activity.archived ? 'neutral' : (STATUS_TONE[status] || 'neutral'));
                entry.badge.textContent = activity.archived ? '보관' : (STATUS_LABEL[status] || status);
                entry.end.hidden = activity.archived || status !== 'active';
                if (activity.status !== 'closed') {
                    if (start > clock) { next = Math.min(next, start); }
                    if (end > clock) { next = Math.min(next, end); }
                }
            });
            if (Number.isFinite(next)) { boundaryTimer = setTimeout(updateSchedules, Math.min(2147483647, Math.max(1, next - clock))); }
        }
        document.addEventListener('visibilitychange', function () {
            if (document.visibilityState !== 'hidden') { updateSchedules(); }
        });
        window.addEventListener('pageshow', updateSchedules);

        function request(path, method, body) {
            return fetch(config.restUrl + path, {
                method: method || 'GET',
                headers: Object.assign(
                    { 'X-WP-Nonce': config.nonce },
                    body ? { 'Content-Type': 'application/json' } : {}
                ),
                body: body ? JSON.stringify(body) : undefined,
                credentials: 'same-origin',
            }).then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok) {
                        var error = new Error((data && data.message) || '요청을 처리하지 못했습니다.');
                        error.status = response.status; throw error;
                    }
                    return data;
                });
            });
        }

        // Success goes to the platform toast (2.1+); errors stay on the page
        // as an ojp-notice so the teacher can read them.
        function showMessage(text, type) {
            messagesEl.innerHTML = '';
            if ('success' === type && window.OJP && 'function' === typeof window.OJP.toast) {
                window.OJP.toast(text);
                return;
            }
            var tone = 'error' === type ? 'danger' : (type || 'info');
            var item = document.createElement('div');
            item.className = 'ojp-notice ojp-notice--' + tone;
            item.setAttribute('role', 'danger' === tone ? 'alert' : 'status');
            item.textContent = text;
            messagesEl.appendChild(item);
        }

        function emptyState(title, message) {
            var box = document.createElement('div');
            box.className = 'ojp-empty-state';
            var inner = document.createElement('div');
            var strong = document.createElement('strong');
            strong.textContent = title;
            inner.appendChild(strong);
            if (message) {
                var p = document.createElement('p');
                p.textContent = message;
                inner.appendChild(p);
            }
            box.appendChild(inner);
            return box;
        }

        function tableMessageRow(text) {
            var tr = document.createElement('tr');
            var td = document.createElement('td');
            td.colSpan = 8;
            td.className = 'ojp-empty-cell';
            td.textContent = text;
            tr.appendChild(td);
            return tr;
        }

        function loadContexts() {
            // New schedules target groups only. The schedule filter also lists
            // classes so older class-targeted schedules stay reachable.
            var groups = request('/contexts');
            var filterContexts = request('/contexts?scope=filter').catch(function () { return null; });
            return Promise.all([groups, filterContexts]).then(function (results) {
                var contexts = results[0].filter(function (context) { return context.type === 'group'; });
                var all = results[1] || contexts;
                contextSelect.innerHTML = '';
                contextHelp.textContent = '';
                contextHelp.hidden = true;
                activityFilter.innerHTML = '<option value="">모든 대상</option>';
                all.slice().sort(function (a, b) {
                    return (a.type === 'group' ? 0 : 1) - (b.type === 'group' ? 0 : 1);
                }).forEach(function (context) {
                    var filterOption = document.createElement('option');
                    filterOption.value = context.type + ':' + context.id;
                    filterOption.textContent = context.label + (context.type === 'group' ? ' (그룹)' : ' (이전 수업 대상)');
                    activityFilter.appendChild(filterOption);
                });
                if (0 === contexts.length) {
                    contextSelect.innerHTML = '<option value="">배정할 그룹이 없습니다</option>';
                    contextHelp.textContent = '활동을 배정할 그룹이 없습니다. 콘솔의 그룹 관리에서 그룹과 학생 명단을 먼저 준비해 주세요. 기존 활동은 목록에서 관리할 수 있습니다.';
                    contextHelp.hidden = false;
                    return;
                }
                var placeholder = document.createElement('option');
                placeholder.value = '';
                placeholder.textContent = '그룹 선택';
                contextSelect.appendChild(placeholder);
                contexts.forEach(function (context) {
                    var option = document.createElement('option');
                    option.value = 'group:' + context.id;
                    option.textContent = context.label;
                    contextSelect.appendChild(option);
                });
            }).catch(function (error) {
                contextSelect.innerHTML = '<option value="">불러오기 실패</option>';
                showMessage(error.message, 'error');
            });
        }

        function formatWindow(activity) {
            var start = new Date(activity.startsAt);
            var end = new Date(activity.endsAt);
            var fmt = function (d) {
                return d.getFullYear() + '.' + (d.getMonth() + 1) + '.' + d.getDate() + ' '
                    + String(d.getHours()).padStart(2, '0') + ':' + String(d.getMinutes()).padStart(2, '0') + ':' + String(d.getSeconds()).padStart(2, '0');
            };
            return fmt(start) + ' ~ ' + fmt(end);
        }

        var STATUS_LABEL = { scheduled: '예정', active: '진행 중', closed: '종료' };
        var STATUS_TONE = { scheduled: 'info', active: 'success', closed: 'neutral' };

        function localValue(value) {
            var date = new Date(value);
            var pad = function (number) { return String(number).padStart(2, '0'); };
            return date.getFullYear() + '-' + pad(date.getMonth() + 1) + '-' + pad(date.getDate())
                + 'T' + pad(date.getHours()) + ':' + pad(date.getMinutes()) + ':' + pad(date.getSeconds());
        }

        function isoValue(value) {
            var date = new Date(value);
            if (!value || !Number.isFinite(date.getTime()) || localValue(date) !== (value.length === 16 ? value + ':00' : value)) {
                throw new Error('실제 존재하는 날짜와 시각을 입력해 주세요.');
            }
            return date.toISOString();
        }

        function problemIds(value) {
            if (!value.trim()) { return null; }
            var parts = value.split(',').map(function (part) { return part.trim(); });
            if (parts.some(function (part) { return !/^[1-9][0-9]*$/.test(part) || !Number.isSafeInteger(Number(part)); })) {
                throw new Error('대상 문제 번호를 양의 정수로 입력해 주세요.');
            }
            return parts.map(Number);
        }

        function contextLabel(activity) {
            return (activity.contextLabel || activity.contextId) + (activity.contextType === 'group' ? ' (그룹)' : ' (이전 수업 대상)');
        }

        function hideReports() {
            scoreRequest += 1; closeDetail(false);
            scoresPanel.hidden = true; receiptsPanel.hidden = true;
            receiptsBody.replaceChildren(); scoresBody.replaceChildren();
            var statistics = root.querySelector('#ftk-teacher-statistics');
            if (statistics) { statistics.hidden = true; }
        }

        function editActivity(activity) {
            editingActivity = activity;
            editPanel.hidden = false;
            editPanel.querySelector('[data-field="edit-context"]').textContent = contextLabel(activity);
            editForm.querySelector('[data-field="edit-name"]').value = activity.name;
            editForm.querySelector('[data-field="edit-starts-at"]').value = localValue(activity.startsAt);
            editForm.querySelector('[data-field="edit-ends-at"]').value = localValue(activity.endsAt);
            editForm.querySelector('[data-field="edit-problem-ids"]').value = (activity.problemIds || []).join(', ');
            editForm.querySelector('[data-field="edit-name"]').disabled = !!activity.designVersion;
            editForm.querySelector('[data-field="edit-problem-ids"]').disabled = !!activity.designVersion;
            if (editTargets) editTargets.innerHTML = window.FocusObservation.picker((activity.targetPages || []).map(function (t) { return t.path; }), !!activity.designVersion || Date.parse(activity.startsAt) <= Date.now());
            ['focus', 'selfreg', 'activity'].forEach(function (key, index) {
                editForm.querySelector('[data-field="edit-weight-' + key + '"]').value = activity[['weightFocus', 'weightSelfreg', 'weightActivity'][index]];
                editForm.querySelector('[data-field="edit-weight-' + key + '"]').disabled = !!activity.designVersion;
            });
            editForm.querySelector('[data-field="edit-starts-at"]').focus();
        }

        function confirmEnd(activity, row) {
            activityListEl.querySelectorAll('[data-field="end-confirmation"]').forEach(function (item) { item.remove(); });
            var confirmation = document.createElement('tr');
            confirmation.setAttribute('data-field', 'end-confirmation');
            var cell = document.createElement('td');
            cell.colSpan = 4;
            var notice = document.createElement('div');
            notice.className = 'ojp-notice ojp-notice--warning ftk-end-confirmation';
            notice.setAttribute('role', 'status');
            var text = document.createElement('p');
            text.textContent = '“' + activity.name + '”을 지금 종료할까요? 종료한 활동은 다시 열 수 없습니다. 이 활동의 기록 수집과 자동 학습 확인을 중단합니다. 다른 진행 중인 활동이 있으면 해당 활동은 계속됩니다.';
            notice.appendChild(text);
            var finish = document.createElement('button');
            finish.type = 'button'; finish.className = 'ojp-button ojp-button--small'; finish.textContent = '지금 종료 확인';
            finish.setAttribute('data-action', 'confirm-end');
            finish.addEventListener('click', function () {
                finish.disabled = true;
                request('/activities/' + activity.id, 'PATCH', { status: 'closed' }).then(function () {
                    showMessage('활동을 종료했습니다.', 'success');
                    hideReports();
                    if (editingActivity && editingActivity.id === activity.id) { editPanel.hidden = true; editingActivity = null; }
                    loadActivities();
                }).catch(function (error) { finish.disabled = false; showMessage(error.message, 'error'); });
            });
            var cancel = document.createElement('button');
            cancel.type = 'button'; cancel.className = 'ojp-button ojp-button--small ojp-button--plain'; cancel.textContent = '취소';
            cancel.setAttribute('data-action', 'cancel-end');
            cancel.addEventListener('click', function () { confirmation.remove(); });
            notice.appendChild(finish); notice.appendChild(cancel); cell.appendChild(notice); confirmation.appendChild(cell);
            row.parentNode.insertBefore(confirmation, row.nextSibling);
        }

        function focusWithoutScroll(target) {
            if (!target || typeof target.focus !== 'function') { return; }
            try { target.focus({ preventScroll: true }); } catch (error) { target.focus(); }
        }

        function hasFocus(container) {
            return container && container.contains(document.activeElement);
        }

        function confirmDelete(activity, row) {
            if (Object.keys(pendingDeletes).length) { return; }
            activityListEl.querySelectorAll('[data-field="delete-confirmation"]').forEach(function (item) { item.remove(); });
            var confirmation = document.createElement('tr');
            confirmation.setAttribute('data-field', 'delete-confirmation');
            var cell = document.createElement('td'); cell.colSpan = 4;
            var notice = document.createElement('div');
            notice.className = 'ojp-notice ojp-notice--warning ftk-delete-confirmation';
            notice.setAttribute('role', 'group');
            notice.setAttribute('aria-labelledby', 'ftk-delete-name-' + activity.id + ' ftk-delete-title-' + activity.id);
            var name = document.createElement('p');
            name.id = 'ftk-delete-name-' + activity.id;
            name.textContent = activity.name;
            notice.appendChild(name);
            var text = document.createElement('p');
            text.id = 'ftk-delete-title-' + activity.id;
            text.textContent = '활동을 삭제할까요?';
            text.setAttribute('tabindex', '-1');
            notice.appendChild(text);
            var policy = document.createElement('p');
            policy.textContent = '활동을 목록과 결과에서 삭제하고 이 활동의 기록 수집·자동 확인을 중단합니다. 기존 학습 기록과 주간·월간 누적 통계는 보관기간에 따라 유지되며 다른 활동은 계속됩니다. 삭제한 활동은 복구할 수 없습니다.';
            notice.appendChild(policy);
            var errorText = document.createElement('p');
            errorText.setAttribute('role', 'alert');
            errorText.setAttribute('data-field', 'delete-error');
            notice.appendChild(errorText);
            var finish = document.createElement('button');
            finish.type = 'button'; finish.className = 'ojp-button ojp-button--small';
            finish.textContent = '삭제 확인'; finish.setAttribute('data-action', 'confirm-delete');
            var cancel = document.createElement('button');
            cancel.type = 'button'; cancel.className = 'ojp-button ojp-button--small ojp-button--plain';
            cancel.textContent = '취소'; cancel.setAttribute('data-action', 'cancel-delete');
            cancel.addEventListener('click', function () {
                if (pendingDeletes[activity.id]) { return; }
                confirmation.remove();
                var trigger = row.querySelector('[data-action="delete-activity"]');
                focusWithoutScroll(trigger);
                trigger.scrollIntoView({ block: 'nearest', inline: 'nearest' });
            });
            finish.addEventListener('click', function () {
                if (pendingDeletes[activity.id]) { return; }
                pendingDeletes[activity.id] = true;
                var inside = hasFocus(confirmation);
                if (inside) { focusWithoutScroll(text); }
                finish.disabled = true; cancel.disabled = true;
                activityListEl.querySelectorAll('[data-action="delete-activity"]').forEach(function (button) { button.disabled = true; });
                notice.setAttribute('aria-busy', 'true');
                errorText.textContent = '';
                request('/activities/' + activity.id, 'DELETE').then(function (result) {
                    if (!result || result.deleted !== true || String(result.id) !== String(activity.id)) {
                        throw new Error('삭제 결과를 확인하지 못했습니다. 목록을 다시 확인해 주세요.');
                    }
                    var statistics = root.querySelector('#ftk-teacher-statistics');
                    var focused = document.activeElement;
                    var restore = hasFocus(confirmation) || hasFocus(scoresPanel) || hasFocus(timelinePanel) || hasFocus(statistics)
                        || (editingActivity && editingActivity.id === activity.id && hasFocus(editPanel));
                    hideReports();
                    if (editingActivity && editingActivity.id === activity.id) { editPanel.hidden = true; editingActivity = null; }
                    delete pendingDeletes[activity.id];
                    showMessage('활동을 삭제했습니다.', 'success');
                    return loadActivities().then(function () {
                        if (restore && (document.activeElement === focused || document.activeElement === document.body || !document.activeElement.isConnected)) {
                            focusWithoutScroll(activityFilter);
                        }
                    });
                }).catch(function (error) {
                    delete pendingDeletes[activity.id];
                    finish.disabled = false; cancel.disabled = false;
                    notice.setAttribute('aria-busy', 'false');
                    activityListEl.querySelectorAll('[data-action="delete-activity"]').forEach(function (button) { button.disabled = false; });
                    var explanation = error instanceof TypeError
                        ? '활동을 삭제하지 못했습니다. 연결 상태를 확인하고 다시 시도해 주세요.' : error.message;
                    errorText.textContent = explanation;
                    showMessage(explanation, 'error');
                    if (document.activeElement === text && finish.isConnected) { focusWithoutScroll(finish); }
                });
            });
            notice.appendChild(finish); notice.appendChild(cancel); cell.appendChild(notice); confirmation.appendChild(cell);
            row.parentNode.insertBefore(confirmation, row.nextSibling);
            var tableWrap = row.closest('.ojp-table-wrap');
            if (tableWrap) { tableWrap.scrollLeft = 0; }
            // Explicit deletion opens the inline confirmation; its safe action
            // receives focus so a repeated Enter cannot confirm accidentally.
            focusWithoutScroll(cancel);
        }

        function archiveActivity(activity, button) {
            if (button.disabled) return;
            var scrollWrap = button.closest('.ojp-table-wrap');
            var previousScroll = scrollWrap ? scrollWrap.scrollLeft : 0;
            var pending = pendingArchives[activity.id];
            if (!pending) {
                pending = { archived: !activity.archived, revision: activity.archiveRevision,
                    commandId: window.crypto && window.crypto.randomUUID ? window.crypto.randomUUID() : 'archive_' + Date.now() + '_' + Math.random().toString(36).slice(2) };
                pendingArchives[activity.id] = pending;
            }
            button.disabled = true;
            button.setAttribute('aria-busy', 'true');
            var label = button.textContent; button.textContent = '저장 중…';
            request('/activities/' + activity.id + '/archive', 'POST', pending).then(function (result) {
                if (!result || result.id !== activity.id || result.archived !== pending.archived) throw new Error('보관 상태를 확인하지 못했습니다. 다시 시도하세요.');
                delete pendingArchives[activity.id];
                showMessage(result.archived ? '평가를 보관했습니다. 학생에게 숨기며 교사 기록은 유지합니다.' : '보관을 해제했습니다. 이전 공개 설정을 유지합니다.', 'success');
                return loadActivities().then(function () {
                    var target = activityListEl.querySelector('[data-archive-id="' + activity.id + '"]');
                    if (target && target.closest('.ojp-table-wrap')) target.closest('.ojp-table-wrap').scrollLeft = previousScroll;
                    if (target && (document.activeElement === document.body || document.activeElement === button)) focusWithoutScroll(target);
                });
            }).catch(function (error) {
                button.disabled = false;
                button.removeAttribute('aria-busy'); button.textContent = label;
                showMessage(error instanceof TypeError || error instanceof SyntaxError ? '저장 결과를 확인하지 못했습니다. 같은 버튼으로 다시 시도하세요.' : error.message, 'error');
            });
        }

        function loadActivities(changingScope) {
            var requestId = ++activityRequest;
            if (changingScope === true) {
                activityListEl.textContent = '불러오는 중…';
            }
            var value = activityFilter.value;
            var separator = value.indexOf(':');
            var query = value ? '?context_type=' + encodeURIComponent(value.slice(0, separator))
                + '&context_id=' + encodeURIComponent(value.slice(separator + 1)) : '';
            return request('/activities' + query).then(function (activities) {
                if (requestId !== activityRequest) { return; }
                clearTimeout(boundaryTimer);
                scheduleRows = [];
                activityListEl.innerHTML = '';
                if (0 === activities.length) {
                    activityListEl.appendChild(emptyState('배포한 관찰 활동이 없습니다', config.canManage ? '관찰 설계에서 범위를 정한 뒤 그룹에 배포하세요.' : '열람할 활동이 없습니다.'));
                    return;
                }

                var wrap = document.createElement('div');
                wrap.className = 'ojp-table-wrap';
                wrap.innerHTML = '<table class="ojp-table ftk-activity-table"><thead><tr>'
                    + '<th scope="col">활동</th>'
                    + '<th scope="col">참여 기록</th>'
                    + '<th scope="col">상태</th>'
                    + '<th scope="col"><span class="ojp-visually-hidden">작업</span></th>'
                    + '</tr></thead><tbody></tbody></table>';
                var tbody = wrap.querySelector('tbody');

                activities.forEach(function (activity) {
                    var tr = document.createElement('tr');
                    tr.setAttribute('data-activity-id', activity.id);
                    tr.innerHTML = '<td><button type="button" class="ojp-button ojp-button--plain" data-action="view-overview"><strong></strong></button><span class="ftk-activity-context"></span><span class="ftk-activity-window"></span></td>'
                        + '<td><button type="button" class="ojp-button ojp-button--plain" data-action="view-receipts"></button></td>'
                        + '<td><span class="ojp-status-badge"></span></td>'
                        + '<td class="ftk-row-actions"><div class="ftk-schedule-actions">'
                        + '<button type="button" class="ojp-button ojp-button--small" data-action="edit-activity">시간 수정</button>'
                        + '<button type="button" class="ojp-button ojp-button--small ojp-button--plain" data-action="end-activity">지금 종료</button>'
                        + '<button type="button" class="ojp-button ojp-button--small ojp-button--plain" data-action="archive-activity"></button>'
                        + '<button type="button" class="ojp-button ojp-button--small ojp-button--plain" data-action="delete-activity">삭제</button></div></td>';

                    tr.querySelector('strong').textContent = activity.name;
                    tr.querySelector('.ftk-activity-context').textContent = contextLabel(activity);
                    tr.querySelector('.ftk-activity-window').textContent = formatWindow(activity);
                    if (activity.designVersion) tr.querySelector('.ftk-activity-window').append(' · 배포본 v'+activity.designVersion);
                    if ((activity.targetPages || []).length) tr.querySelector('.ftk-activity-window').append(' · 목표: '+activity.targetPages.map(function(t){return t.path;}).join(', '));
                    var badge = tr.querySelector('.ojp-status-badge');
                    var status = activity.effectiveStatus || activity.status;
                    badge.className = 'ojp-status-badge ojp-status-badge--' + (activity.archived ? 'neutral' : (STATUS_TONE[status] || 'neutral'));
                    badge.textContent = activity.archived ? '보관' : (STATUS_LABEL[status] || status);
                    var archive = tr.querySelector('[data-action="archive-activity"]');
                    archive.hidden = !config.canManage;
                    archive.textContent = activity.archived ? '보관 해제' : '보관';
                    archive.setAttribute('data-archive-id', activity.id);
                    archive.setAttribute('aria-label', activity.name + ' ' + archive.textContent);
                    archive.addEventListener('click', function () { archiveActivity(activity, archive); });
                    var edit = tr.querySelector('[data-action="edit-activity"]');
                    if (config.teacherJournal) {
                        window.FocusJournal.button(edit.parentNode, '배포 보고서', request, activity, 0, 'report');
                        window.FocusJournal.button(edit.parentNode, '세부 설정', request, activity, 0, 'settings');
                    }
                    edit.disabled = activity.status === 'closed' || activity.canEditSchedule === false;
                    if (edit.disabled) { edit.title = '종료했거나 원시 기록 보관 기간이 끝난 활동입니다.'; }
                    edit.addEventListener('click', function () { editActivity(activity); });
                    var end = tr.querySelector('[data-action="end-activity"]');
                    end.hidden = status !== 'active';
                    end.addEventListener('click', function () { confirmEnd(activity, tr); });
                    scheduleRows.push({ activity: activity, badge: badge, end: end });
                    var remove = tr.querySelector('[data-action="delete-activity"]');
                    remove.disabled = Object.keys(pendingDeletes).length > 0;
                    remove.setAttribute('aria-label', activity.name + ' 삭제');
                    remove.addEventListener('click', function () { confirmDelete(activity, tr); });

                    tr.querySelector('[data-action="view-overview"]').addEventListener('click', function () { workspace.overview(activity); });
                    var count = tr.querySelector('[data-action="view-receipts"]');
                    count.disabled = !Number.isSafeInteger(activity.participantCount);
                    count.textContent = count.disabled ? '확인 불가' : activity.participantCount+'명';
                    count.setAttribute('aria-label', activity.name+' 참여 기록 '+count.textContent);
                    count.addEventListener('click', function () { showReceipts(activity); });

                    tbody.appendChild(tr);
                });

                activityListEl.appendChild(wrap);
                updateSchedules();
            }).catch(function (error) {
                if (requestId !== activityRequest) { return; }
                activityListEl.innerHTML = '';
                activityListEl.appendChild(emptyState('활동 목록을 불러오지 못했습니다', '잠시 후 화면을 새로 고쳐 주세요.'));
                showMessage(error.message, 'error');
            });
        }

        function pct(value) {
            return Number(value).toFixed(1) + '%';
        }

        function statusLabel(row) {
            return (({ provisional: '진행 중', complete: '계산 완료', incomplete: '기록 일부 누락',
                archived: '최종 집계 보관', no_data: '관측 자료 없음', unavailable: '원시 기록 없음' })[row.dataStatus] || '확인 필요')
                + (row.activityEligible === false && ['no_data', 'unavailable'].indexOf(row.dataStatus) === -1 ? ' · 입력·제출 미평가' : '');
        }

        function showScores(activity, refreshing) {
            workspace.roster(activity);
            var requestId = ++scoreRequest;
            timelineRequest += 1;
            timelinePanel.hidden = true;
            scoresPanel.hidden = false;
            scoresTitle.textContent = activity.name + ' · 관찰 현황';
            scoresTitle.tabIndex = -1; if (!refreshing) focusWithoutScroll(scoresTitle);
            scoresBody.innerHTML = '';
            scoresBody.appendChild(tableMessageRow('불러오는 중…'));

            return request('/activities/' + activity.id + '/scores').then(function (data) {
                if (requestId !== scoreRequest) { return; }
                scoresBody.innerHTML = '';
                if (0 === data.rows.length) {
                    scoresBody.appendChild(tableMessageRow('명단을 찾을 수 없습니다.'));
                    return;
                }

                data.rows.forEach(function (row) {
                    var available = row.dataStatus !== 'no_data' && row.dataStatus !== 'unavailable';
                    var scoreAvailable = available && row.dataStatus !== 'incomplete' && !row.hasDeliveryGaps && !row.hasObservationGaps
                        && row.scoreEligible !== false && typeof row.scoreTotal === 'number';
                    var tr = document.createElement('tr');
                    if (row.needsReview) {
                        tr.className = 'ftk-needs-review';
                    }

                    tr.innerHTML = '<td data-f="name"></td>'
                        + '<td>' + (available ? pct(row.focusRatio) : '—') + '</td>'
                        + '<td>' + (available ? Number(row.blurCount) : '—') + '</td>'
                        + '<td>' + (available ? Number(row.avgRecoverySeconds).toFixed(1) + '초' : '—') + '</td>'
                        + '<td>' + (available && row.activityEligible === false ? '미평가' : (available && typeof row.activityWindowRatio === 'number' ? pct(row.activityWindowRatio) : '—')) + '</td>'
                        + '<td><strong>' + (available && row.scoreEligible === false ? '미평가' : (scoreAvailable ? Number(row.scoreTotal).toFixed(1) : '—')) + '</strong></td>'
                        + '<td data-f="status"></td>'
                        + '<td class="ftk-row-actions"><button type="button" class="ojp-button ojp-button--small ojp-button--plain" data-action="view-timeline">상세 보기</button>'
                        + '<button type="button" class="ojp-button ojp-button--small ojp-button--plain" data-action="view-statistics">누적 통계</button></td>';

                    // Names go in as text, not markup.
                    var nameCell = tr.querySelector('[data-f="name"]');
                    nameCell.textContent = row.displayName;
                    tr.querySelector('[data-f="status"]').textContent = statusLabel(row);
                    if (row.needsReview) {
                        var flag = document.createElement('span');
                        flag.className = 'ojp-status-badge ojp-status-badge--warning ftk-review-badge';
                        flag.title = '관측 자료와 수업 맥락을 함께 확인해 주세요. 입력이 적어도 읽거나 생각하는 중일 수 있습니다.';
                        flag.textContent = '검토 필요';
                        nameCell.appendChild(flag);
                    }

                    bindOriginal(tr.querySelector('[data-action="view-timeline"]'), activity, row);
                    if (config.teacherJournal) {
                        window.FocusJournal.button(tr.lastElementChild, '학생별 특기사항', request, activity, row.userId, 'note', row.displayName);
                    }
                    tr.querySelector('[data-action="view-statistics"]').addEventListener('click', function () {
                        document.dispatchEvent(new CustomEvent('ftk:student-statistics', { detail: {
                            userId: row.userId, displayName: row.displayName,
                            contextType: activity.contextType, contextId: activity.contextId,
                            contextLabel: activity.contextLabel || activity.contextId,
                        } }));
                    });

                    scoresBody.appendChild(tr);
                });
            }).catch(function (error) {
                if (requestId !== scoreRequest) { return; }
                scoresBody.innerHTML = '';
                scoresBody.appendChild(tableMessageRow('불러오지 못했습니다.'));
                showMessage(error.message, 'error');
            });
        }

        function showReceipts(activity, refreshing) {
            workspace.roster(activity,true);
            var requestId = ++scoreRequest;
            receiptsPanel.hidden = false;
            var title = receiptsPanel.querySelector('h2');
            title.textContent = activity.name+' · 참여 기록'; if (!refreshing) focusWithoutScroll(title);
            function message(text) {
                var row = tableMessageRow(text); row.cells[0].colSpan = 3; receiptsBody.replaceChildren(row);
            }
            message('불러오는 중…');
            return request('/activities/'+activity.id+'/receipts').then(function (data) {
                if (requestId !== scoreRequest) return;
                title.textContent = activity.name+' · 참여 기록 '+data.rows.length+'명';
                if (!data.rows.length) { message('이 활동 범위에 보관된 참여 기록이 없습니다.'); return; }
                receiptsBody.replaceChildren();
                data.rows.forEach(function (learner) {
                    var row = receiptsBody.insertRow();
                    var name = document.createElement('th'); name.scope = 'row'; name.textContent = learner.displayName; row.append(name);
                    var evidence = row.insertCell();
                    evidence.append('참여 기록 있음 · 세션 '+learner.sessionCount+'건');
                    var detail = document.createElement('small'); detail.className = 'ftk-receipt-time';
                    if (Number.isSafeInteger(learner.lastSessionRecordMs)) {
                        var date = new Date(learner.lastSessionRecordMs), time = document.createElement('time');
                        time.dateTime = date.toISOString();
                        time.textContent = date.toLocaleString('ko-KR',{year:'numeric',month:'numeric',day:'numeric',hour:'2-digit',minute:'2-digit',hourCycle:'h23'});
                        detail.append('최근 세션 기록: ',time);
                    } else { detail.textContent = '기간 내 세션 기록 시각 미확인'; }
                    evidence.append(detail);
                    var button = document.createElement('button'); button.type = 'button'; button.className = 'ojp-button ojp-button--small';
                    button.dataset.action = 'view-original'; button.textContent = '원본 보기'; row.insertCell().append(button);
                    bindOriginal(button, activity, learner);
                });
            }).catch(function (error) { if (requestId === scoreRequest) message(error.message); });
        }

        function closeDetail(restoreFocus) {
            ++timelineRequest;
            timelinePanel.hidden = true;
            timelineChart.replaceChildren(); timelineTitle.textContent = '';
            if (detailRow) { root.appendChild(timelinePanel); detailRow.remove(); detailRow = null; }
            if (timelineOpener) {
                timelineOpener.setAttribute('aria-expanded', 'false');
                if (restoreFocus) focusWithoutScroll(timelineOpener);
                timelineOpener = null;
            }
        }

        function bindOriginal(button, activity, learner) {
            button.setAttribute('aria-expanded','false');
            button.setAttribute('aria-controls','ftk-inline-record');
            button.setAttribute('aria-label',learner.displayName+' 관찰 원본 보기');
            button.addEventListener('click', function () {
                if (timelineOpener === button) { closeDetail(true); return; }
                closeDetail(false); timelineOpener = button; button.setAttribute('aria-expanded','true');
                var owner = button.closest('tr'); detailRow = document.createElement('tr');
                var cell = detailRow.insertCell(); cell.colSpan = owner.cells.length;
                owner.after(detailRow); cell.appendChild(timelinePanel);
                showTimeline(activity, learner.userId, learner.displayName);
            });
        }

        function showTimeline(activity, userId, displayName) {
            var requestId = ++timelineRequest;
            var statistics = root.querySelector('#ftk-teacher-statistics');
            if (statistics) statistics.hidden = true;
            timelinePanel.hidden = false;
            timelineTitle.textContent = activity.name + ' · ' + displayName;
            timelineTitle.tabIndex = -1; focusWithoutScroll(timelineTitle);
            timelineChart.textContent = '불러오는 중…';

            request('/activities/' + activity.id + '/participants/' + userId + '/timeline').then(function (data) {
                if (requestId !== timelineRequest) { return; }
                timelineChart.innerHTML = '';
                if (['archived', 'unavailable', 'no_data'].indexOf(data.dataStatus) !== -1) {
                    timelineChart.appendChild(emptyState('원시 타임라인을 표시할 수 없습니다', data.dataStatus === 'archived'
                        ? '보관 기간이 끝나 최종 집계만 남아 있습니다.' : '관측 자료가 없습니다. 이탈로 단정할 수 없습니다.'));
                    return;
                }
                if (data.dataStatus === 'incomplete') {
                    timelineChart.appendChild(emptyState('기록 일부가 누락됐습니다', '관측된 구간만 표시합니다. 전체 집중 상태로 해석하지 마세요.'));
                }
                timelineChart.insertAdjacentHTML('beforeend', window.FocusObservation.view(data, activity.targetPages || []));
                timelineChart.appendChild(renderTimelineSvg(data));
                var download = document.createElement('button');
                download.type = 'button'; download.className = 'ojp-button';
                download.textContent = '학생 관찰 보고서 내려받기';
                download.addEventListener('click', function () {
                    var records = Array.from(timelineChart.querySelectorAll('[data-category-transitions] li,[data-page-visits] tbody tr')).map(function (r) {
                        return r.cells ? Array.from(r.cells, function(c){return c.textContent;}).join(' · ') : r.textContent;
                    });
                    var text = [activity.name, displayName, formatWindow(activity), timelineChart.querySelector('.focus-readout').innerText, '관측 이력'].concat(records).join('\n');
                    var url = URL.createObjectURL(new Blob([text], {type:'text/plain;charset=utf-8'}));
                    var link = document.createElement('a'); link.href=url; link.download='관찰보고서-'+activity.id+'-'+userId+'.txt'; link.click(); setTimeout(function(){ URL.revokeObjectURL(url); },1000);
                });
                timelineChart.appendChild(download);
            }).catch(function (error) {
                if (requestId !== timelineRequest) { return; }
                timelineChart.textContent = '불러오지 못했습니다.';
                showMessage(error.message, 'error');
            });
        }

        function renderTimelineSvg(data) {
            var width = 800;
            var categories = Array.isArray(data.categorySpans) ? data.categorySpans.filter(function (span) {
                return Number.isFinite(Number(span.startedAt)) && Number.isFinite(Number(span.endedAt)) && Number(span.endedAt) > Number(span.startedAt);
            }) : [];
            var height = categories.length ? 130 : 90;
            var barY = 30;
            var barHeight = 30;
            var windowStart = data.windowStartsAtMs;
            var windowSpan = Math.max(1, data.windowEndsAtMs - windowStart);

            function x(ms) {
                return ((ms - windowStart) / windowSpan) * width;
            }
            function offset(value) {
                if (!Number.isFinite(Number(value))) { return '—'; }
                var seconds = Math.max(0, Math.floor((Number(value) - windowStart) / 1000));
                return Math.floor(seconds / 60) + ':' + String(seconds % 60).padStart(2, '0');
            }

            var svgParts = [];
            svgParts.push(
                '<svg viewBox="0 0 ' + width + ' ' + height + '" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="관측된 화면 활성 타임라인">'
            );
            // Background = away/hidden (nothing tracked here). Colours come
            // from the ftk-tl-* classes in console.css (platform tokens).
            svgParts.push('<rect class="ftk-tl-away" x="0" y="' + barY + '" width="' + width + '" height="' + barHeight + '" />');

            (data.spans || []).forEach(function (span) {
                var sx = Math.max(0, x(span.startedAt));
                var ex = Math.min(width, x(span.endedAt));
                if (ex > sx) {
                    svgParts.push('<rect class="ftk-tl-active" x="' + sx + '" y="' + barY + '" width="' + (ex - sx) + '" height="' + barHeight + '" />');
                }
            });

            (data.markers || []).forEach(function (marker) {
                var mx = x(marker.occurredAt);
                var markerClass = marker.type === 'submit' ? 'ftk-tl-submit' : (marker.type === 'run' ? 'ftk-tl-run' : 'ftk-tl-other');
                svgParts.push('<circle class="' + markerClass + '" cx="' + mx + '" cy="' + (barY + barHeight + 12) + '" r="4" />');
            });

            var categoryLabels = { problem: '문제 풀이', submission: '제출·결과', material: '학습자료', practice: '실습·학습도구',
                game: '교육게임', discussion: '질문·토론', other: '기타 내부 학습', unclassified: '이전 기록·미분류' };
            function categoryKey(span) { return Object.prototype.hasOwnProperty.call(categoryLabels, span.category) ? span.category : 'unclassified'; }
            function categoryLabel(span) { return span.category === 'practice' && span.subtype === 'ml' ? 'ML 실습' : categoryLabels[categoryKey(span)]; }
            if (categories.length) {
                svgParts.push('<text x="0" y="95" class="ftk-tl-category-label">페이지 범주</text>');
                categories.forEach(function (span) {
                    var sx = Math.max(0, x(Number(span.startedAt))); var ex = Math.min(width, x(Number(span.endedAt)));
                    if (ex > sx) svgParts.push('<rect class="ftk-category-' + categoryKey(span) + '" x="' + sx + '" y="100" width="' + (ex - sx) + '" height="18"><title>' + categoryLabel(span) + '</title></rect>');
                });
            }

            svgParts.push('</svg>');

            var wrapper = document.createElement('div');
            wrapper.innerHTML = svgParts.join('');

            var legend = document.createElement('p');
            legend.className = 'ftk-timeline-legend';
            legend.innerHTML = '<span><span class="ftk-legend-swatch ftk-legend-swatch--active"></span>활성</span>'
                + '<span><span class="ftk-legend-swatch ftk-legend-swatch--away"></span>비활성/관측 안 됨</span>'
                + '<span><span class="ftk-legend-swatch ftk-legend-swatch--dot ftk-legend-swatch--submit"></span>제출</span>'
                + '<span><span class="ftk-legend-swatch ftk-legend-swatch--dot ftk-legend-swatch--run"></span>실행</span>';
            wrapper.appendChild(legend);
            var note = document.createElement('p'); note.className = 'ojp-muted';
            note.textContent = '페이지 범주는 관측된 이용 흐름입니다. 범주 이동만으로 감점하거나 미집중으로 판단하지 않습니다.';
            wrapper.appendChild(note);
            if (categories.length) {
                var disclosure = document.createElement('details'); disclosure.className = 'ftk-category-transitions';
                var heading = document.createElement('summary'); heading.textContent = '페이지 범주 전환과 관측 구간 보기'; disclosure.appendChild(heading);
                var list = document.createElement('ol'); list.setAttribute('data-category-transitions', '');
                categories.forEach(function (span) {
                    var item = document.createElement('li');
                    item.setAttribute('data-timeline-category', categoryKey(span) + (span.subtype === 'ml' ? ':ml' : ''));
                    item.textContent = '활동 시작 후 ' + offset(span.startedAt) + '~' + offset(span.endedAt) + ' · ' + categoryLabel(span)
                        + (span.active === true ? ' · 화면 활성' : ' · 비활성/관측 안 됨');
                    list.appendChild(item);
                });
                disclosure.appendChild(list); wrapper.appendChild(disclosure);
            } else {
                var missing = document.createElement('p'); missing.className = 'ojp-muted';
                missing.textContent = '이 구간의 페이지 분류 자료가 없습니다. 분류 이전 기록은 다른 범주로 추정하지 않습니다.'; wrapper.appendChild(missing);
            }
            var visits = document.createElement('details'); visits.className = 'ftk-page-visits';
            var visitsHeading = document.createElement('summary'); visitsHeading.textContent = '페이지 방문 기록(탭별)'; visits.appendChild(visitsHeading);
            var visitsNote = document.createElement('p'); visitsNote.className = 'ojp-muted';
            visitsNote.textContent = '개별 페이지·탭에서 관측된 이력입니다. 서로 겹치는 구간이 있어 아래 시간을 직접 합산하면 중복될 수 있습니다. 전체 시간은 범주별 누적 기록을 확인해 주세요. 시작·종료는 활동 시작 후 경과 시간입니다.';
            visits.appendChild(visitsNote);
            var pages = Array.isArray(data.pages) ? data.pages.slice(0, 500) : [];
            if (data.pageRecordsTruncated === true || (Array.isArray(data.pages) && data.pages.length > 500)) {
                var truncated = document.createElement('p'); truncated.className = 'ojp-muted'; truncated.setAttribute('data-page-records-truncated', '');
                truncated.textContent = '페이지 방문 기록은 최대 500개만 표시합니다. 일부 이력이 생략되었으므로 표시된 행 수를 전체 방문 횟수로 해석하지 마세요.'; visits.appendChild(truncated);
            }
            if (pages.length) {
                var tableWrap = document.createElement('div'); tableWrap.className = 'ojp-table-wrap';
                var table = document.createElement('table'); table.className = 'ojp-table'; table.setAttribute('data-page-visits', '');
                var caption = document.createElement('caption'); caption.textContent = '개별 페이지·탭별 방문 이력'; table.appendChild(caption);
                var thead = document.createElement('thead'); var header = document.createElement('tr');
                ['페이지 범주', '내부 자료 식별자', '시작', '종료', '화면 활성 시간', '관측된 체류·열람 시간'].forEach(function (text) {
                    var th = document.createElement('th'); th.scope = 'col'; th.textContent = text; header.appendChild(th);
                });
                thead.appendChild(header); table.appendChild(thead); var tbody = document.createElement('tbody');
                function pageMinutes(value) { return typeof value === 'number' && Number.isFinite(value) ? (value / 60).toFixed(1) + '분' : '—'; }
                pages.forEach(function (page) {
                    var row = document.createElement('tr'); row.setAttribute('data-timeline-page', '');
                    [categoryLabel(page), typeof page.pageKey === 'string' && page.pageKey ? page.pageKey : '확인 불가',
                        offset(page.startedAtMs), offset(page.endedAtMs), pageMinutes(page.activeSeconds), pageMinutes(page.observedSeconds)].forEach(function (text, index) {
                        var cell = document.createElement(index === 0 ? 'th' : 'td'); if (index === 0) cell.scope = 'row';
                        cell.textContent = text; row.appendChild(cell);
                    }); tbody.appendChild(row);
                });
                table.appendChild(tbody); tableWrap.appendChild(table); visits.appendChild(tableWrap);
            } else {
                var emptyVisits = document.createElement('p'); emptyVisits.className = 'ojp-muted';
                emptyVisits.textContent = '개별 페이지 방문 자료가 없습니다. 이전 기록이나 보관 기간이 끝난 자료를 다른 페이지로 추정하지 않습니다.'; visits.appendChild(emptyVisits);
            }
            wrapper.appendChild(visits);

            return wrapper;
        }

        var workspace = window.FocusWorkspace.mount(root, {request:request, config:config, hideReports:hideReports,
            showScores:showScores, showReceipts:showReceipts, loadActivities:loadActivities, notify:showMessage, parseProblems:problemIds, iso:isoValue,
            windowLabel:formatWindow, contextLabel:contextLabel});

        editForm.addEventListener('submit', function (event) {
            event.preventDefault();
            if (!editingActivity) { return; }
            var payload;
            try {
                payload = {
                    starts_at: isoValue(editForm.querySelector('[data-field="edit-starts-at"]').value),
                    ends_at: isoValue(editForm.querySelector('[data-field="edit-ends-at"]').value),
                };
                if (!editingActivity.designVersion) {
                    payload.name = editForm.querySelector('[data-field="edit-name"]').value.trim();
                    payload.problem_ids = problemIds(editForm.querySelector('[data-field="edit-problem-ids"]').value);
                    ['focus', 'selfreg', 'activity'].forEach(function (key) {
                        payload['weight_' + key] = Number(editForm.querySelector('[data-field="edit-weight-' + key + '"]').value);
                    });
                    if (editTargets && !editTargets.querySelector('fieldset').disabled) payload.target_pages = window.FocusObservation.read(editTargets);
                }
            } catch (error) { showMessage(error.message, 'error'); return; }
            var save = editForm.querySelector('[data-action="save-activity"]');
            save.disabled = true;
            request('/activities/' + editingActivity.id, 'PATCH', payload).then(function () {
                showMessage('활동 시간을 저장했습니다.', 'success');
                hideReports();
                editPanel.hidden = true; editingActivity = null; loadActivities();
            }).catch(function (error) { showMessage(error.message, 'error'); }).then(function () { save.disabled = false; });
        });
        root.querySelector('[data-action="cancel-edit"]').addEventListener('click', function () { editPanel.hidden = true; editingActivity = null; });
        activityFilter.addEventListener('change', function () {
            editPanel.hidden = true; editingActivity = null;
            hideReports();
            loadActivities(true);
        });
        var zone = Intl.DateTimeFormat().resolvedOptions().timeZone || '브라우저 설정';
        root.querySelectorAll('[data-field="schedule-timezone"]').forEach(function (item) { item.textContent = '입력·표시 시각: ' + zone + ' (현재 브라우저의 시간대)'; });

        closeTimelineButton.addEventListener('click', function () { closeDetail(true); });
        timelinePanel.addEventListener('keydown', function (e) { if (e.key === 'Escape') closeDetail(true); });

        loadContexts().then(function () { if (!workspace.isScoped()) loadActivities(); });
    });
})();
