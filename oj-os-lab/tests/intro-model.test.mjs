import test from 'node:test';
import assert from 'node:assert/strict';
import {INTRO_EXAMPLES,INTRO_VALUE_MIN,INTRO_VALUE_MAX,INTRO_OPERATIONS,IntroSession,introNumber,introExpression} from '../resources/js/intro-model.js';
import {compileExpression} from '../resources/js/expression-plan.js';

const finish=session=>session.step(256);
const until=(session,operation)=>{while(session.view().cursor<session.view().end){const view=session.step();if(view.step.operation===operation)return view;}throw new Error(`Missing ${operation}`);};
const emptyRam=state=>Object.values(state.ram).every(value=>value===null);
const defaultOperations=['multiply','multiply'];

test('all four independent lessons start with truthful initial device values and a learning-stage clock',()=>{
    assert.deepEqual(INTRO_EXAMPLES.map(example=>example.id),['flow','cpu','memory','disk']);
    for(const example of INTRO_EXAMPLES){
        assert.ok(example.title&&example.focus&&example.goal);
        const view=new IntroSession({example:example.id}).view();
        assert.equal(view.example,example.id);assert.equal(view.cursor,0);assert.ok(view.end>0&&view.end<=64);
        assert.equal(view.definition.clock,'학습 단계');assert.match(view.definition.notice,/마이크로 틱이나 운영체제 틱이 아닙니다/);
        assert.equal(view.state.status,'ready');assert.equal(view.state.power,true);assert.equal(view.state.input.next,0);
        assert.equal(view.state.cpu.instruction,null);assert.equal(view.state.cpu.result,null);assert.equal(view.state.output.value,null);assert.equal(view.state.disk.document,null);
        assert.deepEqual(view.step.before,view.state);assert.deepEqual(view.step.after,view.state);assert.equal(view.step.from,null);assert.equal(view.step.to,null);
        assert.equal(Object.hasOwn(view.state,'regs'),false);assert.equal(Object.hasOwn(view.state,'pages'),false);
    }
});

test('the full flow consumes 5, 3, 10 through RAM and performs both multiplications before output',()=>{
    const session=new IntroSession(),calculations=[];
    for(const [slot,value] of [['a',5],['b',3],['c',10]]){
        const view=session.step();assert.equal(view.step.operation,'input');assert.equal(view.step.from,'input');assert.equal(view.step.to,'memory');
        assert.equal(view.step.before.ram[slot],null);assert.equal(view.state.ram[slot],value);assert.equal(view.step.token,value);assert.equal(view.state.output.value,null);
    }
    while(session.view().cursor<session.view().end){
        const view=session.step();
        if(view.step.operation==='multiply'){
            calculations.push([view.step.before.cpu.left,view.step.before.cpu.right,view.state.cpu.result]);
            assert.equal(view.step.before.cpu.result,null);assert.equal(view.state.cpu.role,'compute');assert.equal(view.state.output.value,null);
        }
        if(view.step.operation==='write')assert.equal(view.step.token,view.step.before.cpu.result);
    }
    const {state}=session.view();assert.deepEqual(calculations,[[5,3,15],[15,10,150]]);
    assert.equal(state.ram.intermediate,15);assert.equal(state.ram.result,150);assert.deepEqual(state.output,{on:true,value:150});assert.equal(state.input.next,3);
    assert.equal(state.disk.document,null);assert.equal(state.status,'complete');
});

test('CPU control fetches stored instructions and prepares operands separately from computation',()=>{
    const session=new IntroSession({example:'cpu'});session.step(3);
    const control=session.step();
    assert.equal(control.step.operation,'control');assert.equal(control.step.from,'memory');assert.equal(control.step.to,'cpu');
    assert.equal(control.state.cpu.instruction,control.step.before.ram.program[0]);assert.equal(control.state.cpu.role,'control');assert.equal(control.state.cpu.result,null);
    const read=session.step();assert.equal(read.step.operation,'read');assert.equal(read.state.cpu.role,'control');assert.equal(read.state.cpu.left,2);assert.equal(read.state.cpu.right,4);assert.equal(read.state.cpu.result,null);
    const compute=session.step();assert.equal(compute.step.operation,'add');assert.equal(compute.state.cpu.role,'compute');assert.equal(compute.state.cpu.result,6);assert.equal(compute.state.ram.intermediate,null);
    const write=session.step();assert.equal(write.step.from,'cpu');assert.equal(write.step.to,'memory');assert.equal(write.state.ram.intermediate,6);
    const second=until(session,'multiply');assert.equal(second.step.before.cpu.left,6);assert.equal(second.step.before.cpu.right,3);assert.equal(second.state.cpu.result,18);
    assert.equal(finish(session).state.output.value,18);
});

test('RAM keeps intermediate values for later reads and loses every cell along with the display on power-off',()=>{
    const session=new IntroSession({example:'memory'});const addition=until(session,'add');assert.equal(addition.state.cpu.result,13);
    const stored=session.step();assert.equal(stored.state.ram.intermediate,13);assert.equal(stored.state.ram.result,null);
    session.step();const reread=session.step();assert.equal(reread.step.operation,'read');assert.equal(reread.state.cpu.left,13);assert.equal(reread.step.token,13);
    const written=session.step();assert.equal(written.state.ram.result,13);
    const displayed=until(session,'output');assert.deepEqual(displayed.state.output,{on:true,value:13});assert.equal(displayed.state.power,true);
    const off=session.step();assert.equal(off.step.operation,'power-off');assert.equal(off.state.power,false);assert.equal(emptyRam(off.state),true);
    assert.deepEqual(off.state.output,{on:false,value:null});assert.deepEqual(off.state.cpu,{role:'idle',instruction:null,operation:null,left:null,right:null,result:null});
    assert.equal(off.state.disk.document,null);assert.equal(off.state.status,'complete');
    assert.deepEqual(session.previous().state,displayed.state);
});

test('disk changes only on save and survives RAM edits, power loss, and reloading the saved document',()=>{
    const session=new IntroSession({example:'disk'});
    const draft=session.step();assert.equal(draft.state.ram.document,'나의 첫 문서');assert.equal(draft.state.disk.document,null);
    const saved=session.step();assert.equal(saved.step.operation,'save');assert.equal(saved.state.disk.document,saved.step.before.ram.document);
    const edited=session.step();assert.equal(edited.state.ram.document,'수정한 문서');assert.equal(edited.state.disk.document,'나의 첫 문서');
    const observed=session.step();assert.equal(observed.step.operation,'observe');assert.equal(observed.step.token,'나의 첫 문서');assert.deepEqual(observed.state.disk,edited.state.disk);
    const off=session.step();assert.equal(off.state.power,false);assert.equal(emptyRam(off.state),true);assert.equal(off.state.disk.document,'나의 첫 문서');assert.equal(off.state.output.on,false);
    const on=session.step();assert.equal(on.state.power,true);assert.equal(emptyRam(on.state),true);assert.deepEqual(on.state.output,{on:true,value:null});assert.equal(on.state.disk.document,'나의 첫 문서');
    const loaded=session.step();assert.equal(loaded.step.from,'storage');assert.equal(loaded.step.to,'memory');assert.equal(loaded.state.ram.document,'나의 첫 문서');assert.equal(loaded.state.disk.document,'나의 첫 문서');
    assert.equal(session.step().state.output.value,'나의 첫 문서');
});

test('each stage supplies isolated before/after values and an explanation of the actual transfer',()=>{
    const devices=new Set(['input','memory','cpu','output','storage','power']);
    for(const example of INTRO_EXAMPLES){
        const session=new IntroSession({example:example.id});let prior=session.view().state;
        while(session.view().cursor<session.view().end){
            const view=session.step();assert.equal(view.step.index,view.cursor);assert.deepEqual(view.step.before,prior);assert.deepEqual(view.step.after,view.state);
            assert.ok(view.step.title&&view.step.reason);assert.ok(devices.has(view.step.from));assert.ok(devices.has(view.step.to));
            assert.ok(['number','string'].includes(typeof view.step.token)||view.step.token===null);
            prior=view.state;
        }
    }
});

test('every selected stage rewinds and resumes to the same final state, including after power loss',()=>{
    for(const example of INTRO_EXAMPLES){
        const baseline=new IntroSession({example:example.id}),final=finish(baseline),snapshots=[];
        for(let cursor=0;cursor<=final.end;cursor++)snapshots.push(baseline.goto(cursor));
        for(let cursor=0;cursor<=final.end;cursor++){
            const session=new IntroSession({example:example.id,cursor});assert.deepEqual(session.view(),snapshots[cursor]);
            assert.deepEqual(finish(session),final);session.goto(cursor);assert.deepEqual(session.view(),snapshots[cursor]);
        }
    }
});

test('exports include flow values only and restore any intermediate lesson boundary',()=>{
    for(const example of INTRO_EXAMPLES){
        const session=new IntroSession({example:example.id});session.step(5);
        const saved=JSON.parse(JSON.stringify(session.export()));assert.deepEqual(saved,{example:example.id,cursor:5,...(example.id==='flow'?{values:[5,3,10],operations:defaultOperations,grouping:'left'}:{})});
        const restored=IntroSession.load(saved);assert.deepEqual(restored.view(),session.view());assert.deepEqual(finish(restored),finish(session));
    }
});

test('mutating returned views or exports cannot alter future calculations or another session',()=>{
    const session=new IntroSession(),view=session.view(),saved=session.export();
    view.state.input.values[0]=99;view.state.ram.a=99;view.definition.program[0]='아무 명령';view.definition.steps[0].title='바꿈';view.step.after.input.values[0]=99;saved.example='disk';saved.cursor=8;
    assert.equal(finish(session).state.output.value,150);assert.equal(finish(new IntroSession()).state.output.value,150);
    const after=session.view();after.state.ram.result=-1;after.step.before.ram.result=-1;assert.equal(session.view().state.ram.result,150);
});

