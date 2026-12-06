/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
/**
 * Teacher-browser execution check (1.7.0). Re-runs each queued submission
 * in a fresh Pyodide worker: required datasets, the teacher's setup code,
 * the learner's code cells in order, then the hidden check code. Results go
 * back to the server one submission at a time; the server only reads one
 * snapshot and writes one result per submission. Nothing here grades: the
 * stored result feeds the correctness rule and the AI draft.
 */
(function () {
    'use strict';

    var PYODIDE_INDEX_URL = 'https://cdn.jsdelivr.net/pyodide/v0.26.4/full/';
    var RUNTIME_LABEL = 'Pyodide 0.26.4 (교사 브라우저)';
    var CELL_TIMEOUT_MS = 30000;
    var OUTPUT_LIMIT = 2000;

    function nonce() {
        var bytes = new Uint8Array(12);
        (window.crypto || window.msCrypto).getRandomValues(bytes);
        return Array.prototype.map.call(bytes, function (b) { return ('0' + b.toString(16)).slice(-2); }).join('');
    }

    /** Python run after the learner's code: defines expect() (not check(), which learners often define) and runs the hidden checks. */
    function checkProgram(token, source) {
        return [
            'import json as _ocl_json',
            '_OCL_TOKEN = ' + JSON.stringify(token),
            '_ocl_print = print',
            'def expect(name, condition, points=1, message=""):',
            '    try:',
            '        ok = bool(condition() if callable(condition) else condition)',
            '        msg = str(message)',
            '    except Exception as _ocl_error:',
            '        ok = False',
            '        msg = (str(message) + " " if message else "") + type(_ocl_error).__name__ + ": " + str(_ocl_error)',
            '    weight = points if isinstance(points, (int, float)) and not isinstance(points, bool) else 1',
            '    _ocl_print("\\x1e" + _OCL_TOKEN + _ocl_json.dumps({"name": str(name)[:200], "passed": ok, "points": weight, "message": msg[:500]}, ensure_ascii=False), flush=True)',
            '    return ok',
            'try:',
            '    exec(compile(' + JSON.stringify(source) + ', "<검증 코드>", "exec"), globals())',
            'except Exception as _ocl_error:',
            '    _ocl_print("\\x1e" + _OCL_TOKEN + _ocl_json.dumps({"error": type(_ocl_error).__name__ + ": " + str(_ocl_error)[:500]}, ensure_ascii=False), flush=True)',
            '_ocl_print("\\x1e" + _OCL_TOKEN + "END", flush=True)',
        ].join('\n');
    }

    /** Runs one piece of code with a timeout; resolves {output, error, timedOut}. */
    function runWithTimeout(runtime, id, code) {
        var output = '';
        return new Promise(function (resolve) {
            var finished = false;
            var timer = window.setTimeout(function () {
                if (finished) { return; }
                finished = true;
                runtime.stop('시간 초과');
                resolve({ output: output, error: '시간 초과(' + (CELL_TIMEOUT_MS / 1000) + '초)', timedOut: true });
            }, CELL_TIMEOUT_MS);
            runtime.run(id, code, function (text) { output += text; }, function () {}).then(function (result) {
                if (finished) { return; }
                finished = true;
                window.clearTimeout(timer);
                resolve({ output: output, error: result && result.error ? String(result.error) : '', timedOut: false });
            }).catch(function (error) {
                if (finished) { return; }
                finished = true;
                window.clearTimeout(timer);
                resolve({ output: output, error: String((error && error.message) || error), timedOut: !!(error && error.cancelled) });
            });
        });
    }

    function cut(text) {
        var encoder = new TextEncoder();
        if (encoder.encode(text).length <= OUTPUT_LIMIT) { return text; }
        var out = '';
        for (var i = 0; i < text.length; i++) {
            if (encoder.encode(out + text[i]).length > OUTPUT_LIMIT) { break; }
            out += text[i];
        }
        return out;
    }

    /**
     * Re-runs one submission. Exposed for tests as window.OclVerifyRun.
     * @return Promise<{status: string, result: object}>
     */
    function verifySubmission(options) {
        var runtime = new window.OclWorkerRuntime({
            url: options.workerUrl,
            indexUrl: PYODIDE_INDEX_URL,
            onStatus: options.onStatus || function () {},
            // Re-runs never wait for a person: input() receives end-of-input (EOFError).
            onInput: function (cellId, submit, cancel) { cancel(); },
        });
        var outputs = [];
        var token = nonce();
        var chain = Promise.resolve();
        (options.datasets || []).forEach(function (dataset) {
            chain = chain.then(function () { return runtime.writeFile(dataset.fileName, new TextEncoder().encode(dataset.content)); });
        });
        var aborted = '';
        if ((options.setup || '').trim()) {
            chain = chain.then(function () {
                return runWithTimeout(runtime, 'setup', options.setup).then(function (r) {
                    if (r.error) { aborted = '준비 코드 오류: ' + r.error; }
                });
            });
        }
        var number = 0;
        (options.cells || []).forEach(function (cell) {
            if (cell.type === 'text') { return; }
            number += 1;
            var label = 'cell-' + ('00' + number).slice(-3);
            chain = chain.then(function () {
                if (aborted) { return; }
                return runWithTimeout(runtime, label, cell.code || '').then(function (r) {
                    outputs.push({ cell: label, text: cut(r.output), error: r.error ? cut(r.error) : '' });
                    if (r.timedOut) { aborted = label + '에서 시간 초과로 실행을 멈췄습니다.'; }
                });
            });
        });
        return chain.then(function () {
            if (aborted) {
                return { status: 'failed', result: { tests: [], outputs: outputs, error: aborted, runtime: RUNTIME_LABEL } };
            }
            return runWithTimeout(runtime, 'checks', checkProgram(token, options.checks || '')).then(function (r) {
                var tests = [];
                var error = '';
                var ended = false;
                r.output.split('\n').forEach(function (line) {
                    var marker = '\u001e' + token;
                    if (line.indexOf(marker) !== 0) { return; }
                    var body = line.slice(marker.length);
                    if (body === 'END') { ended = true; return; }
                    try {
                        var item = JSON.parse(body);
                        if (item.error) { error = '검증 코드 오류: ' + item.error; } else { tests.push(item); }
                    } catch (e) { /* ignore malformed lines */ }
                });
                if (r.error && !error) { error = '검증 실행 오류: ' + r.error; }
                if (!ended && !error) { error = '검증 코드가 끝까지 실행되지 않았습니다.'; }
                var status = error && !tests.length ? 'failed' : 'done';
                return { status: status, result: { tests: tests, outputs: outputs, error: error, runtime: RUNTIME_LABEL } };
            });
        }).catch(function (error) {
            return { status: 'failed', result: { tests: [], outputs: outputs, error: '실행 환경 오류: ' + String((error && error.message) || error), runtime: RUNTIME_LABEL } };
        }).finally(function () {
            runtime.stop('확인 완료');
        });
    }
    window.OclVerifyRun = verifySubmission;

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-ocl-verify]');
        if (!root || !window.OclProject) { return; }
        var P = window.OclProject;
        var h = P.h;
        var config = JSON.parse(root.getAttribute('data-config') || '{}');
        var request = P.api(config);
        var field = function (name) { return root.querySelector('[data-field="' + name + '"]'); };
        var params = new URLSearchParams(window.location.search);
        var selected = (params.get('ids') || '').split(',').map(Number).filter(Boolean);
        var state = { queue: [], data: null, running: false, stop: false, datasets: null };
        var startButton = root.querySelector('[data-action="start"]');
        var stopButton = root.querySelector('[data-action="stop"]');
        var retry = root.querySelector('[data-field="retry"]');

        function setStatus(text) { field('status').textContent = text || ''; }

        function rowFor(item) {
            return h('li', { className: 'ocl-verify-row', 'data-submission': String(item.id) }, [
                h('span', { className: 'ocl-verify-name', text: item.displayName + ' · ' + item.attemptNo + '번째 제출' }),
                h('span', { className: 'ojp-status-badge ocl-verify-state', text: '대기' }),
            ]);
        }

        function mark(item, text, tone) {
            var row = field('list').querySelector('[data-submission="' + item.id + '"] .ocl-verify-state');
            if (row) { row.textContent = text; row.className = 'ojp-status-badge ocl-verify-state' + (tone ? ' ocl-state--' + tone : ''); }
        }

        function load() {
            setStatus('불러오는 중…');
            startButton.disabled = true;
            return request('/projects/' + config.projectId + '/verification' + (retry.checked ? '?retry=1' : '')).then(function (data) {
                state.data = data;
                state.queue = selected.length ? data.queue.filter(function (item) { return selected.indexOf(item.id) >= 0; }) : data.queue;
                field('title').textContent = data.project.title;
                field('context').textContent = data.project.context ? data.project.context.label : '';
                var list = field('list');
                list.textContent = '';
                state.queue.forEach(function (item) { list.appendChild(rowFor(item)); });
                var missing = data.verification.datasets.filter(function (d) { return d.missing; });
                if (missing.length) {
                    setStatus('검증에 필요한 추천 데이터 ' + missing.length + '개를 찾을 수 없습니다. 템플릿의 실행 확인 설정을 확인하세요.');
                    return;
                }
                setStatus(state.queue.length ? '확인할 제출 ' + state.queue.length + '개. 「확인 시작」을 누르면 이 탭에서 하나씩 실행합니다. 끝날 때까지 탭을 열어 두세요.' : '확인할 제출이 없습니다.');
                startButton.disabled = !state.queue.length;
            }).catch(function (error) { setStatus(error.message); });
        }

        function loadDatasets() {
            if (state.datasets) { return Promise.resolve(state.datasets); }
            var list = state.data.verification.datasets;
            return Promise.all(list.map(function (dataset) {
                return request('/projects/' + config.projectId + '/verification/datasets/' + dataset.id, { method: 'POST', body: {} }).then(function (file) {
                    return { fileName: String(file.fileName || dataset.fileName || 'data.csv').split(/[\\/]/).pop(), content: file.content };
                });
            })).then(function (files) { state.datasets = files; return files; });
        }

        function runAll() {
            state.running = true;
            state.stop = false;
            startButton.disabled = true;
            stopButton.disabled = false;
            var done = 0;
            var failed = 0;
            var index = 0;
            function next() {
                if (state.stop || index >= state.queue.length) {
                    state.running = false;
                    stopButton.disabled = true;
                    startButton.disabled = false;
                    setStatus((state.stop ? '멈췄습니다. ' : '끝났습니다. ') + '확인 ' + done + '개, 실패 ' + failed + '개. 남은 것은 다시 열면 이어서 실행합니다.');
                    return;
                }
                var item = state.queue[index++];
                mark(item, '실행 중', 'submitted');
                setStatus((index) + ' / ' + state.queue.length + ' · ' + item.displayName);
                request('/projects/' + config.projectId + '/submissions/' + item.id + '/snapshot').then(function (snapshot) {
                    return loadDatasets().then(function (datasets) {
                        return verifySubmission({
                            workerUrl: config.workerUrl, cells: snapshot.cells, datasets: datasets,
                            setup: state.data.verification.setup, checks: state.data.verification.checks,
                        }).then(function (outcome) {
                            return request('/projects/' + config.projectId + '/submissions/' + item.id + '/check', { method: 'PUT', body: {
                                contentHash: snapshot.contentHash, status: outcome.status, result: outcome.result,
                            } });
                        });
                    });
                }).then(function (saved) {
                    if (saved.status === 'done') {
                        done += 1;
                        mark(item, '통과 ' + saved.summary.passed + ' / ' + saved.summary.total, 'released');
                    } else {
                        failed += 1;
                        mark(item, '확인 실패', 'graded');
                    }
                }).catch(function (error) {
                    failed += 1;
                    mark(item, '오류: ' + error.message, 'graded');
                }).then(next);
            }
            next();
        }

        startButton.addEventListener('click', runAll);
        stopButton.addEventListener('click', function () { state.stop = true; stopButton.disabled = true; setStatus('지금 실행 중인 제출이 끝나면 멈춥니다.'); });
        retry.addEventListener('change', function () { if (!state.running) { load(); } });
        window.addEventListener('beforeunload', function (event) { if (state.running) { event.preventDefault(); event.returnValue = ''; } });
        load();
    });
})();
