import test from 'node:test';
import assert from 'node:assert/strict';
import {compileExpression} from '../resources/js/expression-plan.js';
import {IntroSession} from '../resources/js/intro-model.js';

const run=(expression,variables={})=>new IntroSession({expression,variables}),finish=session=>session.step(2048);
const scalar=(view,name)=>{const slot=view.definition.slots.find(slot=>slot.variable===name);return slot?view.state.ram[slot.id]:undefined;};
const frames=session=>Array.from({length:session.view().end+1},(_,cursor)=>session.goto(cursor));
const forSource='for(i=0;i<values.length;i=i+1){sum=sum+values[i];}',initial={values:[2,4,6],i:0,sum:0};
const totalSource='function total(items){let acc=0; let j=0; for(j=0;j<items.length;j=j+1){acc=acc+items[j];} return acc;} sum=total(values);';

test('for compilation records separate header ranges and all writable cells without changing old while mode',()=>{
    const c=compileExpression(forSource,initial),loop=c.loops[0];assert.equal(c.procedural,true);assert.equal(c.inputs.length,8);assert.equal(loop.kind,'for');
    for(const [field,text] of [['initRange','i=0'],['testRange','i<values.length'],['updateRange','i=i+1']])assert.equal(forSource.slice(...loop[field]),text);
    assert.deepEqual(loop.writtenSlots.map(id=>c.slots.find(slot=>slot.id===id).variable),['sum','i']);assert.deepEqual(loop.writtenBindings,['sum','i']);
    c.statements.forEach((s,index)=>assert.equal(s.index,index));assert.equal(compileExpression('while(i<values.length){sum=sum+values[i];i=i+1;}',initial).procedural,undefined);
});

test('for executes initialization once, then test body update and back, with no update on the false exit',()=>{
    const session=run(forSource,initial),all=frames(session),last=all.at(-1);assert.equal(last.end,62);assert.equal(scalar(last,'sum'),12);assert.equal(scalar(last,'i'),3);assert.equal(last.state.output.value,3);
    assert.equal(all.filter(v=>v.step.focus.assignment&&v.step.focus.loopPart==='init').length,1);assert.equal(all.filter(v=>v.step.focus.assignment&&v.step.focus.loopPart==='body').length,3);assert.equal(all.filter(v=>v.step.focus.assignment&&v.step.focus.loopPart==='update').length,3);assert.equal(all.filter(v=>v.step.operation==='loop-back').length,3);
    const checks=all.filter(v=>v.step.operation==='compare');assert.deepEqual(checks.map(v=>v.state.condition.result),[true,true,true,false]);assert.ok(checks.every(v=>v.step.focus.loopPart==='test'));
    const exit=all.at(-3);assert.equal(exit.state.loop.phase,'exit');assert.equal(exit.step.focus.loopPart,'test');assert.equal(exit.state.loop.completed,3);
    for(let i=1;i<all.length;i++)assert.deepEqual(all[i].step.before,all[i-1].state);
});

test('zero-entry for runs only its initializer and four test phases while skipping a faulty body',()=>{
    const all=frames(run('for(i=0;i<0;i=i+1){sum=1/0;}',{i:9,sum:0})),last=all.at(-1);assert.equal(last.state.status,'complete');assert.equal(scalar(last,'i'),0);assert.equal(scalar(last,'sum'),0);assert.equal(last.state.loopEntries,0);assert.equal(all.some(v=>v.step.operation==='divide'||v.step.focus.loopPart==='update'),false);
});

