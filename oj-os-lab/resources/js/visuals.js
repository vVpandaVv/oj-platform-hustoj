import {chooseTask} from './algorithms.js?v=1.1.0-rc.2';
import {cpuScene,memoryScene} from './beginner-scenes.js?v=1.1.0-rc.2';
const esc=value=>String(value??'').replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
const live=task=>!['exited','reaped'].includes(task.state);
const short=(value,max=28)=>{const valueText=Array.isArray(value)?new TextDecoder().decode(new Uint8Array(value)):typeof value==='object'?JSON.stringify(value):String(value??'');return valueText.length>max?valueText.slice(0,max)+'…':valueText;};
const stateName={new:'도착 전',ready:'준비',running:'실행',blocked:'대기',stopped:'중지',exited:'종료',reaped:'회수'};
const operationName={cpu:'계산',set:'값 입력',add:'덧셈',mem:'메모리 접근',load:'공유 값 읽기',store:'공유 값 쓰기',read:'읽기',write:'쓰기',open:'파일 열기',close:'참조 닫기',fsync:'저장 완료 대기',print:'화면 출력',send:'메시지 보내기',receive:'메시지 받기',request:'자원 요청',release:'자원 반환',lock:'잠금 획득',unlock:'잠금 해제',sem_wait:'세마포어 대기',post:'세마포어 알림',sleep:'타이머 대기',fork:'프로세스 복제',spawn:'스레드 생성',exit:'종료',thread_exit:'스레드 종료'};
const info={
    system:{title:'알고리즘 실습',subtitle:'비교할 운영체제 정책을 선택하세요.'},
    input:{title:'작업 부하',subtitle:'프로그램·가상 명령'},
    cpu:{title:'CPU 스케줄링',subtitle:'준비 큐 → 작업 선택 → 시간 배분'},
    memory:{title:'페이지 교체',subtitle:'참조열 → 교체 후보 → 프레임 선택'},
    allocation:{title:'연속 공간 할당',subtitle:'요청 크기 → 빈 영역 탐색 → 할당'},
    storage:{title:'디스크 스케줄링',subtitle:'요청 큐 → 선택 → 헤드 이동'},
    'file-allocation':{title:'파일 블록 할당',subtitle:'논리 블록 → 물리 블록 배치'},
    output:{title:'실행 결과',subtitle:'프로그램의 실제 출력'},
    communication:{title:'동기화·교착상태',subtitle:'대기·안전성·메시지 전달'},
};
export const deviceInfo=id=>({...info[id]??info.system});
/** Resource allocation policies apply to request/release operations. */
export function deadlockScope(definition = {}, state = {}) {
    const code = [...(state.tasks ?? definition.processes ?? []).flatMap(task => task.code ?? []),
        ...Object.values(definition.programs ?? {}).flat()];
    if (definition.initialResourceState || code.some(op => ['request','release'].includes(op.op))) return 'resources';
    if (code.some(op => ['lock','unlock'].includes(op.op)) || Object.keys(state.locks ?? {}).length) return 'mutex';
    return 'none';
}
export function deadlockLabel(scope, policy) {
    if (scope === 'resources') return ({ DETECT:'자원 교착 탐지', ORDER:'자원 순서 예방', BANKER:'은행원' })[policy];
    return scope === 'mutex' ? '잠금 순환 대기' : '동기화·통신';
}
export function resourceComparisonLinks() {
    return '<div class="osv-resource-links"><span>최대 요구량이 있는 자원 요청 · L25</span>' +
        command('resource-comparison','탐지와 은행원 비교','data-policy="BANKER"') +
        command('resource-comparison','탐지와 순서 예방 비교','data-policy="ORDER"') + '</div>';
}
export function comparisonOutcome(view, device) {
    const s = view.state;
    if (!s.time) return '실행 전';
    if (device === 'cpu' || device === 'system') {
        const entry = s.timeline.at(-1), previous = s.timeline.at(-2);
        if (!entry || entry.kind === 'idle') return 'CPU 유휴';
        const task = s.tasks.find(t => t.id===entry.task);
        const name = task?.name ?? `T${entry.task}`;
        if (entry.kind === 'context') return name + ' 전환 준비';
        if (task && !live(task)) return name + ' 실행 후 종료';
        if (task?.state === 'blocked') return name + ' 실행 후 대기';
        if (!previous || previous.kind !== 'run') return name + ' 실행';
        return previous.task === entry.task ? name + ' 계속' : name + '로 교체';
    }
    if (device === 'memory') {
        const scene = memoryScene(view);
        return (scene.frame != null ? 'F' + scene.frame + ' · ' : '') + '폴트 ' + s.metrics.pageFaults + '회 · 적중 ' + s.metrics.pageHits + '회';
    }
    if (device === 'storage') return '헤드 ' + s.io.head + ' · ' + s.metrics.headDistance + '트랙 이동';
    if (device === 'allocation') return '빈 공간 ' + s.holes.filter(hole=>hole.free).reduce((sum,hole)=>sum+hole.size,0) + '셀';
    if (device === 'file-allocation') return '사용 ' + s.fs.used.filter(Boolean).length + '블록';
    if (s.deadlock.tasks.length) return 'T' + s.deadlock.tasks.join('·T') + ' 교착';
    if (s.status === 'complete') return '완료';
    return '대기 ' + s.tasks.filter(task=>task.state==='blocked').length + '개';
}
const icons={
    input:'<rect x="3" y="9" width="34" height="23" rx="4"/><path d="M8 15h3m4 0h3m4 0h3m4 0h3M8 21h3m4 0h3m4 0h3m4 0h3M12 27h16"/>',
    cpu:'<rect x="9" y="9" width="22" height="22" rx="4"/><rect x="15" y="15" width="10" height="10" rx="1"/><path d="M14 3v6m6-6v6m6-6v6M14 31v6m6-6v6m6-6v6M3 14h6m-6 6h6m-6 6h6M31 14h6m-6 6h6m-6 6h6"/>',
    memory:'<rect x="3" y="10" width="34" height="21" rx="3"/><path d="M9 31v5m7-5v5m8-5v5m7-5v5M9 16h6v8H9zm10 0h6v8h-6zm10 0h3v8h-3z"/>',
    storage:'<path d="M8 5h24l4 24v6H4v-6L8 5z"/><path d="M4 27h32M10 31h2m4 0h2"/><ellipse cx="20" cy="16" rx="8" ry="5"/><path d="m20 16 7-4"/>',
    output:'<rect x="3" y="5" width="34" height="25" rx="3"/><path d="M20 30v6m-9 0h18M9 13l5 4-5 4m10 0h9"/>',
    communication:'<rect x="3" y="5" width="13" height="12" rx="3"/><rect x="24" y="23" width="13" height="12" rx="3"/><path d="M16 11h15v8m-4-4 4 4 4-4M24 29H9v-8m-4 4 4-4 4 4"/>',
};
const icon=id=>`<svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.7" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">${icons[id]??icons.cpu}</svg>`;
const button=(action,label,attributes='')=>`<button type="button" data-action="${action}" ${attributes}>${label}</button>`;
// Standard commands are explicit here; native task/frame/block/timeline/inspect glyphs retain their own geometry.
const command=(action,label,attributes='')=>{const match=/class="([^"]*)"/.exec(attributes),classes='ojp-button'+(match?' '+match[1]:'');return `<button type="button" class="${classes}" data-action="${action}" ${attributes.replace(/class="[^"]*"/,'')}>${label}</button>`;};
const inspectCommand=(type,id,label)=>command('inspect',label,`data-inspect="${esc(type)}" data-id="${esc(id)}"`);
const inspect=(type,id,label,attributes='')=>button('inspect',label,`data-inspect="${esc(type)}" data-id="${esc(id)}" ${attributes}`);
const device=(id,label,attributes='')=>command('device',label,`data-device="${esc(id)}" ${attributes}`);
const empty=label=>`<div class="osv-empty">${esc(label)}</div>`;
const surface=(title,body,extra='')=>`<section class="osv-surface"><div class="osv-section-head"><h3>${esc(title)}</h3>${extra}</div>${body}</section>`;
const instructionOf=view=>[...(view.state.events??[])].reverse().find(event=>event.type==='instruction');
const selectedTask=(view,selected)=>view.state.tasks.find(task=>task.id===selected)??view.state.tasks.find(task=>task.id===view.state.current)??view.state.tasks[0];
const currentTask=view=>{const event=instructionOf(view);return view.state.tasks.find(task=>task.id===(event?.task??view.state.current??view.state.timeline?.at(-1)?.task));};
const resolved=(task,value)=>typeof value==='string'&&value.startsWith('$')?task?.locals[value.slice(1)]??0:value;

/** Flow signals come from the selected tick's actual instruction, completion and state delta. */
export function flowModel(view){
    const s=view.state,events=s.events??[],instruction=instructionOf(view),task=currentTask(view),op=instruction?.operation,active=new Set(),waiting=new Set(),error=new Set(),flows=[];
    const add=(id,from,to,label)=>{if(!flows.some(flow=>flow.id===id&&flow.from===from&&flow.to===to))flows.push({id,from,to,label});active.add(from);active.add(to);};
    if(instruction||s.time>0&&s.timeline?.at(-1)?.kind==='context')active.add('cpu');
    const submitted=(view.inputAtBoundary??[]).some(input=>['pipeline','spawn'].includes(input.type));
    const demoInput=view.definition?.id==='computer-flow'&&op?.op==='set'&&op.variable==='input';
    if(demoInput)add('input-cpu','input','cpu','입력값 전달');
    if(submitted)add('input-cpu','input','cpu','프로그램 전달');
    if(op){
        const group=s.groups[task?.pid],fd=Object.hasOwn(instruction,'resolvedFd')?instruction.resolvedFd:resolved(task,op.fd),ref=Object.hasOwn(instruction,'descriptor')?instruction.descriptor:group?.fds?.[fd];
        if(['mem','load','store','push_shared','pop_shared','alloc','free','unmap','reserve'].includes(op.op))add('cpu-memory',op.op==='mem'&&op.write||['store','push_shared','pop_shared'].includes(op.op)?'cpu':'memory',op.op==='mem'&&op.write||['store','push_shared','pop_shared'].includes(op.op)?'memory':'cpu',op.op==='mem'&&op.write?'값 기록':'주소·값 전달');
        if(['send','receive','pipe','lock','unlock','request','release','sem_wait','post','rwlock','rwunlock'].includes(op.op)||['read','write'].includes(op.op)&&ref?.type?.startsWith('pipe'))add('cpu-communication',op.op==='receive'||op.op==='read'?'communication':'cpu',op.op==='receive'||op.op==='read'?'cpu':'communication','작업 사이 전달');
        if(['print','list','ps','jobs','pwd'].includes(op.op)||op.op==='write'&&[1,2].includes(Number(fd))&&!ref)add('cpu-output','cpu','output','화면에 출력');
        if(['read','write'].includes(op.op)&&ref?.type==='file'){
            const receiving=op.op==='read'&&task?.state!=='blocked';
            add('cpu-memory',receiving?'memory':'cpu',receiving?'cpu':'memory',receiving?'파일 캐시 읽기':op.op==='write'?'파일 캐시 쓰기':'파일 읽기 요청');
        }
        if(['read','write','open','fsync'].includes(op.op)&&!ref?.type?.startsWith('pipe')&&!(op.op==='write'&&[1,2].includes(Number(fd))&&!ref))active.add('memory');
    }
    for(const event of events){
        if(event.type==='page-fault')add('cpu-memory','cpu','memory','페이지 요청');
        if(event.type==='io-request'){add('storage-memory','memory','storage','장치 요청 전달');waiting.add('memory');}
        if(event.type==='io-complete'){
            if(event.frame!==undefined){const write=/^(write|swap-out) /.test(event.message??'');add('storage-memory',write?'memory':'storage',write?'storage':'memory','장치 요청 완료');}
            else active.add('storage');
        }
        if(event.type==='error'){
            error.add(/^EFAULT|^ENOMEM/.test(event.message??'')||op?.op==='mem'?'memory':['send','receive','lock','request','sem_wait'].includes(op?.op)?'communication':['open','read','write','fsync'].includes(op?.op)?'storage':'cpu');
        }
    }
    if(s.io.active){active.add('storage');if(s.io.active.action!=='move')waiting.add('memory');}
    for(const t of s.tasks){if(t.state!=='blocked')continue;const type=t.wait?.type;if(['page','cache','memory','io','fsync'].includes(type))waiting.add(type==='io'?'storage':'memory');if(['pipe','message','lock','resource','semaphore','rwlock'].includes(type))waiting.add('communication');}
    if(s.deadlock?.tasks?.length)error.add('communication');
    const significant=[...events].reverse().find(event=>['error','crash','page-fault','io-complete','block','resource'].includes(event.type));
    const caption=s.deadlock?.tasks?.length?`작업 ${s.deadlock.tasks.map(id=>'T'+id).join(' · ')}이 서로 기다립니다.`:significant?.message??(submitted?'입력한 명령을 준비 큐에 넣었습니다.':instruction?`${task?.name??'작업'} · ${operationName[op?.op]??op?.op}`:s.time===0?'장치를 선택해 내부 흐름을 따라가세요.':s.status==='complete'?'모든 작업이 끝났습니다.':s.io.active?'저장장치가 요청을 처리하고 있습니다.':'다음 작업을 기다립니다.');
    return {active:[...active],waiting:[...waiting],error:[...error],flows,caption,instruction};
}

const advanced=mode=>mode==='advanced';
const detailLink=(label='후보·지표 보기')=>command('view-level',label,'data-level="advanced"');
const tickDecision=(s,domain,predicate=()=>true)=>[...(s.decisions??[])].reverse().find(entry=>entry.domain===domain&&predicate(entry));
const taskName=(s,id)=>s.tasks.find(task=>task.id===id)?.name??`T${id}`;
const taskColor=id=>`osv-color-${((Number(id)||1)-1)%8}`;
const flowSteps=steps=>`<ol class="osv-learning-flow">${steps.map(([label,value,detail='',state=''])=>`<li class="${state}"><small>${esc(label)}</small><b>${value}</b>${detail?`<span>${esc(detail)}</span>`:''}</li>`).join('')}</ol>`;

export function renderSystem(view,{branch='a',mode='basic'}={}){
    const s=view.state,more=advanced(mode),decision=tickDecision(s,'scheduler')??tickDecision(s,'memory')??tickDecision(s,'disk')??tickDecision(s,'banker')??tickDecision(s,'allocation');
    const cards=[['cpu',view.config.scheduler,`${s.tasks.filter(task=>task.state==='ready').length}개 작업이 차례를 기다림`,`${s.metrics.switches}회 문맥 교환`],['memory',view.config.replacement,`${s.metrics.pageFaults}회 페이지가 없어 준비함`,`${s.metrics.pageHits}회 적중`],['allocation',view.config.allocation,`${s.holes.filter(hole=>hole.free).length}개 빈 영역`,`${s.holes.filter(hole=>hole.free).reduce((n,hole)=>n+hole.size,0)}셀 가용`],['storage',view.config.disk,`${s.io.queue.length}개 요청이 대기`,`${s.metrics.headDistance}트랙 이동`],['file-allocation',({CONTIGUOUS:'연속',LINKED:'연결',INDEXED:'인덱스'})[view.config.fileAllocation],`${s.fs.used.filter(Boolean).length}개 블록 사용`,'논리 블록 → 물리 블록'],['communication',deadlockLabel(deadlockScope(view.definition,s),view.config.deadlock),s.deadlock.tasks.length?`T${s.deadlock.tasks.join(' · T')} 서로 기다림`:'작업 사이의 대기·전달','잠금 · 자원 · 메시지']];
    return `<section class="osv-device-view" data-visual="system" data-algorithm="hub" data-view-level="${more?'advanced':'basic'}" data-tick="${s.time}" data-run="${esc(branch)}">${surface('운영체제 알고리즘',`<div class="os-examples">${cards.map(([id,policy,status,extra])=>device(id,`<small>${esc(policy)}</small><b>${esc(info[id].title)}</b><small>${esc(status)}${more?' · '+esc(extra):''}</small>`,`class="os-example" aria-label="${esc(info[id].title)} 실습"`)).join('')}</div>`)}<div class="osv-flow-caption"><span class="osv-caption-dot"></span><p>${esc(more&&decision?decision.reason:'주제를 선택하면 요청 → 선택 → 결과를 한 틱씩 따라갈 수 있습니다.')}</p><span class="osv-tick-label">${s.time}틱</span></div><div class="osv-related">${device('input','작업 부하')}${device('output','실행 결과')}${command('examples','실습 선택')}</div></section>`;
}

const waitReason=task=>{const wait=task.wait??{},op=task.code?.[task.pc]?.op;return wait.reason??({page:`페이지 p${wait.page??'?'} 준비 대기`,memory:'빈 프레임이 나기를 기다림',cache:`파일 블록${wait.block!==undefined?' B'+wait.block:''} 준비 대기`,io:'입출력 완료 대기',sync:'디스크 기록 완료 대기',fsync:'디스크 기록 완료 대기',timer:`${wait.until??'?'}틱까지 잠시 쉼`,resource:'필요한 자원이 나기를 기다림',lock:`${wait.name??'잠금'} 반환 대기`,semaphore:`${wait.name??'세마포어'} 신호 대기`,rwlock:'읽기·쓰기 차례 대기',pipe:wait.operation==='write'?'파이프에 보낼 공간 대기':'파이프에서 받을 데이터 대기',message:op==='send'?'메시지를 보낼 공간 대기':'받을 메시지 대기'})[wait.type]??'요청 완료 대기';};
function taskToken(task,selected){return button('task',`<span class="osv-task-dot ${taskColor(task.id)}"></span><b>${esc(task.name)}</b><small>T${task.id}</small>${task.state==='blocked'?`<small class="osv-token-reason">${esc(waitReason(task))}</small>`:''}`,`data-id="${task.id}" class="osv-token osv-task-${task.state} ${selected===task.id?'is-selected':''}" title="${esc(stateName[task.state]??task.state)}" aria-label="작업 ${esc(task.name)} 선택"`);}
function taskLane(s,state,label,selected,config){const tasks=state==='ready'&&config?chooseTask(s.tasks,config.scheduler,s.time,config.quantum).candidates.map(candidate=>s.tasks.find(task=>task.id===candidate.id)):s.tasks.filter(task=>task.state===state);return `<div class="osv-task-row"><span>${label}<small>${tasks.length}개</small></span><div class="osv-task-lane">${tasks.map(task=>taskToken(task,selected)).join('')||'<span class="osv-lane-empty">없음</span>'}</div></div>`;}

/** Each timeline entry is an executed interval [time, time + 1); state.time is the selected boundary. */
export function renderCpuTimeline(view,{mode='basic',controls=false}={}){
    const s=view.state,more=advanced(mode),axisEnd=view.timelineBoundary??s.time;
    const axisStart=Math.max(0,axisEnd-(more?72:36));
    const entries=s.timeline.filter(entry=>entry.time>=axisStart&&entry.time<s.time);
    const nav=controls?'<div class="osv-chart-step">'+command('previous','← 이전 틱',`aria-label="시간표에서 이전 틱" ${axisEnd===0?'disabled':''}`)+command('next','다음 틱 →','aria-label="시간표에서 다음 틱"')+'</div>':'';
    if(!entries.length)return `<div class="osv-cpu-timeline" data-timeline-boundary="${s.time}">${nav}${empty(s.time?'이 시간대에 실행한 구간이 없습니다.':'아직 실행한 구간이 없습니다. 한 틱 진행해 보세요.')}</div>`;
    const segments=[];
    for(const entry of entries){const previous=segments.at(-1),isCurrent=entry.time===s.time-1;if(previous&&previous.kind===entry.kind&&previous.task===entry.task&&previous.end===entry.time&&!isCurrent){previous.end++;}else segments.push({...entry,start:entry.time,end:entry.time+1,isCurrent});}
    const label=segment=>segment.kind==='idle'?'유휴':segment.kind==='context'?'문맥 교환':taskName(s,segment.task);
    const kindLabel=segment=>segment.kind==='idle'?'실행할 작업 없이 CPU가 쉼':segment.kind==='context'?`${taskName(s,segment.task)} 실행 준비`:`T${segment.task} 실행`;
    const legendTasks=[...new Set(entries.filter(entry=>!['idle','context'].includes(entry.kind)&&entry.task!==null).map(entry=>entry.task))];
    const legend=legendTasks.map(id=>`<span><i class="${taskColor(id)}"></i>${esc(taskName(s,id))} <small>T${id}</small></span>`).join('')+(entries.some(entry=>entry.kind==='context')?'<span><i class="osv-color-context"></i>문맥 교환 · 실행 준비</span>':'')+(entries.some(entry=>entry.kind==='idle')?'<span><i class="osv-color-idle"></i>유휴 · CPU가 쉼</span>':'');
    const bars=segments.map(segment=>button('timeline-seek',`<i class="osv-duration-bar" aria-hidden="true"></i><span class="osv-timeline-range">${segment.start} → ${segment.end}틱</span><b>${esc(label(segment))}</b><small>${segment.kind==='context'?esc(kindLabel(segment)):segment.kind==='idle'?'쉬는 시간':`T${segment.task} · ${segment.end-segment.start}틱 실행`}</small>${segment.isCurrent?'<span class="osv-timeline-now">직전 구간</span>':''}`,`class="osv-timeline-segment ${['idle','context'].includes(segment.kind)?'osv-color-'+segment.kind:taskColor(segment.task)} ${segment.isCurrent?'is-current':''}" style="grid-column:${segment.start-axisStart+1} / span ${segment.end-segment.start}" data-tick="${segment.end}" data-start="${segment.start}" data-end="${segment.end}" data-kind="${esc(segment.kind)}"${segment.task!==null?` data-task="${segment.task}"`:''} aria-label="${segment.start}틱부터 ${segment.end}틱까지 ${esc(label(segment))} · ${esc(kindLabel(segment))}${segment.isCurrent?' · 현재 경계 바로 앞 구간':''}" title="[${segment.start}, ${segment.end}) · 클릭하여 ${segment.end}틱 경계로 이동"`)).join('');
    return `<div class="osv-cpu-timeline" data-timeline-boundary="${s.time}"><div class="osv-timeline-heading"><b>누가 CPU를 사용했을까?</b>${nav}</div><div class="osv-timeline-legend" aria-label="작업 색상 범례">${legend}</div><div class="osv-timeline-scroll" tabindex="0" aria-label="CPU 시간 배분 · ${axisStart}틱부터 ${axisEnd}틱까지"><div class="osv-timeline-track" style="--osv-ticks:${axisEnd-axisStart};min-width:${(axisEnd-axisStart)*32}px">${bars}</div></div><p class="osv-timeline-help">막대 길이는 실행 시간에 비례합니다. 구간을 누르면 끝 시각으로 이동합니다.${more?' 각 틱 t는 [t, t+1) 실행 구간입니다.':''}</p></div>`;
}
const schedulerRule={FCFS:'먼저 준비한 작업부터',SJF:'가장 짧은 CPU 버스트부터',SRTF:'남은 CPU 버스트가 가장 짧은 작업부터',RR:'차례대로 정해진 시간만큼',PRIORITY:'높은 우선순위부터 · 숫자가 작을수록 높음',PREEMPTIVE:'더 높은 우선순위가 오면 교체 · 작은 숫자 우선',MLQ:'높은 큐부터 · 같은 큐는 준비 순서',MLFQ:'높은 큐부터 · 시간을 다 쓰면 아래 큐로'};
function renderBeginnerScene(scene){
    const token=(item,{source=null,target=null,mark=''}={})=>`<span class="osv-scene-token ${item.task?taskColor(item.task):''} ${item.state?'is-'+esc(item.state):''}"${source?` data-scene-source="${esc(source.from)}" data-scene-token="${esc(source.id)}" data-motion="${esc(source.kind)}" data-from="${esc(source.from)}" data-to="${esc(source.to)}" data-motion-order="${source.order}"`:''}${target?` data-scene-target="${esc(target.to)}" data-scene-final="${esc(target.id)}"`:''}>${mark?`<small class="osv-scene-mark">${esc(mark)}</small>`:''}${item.task?`<small>T${item.task}</small>`:''}<b>${esc(item.label)}</b>${item.detail?`<span>${esc(item.detail)}</span>`:''}</span>`;
    const itemMarkup=(item,group)=>{const source=scene.motions.find(motion=>motion.from===item.id),target=scene.motions.find(motion=>motion.to===item.id),isFrame=group.id==='frame';
        if(group.id==='queue')return token(item,{source,mark:source?'선택 직전 위치':''});
        const before=item.before?token(item.before,{source,mark:'교체 전 · 이동 전'}):'';
        return `<div class="osv-scene-slot ${isFrame?'osv-frame-ghost':''} ${item.state?'is-'+esc(item.state):''}">${isFrame?`<small>고정 프레임 ${scene.frame===null?'선택 대기':'F'+scene.frame}</small>`:''}${before}${token(item,{source:item.before?null:source,target,mark:target?(isFrame?'현재 경계':'이동 후 위치'):source?'이동 전':''})}</div>`;
    };
    const label=scene.device==='cpu'?'준비 → 선택 → 실행':'페이지 요청 → 프레임 선택 → 접근',time=scene.start===null?`${scene.time}틱 · 시작 전`:`${scene.start} → ${scene.end}틱`;
    return `<section class="osv-motion-scene" data-beginner-scene="${scene.device}" data-scene-key="${esc(scene.key)}" data-scene-type="${esc(scene.type)}" data-scene-time="${scene.time}"><div class="osv-scene-head"><h3>${label}</h3><span class="osv-scene-tick">${time}</span>${command('replay-scene','장면 다시 보기','aria-label="시간을 진행하지 않고 이 구간 장면 다시 보기"')}</div><p class="osv-scene-reason"><b>왜 이렇게 됐을까?</b><span>${esc(scene.reason)}</span></p><div class="osv-scene-board">${scene.zones.map(group=>`<div class="osv-scene-zone" data-scene-zone="${esc(group.id)}"><h4 class="osv-scene-zone-title"><b>${esc(group.label)}</b></h4>${group.id==='queue'?`<div class="osv-scene-tokens">${group.items.map(item=>itemMarkup(item,group)).join('')||empty(group.empty)}</div>`:group.items.map(item=>itemMarkup(item,group)).join('')||empty(group.empty)}${group.status?`<p class="osv-scene-status">${esc(group.status)}</p>`:''}</div>`).join('')}</div></section>`;
}
function renderCpu(view,{selected,mode}){
    const s=view.state,more=advanced(mode),actual=s.tasks.find(task=>task.id===s.current),task=selectedTask(view,selected),decision=tickDecision(s,'scheduler'),last=s.timeline.at(-1),interval=last?.time===s.time-1?last:null,ran=interval?.task?s.tasks.find(task=>task.id===interval.task):null;
    const criterion=['SJF','SRTF'].includes(view.config.scheduler)?'남은 버스트':['PRIORITY','PREEMPTIVE'].includes(view.config.scheduler)?'우선순위':['MLQ','MLFQ'].includes(view.config.scheduler)?'큐 레벨':'준비 순서';
    const candidates=(decision?.candidates??[]).map((candidate,index)=>{const value=criterion==='남은 버스트'?candidate.remaining:criterion==='우선순위'?candidate.priority:criterion==='큐 레벨'?candidate.queue:candidate.order;return inspect('task',candidate.id,`<small>${index+1}순위 · T${candidate.id}</small><b>${esc(taskName(s,candidate.id))}</b><span>${criterion} ${criterion==='우선순위'&&view.config.aging?esc(s.tasks.find(t=>t.id===candidate.id)?.priority)+' → ':''}${esc(value)}</span><small>${candidate.id===decision.selected?'선택':'준비 큐 유지'}</small>`,`class="osv-request ${candidate.id===decision.selected?'is-active':''}"`);}).join('');
    const ready=s.tasks.filter(task=>task.state==='ready').length,selectedName=decision?taskName(s,decision.selected):actual?actual.name:'새 선택 없음';
    const result=!interval?'아직 실행 전':interval.kind==='context'?'문맥 교환':interval.kind==='idle'?'CPU가 쉼':`${ran?.name??'작업'} 실행`;
    const resultDetail=!interval?'한 틱 진행해 보세요.':interval.kind==='context'?`${ran?.name??'다음 작업'} 실행 준비`:interval.kind==='idle'?'준비 작업이 없어 기다림':`현재 ${stateName[ran?.state]??ran?.state??'알 수 없음'} 상태`;
    const flow=flowSteps([['준비',decision?`${decision.candidates.length}개 후보`:ready?`${ready}개 대기`:'준비 큐 비어 있음',decision?'이번 구간 시작에서 비교':'현재 경계의 준비 큐'],['선택',esc(selectedName),decision?schedulerRule[view.config.scheduler]:actual?'새 선택 없이 현재 작업 계속':'다음 선택을 기다림',decision?'is-active':''],[interval?`${interval.time} → ${interval.time+1}틱`:'실행',esc(result),resultDetail,interval?.kind==='context'?'is-waiting':'is-active']]);
    const boundary=actual?`T${actual.id} · ${actual.name}${['RR','MLFQ'].includes(view.config.scheduler)?` · 배정 시간 ${Math.max(0,actual.budget)}틱 남음`:` · 남은 CPU 버스트 ${actual.remaining}틱`}`:`CPU 배정 없음${ran&&interval.kind!=='context'?' · '+ran.name+' '+(stateName[ran.state]??ran.state):''}`;
    const queues=taskLane(s,'ready','준비',selected,view.config)+(more||s.tasks.some(task=>task.state==='blocked')?taskLane(s,'blocked','대기',selected):'')+(more||s.tasks.some(task=>task.state==='stopped')?taskLane(s,'stopped','중지',selected):'');
    const details=more?surface('이번 선택의 후보 순위',`<p class="osv-caption">${esc(decision?.reason??'이 구간에는 새로운 작업 선택이 없었습니다.')}</p><div class="osv-request-lane">${candidates||empty('새 선택이 생긴 구간에서 후보 순위를 확인할 수 있습니다.')}</div>`,command('tool','판정 상세','data-tool="decisions"'))+(task?surface(`${task.name} · 스케줄링 지표`,`<div class="osv-resource-cards"><div class="osv-resource-card"><small>준비 큐 대기</small><b>${task.readyTime}틱</b></div><div class="osv-resource-card"><small>최초 반응</small><b>${task.response===null?'미배정':task.response+'틱'}</b></div><div class="osv-resource-card"><small>CPU 실행 · 커널 포함</small><b>${task.cpuTime}틱</b></div><div class="osv-resource-card"><small>완료 경계</small><b>${task.finishedAt===null?'미확정':task.finishedAt+'틱'}</b></div><div class="osv-resource-card"><small>문맥 교환</small><b>${s.metrics.switches}회 · ${s.metrics.contextTicks}틱</b></div></div>`,inspectCommand('task',task.id,'작업 상세')):''):'';
    return `<div class="osv-device-view" data-visual="cpu" data-algorithm="scheduler" data-view-level="${more?'advanced':'basic'}">${more?surface('준비 → 선택 → 실행',flow,`<span class="osv-policy-badge">${esc(view.config.scheduler)}</span>`):renderBeginnerScene(cpuScene(view))}<div class="osv-detail-grid">${surface('준비·대기 큐',queues+`<p class="osv-caption">준비 큐는 왼쪽 작업부터 다음 선택에서 우선합니다.</p>`)}${surface('CPU 시간 배분',`<div class="osv-boundary-state"><small>현재 ${s.time}틱 경계</small><b>${esc(boundary)}</b></div>${view.config.scheduler==='PREEMPTIVE'&&view.config.aging&&!s.priorityAgingRule?'<p class="osv-caption">이전 버전에서 기록한 우선순위 판정 · 새 실행에서 대기 보정을 적용합니다.</p>':''}${renderCpuTimeline(view,{mode,controls:true})}`)}</div>${details}<div class="osv-related">${more?'':detailLink()}${device('memory','페이지 교체 →')}${device('communication','동기화·교착상태 →')}${device('input','작업 부하 →')}</div></div>`;
}

function frameButton(frame,changed=new Set()){
    const label=frame.kind==='anon'?`P${frame.pid} · p${frame.page}`:frame.kind==='cache'?`파일 B${frame.block}`:frame.kind==='kernel'?'커널':frame.kind==='shared'?'공유':'비어 있음';
    return inspect('frame',frame.index,`<small>F${frame.index}</small><b>${esc(label)}</b><span>${frame.busy?'입출력':frame.pinned?'고정':frame.dirty?'변경됨':frame.kind?'상주':'빈 공간'}</span>`,`class="osv-frame ${frame.kind?'is-'+frame.kind:'is-empty'} ${changed.has(frame.index)?'is-active':''} ${frame.busy?'is-waiting':''}" aria-label="프레임 ${frame.index} 자세히"`);
}
function renderAllocation(view,{mode}){
    const s=view.state,more=advanced(mode),decision=tickDecision(s,'allocation',entry=>entry.candidates),event=instructionOf(view),request=event?.operation?.op==='alloc'?event:null,requestTask=s.tasks.find(task=>task.id===request?.task),size=request?resolved(requestTask,request.operation.size):null;
    if(view.config.memoryMode!=='contiguous')return `<div class="osv-device-view" data-visual="allocation" data-algorithm="allocation" data-view-level="${more?'advanced':'basic'}">${surface('연속 공간 할당',empty('First·Next·Best·Worst Fit은 연속 공간 요청을 비교합니다.')+command('open-example','같은 요청으로 할당 실습 열기','data-id="l24"'))}</div>`;
    const candidates=(decision?.candidates??[]).map(candidate=>`<div class="osv-resource-card ${candidate.fits?'is-active':''}"><small>시작 ${candidate.start}</small><b>${candidate.size}셀</b><small>${candidate.fits?'요청 수용 가능':'요청보다 작음'}</small></div>`).join(''),failure=request&&s.events.find(entry=>entry.type==='error'&&entry.task===request.task),failed=Boolean(failure),release=event?.operation?.op==='free'?event:null,releasingTask=s.tasks.find(task=>task.id===release?.task),rule={FIRST:'처음 만난 충분한 빈 영역',NEXT:'지난 위치부터 충분한 빈 영역',BEST:'들어갈 수 있는 가장 작은 빈 영역',WORST:'들어갈 수 있는 가장 큰 빈 영역'}[view.config.allocation];
    const flow=flowSteps([['요청',request?`${esc(size)}셀`:release?'영역 반환':'새 할당 요청 없음',request?taskName(s,request.task):release?`${taskName(s,release.task)} · 시작 ${resolved(releasingTask,release.operation.address)}`:'할당 요청 때만 선택'],['탐색',esc(release?'사용한 영역을 빈 공간으로 반환':rule),decision?`${decision.candidates.filter(candidate=>candidate.fits).length}개 영역이 충분함`:'현재 빈 영역을 확인하세요.',decision?'is-active':''],['결과',request?(failed?(failure.message?.includes('ENOMEM_CONTIGUOUS')?'연속 공간 부족':'할당 실패'):`${esc(requestTask.locals.last)}부터 배치`):release?'반환 요청 처리':'현재 배치',request?(failed?(failure.message?.includes('ENOMEM_CONTIGUOUS')?'총량보다 이어진 빈 공간이 중요함':failure.message):'요청한 셀을 작업이 소유'):release?'이어진 빈 영역은 하나로 합침':'아래 그림이 현재 상태',failed?'is-waiting':'']]);
    return `<div class="osv-device-view" data-visual="allocation" data-algorithm="allocation" data-view-level="${more?'advanced':'basic'}">${surface('요청 → 빈 영역 선택 → 배치',flow,`<span class="osv-policy-badge">${esc(view.config.allocation)} Fit</span>`)}${surface('빈 영역 탐색',`<div class="osv-contiguous">${s.holes.map(hole=>`<div class="${hole.free?'is-empty':''}" style="flex-grow:${hole.size}" title="${hole.start}~${hole.start+hole.size-1} · ${hole.free?'빈 공간':'작업 '+esc(hole.owner)}"><small>${hole.start}</small><b>${hole.size}셀</b><span>${hole.free?'빈 공간':hole.owner==='reserved'?'예약':'T'+esc(hole.owner)}</span></div>`).join('')}</div><div class="osv-memory-key"><span>${s.holes.filter(hole=>hole.free).reduce((n,hole)=>n+hole.size,0)}개 빈 셀 · ${s.holes.filter(hole=>hole.free).length}개 빈 영역</span>${more?`<span>다음 탐색 위치 ${s.nextFit}</span>`:''}</div>`)}${more?surface('이번 요청의 후보',`<p class="osv-caption">${esc(decision?.reason??'이 구간에는 새로운 할당 선택이 없습니다.')}</p><div class="osv-resource-cards">${candidates||empty('할당 요청이 있는 구간에서 후보를 확인하세요.')}</div>`,command('tool','탐색 상세','data-tool="decisions"')):''}<div class="osv-related">${more?'':detailLink('빈 영역 비교 자세히')}${device('memory','페이지 교체 실습 →')}${device('input','요청 프로그램 →')}</div></div>`;
}
const replacementRule={FIFO:'가장 먼저 반입한 프레임',LRU:'가장 오랫동안 접근하지 않은 프레임',LFU:'접근 횟수가 가장 적은 프레임',CLOCK:'참조 비트가 0인 프레임 · 1은 0으로 바꾸고 다음 후보',OPT:'앞으로 참조하지 않거나 가장 나중에 참조할 프레임'};
const pageKeyLabel=(key,pid)=>{const anonymous=/^([1-9]\d*):(\d+)$/.exec(String(key??'')),file=/^file:(\d+)$/.exec(String(key??''));return anonymous?`${Number(anonymous[1])===pid?'':'P'+anonymous[1]+' · '}p${anonymous[2]}`:file?`파일 B${file[1]}`:'기존 내용';};
const replacementScore=(candidate,policy,index)=>policy==='CLOCK'?`시계 바늘 방문 ${index+1}번째`:policy==='OPT'?(candidate.value==='미래 참조 없음'?'미래 참조 없음':Number.isInteger(candidate.value)&&candidate.value<=0?`앞으로 ${1-candidate.value}번째 참조`:'미래 참조 위치 비교'):`${{FIFO:'반입 순서',LRU:'마지막 접근 순서',LFU:'참조 횟수'}[policy]??'비교값'} ${candidate.value??'—'}`;
function renderMemory(view,{selected,mode}){
    const more=advanced(mode);
    if(view.config.memoryMode==='contiguous')return `<div class="osv-device-view" data-visual="memory" data-algorithm="replacement" data-view-level="${more?'advanced':'basic'}">${surface('페이지 교체',empty('현재 작업 부하는 연속 공간 할당 프로필입니다.')+command('open-example','같은 참조열로 페이지 교체 실습 열기','data-id="l08"')+device('allocation','현재 연속 할당 보기'))}</div>`;
    const s=view.state,task=selectedTask(view,selected),event=instructionOf(view),requestTask=s.tasks.find(entry=>entry.id===event?.task),access=tickDecision(s,'memory',entry=>entry.address!==undefined&&entry.frame!==undefined),zeroFill=tickDecision(s,'memory',entry=>entry.zeroFill),choice=tickDecision(s,'memory',entry=>entry.candidates),fault=s.events.find(entry=>entry.type==='page-fault'),op=event?.operation,rawAddress=op?.op==='mem'?resolved(requestTask,op.address):null,page=access?.page??fault?.page??(Number.isInteger(rawAddress)?Math.floor(rawAddress/view.config.pageSize):null),victim=choice?.candidates.find(entry=>entry.action?.includes('교체 선택')),map=page!==null?s.groups[requestTask?.pid]?.pages[page]:null,frame=access?.frame??zeroFill?.frame??map?.frame,changed=new Set((s.change?.rows??[]).filter(row=>row.object.startsWith('프레임 ')).map(row=>Number(row.object.slice(4))));
    const swapRequest=[s.io.active,...s.io.queue].find(entry=>entry&&['swap-in','swap-out'].includes(entry.kind)&&entry.task===requestTask?.id),completion=s.events.find(entry=>entry.type==='io-complete'&&entry.frame!==undefined),memoryError=s.events.find(entry=>entry.type==='error'&&/\b(?:EFAULT|ENOMEM)[A-Z_]*\b/.test(entry.message??''));
    const result=memoryError?'접근할 수 없음':access?(zeroFill?'새 페이지 준비 후 접근 완료':'상주 페이지 접근 완료'):swapRequest?(swapRequest.kind==='swap-in'?'디스크에서 반입 중':'바뀐 페이지를 디스크에 보관 중'):requestTask?.state==='blocked'&&['page','memory'].includes(requestTask.wait?.type)?'프레임 준비 대기':completion?'입출력 완료':'새 페이지 참조 없음';
    const action=memoryError?'보호·용량 확인':victim?`F${victim.frame} · ${pageKeyLabel(victim.key,requestTask?.pid)} → ${page!==null?'p'+page:'요청 페이지'}`:zeroFill?`F${zeroFill.frame} · 빈 자리 → p${zeroFill.page}`:access?`F${access.frame}에서 ${access.write?'쓰기':'읽기'}`:swapRequest?`F${swapRequest.frame} 입출력`:page!==null?'사용할 프레임 확인':'현재 프레임 유지';
    const flow=flowSteps([['요청 페이지',page!==null?`p${page}`:'참조 대기',page!==null?`${requestTask?.name??'작업'}${rawAddress!==null?' · 주소 '+rawAddress:''}`:'mem 명령 때 페이지를 찾음'],['프레임 선택',esc(action),victim?`교체 기준: ${replacementRule[view.config.replacement]}`:zeroFill?'0으로 채움 · 디스크 읽기 없음':access?'이미 준비된 프레임 사용':'고정·입출력 중 프레임은 제외',choice||access?'is-active':''],['결과',esc(result),access?`F${access.frame} · 값 ${short(access.value,18)}`:swapRequest?'완료될 때까지 작업이 기다림':memoryError?memoryError.message:'아래는 현재 경계의 프레임 상태',swapRequest||memoryError?'is-waiting':access?'is-active':'']]);
    const candidates=(choice?.candidates??[]).map((candidate,index)=>inspect('frame',candidate.frame,`<small>F${candidate.frame}</small><b>${esc(candidate.action)}</b><span>${esc(replacementScore(candidate,view.config.replacement,index))}</span>`,`class="osv-request ${candidate.action?.includes('교체 선택')?'is-active':''}"`)).join('');
    const mappings=more&&task?Object.entries(s.groups[task.pid]?.pages??{}).map(([number,entry])=>`<tr><th>p${esc(number)}</th><td>${entry.frame===null?'상주하지 않음':'F'+entry.frame}</td><td>${entry.swap===null?'없음':'S'+entry.swap}</td></tr>`).join(''):'';
    return `<div class="osv-device-view" data-visual="memory" data-algorithm="replacement" data-view-level="${more?'advanced':'basic'}">${more?surface('페이지 요청 → 프레임 선택 → 접근',flow,`<span class="osv-policy-badge">${esc(view.config.replacement)}</span>`):renderBeginnerScene(memoryScene(view))}${surface('현재 보유 프레임',`<div class="osv-memory-grid">${s.frames.filter(entry=>!entry.pinned).map(entry=>frameButton(entry,new Set([...changed,...(frame!==null&&frame!==undefined?[frame]:[])]))).join('')}</div><div class="osv-memory-key"><span>p = 작업의 페이지 · F = 메모리의 자리</span><span>페이지 폴트 ${s.metrics.pageFaults}회 · 적중 ${s.metrics.pageHits}회</span></div>${requestTask&&!live(requestTask)&&access?'<p class="osv-caption">접근 후 작업이 종료되어 사용한 프레임을 반납했습니다.</p>':''}`)}${more?`<div class="osv-detail-grid">${surface('이번 교체 판단',`<p class="osv-caption">${esc(choice?.reason??'이 구간에는 교체 후보를 비교하지 않았습니다.')}${choice?' · '+esc(replacementRule[view.config.replacement])+' 선택':''}</p><div class="osv-request-lane">${candidates||empty('새 교체 선택이 있는 구간에서 후보를 확인하세요.')}</div>`,command('tool','판정 상세','data-tool="decisions"'))}${surface(`${task?.name??'작업'} · 페이지 위치`,`<table class="osv-detail-table"><thead><tr><th>페이지</th><th>메모리</th><th>디스크 스왑</th></tr></thead><tbody>${mappings||'<tr><td colspan="3">아직 참조한 페이지가 없습니다.</td></tr>'}</tbody></table><p class="osv-caption">스왑 슬롯 ${s.swap.filter(Boolean).length} / ${s.swap.length} 사용 · 접근 후 종료한 작업의 프레임은 반납됩니다.</p>`)}</div>`:''}<div class="osv-related">${more?'':detailLink('교체 후보·페이지 표 보기')}${command('memory-probe','페이지 참조 추가')}${task?inspectCommand('task',task.id,'참조 프로그램'):''}${device('allocation','연속 공간 할당 →')}</div></div>`;
}

function requestChip(request){const kind={'read':'읽기','write':'쓰기','swap-in':'스왑 반입','swap-out':'스왑 내보내기','trace':'트랙 요청',device:'장치 요청',move:'헤드 이동'}[request.kind]??request.kind;return inspect('request',request.id??'active',`<small>#${request.id??'—'}</small><b>${esc(kind)}</b><span>${request.block!==undefined?'B'+request.block+' · ':''}${request.track??request.target} 트랙</span>`,`class="osv-request"`);}
function renderStorage(view,{mode}){
    const s=view.state,more=advanced(mode),io=s.io,active=io.active,extent=Math.max(1,view.config.tracks-1),decision=tickDecision(s,'disk'),complete=s.events.find(event=>event.type==='io-complete'),chosen=decision?.candidates.find(candidate=>candidate.id===(active?.id??complete?.request)),rule={FCFS:'먼저 도착한 요청부터',SSTF:'헤드에서 가장 가까운 요청부터',SCAN:'한 방향으로 끝까지 이동',CSCAN:'한 방향으로 처리한 뒤 반대편 끝으로',LOOK:'한 방향의 마지막 요청까지',CLOOK:'마지막 요청에서 반대편 첫 요청으로'}[view.config.disk];
    const flow=flowSteps([['대기 요청',`${io.queue.length}개`,decision?`${decision.candidates.length}개 요청에서 이번에 비교`:'현재 경계에서 기다리는 요청'],['선택 기준',esc(view.config.device==='hdd'?rule:'먼저 도착한 요청부터'),decision?`시작 헤드 ${decision.head} → 목표 ${decision.target}`:active?'새 선택 없이 처리 계속':'이 구간에 새 선택 없음',decision?'is-active':''],['처리 결과',active?(active.kind==='move'?'다음 위치로 이동 중':`요청 #${active.id} 처리 중`):complete?`요청 #${complete.request??'이동'} 완료`:'다음 요청 대기',active?`현재 헤드 ${io.head} · ${active.remaining}틱 남음`:view.config.device==='hdd'?`현재 헤드 ${io.head}`:'진행 요청 없음',active?'is-active':'']]);
    const candidates=(decision?.candidates??[]).map(candidate=>`<div class="osv-resource-card ${candidate.id===chosen?.id?'is-active':''}"><small>요청 #${candidate.id}</small><b>트랙 ${candidate.track}</b><small>선택 시작 헤드에서 ${Math.abs(decision.head-candidate.track)}트랙</small></div>`).join('');
    return `<div class="osv-device-view" data-visual="storage" data-algorithm="disk" data-view-level="${more?'advanced':'basic'}">${surface('요청 → 선택 → 헤드 이동',flow,`<span class="osv-policy-badge">${view.config.device==='hdd'?esc(view.config.disk):'FCFS · 고정 지연'}</span>`)}${surface('디스크 요청 선택',`${view.config.device==='hdd'?`<div class="osv-drive-track"><span class="osv-drive-head" style="left:${100*io.head/extent}%"><b>▼</b><small>현재 ${io.head}</small></span>${io.queue.slice(0,20).map(request=>`<i style="left:${100*request.track/extent}%" title="요청 #${request.id}: 트랙 ${request.track}"></i>`).join('')}</div><div class="osv-track-labels"><span>트랙 0</span><span>▼ 헤드 · 막대는 대기 요청</span><span>${extent}</span></div>`:`<p class="osv-caption">현재 장치는 고정된 시간으로 요청을 처리합니다.</p>${command('open-example','헤드 이동 알고리즘 실습 열기','data-id="l27"')}`}<div class="osv-request-flow"><div><small>처리 중</small><div class="osv-request-lane">${active?requestChip(active):empty('없음')}</div></div><div><small>기다리는 요청</small><div class="osv-request-lane">${io.queue.slice(0,12).map(requestChip).join('')||empty('없음')}</div></div></div>`)}${more?surface('이번 선택의 후보',`<p class="osv-caption">${esc(decision?.reason??'이 구간에는 새로운 요청 선택이 없었습니다.')}</p><div class="osv-resource-cards">${candidates||empty('요청을 새로 선택한 구간에서 비교하세요.')}</div><p class="osv-caption">누적 헤드 이동 ${s.metrics.headDistance}트랙 · 이동 방향 ${io.direction===1?'증가':'감소'}</p>`,command('tool','판정 상세','data-tool="decisions"')):''}<div class="osv-related">${more?'':detailLink('요청 후보·이동 지표 보기')}${device('file-allocation','파일 블록 할당 →')}${device('memory','페이지 교체 →')}</div></div>`;
}
function renderFileAllocation(view,{selectedFile,mode}){
    const s=view.state,more=advanced(mode),files=Object.entries(s.fs.paths).filter(([,id])=>s.fs.nodes[id]?.type==='file'),current=s.fs.nodes[selectedFile]??s.fs.nodes[files[0]?.[1]],layout=view.config.fileAllocation;
    const filesMarkup=files.slice(0,32).map(([path,id])=>{const file=s.fs.nodes[id];return inspect('file',id,`${icon('storage')}<span><b>${esc(path.split('/').pop())}</b><small>${file.data.length} B · ${file.blocks.length}개 데이터 블록</small></span>`,`class="osv-file ${current?.id===id?'is-selected':''}" title="${esc(path)}"`);}).join('');
    const mapping=current?`<div class="osv-request-lane">${current.index!==null?button('block',`<small>인덱스 블록</small><b>B${current.index}</b>`,`data-id="${current.index}" class="osv-request"`):''}${current.blocks.map((block,index)=>button('block',`<small>논리 ${index}</small><b>B${block}</b><span>${layout==='CONTIGUOUS'?`시작 + ${index}`:layout==='LINKED'?(index+1<current.blocks.length?'다음 B'+current.blocks[index+1]:'연결 끝'):`인덱스[${index}]`}</span>`,`data-id="${block}" class="osv-request"`)).join('')}</div>`:empty('파일을 추가하거나 파일 할당 실습을 여세요.');
    return `<div class="osv-device-view" data-visual="file-allocation" data-algorithm="file-allocation" data-view-level="${more?'advanced':'basic'}">${surface('파일 선택',`<div class="osv-file-list">${filesMarkup||empty('아직 파일이 없습니다.')}</div>`,command('add-file','파일 추가'))}${surface('논리 블록에서 물리 블록으로',mapping,`<span class="osv-policy-badge">${esc({CONTIGUOUS:'연속',LINKED:'연결',INDEXED:'인덱스'}[layout])} 할당</span>`)}${more?surface('볼륨의 블록 사용',`<div class="osv-block-grid">${s.fs.used.map((owner,index)=>{const cached=s.frames.find(frame=>frame.kind==='cache'&&frame.block===index),busy=s.io.active?.block===index;return button('block',index%16===0?String(index):'',`data-id="${index}" class="${owner?'is-filled':''} ${cached?.dirty?'is-dirty':''} ${busy?'is-active':''} ${current?.blocks.includes(index)||current?.index===index?'is-selected':''}" title="블록 ${index} · ${esc(owner??'빈 공간')}" aria-label="저장 블록 ${index} 자세히"`);}).join('')}</div><div class="osv-memory-key"><span>${s.fs.used.filter(Boolean).length} / ${s.fs.used.length} 블록 사용</span><span>파일 배치와 디스크 요청 순서는 별도 정책</span></div>`):''}<div class="osv-related">${more?'':detailLink('전체 블록 배치 보기')}${device('storage','디스크 스케줄링 →')}${device('output','파일 내용 확인 →')}</div></div>`;
}

