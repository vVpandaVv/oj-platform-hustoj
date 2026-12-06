import test from 'node:test';
import assert from 'node:assert/strict';
import {compileExpression} from '../resources/js/expression-plan.js';
import {IntroSession} from '../resources/js/intro-model.js';
const run=(expression,variables)=>new IntroSession({expression,variables}),finish=session=>session.step(2048);
const scalar=(view,name)=>view.state.ram[view.definition.slots.find(slot=>slot.variable===name).id];
const frames=session=>Array.from({length:session.view().end+1},(_,index)=>session.goto(index));
const sumSource='while(i<values.length){sum=sum+values[i]; i=i+1;}',sumValues={values:[2,4,6],i:0,sum:0};

test('while compilation records stable loop ranges, writable body cells, and bounded dynamic length',()=>{
    const compiled=compileExpression(sumSource,sumValues);assert.equal(compiled.extended,true);assert.equal(compiled.loops.length,1);assert.equal(compiled.stageCountRange.max,2048);assert.equal(compiled.inputs.length,7);
    const loop=compiled.loops[0];assert.equal(sumSource.slice(...loop.conditionRange),'i<values.length');assert.equal(sumSource.slice(...loop.bodyRange),'{sum=sum+values[i]; i=i+1;}');assert.deepEqual(loop.writtenSlots.map(id=>compiled.slots.find(slot=>slot.id===id).variable),['sum','i']);assert.equal(compiled.conditions.find(condition=>condition.id===loop.id).kind,'while');
    assert.equal(compileExpression('while=2; if=3; else=4',{while:0,if:0,else:0}).extended,undefined);
    for(const source of ['while(i){i=i+1;}','while(i<2)i=i+1;','while(i<2){}else{}','while(i<2){break;}','while(i<2){continue;}'])assert.throws(()=>compileExpression(source,{i:0}));
    const depth=count=>'while(i<2){'.repeat(count)+'i=i+1;'+'}'.repeat(count);assert.doesNotThrow(()=>compileExpression(depth(4),{i:0}));assert.throws(()=>compileExpression(depth(5),{i:0}));
});

test('the list sum loop checks four times, enters three times, and returns to its condition after each body',()=>{
    const session=run(sumSource,sumValues),views=frames(session),final=views.at(-1),loopId=final.definition.loops[0].id;assert.equal(final.end,58);assert.equal(scalar(final,'sum'),12);assert.equal(scalar(final,'i'),3);assert.equal(final.state.output.value,3);assert.equal(final.state.loopEntries,3);assert.deepEqual(final.state.loopStack,[]);
    assert.deepEqual(final.state.loop,{id:loopId,activation:1,iteration:3,completed:3,check:4,phase:'exit'});
    const checks=views.filter(v=>v.step.operation==='control'&&v.step.focus.conditionId===loopId);assert.equal(checks.length,4);for(const check of checks){assert.equal(check.state.condition.result,null);assert.equal(check.state.condition.selection,null);assert.deepEqual(check.state.condition.skippedRanges,[]);assert.equal(check.state.loop.phase,'check');}
    const branches=views.filter(v=>v.step.operation==='branch');assert.deepEqual(branches.map(v=>v.state.condition.selection),['body','body','body','exit']);assert.deepEqual(branches.map(v=>v.step.focus.loopIteration),[1,2,3,3]);
    const backs=views.filter(v=>v.step.focus.phase==='loop-back');assert.deepEqual(backs.map(v=>v.state.loop.completed),[1,2,3]);assert.equal(views.filter(v=>v.step.focus.phase==='index').length,3);assert.equal(views.at(-3).step.focus.phase,'branch');assert.equal(views.at(-3).state.condition.result,false);assert.equal(views.at(-3).state.loop.phase,'exit');
    for(let index=1;index<views.length;index++)assert.deepEqual(views[index].step.before,views[index-1].state);
    assert.equal(session.goto(32).step.focus.assignment,true);assert.equal(scalar(session.view(),'sum'),6);assert.deepEqual(session.export().variables,sumValues);
});