test('forward function calls copy numeric arguments into a real physical stack frame and return through its caller slot',()=>{
    const source='sum=add(2,4); function add(x,y){return x+y;}',session=run(source,{sum:0}),all=frames(session),last=all.at(-1);assert.equal(last.end,22);assert.equal(last.state.output.value,6);assert.equal(last.state.calls,1);
    const push=all.find(v=>v.step.focus.phase==='frame-push'),frame=push.state.callStack[0],meta=last.definition.functions[0];assert.equal(meta.frameSize,4);assert.equal(frame.base,last.definition.stack.baseAddress);assert.equal(push.state.ram.stack0,source.indexOf(');')+1);assert.equal(push.state.stackCells[0].frameId,frame.id);
    const writes=all.filter(v=>v.step.focus.phase==='parameter');assert.deepEqual(writes.map(v=>v.state.ram[v.step.focus.resultSlot]),[2,4]);assert.deepEqual(writes.map(v=>v.step.focus.resultSlot),[frame.params.x,frame.params.y]);
    for(const v of all)for(const cell of v.state.stackCells){assert.equal(cell.value,v.state.ram[cell.slot]);assert.deepEqual(cell.exact,v.state.exact.ram[cell.slot]);assert.equal(cell.address,last.definition.stack.baseAddress+cell.index);}
    const pop=all.find(v=>v.step.focus.phase==='frame-pop');assert.deepEqual(pop.step.focus.stackSlots,frame.slots);assert.equal(pop.step.before.callStack.length,1);assert.equal(pop.state.callStack.length,0);assert.ok(frame.slots.every(slot=>pop.state.ram[slot]===null));
    assert.equal(last.state.stackTop,0);assert.deepEqual(last.state.callStack,[]);assert.equal(last.state.lastCall.result.value,6);
});

test('the total function reads list parameters by reference and keeps numeric locals in separate stack cells',()=>{
    const session=run(totalSource,{sum:0,values:[2,4,6],i:0}),all=frames(session),last=all.at(-1);assert.equal(last.end,80);assert.equal(last.state.output.value,12);assert.deepEqual(session.export().variables,{sum:0,values:[2,4,6],i:0});
    const parameter=all.find(v=>v.step.focus.phase==='parameter'),frame=parameter.state.callStack[0],pointer=frame.params.items,list=last.definition.lists[0];assert.equal(parameter.state.ram[pointer],list.baseAddress);assert.equal(parameter.state.stackCells.find(cell=>cell.slot===pointer).alias,'values');assert.notEqual(pointer,list.headerSlot);
    const accesses=all.filter(v=>v.step.focus.phase==='index');assert.deepEqual(accesses.map(v=>v.state.index.slot),list.slots.slice(0,3));assert.deepEqual(accesses.map(v=>v.state.index.list),['values','values','values']);
    const accWrites=all.filter(v=>v.step.focus.phase==='write'&&v.step.focus.resultSlot===frame.locals.acc);assert.deepEqual(accWrites.map(v=>v.state.ram[frame.locals.acc]),[0,2,6,12]);assert.deepEqual(last.definition.loops[0].writtenBindings,['acc','j']);
    const resume=all.find(v=>v.step.focus.phase==='call-resume');assert.equal(resume.state.cpu.result,12);assert.equal(resume.state.callStack.length,0);
});

test('list arguments mutate the same global fixed addresses while numeric arguments remain copied',()=>{
    const source='function change(items,n){items.append(n); n=n+1; return n;} out=change(values,a);',last=finish(run(source,{out:0,values:[2],a:4}));assert.equal(last.state.output.value,5);assert.equal(scalar(last,'a'),4);const list=last.state.lists.values;assert.equal(list.length,2);assert.deepEqual(list.slots.slice(0,2).map(id=>last.state.ram[id]),[2,4]);assert.equal(last.state.ram[list.headerSlot],2);
});

