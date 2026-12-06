import {operations,defaultOperations} from './operations-config.js?ver=2.0.0-rc.5';
import {contains,ipv4,token,clone,validateProject} from './model.js?ver=2.0.0-rc.5';
import {deviceCommand,prompt,session} from './cli.js?ver=2.0.0-rc.5';
import {configSnapshot} from './device-config.js?ver=2.0.0-rc.5';
import {update,lex,need} from './cli-common.js?ver=2.0.0-rc.5';
const active=e=>e.remoteClients??=new Map();
function expire(e,n){const map=e.rt(n).remoteSessions??=new Map();for(const [id,s]of map)if(e.now-s.last>operations(n).management.idleSeconds*1000){map.delete(id);e.consoles.delete(id);}return map;}
function packet(e,n,to,kind,data={}){return e.packet('TCP',to.local,to.peer,{sport:to.port,dport:to.peerPort,flags:kind==='syn'?'S':kind==='synack'?'SA':kind==='close'?'FA':kind==='refused'?'RA':'PA',size:kind==='output'?80+new TextEncoder().encode(String(data.text||'').slice(0,6000)).length+new TextEncoder().encode(data.content||'').length:128,job:to.id,remote:{transport:to.transport||data.transport,kind,...data}});}
function send(e,n,to,kind,data){e.transmit(n,packet(e,n,to,kind,data),true);}
export function remoteConnect(e,n,{target,user,transport='ssh',port,once='',transfer=null}){
    ipv4(target);need(!active(e).has(n.id),'현재 원격 세션을 먼저 종료하세요.');need(n.type!=='hub','허브에는 원격 접속 클라이언트가 없습니다.');
    const j=e.job(n,'remote',target,{sourcePort:++e.portSequence,port:port||(transport==='winrm'?5985:transport==='rdp'?3389:transport==='telnet'?23:22),user,transport,once,transfer,phase:'connecting'});
    active(e).set(n.id,{id:j.id,origin:n.id,phase:'connecting',prompt:'연결 중…',transport});
    send(e,n,{id:j.id,local:'',peer:target,port:j.sourcePort,peerPort:j.port},'syn',{transport,user});e.schedule(5000,'jobTimeout',j.id);return '';
}
export function remotePrompt(e,n){const c=active(e).get(n.id);return c?c.phase==='username'?'login:':c.phase==='password'?'Password:':c.phase==='sftp'?'sftp>':c.prompt||'원격 응답 대기…':null;}
export function remoteSecret(e,id){return active(e).get(id)?.phase==='password';}
export function remoteInput(e,n,line){
    const c=active(e).get(n.id);if(!c)return false;const j=e.jobs.get(c.id);if(!j){active(e).delete(n.id);return false;}
    const to={id:j.id,local:j.local||'',peer:j.dest,port:j.sourcePort,peerPort:j.port,transport:j.transport};
    if(['connecting','authenticating','waiting'].includes(c.phase)){e.say(n,'원격 응답을 기다려 주세요.');return true;}
    if(c.phase==='username'){j.user=token(line.trim());c.phase='password';c.prompt='Password:';e.say(n,'가상 계정 비밀번호 입력');return true;}
    if(c.phase==='password'){c.phase='authenticating';send(e,n,to,'auth',{user:j.user,secret:line,once:j.once,transfer:j.transfer});e.schedule(5000,'remoteTimeout',{origin:n.id,id:j.id,phase:'authenticating'});return true;}
    if(['exit','logout','exit-pssession','quit','bye'].includes(line.trim().toLowerCase())){send(e,n,to,'close');active(e).delete(n.id);j.status='done';e.say(n,'원격 세션을 종료했습니다.');return true;}
    if(c.phase==='sftp'){
        const t=lex(line);if(t[0]==='ls'){send(e,n,to,'file',{op:'list'});return true;}if(['get','put'].includes(t[0])&&t.length>=2&&t.length<=3){const source=t[1],dest=t[2]||source;if(t[0]==='get')send(e,n,to,'file',{op:'get',path:source,localPath:dest});else send(e,n,to,'file',{op:'put',path:dest,content:readFile(n,source)});return true;}throw Error('sftp에서는 ls, get 원격경로 [로컬경로], put 로컬경로 [원격경로], bye를 지원합니다.');
    }
    c.phase='waiting';c.request=(c.request||0)+1;send(e,n,to,'command',{line,request:c.request});e.schedule(5000,'remoteTimeout',{origin:n.id,id:j.id,phase:'waiting',request:c.request});return true;
}
function filePath(path){need(typeof path==='string'&&/^\/[a-zA-Z0-9_./-]{1,100}$/.test(path)&&!path.split('/').includes('..'),'가상 파일 경로를 확인하세요.');return path;}
export function readFile(n,path){filePath(path);if(path==='/config/running.json'){const config=configSnapshot(n);config.operations=clone(operations(n));config.operations.files=[];return JSON.stringify(config,null,2);}const f=operations(n).files.find(f=>f.path===path);need(f,'가상 파일이 없습니다: '+path);return f.content;}
export function writeFile(e,n,path,content){filePath(path);need(!['/config/','/state/','/etc/'].some(prefix=>path.startsWith(prefix)),'진단·실행 설정 경로는 읽기 전용입니다.');need(typeof content==='string'&&new TextEncoder().encode(content).length<=24000,'가상 파일은 UTF-8 24KB 이내입니다.');update(e,n,x=>{x.operations??=defaultOperations();x.operations.files=x.operations.files.filter(f=>f.path!==path);x.operations.files.push({path,content});});}
export function restoreFile(e,n,path){const raw=JSON.parse(readFile(n,path));need(raw&&typeof raw==='object'&&!Array.isArray(raw),'설정 백업 JSON이 필요합니다.');const allowed=new Set(Object.keys(configSnapshot(n)));for(const key of Object.keys(raw))need(allowed.has(key),'백업에 허용하지 않는 설정이 있습니다.');update(e,n,x=>{const files=clone(x.operations?.files||[]);Object.assign(x,clone(raw));if(x.operations)x.operations.files=files;});return '설정 백업을 검증하고 적용했습니다.';}
function output(e,n,s,text,extra={}){if('prompt'in extra)extra.pending=!!e.consoles.get(s.id)?.pending;send(e,n,s,'output',{request:s.request,text:String(text).slice(0,6000),...extra});}
function executeRemote(e,n,s,line){
    const original=e.consoleScope,context=e.commandRemote;e.consoleScope=s.id;e.commandRemote=s;
    try{
        need(!/^lab\s+(?:checkpoint|restore|replay|exercise|fault|wait)(?:\s|$)/i.test(line),'프로젝트 전체 실행 제어는 출발 PC의 직접 콘솔에서 사용하세요.');
        need(!/^(?:ssh|telnet|sftp|scp|mstsc|Enter-PSSession|Invoke-Command)(?:\s|$)/i.test(line),'중첩 원격 접속은 이 학습 모델에서 지원하지 않습니다.');
        if(s.role==='read'){need(!/^lab\s+cat\s+(?!\/state\/|\/var\/log\/)/i.test(line),'조회 전용 계정은 상태·로그 파일만 읽을 수 있습니다.');}
        if(s.role==='read')need(/^(?:show\s+(?!running-config|startup-config)|get\s+|diagnose\s+(?:sys\s+session\s+list|vpn\s+tunnel\s+list)(?:\s|$)|ip\s+(?:-\w+\s+)?(?:addr|address|link|route|neigh)(?:\s+(?:show|list))?$|Get-[\w-]+(?:\s|$)|hostname$|whoami$|pwd$|lab\s+(?:status|logs|stats|cat|files|neighbors)(?:\s|$))/i.test(line),'읽기 전용 계정은 조회 명령만 사용할 수 있습니다.');
        e.executeLocal(n.id,line);
        output(e,n,s,'',{prompt:(s.transport==='winrm'?`[${n.name}] `:'')+prompt(e,n)});
    }catch(error){output(e,n,s,error.message,{prompt:(s.transport==='winrm'?`[${n.name}] `:'')+prompt(e,n)});}finally{e.consoleScope=original;e.commandRemote=context;}
}
export function remoteSay(e,node,text,clear=false){const s=e.commandRemote;if(!s||node!==s.target)return false;const n=e.project.nodes.find(n=>n.id===s.target);if(n)output(e,n,s,text,{clear});return true;}
export function remoteJobFinish(e,j,callback){const target=e.project.nodes.find(n=>n.id===j.node),s=j.status==='pending'&&target&&j.remoteSession&&e.rt(target).remoteSessions?.get(j.remoteSession);if(!s||e.commandRemote)return false;const prior=e.commandRemote;e.commandRemote={...s,request:j.remoteRequest};try{callback();if(j.remoteOnce&&![...e.jobs.values()].some(x=>x.remoteSession===s.id&&x.status==='pending')){output(e,e.node(s.target),s,'',{done:true});e.rt(s.target).remoteSessions.delete(s.id);e.consoles.delete(s.id);}}finally{e.commandRemote=prior;}return true;}
export function receiveRemote(e,n,f,p){
    if(!p.remote)return false;const r=p.remote,j=e.jobs.get(p.job),c=active(e).get(n.id);
    if(j?.node===n.id&&c?.id===j.id&&p.dport===j.sourcePort&&p.src===j.dest){
        j.local=p.dst;
        if(r.kind==='refused'){e.say(n,`원격 접속 거부: ${r.reason}`);active(e).delete(n.id);j.status='done';return true;}
        if(r.kind==='synack'){
            if(j.transport==='ssh'){e.rt(n).knownHosts??=new Map();const known=e.rt(n).knownHosts.get(j.dest);if(known&&known!==r.hostKey){e.say(n,'HOST IDENTIFICATION HAS CHANGED: 가상 호스트 키를 확인하세요. lab known-hosts clear IP로 초기화합니다.');active(e).delete(n.id);j.status='done';return true;}e.rt(n).knownHosts.set(j.dest,r.hostKey);e.say(n,`SSH 가상 호스트 키 ${r.hostKey}`);}
            j.status='challenge';c.phase=j.user?'password':'username';c.prompt=j.user?'Password:':'login:';e.say(n,j.user?`${j.user}@${j.dest} · 가상 계정 비밀번호 입력`:`${j.transport==='rdp'?'원격 관리 화면':'Telnet'} 연결 · login 사용자 이름 입력`);return true;
        }
        if(r.kind==='authenticated'){c.phase=j.transfer?.sftp?'sftp':'connected';c.target=r.target;c.prompt=r.prompt;j.phase='connected';j.status='connected';e.say(n,`원격 로그인 성공 · ${j.user}@${j.dest} · ${r.role}`);return true;}
        if(r.kind==='output'){if(!r.request||r.request===c.request)c.phase=j.transfer?.sftp?'sftp':'connected';if(r.text||r.clear)e.say(n,r.text||'',!!r.clear);if(r.prompt)c.prompt=r.prompt;if(r.pending!==undefined)c.pending=r.pending;if(r.file){try{writeFile(e,n,r.localPath,r.content);e.say(n,`전송 완료: ${r.localPath}`);}catch(error){e.say(n,error.message);}}if(r.done){active(e).delete(n.id);j.status='done';}return true;}
        return true;
    }
    if(['synack','authenticated','output','refused'].includes(r.kind))return true;
    const m=operations(n).management,map=expire(e,n),transport=r.transport||map.get(p.job)?.transport,allowed=transport==='ssh'?m.ssh&&p.dport===m.port:transport==='telnet'?m.telnet&&p.dport===23:transport==='winrm'?m.winrm&&n.profile==='windows'&&p.dport===5985:transport==='rdp'?m.rdp&&n.profile==='windows'&&p.dport===3389:false,to={id:p.job,local:p.dst,peer:p.src,port:p.dport,peerPort:p.sport,target:n.id,last:e.now,transport};
    const refuse=reason=>send(e,n,to,'refused',{reason});
    if(!allowed||m.interfaces.length&&!m.interfaces.includes(f.name)||!m.allow.some(net=>contains(net,p.src))){refuse('서비스·관리 인터페이스·허용 출발 주소 제한');return true;}
    if(r.kind==='syn'){if(map.size>=m.maxSessions){refuse('관리 접속 세션 한도');return true;}map.set(p.job,{...to,authenticated:false});send(e,n,to,'synack',{hostKey:m.hostKey});return true;}
    const s=map.get(p.job);if(!s||s.peer!==p.src||s.peerPort!==p.sport){refuse('세션 만료·경로 변경');return true;}s.last=e.now;
    if(r.kind==='auth'){const user=m.users.find(u=>u.name===r.user&&u.secret===r.secret);if(!user){map.delete(p.job);refuse('인증 실패');return true;}s.authenticated=true;s.role=user.role;s.user=user.name;
        const scope=e.consoleScope;e.consoleScope=s.id;const console=session(e,n);if(['winrm','rdp'].includes(transport))console.shell='powershell';if(n.profile==='ios')console.mode=user.role==='admin'?'priv':'user';const pr=(transport==='winrm'?`[${n.name}] `:'')+prompt(e,n);e.consoleScope=scope;
        send(e,n,s,'authenticated',{prompt:pr,role:user.role,target:n.id});
        if(r.once){executeRemote(e,n,s,r.once);const jobs=[...e.jobs.values()].filter(j=>j.remoteSession===s.id&&j.status==='pending');if(jobs.length)jobs.forEach(j=>j.remoteOnce=true);else{output(e,n,s,'',{done:true});map.delete(s.id);e.consoles.delete(s.id);}}
        if(r.transfer&&!r.transfer.sftp){fileRequest(e,n,s,r.transfer);output(e,n,s,'',{done:true});map.delete(s.id);e.consoles.delete(s.id);}return true;
    }
    if(r.kind==='close'){map.delete(s.id);e.consoles.delete(s.id);return true;}
    if(!s.authenticated){refuse('로그인이 필요합니다.');return true;}
    if(r.kind==='close'){map.delete(s.id);e.consoles.delete(s.id);return true;}
    if(r.kind==='command'){s.request=r.request;executeRemote(e,n,s,r.line);}
    if(r.kind==='file')fileRequest(e,n,s,r);
    return true;
}
function fileRequest(e,n,s,r){try{need(s.role==='admin','파일 백업·복원은 관리자 계정이 필요합니다.');if(r.op==='list')output(e,n,s,['/config/running.json',...operations(n).files.map(f=>f.path)].join('\n'));else if(r.op==='get')output(e,n,s,'',{file:true,localPath:r.localPath,content:readFile(n,r.path)});else if(r.op==='put'){writeFile(e,n,r.path,r.content);output(e,n,s,'전송 완료: '+r.path);}else throw Error('지원하지 않는 파일 동작입니다.');}catch(error){output(e,n,s,error.message);}}
export function remoteTimeout(e,{origin,id,phase,request}){const c=active(e).get(origin);if(c?.id===id&&c.phase===phase&&(!request||c.request===request)){active(e).delete(origin);const j=e.jobs.get(id);if(j)j.status='done';e.say(origin,'원격 응답 시간 초과: 경로·방화벽·서비스를 확인하세요.');}}
export function remoteStatus(e,n){return [...expire(e,n).values()].map(s=>({id:s.id,source:s.peer,user:s.user||'',authenticated:s.authenticated,transport:s.transport,last:s.last}));}
export function remoteCommand(e,n,line){
    let t=lex(line);if(n.profile==='ios'&&t[0]==='ssh'&&t[1]==='-l'&&t.length===4)t=['ssh',t[2]+'@'+t[3]];let cmd=(t[0]||'').toLowerCase();
    if(cmd==='mstsc'||cmd==='mstsc.exe'){need(n.profile==='windows'&&t.length===2,'Windows CMD/PowerShell에서 mstsc /v:IPv4[:포트]를 사용하세요.');const m=/^\/v:(\d+\.\d+\.\d+\.\d+)(?::(\d+))?$/i.exec(t[1]);need(m,'mstsc /v:IPv4[:포트] 형식입니다.');return {text:remoteConnect(e,n,{target:m[1],port:m[2]?Number(m[2]):3389,user:'',transport:'rdp'})};}
    if(['ssh','telnet','sftp','scp'].includes(cmd)){
        if(cmd==='telnet'){need([2,3].includes(t.length),'telnet IPv4 [포트] 형식입니다.');return {text:remoteConnect(e,n,{target:t[1],user:'',transport:'telnet',port:t[2]?Number(t[2]):23})};}
        if(cmd==='scp'){need(t.length===3,'scp 사용자@IP:/원격경로 /로컬경로 또는 반대 방향입니다.');const parse=x=>/^([A-Za-z][\w-]{0,23})@(\d+\.\d+\.\d+\.\d+):(.+)$/.exec(x),from=parse(t[1]),to=parse(t[2]);need(!!from!==!!to,'한쪽만 원격 경로로 지정하세요.');const r=from||to;return {text:remoteConnect(e,n,{target:r[2],user:r[1],transfer:from?{op:'get',path:r[3],localPath:t[2]}:{op:'put',path:r[3],content:readFile(n,t[1])}})};}
        let port;if(t[1]==='-p'){port=Number(t[2]);t=[t[0],...t.slice(3)];}need(t.length===2,'ssh [-p 포트] 사용자@IP 또는 sftp 사용자@IP 형식입니다.');const m=/^([A-Za-z][\w-]{0,23})@(\d+\.\d+\.\d+\.\d+)$/.exec(t[1]);need(m,'사용자@IPv4 주소를 지정하세요.');return {text:remoteConnect(e,n,{target:m[2],user:m[1],port,transfer:cmd==='sftp'?{sftp:true}:null})};
    }
    if(['enter-pssession','invoke-command'].includes(cmd)){need(n.profile==='windows'&&session(e,n).shell==='powershell','PowerShell에서 실행하세요.');const get=key=>{const i=t.findIndex(x=>x.toLowerCase()===key.toLowerCase());return i>=0?t[i+1]:'';};const target=get('-ComputerName')||get('-HostName');const user=get('-Credential')||get('-UserName');need(target&&user,'-ComputerName IP -Credential 사용자 또는 -HostName IP -Credential 사용자를 지정하세요.');let once='';if(cmd==='invoke-command'){const m=/-ScriptBlock\s*\{\s*([^{};]+?)\s*\}\s*$/i.exec(line);need(m,'-ScriptBlock { 단일 지원 명령 } 형식입니다.');once=m[1];}return {text:remoteConnect(e,n,{target,user,transport:t.some(x=>x.toLowerCase()==='-hostname')?'ssh':'winrm',once})};}
    if(cmd==='enable-psremoting'){need(n.profile==='windows','Windows 호스트 명령입니다.');update(e,n,x=>{x.operations??=defaultOperations();x.operations.management.winrm=true;if(!x.windows.rules.some(r=>r.name==='SimWinRM'))x.windows.rules.push({name:'SimWinRM',displayName:'Virtual WinRM',enabled:true,direction:'Inbound',action:'Allow',profiles:['Any'],protocol:'TCP',localAddress:['Any'],remoteAddress:['Any'],localPort:['5985'],remotePort:['Any'],icmpType:['Any'],interfaces:['Any']});});return {text:'가상 WinRM과 TCP 5985 허용 규칙을 켰습니다. 관리 계정을 설정하세요.'};}
    return null;
}

export function remoteCapture(e,n,id,text){const s=e.rt(n).remoteSessions?.get(id);if(s)output(e,n,s,text);}
