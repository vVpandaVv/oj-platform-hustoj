import {readFile,writeFile} from 'node:fs/promises';
import {compileUno} from '../runner/src/arduino/compiler.mjs';
import {compileProject} from '../runner/src/compiler.mjs';
import {simulate} from '../runner/src/simulator.mjs';
import {simulateUno} from '../runner/src/arduino/simulate.mjs';
const catalog=JSON.parse(await readFile(new URL('../resources/curriculum/catalog.json',import.meta.url),'utf8'));
const board=process.argv[2]||'all',retry=process.argv.includes('--retry'),results=[];let previous=[];
if(retry)previous=JSON.parse(await readFile(new URL('../docs/curriculum-verification-'+board+'.json',import.meta.url),'utf8')).results;
for(const item of catalog.items.filter(i=>board==='all'||i.board===board)){
 for(const [index,code] of item.codes.entries()){
  const old=previous.find(r=>r.id===item.id&&r.index===index),bus=/^arduino-(16-(02|03|04)|21-03)$/.test(item.id);
  if(retry&&old?.compiled&&!old.runtimeError&&!bus){results.push(old);continue;}
  const project=item.board==='arduino-uno'?{name:item.id,board:item.board,files:{'sketch.ino':code}}:{name:item.id,files:{'main.ts':code,'pxt.json':JSON.stringify({name:'curriculum',dependencies:{core:'*',radio:'*',servo:'*'},files:['main.ts']})}};
  let compiled;try{compiled=item.board==='arduino-uno'?await compileUno(project,{timeoutMs:retry?60000:25000}):await compileProject(project);}catch(error){compiled={success:false,diagnostics:[{message:error.message}]};}
  const lab={enabled:true,freePins:true,spi:item.id.startsWith('arduino-22')?'sd':item.id.startsWith('arduino-17')||item.id.startsWith('microbit-13')?'echo':'none',spiReply:[],chipSelect:item.board==='arduino-uno'?10:16};
  const scenario={id:'check',durationMs:bus?3500:1000,inputs:[],i2cInputs:[],labInputs:[]};
  const simulated=compiled.success?(item.board==='arduino-uno'?simulateUno(compiled.hex,[],scenario,item.i2cDevices||[],lab):simulate(compiled.js,[],scenario,[],lab)):null;
  results.push({id:item.id,index,durationMs:scenario.durationMs,compiled:compiled.success,diagnostics:compiled.success?[]:compiled.diagnostics,runtimeError:simulated?.error??null,output:(simulated?.labTrace||[]).map(e=>e.value).join('').slice(0,400)});
  await writeFile(new URL('../docs/curriculum-progress-'+board+'.json',import.meta.url),JSON.stringify(results,null,2)+'\n');
  if(results.length%10===0)console.log(board+': '+results.length+' examples checked.');
 }
}
await writeFile(new URL('../docs/curriculum-verification-'+board+'.json',import.meta.url),JSON.stringify({scope:'Actual compile and 1 second virtual execution; no physical/electrical validation.',board,lessons:catalog.items.filter(i=>board==='all'||i.board===board).length,examples:results.length,compileFailures:results.filter(r=>!r.compiled).length,runtimeFailures:results.filter(r=>r.runtimeError).length,results},null,2)+'\n');
console.log(JSON.stringify({board,examples:results.length,failed:results.filter(r=>!r.compiled||r.runtimeError).map(r=>({id:r.id,index:r.index,error:r.runtimeError||r.diagnostics}))}));
if(results.some(r=>!r.compiled||r.runtimeError))process.exitCode=1;