test('an indexed assignment rechecks live length at its final write after a right-side function changes the list',()=>{
    for(const [values,index] of [[[2,4],1],[[2],0]]){
        const variables={values},source=`function cut(){values.pop();return 9;} values[${index}]=cut();`,session=run(source,variables),failed=finish(session),list=failed.state.lists.values;
        assert.equal(failed.state.fault.code,'INDEX_RANGE');assert.equal(failed.step.focus.phase,'write');assert.equal(failed.step.focus.assignment,true);assert.equal(list.length,values.length-1);assert.equal(failed.state.ram[list.slots[index]],null);assert.equal(failed.state.ram[list.headerSlot],values.length-1);assert.equal(failed.state.output.value,null);assert.equal(failed.state.callStack.length,0);assert.deepEqual(failed.step.before.ram,failed.state.ram);assert.equal(failed.step.focus.listAccesses.find(access=>access.mode==='write').length,list.length);assert.deepEqual(session.export().variables,variables);assert.deepEqual(IntroSession.load(session.export()).view(),failed);assert.deepEqual(session.previous().step.after.ram,failed.state.ram);assert.deepEqual(session.step(),failed);
    }
    const inserted=finish(run('function add(){values.insert(0,7);i=0;return 9;} values[i]=add();',{values:[2,4],i:1})),list=inserted.state.lists.values;assert.equal(inserted.state.status,'complete');assert.equal(inserted.state.output.value,9);assert.equal(scalar(inserted,'i'),0);assert.equal(list.length,3);assert.deepEqual(list.slots.slice(0,3).map(slot=>inserted.state.ram[slot]),[7,9,4]);
    const arithmetic=finish(run('function cut(){values.pop();return 9;} values[1]=1+cut();',{values:[2,4]}));assert.equal(arithmetic.state.fault.code,'INDEX_RANGE');assert.equal(arithmetic.step.focus.phase,'write');assert.equal(arithmetic.state.ram[arithmetic.state.lists.values.slots[1]],null);
});

test('binary left operands are captured before a right-side call can alter their global or indexed source',()=>{
    const source='function inc(){a=a+1;return a;} b=a+inc();',all=frames(run(source,{a:3,b:0})),last=all.at(-1),capture=all.find(v=>v.step.focus.phase==='operand-capture');assert.equal(last.end,20);assert.equal(scalar(last,'a'),4);assert.equal(scalar(last,'b'),7);assert.equal(capture.state.ram[capture.step.focus.resultSlot],3);assert.equal(capture.step.before.ram[capture.step.focus.resultSlot],null);
    const list=finish(run('function inc(){values[0]=9;return 2;} b=values[0]+inc();',{values:[3],b:0}));assert.equal(scalar(list,'b'),5);assert.equal(list.state.ram[list.state.lists.values.slots[0]],9);
});

test('each argument is captured left to right before evaluating the following argument',()=>{
    const source='function inc(){a=a+1;return a;} function pair(x,y){return x*10+y;} b=pair(a,inc());',all=frames(run(source,{a:3,b:0})),last=all.at(-1);assert.equal(scalar(last,'a'),4);assert.equal(last.state.output.value,34);const args=all.filter(v=>v.step.focus.phase==='argument'&&v.step.focus.functionId==='pair');assert.deepEqual(args.map(v=>v.step.token),[3,4]);
});

test('condition operands and earlier mutation arguments retain captured values across side-effect calls',()=>{
    const cond=finish(run('function inc(){a=a+1;return 4;} if(a==inc()){b=9;}else{b=7;}',{a:3,b:0}));assert.equal(scalar(cond,'a'),4);assert.equal(scalar(cond,'b'),7);assert.equal(cond.state.condition.left,3);assert.equal(cond.state.condition.right,4);
    const session=run('function pos(){i=1;values.append(9);return 7;} values.insert(i,pos());',{i:0,values:[2,4]}),all=frames(session),last=all.at(-1),list=last.state.lists.values;assert.deepEqual(last.state.output.value,[7,2,4,9]);assert.equal(scalar(last,'i'),1);const outer=all.filter(v=>v.step.focus.mutationId===last.definition.statements.at(-1).id);assert.ok(outer.filter(v=>['index','write','length'].includes(v.step.focus.phase)).every(v=>v.state.mutation.id===v.step.focus.mutationId));assert.equal(list.length,4);
});

