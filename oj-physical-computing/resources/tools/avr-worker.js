import {createUnoRuntime} from '../../runner/src/arduino/runtime.mjs';
let runtime=null,paused=false,timer=null,lastWall=0;
function fail(e){clearTimeout(timer);paused=true;postMessage({type:'error',message:String(e.message||e).slice(0,1000)});}
function flush(){postMessage({type:'frame',...runtime.drain()});}
function pump(){if(paused||!runtime)return;try{const now=performance.now();runtime.advance(Math.max(0,Math.min(50,now-lastWall)));lastWall=now;flush();timer=setTimeout(pump,10);}catch(e){fail(e);}}
onmessage=e=>{const m=e.data;try{
 if(m.type==='start'){if(runtime)throw Error('Already started.');runtime=createUnoRuntime(m.payload);lastWall=performance.now();postMessage({type:'started'});pump();}
 else if(m.type==='inputs'&&runtime){runtime.inputs(m.values);flush();}
 else if(m.type==='pause'&&runtime){paused=true;clearTimeout(timer);postMessage({type:'paused',atMs:runtime.time()});}
 else if(m.type==='resume'&&runtime&&paused){paused=false;lastWall=performance.now();postMessage({type:'resumed',atMs:runtime.time()});pump();}
}catch(error){fail(error);}};
