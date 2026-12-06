import test from 'node:test';
import assert from 'node:assert/strict';
import {readFileSync} from 'node:fs';
import vm from 'node:vm';
import {IntroSession,INTRO_EXAMPLES,INTRO_SUM_PROGRAMS,INTRO_VALUE_MIN,INTRO_VALUE_MAX,INTRO_OPERATIONS,introExpression,introNumber} from '../resources/js/intro-model.js';
import {IntroComparison,loadIntroState,sameIntroVariables} from '../resources/js/intro-comparison.js';
import {compileExpression,expressionVariables} from '../resources/js/expression-plan.js';
import {HardwareSession} from '../resources/js/hardware.js';
import {Session} from '../resources/js/replay.js';
import {scenario} from '../resources/js/scenarios.js';
import {playbackDelay} from '../resources/js/playback.js';
import {renderIntroSource,renderIntroStack,introRamSlots} from '../resources/js/intro-visuals.js';

// Execute the production Lab methods without mounting a page. Only imports,
// constructor URL syntax and the automatic DOM mount are adapted for node:vm.
const app=readFileSync(new URL('../resources/js/app.js',import.meta.url),'utf8');
const classSource=app.replace(/^import .*\r?\n/gm,'').replaceAll('import.meta.url',JSON.stringify('https://app-test.invalid/app.js'))
    .replace(/document\.querySelectorAll\('\[data-os-lab\]'\)\.forEach\(root=>new Lab\(root\)\);/,'globalThis.TestLab=Lab;');

function harness(){
    const clock={now:10000,scheduled:[],pending:new Map(),nextId:0,
        schedule(callback,delay){const timer={id:++this.nextId,callback,delay};this.scheduled.push(timer);this.pending.set(timer.id,timer);return timer.id;},
        clear(id){this.pending.delete(id);},
        fire(timer){this.pending.delete(timer.id);return timer.callback();},
    };
    const context=vm.createContext({IntroSession,IntroComparison,loadIntroState,sameIntroVariables,compileExpression,expressionVariables,introExpression,introNumber,INTRO_EXAMPLES,INTRO_SUM_PROGRAMS,INTRO_VALUE_MIN,INTRO_VALUE_MAX,INTRO_OPERATIONS,HardwareSession,playbackDelay,renderIntroSource,renderIntroStack,introRamSlots,URL,Date:{now:()=>clock.now},setTimeout:(callback,delay)=>clock.schedule(callback,delay),clearTimeout:id=>clock.clear(id),systemDemo:()=>({title:'복구 기본 실습',processes:[]})});
    vm.runInContext(classSource,context);
    const elements=new Map(),root={dataset:{},querySelector(selector){
        if(!elements.has(selector))elements.set(selector,{textContent:'',value:'',hidden:false,open:false,setAttribute(){},close(){this.open=false;}});
        return elements.get(selector);
    }};
    let os=new Session(scenario('l02'));os.step(2);
    const snapshot=()=>({a:os.view(),b:null,definition:os.definition});
    const requests=[],saved=[],renders=[],hardware=new HardwareSession();hardware.step(3);
    const lab=Object.assign(Object.create(context.TestLab.prototype),{
        root,config:{},hardware,intro:new IntroSession(),introComparison:null,introDevice:'system',mode:'advanced',labMode:'algorithms',device:'cpu',hardwareDevice:'system',theme:'system',
        data:snapshot(),playing:false,speed:1,breakpoint:'',title:'통합 검사',server:null,clientId:null,branch:'a',exercise:null,
        sceneMotion:{finished:Promise.resolve(),cancel(){},reset(){}},local:{get:async()=>null},
        render(options){renders.push(structuredClone(options??{}));},
        async saveLocal(name){saved.push(name);},
        async call(type,payload={}){
            requests.push({type,payload:structuredClone(payload)});
            if(type==='export')return os.export(payload.title);
            if(type==='step'){os.step(payload.count);return snapshot();}
            if(type==='init'){os=payload.project?Session.load(payload.project):new Session(payload.definition);return snapshot();}
            throw new Error(`Unexpected worker request ${type}`);
        },
    });
    return {lab,clock,elements,requests,saved,renders,snapshot,get session(){return os;}};
}

test('project sheet opens immediately and late lists never reopen or replace a dismissed sheet',async()=>{
    for(const end of ['visible','closed','replaced']){
        const {lab}=harness(),draws=[];
        let finish;
        const wait=new Promise(resolve=>{finish=resolve;}),dialog={open:true};
        Object.assign(lab.root.querySelector('[data-project-loading]'),{isConnected:true,closest:()=>dialog});
        lab.root.querySelectorAll=()=>[];
        lab.dialog=(title,body)=>draws.push(body);
        lab.local.list=async()=>[];
        lab.remote={request:async path=>{await wait;return path==='projects'?{projects:[]}:{examples:[]};}};
        const done=lab.projects();
        assert.match(draws[0],/role="status" data-project-loading/);
        if(end==='closed')dialog.open=false;
        if(end==='replaced')lab.root.querySelector('[data-project-loading]').isConnected=false;
        finish();await done;
        assert.equal(draws.length,end==='visible'?2:1);
        if(end==='visible')assert.match(draws[1],/서버 프로젝트 없음/);
    }
});

test('invalid intro restoration rejects before changing the current OS, hardware, or lesson',async()=>{
    const h=harness(),{lab}=h;lab.intro.step(4);
    const originalHardware=lab.hardware,originalIntro=lab.intro,originalOS=lab.data;
    const before={hardware:lab.hardware.view(),intro:lab.intro.view(),os:h.session.view()};
    const replacement=new HardwareSession({memoryMode:'segmentation'});replacement.step(7);
    await assert.rejects(lab.open({project:{hardware:replacement.export(),intro:{example:'disk',cursor:9}}}),/학습 단계/);
    assert.equal(lab.data,originalOS);assert.equal(lab.hardware,originalHardware);assert.equal(lab.intro,originalIntro);
    assert.deepEqual(lab.hardware.view(),before.hardware);assert.deepEqual(lab.intro.view(),before.intro);assert.deepEqual(h.session.view(),before.os);
    assert.equal(h.requests.length,0,'invalid lesson never reinitializes the OS worker');
});

test('changing learning levels preserves all three independent execution clocks',async()=>{
    const h=harness(),{lab}=h;lab.intro.step(5);lab.speed=20;
    const before={os:h.session.view(),hardware:lab.hardware.view(),intro:lab.intro.view()};
    for(const mode of ['intro','basic','advanced','intro']){
        await lab.setViewMode(mode);assert.equal(lab.mode,mode);
        assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);assert.deepEqual(lab.intro.view(),before.intro);
    }
    assert.equal(lab.labMode,'hardware');assert.equal(lab.speed,0.25);assert.equal(h.elements.get('[data-speed]').value,'0.25');
    assert.equal(h.requests.length,0);assert.equal(lab.playing,false);
});

test('area tabs remember the introductory device lesson and the algorithm level separately',async()=>{
    const {lab}=harness();
    await lab.setViewMode('intro');
    await lab.handle('lab-mode',{dataset:{mode:'algorithms'}});
    assert.equal(lab.mode,'basic');
    await lab.setViewMode('advanced');
    await lab.handle('lab-mode',{dataset:{mode:'hardware'}});
    assert.equal(lab.mode,'intro');
    await lab.handle('lab-mode',{dataset:{mode:'algorithms'}});
    assert.equal(lab.mode,'advanced');
});

test('algorithm examples open the relevant topic even when another topic was on screen',async()=>{
    const {lab}=harness();
    lab.call=async(type,payload)=>{const session=new Session(scenario(payload.scenario));return {definition:session.definition,a:session.view(),b:null};};
    for(const [id,device] of [['l23','memory'],['l02','cpu'],['l16','communication'],['l24','allocation'],['l27','storage'],['l28','file-allocation']]){
        await lab.open({scenario:id});
        assert.equal(lab.device,device);
        assert.equal(lab.labMode,'algorithms');
        assert.equal(lab.data.a.cursor,0);
    }
});

