import test from 'node:test';
import assert from 'node:assert/strict';
import {IntroComparison,loadIntroState} from '../resources/js/intro-comparison.js';
import {IntroSession} from '../resources/js/intro-model.js';

const config={values:[2,4,6],operations:['add','multiply']};
test('both groupings share a stage while their arithmetic and RAM remain independent',()=>{
    const session=new IntroComparison(config);
    session.goto(6);let v=session.view();assert.equal(v.left.state.cpu.result,6);assert.equal(v.right.state.cpu.result,24);
    session.step();v=session.view();assert.equal(v.left.state.ram.intermediate,6);assert.equal(v.right.state.ram.intermediate,24);
    session.goto(9);v=session.view();assert.deepEqual([v.left.state.cpu.left,v.left.state.cpu.right],[6,6]);assert.deepEqual([v.right.state.cpu.left,v.right.state.cpu.right],[2,24]);
    session.goto(13);v=session.view();assert.equal(v.left.state.output.value,36);assert.equal(v.right.state.output.value,26);assert.equal(v.cursor,13);
});
test('one failed reducer stays at its real error boundary while its peer continues',()=>{
    const session=new IntroComparison({values:[5,0,3],operations:['divide','add']});session.goto(13);const v=session.view();
    assert.equal(v.cursor,13);assert.equal(v.left.cursor,6);assert.equal(v.left.state.status,'fault');assert.equal(v.right.cursor,13);assert.equal(v.right.state.output.value,5/3);
    session.goto(5);assert.equal(session.view().left.state.fault,null);session.step();assert.equal(session.view().left.state.status,'fault');
});
test('two errors stop at different boundaries and limit the shared cursor to the later one',()=>{
    const session=new IntroComparison({values:[5,0,3],operations:['divide','divide']});assert.equal(session.view().end,10);
    session.step(256);assert.equal(session.view().left.cursor,6);assert.equal(session.view().right.cursor,10);assert.throws(()=>session.goto(11));
});
test('all reachable comparison boundaries rewind, export, reload and resume identically',()=>{
    for(const settings of [config,{values:[1,3,1],operations:['divide','add']},{values:[5,0,3],operations:['divide','divide']}]){
        const session=new IntroComparison(settings);session.step(256);const final=session.view();
        for(let cursor=0;cursor<=final.end;cursor++){
            session.goto(cursor);const saved=session.export(),restored=IntroComparison.load(saved);
            assert.deepEqual(restored.view(),session.view());restored.step(256);assert.deepEqual(restored.view(),final);
            session.goto(0);session.goto(cursor);assert.deepEqual(IntroComparison.load(saved).view(),session.view());
        }
    }
});
test('comparison views and exports cannot mutate later calculations',()=>{
    const session=new IntroComparison(config),v=session.view(),saved=session.export();
    v.left.state.ram.a=400;saved.values[0]=900;session.goto(13);assert.equal(session.view().left.state.output.value,36);assert.equal(session.view().right.state.output.value,26);
});
test('project loading enforces matching settings and clamped selected cursor before replacing live state',()=>{
    const comparison=new IntroComparison({values:[5,0,3],operations:['divide','add'],cursor:13});
    const intro=new IntroSession({example:'flow',values:[5,0,3],operations:['divide','add'],grouping:'left',cursor:6});
    const project={intro:intro.export(),introComparison:comparison.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),comparison.view());
    for(const change of [{intro:{...project.intro,cursor:5}},{introComparison:{...project.introComparison,values:[2,4,6]}},{intro:{example:'cpu',cursor:0}}])assert.throws(()=>loadIntroState({...project,...change},intro));
    assert.equal(loadIntroState(undefined,intro,comparison).comparison,comparison);
    assert.equal(loadIntroState({intro:intro.export()},intro,comparison).comparison,null);
});
test('invalid saved comparison forms and movement are rejected',()=>{
    for(const value of [null,[],{}, {values:[2,4,6],operations:['add','multiply']},{...config,cursor:null},{...config,cursor:undefined},{...config,cursor:14},{...config,cursor:0,grouping:'left'}])assert.throws(()=>IntroComparison.load(value));
    const session=new IntroComparison(config);for(const cursor of [-1,0.5,NaN,Infinity])assert.throws(()=>session.goto(cursor));assert.throws(()=>session.step(257));
});

