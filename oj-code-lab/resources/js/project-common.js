/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
/** Helpers shared by the project pages (learner list, workspace, teacher console). */
(function (global) {
    'use strict';

    var STATE_LABELS = {
        not_started: '시작 전',
        in_progress: '작성 중',
        submitted: '제출함',
        graded: '채점 완료(비공개)',
        released: '결과 공개',
    };
    var DIFFICULTY_LABELS = { beginner: '초급', intermediate: '중급', advanced: '심화' };

    function api(config) {
        return function (path, options) {
            options = options || {};
            var init = {
                method: options.method || 'GET',
                credentials: 'same-origin',
                headers: { 'X-WP-Nonce': config.nonce },
            };
            if (options.body !== undefined) {
                init.headers['Content-Type'] = 'application/json';
                init.body = JSON.stringify(options.body);
            }
            return fetch(config.restUrl + path, init).then(function (response) {
                return response.json().catch(function () { return null; }).then(function (data) {
                    if (!response.ok) {
                        var error = new Error((data && data.message) || ('요청을 처리하지 못했습니다. (HTTP ' + response.status + ')'));
                        error.status = response.status;
                        throw error;
                    }
                    return data;
                });
            });
        };
    }

    /** Element builder: text is always set with textContent, never parsed as HTML. */
    function h(tag, attrs, children) {
        var el = document.createElement(tag);
        Object.keys(attrs || {}).forEach(function (key) {
            var value = attrs[key];
            if (value === null || value === undefined || value === false) { return; }
            if (key === 'text') { el.textContent = value; }
            else if (key === 'className') { el.className = value; }
            else if (key.slice(0, 2) === 'on' && typeof value === 'function') { el.addEventListener(key.slice(2), value); }
            else if (value === true) { el.setAttribute(key, ''); }
            else { el.setAttribute(key, String(value)); }
        });
        // Explicit semantic roles at the renderer boundary; native diagrams do not use this builder.
        var role = {button:'ojp-button',select:'ojp-select',textarea:'ojp-textarea',input:'ojp-input'}[tag];
        if (role && !(tag === 'input' && /^(checkbox|radio|range|file|hidden)$/.test(el.type))) { el.classList.add(role); }
        (Array.isArray(children) ? children : (children === undefined ? [] : [children])).forEach(function (child) {
            if (child === null || child === undefined || child === false) { return; }
            el.appendChild(typeof child === 'string' ? document.createTextNode(child) : child);
        });
        return el;
    }

    function markdown(container, source) {
        if (global.OclMarkdown && typeof global.OclMarkdown.render === 'function') {
            container.classList.add('ocl-markdown');
            global.OclMarkdown.render(container, source || '');
        } else {
            container.style.whiteSpace = 'pre-wrap';
            container.textContent = source || '';
        }
        return container;
    }

    function formatDate(value) {
        if (!value) { return '-'; }
        var date = new Date(String(value).replace(' ', 'T'));
        if (isNaN(date.getTime())) { return String(value); }
        return date.toLocaleString('ko-KR', { month: 'numeric', day: 'numeric', hour: '2-digit', minute: '2-digit' });
    }

    function formatPoints(value) {
        if (value === null || value === undefined) { return '-'; }
        return String(Math.round(Number(value) * 100) / 100);
    }

    /**
     * Modal sheet on a native <dialog>: Escape closes it, focus moves into it
     * and returns to the control that opened it.
     */
    function sheet(dialog) {
        var opener = null;
        var onClose = null;
        dialog.addEventListener('close', function () {
            if (onClose) { var callback = onClose; onClose = null; callback(); }
            if (opener && document.contains(opener)) { opener.focus({ preventScroll: true }); }
            opener = null;
        });
        dialog.addEventListener('click', function (event) {
            if (event.target === dialog) { close(); }
        });
        Array.prototype.forEach.call(dialog.querySelectorAll('[data-sheet-close]'), function (button) {
            button.addEventListener('click', close);
        });
        function open(trigger, closeCallback) {
            opener = trigger || document.activeElement;
            onClose = closeCallback || null;
            if (typeof dialog.showModal === 'function') {
                if (!dialog.open) { dialog.showModal(); }
            } else {
                dialog.setAttribute('open', '');
            }
            var focusable = dialog.querySelector('[data-autofocus], input:not([type="hidden"]), select, textarea, button:not([data-sheet-close])');
            (focusable || dialog.querySelector('[data-sheet-close]')).focus({ preventScroll: true });
        }
        function close() {
            if (typeof dialog.close === 'function' && dialog.open) { dialog.close(); }
            else if (dialog.hasAttribute('open')) { dialog.removeAttribute('open'); dialog.dispatchEvent(new Event('close')); }
        }
        // When the opening control is re-rendered while the sheet is open, focus returns to its replacement.
        function retarget(element) { if (element) { opener = element; } }
        return { open: open, close: close, retarget: retarget, body: dialog.querySelector('[data-sheet-body]'), dialog: dialog };
    }

    function renderOutputs(container, outputs) {
        (outputs || []).forEach(function (o) {
            if (o.type === 'image' && o.image) {
                container.appendChild(h('img', { className: 'ocl-output-image', src: 'data:image/png;base64,' + o.image, alt: '' }));
                return;
            }
            if (!o.text) { return; }
            container.appendChild(h('pre', {
                className: o.type === 'error' ? 'ocl-output-error' : (o.type === 'input' ? 'ocl-output-text ocl-input-echo' : 'ocl-output-text'),
                text: o.text,
            }));
        });
    }

    var ROLE_LABELS = { guide: '안내', check: '점검(참고용)' };

    /** Read-only notebook view (teacher snapshot, sample solution). */
    function renderCells(container, cells, emptyText) {
        container.textContent = '';
        if (!cells || !cells.length) {
            container.appendChild(h('p', { className: 'ocl-empty', text: emptyText || '셀이 없습니다.' }));
            return;
        }
        cells.forEach(function (cell) {
            var isText = cell.type === 'text';
            var wrap = h('div', { className: 'ocl-viewer-cell' + (isText ? ' ocl-viewer-text-cell' : '') + (cell.role ? ' ocl-cell--' + cell.role : '') });
            if (ROLE_LABELS[cell.role]) {
                wrap.appendChild(h('span', { className: 'ojp-status-badge ocl-role-badge', text: ROLE_LABELS[cell.role] }));
            }
            if (isText) { wrap.appendChild(markdown(h('div'), cell.code)); }
            else {
                wrap.appendChild(h('pre', { className: 'ocl-code-view', text: cell.code || '' }));
                renderOutputs(wrap, cell.outputs);
            }
            container.appendChild(wrap);
        });
    }

    function toast(text, type) {
        if (global.OJP && typeof global.OJP.toast === 'function') {
            try { global.OJP.toast(text, { type: type || 'info' }); return; } catch (e) { /* fall through */ }
        }
    }

    function confirmAction(options) {
        if (global.OJP && typeof global.OJP.confirm === 'function') {
            return global.OJP.confirm(options);
        }
        return Promise.resolve(global.confirm(options.title + (options.message ? '\n' + options.message : '')));
    }

    global.OclProject = {
        api: api,
        h: h,
        markdown: markdown,
        formatDate: formatDate,
        formatPoints: formatPoints,
        sheet: sheet,
        renderCells: renderCells,
        renderOutputs: renderOutputs,
        toast: toast,
        confirm: confirmAction,
        stateLabel: function (state) { return STATE_LABELS[state] || state; },
        difficultyLabel: function (value) { return DIFFICULTY_LABELS[value] || value; },
    };
    if (typeof module !== 'undefined' && module.exports) { module.exports = global.OclProject; }
})(typeof window !== 'undefined' ? window : globalThis);
