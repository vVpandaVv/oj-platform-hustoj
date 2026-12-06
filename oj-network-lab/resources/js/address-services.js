import {operations} from './operations-config.js?ver=2.0.0-rc.5';
import {ipv4,cidr,ipString,contains,clone} from './model.js?ver=2.0.0-rc.5';
import {ipv6,cidr6,contains6,linkLocal,addresses6,multicastMAC,addressInPrefix} from './ipv6-address.js?ver=2.0.0-rc.5';
import {winAdapter,windowsResolver} from './windows-config.js?ver=2.0.0-rc.5';
const address=f=>f?.address?cidr(f.address).address:'';
export const serviceOn=(e,n,key)=>!!n.services[key]&&e.faultState.get(key+'/'+n.id)!==false;
function replyDHCP(e,n,f,p,data){if(p.dhcp.relay){const {giaddr}=p.dhcp;e.transmit(n,e.packet('UDP',p.dst,giaddr,{sport:67,dport:67,job:p.job,dhcp:{...data,relay:p.dhcp.relay,giaddr}}),true);}else e.broadcast(n,f,data,p.job);}
export function receiveDHCP(e,n,f,p){
    if(!p.dhcp)return false;const d=p.dhcp,a=operations(n).addressing,relay=a.relay.find(r=>r.port===f.name),rt=e.rt(n);
    if(relay&&['discover','request'].includes(d.kind)&&!d.relay){e.transmit(n,e.packet('UDP',address(f),relay.server,{sport:67,dport:67,job:p.job,dhcp:{...d,giaddr:address(f),relay:{node:n.id,port:f.name}}}),true);e.log(n,'dhcp',p,'DHCP relay 요청',f.name);return true;}
    if(d.relay?.node===n.id&&['offer','ack','nak'].includes(d.kind)){const out=n.interfaces.find(f=>f.name===d.relay.port);if(out?.up){const data=clone(d);delete data.relay;delete data.giaddr;e.broadcast(n,out,data,p.job);}return true;}
    const service=n.services.dhcp;
    if(serviceOn(e,n,'dhcp')&&['discover','request'].includes(d.kind)){
        const leases=rt.leases;for(const [mac,l]of leases)if(l.until<=e.now)leases.delete(mac);let chosen=leases.get(d.mac)?.ip;
        if(!chosen)for(let ip=ipv4(service.start);ip<=ipv4(service.end);ip++){const candidate=ipString(ip);if(!n.interfaces.some(f=>address(f)===candidate)&&![...leases.values()].some(l=>l.ip===candidate)){chosen=candidate;break;}}
        const server=d.relay?p.dst:address(f);if(!chosen){e.log(n,'dhcp',p,'DHCP 주소 풀 고갈',f.name);return true;}
        if(d.kind==='request'&&((d.server&&d.server!==server)||d.address!==chosen))return true;
        leases.set(d.mac,{ip:chosen,until:e.now+a.leaseSeconds*1000});replyDHCP(e,n,f,p,{kind:d.kind==='discover'?'offer':'ack',mac:d.mac,address:chosen,server,prefix:service.prefix,gateway:service.gateway,dns:service.dns,leaseSeconds:a.leaseSeconds});return true;
    }
    if(d.mac!==f.mac)return true;const j=e.jobs.get(p.job);if(j?.status!=='pending'||j.node!==n.id||j.port!==f.name)return true;
    if(d.kind==='offer'){j.server=d.server;e.broadcast(n,f,{...d,kind:'request'},p.job);}
    if(d.kind==='ack'&&(d.server===j.server||j.rebinding)){
        f.address=`${d.address}/${d.prefix}`;n.resolver=d.dns;if(n.profile==='windows'){const adapter=winAdapter(n,f);adapter.leaseDns=d.dns;if(adapter.dnsAutomatic)adapter.dns=d.dns;n.resolver=windowsResolver(n);}
        n.routes=n.routes.filter(r=>r.dest!=='0.0.0.0/0'||n.profile==='windows'&&r.dev!==f.name);n.routes.push({dest:'0.0.0.0/0',via:d.gateway,dev:f.name,metric:0});e.revision++;j.value=f.address;j.leaseSeconds=d.leaseSeconds||3600;
        rt.clientLeases??=new Map();const lease={...d,port:f.name,epoch:++e.sequence,until:e.now+j.leaseSeconds*1000};rt.clientLeases.set(f.name,lease);
        if(n.operations){for(const [stage,fraction]of (a.autoRenew?[['renew',.5],['rebind',.875],['expire',1]]:[['expire',1]]))e.schedule(j.leaseSeconds*1000*fraction,'leaseMaintenance',{node:n.id,port:f.name,epoch:lease.epoch,stage,_maintenance:true});}
        e.finish(j);
    }return true;
}
export function leaseMaintenance(e,{node,port,epoch,stage}){
    const n=e.project.nodes.find(n=>n.id===node),f=n?.interfaces.find(f=>f.name===port),lease=n&&e.rt(n).clientLeases?.get(port);if(!lease||lease.epoch!==epoch||!f)return;
    if(stage==='expire'){if(f.address===`${lease.address}/${lease.prefix}`)f.address='';n.routes=n.routes.filter(r=>!(r.dev===port&&r.dest==='0.0.0.0/0'&&r.via===lease.gateway));e.rt(n).clientLeases.delete(port);e.rt(n).arp.clear();e.revision++;e.say(n,'DHCP 임대 만료: 주소와 해당 기본 경로를 해제했습니다.');if(f.up)e.startDHCP(n,port);return;}
    if(stage==='rebind'&&e.now<lease.until){/* Broadcast to any server. */}
    const j=e.job(n,'dhcp','',{port,server:lease.server,rebinding:stage==='rebind',background:true}),data={kind:'request',mac:f.mac,address:lease.address,server:stage==='renew'?lease.server:'',renew:true};
    if(stage==='renew')e.transmit(n,e.packet('UDP',lease.address,lease.server,{sport:68,dport:67,job:j.id,dhcp:data}),true);else e.broadcast(n,f,data,j.id);
    e.schedule(4000,'jobTimeout',{id:j.id,_maintenance:true});e.log(n,'dhcp',{},stage==='renew'?'DHCP T1 갱신':'DHCP T2 재바인딩',port);
}
export function receiveDNS(e,n,p,tcpReady=false){
    if(!p.dns||p.protocol==='TCP'&&!tcpReady)return false;const d=p.dns;
    if(d.kind==='query'&&p.dport===53&&serviceOn(e,n,'dns')){
        const type=d.type||'A',records=[...Object.entries(n.services.dns.records).map(([name,value])=>({name,type:'A',value,ttl:60})),...operations(n).addressing.dns],answers=[];let name=d.name.toLowerCase(),ttl=86400;
        for(let depth=0;depth<5;depth++){const direct=records.filter(r=>r.name===name&&r.type===type);if(direct.length){answers.push(...direct);break;}const alias=records.find(r=>r.name===name&&r.type==='CNAME');if(!alias||type==='CNAME')break;answers.push(alias);ttl=Math.min(ttl,alias.ttl);name=alias.value.toLowerCase();}
        const value=answers.find(r=>r.type===type)?.value||'',exists=records.some(r=>r.name===d.name.toLowerCase()),rcode=value?'NOERROR':exists?'NODATA':'NXDOMAIN';ttl=Math.min(ttl,...answers.map(r=>r.ttl),60*(answers.length?1440:1));
        const reply=e.packet(p.protocol,p.dst,p.src,{sport:53,dport:p.sport,job:p.job,...(p.protocol==='TCP'?{flags:'PA',seq:501,ack:p.seq+p.size-(p.family===6?60:40)}:{}),dns:{kind:'answer',name:d.name,type,value,answers,ttl,rcode}});
        if(p.protocol==='TCP'){const socket=e.rt(n).tcp.get(`${p.src}:${p.sport}/${p.dst}:${p.dport}`);if(socket)socket.serverNext=501+reply.size-(reply.family===6?60:40);}
        e.transmit(n,reply,true);return true;
    }
    if(d.kind==='answer'){const j=e.jobs.get(p.job);if(j?.type!=='dns'||j.status!=='pending'||j.node!==n.id||j.port!==p.dport||j.dest!==p.src||p.sport!==53||j.transport!==p.protocol||j.name!==d.name||j.queryType!==(d.type||'A'))return true;j.answered=true;j.value=d.value;j.answers=d.answers;j.queryType=d.type||'A';j.rcode=d.rcode;j.ttl=d.ttl??60;if(j.value)e.rt(n).dns.set(j.queryType==='A'?d.name:`${j.queryType}/${d.name}`,{value:j.value,until:e.now+j.ttl*1000});e.finish(j);return true;}
    return false;
}
export function filter6(e,n,direction,p){const rules=operations(n).addressing.filter6;const r=rules.find(r=>r.direction===direction&&contains6(r.src,p.src)&&contains6(r.dst,p.dst)&&(r.protocol==='any'||r.protocol===p.protocol)&&(!r.port||r.port===p.dport));if(r){e.log(n,'filter',p,`IPv6 ${direction}: ${r.action}`);if(r.action==='drop'){e.log(n,'drop',p,'IPv6 방화벽 규칙');return false;}}return true;}
export function startAuto6(e,n,port,dhcp=false){
    const f=n.interfaces.find(f=>f.name===port&&f.kind==='ethernet');if(!f?.up)throw Error('켜진 Ethernet 포트가 필요합니다.');f.ipv6??=[];if(!f.ipv6.length)f.ipv6.push(`${linkLocal(f)}/64`);
    const j=e.job(n,dhcp?'dhcp6':'slaac','',{port});const dst=dhcp?'ff02::1:2':'ff02::2',p=e.packet(dhcp?'UDP':'ICMPv6',linkLocal(f),dst,{family:6,ttl:255,sport:dhcp?546:0,dport:dhcp?547:0,job:j.id,size:96,auto6:{kind:dhcp?'solicit':'rs',mac:f.mac}});
    if(filter6(e,n,'output',p))e.sendFrame(n,f,{type:'IPv6',srcMAC:f.mac,dstMAC:multicastMAC(dst),tag:null,packet:p});e.schedule(4000,'jobTimeout',j.id);return j;
}
export function advertise6(e,n,port,dest='',mac='',job=''){
    const f=n.interfaces.find(f=>f.name===port),advert=operations(n).addressing.ra.find(r=>r.port===port);if(!f||!advert)return;
    const dst=dest||'ff02::1',p=e.packet('ICMPv6',linkLocal(f),dst,{family:6,ttl:255,size:96,job,auto6:{kind:'ra',prefix:advert.prefix,lifetime:advert.lifetime}});if(filter6(e,n,'output',p))e.sendFrame(n,f,{type:'IPv6',srcMAC:f.mac,dstMAC:mac||multicastMAC(dst),tag:null,packet:p});
}
function combine(prefix,host){return addressInPrefix(prefix,host);}
export function receiveAuto6(e,n,f,frame){
    const p=frame.packet,d=p.auto6;if(!d)return false;if(p.ttl!==255||!filter6(e,n,'input',p))return true;const a=operations(n).addressing;
    if(d.kind==='rs'){advertise6(e,n,f.name,p.src,frame.srcMAC,p.job);return true;}
    if(d.kind==='ra'&&a.slaac.includes(f.name)){const iid=linkLocal(f).slice('fe80::'.length),candidate=combine(d.prefix,iid);const rt=e.rt(n);rt.auto6??=new Map();const epoch=++e.sequence;rt.auto6.set(f.name,{candidate,prefix:d.prefix,gateway:p.src,lifetime:d.lifetime,job:p.job,epoch,duplicate:false});
        const probe=e.packet('ICMPv6','::','ff02::1',{family:6,ttl:255,size:72,auto6:{kind:'dad',target:candidate,owner:n.id,epoch}});e.sendFrame(n,f,{type:'IPv6',srcMAC:f.mac,dstMAC:multicastMAC(probe.dst),tag:null,packet:probe});e.schedule(100,'auto6Commit',{node:n.id,port:f.name,epoch});return true;}
    if(d.kind==='dad'&&addresses6(f).includes(d.target)){e.sendFrame(n,f,{type:'IPv6',srcMAC:f.mac,dstMAC:frame.srcMAC,tag:null,packet:e.packet('ICMPv6',d.target,'ff02::1',{family:6,ttl:255,size:72,auto6:{kind:'duplicate',target:d.target,owner:d.owner,epoch:d.epoch}})});return true;}
    if(d.kind==='duplicate'&&d.owner===n.id){const pending=e.rt(n).auto6?.get(f.name);if(pending?.epoch===d.epoch)pending.duplicate=true;return true;}
    if(d.kind==='solicit'&&a.dhcp6Pool){const leases=e.rt(n).leases6??=new Map();let record=leases.get(d.mac);if(!record||record.until<e.now){const suffix=(leases.size+256).toString(16),ip=combine(a.dhcp6Pool,suffix);if(leases.size>=200||!contains6(a.dhcp6Pool,ip))return true;record={ip,until:e.now+a.leaseSeconds*1000};leases.set(d.mac,record);}const reply=e.packet('UDP',linkLocal(f),p.src,{family:6,ttl:255,sport:547,dport:546,size:128,job:p.job,auto6:{kind:'reply',address:record.ip,prefix:cidr6(a.dhcp6Pool).bits,dns:a.dhcp6Dns,lifetime:a.leaseSeconds}});e.sendFrame(n,f,{type:'IPv6',srcMAC:f.mac,dstMAC:frame.srcMAC,tag:null,packet:reply});return true;}
    if(d.kind==='reply'){const j=e.jobs.get(p.job);if(j?.node===n.id&&j.status==='pending'&&j.type==='dhcp6'){f.ipv6=[...new Set([...f.ipv6,`${d.address}/${d.prefix}`])].slice(-8);j.value=d.address;e.revision++;e.rt(n).dns6=d.dns;e.finish(j);const until=e.now+d.lifetime*1000;e.rt(n).auto6Lifetimes??=new Map();e.rt(n).auto6Lifetimes.set(f.name+'/'+d.address,until);e.schedule(d.lifetime*1000,'auto6Expire',{node:n.id,port:f.name,address:d.address,until,_maintenance:true});}return true;}
    return true;
}
export function auto6Commit(e,{node,port,epoch}){const n=e.node(node),f=n.interfaces.find(f=>f.name===port),pending=e.rt(n).auto6?.get(port);if(!f||pending?.epoch!==epoch)return;const j=e.jobs.get(pending.job);if(pending.duplicate){e.say(n,'SLAAC DAD 실패: 중복 IPv6 주소');if(j)j.status='done';return;}f.ipv6=[...new Set([...f.ipv6,`${pending.candidate}/64`])].slice(-8);n.routes6=n.routes6.filter(r=>!(r.dest==='::/0'&&r.dev===port));n.routes6.push({dest:'::/0',via:pending.gateway,dev:port,metric:1024});e.revision++;if(j?.type==='slaac'){j.value=pending.candidate;e.finish(j);}const until=e.now+pending.lifetime*1000;e.rt(n).auto6Lifetimes??=new Map();e.rt(n).auto6Lifetimes.set(port+'/'+pending.candidate,until);e.schedule(pending.lifetime*1000,'auto6Expire',{node,port,address:pending.candidate,until,gateway:true,_maintenance:true});}
export function auto6Expire(e,{node,port,address:ip,until,gateway=false}){const n=e.project.nodes.find(n=>n.id===node),f=n?.interfaces.find(f=>f.name===port);if(!f)return;const life=e.rt(n).auto6Lifetimes?.get(port+'/'+ip);if(until&&life!==until)return;f.ipv6=f.ipv6.filter(a=>cidr6(a).address!==ip);if(gateway)n.routes6=n.routes6.filter(r=>!(r.dev===port&&r.dest==='::/0'));e.revision++;e.log(n,'address',{},'IPv6 자동 주소 수명 만료',port);}
