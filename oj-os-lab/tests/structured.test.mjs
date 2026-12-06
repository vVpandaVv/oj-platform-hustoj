import test from 'node:test';
import assert from 'node:assert/strict';
import {compileExpression,parseExpression,expressionVariables} from '../resources/js/expression-plan.js';
import {IntroSession} from '../resources/js/intro-model.js';
const end=session=>session.step(2048),listValues=(view,name)=>view.state.lists[name].slots.slice(0,view.state.lists[name].length).map(id=>view.state.ram[id]);
const run=(expression,variables)=>new IntroSession({expression,variables});
const all=session=>Array.from({length:session.view().end+1},(_,index)=>session.goto(index));

test('typed bindings preserve numeric arrays and reject sparse, nested, coerced, oversized and unsafe values',()=>{
    const values=[-0,0.000001,-0.5,999999],normalized=expressionVariables({values,a:2});assert.deepEqual(normalized,{values:[0,0.000001,-0.5,999999],a:2});values[0]=9;assert.equal(normalized.values[0],0);
    const sparse=[];sparse.length=2;sparse[1]=1;const getter=[];Object.defineProperty(getter,0,{enumerable:true,get(){throw new Error('getter ran');}});
    for(const value of [sparse,getter,[[1]],Array(17).fill(1),[NaN],[Infinity],['2'],[0.30000000000000004]])assert.throws(()=>expressionVariables({values:value}));
    const extra=[1];extra.custom=2;assert.throws(()=>expressionVariables({values:extra}));
    const map={x:[],y:[],z:[],...Object.fromEntries(Array.from({length:13},(_,i)=>['a'+i,0]))};assert.equal(Object.keys(expressionVariables(map)).length,16);assert.throws(()=>expressionVariables({x:[],y:[],z:[],w:[]}));
});

test('used lists reserve one fixed header and sixteen fixed cells but prepare only active cells once',()=>{
    const compiled=compileExpression('values[i]+1',{values:[2,4,6],i:1,unused:[9]});assert.equal(compiled.extended,true);assert.equal(compiled.stageCount,null);assert.deepEqual(compiled.stageCountRange,{min:14,max:14});assert.equal(compiled.lists.length,1);
    const list=compiled.lists[0];assert.equal(list.baseAddress,0);assert.equal(list.capacity,16);assert.equal(compiled.slots.find(s=>s.id===list.headerSlot).kind,'list-header');assert.deepEqual(list.slots.map(id=>compiled.slots.find(s=>s.id===id).address),Array.from({length:16},(_,i)=>i+1));
    assert.equal(compiled.slots.find(s=>s.variable==='i').address,17);assert.deepEqual(compiled.inputs.map(input=>input.value),[3,2,4,6,1,1]);assert.equal(compiled.variables.unused[0],9);
    const initial=run('values[i]+1',{values:[2,4,6],i:1}).view();assert.deepEqual(initial.definition.inputSlots,initial.state.input.slots);assert.equal(initial.definition.inputSlots.length,6);assert.equal(initial.definition.extendedMode,true);
});

test('typed syntax permits only indexed elements, read-only length, conditions and explicit list methods',()=>{
    for(const expression of ['values+1','a=values','values=3','values.length=0','a=values.pop()','values.push(1)','values.append()','values.insert(1)','values.pop(0,1)','values.append(1,2)','values.reverse()','if(a){a=1;}','if(a>0&&a<2){a=1;}'])assert.throws(()=>compileExpression(expression,{values:[2],a:1}),expression);
    assert.throws(()=>compileExpression('values[0]',{values:2}));assert.throws(()=>compileExpression('values',{values:[2]}),/원소를 지정/);
    assert.equal(compileExpression('values.length',{values:[2]}).extended,true);assert.equal(compileExpression('if(a>0){}',{a:1}).conditions.length,1);
    assert.equal(compileExpression('if=2; else=3',{if:0,else:0}).extended,undefined);
});