test('hardware lessons select the device and execute their own paging, segmentation and I/O programs',async()=>{
    const {lab}=harness();lab.labMode='hardware';lab.mode='basic';
    lab.confirmAction=async()=>true;
    const intro=lab.intro,os=lab.data;
    for(const [id,device,result] of [['cpu','cpu',12],['paging','memory',27],['segmentation','memory',27],['disk','storage',null],['input','input',42],['limit','memory',null]]){
        await lab.handle('hardware-lesson',{dataset:{lesson:id}});
        assert.equal(lab.hardwareDevice,device);
        assert.equal(lab.hardware.cursor,0);
        lab.hardware.step(100);
        const {state}=lab.hardware.view();
        if(result!==null)assert.equal(state.output.at(-1),result);
        if(id==='disk')assert.equal(state.disk.words[32],9);
        if(id==='limit')assert.equal(state.fault.code,'SEGMENT_LIMIT');
        assert.equal(lab.intro,intro);assert.equal(lab.data,os);
    }
});

test('intro next, rewind, and seek operate only on the lesson model, regardless of a requested batch size',async()=>{
    const h=harness(),{lab}=h;lab.mode='intro';lab.labMode='hardware';
    const osBefore=h.session.view(),hardwareBefore=lab.hardware.view();
    let hardwareSteps=0;const hardwareStep=lab.hardware.step.bind(lab.hardware);lab.hardware.step=(...args)=>{hardwareSteps++;return hardwareStep(...args);};
    await lab.update('step',{count:20});assert.equal(lab.intro.view().cursor,1);assert.deepEqual(h.renders.at(-1),{animate:true});
    await lab.update('goto',{tick:7});assert.equal(lab.intro.view().cursor,7);
    await lab.update('previous');assert.equal(lab.intro.view().cursor,6);
    assert.equal(h.requests.length,0);assert.equal(hardwareSteps,0);assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);
});

test('project export and open restore lesson, OS, and hardware checkpoints together',async()=>{
    const h=harness(),{lab}=h;lab.mode='intro';lab.labMode='hardware';lab.intro=new IntroSession({example:'disk',cursor:3});
    const before={os:h.session.view(),hardware:lab.hardware.view(),intro:lab.intro.view()};
    const project=await lab.project();assert.deepEqual(project.intro,{example:'disk',cursor:3});assert.equal(project.presentation.mode,'intro');
    lab.hardware.step(4);lab.intro.step(4);h.session.step(3);lab.data=h.snapshot();
    await lab.open({project:JSON.parse(JSON.stringify(project))});
    assert.deepEqual(lab.data.a.state,before.os.state);assert.deepEqual(lab.hardware.view(),before.hardware);assert.deepEqual(lab.intro.view(),before.intro);
    assert.equal(lab.mode,'intro');assert.equal(lab.labMode,'hardware');assert.equal(lab.playing,false);
});

test('autoplay always requests one tick and changes wall-clock pacing instead of simulation batch size',async()=>{
    const h=harness(),{lab}=h;lab.mode='basic';lab.speed=0.25;
    const initial=h.session.cursor;await lab.play();
    assert.equal(h.session.cursor,initial+1);assert.equal(h.clock.scheduled.at(-1).delay,6000);
    lab.speed=20;await h.clock.fire(h.clock.scheduled.at(-1));
    assert.equal(h.session.cursor,initial+2);assert.equal(h.clock.scheduled.at(-1).delay,500);
    assert.deepEqual(h.requests.filter(request=>request.type==='step').map(request=>request.payload.count),[1,1]);
    lab.pause();assert.equal(h.clock.pending.size,0);
});

test('a stopped or superseded autoplay callback cannot advance the simulation',async()=>{
    const h=harness(),{lab}=h;await lab.play();const stale=h.clock.scheduled.at(-1),stoppedAt=h.session.cursor;
    lab.pause();await h.clock.fire(stale);assert.equal(h.session.cursor,stoppedAt);assert.equal(h.clock.pending.size,0);
    await lab.play();const resumedAt=h.session.cursor,newTimer=h.clock.scheduled.at(-1);
    await h.clock.fire(stale);assert.equal(h.session.cursor,resumedAt);assert.equal(h.clock.pending.size,1);assert.ok(h.clock.pending.has(newTimer.id));
    lab.pause();
});

test('switching levels while a worker tick is pending never restarts its old playback loop',async()=>{
    const h=harness(),{lab}=h;lab.mode='basic';
    const dispatch=lab.call.bind(lab);let release;
    lab.call=(type,payload)=>type==='step'?new Promise(resolve=>{release=async()=>resolve(await dispatch(type,payload));}):dispatch(type,payload);
    const playing=lab.play();assert.equal(typeof release,'function');
    await lab.setViewMode('intro');const introBefore=lab.intro.view(),hardwareBefore=lab.hardware.view();
    await release();await playing;
    assert.equal(lab.playing,false);assert.equal(h.clock.pending.size,0);assert.deepEqual(lab.intro.view(),introBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);
    assert.equal(h.requests.filter(request=>request.type==='step').length,1,'only the already requested worker tick may finish');
});

test('intro autoplay stops at the final learning stage without touching the OS or hardware',async()=>{
    const h=harness(),{lab}=h;lab.mode='intro';lab.labMode='hardware';lab.intro.goto(lab.intro.view().end-1);
    const before={os:h.session.view(),hardware:lab.hardware.view()};await lab.play();
    assert.equal(lab.intro.view().cursor,lab.intro.view().end);assert.equal(lab.intro.view().state.output.value,150);assert.equal(lab.playing,false);assert.equal(h.clock.pending.size,0);
    await lab.play();assert.equal(lab.intro.view().cursor,lab.intro.view().end);assert.equal(lab.playing,false);assert.equal(h.requests.length,0);
    assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('a corrupt local lesson is recovered before the initial page render',async()=>{
    const h=harness(),{lab}=h;lab.mode='intro';lab.labMode='hardware';
    lab.local.get=async()=>({project:{intro:{example:'disk',cursor:9}}});
    await lab.start();
    assert.deepEqual(lab.intro.export(),{example:'flow',expression:'2+3',cursor:0,variables:{}});assert.equal(h.renders.length,1);
    assert.match(h.elements.get('[data-notice]').textContent,/복구 사본.*새 실습/);
    assert.deepEqual(h.requests.map(request=>request.type),['init']);assert.equal(lab.speed,0.25);
});

function inputDialog(h,values,{valid=true,operations=['multiply','multiply'],grouping='left',compare=false}={}){
    const paired=h.lab.introComparison?.view().right.definition.grouping??'left';
    return expressionDialog(h,introExpression(values,operations,grouping),{valid,compare,rightSource:introExpression(values,operations,grouping==='none'?paired:'none')});
}
function expressionDialog(h,leftSource,{valid=true,compare=false,rightSource='2+4*6',variablesText=''}={}){
    const submit={disabled:false,isConnected:true},left={value:leftSource,setAttribute(){}},right={value:rightSource,setAttribute(){}},variables={value:variablesText,setAttribute(){}},expression={textContent:''},compareField={checked:compare},group={hidden:false},error={hidden:true,textContent:''};
    const entries={'[data-intro-source="left"]':left,'[data-intro-source="right"]':right,'[data-intro-variables]':variables,'[data-intro-expression]':expression,'[data-intro-compare]':compareField,'[data-intro-compare-fields]':group,'[data-intro-expression-error]':error};
    const form={isConnected:true,reportValidity:()=>valid,querySelector:selector=>entries[selector]??submit};
    h.elements.set('[data-intro-form]',form);
    h.lab.dialog=function(title,body,handler){this.root.querySelector('dialog').open=true;this.dialogHandler=handler;};
    h.lab.mode='intro';h.lab.labMode='hardware';h.lab.intro.step(7);
    h.lab.introInputs();return {form,submit,left,right,variables,expression,compareField,group,error};
}

test('input dialog pauses without changing values and applying creates only a fresh custom lesson',async()=>{
    const h=harness(),{lab}=h,osBefore=h.session.view(),hardwareBefore=lab.hardware.view();
    lab.playing=true;const form=inputDialog(h,[2,4,6]);
    assert.equal(lab.playing,false);assert.equal(lab.intro.view().cursor,7);assert.deepEqual(lab.intro.export().values,[5,3,10]);
    assert.equal(h.saved.length,0,'opening or cancelling a dialog cannot reset the lesson');
    await lab.dialogHandler();
    assert.deepEqual(lab.intro.export(),{example:'flow',cursor:0,expression:'(2 × 4) × 6'});
    assert.equal(lab.introDevice,'system');assert.equal(lab.speed,0.25);assert.equal(form.submit.disabled,false);
    assert.deepEqual(h.saved,['before-new-run','draft']);assert.equal(h.requests.length,0);
    lab.intro.goto(7);assert.equal(lab.intro.view().state.ram.t1,8);
    lab.intro.goto(13);assert.equal(lab.intro.view().state.output.value,48);
    assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);
});

test('invalid input form or invalid lesson values cannot replace the current run',async()=>{
    const h=harness(),{lab}=h;inputDialog(h,[2,4,6],{valid:false});const before=lab.intro.view();
    await lab.dialogHandler();assert.deepEqual(lab.intro.view(),before);assert.equal(h.saved.length,0);
    await assert.rejects(lab.openIntro('flow',{values:[2,4,1.5]}));
    assert.deepEqual(lab.intro.view(),before);assert.equal(h.saved.length,0);assert.equal(h.requests.length,0);
});

test('a double submit cannot overwrite the backup with the newly created lesson',async()=>{
    const h=harness(),{lab}=h;const form=inputDialog(h,[-2,4,6]);let release;let backups=0;
    lab.saveLocal=async name=>{h.saved.push(name);if(name==='before-new-run'){backups++;await new Promise(resolve=>{release=resolve;});}};
    const applying=lab.dialogHandler();assert.equal(form.submit.disabled,true);await lab.dialogHandler();
    assert.equal(backups,1);assert.deepEqual(lab.intro.export().values,[5,3,10]);
    release();await applying;assert.equal(form.submit.disabled,false);
    assert.deepEqual(h.saved,['before-new-run','draft']);assert.deepEqual(lab.intro.export(),{example:'flow',cursor:0,expression:'(-2 × 4) × 6'});
});

test('a custom flow checkpoint restores its input values and intermediate calculation together',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['multiply','multiply'],grouping:'left'});lab.intro.goto(7);
    const saved=await lab.project(),osBefore=h.session.view(),hardwareBefore=lab.hardware.view();
    assert.deepEqual(saved.intro,{example:'flow',cursor:7,values:[2,4,6],operations:['multiply','multiply'],grouping:'left'});
    await lab.openIntro('flow',{values:[9,9,9]});lab.speed=20;
    await lab.open({project:saved});
    assert.deepEqual(lab.intro.export(),saved.intro);assert.equal(lab.intro.view().state.ram.intermediate,8);assert.equal(lab.speed,0.25);
    lab.intro.goto(13);assert.equal(lab.intro.view().state.output.value,48);
    assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);
});

