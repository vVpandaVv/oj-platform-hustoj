const assert=require('node:assert/strict'),C=require('../resources/js/concepts.js'),bank=require('../resources/data/examples.json');let checks=0;
function eq(actual,expected,message){assert.deepEqual(actual,expected,message);checks++;}
eq(C.summary([]).mean,null,'no fabricated mean for an empty set');
eq(C.summary([]).min,null,'no fabricated minimum');eq(C.summary([22,23,21,24,3,22,23]).min,3,'original range');eq(C.summary([22,23,21,24,22,23]).min,21,'range after direct exclusion');
eq(C.median([1,9,2,3]),2.5,'even median');eq(C.summary([1,2,3,4,100]).high,7,'explicit interpolated quartiles');
eq(C.impute([0,null,20],'interpolate').values,[0,10,20],'equal spacing');
eq(C.impute([0,null,20],'interpolate',{coordinates:[0,1,4]}).values,[0,5,20],'irregular coordinates');
eq(C.impute([0,null,20],'interpolate',{coordinates:[0,0,4]}).values,[0,null,20],'duplicate coordinates cannot interpolate');
eq(C.impute([null,0,null,20,null],'interpolate').values,[null,0,10,20,null],'no extrapolation');
eq(C.impute([1,null,2,100],'mean').values[1],103/3,'observations only, not synthetic hidden reference');
eq(C.impute([1,null,2,100],'median').values[1],2,'median differs meaningfully');
eq(C.impute(['A',null,'B'],'mode').values,['A',null,'B'],'tied modes remain explicitly unresolved');
eq(C.impute([null,null],'mean').values,[null,null],'no observed data');
eq(C.impute([null,2,null,7,null],'previous').values,[null,2,2,7,7],'forward fill');
eq(C.impute([null,2,null,7,null],'next').values,[2,2,7,7,null],'back fill');
eq(C.impute([1,9,null,9,1,9],'pattern',{period:2}).values[2],1,'same phase average');
eq(C.impute(['A',null],'constant',{constant:'미응답'}).values,['A','미응답'],'categorical constant');
eq(C.impute([1,null,3],'exclude').included,[1,3],'row exclusion differs from retaining missing');
const rows=[{n:1,s:'가'},{n:5,s:'나'},{n:null,s:'가'}],filters=[{key:'n',op:'gte',value:'3'},{key:'s',op:'eq',value:'가'}];
eq(C.filter(rows,filters,'and').map(r=>r.keep),[false,false,false],'AND intersection');
eq(C.filter(rows,filters,'or').map(r=>r.keep),[true,true,true],'OR union');
eq(C.filter(rows,[],'and').filter(r=>r.keep).length,3,'no active condition retains all rows');
const items=[{value:'A',priority:2},{value:'B',priority:5},{value:'C',priority:5}];
eq(C.nextIndex(items,'stack'),2,'LIFO');eq(C.nextIndex(items,'queue'),0,'FIFO');
eq(C.nextIndex(items,'priority','higher'),1,'higher priority with FIFO ties');eq(C.nextIndex(items,'priority','lower'),0,'lower-first convention');
eq(C.nextIndex([],'priority'),-1,'empty structure');
for(const d of bank['data-structure-lab'])for(const op of d.operations)assert(C.parseOperation(op),'supported operation '+op);checks++;
for(const values of [[1],[1,2,2,4],[3,8,10,12,19],Array.from({length:32},(_,i)=>i*2)])for(let target=-1;target<=65;target++){
 let s=C.searchState(values,target);while(!s.finished){const before=s;s=C.searchStep(s);const row=s.trace.at(-1);assert.equal(row.mid,Math.floor((before.lo+before.hi)/2));assert(s.trace.length<=6);}
 assert.equal(s.found!==null,values.includes(target));if(s.found!==null)assert.equal(values[s.found],target);checks++;
}
eq(C.route(['S','X','Y','B','A'],[1,3,5,1,1,2]).cost,5,'edge sum');eq(C.route(['S','A'],[1,3,5,1,1,2]).valid,false,'nonedge');
const paths=C.paths('S','A',[1,3,5,1,1,2]);eq(paths[0].cost,5,'least cost differs from direct 2-hop cost 6');assert(paths.every(p=>new Set(p.path).size===p.path.length));checks++;
for(const raw of ['A','AAAABBBCCCCD','ABABABABABAB','A'.repeat(64),'ZZAAABCCDAA']){eq(C.decode(C.encode(raw)),raw,'lossless round trip');}
eq(C.encode('AB'),'1A1B','singletons are also pairs');eq(C.encode('A'.repeat(12)),'12A','multi-digit count');
for(const bad of ['0A','-1A','A','2Agarbage','9007199254740993A','4097A'])eq(C.decode(bad),null,'reject ambiguous or unbounded decoding');
const jobs=[{id:'A',ticks:6,core:0},{id:'B',ticks:2,core:1},{id:'C',ticks:3,core:0},{id:'D',ticks:1,core:1}],schedule=C.schedule(jobs,2);
eq(schedule.total,12,'work conserved');eq(schedule.duration,9,'makespan');eq(schedule.idle,6,'idle core ticks');eq(schedule.speedup,12/9,'T1/Tp');
eq(C.schedule(jobs.map(j=>({...j,core:0})),1).duration,12,'serial baseline');
eq(C.predict({x:-2,y:3},{axis:'sum',threshold:1,comparison:'gte'}),'B','inclusive boundary');
eq(C.predict({x:4,y:2},{axis:'difference',threshold:0,comparison:'gte'}),'A','y minus x');
for(const d of bank['missing-values'])for(const method of ['hold','mean','median','mode','previous','next','interpolate','pattern','constant','exclude']){
 const result=C.impute(d.values,method,{period:3,constant:d.valueType==='categorical'?'미확인':0});assert.equal(result.values.length,d.values.length);d.values.forEach((v,i)=>{if(v!==null)assert.equal(result.values[i],v);});checks++;
}
console.log('PASS: '+checks+' statistical, data, structure, search, network, RLE and parallel concept checks.');
