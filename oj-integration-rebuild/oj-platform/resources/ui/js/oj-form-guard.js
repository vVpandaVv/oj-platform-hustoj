/* Explicit native POST guard. Product-owned drafts and AJAX saves remain product-owned. */
(function () {
  'use strict';
  var OJP = window.OJP = window.OJP || {};
  var watched = new WeakMap();
  var active = new Set();
  var securityName = /^(?:_wpnonce|_wp_http_referer|_ajax_nonce|_oj_nonce|_nonce|nonce|csrf|csrf_token|_token)$/i;

  function watch(form, options) {
    if (!(form instanceof HTMLFormElement)) { throw new TypeError('저장할 폼이 필요합니다.'); }
    if (watched.has(form)) { return watched.get(form); }
    options = options || {};
    var ignored = new Set(options.ignoreNames || []);
    var status = options.statusElement || form.querySelector('[data-ojp-form-status]');
    var baseline, reading = false, pending = false, leaving = false, destroyed = false;
    var locked = [], confirmation = null;
    var originalStatus = status ? status.textContent : '';

    function snapshot() {
      reading = true;
      try {
        return JSON.stringify(Array.from(new FormData(form).entries()).filter(function (entry) {
          return !securityName.test(entry[0]) && !ignored.has(entry[0]);
        }).map(function (entry) {
          var value = entry[1];
          return [entry[0], typeof value === 'string' ? value : {
            name:value.name, size:value.size, type:value.type, lastModified:value.name ? value.lastModified : 0
          }];
        }));
      } finally { reading = false; }
    }
    function isDirty() { return !destroyed && snapshot() !== baseline; }
    function announce(text) {
      if (status) { status.textContent = text; status.setAttribute('role', 'status'); }
    }
    function refresh() {
      if (!pending) { announce(isDirty() ? '저장하지 않은 변경 사항이 있습니다.' : originalStatus); }
      form.toggleAttribute('data-ojp-form-dirty', isDirty());
      return isDirty();
    }
    function restore() {
      locked.forEach(function (item) { item.element.disabled = item.disabled; });
      locked = []; pending = false; leaving = false;
      form.removeAttribute('aria-busy'); form.removeAttribute('data-ojp-form-pending');
      refresh();
    }
    function onSubmit(event) {
      if (event.defaultPrevented) { return; }
      if (pending) { event.preventDefault(); return; }
      pending = true;
      form.setAttribute('aria-busy', 'true');
      form.setAttribute('data-ojp-form-pending', 'true');
      announce('저장 요청을 보내는 중입니다. 결과 화면을 기다려 주세요.');
      // A later handler may cancel this native submission to perform an AJAX action.
      window.setTimeout(function () { if (event.defaultPrevented) { restore(); } }, 0);
    }
    function onFormData() {
      if (reading || !pending) { return; }
      // The browser has already constructed the successful entry list, including
      // the clicked submitter and CSRF fields. Only now may submit controls lock.
      Array.from(form.elements).forEach(function (element) {
        if (!element.matches('button,input:not([type="hidden"]),select,textarea')) { return; }
        locked.push({element:element, disabled:element.disabled});
        element.disabled = true;
      });
    }
    function onClick(event) {
      if (pending && event.target.closest('button,input[type="submit"],input[type="image"]')) {
        event.preventDefault(); event.stopImmediatePropagation();
      }
    }
    function confirmLeave() {
      if (!isDirty()) { return Promise.resolve(true); }
      if (pending) { return Promise.resolve(false); }
      if (confirmation) { return confirmation; }
      if (typeof OJP.confirm !== 'function') { return Promise.resolve(false); }
      confirmation = Promise.resolve(OJP.confirm({
        title:'변경 사항을 저장하지 않고 이동할까요?',
        message:'현재 입력한 변경 사항은 저장되지 않습니다.',
        confirmLabel:'저장하지 않고 이동', cancelLabel:'계속 작성', destructive:true
      })).then(function (accepted) { return accepted === true; }).finally(function () { confirmation = null; });
      return confirmation;
    }
    function navigate(url) {
      return confirmLeave().then(function (accepted) {
        if (accepted) { leaving = true; window.location.assign(url); }
        return accepted;
      });
    }
    function markSaved() { baseline = snapshot(); restore(); }
    function needsPrompt() { return !pending && !leaving && isDirty(); }
    function onPageShow() { restore(); }
    function destroy() {
      restore(); destroyed = true; active.delete(api); watched.delete(form);
      form.removeEventListener('input', refresh); form.removeEventListener('change', refresh);
      form.removeEventListener('submit', onSubmit); form.removeEventListener('formdata', onFormData);
      form.removeEventListener('click', onClick, true); window.removeEventListener('pageshow', onPageShow);
    }
    var api = {isDirty:isDirty, refresh:refresh, markSaved:markSaved, confirmLeave:confirmLeave,
      navigate:navigate, destroy:destroy, needsPrompt:needsPrompt};
    baseline = snapshot();
    form.addEventListener('input', refresh); form.addEventListener('change', refresh);
    form.addEventListener('submit', onSubmit); form.addEventListener('formdata', onFormData);
    form.addEventListener('click', onClick, true); window.addEventListener('pageshow', onPageShow);
    watched.set(form, api); active.add(api); refresh();
    return api;
  }
  window.addEventListener('beforeunload', function (event) {
    if (Array.from(active).some(function (guard) { return guard.needsPrompt(); })) {
      event.preventDefault(); event.returnValue = '';
    }
  });
  function mount(root) {
    (root || document).querySelectorAll('form[data-ojp-native-form]').forEach(function (form) { watch(form); });
  }
  OJP.formGuard = Object.freeze({watch:watch, mount:mount});
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', function () { mount(); }); }
  else { mount(); }
  document.dispatchEvent(new CustomEvent('ojp:ui-ready', {detail:{formGuard:OJP.formGuard}}));
}());
