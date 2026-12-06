/** Virtual values enter the official PXT runtime through device APIs/event bus. */
export const microbitLabInstrumentation=`
  var labTrace=[], labBytes=0, labValues=new Map(), spiReplyAt=0, serialDelimiters='\\n';
  function labWrite(channel,value){if(!payload.lab)return;value=String(value);labBytes+=pxsim.U.toUTF8Array(value).length;if(labTrace.length>=10000||labBytes>65536)throw Error('Lab output limit exceeded.');if(channel!=='serial'&&pxsim.U.toUTF8Array(value).length>4096)throw Error('Lab message is too large.');for(var at=0;at<value.length;at+=1000){if(labTrace.length>=10000)throw Error('Lab output limit exceeded.');labTrace.push({atMs:clock.now,channel,value:value.slice(at,at+1000)});}}
  function labInputs(values){for(var e of values||[]){
    if(e.channel==='serial'){var queue=pxsim.board().serialState.serialIn,text=String(e.value);if(queue.length>=64||queue.reduce((n,v)=>n+pxsim.U.toUTF8Array(v).length,0)+pxsim.U.toUTF8Array(text).length>4096)throw Error('Serial input limit exceeded.');queue.push(text);if(Array.from(serialDelimiters).some(c=>text.includes(c)))pxsim.board().bus.queue(12,1);continue;}
    if(e.channel==='i2cTemperature'){if(labValues.get(e.channel)===e.value)continue;labValues.set(e.channel,e.value);var sensor=i2cDevices.get(72);if(!sensor||sensor.model!=='tmp102')throw Error('Configure TMP102 before changing its temperature.');var word=(e.value*256)&65535;sensor.registers.set(0,word>>8);sensor.registers.set(1,word&255);continue;}
    if(e.channel==='radio'){var board=pxsim.board(),bytes=pxsim.U.toUTF8Array(String(e.value)).slice(0,19),packet=new Uint8Array(10+bytes.length);packet[0]=2;packet[9]=bytes.length;packet.set(bytes,10);board.radioState.datagram.queue({payload:{type:0,groupId:board.radioState.groupId,bufferData:packet},rssi:-42,serial:0,time:clock.now});continue;}
    var previous=labValues.get(e.channel);labValues.set(e.channel,e.value);
    if(e.channel==='buttonA'||e.channel==='buttonB'){var b=pxsim.board(),button=e.channel==='buttonA'?b.buttonPairState.aBtn:b.buttonPairState.bBtn;button.pressed=!!e.value;if(e.value&&!previous)b.bus.queue(button.id,3);}
  }}
  if(payload.lab){
    for(var pair of [['temperature','temperature',20],['lightLevel','light',128],['soundLevel','sound',0],['compassHeading','compass',0]]){((p)=>{pxsim.input[p[0]]=()=>labValues.get(p[1])??p[2];})(pair);}
    pxsim.input.acceleration=axis=>{var x=labValues.get('accelX')||0,y=labValues.get('accelY')||0,z=labValues.get('accelZ')??1024;return axis===0?x:axis===1?y:axis===2?z:Math.round(Math.sqrt(x*x+y*y+z*z));};
    pxsim.Runtime.messagePosted=data=>{if(data.type==='radiopacket'){var bytes=data.payload?.bufferData;labWrite('radio',bytes&&bytes[0]===2?pxsim.U.fromUTF8Array(bytes.slice(10,10+bytes[9])):JSON.stringify(data.payload));}};
    pxsim.serial.redirect=()=>{};
    var serialOnData=pxsim.serial.onDataReceived;pxsim.serial.onDataReceived=(delimiters,handler)=>{serialDelimiters=String(delimiters);return serialOnData(delimiters,handler);};
    pxsim.serial.writeString=text=>labWrite('serial',text);
    pxsim.serial.writeBuffer=buffer=>labWrite('serial',String.fromCharCode(...buffer.data));
    var showNumber=pxsim.basic.showNumber,showString=pxsim.basic.showString;
    pxsim.basic.showNumber=(value,interval)=>{labWrite('display',value);return showNumber(value,interval);};
    pxsim.basic.showString=(value,interval)=>{labWrite('display',value);return showString(value,interval);};
    if(payload.lab.spi!=='none'){
      pxsim.pins.spiPins=(mosi,miso,sck)=>{if(mosi!==115||miso!==114||sck!==113)throw Error('Virtual microbit SPI uses P15/P14/P13.');};
      pxsim.pins.spiFormat=(bits,mode)=>{if(bits!==8||mode<0||mode>3)throw Error('Virtual SPI supports 8 bits and modes 0..3.');};
      pxsim.pins.spiFrequency=hz=>{if(hz<1||hz>8000000)throw Error('SPI frequency out of range.');};
      pxsim.pins.spiWrite=byte=>{var value=payload.lab.spi==='echo'?byte:payload.lab.spiReply[spiReplyAt++%Math.max(1,payload.lab.spiReply.length)]??255;labWrite('spi',byte.toString(16).padStart(2,'0')+'>'+value.toString(16).padStart(2,'0')+'\\n');return value;};
    }
  }
`;
