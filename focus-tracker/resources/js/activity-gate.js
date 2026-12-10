/**
 * A short server lease authorizes scheduled collection. The gate never reads
 * draft contents and never authorizes a future window from cached state.
 */
(function () {
    'use strict';

    var element = document.getElementById('focus-tracker-config');
    var config = window.FocusTrackerConfig;
    if (element) {
        try { config = JSON.parse(element.textContent); } catch (error) { return; }
    }
    if (!config || !config.activityGate || !config.activityGate.url || window.FocusTrackerActivityGate) { return; }
    var settings = config.activityGate;
    var pollMs = Math.max(500, Math.min(10000, Number(settings.pollMs) || 5000));
    var timeoutMs = Math.max(1000, Math.min(10000, Number(settings.timeoutMs) || 5000));
    var listeners = [];
    var timer = null;
    var requestTimer = null;
    var requestController = null;
    var busy = false;
    var failures = 0;
    var retryNotBefore = 0;
    var lastRequestStartedAt = -Infinity;
    var nextProbeAt = 0;
    var lastRoundTripMs = 0;
    var refreshPending = false;
    var suspended = false;
    var stopped = false;
    var generation = 0;
    var revision = 0;
    var run = 0;
    var hasRecorded = false;
    var lastStoppedAtMs = null;
    var statusRoot = null;
    var statusLabel = null;
    var statusDetail = null;
    var statusTime = null;
    var statusCause = null;
    var lastStatusText = '';
    var wallStart = Date.now();
    var monoStart = monotonic();
    var epochStart = Number(config.serverNowMs) || wallStart;
    var current = { active: false, reason: 'unconfirmed', windows: [], activityIds: [],
        activeUntilMs: null, windowStartsAtMs: null, windowEndsAtMs: null, validUntilMs: 0,
        nextStartsAtMs: null, contextType: 'general', contextId: null, problemId: Number(config.problemId) || null,
        runKey: '', revision: 0, nowMs: epochStart, failure: null };
    current.pageContextToken = config.page && config.page.token || null;
    current.pageContextExpiresAtMs = config.page && config.page.expiresAtMs || null;

    function monotonic() {
        return window.performance && typeof window.performance.now === 'function' ? window.performance.now() : Date.now();
    }
    function now() { return Math.round(epochStart + monotonic() - monoStart); }
    function available() { return !suspended; }
    function copy() {
        return Object.assign({}, current, { nowMs: now(), windows: current.windows.slice(), activityIds: current.activityIds.slice(),
            failure: current.failure ? Object.assign({}, current.failure) : null });
    }
    function publish(next) {
        var wasActive = current.active;
        current = Object.assign({}, current, next);
        current.active = !!current.active;
        if (current.active) { hasRecorded = true; }
        if (wasActive && !current.active && ['refreshing', 'pagehide', 'unavailable', 'account_changed'].indexOf(current.reason) === -1) {
            lastStoppedAtMs = Math.min(now(), Number(current.activeUntilMs) || now());
        }
        if (current.active && !wasActive) { run += 1; current.runKey = 'ftk-gate-' + run; }
        current.revision = ++revision;
        current.nowMs = now();
        renderStatus();
        listeners.slice().forEach(function (listener) { listener(copy()); });
        if (typeof document.dispatchEvent === 'function' && typeof window.CustomEvent === 'function') {
            document.dispatchEvent(new window.CustomEvent('ftk:activity-gate', { detail: copy() }));
        }
    }
    function expire() {
        if (current.active && (!available() || now() >= current.validUntilMs || now() >= current.activeUntilMs)) {
            var reason = !available() ? 'pagehide' : (current.deadlineReason || 'expired');
            publish({ active: false, reason: reason, failure: ['unavailable', 'expired'].indexOf(reason) !== -1
                ? { kind: 'lease_expired', status: null, code: '', atMs: now(), retryAtMs: null } : null });
        }
    }
    function state() { expire(); return copy(); }
    function context() {
        var forms = document.querySelectorAll('form[data-oj-submission-form]');
        for (var index = 0; index < forms.length; index += 1) {
            var problem = forms[index].querySelector('input[name="problem_id"]');
            if (!problem || Number(problem.value) !== Number(config.problemId)
                || (typeof forms[index].closest === 'function' && forms[index].closest('[hidden]'))) { continue; }
            var kinds = ['contest', 'class', 'group'];
            for (var kind = 0; kind < kinds.length; kind += 1) {
                var field = forms[index].querySelector('input[name="' + kinds[kind] + '_id"]');
                if (field && Number(field.value) > 0) {
                    return { context_type: kinds[kind], context_id: String(field.value) };
                }
            }
        }
        return { context_type: 'general', context_id: null };
    }
    function schedule(delay) {
        clearTimeout(timer);
        if (!available() || stopped) { return; }
        var at;
        var remaining = current.active ? Math.max(0, Math.min(current.validUntilMs, current.activeUntilMs) - now()) : Infinity;
        if (busy) {
            // An in-flight fetch never postpones expiry. Its own five-second
            // deadline schedules the next attempt when no lease is active.
            if (!current.active) { return; }
            timer = setTimeout(function () { expire(); if (busy && current.active) { schedule(0); } }, remaining);
            return;
        }
        if (retryNotBefore > monotonic()) {
            timer = setTimeout(function () { probe(false); }, retryNotBefore - monotonic());
            return;
        }
        at = Math.min(Math.max(0, delay), Math.max(0, nextProbeAt - monotonic()));
        if (current.active) {
            // RTT is already deducted from the authorization. Reserve a full
            // fetch deadline even at a clipped end: the next RTT can be slower
            // than the last. The 500ms start interval bounds short renewals.
            var lead = timeoutMs + 250;
            at = Math.min(at, Math.max(0, remaining - lead));
        }
        // At most one request per 500 ms, including very short end leases.
        at = Math.max(at, Math.max(0, 500 - (monotonic() - lastRequestStartedAt)));
        at = Math.min(at, remaining);
        if (current.nextStartsAtMs !== null && current.nextStartsAtMs > now()) { at = Math.min(at, current.nextStartsAtMs - now()); }
        timer = setTimeout(function () {
            expire();
            probe(false);
        }, Math.max(0, at));
    }
    function validWindow(value) {
        return value && Number.isFinite(Number(value.startMs)) && Number.isFinite(Number(value.endMs))
            && Number(value.startMs) < Number(value.endMs);
    }

    function formatTime(value, compact) {
        if (!Number.isFinite(Number(value)) || Number(value) <= 0) { return ''; }
        var zone = typeof settings.timeZone === 'string' ? settings.timeZone : undefined;
        try {
            var formatter = new Intl.DateTimeFormat('ko-KR', compact ? { hour: '2-digit', minute: '2-digit', hour12: false, timeZone: zone }
                : { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit', second: '2-digit', hour12: false, timeZone: zone });
            return formatter.format(new Date(Number(value))) + (compact ? '' : ' (' + (zone || formatter.resolvedOptions().timeZone) + ')');
        } catch (error) { return new Date(Number(value)).toISOString().replace('T', ' ').slice(0, 16) + ' UTC'; }
    }

    function renderStatus() {
        if (!statusRoot) { return; }
        // Page claims, current membership, window and archive authorization all
        // come from the existing server lease. Loading/inactive/error states
        // must not advertise observation on an unrelated or disabled class.
        statusRoot.hidden = !current.active;
        var label;
        var detail;
        var time = '';
        var cause = '';
        var tone = 'idle';
        if (current.active) {
            label = '집중도 관찰 · 기록 중'; tone = 'active';
            detail = (config.noticeText || '지정된 활동 시간에 화면 상태와 학습 활동을 기록합니다.')
                + ' 예정 종료: ' + formatTime(current.activeUntilMs) + '.';
            time = '종료 ' + formatTime(current.activeUntilMs, true);
        } else if (current.reason === 'account_changed') {
            label = '학습 활동 기록 일시 중지'; tone = 'warning';
            detail = '로그인·권한 확인이 필요합니다. 페이지를 새로고침해 주세요.';
            cause = failureText(current.failure);
        } else if (['unavailable', 'expired'].indexOf(current.reason) !== -1) {
            label = '학습 활동 기록 일시 중지'; tone = 'warning';
            detail = '활동 시간을 확인하지 못해 학습 기록 수집과 자동 확인 문항만 잠시 멈췄습니다.';
            cause = failureText(current.failure);
            if (current.failure && current.failure.retryAtMs) { time = '자동 재확인: ' + formatTime(current.failure.retryAtMs); }
        } else if (current.reason === 'logging_out') {
            label = '학습 활동 기록 일시 중지';
            detail = '로그아웃 요청으로 활동 시간 확인을 멈췄습니다. 기록 응답을 기다리지 않고 로그아웃을 진행합니다.';
        } else if (current.reason === 'scheduled' || (current.nextStartsAtMs && current.nextStartsAtMs > now())) {
            label = '시작 대기';
            detail = '활동이 시작되기 전에는 학습 기록을 수집하거나 초안을 분석하지 않습니다.';
            time = '다음 시작: ' + formatTime(current.nextStartsAtMs);
        } else if (['unconfirmed', 'refreshing', 'pagehide'].indexOf(current.reason) !== -1) {
            label = '활동 시간 확인 중';
            detail = '활동 시간이 확인될 때까지 학습 기록 수집과 자동 확인 문항만 대기합니다.';
        } else if (hasRecorded) {
            label = '활동 종료';
            detail = '현재 활동의 기록 수집과 확인 문항을 종료했습니다. 다음 활동이 시작되면 자동으로 다시 확인합니다.';
            if (lastStoppedAtMs) { time = '종료 확인: ' + formatTime(lastStoppedAtMs); }
        } else {
            label = '활동 없음';
            detail = '현재 이 페이지에서 참여할 지정 활동이 없습니다. 학습 기록과 초안을 수집하지 않습니다.';
        }
        if (tone === 'warning' && current.failure && current.failure.atMs) {
            time = '오류 확인: ' + formatTime(current.failure.atMs) + (time ? ' · ' + time : '');
        }
        if (config.page && typeof config.page.label === 'string') {
            var pageLabel = config.page.category === 'practice' && config.page.subtype === 'ml' ? 'ML 실습' : config.page.label;
            if (tone === 'warning') {
                detail += config.page.category === 'game'
                    ? ' 게임 진행·점수 저장 상태와는 별개인 학습 기록 안내입니다.'
                    : ' 페이지 작업·제출 결과와는 별개인 학습 기록 안내입니다.';
            }
            detail += ' 페이지 범주: ' + pageLabel + '. 범주 이동만으로 미집중을 판단하거나 감점하지 않습니다.';
        }
        var signature = [label, detail, cause, time].join('\n');
        if (signature === lastStatusText) { return; }
        lastStatusText = signature;
        statusRoot.className = 'ojp-app ftk-activity-status ftk-activity-status--' + tone;
        statusLabel.textContent = label;
        statusDetail.textContent = detail;
        statusCause.textContent = cause;
        statusCause.hidden = !cause;
        statusTime.textContent = time;
        statusTime.hidden = !time;
    }

    function installStatus() {
        if (typeof document.createElement !== 'function' || !document.body || statusRoot) { return; }
        statusRoot = document.createElement('section');
        statusRoot.hidden = true;
        statusRoot.setAttribute('data-ftk-activity-status', '');
        statusRoot.setAttribute('role', 'status');
        statusRoot.setAttribute('aria-live', 'polite');
        statusRoot.setAttribute('aria-atomic', 'true');
        statusRoot.setAttribute('aria-label', '활동 기록 상태');
        statusLabel = document.createElement('strong'); statusLabel.setAttribute('data-ftk-gate-label', '');
        statusDetail = document.createElement('p'); statusDetail.setAttribute('data-ftk-gate-detail', '');
        statusCause = document.createElement('p'); statusCause.setAttribute('data-ftk-gate-cause', '');
        statusTime = document.createElement('p'); statusTime.setAttribute('data-ftk-gate-time', '');
        var information = document.createElement('details'); information.setAttribute('data-ftk-gate-information', '');
        var summary = document.createElement('summary'); summary.textContent = '기록 안내';
        information.appendChild(summary); information.appendChild(statusDetail); information.appendChild(statusCause);
        statusRoot.appendChild(statusLabel); statusRoot.appendChild(statusTime); statusRoot.appendChild(information);
        var forms = document.querySelectorAll('form[data-oj-submission-form]');
        var matched = null;
        for (var index = 0; index < forms.length; index += 1) {
            var problem = forms[index].querySelector('input[name="problem_id"]');
            if (problem && Number(problem.value) === Number(config.problemId) && forms[index].parentNode) { matched = forms[index]; break; }
        }
        if (matched) { matched.parentNode.insertBefore(statusRoot, matched); }
        else { document.body.appendChild(statusRoot); }
        renderStatus();
    }
    function accept(data, pageContext, roundTripMs) {
        if (!data || !Number.isFinite(Number(data.serverNowMs)) || typeof data.active !== 'boolean'
            || !Number.isFinite(Number(data.validUntilMs)) || !Array.isArray(data.windows)) { throw new Error('Invalid activity lease'); }
        if (typeof data.pageContextToken === 'string' && data.pageContextToken) {
            current.pageContextToken = data.pageContextToken;
            current.pageContextExpiresAtMs = Number(data.pageContextExpiresAtMs) || current.pageContextExpiresAtMs;
        }
        var clock = Number(data.serverNowMs);
        // Each fresh response recalibrates monotonic time; browser wall-clock
        // adjustments cannot lengthen the server's authorization lease.
        epochStart = clock; monoStart = monotonic();
        expire();
        // The response's timestamp was produced somewhere during this request.
        // Subtract the whole round trip so a slow response cannot revive a
        // lease whose real deadline has already passed while in transit.
        var lease = Math.floor(Math.min(Number(data.validUntilMs), clock + 10000) - Math.max(0, roundTripMs));
        var windows = data.windows.filter(validWindow).map(function (window) {
            return Object.assign({}, window, { startMs: Number(window.startMs), endMs: Number(window.endMs) });
        });
        var activeWindows = windows.filter(function (window) { return window.startMs <= clock && clock < window.endMs; });
        var unionEnd = null;
        if (activeWindows.length) {
            unionEnd = Math.max.apply(null, activeWindows.map(function (window) { return window.endMs; }));
            var extended;
            do {
                extended = false;
                windows.forEach(function (window) {
                    if (window.startMs <= unionEnd && window.endMs > unionEnd) { unionEnd = window.endMs; extended = true; }
                });
            } while (extended);
            var declaredEnd = Number(data.activeUntilMs || data.windowEndsAtMs);
            if (Number.isFinite(declaredEnd) && declaredEnd > clock) { unionEnd = Math.min(unionEnd, declaredEnd); }
        }
        var allowed = data.active && activeWindows.length > 0 && unionEnd > clock && lease > clock && available();
        if (data.active && (!activeWindows.length || !(unionEnd > clock))) { throw requestFailure('invalid_response'); }
        publish({ active: allowed, reason: allowed ? 'active' : (data.active ? 'unavailable' : String(data.reason || 'outside_schedule')), windows: windows,
            activityIds: allowed ? activeWindows.map(function (window) { return window.activityId; }) : [],
            activeUntilMs: unionEnd, windowEndsAtMs: unionEnd,
            windowStartsAtMs: Number(data.windowStartsAtMs) || (activeWindows.length ? Math.min.apply(null, activeWindows.map(function (window) { return window.startMs; })) : null),
            validUntilMs: lease, nextStartsAtMs: Number(data.nextStartsAtMs) > clock ? Number(data.nextStartsAtMs) : null,
            deadlineReason: unionEnd && Math.min(Number(data.validUntilMs), clock + 10000) >= unionEnd ? 'ended' : 'unavailable',
            contextType: typeof data.contextType === 'string' ? data.contextType : pageContext.context_type,
            contextId: data.contextId !== undefined ? data.contextId : pageContext.context_id,
            failure: data.active && !allowed ? { kind: 'lease_expired', status: null, code: '', atMs: now(), retryAtMs: null } : null });
    }
    function requestFailure(kind, status, code, retryMs) {
        var error = new Error('Activity time check failed');
        error.activityFailure = { kind: kind, status: Number(status) || null,
            code: typeof code === 'string' && /^[a-z][a-z0-9_:-]{0,79}$/.test(code) ? code : '', retryMs: retryMs || 0 };
        return error;
    }
    function failureText(failure) {
        if (!failure) { return '활동 시간 확인 실패 · 다음 서버 응답을 기다리고 있습니다.'; }
        var labels = { timeout: '응답 지연 · ' + (timeoutMs / 1000) + '초 안에 서버 응답이 도착하지 않았습니다.',
            server_error: '서버 오류 · 활동 시간 확인 서버가 요청을 처리하지 못했습니다.',
            rate_limited: '요청 제한 · 확인 요청이 제한되어 대기 후 다시 확인합니다.',
            network: '통신 실패 · 네트워크 단절·연결 차단 등으로 서버 응답을 받지 못했습니다.',
            invalid_response: '응답 형식 오류 · 서버 응답을 활동 시간 정보로 해석할 수 없습니다.',
            lease_expired: '승인 갱신 지연 · 확인된 기록 허용 시간이 만료되었거나 응답이 너무 늦게 도착했습니다.',
            authorization: '로그인·권한 확인 실패 · 자동 재시도를 멈췄습니다.',
            client_error: '요청 오류 · 활동 시간 확인 요청이 거부되었습니다.',
            unsupported: '브라우저 기능 오류 · 서버 연결에 필요한 fetch 기능을 사용할 수 없습니다.' };
        var text = labels[failure.kind] || '활동 시간 확인 실패';
        var codes = { focus_tracker_schedule_unavailable: '학급·그룹 소속 또는 활동 일정 조회 실패',
            focus_tracker_limit_unavailable: '요청 제한 저장소 처리 실패',
            focus_tracker_invalid_page: '페이지 확인 정보 오류', focus_tracker_page_expired: '페이지 확인 정보 만료',
            focus_tracker_page_context_mismatch: '페이지·학습 문맥 불일치', focus_tracker_bad_nonce: '로그인 확인 정보 오류',
            rest_cookie_invalid_nonce: '로그인 확인 정보 만료' };
        if (failure.status) { text += ' HTTP ' + failure.status + '.'; }
        if (failure.code) { text += ' ' + (typeof codes[failure.code] === 'string' ? codes[failure.code] + ' ' : '') + '[' + failure.code + ']'; }
        return text;
    }
    function retryDelay(response, data) {
        var header = response.headers && typeof response.headers.get === 'function' ? response.headers.get('Retry-After') : null;
        var seconds = header && /^\d+(?:\.\d+)?$/.test(header) ? Number(header) : 0;
        var date = header && !seconds ? Date.parse(header) : NaN;
        var bodySeconds = data && data.data ? Number(data.data.retryAfterSeconds) : 0;
        return Math.min(2147483647, Math.max(0, Number.isFinite(seconds) ? seconds * 1000 : 0,
            Number.isFinite(date) ? date - now() : 0, Number.isFinite(bodySeconds) ? bodySeconds * 1000 : 0));
    }
    function probe(force) {
        if (!available() || stopped) { return; }
        if (retryNotBefore > monotonic()) { schedule(pollMs); return; }
        if (force) {
            generation += 1;
            publish({ active: false, reason: 'refreshing' });
            if (busy) { refreshPending = true; }
        }
        if (!available() || stopped || busy) { schedule(pollMs); return; }
        if (typeof window.fetch !== 'function') {
            publish({ active: false, reason: 'unavailable', failure: { kind: 'unsupported', status: null, code: '', atMs: now(), retryAtMs: now() + pollMs } });
            nextProbeAt = monotonic() + pollMs;
            schedule(pollMs); return;
        }
        if (monotonic() - lastRequestStartedAt < 500) { schedule(500 - (monotonic() - lastRequestStartedAt)); return; }
        expire();
        busy = true;
        var requestGeneration = generation;
        var requestStartedAt = monotonic();
        lastRequestStartedAt = requestStartedAt;
        nextProbeAt = requestStartedAt + pollMs;
        var pageContext = context();
        var payload = { user_id: Number(config.userId), problem_id: Number(config.problemId) || null,
            context_type: pageContext.context_type, context_id: pageContext.context_id };
        if (current.pageContextToken) { payload.page_context = current.pageContextToken; }
        var controller = typeof window.AbortController === 'function' ? new window.AbortController() : null;
        requestController = controller;
        var timedOut = false;
        var receivedFailure = null;
        var responseStatus = null;
        var deadline = new Promise(function (resolve, reject) {
            requestTimer = setTimeout(function () { timedOut = true; if (controller) { controller.abort(); } reject(requestFailure('timeout')); }, timeoutMs);
        });
        var fetchRequest;
        try {
            fetchRequest = window.fetch(settings.url, { method: 'POST', credentials: 'same-origin',
                headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': config.nonce || '' }, body: JSON.stringify(payload),
                signal: controller ? controller.signal : undefined }).then(function (response) {
                    responseStatus = response.status || null;
                    if (!response.ok) {
                        if (response.status === 401 || response.status === 403) { stopped = true; }
                        var kind = response.status === 429 ? 'rate_limited' : (response.status >= 500 ? 'server_error'
                            : (stopped ? 'authorization' : 'client_error'));
                        receivedFailure = requestFailure(kind, response.status, '', retryDelay(response, null)).activityFailure;
                        return Promise.resolve().then(function () { return response.json(); }).catch(function () { return null; }).then(function (data) {
                            throw requestFailure(kind, response.status, data && data.code, retryDelay(response, data));
                        });
                    }
                    return Promise.resolve().then(function () { return response.json(); }).catch(function () { throw requestFailure('invalid_response', response.status); });
                });
        } catch (error) { fetchRequest = Promise.reject(error); }
        Promise.race([fetchRequest, deadline]).then(function (data) {
            if (requestGeneration === generation && available()) {
                lastRoundTripMs = Math.max(0, monotonic() - requestStartedAt);
                try { accept(data, pageContext, lastRoundTripMs); }
                catch (error) { throw error.activityFailure ? error : requestFailure('invalid_response', responseStatus); }
                failures = 0; retryNotBefore = 0;
            }
        }).catch(function (error) {
            if (requestGeneration !== generation || !available()) { return; }
            failures += 1;
            var failure = timedOut ? (receivedFailure || requestFailure('timeout').activityFailure)
                : (error && error.activityFailure || requestFailure('network').activityFailure);
            var wait = Math.max(failure.retryMs, Math.min(60000, pollMs * Math.pow(2, Math.min(failures - 1, 7))));
            retryNotBefore = monotonic() + wait;
            nextProbeAt = retryNotBefore;
            publish({ active: false, reason: stopped ? 'account_changed' : 'unavailable',
                failure: { kind: failure.kind, status: failure.status, code: failure.code, atMs: now(), retryAtMs: stopped ? null : now() + wait } });
        }).then(function () {
            clearTimeout(requestTimer); requestController = null; busy = false;
            if (refreshPending) { refreshPending = false; probe(false); }
            else { schedule(pollMs); }
        });
        schedule(pollMs);
    }
    window.FocusTrackerActivityGate = {
        state: state, now: now,
        subscribe: function (listener) {
            if (typeof listener !== 'function') { return function () {}; }
            listeners.push(listener); listener(state());
            return function () { listeners = listeners.filter(function (candidate) { return candidate !== listener; }); };
        },
        refresh: function () { probe(true); },
    };
    document.addEventListener('visibilitychange', function () {
        // Hidden observations still describe an authorized activity interval.
        // Keep their lease current so tab-away time is not silently erased.
        if (document.visibilityState === 'hidden') { expire(); schedule(pollMs); }
        else { probe(true); }
    });
    function suspend(reason) {
        suspended = true; generation += 1; clearTimeout(timer);
        if (requestController) { requestController.abort(); }
        publish({ active: false, reason: reason, failure: null });
    }
    document.addEventListener('submit', function (event) {
        var form = event.target;
        if (!form || typeof form.closest !== 'function' || !form.closest('form.ojp-account-logout')) { return; }
        // Never prevent navigation or wait for tracking before signing out.
        Promise.resolve().then(function () { if (!event.defaultPrevented) { suspend('logging_out'); } });
    });
    window.addEventListener('pagehide', function () { suspend('pagehide'); });
    window.addEventListener('pageshow', function (event) { if (event.persisted) { suspended = false; probe(true); } });
    window.addEventListener('online', function () { probe(true); });
    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { installStatus(); probe(true); }, { once: true }); }
    else { installStatus(); probe(true); }
})();