test('cancelling or replacing an input modal while backup is pending cannot apply values or close the new modal',async()=>{
    for(const replace of [false,true]){
        const h=harness(),{lab}=h;inputDialog(h,[2,4,6]);const before=lab.intro.view();let release;
        lab.saveLocal=async name=>{h.saved.push(name);if(name==='before-new-run')await new Promise(resolve=>{release=resolve;});};
        const applying=lab.dialogHandler();
        if(replace)h.elements.set('[data-intro-form]',{isConnected:true});else lab.root.querySelector('dialog').close();
        release();await applying;
        assert.deepEqual(lab.intro.view(),before);assert.deepEqual(h.saved,['before-new-run']);assert.equal(h.renders.length,0);
        assert.equal(lab.root.querySelector('dialog').open,replace,'a replacement modal remains open');
    }
});

test('input form previews and applies two selected operations in explicit parenthesized order',async()=>{
    const h=harness(),{lab}=h,osBefore=h.session.view(),hardwareBefore=lab.hardware.view();
    const form=inputDialog(h,[9,2,4],{operations:['subtract','divide'],grouping:'left'});
    lab.updateIntroExpression();assert.match(form.expression.textContent,/준비할 값 3개 · 계산 2회/);
    await lab.dialogHandler();
    assert.deepEqual(lab.intro.export(),{example:'flow',cursor:0,expression:'(9 − 2) ÷ 4'});
    await lab.update('goto',{tick:7});assert.equal(lab.intro.view().state.ram.t1,7);
    await lab.update('goto',{tick:13});assert.equal(lab.intro.view().state.output.value,1.75);
    assert.deepEqual(lab.intro.view().state.exact.output,{numerator:7,denominator:4});
    assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);
    assert.equal(h.requests.length,0);
});

test('invalid operations cannot replace a running lesson or overwrite its backup',async()=>{
    const h=harness(),{lab}=h;const before=lab.intro.view();
    await assert.rejects(lab.openIntro('flow',{values:[2,4,6],operations:['add','eval']}));
    assert.deepEqual(lab.intro.view(),before);assert.deepEqual(h.saved,[]);assert.equal(h.requests.length,0);
});

test('negative operands use the same grouping in the live preview and applied lesson',async()=>{
    const h=harness(),{lab}=h,form=inputDialog(h,[9,-2,-4],{operations:['subtract','divide'],grouping:'left'});
    lab.updateIntroExpression();assert.equal(form.left.value,'(9 − (-2)) ÷ (-4)');
    await lab.dialogHandler();assert.equal(lab.intro.view().definition.expression,form.left.value);
    lab.intro.goto(lab.intro.view().end);assert.equal(lab.intro.view().state.output.value,-2.75);
});

test('autoplay stops at a division fault and reports interruption rather than successful completion',async()=>{
    for(const [values,operations,tick] of [[[5,0,3],['divide','add'],6],[[5,2,0],['subtract','divide'],10]]){
        const h=harness(),{lab}=h;await lab.openIntro('flow',{values,operations});lab.intro.goto(tick-1);
        const osBefore=h.session.view(),hardwareBefore=lab.hardware.view();
        await lab.play();
        assert.equal(lab.intro.view().cursor,tick);assert.equal(lab.intro.view().state.status,'fault');
        assert.equal(lab.root.querySelector('[data-run-status]').textContent,'계산 중단');
        assert.equal(lab.playing,false);assert.equal(h.clock.pending.size,0);assert.equal(lab.intro.view().state.output.value,null);
        await lab.update('previous');assert.equal(lab.intro.view().cursor,tick-1);
        await lab.play();assert.equal(lab.intro.view().state.status,'fault');
        assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);assert.equal(h.requests.length,0);
    }
});

test('selected operations and exact fractional intermediate results survive project restoration',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[1,3,1],operations:['divide','add']});lab.intro.goto(7);
    const saved=await lab.project(),before=lab.intro.view();
    await lab.openIntro('flow',{values:[9,9,9]});await lab.open({project:saved});
    assert.deepEqual(lab.intro.view(),before);assert.deepEqual(lab.intro.view().state.exact.ram.intermediate,{numerator:1,denominator:3});
    lab.intro.goto(13);assert.deepEqual(lab.intro.view().state.exact.output,{numerator:4,denominator:3});
});

test('grouping selection starts a right-grouped run without advancing the other simulation clocks',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['add','multiply']});lab.intro.goto(7);
    const osBefore=h.session.view(),hardwareBefore=lab.hardware.view();await lab.changeIntroGrouping('right');
    assert.equal(lab.intro.view().cursor,0);assert.equal(lab.intro.view().definition.expression,'2 + (4 × 6)');assert.equal(lab.introComparison,null);
    lab.intro.goto(7);assert.equal(lab.intro.view().state.ram.intermediate,24);lab.intro.goto(13);assert.equal(lab.intro.view().state.output.value,26);
    assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);assert.equal(h.requests.length,0);
});