test('invalid saved identities, noninteger cursors, unknown fields, and unbounded movement are rejected',()=>{
    for(const value of [null,[],1,'flow',{},{example:'flow'},{example:'unknown',cursor:0},{example:'flow',cursor:-1},{example:'flow',cursor:1.5},{example:'flow',cursor:'1'},{example:'flow',cursor:1000},{example:'flow',cursor:0,state:{}}])assert.throws(()=>IntroSession.load(value));
    const session=new IntroSession();
    for(const value of [-1,1.5,NaN,Infinity,'1',257])assert.throws(()=>session.step(value));
    for(const value of [-1,1.5,NaN,Infinity,'1',session.view().end+1])assert.throws(()=>session.goto(value));
    assert.equal(session.view().cursor,0);assert.equal(session.previous().cursor,0);assert.equal(session.step(0).cursor,0);
    const final=finish(session);assert.deepEqual(session.step(),final);assert.deepEqual(session.step(256),final);
});

test('custom flow inputs reach RAM, both calculations, transfer tokens, and the actual final output',()=>{
    const values=[2,4,6],session=new IntroSession({example:'flow',values});
    const initial=session.view();assert.deepEqual(initial.definition.values,values);assert.deepEqual(initial.state.input.values,values);
    assert.match(initial.definition.goal,/2·4·6/);assert.doesNotMatch(initial.definition.goal,/150|48/);assert.equal(initial.step.reason,initial.definition.goal);
    const inputs=[],calculations=[],writes=[];
    while(session.view().cursor<session.view().end){
        const view=session.step();
        if(view.step.operation==='input')inputs.push(view.step.token);
        if(view.step.operation==='multiply')calculations.push({left:view.step.before.cpu.left,right:view.step.before.cpu.right,result:view.state.cpu.result,token:view.step.token});
        if(view.step.operation==='write')writes.push(view.step.token);
    }
    assert.deepEqual(inputs,[2,4,6]);assert.deepEqual(calculations,[{left:2,right:4,result:8,token:'2 × 4 = 8'},{left:8,right:6,result:48,token:'8 × 6 = 48'}]);
    assert.deepEqual(writes,[8,48]);assert.equal(session.view().state.ram.intermediate,8);assert.equal(session.view().state.ram.result,48);assert.equal(session.view().state.output.value,48);
});

test('zero and signed range boundaries keep every multiplication exact and safe',()=>{
    assert.equal(INTRO_VALUE_MIN,-999);assert.equal(INTRO_VALUE_MAX,999);
    for(const [values,intermediate,expected] of [
        [[0,-999,999],0,0],[[999,999,999],998001,997002999],[[-999,-999,-999],998001,-997002999],[[-999,999,-999],-998001,997002999],[[3,-2,7],-6,-42],
    ]){
        const result=finish(new IntroSession({values}));assert.equal(result.end,13);assert.equal(result.state.ram.intermediate,intermediate);assert.equal(result.state.output.value,expected);
        assert.ok(Number.isSafeInteger(result.state.ram.intermediate));assert.ok(Number.isSafeInteger(result.state.output.value));assert.equal(Object.is(result.state.output.value,-0),false);
    }
    const zero=new IntroSession({values:[-0,2,3]});assert.deepEqual(zero.export().values,[0,2,3]);assert.deepEqual(IntroSession.load(JSON.parse(JSON.stringify(zero.export()))).view(),zero.view());
});

test('every custom-flow boundary rewinds, exports, loads, and resumes with the same three inputs',()=>{
    const values=[-7,3,11],session=new IntroSession({values}),final=finish(session),snapshots=[];
    for(let cursor=0;cursor<=final.end;cursor++)snapshots.push(session.goto(cursor));
    for(let cursor=0;cursor<=final.end;cursor++){
        const restored=IntroSession.load(JSON.parse(JSON.stringify({example:'flow',cursor,values})));
        assert.deepEqual(restored.view(),snapshots[cursor]);assert.deepEqual(restored.export(),{example:'flow',cursor,values,operations:defaultOperations,grouping:'left'});
        assert.deepEqual(finish(restored),final);restored.goto(cursor);assert.deepEqual(restored.view(),snapshots[cursor]);
        const selected=IntroSession.load(JSON.parse(JSON.stringify(restored.export())));assert.deepEqual(selected.view(),snapshots[cursor]);
    }
    assert.equal(final.state.output.value,-231);
});

test('legacy flow projects without values restore the original inputs at every stage',()=>{
    for(let cursor=0;cursor<=13;cursor++){
        const legacy=IntroSession.load({example:'flow',cursor}),explicit=new IntroSession({example:'flow',cursor,values:[5,3,10]});
        assert.deepEqual(legacy.view(),explicit.view());assert.deepEqual(legacy.export(),{example:'flow',cursor,values:[5,3,10],operations:defaultOperations,grouping:'left'});
    }
    for(const example of ['cpu','memory','disk']){
        const session=IntroSession.load({example,cursor:3});assert.equal(Object.hasOwn(session.view().definition,'values'),false);assert.deepEqual(session.export(),{example,cursor:3});
    }
});

test('flow inputs reject coercion, nonfinite values, sparse tuples, incorrect sizes, and non-flow settings',()=>{
    const inherited=[1,2];inherited.length=3;Object.setPrototypeOf(inherited,{2:3});
    const invalid=[undefined,null,'1,2,3',{},[],[1,2],[1,2,3,4],[1,2,NaN],[1,2,Infinity],[1,2,-Infinity],[1,2,1.5],[1,2,'3'],[1,2,true],[1,2,null],[1,2,undefined],[1,2,1000],[-1000,2,3],new Array(3),[1,,3],[,2,3],inherited,new Int32Array([1,2,3])];
    for(const values of invalid){assert.throws(()=>new IntroSession({example:'flow',values}));assert.throws(()=>IntroSession.load({example:'flow',cursor:0,values}));}
    for(const example of ['cpu','memory','disk'])for(const values of [[1,2,3],undefined,null]){
        assert.throws(()=>new IntroSession({example,values}));assert.throws(()=>IntroSession.load({example,cursor:0,values}));
    }
});

test('caller, definition, input, and export arrays cannot mutate the configured flow',()=>{
    const values=[7,2,5],session=new IntroSession({values});values[0]=99;
    const view=session.view(),saved=session.export();view.definition.values[0]=88;view.state.input.values[1]=77;saved.values[2]=66;
    assert.deepEqual(session.view().definition.values,[7,2,5]);assert.deepEqual(session.export().values,[7,2,5]);assert.equal(finish(session).state.output.value,70);
});

const operationCases=[
    ['add','add',30,32],['add','subtract',30,28],['add','multiply',30,60],['add','divide',30,15],
    ['subtract','add',18,20],['subtract','subtract',18,16],['subtract','multiply',18,36],['subtract','divide',18,9],
    ['multiply','add',144,146],['multiply','subtract',144,142],['multiply','multiply',144,288],['multiply','divide',144,72],
    ['divide','add',4,6],['divide','subtract',4,2],['divide','multiply',4,8],['divide','divide',4,2],
];
test('all sixteen operation pairs execute left to right with matching instructions, control, and tokens',()=>{
    assert.deepEqual(Object.keys(INTRO_OPERATIONS),['add','subtract','multiply','divide']);
    for(const [first,second,intermediate,expected] of operationCases){
        const session=new IntroSession({values:[24,6,2],operations:[first,second]}),initial=session.view();
        const expression=`(24 ${INTRO_OPERATIONS[first].symbol} 6) ${INTRO_OPERATIONS[second].symbol} 2`;
        assert.deepEqual(initial.definition.operations,[first,second]);assert.equal(initial.definition.expression,expression);
        assert.ok(initial.definition.program[0].includes(INTRO_OPERATIONS[first].symbol));assert.ok(initial.definition.program[1].includes(INTRO_OPERATIONS[second].symbol));
        const firstCalculation=session.goto(6);assert.equal(firstCalculation.step.operation,first);assert.equal(firstCalculation.state.cpu.operation,first);
        assert.equal(firstCalculation.state.cpu.result,intermediate);assert.ok(firstCalculation.step.title.includes(INTRO_OPERATIONS[first].label));assert.ok(firstCalculation.step.token.includes(INTRO_OPERATIONS[first].symbol));
        const secondCalculation=session.goto(10);assert.equal(secondCalculation.step.operation,second);assert.equal(secondCalculation.state.cpu.left,intermediate);assert.equal(secondCalculation.state.cpu.right,2);assert.equal(secondCalculation.state.cpu.result,expected);
        const result=finish(session);assert.equal(result.end,13);assert.equal(result.state.status,'complete');assert.equal(result.state.output.value,expected);assert.deepEqual(result.state.exact.output,{numerator:expected,denominator:1});
    }
    const grouped=finish(new IntroSession({values:[2,3,4],operations:['add','multiply']}));assert.equal(grouped.state.output.value,20,'the first operation is completed before multiplication');
});

test('division uses exact reduced fractions throughout CPU, RAM, and output rather than accumulated float arithmetic',()=>{
    const session=new IntroSession({values:[1,10,3],operations:['divide','multiply']});
    const first=session.goto(6);assert.deepEqual(first.state.exact.cpu.result,{numerator:1,denominator:10});assert.equal(first.step.token,'1 ÷ 10 = 0.1');
    const written=session.step();assert.equal(written.step.token,0.1);assert.deepEqual(written.step.exact,{numerator:1,denominator:10});assert.deepEqual(written.state.exact.ram.intermediate,written.step.exact);
    const second=session.goto(10);assert.deepEqual(second.state.exact.cpu.left,{numerator:1,denominator:10});assert.deepEqual(second.state.exact.cpu.result,{numerator:3,denominator:10});assert.equal(second.state.cpu.result,0.3);assert.equal(second.step.token,'0.1 × 3 = 0.3');
    const result=finish(session);assert.equal(result.state.output.value,0.3);assert.deepEqual(result.state.exact.ram.result,{numerator:3,denominator:10});assert.deepEqual(result.state.exact.output,{numerator:3,denominator:10});assert.deepEqual(result.step.exact,result.state.exact.output);
    const thirds=finish(new IntroSession({values:[1,3,1],operations:['divide','add']}));assert.deepEqual(thirds.state.exact.ram.intermediate,{numerator:1,denominator:3});assert.deepEqual(thirds.state.exact.output,{numerator:4,denominator:3});assert.equal(introNumber(thirds.state.output.value,thirds.state.exact.output),'4/3 ≈ 1.33333333');
    const negative=finish(new IntroSession({values:[-1,3,2],operations:['divide','divide']}));assert.deepEqual(negative.state.exact.output,{numerator:-1,denominator:6});assert.equal(introNumber(negative.state.output.value,negative.state.exact.output),'-1/6 ≈ -0.16666667');
    const cancelled=finish(new IntroSession({values:[1,3,3],operations:['divide','multiply']}));assert.equal(cancelled.state.output.value,1);assert.deepEqual(cancelled.state.exact.output,{numerator:1,denominator:1});
});

