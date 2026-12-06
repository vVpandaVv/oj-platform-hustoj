import {remoteJobFinish} from './remote.js?ver=2.0.0-rc.5';
import {operations} from './operations-config.js?ver=2.0.0-rc.5';
import {integer, ipv4} from './model.js?ver=2.0.0-rc.5';
import {capacityStatus} from './capacity.js?ver=2.0.0-rc.5';
export function startLoad(e,n,{target,count=32,size=512,pps=10000,flows=1,dscp=0,port=9000,requireServer=false}={}) {
    ipv4(target);integer(count,1,512);integer(size,64,9000);integer(pps,1,1000000);integer(flows,1,count);integer(dscp,0,63);integer(port,1,65535);
    if(n.type==='hub')throw new Error('허브는 부하 실험을 시작할 관리 CLI가 없습니다.');
    if([...e.jobs.values()].some(j=>j.type==='load'&&j.status==='pending'))throw new Error('가상 부하 실험은 한 번에 하나씩 실행하세요.');
    const j=e.job(n,'load',target,{count,size,pps,flows,dscp,port,requireServer,injected:0,received:[],lastArrival:0,resourceBefore:Object.fromEntries(e.project.nodes.map(n=>[n.id,{...e.rt(n).capacity.drops}]))});
    e.schedule(0,'loadPacket',{job:j.id,index:0});e.say(n,`가상 UDP 부하 실험: ${target}:9000 · ${count}개 · ${size}B · ${pps}pps · ${flows}흐름\n측정 전 ping으로 주소를 확인하면 ARP 대기 큐의 영향을 줄일 수 있습니다.`);return j;
}
export function loadPacket(e,{job,index}) {
    const j=e.jobs.get(job);if(j?.status!=='pending')return;
    const n=e.node(j.node);j.injected++;
    e.transmit(n,e.packet('UDP','',j.dest,{sport:40000+index%j.flows,dport:j.port,size:j.size,dscp:j.dscp,load:{job,index,requireServer:j.requireServer}}),true);
    if(index+1<j.count)e.schedule(Math.max(0,j.start+(index+1)*1000/j.pps-e.now),'loadPacket',{job,index:index+1});
    else e.schedule(30000,'loadFinish',job);
}
export function receiveLoad(e,n,p) {
    if(!p.load)return false;if(p.load.requireServer&&(!operations(n).transport.server||p.dport!==operations(n).transport.port)){e.log(n,'drop',p,'가상 UDP 부하 서버가 꺼져 있습니다.');return true;}
    const j=e.jobs.get(p.load.job);if(j?.type==='load'&&j.status==='pending'&&!j.received.includes(p.load.index)){j.received.push(p.load.index);j.lastArrival=e.now;j.receivers||=[];if(j.receivers.length<20&&!j.receivers.some(r=>r.node===n.id&&r.ip===p.dst))j.receivers.push({node:n.id,ip:p.dst});}
    return true;
}
export function finishLoad(e,id) {
    const j=e.jobs.get(id);if(j?.status!=='pending')return;if(remoteJobFinish(e,j,()=>finishLoad(e,id)))return;
    j.status='complete';j.loss=j.injected-j.received.length;j.elapsed=Math.max(1,j.lastArrival-j.start);
    j.resourceDrops=Object.fromEntries(e.project.nodes.map(n=>{const s=capacityStatus(e,n),before=j.resourceBefore[n.id]||{};return[n.id,Object.fromEntries(Object.entries(s.drops).map(([k,v])=>[k,v-(before[k]||0)]))];}));
    e.say(j.node,`가상 부하 결과: ${j.injected} 전송, ${j.received.length} 도착, ${j.loss} 미도착 (${(j.loss/j.injected*100).toFixed(1)}%)\n도착 관측 구간 ${j.elapsed}ms · ${(j.received.length*j.size*8/(j.elapsed*1000)).toFixed(3)} Mbps\n마지막 전송 뒤 30초 가상 관측 · 미도착은 드롭 또는 관측 시간 초과입니다.\n원인별 카운터: lab cat /state/capacity.json · 실험 결과: lab cat /state/load-tests.json`);
}
export function loadResults(e) { return [...e.jobs.values()].filter(j=>j.type==='load').slice(-5).map(j=>({id:j.id,node:j.node,target:j.dest,receivers:j.receivers||[],status:j.status,sent:j.injected,received:j.received.length,missing:j.status==='complete'?j.loss:null,elapsedMs:j.elapsed||0,resourceDrops:j.resourceDrops||{}})); }
