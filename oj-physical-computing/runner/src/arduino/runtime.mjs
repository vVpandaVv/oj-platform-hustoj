import { CPU, avrInstruction, AVRIOPort, AVRTimer, AVRADC, AVRTWI, AVRUSART, AVRSPI, AVREEPROM, EEPROMMemoryBackend, portBConfig, portCConfig, portDConfig, timer0Config, timer1Config, timer2Config, adcConfig, twiConfig, usart0Config, spiConfig, PinState } from 'avr8js';
import {createSdCard} from './sd-card.mjs';
import {validateLabValue} from '../lab.mjs';

export const UNO_CLOCK = 16000000;
export function loadUnoHex(hex) {
  if (typeof hex !== 'string' || hex.length > 180000) throw new TypeError('Invalid Uno firmware.');
  const bytes = new Uint8Array(32768); let base = 0, eof = false, used = false;
  for (const raw of hex.trim().split(/\r?\n/)) {
    const line = raw.trim(); if (!line) continue;
    if (eof || !/^:[0-9a-f]+$/i.test(line) || line.length % 2 !== 1) throw new TypeError('Invalid HEX record.');
    const row = line.slice(1).match(/../g).map(v => parseInt(v, 16));
    if (row.length < 5 || row.length !== row[0] + 5 || row.reduce((a,b) => a+b,0) % 256) throw new TypeError('Invalid HEX checksum.');
    const [size, hi, lo, kind] = row, data = row.slice(4,-1);
    if (kind === 0) { const at = base + hi*256+lo; if (at+size>bytes.length) throw new TypeError('Firmware exceeds Uno flash.'); bytes.set(data,at); used ||= size>0; }
    else if (kind === 1 && size === 0) eof = true;
    else if (kind === 4 && size === 2) base = (data[0]*256+data[1])*65536;
    else throw new TypeError('Unsupported HEX record.');
  }
  if (!eof || !used) throw new TypeError('Incomplete Uno firmware.');
  return bytes;
}