test('number formatting distinguishes exact terminating decimals and recurring fraction approximations',()=>{
    assert.equal(introNumber(1/2,{numerator:1,denominator:2}),'0.5');
    assert.equal(introNumber(-7/8,{numerator:-7,denominator:8}),'-0.875');
    assert.equal(introNumber(1/262144,{numerator:1,denominator:262144}),'0.000003814697265625');
    assert.equal(introNumber(1/3,{numerator:2,denominator:6}),'1/3 ≈ 0.33333333');
    assert.equal(introNumber(7/3,{numerator:7,denominator:3}),'7/3 ≈ 2.33333333');
    assert.equal(introNumber(0,{numerator:0,denominator:999}),'0');assert.equal(introNumber(0.30000000000000004),'0.3');
    assert.equal(introNumber('나의 문서'),'나의 문서');assert.equal(introNumber(null),'비어 있음');
    const tiny=finish(new IntroSession({values:[1,512,512],operations:['divide','divide']}));assert.deepEqual(tiny.state.exact.output,{numerator:1,denominator:262144});assert.equal(introNumber(tiny.state.output.value,tiny.state.exact.output),'0.000003814697265625');
});

test('zero and negative operands retain canonical exact signs across every supported operation',()=>{
    for(const [values,operations,expected,exact] of [
        [[-5,-3,2],['subtract','divide'],-1,{numerator:-1,denominator:1}],
        [[1,-3,-2],['divide','divide'],1/6,{numerator:1,denominator:6}],
        [[0,-3,2],['divide','multiply'],0,{numerator:0,denominator:1}],
        [[5,5,-3],['subtract','divide'],0,{numerator:0,denominator:1}],
    ]){
        const final=finish(new IntroSession({values,operations}));assert.equal(final.state.output.value,expected);assert.deepEqual(final.state.exact.output,exact);assert.equal(Object.is(final.state.output.value,-0),false);
    }
    for(const first of Object.keys(INTRO_OPERATIONS))for(const second of Object.keys(INTRO_OPERATIONS)){
        const final=finish(new IntroSession({values:[-999,999,-999],operations:[first,second]}));
        assert.equal(final.state.status,'complete');assert.ok(Number.isSafeInteger(final.state.exact.output.numerator));assert.ok(Number.isSafeInteger(final.state.exact.output.denominator));assert.ok(final.state.exact.output.denominator>0);
    }
});

test('division by zero faults only at its actual CPU step and never writes an invalid result or output',()=>{
    for(const {values,operations,end,intermediate} of [
        {values:[5,0,10],operations:['divide','add'],end:6,intermediate:null},
        {values:[5,3,0],operations:['multiply','divide'],end:10,intermediate:15},
        {values:[0,0,0],operations:['divide','divide'],end:6,intermediate:null},
    ]){
        const session=new IntroSession({values,operations}),initial=session.view();assert.equal(initial.cursor,0);assert.equal(initial.state.status,'ready');assert.equal(initial.state.fault,null);assert.equal(initial.end,end);
        const before=session.goto(end-1);assert.equal(before.state.status,'running');assert.equal(before.state.fault,null);
        const failed=session.step();assert.equal(failed.cursor,end);assert.equal(failed.end,end);assert.equal(failed.state.status,'fault');assert.equal(failed.step.operation,'divide');assert.equal(failed.step.from,'cpu');assert.equal(failed.step.to,'cpu');
        assert.match(failed.state.fault.message,/0으로 나눌 수 없/);assert.equal(failed.step.reason,failed.state.fault.message);assert.equal(failed.state.cpu.result,null);assert.equal(failed.state.exact.cpu.result,null);assert.equal(failed.step.token,null);assert.equal(failed.step.exact,null);
        assert.equal(failed.state.ram.intermediate,intermediate);assert.equal(failed.state.ram.result,null);assert.equal(failed.state.output.value,null);assert.equal(failed.state.exact.ram.result,null);assert.equal(failed.state.exact.output,null);
        assert.deepEqual(session.step(),failed);assert.deepEqual(session.previous(),before);assert.deepEqual(session.step(),failed);assert.deepEqual(IntroSession.load(session.export()).view(),failed);
        assert.throws(()=>session.goto(end+1));assert.throws(()=>IntroSession.load({...session.export(),cursor:end+1}));
    }
});

test('all operation, recurring-fraction, and fault boundaries export, load, rewind, and replay identically',()=>{
    const settings=[...operationCases.map(([first,second])=>({values:[24,6,2],operations:[first,second]})),{values:[1,3,1],operations:['divide','add']},{values:[1,512,512],operations:['divide','divide']},{values:[5,0,9],operations:['divide','multiply']},{values:[5,3,0],operations:['multiply','divide']}];
    for(const options of settings){
        const session=new IntroSession(options),final=finish(session);
        for(let cursor=0;cursor<=final.end;cursor++){
            const selected=session.goto(cursor),restored=IntroSession.load(JSON.parse(JSON.stringify(session.export())));
            assert.deepEqual(restored.view(),selected);assert.deepEqual(restored.export(),{example:'flow',cursor,...options,grouping:'left'});assert.deepEqual(finish(restored),final);
            restored.goto(cursor);assert.deepEqual(restored.view(),selected);
        }
    }
});

test('legacy operations default to two multiplications and explicit operation arrays are strictly validated',()=>{
    for(let cursor=0;cursor<=13;cursor++){
        const legacy=IntroSession.load({example:'flow',cursor,values:[2,4,6]});assert.deepEqual(legacy.view(),new IntroSession({values:[2,4,6],operations:defaultOperations,cursor}).view());assert.deepEqual(legacy.export().operations,defaultOperations);
    }
    const inherited=['add'];inherited.length=2;Object.setPrototypeOf(inherited,{1:'multiply'});
    for(const operations of [undefined,null,{},'add,multiply',[],['add'],['add','multiply','divide'],['plus','multiply'],['add','__proto__'],['constructor','multiply'],['add',1],['add',false],['add',null],['add',undefined],new Array(2),[, 'add'],inherited]){
        assert.throws(()=>new IntroSession({operations}));assert.throws(()=>IntroSession.load({example:'flow',cursor:0,operations}));
    }
    for(const example of ['cpu','memory','disk'])for(const operations of [defaultOperations,undefined,null])assert.throws(()=>new IntroSession({example,operations}));
    const operations=['divide','add'],session=new IntroSession({values:[1,3,1],operations});operations[0]='multiply';const view=session.view(),saved=session.export();view.definition.operations[0]='subtract';saved.operations[1]='multiply';view.state.exact.ram.a={numerator:999,denominator:1};
    assert.deepEqual(session.export().operations,['divide','add']);assert.deepEqual(finish(session).state.exact.output,{numerator:4,denominator:3});
});

const rightOperationCases=[
    ['add','add',8,32],['add','subtract',4,28],['add','multiply',12,36],['add','divide',3,27],
    ['subtract','add',8,16],['subtract','subtract',4,20],['subtract','multiply',12,12],['subtract','divide',3,21],
    ['multiply','add',8,192],['multiply','subtract',4,96],['multiply','multiply',12,288],['multiply','divide',3,72],
    ['divide','add',8,3],['divide','subtract',4,6],['divide','multiply',12,2],['divide','divide',3,8],
];
test('both grouping positions execute all sixteen operation pairs with the correct operand order',()=>{
    for(const grouping of ['left','right'])for(const [first,second,intermediate,expected] of grouping==='left'?operationCases:rightOperationCases){
        const session=new IntroSession({values:[24,6,2],operations:[first,second],grouping}),definition=session.view().definition;
        assert.equal(definition.grouping,grouping);assert.equal(definition.expression,introExpression([24,6,2],[first,second],grouping));
        const firstRead=session.goto(5),firstCalculation=session.step();
        assert.equal(firstRead.state.cpu.left,grouping==='left'?24:6);assert.equal(firstRead.state.cpu.right,grouping==='left'?6:2);
        assert.equal(firstCalculation.step.operation,grouping==='left'?first:second);assert.equal(firstCalculation.state.cpu.result,intermediate);
        assert.equal(firstCalculation.state.cpu.instruction,definition.program[0]);assert.ok(firstCalculation.step.token.includes(INTRO_OPERATIONS[grouping==='left'?first:second].symbol));
        assert.equal(session.step().state.ram.intermediate,intermediate);
        const secondRead=session.goto(9),secondCalculation=session.step();
        assert.equal(secondRead.state.cpu.left,grouping==='left'?intermediate:24);assert.equal(secondRead.state.cpu.right,grouping==='left'?2:intermediate);
        assert.equal(secondCalculation.step.operation,grouping==='left'?second:first);assert.equal(secondCalculation.state.cpu.result,expected);assert.equal(secondCalculation.state.cpu.instruction,definition.program[1]);
        const final=finish(session);assert.equal(final.end,13);assert.equal(final.state.output.value,expected);assert.equal(final.state.status,'complete');
    }
});

test('moving parentheses changes the actual intermediate and final values without reversing subtraction or division',()=>{
    const left=new IntroSession({values:[2,4,6],operations:['add','multiply'],grouping:'left'}),right=new IntroSession({values:[2,4,6],operations:['add','multiply'],grouping:'right'});
    assert.equal(left.goto(7).state.ram.intermediate,6);assert.equal(right.goto(7).state.ram.intermediate,24);
    assert.equal(finish(left).state.output.value,36);assert.equal(finish(right).state.output.value,26);
    const subtract=new IntroSession({values:[20,8,2],operations:['subtract','divide'],grouping:'right'});
    assert.deepEqual(subtract.view().definition.program,['둘째 수 ÷ 셋째 수 → 중간값','첫 수 − 중간값 → 결과','결과를 출력']);
    assert.equal(subtract.goto(6).step.token,'8 ÷ 2 = 4');assert.equal(subtract.goto(10).step.token,'20 − 4 = 16');assert.equal(finish(subtract).state.output.value,16);
    const divide=new IntroSession({values:[20,8,2],operations:['divide','divide'],grouping:'right'});
    assert.equal(divide.goto(9).state.cpu.left,20);assert.equal(divide.view().state.cpu.right,4);assert.equal(finish(divide).state.output.value,5);
    assert.equal(introExpression([20,8,2],['subtract','divide'],'right'),'20 − (8 ÷ 2)');
    assert.equal(introExpression([9,-2,-4],['subtract','divide'],'left'),'(9 − (-2)) ÷ (-4)');
    assert.equal(introExpression([9,-2,-4],['subtract','divide'],'right'),'9 − (-2 ÷ (-4))');
});

