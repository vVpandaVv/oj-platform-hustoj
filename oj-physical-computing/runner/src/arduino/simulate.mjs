import { createUnoRuntime } from './runtime.mjs';
export function simulateUno(hex, connections, scenario, i2cDevices,lab) {
  let trace=[],i2cTrace=[],labTrace=[];
  try {
    const rt=createUnoRuntime({js:hex,connections,i2cDevices,lab});
    const events=[...scenario.inputs.map(e=>({...e,type:'pin'})),...(scenario.i2cInputs||[]).map(e=>({...e,type:'bus'})),...(scenario.labInputs||[]).map(e=>({...e,type:'lab'}))].sort((a,b)=>a.atMs-b.atMs);
    const drain=()=>{const frame=rt.drain();trace.push(...frame.trace);i2cTrace.push(...frame.i2cTrace);labTrace.push(...frame.labTrace||[]);if(trace.length>50000||i2cTrace.length>5000||labTrace.length>10000||labTrace.reduce((n,e)=>n+Buffer.byteLength(e.value),0)>65536)throw Error('Output trace limit exceeded.');};
    for(const e of events){rt.advance(Math.max(0,e.atMs-rt.time()));drain();rt.inputs(e.type==='pin'?{inputs:[e]}:e.type==='bus'?{i2cInputs:[e]}:{labInputs:[e]});}
    rt.advance(Math.max(0,scenario.durationMs-rt.time()));drain();
    return {trace:trace.map(e=>({...e,atMs:Math.floor(e.atMs)})),i2cTrace:i2cTrace.map(e=>({...e,atMs:Math.floor(e.atMs)})),labTrace:labTrace.map(e=>({...e,atMs:Math.floor(e.atMs)})),error:null};
  } catch(error){return {trace:[],i2cTrace:[],error:String(error.message).slice(0,1000)};}
}
