import {operations} from './operations-config.js?ver=2.0.0-rc.5';
import {physicalPeer} from './switching.js?ver=2.0.0-rc.5';
import {capacityStatus} from './capacity.js?ver=2.0.0-rc.5';
import {ipv4} from './model.js?ver=2.0.0-rc.5';
export function neighbors(e,n,protocol='lldp'){if(!operations(n).monitoring[protocol])return [];return n.interfaces.flatMap(f=>{const peer=physicalPeer(e,n,f.name);if(!peer)return [];const other=e.node(peer.end.node);return operations(other).monitoring[protocol]?[{local:f.name,device:other.name,node:other.id,remote:peer.end.port,role:other.type,address:other.interfaces.find(f=>f.address)?.address||''}]:[];});}
export function startMonitor(e,n,target,kind,options={}){ipv4(target);const port=kind==='snmp'?161:123,j=e.job(n,'monitor',target,{monitorKind:kind,sourcePort:++e.portSequence,options});e.transmit(n,e.packet('UDP','',target,{sport:j.sourcePort,dport:port,size:128,job:j.id,monitor:{kind,...options}}),true);e.schedule(4000,'jobTimeout',j.id);return j;}
export function receiveMonitor(e,n,p){
    if(!p.monitor)return false;const m=p.monitor,config=operations(n).monitoring;
    if(m.kind==='syslog'&&p.dport===514&&config.syslogReceiver){const rt=e.rt(n);rt.systemLogs??=[];rt.systemLogs.push({at:e.now,source:p.src,text:m.text});rt.systemLogs=rt.systemLogs.slice(-100);return true;}
    if(m.kind==='snmp'&&p.dport===161){if(!config.snmp||config.snmpUser!==m.user||config.snmpSecret!==m.secret){e.log(n,'monitor',p,'SNMPv3 교육 모델: 사용자·인증 불일치');return true;}const cap=capacityStatus(e,n),rows=[['1.3.6.1.2.1.1.5.0',n.name],['1.3.6.1.2.1.1.3.0',Math.round(e.now/10)],...n.interfaces.map((f,i)=>[`1.3.6.1.2.1.2.2.1.8.${i+1}`,e.portUp(n,f)?1:2]),['1.3.6.1.4.1.55555.1.0',cap.queueBytes],['1.3.6.1.4.1.55555.2.0',Object.values(cap.drops).reduce((a,b)=>a+b,0)]];e.transmit(n,e.packet('UDP',p.dst,p.src,{sport:161,dport:p.sport,job:p.job,monitor:{kind:'answer',rows:m.oid?rows.filter(([oid])=>oid.startsWith(m.oid)):rows}}),true);return true;}
    if(m.kind==='ntp'&&p.dport===123&&config.ntpServer){e.transmit(n,e.packet('UDP',p.dst,p.src,{sport:123,dport:p.sport,job:p.job,monitor:{kind:'answer',time:e.now+config.clockOffset+(e.rt(n).clockCorrection||0)}}),true);return true;}
    if(m.kind==='answer'){const j=e.jobs.get(p.job);if(j?.node!==n.id||j.status!=='pending'||j.dest!==p.src||j.sourcePort!==p.dport)return true;j.answer=m;e.finish(j);return true;}
    return true;
}
export function sendSyslog(e,n,item,p){const server=operations(n).monitoring.syslog;if(!server||p?.monitor||!['drop','ha','reboot','fault'].includes(item.action))return;const m=e.packet('UDP','',server,{sport:514,dport:514,size:160,monitor:{kind:'syslog',text:`${n.name} ${e.now+operations(n).monitoring.clockOffset+(e.rt(n).clockCorrection||0)}ms ${item.action} ${item.detail}`}});e.transmit(n,m,true);}

export function finishMonitor(e,n,j){const m=j.answer;if(!m)return '관리 질의 응답 시간 초과: 경로·서비스·인증·방화벽을 확인하세요.';if(j.monitorKind==='ntp'){const config=operations(n).monitoring;e.rt(n).clockCorrection=m.time+Math.round((e.now-j.start)/2)-e.now-config.clockOffset;return `NTP 동기화: 가상 로그 시계 보정 ${e.rt(n).clockCorrection}ms`;}return (m.rows||[]).map(([oid,value])=>`${oid} = ${value}`).join('\n')||'일치하는 OID가 없습니다.';}
