import {qosBytes} from './qos.js?ver=2.0.0-rc.5';
import {cidr, ipString} from './model.js?ver=2.0.0-rc.5';
import {cidr6} from './ipv6-address.js?ver=2.0.0-rc.5';
import {policyCount} from './capacity-config.js?ver=2.0.0-rc.5';
export const capacityEnabled = n => n.hardware.capacity.enabled;
export function capacityRuntime(e) { return {epoch:e.capacitySerial=(e.capacitySerial||0)+1, free:0, reservations:[], inFlight:0, peakBytes:0, accepted:0, processed:0, waited:0, maxWait:0, tokens:null, tokenAt:0, drops:{buffer:0,sessions:0,newSessions:0,nat:0,neighbors:0,routes:0,safety:0}, macMisses:0}; }
const state = (e,n) => e.rt(n).capacity;
export function capacityDrop(e,n,key,p,detail,port='') { state(e,n).drops[key]++; e.log(n,'drop',p,`용량 한도: ${detail}`,port); return false; }
function expire(map, now) { for(const [key,v] of map) if(v.until<=now) map.delete(key); }
function pruneReservations(s,now) { s.reservations=s.reservations.filter(r=>r.until>now); return s.reservations.reduce((v,r)=>v+r.bytes,0); }
export function reserveBuffer(e,n,start,bytes,p,port,kind) {
    if (!capacityEnabled(n) || start<=e.now) return true;
    const s=state(e,n), used=pruneReservations(s,e.now)+qosBytes(e,n);
    if (used+bytes>n.hardware.capacity.bufferBytes) return capacityDrop(e,n,'buffer',p,`공유 대기 버퍼 초과 (${kind}, ${used}+${bytes}B / ${n.hardware.capacity.bufferBytes}B)`,port);
    if(s.reservations.length>=1024) return capacityDrop(e,n,'safety',p,'장비 대기 기록 안전 한도 1024개',port);
    s.reservations.push({until:start,bytes});s.peakBytes=Math.max(s.peakBytes,used+bytes);return true;
}
export function admitFrame(e,n,data) {
    if(!capacityEnabled(n)) { e.processFrame(data); return; }
    const s=state(e,n),c=n.hardware.capacity,p=data.frame.packet||data.frame,bytes=Math.max(64,p.size||84),start=Math.max(e.now,s.free);
    if(s.inFlight>=1024) {capacityDrop(e,n,'safety',p,'장비 처리 대기 안전 한도 1024개',data.target.port);return;}
    if(!reserveBuffer(e,n,start,bytes,p,data.target.port,'수신'))return;
    const duration=Math.max(bytes*8/(c.mbps*1000),1000/c.pps), finish=start+duration;
    s.free=finish;s.inFlight++;s.accepted++;if(start>e.now){s.waited++;s.maxWait=Math.max(s.maxWait,start-e.now);}
    e.schedule(finish-e.now,'deviceFrame',{...data,capacityEpoch:s.epoch});
}
export function completeFrame(e,data) { const n=e.project.nodes.find(n=>n.id===data.target.node),s=n&&state(e,n);if(!s||data.capacityEpoch!==s.epoch)return;s.inFlight=Math.max(0,s.inFlight-1);s.processed++;e.processFrame(data); }
export function learnMac(e,n,key,value,p,port) {
    const rt=e.rt(n),limit=capacityEnabled(n)?n.hardware.capacity.mac:4096;
    if(!rt.fdb.has(key)&&rt.fdb.size>=limit)expire(rt.fdb,e.now);
    if(!rt.fdb.has(key)&&rt.fdb.size>=limit){state(e,n).macMisses++;e.log(n,'capacity',p,`MAC 학습 한도 ${limit}개: 새 주소 미학습 · unknown unicast flooding 가능`,port);return;}
    rt.fdb.set(key,value);
}
export function learnNeighbor(e,n,map,key,value,p={}) {
    const rt=e.rt(n),limit=capacityEnabled(n)?n.hardware.capacity.neighbors:4096;
    if(!map.has(key)&&rt.arp.size+rt.nd.size>=limit){expire(rt.arp,e.now);expire(rt.nd,e.now);}
    if(!map.has(key)&&rt.arp.size+rt.nd.size>=limit)return capacityDrop(e,n,'neighbors',p,`ARP·IPv6 이웃 테이블 초과 (${limit}개)`,value.port);
    map.set(key,value);return true;
}
const pair = p => { const a=`${p.src}/${p.sport||0}`,b=`${p.dst}/${p.dport||0}`;return `${p.protocol}/${a<b?a+'/'+b:b+'/'+a}`; };
export function admitSession(e,n,p) {
    if(!capacityEnabled(n))return true;
    const rt=e.rt(n),s=state(e,n),c=n.hardware.capacity;expire(rt.conn,e.now);
    const sessions=new Set(); for(const v of rt.conn.values()) sessions.add(v.session);
    const key=pair(p);if(sessions.has(key))return true;
    if(sessions.size>=c.sessions)return capacityDrop(e,n,'sessions',p,`동시 세션 초과 (${c.sessions}개)`);
    s.tokens=s.tokens===null?c.newSessions:Math.min(c.newSessions,s.tokens+(e.now-s.tokenAt)*c.newSessions/1000);s.tokenAt=e.now;
    if(s.tokens<1)return capacityDrop(e,n,'newSessions',p,`신규 세션 할당 속도 초과 (${c.newSessions}/초)`);
    s.tokens--;return true;
}
export const sessionId = pair;
export function selectFib(n,v4,v6) {
    const groups=new Map();
    for(const [family,routes] of [[4,v4],[6,v6]])for(const r of routes){const c=family===4?cidr(r.dest):null,key=`${family}/${c?ipString(c.network)+'/'+c.bits:cidr6(r.dest).dest}`;let g=groups.get(key);if(!g)groups.set(key,g={family,routes:[],rank:999});g.routes.push(r);g.rank=Math.min(g.rank,r.connected?0:r.distance??1);}
    const sorted=[...groups.values()].sort((a,b)=>a.rank-b.rank),limit=capacityEnabled(n)?n.hardware.capacity.routes:sorted.length,chosen=sorted.slice(0,limit);
    return {v4:chosen.filter(g=>g.family===4).flatMap(g=>g.routes),v6:chosen.filter(g=>g.family===6).flatMap(g=>g.routes),candidates:sorted.length,installed:chosen.length,uninstalled:Math.max(0,sorted.length-limit)};
}
export function capacityStatus(e,n) {
    const rt=e.rt(n),s=state(e,n),fib=e.fib(n), active=map=>[...map.values()].filter(v=>v.until>e.now),sessions=new Set(active(rt.conn).map(v=>v.session||v.tuple));
    return {limits:n.hardware.capacity,queueBytes:pruneReservations(s,e.now)+qosBytes(e,n),inFlight:s.inFlight,peakBytes:s.peakBytes,accepted:s.accepted,processed:s.processed,waited:s.waited,maxWaitMs:s.maxWait,mac:active(rt.fdb).length,neighbors:active(rt.arp).length+active(rt.nd).length,routes:fib.installed,uninstalledRoutes:fib.uninstalled,policies:policyCount(n),sessions:sessions.size,nat:rt.nat.filter(v=>v.until>e.now).length,macLearningMisses:s.macMisses,drops:{...s.drops}};
}
