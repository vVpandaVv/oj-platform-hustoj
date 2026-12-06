import i2cRegisters from './i2c-registers.cjs';

/** Extensions to official PXT simulator shims for the declared device model. */
export const peripheralInstrumentation = `
  var servoWrite = pxsim.pins.servoWritePin, servoPulse = pxsim.pins.servoSetPulse, servoContinuous = pxsim.pins.servoSetContinuous;
  pxsim.pins.servoSetContinuous = (id, continuous) => {
    guardPin(id);
    var c = connections.get(pinNumber(id));
    if (c && c.direction === 'input') throw new Error('Cannot configure a servo on an input connection.');
    if (!pxsim.getPin(id)) throw new Error('Unknown servo output pin.');
    if (continuous) throw new Error('Continuous rotation servos require a separate device model.');
    // Selecting positional mode alone produces no angle or pulse output.
    servoContinuous(id, false);
  };
  pxsim.pins.servoWritePin = (id, value) => {
    guardPin(id);
    value = value | 0;
    if (value < 0 || value > 180) throw new Error('Servo angle is out of range.');
    servoWrite(id, value);
    capture(id, 'servo', pxsim.getPin(id)?.servoAngle);
  };
  pxsim.pins.servoSetPulse = (id, micros) => {
    guardPin(id);
    micros = micros | 0;
    if (micros < 1 || micros > 20000) throw new Error('Servo pulse width is out of range.');
    servoPulse(id, micros);
    var pin = pxsim.getPin(id);
    if (!pin) throw new Error('Unknown servo output pin.');
    // The official simulator leaves this shim unimplemented. Model the
    // documented 20ms period and pulse width explicitly, without fake angles.
    pin.mode = pxsim.PinFlags.Analog | pxsim.PinFlags.Output;
    pin.period = 20000;
    pin.servoPulse = micros;
    pin.value = Math.round(micros * 1023 / 20000);
    capture(id, 'servo_pulse', micros);
  };

  var i2cTrace = [];
  var i2cBus = (${i2cRegisters.create.toString()})(payload.i2cDevices, i2cRecord, ()=>clock.now);
  var i2cDevices = i2cBus.devices, i2cDevice = i2cBus.device, i2cRegister = i2cBus.register;
  function i2cRecord(address, operation, data, repeated) {
    if (i2cTrace.length >= 50000) throw new Error('I2C transaction limit exceeded.');
    i2cTrace.push({ atMs: clock.now, address, operation, data: Array.from(data), repeated: !!repeated, kind: 'i2c' });
  }
  pxsim.pins.i2cReadBuffer = (address, size, repeated) => {
    var data = i2cBus.read(address, size, repeated);
    var buffer = pxsim.BufferMethods.createBuffer(size);
    buffer.data.set(data);
    return buffer;
  };
  pxsim.pins.i2cWriteBuffer = (address, buffer, repeated) => {
    i2cDevice(address);
    if (!(buffer instanceof pxsim.RefBuffer) || buffer.data.length < 1 || buffer.data.length > 64) throw new Error('I2C transfer size must be 1..64 bytes.');
    i2cBus.write(address, Array.from(buffer.data), repeated);
  };
  for (var event of payload.i2cInputs || []) {
    var device = i2cDevice(event.address);
    i2cRegister(device, event.register);
    if (event.atMs === 0) device.registers.set(event.register, event.value);
    else {
      ((e) => { var id = clock.next++; clock.timers.set(id, { id, at: e.atMs, fn: () => i2cDevices.get(e.address).registers.set(e.register, e.value), args: [] }); })(event);
    }
  }
`;
