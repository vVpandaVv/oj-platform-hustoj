import {refreshRouting} from './routing.js?ver=2.0.0-rc.5';
import {clone,validateProject} from './model.js?ver=2.0.0-rc.5';
import {Engine} from './engine.js?ver=2.0.0-rc.5';
import {powerStatus} from './operations-network.js?ver=2.0.0-rc.5';
import {switchingStatus} from './switching.js?ver=2.0.0-rc.5';
export function initializeWorkshop(e){e.workshop={checkpoints:new Map(),tape:[],recording:false,replaying:false,base:null,results:[]};for(const f of e.project.lab?.faults||[])e.schedule(f.atMs,'plannedFault',f);}
export function plannedFault(e,f){e.faultState.set(f.kind+'/'+f.target,f.on);e.operationsRevision++;e.switchingCache=null;e.routingStamp='';e.busy.clear();for(const n of e.project.nodes){e.rt(n).arp.clear();e.rt(n).fdb.clear();}refreshRouting(e);e.log(f.kind==='link'?e.project.nodes[0]?.id||f.target:f.target,'fault',{},`${f.kind} ${f.target}: ${f.on?'복구':'중지'}`);}
export function recordAction(e,action){const w=e.workshop;if(!w?.recording||w.replaying)return;if(w.tape.length>=50){w.recording=false;e.say(e.project.nodes[0]?.id,'재현 기록 50회 한도에 도달했습니다.');return;}const item={at:e.now,...clone(action)};if(JSON.stringify([...w.tape,item]).length>200000){w.recording=false;return;}w.tape.push(item);}
export function checkpoint(e,name){const w=e.workshop;if(!/^[A-Za-z][\w-]{0,23}$/.test(name))throw Error('스냅샷 이름은 영문·숫자·하이픈·밑줄 24자입니다.');if(!w.checkpoints.has(name)&&w.checkpoints.size>=8)throw Error('설정 스냅샷은 최대 8개입니다.');const project=e.export(),checkpoints=w.checkpoints;checkpoints.set(name,project);e.load(project);e.workshop.checkpoints=checkpoints;e.workshop.base=e.export();e.workshop.tape=[];e.workshop.recording=true;return '설정 스냅샷 저장·실행 초기화·재현 기록 시작: '+name;}
export function restoreCheckpoint(e,name){const w=e.workshop,project=w.checkpoints.get(name);if(!project)throw Error('설정 스냅샷이 없습니다.');e.load(project);e.workshop.checkpoints=w.checkpoints;return '설정 스냅샷 복원: '+name+' · 실행 상태는 초기화했습니다.';}
export function replay(e){const old=e.workshop;if(!old.base)throw Error('먼저 lab checkpoint 이름으로 기록을 시작하세요.');const tape=clone(old.tape),base=clone(old.base);e.load(base);e.workshop.checkpoints=old.checkpoints;e.workshop.base=base;e.workshop.tape=tape;e.workshop.replaying=true;for(const item of tape)e.schedule(item.at,'replayAction',item);return `결정적 재현 ${tape.length}회 예약 · 같은 seed와 가상 시간 사용`;}
export function replayAction(e,item){if(item.kind==='command'){if(item.console)e.consoles.set(item.node,clone(item.console));e.executeLocal(item.node,item.line);}if(item.kind==='configure')e.configure(item.project);if(item.kind==='fault')plannedFault(e,item.fault);}
export function verifyTask(e,id){
    const task=e.project.lab?.tasks.find(t=>t.id===id);if(!task)throw Error('실습 문제를 선택하세요.');const rows=[];
    for(const c of task.conditions){let actual=false,detail='';if(['ping','http'].includes(c.kind)){const test=new Engine(e.export());test.faultState=new Map(e.faultState);test.operationsRevision++;test.queue.items=test.queue.items.filter(ev=>ev.type!=='plannedFault');test.start(test.node(c.node),c.kind==='http'?'curl':'ping',c.target);test.run();const j=[...test.jobs.values()].find(j=>j.node===c.node&&j.type===(c.kind==='http'?'curl':'ping'));actual=c.kind==='http'?j?.response!==undefined:!!j?.results.length;detail=actual?'실제 모델 통신 성공':'실제 모델 통신 실패';}
        else if(c.kind==='link'){const l=e.project.links.find(l=>l.id===c.node);actual=!!l&&e.linkOperational(l);detail='링크 운용 상태';}
        else if(c.kind==='power'){actual=powerStatus(e,e.node(c.node)).on;detail='장비 전원 상태';}
        else if(c.kind==='stp'){actual=switchingStatus(e,e.node(c.node)).ports.some(p=>p.state==='discarding');detail='STP 차단 포트 존재';}
        else if(c.kind==='sessions'){actual=[...e.rt(c.node).conn.values()].some(v=>v.until>e.now);detail='활성 추적 세션 존재';}
        rows.push({...c,actual,passed:actual===c.expected,detail});
    }const result={id,title:task.title,at:e.now,passed:rows.every(r=>r.passed),rows};e.workshop.results.push(result);e.workshop.results=e.workshop.results.slice(-16);return result;
}