test('zero-entry loops skip faulty body work and finish normally at their false branch',()=>{
    const session=run('while(i<0){values[99]=1/0;}',{i:0,values:[2]}),views=frames(session),final=views.at(-1);assert.equal(final.state.status,'complete');assert.equal(final.state.loopEntries,0);assert.equal(final.state.loop.check,1);assert.equal(final.state.loop.iteration,0);assert.equal(final.state.loop.phase,'exit');assert.equal(final.state.output.value,null);assert.equal(final.step.focus.phase,'branch');assert.equal(views.some(v=>v.step.operation==='divide'||v.step.focus.phase==='index'),false);
});

test('nested while and if use a global entry budget and prune selections when the enclosing loop checks again',()=>{
    const source='while(i<2){j=0;while(j<2){if(j==0){values.append(i);}else{sum=sum+values[i];};j=j+1;};i=i+1;}',session=run(source,{i:0,j:0,sum:0,values:[]}),views=frames(session),final=views.at(-1);assert.equal(scalar(final,'i'),2);assert.equal(scalar(final,'j'),2);assert.equal(scalar(final,'sum'),1);assert.equal(final.state.loopEntries,6);assert.equal(final.state.lists.values.length,2);assert.deepEqual(final.state.loopStack,[]);
    const [outer,inner]=final.definition.loops,outerSecond=views.find(v=>v.step.operation==='control'&&v.step.focus.conditionId===outer.id&&v.state.loop.check===2);assert.deepEqual(outerSecond.state.branchHistory,[]);
    const innerExits=views.filter(v=>v.step.operation==='branch'&&v.step.focus.conditionId===inner.id&&v.state.condition.selection==='exit');assert.equal(innerExits.length,2);for(const exit of innerExits){assert.equal(exit.step.focus.loopId,inner.id);assert.equal(exit.state.loop.id,inner.id);assert.equal(exit.state.loopStack.at(-1).id,outer.id);}
    assert.deepEqual([...new Set(innerExits.map(v=>v.state.loop.activation))],[2,3]);assert.equal(final.state.branchHistory.length,1);assert.equal(final.state.branchHistory[0].id,outer.id);assert.equal(final.state.branchHistory[0].selection,'exit');
});

test('a loop rereads list length after each pop and leaves fixed addresses and the final empty output intact',()=>{
    const session=run('while(values.length>0){values.pop();}',{values:[2,4,6]}),views=frames(session),final=views.at(-1);assert.equal(final.end,44);assert.deepEqual(final.state.output.value,[]);assert.deepEqual(final.state.exact.output,[]);assert.equal(final.state.lists.values.length,0);assert.equal(final.state.loop.iteration,3);
    assert.deepEqual(views.filter(v=>v.step.operation==='read'&&v.state.cpu.operation==='compare').map(v=>v.state.condition.left),[3,2,1,0]);assert.equal(views.filter(v=>v.step.focus.phase==='clear').length,3);const address=final.definition.lists[0].baseAddress;for(const view of views)assert.equal(view.definition.lists[0].baseAddress,address);
});

test('loop arithmetic stays exact and a selected body fault keeps earlier committed state',()=>{
    const fractional=finish(run('while(i<3){sum=sum+1/3;i=i+1;}',{i:0,sum:0})),sum=fractional.definition.slots.find(slot=>slot.variable==='sum');assert.deepEqual(fractional.state.exact.ram[sum.id],{numerator:1,denominator:1});assert.equal(scalar(fractional,'sum'),1);assert.equal(scalar(fractional,'i'),3);
    const session=run('while(i<3){i=i+1;values[i]=7;}',{i:0,values:[2]}),failed=finish(session);assert.equal(failed.state.fault.code,'INDEX_RANGE');assert.equal(scalar(failed,'i'),1);assert.equal(failed.state.loop.iteration,1);assert.equal(failed.state.loop.completed,0);assert.equal(failed.state.loopEntries,1);assert.equal(failed.state.output.value,null);assert.equal(failed.definition.steps.some(step=>step.focus.phase==='loop-back'),false);
});