test('precedence and a left parenthesis compare at the same stage with different active operations',()=>{
    const session=new IntroComparison({...config,groupings:['none','left']});session.goto(6);let v=session.view();
    assert.equal(v.left.definition.expression,'2 + 4 × 6');assert.equal(v.right.definition.expression,'(2 + 4) × 6');
    assert.equal(v.left.step.focus.operationIndex,1);assert.equal(v.right.step.focus.operationIndex,0);assert.equal(v.left.state.cpu.result,24);assert.equal(v.right.state.cpu.result,6);
    session.goto(9);v=session.view();assert.deepEqual([v.left.state.cpu.left,v.left.state.cpu.right],[2,24]);assert.deepEqual([v.right.state.cpu.left,v.right.state.cpu.right],[6,6]);
    session.goto(13);assert.equal(session.view().left.state.output.value,26);assert.equal(session.view().right.state.output.value,36);
});

test('all supported comparison pairs preserve their selected grouping, exact values and highlighted stage across restore',()=>{
    for(const groupings of [['left','right'],['none','left'],['none','right']]){
        const session=new IntroComparison({...config,groupings});
        for(let cursor=0;cursor<=session.view().end;cursor++){
            session.goto(cursor);const restored=IntroComparison.load(session.export());assert.deepEqual(restored.view(),session.view());
            for(const side of ['left','right']){
                const project={intro:IntroSession.load({example:'flow',values:config.values,operations:config.operations,grouping:session.view()[side].definition.grouping,cursor:session.view()[side].cursor}).export(),introComparison:session.export()};
                assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),session.view());
            }
        }
    }
});

test('precedence faults clamp each actual cursor and reject a primary grouping outside the comparison',()=>{
    const session=new IntroComparison({values:[5,0,3],operations:['divide','add'],groupings:['none','right'],cursor:13});
    assert.equal(session.view().left.cursor,6);assert.equal(session.view().right.state.output.value,5/3);
    const primary=new IntroSession({example:'flow',values:[5,0,3],operations:['divide','add'],grouping:'none',cursor:6});
    assert.equal(loadIntroState({intro:primary.export(),introComparison:session.export()},new IntroSession()).intro.view().cursor,6);
    assert.throws(()=>loadIntroState({intro:{...primary.export(),grouping:'left'},introComparison:session.export()},new IntroSession()));
});

test('comparison groupings must be an explicitly supported dense tuple',()=>{
    const sparse=[];sparse.length=2;sparse[0]='none';
    for(const groupings of [null,{},'none/left',[],sparse,['none'],['none','none'],['right','none'],['right','left'],['left','none'],['none','eval'],[['none'],'left']])assert.throws(()=>new IntroComparison({...config,groupings}));
    const legacy=new IntroComparison(config).export();assert.equal(Object.hasOwn(legacy,'groupings'),false);assert.deepEqual(IntroComparison.load(legacy).export(),legacy);
});

test('independent free-form formulas preserve all stages, ranges, exact RAM values and selected panel',()=>{
    const expressions=['((2+4)*(6-(3+1)))/2','2+4*6-3+1/2'],session=new IntroComparison({expressions,selected:'right'});session.step(256);const final=session.view();
    assert.equal(final.left.state.output.value,6);assert.equal(final.right.state.output.value,23.5);
    for(let cursor=0;cursor<=final.end;cursor++){
        session.goto(cursor);const saved=session.export(),restored=IntroComparison.load(saved);assert.deepEqual(restored.view(),session.view());
        const chosen=session.view().right,project={intro:{example:'flow',expression:expressions[1],cursor:chosen.cursor},introComparison:saved};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),session.view());
        restored.step(256);assert.deepEqual(restored.view(),final);
    }
});

