/* Pure, deterministic models shared by the experiment UI and its tests. */
((root)=>{'use strict';
 const mean=a=>a.length?a.reduce((n,v)=>n+v,0)/a.length:null;
 const quantile=(a,p)=>{if(!a.length)return null;const b=a.slice().sort((x,y)=>x-y),at=(b.length-1)*p,i=Math.floor(at);return b[i]+(b[Math.min(i+1,b.length-1)]-b[i])*(at-i);};
 const median=a=>quantile(a,.5);
 function summary(a){const q1=quantile(a,.25),q3=quantile(a,.75),iqr=q1===null?null:q3-q1;return {n:a.length,min:a.length?Math.min(...a):null,max:a.length?Math.max(...a):null,mean:mean(a),median:median(a),q1,q3,iqr,low:iqr===null?null:q1-1.5*iqr,high:iqr===null?null:q3+1.5*iqr};}
 function impute(values,method,options={}){
  const seen=values.filter(v=>v!==null),numeric=seen.every(v=>typeof v==='number'&&Number.isFinite(v));
  const xs=options.coordinates||values.map((_,i)=>i),ordered=xs.length===values.length&&xs.every((x,i)=>Number.isFinite(x)&&(i===0||x>xs[i-1]));
  const counts=new Map();for(const v of seen)counts.set(v,(counts.get(v)||0)+1);
  const max=Math.max(0,...counts.values()),modes=[...counts].filter(([,n])=>n===max).map(([v])=>v);
  const reasons=[];
  const result=values.map((v,i)=>{
   if(v!==null){reasons[i]='관측값 유지';return v;}
   let value=null,why='미확인 유지';
   if(method==='exclude')why='이 행을 집계에서 제외';
   if(method==='constant'){value=options.constant??null;why='지정한 상수로 대체';}
   if(method==='mean'||method==='median'){value=numeric?(method==='mean'?mean(seen):median(seen)):null;why=numeric?'관측된 수치 전체의 '+(method==='mean'?'평균':'중앙값'):'수치 자료가 아님';}
   if(method==='mode'){value=modes.length===1?modes[0]:null;why=modes.length===1?'관측값 중 빈도가 가장 큰 값':modes.length?'최빈값이 여러 개라 보류: '+modes.join(', '):'관측값 없음';}
   if(method==='previous'||method==='next'){
    const step=method==='previous'?-1:1;why='해당 방향의 관측값 없음';
    for(let j=i+step;j>=0&&j<values.length;j+=step)if(values[j]!==null){value=values[j];why=(step<0?'앞':'뒤')+'의 '+(j+1)+'번 관측값으로 대체';break;}
   }
   if(method==='pattern'){const period=options.period||1;value=numeric?mean(values.filter((v,j)=>v!==null&&j%period===i%period)):null;why=value===null?'같은 주기 위치에 수치 관측 없음':period+'개 간격의 같은 위치 평균';}
   if(method==='interpolate'){
    let l=i-1,r=i+1;while(l>=0&&values[l]===null)l--;while(r<values.length&&values[r]===null)r++;
    why=!numeric?'수치 자료가 아님':!ordered?'좌표는 오름차순의 서로 다른 수치여야 함':l<0||r>=values.length?'양쪽 관측이 없어 보간 불가':'';
    if(!why){value=values[l]+(values[r]-values[l])*(xs[i]-xs[l])/(xs[r]-xs[l]);why=`${values[l]} + (${values[r]} − ${values[l]}) × (${xs[i]} − ${xs[l]}) / (${xs[r]} − ${xs[l]})`;}
   }
   reasons[i]=why;return value;
  });
  return {values:result,reasons,modes,ordered,included:result.filter((v,i)=>method!=='exclude'||values[i]!==null)};
 }
 function testRow(row,filter){
  const v=row[filter.key];if(v===null||v===undefined)return false;
  if(filter.op==='contains')return String(v).includes(filter.value);
  if(filter.op==='eq')return String(v)===filter.value;
  if(filter.op==='neq')return String(v)!==filter.value;
  if(filter.value.trim()==='')return false;
  const n=Number(filter.value);if(typeof v!=='number'||!Number.isFinite(n))return false;
  return filter.op==='lte'?v<=n:filter.op==='lt'?v<n:filter.op==='gt'?v>n:v>=n;
 }
 function filter(rows,filters,logic){const active=filters.filter(f=>f.key&&f.value!=='');return rows.map(row=>{const tests=active.map(f=>testRow(row,f));return {row,tests,keep:!tests.length||(logic==='or'?tests.some(Boolean):tests.every(Boolean))};});}
 function nextIndex(items,kind,order='higher'){
  if(!items.length)return -1;if(kind==='stack')return items.length-1;if(kind==='queue')return 0;
  return items.reduce((best,v,i)=>{const delta=v.priority-items[best].priority;return (order==='lower'?delta<0:delta>0)?i:best;},0);
 }
 function parseOperation(text){
  if(text==='(')return {action:'push',value:'(',priority:0};
  if(text===')'||/^(pop|dequeue|undo|print|process)$/.test(text))return {action:'pop'};
  if(/^(peek|front)$/.test(text))return {action:'peek'};
  const match=/^(push|enqueue)\s+(.+)$/.exec(text);if(!match)return null;
  const value=/^(.+):(-?\d+(?:\.\d+)?)$/.exec(match[2]);return {action:'push',value:value?value[1]:match[2],priority:value?Number(value[2]):0};
 }
 function searchState(values,target){return {values:values.slice(),target,lo:0,hi:values.length-1,trace:[],found:null,finished:values.length===0};}
 function searchStep(state){
  const s=structuredClone(state);if(s.finished)return s;
  const lo=s.lo,hi=s.hi,mid=Math.floor((lo+hi)/2),v=s.values[mid],relation=v===s.target?'=':v<s.target?'<':'>';
  if(relation==='='){s.found=mid;s.finished=true;}else if(relation==='<')s.lo=mid+1;else s.hi=mid-1;
  if(s.lo>s.hi)s.finished=true;
  s.trace.push({lo,hi,mid,value:v,relation,next:s.found!==null?'발견':s.finished?'후보 없음':`${s.lo}…${s.hi}`});return s;
 }
 const edges=[['S','X'],['S','Y'],['X','A'],['Y','B'],['X','Y'],['A','B']];
 function route(path,costs){
  const ids=[];let cost=0;
  for(let i=1;i<path.length;i++){const id=edges.findIndex(e=>e.includes(path[i-1])&&e.includes(path[i]));if(id<0)return {valid:false,cost:null,ids:[]};ids.push(id);cost+=costs[id];}
  return {valid:true,cost,ids};
 }
 function paths(source,target,costs){
  const result=[];function visit(path){const end=path.at(-1);if(end===target){result.push({path,...route(path,costs)});return;}for(const e of edges)if(e.includes(end)){const n=e.find(x=>x!==end);if(!path.includes(n))visit([...path,n]);}}
  visit([source]);return result.sort((a,b)=>a.cost-b.cost||a.path.join().localeCompare(b.path.join()));
 }
 function runs(raw){const out=[];for(let i=0;i<raw.length;){let j=i+1;while(j<raw.length&&raw[j]===raw[i])j++;out.push({start:i,end:j-1,count:j-i,value:raw[i]});i=j;}return out;}
 const encode=raw=>runs(raw).map(r=>r.count+r.value).join('');
 function decode(encoded){
  if(!/^(?:[1-9]\d*[A-Z])+$/.test(encoded))return null;
  let out='';for(const m of encoded.matchAll(/([1-9]\d*)([A-Z])/g)){const n=Number(m[1]);if(!Number.isSafeInteger(n)||n>4096||out.length+n>4096)return null;out+=m[2].repeat(n);}return out;
 }
 function schedule(jobs,count){
  const loads=Array(count).fill(0),tracks=Array.from({length:count},()=>[]);
  for(const j of jobs){if(!Number.isInteger(j.core)||j.core<0||j.core>=count||!Number.isInteger(j.ticks)||j.ticks<1)throw Error('Invalid independent task');const start=loads[j.core],end=start+j.ticks;tracks[j.core].push({...j,start,end});loads[j.core]=end;}
  const total=loads.reduce((n,v)=>n+v,0),duration=Math.max(0,...loads);return {tracks,loads,total,duration,speedup:duration?total/duration:0,utilization:duration?total/(duration*count):0,idle:duration*count-total};
 }
 function predict(p,rule){const v=rule.axis==='x'?p.x:rule.axis==='sum'?p.x+p.y:rule.axis==='difference'?p.y-p.x:p.y;return (rule.comparison==='lte'?v<=rule.threshold:v>=rule.threshold)?'B':'A';}
 const api={mean,median,quantile,summary,impute,filter,nextIndex,parseOperation,searchState,searchStep,edges,route,paths,runs,encode,decode,schedule,predict};
 root.OJConcepts=Object.freeze(api);if(typeof module==='object'&&module.exports)module.exports=api;
})(typeof window==='object'?window:globalThis);