function resourceGraph(s,branch,targets){
    const owners=Object.values(s.locks).map(lock=>lock.owner),tasks=s.tasks.filter(task=>live(task)||s.deadlock.tasks.includes(task.id)||owners.includes(task.id)).slice(0,6),r=s.resources,resources=targets.slice(0,6),width=Math.max(320,Math.max(tasks.length,resources.length)*106+32),x=(index,count)=>(index+1)*width/(count+1),marker=`osv-arrow-${String(branch).replace(/[^a-z0-9]/gi,'')}`;
    let edges='';
    for(let ti=0;ti<tasks.length;ti++)for(let ri=0;ri<resources.length;ri++){
        const task=tasks[ti],res=resources[ri],allocation=res.type==='resource'?r.allocation[task.id]?.[res.index]??0:Number(s.locks[res.name]?.owner===task.id),request=res.type==='resource'?r.requests[task.id]?.[res.index]??0:Number(task.wait?.type==='lock'&&task.wait.name===res.name),tx=x(ti,tasks.length),rx=x(ri,resources.length),cycle=s.deadlock.tasks.includes(task.id);
        if(allocation)edges+=`<path class="osv-graph-edge ${cycle?'is-error':''}" d="M${rx} 160 L${tx} 62" marker-end="url(#${marker})"><title>${esc(res.name)} → T${task.id} · ${allocation}개 소유</title></path>`;
        if(request)edges+=`<path class="osv-graph-edge is-request ${cycle?'is-error':''}" d="M${tx+7} 62 L${rx+7} 160" marker-end="url(#${marker})"><title>T${task.id} → ${esc(res.name)} · ${request}개 요청</title></path>`;
    }
    return `<svg class="osv-resource-graph" viewBox="0 0 ${width} 222" role="img" aria-label="${s.deadlock.tasks.length?'교착상태: ':''}실선은 자원에서 소유 작업으로, 점선은 작업에서 요청 자원으로 향합니다."><defs><marker id="${marker}" markerWidth="7" markerHeight="7" refX="6" refY="3" orient="auto"><path d="M0 0 L6 3 L0 6z" fill="context-stroke"/></marker></defs>${edges}${tasks.map((task,index)=>`<g class="osv-graph-task ${s.deadlock.tasks.includes(task.id)?'is-error':''}"><circle cx="${x(index,tasks.length)}" cy="40" r="22"/><text x="${x(index,tasks.length)}" y="45" text-anchor="middle">T${task.id}</text></g>`).join('')}${resources.map((resource,index)=>`<g class="osv-graph-resource"><rect x="${x(index,resources.length)-24}" y="162" width="48" height="38" rx="6"/><text x="${x(index,resources.length)}" y="185" text-anchor="middle">${esc(resource.name.slice(0,7))}</text></g>`).join('')}</svg>`;
}
function pipeMarkup(s,name,pipe,mode){
    const readers=[],writers=[];for(const task of s.tasks.filter(live)){const fds=Object.values(s.groups[task.pid]?.fds??{});if(fds.some(fd=>fd.id===name&&fd.type==='pipe-read'))readers.push(task.id);if(fds.some(fd=>fd.id===name&&fd.type==='pipe-write'))writers.push(task.id);}
    return inspect('pipe',name,`<span class="osv-pipe-title"><b>${esc(name)}</b><small>${pipe.data.length} / ${pipe.capacity} B</small></span><span class="osv-pipe-line"><span>${writers.map(id=>'T'+id).join(' · ')||'닫힘'}</span><i>→</i><span class="osv-bytes">${Array.from({length:Math.min(advanced(mode)?16:8,pipe.capacity)},(_,index)=>`<i class="${index<pipe.data.length?'is-filled':''}" title="${index<pipe.data.length?'바이트 '+pipe.data[index]:'빈 공간'}">${index<pipe.data.length?esc(String.fromCharCode(pipe.data[index]).replace(/[\x00-\x1f]/g,'·')):''}</i>`).join('')}</span><i>→</i><span>${readers.map(id=>'T'+id).join(' · ')||'닫힘'}</span></span>`,`class="osv-pipe"`);
}
function renderCommunication(view,{branch,selected,mode}){
    const s=view.state,r=s.resources,more=advanced(mode),definition=view.definition??{},dead=s.deadlock.tasks.length,locks=Object.entries(s.locks),semaphores=Object.entries(s.semaphores),readers=Object.entries(s.rw),pipes=Object.entries(s.pipes),messages=Object.entries(s.mailboxes),codes=[...s.tasks.flatMap(task=>task.code),...Object.values(definition.programs??{}).flat()],uses=ops=>codes.some(op=>ops.includes(op.op));
    const generic=r.names.map((name,index)=>({name,index,type:'resource'})).filter(({name,index})=>Object.hasOwn(definition,'resources')||codes.some(op=>['request','release'].includes(op.op)&&(op.resource===name||(op.vector?.[index]??0)>0))||s.tasks.some(task=>(r.allocation[task.id]?.[index]??0)>0||(r.requests[task.id]?.[index]??0)>0));
    const lockNames=[...new Set([...Object.keys(s.locks),...codes.filter(op=>['lock','unlock'].includes(op.op)).map(op=>String(op.name??'mutex'))])],targets=[...generic,...lockNames.map(name=>({name,type:'lock'}))];
    const sharedNames=new Set([...Object.keys(definition.shared??{}),...codes.filter(op=>['load','store','push_shared','pop_shared'].includes(op.op)).map(op=>op.name),...(definition.checks??[]).filter(check=>check.type==='shared').map(check=>check.name)]),shared=Object.entries(s.shared).filter(([name,value])=>sharedNames.has(name)||name!=='counter'||value!==0);
    const showIpc=pipes.length||messages.length||uses(['pipe','send','receive'])||s.tasks.some(task=>Object.values(s.groups[task.pid]?.fds??{}).some(fd=>fd.type?.startsWith('pipe'))),showSync=locks.length||semaphores.length||readers.length||uses(['lock','unlock','sem_wait','post','rwlock','rwunlock']);
    const resourceCards=generic.map(({name,index})=>inspect('resource',name,`<b>${esc(name)}</b><span class="osv-resource-units">${Array.from({length:Math.min(r.total[index],20)},(_,unit)=>`<i class="${unit<r.available[index]?'is-free':'is-filled'}"></i>`).join('')}</span><small>가용 ${r.available[index]} / ${r.total[index]}</small>`,`class="osv-resource-card"`)).join('');
    const safety=r.safety?`<div class="osv-safe-sequence ${r.safety.safe?'is-safe':'is-waiting'}"><b>${r.safety.safe?'최근 검사 · 안전 순서':'최근 검사 · 불안전'}</b><span>${r.safety.safe?r.safety.sequence.map(index=>'T'+r.safety.taskIds[index]).join(' → '):'안전 순서 없음'}</span></div>`:'';
    const graph=targets.length?surface(generic.length?'자원·잠금 관계':'잠금 관계',resourceGraph(s,branch,targets)+`<div class="osv-graph-key"><span>실선: 자원 → 소유 작업</span><span>점선: 작업 → 요청 자원</span>${dead?`<b class="is-error">T${s.deadlock.tasks.join(' · T')} 교착</b>`:''}</div>${resourceCards?`<div class="osv-resource-cards">${resourceCards}</div>`:''}${more?safety:''}`,`<span class="osv-policy-badge">${esc(deadlockLabel(deadlockScope(definition,s),view.config.deadlock))}</span>`):'';
    const lockCards=locks.map(([name,lock])=>inspect('lock',name,`<span class="osv-lock-icon">${lock.owner?'▣':'◇'}</span><b>${esc(name)}</b><strong>${lock.owner?'T'+lock.owner:'열림'}</strong><small>${lock.ownerDied?'소유자 종료':lock.queue.length?'T'+lock.queue.join(' · T')+' 대기':'대기 없음'}</small>`,`class="osv-lock ${lock.owner?'is-held':''} ${lock.ownerDied?'is-error':''}"`)).join('');
    const semCards=semaphores.map(([name,sem])=>inspect('semaphore',name,`<b>${esc(name)}</b><strong>${sem.value}</strong><small>${sem.queue.length}개 대기</small>`,`class="osv-lock"`)).join('');
    const readerCards=readers.map(([name,lock])=>inspect('rwlock',name,`<b>${esc(name)}</b><strong>${lock.writer?'T'+lock.writer:lock.readers.length+' 독자'}</strong><small>${lock.queue.length}개 대기${lock.poisoned?' · 복구 필요':''}</small>`,`class="osv-lock ${lock.writer?'is-held':''} ${lock.poisoned?'is-error':''}"`)).join('');
    const sharedMarkup=shared.map(([name,value])=>`<div class="osv-register"><small>${esc(name)}</small><b>${esc(short(value,22))}</b><span>공유 메모리</span></div>`).join('');
    const ipc=pipes.map(([name,pipe])=>pipeMarkup(s,name,pipe,mode)).join('')+messages.map(([name,queue])=>inspect('message',name,`<span class="osv-pipe-title"><b>${esc(name)}</b><small>${queue.data.length} / ${queue.capacity}개</small></span><span class="osv-message-slots">${Array.from({length:Math.min(queue.capacity,8)},(_,index)=>queue.data[index]?`<span class="osv-message is-filled"><small>P${queue.data[index].sender}</small><b>${esc(short(queue.data[index].payload,20))}</b>${more?`<i>우선순위 ${esc(queue.data[index].priority)}</i>`:''}</span>`:'<span class="osv-message"></span>').join('')}</span>`,`class="osv-message-queue"`)).join('');
    const primary=[graph,showIpc?surface(pipes.length&&!messages.length?'파이프':messages.length&&!pipes.length?'메시지':'파이프·메시지',ipc||empty('첫 통신 요청 대기')):''].filter(Boolean),secondary=[showSync?surface('동기화',`<div class="osv-lock-grid">${lockCards+semCards+readerCards||empty('첫 동기화 요청 대기')}</div>`):'',shared.length?surface('함께 쓰는 값',`<div class="osv-registers">${sharedMarkup}</div>`,device('memory','메모리 보기')):''].filter(Boolean),row=sections=>sections.length>1?`<div class="osv-detail-grid">${sections.join('')}</div>`:sections.join('');
    const event=instructionOf(view),actor=s.tasks.find(task=>task.id===event?.task),op=event?.operation,syncRequest=op&&(['request','release','lock','unlock','sem_wait','post','rwlock','rwunlock','send','receive','load','store','push_shared','pop_shared'].includes(op.op)||['read','write'].includes(op.op)&&event.descriptor?.type?.startsWith('pipe')),decision=[...s.decisions].reverse().find(entry=>['banker','resource','lock','semaphore','rwlock','message','pipe'].includes(entry.domain)),waiting=s.tasks.filter(task=>task.state==='blocked'&&['resource','lock','semaphore','rwlock','pipe','message'].includes(task.wait?.type)),requestError=s.events.find(entry=>entry.type==='error'&&entry.task===actor?.id),checking=syncRequest&&actor?.state==='running'&&actor.pc===event.pc;
    const flow=flowSteps([['작업의 요청',syncRequest?esc(operationName[op.op]??op.op):'새 동기화 요청 없음',syncRequest?actor?.name??'작업':'현재 소유·대기 관계를 확인'],['규칙 적용',esc(generic.length?({DETECT:'서로 기다리는지 확인',ORDER:'정해진 자원 순서로 요청',BANKER:'모두 끝낼 안전 순서가 있는지 확인'})[view.config.deadlock]:showSync?'동시에 들어갈 수 있는 작업 제한':showIpc?'보낼 공간·받을 데이터 확인':'공유 값의 접근 순서'),decision?'이 구간의 요청을 판정':'소유·대기 상태는 아래 그림',decision?'is-active':''],['결과',dead?`${dead}개 작업이 서로 기다림`:requestError?'요청 오류':actor?.state==='blocked'&&syncRequest?'요청 작업이 기다림':checking?'규칙 검사·재시도 중':syncRequest?'요청 처리 후 진행':`${waiting.length}개 작업 대기`,dead?s.deadlock.tasks.map(id=>taskName(s,id)).join(' · '):requestError?.message??actor?.wait?.reason??(checking?'아직 다음 명령으로 진행하지 않음':'소유 작업이 반환하면 기다리던 작업이 진행'),dead||waiting.length||requestError||checking?'is-waiting':'']]);
    const table=generic.length?`<table class="osv-detail-table"><thead><tr><th>작업</th><th>보유</th><th>현재 요청</th>${view.config.deadlock==='BANKER'?'<th>최대 요구</th>':''}</tr></thead><tbody>${s.tasks.filter(live).map(task=>`<tr><th>${esc(task.name)}</th><td>${esc((r.allocation[task.id]??[]).join(' · '))}</td><td>${esc((r.requests[task.id]??[]).join(' · '))}</td>${view.config.deadlock==='BANKER'?`<td>${esc((r.maximum[task.id]??[]).join(' · '))}</td>`:''}</tr>`).join('')}</tbody></table><p class="osv-caption">자원 순서: ${generic.map(resource=>esc(resource.name)).join(' · ')}</p>`:'';
    return `<div class="osv-device-view" data-visual="communication" data-view-level="${more?'advanced':'basic'}">${surface('요청 → 규칙 → 진행·대기',flow)}${row(primary)}${deadlockScope(definition,s)==='mutex'?resourceComparisonLinks():''}${row(secondary)}${more&&(table||decision)?surface('자원·판정 상세',`${decision?`<p class="osv-caption">${esc(decision.reason)}</p>`:''}${table}`,command('tool','판정 기록','data-tool="decisions"')):''}${!primary.length&&!secondary.length?empty('아직 통신 요청이 없습니다.'):''}<div class="osv-related">${more?'':detailLink('자원·판정 자세히')}${s.tasks.filter(live).slice(0,8).map(task=>taskToken(task,selected)).join('')}${device('cpu','작업 실행 흐름 →')}</div></div>`;
}