test('free-form comparison clamps a failed or short formula and stores selection even for duplicate text',()=>{
    const session=new IntroComparison({expressions:['1/(2-2)','7'],selected:'left'});session.step(256);assert.equal(session.view().left.cursor,10);assert.equal(session.view().right.cursor,3);assert.equal(session.view().right.state.output.value,7);
    const duplicate=new IntroComparison({expressions:['2+3','2+3'],selected:'right'});duplicate.select('left');duplicate.select('right');assert.equal(IntroComparison.load(duplicate.export()).view().selected,'right');
});

test('free-form comparison DTO is exclusive, dense and canonical before loading current execution',()=>{
    const valid={expressions:['2+3','(2+3)*4'],cursor:0,selected:'left'},sparse=[];sparse.length=2;sparse[0]='2+3';
    for(const value of [{...valid,selected:null},{...valid,selected:'a'},{...valid,expressions:sparse},{...valid,expressions:{}},{...valid,values:[2,3,4]},{...valid,groupings:['none','left']},{expressions:valid.expressions,cursor:0},{...valid,expressions:['2+3','2+']}])assert.throws(()=>IntroComparison.load(value));
    const intro={example:'flow',expression:'2+3',cursor:0};assert.throws(()=>loadIntroState({intro:{...intro,expression:'2+4'},introComparison:valid},new IntroSession()));
    assert.throws(()=>loadIntroState({intro,introComparison:{...valid,selected:'right'}},new IntroSession()));
});

test('variable comparisons share bindings and preserve address plans at every saved boundary',()=>{
    const expressions=['(a+b)*(a+c)','a+b*a+c'],variables={a:2,b:4,c:6},session=new IntroComparison({expressions,variables,selected:'right'});session.goto(17);const final=session.view();assert.equal(final.left.state.output.value,48);assert.equal(final.right.state.output.value,16);
    for(let cursor=0;cursor<=17;cursor++){session.goto(cursor);const selected=session.view().right,project={intro:{example:'flow',expression:expressions[1],variables:{c:6,a:2,b:4},cursor:selected.cursor},introComparison:session.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),session.view());assert.deepEqual(IntroComparison.load(session.export()).view(),session.view());}
});

test('variable settings must match the primary including explicit empty-map presence',()=>{
    const comparison={expressions:['a+a','a*2'],variables:{a:2},cursor:0,selected:'left'},intro={example:'flow',expression:'a+a',variables:{a:2},cursor:0};
    assert.doesNotThrow(()=>loadIntroState({intro,introComparison:comparison},new IntroSession()));
    assert.throws(()=>loadIntroState({intro:{...intro,variables:{a:3}},introComparison:comparison},new IntroSession()));
    const plain={expressions:['2','3'],variables:{},cursor:0,selected:'left'};assert.throws(()=>loadIntroState({intro:{example:'flow',expression:'2',cursor:0},introComparison:plain},new IntroSession()));
    assert.doesNotThrow(()=>loadIntroState({intro:{example:'flow',expression:'2',variables:{},cursor:0},introComparison:plain},new IntroSession()));
    assert.throws(()=>new IntroComparison({values:[2,3,4],operations:['add','add'],variables:{a:2}}));
});

test('a repeated zero-valued variable faults at its actual shared-input compute boundary',()=>{
    const comparison=new IntroComparison({expressions:['a/a','(a+b)*(a+c)'],variables:{a:0,b:4,c:6},selected:'left',cursor:17});assert.equal(comparison.view().left.cursor,4);assert.equal(comparison.view().right.state.output.value,24);
    const project={intro:{example:'flow',expression:'a/a',variables:{a:0,b:4,c:6},cursor:4},introComparison:comparison.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),comparison.view());
});