test('right-grouped fractional intermediates remain exact when used as the second operand',()=>{
    const session=new IntroSession({values:[1,1,3],operations:['add','divide'],grouping:'right'});
    const intermediate=session.goto(7);assert.equal(intermediate.state.ram.intermediate,1/3);assert.deepEqual(intermediate.state.exact.ram.intermediate,{numerator:1,denominator:3});
    const read=session.goto(9);assert.equal(read.state.cpu.left,1);assert.equal(read.state.cpu.right,1/3);assert.deepEqual(read.state.exact.cpu.right,{numerator:1,denominator:3});
    const final=finish(session);assert.deepEqual(final.state.exact.output,{numerator:4,denominator:3});assert.equal(introNumber(final.state.output.value,final.state.exact.output),'4/3 ≈ 1.33333333');
    const division=finish(new IntroSession({values:[20,8,2],operations:['divide','subtract'],grouping:'right'}));assert.deepEqual(division.state.exact.output,{numerator:10,denominator:3});
    const negative=finish(new IntroSession({values:[1,-1,3],operations:['divide','divide'],grouping:'right'}));assert.deepEqual(negative.state.exact.output,{numerator:-3,denominator:1});
});

test('right grouping faults on its actual inner divisor or an exact zero intermediate, with the first fault taking precedence',()=>{
    for(const {values,operations,end} of [
        {values:[20,8,0],operations:['add','divide'],end:6},
        {values:[20,0,0],operations:['divide','divide'],end:6},
        {values:[20,-3,3],operations:['divide','add'],end:10},
        {values:[20,5,5],operations:['divide','subtract'],end:10},
        {values:[20,0,9],operations:['divide','multiply'],end:10},
        {values:[20,9,0],operations:['divide','multiply'],end:10},
        {values:[20,0,5],operations:['divide','divide'],end:10},
    ]){
        const session=new IntroSession({values,operations,grouping:'right'});assert.equal(session.view().end,end);assert.equal(session.view().state.status,'ready');
        const final=finish(session);assert.equal(final.cursor,end);assert.equal(final.state.status,'fault');assert.equal(final.step.operation,'divide');assert.equal(final.state.cpu.result,null);assert.equal(final.state.output.value,null);assert.equal(final.state.ram.result,null);
        if(end===10){assert.equal(final.state.cpu.left,values[0]);assert.equal(final.state.cpu.right,0);assert.deepEqual(final.state.exact.cpu.right,{numerator:0,denominator:1});assert.equal(final.state.ram.intermediate,0);}
        assert.throws(()=>IntroSession.load({...session.export(),cursor:end+1}));const prior=session.previous();assert.equal(prior.state.fault,null);assert.deepEqual(session.step(),final);
    }
    const options={values:[20,0,5],operations:['divide','add']};assert.equal(finish(new IntroSession({...options,grouping:'left'})).state.status,'fault');assert.equal(finish(new IntroSession({...options,grouping:'right'})).state.output.value,4);
});

test('every grouping, fraction, and asymmetric fault boundary round-trips and replays identically',()=>{
    const cases=[...operationCases.map(([first,second])=>({values:[24,6,2],operations:[first,second]})),{values:[1,1,3],operations:['add','divide']},{values:[20,0,5],operations:['divide','add']},{values:[20,8,0],operations:['add','divide']},{values:[20,-3,3],operations:['divide','add']}];
    for(const grouping of ['left','right','none'])for(const options of cases){
        const session=new IntroSession({...options,grouping}),final=finish(session);
        for(let cursor=0;cursor<=final.end;cursor++){
            const selected=session.goto(cursor),saved=JSON.parse(JSON.stringify(session.export())),restored=IntroSession.load(saved);
            assert.deepEqual(saved,{example:'flow',cursor,...options,grouping});assert.deepEqual(restored.view(),selected);assert.deepEqual(finish(restored),final);restored.goto(cursor);assert.deepEqual(restored.view(),selected);
        }
    }
});

test('legacy grouping defaults left, invalid grouping is rejected, and non-flow exports stay unchanged',()=>{
    for(let cursor=0;cursor<=13;cursor++){
        const legacy=IntroSession.load({example:'flow',cursor,values:[2,4,6],operations:['add','multiply']});assert.equal(legacy.view().definition.grouping,'left');assert.deepEqual(legacy.view(),new IntroSession({values:[2,4,6],operations:['add','multiply'],grouping:'left',cursor}).view());assert.equal(legacy.export().grouping,'left');
    }
    for(const grouping of [undefined,null,0,false,{},[],['left'],'LEFT','right ','both']){assert.throws(()=>new IntroSession({grouping}));assert.throws(()=>IntroSession.load({example:'flow',cursor:0,grouping}));}
    for(const example of ['cpu','memory','disk']){
        for(const grouping of ['left','right','none',undefined])assert.throws(()=>new IntroSession({example,grouping}));
        const session=new IntroSession({example,cursor:3});assert.equal(Object.hasOwn(session.view().definition,'grouping'),false);assert.deepEqual(session.export(),{example,cursor:3});
    }
    const session=new IntroSession({grouping:'right'}),view=session.view(),saved=session.export();view.definition.grouping='left';saved.grouping='left';assert.equal(session.view().definition.grouping,'right');assert.equal(session.export().grouping,'right');
    assert.throws(()=>introExpression([1,2,3],['add','multiply'],'both'));
});

test('ungrouped expressions execute all sixteen pairs using multiplication and division precedence',()=>{
    const expected=[
        ['add','add',[0,1],30,32],['add','subtract',[0,1],30,28],['add','multiply',[1,0],12,36],['add','divide',[1,0],3,27],
        ['subtract','add',[0,1],18,20],['subtract','subtract',[0,1],18,16],['subtract','multiply',[1,0],12,12],['subtract','divide',[1,0],3,21],
        ['multiply','add',[0,1],144,146],['multiply','subtract',[0,1],144,142],['multiply','multiply',[0,1],144,288],['multiply','divide',[0,1],144,72],
        ['divide','add',[0,1],4,6],['divide','subtract',[0,1],4,2],['divide','multiply',[0,1],4,8],['divide','divide',[0,1],4,2],
    ];
    for(const [first,second,order,intermediate,result] of expected){
        const session=new IntroSession({values:[24,6,2],operations:[first,second],grouping:'none'}),definition=session.view().definition;
        assert.equal(definition.grouping,'none');assert.deepEqual(definition.order,order);assert.equal(definition.expression,`24 ${INTRO_OPERATIONS[first].symbol} 6 ${INTRO_OPERATIONS[second].symbol} 2`);assert.ok(definition.orderReason);
        const read=session.goto(5);assert.deepEqual([read.state.cpu.left,read.state.cpu.right],order[0]===0?[24,6]:[6,2]);assert.equal(session.step().state.cpu.result,intermediate);
        assert.equal(session.step().state.ram.intermediate,intermediate);const later=session.goto(9);assert.deepEqual([later.state.cpu.left,later.state.cpu.right],order[0]===0?[intermediate,2]:[24,intermediate]);
        assert.equal(finish(session).state.output.value,result);assert.equal(session.export().grouping,'none');
    }
});

test('equal-precedence division/multiplication and subtraction/addition associate from the left',()=>{
    const division=new IntroSession({values:[8,4,2],operations:['divide','multiply'],grouping:'none'});assert.equal(division.view().definition.expression,'8 ÷ 4 × 2');assert.match(division.view().definition.orderReason,/같으므로 왼쪽/);assert.equal(division.goto(7).state.ram.intermediate,2);assert.equal(finish(division).state.output.value,4);
    const subtraction=new IntroSession({values:[8,4,2],operations:['subtract','add'],grouping:'none'});assert.deepEqual(subtraction.view().definition.order,[0,1]);assert.equal(subtraction.goto(7).state.ram.intermediate,4);assert.equal(finish(subtraction).state.output.value,6);
    assert.equal(finish(new IntroSession({values:[8,4,2],operations:['divide','multiply'],grouping:'right'})).state.output.value,1);
    assert.equal(finish(new IntroSession({values:[8,4,2],operations:['subtract','add'],grouping:'right'})).state.output.value,2);
    assert.equal(introExpression([9,-2,-4],['subtract','divide'],'none'),'9 − (-2) ÷ (-4)');
});

test('focus identifies the actual expression operator, RAM operands, result slot, and phase at every flow stage',()=>{
    for(const grouping of ['left','right','none']){
        const session=new IntroSession({values:[2,4,6],operations:['add','multiply'],grouping}),initial=session.view(),order=initial.definition.order;
        assert.deepEqual(initial.step.focus,{phase:'idle',operationIndex:null,operandSlots:[],resultSlot:null});
        for(let cursor=1;cursor<=13;cursor++){
            const view=session.goto(cursor),focus=view.step.focus;assert.deepEqual(view.definition.steps[cursor-1].focus,focus);
            if(cursor<=3){assert.deepEqual(focus,{phase:'input',operationIndex:null,operandSlots:[['a','b','c'][cursor-1]],resultSlot:null});continue;}
            if(cursor>=12){assert.deepEqual(focus,{phase:'output',operationIndex:null,operandSlots:['result'],resultSlot:'result'});continue;}
            const first=cursor<8,phase=['control','read','compute','write'][(cursor-4)%4],slots=order[0]===0?(first?['a','b']:['intermediate','c']):(first?['b','c']:['a','intermediate']);
            assert.deepEqual(focus,{phase,operationIndex:order[first?0:1],operandSlots:slots,resultSlot:first?'intermediate':'result'});
            assert.equal(view.state.cpu.operation,view.definition.operations[focus.operationIndex]);
            if(phase!=='control')assert.deepEqual([view.state.cpu.left,view.state.cpu.right],slots.map(slot=>view.step.before.ram[slot]));
            if(phase==='write')assert.equal(view.state.ram[focus.resultSlot],view.state.cpu.result);
        }
    }
});