test('comparison toggles and panel selection preserve the shared stage and keep OS branch selection independent',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['add','multiply']});lab.intro.goto(7);lab.branch='a';
    await lab.toggleIntroComparison();assert.equal(lab.introComparison.view().cursor,7);assert.equal(lab.introComparison.view().left.state.ram.intermediate,24);assert.equal(lab.introComparison.view().right.state.ram.intermediate,6);
    assert.deepEqual(lab.introComparison.export().groupings,['none','left']);
    await lab.handle('intro-branch',{dataset:{branchName:'left'}});assert.equal(lab.intro.view().definition.grouping,'none');assert.equal(lab.intro.view().cursor,7);assert.equal(lab.branch,'a');
    await lab.update('previous');assert.equal(lab.introComparison.view().cursor,6);await lab.update('step');assert.equal(lab.introComparison.view().cursor,7);
    await lab.toggleIntroComparison();assert.equal(lab.introComparison,null);assert.equal(lab.intro.view().cursor,7);assert.equal(lab.intro.view().state.ram.intermediate,24);
});

test('the input modal applies grouping and comparison together using the shared expression formatter',async()=>{
    const h=harness(),{lab}=h,form=inputDialog(h,[2,4,6],{operations:['add','multiply'],grouping:'right',compare:true});
    lab.updateIntroExpression();assert.equal(form.left.value,'2 + (4 × 6)');await lab.dialogHandler();
    assert.equal(lab.intro.view().definition.expression,form.left.value);assert.equal(lab.introComparison.view().cursor,0);assert.equal(lab.introDevice,'cpu');
    await lab.update('goto',{tick:13});assert.equal(lab.intro.view().state.output.value,26);assert.equal(lab.introComparison.view().right.state.output.value,26);assert.deepEqual(lab.introComparison.export().expressions,['2 + (4 × 6)','2 + 4 × 6']);
});

test('comparison export and import preserve a shared cursor beyond the selected side error',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[5,0,3],operations:['divide','add'],grouping:'right',compare:true});lab.syncIntroComparison('none');
    await lab.update('goto',{tick:13});const before=lab.introComparison.view(),saved=await lab.project();
    assert.equal(saved.intro.cursor,6);assert.equal(saved.introComparison.cursor,13);assert.equal(saved.intro.grouping,'none');
    await lab.openIntro('flow',{values:[2,4,6]});await lab.open({project:saved});
    assert.deepEqual(lab.introComparison.view(),before);assert.equal(lab.intro.view().cursor,6);assert.equal(lab.intro.view().state.status,'fault');
    assert.equal(lab.introComparison.view().right.state.output.value,5/3);
});

test('inconsistent comparison restoration rejects before changing the live OS and hardware state',async()=>{
    const h=harness(),{lab}=h,osBefore=h.session.view(),hardwareBefore=lab.hardware.view(),introBefore=lab.intro.view();
    const project=await lab.project();project.introComparison={values:[2,4,6],operations:['add','multiply'],cursor:0};
    const calls=h.requests.length;await assert.rejects(lab.open({project}));
    assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);assert.deepEqual(lab.intro.view(),introBefore);
    assert.equal(h.requests.length,calls);assert.equal(lab.introComparison,null);
});

test('autoplay continues the healthy comparison after one side fails and stops only at the shared end',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[5,0,3],operations:['divide','add'],grouping:'right',compare:true});lab.syncIntroComparison('none');
    await lab.update('goto',{tick:5});const osBefore=h.session.view(),hardwareBefore=lab.hardware.view();await lab.play();
    assert.equal(lab.introComparison.view().cursor,6);assert.equal(lab.intro.view().state.status,'fault');assert.equal(lab.playing,true);
    assert.equal(h.clock.scheduled.at(-1).delay,6000);
    for(let cursor=7;cursor<=13;cursor++){await h.clock.fire(h.clock.scheduled.at(-1));assert.equal(lab.introComparison.view().cursor,cursor);assert.equal(lab.intro.view().cursor,6);}
    assert.equal(lab.playing,false);assert.equal(h.clock.pending.size,0);assert.equal(lab.introComparison.view().right.state.output.value,5/3);
    assert.equal(lab.root.querySelector('[data-run-status]').textContent,'비교 종료 · 오류 포함');
    assert.deepEqual(h.session.view(),osBefore);assert.deepEqual(lab.hardware.view(),hardwareBefore);assert.equal(h.requests.length,0);
});

test('resetting a comparison returns both sides and the selected primary to stage zero',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['add','multiply'],grouping:'right',compare:true});
    await lab.update('goto',{tick:11});await lab.handle('reset',null);
    assert.equal(lab.introComparison.view().cursor,0);assert.equal(lab.intro.view().cursor,0);assert.equal(lab.intro.view().definition.grouping,'right');
    assert.deepEqual(lab.introComparison.export().values,[2,4,6]);
});

test('unparenthesized selection executes precedence and leaves the OS and hardware clocks untouched',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['add','multiply']});lab.intro.goto(9);
    const before={os:h.session.view(),hardware:lab.hardware.view()};await lab.changeIntroGrouping('none');
    assert.equal(lab.intro.view().cursor,0);assert.equal(lab.intro.view().definition.expression,'2 + 4 × 6');
    await lab.update('goto',{tick:6});assert.equal(lab.intro.view().state.cpu.result,24);assert.equal(lab.intro.view().step.focus.operationIndex,1);
    await lab.update('goto',{tick:9});assert.deepEqual([lab.intro.view().state.cpu.left,lab.intro.view().state.cpu.right],[2,24]);
    assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('the modal applies no parentheses with a grouped comparison and restores its chosen primary',async()=>{
    const h=harness(),{lab}=h,form=inputDialog(h,[2,4,6],{operations:['add','multiply'],grouping:'none',compare:true});
    lab.updateIntroExpression();assert.equal(form.left.value,'2 + 4 × 6');await lab.dialogHandler();
    assert.equal(lab.introComparisonBranch(),'left');assert.deepEqual(lab.introComparison.export().expressions,['2 + 4 × 6','(2 + 4) × 6']);
    await lab.update('goto',{tick:7});const saved=await lab.project();await lab.openIntro('cpu');await lab.open({project:saved});
    assert.equal(lab.intro.view().definition.expression,'2 + 4 × 6');assert.equal(lab.intro.view().state.ram.t1,24);assert.equal(lab.introComparison.view().right.state.ram.t1,6);
    await lab.update('goto',{tick:13});assert.equal(lab.intro.view().state.output.value,26);assert.equal(lab.introComparison.view().right.state.output.value,36);
});

test('changing the grouped comparison restarts both reducers and retains the selected slot',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['add','multiply'],grouping:'none',compare:true});await lab.update('goto',{tick:7});
    await lab.handle('intro-comparison-grouping',{dataset:{grouping:'right'}});
    assert.equal(lab.introComparison.view().cursor,0);assert.equal(lab.intro.view().definition.grouping,'none');assert.deepEqual(lab.introComparison.export().groupings,['none','right']);
    await lab.handle('intro-branch',{dataset:{branchName:'right'}});assert.equal(lab.intro.view().definition.grouping,'right');assert.equal(lab.introComparisonBranch(),'right');
    await lab.update('goto',{tick:10});await lab.changeIntroComparisonGrouping('left');assert.equal(lab.intro.view().definition.grouping,'left');assert.equal(lab.intro.view().cursor,0);
    await lab.update('goto',{tick:7});const before=lab.introComparison.view();await lab.changeIntroComparisonGrouping('left');assert.deepEqual(lab.introComparison.view(),before,'the already selected grouping does not reset progress');
});

test('legacy left versus right projects keep their meaning when loaded and selected',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['add','multiply']});
    const saved=await lab.project();saved.intro.cursor=7;saved.introComparison={values:[2,4,6],operations:['add','multiply'],cursor:7};
    await lab.open({project:saved});assert.equal(lab.introComparison.view().left.state.ram.intermediate,6);assert.equal(lab.introComparison.view().right.state.ram.intermediate,24);
    await lab.handle('intro-branch',{dataset:{branchName:'right'}});assert.equal(lab.intro.view().definition.grouping,'right');assert.equal(lab.intro.view().state.ram.intermediate,24);
    assert.equal(Object.hasOwn((await lab.project()).introComparison,'groupings'),false);
});

