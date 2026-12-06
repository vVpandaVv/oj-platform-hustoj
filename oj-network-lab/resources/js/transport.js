import {ipv6} from './ipv6-address.js?ver=2.0.0-rc.5';
import {operations} from './operations-config.js?ver=2.0.0-rc.5';
import {integer,clone} from './model.js?ver=2.0.0-rc.5';
export function fragments4(e,n,f,p){
    const mtu=f.mtu||1500;if((p.size||84)<=mtu)return [p];
    if(p.df){e.log(n,'drop',p,`IPv4 DF: fragmentation-needed MTU ${mtu}`,f.name);e.icmpError(n,p,`fragmentation-needed MTU ${mtu}`);return [];}
    const total=p.fragment?.total||Math.max(0,(p.size||84)-20),base=p.fragment?.offset||0,length=Math.max(0,(p.size||84)-20),chunk=Math.floor((mtu-20)/8)*8,result=[];
    for(let offset=0;offset<length;offset+=chunk){const bytes=Math.min(chunk,length-offset);result.push({...p,size:bytes+20,fragment:{id:p.fragment?.id||p.id,offset:base+offset,bytes,total,more:base+offset+bytes<total}});}e.log(n,'fragment',p,`IPv4 ${result.length}개 단편 · MTU ${mtu}`,f.name);return result;
}
export function reassemble4(e,n,p){
    if(!p.fragment)return p;const rt=e.rt(n),map=rt.fragments??=new Map();for(const [k,v]of map)if(v.until<=e.now)map.delete(k);const f=p.fragment,key=`${p.src}/${p.dst}/${p.protocol}/${f.id}`;let r=map.get(key);
    if(!r){if(map.size>=32){e.log(n,'drop',p,'재조립 동시 데이터그램 안전 한도');return null;}r={packet:{...p},ranges:[],total:f.total,until:e.now+30000};delete r.packet.fragment;map.set(key,r);}
    if(r.total!==f.total||f.offset<0||f.offset+f.bytes>r.total||r.total>65515){map.delete(key);return null;}
    if(r.ranges.some(a=>a.start===f.offset&&a.end===f.offset+f.bytes))return null;
    if(r.ranges.some(a=>f.offset<a.end&&f.offset+f.bytes>a.start)){map.delete(key);e.log(n,'drop',p,'겹치는 IPv4 단편 거부');return null;}
    r.ranges.push({start:f.offset,end:f.offset+f.bytes});r.ranges.sort((a,b)=>a.start-b.start);let end=0;for(const a of r.ranges){if(a.start!==end)return null;end=a.end;}if(end!==r.total)return null;
    map.delete(key);e.log(n,'reassemble',p,'IPv4 단편 재조립 완료');return {...r.packet,size:r.total+20};
}
function emit(e,n,j,kind,data={}){const p=e.packet('TCP','',j.dest,{sport:j.sourcePort,dport:j.port,flags:kind==='syn'?'S':kind==='fin'?'FA':'PA',df:true,size:kind==='data'?data.length+(j.ipv6?60:40):64,seq:(data.offset||0)+1,job:j.id,bulk:{kind,...data}});e.transmit(n,p,true);return p;}
export function startBulk(e,n,target,{bytes=32768,mss=operations(n).transport.mss,port=5201}={}){
    if(target.includes(':'))target=ipv6(target);
    integer(bytes,1,131072);integer(mss,256,8960);integer(port,1,65535);const j=e.job(n,'bulk',target,{bytes,mss,port,sourcePort:++e.portSequence,ipv6:target.includes(':'),acked:0,next:0,cwnd:1,ssthresh:16,rwnd:65536,outstanding:new Map(),retransmissions:0,duplicateAcks:0,retries:0,rto:500,timer:0,received:0,phase:'SYN-SENT'});
    emit(e,n,j,'syn');e.schedule(500,'bulkTimer',{job:j.id,token:++j.timer});e.schedule(60000,'jobTimeout',j.id);e.say(n,`가상 TCP 부하: ${target}:${port} · ${bytes}B · MSS ${mss}`);return j;
}
function arm(e,j){if(j.status!=='pending'||!j.outstanding.size)return;const oldest=[...j.outstanding.values()].sort((a,b)=>a.at-b.at)[0];e.schedule(Math.max(1,oldest.at+j.rto-e.now),'bulkTimer',{job:j.id,token:++j.timer});}
function fill(e,n,j){const flight=[...j.outstanding.values()].reduce((sum,v)=>sum+v.length,0),window=Math.max(j.mss,Math.min(Math.floor(j.cwnd)*j.mss,j.rwnd));let used=flight;
    while(j.next<j.bytes&&used<window){const length=Math.min(j.mss,j.bytes-j.next,window-used),offset=j.next;if(length<=0)break;const p=emit(e,n,j,'data',{offset,length});j.outstanding.set(offset,{offset,length,packet:p,at:e.now,retransmitted:false});j.next+=length;used+=length;}arm(e,j);
}
export function bulkTimer(e,{job,token}){const j=e.jobs.get(job);if(j?.status!=='pending'||j.timer!==token)return;const n=e.node(j.node);if(++j.retries>5){j.errors.push('TCP 재전송 한도');e.finish(j);return;}j.retransmissions++;j.ssthresh=Math.max(2,Math.floor(j.cwnd/2));j.cwnd=1;j.rto=Math.min(4000,j.rto*2);
    if(j.phase==='SYN-SENT'){emit(e,n,j,'syn');e.schedule(j.rto,'bulkTimer',{job,token:++j.timer});return;}const first=[...j.outstanding.values()].sort((a,b)=>a.offset-b.offset)[0];if(first){first.at=e.now;first.retransmitted=true;e.transmit(n,first.packet,true);e.log(n,'retry',first.packet,`TCP RTO · cwnd ${j.cwnd} · RTO ${j.rto}ms`);}arm(e,j);
}
function reply(e,n,p,kind,data={}){e.transmit(n,e.packet('TCP',p.dst,p.src,{sport:p.dport,dport:p.sport,flags:kind==='synack'?'SA':kind==='reset'?'RA':kind==='finack'?'FA':'A',size:64,ack:(data.ack||0)+1,job:p.job,bulk:{kind,...data}}),true);}
export function receiveBulk(e,n,p){
    if(!p.bulk)return false;const b=p.bulk,j=e.jobs.get(p.job);
    if(j?.type==='bulk'&&j.node===n.id&&p.dport===j.sourcePort&&p.src===j.dest&&j.status==='pending'){
        if(b.kind==='reset'){j.errors.push('Connection refused: 가상 iperf3 서버가 꺼져 있습니다.');e.finish(j);return true;}
        if(b.kind==='synack'){j.phase='ESTABLISHED';j.rwnd=b.window;emit(e,n,j,'ready');fill(e,n,j);return true;}
        if(b.kind==='ack'){
            if(b.ack>j.acked){let newly=0,sample=0;for(const [offset,v]of j.outstanding)if(offset+v.length<=b.ack){newly+=v.length;if(!v.retransmitted)sample=e.now-v.at;j.outstanding.delete(offset);}j.acked=Math.min(j.bytes,b.ack);j.retries=0;j.duplicateAcks=0;j.rwnd=b.window;if(sample){j.srtt=j.srtt===undefined?sample:.875*j.srtt+.125*sample;j.rttvar=j.rttvar===undefined?sample/2:.75*j.rttvar+.25*Math.abs(j.srtt-sample);j.rto=Math.max(200,Math.min(4000,j.srtt+4*j.rttvar));}j.cwnd=Math.min(128,j.cwnd+(j.cwnd<j.ssthresh?newly/j.mss:newly/(j.cwnd*j.mss)));}
            else if(b.ack===j.acked&&++j.duplicateAcks===3){const v=[...j.outstanding.values()].sort((a,b)=>a.offset-b.offset)[0];if(v){j.ssthresh=Math.max(2,Math.floor(j.cwnd/2));j.cwnd=j.ssthresh;j.retransmissions++;v.retransmitted=true;v.at=e.now;e.transmit(n,v.packet,true);e.log(n,'retry',v.packet,'TCP 세 번의 중복 ACK · 빠른 재전송');}}
            if(j.acked===j.bytes){emit(e,n,j,'fin');e.finish(j);}else fill(e,n,j);return true;
        }return true;
    }
    const config=operations(n).transport,rt=e.rt(n),sockets=rt.bulkSockets??=new Map();for(const [id,s]of sockets)if(s.until<=e.now)sockets.delete(id);
    if(b.kind==='syn'){if(!config.server||p.dport!==config.port){reply(e,n,p,'reset');return true;}if(!sockets.has(p.job)&&sockets.size>=Math.min(64,n.hardware.capacity.enabled?n.hardware.capacity.sessions:64)){e.log(n,'drop',p,'TCP 부하 서버 소켓 한도');return true;}sockets.set(p.job,{peer:p.src,port:p.sport,until:e.now+60000,ranges:[],contiguous:0});reply(e,n,p,'synack',{window:config.windowBytes});return true;}
    const socket=sockets.get(p.job);if(!socket||socket.peer!==p.src||socket.port!==p.sport)return true;socket.until=e.now+60000;
    if(b.kind==='data'){if(b.offset<socket.contiguous||socket.ranges.some(r=>r.start===b.offset)){reply(e,n,p,'ack',{ack:socket.contiguous,window:config.windowBytes});return true;}if(b.offset+b.length>socket.contiguous+config.windowBytes||socket.ranges.length>=512){reply(e,n,p,'ack',{ack:socket.contiguous,window:config.windowBytes});return true;}socket.ranges.push({start:b.offset,end:b.offset+b.length});socket.ranges.sort((a,b)=>a.start-b.start);while(socket.ranges[0]?.start===socket.contiguous)socket.contiguous=socket.ranges.shift().end;reply(e,n,p,'ack',{ack:socket.contiguous,window:config.windowBytes});}
    if(b.kind==='fin'){reply(e,n,p,'finack');sockets.delete(p.job);}return true;
}
export function receiveMTU(e,n,p){if(!p.quoted||!p.reason)return;const match=/MTU (\d+)/.exec(p.reason);if(!match)return;const mtu=Number(match[1]),target=p.quoted.dst||e.jobs.get(p.quoted.job)?.dest;if(!target)return;const cache=e.rt(n).pmtu??=new Map();cache.set(target,{mtu,until:e.now+600000});const j=e.jobs.get(p.quoted.job);if(j?.type==='bulk'&&j.status==='pending'){const mss=mtu-(j.ipv6?60:40);if(mss<256||mss>=j.mss)return;j.mss=mss;j.next=j.acked;j.outstanding.clear();j.cwnd=1;j.timer++;fill(e,n,j);e.log(n,'pmtu',p,`TCP MSS를 ${mss}B로 조정`);}if(j?.options?.pmtu&&j.status==='pending'&&!j.pmtuRetried){j.pmtuRetried=true;j.options.size=mtu-(j.options.ipv6?48:28);j.sent[1]=e.now;e.probe({job:j.id,probe:1});}}
export function transportStatus(e,n){return {pmtu:[...(e.rt(n).pmtu||new Map())].filter(([,v])=>v.until>e.now).map(([target,v])=>({target,...v})),tests:[...e.jobs.values()].filter(j=>j.node===n.id&&j.type==='bulk').slice(-5).map(j=>({id:j.id,status:j.status,sentBytes:j.next,acknowledged:j.acked,retransmissions:j.retransmissions,cwnd:j.cwnd,rto:j.rto,mss:j.mss,elapsedMs:(j.finishedAt??e.now)-j.start}))};}