test('ungrouped fractions and division faults retain their real operator focus and do not invent later writes',()=>{
    const fractional=new IntroSession({values:[1,1,3],operations:['add','divide'],grouping:'none'});assert.deepEqual(fractional.view().definition.order,[1,0]);assert.match(fractional.view().definition.orderReason,/곱셈·나눗셈/);
    const mid=fractional.goto(7);assert.deepEqual(mid.state.exact.ram.intermediate,{numerator:1,denominator:3});assert.equal(mid.step.focus.operationIndex,1);const result=finish(fractional);assert.deepEqual(result.state.exact.output,{numerator:4,denominator:3});
    for(const [values,operations,end,operationIndex,slots,destination] of [
        [[2,4,0],['add','divide'],6,1,['b','c'],'intermediate'],
        [[2,0,4],['divide','add'],6,0,['a','b'],'intermediate'],
        [[2,4,0],['multiply','divide'],10,1,['intermediate','c'],'result'],
    ]){
        const session=new IntroSession({values,operations,grouping:'none'}),final=finish(session);assert.equal(final.end,end);assert.equal(final.state.status,'fault');assert.deepEqual(final.step.focus,{phase:'compute',operationIndex,operandSlots:slots,resultSlot:destination});assert.equal(final.step.token,null);assert.equal(final.state.ram.result,null);assert.equal(final.state.output.value,null);assert.deepEqual(final.definition.steps.at(-1).focus,final.step.focus);
        assert.deepEqual(IntroSession.load(session.export()).view(),final);session.previous();assert.equal(session.view().state.fault,null);assert.deepEqual(session.step(),final);
    }
});

test('focus metadata is safe for every example and returned metadata cannot mutate later views',()=>{
    const phases=new Set(['idle','input','control','read','compute','write','output']);
    for(const {id:example} of INTRO_EXAMPLES){
        const session=new IntroSession({example});
        for(let cursor=0;cursor<=session.view().end;cursor++){
            const {step}=session.goto(cursor);assert.ok(phases.has(step.focus.phase));assert.ok([null,0,1].includes(step.focus.operationIndex));assert.ok(Array.isArray(step.focus.operandSlots));assert.ok([null,'intermediate','result'].includes(step.focus.resultSlot));
        }
    }
    const session=new IntroSession({values:[2,4,6],operations:['add','multiply'],grouping:'none'}),view=session.goto(6),expected=structuredClone(view.step.focus);view.step.focus.operandSlots.push('fake');view.definition.steps[5].focus.operationIndex=0;view.definition.order[0]=0;
    assert.deepEqual(session.view().step.focus,expected);assert.deepEqual(session.view().definition.order,[1,0]);assert.deepEqual(session.previous().step.focus.operandSlots,['b','c']);
});

test('none grouping is explicit while legacy settings retain left grouping and its default arithmetic',()=>{
    const none=new IntroSession({grouping:'none'}),legacy=IntroSession.load({example:'flow',cursor:7});assert.equal(none.view().definition.expression,'5 × 3 × 10');assert.deepEqual(none.view().definition.order,[0,1]);assert.equal(legacy.view().definition.grouping,'left');assert.equal(legacy.view().state.ram.intermediate,15);
    assert.equal(finish(none).state.output.value,150);assert.equal(none.export().grouping,'none');assert.deepEqual(IntroSession.load(none.export()).view(),none.view());
    assert.deepEqual(legacy.view(),new IntroSession({grouping:'left',cursor:7}).view());
});

test('free expressions execute nested parentheses, precedence, unary signs, and exact decimals',()=>{
    for(const [expression,expected] of [
        ['((2+4)*(6-(3+1)))/2',{numerator:6,denominator:1}],
        ['2+(3*(4-1))/3',{numerator:5,denominator:1}],
        ['8/4*2',{numerator:4,denominator:1}],['8-4+2',{numerator:6,denominator:1}],
        ['1-(2-3)',{numerator:2,denominator:1}],['1/(1/3)',{numerator:3,denominator:1}],
        ['1/10*3',{numerator:3,denominator:10}],['-(1/3) + +2',{numerator:5,denominator:3}],
        ['−.5×(2+3)',{numerator:-5,denominator:2}],['+(-3)',{numerator:-3,denominator:1}],['--.5',{numerator:1,denominator:2}],['-0',{numerator:0,denominator:1}],
    ]){
        const compiled=compileExpression(expression),session=new IntroSession({example:'flow',expression}),initial=session.view(),final=finish(session);
        assert.equal(initial.definition.expressionMode,true);assert.equal(initial.definition.expression,expression);assert.equal(initial.state.status,'ready');
        assert.equal(final.end,compiled.inputs.length+compiled.plan.length*4+2);assert.equal(final.state.status,'complete');
        assert.deepEqual(final.state.exact.output,expected);assert.equal(final.state.output.value,expected.numerator/expected.denominator);assert.equal(Object.is(final.state.output.value,-0),false);
        assert.deepEqual(final.definition.expressionTokens,compiled.tokens);assert.deepEqual(final.definition.slots,compiled.slots);assert.deepEqual(final.definition.plan,compiled.plan);assert.equal(final.definition.resultSlot,compiled.resultSlot);
        assert.deepEqual(session.export(),{example:'flow',expression,cursor:final.cursor});
    }
    const decimal=finish(new IntroSession({expression:'1/10*3'}));assert.equal(decimal.state.output.value,0.3);assert.equal(introNumber(decimal.state.output.value,decimal.state.exact.output),'0.3');
});

test('a single literal uses input, output control, and output without a fabricated arithmetic or result copy',()=>{
    for(const expression of ['42','  .5  ','((5))']){
        const session=new IntroSession({expression}),compiled=compileExpression(expression);assert.equal(session.view().end,3);assert.equal(session.view().definition.resultSlot,'v0');assert.deepEqual(session.view().definition.plan,[]);
        const input=session.step();assert.equal(input.step.operation,'input');assert.equal(input.state.ram.v0,compiled.inputs[0].value);assert.equal(input.state.ram.result,null);
        const control=session.step();assert.equal(control.step.focus.phase,'output');assert.equal(control.step.focus.resultSlot,'v0');assert.equal(control.state.cpu.result,null);assert.equal(control.state.output.value,null);
        const output=session.step();assert.equal(output.state.output.value,compiled.inputs[0].value);assert.equal(output.state.ram.result,null);assert.equal(output.state.cpu.result,null);assert.deepEqual(output.state.exact.output,compiled.inputs[0].exact);assert.deepEqual(session.step(),output);
    }
});

test('each free-expression operation records the real control, operands, equation, computation, and write focus',()=>{
    const expression='-(1/3)+ +2',compiled=compileExpression(expression),session=new IntroSession({expression}),count=compiled.inputs.length;
    for(const [index,input] of compiled.inputs.entries()){
        const view=session.goto(index+1);assert.equal(view.step.token,input.value);assert.deepEqual(view.step.exact,input.exact);assert.equal(view.step.focus.nodeId,input.id);assert.deepEqual(view.step.focus.activeRanges,[input.range]);
    }
    for(const [index,node] of compiled.plan.entries()){
        const start=count+4*index,control=session.goto(start+1),read=session.step(),compute=session.step(),write=session.step();
        assert.equal(control.state.cpu.instruction,control.state.ram.program[index]);assert.equal(control.state.cpu.operation,node.operation);assert.equal(control.state.cpu.arity,node.arity);assert.equal(control.state.cpu.result,null);
        assert.deepEqual([read.state.cpu.left,...(node.arity===2?[read.state.cpu.right]:[])],node.operandSlots.map(id=>read.state.ram[id]));if(node.arity===1)assert.equal(read.state.cpu.right,null);
        assert.equal(typeof read.state.cpu.equation,'string');assert.ok(!read.state.cpu.equation.includes('='));assert.ok(compute.state.cpu.equation.includes(' = '));assert.equal(write.state.ram[node.resultSlot],compute.state.cpu.result);assert.deepEqual(write.state.exact.ram[node.resultSlot],compute.state.exact.cpu.result);
        for(const [phase,view] of [['control',control],['read',read],['compute',compute],['write',write]]){
            assert.equal(view.step.focus.phase,phase);assert.equal(view.step.focus.nodeId,node.id);assert.equal(view.step.focus.operationIndex,index);assert.deepEqual(view.step.focus.operandSlots,node.operandSlots);assert.equal(view.step.focus.resultSlot,node.resultSlot);assert.deepEqual(view.step.focus.activeRanges,[[node.start,node.end]]);assert.deepEqual(view.definition.steps[view.cursor-1].focus,view.step.focus);
        }
    }
    const inverse=new IntroSession({expression:'1/(1/3)'}),outer=inverse.goto(9),inner=outer.definition.plan[0];assert.equal(outer.state.cpu.equation,'1 ÷ (1/3)');assert.deepEqual(outer.step.focus.reusedRanges,[[inner.start,inner.end]]);assert.equal(outer.definition.expression.slice(inner.start,inner.end),'(1/3)');
});

test('free-expression zero division and range overflow stop at the actual compute boundary before any invalid write',()=>{
    for(const [expression,end,code] of [
        ['1/0',5,'DIVISION_BY_ZERO'],['1/(2-2)',10,'DIVISION_BY_ZERO'],
        ['999999*999999*999999',10,'NUMBER_RANGE'],['(999999*999999/999998)*(999998/999999)',20,'NUMBER_RANGE'],
    ]){
        const session=new IntroSession({expression}),initial=session.view();assert.equal(initial.state.status,'ready');assert.equal(initial.state.fault,null);assert.equal(initial.end,end);
        const before=session.goto(end-1);assert.equal(before.state.fault,null);const failed=session.step();assert.equal(failed.state.status,'fault');assert.equal(failed.state.fault.code,code);assert.equal(failed.step.focus.phase,'compute');assert.equal(failed.step.focus.nodeId,failed.state.fault.nodeId);
        assert.equal(failed.step.reason,failed.state.fault.message);assert.equal(failed.step.token,null);assert.equal(failed.state.cpu.result,null);assert.equal(failed.state.exact.cpu.result,null);assert.equal(failed.state.ram.result,null);assert.equal(failed.state.output.value,null);assert.ok(!failed.state.cpu.equation.includes('='));
        assert.deepEqual(session.step(256),failed);assert.deepEqual(session.previous(),before);assert.deepEqual(session.step(),failed);assert.deepEqual(IntroSession.load(session.export()).view(),failed);assert.throws(()=>session.goto(end+1));assert.throws(()=>IntroSession.load({...session.export(),cursor:end+1}));
    }
});