test('recursive functions keep each invocation parameter and arithmetic workspace distinct',()=>{
    const source='function fact(n){if(n<=1){return 1;} return n*fact(n-1);} sum=fact(5);',all=frames(run(source,{sum:0})),last=all.at(-1);assert.equal(last.end,106);assert.equal(last.state.output.value,120);assert.equal(last.state.calls,5);const deepest=all.find(v=>v.state.callStack.length===5&&v.state.ram[v.state.callStack.at(-1).params.n]===1);assert.equal(new Set(deepest.state.callStack.flatMap(frame=>frame.slots)).size,25);assert.deepEqual(deepest.state.callStack.map(frame=>deepest.state.ram[frame.params.n]),[5,4,3,2,1]);assert.equal(last.state.stackTop,0);assert.ok(last.state.stackCells.every(cell=>cell.frameId===null));
});

test('return inside a callee for skips its update and back and restores the caller loop',()=>{
    const source='function first(n){for(j=0;j<3;j=j+1){return n;}return 9;} for(i=0;i<2;i=i+1){sum=sum+first(2);}',all=frames(run(source,{j:0,i:0,sum:0})),last=all.at(-1),callee=last.definition.loops.find(loop=>loop.scope==='first');assert.equal(scalar(last,'sum'),4);assert.equal(scalar(last,'j'),0);assert.equal(scalar(last,'i'),2);assert.equal(last.state.loopStack.length,0);assert.equal(all.some(v=>v.step.focus.loopId===callee.id&&['update','back'].includes(v.step.focus.loopPart)),false);const pops=all.filter(v=>v.step.focus.phase==='frame-pop');assert.ok(pops.every(v=>v.state.loopStack.length===1&&v.state.loopStack[0].id!==callee.id));assert.equal(last.state.loop.completed,2);
});

test('sequential calls reuse LIFO physical addresses and free prior local values before the next call',()=>{
    const all=frames(run('function f(n){let x=n+1;return x;} a=f(2);b=f(7);',{a:0,b:0})),pushes=all.filter(v=>v.step.focus.phase==='frame-push');assert.equal(pushes.length,2);assert.equal(pushes[0].state.callStack[0].base,pushes[1].state.callStack[0].base);assert.notEqual(pushes[0].state.callStack[0].id,pushes[1].state.callStack[0].id);const local=pushes[1].state.callStack[0].locals.x;assert.equal(pushes[1].state.ram[local],null);assert.equal(all.at(-1).state.output.value,8);
});

test('void calls work as statements and do not turn function-internal writes into main output',()=>{
    const last=finish(run('function f(){a=7;} f();',{a:2}));assert.equal(scalar(last,'a'),7);assert.equal(last.state.output.value,null);assert.equal(last.state.status,'complete');assert.equal(last.state.lastCall.result,null);
    const returned=finish(run('function f(){return;} f();',{}));assert.equal(returned.state.status,'complete');assert.equal(returned.state.output.value,null);
    const fault=finish(run('function f(){a=7;} b=f();',{a:2,b:9}));assert.equal(fault.state.fault.code,'VOID_RETURN');assert.equal(scalar(fault,'a'),7);assert.equal(scalar(fault,'b'),9);assert.equal(fault.step.focus.phase,'call-resume');assert.equal(fault.state.callStack.length,0);
});

test('a numeric standalone call or final main expression can select output without exposing internal local assignments',()=>{
    assert.equal(finish(run('function f(){let n=8;return n;} f();')).state.output.value,8);
    const final=finish(run('for(i=0;i<3;i=i+1){sum=sum+i;} sum;',{i:0,sum:0}));assert.equal(final.state.output.value,3);assert.equal(scalar(final,'i'),3);
    assert.throws(()=>run('while(i<3){i=i+1;}; i;',{i:0}));
});

test('lexical locals shadow globals before declaration and fault only when the uninitialized local is consumed',()=>{
    const source='function f(){if(a>0){return x;} let x=2;return x;} b=f();',skipped=finish(run(source,{a:0,x:9,b:0}));assert.equal(skipped.state.output.value,2);assert.equal(scalar(skipped,'x'),undefined);
    const fault=finish(run(source,{a:1,x:9,b:0}));assert.equal(fault.state.fault.code,'UNINITIALIZED_LOCAL');assert.equal(fault.step.focus.phase,'return-read');assert.equal(scalar(fault,'b'),0);assert.equal(fault.state.output.value,null);assert.equal(fault.state.callStack.length,1);
    const write=finish(run('function f(){x=1;let x=2;return x;} b=f();',{b:0}));assert.equal(write.state.fault.code,'UNINITIALIZED_LOCAL');assert.equal(write.step.focus.phase,'write');assert.equal(write.state.ram[write.state.callStack[0].locals.x],null);
    const self=finish(run('function f(){let x=x;return x;} b=f();',{b:0}));assert.equal(self.state.fault.code,'UNINITIALIZED_LOCAL');assert.equal(self.step.focus.phase,'read');
});

