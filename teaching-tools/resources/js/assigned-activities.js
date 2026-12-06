(function () {
    'use strict';
    function ready(callback) {
        if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', callback, { once: true }); }
        else { callback(); }
    }
    ready(function () {
        if (document.querySelector('[data-htt-join]')) { return; }
        var configEl = document.getElementById('htt-global-classroom-config');
        if (!configEl) { return; }
        var config;
        try { config = JSON.parse(configEl.textContent || '{}'); } catch (error) { return; }
        if (!config.canJoin) { return; }
        var panel = null;
        var busy = false;
        var opening = false;
        var pending = null;
        var signature = '';
        window.addEventListener('pagehide', function () {
            if (pending) { pending.abort(); pending = null; }
        });
        window.addEventListener('pageshow', function (event) {
            if (event.persisted) {
                opening = false;
                if (panel) { panel.querySelectorAll('button').forEach(function (b) { b.disabled = false; }); }
                discover(true);
            }
        });

        function discover(force) {
            if (busy || document.visibilityState === 'hidden') { return; }
            busy = true;
            var discovery = window.HttDiscovery ? window.HttDiscovery.read(config, force === true) : fetch(config.restUrl + '/sessions/assigned', {
                headers: { 'X-WP-Nonce': config.nonce }, credentials: 'same-origin',
            }).then(function (response) {
                if (!response.ok) { throw new Error('discovery failed'); }
                return response.json();
            });
            discovery.then(function (data) {
                if (!data || opening) { return; }
                var navigation = window.HttActivityNavigation;
                var items = navigation.choices(data.items);
                var nextSignature = JSON.stringify(items);
                if (nextSignature === signature) { return; }
                signature = nextSignature;
                if (panel) { panel.remove(); panel = null; }
                if (!items.length) { return; }
                panel = document.createElement('aside');
                panel.className = 'htt-assigned-activities';
                panel.setAttribute('aria-label', '배정된 수업 활동');
                var title = document.createElement('strong');
                title.textContent = '배정된 수업 활동';
                panel.appendChild(title);
                var notice = document.createElement('span');
                notice.setAttribute('role', 'status');
                items.forEach(function (item) {
                    var url = navigation.url(config.joinUrl, item.joinCode);
                    if (!url) { return; }
                    var button = document.createElement('button');
                    button.type = 'button';
                    button.className = 'ojp-button ojp-button--plain';
                    button.dataset.code = item.joinCode;
                    button.textContent = navigation.label(item) + ' · 활동 열기';
                    button.addEventListener('click', function () {
                        if (opening) { return; }
                        opening = true;
                        var controller = new AbortController();
                        pending = controller;
                        var timeout = window.setTimeout(function () { controller.abort(); }, 15000);
                        panel.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
                        notice.textContent = '';
                        fetch(config.restUrl + '/sessions/' + item.joinCode + '/join', {
                            method: 'POST', credentials: 'same-origin', cache: 'no-store', signal: controller.signal,
                            headers: {'X-WP-Nonce':config.nonce,'Content-Type':'application/json'},
                            body: JSON.stringify({confirmJoin:true,handoff:true})
                        }).then(function (response) {
                            return response.json().then(function (data) {
                                if (!response.ok) { throw new Error(data.message || '활동을 열지 못했습니다.'); }
                                if (data.joinCode !== item.joinCode || !/^[a-f0-9]{32}$/.test(data.openToken)) {
                                    throw new Error('활동 연결을 확인하지 못했습니다. 다시 시도해 주세요.');
                                }
                                if (pending !== controller) { return; }
                                var target = new URL(url);
                                target.hash = 'htt-open=' + data.openToken;
                                window.location.assign(target.href);
                            });
                        }).catch(function (error) {
                            if (pending !== controller) { return; }
                            opening = false;
                            notice.textContent = error.name === 'AbortError' ? '활동 참여 응답이 늦습니다. 다시 시도해 주세요.' : error.message;
                            panel.querySelectorAll('button').forEach(function (b) { b.disabled = false; });
                            button.focus();
                        }).finally(function () {
                            window.clearTimeout(timeout);
                            if (pending === controller) { pending = null; }
                        });
                    });
                    panel.appendChild(button);
                });
                panel.appendChild(notice);
                document.body.appendChild(panel);
            }).catch(function () {}).finally(function () { busy = false; });
        }
        if (window.HttDiscovery && window.HttDiscovery.poll) {
            window.HttDiscovery.poll(discover, 5000);
        } else {
            discover();
            window.setInterval(discover, 5000);
        }
        document.addEventListener('visibilitychange', function () { discover(true); });
    });
}());
