(function () {
  'use strict';

  // Sends a large .ojbackup in pieces the server's upload limit accepts, then opens the preview.
  // Without JavaScript the same form uploads the whole file in one request.
  function format(bytes) {
    if (bytes >= 1073741824) { return (bytes / 1073741824).toFixed(2) + ' GiB'; }
    return (bytes / 1048576).toFixed(1) + ' MiB';
  }

  function setup(form) {
    var input = form.querySelector('input[type="file"][name="backup_file"]');
    var status = form.querySelector('[data-ojp-restore-status]');
    var progress = form.querySelector('[data-ojp-restore-progress]');
    var button = form.querySelector('button');
    var size = parseInt(form.getAttribute('data-chunk-bytes'), 10) || 1048576;
    if (!input || !window.fetch || !window.FormData || !window.Blob || !Blob.prototype.slice) { return; }
    var busy = false;

    function say(text) { if (status) { status.textContent = text; } }
    function field(name, value) {
      var hidden = form.querySelector('input[type="hidden"][name="' + name + '"]');
      if (!hidden) { hidden = document.createElement('input'); hidden.type = 'hidden'; hidden.name = name; form.appendChild(hidden); }
      hidden.value = value;
    }

    form.addEventListener('submit', function (event) {
      var file = input.files && input.files[0];
      if (!file) { return; }
      event.preventDefault();
      if (busy) { return; }
      if (!/\.ojbackup$/i.test(file.name)) { say('자료 백업에서 받은 암호화 .ojbackup 파일을 선택하세요.'); input.focus(); return; }
      busy = true; button.disabled = true; input.disabled = true;
      if (progress) { progress.hidden = false; progress.value = 0; }
      var uploadId = '';
      var offset = 0;

      function fail(message) {
        busy = false; button.disabled = false; input.disabled = false;
        if (progress) { progress.hidden = true; }
        say(message + ' 파일을 다시 선택해 처음부터 올려 주세요.');
      }

      function next() {
        var body = new FormData();
        Array.prototype.forEach.call(form.querySelectorAll('input[type="hidden"]'), function (hidden) {
          if (hidden.name !== 'step' && hidden.name !== 'upload_id') { body.append(hidden.name, hidden.value); }
        });
        body.append('step', 'upload');
        body.append('chunked', '1');
        body.append('upload_id', uploadId);
        body.append('offset', String(offset));
        body.append('total', String(file.size));
        body.append('piece', file.slice(offset, Math.min(file.size, offset + size)), 'piece');
        fetch(form.action, { method: 'POST', body: body, credentials: 'same-origin' })
          .then(function (response) {
            return response.json().catch(function () { return { error: '서버 응답을 읽지 못했습니다(HTTP ' + response.status + ').' }; });
          })
          .then(function (data) {
            if (!data || data.error) { fail((data && data.error) || '업로드에 실패했습니다.'); return; }
            uploadId = data.uploadId; offset = data.received;
            var percent = Math.floor(offset * 100 / file.size);
            if (progress) { progress.value = percent; }
            say(format(offset) + ' / ' + format(file.size) + ' 올림 (' + percent + '%)');
            if (!data.complete) { next(); return; }
            say('업로드를 마쳤습니다. 바뀔 내용을 계산하는 중입니다. 자료가 많으면 몇 분 걸릴 수 있습니다.');
            field('step', 'preview');
            field('upload_id', uploadId);
            input.removeAttribute('name');
            HTMLFormElement.prototype.submit.call(form);
          })
          .catch(function () { fail('네트워크 오류로 업로드가 중단되었습니다.'); });
      }
      next();
    });
  }

  function start() {
    Array.prototype.forEach.call(document.querySelectorAll('form[data-ojp-restore-upload]'), setup);
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', start); } else { start(); }
}());