test('every stage of nested, unary, literal-only, and failed expressions rewinds, saves, reloads, and resumes exactly',()=>{
    for(const expression of ['((2+4)*(6-(3+1)))/2','-(1/3)+ +2','  .5 ','1/(2-2)','999999*999999*999999']){
        const session=new IntroSession({expression}),final=finish(session);
        for(let cursor=0;cursor<=final.end;cursor++){
            const selected=session.goto(cursor),saved=JSON.parse(JSON.stringify(session.export())),restored=IntroSession.load(saved);assert.deepEqual(saved,{example:'flow',expression,cursor});assert.deepEqual(restored.view(),selected);assert.deepEqual(finish(restored),final);restored.goto(cursor);assert.deepEqual(restored.view(),selected);
        }
    }
});

test('expression DTOs trust only source and cursor and remain separate from every legacy configuration',()=>{
    for(const expression of [undefined,null,1,{},'','5.','1e3','2(3)','1.0000001','1000000'])assert.throws(()=>new IntroSession({expression}));
    for(const key of ['values','operations','grouping']){
        for(const value of [undefined,key==='values'?[1,2,3]:key==='operations'?['add','multiply']:'none'])assert.throws(()=>new IntroSession({expression:'1+2',[key]:value}));
    }
    for(const example of ['cpu','memory','disk'])assert.throws(()=>new IntroSession({example,expression:'1+2'}));
    for(const extra of [{plan:[]},{slots:[]},{state:{}},{expressionTokens:[]}])assert.throws(()=>IntroSession.load({example:'flow',expression:'1+2',cursor:0,...extra}));
    assert.throws(()=>IntroSession.load({expression:'1+2',cursor:0}));assert.throws(()=>IntroSession.load({example:'flow',expression:'1+2'}));assert.throws(()=>IntroSession.load({example:'flow',expression:'1+2',cursor:null}));
    const legacy=finish(new IntroSession());assert.equal(legacy.state.output.value,150);assert.equal(Object.hasOwn(legacy.definition,'expressionMode'),false);assert.deepEqual(legacy.definition.values,[5,3,10]);
});

test('the maximum 32-operation expression remains bounded at 163 stages and returned planning metadata is isolated',()=>{
    const expression=Array(33).fill('1').join('+'),session=new IntroSession({expression});assert.equal(session.view().end,163);assert.equal(session.view().definition.plan.length,32);assert.equal(session.view().definition.slots.filter(slot=>slot.kind==='input').length,33);
    const view=session.view();view.definition.plan[0].operandSlots[0]='fake';view.definition.expressionTokens[0].text='999';view.definition.slots[0].range[0]=100;view.state.input.values[0]=999;
    const final=finish(session);assert.equal(final.state.output.value,33);assert.equal(final.state.status,'complete');assert.equal(final.cursor,163);assert.equal(session.view().definition.plan[0].operandSlots[0],'v0');
    for(const cursor of [0,1,33,36,161,163]){session.goto(cursor);assert.deepEqual(IntroSession.load(session.export()).view(),session.view());}
    assert.throws(()=>new IntroSession({expression:Array(34).fill('1').join('+')}));assert.throws(()=>new IntroSession({expression:'('.repeat(17)+'1'+')'.repeat(17)}));
});

test('a repeated variable enters RAM once and later reads use its same address without changing the binding',()=>{
    const expression='(a+b)*(a+c)',variables={a:2,b:4,c:6},session=new IntroSession({expression,variables}),initial=session.view();
    assert.equal(initial.end,17);assert.deepEqual(initial.state.input.values,[2,4,6]);assert.deepEqual(initial.definition.variables,variables);
    assert.deepEqual(initial.definition.slots.map(slot=>[slot.id,slot.address]),[['v0',0],['v1',1],['t1',3],['v2',2],['t2',4],['result',5]]);assert.equal(initial.definition.slots.filter(slot=>slot.variable==='a').length,1);assert.equal(initial.state.ram.v0,null);
    const input=session.step();assert.equal(input.step.operation,'prepare');assert.equal(input.step.from,null);assert.equal(input.step.to,'memory');assert.equal(input.step.token,null);assert.deepEqual(input.step.focus.activeRanges,[[1,2],[7,8]]);assert.equal(input.state.input.next,1);assert.equal(input.state.ram.v0,2);
    const first=session.goto(5),second=session.goto(9);assert.deepEqual(first.step.focus.operandSlots,['v0','v1']);assert.deepEqual(second.step.focus.operandSlots,['v0','v2']);assert.deepEqual([first.state.cpu.left,first.state.cpu.right],[2,4]);assert.deepEqual([second.state.cpu.left,second.state.cpu.right],[2,6]);
    for(const [cursor,result] of [[6,6],[10,8],[14,48]])assert.equal(session.goto(cursor).state.cpu.result,result);
    const final=finish(session);assert.equal(final.state.output.value,48);assert.equal(final.state.ram.v0,2);assert.equal(final.state.ram.v1,4);assert.equal(final.state.ram.v2,6);assert.deepEqual(final.state.exact.output,{numerator:48,denominator:1});
    assert.deepEqual(session.export(),{example:'flow',expression,variables,cursor:17});
});

test('the same variable can supply both CPU operands and literal inputs remain separate cells',()=>{
    const session=new IntroSession({expression:'a+a',variables:{a:3}});assert.equal(session.view().end,7);assert.equal(session.view().definition.slots.filter(slot=>slot.kind==='input').length,1);
    const read=session.goto(3);assert.deepEqual(read.step.focus.operandSlots,['v0','v0']);assert.deepEqual([read.state.cpu.left,read.state.cpu.right],[3,3]);assert.equal(read.state.cpu.equation,'3 + 3');assert.equal(finish(session).state.output.value,6);
    const mixed=new IntroSession({expression:'a+2+a+2',variables:{a:3}});assert.deepEqual(mixed.view().state.input.values,[3,2,2]);assert.equal(mixed.view().end,17);assert.equal(finish(mixed).state.output.value,10);
    const lone=new IntroSession({expression:'a',variables:{a:-0.5,unused:4}});assert.equal(lone.view().end,3);assert.equal(lone.view().definition.resultSlot,'v0');const output=finish(lone);assert.equal(output.state.output.value,-0.5);assert.equal(output.state.ram.result,null);assert.equal(output.definition.slots.length,1);assert.equal(output.definition.slots[0].label,'변수 a');
});

test('variable decimals and negative values participate in exact arithmetic and explicit unary steps',()=>{
    for(const [expression,variables,expected] of [
        ['a+b',{a:0.1,b:0.2},{numerator:3,denominator:10}],['a/b',{a:-1,b:3},{numerator:-1,denominator:3}],
        ['-a',{a:-0.5},{numerator:1,denominator:2}],['a+a',{a:0.000001},{numerator:1,denominator:500000}],
        ['a',{a:-0},{numerator:0,denominator:1}],['a-b',{a:-999999,b:999999},{numerator:-1999998,denominator:1}],
    ]){
        const session=new IntroSession({expression,variables}),final=finish(session);assert.deepEqual(final.state.exact.output,expected);assert.equal(final.state.output.value,expected.numerator/expected.denominator);assert.equal(Object.is(final.state.output.value,-0),false);
        if(expression==='-a'){assert.deepEqual(final.definition.plan.map(node=>node.operation),['negate']);assert.equal(session.goto(3).state.cpu.equation,'−(-0.5)');}
    }
});

test('variable zero division and overflow fault only at their real compute boundary without changing input cells',()=>{
    for(const [expression,variables,end,code] of [['a/a',{a:0},4,'DIVISION_BY_ZERO'],['a/(b-b)',{a:2,b:4},9,'DIVISION_BY_ZERO'],['a*a*a',{a:999999},8,'NUMBER_RANGE']]){
        const session=new IntroSession({expression,variables}),initial=session.view();assert.equal(initial.end,end);assert.equal(initial.state.status,'ready');
        const prior=session.goto(end-1),failed=session.step();assert.equal(failed.state.status,'fault');assert.equal(failed.state.fault.code,code);assert.equal(failed.step.focus.phase,'compute');assert.equal(failed.state.cpu.result,null);assert.equal(failed.state.ram.result,null);assert.equal(failed.state.output.value,null);
        for(const slot of failed.definition.slots.filter(slot=>slot.variable))assert.equal(failed.state.ram[slot.id],variables[slot.variable]);
        assert.deepEqual(session.previous(),prior);assert.deepEqual(session.step(),failed);assert.throws(()=>IntroSession.load({...session.export(),cursor:end+1}));
    }
});

test('every variable lesson boundary rewinds, saves all bindings, reloads, and resumes deterministically',()=>{
    for(const [expression,variables] of [['(a+b)*(a+c)',{a:2,b:4,c:6,unused:-3}],['a+a',{a:0.1}],['a',{a:-0.000001}],['a/(b-b)',{a:2,b:4}],['a*a*a',{a:999999}],['2+3',{}]]){
        const session=new IntroSession({expression,variables}),final=finish(session);
        for(let cursor=0;cursor<=final.end;cursor++){
            const selected=session.goto(cursor),saved=JSON.parse(JSON.stringify(session.export())),restored=IntroSession.load(saved);assert.deepEqual(saved,{example:'flow',expression,variables,cursor});assert.deepEqual(restored.view(),selected);assert.deepEqual(finish(restored),final);restored.goto(cursor);assert.deepEqual(restored.view(),selected);
        }
    }
});

