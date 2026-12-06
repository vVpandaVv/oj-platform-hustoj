import {startBulk,transportStatus} from './transport.js?ver=2.0.0-rc.5';
import {operations,defaultOperations} from './operations-config.js?ver=2.0.0-rc.5';
import {lex,need,update,findPort} from './cli-common.js?ver=2.0.0-rc.5';
import {integer,clone,ipv4} from './model.js?ver=2.0.0-rc.5';
import {switchingStatus} from './switching.js?ver=2.0.0-rc.5';
import {qosStatus} from './qos.js?ver=2.0.0-rc.5';
import {remoteStatus,readFile,writeFile,restoreFile} from './remote.js?ver=2.0.0-rc.5';
import {neighbors,startMonitor} from './monitoring.js?ver=2.0.0-rc.5';
import {operationState} from './operations-network.js?ver=2.0.0-rc.5';
import {checkpoint,restoreCheckpoint,replay,verifyTask,plannedFault} from './workshop.js?ver=2.0.0-rc.5';
import {startAuto6,advertise6} from './address-services.js?ver=2.0.0-rc.5';
export const OPERATIONS_HELP=`운영 실습 (가상 모델)
ssh [-p 포트] 사용자@IPv4 · telnet IPv4 [포트] · sftp 사용자@IPv4 · scp 원격경로 로컬경로
Enter-PSSession -ComputerName IPv4 -Credential 사용자 · Invoke-Command ... -ScriptBlock { 단일 명령 }
lab management ssh|telnet|winrm on|off · lab user 이름 가상비밀번호 read|admin
lab management allow CIDR,... · lab management limit 개수 유휴초
lab stp off|rstp [우선순위] · lab bundle 번호 active|passive|on 포트,...
lab qos off|fifo|priority|weighted · lab qos class 이름 shape|police|queue|weight 값
lab security max-mac 개수 · lab security snooping|arp-inspection on|off · lab security trusted 포트,...
lab dhcp lease 초 auto|manual · lab dhcp relay 포트 서버IPv4
lab dns add 이름 A|AAAA|CNAME|MX|TXT 값 TTL · dig [+tcp] [-t 유형] 이름 [@서버]
lab ipv6 slaac 포트 · dhclient -6 포트 · lab ipv6 advertise 포트
lab ha 그룹 포트 가상IPv4 우선순위 · lab ha sync 상대장비ID on|off
lab monitor lldp|cdp|snmp on|off · lab monitor syslog|ntp IPv4
snmpwalk -v3 -u 사용자 -A 가상비밀번호 IPv4 [OID] · ntpdate IPv4
lab power on|off · lab poe budget W · lab poe port 포트 W · lab poe consume 입력포트 W
lab wifi ap SSID open|wpa2|wpa3 가상키 포트 VLAN · lab wifi client AP장비ID SSID 보안 가상키 포트 VLAN
lab fault link|power|http|dns|dhcp 대상ID on|off · lab wait 가상ms
lab checkpoint 이름 · lab restore 이름 · lab replay · lab exercise check 문제ID
lab file backup /경로 · lab file restore /경로 · lab file cat /경로 · lab file delete /경로 · lab diff /백업경로 /config/running.json
iperf3 -s · iperf3 -c IPv4 [-n 바이트] [-M MSS] · UDP: -u -l 바이트 -b 비트/초
show spanning-tree · show etherchannel summary · show policy-map interface · show ssh · show users
show lldp neighbors · show cdp neighbors · show vrrp · lab ops status`;
const json=x=>JSON.stringify(x,null,2),enabled=s=>{need(['on','off'].includes(s),'on 또는 off를 지정하세요.');return s==='on';};
function edit(e,n,fn){update(e,n,x=>{x.operations??=defaultOperations();fn(x.operations,x);});return {text:'운영 설정을 적용했습니다.'};}
function labEdit(e,fn){const p=e.export();p.lab??={faults:[],tasks:[]};fn(p.lab);e.configure(p);return {text:'실습 계획을 저장했습니다. 실행 초기화 후 예약을 시작합니다.'};}
export function operationsCommand(e,n,line,s){
    const t=lex(line),lower=t.map(x=>x.toLowerCase()),key=lower.join(' '),a=t[0]==='do'?t.slice(1):t,showKey=(t[0]==='do'?lower.slice(1):lower).join(' ');
    if(['show spanning-tree','show etherchannel summary'].includes(showKey))return {text:json(switchingStatus(e,n))};
    if(showKey==='show policy-map interface')return {text:json(qosStatus(e,n))};
    if(['show ssh','show users'].includes(showKey))return {text:json(remoteStatus(e,n))};
    if(['show lldp neighbors','show cdp neighbors'].includes(showKey))return {text:json(neighbors(e,n,showKey.includes('lldp')?'lldp':'cdp'))};
    if(showKey==='show vrrp')return {text:json(operationState(e,n).ha)};
    if(n.profile==='ios'&&s.mode==='global'&&t[0]==='line'&&t[1]==='vty'&&t.length===4){const count=Number(t[3])-Number(t[2])+1;integer(Number(t[2]),0,15);integer(Number(t[3]),Number(t[2]),15);edit(e,n,o=>o.management.maxSessions=count);s.mode='vty';return {text:''};}
    if(n.profile==='ios'&&s.mode==='vty'){
        if(key==='exit'){s.mode='global';return {text:''};}if(key==='end'){s.mode='priv';return {text:''};}
        if(key==='login local')return {text:''};
        if(t[0]==='transport'&&t[1]==='input'&&t.slice(2).every(v=>['ssh','telnet','none'].includes(v)))return edit(e,n,o=>{o.management.ssh=t.includes('ssh');o.management.telnet=t.includes('telnet');});
        if(t[0]==='exec-timeout'&&[2,3].includes(t.length))return edit(e,n,o=>o.management.idleSeconds=Number(t[1])*60+Number(t[2]||0));
        throw Error('VTY 모드: login local · transport input ssh|telnet|none · exec-timeout 분 [초] · exit/end');
    }
    if(n.profile==='ios'&&s.mode==='global'&&t[0]==='crypto'&&t[1]==='key'&&t[2]==='generate'&&t[3]==='rsa'){need(t.length===6&&t[4]==='modulus'&&[2048,3072,4096].includes(Number(t[5])),'crypto key generate rsa modulus 2048|3072|4096');return edit(e,n,o=>o.management.hostKey=`sim-host-${n.id}-${e.sequence}`);}
    if(n.profile==='ios'&&s.mode==='global'&&t[0]==='ip'&&t[1]==='domain'&&t[2]==='name'&&t.length===4)return {text:'교육 모델의 가상 호스트 키는 장비 ID를 사용합니다.'};
    if(n.profile==='ios'&&s.mode==='global'&&key==='spanning-tree mode rapid-pvst')return edit(e,n,o=>o.switching.stp='rstp');
    if(n.profile==='ios'&&s.mode==='global'&&key==='no spanning-tree mode rapid-pvst')return edit(e,n,o=>o.switching.stp='off');
    if(n.profile==='ios'&&s.mode==='global'&&t[0]==='username'&&t[2]==='privilege'&&t[4]==='secret'&&t.length===6)return edit(e,n,o=>{o.management.users=o.management.users.filter(u=>u.name!==t[1]);o.management.users.push({name:t[1],secret:t[5],role:Number(t[3])===15?'admin':'read'});});
    if(n.profile==='ios'&&s.mode==='global'&&key==='ip ssh version 2')return edit(e,n,o=>o.management.ssh=true);
    if(n.profile==='ios'&&s.mode==='interface'&&t[0]==='channel-group'&&t[2]==='mode'&&t.length===4)return edit(e,n,o=>{const id=Number(t[1]);let b=o.switching.bundles.find(b=>b.id===id);if(!b){b={id,mode:t[3],ports:[]};o.switching.bundles.push(b);}if(!b.ports.includes(s.port))b.ports.push(s.port);b.mode=t[3];});
    if(n.profile==='ios'&&s.mode==='interface'&&key.startsWith('ip helper-address ')&&t.length===3)return edit(e,n,o=>{o.addressing.relay=o.addressing.relay.filter(r=>r.port!==s.port);o.addressing.relay.push({port:s.port,server:t[2]});});
    if(n.profile==='ios'&&s.mode==='interface'&&key.startsWith('vrrp ')&&t[2]==='ip'&&t.length===4)return edit(e,n,o=>Object.assign(o.ha,{group:Number(t[1]),interface:s.port,address:t[3]}));
    if(lower[0]==='snmpwalk'||lower[0]==='snmpget'){const value=k=>{const i=lower.indexOf(k);return i>=0?t[i+1]:'';},targets=t.filter(x=>/^\d+\.\d+\.\d+\.\d+$/.test(x));need(targets.length===1&&lower.includes('-v3'),'snmpwalk -v3 -u 사용자 -A 가상비밀번호 IPv4 [OID]');need(value('-u')&&t[t.indexOf('-A')+1]&&t.includes('-A'),'SNMPv3 가상 사용자·인증 값을 지정하세요.');startMonitor(e,n,targets[0],'snmp',{user:value('-u'),secret:t[t.indexOf('-A')+1],oid:t.at(-1)!==targets[0]?t.at(-1):''});return {text:''};}
    if(lower[0]==='ntpdate'&&t.length===2){startMonitor(e,n,t[1],'ntp');return {text:''};}
    if(lower[0]==='dhclient'&&t[1]==='-6'&&t.length===3){startAuto6(e,n,findPort(n,t[2]).name,true);return {text:''};}
    if(lower[0]==='dig'){
        let name='',server='',type='',tcp=false;const types=['A','AAAA','CNAME','MX','TXT'];
        for(let i=1;i<t.length;i++){
            const word=t[i];
            if(word==='+tcp'){need(!tcp,'+tcp는 한 번만 지정하세요.');tcp=true;}
            else if(word==='-t'){need(!type&&types.includes(t[i+1]?.toUpperCase()),'DNS 유형은 A/AAAA/CNAME/MX/TXT입니다.');type=t[++i].toUpperCase();}
            else if(word.startsWith('@')){need(!server&&word.length>1,'DNS 서버는 한 번만 지정하세요.');server=word.slice(1);}
            else if(name&&types.includes(word.toUpperCase())){need(!type,'DNS 유형은 한 번만 지정하세요.');type=word.toUpperCase();}
            else{need(!name&&!/^[-+]/.test(word),'dig [+tcp] [-t 유형] 이름 [@서버] 형식입니다.');name=word;}
        }
        need(name,'조회할 DNS 이름이 필요합니다.');e.startDNS(n,name,server||n.resolver,null,type||'A',tcp?'TCP':'UDP');return {text:''};
    }
    if(lower[0]==='iperf3'){
        if(t[1]==='-s'&&t.length===2)return edit(e,n,o=>o.transport.server=true);
        const allowed=new Set(['-c','-n','-l','-M','-b','-p','-u']);for(let i=1;i<t.length;i++){need(allowed.has(t[i]),'지원하지 않는 iperf3 옵션입니다. -c/-n/-p/-M 또는 UDP -u/-l/-b를 사용하세요.');if(t[i]!=='-u'){need(t[i+1]&&!t[i+1].startsWith('-'),'옵션 값이 필요합니다.');i++;}}
        need(t.includes('-u')||!t.includes('-l')&&!t.includes('-b'),'TCP MSS는 -M, UDP 크기/속도는 -l/-b로 지정하세요.');
        const value=k=>{const i=t.indexOf(k);return i>=0?t[i+1]:'';},scaled=x=>{const m=/^(\d+)([KMG]?)$/i.exec(x);need(m,'숫자와 K/M 단위를 사용하세요.');return Number(m[1])*({K:1024,M:1048576,G:1073741824}[m[2].toUpperCase()]||1);};
        need(value('-c'),'iperf3 -c 대상 [-u] [-n 바이트] [-l 크기] [-b 비트/초] 형식입니다.');const target=value('-c'),bytes=value('-n')?scaled(value('-n')):32768,size=value('-l')?scaled(value('-l')):512,port=value('-p')?Number(value('-p')):5201;
        if(t.includes('-u')){const bitrate=value('-b')?scaled(value('-b')):1000000;e.startLoad(n.id,{target,count:Math.ceil(bytes/size),size,pps:Math.max(1,Math.round(bitrate/(size*8))),port,requireServer:true});}
        else startBulk(e,n,target,{bytes,mss:value('-M')?Number(value('-M')):operations(n).transport.mss,port});return {text:''};
    }
    if(lower[0]==='curl'&&t[1]==='-6'&&t.length===3){const url=new URL(t[2]);need(url.protocol==='http:','IPv6 HTTP만 지원합니다.');e.start(n,'curl',url.hostname.replace(/^\[|\]$/g,''),{ipv6:true,port:Number(url.port)||80,path:url.pathname});return {text:''};}
    if(lower[0]==='curl'&&t.length===2&&/^http:\/\/\[/.test(t[1])){const url=new URL(t[1]);e.start(n,'curl',url.hostname.slice(1,-1),{port:Number(url.port)||80,path:url.pathname});return {text:''};}
    if(lower[0]==='tracepath'&&t.length===2){e.start(n,'ping',t[1],{size:8972,df:true,pmtu:true});return {text:'가상 PMTU 탐색'};}
    if(lower[0]==='ping'&&(t.includes('-s')||t.includes('-M')||n.profile==='windows'&&(t.includes('-l')||t.includes('-f')))&&!t.includes('-6')){let size=56,count=1,target='';for(let i=1;i<t.length;i++){if(['-s','-l'].includes(t[i]))size=Number(t[++i]);else if(['-c','-n'].includes(t[i]))count=Number(t[++i]);else if(t[i]==='-M'){need(t[++i]==='do');}else if(t[i]==='-f'){}else{need(!target);target=t[i];}}integer(size,0,8972);integer(count,1,4);e.start(n,'ping',target,{size,count,df:t.includes('-M')||t.includes('-f')});return {text:''};}
    if(lower[0]!=='lab')return null;
    if(t[1]==='traffic'&&[6,7,8].includes(t.length)){e.startLoad(n.id,{target:t[2],count:Number(t[3]),size:Number(t[4]),pps:Number(t[5]),flows:Number(t[6]||1),dscp:Number(t[7]||0)});return {text:''};}
    if(key==='lab transport status')return {text:json(transportStatus(e,n))};
    if(key==='lab ops help')return {text:OPERATIONS_HELP};
    if(key==='lab ops status')return {text:json({state:operationState(e,n),switching:n.type==='switch'?switchingStatus(e,n):null,qos:qosStatus(e,n),management:remoteStatus(e,n)})};
    if(t[1]==='management'){
        if(['ssh','telnet','winrm'].includes(t[2])&&t.length===4)return edit(e,n,o=>o.management[t[2]]=enabled(t[3]));
        if(t[2]==='allow'&&t.length===4)return edit(e,n,o=>o.management.allow=t[3].split(','));
        if(t[2]==='limit'&&t.length===5)return edit(e,n,o=>{o.management.maxSessions=Number(t[3]);o.management.idleSeconds=Number(t[4]);});
    }
    if(t[1]==='user'&&t.length===5)return edit(e,n,o=>{o.management.users=o.management.users.filter(u=>u.name!==t[2]);o.management.users.push({name:t[2],secret:t[3],role:t[4]});});
    if(t[1]==='stp'&&[3,4].includes(t.length))return edit(e,n,o=>{o.switching.stp=t[2];if(t[3])o.switching.priority=Number(t[3]);});
    if(t[1]==='bundle'&&t.length===5)return edit(e,n,o=>{o.switching.bundles=o.switching.bundles.filter(b=>b.id!==Number(t[2]));o.switching.bundles.push({id:Number(t[2]),mode:t[3],ports:t[4].split(',').map(p=>findPort(n,p).name)});});
    if(t[1]==='qos'){
        if(t.length===3)return edit(e,n,o=>{o.qos.enabled=t[2]!=='off';if(t[2]!=='off')o.qos.mode=t[2];});
        if(t[2]==='class'&&t.length===6)return edit(e,n,o=>{const c=o.qos.classes.find(c=>c.name===t[3]);need(c,'QoS 클래스가 없습니다.');const field={shape:'shapeMbps',police:'policeMbps',queue:'queueBytes',weight:'weight'}[t[4]];need(field,'shape/police/queue/weight를 지정하세요.');c[field]=Number(t[5]);});
    }
    if(t[1]==='security'&&t.length===4)return edit(e,n,o=>{if(t[2]==='max-mac')o.security.maxMac=Number(t[3]);else if(t[2]==='snooping')o.security.dhcpSnooping=enabled(t[3]);else if(t[2]==='arp-inspection')o.security.arpInspection=enabled(t[3]);else if(t[2]==='trusted')o.security.trusted=t[3].split(',').map(p=>findPort(n,p).name);else throw Error('지원하는 보안 항목을 지정하세요.');});
    if(t[1]==='dhcp'&&t[2]==='lease'&&t.length===5)return edit(e,n,o=>{need(['auto','manual'].includes(t[4]));o.addressing.leaseSeconds=Number(t[3]);o.addressing.autoRenew=t[4]==='auto';});
    if(t[1]==='dhcp'&&t[2]==='relay'&&t.length===5)return edit(e,n,o=>{const port=findPort(n,t[3]).name;o.addressing.relay=o.addressing.relay.filter(r=>r.port!==port);o.addressing.relay.push({port,server:t[4]});});
    if(t[1]==='dns'&&t[2]==='add'&&t.length===7)return edit(e,n,(o,x)=>{o.addressing.dns=o.addressing.dns.filter(r=>r.name!==t[3]||r.type!==t[4]);o.addressing.dns.push({name:t[3],type:t[4],value:t[5],ttl:Number(t[6])});x.services.dns??={records:{}};});
    if(t[1]==='ipv6'&&t[2]==='slaac'&&t.length===4){const port=findPort(n,t[3]).name;edit(e,n,o=>{if(!o.addressing.slaac.includes(port))o.addressing.slaac.push(port);});startAuto6(e,e.node(n.id),port);return {text:''};}
    if(t[1]==='ipv6'&&t[2]==='advertise'&&t.length===4){advertise6(e,n,findPort(n,t[3]).name);return {text:'가상 RA를 전송했습니다.'};}
    if(t[1]==='ha'&&t[2]==='sync'&&t.length===5)return edit(e,n,o=>{o.ha.syncPeer=t[3];o.ha.syncSessions=enabled(t[4]);});
    if(t[1]==='ha'&&t.length===6)return edit(e,n,o=>Object.assign(o.ha,{group:Number(t[2]),interface:findPort(n,t[3]).name,address:t[4],priority:Number(t[5])}));
    if(t[1]==='monitor'&&t.length===4)return edit(e,n,o=>{if(['lldp','cdp','snmp','syslogReceiver','ntpServer'].includes(t[2]))o.monitoring[t[2]]=enabled(t[3]);else if(['syslog','ntp'].includes(t[2]))o.monitoring[t[2]]=t[3];else throw Error('관리 감시 항목을 확인하세요.');});
    if(t[1]==='power'&&t.length===3)return edit(e,n,o=>o.power.on=enabled(t[2]));
    if(t[1]==='poe'){
        if(t[2]==='budget'&&t.length===4)return edit(e,n,o=>o.power.poeBudget=Number(t[3]));
        if(t[2]==='port'&&t.length===5)return edit(e,n,o=>{const port=findPort(n,t[3]).name;o.power.poePorts=o.power.poePorts.filter(p=>p.port!==port);o.power.poePorts.push({port,watts:Number(t[4])});});
        if(t[2]==='consume'&&t.length===5)return edit(e,n,o=>{o.power.consumer=true;o.power.input=findPort(n,t[3]).name;o.power.drawWatts=Number(t[4]);});
    }
    if(t[1]==='wifi'&&t[2]==='ap'&&t.length===8)return edit(e,n,(o,x)=>{o.wireless={mode:'ap',ssid:t[3],security:t[4],key:t[5],port:findPort(n,t[6]).name,vlan:Number(t[7]),ap:''};x.interfaces.find(f=>f.name===o.wireless.port).vlan=o.wireless.vlan;});
    if(t[1]==='wifi'&&t[2]==='client'&&t.length===9)return edit(e,n,(o,x)=>{o.wireless={mode:'client',ap:t[3],ssid:t[4],security:t[5],key:t[6],port:findPort(n,t[7]).name,vlan:Number(t[8])};x.interfaces.find(f=>f.name===o.wireless.port).vlan=o.wireless.vlan;});
    if(t[1]==='link'&&t[3]==='quality'&&t.length===9){const p=e.export(),link=p.links.find(l=>l.id===t[2]);need(link,'케이블 ID를 확인하세요.');link.impairment=Object.fromEntries(['aLoss','bLoss','jitter','duplicate','reorder'].map((k,i)=>[k,Number(t[i+4])]));e.configure(p);return {text:'방향별 회선 품질을 적용했습니다.'};}
    if(t[1]==='fault'&&t.length===5){need(['link','power','http','dns','dhcp'].includes(t[2]));need((t[2]==='link'?e.project.links:e.project.nodes).some(x=>x.id===t[3]),'장애 대상이 없습니다.');plannedFault(e,{kind:t[2],target:t[3],on:enabled(t[4])});return {text:'런타임 장애를 적용했습니다.'};}
    if(t[1]==='wait'&&t.length===3){e.schedule(integer(Number(t[2]),0,3600000),'clock',{});return {text:'가상 시간 진행을 예약했습니다.'};}
    if(t[1]==='checkpoint'&&t.length===3)return {text:checkpoint(e,t[2])};
    if(t[1]==='restore'&&t.length===3)return {text:restoreCheckpoint(e,t[2])};
    if(key==='lab replay')return {text:replay(e)};
    if(t[1]==='exercise'&&t[2]==='check'&&t.length===4)return {text:json(verifyTask(e,t[3]))};
    if(t[1]==='known-hosts'&&t[2]==='clear'&&t.length===4){e.rt(n).knownHosts?.delete(t[3]);return {text:'가상 호스트 키 기록을 지웠습니다.'};}
    if(t[1]==='file'&&t.length===4){if(t[2]==='backup'){writeFile(e,n,t[3],readFile(n,'/config/running.json'));return {text:'가상 설정 백업 저장: '+t[3]};}if(t[2]==='restore')return {text:restoreFile(e,n,t[3])};if(t[2]==='cat')return {text:readFile(n,t[3])};if(t[2]==='delete'){need(operations(n).files.some(f=>f.path===t[3]),'저장된 가상 파일을 지정하세요.');return edit(e,n,o=>o.files=o.files.filter(f=>f.path!==t[3]));}}
    return null;
}