test('all function branches are checked for names arity types declarations and return scope before execution',()=>{
    const invalid=[['function f(x,x){return x;} f(1,2);',{}],['function f(){let x=1;let x=2;return x;} f();',{}],['function f(){if(a>0){let x=2;}return 1;} f();',{a:0}],['function f(){return missing;} f();',{}],['function f(x){return x;} f();',{}],['function f(){if(a<0){return absent();}return 1;} f();',{a:0}],['function f(){return 1;} return 2;',{}],['function f(){function g(){return 1;}return 2;} f();',{}],['function f(){let x=values;return x;} f();',{values:[2]}],['function f(x){return x;} f(values);',{values:[2]}],['function f(items){return items[0];} f(3);',{}],['function sum(){return 1;} sum();',{sum:0}],['function f(){return 1;} function g(f){return f;} g(2);',{}],['for(let i=0;i<2;i=i+1){}',{i:0}],['for(i=0;i<2;i++){}',{i:0}]];
    for(const [source,variables] of invalid)assert.throws(()=>compileExpression(source,variables),source);
});

test('exact fractions survive argument copies local arithmetic and returned CPU values',()=>{
    const all=frames(run('function f(n){let x=n/3;return x+1/3;} sum=f(1);',{sum:0})),last=all.at(-1);assert.equal(last.state.output.value,2/3);assert.deepEqual(last.state.exact.output,{numerator:2,denominator:3});const ret=all.find(v=>v.step.focus.phase==='return-read');assert.deepEqual(ret.state.exact.cpu.result,{numerator:2,denominator:3});assert.match(ret.state.cpu.equation,/2\/3/);
});

test('a selected function fault preserves its active frame earlier writes and the original bindings',()=>{
    const variables={a:2,b:0},session=run('function f(n){a=a+1;let x=n/0;return x;} b=f(a);',variables),last=finish(session);assert.equal(last.state.fault.code,'DIVISION_BY_ZERO');assert.equal(scalar(last,'a'),3);assert.equal(scalar(last,'b'),0);assert.equal(last.state.callStack.length,1);assert.equal(last.state.ram[last.state.callStack[0].params.n],2);assert.equal(last.state.output.value,null);assert.deepEqual(session.export().variables,variables);
});

test('recursive depth faults at the next push while preserving eight live frames',()=>{
    const session=run('function f(n){return f(n+1);} sum=f(0);',{sum:5}),last=finish(session);assert.equal(last.state.fault.code,'CALL_DEPTH_LIMIT');assert.equal(last.step.focus.phase,'limit');assert.equal(last.state.calls,8);assert.equal(last.state.callStack.length,8);assert.deepEqual(last.step.before.ram,last.state.ram);assert.deepEqual(last.step.before.cpu,last.state.cpu);assert.equal(scalar(last,'sum'),5);assert.equal(last.state.output.value,null);
});

test('stack capacity faults preserve existing frames and sequential calls share one global call budget',()=>{
    const locals=Array.from({length:16},(_,i)=>`let x${i}=0;`).join(''),failed=finish(run(`function f(n){${locals}return f(n+1);} sum=f(0);`,{sum:0}));assert.equal(failed.state.fault.code,'STACK_LIMIT');assert.ok(failed.state.stackTop<=128);assert.equal(failed.state.callStack.length,6);assert.deepEqual(failed.step.before.ram,failed.state.ram);
    const calls=finish(run('function f(n){if(n<1){return 1;}return f(n-1);} for(i=0;i<99;i=i+1){sum=f(1);}',{i:0,sum:0}));assert.equal(calls.state.fault.code,'STEP_LIMIT');assert.equal(calls.end,2048);assert.ok(calls.state.calls>0);assert.deepEqual(calls.step.before.ram,calls.state.ram);
});