/** Execute compiled AVR instructions. Values are sampled from hardware registers, never parsed from C++. */
export function createUnoRuntime(payload) {
  const bytes = loadUnoHex(payload.js || payload.hex), cpu = new CPU(new Uint16Array(bytes.buffer));
  const ports = [new AVRIOPort(cpu,portDConfig),new AVRIOPort(cpu,portBConfig),new AVRIOPort(cpu,portCConfig)];
  const timers = [new AVRTimer(cpu,timer0Config),new AVRTimer(cpu,timer1Config),new AVRTimer(cpu,timer2Config)];
  const adc = new AVRADC(cpu,adcConfig), twi = new AVRTWI(cpu,twiConfig,UNO_CLOCK), serial = new AVRUSART(cpu,usart0Config,UNO_CLOCK);
  const spi=new AVRSPI(cpu,spiConfig,UNO_CLOCK),memory=new EEPROMMemoryBackend(1024);memory.memory.fill(255);
  let labTrace=[],labBytes=0,rx=[],replyAt=0;const lastLab=new Map(),serialDecoder=new TextDecoder(),lab=payload.lab,card=lab?.spi==='sd'?createSdCard(event=>labWrite('spi',event)):null;
  const labWrite=(channel,value)=>{if(!lab)return;value=String(value);labBytes+=new TextEncoder().encode(value).length;if(labBytes>65536||labTrace.length>=10000)throw Error('Lab output limit exceeded.');labTrace.push({channel,value,atMs:time()});};
  const eeprom=new AVREEPROM(cpu,{readMemory:a=>memory.readMemory(a),eraseMemory:a=>memory.eraseMemory(a),writeMemory(a,value){memory.writeMemory(a,value);labWrite('eeprom',a+':'+value+'\n');}});
  serial.onByteTransmit=byte=>{const text=serialDecoder.decode(Uint8Array.of(byte),{stream:true});if(text)labWrite('serial',text);};
  const feedSerial=()=>{if(rx.length&&serial.rxEnable&&!serial.rxBusy)serial.writeByte(rx.shift());};serial.onRxComplete=()=>cpu.addClockEvent(feedSerial,1);
  spi.onByte=byte=>{if(!lab||lab.spi==='none')throw Error('Configure a virtual SPI device before transferring.');const [port,bit]=physical(lab.chipSelect),selected=port.pinState(bit)===PinState.Low;let value=255;if(selected){value=card?card.transfer(byte):lab.spi==='echo'?byte:lab.spiReply[replyAt++%Math.max(1,lab.spiReply.length)]??255;if(!card)labWrite('spi',byte.toString(16).padStart(2,'0')+'>'+value.toString(16).padStart(2,'0')+'\n');}else if(card)card.deselect();cpu.addClockEvent(()=>spi.completeTransfer(value),spi.transferCycles);};
  const declared = new Map((lab?.freePins ? [...Array(20)].map((_,pin)=>({pin,direction:'output',signal:'digital'})).concat(payload.connections||[]) : payload.connections || []).map(c => [c.pin,c])), inputValues = new Map(), last = new Map(), rises = new Map(), edges = new Map(), bus = new Map(), external = new Map();
  let trace = [], i2cTrace = [], eventCount = 0, busCount = 0, nextSample = 0, transaction = null;
  const time = () => cpu.cycles / 16000;
  const physical = pin => pin < 8 ? [ports[0],pin] : pin < 14 ? [ports[1],pin-8] : [ports[2],pin-14];
  const pwm = {3:[0xb0,4,0xb4],5:[0x44,4,0x48],6:[0x44,6,0x47],9:[0x80,6,0x88],10:[0x80,4,0x8a],11:[0xb0,6,0xb3]};
  function emit(c,value) {
    if (last.get(c.pin) === value) return;
    last.set(c.pin,value); if (++eventCount > 10000) throw Error('Uno output rate limit exceeded.');
    trace.push({kind:'write',pin:c.pin,signal:c.signal,value,atMs:time()});
  }
  function digital(c) { const [port,bit] = physical(c.pin), state=port.pinState(bit); return state===PinState.High?1:state===PinState.Low?0:null; }
  for (const c of declared.values()) {
    if (!Number.isInteger(c.pin) || c.pin<0 || c.pin>19) throw new TypeError('Invalid Uno pin.');
    if (c.direction!=='output') continue;
    const [port,bit]=physical(c.pin);
    port.addListener(() => {
      const level=digital(c); if (level===null) return;
      if (c.signal==='digital') emit(c,level);
      if (['servo','servo_pulse'].includes(c.signal)) {
        if(edges.get(c.pin)===level)return;edges.set(c.pin,level);
        if(level) rises.set(c.pin,cpu.cycles);
        else if(rises.has(c.pin)) { const width=Math.round((cpu.cycles-rises.get(c.pin))/16); rises.delete(c.pin); if(width>=1&&width<=20000) emit(c,c.signal==='servo_pulse'?width:Math.max(0,Math.min(180,Math.round((width-544)*180/1856)))); }
      }
    });
  }
  for (const d of payload.i2cDevices || []) {
    const registers=new Map(d.registers.map(r=>[r.register,{value:r.value,writable:r.writable===true}]));bus.set(d.address,{registers,pointer:0,model:d.model||'registers',conversionAt:null});
    for(const r of d.registers)external.set(d.address+':'+r.register,r.value);
  }
  if(bus.size){ports[2].setPin(4,true);ports[2].setPin(5,true);}
  function flush(repeated) {
    if(!transaction || !transaction.data.length){transaction=null;return;}
    if(++busCount>5000)throw Error('Uno I2C rate limit exceeded.');
    const d=bus.get(transaction.address);
    if(transaction.operation==='write') {
      d.pointer=transaction.data[0]*(d.model==='tmp102'?2:1);
      for(const value of transaction.data.slice(1)){const r=d.registers.get(d.pointer);if(!r||!r.writable)throw Error('I2C register is not writable.');r.value=value;d.pointer=(d.pointer+1)&255;}
      if(d.model==='tmp102'&&transaction.data[0]===1&&transaction.data.length===3){d.registers.get(2).value|=128;d.conversionAt=null;if(transaction.data[1]&128){d.registers.get(2).value&=127;d.conversionAt=time()+26;}}
    }
    i2cTrace.push({kind:'i2c',atMs:time(),address:transaction.address,operation:transaction.operation,data:transaction.data,repeated});transaction=null;
  }
  twi.eventHandler={
    start(repeated){flush(repeated);twi.completeStart();}, stop(){flush(false);twi.completeStop();},
    connectToSlave(address,write){if(!bus.has(address))throw Error('Undeclared I2C device.');transaction={address,operation:write?'write':'read',data:[]};twi.completeConnect(true);},
    writeByte(value){if(!transaction||transaction.operation!=='write'||transaction.data.length>=64)throw Error('Invalid I2C write.');transaction.data.push(value);twi.completeWrite(true);},
    readByte(){if(!transaction||transaction.operation!=='read'||transaction.data.length>=64)throw Error('Invalid I2C read.');const d=bus.get(transaction.address);if(d.model==='tmp102'&&d.conversionAt!==null&&time()>=d.conversionAt){d.registers.get(2).value|=128;d.conversionAt=null;}const r=d.registers.get(d.pointer);if(!r)throw Error('Undeclared I2C register.');transaction.data.push(r.value);d.pointer=(d.pointer+1)&255;twi.completeRead(r.value);}
  };
  adc.onADCRead = selection => { const value=selection.channel===undefined?0:inputValues.get(selection.channel+14)||0;cpu.addClockEvent(()=>adc.completeADCRead(value),adc.sampleCycles); };
  function inputs(values) {
    for(const e of values.labInputs||[]){validateLabValue(e,true);if(e.channel==='serial'){rx.push(...new TextEncoder().encode(e.value));if(rx.length>4096)throw Error('Serial input limit exceeded.');feedSerial();}else if(e.channel==='i2cTemperature'){if(lastLab.get(e.channel)===e.value)continue;lastLab.set(e.channel,e.value);const d=bus.get(72);if(!d||d.model!=='tmp102')throw Error('Configure TMP102 before changing its temperature.');const word=(e.value*256)&65535;d.registers.get(0).value=word>>8;d.registers.get(1).value=word&255;}}
    for(const e of values.inputs || []) {
      let c=declared.get(e.pin);if(lab?.freePins&&Number.isInteger(e.pin)&&e.pin>=0&&e.pin<20)c={pin:e.pin,direction:'input',signal:e.signal};if(!c||c.direction!=='input'||c.signal!==e.signal||!Number.isInteger(e.value)||e.value<0||e.value>(c.signal==='digital'?1:1023))throw new TypeError('Invalid Uno input.');
      inputValues.set(e.pin,e.value);const [port,bit]=physical(e.pin);port.setPin(bit,e.value>0);
    }
    for(const e of values.i2cInputs || []) {const d=bus.get(e.address),r=d?.registers.get(e.register);if(!r||!Number.isInteger(e.value)||e.value<0||e.value>255)throw new TypeError('Invalid I2C input.');const key=e.address+':'+e.register;if(external.get(key)!==e.value){r.value=e.value;external.set(key,e.value);}}
  }
  function sample() {
    feedSerial();
    for(const c of declared.values()) {
      if(c.direction!=='output')continue;const level=digital(c);if(level===null)continue;
      if(c.signal==='digital')emit(c,level);
      else if(c.signal==='pwm'){const r=pwm[c.pin];if(!r)throw Error('Unsupported PWM pin.');const active=(cpu.data[r[0]]>>r[1])&3;emit(c,active?cpu.data[r[2]]:level*255);}
    }
  }
  function advance(ms) {
    if(!Number.isFinite(ms)||ms<0||ms>30000)throw new TypeError('Invalid simulation duration.');
    const target=cpu.cycles+Math.round(ms*16000);
    while(cpu.cycles<target){avrInstruction(cpu);cpu.tick();if(cpu.cycles>=nextSample){sample();nextSample=cpu.cycles+16000;}}
  }
  inputs({inputs:payload.inputs||[],i2cInputs:payload.i2cInputs||[],labInputs:payload.labInputs||[]});
  return {advance,inputs,time,drain(){const value={atMs:time(),trace,i2cTrace,...(lab?{labTrace}:{})};trace=[];i2cTrace=[];labTrace=[];labBytes=0;eventCount=0;busCount=0;return value;},cpu,timers,serial,spi,eeprom,memory};
}