test('the 129th true check produces a separate LOOP_LIMIT frame after 128 completed bodies',()=>{
    for(const [source,expectedEnd,expectedI] of [['while(i>=0){}',647,0],['while(i<999999){i=i+1;}',1160,128]]){
        const session=run(source,{i:0}),failed=finish(session);assert.equal(failed.end,expectedEnd);assert.equal(failed.state.fault.code,'LOOP_LIMIT');assert.equal(failed.step.operation,'loop-limit');assert.equal(failed.step.focus.phase,'limit');assert.equal(failed.state.loopEntries,128);assert.equal(failed.state.loop.iteration,128);assert.equal(failed.state.loop.completed,128);assert.equal(failed.state.loop.check,129);assert.equal(scalar(failed,'i'),expectedI);assert.deepEqual(failed.step.before.ram,failed.state.ram);assert.deepEqual(failed.step.before.cpu,failed.state.cpu);assert.deepEqual(failed.step.before.exact.cpu,failed.state.exact.cpu);
        const pending=session.previous();assert.equal(pending.step.operation,'branch');assert.equal(pending.state.loop.phase,'pending');assert.equal(pending.state.condition.result,true);assert.equal(pending.state.condition.selection,'body');assert.deepEqual(session.step(),failed);assert.deepEqual(IntroSession.load(session.export()).view(),failed);
    }
    const nested=finish(run('while(i<999999){j=0;while(j<2){j=j+1;};i=i+1;}',{i:0,j:0}));assert.equal(nested.state.fault.code,'LOOP_LIMIT');assert.equal(nested.state.loopEntries,128);assert.equal(nested.state.loopStack.length,2);assert.equal(scalar(nested,'i'),42);assert.equal(scalar(nested,'j'),1);
});

test('STEP_LIMIT reserves frame 2048 and preserves a partially shifted list and the CPU copy buffer',()=>{
    const source='while(i<999999){values.insert(0,1);values.pop();i=i+1;}',variables={i:0,values:Array(15).fill(2)},session=run(source,variables),failed=finish(session);assert.equal(failed.end,2048);assert.equal(failed.state.fault.code,'STEP_LIMIT');assert.equal(failed.step.index,2048);assert.equal(failed.step.operation,'step-limit');assert.equal(failed.step.focus.phase,'limit');assert.equal(failed.state.loopEntries<128,true);assert.deepEqual(failed.step.before.ram,failed.state.ram);assert.deepEqual(failed.step.before.lists,failed.state.lists);assert.deepEqual(failed.step.before.cpu,failed.state.cpu);assert.deepEqual(failed.step.before.exact,failed.state.exact);assert.equal(typeof failed.state.cpu.result,'number');assert.equal(failed.state.lists.values.length,15);assert.equal(failed.state.ram[failed.state.lists.values.headerSlot],15);assert.deepEqual(session.export().variables,variables);
    assert.equal(session.previous().state.status,'running');assert.deepEqual(session.step(),failed);assert.deepEqual(IntroSession.load(session.export()).view(),failed);assert.throws(()=>session.goto(2049));
});

test('all normal loop boundaries and selected limit checkpoints restore the same deterministic path',()=>{
    for(const [source,variables] of [[sumSource,sumValues],['while(i<2){sum=sum+values[i];i=i+1;}',sumValues],['while(values.length>0){values.pop();}',{values:[2,4]}],['while(i<0){i=i+1;}',{i:0}]]){
        const session=run(source,variables),final=finish(session);for(let cursor=0;cursor<=final.end;cursor++){const selected=session.goto(cursor),saved=JSON.parse(JSON.stringify(session.export())),restored=IntroSession.load(saved);assert.deepEqual(saved,{example:'flow',expression:source,variables,cursor});assert.deepEqual(restored.view(),selected);assert.deepEqual(finish(restored),final);}
    }
});

test('loop metadata and histories are isolated and non-loop state and limit contracts stay unchanged',()=>{
    const session=run(sumSource,sumValues),view=finish(session),expected=structuredClone(view);view.definition.loops[0].writtenSlots[0]='fake';view.state.loop.iteration=99;view.state.loopHistory[0].phase='fake';view.state.branchHistory[0].selection='fake';assert.deepEqual(session.view(),expected);
    const old=finish(run('if(i>0){i=i+1;}',{i:0}));assert.equal(Object.hasOwn(old.definition,'loops'),false);assert.equal(Object.hasOwn(old.state,'loop'),false);assert.equal(Object.hasOwn(old.step.focus,'loopId'),false);assert.throws(()=>new IntroSession().step(257));
    const after=finish(run('while(i<1){i=i+1;};sum=9;',{i:0,sum:0}));assert.equal(after.state.loop.phase,'exit');assert.equal(after.step.focus.loopId,null);assert.equal(after.state.output.value,9);
});
