(function (global) {
  'use strict';
  // Canonical model; build-live.mjs also publishes this factory for browser analysis.
  function createI2cRegisterModel(declarations, record, now) {
    now=now||function(){return 0;};
    var devices = new Map((declarations || []).map(function (d) { return [d.address, {
      pointer: 0, model:d.model||'registers', conversionAt:null,
      registers: new Map(d.registers.map(function (r) { return [r.register, r.value]; })),
      writable: new Set(d.registers.filter(function (r) { return r.writable === true; }).map(function (r) { return r.register; }))
    }]; }));
    function device(address) {
      var result = devices.get(address);
      if (!Number.isInteger(address) || address < 0 || address > 127 || !result) { throw new Error('I2C address is not declared in this exercise.'); }
      return result;
    }
    function register(d, index) {
      if (!d.registers.has(index)) { throw new Error('I2C register is not declared in this exercise.'); }
    }
    function read(address, size, repeated) {
      var d = device(address), data = [];
      if(d.model==='tmp102'&&d.conversionAt!==null&&now()>=d.conversionAt){d.registers.set(2,d.registers.get(2)|128);d.conversionAt=null;}
      if (!Number.isInteger(size) || size < 1 || size > 64) { throw new Error('I2C transfer size must be 1..64 bytes.'); }
      for (var offset = 0; offset < size; offset++) {
        var index = (d.pointer + offset) & 255; register(d, index); data.push(d.registers.get(index));
      }
      d.pointer = (d.pointer + size) & 255;
      record(address, 'read', data, repeated); return data;
    }
    function write(address, data, repeated) {
      var d = device(address);
      if (!data || data.length < 1 || data.length > 64) { throw new Error('I2C transfer size must be 1..64 bytes.'); }
      var index = data[0]*(d.model==='tmp102'?2:1); register(d, index);
      // Validate the complete transfer before modifying the pointer or bytes.
      for (var offset = 1; offset < data.length; offset++) {
        var target = (index + offset - 1) & 255; register(d, target);
        if (!d.writable.has(target)) { throw new Error('I2C sensor register is read-only.'); }
      }
      for (var at = 1; at < data.length; at++) { d.registers.set((index + at - 1) & 255, data[at]); }
      if(d.model==='tmp102'&&data[0]===1&&data.length===3){d.registers.set(2,d.registers.get(2)|128);d.conversionAt=null;if(data[1]&128){d.registers.set(2,d.registers.get(2)&127);d.conversionAt=now()+26;}}
      d.pointer = data.length === 1 ? index : (index + data.length - 1) & 255;
      record(address, 'write', data, repeated);
    }
    return { devices: devices, device: device, register: register, read: read, write: write };
  }
  var api = { create: createI2cRegisterModel };
  if (typeof module === 'object' && module.exports) { module.exports = api; }
  global.OJPhysicalComputingI2cRegisters = api;
}(typeof window !== 'undefined' ? window : globalThis));
