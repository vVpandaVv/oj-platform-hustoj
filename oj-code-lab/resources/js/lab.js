/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
/** Student notebook UI. Python execution is confined to a cancellable Web Worker. */
(function () {
    'use strict';

    // Pinned CDN build — bump deliberately, never track "latest".
    var PYODIDE_VERSION = '0.26.4';
    var PYODIDE_INDEX_URL = 'https://cdn.jsdelivr.net/pyodide/v' + PYODIDE_VERSION + '/full/';

    // Lucide "play" and "bug" for the cell buttons, styled by the platform .ojp-icon rule.
    var ICON_OPEN = '<svg class="ojp-icon" viewBox="0 0 24 24" width="16" height="16" aria-hidden="true" focusable="false">';
    var ICON_PLAY = ICON_OPEN + '<polygon points="6 3 20 12 6 21 6 3"/></svg>';
    var ICON_BUG = ICON_OPEN + '<path d="m8 2 1.88 1.88"/><path d="M14.12 3.88 16 2"/><path d="M9 7.13v-1a3.003 3.003 0 1 1 6 0v1"/>'
        + '<path d="M12 20c-3.3 0-6-2.7-6-6v-3a4 4 0 0 1 4-4h4a4 4 0 0 1 4 4v3c0 3.3-2.7 6-6 6"/><path d="M12 20v-9"/>'
        + '<path d="M6.53 9C4.6 8.8 3 7.1 3 5"/><path d="M6 13H2"/><path d="M3 21c0-2.1 1.7-3.9 3.8-4"/>'
        + '<path d="M20.97 5c0 2.1-1.6 3.8-3.5 4"/><path d="M22 13h-4"/><path d="M17.2 17c2.1.1 3.8 1.9 3.8 4"/></svg>';

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-ocl-lab]');
        if (!root) {
            return;
        }

        var config = JSON.parse(root.getAttribute('data-config') || '{}');
        // 1.5.0: the project notebook reuses this page logic with its own
        // endpoint and notebook format 3 (cells carry role/locked). The free
        // notebook keeps '/notebook' and format 2.
        var notebookPath = config.notebookPath || '/notebook';
        var formatVersion = config.formatVersion === 3 ? 3 : 2;
        var projectMode = formatVersion === 3;
        var cellsEl = root.querySelector('[data-field="cells"]');
        var statusEl = root.querySelector('[data-field="status"]');
        var cells = [];
        var dirty = false;
        var saving = false;
        var notebookLoaded = false;
        var editRevision = 0;
        var serverRevision = 0;
        var saveConflict = false;
        var pendingInput = null;
        var editors = new Map();
        var editorManager = window.OclCellEditors ? new window.OclCellEditors(config.editor) : null;
        var chatCellId = '';
        root.addEventListener('focusin', function (event) {
            var row = event.target.closest('[data-cell-id]');
            if (row) { chatCellId = row.dataset.cellId; }
        });
        if (config.chat !== false && window.OJP && window.OJP.chatContext) {
            window.OJP.chatContext.connect(root, {provider_key:'addon.oj_code_lab.chat',page_key:'addon.oj_code_lab.lab',resource_type:'workspace',resource_id:'current'}, function () {
                var cell = cells.find(function (item) { return item.id === chatCellId; });
                if (!notebookLoaded || !cell) { throw new Error('먼저 질문할 노트북 셀을 선택하세요.'); }
                if (cell.type === 'text') { return {notes:cell.code}; }
                var fields = {code:cell.code || '(빈 코드 셀)'};
                var output = (cell.outputs || []).filter(function (item) { return item.type !== 'image' && typeof item.text === 'string'; })
                    .map(function (item) { return item.type + ': ' + item.text; }).join('\n');
                if (output) { fields.output = output; }
                var debug = activeDebug || debugReview;
                if (debug && debug.cellId === cell.id && !debug.closed && debug.history[debug.view]) {
                    var snapshot = debug.history[debug.view];
                    var variables = function (items) { return (Array.isArray(items)?items:[]).filter(function(item){return !/password|secret|token|api.?key|credential|cookie|private.?key/i.test(item.name);}).slice(0,20).map(function(item){return {name:item.name,type:item.type,value:item.value};}); };
                    fields.debug=JSON.stringify({scope:'현재 표시된 단계·지역/전역 각각 최대 20개 변수',line:snapshot.line,function:snapshot.function,locals:variables(snapshot.locals),globals:variables(snapshot.globals)});
                }
                return fields;
            });
        }

        function setStatus(text) {
            statusEl.textContent = text || '';
        }

        // Page extensions (project-lab.js) listen for these; the free notebook has none.
        function emit(name, detail) {
            if (typeof root.dispatchEvent !== 'function' || typeof CustomEvent !== 'function') { return; }
            root.dispatchEvent(new CustomEvent(name, { detail: detail }));
        }

        function uid() {
            return 'c' + Math.random().toString(36).slice(2, 10) + Date.now().toString(36);
        }

        function apiFetch(path, options) {
            options = options || {};
            options.headers = Object.assign({ 'X-WP-Nonce': config.nonce }, options.headers || {});
            options.credentials = 'same-origin';
            return fetch(config.restUrl + path, options);
        }

        function apiJson(path, options) {
            return apiFetch(path, options).then(function (response) {
                return response.json().then(function (data) {
                    if (!response.ok) {
                        throw new Error((data && data.message) || '요청을 처리하지 못했습니다.');
                    }
                    return data;
                });
            });
        }

        function markDirty() {
            dirty = true;
            editRevision += 1;
        }

        var runGeneration = 0;
        var executionNoticePrefix = '';
        var Runtime = new window.OclWorkerRuntime({
            url: config.workerUrl,
            indexUrl: PYODIDE_INDEX_URL,
            onStatus: setStatus,
            onInput: showInlineInput,
        });

        function showInlineInput(cellId, onSubmit, onCancel) {
            var cell = cellId ? findCell(cellId) : null;
            var inputGeneration = runGeneration;
            var inputActive = true;
            if (pendingInput) { pendingInput.dispose(); }
            var outputEl = cellId ? cellElOutput(cellId) : null;
            if (!outputEl) {
                // No cell context (shouldn't normally happen) — still let the
                // student answer via the notebook-wide status area's box.
                outputEl = cellsEl;
            }

            var runningIndicator = outputEl.querySelector('.ocl-output-running');
            if (runningIndicator) {
                runningIndicator.remove();
            }

            // If the line just printed is still "open" (no trailing
            // newline yet — e.g. input("이름: ") writes "이름: " via
            // input()'s own prompt, with nothing after it), attach the
            // input box to the end of that exact line instead of starting
            // a new block below it — matches a real terminal, where a
            // prompt and what you type after it share one line.
            var lastOutput = cell && cell.outputs.length ? cell.outputs[cell.outputs.length - 1] : null;
            var lastChild = outputEl.lastElementChild;
            var inlineTarget = null;
            if (
                lastOutput && 'stream' === lastOutput.type && lastOutput.text && !/\n$/.test(lastOutput.text)
                && lastChild && 'PRE' === lastChild.tagName && lastChild.classList.contains('ocl-output-text')
                && !lastChild.classList.contains('ocl-input-echo')
            ) {
                inlineTarget = lastChild;
            }

            var wrap = document.createElement('form');
            wrap.className = inlineTarget ? 'ocl-input-request ocl-input-request-inline' : 'ocl-input-request';
            wrap.innerHTML = (inlineTarget ? '' : '<label>입력을 기다리는 중입니다 (input())</label>')
                + '<span class="ocl-input-request-row">'
                + '<input type="text" class="ojp-input" autocomplete="off" aria-label="입력">'
                + '<button type="submit" class="ojp-button ojp-button--tinted ojp-button--small ocl-btn">전달</button>'
                + '<button type="button" class="ojp-button ojp-button--plain ojp-button--small ocl-btn" data-action="cancel">취소</button>'
                + '</span>';

            var input = wrap.querySelector('input');
            (inlineTarget || outputEl).appendChild(wrap);
            input.focus();

            // Persisted into cell.outputs (not just drawn on screen) so the
            // record of what was typed survives the next render pass and
            // "저장" — otherwise it's indistinguishable from a value that
            // was never recorded at all once the cell finishes running.
            function finish(text) {
                if (!inputActive || inputGeneration !== runGeneration) { return false; }
                inputActive = false;
                pendingInput = null;
                wrap.remove();
                markDirty();

                if (inlineTarget) {
                    // Folded into the same stream entry (not a separate
                    // output item) so it stays on the same visual line and
                    // any later print() in this cell keeps merging into
                    // this same block correctly.
                    lastOutput.text += text + '\n';
                    inlineTarget.appendChild(document.createTextNode(text + '\n'));
                    return true;
                }

                var output = { type: 'input', text: '> ' + text };
                if (cell) {
                    cell.outputs.push(output);
                }
                appendOutputEl(outputEl, output);
                return true;
            }

            wrap.addEventListener('submit', function (event) {
                event.preventDefault();
                var value = input.value;
                if (finish(value)) { onSubmit(value); }
            });

            function cancelInput() {
                if (finish('(입력 취소됨 — EOFError)')) { onCancel(); }
            }
            pendingInput = {
                cellId: cellId, input: input, cancel: cancelInput,
                dispose: function () { inputActive = false; wrap.remove(); },
                rebase: function (target, restoreFocus) {
                    // The old inline prompt/output was cleared. Keep the same
                    // input node, but record its eventual answer as a fresh item.
                    if (inlineTarget) {
                        var label = document.createElement('label');
                        label.textContent = '입력을 기다리는 중입니다 (input())';
                        wrap.insertBefore(label, wrap.children[0] || null);
                    }
                    inlineTarget = null;
                    lastOutput = null;
                    wrap.className = 'ocl-input-request';
                    target.appendChild(wrap);
                    if (restoreFocus) { input.focus(); }
                }
            };
            wrap.querySelector('[data-action="cancel"]').addEventListener('click', cancelInput);
            setCellExecutionNotice(cellId, executionNoticePrefix + '입력을 기다리고 있습니다. 실행을 다시 누르면 이 입력 대기를 취소하고 새로 실행합니다.');
        }

        // ---- Cells --------------------------------------------------------

        function newCell(code, type) {
            var cell = { id: uid(), type: type || 'code', code: code || '', outputs: [] };
            if (projectMode) { cell.role = 'work'; cell.locked = false; }
            return cell;
        }

        function isLocked(cell) {
            return projectMode && !!cell && cell.locked === true;
        }

        function roleLabel(cell) {
            if (!projectMode) { return ''; }
            if (cell.role === 'guide') { return '안내 · 수정할 수 없음'; }
            if (cell.role === 'check') { return '점검 · 결과는 참고용' + (cell.locked ? ' · 수정할 수 없음' : ''); }
            return cell.locked ? '수정할 수 없음' : '';
        }

        function renderAll() {
            editors.forEach(function (editor) { editor.destroy(); });
            editors.clear();
            cellsEl.innerHTML = '';
            cells.forEach(function (cell) {
                var wrap = renderCell(cell);
                cellsEl.appendChild(wrap);
                // Sizing a textarea by scrollHeight only works once it has
                // real layout, so this has to happen after the DOM insert
                // above, not while building the detached node in renderCell().
                mountEditor(cell, wrap);
            });
            syncInsertControls();
        }

        function syncInsertControls() {
            // Only replace boundary controls: editors, outputs and active stdin stay mounted.
            Array.from(cellsEl.children).forEach(function (node) {
                if (node.classList.contains('ocl-cell-insert')) { node.remove(); }
            });
            cells.forEach(function (cell, index) {
                cellsEl.insertBefore(renderInsertControl(index === 0 ? null : cells[index - 1].id), cellElement(cell.id));
            });
        }

        function renderInsertControl(afterCellId) {
            var row = document.createElement('div');
            row.className = 'ocl-cell-insert';
            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'ojp-button ojp-button--small ocl-btn ocl-btn-insert';
            button.textContent = '+ 코드 셀';
            button.setAttribute('aria-label', '여기에 코드 셀 추가');
            button.title = '이 위치에 코드 셀 추가';
            button.addEventListener('click', function () {
                var cell = addCell('', afterCellId);
                if (!cell) { return; }
                focusCell(cell.id);
            });
            row.appendChild(button);
            var textButton = document.createElement('button');
            textButton.type = 'button';
            textButton.className = 'ojp-button ojp-button--small ocl-btn ocl-btn-insert-text';
            textButton.textContent = '+ 텍스트 셀';
            textButton.setAttribute('aria-label', '여기에 텍스트 셀 추가');
            textButton.addEventListener('click', function () {
                var cell = addCell('', afterCellId, 'text');
                if (cell) { focusCell(cell.id); }
            });
            row.appendChild(textButton);
            return row;
        }

        function focusCell(id) {
            var wrap = cellElement(id);
            var editor = editors.get(id);
            if (editor) { editor.focus(); }
            else { wrap.querySelector('.ocl-cell-input').focus({ preventScroll: true }); }
            wrap.scrollIntoView({ block: 'nearest' });
        }

        function mountEditor(cell, wrap) {
            var textarea = wrap.querySelector('.ocl-cell-input');
            if (isLocked(cell) && cell.type === 'text') { return; }
            autoResizeTextarea(textarea);
            if (cell.type === 'code' && editorManager) {
                var entry = editorManager.attach(textarea, function () {
                    if (isLocked(cell)) { return; }
                    cell.code = textarea.value;
                    markDirty();
                    onCellEdited(cell.id);
                }, function () { runCell(cell.id); });
                if (isLocked(cell) && entry.setReadOnly) { entry.setReadOnly(true); }
                editors.set(cell.id, entry);
            } else if (cell.type === 'text' && window.OclTextCell) {
                editors.set(cell.id, window.OclTextCell.attach(textarea, function () {
                    cell.code = textarea.value;
                    markDirty();
                    autoResizeTextarea(textarea);
                }));
            }
        }

        // Grows a code textarea to fit all of its content — no cap, no
        // internal scrollbar — so a long cell is never clipped to a fixed
        // number of visible rows. The page itself scrolls normally past it.
        function autoResizeTextarea(textarea) {
            textarea.style.height = 'auto';
            textarea.style.height = textarea.scrollHeight + 'px';
        }

        function renderCell(cell) {
            var wrap = document.createElement('div');
            wrap.className = 'ocl-cell' + (cell.type === 'text' ? ' ocl-text-cell' : '')
                + (projectMode && cell.role ? ' ocl-cell--' + cell.role : '') + (isLocked(cell) ? ' ocl-cell--locked' : '');
            wrap.dataset.cellId = cell.id;

            var toolbar = document.createElement('div');
            toolbar.className = 'ocl-cell-toolbar';
            var source = document.createElement('div');
            source.className = 'ocl-cell-source';

            var runBtn = document.createElement('button');
            runBtn.type = 'button';
            runBtn.className = 'ojp-button ojp-button--tinted ojp-button--small ocl-btn ocl-btn-run';
            runBtn.innerHTML = ICON_PLAY + '<span>실행</span>';
            runBtn.title = '이 셀 실행 (Ctrl+Enter)';
            runBtn.addEventListener('click', function () { runCell(cell.id); });

            var debugBtn = document.createElement('button');
            debugBtn.type = 'button';
            debugBtn.className = 'ojp-button ojp-button--plain ojp-button--small ocl-btn ocl-btn-debug';
            debugBtn.innerHTML = ICON_BUG + '<span>디버그</span>';
            debugBtn.title = '한 줄씩 실행하며 변수 값 확인';
            debugBtn.addEventListener('click', function () { debugCell(cell.id); });

            var delBtn = document.createElement('button');
            delBtn.type = 'button';
            delBtn.className = 'ojp-button ojp-button--plain ojp-button--small ocl-btn ocl-btn-danger';
            delBtn.textContent = '삭제';
            delBtn.addEventListener('click', function () { deleteCell(cell.id); });

            if (cell.type === 'code') { toolbar.appendChild(runBtn); toolbar.appendChild(debugBtn); }
            var label = document.createElement('span');
            label.className = 'ocl-cell-label';
            toolbar.appendChild(label);
            label.textContent = cell.type === 'text' ? '텍스트 · Markdown' : 'Python · Ctrl+Enter 실행';
            toolbar.insertBefore(label, toolbar.firstChild);
            if (roleLabel(cell)) {
                var badge = document.createElement('span');
                badge.className = 'ojp-status-badge ocl-role-badge';
                badge.textContent = roleLabel(cell);
                toolbar.appendChild(badge);
            }
            if (!isLocked(cell)) { toolbar.appendChild(delBtn); }

            var textarea = document.createElement('textarea');
            textarea.className = 'ojp-textarea ocl-cell-input ' + (cell.type === 'text' ? 'ocl-text' : 'ocl-code');
            textarea.setAttribute('aria-label', cell.type === 'text' ? '마크다운 텍스트' : 'Python 코드');
            textarea.spellcheck = cell.type === 'text';
            if (cell.type === 'text') { textarea.placeholder = '# 제목\n설명, 풀이 과정, 배운 점을 마크다운으로 기록하세요.'; }
            textarea.value = cell.code;
            textarea.rows = 3;
            if (isLocked(cell)) {
                textarea.readOnly = true;
                textarea.setAttribute('aria-readonly', 'true');
            }
            textarea.addEventListener('input', function () {
                if (isLocked(cell)) { textarea.value = cell.code; return; }
                cell.code = textarea.value;
                markDirty();
                onCellEdited(cell.id);
                autoResizeTextarea(textarea);
            });
            textarea.addEventListener('keydown', function (event) {
                var isRunCombo = (event.ctrlKey || event.metaKey) && event.key === 'Enter';
                if (isRunCombo && cell.type === 'code' && !event.isComposing) {
                    event.preventDefault();
                    runCell(cell.id);
                }
            });

            var output = document.createElement('div');
            output.className = 'ocl-output';
            renderOutputs(output, cell.outputs);

            wrap.appendChild(toolbar);
            source.appendChild(textarea);
            wrap.appendChild(source);
            if (isLocked(cell) && cell.type === 'text') {
                // A locked explanation is read, not edited: show only the rendered text.
                textarea.hidden = true;
                var preview = document.createElement('div');
                preview.className = 'ocl-markdown ocl-locked-text';
                if (window.OclMarkdown && typeof window.OclMarkdown.render === 'function') {
                    window.OclMarkdown.render(preview, cell.code);
                } else {
                    preview.style.whiteSpace = 'pre-wrap';
                    preview.textContent = cell.code;
                }
                source.appendChild(preview);
            }
            if (cell.type === 'code') {
                var notice = document.createElement('p');
                notice.className = 'ocl-execution-notice';
                notice.setAttribute('role', 'status');
                notice.hidden = true;
                wrap.appendChild(notice);
                var outputTools = document.createElement('div');
                outputTools.className = 'ocl-output-tools';
                var clearButton = document.createElement('button');
                clearButton.type = 'button';
                clearButton.className = 'ojp-button ojp-button--plain ojp-button--small ocl-btn-clear-output';
                clearButton.textContent = '출력 지우기';
                clearButton.title = '이 셀의 출력만 지웁니다. 코드, 변수와 입력 대기는 유지됩니다.';
                clearButton.addEventListener('click', function () { clearCellOutput(cell.id); });
                outputTools.appendChild(clearButton);
                wrap.appendChild(outputTools);
                wrap.appendChild(output);
            }

            return wrap;
        }

        // Cold rendering (loading a saved notebook, clearing a cell, …):
        // wipes outputEl and redraws every item from scratch.
        function renderOutputs(outputEl, outputs) {
            outputEl.innerHTML = '';
            outputs.forEach(function (o) {
                appendOutputEl(outputEl, o);
            });
        }

        // Appends exactly one output item's DOM representation — shared by
        // renderOutputs() (bulk, cold) and runOneCell()/showInlineInput()
        // (incremental, live) so both draw identically. Returns the created
        // element (or null for an empty/unrecognized item) so a caller that
        // wants to keep streaming into the *same* text block can find it
        // again — see runOneCell()'s stream-merging.
        function appendOutputEl(outputEl, o) {
            var running = outputEl.querySelector('.ocl-output-running');
            if (running) {
                running.remove();
            }

            if ('image' === o.type && o.image) {
                var img = document.createElement('img');
                img.className = 'ocl-output-image';
                img.src = 'data:image/png;base64,' + o.image;
                img.alt = '';
                outputEl.appendChild(img);
                return img;
            }

            if (!o.text) {
                return null;
            }

            var pre = document.createElement('pre');
            pre.className = 'error' === o.type
                ? 'ocl-output-error'
                : ('input' === o.type ? 'ocl-output-text ocl-input-echo' : 'ocl-output-text');
            pre.textContent = o.text;
            outputEl.appendChild(pre);
            return pre;
        }

        function findCell(id) {
            for (var i = 0; i < cells.length; i++) {
                if (cells[i].id === id) {
                    return cells[i];
                }
            }
            return null;
        }

        function cellElement(id) {
            return Array.from(cellsEl.querySelectorAll('[data-cell-id]')).find(function (item) { return item.dataset.cellId === id; });
        }

        function cellElOutput(id) {
            var wrap = cellElement(id);
            return wrap ? wrap.querySelector('.ocl-output') : null;
        }

        function setCellExecutionNotice(id, text) {
            var wrap = cellElement(id);
            var notice = wrap ? wrap.querySelector('.ocl-execution-notice') : null;
            if (notice) { notice.textContent = text || ''; notice.hidden = !text; }
        }

        function clearCellOutput(id) {
            var cell = findCell(id);
            var output = cellElOutput(id);
            if (!cell || !output) { return; }
            var input = pendingInput && pendingInput.cellId === id ? pendingInput : null;
            var restoreFocus = input && document.activeElement === input.input;
            var running = output.querySelector('.ocl-output-running');
            cell.outputs = [];
            output.innerHTML = '';
            if (running) { output.appendChild(running); }
            if (input) { input.rebase(output, restoreFocus); }
            markDirty();
            setStatus('이 셀의 출력을 지웠습니다. 코드, 변수와 입력 대기는 유지됩니다.');
        }

        function deleteCell(id) {
            if (isLocked(findCell(id))) { return; }
            if (activeDebug && activeDebug.cellId === id) { stop(); }
            onCellEdited(id);
            if (pendingInput && pendingInput.cellId === id) { pendingInput.cancel(); }
            if (editors.has(id)) { editors.get(id).destroy(); editors.delete(id); }
            cells = cells.filter(function (c) { return c.id !== id; });
            Array.from(cellsEl.querySelectorAll('[data-cell-id]')).forEach(function (wrap) {
                if (wrap.dataset.cellId === id) {
                    wrap.remove();
                }
            });
            syncInsertControls();
            markDirty();
        }

        function addCell(code, afterCellId, type) {
            var index = cells.length;
            if (afterCellId === null) {
                index = 0;
            } else if (typeof afterCellId === 'string') {
                index = cells.findIndex(function (item) { return item.id === afterCellId; });
                if (index < 0) { return null; }
                index += 1;
            }
            var beforeNode = index < cells.length ? cellElement(cells[index].id) : null;
            var cell = newCell(code, type);
            cells.splice(index, 0, cell);
            markDirty();
            // Keep existing output nodes and any active stdin form mounted.
            var wrap = renderCell(cell);
            cellsEl.insertBefore(wrap, beforeNode);
            mountEditor(cell, wrap);
            syncInsertControls();
            return cell;
        }

        // Runs one cell, building cell.outputs (and the matching DOM)
        // incrementally as things actually happen — a stream chunk the
        // moment it's printed, an input echo the moment it's answered —
        // rather than replacing the whole output area once at the very
        // end. That final wholesale replace was exactly what made an
        // earlier input's echoed value disappear the moment the cell
        // finished, and what made everything printed before a later
        // input() call invisible until the entire cell was done.
        function runOneCell(cell, debug, generation, replacementNotice) {
            if (generation === undefined) { generation = runGeneration; }
            function current() { return generation === runGeneration && findCell(cell.id) === cell; }
            var outputEl;
            var runningIndicator = null;
            var lastStreamEl = null;
            var session = null;
            function begin() {
                if (!current()) { return; }
                outputEl = cellElOutput(cell.id);
                cell.outputs = [];
                markDirty();
                if (outputEl) {
                    outputEl.innerHTML = '';
                    runningIndicator = document.createElement('p');
                    runningIndicator.className = 'ocl-output-running';
                    runningIndicator.textContent = debug ? '디버그 실행 중…' : '실행 중…';
                    outputEl.appendChild(runningIndicator);
                }
                if (debugReview && debugReview.cellId === cell.id) { closeDebugSession(debugReview); }
                if (debug) { session = startDebugSession(cell, outputEl); }
                setCellExecutionNotice(cell.id, (replacementNotice || '') + (debug ? '이 셀을 디버깅하고 있습니다.' : '이 셀을 실행하고 있습니다.'));
            }

            function appendOutput(output) {
                if (!current()) { return; }
                markDirty();
                if (session && 'stream' === output.type) { session.outChars += output.text.length; }
                // Consecutive stream chunks merge into one growing text
                // block instead of one <pre> per individual write() call
                // (print() alone can trigger two: the text, then its
                // trailing newline) — otherwise output would look like a
                // stack of tiny fragments instead of continuous text.
                if ('stream' === output.type) {
                    var last = cell.outputs[cell.outputs.length - 1];
                    if (last && 'stream' === last.type) {
                        last.text += output.text;
                        if (lastStreamEl) {
                            lastStreamEl.textContent = last.text;
                        }
                        return;
                    }
                }

                cell.outputs.push(output);
                var el = outputEl ? appendOutputEl(outputEl, output) : null;
                lastStreamEl = 'stream' === output.type ? el : null;
            }

            var onStream = function (text) {
                appendOutput({ type: 'stream', text: text });
            };
            var execution = debug
                ? Runtime.debug(cell.id, cell.code, onStream, begin, function (snapshot, resume) {
                    if (current() && session) { showDebugPause(session, snapshot, resume); }
                }, cellBreakpoints(cell.id), function (snapshot) {
                    if (current() && session) { recordLiveStep(session, snapshot); }
                })
                : Runtime.run(cell.id, cell.code, onStream, begin);
            return execution.then(function (result) {
                if (!current()) { return; }
                if (session && result.debugEnd) { recordDebugStep(session, result.debugEnd); }
                if (result.error) {
                    appendOutput({ type: 'error', text: result.error });
                }
                (result.images || []).forEach(function (image) {
                    appendOutput({ type: 'image', image: image });
                });
                setCellExecutionNotice(cell.id, (replacementNotice || '') + (result.error ? '실행 중 오류가 발생했습니다.' : '실행이 끝났습니다.'));
            }).catch(function (error) {
                if (current() && !error.cancelled) {
                    appendOutput({ type: 'error', text: String((error && error.message) || error) });
                    setCellExecutionNotice(cell.id, (replacementNotice || '') + '실행을 시작하지 못했습니다. 출력의 오류를 확인해 주세요.');
                }
            }).finally(function () {
                // A queued run may already have started in the same cell.
                // Remove only the indicator created for this completed run.
                if (runningIndicator) { runningIndicator.remove(); }
                if (current() && session) { finishDebugSession(session); }
            });
        }

        // ---- Step debugger ------------------------------------------------

        // A session is "live" while its run is in progress, then stays open
        // for review (its step history) until closed, edited or re-run.
        var activeDebug = null;
        var debugReview = null;
        var DEBUG_HISTORY_LIMIT = 1000;
        var DEBUG_RECORD_LIMIT = 1000;
        var DEBUG_ACTIONS = [
            { action: 'over', label: '다음 줄', title: '다음 줄로 이동 (F10). 함수 호출은 한 번에 실행' },
            { action: 'step', label: '함수 안으로', title: '호출하는 함수 안으로 들어가기 (F11)' },
            { action: 'out', label: '함수 밖으로', title: '현재 함수를 끝까지 실행하고 나오기 (Shift+F11)' },
            { action: 'continue', label: '계속 실행', title: '다음 중단점까지 실행. 중단점이 없으면 끝까지 실행' },
            { action: 'record', label: '끝까지 기록', title: '멈추지 않고 끝까지 실행하며 모든 단계를 기록합니다. 기록한 뒤 슬라이더로 원하는 단계를 봅니다' },
        ];

        function debugCell(id) {
            var cell = findCell(id);
            if (!cell || cell.type !== 'code') { return; }
            var request = prepareExecution(cell.id);
            runOneCell(cell, true, request.generation, request.notice);
        }

        function cellBreakpoints(cellId) {
            var editor = editors.get(cellId);
            return editor && editor.getBreakpoints ? editor.getBreakpoints() : [];
        }

        // Locks the cell while debugging so the shown line numbers stay
        // valid, and marks the line about to run.
        function setDebugView(cellId, locked, line) {
            var editor = editors.get(cellId);
            var keepLocked = isLocked(findCell(cellId));
            if (editor) {
                editor.setReadOnly(locked || keepLocked);
                editor.highlightLine(line);
                return;
            }
            var wrap = cellElement(cellId);
            var textarea = wrap ? wrap.querySelector('.ocl-cell-input') : null;
            if (textarea) { textarea.readOnly = locked || keepLocked; }
        }

        function debugElement(tag, className, text) {
            var el = document.createElement(tag);
            if (className) { el.className = className; }
            if (text !== undefined) { el.textContent = text; }
            return el;
        }

        function debugButton(className, label, title, onClick) {
            var button = debugElement('button', 'ojp-button ojp-button--small ocl-btn ' + className, label);
            button.type = 'button';
            button.title = title;
            button.addEventListener('click', onClick);
            return button;
        }

        function startDebugSession(cell, outputEl) {
            if (debugReview) { closeDebugSession(debugReview); }
            var panel = debugElement('div', 'ocl-debug-panel');
            panel.setAttribute('role', 'region');
            panel.setAttribute('aria-label', '디버거');
            var session = {
                cellId: cell.id, code: cell.code, panel: panel, buttons: [], resume: null,
                live: true, running: true, closed: false, history: [], dropped: 0, view: -1,
                cell: cell, outChars: 0, recording: false, renderTimer: null, memory: null, observer: null,
            };
            session.where = debugElement('div', 'ocl-debug-where', '디버거를 준비하는 중…');
            session.where.setAttribute('aria-live', 'polite');
            session.actions = debugElement('div', 'ocl-debug-actions');
            DEBUG_ACTIONS.forEach(function (item) {
                var button = debugButton('ocl-debug-' + item.action, item.label, item.title, function () { resumeDebug(session, item.action); });
                button.disabled = true;
                session.buttons.push(button);
                session.actions.appendChild(button);
            });
            session.stopButton = debugButton('ojp-button--danger ocl-btn-danger ocl-debug-stop', '디버깅 중단', '실행을 멈춥니다. 런타임이 초기화되어 변수도 지워집니다.', function () { stopDebugSession(session); });
            session.actions.appendChild(session.stopButton);

            // Step history: move back and forth through every pause so far.
            session.nav = debugElement('div', 'ocl-debug-nav');
            session.prevButton = debugButton('ocl-debug-prev', '이전 단계', '이전 단계의 줄과 변수 보기', function () { viewDebugStep(session, session.view - 1); });
            session.nextButton = debugButton('ocl-debug-next', '다음 단계', '다음 단계의 줄과 변수 보기', function () { viewDebugStep(session, session.view + 1); });
            session.latestButton = debugButton('ocl-debug-latest', '마지막 단계로', '가장 최근 단계로 돌아가기', function () { viewDebugStep(session, session.history.length - 1); });
            session.counter = debugElement('span', 'ocl-debug-counter', '');
            session.slider = debugElement('input', 'ocl-debug-slider');
            session.slider.type = 'range';
            session.slider.min = '0';
            session.slider.step = '1';
            session.slider.setAttribute('aria-label', '실행 단계');
            session.slider.addEventListener('input', function () { viewDebugStep(session, Number(session.slider.value)); });
            session.nav.appendChild(session.prevButton);
            session.nav.appendChild(session.slider);
            session.nav.appendChild(session.counter);
            session.nav.appendChild(session.nextButton);
            session.nav.appendChild(session.latestButton);
            session.nav.hidden = true;

            session.hint = debugElement('p', 'ocl-debug-hint', editors.has(cell.id)
                ? '줄 번호를 누르거나 F9를 누르면 중단점을 놓거나 뺍니다. ‘계속 실행’은 다음 중단점에서 멈추고, ‘끝까지 기록’은 멈추지 않고 모든 단계를 기록합니다.'
                : '');
            session.hint.hidden = !editors.has(cell.id);
            session.body = debugElement('div', 'ocl-debug-body');
            session.modes = debugElement('div', 'ocl-debug-modes');
            session.modes.setAttribute('role', 'group');
            session.modes.setAttribute('aria-label', '보기 방식');
            session.modeButtons = DEBUG_VIEWS.map(function (item) {
                var button = debugButton('ocl-debug-mode ocl-debug-mode-' + item.mode, item.label, item.title, function () {
                    setDebugViewMode(item.mode);
                    renderDebug(session);
                });
                button.setAttribute('data-mode', item.mode);
                session.modes.appendChild(button);
                return button;
            });
            if (typeof ResizeObserver === 'function') {
                session.observer = new ResizeObserver(function () { if (session.memory) { drawMemoryArrows(session.memory); } });
                session.observer.observe(session.body);
            }
            panel.appendChild(session.where);
            panel.appendChild(session.actions);
            panel.appendChild(session.nav);
            panel.appendChild(session.hint);
            panel.appendChild(session.modes);
            panel.appendChild(session.body);
            var wrap = cellElement(cell.id);
            if (wrap && outputEl) { wrap.insertBefore(panel, outputEl); }
            setDebugView(cell.id, true, null);
            activeDebug = session;
            return session;
        }

        function recordDebugStep(session, snapshot) {
            snapshot = snapshot || {};
            // Output printed before this step: lets a past step show what it had printed.
            snapshot.outChars = session.outChars;
            session.history.push(snapshot);
            if (session.history.length > DEBUG_HISTORY_LIMIT) {
                session.history.shift();
                session.dropped += 1;
            }
            session.view = session.history.length - 1;
        }

        function showDebugPause(session, snapshot, resume) {
            session.resume = resume;
            session.running = false;
            session.recording = false;
            recordDebugStep(session, snapshot);
            renderDebug(session);
        }

        // Recorded steps arrive quickly; redraw a few times a second, not per line.
        function recordLiveStep(session, snapshot) {
            session.recording = true;
            recordDebugStep(session, snapshot);
            if (session.renderTimer === null) {
                session.renderTimer = window.setTimeout(function () {
                    session.renderTimer = null;
                    if (!session.closed) { renderDebug(session); }
                }, 150);
            }
        }

        function viewDebugStep(session, index) {
            if (index < 0 || index >= session.history.length) { return; }
            session.view = index;
            renderDebug(session);
        }

        function describeStep(session, snapshot, latest) {
            var line = Number(snapshot.line) || 0;
            var fn = snapshot.function && snapshot.function !== '<module>' ? ' · 함수 ' + snapshot.function + '()' : '';
            if (snapshot.event === 'finished') { return '실행이 끝났습니다 · 마지막 변수 값'; }
            if (snapshot.event === 'exception') { return line + '번째 줄에서 오류가 났습니다' + fn; }
            if (snapshot.event === 'record-limit') { return '기록 한도(' + DEBUG_RECORD_LIMIT + '단계)에 도달해 멈췄습니다 · ' + line + '번째 줄을 실행하기 직전' + fn; }
            if (session.live && latest) { return line + '번째 줄을 실행하기 직전입니다' + fn; }
            return line + '번째 줄을 실행하기 직전' + fn + (session.live ? ' · 지난 단계 보기 (실행은 마지막 단계에서 멈춰 있음)' : '');
        }

        function renderDebug(session) {
            var history = session.history;
            var latest = session.view === history.length - 1;
            var snapshot = history[session.view];
            var previous = session.view > 0 ? history[session.view - 1] : null;

            session.buttons.forEach(function (button) { button.disabled = !session.resume; });
            session.nav.hidden = history.length < 2;
            session.prevButton.disabled = session.view <= 0;
            session.nextButton.disabled = latest;
            session.latestButton.hidden = latest;
            session.counter.textContent = '단계 ' + (session.dropped + session.view + 1) + ' / ' + (session.dropped + history.length);
            session.slider.max = String(Math.max(0, history.length - 1));
            session.slider.value = String(Math.max(0, session.view));
            session.slider.setAttribute('aria-valuetext', session.counter.textContent);
            session.modeButtons.forEach(function (button) {
                button.setAttribute('aria-pressed', button.getAttribute('data-mode') === debugViewMode ? 'true' : 'false');
            });

            if (!snapshot || (session.running && latest)) {
                session.where.textContent = session.recording
                    ? '끝까지 기록하는 중… ' + (session.dropped + history.length) + '단계'
                    : (session.running ? '실행 중…' : '디버거를 준비하는 중…');
                setDebugView(session.cellId, session.live, null);
                if (!snapshot || session.recording) { clearDebugBody(session); return; }
            } else {
                session.where.textContent = describeStep(session, snapshot, latest);
                setDebugView(session.cellId, session.live, Number(snapshot.line) || null);
            }

            var body = session.body;
            clearDebugBody(session);
            var line = Number(snapshot.line) || 0;
            var source = line ? String(session.code).split('\n')[line - 1] : undefined;
            if (source !== undefined) {
                body.appendChild(debugElement('pre', 'ocl-debug-code', line + ' │ ' + source));
            }
            var stack = Array.isArray(snapshot.stack) ? snapshot.stack : [];
            if (stack.length > 1) {
                body.appendChild(debugElement('p', 'ocl-debug-stack', '호출 순서: ' + stack.map(function (frame) {
                    return (frame.function === '<module>' ? '셀' : frame.function + '()') + ' ' + frame.line + '줄';
                }).join(' → ')));
            }
            if (debugViewMode === 'memory' && snapshot.memory) {
                session.memory = memoryPicture(snapshot.memory, previous && previous.memory ? previous.memory : null);
                body.appendChild(session.memory);
                window.requestAnimationFrame(function () { if (session.memory) { drawMemoryArrows(session.memory); } });
            } else {
                var before = previous ? variableSignatures(previous) : null;
                if (Array.isArray(snapshot.locals)) {
                    body.appendChild(variableTable('지역 변수 · ' + snapshot.function + '()', localScope(snapshot), snapshot.locals, before));
                }
                body.appendChild(variableTable('전역 변수', 'G', Array.isArray(snapshot.globals) ? snapshot.globals : [], before));
            }
            var printed = stepOutput(session, snapshot);
            if (printed !== null) { body.appendChild(printed); }
        }

        function clearDebugBody(session) {
            session.memory = null;
            session.body.innerHTML = '';
        }

        // ---- Memory picture -------------------------------------------------
        // Frames on the left, the objects their variables point to on the
        // right; an arrow joins each reference to its object, so aliasing
        // (b = a) and copies (c = a[:]) look different. Values are text only.

        var DEBUG_VIEWS = [
            { mode: 'table', label: '변수 표', title: '변수 이름·종류·값을 표로 보기' },
            { mode: 'memory', label: '메모리 그림', title: '변수가 가리키는 리스트·딕셔너리·객체를 화살표로 보기' },
        ];
        var DEBUG_VIEW_KEY = 'oclDebugView';
        var debugViewMode = (function () {
            try { return window.localStorage.getItem(DEBUG_VIEW_KEY) === 'memory' ? 'memory' : 'table'; } catch (error) { return 'table'; }
        }());
        var memoryArrowIds = 0;

        function setDebugViewMode(mode) {
            debugViewMode = mode === 'memory' ? 'memory' : 'table';
            try { window.localStorage.setItem(DEBUG_VIEW_KEY, debugViewMode); } catch (error) { /* per-viewer convenience only */ }
        }

        function memorySignatures(memory) {
            var map = { vars: {}, objects: {} };
            (Array.isArray(memory.frames) ? memory.frames : []).forEach(function (frame, index) {
                (Array.isArray(frame.vars) ? frame.vars : []).forEach(function (item) {
                    map.vars[index + ':' + frame.title + ':' + item.k] = item.r !== undefined ? 'r' + item.r : 'v' + item.v;
                });
            });
            (Array.isArray(memory.objects) ? memory.objects : []).forEach(function (object) {
                map.objects[object.id] = JSON.stringify([object.items, object.more]);
            });
            return map;
        }

        function memoryValue(item) {
            if (item && item.r !== undefined) {
                var pointer = debugElement('span', 'ocl-mem-ptr', '→ #' + item.r);
                pointer.setAttribute('data-ref', String(item.r));
                pointer.title = '객체 #' + item.r + '을(를) 가리킵니다';
                return pointer;
            }
            return debugElement('span', 'ocl-mem-val', String(item && item.v !== undefined ? item.v : ''));
        }

        function memoryRows(items, changedKey) {
            var table = debugElement('table', 'ocl-mem-rows');
            items.forEach(function (item) {
                var row = debugElement('tr', changedKey && changedKey(item) ? 'ocl-debug-changed' : '');
                row.appendChild(debugElement('td', 'ocl-mem-key', String(item.k)));
                var cell = debugElement('td', 'ocl-mem-cell');
                cell.appendChild(memoryValue(item));
                row.appendChild(cell);
                table.appendChild(row);
            });
            return table;
        }

        function memoryPicture(memory, previousMemory) {
            var now = memorySignatures(memory);
            var before = previousMemory ? memorySignatures(previousMemory) : null;
            var wrap = debugElement('div', 'ocl-mem');
            var frames = debugElement('div', 'ocl-mem-frames');
            var objects = debugElement('div', 'ocl-mem-objects');
            frames.appendChild(debugElement('h3', '', '프레임 (변수)'));
            objects.appendChild(debugElement('h3', '', '객체'));

            (Array.isArray(memory.frames) ? memory.frames : []).forEach(function (frame, index) {
                if (index === 1 && memory.hiddenFrames) {
                    frames.appendChild(debugElement('p', 'ocl-mem-note', '앞선 함수 호출 ' + memory.hiddenFrames + '개는 생략했습니다.'));
                }
                var box = debugElement('div', 'ocl-mem-frame' + (index === memory.frames.length - 1 && index > 0 ? ' is-current' : ''));
                box.appendChild(debugElement('div', 'ocl-mem-title', frame.title + (frame.line ? ' · ' + frame.line + '줄' : '')));
                var vars = Array.isArray(frame.vars) ? frame.vars : [];
                if (!vars.length) {
                    box.appendChild(debugElement('p', 'ocl-debug-empty', '아직 변수가 없습니다.'));
                } else {
                    box.appendChild(memoryRows(vars, function (item) {
                        var key = index + ':' + frame.title + ':' + item.k;
                        return before !== null && before.vars[key] !== now.vars[key];
                    }));
                }
                if (frame.more) { box.appendChild(debugElement('p', 'ocl-mem-note', '외 ' + frame.more + '개')); }
                frames.appendChild(box);
            });

            var list = Array.isArray(memory.objects) ? memory.objects : [];
            if (!list.length) { objects.appendChild(debugElement('p', 'ocl-debug-empty', '리스트·딕셔너리·객체가 아직 없습니다.')); }
            list.forEach(function (object) {
                var changed = before !== null && before.objects[object.id] !== now.objects[object.id];
                var box = debugElement('div', 'ocl-mem-obj' + (changed ? ' is-changed' : ''));
                box.setAttribute('data-mem-id', String(object.id));
                var title = debugElement('div', 'ocl-mem-title');
                title.appendChild(debugElement('span', 'ocl-mem-type', String(object.type)));
                title.appendChild(debugElement('span', 'ocl-mem-label', '#' + object.id));
                box.appendChild(title);
                var items = Array.isArray(object.items) ? object.items : [];
                if (object.shape === 'seq' || object.shape === 'set') {
                    var strip = debugElement('div', 'ocl-mem-seq');
                    items.forEach(function (item, position) {
                        var slot = debugElement('div', 'ocl-mem-slot');
                        if (object.shape === 'seq') { slot.appendChild(debugElement('span', 'ocl-mem-index', String(position))); }
                        slot.appendChild(memoryValue(item));
                        strip.appendChild(slot);
                    });
                    if (!items.length) { strip.appendChild(debugElement('span', 'ocl-debug-empty', '비어 있음')); }
                    box.appendChild(strip);
                } else if (object.shape === 'dict' || object.shape === 'object') {
                    if (items.length) { box.appendChild(memoryRows(items, null)); }
                    else { box.appendChild(debugElement('p', 'ocl-debug-empty', object.shape === 'dict' ? '비어 있음' : '속성 없음')); }
                } else {
                    box.appendChild(debugElement('p', 'ocl-debug-empty', '내용을 표시할 수 없습니다.'));
                }
                if (object.more) { box.appendChild(debugElement('p', 'ocl-mem-note', '… 외 ' + object.more + '개')); }
                objects.appendChild(box);
            });
            if (memory.cut) { objects.appendChild(debugElement('p', 'ocl-mem-note', '객체가 많아 처음 40개만 그렸습니다.')); }

            var svg = document.createElementNS('http://www.w3.org/2000/svg', 'svg');
            svg.setAttribute('class', 'ocl-mem-arrows');
            svg.setAttribute('aria-hidden', 'true');
            svg.setAttribute('focusable', 'false');
            wrap.appendChild(svg);
            wrap.appendChild(frames);
            wrap.appendChild(objects);
            return wrap;
        }

        // Draws each reference arrow from the pointer to its object's box:
        // into the left edge when the object lies to the right, otherwise
        // around the right side (stacked layout, object-to-object links).
        function drawMemoryArrows(wrap) {
            if (!wrap.isConnected) { return; }
            var svg = wrap.querySelector('.ocl-mem-arrows');
            var NS = 'http://www.w3.org/2000/svg';
            // The layer is sized by CSS (100% of the picture, overflow visible);
            // measuring scrollWidth here would keep a width from a wider screen.
            while (svg.firstChild) { svg.removeChild(svg.firstChild); }
            var id = 'ocl-mem-head-' + (++memoryArrowIds);
            var defs = document.createElementNS(NS, 'defs');
            var marker = document.createElementNS(NS, 'marker');
            marker.setAttribute('id', id);
            marker.setAttribute('class', 'ocl-mem-head');
            marker.setAttribute('viewBox', '0 0 10 10');
            marker.setAttribute('refX', '9');
            marker.setAttribute('refY', '5');
            marker.setAttribute('markerWidth', '7');
            marker.setAttribute('markerHeight', '7');
            marker.setAttribute('orient', 'auto-start-reverse');
            var head = document.createElementNS(NS, 'path');
            head.setAttribute('d', 'M0,0 L10,5 L0,10 z');
            marker.appendChild(head);
            defs.appendChild(marker);
            svg.appendChild(defs);
            var base = wrap.getBoundingClientRect();
            wrap.querySelectorAll('.ocl-mem-ptr').forEach(function (pointer) {
                var target = wrap.querySelector('.ocl-mem-obj[data-mem-id="' + pointer.getAttribute('data-ref') + '"]');
                if (!target) { return; }
                var from = pointer.getBoundingClientRect();
                var to = target.getBoundingClientRect();
                var sx = from.right - base.left + 3;
                var sy = from.top + from.height / 2 - base.top;
                var left = to.left - base.left;
                var right = to.right - base.left;
                var ty = to.top - base.top + 14;
                var d;
                if (left >= sx + 16) {
                    var dx = Math.max(24, (left - sx) / 2);
                    d = 'M' + sx + ',' + sy + ' C' + (sx + dx) + ',' + sy + ' ' + (left - dx) + ',' + ty + ' ' + (left - 1) + ',' + ty;
                } else {
                    var ox = Math.max(sx, right) + 32;
                    d = 'M' + sx + ',' + sy + ' C' + ox + ',' + sy + ' ' + ox + ',' + ty + ' ' + (right + 1) + ',' + ty;
                }
                var path = document.createElementNS(NS, 'path');
                path.setAttribute('d', d);
                path.setAttribute('class', 'ocl-mem-arrow');
                path.setAttribute('marker-end', 'url(#' + id + ')');
                svg.appendChild(path);
            });
        }

        // While viewing an earlier step, show what had been printed by then.
        function stepOutput(session, snapshot) {
            var total = session.outChars;
            var upto = typeof snapshot.outChars === 'number' ? snapshot.outChars : total;
            if (upto >= total) { return null; }
            var text = (session.cell.outputs || []).filter(function (item) { return item.type === 'stream'; })
                .map(function (item) { return item.text; }).join('').slice(0, upto);
            var lines = text.replace(/\n$/, '').split('\n');
            var section = debugElement('div', 'ocl-debug-printed');
            section.appendChild(debugElement('h3', '', '이 단계까지의 출력'));
            section.appendChild(debugElement('pre', '', text ? (lines.length > 12 ? '…\n' : '') + lines.slice(-12).join('\n') : '(아직 출력 없음)'));
            return section;
        }

        // Locals are compared only with the same function at the same depth,
        // so stepping into another call doesn't mark every local "changed".
        function localScope(snapshot) {
            return 'L' + (Array.isArray(snapshot.stack) ? snapshot.stack.length : 0) + ':' + snapshot.function;
        }

        function variableSignatures(snapshot) {
            var map = {};
            function add(scope, variables) {
                (Array.isArray(variables) ? variables : []).forEach(function (variable) {
                    map[scope + ':' + variable.name] = variable.type + '|' + variable.value;
                });
            }
            add(localScope(snapshot), snapshot.locals);
            add('G', snapshot.globals);
            return map;
        }

        // Rows whose value differs from the previous step are marked so a
        // student sees at a glance what the line they just ran changed.
        function variableTable(title, scope, variables, before) {
            var section = debugElement('div', 'ocl-debug-vars');
            section.appendChild(debugElement('h3', '', title));
            if (!variables.length) {
                section.appendChild(debugElement('p', 'ocl-debug-empty', '아직 변수가 없습니다.'));
                return section;
            }
            var table = debugElement('table', '');
            var head = debugElement('tr', '');
            ['이름', '종류', '값'].forEach(function (label) { head.appendChild(debugElement('th', '', label)); });
            table.appendChild(head);
            variables.forEach(function (variable) {
                var changed = before !== null && before[scope + ':' + variable.name] !== variable.type + '|' + variable.value;
                var row = debugElement('tr', changed ? 'ocl-debug-changed' : '');
                row.appendChild(debugElement('td', 'ocl-debug-name', String(variable.name)));
                row.appendChild(debugElement('td', 'ocl-debug-type', String(variable.type) + (variable.size ? ' (' + variable.size + ')' : '')));
                row.appendChild(debugElement('td', 'ocl-debug-value', String(variable.value)));
                table.appendChild(row);
            });
            section.appendChild(table);
            return section;
        }

        function resumeDebug(session, action) {
            if (!session.resume) { return; }
            var resume = session.resume;
            session.resume = null;
            session.running = true;
            session.recording = action === 'record';
            session.view = session.history.length - 1;
            renderDebug(session);
            resume({ action: action, breakpoints: cellBreakpoints(session.cellId) });
        }

        // The run is over: keep the panel as a read-only step history (the
        // cell becomes editable again; editing it closes the history).
        function finishDebugSession(session) {
            if (activeDebug === session) { activeDebug = null; }
            if (session.closed) { return; }
            session.live = false;
            session.running = false;
            session.recording = false;
            session.resume = null;
            if (!session.history.length) { closeDebugSession(session); return; }
            session.buttons.forEach(function (button) { button.hidden = true; });
            session.stopButton.title = '디버그 기록과 줄 강조를 닫습니다. 실행 결과와 변수는 유지됩니다.';
            session.hint.hidden = true;
            debugReview = session;
            session.view = session.history.length - 1;
            renderDebug(session);
        }

        function stopDebugSession(session) {
            if (session.closed) { return; }
            if (session.live) { stop(); return; }
            // A later cell may already be running: only dismiss this review.
            closeDebugSession(session);
            setStatus('디버그 기록을 닫았습니다. 실행 결과와 변수는 유지됩니다.');
        }

        function closeDebugSession(session) {
            if (session.closed) { return; }
            session.closed = true;
            if (session.renderTimer !== null) { window.clearTimeout(session.renderTimer); session.renderTimer = null; }
            if (session.observer) { session.observer.disconnect(); session.observer = null; }
            session.memory = null;
            session.panel.remove();
            setDebugView(session.cellId, false, null);
            if (activeDebug === session) { activeDebug = null; }
            if (debugReview === session) { debugReview = null; }
        }

        // Line numbers in the history no longer match once the code changes.
        function onCellEdited(cellId) {
            if (debugReview && debugReview.cellId === cellId) { closeDebugSession(debugReview); }
        }

        function runCell(id) {
            var cell = findCell(id);
            if (!cell || cell.type !== 'code') {
                return;
            }

            var request = prepareExecution(id);
            runOneCell(cell, false, request.generation, request.notice);
        }

        function runAll() {
            var request = prepareExecution(null);
            var generation = request.generation;
            var chain = Promise.resolve();
            cells.filter(function (cell) { return cell.type === 'code'; }).forEach(function (cell) {
                chain = chain.then(function () {
                    if (generation === runGeneration && findCell(cell.id) === cell) { return runOneCell(cell, false, generation, request.notice); }
                });
            });
            chain.then(function () { if (generation === runGeneration) { setStatus(request.notice + '전체 실행이 끝났습니다.'); } });
        }

        function prepareExecution(id) {
            // Invalidate even a Run All chain whose first microtask has not run.
            runGeneration += 1;
            var busy = Runtime.isBusy();
            var notice = busy ? '이전 실행과 입력 대기를 중단했습니다. 변수와 불러온 데이터가 초기화되었습니다. ' : '';
            executionNoticePrefix = notice;
            if (busy) { stopRuntime(); }
            else if (activeDebug) { closeDebugSession(activeDebug); }
            if (id) { setCellExecutionNotice(id, notice + '이 셀의 실행을 준비하고 있습니다.'); }
            setStatus(notice + (id ? '선택한 셀의 실행을 준비하고 있습니다.' : '전체 실행을 준비하고 있습니다.'));
            return { generation: runGeneration, notice: notice };
        }

        function stopRuntime() {
            var interruptedId = Runtime.active && Runtime.active.callbacks.cellId;
            Runtime.stop();
            if (pendingInput) { pendingInput.dispose(); }
            pendingInput = null;
            if (activeDebug) { closeDebugSession(activeDebug); }
            if (debugReview) { closeDebugSession(debugReview); }
            cells.forEach(function (cell) {
                var output = cellElOutput(cell.id);
                if (output) { renderOutputs(output, cell.outputs); }
            });
            if (interruptedId) { setCellExecutionNotice(interruptedId, '실행과 입력 대기를 중단했습니다.'); }
        }

        function stop() {
            runGeneration += 1;
            stopRuntime();
            setStatus('실행을 중단했습니다. 코드와 실행 결과는 유지됩니다.');
        }

        function restart() {
            stop();
            setStatus('런타임을 초기화했습니다. 다음 실행에서 다시 시작합니다. 가져온 데이터는 다시 가져와 주세요.');
        }

        function downloadNotebook() {
            var blob = new Blob([JSON.stringify({formatVersion: formatVersion, cells: cells, revision: serverRevision}, null, 2)], {type: 'application/json'});
            var url = URL.createObjectURL(blob);
            var link = document.createElement('a'); link.href = url; link.download = projectMode ? 'oj-code-lab-project.json' : 'oj-code-lab-notebook.json'; link.click();
            window.setTimeout(function () { URL.revokeObjectURL(url); }, 1000);
        }

        function reloadNotebook() {
            if (!dirty) { window.location.reload(); return; }
            var message = '저장하지 않은 변경 내용이 사라집니다. 필요하면 먼저 노트북을 다운로드해 주세요.';
            if (window.OJP && typeof window.OJP.confirm === 'function') {
                window.OJP.confirm({ title: '서버의 최신 노트북으로 바꿀까요?', message: message, confirmLabel: '불러오기', destructive: true })
                    .then(function (ok) { if (ok) { window.location.reload(); } });
                return;
            }
            if (window.confirm('서버의 최신 노트북으로 바꿀까요? ' + message)) { window.location.reload(); }
        }

        // Resolves true once the server stored this version, false otherwise.
        function save() {
            if (saveConflict) { setStatus("저장 충돌이 있습니다. 현재 내용을 다운로드한 뒤 최신 노트북을 불러와 주세요."); return Promise.resolve(false); }
            if (!notebookLoaded) {
                setStatus('노트북을 불러오지 못해 저장을 중지했습니다. 새로고침 후 다시 시도해 주세요.');
                return Promise.resolve(false);
            }
            if (saving) {
                return Promise.resolve(false);
            }
            saving = true;
            var savedRevision = editRevision;
            setStatus('저장 중…');

            var payload = cells.map(function (c) {
                var item = { id: c.id, type: c.type, code: c.code, outputs: c.outputs };
                if (projectMode) { item.role = c.role || 'work'; item.locked = c.locked === true; }
                return item;
            });
            var body = { formatVersion: formatVersion, cells: payload, revision: serverRevision };
            if (root.oclLabExtras && typeof root.oclLabExtras.payload === 'function') {
                Object.assign(body, root.oclLabExtras.payload());
            }

            return apiFetch(notebookPath, {
                method: 'PUT',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            })
                .then(function (response) {
                    // Parse the body even on failure — the server's WP_Error
                    // response carries the actual reason (payload too large,
                    // too many cells, permission denied, …), and showing that
                    // instead of a generic "couldn't save" is the difference
                    // between a student being able to fix it and not.
                    return response.json().catch(function () { return null; }).then(function (data) {
                        if (response.status === 409 || response.status === 428) { saveConflict = true; }
                        if (!response.ok) {
                            throw new Error((data && data.message) || ('저장 실패 (HTTP ' + response.status + ')'));
                        }
                        if (!data || typeof data.updatedAt !== 'string' || !data.updatedAt || !Number.isSafeInteger(data.revision) || data.revision !== serverRevision + 1) {
                            throw new Error('저장 결과를 확인하지 못했습니다. 다시 시도해 주세요.');
                        }
                        return data;
                    });
                })
                .then(function (data) {
                    serverRevision = data.revision;
                    dirty = editRevision !== savedRevision;
                    setStatus(dirty ? '추가 변경 사항이 있습니다. 다음 저장을 기다리는 중…' : '저장됨');
                    if (!dirty) {
                        window.setTimeout(function () {
                            if (!dirty && !saving) { setStatus(''); }
                        }, 2000);
                    }
                    emit('ocl:saved', { revision: serverRevision, updatedAt: data.updatedAt });
                    return true;
                })
                .catch(function (error) {
                    setStatus((error && error.message) || '저장하지 못했습니다. 잠시 뒤 다시 시도해 주세요.');
                    return false;
                })
                .finally(function () {
                    saving = false;
                });
        }

        // Saves until the server holds the current edits, then resolves the
        // stored revision. Used before a project submission.
        function flush() {
            return new Promise(function (resolve, reject) {
                function attempt() {
                    if (saving) { window.setTimeout(attempt, 150); return; }
                    if (saveConflict) { reject(new Error('저장 충돌이 있습니다. 현재 내용을 다운로드한 뒤 최신 내용을 불러와 주세요.')); return; }
                    if (!dirty && serverRevision > 0) { resolve(serverRevision); return; }
                    save().then(function (ok) {
                        if (!ok) { reject(new Error(statusEl.textContent || '저장하지 못했습니다.')); return; }
                        attempt();
                    });
                }
                attempt();
            });
        }

        root.oclLab = {
            flush: flush,
            markDirty: markDirty,
            isDirty: function () { return dirty; },
            revision: function () { return serverRevision; },
            setStatus: setStatus,
        };

        // ---- Datasets ("데이터 가져오기") -----------------------------------

        var datasetsPanel = root.querySelector('[data-field="datasets-panel"]');
        var recommendedListEl = root.querySelector('[data-field="recommended-list"]');
        var searchForm = root.querySelector('[data-field="search-form"]');
        var searchResultsEl = root.querySelector('[data-field="search-results"]');
        var filesSection = root.querySelector('[data-field="files-section"]');
        var filesTitleEl = root.querySelector('[data-field="files-title"]');
        var filesListEl = root.querySelector('[data-field="files-list"]');
        var datasetsLoaded = false;

        function datasetRow(labelHtmlEl, subtitle, onImport) {
            var row = document.createElement('div');
            row.className = 'ocl-dataset-row';

            var main = document.createElement('div');
            main.className = 'ocl-dataset-row-main';
            main.appendChild(labelHtmlEl);
            if (subtitle) {
                var span = document.createElement('span');
                span.textContent = subtitle;
                main.appendChild(span);
            }

            var button = document.createElement('button');
            button.type = 'button';
            button.className = 'ojp-button ojp-button--small ocl-btn';
            button.textContent = onImport.label;
            button.disabled = !!onImport.disabled;
            if (!onImport.disabled) {
                button.addEventListener('click', function () {
                    button.disabled = true;
                    button.textContent = '처리 중…';
                    onImport.run().finally(function () {
                        button.disabled = false;
                        button.textContent = onImport.label;
                    });
                });
            }

            row.appendChild(main);
            row.appendChild(button);
            return row;
        }

        function loadRecommendedDatasets() {
            recommendedListEl.innerHTML = '<p class="ocl-empty">불러오는 중…</p>';
            apiJson('/datasets/recommended').then(function (datasets) {
                recommendedListEl.innerHTML = '';
                if (0 === datasets.length) {
                    recommendedListEl.innerHTML = '<p class="ocl-empty">아직 추천 데이터가 없습니다.</p>';
                    return;
                }
                var SOURCE_LABEL = { kaggle: 'Kaggle', url: 'URL', upload: '업로드' };
                datasets.forEach(function (dataset) {
                    var strong = document.createElement('strong');
                    strong.textContent = (dataset.icon ? dataset.icon + ' ' : '') + dataset.label;
                    var subtitle = 'kaggle' === dataset.source
                        ? dataset.kaggleOwner + '/' + dataset.kaggleSlug
                        : (SOURCE_LABEL[dataset.source] || dataset.source);
                    recommendedListEl.appendChild(datasetRow(strong, subtitle, {
                        label: '가져오기',
                        run: function () {
                            return importDataset('/datasets/recommended/' + dataset.id + '/import', {});
                        },
                    }));
                });
            }).catch(function () {
                recommendedListEl.innerHTML = '<p class="ocl-empty">불러오지 못했습니다.</p>';
            });
        }

        function showFiles(owner, slug) {
            filesSection.hidden = false;
            filesTitleEl.textContent = owner + '/' + slug + ' — CSV · JSONL · NDJSON · ZIP 파일 선택';
            filesListEl.innerHTML = '<p class="ocl-empty">불러오는 중…</p>';

            apiJson('/datasets/files?owner=' + encodeURIComponent(owner) + '&slug=' + encodeURIComponent(slug))
                .then(function (files) {
                    filesListEl.innerHTML = '';
                    if (0 === files.length) {
                        filesListEl.innerHTML = '<p class="ocl-empty">파일을 찾지 못했습니다.</p>';
                        return;
                    }
                    files.forEach(function (file) {
                        var strong = document.createElement('strong');
                        strong.textContent = file.name;
                        var supported = /\.(csv|jsonl|ndjson|zip)$/i.test(file.name || '');
                        filesListEl.appendChild(datasetRow(strong, file.size, {
                            label: supported ? (/\.zip$/i.test(file.name) ? 'ZIP 가져오기' : '가져오기') : '지원하지 않는 형식',
                            disabled: !supported,
                            run: function () {
                                return importDataset('/datasets/import', { owner: owner, slug: slug, file: file.name });
                            },
                        }));
                    });
                })
                .catch(function (error) {
                    filesListEl.textContent = error.message || '불러오지 못했습니다.';
                });
        }

        function runSearch(query) {
            searchResultsEl.innerHTML = '<p class="ocl-empty">검색 중…</p>';
            apiJson('/datasets/search?q=' + encodeURIComponent(query)).then(function (results) {
                searchResultsEl.innerHTML = '';
                if (0 === results.length) {
                    searchResultsEl.innerHTML = '<p class="ocl-empty">검색 결과가 없습니다.</p>';
                    return;
                }
                results.forEach(function (item) {
                    var strong = document.createElement('strong');
                    strong.textContent = item.title || item.ref;
                    var parts = item.ref.split('/');
                    searchResultsEl.appendChild(datasetRow(strong, item.subtitle || item.ref, {
                        label: '파일 보기',
                        run: function () {
                            if (2 === parts.length) {
                                showFiles(parts[0], parts[1]);
                            }
                            return Promise.resolve();
                        },
                    }));
                });
            }).catch(function (error) {
                searchResultsEl.textContent = error.message || '검색하지 못했습니다.';
            });
        }

        function importDataset(path, body) {
            var generation = runGeneration;
            setStatus('데이터를 가져오는 중…');
            return apiJson(path, {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(body),
            }).then(function (result) {
                if (generation !== runGeneration) { return; }
                if (!result || typeof result.content !== 'string') {
                    throw new Error('데이터 응답 형식이 올바르지 않습니다.');
                }
                var fileName = String(result.fileName || (result.format === 'jsonl' ? 'data.jsonl' : 'data.csv')).split(/[\\/]/).pop();
                var format = result.format == null ? (/\.(jsonl|ndjson)$/i.test(fileName) ? 'jsonl' : 'csv') : result.format;
                if (format !== 'csv' && format !== 'jsonl') {
                    throw new Error('지원하지 않는 데이터 형식입니다. CSV 또는 JSONL 자료를 선택해 주세요.');
                }
                var bytes = new TextEncoder().encode(result.content);
                return Runtime.writeFile(fileName, bytes).then(function (filePath) {
                    if (generation !== runGeneration) { return; }
                    var read = format === 'jsonl'
                        ? 'pd.read_json(' + JSON.stringify(filePath) + ', lines=True)'
                        : 'pd.read_csv(' + JSON.stringify(filePath) + ')';
                    var cell = addCell(
                        'import pandas as pd\n\n'
                        + 'df = ' + read + '\n'
                        + 'print(df.head())'
                    );
                    datasetsPanel.hidden = true;
                    setStatus((result.label ? result.label + ' ' : '') + '데이터를 가져왔습니다.');
                    // Automatic previews belong to the import's generation;
                    // they must never replace a newer manually selected run.
                    return runOneCell(cell, false, generation);
                });
            }).catch(function (error) {
                if (generation === runGeneration && !error.cancelled) { setStatus(error.message || '데이터를 가져오지 못했습니다.'); }
            });
        }

        root.querySelector('[data-action="toggle-datasets"]').addEventListener('click', function () {
            datasetsPanel.hidden = !datasetsPanel.hidden;
            if (!datasetsPanel.hidden && !datasetsLoaded) {
                datasetsLoaded = true;
                loadRecommendedDatasets();
            }
        });

        searchForm.addEventListener('submit', function (event) {
            event.preventDefault();
            var query = searchForm.querySelector('[data-field="search-input"]').value.trim();
            if (query) {
                filesSection.hidden = true;
                runSearch(query);
            }
        });

        // ---- Wiring -----------------------------------------------------

        root.querySelector('[data-action="run-all"]').addEventListener('click', runAll);
        var fileMenu=root.querySelector('.ocl-workbar-menu');
        var widthButton=root.querySelector('[data-action="notebook-width"]');
        if(widthButton)widthButton.addEventListener('click',function(){
            var wide=widthButton.getAttribute('aria-pressed')!=='true';
            widthButton.setAttribute('aria-pressed',String(wide));
            widthButton.textContent=wide?'기본 폭으로':'넓게 보기';
            // Match the public host marker on the content, preserving all live editors and workers.
            if(wide){root.setAttribute('data-ojp-layout','wide');root.setAttribute('data-ojp-content-layout','');}
            else{root.removeAttribute('data-ojp-layout');root.removeAttribute('data-ojp-content-layout');}
            if(fileMenu){fileMenu.open=false;var summary=fileMenu.querySelector('summary');if(summary)summary.focus({preventScroll:true});}
        });
        if(fileMenu)fileMenu.addEventListener('keydown',function(e){
            if(e.key==='Escape' && fileMenu.open){e.preventDefault();fileMenu.open=false;fileMenu.querySelector('summary').focus();}
        });
        root.querySelector('[data-action="add-cell"]').addEventListener('click', function () { var cell = addCell(''); if (cell) { focusCell(cell.id); } });
        root.querySelector('[data-action="add-text-cell"]').addEventListener('click', function () { focusCell(addCell('', undefined, 'text').id); });
        root.querySelector('[data-action="restart"]').addEventListener('click', restart);
        root.querySelector('[data-action="stop"]').addEventListener('click', stop);
        root.querySelector('[data-action="download"]').addEventListener('click', downloadNotebook);
        root.querySelector('[data-action="reload"]').addEventListener('click', reloadNotebook);
        root.querySelector('[data-action="save"]').addEventListener('click', save);

        window.addEventListener('pagehide', function (event) {
            Runtime.stop();
            if (!event.persisted) {
                editors.forEach(function (editor) { editor.destroy(); });
                editors.clear();
                if (editorManager) { editorManager.destroy(); }
            }
        });
        window.addEventListener('keydown', function (event) {
            if (!activeDebug || !activeDebug.resume) { return; }
            var action = event.key === 'F10' ? 'over' : (event.key === 'F11' ? (event.shiftKey ? 'out' : 'step') : null);
            if (action) {
                event.preventDefault();
                resumeDebug(activeDebug, action);
            }
        });
        window.addEventListener('beforeunload', function (event) {
            if (dirty) {
                event.preventDefault();
                event.returnValue = '';
            }
        });

        window.setInterval(function () {
            if (dirty && !saving && !saveConflict) {
                save();
            }
        }, 30000);

        var initialControls = root.querySelectorAll('button, input');
        initialControls.forEach(function (control) { control.disabled = true; });

        // 도움말 (1.5.1): explanations open on demand instead of permanent notices.
        // Usable even while the notebook loads or after a load failure.
        Array.prototype.forEach.call(root.querySelectorAll('[data-help-open]'), function (button) {
            var dialog = root.querySelector('[data-help]');
            if (!dialog || typeof dialog.showModal !== 'function') { button.hidden = true; return; }
            var closeButton = dialog.querySelector('[data-help-close]');
            button.disabled = false;
            if (closeButton) {
                closeButton.disabled = false;
                closeButton.addEventListener('click', function () { dialog.close(); });
            }
            dialog.addEventListener('click', function (event) { if (event.target === dialog) { dialog.close(); } });
            dialog.addEventListener('close', function () { button.focus({ preventScroll: true }); });
            button.addEventListener('click', function () {
                if (!dialog.open) { dialog.showModal(); }
                (closeButton || dialog).focus({ preventScroll: true });
            });
        });
        setStatus('노트북을 불러오는 중…');
        apiJson(notebookPath)
            .then(function(data){
                if(!projectMode||!data.participationRequired)return data;
                return new Promise(function(resolve,reject){
                    var begin=document.createElement('button');begin.type='button';begin.className='ojp-button ojp-button--primary';begin.textContent='평가 시작 · 이어하기';
                    statusEl.textContent='평가 참여 설정을 확인하고 시작하세요. 저장한 내용은 보존됩니다.';statusEl.appendChild(begin);
                    begin.addEventListener('click',async function(){begin.disabled=true;
                        var options;try{options=!data.participationStarted&&window.OJP&&window.OJP.participation?await window.OJP.participation.preflight(data.participationScope):{};}catch(error){setStatus(error.message);begin.disabled=false;statusEl.appendChild(begin);return;}
                        apiJson(notebookPath+'/start',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({participation:options})})
                            .then(async function(){if(window.OJP&&window.OJP.participation)await window.OJP.participation.refreshCurrent();return apiJson(notebookPath);})
                            .then(resolve).catch(function(error){setStatus(error.message);begin.disabled=false;statusEl.appendChild(begin);});
                    });
                });
            })
            .then(function (data) {
                if (!data || data.formatVersion !== formatVersion || !Array.isArray(data.cells) || !Number.isSafeInteger(data.revision) || data.revision < 0) {
                    throw new Error('노트북 응답 형식이 올바르지 않습니다.');
                }
                var loaded = data.cells.map(function (c) {
                    if (!c || (c.type !== undefined && c.type !== 'code' && c.type !== 'text') || typeof c.code !== 'string' || !Array.isArray(c.outputs)) {
                        throw new Error('지원하지 않는 셀 형식입니다. 새로고침해 주세요.');
                    }
                    var item = { id: c.id || uid(), type: c.type || 'code', code: c.code, outputs: c.type === 'text' ? [] : c.outputs };
                    if (projectMode) { item.role = c.role || 'work'; item.locked = c.locked === true; }
                    return item;
                });
                cells = loaded.length ? loaded : [newCell(projectMode ? '' : 'print("Hello, OJ Code Lab!")\n')];
                renderAll();
                serverRevision = data.revision;
                notebookLoaded = true;
                initialControls.forEach(function (control) { control.disabled = false; });
                setStatus('');
                emit('ocl:loaded', data);
            })
            .catch(function (error) {
                setStatus((error.message || '노트북을 불러오지 못했습니다.') + ' 기존 노트북 보호를 위해 저장을 중지했습니다. 새로고침해 주세요.');
            });
    });
})();