test('explicit variable maps including empty and unused bindings survive while legacy exports retain their shape',()=>{
    const omitted=new IntroSession({expression:'2+3'}),empty=new IntroSession({expression:'2+3',variables:{}});assert.equal(Object.hasOwn(omitted.export(),'variables'),false);assert.equal(Object.hasOwn(omitted.view().definition,'variables'),false);assert.deepEqual(empty.export().variables,{});assert.deepEqual(empty.view().definition.variables,{});
    const unused=new IntroSession({expression:'2+3',variables:{unused:2}});assert.equal(unused.view().end,8);assert.deepEqual(unused.view().state.input.values,[2,3]);assert.equal(unused.view().definition.slots.some(slot=>slot.variable),false);assert.deepEqual(unused.export().variables,{unused:2});
    for(const value of [{variables:{}},{values:[1,2,3],variables:{}},{expression:'1',values:undefined,variables:{}},{expression:'1',operations:['add','add'],variables:{}},{expression:'1',grouping:'none',variables:{}},{expression:'a',variables:undefined},{expression:'a',variables:null},{expression:'a',variables:[]},{expression:'a',variables:{}}])assert.throws(()=>new IntroSession(value));
    for(const example of ['cpu','memory','disk'])for(const value of [{example,variables:{}},{example,expression:'a',variables:{a:2}}])assert.throws(()=>new IntroSession(value));
    const legacy=new IntroSession();assert.equal(Object.hasOwn(legacy.export(),'variables'),false);assert.equal(finish(legacy).state.output.value,150);
});

test('binding configuration and addressed RAM metadata are isolated from caller and returned view mutations',()=>{
    const variables={a:0.5,unused:7},session=new IntroSession({expression:'a+a',variables}),view=session.step(),saved=session.export();variables.a=100;view.definition.variables.a=101;view.definition.slots[0].address=99;view.state.ram.v0=999;view.step.focus.activeRanges[0][0]=44;saved.variables.a=103;
    assert.deepEqual(session.export().variables,{a:0.5,unused:7});assert.equal(session.view().definition.slots[0].address,0);assert.deepEqual(session.view().step.focus.activeRanges,[[0,1],[2,3]]);assert.equal(session.view().state.ram.v0,0.5);assert.equal(finish(session).state.output.value,1);
    const maximum=new IntroSession({expression:Array(33).fill('a').join('+'),variables:{a:1}});assert.equal(maximum.view().end,131);assert.equal(maximum.view().definition.slots.filter(slot=>slot.kind==='input').length,1);assert.equal(finish(maximum).state.output.value,33);
});

test('self assignment reads the old RAM value and overwrites the same address only after CPU computation',()=>{
    const session=new IntroSession({expression:'a=a+1',variables:{a:2}}),initial=session.view(),slot=initial.definition.slots.find(slot=>slot.variable==='a');assert.equal(initial.end,8);assert.equal(initial.definition.stageCount,8);assert.equal(slot.address,0);assert.equal(initial.definition.resultSlot,slot.id);assert.equal(initial.definition.slots.length,2);
    const read=session.goto(4);assert.deepEqual([read.state.cpu.left,read.state.cpu.right],[2,1]);assert.equal(read.state.ram[slot.id],2);assert.deepEqual(read.step.focus.activeRanges,[[2,5]]);assert.equal(read.state.cpu.equation,'2 + 1');
    const compute=session.step();assert.equal(compute.state.cpu.result,3);assert.equal(compute.state.ram[slot.id],2);assert.equal(compute.state.output.value,null);assert.deepEqual(compute.step.focus.activeRanges,[[2,5]]);
    const write=session.step();assert.equal(write.step.operation,'write');assert.equal(write.step.focus.assignment,true);assert.equal(write.step.focus.resultSlot,slot.id);assert.deepEqual(write.step.focus.activeRanges,[[2,5],[0,1],[1,2]]);assert.equal(write.step.before.ram[slot.id],2);assert.equal(write.step.after.ram[slot.id],3);assert.deepEqual(write.step.before.exact.ram[slot.id],{numerator:2,denominator:1});assert.deepEqual(write.step.after.exact.ram[slot.id],{numerator:3,denominator:1});assert.equal(write.step.token,3);assert.equal(write.state.ram.result,null);
    assert.equal(finish(session).state.output.value,3);assert.deepEqual(session.export(),{example:'flow',expression:'a=a+1',variables:{a:2},cursor:8});assert.deepEqual(session.view().definition.variables,{a:2});assert.equal(session.step(256).state.output.value,3);
});

test('assignment of a literal or variable copies through control and read before a write with no arithmetic stage',()=>{
    for(const [expression,variables,expected,end,writeTick] of [['a=7',{a:2},7,7,5],['a=b',{a:2,b:-0.5},-0.5,7,5],['a=a',{a:2},2,6,4]]){
        const session=new IntroSession({expression,variables}),initial=session.view();assert.equal(initial.end,end);assert.deepEqual(initial.definition.plan,[]);assert.equal(initial.definition.stageCount,end);assert.equal(initial.definition.steps.filter(step=>step.focus.phase==='compute').length,0);
        const control=session.goto(writeTick-2);assert.equal(control.state.cpu.operation,'copy');assert.equal(control.state.cpu.role,'control');assert.equal(control.state.cpu.arity,1);assert.equal(control.state.cpu.result,null);
        const read=session.step();assert.equal(read.state.cpu.left,expected);assert.equal(read.state.cpu.right,null);assert.equal(read.state.cpu.result,expected);assert.equal(read.state.cpu.role,'control');assert.equal(read.state.ram.v0,variables.a);assert.match(read.state.cpu.equation,/ 복사$/);assert.equal(read.state.cpu.equation.includes('='),false);
        const write=session.step();assert.equal(write.step.focus.assignment,true);assert.equal(write.step.before.ram.v0,variables.a);assert.equal(write.step.after.ram.v0,expected);assert.equal(write.state.cpu.operation,'copy');assert.equal(finish(session).state.output.value,expected);assert.deepEqual(session.export().variables,variables);
    }
});

test('nested and noncommutative assignment RHS calculations retain the target initial value until the final write',()=>{
    for(const [expression,variables,expected] of [['a=(b+c)*(a-1)',{a:2,b:4,c:6},10],['a=b/(a-c)',{a:8,b:20,c:3},4],['a=a/3',{a:1},1/3],['a=-a',{a:-2},2],['a=b*2',{a:99,b:3},6]]){
        const session=new IntroSession({expression,variables}),initial=session.view(),writeTick=initial.end-2;
        for(let cursor=1;cursor<writeTick;cursor++)assert.equal(session.goto(cursor).state.ram.v0,variables.a);
        const write=session.goto(writeTick);assert.equal(write.step.focus.assignment,true);assert.equal(write.state.ram.v0,expected);assert.equal(write.step.before.ram.v0,variables.a);assert.equal(finish(session).state.output.value,expected);
        if(expression==='a=a/3')assert.deepEqual(write.state.exact.ram.v0,{numerator:1,denominator:3});
        assert.equal(session.view().definition.slots.filter(slot=>slot.variable==='a').length,1);assert.equal(Object.hasOwn(session.view().state.ram,'result'),true);assert.equal(session.view().state.ram.result,null);
    }
});

test('a failed assignment preserves the target value and exact fraction without inventing a later write or output',()=>{
    for(const [expression,variables,end,code] of [['a=a/(b-b)',{a:2,b:4},9,'DIVISION_BY_ZERO'],['a=1/0',{a:7},6,'DIVISION_BY_ZERO'],['a=a*a*a',{a:999999},8,'NUMBER_RANGE']]){
        const session=new IntroSession({expression,variables}),initial=session.view();assert.equal(initial.end,end);const failed=finish(session);assert.equal(failed.state.status,'fault');assert.equal(failed.state.fault.code,code);assert.equal(failed.state.ram.v0,variables.a);assert.deepEqual(failed.state.exact.ram.v0,{numerator:variables.a,denominator:1});assert.equal(failed.state.output.value,null);assert.equal(failed.state.cpu.result,null);assert.equal(failed.step.focus.assignment,undefined);assert.equal(failed.definition.steps.some(step=>step.focus.assignment),false);
        assert.deepEqual(session.export().variables,variables);assert.throws(()=>IntroSession.load({...session.export(),cursor:end+1}));const before=session.previous();assert.equal(before.state.fault,null);assert.deepEqual(session.step(),failed);
    }
});

test('every arithmetic, copy, exact-fraction, and failed assignment boundary restores and replays from immutable inputs',()=>{
    for(const [expression,variables] of [['a=a+1',{a:2}],['a=(b+c)*(a-1)',{a:2,b:4,c:6}],['a=b',{a:2,b:-0.5,unused:7}],['a=7',{a:2}],['a=a',{a:2}],['a=a/3',{a:1}],['a=a/(b-b)',{a:2,b:4}],['a=a*a*a',{a:999999}]]){
        const session=new IntroSession({expression,variables}),final=finish(session);
        for(let cursor=0;cursor<=final.end;cursor++){
            const selected=session.goto(cursor),saved=JSON.parse(JSON.stringify(session.export())),restored=IntroSession.load(saved);assert.deepEqual(saved,{example:'flow',expression,variables,cursor});assert.deepEqual(restored.view(),selected);assert.deepEqual(finish(restored),final);restored.goto(cursor);assert.deepEqual(restored.view(),selected);
        }
        session.goto(0);assert.deepEqual(finish(session),final);
    }
});

test('assignment syntax is validated before simulation and returned target metadata cannot mutate execution',()=>{
    for(const expression of ['a=b=1','a=(b=1)','(a)=1','(a=1)','a==1','a!=1','a<=1','a>=1','1=a','a+=1','a=','=1'])assert.throws(()=>new IntroSession({expression,variables:{a:2,b:3}}));
    assert.throws(()=>new IntroSession({expression:'a=1'}),/변수 a/);assert.throws(()=>new IntroSession({expression:'a=b',variables:{a:2}}),/변수 b/);
    const session=new IntroSession({expression:'a=a+1',variables:{a:2}}),view=session.goto(6),saved=session.export();view.definition.assignment.variable='b';view.definition.assignment.targetRange[0]=44;view.step.focus.activeRanges[0][0]=44;saved.variables.a=7;assert.equal(session.view().definition.assignment.variable,'a');assert.deepEqual(session.view().definition.assignment.targetRange,[0,1]);assert.deepEqual(session.view().step.focus.activeRanges,[[2,5],[0,1],[1,2]]);assert.equal(finish(session).state.output.value,3);assert.equal(session.export().variables.a,2);
});

