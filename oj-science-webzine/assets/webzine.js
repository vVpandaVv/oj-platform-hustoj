(function () {
    'use strict';
    function initialize(root) {
        if (root.dataset.ojwzReady === '1') return;
        var hasDialog = typeof window.HTMLDialogElement !== 'undefined' &&
            typeof window.HTMLDialogElement.prototype.showModal === 'function';
        if (hasDialog) root.querySelectorAll('[data-ojwz-dialog]').forEach(function (section) {
            var dialog = document.createElement('dialog');
            Array.from(section.attributes).forEach(function (attribute) {
                if (attribute.name !== 'data-ojwz-dialog') dialog.setAttribute(attribute.name, attribute.value);
            });
            while (section.firstChild) dialog.appendChild(section.firstChild);
            section.replaceWith(dialog);
        });
        if (hasDialog) root.dataset.ojwzModal = '1';
        root.dataset.ojwzReady = '1';
        var choice = root.querySelector('[data-ojwz-article-choice]');
        if (choice) {
            var picker = choice.closest('.ojwz-article-picker');
            if (picker) picker.hidden = false;
            var selectArticle = function () {
                root.querySelectorAll('[data-ojwz-article]').forEach(function (article) {
                    article.hidden = article.id !== choice.value;
                });
            };
            choice.addEventListener('change', selectArticle);
            selectArticle();
        }
        var feedCount = root.querySelector('[data-ojwz-feed-count]');
        if (feedCount) {
            var feedInputs = root.querySelectorAll('input[name="feeds[]"]');
            var updateFeeds = function () {
                var count = Array.from(feedInputs).filter(function (input) { return input.checked; }).length;
                var limit = Number(feedCount.dataset.ojwzFeedLimit);
                feedCount.textContent = count + ' / ' + limit + '개 선택';
                var warning = root.querySelector('[data-ojwz-feed-warning]');
                var save = root.querySelector('[data-ojwz-feed-save]');
                if (warning) warning.hidden = count <= limit;
                if (save) save.disabled = count > limit;
            };
            feedInputs.forEach(function (input) { input.addEventListener('change', updateFeeds); });
            updateFeeds();
        }
        var openers = new WeakMap();
        root.addEventListener('click', function (event) {
            var button = event.target.closest('[data-ojwz-open], [data-ojwz-close]');
            if (!button || !root.contains(button)) return;
            if (button.hasAttribute('data-ojwz-open')) {
                var dialog = document.getElementById(button.dataset.ojwzOpen);
                if (!dialog || !root.contains(dialog) || typeof dialog.showModal !== 'function') return;
                if (root.querySelector('dialog[open]')) return;
                var position = { opener: button, x: window.scrollX, y: window.scrollY };
                openers.set(dialog, position);
                dialog.showModal();
                dialog.scrollTop = 0;
                var first = dialog.querySelector('input:not([type="hidden"]), textarea, select') ||
                    dialog.querySelector('[data-ojwz-close]');
                if (first) first.focus({ preventScroll: true });
                window.scrollTo(position.x, position.y);
            } else {
                var current = button.closest('dialog');
                if (current) current.close();
            }
        });
        root.querySelectorAll('dialog').forEach(function (dialog) {
            dialog.addEventListener('keydown', function (event) {
                if (event.key !== 'Tab') return;
                var focusable = Array.from(dialog.querySelectorAll(
                    'button:not([disabled]), a[href], input:not([type="hidden"]):not([disabled]), ' +
                    'select:not([disabled]), textarea:not([disabled]), [tabindex]:not([tabindex="-1"])'
                )).filter(function (element) {
                    return element.tabIndex >= 0 && element.getClientRects().length > 0;
                });
                if (!focusable.length) {
                    event.preventDefault();
                    return;
                }
                var first = focusable[0];
                var last = focusable[focusable.length - 1];
                var outside = !dialog.contains(document.activeElement);
                var target = null;
                if (event.shiftKey && (document.activeElement === first || outside)) {
                    event.preventDefault();
                    target = last;
                } else if (!event.shiftKey && (document.activeElement === last || outside)) {
                    event.preventDefault();
                    target = first;
                }
                if (target) {
                    target.focus({ preventScroll: true });
                    var bounds = dialog.getBoundingClientRect();
                    var control = target.getBoundingClientRect();
                    if (control.top < bounds.top + 12) dialog.scrollTop += control.top - bounds.top - 12;
                    else if (control.bottom > bounds.bottom - 12) dialog.scrollTop += control.bottom - bounds.bottom + 12;
                }
            });
            dialog.addEventListener('close', function () {
                var position = openers.get(dialog);
                if (!position) return;
                if (position.opener.isConnected) position.opener.focus({ preventScroll: true });
                window.scrollTo(position.x, position.y);
            });
        });
        root.querySelectorAll('form').forEach(function (form) {
            form.addEventListener('submit', function (event) {
                if (form.dataset.ojwzSubmitting === '1') {
                    event.preventDefault();
                    return;
                }
                form.dataset.ojwzSubmitting = '1';
                form.setAttribute('aria-busy', 'true');
                form.querySelectorAll('button[type="submit"]').forEach(function (button) {
                    button.dataset.ojwzLabel = button.textContent;
                    button.disabled = true;
                    button.textContent = '처리 중…';
                });
            });
        });
    }
    function start() { document.querySelectorAll('.ojwz').forEach(initialize); }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', start);
    else start();
    window.addEventListener('pageshow', function (event) {
        if (!event.persisted) return;
        document.querySelectorAll('.ojwz form[data-ojwz-submitting]').forEach(function (form) {
            delete form.dataset.ojwzSubmitting;
            form.removeAttribute('aria-busy');
            form.querySelectorAll('button[data-ojwz-label]').forEach(function (button) {
                button.disabled = false;
                button.textContent = button.dataset.ojwzLabel;
                delete button.dataset.ojwzLabel;
            });
        });
    });
}());
