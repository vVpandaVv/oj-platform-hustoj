import test from 'node:test';
import assert from 'node:assert/strict';
import {Kernel} from '../resources/js/kernel.js';
import {scenario,SCENARIOS} from '../resources/js/scenarios.js';
import {cpuScene,memoryScene} from '../resources/js/beginner-scenes.js';
import {renderDevice} from '../resources/js/visuals.js';
const advance=(kernel,count)=>{for(let tick=0;tick<count;tick++)kernel.step(false);return kernel.snapshot();};
const items=scene=>scene.zones.flatMap(zone=>zone.items);

test('initial CPU scene is a static ready queue with no invented dispatch',()=>{
    const k=new Kernel(scenario('l02')),before=JSON.stringify(k.s),scene=cpuScene(k.snapshot());
    assert.equal(scene.type,'ready');assert.equal(scene.start,null);assert.equal(scene.time,0);assert.equal(scene.motions.length,0);assert.equal(scene.selected,null);
    assert.deepEqual(scene.zones[0].items.map(item=>item.task),[1,2,3]);assert.equal(JSON.stringify(k.s),before);
});

test('a recorded FCFS dispatch moves the actual chosen task from its before-queue to CPU',()=>{
    const k=new Kernel(scenario('l02')),v=advance(k,1),scene=cpuScene(v),choice=v.state.decisions.find(entry=>entry.domain==='scheduler');
    assert.equal(scene.type,'dispatch');assert.equal(scene.selected,choice.selected);assert.deepEqual([scene.start,scene.end],[0,1]);assert.equal(scene.zones[0].label,'선택 직전 준비 큐');
    assert.deepEqual(scene.motions.map(({kind,from,to})=>({kind,from,to})),[{kind:'dispatch',from:'queue-T1',to:'cpu'}]);assert.equal(scene.zones[1].items[0].task,v.state.timeline.at(-1).task);assert.match(scene.reason,/가장 먼저 준비/);
});

test('SRTF preemption uses the recorded shorter arriving task and remaining burst',()=>{
    const k=new Kernel(scenario('l21'),{scheduler:'SRTF'}),v=advance(k,2),scene=cpuScene(v),choice=v.state.decisions.find(entry=>entry.domain==='scheduler'),candidate=choice.candidates.find(entry=>entry.id===choice.selected);
    assert.equal(v.state.events[0].type,'preempt');assert.equal(scene.selected,2);assert.equal(scene.motions[0].from,'queue-T2');assert.ok(scene.reason.includes(`${candidate.remaining}틱`));assert.equal(scene.zones[1].items[0].label,'P2');
});

test('selection into context preparation animates once and later context ticks do not redispatch',()=>{
    const k=new Kernel(scenario('l03'),{contextCost:2});advance(k,1);const selected=cpuScene(advance(k,1));
    assert.equal(selected.type,'context-dispatch');assert.equal(selected.selected,2);assert.equal(selected.motions.length,1);assert.equal(selected.motions[0].kind,'dispatch');assert.equal(selected.zones[1].items[0].detail,'작업 전환 준비');assert.ok(!selected.zones[1].items[0].detail.includes('틱 실행'));
    const continuing=cpuScene(advance(k,1));assert.equal(continuing.type,'context');assert.equal(continuing.motions.length,0);assert.match(continuing.reason,/새 작업을 고르지 않고/);
});

test('continuing, completing and boundary stop states do not invent fresh selections',()=>{
    const k=new Kernel(scenario('l02'));advance(k,2);assert.equal(cpuScene(k.snapshot()).type,'continue');assert.equal(cpuScene(k.snapshot()).motions.length,0);
    advance(k,10);const completed=cpuScene(k.snapshot());assert.equal(completed.type,'complete');assert.equal(completed.zones[1].items[0].label,'A');assert.equal(completed.zones[1].items[0].detail,'실행 후 종료');assert.equal(completed.motions.length,0);
    const stopped=new Kernel(scenario('l02'));advance(stopped,1);stopped.command({type:'stop',task:1});const boundary=cpuScene(stopped.snapshot());assert.equal(boundary.type,'boundary');assert.equal(boundary.motions.length,0);assert.equal(boundary.selected,null);
});