test('editing values from the unparenthesized panel preserves the existing right-parenthesis comparison',async()=>{
    const h=harness(),{lab}=h;await lab.openIntro('flow',{values:[2,4,6],operations:['add','multiply'],grouping:'right',compare:true});lab.syncIntroComparison('none');
    inputDialog(h,[3,4,6],{operations:['add','multiply'],grouping:'none',compare:true});await lab.dialogHandler();
    assert.deepEqual(lab.introComparison.export().expressions,['3 + 4 × 6','3 + (4 × 6)']);assert.equal(lab.intro.view().definition.expression,'3 + 4 × 6');assert.equal(lab.introComparison.view().cursor,0);
    await lab.update('goto',{tick:13});assert.equal(lab.introComparison.view().left.state.output.value,27);assert.equal(lab.introComparison.view().right.state.output.value,27);
});

test('a nested free-form formula moves each recorded intermediate through the CPU without changing other clocks',async()=>{
    const h=harness(),{lab}=h,expression='((2+4)*(6-(3+1)))/2',before={os:h.session.view(),hardware:lab.hardware.view()};
    const form=expressionDialog(h,expression);assert.match(form.expression.textContent,/준비할 값 6개 · 계산 5회 · 28단계/);await lab.dialogHandler();
    assert.deepEqual(lab.intro.export(),{example:'flow',expression,cursor:0});const cached=lab.intro;
    await lab.update('goto',{tick:18});assert.equal(lab.intro.view().state.ram.t1,6);assert.equal(lab.intro.view().state.ram.t2,4);assert.equal(lab.intro.view().state.ram.t3,2);
    const saved=await lab.project();await lab.openIntro('cpu');await lab.open({project:saved});assert.equal(lab.intro.view().cursor,18);
    await lab.update('goto',{tick:28});assert.equal(lab.intro.view().state.output.value,6);assert.deepEqual(lab.intro.view().state.exact.output,{numerator:6,denominator:1});
    assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);assert.equal(cached.view().cursor,18);
});

test('free-form syntax errors remain in the modal and cannot save a backup or replace execution',async()=>{
    const h=harness(),{lab}=h,form=expressionDialog(h,'2*(3+)'),before=lab.intro.view();
    assert.equal(form.error.hidden,false);await lab.dialogHandler();assert.equal(h.saved.length,0);assert.deepEqual(lab.intro.view(),before);assert.equal(lab.root.querySelector('dialog').open,true);
    form.left.value='2*(3+4)';form.compareField.checked=true;form.right.value='(2';assert.equal(lab.updateIntroExpression(),false);assert.match(form.error.textContent,/수식 B/);await lab.dialogHandler();assert.equal(h.saved.length,0);
});

test('editing a formula while backup is pending cannot apply the captured stale text',async()=>{
    const h=harness(),{lab}=h,form=expressionDialog(h,'2+3*4'),before=lab.intro.view();let release;
    lab.saveLocal=async name=>{h.saved.push(name);if(name==='before-new-run')await new Promise(resolve=>{release=resolve;});};
    const applying=lab.dialogHandler();form.left.value='(2+3)*4';lab.updateIntroExpression();assert.equal(form.submit.disabled,true);release();await applying;
    assert.deepEqual(lab.intro.view(),before);assert.equal(lab.root.querySelector('dialog').open,true);assert.equal(form.submit.disabled,false);assert.deepEqual(h.saved,['before-new-run']);
});

test('free-form comparison keeps independent lengths, selected panel, and a fault-clamped primary after restore',async()=>{
    const h=harness(),{lab}=h,expressions=['1/(2-2)','((2+4)*(6-(3+1)))/2'];await lab.openIntro('flow',{expression:expressions[0],expressions,compare:true,selected:'left'});
    await lab.update('goto',{tick:28});assert.equal(lab.intro.view().state.status,'fault');assert.equal(lab.intro.view().cursor,10);assert.equal(lab.introComparison.view().right.state.output.value,6);
    const saved=await lab.project();await lab.openIntro('memory');await lab.open({project:saved});assert.equal(lab.introComparison.view().cursor,28);assert.equal(lab.introComparisonBranch(),'left');assert.equal(lab.intro.view().cursor,10);
    await lab.handle('intro-branch',{dataset:{branchName:'right'}});assert.equal(lab.introComparisonBranch(),'right');assert.equal(lab.intro.view().state.output.value,6);assert.equal((await lab.project()).introComparison.selected,'right');
});

test('identical formulas preserve selection and repeated ticks reuse the already parsed primary lesson',async()=>{
    const h=harness(),{lab}=h,expression='2+(3*4)';await lab.openIntro('flow',{expression,expressions:[expression,expression],compare:true,selected:'right'});
    const primary=lab.intro;await lab.update('step');assert.equal(lab.intro,primary);await lab.update('goto',{tick:13});assert.equal(lab.intro,primary);
    assert.equal(lab.introComparisonBranch(),'right');const saved=await lab.project();await lab.open({project:saved});assert.equal(lab.introComparisonBranch(),'right');assert.equal(lab.intro.view().state.output.value,14);
});

test('the free-form comparison alternative changes grouping without evaluating code',()=>{
    const {lab}=harness();for(const input of ['2+4*6','8/4*2','-(2+3)','1','2-(4+6)'])assert.doesNotThrow(()=>compileExpression(lab.introAlternative(input)));
    assert.equal(lab.introAlternative('2+4*6'),'(2+4)*6');assert.equal(lab.introAlternative('8/4*2'),'8/(4*2)');assert.throws(()=>lab.introAlternative('process.exit()'));
    for(const expression of ['1'.padEnd(256,' '),'+'.repeat(16)+'1'])assert.equal(lab.introAlternative(expression),expression,'a valid boundary formula remains usable when an extra grouping would exceed parser limits');
});

test('RAM details distinguish existing operands being read from the still-empty destination',async()=>{
    const {lab}=harness();await lab.openIntro('flow',{expression:'((2+4)*(6-(3+1)))/2'});lab.intro.goto(20);let body='';lab.dialog=(_,content)=>{body=content;};
    const row=label=>[...body.matchAll(/<tr>(.*?)<\/tr>/gs)].map(match=>match[1]).find(html=>html.includes('>'+label+'<'));
    lab.introRamInspect();assert.match(row('중간값 1'),/>읽기</);assert.match(row('중간값 3'),/>읽기</);assert.match(row('중간값 4'),/>기록 예정</);assert.doesNotMatch(row('중간값 4'),/>읽기</);
    lab.intro.goto(22);lab.introRamInspect();assert.match(row('중간값 4'),/>기록</);assert.match(row('중간값 1'),/>사용한 값</);
});

test('variable assignment text accepts signed decimals and rejects duplicates or executable expressions',()=>{
    const {lab}=harness();assert.deepEqual(lab.introBindings('a=2, b=-4.5\nc=.25; extra=0'),{a:2,b:-4.5,c:0.25,extra:0});assert.deepEqual(lab.introBindings(''),{});
    for(const text of ['a=2,a=3','a=2+3','a=NaN','a=1e3','__proto__=2','constructor=2','a.b=2','a=0.1234567'])assert.throws(()=>lab.introBindings(text));
});