test('assignment comparisons mutate their own RAM while sharing immutable initial bindings',()=>{
    const expressions=['a=a+1','a=a*2'],variables={a:2},session=new IntroComparison({expressions,variables,selected:'right'});
    for(let cursor=0;cursor<=8;cursor++){
        session.goto(cursor);const view=session.view(),chosen=view.right,slot=chosen.definition.assignment.targetSlot;
        assert.equal(chosen.state.ram[slot],cursor<1?null:cursor<6?2:4);
        assert.deepEqual(IntroComparison.load(session.export()).view(),view);
        const project={intro:{example:'flow',expression:expressions[1],variables,cursor:chosen.cursor},introComparison:session.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),view);
    }
    assert.equal(session.view().left.state.output.value,3);assert.equal(session.view().right.state.output.value,4);assert.deepEqual(session.export().variables,{a:2});
});

test('failed assignments never overwrite their original target and shorter copies clamp independently',()=>{
    const session=new IntroComparison({expressions:['a=1/(a-a)','a=a'],variables:{a:2},selected:'left'});session.step(256);const view=session.view(),slot=view.left.definition.assignment.targetSlot;
    assert.equal(view.left.state.status,'fault');assert.equal(view.left.state.ram[slot],2);assert.equal(view.left.state.output.value,null);assert.equal(view.right.cursor,6);assert.equal(view.right.state.output.value,2);
    const project={intro:{example:'flow',expression:'a=1/(a-a)',variables:{a:2},cursor:view.left.cursor},introComparison:session.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),view);
});

test('sequential programs share initial bindings but preserve independent updated values through all boundaries',()=>{
    const expressions=['a=a+1; b=a*2','b=a*2; a=a+1'],variables={a:2,b:0},session=new IntroComparison({expressions,variables,selected:'left'});
    for(let cursor=0;cursor<=14;cursor++){
        session.goto(cursor);const view=session.view();assert.deepEqual(IntroComparison.load(session.export()).view(),view);
        for(const side of ['left','right']){session.select(side);const chosen=session.view()[side],project={intro:{example:'flow',expression:expressions[side==='left'?0:1],variables,cursor:chosen.cursor},introComparison:session.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),session.view());}
    }
    const view=session.view(),value=(branch,name)=>branch.state.ram[branch.definition.slots.find(slot=>slot.variable===name).id];assert.equal(value(view.left,'a'),3);assert.equal(value(view.left,'b'),6);assert.equal(value(view.right,'a'),3);assert.equal(value(view.right,'b'),4);assert.equal(view.left.state.output.value,6);assert.equal(view.right.state.output.value,3);assert.deepEqual(session.export().variables,variables);
});

test('a later program fault preserves an earlier committed write while a healthy program finishes',()=>{
    const session=new IntroComparison({expressions:['a=a+1; b=1/(a-3); a=9','a=a+1; b=a*2'],variables:{a:2,b:0},selected:'left'});session.step(256);const view=session.view(),value=name=>view.left.state.ram[view.left.definition.slots.find(slot=>slot.variable===name).id];
    assert.equal(view.left.state.status,'fault');assert.equal(value('a'),3);assert.equal(value('b'),0);assert.equal(view.left.state.output.value,null);assert.equal(view.right.state.output.value,6);
    const project={intro:{...session.export(),example:'flow',expression:session.export().expressions[0],cursor:view.left.cursor}};delete project.intro.expressions;delete project.intro.selected;project.introComparison=session.export();assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),view);
});

test('conditional comparisons select different paths and replay all reachable boundaries with shared initial lists',()=>{
    const expressions=['if(a>2){b=values[0];}else{b=0;}','if(a<2){b=values[0];}else{b=0;}'],variables={a:3,b:0,values:[7]},s=new IntroComparison({expressions,variables,selected:'right'});s.step(2048);const final=s.view();assert.equal(final.left.state.output.value,7);assert.equal(final.right.state.output.value,0);
    for(let cursor=0;cursor<=final.end;cursor++){s.goto(cursor);assert.deepEqual(IntroComparison.load(s.export()).view(),s.view());const v=s.view().right,project={intro:{example:'flow',expression:expressions[1],variables,cursor:v.cursor},introComparison:s.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),s.view());}
    s.goto(final.end);assert.deepEqual(s.view(),final);
});

