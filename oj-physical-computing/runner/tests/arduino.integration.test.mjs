import {test} from 'node:test';
import assert from 'node:assert/strict';
import {compileUno} from '../src/arduino/compiler.mjs';
import {createUnoRuntime} from '../src/arduino/runtime.mjs';
import {grade} from '../src/grade.mjs';
const available=Boolean(process.env.ARDUINO_CLI);
const project=code=>({name:'Uno test',board:'arduino-uno',files:{'sketch.ino':code}});
const connections=[{pin:14,direction:'input',signal:'analog'},{pin:13,direction:'output',signal:'digital'},{pin:5,direction:'output',signal:'pwm'}];
test('Uno compiled firmware keeps variables and timers when sensor input changes',{skip:!available},async()=>{
 const compiled=await compileUno(project('int n=0; void setup(){pinMode(13,OUTPUT);pinMode(5,OUTPUT);} void loop(){n++;digitalWrite(13,analogRead(A0)>=512);analogWrite(5,n%256);delay(20);}'));
 assert.equal(compiled.success,true,JSON.stringify(compiled.diagnostics));
 const rt=createUnoRuntime({js:compiled.hex,connections,inputs:[{pin:14,signal:'analog',value:100}]});rt.advance(100);const first=rt.drain();assert.equal(first.trace.filter(e=>e.pin===13).at(-1)?.value,0);
 rt.inputs({inputs:[{pin:14,signal:'analog',value:900}]});rt.advance(60);const second=rt.drain();assert.equal(second.trace.filter(e=>e.pin===13).at(-1)?.value,1);assert.ok(second.trace.filter(e=>e.pin===5).at(-1).value>first.trace.filter(e=>e.pin===5).at(-1).value);assert.ok(second.atMs>=160);
});
test('Uno real compiler and common grading engine reject incorrect behavior',{skip:!available},async()=>{
 const exercise={board:'arduino-uno',connections,scenarios:[{id:'hidden',visible:false,durationMs:250,inputs:[{atMs:0,pin:14,signal:'analog',value:900}],assertions:[{pin:13,signal:'digital',expected:1,afterMs:0,withinMs:100,holdMs:100,tolerance:0}]}]};
 const pass=await grade({exercise,project:project('void setup(){pinMode(13,OUTPUT);}void loop(){digitalWrite(13,analogRead(A0)>512);delay(10);}')});assert.equal(pass.passed,true);assert.equal(pass.score,100);assert.deepEqual(pass.trace,[]);
 const fail=await grade({exercise,project:project('void setup(){pinMode(13,OUTPUT);}void loop(){digitalWrite(13,LOW);}')});assert.equal(fail.passed,false);assert.equal(fail.score,0);
});
test('Uno Servo and Wire execute peripheral instructions',{skip:!available},async()=>{
 const compiled=await compileUno(project('#include <Servo.h>\n#include <Wire.h>\nServo s; void setup(){s.attach(9);s.write(90);Wire.begin();} void loop(){Wire.beginTransmission(72);Wire.write(0);Wire.endTransmission(false);Wire.requestFrom(72,1);if(Wire.available()){pinMode(13,OUTPUT);digitalWrite(13,Wire.read()>100);}delay(50);}'));
 assert.equal(compiled.success,true,JSON.stringify(compiled.diagnostics));
 const rt=createUnoRuntime({js:compiled.hex,connections:[{pin:9,direction:'output',signal:'servo'},{pin:13,direction:'output',signal:'digital'}],i2cDevices:[{address:72,registers:[{register:0,value:200,writable:false}]}]});rt.advance(200);const frame=rt.drain();assert.ok(frame.trace.some(e=>e.pin===9&&Math.abs(e.value-90)<=1));assert.equal(frame.trace.filter(e=>e.pin===13).at(-1)?.value,1);assert.ok(frame.i2cTrace.some(e=>e.operation==='read'&&e.data[0]===200));
});
test('Uno EEPROM, SPI SD file and TMP102 word registers run through genuine libraries',{skip:!available},async()=>{
 const source='#include <EEPROM.h>\n#include <SPI.h>\n#include <SD.h>\n#include <Wire.h>\nvoid setup(){Serial.begin(115200);EEPROM.update(1000,42);Serial.print("EEPROM=");Serial.println(EEPROM.read(1000));if(!SD.begin(10)){Serial.println("SD_INIT_FAIL");return;}File f=SD.open("OJ.TXT",FILE_WRITE);if(!f){Serial.println("SD_OPEN_FAIL");return;}f.print("OK");f.close();f=SD.open("OJ.TXT");Serial.print("SD=");while(f.available())Serial.write(f.read());f.close();Serial.println();Wire.begin();Wire.beginTransmission(72);Wire.write(0);Wire.endTransmission(false);Wire.requestFrom(72,2);Serial.print("TMP=");Serial.print(Wire.read());Serial.print(",");Serial.println(Wire.read());}void loop(){}';
 const compiled=await compileUno(project(source));assert.equal(compiled.success,true,JSON.stringify(compiled.diagnostics));
 const device={address:72,model:'tmp102',registers:[25,0,96,160,75,0,80,0].map((value,register)=>({register,value,writable:register>=2}))};
 const rt=createUnoRuntime({js:compiled.hex,connections:[],i2cDevices:[device],lab:{enabled:true,freePins:true,spi:'sd',spiReply:[],chipSelect:10}});rt.advance(1500);const frame=rt.drain(),text=frame.labTrace.filter(e=>e.channel==='serial').map(e=>e.value).join('');assert.ok(text.includes('EEPROM=42'),text);assert.ok(text.includes('SD=OK'),text);assert.ok(text.includes('TMP=25,0'),text);assert.equal(rt.memory.memory[1000],42);assert.ok(frame.labTrace.some(e=>e.channel==='spi'&&e.value.startsWith('SD W ')));
});
