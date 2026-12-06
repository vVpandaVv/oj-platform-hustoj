const esc=value=>String(value??'').replace(/[&<>"']/g,char=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[char]));
const number=value=>Number.isFinite(Number(value))?Number(value):0;
export const hardwareHex=(value,bits=16)=>value===null||value===undefined?'—':'0x'+(number(value)&(bits===8?255:65535)).toString(16).toUpperCase().padStart(bits===8?2:4,'0');
export const hardwareBits=(value,bits=16)=>(number(value)&(bits===8?255:65535)).toString(2).padStart(bits,'0');
const signed=value=>number(value)&32768?(number(value)&65535)-65536:number(value)&65535;
const accessNames={read:'읽기',write:'쓰기',execute:'실행'};
export {wordLabel as hardwareWordLabel};
function wordLabel(value,advanced=false){
    const decimal=signed(value);
    return advanced && decimal!==value ? `부호 있음 ${decimal} · 부호 없음 ${value} (${hardwareHex(value)})` : String(decimal);
}
export function hardwareCaption(state,advanced=false){
    if(state.fault)return state.fault.message;
    if(state.last?.kind==='alu'&&state.alu?.result!=null)return `${state.alu.operation} · AC ← ${wordLabel(state.alu.result,advanced)}`;
    const bus=state.buses;
    if(state.last?.transfers?.some(t=>t.to==='OUTPUT'))return `출력 ← ${wordLabel(bus.data,advanced)}`;
    if(state.last?.transfers?.some(t=>t.from==='INPUT'&&t.to==='AC'))return `입력 → AC ${wordLabel(bus.data,advanced)}`;
    return displayName(state.last?.label??'명령 인출 준비');
}
// MAR and the physical-address latch can belong to different requests. Only an
// actual translation or memory access grants the current request a physical address.
function translation(view){
    const s=view.state, last=s.last, paging=view.config.memoryMode==='paging';
    const span=paging?view.config.pageSize:64;
    const addressFault=['SEGMENT_LIMIT','PROTECTION','OUT_OF_MEMORY','ADDRESS_RANGE','UNMAPPED_PHYSICAL'].includes(s.fault?.code);
    const resume=s.io?.resumeStage??s.stage;
    const translating=resume==='fetch-translate'||resume==='operand-translate';
    const loading=s.io && s.io.kind!=='writeback';
    const completedLoad=transfers(s).some(t=>t.from==='DISK'&&t.to==='RAM'&&t.count);
    let status='idle';
    if(addressFault)status='fault';
    else if(loading)status='loading';
    else if(completedLoad && translating)status='retry';
    else if(translating)status='request';
    else if(last.kind==='translate'||last.kind==='memory'||['fetch-read','decode','operand-read','store-data','store-write'].includes(resume))status='resolved';
    const logical=addressFault&&Number.isInteger(s.fault.address)?s.fault.address:s.regs.MAR;
    const index=Math.floor(logical/span),offset=logical%span;
    const unit=(paging?s.pages:s.segments)[index];
    const fetch=resume.startsWith('fetch-')||resume==='decode';
    const access=fetch?'execute':s.decoded?.name==='STA'?'write':'read';
    const physical=status==='resolved'?s.regs.PAR:null;
    return {status,paging,span,logical,index,offset,unit,physical,access};
}
const addressStatus={idle:'주소 요청 대기',request:'표 조회 대기',loading:'반입 대기',retry:'반입 완료 · 재조회 대기',fault:'접근 불가'};
const labels={system:{title:'컴퓨터 전체',subtitle:'장치 구조'},cpu:{title:'CPU 내부',subtitle:'레지스터·ALU·버스'},memory:{title:'메모리',subtitle:'논리 주소 → 물리 주소'},storage:{title:'디스크',subtitle:'가상 메모리의 보조 저장소'},input:{title:'입력장치',subtitle:'입력 큐'},output:{title:'출력장치',subtitle:'OUT 명령의 결과'},bus:{title:'시스템 버스',subtitle:'주소·데이터·제어'},communication:{title:'시스템 버스',subtitle:'주소·데이터·제어'}};
export const hardwareInfo=device=>({...labels[device]??labels.system});
const phases={'fetch-address':'명령 주소','fetch-translate':'명령 주소 변환','fetch-read':'명령 읽기',decode:'명령 해석','operand-address':'피연산자 주소','operand-translate':'데이터 주소 변환','operand-read':'데이터 읽기',execute:'실행','store-data':'저장할 값','store-write':'메모리 쓰기','io-wait':'디스크 반입 대기'};
const registerInfo={PC:['프로그램 카운터',8],AC:['누산기',16],IR:['명령 레지스터',16],MAR:['메모리 주소',8],MDR:['메모리 버퍼 · MDR',16],PAR:['물리 주소',8],FLAGS:['상태 플래그',16],SC:['제어 단계',8]};
const btn=(action,label,attrs='')=>{
    if(['hardware-program','hardware-mode','hardware-input','hardware-flush'].includes(action)||action==='hardware-device'&&!/class="[^"]*\bosh-node\b/.test(attrs))attrs=/class="([^"]*)"/.test(attrs)?attrs.replace(/class="([^"]*)"/,'class="ojp-button $1"'):'class="ojp-button" '+attrs;
    return `<button type="button" data-action="${action}" ${attrs}>${label}</button>`;
};
const inspect=(kind,id,label,attrs='')=>btn('hardware-inspect',label,`data-kind="${kind}" data-id="${esc(id)}" ${attrs}`);
const device=(id,label,attrs='')=>btn('hardware-device',label,`data-device="${id}" ${attrs}`);
const panel=(title,body,extra='')=>`<section class="osh-panel"><div class="osh-panel-head"><h3>${esc(title)}</h3>${extra}</div>${body}</section>`;
const tag=(value,label)=>`<span class="osh-stat"><b>${esc(value)}</b><small>${esc(label)}</small></span>`;
const normal=value=>String(value??'').toUpperCase().replace(/\[.*$/,'').replace(/[ -]/g,'');
const displayName=value=>String(value??'').replaceAll('MDR','MBR').replaceAll('PAR','PA');
const transfers=s=>s.last?.transfers??[];
const changed=(s,reg)=>(s.last?.changedRegs??[]).includes(reg);
const active=(s,from,to)=>transfers(s).some(t=>normal(t.from)===normal(from)&&normal(t.to)===normal(to));
const touched=(s,id)=>transfers(s).some(t=>normal(t.from)===normal(id)||normal(t.to)===normal(id));
const phase=s=>s.status==='halted'?'실행 완료':s.status==='fault'?'접근 오류':s.status==='waiting'?'입력 대기':s.status==='limit'?'실행 한도':s.io?.kind==='writeback'?'디스크 기록 중':phases[s.stage]??s.stage??'준비';
const pageClass=index=>'osh-unit-'+Math.abs(number(index))%5;
const iconPaths={cpu:'<rect x="9" y="9" width="22" height="22" rx="3"/><rect x="15" y="15" width="10" height="10"/><path d="M14 3v6m6-6v6m6-6v6M14 31v6m6-6v6m6-6v6M3 14h6m-6 6h6m-6 6h6M31 14h6m-6 6h6m-6 6h6"/>',memory:'<rect x="3" y="10" width="34" height="21" rx="3"/><path d="M9 31v5m7-5v5m8-5v5m7-5v5M9 16h6v8H9zm10 0h6v8h-6zm10 0h3v8h-3z"/>',storage:'<path d="M8 5h24l4 24v6H4v-6L8 5zM4 27h32M10 31h2m4 0h2"/><ellipse cx="20" cy="16" rx="8" ry="5"/><path d="m20 16 7-4"/>',input:'<rect x="3" y="9" width="34" height="23" rx="3"/><path d="M8 15h3m4 0h3m4 0h3m4 0h3M8 21h3m4 0h3m4 0h3m4 0h3M12 27h16"/>',output:'<rect x="3" y="5" width="34" height="25" rx="3"/><path d="M20 30v6m-9 0h18M9 13l5 4-5 4m10 0h9"/>',bus:'<path d="M4 11h32M4 20h32M4 29h32m-7-22 7 4-7 4M11 16l-7 4 7 4m18 1 7 4-7 4"/>'};
const icon=id=>`<svg viewBox="0 0 40 40" fill="none" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" stroke-linecap="round" aria-hidden="true">${iconPaths[id]??iconPaths.bus}</svg>`;
const caption=(s,advanced=false)=>`<div class="osh-caption ${s.status==='fault'?'is-error':''}"><span class="osh-led ${transfers(s).length?'is-active':''}"></span><p>${esc(hardwareCaption(s,advanced))}</p><span>${s.time??0} μ틱</span></div>`;
function transferTrail(s){return `<div class="osh-transfer-trail" aria-label="이번 마이크로 틱의 실제 전송">${transfers(s).length?transfers(s).map(t=>`<span class="osh-transfer osh-transfer-${esc(t.kind)}"><b>${esc(displayName(t.from))}</b><i aria-hidden="true">→</i><b>${esc(displayName(t.to))}</b>${t.value!==null&&t.value!==undefined?`<code>${typeof t.value==='number'?hardwareHex(t.value,t.kind==='address'?8:16):esc(t.value)}</code>`:''}</span>`).join(''):'<span class="osh-muted">버스 전송 대기</span>'}</div>`;}
function busStrip(s){const b=s.buses??{};return `<div class="osh-buses" aria-label="시스템 버스 값">${[['address','주소 버스 · ADDR',hardwareHex(b.address,8)],['data','데이터 버스 · DATA',hardwareHex(b.data)],['control','제어 버스 · CTRL',b.control??'IDLE']].map(([kind,label,value])=>inspect('bus',kind,`<span>${label}</span><b>${esc(value)}</b>`,`class="osh-bus osh-bus-${kind} ${b.active&&b[kind]!==null&&b[kind]!=='IDLE'?'is-active':''}" aria-label="${label} 자세히"`)).join('')}</div>`;}
function overview(view){const s=view.state,c=view.config,f=translation(view),units=c.memoryMode==='segmentation'?s.segments:s.pages,io=s.io;
    const nodes=[['input','입력장치',`${s.input?.length??0}개 대기`,'IN'],['cpu','CPU',hardwareHex(s.regs.PC,8),phase(s)],['output','출력장치',s.output?.length?wordLabel(s.output.at(-1),view.advanced):'출력 대기','OUT'],['storage','디스크',io?`${io.remaining}틱 남음`:c.memoryMode==='segmentation'?'세그먼트 이미지':'페이지 이미지',io?(io.kind==='writeback'?'기록 중':'반입 중'):'보조 저장소'],['memory','메모리',`${units?.filter(u=>u.present).length??0}개 상주`,f.status==='idle'?addressStatus.idle:`논리 ${f.logical} → ${f.physical===null?addressStatus[f.status]:'물리 '+f.physical}`],['bus','시스템 버스',s.buses?.control??'IDLE','주소·데이터·제어']];
    return `<div class="osh-system" data-hardware-view="system"><div class="osh-system-map"><svg viewBox="0 0 1000 440" preserveAspectRatio="none" aria-hidden="true"><path d="M166 150V220H834V150M500 150V290M166 290V220M834 290V220"/></svg>${nodes.map(([id,title,value,sub])=>{const moving=id==='cpu'?transfers(s).length>0:id==='memory'?touched(s,'RAM')||touched(s,'PAR'):id==='storage'?Boolean(io):id==='input'?touched(s,'INPUT'):id==='output'?touched(s,'OUTPUT'):Boolean(s.buses?.active);const contents=`<span class="osh-system-icon">${icon(id)}</span><strong>${title}</strong><b>${esc(value)}</b><small>${esc(sub)}</small>`;return id==='bus'?inspect('bus','system',contents,`class="osh-system-node osh-node-bus ${moving?'is-active':''}" aria-label="시스템 버스 자세히"`):device(id,contents,`class="osh-system-node osh-node-${id} ${moving?'is-active':''}" aria-label="${title} 내부 보기"`);}).join('')}<div class="osh-system-bridge">주소 · 데이터 · 제어</div></div>${caption(s,view.advanced)}</div>`;
}
export function hardwareCommonBus(s){
    if(s.commonBus)return s.commonBus;
    const paths=transfers(s),has=(from,to)=>paths.some(t=>t.from===from&&t.to===to),loads=[];let source=null,select=0;
    if(has('PC','MAR')){source='PC';select=2;loads.push('MAR');}
    else if(has('IR','MAR')||has('IR','PC')){source='IR';select=5;loads.push(has('IR','MAR')?'MAR':'PC');}
    else if(has('RAM','DATA_BUS')&&has('DATA_BUS','MDR')){source='RAM';select=7;loads.push('MDR');}
    else if(has('MDR','IR')){source='MDR';select=3;loads.push('IR');}
    else if(has('AC','MDR')){source='AC';select=4;loads.push('MDR');}
    else if(has('MDR','DATA_BUS')&&has('DATA_BUS','RAM')){source='MDR';select=3;loads.push('RAM');}
    return {source,select,value:source==='RAM'?s.buses?.data??0:source?s.regs[source]??0:0,loads,increment:has('PC','PC')?['PC']:[],active:source!==null};
}
function manoRegister(s,id,bus){const names={MAR:'AR · MAR',PC:'PC',MDR:'DR · MBR',AC:'AC',IR:'IR'},loaded=(bus.loads??[]).includes(id)||id==='AC'&&(active(s,'ALU','AC')||active(s,'INPUT','AC')),increment=(bus.increment??[]).includes(id),bits=['MAR','PC'].includes(id)?8:16;return inspect('register',id,`<span class="osh-mano-register-label"><b>${names[id]}</b><small>${bits}비트 · ${registerInfo[id][0]}</small></span><span class="osh-mano-register-value"><strong>${hardwareHex(s.regs[id],bits)}</strong><small>${id==='AC'&&signed(s.regs.AC)<0?`부호 ${signed(s.regs.AC)} / 무부호 ${s.regs.AC}`:number(s.regs[id])}</small></span><span class="osh-mano-signals"><i class="${loaded?'is-set':''}">LD ${loaded?1:0}</i>${id==='PC'?`<i class="${increment?'is-set':''}">INR ${increment?1:0}</i>`:''}</span>`,`class="osh-mano-register osh-mano-register-${id.toLowerCase()} ${changed(s,id)?'is-changed':''}" aria-label="${id==='MDR'?'MBR':id} ${registerInfo[id][0]} 자세히"`);}
function commonBusWires(s,bus,compact=false){
    const width=compact?600:1000,left=compact?120:310,right=compact?390:550,spine=compact?48:180,muxLeft=compact?498:750,muxCenter=compact?543:800,memoryRight=compact?390:600,memoryTurn=compact?450:690,aluLeft=compact?414:590,aluCenter=compact?447:645,aluRight=compact?480:700;
    const rows=[['MAR',1,180],['PC',2,265],['MDR',3,350],['AC',4,435],['IR',5,520]],paint=(path,kind,isActive=false,arrow=false)=>`<path d="${path}" class="osh-mano-wire osh-mano-wire-${kind} ${isActive?'is-active':''}" ${arrow?'marker-end="url(#osh-mano-'+(compact?'small':'wide')+'-'+kind+')"':''}/>`;
    let wires=paint(`M${muxCenter} 610V640H${spine}V60`,'common',bus.active);
    wires+=paint(`M${spine} 60H${left}`,'common',bus.active&&(bus.loads??[]).includes('RAM'),true);
    wires+=paint(`M${memoryRight} 95H${memoryTurn}V130H${muxLeft}`,'source',bus.active&&bus.source==='RAM');
    for(const [id,,y] of rows){wires+=paint(`M${right} ${y}H${muxLeft}`,'source',bus.active&&bus.source===id);if(id!=='AC')wires+=paint(`M${spine} ${y}H${left}`,'common',bus.active&&(bus.loads??[]).includes(id),true);}
    const sourceY={RAM:130,MAR:180,PC:265,MDR:350,AC:435,IR:520}[bus.source];if(bus.active&&sourceY!==undefined)wires+=paint(`M${muxLeft} ${sourceY}H${muxCenter}V610`,'common',true);
    wires+=paint(`M${right} 350H${aluCenter}V375`,'local',active(s,'MDR','ALU'),true);
    wires+=paint(`M${right} 435H${aluLeft-15}V402H${aluLeft}`,'local',active(s,'AC','ALU'),true);
    wires+=paint(`M${aluCenter} 430V474H${left-17}V435H${left}`,'local',active(s,'ALU','AC'),true);
    return `<svg class="osh-mano-wires ${compact?'osh-mano-wires-small':'osh-mano-wires-wide'}" viewBox="0 0 ${width} 665" preserveAspectRatio="none" aria-hidden="true"><defs>${['common','local'].map(kind=>`<marker id="osh-mano-${compact?'small':'wide'}-${kind}" viewBox="0 0 8 8" refX="7" refY="4" markerWidth="6" markerHeight="6" orient="auto"><path d="M0 0L8 4L0 8z" class="osh-mano-arrow-${kind}"/></marker>`).join('')}</defs>${wires}</svg>`;
}
function cpu(view){
    const s=view.state,c=view.config,r=s.regs,bus=hardwareCommonBus(s),bits=number(bus.select).toString(2).padStart(3,'0'),physical=translation(view).physical,access=s.buses?.control??'IDLE',word=s.ram[physical],sourceName={MAR:'AR · MAR',PC:'PC',MDR:'DR · MBR',AC:'AC',IR:'IR',RAM:'Memory'}[bus.source]??'선택 없음';
    const memory=()=>inspect('ram',physical,`<span class="osh-mano-memory-name">${icon('memory')}<b>Memory</b><small>${c.physicalWords} × 16비트</small></span><span class="osh-mano-memory-word"><small>주소 ${hardwareHex(physical,8)}</small><strong>${hardwareHex(word)}</strong></span><span class="osh-mano-memory-signals"><i class="${access==='READ'?'is-set':''}">Read</i><i class="${access==='WRITE'?'is-set':''}">Write</i></span>`,`class="osh-mano-memory" ${physical===null?'disabled':''} aria-label="현재 물리 메모리 워드 자세히"`);
    const sourceRows=[['RAM',7,130],['MAR',1,180],['PC',2,265],['MDR',3,350],['AC',4,435],['IR',5,520]];
    return `<div class="osh-device" data-hardware-view="cpu">${panel('공통 버스 · CPU 데이터 경로',`<div class="osh-mano-address-lane" aria-label="독립된 메모리 주소 경로"><span><small>AR · MAR</small><b>${hardwareHex(r.MAR,8)}</b></span><i>→</i><span class="${s.last?.kind==='translate'?'is-active':''}"><small>MMU</small><b>${c.memoryMode==='segmentation'?'세그먼트':'페이지'}</b></span><i>→</i>${inspect('bus','address',`<small>PA · 물리 주소</small><b>${hardwareHex(physical,8)}</b>`)}<i>→</i><span><small>Memory</small><b>Address</b></span></div><div class="osh-mano-canvas" data-bus-source="${bus.source??'none'}" data-bus-select="${bus.select}" data-bus-active="${Boolean(bus.active)}">${commonBusWires(s,bus)}${commonBusWires(s,bus,true)}${memory()}${['MAR','PC','MDR','AC','IR'].map(id=>manoRegister(s,id,bus)).join('')}<div class="osh-mano-mux"><b>MUX</b><small>1개<br>선택</small></div>${sourceRows.map(([id,port,y])=>`<span class="osh-mano-port ${bus.active&&bus.source===id?'is-active':''}" style="top:${y/665*100}%" aria-label="버스 입력 ${port}: ${id==='MDR'?'MBR':id}">${port}</span>`).join('')}<div class="osh-mano-alu ${s.last?.kind==='alu'?'is-active':''}"><b>ALU</b><small>${esc(s.alu?.operation??'대기')}</small></div><span class="osh-mano-bus-label ${bus.active?'is-active':''}">16비트 공통 버스</span></div><div class="osh-mano-selection" aria-label="공통 버스 선택 신호"><span><small>선택 입력</small><b>${sourceName}${bus.active?' · '+bus.select:''}</b></span><div class="osh-mano-select-bits">${[2,1,0].map((bit,i)=>`<span class="${bits[i]==='1'?'is-set':''}"><small>S${bit}</small><b>${bits[i]}</b></span>`).join('')}</div><span><small>공통 버스 값</small><b>${bus.active?hardwareHex(bus.value):'IDLE'}</b></span></div><div class="osh-mano-control-lane"><div><small>제어장치 · SC ${number(r.SC)}</small><b>${esc(s.decoded?.name??'인출 준비')}</b><span>${esc(phase(s))}</span></div><div><small>ALU의 로컬 경로</small><b>${s.alu?.result!==null&&s.alu?.result!==undefined?`${signed(s.alu.left)} ${esc(s.alu.operation)} ${signed(s.alu.right)} → ${wordLabel(s.alu.result,true)}`:'DR / AC → ALU → AC'}</b></div>${inspect('register','FLAGS',`<small>FLAGS</small>${[['Z',1],['N',2],['C',4]].map(([name,mask])=>`<span class="${r.FLAGS&mask?'is-set':''}">${name} ${r.FLAGS&mask?1:0}</span>`).join('')}`,'class="osh-mano-flags"')}</div>${busStrip(s)}<div class="osh-instruction-word"><span>IR</span><div><small>명령 코드</small><code>${hardwareBits(r.IR).slice(0,4)}</code></div><div><small>주소·상수</small><code>${hardwareBits(r.IR).slice(4)}</code></div><b>${esc(s.decoded?.name??'명령 대기')}${s.decoded?.operand!==undefined?' '+s.decoded.operand:''}</b></div>${transferTrail(s)}`,`<span class="osh-phase">${s.status==='paused'?'다음 · ':''}${esc(phase(s))}</span>`)}${caption(s,true)}<div class="osh-related">${btn('hardware-program','명령어·데이터 편집')}${device('memory','주소 변환 보기 →')}${device('storage','페이지·세그먼트 반입 →')}</div></div>`;
}

function addressTranslation(view,advanced=false){
    const s=view.state, f=translation(view), prefix=f.paging?'P':'S', tableName=f.paging?'페이지 표':'세그먼트 표';
    if(f.status==='idle')return '<p class="osh-io-idle">주소 요청 대기 · CPU가 다음 주소를 보내면 표에서 찾습니다.</p>';
    const access=accessNames[f.access], row=f.unit, validOffset=row&&f.offset<row.length;
    const requested=f.status==='request', resolved=f.physical!==null;
    const parts=f.paging?`페이지 ${f.index} · 변위 ${f.offset}`:`세그먼트 ${f.index} · 변위 ${f.offset}`;
    const split=`${f.logical} = ${f.index} × ${f.span} + ${f.offset}`;
    const bits=hardwareBits(f.logical,8),cut=f.paging?4:2;
    const input=`<div class="osh-address"><small>논리 주소 · ${f.access==='execute'?'명령 인출':access}</small><strong>${esc(f.logical)}</strong><span>${parts}</span><span>${split}</span>${advanced?`<code>${bits.slice(0,cut)} | ${bits.slice(cut)}</code>`:''}</div>`;
    const frame=row?.present?'F'+row.frame:'—',base=row?.present?row.base:'—';
    const lookup=row?inspect(f.paging?'page':'segment',f.index,`<small>${tableName} · ${requested?'찾을 행':'조회 행'}</small><strong>${prefix}${f.index}</strong><span>${f.paging?'프레임 '+frame:'기준 '+base+' · 길이 '+row.limit}</span><span>${row.present?'RAM에 있음':`디스크에 있음 (${row.diskStart}–${row.diskStart+row.length-1})`} · ${access} ${row[f.access]?'허용':'불가'}</span>`,`class="osh-address-unit ${pageClass(f.index)}" aria-label="${tableName} ${prefix}${f.index} 행 자세히"`):'<div class="osh-address-unit"><strong>해당 행 없음</strong></div>';
    let detail='';
    if(resolved)detail=f.paging?`F${row.frame} · ${row.frame} × ${f.span} + ${f.offset} = ${f.physical}`:`기준 ${row.base} + 변위 ${f.offset} = ${f.physical}`;
    else if(f.status==='fault')detail=s.fault.message;
    else if(f.status==='loading')detail=`${s.io.remaining} 마이크로 틱 남음`;
    else if(f.status==='retry')detail='갱신된 표의 같은 행을 다시 읽습니다.';
    else detail='MMU에 보낼 주소를 준비했습니다.';
    const bounds=!f.paging&&row&&!requested?`<span>변위 ${f.offset} ${validOffset?'&lt;':'≥'} 길이 ${row.limit} · ${validOffset?'범위 안':'범위 밖'}</span>`:'';
    const result=`<div class="osh-address ${resolved?'is-active':'is-waiting'}"><small>물리 주소 · PA</small><strong>${resolved?'물리 주소 '+f.physical:addressStatus[f.status]}</strong><span>${esc(detail)}</span>${bounds}</div>`;
    const arrow='<span class="osh-next" aria-hidden="true">→</span>';
    return `<div class="osh-translation" data-translation-status="${f.status}" data-request-row="${f.index}">${input}${arrow}${lookup}${arrow}${result}</div>`;
}
function unitTable(view){
    const f=translation(view), units=f.paging?view.state.pages:view.state.segments;
    const target=f.status==='idle'?null:f.index;
    const row=u=>{
        const current=u.index===target;
        const name=(f.paging?'P':'S')+u.index;
        const mark=current?`<small>${f.status==='request'?'찾을 행':'조회 행'}</small>`:'';
        const action=inspect(f.paging?'page':'segment',u.index,name+mark,`class="osh-table-entry" aria-label="${name} 매핑 자세히" ${current?'aria-current="true"':''}`);
        const location=u.present?(f.paging?'F'+u.frame:u.base):'—';
        const permissions=[u.read?'읽기':'',u.write?'쓰기':'',u.execute?'실행':''].filter(Boolean).join('·');
        return `<tr class="${pageClass(u.index)}" ${current?'data-current-row="true"':''}><th scope="row">${action}</th><td>${u.present?'상주':'비상주'}${u.dirty?' · 변경':''}</td><td>${location}</td>${f.paging?'':`<td>${u.limit}</td>`}<td>${permissions}</td></tr>`;
    };
    return `<div class="osh-mapping-table osh-unit-table"><table aria-label="${f.paging?'페이지 표':'세그먼트 표'}"><thead><tr><th scope="col">행</th><th scope="col">상태</th><th scope="col">${f.paging?'프레임':'기준'}</th>${f.paging?'':'<th scope="col">길이</th>'}<th scope="col">권한</th></tr></thead><tbody>${units.map(row).join('')}</tbody></table></div>`;
}
function ram(view){const s=view.state,c=view.config,paging=c.memoryMode==='paging',physical=translation(view).physical;const cells=(start,length)=>Array.from({length},(_,i)=>{const addr=start+i,value=s.ram[addr];return inspect('ram',addr,'',`class="osh-memory-cell ${value!==null?'is-filled':''} ${physical===addr?'is-selected':''}" title="물리 주소 ${addr}: ${hardwareHex(value)}" aria-label="물리 주소 ${addr} 값 ${hardwareHex(value)}"`);}).join('');
    if(paging)return `<div class="osh-ram-frames">${s.frames.map(f=>`<div class="osh-frame ${f.page!==null?pageClass(f.page):''} ${physical!==null&&physical>=f.index*c.pageSize&&physical<(f.index+1)*c.pageSize?'is-selected':''}"><div><b>F${f.index}</b><small>${f.page!==null?'P'+f.page:'빈 프레임'}</small></div><div class="osh-memory-cells">${cells(f.index*c.pageSize,c.pageSize)}</div><span>${f.index*c.pageSize}–${(f.index+1)*c.pageSize-1}</span></div>`).join('')}</div>`;
    const used=s.segments.filter(seg=>seg.present).sort((a,b)=>a.base-b.base);let cursor=0;const regions=[];for(const seg of used){if(cursor<seg.base)regions.push({start:cursor,length:seg.base-cursor,index:null});regions.push({start:seg.base,length:seg.length,index:seg.index,name:seg.name});cursor=seg.base+seg.length;}if(cursor<c.physicalWords)regions.push({start:cursor,length:c.physicalWords-cursor,index:null});return `<div class="osh-segment-memory">${regions.map(region=>`<div class="osh-memory-region ${region.index!==null?pageClass(region.index):'is-free'}" style="--osh-length:${region.length}"><div><b>${region.index!==null?'S'+region.index+' · '+esc(region.name):'빈 영역'}</b><span>${region.start}–${region.start+region.length-1} · ${region.length}워드</span></div><div class="osh-memory-cells">${cells(region.start,region.length)}</div></div>`).join('')}</div>`;
}
function ioTransfer(view,details=true){
    const s=view.state, io=s.io, completed=transfers(s).find(t=>t.count&&['RAM','DISK'].includes(t.from)&&['RAM','DISK'].includes(t.to));
    if(!io&&!completed)return '<div class="osh-io-idle">디스크 전송 없음</div>';
    const writing=io?io.kind==='writeback':completed.from==='RAM';
    const paging=view.config.memoryMode==='paging',index=io?.index??(paging?s.last.page:s.last.segment);
    const row=(paging?s.pages:s.segments)[index],count=io?.length??row?.length;
    if(!Number.isInteger(index)||!row)return '<div class="osh-io-idle">디스크 전송 완료</div>';
    const diskStart=io?(writing?io.targetStart:io.sourceStart):row.diskStart;
    const ramStart=io?(writing?io.sourceStart:io.targetStart):(paging?row.frame*view.config.pageSize:row.base);
    const ram=`RAM ${paging?'F'+ramStart/view.config.pageSize:'기준 '+ramStart}`;
    const disk=`디스크 ${paging?'P':'S'}${index}`;
    const endpoint=(label,start)=>`<span class="osh-io-unit ${pageClass(index)}"><b>${label}</b><small>워드 ${start}–${start+count-1}</small></span>`;
    const from=writing?endpoint(ram,ramStart):endpoint(disk,diskStart);
    const to=writing?endpoint(disk,diskStart):endpoint(ram,ramStart);
    const direction=writing?'RAM → 디스크':'디스크 → RAM';
    const progress=io?`<progress max="${io.total}" value="${io.total-io.remaining}" aria-label="디스크 전송 진행"></progress><small>${io.remaining} 마이크로 틱 남음 · ${count}워드</small>`:`<small>${count}워드 전송 완료</small>`;
    const sample=details&&Array.isArray(completed?.words)?`<code>${completed.words.slice(0,4).map(value=>hardwareHex(value)).join(' · ')}</code>`:'';
    return `<div class="osh-io-transfer">${from}<div><b>${direction}</b>${progress}${sample}</div>${to}</div>`;
}
const profileControls=view=>`<div class="osh-profile-controls" role="group" aria-label="주소 변환 구조">${['paging','segmentation'].map(mode=>btn('hardware-mode',mode==='paging'?'페이징':'세그먼테이션',`data-mode="${mode}" aria-pressed="${view.config.memoryMode===mode}"`)).join('')}</div>`;
function memory(view){const s=view.state,paging=view.config.memoryMode==='paging';return `<div class="osh-device" data-hardware-view="memory">${panel('주소 변환',addressTranslation(view,true),`${profileControls(view)}`)}<div class="osh-memory-columns">${panel(paging?'페이지 표':'세그먼트 표',unitTable(view))}${panel(paging?'물리 프레임':'물리 메모리의 연속 영역',ram(view),`<span class="osh-muted">${view.config.physicalWords}워드</span>`)}</div>${panel('디스크 ↔ RAM',ioTransfer(view),device('storage','디스크 내용 보기 →'))}${caption(s,true)}</div>`;}
function diskUnits(view){const s=view.state,c=view.config,paging=c.memoryMode==='paging',units=paging?s.disk.pages:s.disk.segments,liveUnits=paging?s.pages:s.segments,f=translation(view),index=s.io?.index??(paging?s.last?.page:s.last?.segment)??(f.status==='idle'?view.selection:f.index);return `<div class="${paging?'osh-disk-pages':'osh-disk-segments'}">${units.map(unit=>{const resident=liveUnits[unit.index],start=unit.start??resident?.diskStart??0,length=unit.length??16,preview=s.disk.words.slice(start,start+Math.min(4,length));return inspect(paging?'page':'segment',unit.index,`<span class="osh-unit-label">${paging?'P':'S'}${unit.index}</span><strong>${paging?'고정 페이지':esc(unit.name??'세그먼트')}</strong><span>${start}–${start+length-1}</span><b>${length}워드</b><code>${preview.map(word=>hardwareHex(word).slice(2)).join(' ')}</code><small>${resident?.present?paging?'RAM F'+resident.frame:'RAM '+resident.base:'디스크에 보관'}${resident?.dirty?' · RAM 변경됨':''}</small>${view.selection===unit.index?'<small class="osh-disk-inspected">선택한 행</small>':''}`,`class="osh-disk-unit ${pageClass(unit.index)} ${index===unit.index?'is-selected':''}" style="--osh-length:${length}" aria-label="디스크 ${paging?'페이지':'세그먼트'} ${unit.index} 내용 보기"`);}).join('')}</div>`;}
function storage(view){const s=view.state,paging=view.config.memoryMode==='paging';return `<div class="osh-device" data-hardware-view="storage">${panel('가상 메모리의 디스크 이미지',`<div class="osh-disk-label">${paging?'<b>같은 크기</b><span>16워드씩 페이지로 분할</span>':'<b>서로 다른 크기</b><span>코드·데이터 등의 세그먼트로 분할</span>'}</div>${diskUnits(view)}`,`${profileControls(view)}`)}${panel('현재 반입·기록',ioTransfer(view),btn('hardware-flush','변경 내용 디스크에 기록'))}${panel('RAM의 대응 위치',ram(view),device('memory','주소 변환 보기 →'))}${caption(s,true)}</div>`;}
function input(view){const s=view.state;return `<div class="osh-device" data-hardware-view="input">${panel('입력 큐',`<div class="osh-input-path"><div class="osh-large-icon">${icon('input')}</div><div class="osh-word-queue">${s.input?.length?s.input.map((value,i)=>`<span><small>${i===0?'다음 입력':i+1}</small><b>${esc(wordLabel(value,true))}</b><code>${hardwareHex(value)}</code></span>`).join(''):'<span class="osh-muted">입력 대기</span>'}</div><span class="osh-next">→</span>${inspect('register','AC',`<small>AC</small><b>${hardwareHex(s.regs.AC)}</b>`,'class="osh-input-ac"')}</div><div class="osh-related">${btn('hardware-input','입력값 추가')}${btn('hardware-program','IN 명령 포함 프로그램 편집')}</div>`)}${transferTrail(s)}${caption(s,true)}</div>`;}
function output(view){const s=view.state;return `<div class="osh-device" data-hardware-view="output">${panel('출력장치',`<div class="osh-output-screen"><div>OUT · 출력 버퍼</div><pre>${esc(s.output?.map(value=>wordLabel(value,true)).join('\n')||'출력 대기')}</pre></div><div class="osh-related">${tag(s.output?.length??0,'실제 출력 횟수')}${device('cpu','OUT 실행 경로 →')}</div>`)}${transferTrail(s)}${caption(s,true)}</div>`;}
// These groups aggregate the controller's executed SC phase; they never advance or predict it.
const microStages=['fetch-address','fetch-translate','fetch-read','decode','operand-address','operand-translate','operand-read','execute','store-data','store-write','io-wait','halted'];
export function hardwareBasicPhase(s){if(!s.time)return null;const stage=microStages[s.regs.SC];if(stage?.startsWith('fetch-'))return 'fetch';if(stage==='decode')return 'decode';if(stage==='execute'||stage==='halted')return 'execute';if(stage==='io-wait')return (s.io?.resumeStage??s.stage).startsWith('fetch-')?'fetch':'move';return 'move';}
function basicRegister(s,id,activeRegister=false){
    const name=id==='MDR'?'MBR':id;
    const label={PC:'다음 명령 주소',AC:'계산한 값',IR:'가져온 명령',MAR:'찾을 주소',MDR:'주고받는 값'}[id];
    const instructionWord=id==='MDR'&&(s.stage==='decode'||active(s,'MDR','IR'));
    const value=instructionWord?hardwareHex(s.regs.MDR):id==='IR'&&s.decoded?s.decoded.name:id==='AC'||id==='MDR'?wordLabel(s.regs[id]):s.regs[id];
    return inspect('register',id,`<span>${name}<small>${label}</small></span><strong>${esc(value)}</strong>`,`class="osh-basic-register ${activeRegister?'is-changed':''}" data-register="${id}" data-register-value="${s.regs[id]}" aria-label="${name} ${label} 자세히"`);
}
function basicRegisters(s){
    const ids=['PC','AC','IR','MAR','MDR'];
    const involved=ids.filter(id=>touched(s,id));
    const others=ids.filter(id=>!involved.includes(id));
    const cards=(list,active)=>list.map(id=>basicRegister(s,id,active)).join('');
    const visible=involved.length?`<div class="osh-basic-registers osh-current-registers" aria-label="이번 단계의 레지스터">${cards(involved,true)}</div>`:'';
    return visible+(others.length?`<details class="osh-register-details"><summary>${involved.length?'다른 레지스터':'레지스터'} ${others.length}개 보기</summary><div class="osh-basic-registers" aria-label="나머지 레지스터">${cards(others,false)}</div></details>`:'');
}
function basicAluLabel(alu){if(['LDA','LDI'].includes(alu.operation))return `${signed(alu.result)} 값을 AC에 담았습니다.`;const symbol={ADD:'+',SUB:'−',AND:'AND',XOR:'XOR'}[alu.operation]??alu.operation;const left=signed(alu.left),right=signed(alu.right),result=signed(alu.result);const math=alu.operation==='ADD'?left+right:alu.operation==='SUB'?left-right:result;return math===result?`${left} ${symbol} ${right} = ${result}`:`${left} ${symbol} ${right} = ${math} · 16비트에 저장한 값 ${result}`;}
function basicCpu(view){const s=view.state,current=hardwareBasicPhase(s),steps=[['fetch','명령 읽기','메모리에서 가져오기'],['decode','명령 해석','무엇을 할지 확인'],['move','데이터 이동','필요한 값 읽기·쓰기'],['execute','계산·출력','연산하거나 결과 전달']];return `<div class="osh-device osh-basic-device" data-hardware-view="cpu"><section class="osh-basic-cpu" aria-label="CPU의 핵심 흐름"><div class="osh-basic-flow" data-active-step="${current??'none'}">${steps.map(([id,title,description],index)=>`<div class="osh-basic-step ${current===id?'is-active':''}" data-step="${id}"><span>${index+1}</span><strong>${title}</strong><small>${description}</small></div>${index<steps.length-1?'<i class="osh-basic-flow-arrow" aria-hidden="true">→</i>':''}`).join('')}</div><div class="osh-basic-now"><span>${s.status==='halted'?'실행 완료':s.status==='waiting'?'입력 대기':active(s,'PC','MAR')?'주소 복사':'해석한 명령'}</span><strong>${active(s,'PC','MAR')?'다음 명령의 주소를 PC에서 MAR로 복사':s.decoded?`${esc(s.decoded.name)}${['LDA','STA','ADD','SUB','LDI','JMP','JZ','AND','JN','XOR'].includes(s.decoded.name)?' '+s.decoded.operand:''}`:'명령을 기다립니다.'}</strong>${s.alu?.result!==null&&s.alu?.result!==undefined?`<b>${esc(basicAluLabel(s.alu))}</b>`:''}</div>${basicRegisters(s)}</section>${caption(s)}<div class="osh-related">${btn('hardware-program','프로그램 편집')}${device('memory','메모리에서 값 찾기 →')}${device('output','출력 결과 →')}</div></div>`;}

function basicRam(view){const s=view.state,c=view.config,physical=translation(view).physical;if(c.memoryMode==='paging')return `<div class="osh-basic-frames">${s.frames.map(f=>{const pending=s.io?.unit==='page'&&s.io.kind!=='writeback'&&s.io.targetStart/c.pageSize===f.index,index=f.page??(pending?s.io.index:null),highlight=physical!==null&&Math.floor(physical/c.pageSize)===f.index;return inspect(index!==null?'page':'ram',index??f.index*c.pageSize,`<span>F${f.index}</span><strong>${pending?'반입 중':index!==null?'P'+index:'빈 공간'}</strong><div class="osh-basic-frame-slots">${Array.from({length:c.pageSize},(_,i)=>`<i class="${s.ram[f.index*c.pageSize+i]!==null?'is-filled':''} ${physical===f.index*c.pageSize+i?'is-current':''}"></i>`).join('')}</div>`,`class="osh-basic-frame ${index!==null?pageClass(index):''} ${pending?'is-loading':''} ${highlight?'is-selected':''}" aria-label="물리 프레임 ${f.index} ${pending?'반입 중':index!==null?'페이지 '+index:'빈 공간'}"`);}).join('')}</div>`;
    const regions=s.segments.filter(u=>u.present).map(u=>({...u,start:u.base}));if(s.io?.unit==='segment'&&s.io.kind!=='writeback')regions.push({...s.segments[s.io.index],start:s.io.targetStart,pending:true});regions.sort((a,b)=>a.start-b.start);const spans=[];let at=0;for(const r of regions){if(at<r.start)spans.push(`<span class="is-empty" style="--osh-size:${r.start-at}"><small>빈 영역</small><b>${r.start-at}</b></span>`);spans.push(inspect('segment',r.index,`<small>S${r.index} · ${esc(r.name)}</small><b>${r.length}워드</b><span>${r.pending?'반입 중':r.start+'–'+(r.start+r.length-1)}</span>`,`class="${pageClass(r.index)} ${r.pending?'is-loading':''} ${physical!==null&&physical>=r.start&&physical<r.start+r.length?'is-current':''}" style="--osh-size:${r.length}" aria-label="RAM 세그먼트 ${r.index} ${r.length}워드"`));at=r.start+r.length;}if(at<c.physicalWords)spans.push(`<span class="is-empty" style="--osh-size:${c.physicalWords-at}"><small>빈 영역</small><b>${c.physicalWords-at}</b></span>`);return `<div class="osh-basic-segment-strip" aria-label="물리 메모리의 실제 연속 영역">${spans.join('')}</div>`;}
function basicRequest(view){
    const f=translation(view);
    const word=view.state.ram[f.physical];
    const data=f.physical===null?'':`<div class="osh-basic-read-value"><small>${f.access==='execute'?'이 주소의 명령 워드':'이 주소의 데이터 값'}</small>${inspect('ram',f.physical,f.access==='execute'?hardwareHex(word):wordLabel(word))}</div>`;
    return addressTranslation(view)+data;
}
function basicMemory(view){const s=view.state,paging=view.config.memoryMode==='paging',showIO=Boolean(s.io)||transfers(s).some(t=>t.count&&['RAM','DISK'].includes(t.from));return `<div class="osh-device osh-basic-device" data-hardware-view="memory">${panel('요청한 주소가 어디에 있을까요?',basicRequest(view),profileControls(view))}${panel(paging?'RAM · 같은 크기의 프레임':'RAM · 서로 다른 크기의 연속 영역',basicRam(view),`<span class="osh-muted">${view.config.physicalWords}워드</span>`)}${showIO?panel('디스크와 메모리 사이의 실제 이동',ioTransfer(view,false)):''}${caption(s)}<div class="osh-related">${device('cpu','CPU로 돌아가기 →')}${device('storage','디스크에 보관된 내용 →')}</div></div>`;}
function basicDiskUnits(view){const s=view.state,paging=view.config.memoryMode==='paging',units=paging?s.disk.pages:s.disk.segments,mapped=paging?s.pages:s.segments,f=translation(view),focus=s.io?.index??(paging?s.last?.page:s.last?.segment)??(f.status==='idle'?view.selection:f.index);return `<div class="${paging?'osh-basic-pages':'osh-basic-segment-strip'}">${units.map(u=>{const resident=mapped[u.index],moving=s.io?.index===u.index&&s.io.unit===(paging?'page':'segment');return inspect(paging?'page':'segment',u.index,`<strong>${paging?'P':'S'}${u.index}</strong><b>${u.length}워드</b>${focus===u.index?`<span>디스크 ${resident.diskStart}–${resident.diskStart+resident.length-1}</span>`:''}<small>${moving?'전송 중':resident?.present?paging?'RAM F'+resident.frame:'RAM '+resident.base:'디스크에 보관'}</small>${view.selection===u.index?'<small class="osh-disk-inspected">선택한 행</small>':''}`,`class="osh-basic-disk-unit ${pageClass(u.index)} ${moving?'is-loading':''} ${focus===u.index?'is-current':''}" style="--osh-size:${u.length}" data-unit-index="${u.index}" data-unit-length="${u.length}"`);}).join('')}</div>`;}
function basicStorage(view){const s=view.state,paging=view.config.memoryMode==='paging',showIO=Boolean(s.io)||transfers(s).some(t=>t.count&&['RAM','DISK'].includes(t.from));return `<div class="osh-device osh-basic-device" data-hardware-view="storage">${panel('디스크에 보관하는 메모리',`<div class="osh-basic-storage-rule"><b>${paging?'페이지는 모두 같은 크기':'세그먼트는 내용마다 다른 크기'}</b><span>${paging?'이 모델에서는 하나에 16워드씩 담습니다.':'코드·데이터처럼 한 덩어리의 내용을 함께 담습니다.'}</span></div>${basicDiskUnits(view)}`,profileControls(view))}${showIO?panel(s.io?.kind==='writeback'||transfers(s).some(t=>t.from==='RAM'&&t.to==='DISK')?'변경한 내용을 디스크에 기록합니다':'필요한 내용을 RAM으로 가져옵니다',ioTransfer(view,false)):''}${panel('RAM에서의 실제 위치',basicRam(view),device('memory','주소 변환 보기 →'))}<div class="osh-related">${btn('hardware-flush','변경한 내용을 디스크에 기록')}</div>${caption(s)}</div>`;}
function basicInput(view){const s=view.state;return `<div class="osh-device osh-basic-device" data-hardware-view="input">${panel('입력한 값이 CPU로 전달됩니다.',`<div class="osh-basic-input-route"><div class="osh-large-icon">${icon('input')}</div><div class="osh-basic-input-values">${s.input.length?s.input.map(value=>`<strong>${esc(wordLabel(value))}</strong>`).join(''):'<span>입력값을 기다립니다.</span>'}</div><i>→</i>${inspect('register','AC',`<small>AC · CPU가 받은 값</small><strong>${signed(s.regs.AC)}</strong>`,'class="osh-basic-input-ac"')}</div><div class="osh-related">${btn('hardware-input','입력값 추가')}${btn('hardware-program','프로그램 편집')}</div>`)}${caption(s)}</div>`;}
function basicOutput(view){const s=view.state;return `<div class="osh-device osh-basic-device" data-hardware-view="output">${panel('계산하고 출력한 결과',`<div class="osh-output-screen"><div>실행 결과</div><pre>${esc(s.output.map(value=>wordLabel(value)).join('\n')||'아직 출력한 값이 없습니다.')}</pre></div><div class="osh-related">${tag(s.output.length,'실제 출력 횟수')}${device('cpu','CPU에서 어떻게 만들었을까요? →')}</div>`)}${caption(s)}</div>`;}
function basicBuses(view){const s=view.state,b=s.buses,control={IDLE:'대기',READ:'읽기',WRITE:'쓰기',IO:'디스크 전송',ADDRESS:'주소 전달',INPUT:'입력',OUTPUT:'출력'}[b.control]??b.control;return `<div class="osh-device osh-basic-device" data-hardware-view="bus">${panel('장치는 세 종류의 신호로 연결됩니다.',`<div class="osh-basic-buses"><div><small>어디로 보낼까요?</small><strong>주소</strong><b>${b.address??'—'}</b></div><div><small>어떤 값을 보낼까요?</small><strong>데이터</strong><b>${b.data===null?'—':signed(b.data)}</b></div><div><small>무엇을 할까요?</small><strong>제어</strong><b>${esc(control)}</b></div></div>`)}${caption(s)}</div>`;}
export function renderHardware(view,deviceId='system',{selected=null,mode='basic'}={}){view={...view,selection:selected,advanced:mode==='advanced'};if(!view?.state?.regs)return '<div class="osh-empty">장치 모델을 준비하고 있습니다.</div>';const advanced=mode==='advanced';let html;if(advanced)html=deviceId==='cpu'?cpu(view):deviceId==='memory'?memory(view):deviceId==='storage'?storage(view):deviceId==='input'?input(view):deviceId==='output'?output(view):['bus','communication'].includes(deviceId)?`<div class="osh-device" data-hardware-view="bus">${panel('시스템 버스',busStrip(view.state)+transferTrail(view.state))}${caption(view.state,true)}</div>`:overview(view);else html=deviceId==='cpu'?basicCpu(view):deviceId==='memory'?basicMemory(view):deviceId==='storage'?basicStorage(view):deviceId==='input'?basicInput(view):deviceId==='output'?basicOutput(view):['bus','communication'].includes(deviceId)?basicBuses(view):overview(view);return `<div class="osh-learning-view" data-hardware-detail="${advanced?'advanced':'basic'}">${html}</div>`;}