test('mutating a list in one comparison never changes the peer or the initial binding snapshot',()=>{
    const variables={values:[2,4,6]},s=new IntroComparison({expressions:['values.insert(1,9); values.pop(0)','values.append(8)'],variables,selected:'left'});s.step(2048);assert.deepEqual(s.view().left.state.output.value,[9,4,6]);assert.deepEqual(s.view().right.state.output.value,[2,4,6,8]);assert.deepEqual(s.export().variables,variables);
    const full=s.view();s.goto(0);s.goto(full.end);assert.deepEqual(s.view(),full);assert.deepEqual(IntroComparison.load(s.export()).view(),full);assert.throws(()=>new IntroComparison({expressions:['2','3']}).step(2048),'legacy movement limit stays unchanged');
});

test('an all-skipped conditional finishes without output while its peer may stop on a list index fault',()=>{
    const s=new IntroComparison({expressions:['if(a>3){b=1/0;}','b=values[a]'],variables:{a:2,b:0,values:[1]},selected:'left'});s.step(2048);const v=s.view();assert.equal(v.left.state.status,'complete');assert.equal(v.left.state.output.value,null);assert.equal(v.right.state.status,'fault');assert.equal(v.right.state.fault.code,'INDEX_RANGE');assert.deepEqual(IntroComparison.load(s.export()).view(),v);
});

test('while comparisons restore every condition, list read, write and return with independent accumulators',()=>{
    const expressions=['while(i<values.length){sum=sum+values[i]; i=i+1;}','while(i<2){sum=sum+values[i]; i=i+1;}'],variables={values:[2,4,6],i:0,sum:0},s=new IntroComparison({expressions,variables,selected:'left'}),get=(v,name)=>v.state.ram[v.definition.slots.find(slot=>slot.variable===name).id];s.step(2048);const final=s.view();
    assert.equal(get(final.left,'sum'),12);assert.equal(get(final.left,'i'),3);assert.equal(get(final.right,'sum'),6);assert.equal(get(final.right,'i'),2);assert.deepEqual(s.export().variables,variables);
    for(let cursor=0;cursor<=final.end;cursor++){
        s.goto(cursor);const view=s.view();assert.deepEqual(IntroComparison.load(s.export()).view(),view);
        for(const [index,side] of ['left','right'].entries()){s.select(side);const chosen=s.view()[side],project={intro:{example:'flow',expression:expressions[index],variables,cursor:chosen.cursor},introComparison:s.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),s.view());}
    }
    s.select('left');s.goto(final.end);assert.deepEqual(s.view(),final);
});

test('a bounded endless while keeps committed RAM while a skipped peer finishes without reading an invalid element',()=>{
    const expressions=['while(i==0){sum=sum+1;}','while(i<0){sum=values[99];}'],variables={values:[2,4,6],i:0,sum:0},s=new IntroComparison({expressions,variables,selected:'left'});s.step(2048);const final=s.view(),slot=final.left.definition.slots.find(item=>item.variable==='sum').id;
    assert.equal(final.left.state.status,'fault');assert.equal(final.left.state.fault.code,'LOOP_LIMIT');assert.equal(final.left.state.ram[slot],128);assert.equal(final.left.state.output.value,null);assert.equal(final.right.state.status,'complete');assert.equal(final.right.state.output.value,null);assert.deepEqual(IntroComparison.load(s.export()).view(),final);
    s.previous();assert.equal(s.view().left.state.status,'running');s.goto(0);s.goto(final.end);assert.deepEqual(s.view(),final);assert.deepEqual(s.export().variables,variables);
});

