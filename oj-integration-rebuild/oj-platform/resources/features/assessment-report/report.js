/* D-016: shared bulk approval and per-student report printing for platform assessments.
 * Server forms stay authoritative; this script only counts targets, explains skips and prints sheets. */
(function () {
  'use strict';

  function boxes(root) {
    return Array.prototype.slice.call(root.querySelectorAll('input[data-report-pick]'));
  }

  function checked(list) {
    return list.filter(function (box) { return box.checked; });
  }

  function summary(targets, op, notes) {
    var ok = 0;
    var reasons = {};
    var skipAttribute = 'data-skip-' + op + (notes && op === 'publish' ? '-notes' : '');
    targets.forEach(function (box) {
      var reason = box.getAttribute(skipAttribute) || '';
      if (reason === '') { ok += 1; } else { reasons[reason] = (reasons[reason] || 0) + 1; }
    });
    var parts = Object.keys(reasons).map(function (reason) { return reason + ' ' + reasons[reason] + '명'; });
    var text = '대상 ' + ok + '명, 건너뜀 ' + (targets.length - ok) + '명' + (parts.length ? ' (' + parts.join(', ') + ')' : '') + '.';
    if (op === 'publish') {
      var withFeedback = targets.filter(function (box) {
        return !box.getAttribute(skipAttribute) && box.hasAttribute('data-feedback-approved');
      }).length;
      text += ' 피드백 승인 ' + withFeedback + '명은 피드백까지, 나머지 ' + (ok - withFeedback) + '명은 점수만 공개합니다.';
      if (notes) {
        var withNotes = targets.filter(function (box) {
          return !box.getAttribute(skipAttribute) && box.hasAttribute('data-note-approved');
        }).length;
        text += ' 특기사항은 승인된 ' + withNotes + '명만 함께 공개합니다.';
      }
    }
    return text;
  }

  /* D-017: the 결과 공개 side sheet states targets and skips for the chosen options before submitting. */
  function initPublishDialogs(root, all) {
    Array.prototype.forEach.call(root.querySelectorAll('dialog[data-publish-dialog]'), function (dialog) {
      var formId = dialog.getAttribute('data-publish-dialog');
      var text = dialog.querySelector('[data-publish-summary]');
      var notes = dialog.querySelector('input[data-publish-notes]');
      var picks = all.filter(function (box) { return box.getAttribute('form') === formId; });
      if (!text || !picks.length) { return; }
      function refresh() {
        var chosen = checked(picks);
        text.textContent = (chosen.length ? '선택한 학생 · ' : '목록의 학생 전체 · ')
          + summary(chosen.length ? chosen : picks, 'publish', Boolean(notes && notes.checked));
      }
      if (notes) { notes.addEventListener('change', refresh); }
      Array.prototype.forEach.call(root.querySelectorAll('[data-ojp-dialog-open="' + dialog.id + '"]'), function (opener) {
        opener.addEventListener('click', refresh);
      });
      refresh();
    });
  }

  function printSheets(root, sheets) {
    var title = root.getAttribute('data-report-title') || '학생별 보고서';
    if (!window.OJP || typeof window.OJP.printReports !== 'function') { throw new Error('print'); }
    window.OJP.printReports(sheets, { title: title });
  }

  function appendSheet(sheets, sheet, work, includeWork) {
    sheets.push(sheet);
    if (includeWork) {
      if (!work || !window.OJP || typeof window.OJP.reportStudentWork !== 'function') { throw new Error('student work'); }
      sheets.push(window.OJP.reportStudentWork(work));
    }
  }

  function readReports(url) {
    return fetch(url, { credentials: 'same-origin', headers: { Accept: 'application/json' } })
      .then(function (response) {
        if (!response.ok) { throw new Error('report'); }
        return response.json();
      });
  }

  function snapshots(targets) {
    return targets.map(function (box) {
      var token = box.getAttribute('data-report-snapshot');
      if (!token || !/^[a-f0-9]{64}$/.test(token)) { throw new Error('report snapshot'); }
      return box.value + ':' + token;
    }).join(',');
  }

  function collectInline(root, targets, includeWork) {
    var work = {};
    var source = root.getAttribute('data-report-work-source');
    var load = Promise.resolve();
    if (includeWork) {
      if (!source) { return Promise.reject(new Error('student work source')); }
      for (var i = 0; i < targets.length; i += 20) {
        (function (chunk) {
          load = load.then(function () {
            var url = source + (source.indexOf('?') === -1 ? '?' : '&') + 'students=' + encodeURIComponent(chunk.map(function (box) { return box.value; }).join(','));
            url += '&snapshots=' + encodeURIComponent(snapshots(chunk));
            return readReports(url).then(function (data) {
              chunk.forEach(function (box) {
                if (!data.snapshots || data.snapshots[box.value] !== box.getAttribute('data-report-snapshot')) { throw new Error('report changed'); }
                work[box.value] = data.work && data.work[box.value];
              });
            });
          });
        })(targets.slice(i, i + 20));
      }
    }
    return load.then(function () {
      var sheets = [];
      targets.forEach(function (box) {
        var template = root.querySelector('template[data-report-sheet="' + box.value + '"]');
        if (!template) { throw new Error('report sheet'); }
        appendSheet(sheets, template.innerHTML, work[box.value], includeWork);
      });
      return sheets;
    });
  }

  function collectRemote(root, targets, includeWork) {
    var source = root.getAttribute('data-report-source');
    var chunks = [];
    var chunkSize = includeWork ? 20 : 100;
    for (var i = 0; i < targets.length; i += chunkSize) { chunks.push(targets.slice(i, i + chunkSize)); }
    var sheets = [];
    return chunks.reduce(function (previous, chunk) {
      return previous.then(function () {
        var url = source + (source.indexOf('?') === -1 ? '?' : '&') + 'attempts=' + encodeURIComponent(chunk.map(function (box) { return box.value; }).join(','));
        if (includeWork) { url += '&include_work=1&snapshots=' + encodeURIComponent(snapshots(chunk)); }
        return readReports(url).then(function (data) {
          if (!Array.isArray(data.sheets)) { throw new Error('report sheets'); }
          if (includeWork && data.sheets.length !== chunk.length) { throw new Error('report changed'); }
          data.sheets.forEach(function (sheet, index) {
            if (includeWork && (!data.snapshots || data.snapshots[index] !== chunk[index].value + ':' + chunk[index].getAttribute('data-report-snapshot'))) { throw new Error('report changed'); }
            appendSheet(sheets, sheet, data.work && data.work[index], includeWork);
          });
        });
      });
    }, Promise.resolve()).then(function () { return sheets; });
  }

  function init(root) {
    var all = boxes(root);
    var count = root.querySelector('[data-bulk-count]');
    function update() {
      if (count) { count.textContent = '선택 ' + checked(all).length + '명 / 전체 ' + all.length + '명'; }
    }
    root.addEventListener('change', function (event) {
      if (event.target && event.target.matches && event.target.matches('input[data-report-pick]')) { update(); }
    });
    update();
    initPublishDialogs(root, all);

    Array.prototype.forEach.call(root.querySelectorAll('button[data-bulk-op]'), function (button) {
      button.addEventListener('click', function (event) {
        if (button.getAttribute('data-bulk-confirmed') === 'true') {
          button.removeAttribute('data-bulk-confirmed');
          return;
        }
        if (!window.OJP || typeof window.OJP.confirm !== 'function') { return; }
        event.preventDefault();
        var picked = checked(all);
        var targets = picked.length ? picked : all;
        var label = button.textContent.trim();
        window.OJP.confirm({
          title: label + (picked.length ? ' · 선택한 학생' : ' · 전체 학생'),
          message: summary(targets, button.getAttribute('data-bulk-op')),
          confirmLabel: label
        }).then(function (accepted) {
          if (!accepted) { return; }
          button.setAttribute('data-bulk-confirmed', 'true');
          button.click();
        });
      });
    });

    var print = root.querySelector('[data-report-print]');
    if (print) {
      print.addEventListener('click', function () {
        var picked = checked(all);
        var targets = picked.length ? picked : all.filter(function (box) { return box.hasAttribute('data-print-default'); });
        if (!targets.length) {
          if (window.OJP && window.OJP.toast) { window.OJP.toast('출력할 학생 보고서가 없습니다.', 'warning'); }
          return;
        }
        print.disabled = true;
        var option = root.querySelector('input[data-report-include-work]');
        var includeWork = Boolean(option && option.checked);
        (root.hasAttribute('data-report-source') ? collectRemote(root, targets, includeWork) : collectInline(root, targets, includeWork))
          .then(function (sheets) { printSheets(root, sheets); })
          .catch(function () {
            if (window.OJP && window.OJP.toast) { window.OJP.toast('보고서를 불러오지 못했습니다. 새로고침한 뒤 다시 시도하세요.', 'danger'); }
          })
          .then(function () { print.disabled = false; });
      });
    }
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll('[data-ojp-report]'), init);
    Array.prototype.forEach.call(document.querySelectorAll('[data-native-grade-form]'), function (form) {
      var key = 'ojp-class-grade:' + form.getAttribute('data-grade-key');
      var status = form.querySelector('[data-grade-local-status]');
      var confirm = form.querySelector('[data-grade-confirm]');
      var total = form.querySelector('[data-grade-total]');
      var fields = Array.prototype.slice.call(form.querySelectorAll('select[data-grade-level], textarea'));
      function refresh() {
        var sum = 0; var graded = 0;
        Array.prototype.forEach.call(form.querySelectorAll('select[data-grade-level]'), function (select) {
          var option = select.options[select.selectedIndex];
          if (select.value !== '') { sum += Number(option.getAttribute('data-score')); graded += 1; }
        });
        if (total) { total.textContent = '입력한 항목 ' + graded + ' / ' + form.querySelectorAll('select[data-grade-level]').length + '개 · 합계 ' + sum + '점 (서버 검증 전)'; }
      }
      try {
        var draft = JSON.parse(sessionStorage.getItem(key) || 'null');
        if (draft) {
          fields.forEach(function (field) { if (Object.prototype.hasOwnProperty.call(draft, field.name)) { field.value = draft[field.name]; } });
          if (confirm) { confirm.disabled = true; }
          if (status) { status.textContent = '이 학생의 저장 전 작성 내용을 복원했습니다. 서버에 저장한 뒤 확정하세요.'; }
        }
      } catch (_) { /* Storage availability does not block authoritative server forms. */ }
      form.addEventListener('input', function () {
        var draft = {}; fields.forEach(function (field) { draft[field.name] = field.value; });
        try { sessionStorage.setItem(key, JSON.stringify(draft)); } catch (_) { /* Server save remains available. */ }
        if (confirm) { confirm.disabled = true; }
        if (status) { status.textContent = '저장 전 작성 중 · 학생을 바꿔도 이 탭에서 작성 내용이 유지됩니다.'; }
        refresh();
      });
      refresh();
    });
  }

  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
})();