test('extended source limits count both branches while preserving original token and block ranges',()=>{
    const source='if (a > 2) { values[0]=a; } else { values.append(0); }',compiled=compileExpression(source,{a:3,values:[1]});for(const token of compiled.tokens)assert.equal(source.slice(token.start,token.end),token.text);
    const condition=compiled.conditions[0];assert.equal(source.slice(...condition.conditionRange).trim(),'a > 2');assert.equal(source.slice(...condition.thenRange),'{ values[0]=a; }');assert.equal(source.slice(...condition.elseRange),'{ values.append(0); }');
    assert.throws(()=>compileExpression(source.padEnd(257,' '),{a:3,values:[1]}));assert.throws(()=>compileExpression(Array(17).fill('values.pop()').join(';'),{values:[]}));
    const nested=depth=>Array(depth).fill('if(a>0){').join('')+'values.pop();'+'}'.repeat(depth);assert.doesNotThrow(()=>compileExpression(nested(4),{a:1,values:[1]}));assert.throws(()=>compileExpression(nested(5),{a:1,values:[1]}));
    assert.equal(parseExpression('values['+Array(33).fill('1').join('+')+']',{values:[1]}).operationCount,32);assert.throws(()=>compileExpression('values['+Array(34).fill('1').join('+')+']',{values:[1]}));
});

test('all six comparisons use real read, compare and branch states and execute only the selected block',()=>{
    for(const [operator,a,b,result] of [['>',3,2,true],['>=',2,2,true],['<',1,2,true],['<=',3,2,false],['==',2,2,true],['!=',2,2,false]]){
        const session=run(`if(a${operator}b){c=7;}else{c=9;}`,{a,b,c:0}),views=all(session),read=views.find(v=>v.step.operation==='read'&&v.state.cpu.operation==='compare'),compared=views.find(v=>v.step.operation==='compare'),branch=views.find(v=>v.step.operation==='branch');
        assert.equal(read.state.condition.result,null);assert.equal(compared.state.condition.result,result);assert.equal(compared.state.condition.selection,null);assert.equal(branch.state.condition.selection,result?'then':'else');assert.equal(branch.state.branchHistory.length,1);assert.equal(branch.step.focus.skippedRanges.length,1);assert.equal(views.at(-1).state.output.value,result?7:9);
        assert.equal(views.filter(v=>v.step.focus.assignment).length,1);assert.equal(compared.state.cpu.result,null);
    }
});

test('unselected arithmetic and index faults are never evaluated but invalid syntax is still rejected',()=>{
    const session=run('if(a>2){b=1/0; values[99]=1;}else{b=0;}',{a:1,b:4,values:[2]}),final=end(session);assert.equal(final.state.fault,null);assert.equal(final.state.output.value,0);assert.equal(all(session).some(v=>v.step.operation==='divide'),false);assert.equal(all(session).some(v=>v.step.focus.phase==='index'),false);
    assert.throws(()=>run('if(a>2){b=missing;}else{b=0;}',{a:1,b:4}));
    const emptySession=run('if(a>2){b=7;}',{a:1,b:4}),empty=end(emptySession);
    assert.equal(empty.state.status,'complete');assert.equal(empty.state.output.value,null);assert.equal(empty.step.operation,'branch');assert.match(empty.step.reason,/선택한 경로의 문장을 모두 실행/);assert.ok(all(emptySession).every(v=>v.step.to!=='output'));
});

test('conditions compare exact fractions without artificial cross-product overflow and retain nested branch history',()=>{
    const source='if((999999/999998)*(999999/999998)>(999998/999999)*(999998/999999)){a=1;}else{a=0;}',final=end(run(source,{a:0}));assert.equal(final.state.output.value,1);assert.equal(final.state.fault,null);
    const nested=end(run('if(a>0){if(a==1){b=7;}else{b=9;}}else{b=0;}',{a:1,b:0}));assert.equal(nested.state.output.value,7);assert.equal(nested.state.branchHistory.length,2);assert.deepEqual(nested.state.branchHistory.map(entry=>entry.selection),['then','then']);
});

