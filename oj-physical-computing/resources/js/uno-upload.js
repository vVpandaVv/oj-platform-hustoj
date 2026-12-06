(function(g){
 'use strict';
 function firmware(text){var flash=new Uint8Array(32768).fill(255),max=0,eof=false;for(var line of text.trim().split(/\r?\n/)){if(!/^:[0-9a-f]+$/i.test(line)||eof)throw Error('올바른 Uno HEX가 아닙니다.');var b=line.slice(1).match(/../g).map(function(v){return parseInt(v,16);}),size=b[0],at=b[1]*256+b[2];if(b.length!==size+5||b.reduce(function(a,v){return a+v;},0)%256)throw Error('HEX 체크섬 오류');if(b[3]===0){if(at+size>32256)throw Error('Uno 부트로더 영역을 침범하는 HEX입니다.');flash.set(b.slice(4,-1),at);max=Math.max(max,at+size);}else if(b[3]===1)eof=true;else if(b[3]!==4||b[4]!==0||b[5]!==0)throw Error('지원하지 않는 HEX 주소');}if(!eof||!max)throw Error('빈 HEX입니다.');return flash.slice(0,Math.ceil(max/128)*128);}
 async function flash(port,hex){
  var bytes=firmware(hex),reader,writer,queue=[],failure=null,pending=null;
  await port.open({baudRate:115200});
  try{
   writer=port.writable.getWriter();reader=port.readable.getReader();
   var loop=(async function(){try{while(true){var r=await reader.read();if(r.done)break;queue.push.apply(queue,r.value);if(pending)pending();}}catch(e){failure=e;if(pending)pending();}})();
   async function read(n){var start=Date.now();while(queue.length<n){if(failure)throw failure;if(Date.now()-start>1800)throw Error('Uno가 응답하지 않습니다. Uno R3/Optiboot 포트와 연결을 확인하세요.');await new Promise(function(resolve){var timer=setTimeout(resolve,20);pending=function(){clearTimeout(timer);resolve();};});pending=null;}return queue.splice(0,n);}
   async function command(data,length){await writer.write(Uint8Array.from(data.concat([32])));var r=await read((length||0)+2);if(r[0]!==20||r.at(-1)!==16)throw Error('Uno 부트로더 응답을 확인할 수 없습니다.');return r.slice(1,-1);}
   await port.setSignals({dataTerminalReady:false});await new Promise(function(r){setTimeout(r,50);});await port.setSignals({dataTerminalReady:true});await new Promise(function(r){setTimeout(r,250);});
   var synced=false;for(var attempt=0;attempt<3&&!synced;attempt++){queue=[];try{await command([48]);synced=true;}catch(e){if(attempt===2)throw e;}}
   await command([80]);
   for(var at=0;at<bytes.length;at+=128){var word=at/2;await command([85,word&255,word>>8]);await command([100,0,128,70].concat(Array.from(bytes.slice(at,at+128))));}
   for(var pos=0;pos<bytes.length;pos+=128){var address=pos/2;await command([85,address&255,address>>8]);var actual=await command([116,0,128,70],128);if(actual.some(function(v,i){return v!==bytes[pos+i];}))throw Error('Uno 플래시 검증이 실패했습니다. 다시 업로드하세요.');}
   await command([81]);
  }finally{if(reader){await reader.cancel().catch(function(){});await loop;reader.releaseLock();}if(writer)writer.releaseLock();await port.close().catch(function(){});}
 }
 g.OJUnoUpload={flash:flash,firmware:firmware};if(typeof module==='object')module.exports=g.OJUnoUpload;
})(typeof window!=='undefined'?window:globalThis);