test('a new zero-filled page moves into a genuinely empty frame without a disk transfer',()=>{
    const k=new Kernel(scenario('l08')),v=advance(k,1),scene=memoryScene(v);
    assert.equal(scene.type,'zero-fill');assert.equal(scene.frame,0);assert.equal(scene.beforeKey,null);assert.equal(scene.afterKey,'1:1');assert.deepEqual(scene.motions.map(item=>item.kind),['zero-fill']);assert.match(scene.reason,/빈 F0/);assert.equal(scene.zones[2].items[0].label,'교체 없음');
});

test('FIFO replacement emits the actual old-page eviction before preparation of the new page',()=>{
    const k=new Kernel(scenario('l08')),v=advance(k,6),before=JSON.stringify(v),scene=memoryScene(v),change=v.state.change.rows.find(row=>row.object==='프레임 2');
    assert.equal(scene.type,'replace');assert.equal(scene.frame,2);assert.equal(scene.beforeKey,change.before.key);assert.equal(scene.afterKey,change.after.key);assert.deepEqual([scene.beforeKey,scene.afterKey],['1:3','1:2']);
    assert.deepEqual(scene.motions.map(({kind,order,token})=>[kind,order,token.label]),[['evict',0,'p3'],['zero-fill',1,'p2']]);assert.match(scene.zones[2].label,/RAM 밖/);assert.match(scene.zones[2].items[0].detail,/디스크 쓰기 없음/);assert.equal(JSON.stringify(v),before);
});

test('dirty victim stays in RAM while its write is pending, and leaves only after actual completion',()=>{
    const k=new Kernel(scenario('l07')),pending=memoryScene(advance(k,4));assert.equal(pending.type,'writeback-wait');assert.equal(pending.beforeKey,'1:0');assert.equal(pending.afterKey,'1:0');assert.equal(pending.motions.length,0);assert.match(pending.reason,/아직 비우지 않습니다/);
    const done=memoryScene(advance(k,5));assert.equal(k.s.events.find(entry=>entry.type==='io-complete').message,'swap-out 요청 #1 완료');assert.equal(done.type,'evict-complete');assert.equal(done.afterKey,null);assert.deepEqual(done.motions.map(item=>item.kind),['evict']);assert.match(done.zones[2].items[0].detail,/디스크 기록 후/);
});

test('swap-in wait never animates a completed load, then actual completion moves the saved page',()=>{
    const k=new Kernel(scenario('l07'));advance(k,13);const waiting=memoryScene(k.snapshot());assert.equal(waiting.type,'swap-in-wait');assert.equal(waiting.motions.length,0);
    const done=memoryScene(advance(k,4));assert.equal(done.type,'load-complete');assert.deepEqual(done.motions.map(item=>item.kind),['swap-in']);assert.equal(done.afterKey,'1:0');assert.match(done.reason,/실제로/);
    const retry=memoryScene(advance(k,1));assert.equal(retry.type,'resident-access');assert.equal(retry.motions.length,0);assert.ok(!retry.reason.includes('적중'));
});

test('a one-instruction page access ends with the true released frame, not a fictitious resident page',()=>{
    const k=new Kernel({config:{contextCost:0},processes:[{name:'즉시 종료',code:[{op:'mem',address:0}]}]}),scene=memoryScene(advance(k,1));
    assert.equal(scene.type,'zero-fill');assert.equal(scene.afterKey,null);assert.equal(scene.zones[1].items[0].label,'빈 자리');assert.match(scene.zones[1].items[0].detail,/종료되어 반납/);assert.deepEqual(scene.motions.map(item=>item.kind),['zero-fill']);
});