test('the largest assignment is bounded at 164 stages while pure expressions retain their existing 163 stages',()=>{
    const rhs=Array(33).fill('1').join('+'),session=new IntroSession({expression:'a='+rhs,variables:{a:2}});assert.equal(session.view().end,164);assert.equal(session.view().definition.stageCount,164);assert.equal(session.view().definition.slots.length,65);const write=session.goto(162);assert.equal(write.step.focus.assignment,true);assert.equal(write.step.before.ram.v0,2);assert.equal(write.state.ram.v0,33);assert.equal(finish(session).state.output.value,33);
    const pure=new IntroSession({expression:rhs});assert.equal(pure.view().end,163);assert.equal(pure.view().definition.stageCount,163);assert.equal(Object.hasOwn(pure.view().definition,'assignment'),false);
});

test('sequential assignments read the RAM value written by the preceding statement and record one final observation',()=>{
    const expression='a=a+1; b=a*2',variables={a:2,b:0},session=new IntroSession({expression,variables}),initial=session.view();assert.equal(initial.end,14);assert.equal(initial.definition.stageCount,14);assert.equal(initial.step.focus.statementIndex,null);assert.deepEqual(initial.state.input.values,[2,0,1,2]);assert.equal(Object.hasOwn(initial.definition,'assignment'),false);
    for(let tick=1;tick<=4;tick++){const view=session.goto(tick);assert.equal(view.step.focus.statementIndex,null);}const prepared=session.view();assert.deepEqual([prepared.state.ram.v0,prepared.state.ram.v1,prepared.state.ram.v2,prepared.state.ram.v3],[2,0,1,2]);
    const firstRead=session.goto(6);assert.equal(firstRead.step.focus.statementIndex,0);assert.deepEqual([firstRead.state.cpu.left,firstRead.state.cpu.right],[2,1]);assert.equal(session.step().state.cpu.result,3);const firstWrite=session.step();assert.equal(firstWrite.step.before.ram.v0,2);assert.equal(firstWrite.state.ram.v0,3);assert.equal(firstWrite.step.focus.assignment,true);
    const secondRead=session.goto(10);assert.equal(secondRead.step.focus.statementIndex,1);assert.deepEqual([secondRead.state.cpu.left,secondRead.state.cpu.right],[3,2]);assert.equal(secondRead.state.ram.v1,0);assert.equal(session.step().state.cpu.result,6);const secondWrite=session.step();assert.equal(secondWrite.step.before.ram.v1,0);assert.equal(secondWrite.state.ram.v1,6);
    const final=finish(session);assert.equal(final.state.output.value,6);assert.equal(final.step.focus.statementIndex,1);assert.equal(final.definition.steps.filter(step=>step.operation==='observe').length,1);assert.deepEqual(final.definition.variables,variables);assert.deepEqual(session.export(),{example:'flow',expression,variables,cursor:14});
});

test('repeated writes to one variable use its updated value while the initial binding stays immutable',()=>{
    const session=new IntroSession({expression:'a=a+1; a=a+1; a=a+1',variables:{a:2}});assert.equal(session.view().end,18);assert.equal(session.view().definition.slots.filter(slot=>slot.variable==='a').length,1);
    for(const [tick,before,after,index] of [[8,2,3,0],[12,3,4,1],[16,4,5,2]]){const view=session.goto(tick);assert.equal(view.step.before.ram.v0,before);assert.equal(view.state.ram.v0,after);assert.equal(view.step.focus.statementIndex,index);assert.equal(view.step.focus.resultSlot,'v0');assert.deepEqual(view.definition.variables,{a:2});}
    assert.equal(finish(session).state.output.value,5);assert.deepEqual(session.export().variables,{a:2});session.goto(0);assert.equal(finish(session).state.output.value,5);
});

test('copy and arithmetic statements run in source order with matching CPU instructions and focus',()=>{
    const session=new IntroSession({expression:'a=7; b=a; a=b+1',variables:{a:2,b:0}});assert.equal(session.view().end,16);assert.deepEqual(session.view().definition.statements.map(statement=>statement.stageCount),[3,3,4]);
    const first=session.goto(7);assert.equal(first.state.ram.v0,7);assert.equal(first.step.focus.statementIndex,0);assert.equal(first.state.cpu.operation,'copy');
    const copyRead=session.goto(9);assert.equal(copyRead.state.cpu.left,7);assert.equal(copyRead.step.focus.statementIndex,1);assert.equal(copyRead.state.cpu.role,'control');assert.equal(copyRead.state.cpu.instruction,copyRead.state.ram.program[1]);assert.equal(session.step().state.ram.v1,7);
    const arithmeticRead=session.goto(12);assert.deepEqual([arithmeticRead.state.cpu.left,arithmeticRead.state.cpu.right],[7,1]);assert.equal(arithmeticRead.state.cpu.instruction,arithmeticRead.state.ram.program[2]);assert.equal(arithmeticRead.step.focus.statementIndex,2);assert.equal(session.step().state.cpu.result,8);assert.equal(session.step().state.ram.v0,8);assert.equal(finish(session).state.output.value,8);
    const copyLast=finish(new IntroSession({expression:'a=a+1; b=a',variables:{a:2,b:0}}));assert.equal(copyLast.state.output.value,3);assert.equal(copyLast.step.focus.statementIndex,1);assert.equal(copyLast.step.focus.nodeId,copyLast.definition.resultSlot);assert.deepEqual(copyLast.step.focus.reusedRanges,[]);
});

test('a later fault keeps earlier writes and preserves the failing target while using current RAM operands',()=>{
    for(const [expression,variables,end,code,aValue,bValue] of [['a=a+1; b=1/(a-a)',{a:2,b:0},15,'DIVISION_BY_ZERO',3,0],['a=a-2; b=1/a',{a:2,b:7},11,'DIVISION_BY_ZERO',0,7],['a=a+1; b=a*a*a',{a:999998,b:7},14,'NUMBER_RANGE',999999,7]]){
        const session=new IntroSession({expression,variables}),failed=finish(session);assert.equal(failed.end,end);assert.equal(failed.state.status,'fault');assert.equal(failed.state.fault.code,code);assert.equal(failed.state.fault.statementIndex,1);assert.equal(failed.step.focus.statementIndex,1);assert.equal(failed.state.ram.v0,aValue);assert.equal(failed.state.ram.v1,bValue);assert.equal(failed.state.output.value,null);assert.deepEqual(session.export().variables,variables);assert.throws(()=>IntroSession.load({...session.export(),cursor:end+1}));
    }
    const repeatedTarget=finish(new IntroSession({expression:'a=a+1; a=1/(a-a)',variables:{a:2}}));assert.equal(repeatedTarget.end,14);assert.equal(repeatedTarget.state.ram.v0,3);assert.equal(repeatedTarget.state.fault.statementIndex,1);assert.equal(repeatedTarget.state.output.value,null);assert.deepEqual(repeatedTarget.definition.variables,{a:2});
});

test('exact fractions flow through subsequent statement reads without falling back to initial values',()=>{
    const session=new IntroSession({expression:'a=a/3; b=a+a; a=b/2',variables:{a:1,b:0}}),final=finish(session);assert.equal(final.end,18);assert.deepEqual(final.state.exact.ram.v0,{numerator:1,denominator:3});assert.deepEqual(final.state.exact.ram.v1,{numerator:2,denominator:3});assert.deepEqual(final.state.exact.output,{numerator:1,denominator:3});
    const read=session.goto(10);assert.deepEqual(read.state.exact.cpu.left,{numerator:1,denominator:3});assert.deepEqual(read.state.exact.cpu.right,{numerator:1,denominator:3});assert.equal(read.state.cpu.equation,'(1/3) + (1/3)');
});

test('every multi-statement boundary exports initial inputs and restores the same live RAM and current statement',()=>{
    for(const expression of ['a=a+1; b=a*2','a=a+1\nb=a*2;','a=7; b=a; a=b+1','a=a+1; a=a+1; a=a+1','a=a/3; b=a+a; a=b/2','a=a+1; b=1/(a-a)']){
        const variables={a:2,b:0},session=new IntroSession({expression,variables}),final=finish(session);
        for(let cursor=0;cursor<=final.end;cursor++){const selected=session.goto(cursor),saved=JSON.parse(JSON.stringify(session.export())),restored=IntroSession.load(saved);assert.deepEqual(saved,{example:'flow',expression,variables,cursor});assert.deepEqual(restored.view(),selected);assert.deepEqual(finish(restored),final);restored.goto(cursor);assert.deepEqual(restored.view(),selected);}
    }
});

test('legacy newline expressions and single assignments retain their addresses and stages',()=>{
    for(const expression of ['2+\n3','a=a+\n1','a=(a+\n1)','a=\na+1','a=a+1;']){const session=new IntroSession({expression,variables:{a:2}});assert.equal(session.view().end,8);assert.equal(Object.hasOwn(session.view().definition,'statements'),false);if(session.view().definition.assignment){assert.equal(session.view().definition.slots[0].variable,'a');assert.equal(session.view().definition.slots[0].address,0);assert.equal(finish(session).state.output.value,3);}else assert.equal(finish(session).state.output.value,5);}
});

test('multi-statement snapshots are isolated and the 239-stage maximum stops after one final observation',()=>{
    const simple=new IntroSession({expression:'a=a+1; b=a*2',variables:{a:2,b:0}}),view=simple.goto(8);view.definition.statements[0].assignment.targetSlot='fake';view.definition.statements[1].range[0]=99;view.step.focus.statementIndex=9;view.state.ram.v0=99;assert.equal(simple.view().state.ram.v0,3);assert.equal(simple.view().step.focus.statementIndex,0);assert.equal(finish(simple).state.output.value,6);
    const names=Array.from({length:16},(_,index)=>String.fromCharCode(97+index)),variables=Object.fromEntries(names.map(name=>[name,0])),expression='a='+Array(33).fill('1').join('+')+';'+names.slice(1).map(name=>name+'=1').join(';'),session=new IntroSession({expression,variables});assert.equal(session.view().end,239);assert.equal(session.view().definition.stageCount,239);assert.equal(session.view().definition.slots.length,95);assert.equal(session.goto(191).state.ram.v0,0);assert.equal(session.step().state.ram.v0,33);const final=finish(session);assert.equal(final.cursor,239);assert.equal(final.state.output.value,1);assert.equal(final.step.focus.statementIndex,15);assert.equal(final.definition.steps.filter(step=>step.operation==='observe').length,1);assert.deepEqual(session.step(256),final);for(const cursor of [0,64,192,237,239]){session.goto(cursor);assert.deepEqual(IntroSession.load(session.export()).view(),session.view());}
});