function renderInput(view,{selected,mode}){
    const s=view.state,more=advanced(mode);
    const cards=s.tasks.map(task=>`<div class="osv-input-job">${taskToken(task,selected)}<span class="osv-job-state">도착 ${task.arrival}틱 · ${stateName[task.state]??task.state}${more?` · 우선순위 ${task.priority} · 큐 ${task.level}`:''}</span>${inspectCommand('task',task.id,'작업 상세')}</div>`).join('');
    return `<div class="osv-device-view" data-visual="input" data-algorithm="workload" data-view-level="${more?'advanced':'basic'}">${surface('비교할 작업 부하',`<div class="osv-input-jobs">${cards||empty('비교할 작업을 추가하세요.')}</div><div class="osv-input-actions">${command('add-program','작업 추가')}${command('terminal','가상 명령으로 작업 추가')}${command('examples','다른 작업 부하 선택')}</div>`)}<div class="osv-related">${device('cpu','CPU 스케줄링 →')}${device('output','실행 결과 →')}</div></div>`;
}
function renderOutput(view,{mode}){
    const s=view.state,more=advanced(mode),files=Object.entries(s.fs.paths).filter(([,id])=>s.fs.nodes[id]?.type==='file'&&s.fs.nodes[id].data.length);
    return `<div class="osv-device-view" data-visual="output" data-algorithm="results" data-view-level="${more?'advanced':'basic'}"><div class="osv-detail-grid">${surface('프로그램 출력',`<pre class="osv-output-screen">${esc(s.console.slice(-20).join('\n')||'아직 프로그램 출력이 없습니다.')}</pre>`,inspectCommand('output','console','전체 출력'))}${surface('처리 결과',`<div class="osv-resource-cards"><div class="osv-resource-card"><small>전체 경과</small><b>${s.time}틱</b></div><div class="osv-resource-card"><small>완료 작업</small><b>${s.tasks.filter(task=>!live(task)).length} / ${s.tasks.length}</b></div>${more?`<div class="osv-resource-card"><small>페이지 폴트</small><b>${s.metrics.pageFaults}회</b></div><div class="osv-resource-card"><small>헤드 이동</small><b>${s.metrics.headDistance}트랙</b></div>`:''}</div>`)}</div>${files.length?surface('가상 파일 내용 확인',`<div class="osv-file-list">${files.slice(0,16).map(([path,id])=>inspect('file',id,`<b>${esc(path.split('/').pop())}</b><small>${s.fs.nodes[id].data.length} B</small>`,`class="osv-file" title="${esc(path)}"`)).join('')}</div>`):''}<div class="osv-related">${device('cpu','CPU 스케줄링 →')}${device('file-allocation','파일 블록 할당 →')}${command('tool','A/B 지표 비교','data-tool="compare"')}</div></div>`;
}

export function renderDevice(view,id,{branch='a',selected=1,selectedFile=null,mode='basic'}={}){
    const options={branch,selected,selectedFile,mode};
    if(id==='cpu')return renderCpu(view,options);
    if(id==='memory')return renderMemory(view,options);
    if(id==='allocation')return renderAllocation(view,options);
    if(id==='storage')return renderStorage(view,options);
    if(id==='file-allocation')return renderFileAllocation(view,options);
    if(id==='communication')return renderCommunication(view,options);
    if(id==='input')return renderInput(view,options);
    if(id==='output')return renderOutput(view,options);
    return renderSystem(view,options);
}
