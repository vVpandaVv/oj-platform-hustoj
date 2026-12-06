const test = require('node:test');
const assert = require('node:assert/strict');
const fs = require('node:fs');
const vm = require('node:vm');
const path = require('node:path');
const { parseHTML } = require('linkedom');
const lab = require('../js/signal-lab.js');
const registers = require('../js/i2c-registers.js');
const routes = require('../js/physical-computing.js');

test('ADC uses 2^N bins, lower-edge reconstruction, clipping and finite limits', () => {
  assert.deepEqual([lab.adc(0, 3.3, 10).code, lab.adc(1.65, 3.3, 10).code, lab.adc(3.3, 3.3, 10).code], [0, 512, 1023]);
  assert.equal(lab.adc(-0.1, 3.3, 10).saturation, 'low');
  assert.equal(lab.adc(3.3, 3.3, 10).saturation, 'high');
  for (const bits of [2, 8, 10, 12]) for (let i = 0; i < 1000; i++) {
    const sample = lab.adc(i / 1000 * 3.3, 3.3, bits);
    assert.ok(sample.error <= 1e-12 && sample.error > -sample.lsb - 1e-12);
    assert.ok(Number.isInteger(sample.microbit) && sample.microbit >= 0 && sample.microbit <= 1023);
  }
  for (const bad of [NaN, Infinity, -Infinity]) assert.throws(() => lab.adc(bad, 3.3, 10));
  assert.throws(() => lab.adc(1, 0, 10)); assert.throws(() => lab.adc(1, 3.3, 2.5));
});

test('waveforms are bounded snapshots with alias warning and defined time origin', () => {
  for (const shape of ['sine', 'triangle', 'square']) {
    const model = lab.waveform({ shape, frequency: 8, rate: 16, offset: 1.65, amplitude: 2, reference: 3.3, bits: 8 });
    assert.equal(model.samples.length, 17); assert.equal(model.samples[0].atMs, 0); assert.equal(model.samples.at(-1).atMs, 1000);
    assert.equal(model.aliasRisk, true);
    assert.equal(model.aliasBasis, 'fundamental'); assert.equal(model.harmonicLimited, shape !== 'sine');
  }
  assert.equal(lab.waveform({ shape: 'sine', frequency: 2, rate: 128, offset: 1, amplitude: 1, reference: 3.3, bits: 10 }).samples.length, 129);
  assert.throws(() => lab.waveform({ shape: 'sine', frequency: 1, rate: 1000000 }));
});

test('TMP102 normal/extended signed bytes, EM bit, extrema and unit conversion', () => {
  for (const [temperature, extended, bytes] of [[25, false, [0x19, 0]], [-25, false, [0xe7, 0]], [-0.0625, false, [0xff, 0xf0]], [0, true, [0, 1]], [150, true, [0x4b, 1]], [-25, true, [0xf3, 0x81]]]) {
    assert.deepEqual(lab.encodeTemperature(temperature, extended), bytes);
    const decoded = lab.decodeTemperature(bytes, extended);
    assert.equal(decoded.celsius, temperature); assert.equal(decoded.modeMismatch, false); assert.equal(decoded.reservedInvalid, false);
    assert.equal(decoded.kelvin, temperature + 273.15); assert.equal(decoded.fahrenheit, temperature * 1.8 + 32);
  }
  for (const extended of [false, true]) for (let count = -880; count <= (extended ? 2400 : 2047); count++) {
    assert.equal(lab.decodeTemperature(lab.encodeTemperature(count / 16, extended), extended).count, count);
  }
  assert.throws(() => lab.encodeTemperature(128, false)); assert.throws(() => lab.encodeTemperature(151, true));
  assert.throws(() => lab.decodeTemperature([256, 0], false));
});

test('TMP102 shared register engine traces reads, isolates injected decode faults and recovers', () => {
  const input = { address: 72, controller: 72, bytes: [0xe7, 0], extended: false, fault: 'none' };
  const good = lab.temperatureRead(input);
  assert.equal(good.decoded.celsius, -25);
  assert.deepEqual(good.trace.map(e => [e.operation, e.data, e.repeated]), [['write', [0], true], ['read', [231, 0], false]]);
  assert.match(lab.temperatureRead({ ...input, controller: 73 }).error, /address/);
  assert.equal(lab.temperatureRead({ ...input, fault: 'address' }).trace.length, 0);
  assert.match(lab.temperatureRead({ ...input, fault: 'readonly' }).error, /read-only/);
  for (const fault of ['unsigned', 'swap', 'mode', 'bitflip']) {
    const bad = lab.temperatureRead({ ...input, fault }); assert.notEqual(bad.decoded.celsius, -25); assert.deepEqual(bad.trace, good.trace);
  }
  assert.equal(lab.temperatureRead({ ...input, fault: 'none' }).decoded.celsius, -25);
  assert.equal(lab.decodeTemperature([0x19, 1], false).modeMismatch, true);
});

