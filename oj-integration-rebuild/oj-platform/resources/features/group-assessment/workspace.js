/* Authorized server evidence is authoritative; this layer edits, previews and freezes explicit targets. */
(function () {
  'use strict';
  var root = document.querySelector('.ojp-ga');
  if (!root) { return; }
  var pdfLoading;
  root.querySelectorAll('[data-ga-report-version]').forEach(function(select){select.addEventListener('change',function(){root.querySelector('[data-ga-report-preview-body]').textContent=select.selectedOptions[0].dataset.body;});});
  root.querySelectorAll('[data-ga-pdf]').forEach(function(button){button.addEventListener('click',async function(){
    if(button.disabled){return;}var target=root.querySelector('[data-ga-pdf-status]');button.disabled=true;target.textContent='보고서 PDF를 만들고 있습니다.';
    try{
      var picker=root.querySelector('[data-ga-report-version]'),url=button.dataset.pdfUrl||(picker&&picker.value);
      var endpoint=new URL(url,location.href);if(endpoint.origin!==location.origin){throw new Error('보고서 주소를 확인하세요.');}
      var response=await fetch(endpoint.href,{credentials:'same-origin',headers:{Accept:'application/json'}});var result;
      try{result=await response.json();}catch(error){throw new Error('현재 보고서 조회 권한과 공개 상태를 다시 확인하세요.');}
      if(!response.ok||!result.ok){throw new Error(result.message||'보고서를 확인하지 못했습니다.');}
      if(!window.OJP||!window.OJP.assessmentReportPDF){
        if(!pdfLoading){pdfLoading=new Promise(function(resolve,reject){var script=document.createElement('script');script.src=button.dataset.pdfScript;script.onload=resolve;script.onerror=function(){pdfLoading=null;script.remove();reject(new Error('PDF 도구를 불러오지 못했습니다.'));};document.head.append(script);});}await pdfLoading;
      }
      var saved=await window.OJP.assessmentReportPDF.download(result.data);target.textContent='보고서 PDF를 다운로드했습니다. '+saved.pageCount+'페이지';
    }catch(error){target.textContent=error.message;}finally{button.disabled=false;}
  });});
  function id() { return 'group-assessment-' + (crypto.randomUUID ? crypto.randomUUID() : Date.now() + '-' + Math.random().toString(36).slice(2)); }
  function el(tag, text, attrs) { var node = document.createElement(tag); if (text !== undefined) { node.textContent = text; } Object.keys(attrs || {}).forEach(function (key) { node.setAttribute(key, attrs[key]); }); return node; }
  function list(form, name) { return Array.from(form.querySelectorAll('[name="' + name + '"]:checked')).map(function (field) { return field.value; }); }
  function lines(value) { return value.split(/\r?\n/).map(function (v) { return v.trim(); }).filter(Boolean); }
  function set(target, path, value) { var keys = path.split('.'); if (keys.some(function (key) { return ['__proto__', 'constructor', 'prototype'].includes(key); })) { throw new Error('잘못된 입력 항목입니다.'); } keys.forEach(function (key, index) { if (index === keys.length - 1) { target[key] = value; } else { target[key] = target[key] || {}; target = target[key]; } }); }
  function value(form, name) { var field = form.elements ? form.elements.namedItem(name) : form.querySelector('[name="' + name + '"]'); return field ? field.value : ''; }
  function renewIds(node) { node.querySelectorAll('[id]').forEach(function (field) { var old = field.id; field.id = 'ga-' + id(); node.querySelectorAll('label[for="' + old + '"]').forEach(function (label) { label.htmlFor = field.id; }); }); }
  function collect(form) {
    var p = JSON.parse(form.dataset.base); p.commandId = form.dataset.commandId || (form.dataset.commandId = id());
    Array.from(form.querySelectorAll('[name]')).forEach(function (field) {
      if (!/^(input\.|selection\.|fields\.|scope$|student$|csv$|body$)/.test(field.name)) { return; }
      var v = field.type === 'checkbox' ? field.checked : field.value;
      if (field.name === 'student') { v = Number(v); }
      set(p, field.name, v);
    });
    if (form.matches('[data-ga-definition]')) {
      var corrects = value(form, 'corrects'); p.input.corrects = null;
      if (corrects) { var split = corrects.indexOf('|'); p.input.corrects = { provider: corrects.slice(0, split), ref: corrects.slice(split + 1) }; }
      if (p.input.mode === 'rubric') {
        p.input.rubric = { version: String((p.revision || 0) + 1), criteria: Array.from(form.querySelectorAll('[data-ga-criterion]')).map(function (row) {
          var rule = value(row, 'criterion-rule');
          return { id: row.dataset.id, title: value(row, 'criterion-title'), maximum: value(row, 'criterion-maximum'), rule: rule,
            step: value(row, 'criterion-step'), required: true, evidenceRequired: true,
            levels: rule === 'range' ? [] : Array.from(row.querySelectorAll('[data-ga-level]')).map(function (level) { return { id: level.dataset.id, label: value(level, 'level-label'), score: value(level, 'level-score') }; }) };
        }) };
      }
    }
    if (form.matches('[data-ga-mark]')) {
      var items = form.querySelectorAll('[data-ga-mark-item]');
      if (items.length) { p.input.items = {}; items.forEach(function (row) { var fixed = row.dataset.rule === 'fixed'; var v = value(row, fixed ? 'level' : 'score'); p.input.items[row.dataset.id] = v === '' ? null : Object.assign(fixed ? { level: v } : { score: v }, { evidence: value(row, 'evidence') }); }); }
    }
    if (form.matches('[data-ga-report-builder]')) {
      p.selection = p.selection || {}; p.selection.providers = list(form, 'providers[]'); p.selection.requiredFields = list(form, 'requiredFields[]');
      p.selection.refs = lines(value(form, 'refs')); if (!p.selection.refs.length) { delete p.selection.refs; }
      p.selection.excludedRefs = lines(value(form, 'excludedRefs')); p.selection.weights = {};
      lines(value(form, 'weights')).forEach(function (line) { var split = line.lastIndexOf('='); if (split < 1) { throw new Error('가중치는 provider|ref=양수 형식으로 입력하세요.'); } p.selection.weights[line.slice(0, split).trim()] = line.slice(split + 1).trim(); });
      if (p.scope === 'group') { p.student = 0; }
    }
    if (form.matches('[data-ga-bulk-approve]')) { p.targets = Array.from(form.querySelectorAll('[data-ga-report-target]:checked')).map(function (field) { return JSON.parse(field.value); }); }
    return p;
  }
  function status(form, message, error) { var node = form.querySelector('[data-assessment-status]'); if (node) { node.textContent = message; node.setAttribute('role', error ? 'alert' : 'status'); } }
  function request(form, operation, payload) {
    var data = new FormData(form); data.set('operation', operation); data.set('payload', JSON.stringify(payload));
    status(form, '처리 중 · 현재 작성 내용과 이전 승인 판은 유지됩니다.');
    return fetch(form.action, { method: 'POST', credentials: 'same-origin', body: data, headers: { Accept: 'application/json' } }).then(function (response) { return response.json(); }).then(function (response) { if (!response.ok) { throw new Error(response.message || '저장하지 못했습니다.'); } status(form, '처리를 완료했습니다.'); return response.result; }).catch(function (error) { status(form, error.message || '연결을 확인하고 같은 요청을 다시 시도하세요.', true); throw error; });
  }
  function busy(button, task) { button.disabled = true; return task().finally(function () { if (button.isConnected) { button.disabled = false; } }); }
  function resultTable(results, container) {
    container.replaceChildren(); var table = el('table', undefined, { class: 'ojp-table' }); var head = el('thead'); var tr = el('tr');
    ['대상', '처리 결과', '설명'].forEach(function (text) { tr.append(el('th', text)); }); head.append(tr); table.append(head); var body = el('tbody');
    results.forEach(function (r) { var row = el('tr'); var who = r.target || r.student; row.append(el('th', typeof who === 'object' ? (who.scope === 'group' ? '그룹 ' + who.group : '학생 ' + who.student) : String(who))); row.append(el('td', ({ done: '완료', saved: '초안 저장', failed: '실패', skipped: '건너뜀' })[r.outcome] || r.outcome)); var td = el('td', r.reason || '서버 검증 완료'); if (r.id) { td.append(' ', el('a', '보고서 열기', { href: '/oj-console/assessments/reports/' + r.id })); } row.append(td); body.append(row); }); table.append(body); container.append(table);
  }
  function frozenButton(form, container, label, operation, payload, done) { var button = el('button', label, { type: 'button', class: 'ojp-button ojp-button--primary' }); payload.commandId = id(); button.addEventListener('click', function () { busy(button, function () { return request(form, operation, payload).then(done); }).catch(function () {}); }); container.append(button); return button; }
  function batchResult(form, container, results, payload) {
    resultTable(results, container); var failed = results.filter(function (row) { return row.outcome === 'failed' && row.retry; }).map(function (row) { return row.retry; });
    if (failed.length) { frozenButton(form, container, '실패한 대상만 재시도', 'report.bulk', Object.assign({}, payload, { targets: failed }), function (next) { batchResult(form, container, next, payload); }); }
  }
  function csvPreview(form, payload, preview) {
    var box = root.querySelector('[data-ga-csv-preview]'); box.replaceChildren(); box.append(el('p', '학생 번호를 확인하고 가져올 행을 명시적으로 선택하세요. 점수는 초안으로만 저장됩니다.'));
    var table = el('table', undefined, { class: 'ojp-table' }); var head = el('thead'); var tr = el('tr'); ['선택', 'CSV 행', '학생', '학생행 판', '확인 결과'].forEach(function (text) { tr.append(el('th', text)); }); head.append(tr); table.append(head); var body = el('tbody');
    preview.rows.forEach(function (r) { var row = el('tr'); var td = el('td'); var check = el('input', undefined, { type: 'checkbox', value: String(r.studentId), 'aria-label': r.name + ' 가져오기 선택', 'data-ga-csv-select': '' }); check.disabled = r.errors.length > 0; td.append(check); row.append(td, el('td', String(r.row)), el('th', r.name || '대상 불명'), el('td', String(r.revision)), el('td', r.errors.join(' ') || '검증 통과 · 초안 저장 가능')); body.append(row); }); table.append(body); box.append(table);
    var commit = el('button', '선택 학생 초안 가져오기', { type: 'button', class: 'ojp-button ojp-button--primary' }); commit.disabled = true;
    box.addEventListener('change', function () { commit.disabled = !box.querySelector('[data-ga-csv-select]:checked'); frozen.commandId = id(); });
    var frozen = Object.assign({}, payload, { commandId: id() });
    commit.addEventListener('click', function () { frozen.students = Array.from(box.querySelectorAll('[data-ga-csv-select]:checked')).map(function (field) { return Number(field.value); }); busy(commit, function () { return request(form, 'manual.csv.import', frozen).then(function (result) { resultTable(result.results, box); box.append(el('a', '저장한 학생 점수 확인', { href: location.pathname })); }); }).catch(function () {}); }); box.append(commit);
  }
  function reportPreview(form, payload, prepared) {
    var box = root.querySelector('[data-ga-report-preview]'); box.replaceChildren();
    box.append(el('h3', '고정할 근거 확인'), el('p', prepared.groupName + ' · 대상 ' + Object.keys(prepared.basis.roster).length + '명 · 확정 자료 ' + prepared.basis.records.length + '건'));
    var listNode = el('ul'); prepared.basis.records.forEach(function (r) { listNode.append(el('li', r.studentName + ' · ' + r.title + ' · ' + (r.total === null ? '정량 점수 없음' : r.total + ' / ' + r.maximum) + ' · ' + r.provider)); }); box.append(listNode);
    var frozen = Object.assign({}, payload, { sourceHash: prepared.sourceHash });
    frozenButton(form, box, '이 범위로 보고서 초안 생성', 'report.generate', frozen, function (result) { location.assign('/oj-console/assessments/reports/' + result.id); });
  }
  function targets(form, payload) {
    if (payload.scope === 'student') { return list(form, 'targetStudents[]').map(function (student) { return { group: payload.group, scope: 'student', student: Number(student) }; }); }
    return list(form, 'targetGroups[]').map(function (group) { return { group: Number(group), scope: 'group', student: 0 }; });
  }
  function batchPreview(form, payload, results) {
    var box = root.querySelector('[data-ga-report-preview]'); box.replaceChildren(); box.append(el('h3', '일괄 생성할 문서 선택'));
    var ready = [];
    results.forEach(function (r) { var label = el('label', undefined, { class: 'ojp-check' }); var input = el('input', undefined, { type: 'checkbox', 'data-ga-ready-target': '' }); input.disabled = r.outcome !== 'ready';
      var target = Object.assign({}, r.target, { sourceHash: r.sourceHash }); input.value = JSON.stringify(target); if (r.outcome === 'ready') { ready.push(target); }
      label.append(input, document.createTextNode((r.groupName || '그룹 ' + r.target.group) + ' · ' + (r.target.scope === 'student' ? '학생 ' + r.target.student : '그룹 집계') + ' · ' + (r.reason || '확정 자료 ' + r.records + '건'))); box.append(label); });
    var commit = el('button', '선택 문서별 초안 일괄 생성', { type: 'button', class: 'ojp-button ojp-button--primary' }); commit.disabled = true;
    box.addEventListener('change', function () { commit.disabled = !box.querySelector('[data-ga-ready-target]:checked'); frozen.commandId = id(); });
    var frozen = { kind: 'generate', selection: payload.selection, commandId: id() };
    commit.addEventListener('click', function () { frozen.targets = Array.from(box.querySelectorAll('[data-ga-ready-target]:checked')).map(function (field) { return JSON.parse(field.value); }); busy(commit, function () { return request(form, 'report.bulk', frozen).then(function (result) { batchResult(form, box, result, frozen); }); }).catch(function () {}); }); box.append(commit);
  }
  function presentation(form) {
    var mode = value(form, 'input.mode'); form.querySelectorAll('[data-ga-total]').forEach(function (node) { node.hidden = mode === 'rubric'; }); form.querySelectorAll('[data-ga-rubric]').forEach(function (node) { node.hidden = mode !== 'rubric'; });
    form.querySelectorAll('[data-ga-criterion]').forEach(function (row) { var range = value(row, 'criterion-rule') === 'range'; row.querySelector('[data-ga-levels]').hidden = range; row.querySelector('[data-ga-range]').hidden = !range; });
  }
  root.querySelectorAll('[data-assessment-form]').forEach(function (form) {
    form.dataset.commandId = id(); presentation(form);
    form.addEventListener('input', function () { form.dataset.commandId = id(); if (form.matches('[data-ga-report-builder]')) { root.querySelector('[data-ga-report-preview]').replaceChildren(); } if (form.matches('[data-ga-csv]')) { root.querySelector('[data-ga-csv-preview]').replaceChildren(); } });
    form.addEventListener('change', function () { presentation(form); });
    form.addEventListener('submit', function (event) { event.preventDefault(); var button = event.submitter || form.querySelector('button[type="submit"]'); var payload;
      try { payload = collect(form); } catch (error) { status(form, error.message, true); return; }
      var op = form.dataset.operation;
      if (op === 'report.bulk' && !payload.targets.length) { status(form, '승인할 보고서를 명시적으로 선택하세요.', true); return; }
      var proceed = function () { return busy(button, function () { return request(form, op, payload).then(function (result) {
        if (op === 'manual.csv.preview') { csvPreview(form, payload, result); }
        else if (op === 'report.preview') { reportPreview(form, payload, result); }
        else if (op === 'report.bulk') { var box = el('section'); form.after(box); batchResult(form, box, result, payload); }
        else if (op === 'manual.definition') { location.assign('/oj-console/assessments/manual/' + result.id); }
        else if (op === 'manual.archive' || op === 'manual.restore') {
          var archived = result.archived === true;
          form.dataset.operation = archived ? 'manual.restore' : 'manual.archive';
          form.dataset.base = JSON.stringify({ id: result.id, revision: result.archiveRevision });
          form.dataset.commandId = id();
          button.textContent = archived ? '보관 해제' : '평가 보관';
          var archiveNote = form.querySelector('[data-ga-archive-note]');
          if (archiveNote) { archiveNote.textContent = archived ? '보관한 평가입니다. 교사의 제출·점수 조회는 유지되며 학생에게는 숨겨집니다.' : '보관을 해제했습니다. 기존 공개 설정에 따라 학생이 다시 볼 수 있습니다.'; }
          status(form, archived ? '평가를 보관했습니다. 작성 중인 점수 입력은 그대로 유지됩니다.' : '보관을 해제했습니다. 기존 공개 설정을 유지했습니다.', false);
        }
        else { location.reload(); }
      }); }).catch(function () {}); };
      if (op === 'report.publish' || op === 'report.revoke') {
        if (!window.OJP || typeof window.OJP.confirm !== 'function') { status(form, '공개 확인 창을 불러오지 못했습니다. 새로고침하세요.', true); return; }
        var scope = Object.keys(payload.fields || {}).filter(function (key) { return payload.fields[key]; }).join(', ');
        window.OJP.confirm({ title: op === 'report.revoke' ? '학생 공개 회수' : '승인한 보고서 판 학생 공개', message: op === 'report.revoke' ? '현재 학생의 공개본을 회수합니다. 초안과 승인 이력은 보존됩니다.' : '이 학생 본인에게 선택한 승인 자료만 공개합니다. 선택: ' + scope, confirmLabel: op === 'report.revoke' ? '공개 회수' : '학생 공개' }).then(function (accepted) { if (accepted) { proceed(); } });
      } else { proceed(); }
    });
  });
  root.addEventListener('click', function (event) {
    var target = event.target.closest('button'); if (!target) { return; } var form = target.closest('form'); if (!form) { return; }
    if (target.matches('[data-ga-add-criterion]')) { var row = form.querySelector('[data-ga-criterion]').cloneNode(true); renewIds(row); row.dataset.id = 'c' + id().replace(/[^a-z0-9]/gi, '').slice(-20); row.querySelectorAll('input[name="criterion-title"]').forEach(function (f) { f.value = ''; }); form.querySelector('[data-ga-criteria]').append(row); presentation(form); }
    if (target.matches('[data-ga-remove-criterion]')) { if (form.querySelectorAll('[data-ga-criterion]').length < 2) { status(form, '루브릭 항목은 하나 이상 필요합니다.', true); } else { target.closest('[data-ga-criterion]').remove(); } }
    if (target.matches('[data-ga-add-level]')) { var listNode = target.closest('[data-ga-criterion]').querySelector('[data-ga-level-list]'); var level = listNode.querySelector('[data-ga-level]').cloneNode(true); renewIds(level); level.dataset.id = 'l' + id().replace(/[^a-z0-9]/gi, '').slice(-20); level.querySelectorAll('input').forEach(function (f) { f.value = ''; }); listNode.append(level); }
    if (target.matches('[data-ga-remove-level]')) { var listNode = target.closest('[data-ga-level-list]'); if (listNode.children.length > 1) { target.closest('[data-ga-level]').remove(); } }
    if (target.matches('[data-ga-report-preview-bulk]')) { var payload; try { payload = collect(form); payload.targets = targets(form, payload); } catch (error) { status(form, error.message, true); return; } if (!payload.targets.length) { status(form, '현재 선택한 문서 종류에 맞는 학생 또는 그룹을 선택하세요.', true); return; } busy(target, function () { return request(form, 'report.bulk.preview', payload).then(function (result) { batchPreview(form, payload, result); }); }).catch(function () {}); }
    if (target.matches('[data-ga-add-criterion],[data-ga-remove-criterion],[data-ga-add-level],[data-ga-remove-level]')) { form.dataset.commandId = id(); }
  });
  root.querySelectorAll('[data-ga-csv-file]').forEach(function (input) { input.addEventListener('change', function () { var file = input.files[0]; if (!file) { return; } if (file.size > 1048576) { status(input.form, 'CSV는 1MB 이내로 준비하세요.', true); return; } file.text().then(function (text) { var field = input.form.querySelector('[data-ga-csv-text]'); field.value = text; field.dispatchEvent(new Event('input', { bubbles: true })); }); }); });
})();
