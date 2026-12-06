(function () {
    'use strict';
    function choices(items) {
        var seen = new Set();
        return (Array.isArray(items) ? items : []).filter(function (item) {
            if (!item || !/^[A-Z0-9]{6}$/.test(item.joinCode) || seen.has(item.joinCode)) { return false; }
            seen.add(item.joinCode);
            return true;
        });
    }
    function label(item) {
        return (item.highlight === true ? '추천 · ' : '') + item.label + (item.contextLabel ? ' · ' + item.contextLabel : '');
    }
    function url(base, code) {
        var target = new URL(base, window.location.href);
        if (!/^[A-Z0-9]{6}$/.test(code) || target.origin !== window.location.origin || !/^https?:$/.test(target.protocol)) { return null; }
        target.searchParams.set('code', code);
        return target.href;
    }
    window.HttActivityNavigation = { choices: choices, label: label, url: url };
}());