test('shared bus preserves atomic writes, read-only pointer selection and wrapping', () => {
  const bus = registers.create([{ address: 72, registers: [{ register: 255, value: 7, writable: true }, { register: 0, value: 8, writable: false }] }], () => {});
  bus.write(72, [255], true); assert.deepEqual(bus.read(72, 2, false), [7, 8]);
  bus.write(72, [255], false); assert.throws(() => bus.write(72, [255, 99, 100]), /read-only/);
  assert.equal(bus.device(72).pointer, 255); assert.equal(bus.device(72).registers.get(255), 7);
  assert.throws(() => bus.read(72, 0), /size/); assert.throws(() => bus.read(73, 1), /address/);
});

test('PWM endpoints and ideal DAC comparison do not equate PWM to a steady voltage', () => {
  for (const duty of [0, 512, 1023]) {
    const model = lab.pwm({ duty, reference: 3.3, frequency: 1000, bits: 8 });
    assert.equal(model.periodMs, 1); assert.equal(model.average, duty / 1023 * 3.3);
    assert.ok(Math.abs(model.dac - model.average) <= 3.3 / 255 / 2);
  }
  assert.throws(() => lab.pwm({ duty: 1024, reference: 3.3, frequency: 1000, bits: 8 }));
});

test('book links are allowlisted, role independent and separated from assignment/project routes', () => {
  for (const teacher of [true, false]) for (const [example] of lab.examples) {
    const href = routes.problemUrl('https://example.test/learn?exerciseId=2&assignmentId=3&classId=4&mbTemplate=i2c&keep=1', { view: 'signals', example });
    assert.deepEqual(routes.problemRoute(href, teacher), { view: 'signals', exerciseId: 0, beforeId: 0, example });
    assert.equal(new URL(href).searchParams.get('assignmentId'), null);
    assert.equal(new URL(href).searchParams.get('keep'), '1');
    assert.equal(new URL(routes.problemUrl(href, { view: 'list' })).searchParams.get('mbExample'), null);
  }
  for (const query of ['mbExample=unknown', 'exerciseId=2', 'assignmentId=2', 'classId=2']) {
    assert.equal(routes.problemRoute('https://example.test/?mbView=signals&' + query, false).view, 'invalid');
  }
});

function environment() {
  const { document, window: dom } = parseHTML('<html><body><main id="host"></main></body></html>');
  const selectValue = Object.getOwnPropertyDescriptor(dom.HTMLSelectElement.prototype, 'value');
  if (!selectValue.set) Object.defineProperty(dom.HTMLSelectElement.prototype, 'value', { ...selectValue, set(value) { const options = [...this.querySelectorAll('option')]; options.forEach(option => option.removeAttribute('selected')); options.find(option => option.value === String(value))?.setAttribute('selected', ''); } });
  const window = { document, Event: dom.Event, URL, location: { href: 'https://example.test/learn?mbView=signals&mbExample=tmp102-v1' }, history: { replaceState() {}, pushState() {} },
    setTimeout, clearTimeout, addEventListener() {}, removeEventListener() {}, sessionStorage: { getItem() { return null; } } };
  const context = vm.createContext({ window, URL, console });
  for (const name of ['i2c-registers.js', 'signal-lab.js', 'physical-computing.js']) vm.runInContext(fs.readFileSync(path.resolve(__dirname, '../js', name), 'utf8'), context);
  return { window, document, host: document.getElementById('host') };
}
function input(env, key, value) { const control = env.host.querySelector('[data-signal-field="' + key + '"]'); control.value = String(value); control.dispatchEvent(new env.window.Event('input')); return control; }
function click(env, label) { const control = [...env.host.querySelectorAll('button')].find(b => b.textContent === label); assert.ok(control, label); control.click(); }

test('analysis UI validates empty input, fault recovery, mode changes and local state without HTTP', () => {
  const env = environment(), mounted = env.window.OJPhysicalComputingSignalLab.mount(env.host, { example: 'tmp102-v1' });
  assert.match(env.host.querySelector('output[aria-label="TMP102 해석 결과"]').textContent, /-25.0000/);
  const bad = input(env, 'controller', ''); click(env, '온도 읽기'); assert.equal(bad.getAttribute('aria-invalid'), 'true');
  click(env, '복구 후 읽기'); assert.equal(bad.value, '72'); assert.equal(bad.hasAttribute('aria-invalid'), false);
  input(env, 'controller', 74); click(env, '온도 읽기'); assert.match(env.host.textContent, /선언되지 않은 주소/); assert.match(env.host.textContent, /결과 없음/);
  click(env, '복구 후 읽기'); assert.match(env.host.textContent, /읽기 완료/);
  const mode = env.host.querySelector('[aria-label="EM 데이터 형식"]'); mode.value = 'extended'; mode.dispatchEvent(new env.window.Event('change'));
  input(env, 'temperature', 150); click(env, '온도 읽기'); assert.match(env.host.textContent, /150.0000/);
  mode.value = 'normal'; mode.dispatchEvent(new env.window.Event('change')); click(env, '온도 읽기'); assert.match(env.host.textContent, /127.9375/);
  mounted.dispose(); assert.equal(env.host.children.length, 0);
});

