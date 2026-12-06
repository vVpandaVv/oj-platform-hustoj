import {chooseTask} from './algorithms.js?v=1.1.0-rc.2';

const lastDecision=(s,domain,predicate=()=>true)=>[...(s.decisions??[])].reverse().find(entry=>entry.domain===domain&&predicate(entry));
const lastInstruction=s=>[...(s.events??[])].reverse().find(event=>event.type==='instruction'&&event.time===s.time);
const taskById=(s,id)=>s.tasks.find(task=>task.id===id);
const taskName=(s,id)=>taskById(s,id)?.name??`T${id}`;
const interval=s=>{const entry=s.timeline?.at(-1);return entry?.time===s.time-1?entry:null;};
const node=(id,label,detail='',extra={})=>({id,label,detail,...extra});
const zone=(id,label,items=[],empty='없음',status='')=>({id,label,items,empty,status});
const motion=(id,kind,from,to,token,order=0)=>({id,kind,from,to,token,order});
const waitLabel=task=>task?.wait?.reason??({page:'페이지 준비',memory:'빈 프레임',cache:'파일 블록 준비',io:'입출력 완료',sync:'디스크 기록',timer:'타이머',resource:'자원 반환',lock:'잠금 반환',pipe:'파이프의 데이터·공간',message:'메시지·보낼 공간',semaphore:'세마포어 신호',rwlock:'읽기·쓰기 차례'})[task?.wait?.type]??'요청 완료';
const pageKey=(key,pid)=>{const anonymous=/^([1-9]\d*):(\d+)$/.exec(String(key??'')),file=/^file:(\d+)$/.exec(String(key??''));return anonymous?`${Number(anonymous[1])===pid?'':'P'+anonymous[1]+' · '}p${anonymous[2]}`:file?`파일 B${file[1]}`:'이전 내용';};
const rule={FIFO:'가장 먼저 반입한 프레임',LRU:'가장 오랫동안 접근하지 않은 프레임',LFU:'참조 횟수가 가장 적은 프레임',CLOCK:'시계 바늘이 만난 참조 비트 0인 프레임',OPT:'앞으로 쓰지 않거나 가장 늦게 쓸 프레임'};
const frameDelta=(s,index)=>s.change?.time===s.time?s.change.rows?.find(row=>row.object===`프레임 ${index}`):null;
const frameKey=frame=>frame?.key??(frame?.kind==='anon'?`${frame.pid}:${frame.page}`:frame?.kind==='cache'?`file:${frame.block}`:null);
const usefulKey=key=>typeof key==='string'&&(/^([1-9]\d*):(\d+)$/.test(key)||/^file:(\d+)$/.test(key));
function scene(device,type,s,reason,zones,motions=[],extra={}){
    return {device,type,time:s.time,start:s.time?Math.max(0,s.time-1):null,end:s.time,key:`${device}-${type}-${s.time}-${extra.identity??'none'}`,reason,zones,motions,...extra};
}
function selectedReason(view,decision){
    const candidate=decision.candidates?.find(entry=>entry.id===decision.selected),name=taskName(view.state,decision.selected),policy=view.config.scheduler;
    if(!candidate)return `${name}: 기록된 스케줄러 선택으로 CPU를 배정했습니다.`;
    if(['SJF','SRTF'].includes(policy))return `${name}: 후보 중 ${policy==='SRTF'?'남은 ':''}CPU 버스트 ${candidate.remaining}틱이 가장 짧아 선택했습니다.`;
    if(['PRIORITY','PREEMPTIVE'].includes(policy)){
        const preempt=view.state.events.find(event=>event.type==='preempt'&&event.candidate===candidate.id);
        if(preempt&&preempt.basePriority!==preempt.effectivePriority){
            return `${name}의 대기 보정 ${preempt.basePriority} → ${preempt.effectivePriority}. ${taskName(view.state,preempt.previousTask)}의 ${preempt.previousPriority}보다 작아 CPU를 배정했습니다.`;
        }
        return `${name}: 후보 중 우선순위가 가장 높아 선택했습니다(값 ${candidate.priority}, 작은 숫자 우선).`;
    }
    if(['MLQ','MLFQ'].includes(policy))return `${name}: 가장 높은 큐 ${candidate.queue}의 앞 차례여서 선택했습니다.`;
    if(policy==='RR'){const previous=view.state.change?.rows?.find(row=>row.object==='CPU')?.before?.task,before=view.state.change?.rows?.find(row=>row.object===`작업 T${previous}`)?.before,expired=before?.budget<=0&&view.state.events.some(event=>event.type==='preempt');return expired?`이전 작업의 배정 시간이 끝나 준비 큐의 다음 차례 ${name}에 CPU를 배정했습니다.`:`${name}: 준비 큐의 맨 앞 차례여서 정해진 시간을 배정했습니다.`;}
    return `${name}: 가장 먼저 준비한 후보여서 선택했습니다.`;
}