test('the shared loop-entry guard and step-frame budget also apply inside functions',()=>{
    const empty=finish(run('function f(){while(i>=0){}return 1;} sum=f();',{i:0,sum:0}));assert.equal(empty.state.fault.code,'LOOP_LIMIT');assert.equal(empty.state.loopEntries,128);assert.equal(empty.state.callStack.length,1);assert.equal(empty.state.loop.completed,128);
    const long=finish(run('function f(items){while(i<999999){items.insert(0,1);items.pop();i=i+1;}return 1;}sum=f(values);',{i:0,sum:0,values:Array(15).fill(2)}));assert.equal(long.end,2048);assert.equal(long.state.fault.code,'STEP_LIMIT');assert.deepEqual(long.step.before.ram,long.state.ram);assert.deepEqual(long.step.before.lists,long.state.lists);assert.deepEqual(long.step.before.cpu,long.state.cpu);assert.equal(long.state.callStack.length,1);
});

test('the 129th function call faults before allocating another frame and keeps completed main updates',()=>{
    const failed=finish(run('function f(){} for(i=0;i<99;i=i+1){f();f();}',{i:0}));assert.equal(failed.state.fault.code,'CALL_LIMIT');assert.equal(failed.state.calls,128);assert.equal(failed.state.stackTop,0);assert.equal(failed.state.callStack.length,0);assert.equal(scalar(failed,'i'),64);assert.deepEqual(failed.step.before.ram,failed.state.ram);assert.deepEqual(failed.step.before.cpu,failed.state.cpu);assert.equal(failed.step.focus.phase,'limit');
});

test('all for and function boundaries restore initial bindings and the exact same snapshots and future',()=>{
    for(const [source,variables] of [[forSource,initial],[totalSource,{sum:0,values:[2,4,6],i:0}],['function f(n){return n/3;} sum=f(1);',{sum:0}]]){
        const session=run(source,variables),last=finish(session);let previous=null;for(let cursor=0;cursor<=last.end;cursor++){const view=session.goto(cursor);if(previous)assert.deepEqual(view.step.before,previous.state);previous=view;const loaded=IntroSession.load(JSON.parse(JSON.stringify(session.export())));assert.deepEqual(loaded.view(),view);assert.deepEqual(finish(loaded),last);}
    }
});

test('the new grammar retains bounded source statements expressions and frame sizes without widening old paths',()=>{
    assert.doesNotThrow(()=>compileExpression('function f(){return 1;} f();'.padEnd(2048,' ')));assert.throws(()=>compileExpression('function f(){return 1;} f();'+' '.repeat(2049)));
    assert.throws(()=>compileExpression('function f(){return 1;} '+Array(65).fill('f();').join('')));
    assert.throws(()=>compileExpression('function f(){return '+Array(130).fill('1').join('+')+';} f();'));
    assert.doesNotThrow(()=>compileExpression('function f(){return '+Array(128).fill('1').join('+')+';} f();'));
    assert.throws(()=>compileExpression('function f(){return '+Array(129).fill('1').join('+')+';} f();'));
    assert.throws(()=>compileExpression('a=1;'+' '.repeat(256),{a:0}));
});

test('call metadata and physical stack snapshots are cloned and cannot alter the stored timeline',()=>{
    const session=run('function f(n){let x=n+1;return x;} sum=f(2);',{sum:0}),all=frames(session),push=all.find(v=>v.step.focus.phase==='parameter'),expected=session.goto(push.cursor),view=session.view();view.state.callStack[0].params.n='fake';view.state.stackCells[0].label='fake';view.definition.functions[0].params[0].offset=99;view.step.focus.stackSlots.push('fake');assert.deepEqual(session.view(),expected);
});
