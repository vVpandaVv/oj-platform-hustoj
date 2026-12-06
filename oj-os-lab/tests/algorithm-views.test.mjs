import test from 'node:test';
import assert from 'node:assert/strict';
import {Kernel} from '../resources/js/kernel.js';
import {scenario,SCENARIOS} from '../resources/js/scenarios.js';
import {renderSystem,renderDevice,renderCpuTimeline,deviceInfo,comparisonOutcome,deadlockScope} from '../resources/js/visuals.js';
const view=k=>({...k.snapshot(),definition:k.scenario});
test('both priority views show the effective comparison on the actual preemption tick',()=>{
    const k=new Kernel({title:'기아 완화',processes:[
        {name:'A',priority:5,code:[{op:'cpu',ticks:49}]},
        {name:'B',priority:6,code:[{op:'cpu',ticks:4}]}
    ]},{scheduler:'PREEMPTIVE',contextCost:0,aging:true});
    for(let i=0;i<21;i++)k.step(false);
    assert.match(renderDevice(view(k),'cpu'),/B의 대기 보정 6 → 4\. A의 5보다 작아/);
    assert.match(renderDevice(view(k),'cpu',{mode:'advanced'}),/우선순위 6 → 4/);
});
test('the shared duration grid uses one column per tick and shows both dispatch outcomes',()=>{
    const fcfs=new Kernel(scenario('l02')),rr=new Kernel(scenario('l02'),{scheduler:'RR'});
    for(let i=0;i<3;i++){fcfs.step(false);rr.step(false);}
    const html=renderCpuTimeline({...view(rr),timelineBoundary:3},{controls:true});
    assert.match(html,/--osv-ticks:3/);
    assert.match(html,/grid-column:1 \/ span 2/);
    assert.match(html,/grid-column:3 \/ span 1/);
    assert.match(html,/시간표에서 다음 틱/);
    assert.equal(comparisonOutcome(view(fcfs),'cpu'),'A 계속');
    assert.equal(comparisonOutcome(view(rr),'cpu'),'B로 교체');
});
test('mutex-only recordings identify the lock graph and offer comparisons with real resource requests',()=>{
    const mutex=new Kernel(scenario('l16'),{deadlock:'BANKER'});
    const resource=new Kernel(scenario('l25'),{deadlock:'BANKER'});
    assert.equal(deadlockScope(mutex.scenario,mutex.s),'mutex');
    assert.equal(deadlockScope(resource.scenario,resource.s),'resources');
    for(const mode of ['basic','advanced']){
        const m=renderDevice(view(mutex),'communication',{mode}),r=renderDevice(view(resource),'communication',{mode});
        assert.match(m,/osv-policy-badge">잠금 순환 대기</);
        assert.match(m,/data-action="resource-comparison" data-policy="BANKER"/);
        assert.match(m,/data-action="resource-comparison" data-policy="ORDER"/);
        assert.doesNotMatch(m,/osv-policy-badge">은행원</);
        assert.match(r,/osv-policy-badge">은행원</);
    }
});

test('scheduler view shows the actual dispatch ranking without a CPU register datapath',()=>{
    const k=new Kernel(scenario('l02'));k.step(false);const before=JSON.stringify(k.s),html=renderDevice(view(k),'cpu',{mode:'advanced'});
    assert.equal(k.s.current,1);assert.deepEqual(k.s.decisions.find(d=>d.domain==='scheduler').candidates.map(c=>c.id),[1,2,3]);
    assert.ok(html.includes('1순위 · T1'));assert.ok(html.includes('준비·대기 큐'));assert.ok(html.includes('CPU 시간 배분'));
    assert.ok(!html.includes('명령 위치 · PC'));assert.ok(!html.includes('명령 해석'));assert.ok(!html.includes('osv-machine'));
    assert.equal(JSON.stringify(k.s),before);assert.equal(deviceInfo('cpu').title,'CPU 스케줄링');
});

test('preemptive scheduler candidates follow the actual shorter burst arrival',()=>{
    const k=new Kernel(scenario('l21'),{scheduler:'SRTF'});k.step(false);k.step(false);
    assert.equal(k.s.current,2);const html=renderDevice(view(k),'cpu',{mode:'advanced'});assert.ok(html.includes('1순위 · T2'));assert.ok(html.includes('남은 버스트 2'));
});

test('page replacement exposes the recorded victim choice independently of device address translation',()=>{
    const k=new Kernel(scenario('l08'));for(let n=0;n<10&&!k.s.decisions.some(d=>d.domain==='memory'&&d.candidates);n++)k.step(false);
    const choice=k.s.decisions.find(d=>d.domain==='memory'&&d.candidates);assert.ok(choice);assert.equal(choice.candidates[0].frame,0);assert.equal(choice.candidates[0].action,'교체 선택');
    const html=renderDevice(view(k),'memory',{mode:'advanced'});assert.ok(html.includes('이번 교체 판단'));assert.ok(html.includes('교체 선택'));assert.ok(!html.includes('주소 변환'));assert.ok(!html.includes('PAR'));
});

test('disk scheduling and file allocation are distinct read-only algorithm views',()=>{
    const k=new Kernel(scenario('l28')),before=JSON.stringify(k.s),disk=renderDevice(view(k),'storage'),files=renderDevice(view(k),'file-allocation');
    assert.ok(disk.includes('디스크 요청 선택'));assert.ok(!disk.includes('볼륨의 블록 사용'));assert.ok(files.includes('논리 블록에서 물리 블록으로'));assert.ok(files.includes('연결 할당'));assert.ok(!files.includes('디스크 요청 선택'));
    assert.equal(JSON.stringify(k.s),before);
});

test('algorithm hub offers policy labs without a physical system bus',()=>{
    const k=new Kernel(scenario('l24')),html=renderSystem(view(k));
    assert.ok(html.includes('CPU 스케줄링'));assert.ok(html.includes('페이지 교체'));assert.ok(html.includes('디스크 스케줄링'));assert.ok(html.includes('파일 블록 할당'));
    assert.ok(!html.includes('시스템 버스'));assert.ok(!html.includes('osv-wiring'));
    const allocation=renderDevice(view(k),'allocation');assert.ok(allocation.includes('빈 영역 탐색'));assert.ok(allocation.includes('FIRST Fit'));
});


test('beginner is the default and candidate scores and metrics are progressive detail',()=>{
    const k=new Kernel(scenario('l02'));k.step(false);const v=view(k),basic=renderDevice(v,'cpu'),detail=renderDevice(v,'cpu',{mode:'advanced'});
    assert.match(basic,/data-view-level="basic"/);assert.ok(basic.includes('준비 → 선택 → 실행'));assert.ok(basic.includes('가장 먼저 준비한 후보여서 선택했습니다.'));assert.ok(basic.includes('CPU 시간 배분'));
    assert.ok(!basic.includes('1순위 · T1'));assert.ok(!basic.includes('스케줄링 지표'));assert.ok(basic.includes('data-action="view-level" data-level="advanced"'));
    assert.ok(detail.includes('1순위 · T1'));assert.ok(detail.includes('스케줄링 지표'));assert.ok(!detail.includes('배정 시간 3틱 남음'));
});

test('timeline uses real task names, interval boundaries, legend and seek endpoints',()=>{
    const k=new Kernel(scenario('l02'));for(let tick=0;tick<3;tick++)k.step(false);
    const html=renderCpuTimeline(view(k));assert.ok(html.includes('작업 색상 범례'));assert.ok(html.includes('>A <small>T1</small>'));assert.ok(!html.includes('osv-mini-timeline'));
    const segments=[...html.matchAll(/data-tick="(\d+)" data-start="(\d+)" data-end="(\d+)" data-kind="([^"]+)" data-task="(\d+)"/g)].map(match=>match.slice(1));
    assert.deepEqual(segments,[['2','0','2','run','1'],['3','2','3','run','1']]);assert.ok(html.includes('data-timeline-boundary="3"'));assert.ok(html.includes('is-current'));assert.ok(html.includes('2 → 3틱'));assert.ok(html.includes('직전 구간'));
});

test('completed work remains the executed interval, separate from its empty current CPU boundary',()=>{
    const k=new Kernel(scenario('l02'));for(let tick=0;tick<12;tick++)k.step(false);assert.equal(k.s.current,null);assert.equal(k.s.tasks[0].state,'exited');
    const html=renderDevice(view(k),'cpu');assert.ok(html.includes('11 → 12틱'));assert.ok(html.includes('A: 새 선택 없이 실행하던 작업의 마지막 명령을 마쳤습니다.'));assert.ok(html.includes('실행 후 종료'));assert.ok(html.includes('CPU 배정 없음 · A 종료'));assert.ok(!html.includes('CPU가 쉼'));
});

test('context switching and CPU idle intervals are labeled without claiming task execution',()=>{
    const k=new Kernel(scenario('l03'));k.step(false);k.step(false);assert.equal(k.s.timeline.at(-1).kind,'context');assert.equal(k.s.contextLeft,0);
    const html=renderDevice(view(k),'cpu'),lastSegment=renderCpuTimeline(view(k)).split('data-action="timeline-seek"').at(-1);
    assert.ok(html.includes('문맥 교환'));assert.ok(lastSegment.includes('B 실행 준비'));assert.ok(lastSegment.includes('data-kind="context"'));assert.ok(!lastSegment.includes('T2 · 1틱 실행'));
    const d=new Kernel(scenario('l27'));d.step(false);const idle=renderCpuTimeline(view(d));assert.ok(idle.includes('data-kind="idle"'));assert.ok(idle.includes('유휴 · CPU가 쉼'));assert.ok(!idle.includes('data-task="null"'));
});

test('ready queue follows current RR order even when no new dispatch was recorded',()=>{
    const k=new Kernel(scenario('l03'));for(let tick=0;tick<3;tick++)k.step(false);assert.ok(!k.s.decisions.some(entry=>entry.domain==='scheduler'));
    const html=renderDevice(view(k),'cpu',{mode:'advanced'}),lane=html.split('<div class="osv-task-lane">')[1].split('</div>')[0];
    assert.ok(lane.indexOf('data-id="3"')<lane.indexOf('data-id="1"'));assert.ok(html.includes('이 구간에는 새로운 작업 선택이 없었습니다.'));assert.ok(!html.includes('1순위 · T'));
});

test('page request, victim and actual zero-fill result are visible before advanced candidate scores',()=>{
    const k=new Kernel(scenario('l08'));for(let tick=0;tick<4;tick++)k.step(false);const v=view(k),basic=renderDevice(v,'memory'),detail=renderDevice(v,'memory',{mode:'advanced'});
    assert.ok(basic.includes('페이지 요청 → 프레임 선택 → 접근'));assert.ok(basic.includes('>p4</b>'));assert.ok(basic.includes('F0 · p1 → p4'));assert.ok(basic.includes('새 페이지 준비 후 접근 완료'));assert.ok(basic.includes('읽기 완료 · 값 0'));
    assert.ok(!basic.includes('반입 순서 6'));assert.ok(!basic.includes('osv-detail-table'));assert.ok(detail.includes('반입 순서 6'));assert.ok(detail.includes('페이지 위치'));assert.ok(!detail.includes('6틱'));
    assert.ok(!basic.includes('디스크에서 반입 중'));assert.ok(basic.includes(`페이지 폴트 ${k.s.metrics.pageFaults}회 · 적중 ${k.s.metrics.pageHits}회`));
});

test('a later memory access never reuses an earlier replacement candidate as a current choice',()=>{
    const d={title:'교체 후 계산',config:{frames:3,contextCost:0},processes:[{name:'순차',code:[0,1,2,3].map(page=>({op:'mem',address:page*256})).concat([{op:'cpu',ticks:3}])}]},k=new Kernel(d);
    for(let tick=0;tick<4;tick++)k.step(false);assert.ok(k.s.decisions.some(entry=>entry.candidates&&entry.domain==='memory'));k.step(false);
    const html=renderDevice(view(k),'memory',{mode:'advanced'});assert.ok(html.includes('이 구간에는 교체 후보를 비교하지 않았습니다.'));assert.ok(!html.includes('F0 교체 선택'));assert.ok(html.includes('새 페이지 참조 없음'));
});

test('allocation, file blocks and synchronization expose advanced detail without changing live state',()=>{
    const a=new Kernel(scenario('l24'));a.step(false);const basic=renderDevice(view(a),'allocation'),detail=renderDevice(view(a),'allocation',{mode:'advanced'});
    assert.ok(basic.includes('212셀'));assert.ok(basic.includes('101부터 배치'));assert.ok(!basic.includes('이번 요청의 후보'));assert.ok(detail.includes('이번 요청의 후보'));
    const f=new Kernel(scenario('l28'));assert.ok(!renderDevice(view(f),'file-allocation').includes('볼륨의 블록 사용'));assert.ok(renderDevice(view(f),'file-allocation',{mode:'advanced'}).includes('볼륨의 블록 사용'));
    const b=new Kernel(scenario('l25'),{deadlock:'BANKER'});b.step(false);b.step(false);const sync=renderDevice(view(b),'communication'),syncDetail=renderDevice(view(b),'communication',{mode:'advanced'});
    assert.ok(sync.includes('요청 작업이 기다림'));assert.ok(sync.includes('안전성 때문에 보류'));assert.ok(!sync.includes('현재 요청</th>'));assert.ok(syncDetail.includes('현재 요청</th>'));assert.ok(syncDetail.includes('최대 요구</th>'));
});

test('both levels render every lesson read-only with escaped names and genuine snapshot values',()=>{
    const ids=['system','cpu','memory','allocation','storage','file-allocation','communication','input','output'];
    for(const definition of SCENARIOS){const d=structuredClone(definition);if(d.processes[0])d.processes[0].name='<script>name</script>';const k=new Kernel(d);
        for(let tick=0;tick<5;tick++){const v=view(k),before=JSON.stringify(v);for(const mode of ['basic','advanced'])for(const id of ids){const html=renderDevice(v,id,{mode});assert.ok(html.includes(`data-view-level="${mode}"`),`${d.id}/${id}/${mode}`);assert.ok(!html.includes('<script>'),`${d.id}/${id}/${mode}`);}assert.equal(JSON.stringify(v),before,`${d.id}/${tick}`);k.step(false);}
    }
});


test('blocked queue explains the actual wait reason in beginner mode',()=>{
    const d={title:'페이지 기다림',config:{contextCost:0},processes:[{name:'기다리는 작업',code:[{op:'sleep',ticks:4},{op:'cpu',ticks:1}]}]},k=new Kernel(d);k.step(false);
    const html=renderDevice(view(k),'cpu');assert.equal(k.s.tasks[0].wait.type,'timer');assert.ok(html.includes('osv-token-reason'));assert.ok(html.includes(`${k.s.tasks[0].wait.until}틱까지 잠시 쉼`));
});


test('beginner replacement names the recorded outgoing page and incoming page without changing the snapshot',()=>{
    const k=new Kernel(scenario('l08'));for(let tick=0;tick<6;tick++)k.step(false);const v=view(k),before=JSON.stringify(v),victim=v.state.decisions.find(entry=>entry.domain==='memory'&&entry.candidates).candidates.find(entry=>entry.action==='교체 선택');
    assert.equal(victim.frame,2);assert.equal(victim.key,'1:3');const html=renderDevice(v,'memory');assert.ok(html.includes('F2 · p3 → p2'));assert.ok(html.includes('가장 먼저 반입한 프레임'));assert.ok(html.includes('새 페이지 준비 후 접근 완료'));assert.equal(JSON.stringify(v),before);
    const initial=new Kernel(scenario('l08'));initial.step(false);const first=renderDevice(view(initial),'memory');assert.ok(first.includes('F0 · 빈 자리 → p1'));assert.ok(!first.includes('→ p0'));
});

test('replacement candidate scores use each policy’s actual units and OPT future position',()=>{
    for(const [policy,label] of [['FIFO','반입 순서'],['LRU','마지막 접근 순서'],['LFU','참조 횟수'],['CLOCK','시계 바늘 방문'],['OPT','앞으로']]){
        const k=new Kernel(scenario('l08'),{replacement:policy});for(let tick=0;tick<4;tick++)k.step(false);const v=view(k),choice=v.state.decisions.find(entry=>entry.domain==='memory'&&entry.candidates),html=renderDevice(v,'memory',{mode:'advanced'});
        assert.ok(html.includes(label),policy);assert.ok(!html.includes('비교값 '),policy);
        if(policy==='OPT')for(const candidate of choice.candidates)assert.ok(html.includes(candidate.value==='미래 참조 없음'?'미래 참조 없음':`앞으로 ${1-candidate.value}번째 참조`));
    }
});

test('replacement key labels distinguish file blocks and reject unrecognized anonymous page keys',()=>{
    const k=new Kernel(scenario('l08'));for(let tick=0;tick<4;tick++)k.step(false);const v=view(k),victim=v.state.decisions.find(entry=>entry.domain==='memory'&&entry.candidates).candidates.find(entry=>entry.action==='교체 선택');
    victim.key='file:7';assert.ok(renderDevice(v,'memory',{mode:'advanced'}).includes('F0 · 파일 B7 → p4'));
    victim.key='1:<script>bad</script>';const html=renderDevice(v,'memory',{mode:'advanced'});assert.ok(html.includes('F0 · 기존 내용 → p4'));assert.ok(!html.includes('<script>'));
});