test('for and while restore initialization, condition, body and update with independent RAM at every boundary',()=>{
    const expressions=['for(i=0;i<values.length;i=i+1){sum=sum+values[i];}','while(i<values.length){sum=sum+values[i]; i=i+1;}'],variables={values:[2,4,6],i:0,sum:0},session=new IntroComparison({expressions,variables,selected:'left'});
    const get=(view,name)=>view.state.ram[view.definition.slots.find(slot=>slot.variable===name).id];
    for(let cursor=0;cursor<=62;cursor++){
        session.goto(cursor);assert.deepEqual(IntroComparison.load(session.export()).view(),session.view());
        for(const [index,side] of ['left','right'].entries()){session.select(side);const chosen=session.view()[side],project={intro:{example:'flow',expression:expressions[index],variables,cursor:chosen.cursor},introComparison:session.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),session.view());}
    }
    const final=session.view();assert.equal(final.left.end,62);assert.equal(final.right.end,58);assert.equal(final.right.cursor,58);for(const branch of [final.left,final.right]){assert.equal(get(branch,'sum'),12);assert.equal(get(branch,'i'),3);}assert.deepEqual(session.export().variables,variables);
    session.goto(47);assert.equal(get(session.view().left,'sum'),6);assert.equal(get(session.view().right,'sum'),12);session.goto(62);assert.deepEqual(session.view(),final);
});

test('live function frames survive shared comparison replay and do not leak into the for peer',()=>{
    const expressions=['function total(items){let acc=0; let j=0; for(j=0;j<items.length;j=j+1){acc=acc+items[j];} return acc;} sum=total(values);','for(i=0;i<values.length;i=i+1){sum=sum+values[i];}'],variables={values:[2,4,6],i:0,sum:0},session=new IntroComparison({expressions,variables,selected:'left'});
    for(let cursor=0;cursor<=80;cursor++){
        session.goto(cursor);assert.deepEqual(IntroComparison.load(session.export()).view(),session.view());
        for(const [index,side] of ['left','right'].entries()){session.select(side);const chosen=session.view()[side],project={intro:{example:'flow',expression:expressions[index],variables,cursor:chosen.cursor},introComparison:session.export()};assert.deepEqual(loadIntroState(project,new IntroSession()).comparison.view(),session.view());}
    }
    const final=session.view();assert.equal(final.left.state.output.value,12);assert.equal(final.right.state.output.value,3);assert.equal(final.right.cursor,62);assert.equal(final.left.state.stackTop,0);assert.deepEqual(final.left.state.callStack,[]);
    session.goto(47);const view=session.view(),frame=view.left.state.callStack[0];assert.equal(view.left.state.ram[frame.locals.acc],6);assert.equal(view.left.state.ram[frame.locals.j],1);assert.deepEqual(view.right.state.callStack,[]);assert.equal(view.left.state.ram[view.left.definition.slots.find(slot=>slot.variable==='sum').id],0);assert.deepEqual(session.export().variables,variables);
    session.goto(80);assert.deepEqual(session.view(),final);
});

test('a function runtime fault preserves its live frame and prior writes while the comparison peer completes',()=>{
    const expressions=['function fail(n){let changed=n+1;return 1/(n-n);} a=a+1; b=fail(a);','for(i=0;i<1;i=i+1){b=a*2;}'],variables={a:2,b:0,i:0},session=new IntroComparison({expressions,variables,selected:'left'});session.step(2048);const final=session.view(),left=final.left,get=name=>left.state.ram[left.definition.slots.find(slot=>slot.variable===name).id];
    assert.equal(left.state.status,'fault');assert.equal(get('a'),3);assert.equal(get('b'),0);assert.equal(left.state.callStack.length,1);assert.equal(left.state.ram[left.state.callStack[0].locals.changed],4);assert.equal(final.right.state.status,'complete');assert.equal(final.right.state.output.value,1);assert.deepEqual(IntroComparison.load(session.export()).view(),final);
    session.goto(left.end-1);assert.equal(session.view().left.state.status,'running');session.goto(0);session.goto(final.end);assert.deepEqual(session.view(),final);
});