test('standalone route makes no API calls and inline sampling does not replace the editor or runtime', async () => {
  const env = environment(), root = env.document.createElement('div'); env.host.append(root);
  const app = new env.window.OJPhysicalComputing.App(root); let requests = 0; app.api = async () => { requests++; throw Error('No HTTP allowed'); };
  await app.start(); assert.equal(requests, 0); assert.equal(app.route.example, 'tmp102-v1');
  app.closeEditor(); root.replaceChildren(); root.append(app.content);
  app.exercise = { connections: [{ direction: 'input', signal: 'analog', pin: 0 }] };
  let changed = 0, disposed = 0; const live = { changed: () => changed++, dispose: () => disposed++ }; app.liveLab = live;
  app.mountSignalAnalysis(app.content); click(env, '신호·통신 분석 실습'); click(env, '선택 샘플을 입력 핀에 적용');
  assert.equal(app.inputValues[0], 512); assert.equal(app.liveLab, live); assert.equal(changed, 1); assert.equal(disposed, 0);
  click(env, '분석 닫기'); assert.equal(disposed, 0); app.destroy(); assert.equal(disposed, 1);
});

test('ADC live control application updates both inputs without recreating a session and closed panels retain focus target', () => {
  const env = environment(), root = env.document.createElement('div'); env.host.append(root);
  const app = new env.window.OJPhysicalComputing.App(root); app.exercise = env.window.OJPhysicalComputing.sampleExercise();
  app.mountPeripherals(app.content); let changes = 0, disposed = 0;
  const live = { changed: () => changes++, dispose: () => disposed++ }; app.liveLab.dispose(); app.liveLab = live;
  const oldProject = app.project, oldExercise = app.exercise;
  click(env, '신호·통신 분석 실습'); click(env, '선택 샘플을 입력 핀에 적용');
  assert.equal(app.inputValues[0], 512);
  const card = env.host.querySelector('[data-mb-live-input="0"]');
  assert.equal(card.querySelector('input[type="range"]').value, '512'); assert.equal(card.querySelector('input[type="number"]').value, '512');
  assert.equal(changes, 1); assert.equal(disposed, 0); assert.equal(app.project, oldProject); assert.equal(app.exercise, oldExercise);
  click(env, '분석 닫기'); assert.equal(app.liveLab, live); assert.equal(disposed, 0); app.destroy();
});

test('changing analysis views retains their controls, reuses a bounded table, and builds subdirectory links', () => {
  const env = environment(); let selected;
  const mounted = env.window.OJPhysicalComputingSignalLab.mount(env.host, { example: 'tmp102-v1', onExample: value => selected = value, link: example => routes.problemUrl('https://example.test/school/learn', { view: 'signals', example }) });
  input(env, 'temperature', -10);
  const picker = env.host.querySelector('[aria-label="신호 실습"]');
  picker.value = 'adc-sampling-v1'; picker.dispatchEvent(new env.window.Event('change'));
  input(env, 'rate', 128); assert.equal(env.host.querySelectorAll('tbody tr').length, 129);
  picker.value = 'pwm-dac-v1'; picker.dispatchEvent(new env.window.Event('change'));
  input(env, 'duty', 1023); assert.match(env.host.textContent, /100.000%/);
  assert.equal(selected, 'pwm-dac-v1'); assert.match(env.host.querySelector('a').href, /school\/learn\?mbView=signals&mbExample=pwm-dac-v1/);
  picker.value = 'tmp102-v1'; picker.dispatchEvent(new env.window.Event('change')); assert.equal(env.host.querySelector('[data-signal-field="temperature"]').value, '-10');
  assert.equal(env.host.querySelectorAll('tbody tr').length, 2); mounted.dispose();
});

test('concept UI explicitly distinguishes pin voltage, fundamental-only risk and TMP102 word registers', () => {
  const env = environment();
  let mounted = env.window.OJPhysicalComputingSignalLab.mount(env.host, { example: 'adc-sampling-v1' });
  assert.match(env.host.textContent, /micro:bit 핀의 허용 전압이 아닙니다/); assert.match(env.host.textContent, /R3\/R4 펌웨어 전체 실행 아님/);
  const shape = env.host.querySelector('[aria-label="입력 파형"]');
  for (const value of ['triangle', 'square']) {
    shape.value = value; shape.dispatchEvent(new env.window.Event('change')); input(env, 'rate', 128);
    const status = env.host.querySelector('[role="status"]').textContent;
    assert.match(status, /기본 주파수/); assert.match(status, /고조파는 이 위험 판정에 포함하지 않습니다/); assert.match(status, /없다는 보장은 아닙니다/);
  }
  mounted.dispose(); mounted = env.window.OJPhysicalComputingSignalLab.mount(env.host, { example: 'tmp102-v1' });
  assert.match(env.host.textContent, /온도 레지스터 0x00의 두 바이트/); assert.match(env.host.textContent, /실제 워드 레지스터 주소가 아니며/); assert.match(env.host.textContent, /구성 레지스터 0x01·초기화.*구현하지 않습니다/); mounted.dispose();
});