test('protection failure is an error scene and never creates a page movement',()=>{
    const k=new Kernel(scenario('l07')),scene=memoryScene(advance(k,19));assert.equal(scene.type,'error');assert.match(scene.reason,/EFAULT_PROTECTION/);assert.equal(scene.motions.length,0);
});

test('rewinding the engine checkpoint yields the identical scene and key without mutation',()=>{
    const k=new Kernel(scenario('l08')),checkpoint=advance(k,6),before=JSON.stringify(checkpoint),scene=memoryScene(checkpoint);advance(k,3);k.restore(checkpoint);
    assert.deepEqual(memoryScene(k.snapshot()),scene);assert.equal(JSON.stringify(checkpoint),before);assert.deepEqual(memoryScene(checkpoint),scene);
});

test('rendered beginner source, final and ordered motion anchors match the pure scene contract',()=>{
    for(const [id,ticks,device,project] of [['l02',1,'cpu',cpuScene],['l03',2,'cpu',cpuScene],['l08',6,'memory',memoryScene]]){
        const k=new Kernel(scenario(id)),v=advance(k,ticks),scene=project(v),html=renderDevice(v,device);
        assert.ok(html.includes(`data-beginner-scene="${device}"`));assert.ok(html.includes(`data-scene-key="${scene.key}"`));assert.ok(html.includes('data-action="replay-scene"'));assert.ok(html.includes(`${ticks-1} → ${ticks}틱`));assert.ok(html.includes('왜 이렇게 됐을까?'));assert.ok(html.indexOf('class="osv-scene-reason"')<html.indexOf('class="osv-scene-board"'));
        for(const motion of scene.motions){for(const [attribute,value] of [['data-scene-source',motion.from],['data-scene-target',motion.to],['data-scene-token',motion.id],['data-motion',motion.kind],['data-from',motion.from],['data-to',motion.to],['data-scene-final',motion.id]])assert.ok(html.includes(`${attribute}="${value}"`),`${id}/${attribute}/${value}`);}
        assert.ok(!renderDevice(v,device,{mode:'advanced'}).includes('data-beginner-scene'));
    }
});

test('all lesson scenes are deterministic, read-only and connect only actual zone anchors',()=>{
    for(const definition of SCENARIOS){const k=new Kernel(definition);for(let tick=0;tick<20;tick++){const v=k.snapshot(),before=JSON.stringify(v);for(const project of [cpuScene,memoryScene]){const a=project(v),b=project(v),anchors=new Set(items(a).map(item=>item.id));assert.deepEqual(a,b);assert.equal(a.time,v.state.time);assert.ok(a.reason.length>0);for(const motion of a.motions){assert.ok(anchors.has(motion.from),`${definition.id}/${tick}/${motion.from}`);assert.ok(anchors.has(motion.to),`${definition.id}/${tick}/${motion.to}`);if(a.device==='cpu'){const choice=v.state.decisions.find(entry=>entry.domain==='scheduler');assert.equal(a.selected,choice.selected);assert.equal(v.state.timeline.at(-1).task,choice.selected);}else if(motion.kind==='evict'){const delta=v.state.change.rows.find(row=>row.object===`프레임 ${a.frame}`);assert.equal(a.beforeKey,delta.before.key);assert.notEqual(delta.before.key,delta.after.key);}else if(motion.kind==='zero-fill'){assert.ok(v.state.decisions.some(entry=>entry.domain==='memory'&&entry.zeroFill&&entry.frame===a.frame));}else if(motion.kind==='swap-in'||motion.kind==='load'){assert.ok(v.state.events.some(event=>event.type==='io-complete'&&event.frame===a.frame&&(motion.kind==='swap-in'?/^swap-in /:/^read /).test(event.message)));}}assert.deepEqual(structuredClone(a),a);}assert.equal(JSON.stringify(v),before);k.step(false);}}
});


