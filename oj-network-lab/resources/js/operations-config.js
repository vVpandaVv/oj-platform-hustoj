import {ipv4, cidr, contains, integer, text, token} from './model.js?ver=2.0.0-rc.5';
import {ipv6, cidr6} from './ipv6-address.js?ver=2.0.0-rc.5';
const copy = x => JSON.parse(JSON.stringify(x));
export const OPERATIONS_DEFAULTS = {
    management: {ssh:false,telnet:false,winrm:false,rdp:false,port:22,allow:['0.0.0.0/0'],interfaces:[],maxSessions:4,idleSeconds:300,hostKey:'sim-host',users:[]},
    switching: {stp:'off',priority:32768,edge:[],bpduGuard:[],bundles:[]},
    qos: {enabled:false,mode:'priority',classes:[{name:'control',dscp:[48],ports:[22,23,5985,3389],priority:0,weight:4,shapeMbps:0,policeMbps:0,burstBytes:65536,queueBytes:65536},{name:'voice',dscp:[46],ports:[],priority:1,weight:3,shapeMbps:0,policeMbps:0,burstBytes:65536,queueBytes:65536},{name:'default',dscp:[],ports:[],priority:2,weight:1,shapeMbps:0,policeMbps:0,burstBytes:65536,queueBytes:65536}]},
    security: {maxMac:0,sticky:false,dhcpSnooping:false,trusted:[],arpInspection:false,bindings:[]},
    addressing: {leaseSeconds:3600,autoRenew:false,relay:[],dns:[],ra:[],slaac:[],dhcp6Server:'',dhcp6Pool:'',dhcp6Dns:'',filter6:[]},
    ha: {group:0,interface:'',address:'',priority:100,preempt:true,track:[],syncPeer:'',syncSessions:false},
    monitoring: {lldp:false,cdp:false,snmp:false,syslogReceiver:false,ntpServer:false,snmpUser:'observer',snmpSecret:'',syslog:'',ntp:'',clockOffset:0},
    power: {deviceRole:'generic',on:true,poeBudget:0,poePorts:[],consumer:false,drawWatts:0,input:''},
    wireless: {mode:'off',ssid:'',security:'wpa2',key:'',vlan:1,port:'',ap:''},
    transport: {server:false,port:5201,windowBytes:65536,mss:1200},
    files: []
};
export function operations(n) { return n.operations || OPERATIONS_DEFAULTS; }
export function defaultOperations() { return copy(OPERATIONS_DEFAULTS); }
const bool = x => {if(typeof x!=='boolean')throw Error('운영 설정은 true/false 값이 필요합니다.');return x;};
const choice = (x,values) => {if(!values.includes(x))throw Error('지원하지 않는 운영 설정 값입니다.');return x;};
const list = (x,max) => {if(!Array.isArray(x)||x.length>max)throw Error(`운영 목록은 최대 ${max}개입니다.`);return x;};
export function normalizeOperations(raw,n) {
    if(raw===undefined)return undefined;
    if(!raw||typeof raw!=='object'||Array.isArray(raw))throw Error('운영 설정 형식을 확인하세요.');
    const d=defaultOperations(),out={};
    for(const key of Object.keys(raw))if(!Object.hasOwn(d,key))throw Error('알 수 없는 운영 설정: '+key);
    const port=p=>{token(p);if(!n.interfaces.some(f=>f.name===p))throw Error('운영 설정의 인터페이스가 없습니다: '+p);return p;};
    const ports=x=>{const r=list(x,64).map(port);if(new Set(r).size!==r.length)throw Error('중복 운영 포트입니다.');return r;};
    const ip=x=>x?(ipv4(x),x):'';
    const section=key=>{const r=raw[key]??d[key];if(!r||typeof r!=='object'||Array.isArray(r))throw Error('운영 설정 묶음을 확인하세요.');for(const k of Object.keys(r))if(!Object.hasOwn(d[key],k))throw Error('알 수 없는 운영 항목: '+k);return {...d[key],...r};};
    let r=section('management');out.management={ssh:bool(r.ssh),telnet:bool(r.telnet),winrm:bool(r.winrm),rdp:bool(r.rdp),port:integer(r.port,1,65535),allow:list(r.allow,16).map(x=>(cidr(x),x)),interfaces:ports(r.interfaces),maxSessions:integer(r.maxSessions,1,16),idleSeconds:integer(r.idleSeconds,10,3600),hostKey:text(r.hostKey,80),users:list(r.users,8).map(u=>({name:token(u.name),secret:text(u.secret,80),role:choice(u.role,['read','admin'])}))};
    if(n.profile!=='windows'&&(out.management.winrm||out.management.rdp))throw Error('WinRM·RDP 모델은 Windows 호스트에서 지원합니다.');
    if(n.type==='hub'&&(out.management.ssh||out.management.telnet||out.management.winrm||out.management.rdp))throw Error('허브는 원격 관리 서비스를 제공하지 않습니다.');
    if(out.management.users.some(u=>!u.secret))throw Error('가상 관리 계정의 비밀번호를 입력하세요.');
    if(new Set(out.management.users.map(u=>u.name)).size!==out.management.users.length)throw Error('관리 계정이 중복입니다.');
    r=section('switching');const used=new Set();out.switching={stp:choice(r.stp,['off','rstp']),priority:integer(r.priority,0,61440),edge:ports(r.edge),bpduGuard:ports(r.bpduGuard),bundles:list(r.bundles,4).map(b=>({id:integer(b.id,1,16),mode:choice(b.mode,['active','passive','on']),ports:ports(b.ports).map(p=>{if(used.has(p)||n.interfaces.find(f=>f.name===p).kind!=='ethernet')throw Error('묶음의 중복·물리 포트를 확인하세요.');used.add(p);return p;})}))};
    if(out.switching.priority%4096||new Set(out.switching.bundles.map(b=>b.id)).size!==out.switching.bundles.length||out.switching.bundles.some(b=>b.ports.length<1))throw Error('STP 우선순위는 4096의 배수, 링크 묶음은 서로 다른 포트 1개 이상입니다.');
    if(n.type!=='switch'&&(out.switching.stp!=='off'||out.switching.bundles.length))throw Error('STP·LACP는 스위치에서 지원합니다.');
    r=section('qos');out.qos={enabled:bool(r.enabled),mode:choice(r.mode,['priority','weighted','fifo']),classes:list(r.classes,4).map(c=>({name:token(c.name),dscp:list(c.dscp,16).map(x=>integer(x,0,63)),ports:list(c.ports,16).map(x=>integer(x,1,65535)),priority:integer(c.priority,0,7),weight:integer(c.weight,1,16),shapeMbps:integer(c.shapeMbps,0,10000),policeMbps:integer(c.policeMbps,0,10000),burstBytes:integer(c.burstBytes,64,1048576),queueBytes:integer(c.queueBytes,0,1048576)}))};
    if(!out.qos.classes.length||new Set(out.qos.classes.map(c=>c.name)).size!==out.qos.classes.length)throw Error('QoS 클래스 이름·개수를 확인하세요.');
    r=section('security');out.security={maxMac:integer(r.maxMac,0,256),sticky:bool(r.sticky),dhcpSnooping:bool(r.dhcpSnooping),trusted:ports(r.trusted),arpInspection:bool(r.arpInspection),bindings:list(r.bindings,64).map(b=>{if(!/^([0-9a-f]{2}:){5}[0-9a-f]{2}$/i.test(b.mac))throw Error('보안 바인딩 MAC을 확인하세요.');return {port:port(b.port),ip:ip(b.ip),mac:b.mac.toLowerCase(),vlan:integer(b.vlan,1,4094)};})};
    r=section('addressing');out.addressing={leaseSeconds:integer(r.leaseSeconds,30,86400),autoRenew:bool(r.autoRenew),relay:list(r.relay,8).map(x=>({port:port(x.port),server:ip(x.server)})),dns:list(r.dns,40).map(x=>{if(!/^[a-z0-9][a-z0-9.-]{0,100}$/i.test(x.name)||['__proto__','constructor','prototype'].includes(x.name))throw Error('DNS 이름을 확인하세요.');const type=choice(x.type,['A','AAAA','CNAME','MX','TXT']);const value=text(x.value,256);if(type==='A')ipv4(value);if(type==='AAAA')ipv6(value);return {name:x.name.toLowerCase(),type,value,ttl:integer(x.ttl,0,86400)};}),ra:list(r.ra,8).map(x=>({port:port(x.port),prefix:cidr6(x.prefix).dest,lifetime:integer(x.lifetime,30,86400)})),slaac:ports(r.slaac),dhcp6Server:r.dhcp6Server?ipv6(r.dhcp6Server):'',dhcp6Pool:r.dhcp6Pool?cidr6(r.dhcp6Pool).dest:'',dhcp6Dns:r.dhcp6Dns?ipv6(r.dhcp6Dns):'',filter6:list(r.filter6,64).map(x=>({direction:choice(x.direction,['input','output','forward']),src:cidr6(x.src).dest,dst:cidr6(x.dst).dest,protocol:choice(x.protocol,['any','TCP','UDP','ICMPv6']),port:integer(x.port,0,65535),action:choice(x.action,['accept','drop'])}))};
    if((out.addressing.ra.length||out.addressing.slaac.length||out.addressing.dhcp6Pool||out.addressing.filter6.length)&&(n.profile!=='linux'||!['pc','server','router'].includes(n.type)))throw Error('IPv6 운영 기능은 Linux PC·서버·라우터에서 지원합니다.');
    if([...out.addressing.ra,...out.addressing.relay].some(x=>n.interfaces.find(f=>f.name===x.port)?.kind!=='ethernet')||out.addressing.slaac.some(p=>n.interfaces.find(f=>f.name===p)?.kind!=='ethernet'))throw Error('자동 주소·relay 설정은 Ethernet 포트를 사용하세요.');
    if(out.addressing.ra.some(x=>cidr6(x.prefix).bits!==64))throw Error('SLAAC 광고는 /64 접두사를 사용합니다.');
    r=section('ha');out.ha={group:integer(r.group,0,255),interface:r.interface?port(r.interface):'',address:ip(r.address),priority:integer(r.priority,1,254),preempt:bool(r.preempt),track:ports(r.track),syncPeer:r.syncPeer?token(r.syncPeer):'',syncSessions:bool(r.syncSessions)};
    if(r.group&&(!r.interface||n.interfaces.find(f=>f.name===r.interface)?.kind!=='ethernet'||!r.address||!n.forwarding||!n.interfaces.find(f=>f.name===r.interface)?.address||!contains(n.interfaces.find(f=>f.name===r.interface).address,r.address)))throw Error('VRRP는 라우팅 장비의 인터페이스·가상 주소가 필요합니다.');
    r=section('monitoring');out.monitoring={lldp:bool(r.lldp),cdp:bool(r.cdp),snmp:bool(r.snmp),syslogReceiver:bool(r.syslogReceiver),ntpServer:bool(r.ntpServer),snmpUser:token(r.snmpUser),snmpSecret:text(r.snmpSecret,80),syslog:ip(r.syslog),ntp:ip(r.ntp),clockOffset:integer(r.clockOffset,-86400000,86400000)};
    r=section('power');out.power={deviceRole:choice(r.deviceRole,['generic','ap','phone','camera']),on:bool(r.on),poeBudget:integer(r.poeBudget,0,2000),poePorts:list(r.poePorts,52).map(x=>({port:port(x.port),watts:integer(x.watts,0,100)})),consumer:bool(r.consumer),drawWatts:integer(r.drawWatts,0,100),input:r.input?port(r.input):''};
    if(new Set(out.power.poePorts.map(x=>x.port)).size!==out.power.poePorts.length)throw Error('PoE 포트가 중복입니다.');
    r=section('wireless');out.wireless={mode:choice(r.mode,['off','ap','client']),ssid:text(r.ssid,32),security:choice(r.security,['open','wpa2','wpa3']),key:text(r.key,64),vlan:integer(r.vlan,1,4094),port:r.port?port(r.port):'',ap:r.ap?token(r.ap):''};
    if(r.mode!=='off'&&(!r.port||n.interfaces.find(f=>f.name===r.port)?.kind!=='ethernet'||n.interfaces.find(f=>f.name===r.port)?.vlan!==r.vlan||!r.ssid||(r.security!=='open'&&r.key.length<8)||(r.mode==='ap'&&n.type!=='switch')))throw Error('무선 역할·SSID·포트·인증 키를 확인하세요. AP는 스위치 역할을 사용합니다.');
    r=section('transport');out.transport={server:bool(r.server),port:integer(r.port,1,65535),windowBytes:integer(r.windowBytes,256,1048576),mss:integer(r.mss,256,8960)};
    out.files=list(raw.files??d.files,8).map(x=>{if(!/^\/[a-zA-Z0-9_./-]{1,100}$/.test(x.path)||x.path.split('/').includes('..'))throw Error('가상 저장 파일 경로를 확인하세요.');if(new TextEncoder().encode(x.content).length>24000)throw Error('가상 파일은 UTF-8 24KB 이내입니다.');return {path:x.path,content:text(x.content,24000)};});
    if(new Set(out.files.map(f=>f.path)).size!==out.files.length)throw Error('가상 파일 경로가 중복입니다.');
    return out;
}
