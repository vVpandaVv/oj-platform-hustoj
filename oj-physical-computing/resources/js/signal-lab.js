(function (global) {
  'use strict';
  var examples = [['adc-sampling-v1', '아날로그·샘플링'], ['tmp102-v1', 'I²C TMP102'], ['pwm-dac-v1', 'PWM·DAC 비교']];
  function number(value, low, high, integer) {
    if (!Number.isFinite(value) || value < low || value > high || integer && !Number.isInteger(value)) { throw Error('입력 범위를 확인하세요: ' + low + '~' + high); }
    return value;
  }
  function adc(volts, reference, bits) {
    number(volts, -20, 20); number(reference, 0.5, 5); number(bits, 2, 12, true);
    var levels = Math.pow(2, bits), lsb = reference / levels, code = Math.max(0, Math.min(levels - 1, Math.floor(volts / lsb)));
    return { volts: volts, code: code, lsb: lsb, reconstructed: code * lsb, error: code * lsb - volts,
      saturation: volts < 0 ? 'low' : volts >= reference ? 'high' : '', microbit: Math.round(code * 1023 / (levels - 1)) };
  }
  function waveform(o) {
    number(o.rate, 4, 128, true); number(o.frequency, 0.5, 32); number(o.offset, -1, 5); number(o.amplitude, 0, 5);
    if (!['sine', 'triangle', 'square'].includes(o.shape)) { throw Error('파형을 선택하세요.'); }
    function voltage(t) {
      var phase = (t * o.frequency) % 1;
      var signal = o.shape === 'square' ? (phase < 0.5 ? 1 : -1) : o.shape === 'triangle' ? 1 - 4 * Math.abs(phase - 0.5) : Math.sin(t * o.frequency * Math.PI * 2);
      return o.offset + o.amplitude * signal;
    }
    var samples = Array.from({ length: o.rate + 1 }, function (_, index) { return Object.assign({ atMs: index * 1000 / o.rate }, adc(voltage(index / o.rate), o.reference, o.bits)); });
    return { samples: samples, voltage: voltage, aliasRisk: o.rate <= 2 * o.frequency, aliasBasis: 'fundamental', harmonicLimited: o.shape !== 'sine' };
  }
  function encodeTemperature(celsius, extended) {
    number(celsius, -55, extended ? 150 : 127.9375);
    var bits = extended ? 13 : 12, count = Math.round(celsius * 16), unsigned = count < 0 ? Math.pow(2, bits) + count : count;
    var word = (unsigned << (extended ? 3 : 4)) | (extended ? 1 : 0);
    return [word >> 8, word & 255];
  }
  function decodeTemperature(bytes, extended, unsigned) {
    if (!Array.isArray(bytes) || bytes.length !== 2) { throw Error('온도 바이트 2개가 필요합니다.'); }
    bytes.forEach(function (value) { number(value, 0, 255, true); });
    var word = bytes[0] * 256 + bytes[1], bits = extended ? 13 : 12, count = word >> (extended ? 3 : 4);
    if (!unsigned && count >= Math.pow(2, bits - 1)) { count -= Math.pow(2, bits); }
    var celsius = count / 16;
    return { word: word, count: count, negative: Boolean(word & 32768), celsius: celsius, kelvin: celsius + 273.15, fahrenheit: celsius * 1.8 + 32,
      modeBit: word & 1, modeMismatch: Boolean(word & 1) !== Boolean(extended), reservedInvalid: Boolean(word & (extended ? 6 : 15)) };
  }
  function temperatureRead(o) {
    number(o.address, 72, 75, true); number(o.controller, 0, 127, true);
    if (!Array.isArray(o.bytes) || o.bytes.length !== 2) { throw Error('온도 바이트 2개가 필요합니다.'); }
    o.bytes.forEach(function (value) { number(value, 0, 255, true); });
    var trace = [], bus = global.OJPhysicalComputingI2cRegisters.create([{ address: o.address, registers: o.bytes.map(function (value, index) { return { register: index, value: value, writable: false }; }) }],
      function (address, operation, data, repeated) { trace.push({ address: address, operation: operation, data: data.slice(), repeated: Boolean(repeated) }); });
    try {
      var address = o.fault === 'address' ? (o.address + 1) & 127 : o.controller;
      bus.write(address, [0], true);
      if (o.fault === 'readonly') { bus.write(address, [0, 0], false); }
      var bytes = bus.read(address, 2, false);
      if (o.fault === 'swap') { bytes.reverse(); }
      if (o.fault === 'bitflip') { bytes[0] ^= 128; }
      return { trace: trace, bytes: bytes, decoded: decodeTemperature(bytes, o.fault === 'mode' ? !o.extended : o.extended, o.fault === 'unsigned') };
    } catch (error) { return { trace: trace, error: error.message }; }
  }
  function pwm(o) {
    number(o.duty, 0, 1023, true); number(o.reference, 0.5, 5); number(o.frequency, 1, 20000); number(o.bits, 2, 12, true);
    var ratio = o.duty / 1023, max = Math.pow(2, o.bits) - 1, code = Math.round(ratio * max);
    return { ratio: ratio, average: ratio * o.reference, dac: code / max * o.reference, code: code, periodMs: 1000 / o.frequency };
  }
  function node(tag, text, className) { var n = global.document.createElement(tag); if (text !== undefined) { n.textContent = text; } if (className) { n.className = className; } return n; }
  function command(label, action, icon) {
    var b = node('button', label, 'ojp-button ojp-button--secondary'); b.type = 'button'; b.title = label; b.setAttribute('aria-label', label); b.addEventListener('click', action);
    var source = global.document.querySelector('svg use[href*="lucide.svg"]');
    if (icon && source) {
      var href = new URL(source.getAttribute('href'), global.location.href); href.hash = icon;
      var svg = global.document.createElementNS('http://www.w3.org/2000/svg', 'svg'), use = global.document.createElementNS('http://www.w3.org/2000/svg', 'use');
      svg.setAttribute('viewBox', '0 0 24 24'); svg.setAttribute('aria-hidden', 'true'); svg.classList.add('ojphysical-signal-icon'); use.setAttribute('href', href.href); svg.append(use); b.prepend(svg);
    }
    return b;
  }
  function mount(parent, options) {
    options = options || {};
    var root = node('section', undefined, 'ojphysical-signal-lab'), bar = node('div', undefined, 'ojphysical-signal-bar'), body = node('div'), status = node('p', '', 'ojphysical-signal-status');
    var current = examples.some(function (pair) { return pair[0] === options.example; }) ? options.example : examples[0][0], disposed = false;
    var states = {}, redraw = function () {};
    root.setAttribute('data-mb-signal-lab', ''); root.setAttribute('aria-label', '신호·통신 분석 실습');
    status.setAttribute('role', 'status'); status.setAttribute('aria-live', 'polite');
    var picker = node('select', undefined, 'ojp-select'); picker.setAttribute('aria-label', '신호 실습');
    examples.forEach(function (pair) { var option = node('option', pair[1]); option.value = pair[0]; picker.append(option); }); picker.value = current;
    bar.append(node('h2', '신호·통신 분석 실습'), picker);
    if (options.link) { var link = node('a', '실습 바로열기', 'ojp-button ojp-button--secondary'); link.href = options.link(current); link.setAttribute('data-mb-signal-link', ''); bar.append(link); }
    if (options.close) { bar.append(command('분석 닫기', options.close, 'x')); }
    root.append(bar, body, status); parent.append(root);
    function select(label, key, pairs, state, onChange, fields) {
      var control = node('select', undefined, 'ojp-select'); pairs.forEach(function (pair) { var option = node('option', pair[1]); option.value = pair[0]; control.append(option); }); control.value = String(state[key]);
      control.addEventListener('change', function () { state[key] = control.value; onChange(); }); wrap(label, control, fields); return control;
    }
    function wrap(label, control, fields) { var field = node('label', undefined, 'ojp-field'); field.append(node('span', label), control); control.setAttribute('aria-label', label); fields.append(field); }
    function numeric(label, key, low, high, step, state, onChange, fields) {
      var control = node('input', undefined, 'ojp-input'); control.type = 'number'; control.min = low; control.max = high; control.step = step; control.value = state[key]; control.setAttribute('data-signal-field', key);
      control.addEventListener('input', function () {
        var previous = state[key];
        try { if (!control.value.trim()) { throw Error('값을 입력하세요.'); } number(Number(control.value), Number(control.min), Number(control.max), step === 1); state[key] = Number(control.value); onChange(); control.removeAttribute('aria-invalid'); }
        catch (error) { state[key] = previous; control.setAttribute('aria-invalid', 'true'); status.textContent = error.message; }
      }); wrap(label, control, fields); return control;
    }
    function output(label, container) { var n = node('output'); n.setAttribute('aria-label', label); container.append(n); return n; }
    function rows(headers, container) {
      var wrap = node('div', undefined, 'ojp-table-wrap'), table = node('table', undefined, 'ojp-table'), head = node('thead'), row = node('tr'), body = node('tbody');
      headers.forEach(function (h) { var th = node('th', h); th.scope = 'col'; row.append(th); }); head.append(row); table.append(head, body); wrap.append(table); container.append(wrap); return body;
    }
    function row(body, values) { var r = node('tr'); values.forEach(function (v) { r.append(node('td', String(v))); }); body.append(r); }
    function chart(label) { var canvas = node('canvas'); canvas.width = 960; canvas.height = 280; canvas.setAttribute('role', 'img'); canvas.setAttribute('aria-label', label); body.append(canvas); return canvas; }
    function plot(canvas, series, low, high, duration) {
      if (!canvas.getContext) { return; } var context = canvas.getContext('2d'); if (!context) { return; }
      var style = global.getComputedStyle(root), ink = style.getPropertyValue('--ojp-color-ink').trim() || '#222222', line = style.getPropertyValue('--ojp-color-line').trim() || '#888888';
      var width = Math.max(240, canvas.clientWidth || 960), height = 240, ratio = Math.min(2, global.devicePixelRatio || 1);
      canvas.width = Math.round(width * ratio); canvas.height = Math.round(height * ratio); context.setTransform(ratio, 0, 0, ratio, 0, 0);
      context.clearRect(0, 0, width, height); context.font = '12px sans-serif'; context.fillStyle = ink;
      function x(t) { return 54 + t / duration * (width - 74); } function y(v) { return 200 - (v - low) / (high - low) * 165; }
      context.strokeStyle = line; context.lineWidth = 1;
      for (var i = 0; i <= 4; i++) { var volts = low + (high - low) * i / 4; context.beginPath(); context.moveTo(54, y(volts)); context.lineTo(width - 20, y(volts)); context.stroke(); context.fillText(volts.toFixed(2), 4, y(volts) + 4); }
      context.fillText('V', 4, 20); context.fillText('0 ms', 54, 228); context.fillText(duration.toFixed(2) + ' ms', width - 110, 228);
      series.forEach(function (s) { context.strokeStyle = s.color; context.lineWidth = 2; context.setLineDash(s.dash || []); context.beginPath(); s.points.forEach(function (p, index) { if (!index) { context.moveTo(x(p[0]), y(p[1])); } else { context.lineTo(x(p[0]), y(p[1])); } }); context.stroke(); }); context.setLineDash([]);
    }
    function render() {
      body.replaceChildren(); status.textContent = ''; var link = root.querySelector('[data-mb-signal-link]'); if (link) { link.href = options.link(current); }
      root.setAttribute('data-signal-example', current);
      var fields = node('div', undefined, 'ojphysical-signal-fields'); body.append(fields);
      if (current === 'adc-sampling-v1') {
        var a = states.adc || (states.adc = { shape: 'sine', frequency: 4, rate: 16, offset: 1.65, amplitude: 1.9, reference: 3.3, bits: 10, sample: 0 }), model;
        select('입력 파형', 'shape', [['sine', '정현파'], ['triangle', '삼각파'], ['square', '사각파']], a, updateAdc, fields);
        numeric('신호 주파수 (Hz)', 'frequency', 0.5, 32, 0.5, a, updateAdc, fields);
        numeric('샘플링 (Hz)', 'rate', 4, 128, 1, a, updateAdc, fields);
        numeric('오프셋 (V)', 'offset', -1, 5, 0.05, a, updateAdc, fields);
        numeric('진폭 (V)', 'amplitude', 0, 5, 0.05, a, updateAdc, fields);
        numeric('기준전압 (V)', 'reference', 0.5, 5, 0.1, a, updateAdc, fields);
        numeric('분해능 (bit)', 'bits', 2, 12, 1, a, updateAdc, fields);
        body.append(node('p', '개념 모델 · Arduino UNO R3/R4 펌웨어 전체 실행 아님. 기준전압 0.5~5V는 계산 조건이며 micro:bit 핀의 허용 전압이 아닙니다.', 'ojphysical-signal-status'));
        var summary = output('ADC 관측값', body), canvas = chart('아날로그 입력과 양자화 샘플·홀드 전압'), legend = node('p', '입력 전압(실선) · 양자화 전압(점선)', 'ojphysical-signal-legend'); body.append(legend);
        var sampleTools = node('div', undefined, 'ojphysical-signal-fields'), selected = output('선택 샘플', body); body.append(sampleTools);
        var sampleInput = numeric('샘플 번호', 'sample', 0, a.rate, 1, a, updateSelection, sampleTools);
        if (options.applyAnalog) { sampleTools.append(command('선택 샘플을 입력 핀에 적용', function () { if (root.querySelector('[aria-invalid="true"]')) { status.textContent = '잘못된 입력을 먼저 수정하세요.'; return; } options.applyAnalog(model.samples[a.sample].microbit); status.textContent = '선택 샘플을 0~1023으로 정규화해 전달했습니다. 프로그램은 재시작하지 않습니다.'; }, 'send')); }
        var details = node('details'); details.append(node('summary', '샘플 관측표')); body.append(details); var table = rows(['ms', '입력 V', '코드', '복원 V', '오차 V', '포화'], details);
        function updateSelection() { var s = model.samples[a.sample]; selected.textContent = s.atMs.toFixed(2) + ' ms · ' + s.volts.toFixed(4) + ' V → ' + s.code + ' → ' + s.reconstructed.toFixed(4) + ' V · 오차 ' + s.error.toFixed(4) + ' V'; }
        function updateAdc() {
          model = waveform(a); a.sample = Math.min(a.sample, a.rate); sampleInput.max = a.rate; sampleInput.value = a.sample; sampleInput.removeAttribute('aria-invalid');
          summary.textContent = Math.pow(2, a.bits) + '단계 · LSB ' + model.samples[0].lsb.toFixed(6) + ' V · 포화 ' + model.samples.filter(function (s) { return s.saturation; }).length + '/' + model.samples.length;
          var continuous = Array.from({ length: 1025 }, function (_, i) { return [i * 1000 / 1024, model.voltage(i / 1024)]; }), held = [];
          model.samples.forEach(function (s, i) { if (i) { held.push([s.atMs, model.samples[i - 1].reconstructed]); } held.push([s.atMs, s.reconstructed]); });
          redraw = function () { plot(canvas, [{ points: continuous, color: '#16807a' }, { points: held, color: '#cb5374', dash: [6, 4] }], Math.min(-0.1, a.offset - a.amplitude), Math.max(a.reference, a.offset + a.amplitude) + 0.1, 1000); }; redraw();
          table.replaceChildren(); model.samples.forEach(function (s) { row(table, [s.atMs.toFixed(2), s.volts.toFixed(4), s.code, s.reconstructed.toFixed(4), s.error.toFixed(4), s.saturation === 'high' ? '상한' : s.saturation === 'low' ? '하한' : '없음']); });
          status.textContent = (model.aliasRisk ? '기본 주파수 위험: 샘플링이 기본 주파수의 2배 이하입니다. 앨리어싱·위상 손실에 주의하세요.' : '기본 주파수 기준 2배 초과 · 앨리어싱이 없다는 보장은 아닙니다.') + (model.harmonicLimited ? ' 삼각파·사각파의 고조파는 이 위험 판정에 포함하지 않습니다.' : '') + ' 이상적 균일 ADC: floor(Vin / Vref × 2^N), 범위 밖은 끝 코드로 제한'; updateSelection();
        }
        updateAdc();
      } else if (current === 'tmp102-v1') {
        var t = states.tmp || (states.tmp = { temperature: -25, mode: 'normal', address: 72, controller: 72, fault: 'none', msb: 231, lsb: 0 });
        body.append(node('p', '개념 모델 · 온도 레지스터 0x00의 두 바이트 판독용입니다. 내부 바이트 인덱스 0/1은 실제 워드 레지스터 주소가 아니며 구성 레지스터 0x01·초기화·R3/R4 펌웨어 전체 실행은 구현하지 않습니다.', 'ojphysical-signal-status'));
        var byteControls = [];
        function regenerate() { var bytes = encodeTemperature(t.temperature, t.mode === 'extended'); t.msb = bytes[0]; t.lsb = bytes[1]; byteControls.forEach(function (control, i) { control.value = bytes[i]; }); status.textContent = '온도 바이트 준비됨 · 읽기를 실행하세요.'; }
        var temperature = numeric('센서 온도 (°C)', 'temperature', -55, t.mode === 'extended' ? 150 : 127.9375, 0.0625, t, regenerate, fields);
        select('EM 데이터 형식', 'mode', [['normal', '일반 12비트'], ['extended', '확장 13비트']], t, function () { temperature.max = t.mode === 'extended' ? 150 : 127.9375; t.temperature = Math.min(t.temperature, Number(temperature.max)); temperature.value = t.temperature; regenerate(); }, fields);
        numeric('장치 7비트 주소', 'address', 72, 75, 1, t, function () { status.textContent = '주소 변경됨 · 읽기를 실행하세요.'; }, fields);
        numeric('호스트 7비트 주소', 'controller', 0, 127, 1, t, function () { status.textContent = '호스트 주소 변경됨 · 읽기를 실행하세요.'; }, fields);
        byteControls.push(numeric('원시 MSB (0~255)', 'msb', 0, 255, 1, t, function () { status.textContent = '원시 바이트 변경됨 · 읽기를 실행하세요.'; }, fields));
        byteControls.push(numeric('원시 LSB (0~255)', 'lsb', 0, 255, 1, t, function () { status.textContent = '원시 바이트 변경됨 · 읽기를 실행하세요.'; }, fields));
        var faults = select('오류 주입', 'fault', [['none', '없음'], ['address', '잘못된 주소'], ['swap', '수신 바이트 교환'], ['unsigned', '부호 무시'], ['mode', '12/13비트 오해석'], ['bitflip', '수신 부호 비트 반전'], ['readonly', '읽기 전용 쓰기']], t, function () { status.textContent = '오류 선택됨 · 읽기를 실행하세요.'; }, fields);
        var tools = node('div', undefined, 'ojphysical-signal-bar'), source = output('전송 주소·바이트', body), result = output('TMP102 해석 결과', body); body.append(tools);
        tools.append(command('온도 읽기', read, 'eye'), command('복구 후 읽기', function () { t.fault = 'none'; t.controller = t.address; faults.value = 'none'; regenerate(); fields.querySelectorAll('[data-signal-field]').forEach(function (n) { n.value = t[n.getAttribute('data-signal-field')]; n.removeAttribute('aria-invalid'); }); read(); }, 'refresh-cw'));
        var trace = rows(['순서', '주소 (7bit)', '동작', '버스 바이트', 'repeated'], body);
        function hex(n) { return '0x' + n.toString(16).toUpperCase().padStart(2, '0'); }
        function read() {
          if (root.querySelector('[aria-invalid="true"]')) { status.textContent = '잘못된 입력을 먼저 수정하세요.'; return; }
          var r = temperatureRead({ address: t.address, controller: t.controller, bytes: [t.msb, t.lsb], extended: t.mode === 'extended', fault: t.fault });
          source.textContent = '장치 ' + hex(t.address) + ' · 호스트 ' + hex(t.controller) + ' · 주소 바이트 W/R ' + hex(t.controller * 2) + '/' + hex(t.controller * 2 + 1) + ' · 원시 ' + hex(t.msb) + ' ' + hex(t.lsb);
          trace.replaceChildren(); r.trace.forEach(function (event, i) { row(trace, [i + 1, hex(event.address), event.operation, event.data.map(hex).join(' '), String(event.repeated)]); });
          if (r.error) { result.textContent = '읽기 실패 · 결과 없음'; status.textContent = /address/.test(r.error) ? '모델 오류: 선언되지 않은 주소입니다. 호스트 주소를 맞추거나 복구하세요.' : '모델 오류: 읽기 전용 온도 바이트에는 쓸 수 없습니다. 복구하세요.'; }
          else { var d = r.decoded; result.textContent = '수신 ' + r.bytes.map(hex).join(' ') + ' · 부호 비트 ' + (d.negative ? 1 : 0) + ' · 정수 ' + d.count + ' × 0.0625 = ' + d.celsius.toFixed(4) + ' °C · ' + d.kelvin.toFixed(4) + ' K · ' + d.fahrenheit.toFixed(4) + ' °F'; status.textContent = (d.modeMismatch ? 'EM 표시 비트와 해석 형식 불일치 · ' : '') + (d.reservedInvalid ? '예약 비트 비정상 · ' : '') + (t.fault === 'none' ? '읽기 완료' : '오류 주입 결과 · 버스 기록과 수신 해석을 비교하세요.'); }
        }
        redraw = function () {}; read();
      } else {
        var p = states.pwm || (states.pwm = { duty: 512, reference: 3.3, frequency: 1000, bits: 8 });
        body.append(node('p', '개념 모델 · R3/R4 펌웨어 전체 실행이나 실제 DAC가 아닙니다. HIGH 전압은 계산 조건이며 micro:bit 핀 허용 전압이 아닙니다.', 'ojphysical-signal-status'));
        numeric('PWM 코드 (0~1023)', 'duty', 0, 1023, 1, p, updatePwm, fields); numeric('상태 HIGH (V)', 'reference', 0.5, 5, 0.1, p, updatePwm, fields);
        numeric('PWM 주파수 (Hz)', 'frequency', 1, 20000, 1, p, updatePwm, fields); numeric('비교 DAC 분해능 (bit)', 'bits', 2, 12, 1, p, updatePwm, fields);
        var values = output('PWM·DAC 관측값', body), pwmCanvas = chart('PWM 순간 전압과 이상적 시간평균·DAC 전압'); body.append(node('p', 'PWM(실선) · 시간평균(긴 점선) · 이상 DAC(짧은 점선)', 'ojphysical-signal-legend'));
        function updatePwm() {
          var r = pwm(p), duration = r.periodMs * 4, points = [[0, p.duty ? p.reference : 0]];
          for (var i = 0; i < 4; i++) { var start = i * r.periodMs, edge = start + r.ratio * r.periodMs, end = start + r.periodMs; if (p.duty > 0 && p.duty < 1023) { points.push([edge, p.reference], [edge, 0], [end, 0], [end, p.reference]); } else { points.push([end, p.duty ? p.reference : 0]); } }
          values.textContent = (r.ratio * 100).toFixed(3) + '% · 주기 ' + r.periodMs.toFixed(4) + ' ms · PWM 평균 ' + r.average.toFixed(5) + ' V · DAC 코드 ' + r.code + ' → ' + r.dac.toFixed(5) + ' V';
          redraw = function () { plot(pwmCanvas, [{ points: points, color: '#16807a' }, { points: [[0, r.average], [duration, r.average]], color: '#cb5374', dash: [10, 5] }, { points: [[0, r.dac], [duration, r.dac]], color: '#967323', dash: [2, 3] }], -0.1, p.reference + 0.2, duration); }; redraw(); status.textContent = '이상적 계산 모델 · PWM은 두 전압 상태이며 시간평균은 일정 전압 출력과 다릅니다.';
        }
        updatePwm();
      }
    }
    picker.addEventListener('change', function () { current = picker.value; render(); if (options.onExample) { options.onExample(current); } });
    var observer = global.MutationObserver ? new global.MutationObserver(function () { if (!disposed) { redraw(); } }) : null;
    if (observer) { observer.observe(global.document.documentElement, { attributes: true, attributeFilter: ['class', 'data-theme', 'style'] }); }
    var resize = global.ResizeObserver ? new global.ResizeObserver(function () { if (!disposed) { redraw(); } }) : null;
    if (resize) { resize.observe(root); }
    var media = global.matchMedia ? global.matchMedia('(prefers-color-scheme: dark)') : null;
    function repaint() { if (!disposed) { redraw(); } } if (media && media.addEventListener) { media.addEventListener('change', repaint); }
    render();
    return { root: root, dispose: function () { disposed = true; if (observer) { observer.disconnect(); } if (resize) { resize.disconnect(); } if (media && media.removeEventListener) { media.removeEventListener('change', repaint); } root.remove(); } };
  }
  var api = { examples: examples, adc: adc, waveform: waveform, encodeTemperature: encodeTemperature, decodeTemperature: decodeTemperature, temperatureRead: temperatureRead, pwm: pwm, mount: mount };
  if (typeof module === 'object' && module.exports) { global.OJPhysicalComputingI2cRegisters = require('./i2c-registers.js'); module.exports = api; }
  global.OJPhysicalComputingSignalLab = api;
}(typeof window !== 'undefined' ? window : globalThis));