test('variable formulas read the same RAM address twice and restore configured values without advancing other clocks',async()=>{
    const h=harness(),{lab}=h,form=expressionDialog(h,'(a+b)*(a+c)',{variablesText:'a=2, b=4, c=6'}),before={os:h.session.view(),hardware:lab.hardware.view()};
    assert.match(form.expression.textContent,/준비할 값 3개 · 계산 3회 · 17단계/);await lab.dialogHandler();assert.deepEqual(lab.intro.export().variables,{a:2,b:4,c:6});
    await lab.update('goto',{tick:5});const first=lab.intro.view(),a=first.definition.slots.find(slot=>slot.variable==='a');assert.equal(a.address,0);assert.equal(first.state.ram[a.id],2);assert.ok(first.step.focus.operandSlots.includes(a.id));
    await lab.update('goto',{tick:9});assert.ok(lab.intro.view().step.focus.operandSlots.includes(a.id));assert.equal(lab.intro.view().state.ram[a.id],2);const saved=await lab.project();
    await lab.openIntro('disk');await lab.open({project:saved});assert.deepEqual(lab.intro.export(),saved.intro);await lab.update('goto',{tick:17});assert.equal(lab.intro.view().state.output.value,48);
    assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('undefined variables and invalid assignments cannot replace the live lesson',async()=>{
    const h=harness(),{lab}=h,form=expressionDialog(h,'a+b',{variablesText:'a=2'}),before=lab.intro.view();assert.equal(form.error.hidden,false);assert.match(form.error.textContent,/b/);
    await lab.dialogHandler();assert.equal(h.saved.length,0);assert.deepEqual(lab.intro.view(),before);
    form.variables.value='a=2,b=4';assert.equal(lab.updateIntroExpression(),true);form.variables.value='a=2,b=4,b=5';assert.equal(lab.updateIntroExpression(),false);assert.match(form.error.textContent,/두 번/);
    await lab.dialogHandler();assert.equal(h.saved.length,0);assert.deepEqual(lab.intro.view(),before);
});

test('editing bindings while backup is pending cannot apply the captured stale variable values',async()=>{
    const h=harness(),{lab}=h,form=expressionDialog(h,'a+b',{variablesText:'a=2,b=4'}),before=lab.intro.view();let release;
    lab.saveLocal=async name=>{h.saved.push(name);if(name==='before-new-run')await new Promise(resolve=>{release=resolve;});};
    const applying=lab.dialogHandler();form.variables.value='a=3,b=4';lab.updateIntroExpression();assert.equal(form.submit.disabled,true);release();await applying;
    assert.deepEqual(lab.intro.view(),before);assert.equal(form.submit.disabled,false);assert.equal(lab.root.querySelector('dialog').open,true);assert.deepEqual(h.saved,['before-new-run']);
});

test('primary caching includes bindings while keeping equivalent map order reusable',async()=>{
    const {lab}=harness(),expression='(a+b)*(a+c)';await lab.openIntro('flow',{expression,variables:{a:2,b:4,c:6},expressions:[expression,expression],compare:true});const initial=lab.intro;
    await lab.update('goto',{tick:11});assert.equal(lab.intro,initial);
    lab.introComparison=new IntroComparison({expressions:[expression,expression],variables:{c:6,b:4,a:2},cursor:11,selected:'left'});lab.syncIntroComparison();assert.equal(lab.intro,initial);
    lab.introComparison=new IntroComparison({expressions:[expression,expression],variables:{a:3,b:4,c:6},cursor:11,selected:'left'});lab.syncIntroComparison();assert.notEqual(lab.intro,initial);assert.equal(lab.intro.view().state.ram.t1,7);assert.equal(lab.intro.view().state.ram.t2,9);
    await lab.update('goto',{tick:17});assert.equal(lab.intro.view().state.output.value,63);
});

test('RAM details show one variable row with the address reused in later reads',async()=>{
    const {lab}=harness();await lab.openIntro('flow',{expression:'(a+b)*(a+c)',variables:{a:2,b:4,c:6}});let body='';lab.dialog=(_,content)=>{body=content;};
    const variableRow=()=>[...body.matchAll(/<tr>(.*?)<\/tr>/gs)].map(match=>match[1]).filter(html=>html.includes('<strong>변수 a</strong>'));
    for(const cursor of [5,9]){lab.intro.goto(cursor);lab.introRamInspect();const rows=variableRow();assert.equal(rows.length,1);assert.match(rows[0],/RAM\[0\]/);assert.match(rows[0],/>읽기</);}
});

test('assignment editing preserves the initial binding and updates the same RAM address only at write',async()=>{
    const h=harness(),{lab}=h,form=expressionDialog(h,'a=a+1',{variablesText:'a=2'}),before={os:h.session.view(),hardware:lab.hardware.view()};
    assert.match(form.expression.textContent,/준비할 값 2개 · 계산 1회 · 대입 1회 · 8단계/);await lab.dialogHandler();
    await lab.update('goto',{tick:4});const slot=lab.intro.view().definition.assignment.targetSlot;assert.equal(lab.intro.view().state.ram[slot],2);
    await lab.update('step');assert.equal(lab.intro.view().state.cpu.result,3);assert.equal(lab.intro.view().state.ram[slot],2);
    await lab.update('step');assert.equal(lab.intro.view().state.ram[slot],3);assert.equal(lab.intro.view().step.before.ram[slot],2);
    const saved=await lab.project();assert.deepEqual(saved.intro.variables,{a:2});assert.equal(saved.intro.cursor,6);
    await lab.openIntro('disk');await lab.open({project:saved});assert.equal(lab.intro.view().state.ram[slot],3);
    await lab.update('previous');assert.equal(lab.intro.view().state.ram[slot],2);assert.equal(lab.intro.view().state.cpu.result,3);
    assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('assignment alternatives retain the target and only regroup the right-hand expression',()=>{
    const {lab}=harness(),variables={a:2,b:4,c:6};
    assert.equal(lab.introAlternative('a=a+b*c',variables),'a=(a+b)*c');
    assert.equal(lab.introAlternative(' a = (a+b)*c ',variables),' a =  a+b *c ');
    for(const expression of ['a=a+1','a=b','a=7','a=a']){
        const alternative=lab.introAlternative(expression,variables),plan=compileExpression(alternative,variables);assert.equal(plan.assignment.variable,'a');
    }
});

test('copy-only assignments report their actual stages and invalid targets cannot replace a lesson',async()=>{
    const h=harness(),form=expressionDialog(h,'a=7',{variablesText:'a=2'});assert.match(form.expression.textContent,/준비할 값 2개 · 계산 0회 · 대입 1회 · 7단계/);
    const before=h.lab.intro.view();form.left.value='missing=a+1';assert.equal(h.lab.updateIntroExpression(),false);await h.lab.dialogHandler();assert.equal(h.saved.length,0);assert.deepEqual(h.lab.intro.view(),before);
});

test('assignment RAM details show the old and new values in one address row',async()=>{
    const {lab}=harness();await lab.openIntro('flow',{expression:'a=a+1',variables:{a:2}});let body='';lab.dialog=(_,content)=>{body=content;};
    lab.intro.goto(6);lab.introRamInspect();const rows=[...body.matchAll(/<tr>(.*?)<\/tr>/gs)].map(match=>match[1]).filter(html=>html.includes('<strong>변수 a</strong>'));
    assert.equal(rows.length,1);assert.match(rows[0],/RAM\[0\]/);assert.match(rows[0],/>2 → 3</);assert.match(rows[0],/>기록</);
    lab.intro.previous();lab.introRamInspect();assert.doesNotMatch(body,/2 → 3/);
});

test('sequential assignment editing reads the previous write and restores the shared RAM without advancing other clocks',async()=>{
    const h=harness(),{lab}=h,source='a=a+1; b=a*2',form=expressionDialog(h,source,{variablesText:'a=2, b=0'}),before={os:h.session.view(),hardware:lab.hardware.view()};
    assert.match(form.expression.textContent,/문장 2개 · 준비할 값 4개 · 계산 2회 · 대입 2회 · 14단계/);await lab.dialogHandler();
    const slots=lab.intro.view().definition.slots,a=slots.find(slot=>slot.variable==='a'),b=slots.find(slot=>slot.variable==='b');assert.equal(a.address,0);assert.equal(b.address,1);
    await lab.update('goto',{tick:8});assert.equal(lab.intro.view().state.ram[a.id],3);assert.equal(lab.intro.view().state.ram[b.id],0);
    await lab.update('goto',{tick:10});assert.equal(lab.intro.view().state.cpu.left,3);assert.equal(lab.intro.view().step.focus.statementIndex,1);
    await lab.update('goto',{tick:12});assert.equal(lab.intro.view().step.before.ram[b.id],0);assert.equal(lab.intro.view().state.ram[b.id],6);
    const project=await lab.project();assert.equal(project.intro.expression,source);assert.deepEqual(project.intro.variables,{a:2,b:0});
    await lab.openIntro('disk');await lab.open({project});assert.equal(lab.intro.view().state.ram[a.id],3);assert.equal(lab.intro.view().state.ram[b.id],6);
    await lab.update('goto',{tick:8});assert.equal(lab.intro.view().state.ram[b.id],0);await lab.update('goto',{tick:14});assert.equal(lab.intro.view().state.output.value,6);
    assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('program alternatives preserve targets and separators while regrouping only right-hand expressions',()=>{
    const {lab}=harness(),variables={a:2,b:4,c:6},source='a=a+b*c;\nb=a*2',alternative=lab.introAlternative(source,variables),compiled=compileExpression(alternative,variables);
    assert.match(alternative,/^a=/);assert.match(alternative,/;\nb=/);assert.deepEqual(compiled.statements.map(statement=>statement.assignment.variable),['a','b']);
    const original=new IntroSession({expression:source,variables}),changed=new IntroSession({expression:alternative,variables});original.step(256);changed.step(256);assert.equal(original.view().state.output.value,52);assert.equal(changed.view().state.output.value,72);
    assert.doesNotThrow(()=>compileExpression(lab.introAlternative('a=a+1;',variables),variables));
});

test('an invalid later statement cannot partially run or replace the current lesson',async()=>{
    const h=harness(),form=expressionDialog(h,'a=a+1; b=missing*2',{variablesText:'a=2,b=0'}),before=h.lab.intro.view();assert.equal(form.error.hidden,false);assert.match(form.error.textContent,/missing/);
    await h.lab.dialogHandler();assert.deepEqual(h.lab.intro.view(),before);assert.equal(h.saved.length,0);
});

test('RAM ledger follows the current statement target and retains earlier variable writes',async()=>{
    const {lab}=harness();await lab.openIntro('flow',{expression:'a=a+1; b=a*2',variables:{a:2,b:0}});let body='';lab.dialog=(_,content)=>{body=content;};
    const row=name=>[...body.matchAll(/<tr>(.*?)<\/tr>/gs)].map(match=>match[1]).find(html=>html.includes('<strong>변수 '+name+'</strong>'));
    lab.intro.goto(8);lab.introRamInspect();assert.match(row('a'),/>2 → 3</);assert.match(row('b'),/>0</);
    lab.intro.goto(10);lab.introRamInspect();assert.match(row('a'),/>3</);assert.match(row('a'),/>읽기</);
    lab.intro.goto(12);lab.introRamInspect();assert.match(row('a'),/>3</);assert.match(row('b'),/RAM\[1\]/);assert.match(row('b'),/>0 → 6</);assert.match(row('b'),/>기록</);
});

test('binding text parses flat numeric lists without splitting their commas or evaluating code',()=>{
    const {lab}=harness();assert.deepEqual(lab.introBindings('a=2, values=[2, -4.5, .25]\nempty=[]; i=0'),{a:2,values:[2,-4.5,.25],empty:[],i:0});
    for(const text of ['values=[1,,2]','values=[[1]]','values=[1,2','values=[1] ]','values=[1+2]','values=[NaN]','values=[1,]','values=[1],values=[2]','values=[alert(1)]','a=2; x=[1e3]'])assert.throws(()=>lab.introBindings(text),text);
    assert.throws(()=>lab.introBindings('x=[]; y=[]; z=[]; w=[]'),'all declared list capacities must fit the reservation limit');
});

test('conditional editing executes only the selected block and preserves scalar and list initial values on restore',async()=>{
    const h=harness(),{lab}=h,source='a=a+1; if(a>2){b=values[0]*a;}else{b=values[99];}',form=expressionDialog(h,source,{variablesText:'a=2, b=0, values=[2,4,6]'}),before={os:h.session.view(),hardware:lab.hardware.view()};
    assert.match(form.expression.textContent,/조건·리스트/);await lab.dialogHandler();let branch;
    for(let cursor=0;cursor<=lab.intro.view().end;cursor++){await lab.update('goto',{tick:cursor});if(lab.intro.view().step.focus.phase==='branch'){branch=lab.intro.view();break;}}
    assert.equal(branch.state.condition.result,true);assert.equal(branch.state.condition.selection,'then');assert.ok(branch.state.condition.skippedRanges.length);
    await lab.update('goto',{tick:lab.intro.view().end});assert.equal(lab.intro.view().state.output.value,6);assert.equal(lab.intro.view().state.status,'complete');
    const project=await lab.project();assert.deepEqual(project.intro.variables,{a:2,b:0,values:[2,4,6]});await lab.openIntro('disk');await lab.open({project});assert.equal(lab.intro.view().state.output.value,6);
    assert.equal(lab.introAlternative(source,project.intro.variables),source,'automatic alternatives preserve structured programs for deliberate editing');assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('list mutations restore actual fixed cells and expose header and cleared tail changes in the RAM ledger',async()=>{
    const {lab}=harness(),source='values.append(a); values.insert(1,9); values.pop(0); b=values[0]';await lab.openIntro('flow',{expression:source,variables:{a:2,b:0,values:[2,4,6]}});let content='';lab.dialog=(_,body)=>{content=body;};let headerCursor,clearCursor;
    for(let cursor=0;cursor<=lab.intro.view().end;cursor++){const v=lab.intro.goto(cursor);if(v.step.focus.phase==='length')headerCursor=cursor;if(v.step.focus.phase==='clear')clearCursor=cursor;}
    lab.intro.goto(headerCursor);lab.introRamInspect();assert.match(content,/길이 변경/);assert.match(content,/5 → 4/);lab.intro.goto(clearCursor);lab.introRamInspect();assert.match(content,/비움/);assert.match(content,/→ 비어 있음/);
    lab.intro.goto(lab.intro.view().end);assert.equal(lab.intro.view().state.output.value,9);const state=lab.intro.view(),list=state.state.lists.values,values=list.slots.slice(0,list.length).map(slot=>state.state.ram[slot]);assert.deepEqual(values,[9,4,6,2]);
    const project=await lab.project();assert.deepEqual(project.intro.variables.values,[2,4,6]);await lab.openIntro('disk');await lab.open({project});assert.deepEqual(lab.intro.view().state.ram,state.state.ram);assert.deepEqual(lab.intro.view().state.lists,state.state.lists);
});

test('structured comparison treats list initial values as part of the cached primary identity',async()=>{
    const {lab}=harness(),source='if(a>0){b=values[0];}else{b=0;}';await lab.openIntro('flow',{expression:source,variables:{a:2,b:0,values:[2]},expressions:[source,source],compare:true});const first=lab.intro;
    lab.introComparison=new IntroComparison({expressions:[source,source],variables:{a:2,b:0,values:[4]},selected:'left'});lab.syncIntroComparison();assert.notEqual(lab.intro,first);lab.introComparison.step(2048);lab.syncIntroComparison();assert.equal(lab.intro.view().state.output.value,4);
});

test('focused conditional and list presets start executable lessons with reusable initial bindings',async()=>{
    const h=harness(),{lab}=h;await lab.openIntroPreset('condition');assert.equal(lab.intro.export().expression,'a=a+1; if(a>2){b=a*2;}else{b=0;}');lab.intro.step(2048);assert.equal(lab.intro.view().state.output.value,6);
    await lab.openIntroPreset('list');lab.intro.step(2048);assert.deepEqual(lab.intro.view().state.output.value,[9,5,6,8]);await lab.openIntroPreset('list');assert.deepEqual(lab.intro.export().variables.values,[2,4,6]);assert.equal(lab.intro.view().cursor,0);assert.throws(()=>lab.openIntroPreset('__proto__'));
});

test('while preset accumulates each list element and updates the index in the same RAM cells',async()=>{
    const h=harness(),{lab}=h,before={os:h.session.view(),hardware:lab.hardware.view()};
    await lab.openIntroPreset('while');const initial=lab.intro.export();assert.equal(initial.expression,'while(i<values.length){sum=sum+values[i]; i=i+1;}');assert.deepEqual(initial.variables,{values:[2,4,6],i:0,sum:0});
    const definition=lab.intro.view().definition,slot=name=>definition.slots.find(item=>item.variable===name),sums=[],indices=[],conditions=[];
    while(lab.intro.view().cursor<lab.intro.view().end){await lab.update('step');const v=lab.intro.view();if(v.step.focus.phase==='write'&&v.step.focus.resultSlot===slot('sum').id)sums.push([v.step.before.ram[slot('sum').id],v.state.ram[slot('sum').id]]);if(v.step.focus.phase==='write'&&v.step.focus.resultSlot===slot('i').id)indices.push([v.step.before.ram[slot('i').id],v.state.ram[slot('i').id]]);if(v.step.focus.phase==='compare')conditions.push([v.state.condition.left,v.state.condition.right,v.state.condition.result]);}
    assert.deepEqual(sums,[[0,2],[2,6],[6,12]]);assert.deepEqual(indices,[[0,1],[1,2],[2,3]]);assert.deepEqual(conditions,[[0,3,true],[1,3,true],[2,3,true],[3,3,false]]);assert.equal(lab.intro.view().state.output.value,3);
    const final=lab.intro.view(),project=await lab.project();assert.deepEqual(project.intro.variables,initial.variables);await lab.openIntro('disk');await lab.open({project});assert.deepEqual(lab.intro.view(),final);assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('while editor and comparison preserve independent iteration conditions and initial list bindings',async()=>{
    const h=harness(),source='while(i<values.length){sum=sum+values[i]; i=i+1;}',form=expressionDialog(h,source,{variablesText:'values=[2,4,6], i=0, sum=0'});assert.equal(form.error.hidden,true);assert.match(form.expression.textContent,/반복문/);await h.lab.dialogHandler();
    const {lab}=h;await lab.openIntro('flow',{expression:source,variables:{values:[2,4,6],i:0,sum:0},expressions:[source,'while(i<2){sum=sum+values[i]; i=i+1;}'],compare:true});
    const addresses=view=>Object.fromEntries(view.definition.slots.filter(item=>item.variable).map(item=>[item.variable,item.id]));lab.introComparison.step(2048);lab.syncIntroComparison();const completed=lab.introComparison.view(),a=addresses(completed.left),b=addresses(completed.right);assert.equal(completed.left.state.ram[a.sum],12);assert.equal(completed.right.state.ram[b.sum],6);assert.equal(completed.left.state.ram[a.i],3);assert.equal(completed.right.state.ram[b.i],2);
    const project=await lab.project();await lab.openIntro('disk');await lab.open({project});assert.deepEqual(lab.introComparison.view(),completed);lab.introComparison.goto(0);lab.syncIntroComparison();assert.deepEqual(lab.intro.export().variables,{values:[2,4,6],i:0,sum:0});
});

test('full code inspection preserves the running statement and all three clocks',async()=>{
    const h=harness(),{lab}=h;await lab.openIntroPreset('while');lab.intro.goto(32);const before={intro:lab.intro.view(),os:h.session.view(),hardware:lab.hardware.view()};let title='',body='';lab.dialog=(name,content)=>{title=name;body=content;};
    await lab.handle('intro-source-inspect',null);assert.equal(title,'전체 코드 · 실행 위치');assert.match(body,/osi-source-inspector/);assert.match(body,/while/);assert.match(body,/sum=sum\+values\[i\]/);assert.match(body,/i=i\+1/);assert.match(body,/data-expression-phase="write"/);assert.deepEqual(lab.intro.view(),before.intro);assert.deepEqual(h.session.view(),before.os);assert.deepEqual(lab.hardware.view(),before.hardware);
});

test('for preset compares initialization and update stages against the existing while accumulator',async()=>{
    const {lab}=harness();await lab.openIntroPreset('for');assert.ok(lab.introComparison);const run=lab.introComparison,init=[],updates=[];
    for(let cursor=0;cursor<=run.view().end;cursor++){run.goto(cursor);const v=run.view().left,f=v.step.focus,slot=v.definition.slots.find(slot=>slot.variable==='i');if(f.phase==='write'&&f.resultSlot===slot.id){if(f.loopPart==='init')init.push(cursor);if(f.loopPart==='update')updates.push(cursor);}}
    const v=run.view(),get=(branch,name)=>branch.state.ram[branch.definition.slots.find(slot=>slot.variable===name).id];assert.equal(v.left.end,62);assert.equal(v.right.end,58);assert.equal(init.length,1);assert.equal(updates.length,3);assert.equal(get(v.left,'sum'),12);assert.equal(get(v.right,'sum'),12);assert.equal(get(v.left,'i'),3);assert.equal(get(v.right,'i'),3);assert.deepEqual(run.export().variables,{values:[2,4,6],i:0,sum:0});
});

test('function preset restores a live local frame and leaves its caller RAM untouched until return',async()=>{
    const h=harness(),{lab}=h;await lab.openIntroPreset('functions');lab.intro.goto(47);const before=lab.intro.view(),sum=before.definition.slots.find(slot=>slot.variable==='sum').id,frame=before.state.callStack[0];assert.equal(before.state.callStack.length,1);assert.equal(frame.function,'total');assert.equal(before.state.ram[sum],0);assert.equal(before.state.ram[frame.locals.acc],6);assert.equal(before.state.ram[frame.locals.j],1);
    const parameter=before.state.stackCells.find(cell=>cell.slot===frame.params.items);assert.equal(parameter.alias,'values');assert.equal(before.state.ram[parameter.slot],before.state.lists.values.baseAddress);
    const clocks={os:h.session.view(),hardware:lab.hardware.view()},project=await lab.project();assert.equal(project.intro.cursor,47);assert.deepEqual(project.intro.variables,{values:[2,4,6],i:0,sum:0});assert.equal(Object.hasOwn(project.intro,'callStack'),false);await lab.openIntro('disk');await lab.open({project});assert.deepEqual(lab.intro.view(),before);assert.deepEqual(h.session.view(),clocks.os);assert.deepEqual(lab.hardware.view(),clocks.hardware);
    lab.intro.step(2048);assert.equal(lab.intro.view().state.output.value,12);assert.equal(lab.intro.view().state.ram[sum],12);assert.equal(lab.intro.view().state.stackTop,0);assert.deepEqual(lab.intro.view().state.callStack,[]);
});

test('function inspectors distinguish pointer addresses, code positions and released frame cells',async()=>{
    const {lab}=harness();await lab.openIntroPreset('functions');let title='',body='';lab.dialog=(name,content)=>{title=name;body=content;};
    lab.intro.goto(11);lab.introRamInspect();assert.match(body,/인수 읽기/);
    lab.intro.goto(13);lab.introRamInspect();assert.match(body,/values 참조 · RAM\[1\]/);assert.match(body,/인수 기록/);assert.match(body,/코드 문자 위치 121/);
    lab.intro.goto(47);lab.introStackInspect();assert.equal(title,'호출 스택 · 지역변수');assert.match(body,/total/);assert.match(body,/acc/);assert.match(body,/RAM\[25\]/);assert.match(body,/>6</);
    lab.intro.goto(73);lab.introRamInspect();assert.match(body,/반환값 읽기/);
    lab.intro.goto(74);lab.introRamInspect();assert.match(body,/지역변수 acc/);assert.match(body,/스택 해제/);assert.match(body,/12 → 비어 있음/);
    lab.intro.goto(75);lab.introRamInspect();assert.doesNotMatch(body,/지역변수 acc/);assert.match(body,/반환값 기록/);
});

test('function editing accepts a longer program and preserves the original numeric binding',async()=>{
    const h=harness(),source='function bump(n){let result=n+1;return result;} '+ ' '.repeat(260)+'a=bump(a);',form=expressionDialog(h,source,{variablesText:'a=2'});assert.equal(form.error.hidden,true);assert.match(form.expression.textContent,/함수와 제어문/);await h.lab.dialogHandler();h.lab.intro.step(2048);assert.equal(h.lab.intro.view().state.output.value,3);assert.deepEqual(h.lab.intro.export().variables,{a:2});
});


test('fresh flow teaches 2+3 with four device examples before the optional code presets and restores older formulas',async()=>{
    const {lab}=harness();await lab.openIntro('flow');assert.equal(lab.intro.view().definition.expression,'2+3');
    let menu='';lab.dialog=(_,html)=>{menu=html;};lab.introExamples();
    assert.equal((menu.split('<details')[0].match(/data-action="intro-example"/g)??[]).length,4);
    assert.equal((menu.split('<details')[1].match(/data-action="intro-preset"/g)??[]).length,5);
    assert.match(menu,/<summary>코드로 더 실험하기<\/summary>/);
    const old=IntroSession.load({example:'flow',expression:'(a+b)*(a+c)',variables:{a:2,b:4,c:6},cursor:10});
    assert.equal(old.view().end,17);assert.equal(old.view().state.cpu.result,8);assert.equal(old.goto(17).state.output.value,48);
});