test('dynamic element reads and writes show two address phases and use an updated live scalar index',()=>{
    const session=run('i=i+1; values[i]=values[i]+1',{i:0,values:[2,4,6]}),views=all(session),final=views.at(-1),list=final.state.lists.values;assert.equal(final.state.output.value,5);assert.deepEqual(listValues(final,'values'),[2,5,6]);
    const indexes=views.filter(v=>v.step.focus.phase==='index');assert.equal(indexes.length,2);for(const view of indexes){assert.equal(view.state.index.index,1);assert.equal(view.state.index.slot,list.slots[1]);assert.equal(view.state.index.address,list.baseAddress+2);}
    const write=views.find(v=>v.step.focus.assignment&&v.step.focus.resultSlot===list.slots[1]);assert.equal(write.step.before.ram[list.slots[1]],4);assert.equal(write.state.ram[list.slots[1]],5);
});

test('invalid fractional, negative, empty, and out-of-range indices fault at address resolution without a write',()=>{
    for(const [values,i,code] of [[[2],0.5,'INDEX_NOT_INTEGER'],[[2],-1,'INDEX_RANGE'],[[2],1,'INDEX_RANGE'],[[],0,'INDEX_RANGE']]){
        const session=run('values[i]=7',{values,i}),failed=end(session);assert.equal(failed.state.fault.code,code);assert.equal(failed.step.focus.phase,'index');assert.deepEqual(listValues(failed,'values'),values);assert.equal(failed.state.output.value,null);assert.equal(all(session).some(v=>v.step.focus.assignment),false);
    }
    const failed=end(run('values.pop(); a=values[2]',{values:[2,4,6],a:7}));assert.equal(failed.state.fault.code,'INDEX_RANGE');assert.deepEqual(listValues(failed,'values'),[2,4]);const a=failed.definition.slots.find(slot=>slot.variable==='a');assert.equal(failed.state.ram[a.id],7);
});

test('append writes a fixed empty cell before recording its length header and outputs the resulting array',()=>{
    const session=run('values.append(8)',{values:[2,4,6]}),views=all(session),final=views.at(-1),list=final.state.lists.values;assert.equal(final.end,12);assert.deepEqual(final.state.output.value,[2,4,6,8]);assert.deepEqual(final.state.exact.output,[2,4,6,8].map(n=>({numerator:n,denominator:1})));
    const written=views.find(v=>v.step.operation==='write'&&v.state.mutation?.phase==='write');assert.equal(written.state.ram[list.slots[3]],8);assert.equal(written.state.ram[list.headerSlot],3);assert.equal(written.state.lists.values.length,3);
    const header=views.find(v=>v.step.operation==='length');assert.equal(header.state.ram[list.headerSlot],4);assert.equal(header.state.lists.values.length,4);assert.deepEqual(session.export().variables,{values:[2,4,6]});
    const addressing=views.find(v=>v.step.focus.phase==='index');assert.equal(addressing.step.focus.mutationId,addressing.state.mutation.id);assert.equal(addressing.state.mutation.phase,'index');
    const fractions=end(run('values.append(1/3); values.insert(0,values[0]); values.pop(1)',{values:[0.1]}));assert.deepEqual(fractions.state.output.value,[0.1,1/3]);assert.deepEqual(fractions.state.exact.output,[{numerator:1,denominator:10},{numerator:1,denominator:3}]);
});

test('insert shifts backward and captures an element-valued argument before its original cell is overwritten',()=>{
    const session=run('values.insert(0,values[1])',{values:[2,4,6]}),views=all(session),final=views.at(-1);assert.deepEqual(final.state.output.value,[4,2,4,6]);assert.equal(final.end,21);
    assert.deepEqual(views.filter(v=>v.step.operation==='write'&&v.step.focus.shift).map(v=>[v.step.focus.shift.fromIndex,v.step.focus.shift.toIndex]),[[2,3],[1,2],[0,1]]);
    assert.equal(final.state.lists.values.baseAddress,0);assert.deepEqual(end(run('values.insert(values.length,7)',{values:[2]})).state.output.value,[2,7]);
});