function continuingReason(view,task){
    const policy=view.config.scheduler,prefix=`${task.name}: 이번 구간 시작에 `;
    if(['FCFS','SJF','PRIORITY'].includes(policy))return prefix+`${policy} 비선점 정책을 적용해 실행 중인 작업을 계속했습니다.`;
    if(['RR','MLFQ'].includes(policy)){const condition=policy==='MLFQ'?'더 높은 큐의 준비 후보가 없고 배정 시간이 남아 있어':'배정 시간이 남아 있어';return prefix+condition+(task.budget===0?' 이번 틱으로 배정 시간을 모두 사용했습니다.':' 이번 배정 시간 안에서 계속 실행했습니다.');}
    if(policy==='SRTF')return prefix+'선택 시점에 남은 CPU 버스트가 더 짧은 준비 작업이 없어 계속 실행했습니다.';
    if(policy==='PREEMPTIVE')return prefix+'선택 시점에 선점할 더 높은 우선순위의 준비 후보가 선택되지 않아 계속 실행했습니다.';
    if(policy==='MLQ')return prefix+'선택 시점에 더 높은 큐의 준비 작업이 없어 현재 큐의 작업을 계속 실행했습니다.';
    return prefix+'새 작업 선택 없이 배정된 작업을 계속 실행했습니다.';
}

/** Pure projection of one recorded CPU interval; no simulated time or state is advanced. */
export function cpuScene(view){
    const s=view.state,entry=interval(s),decision=lastDecision(s,'scheduler'),selected=decision&&taskById(s,decision.selected),validSelection=selected&&entry?.task===selected.id&&['run','context'].includes(entry.kind),ran=entry?.task?taskById(s,entry.task):null,instruction=lastInstruction(s),current=taskById(s,s.current);
    const ordered=validSelection?decision.candidates:chooseTask(s.tasks,view.config.scheduler,s.time,view.config.quantum).candidates;
    const queue=ordered.slice(0,6).map((candidate,index)=>node(`queue-T${candidate.id}`,taskName(s,candidate.id),`${index+1}번째 차례`,{task:candidate.id}));
    let type='ready',reason='아직 실행한 구간이 없으므로 준비 큐에서 다음 선택을 기다립니다.',cpu=node('cpu','아직 배정 전','한 틱 진행하면 선택합니다.'),motions=[];
    if(validSelection){
        type=entry.kind==='context'?'context-dispatch':'dispatch';reason=selectedReason(view,decision);
        if(type==='context-dispatch')reason=reason.replace(/했습니다\.$/,'했으며')+' 이번 구간은 명령 실행 전 작업 전환 준비에 사용합니다.';
        cpu=node('cpu',selected.name,entry.kind==='context'?'작업 전환 준비':`${entry.time} → ${s.time}틱 실행${selected.state==='blocked'?' 후 대기':['exited','reaped'].includes(selected.state)?' 후 종료':''}`,{task:selected.id,state:entry.kind==='context'?'waiting':'active'});
        motions=[motion(`dispatch-T${selected.id}`,'dispatch',`queue-T${selected.id}`,'cpu',node('',selected.name,entry.kind==='context'?'CPU 배정 · 전환 준비':'CPU 배정',{task:selected.id}))];
    }else if(entry?.kind==='context'&&current?.id===entry.task){
        type='context';reason=`${current.name}: 새 작업을 고르지 않고 이전 선택의 작업 전환 준비를 계속합니다.`;cpu=node('cpu',current.name,'작업 전환 준비 계속',{task:current.id,state:'waiting'});
    }else if(entry?.kind==='idle'){
        type='idle';reason='실행 가능한 작업을 배정하지 않아 이번 구간의 CPU는 쉬었습니다.';cpu=node('cpu','유휴','이번 구간에 작업 실행 없음');
    }else if(entry&&ran&&instruction?.task===ran.id){
        type=ran.state==='blocked'?'blocked':['exited','reaped'].includes(ran.state)?'complete':'continue';
        reason=type==='blocked'?`${ran.name}: 명령을 실행한 뒤 ${waitLabel(ran)} 때문에 기다립니다.`:type==='complete'?`${ran.name}: 새 선택 없이 실행하던 작업의 마지막 명령을 마쳤습니다.`:continuingReason(view,ran);
        cpu=node('cpu',ran.name,type==='blocked'?'실행 후 요청 대기':type==='complete'?'실행 후 종료':'선택 유지 · 실행',{task:ran.id,state:type==='blocked'?'waiting':'active'});
    }else if(entry){
        type='boundary';reason='현재 경계의 정지·조작 상태를 보여 주며 새로운 CPU 선택을 재현하지 않습니다.';cpu=current?node('cpu',current.name,'현재 CPU 배정',{task:current.id}):node('cpu','현재 배정 없음','새로운 선택 기록 없음');
    }
    return scene('cpu',type,s,reason,[zone('queue',validSelection?'선택 직전 준비 큐':'현재 준비 큐',queue,'차례를 기다리는 작업 없음'),zone('cpu','이번 구간 CPU',[cpu])],motions,{identity:validSelection?selected.id:ran?.id??current?.id??'none',selected:validSelection?selected.id:null});
}