test('nonpreemptive continuation explains the policy even when a shorter or higher-priority task is ready',()=>{
    for(const scheduler of ['FCFS','SJF','PRIORITY']){
        const k=new Kernel({config:{scheduler,contextCost:0},processes:[{name:'실행 중',priority:10,code:[{op:'cpu',ticks:8}]},{name:'새 후보',priority:1,arrival:1,code:[{op:'cpu',ticks:1}]}]}),v=advance(k,2),scene=cpuScene(v);
        assert.equal(v.state.current,1);assert.equal(v.state.tasks[1].state,'ready');assert.equal(scene.type,'continue');assert.equal(scene.motions.length,0);assert.ok(scene.reason.includes(`${scheduler} 비선점 정책`));assert.ok(scene.reason.includes('이번 구간 시작'));
    }
});

test('RR and MLFQ continuation distinguishes using remaining time from consuming the final slice tick',()=>{
    for(const scheduler of ['RR','MLFQ']){
        const k=new Kernel({config:{scheduler,quantum:3,contextCost:0},processes:[{name:'시간 사용',code:[{op:'cpu',ticks:8}]},{name:'다음 차례',code:[{op:'cpu',ticks:8}]}]}),using=cpuScene(advance(k,2));
        assert.equal(k.s.tasks[0].budget,1);assert.equal(using.type,'continue');assert.match(using.reason,/배정 시간이 남아 있어/);assert.match(using.reason,/이번 배정 시간 안에서/);assert.equal(using.motions.length,0);
        const last=cpuScene(advance(k,1));assert.equal(k.s.tasks[0].budget,0);assert.equal(last.type,'continue');assert.match(last.reason,/이번 틱으로 배정 시간을 모두 사용/);assert.equal(last.motions.length,0);
    }
});

test('preemptive continuation uses each policy’s actual candidate condition',()=>{
    for(const [scheduler,label] of [['SRTF','남은 CPU 버스트가 더 짧은'],['PREEMPTIVE','더 높은 우선순위의 준비 후보'],['MLQ','더 높은 큐의 준비 작업']]){
        const k=new Kernel({config:{scheduler,contextCost:0},processes:[{name:'현재 후보',priority:1,level:0,code:[{op:'cpu',ticks:4}]},{name:'낮은 후보',priority:10,level:1,arrival:1,code:[{op:'cpu',ticks:8}]}]}),v=advance(k,2),scene=cpuScene(v);
        assert.equal(v.state.current,1);assert.equal(scene.type,'continue');assert.equal(scene.motions.length,0);assert.ok(scene.reason.includes('이번 구간 시작'));assert.ok(scene.reason.includes('선택 시점'));assert.ok(scene.reason.includes(label));assert.ok(!v.state.decisions.some(entry=>entry.domain==='scheduler'));
    }
});

test('a candidate awakened by end-of-tick I/O does not rewrite the reason for the earlier selection point',()=>{
    for(const scheduler of ['SRTF','PREEMPTIVE','MLQ','MLFQ']){
        const k=new Kernel({config:{scheduler,quantum:8,contextCost:0,ioLatency:2},processes:[{name:'I/O 뒤 짧은 작업',priority:1,level:0,code:[{op:'io',block:0},{op:'cpu',ticks:1}]},{name:'계속 계산',priority:10,level:1,code:[{op:'cpu',ticks:8}]}]}),v=advance(k,3),scene=cpuScene(v);
        assert.equal(v.state.current,2);assert.equal(v.state.tasks[0].state,'ready');assert.ok(v.state.events.some(event=>event.type==='io-complete'));assert.equal(scene.type,'continue');assert.equal(scene.motions.length,0);assert.ok(scene.reason.includes('이번 구간 시작'));
        const next=cpuScene(advance(k,1));assert.equal(next.selected,1);assert.equal(next.motions.length,1);
    }
});
