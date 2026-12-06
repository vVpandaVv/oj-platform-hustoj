(function () {
  'use strict';
  var root = document.documentElement, config = {}, entry = document.querySelector('[data-ojp-platform-theme]');
  try { config = JSON.parse(entry ? entry.textContent : '{}'); } catch (error) {}
  var presets = config.presets || {}, current = config.current || { preset: 'violet', accent: '#5650d8', scheme: 'auto' };
  var media = window.matchMedia('(prefers-color-scheme:dark)');
  function normalized(value) {
    var preset = value.preset, scheme = value.scheme, color = preset === 'custom' ? value.accent : (presets[preset] || [])[1];
    if (!/^(auto|light|dark)$/.test(scheme) || !/^#[0-9a-f]{6}$/i.test(color || '')) { return null; }
    return { preset: preset, accent: color.toLowerCase(), scheme: scheme };
  }
  function mix(a, b, ratio) {
    var result = '#'; for (var i = 0; i < 3; i++) { result += Math.round(parseInt(a.slice(1 + i * 2, 3 + i * 2), 16) * (1 - ratio) + parseInt(b.slice(1 + i * 2, 3 + i * 2), 16) * ratio).toString(16).padStart(2, '0'); } return result;
  }
  function luminance(color) { return [.2126, .7152, .0722].reduce(function (sum, weight, i) { var v = parseInt(color.slice(1 + i * 2, 3 + i * 2), 16) / 255; return sum + weight * (v <= .04045 ? v / 12.92 : Math.pow((v + .055) / 1.055, 2.4)); }, 0); }
  function contrast(a, b) { var x = luminance(a), y = luminance(b); return (Math.max(x, y) + .05) / (Math.min(x, y) + .05); }
  function colors(accent, dark) {
    var design = window.OJP && window.OJP.designTokens;
    if (!design) { throw new Error('플랫폼 공통 디자인 자산을 먼저 불러오세요.'); }
    var roles = dark ? design.dark : design.light, base = roles['--ojp-color-surface'];
    var canonical = accent.toLowerCase() === design.light['--ojp-color-primary'].toLowerCase();
    var primary = canonical ? roles['--ojp-color-primary'] : accent;
    for (var i = 0; i < 40 && contrast(primary, base) < 4.5; i++) { primary = mix(primary, dark ? '#ffffff' : '#000000', .08); }
    var accentBackground = canonical ? roles['--ojp-color-accent-bg'] : mix(base, primary, dark ? .18 : .08), link = primary;
    var linkSurfaces = ['app','navigation','surface','elevated','subtle'].map(function(name){return roles['--ojp-color-'+name];}).concat(dark ? ['#151719','#1c1c1e','#232325','#2c2c2e'] : ['#ffffff','#f5f5f7'],[accentBackground]);
    for (var j = 0; j < 40 && Math.min.apply(null, linkSurfaces.map(function (surface) { return contrast(link, surface); })) < 4.5; j++) { link = mix(link, dark ? '#ffffff' : '#000000', .08); }
    var preferredOn=roles['--ojp-color-on-accent'],on=contrast(primary,preferredOn)>=4.5?preferredOn:contrast(primary,'#ffffff')>=contrast(primary,'#000000')?'#ffffff':'#000000';
    return { '--ojp-color-primary': primary, '--ojp-color-primary-hover': mix(primary, dark ? '#ffffff' : '#000000', .12), '--ojp-color-on-accent': on, '--ojp-color-accent-bg': accentBackground, '--ojp-color-link': link, '--ojp-color-focus': primary };
  }
  function declarations(value) { return Object.keys(value).map(function (key) { return key + ':' + value[key] + ';'; }).join(''); }
  function css(value) { var light = declarations(colors(value.accent, false)), dark = declarations(colors(value.accent, true)), d = 'html:root[data-ojp-scheme="dark"]:not(:has([data-ojp-light-only]))', a = 'html:root[data-ojp-scheme="auto"]:not(:has([data-ojp-light-only]))'; return 'html:root,html:root body{' + light + '}' + d + ',' + d + ' body{' + dark + '}@media(prefers-color-scheme:dark){' + a + ',' + a + ' body{' + dark + '}}'; }
  function get() { var scheme = root.getAttribute('data-ojp-scheme') || 'auto'; return { scheme: scheme, resolvedScheme: scheme === 'dark' || scheme === 'auto' && media.matches ? 'dark' : 'light', preset: current.preset, accent: current.accent }; }
  function tokens() { var style = getComputedStyle(root), out = {}; for (var i = 0; i < style.length; i++) { var name = style[i]; if (/^--ojp-(color-|font-|radius|control-|space-|text-)/.test(name)) { out[name] = style.getPropertyValue(name).trim(); } } return out; }
  function notify() { document.dispatchEvent(new CustomEvent('ojp:theme-change', { bubbles: true, detail: get() })); }
  function preview(value) {
    var next = normalized(value); if (!next) { throw new TypeError('유효한 플랫폼 테마를 선택하세요.'); }
    var style = document.getElementById('ojp-platform-theme'); if (!style) { style = document.createElement('style'); style.id = 'ojp-platform-theme'; document.head.append(style); }
    current = next; style.textContent = css(next); root.setAttribute('data-ojp-scheme', next.scheme); notify(); return get();
  }
  function setScheme(value) {
    if (!/^(auto|light|dark)$/.test(value)) { throw new TypeError('화면 모드를 확인하세요.'); }
    root.setAttribute('data-ojp-scheme', value);
    try { if (value === 'auto') { localStorage.removeItem('ojp-color-scheme'); } else { localStorage.setItem('ojp-color-scheme', value); } } catch (error) {}
    document.querySelectorAll('[data-ojp-scheme-choice]').forEach(function (button) { button.setAttribute('aria-pressed', String(button.dataset.ojpSchemeChoice === value)); }); notify();
  }
  window.OJP = window.OJP || {}; window.OJP.theme = { get: get, tokens: tokens, setScheme: setScheme, preview: preview, notify: notify };
  new MutationObserver(notify).observe(root, { attributes: true, attributeFilter: ['data-ojp-scheme', 'style'] });
  if (media.addEventListener) { media.addEventListener('change', notify); }
  function initialize() {
    document.querySelectorAll('[data-ojp-site-theme]').forEach(function (form) {
      var preset = form.querySelector('[name=theme_preset]'), accent = form.querySelector('[name=theme_accent]'), scheme = form.querySelector('[name=theme_scheme]'), picker = form.querySelector('[data-theme-picker]'), status = form.querySelector('[data-theme-status]');
      var original = { preset: preset.value, accent: accent.value, scheme: scheme.value }, oldScheme = root.getAttribute('data-ojp-scheme') || 'auto';
      function update(event) {
        if (event && event.target === picker) { preset.value = 'custom'; accent.value = picker.value; }
        else if (event && event.target === accent) { preset.value = 'custom'; }
        else if (preset.value !== 'custom') { accent.value = presets[preset.value][1]; }
        var value = normalized({ preset: preset.value, accent: accent.value, scheme: scheme.value }); accent.setAttribute('aria-invalid', String(!value));
        if (!value) { status.textContent = '#으로 시작하는 여섯 자리 색상을 입력하세요.'; return; }
        picker.value = value.accent; preview(value); status.textContent = '새 테마 미리보기 · 저장하면 전체 플러그인에 적용됩니다.';
      }
      form.addEventListener('input', update); form.addEventListener('change', update);
      form.querySelector('[data-theme-reset]').addEventListener('click', function () { preset.value = original.preset; accent.value = original.accent; scheme.value = original.scheme; picker.value = original.accent; accent.removeAttribute('aria-invalid'); preview(original); root.setAttribute('data-ojp-scheme', oldScheme); status.textContent = '저장된 테마로 미리보기를 되돌렸습니다.'; });
    }); notify();
  }
  if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', initialize); } else { initialize(); }
}());
