import test from 'node:test';
import assert from 'node:assert/strict';
import lab from '../../resources/js/signal-lab.js';
import { grade } from '../src/grade.mjs';
import { peripheralRequest } from './peripherals-fixtures.mjs';
import { assertion } from './fixtures.mjs';

test('real PXT reads the same TMP102 12/13-bit bytes and signed Celsius as the analysis adapter', async () => {
  for (const [temperature, extended] of [[25, false], [-25, false], [-0.0625, true], [150, true]]) {
    const bytes = lab.encodeTemperature(temperature, extended), shift = extended ? 3 : 4, sign = extended ? 4096 : 2048, modulus = sign * 2;
    const source = `pins.i2cWriteNumber(72, 0, NumberFormat.UInt8BE, true)
let raw = pins.i2cReadNumber(72, NumberFormat.UInt16BE, false)
let count = raw >> ${shift}
if (count >= ${sign}) count -= ${modulus}
pins.analogWritePin(AnalogPin.P1, Math.round((count / 16 + 55) * 4))`;
    const device = { address: 72, label: 'TMP102 온도 바이트 어댑터', registers: bytes.map((value, register) => ({ register, value, writable: false })) };
    const payload = peripheralRequest(source, [{ pin: 1, direction: 'output', signal: 'pwm', device: 'led', label: '관측값' }], [device]);
    payload.exercise.scenarios[0].assertions = [assertion({ pin: 1, signal: 'pwm', expected: Math.round((temperature + 55) * 4), afterMs: 0 })];
    const result = await grade(payload);
    assert.equal(result.status, 'graded'); assert.equal(result.score, 100);
    assert.deepEqual(result.i2cTrace.map(e => [e.operation, e.data, e.repeated]), [['write', [0], true], ['read', bytes, false]]);
  }
});

test('real PXT ADC reads remain 0..1023 independently of analysis bit depth and voltage', async () => {
  const model = lab.waveform({ shape: 'sine', frequency: 1, rate: 4, offset: 1.65, amplitude: 2, reference: 3.3, bits: 8 });
  const payload = peripheralRequest('basic.forever(function () { pins.analogWritePin(AnalogPin.P1, pins.analogReadPin(AnalogPin.P0)); basic.pause(10) })', [
    { pin: 0, direction: 'input', signal: 'analog', device: 'potentiometer', label: '샘플' },
    { pin: 1, direction: 'output', signal: 'pwm', device: 'led', label: '출력' },
  ]);
  payload.exercise.scenarios[0].inputs = model.samples.map(s => ({ atMs: s.atMs, pin: 0, signal: 'analog', value: s.microbit }));
  payload.exercise.scenarios[0].assertions = model.samples.map(s => assertion({ pin: 1, signal: 'pwm', expected: s.microbit, afterMs: s.atMs, withinMs: 20, holdMs: 10 }));
  const result = await grade(payload); assert.equal(result.status, 'graded'); assert.equal(result.score, 100);
});
