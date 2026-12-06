const {test}=require('node:test'),assert=require('node:assert/strict'),usb=require('../js/uno-upload.js');
test('Uno upload writes then verifies actual STK500 pages and always closes the port',async()=>{
 let receiver=null,queue=[],closed=false,address=0,bytes=new Uint8Array(32768).fill(255),commands=[];
 function push(value){if(receiver){let resolve=receiver;receiver=null;resolve(value);}else queue.push(value);}
 const reader={read:()=>queue.length?Promise.resolve(queue.shift()):new Promise(r=>receiver=r),cancel:async()=>push({done:true}),releaseLock(){}};
 const writer={async write(raw){const d=Array.from(raw);assert.equal(d.pop(),32);commands.push(d[0]);let data=[];if(d[0]===85)address=(d[1]+d[2]*256)*2;if(d[0]===100)bytes.set(d.slice(4),address);if(d[0]===116)data=Array.from(bytes.slice(address,address+d[1]*256+d[2]));push({done:false,value:Uint8Array.from([20,...data,16])});},releaseLock(){}};
 const port={open:async o=>assert.equal(o.baudRate,115200),setSignals:async()=>{},readable:{getReader:()=>reader},writable:{getWriter:()=>writer},close:async()=>closed=true};
 await usb.flash(port,':01000000AA55\n:00000001FF');assert.equal(bytes[0],170);assert.equal(bytes[127],255);assert.deepEqual(commands,[48,80,85,100,85,116,81]);assert.equal(closed,true);
});
test('malformed HEX and writes into the bootloader are rejected before serial I/O',()=>{assert.throws(()=>usb.firmware(':01000000AA54\n:00000001FF'));assert.throws(()=>usb.firmware(':017E0000AAD7\n:00000001FF'));});