/** Frames retain their actual fixed identity; outgoing keys come only from a recorded choice or before-delta. */
export function memoryScene(view){
    const s=view.state,instruction=lastInstruction(s),actor=taskById(s,instruction?.task),access=lastDecision(s,'memory',entry=>entry.frame!==undefined&&entry.address!==undefined),zeroFill=lastDecision(s,'memory',entry=>entry.zeroFill),choice=lastDecision(s,'memory',entry=>Array.isArray(entry.candidates)),victim=choice?.candidates.find(entry=>entry.action?.includes('교체 선택')),fault=s.events.find(event=>event.type==='page-fault'),op=instruction?.operation;
    const address=op?.op==='mem'?(typeof op.address==='string'&&op.address.startsWith('$')?actor?.locals[op.address.slice(1)]??0:op.address):null,requestedPage=access?.page??fault?.page??(Number.isInteger(address)?Math.floor(address/view.config.pageSize):null),pending=[s.io.active,...s.io.queue].filter(item=>item&&Number.isInteger(item.frame)),firstPending=pending.find(item=>actor?item.task===actor.id:true),firstComplete=s.events.find(event=>event.type==='io-complete'&&Number.isInteger(event.frame));
    const mappedFrame=requestedPage!==null&&actor?s.groups[actor.pid]?.pages?.[requestedPage]?.frame:null,focusPage=requestedPage!==null||Boolean(choice||access||zeroFill),frameIndex=zeroFill?.frame??access?.frame??victim?.frame??(Number.isInteger(mappedFrame)?mappedFrame:focusPage?undefined:firstComplete?.frame??firstPending?.frame),frame=s.frames.find(item=>item.index===frameIndex),delta=Number.isInteger(frameIndex)?frameDelta(s,frameIndex):null,complete=Number.isInteger(frameIndex)?s.events.find(event=>event.type==='io-complete'&&event.frame===frameIndex):null,request=pending.find(item=>item.frame===frameIndex),swapComplete=Boolean(complete&&/^swap-in /.test(complete.message??'')),evictComplete=Boolean(complete&&/^swap-out /.test(complete.message??'')),readComplete=Boolean(complete&&/^read /.test(complete.message??''));
    const beforeKey=usefulKey(delta?.before?.key)?delta.before.key:usefulKey(victim?.key)?victim.key:null,afterKey=frameKey(frame),page=requestedPage??(swapComplete&&frame?.kind==='anon'?frame.page:null),requestActor=access||zeroFill||victim||op?.op==='mem'?actor:taskById(s,complete?.task??request?.task),pid=requestActor?.pid??frame?.pid;
    const oldLabel=beforeKey?pageKey(beforeKey,pid):'이전 내용',incomingKey=zeroFill&&actor?`${actor.pid}:${zeroFill.page}`:swapComplete||readComplete?(usefulKey(afterKey)?afterKey:beforeKey):(request?.kind==='swap-in'||request?.kind==='read'||victim&&delta?.after?.key!==beforeKey)&&usefulKey(afterKey)?afterKey:null,newLabel=page!==null?`p${page}`:usefulKey(incomingKey)?pageKey(incomingKey,pid):'새 요청 없음';
    const actualRemoval=Boolean(beforeKey&&delta&&delta.before?.key===beforeKey&&delta.after?.key!==beforeKey&&(victim||evictComplete)),actualLoad=Boolean(zeroFill||swapComplete||readComplete),frameId=Number.isInteger(frameIndex)?`frame-${frameIndex}`:'frame-pending',error=s.events.find(event=>event.type==='error'&&/\b(?:EFAULT|ENOMEM)[A-Z_]*\b/.test(event.message??''));
    let type='no-reference',reason=s.time?'이번 구간에는 새 페이지 접근·교체 선택 기록이 없어 현재 프레임 상태를 관찰합니다.':'아직 페이지를 참조하지 않았으므로 한 틱 진행해 요청을 확인하세요.',incoming=node('incoming',newLabel,requestedPage!==null?'이번 구간 요청':'새 페이지 요청 없음'),middle=node(frameId,Number.isInteger(frameIndex)?(usefulKey(afterKey)?pageKey(afterKey,pid):'빈 자리'):'현재 프레임 유지',Number.isInteger(frameIndex)?`F${frameIndex} · 현재 경계`:'새 선택 없음'),outgoing=node('outgoing','교체 없음','현재 내용 유지'),motions=[];
    if(error){type='error';reason=`페이지 접근을 끝내지 못해 프레임을 새로 배치하지 않습니다(${error.message}).`;middle.state='waiting';}
    else if(access){type=zeroFill?(actualRemoval?'replace':'zero-fill'):'resident-access';reason=zeroFill?(actualRemoval?`F${frameIndex}: ${rule[view.config.replacement]}을 골라 기존 내용을 비우고 새 페이지를 0으로 준비했습니다(${oldLabel} → ${newLabel}).`:`${newLabel}: 빈 F${frameIndex}가 있어 교체 없이 0으로 준비했습니다.`):`${newLabel}: 준비된 F${frameIndex}에서 ${access.write?'쓰기':'읽기'}를 마쳐 새 교체를 하지 않았습니다.`;middle.detail=`F${frameIndex} · ${access.write?'쓰기':'읽기'} 완료 · 값 ${String(access.value??0).slice(0,18)}`;}
    else if(victim&&request?.kind==='swap-out'&&!actualRemoval){type='writeback-wait';reason=`F${frameIndex}: ${rule[view.config.replacement]}을 골랐지만 변경 내용을 디스크에 기록해야 하므로 기존 내용을 아직 비우지 않습니다(${oldLabel}).`;middle.detail=`F${frameIndex} · 기록 대기·진행`;middle.state='waiting';outgoing=node('outgoing','디스크 기록 대기·진행','기존 내용은 아직 프레임에 있음',{state:'waiting'});}
    else if(swapComplete||readComplete){type='load-complete';reason=`F${frameIndex}: ${swapComplete?'스왑 페이지':'파일 블록'}의 디스크 읽기가 실제로 끝나 프레임 사용을 준비했습니다.`;middle.detail=`F${frameIndex} · 반입 완료`;}
    else if(evictComplete&&actualRemoval){type='evict-complete';reason=`F${frameIndex}: 디스크 기록이 끝나 기존 내용을 비웠습니다(${oldLabel}).`;}
    else if(victim&&actualRemoval){type='replace-wait';reason=`F${frameIndex}: ${rule[view.config.replacement]}을 골라 기존 내용을 비웠고 새 내용의 준비를 기다립니다(${oldLabel}).`;middle.detail=`F${frameIndex} · 새 내용 준비 대기`;middle.state='waiting';}
    else if(request){type=request.kind==='swap-in'?'swap-in-wait':request.kind==='read'?'read-wait':'writeback-wait';reason=request.kind==='swap-in'||request.kind==='read'?`${newLabel}: 디스크 읽기가 끝나지 않아 F${frameIndex}에서 준비를 기다립니다.`:`F${frameIndex}: 변경 내용을 디스크에 기록하는 중이라 새 페이지를 넣지 않습니다.`;middle.detail=`F${frameIndex} · 입출력 대기·진행`;middle.state='waiting';outgoing=node('outgoing','입출력 완료 대기','이 구간에 반입 완료 기록 없음',{state:'waiting'});}
    else if(victim){type='replace-pending';reason=`F${frameIndex}: ${rule[view.config.replacement]}을 교체 대상으로 골랐지만 이번 구간에는 아직 기존 내용을 비우지 않았습니다.`;middle.detail=`F${frameIndex} · 교체 선택 후 대기`;middle.state='waiting';}
    else if(choice){type='frame-wait';reason='지금 사용할 수 있는 교체 프레임이 없어 입출력 중인 프레임의 준비를 기다립니다.';middle=node(frameId,'사용할 자리 대기','고정·입출력 중 프레임은 제외',{state:'waiting'});}
    else if(op?.op==='mem'){type='page-wait';reason=`${newLabel}: 현재 페이지 접근을 끝내지 못해 준비 상태를 기다립니다.`;middle.state='waiting';}
    if(actualRemoval){middle.before=node('',oldLabel,`F${frameIndex} · 교체 전`,{state:'outgoing'});outgoing=node('outgoing',oldLabel,evictComplete?'디스크 기록 후 비움':'깨끗한 내용 비움 · 디스크 쓰기 없음',{state:'outgoing'});motions.push(motion('evict-page','evict',frameId,'outgoing',node('',oldLabel,`F${frameIndex}에서 비우기`,{state:'outgoing'})));}
    if(actualLoad){const kind=zeroFill?'zero-fill':swapComplete?'swap-in':'load';incoming=node('incoming',newLabel,zeroFill?'새 페이지 · 0으로 준비':'디스크에서 읽은 내용',{state:'incoming'});motions.push(motion('load-page',kind,'incoming',frameId,node('',newLabel,zeroFill?'새 페이지 준비':'반입 완료',{state:'incoming'}),actualRemoval?1:0));if(!usefulKey(afterKey))middle.detail=`F${frameIndex} · 접근 후 종료되어 반납`;}
    if(actualRemoval&&actualLoad)type='replace';
    const transition=actualRemoval?`F${frameIndex} · ${oldLabel} → ${actualLoad?newLabel:usefulKey(afterKey)?pageKey(afterKey,pid):'빈 자리'}`:zeroFill?`F${frameIndex} · 빈 자리 → ${newLabel}`:'',outcome=zeroFill?'새 페이지 준비 후 접근 완료':access?'상주 페이지 접근 완료':type==='load-complete'?'디스크 반입 완료':type==='writeback-wait'?'기록 완료 전 · 기존 내용 유지':type==='swap-in-wait'||type==='read-wait'?'반입 완료 전 · 접근 대기':'';
    return scene('memory',type,s,reason,[zone('incoming',actualLoad&&!zeroFill?'디스크 반입':'요청 페이지',[incoming]),zone('frame',Number.isInteger(frameIndex)?`고정 자리 F${frameIndex} · 이전 → 현재`:'메모리의 자리',[middle],'없음',[transition,outcome].filter(Boolean).join(' · ')),zone('outgoing',actualRemoval?'RAM 밖 · 비운 내용':'교체·입출력 상태',[outgoing])],motions,{identity:Number.isInteger(frameIndex)?`F${frameIndex}-${incomingKey??beforeKey??'none'}`:'none',frame:frameIndex??null,page,beforeKey,afterKey:afterKey??null});
}