test('pop shifts forward, clears the tail, updates the header last, and keeps the removed value as observation only',()=>{
    const session=run('values.pop(0)',{values:[2,4,6]}),views=all(session),final=views.at(-1),list=final.state.lists.values;assert.deepEqual(final.state.output.value,[4,6]);assert.equal(final.state.mutation.removed,2);assert.equal(final.end,17);
    assert.deepEqual(views.filter(v=>v.step.operation==='write'&&v.step.focus.shift).map(v=>[v.step.focus.shift.fromIndex,v.step.focus.shift.toIndex]),[[1,0],[2,1]]);
    const clear=views.find(v=>v.step.operation==='clear');assert.equal(clear.state.ram[list.slots[2]],null);assert.equal(clear.state.ram[list.headerSlot],3);assert.equal(final.state.ram[list.headerSlot],2);
    assert.deepEqual(end(run('values.pop()',{values:[2,4,6]})).state.output.value,[2,4]);assert.equal(end(run('values.pop()',{values:[]})).state.fault.code,'INDEX_RANGE');
});

test('capacity and argument faults occur before any shift or length change',()=>{
    for(const expression of ['values.append(7)','values.insert(0,7)']){const values=Array.from({length:16},(_,i)=>i),session=run(expression,{values}),failed=end(session);assert.equal(failed.state.fault.code,'LIST_CAPACITY');assert.deepEqual(listValues(failed,'values'),values);assert.equal(all(session).some(v=>v.step.focus.shift),false);assert.equal(failed.state.lists.values.length,16);}
    const failed=end(run('values.insert(0,1/0)',{values:[2,4]}));assert.equal(failed.state.fault.code,'DIVISION_BY_ZERO');assert.deepEqual(listValues(failed,'values'),[2,4]);
});

test('read-only length reflects earlier mutations and can guard an empty pop without evaluating it',()=>{
    const empty=end(run('if(values.length>0){values.pop();}',{values:[]}));assert.equal(empty.state.fault,null);assert.equal(empty.state.output.value,null);assert.equal(empty.state.condition.result,false);
    const session=run('values.append(7); a=values.length; values.pop();',{values:[],a:0}),final=end(session);assert.deepEqual(final.state.output.value,[]);const a=final.definition.slots.find(slot=>slot.variable==='a');assert.equal(final.state.ram[a.id],1);assert.equal(final.state.lists.values.length,0);
});

test('the combined conditional insertion and removal lesson uses live operands and preserves skipped errors',()=>{
    const source='a=a+1; if(a>2){values.insert(1,a); b=values[1]*2;}else{b=values[99];}; values.pop(0)',session=run(source,{a:2,b:0,values:[2,4,6]}),final=end(session);assert.equal(final.end,50);assert.deepEqual(final.state.output.value,[3,4,6]);const b=final.definition.slots.find(slot=>slot.variable==='b');assert.equal(final.state.ram[b.id],6);assert.equal(final.state.condition.result,true);assert.equal(final.state.fault,null);assert.deepEqual(session.export().variables,{a:2,b:0,values:[2,4,6]});
});

test('every selected condition, list shift, and fault boundary rewinds and restores from immutable initial bindings',()=>{
    for(const [expression,variables] of [['if(a>2){values.append(a);}else{values.pop();}',{a:3,values:[2]}],['values.insert(0,values[1])',{values:[2,4,6]}],['values.pop(0)',{values:[2,4,6]}],['values[i]=values[i]+1',{values:[2,4],i:1}],['values.pop(); a=values[9]',{values:[2,4],a:7}]]){
        const session=run(expression,variables),final=end(session);for(let cursor=0;cursor<=final.end;cursor++){const selected=session.goto(cursor),saved=JSON.parse(JSON.stringify(session.export())),restored=IntroSession.load(saved);assert.deepEqual(saved,{example:'flow',expression,variables,cursor});assert.deepEqual(restored.view(),selected);assert.deepEqual(end(restored),final);}
    }
});

test('extended snapshots isolate lists and branch records and accept only their larger bounded step count',()=>{
    const session=run('if(a>2){values.append(a);}else{values.pop();}',{a:3,values:[2]}),view=end(session),original=cloneView(view);view.state.lists.values.slots[0]='fake';view.state.branchHistory[0].selectedRanges[0][0]=999;view.definition.variables.values[0]=999;session.export().variables.values[0]=999;assert.deepEqual(session.view(),original);assert.throws(()=>session.step(2049));assert.throws(()=>new IntroSession().step(257));assert.throws(()=>IntroSession.load({...session.export(),cursor:session.view().end+1}));
    function cloneView(value){return structuredClone(value);}
});
