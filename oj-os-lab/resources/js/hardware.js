// An explicit educational accumulator CPU. It does not execute the OS lesson VM.
export const HARDWARE_ENGINE='hardware-1';
export const HARDWARE_OPCODES=Object.freeze({HLT:0,LDA:1,STA:2,ADD:3,SUB:4,LDI:5,JMP:6,JZ:7,AND:8,OUT:9,IN:10,NOP:11,JN:12,XOR:13,SYNC:14});
const NAMES=Object.fromEntries(Object.entries(HARDWARE_OPCODES).map(([name,code])=>[code,name]));
const MEMORY_OPS=new Set(['LDA','STA','ADD','SUB','AND','XOR']);
const ARGUMENT_OPS=new Set([...MEMORY_OPS,'LDI','JMP','JZ','JN']);
const STAGES=['fetch-address','fetch-translate','fetch-read','decode','operand-address','operand-translate','operand-read','execute','store-data','store-write','io-wait','halted'];
const REGISTERS=['PC','AC','IR','MAR','MDR','PAR','FLAGS','SC'];
// Mano-style source selection for this CPU's common bus. Code 6 is reserved;
// this smaller machine has no TR register and does not claim the Mano ISA.
const COMMON_SOURCES=Object.freeze({MAR:1,PC:2,MDR:3,AC:4,IR:5,RAM:7});
const idleCommonBus=()=>({source:null,select:0,value:0,loads:[],increment:[],active:false});
const clone=value=>structuredClone(value);
const word=value=>value&65535;
const integer=(value,min,max,label)=>{if(!Number.isInteger(value)||value<min||value>max)throw new Error(`${label}: ${min}~${max} 정수가 필요합니다.`);return value;};
export function hardwareSource(memoryMode='paging'){
    const address=memoryMode==='segmentation'?64:32;
    return `LDA ${address}\nADD ${address+1}\nSTA ${address+2}\nOUT\nHLT\n\n.org ${address}\n.word 7\n.word 5\n.word 0`;
}
export const DEFAULT_HARDWARE_SOURCE=hardwareSource();
function literal(text,label){const value=/^-?0x[0-9a-f]+$/i.test(text)?(text.startsWith('-')?-parseInt(text.slice(1),16):parseInt(text,16)):/^-?0b[01]+$/i.test(text)?(text.startsWith('-')?-parseInt(text.slice(3),2):parseInt(text.slice(2),2)):/^-?\d+$/.test(text)?Number(text):NaN;if(!Number.isInteger(value))throw new Error(`${label}: 정수 또는 정의된 레이블이 필요합니다.`);return value;}
export function assembleHardware(source=DEFAULT_HARDWARE_SOURCE){
    if(typeof source!=='string'||source.length>32768)throw new Error('CPU 프로그램은 최대 32KiB의 텍스트입니다.');
    const lines=source.split(/\r?\n/);if(lines.length>1024)throw new Error('CPU 프로그램은 최대 1024줄입니다.');
    const labels=Object.create(null),records=[];let address=0;
    for(let index=0;index<lines.length;index++){
        let line=lines[index].replace(/;.*/,'').trim();if(!line)continue;
        const definition=line.match(/^([A-Za-z_][A-Za-z0-9_]*):/);if(definition){const name=definition[1].toUpperCase();if(Object.hasOwn(labels,name))throw new Error(`${index+1}줄: 중복 레이블입니다.`);labels[name]=address;line=line.slice(definition[0].length).trim();if(!line)continue;}
        const [token,...rest]=line.split(/\s+/),name=token.toUpperCase(),argument=rest.join(' ');
        if(name==='.ORG'){if(rest.length!==1)throw new Error(`${index+1}줄: .org 주소가 필요합니다.`);address=integer(literal(argument,'.org'),0,255,'.org');continue;}
        if(name!=='.WORD'&&!Object.hasOwn(HARDWARE_OPCODES,name))throw new Error(`${index+1}줄: 지원하지 않는 CPU 명령 ${name}`);
        if(address>255)throw new Error(`${index+1}줄: 논리 주소 공간을 초과했습니다.`);
        if((name==='.WORD'||ARGUMENT_OPS.has(name))?rest.length!==1:rest.length!==0)throw new Error(`${index+1}줄: ${name} 피연산자를 확인하세요.`);
        records.push({name,argument,address,line:index+1});address++;
    }
    if(!records.some(record=>record.name!=='.WORD'))throw new Error('실행할 CPU 명령이 필요합니다.');
    const image=Array(256).fill(0),occupied=new Set(),codeAddresses=[],sourceMap={};
    for(const record of records){if(occupied.has(record.address))throw new Error(`${record.line}줄: 같은 주소를 두 번 정의했습니다.`);occupied.add(record.address);const operand=record.argument?(Object.hasOwn(labels,record.argument.toUpperCase())?labels[record.argument.toUpperCase()]:literal(record.argument,`${record.line}줄`)):0;
        if(record.name==='.WORD')image[record.address]=word(integer(operand,-32768,65535,'.word'));
        else {integer(operand,0,record.name==='LDI'?4095:255,record.name);image[record.address]=(HARDWARE_OPCODES[record.name]<<12)|operand;codeAddresses.push(record.address);sourceMap[record.address]={line:record.line,name:record.name,operand};}
    }
    return {source,image,codeAddresses,sourceMap,labels:{...labels}};
}
function configuration(options){
    if(!options||typeof options!=='object'||Array.isArray(options))throw new Error('장치 설정 형식을 확인하세요.');
    const memoryMode=options.memoryMode??'paging';if(!['paging','segmentation'].includes(memoryMode))throw new Error('장치 메모리는 페이징 또는 세그먼테이션입니다.');
    const physicalWords=integer(options.physicalWords??128,16,256,'물리 워드 수');if(physicalWords%16)throw new Error('물리 워드 수는 16의 배수입니다.');
    const ioLatency=integer(options.ioLatency??3,1,20,'저장장치 지연'),source=options.source??hardwareSource(memoryMode),input=clone(options.input??[]),data=clone(options.data??{});
    if(!Array.isArray(input)||input.length>64)throw new Error('초기 입력은 최대 64개입니다.');for(const value of input)integer(value,0,65535,'입력값');
    if(!data||typeof data!=='object'||Array.isArray(data)||Object.keys(data).length>256)throw new Error('초기 데이터의 주소·값을 확인하세요.');for(const [key,value] of Object.entries(data)){if(!/^(?:0|[1-9]\d*)$/.test(key))throw new Error('데이터 주소는 정수입니다.');integer(Number(key),0,255,'데이터 주소');integer(value,-32768,65535,'데이터 값');}
    return {memoryMode,wordBits:16,addressBits:8,pageSize:16,physicalWords,ioLatency,source,protectCode:options.protectCode!==false,input,data};
}
export class HardwareSession {
    constructor(options={}){
        this.config=configuration(options);this.program=assembleHardware(this.config.source);for(const [address,value] of Object.entries(this.config.data))this.program.image[Number(address)]=word(value);
        const pages=Array.from({length:16},(_,index)=>{const code=this.program.codeAddresses.some(address=>Math.floor(address/16)===index);return {index,frame:null,present:false,dirty:false,read:true,write:!this.config.protectCode||!code,execute:code,diskStart:index*16,length:16};});
        const lengths=[16,48,32,16],segments=lengths.map((length,index)=>({index,name:['명령','데이터','작업 영역','보조 영역'][index],base:null,limit:length,length,present:false,dirty:false,read:true,write:!this.config.protectCode||!this.program.codeAddresses.some(address=>Math.floor(address/64)===index),execute:this.program.codeAddresses.some(address=>Math.floor(address/64)===index),diskStart:index*64}));
        if(this.config.memoryMode==='segmentation')for(const address of this.program.codeAddresses)if(address%64>=segments[Math.floor(address/64)].limit)throw new Error(`명령 주소 ${address}는 세그먼트 경계를 벗어납니다.`);
        const entry=this.program.codeAddresses[0],ram=Array(this.config.physicalWords).fill(null),frames=Array.from({length:this.config.physicalWords/16},(_,index)=>({index,page:null}));
        this.state={time:0,status:'paused',stage:'fetch-address',regs:{PC:entry,AC:0,IR:0,MAR:0,MDR:0,PAR:0,FLAGS:1,SC:0},commonBus:idleCommonBus(),buses:{address:null,data:null,control:'IDLE',from:null,to:null,active:false},alu:{operation:null,left:null,right:null,result:null},ram,disk:{words:[...this.program.image],pages:pages.map(page=>({index:page.index,start:page.diskStart,length:16})),segments:segments.map(segment=>({index:segment.index,name:segment.name,start:segment.diskStart,length:segment.length}))},pages,frames,segments,io:null,decoded:null,output:[],input:[...this.config.input],last:{label:'명령 인출 준비',transfers:[],changedRegs:[],logical:null,physical:null,page:null,segment:null,offset:null,kind:'transfer'},fault:null,flushQueue:[],flushReturnStatus:null,metrics:{instructions:0,pageFaults:0,segmentFaults:0,diskReads:0,diskWrites:0}};
        if(this.config.memoryMode==='paging')this._loadInitialPage(Math.floor(entry/16));else this._loadInitialSegment(Math.floor(entry/64));
        this.cursor=0;this.end=0;this.commands=[];this.checkpoints=new Map([[0,this._snapshot()]]);
    }
    _loadInitialPage(index){const page=this.state.pages[index];page.frame=0;page.present=true;this.state.frames[0].page=index;for(let i=0;i<16;i++)this.state.ram[i]=this.state.disk.words[page.diskStart+i];}
    _loadInitialSegment(index){const segment=this.state.segments[index];if(segment.length>this.state.ram.length)throw new Error('초기 명령 세그먼트보다 물리 메모리가 작습니다.');segment.base=0;segment.present=true;for(let i=0;i<segment.length;i++)this.state.ram[i]=this.state.disk.words[segment.diskStart+i];}
    _snapshot(){return clone(this.state);}
    _restore(state){this.state=clone(state);this.state.commonBus??=idleCommonBus();this.cursor=state.time;}
    _fault(code,message,address=this.state.regs.MAR){this.state.status='fault';this.state.fault={code,message,address};this.state.last={...this.state.last,label:message,kind:'fault'};}
    _transfer(from,to,value,kind='data',extra={}){this.state.last.transfers.push({from,to,value,kind,...extra});}
    _bus(control,from,to,address=null,data=null){this.state.buses={control,from,to,address,data,active:true};}
    _driveCommonBus(source,loads=[],increment=[]){
        const s=this.state;if(s.commonBus.active)throw new Error('한 마이크로 틱에는 공통 버스 소스를 하나만 선택할 수 있습니다.');
        if(!Object.hasOwn(COMMON_SOURCES,source))throw new Error('정의되지 않은 공통 버스 소스입니다.');
        const value=source==='RAM'?s.ram[s.regs.PAR]:s.regs[source];if(!Number.isInteger(value)||value<0||value>65535)throw new Error('공통 버스에서 유효한 워드를 읽지 못했습니다.');
        s.commonBus={source,select:COMMON_SOURCES[source],value,loads:[...loads],increment:[...increment],active:true};
        for(const destination of loads){if(destination==='RAM'){if(!Number.isInteger(s.regs.PAR)||s.regs.PAR<0||s.regs.PAR>=s.ram.length||s.ram[s.regs.PAR]===null)throw new Error('공통 버스의 메모리 기록 주소가 매핑되지 않았습니다.');s.ram[s.regs.PAR]=value;}else if(['MAR','PC','MDR','IR','AC'].includes(destination))s.regs[destination]=['MAR','PC'].includes(destination)?value&255:value;else throw new Error('정의되지 않은 공통 버스 적재 대상입니다.');}
        for(const destination of increment){if(destination!=='PC')throw new Error('정의되지 않은 증가 제어입니다.');s.regs.PC=(s.regs.PC+1)&255;}
        return value;
    }
    _freeSegment(length){for(let start=0;start+length<=this.state.ram.length;start++){if(this.state.ram.slice(start,start+length).every(value=>value===null))return start;}return -1;}
    _startLoad(unit,index,resumeStage){
        const s=this.state,item=unit==='page'?s.pages[index]:s.segments[index],frame=unit==='page'?s.frames.find(candidate=>candidate.page===null):null,targetStart=unit==='page'?(frame?frame.index*16:-1):this._freeSegment(item.length);
        if(targetStart<0){this._fault('OUT_OF_MEMORY','비어 있는 물리 메모리가 부족합니다.');return false;}
        s.io={kind:unit==='page'?'page-in':'segment-in',unit,index,remaining:this.config.ioLatency,total:this.config.ioLatency,targetStart,sourceStart:item.diskStart,length:item.length,resumeStage};s.stage='io-wait';s.metrics[unit==='page'?'pageFaults':'segmentFaults']++;s.last.kind='io';s.last.label=unit==='page'?`페이지 p${index}를 디스크에서 요청합니다.`:`세그먼트 s${index}를 디스크에서 요청합니다.`;this._bus('IO','MMU','DISK',item.diskStart,null);this._transfer('MMU','DISK',item.diskStart,'address');return false;
    }
    _translate(access,nextStage){
        const s=this.state,address=s.regs.MAR;if(!Number.isInteger(address)||address<0||address>255){this._fault('ADDRESS_RANGE','논리 주소가 8비트 범위를 벗어납니다.',address);return;}
        let item,physical;
        s.last.logical=address;s.last.kind='translate';
        if(this.config.memoryMode==='paging'){const index=Math.floor(address/16),offset=address%16;item=s.pages[index];s.last.page=index;s.last.offset=offset;if(!item[access]){this._fault('PROTECTION',`페이지 p${index}의 ${access==='write'?'쓰기':access==='execute'?'실행':'읽기'} 권한이 없습니다.`);return;}if(!item.present){this._startLoad('page',index,s.stage);return;}physical=item.frame*16+offset;s.last.label=`p${index} → F${item.frame}, 오프셋 ${offset}`;}
        else {const index=Math.floor(address/64),offset=address%64;item=s.segments[index];s.last.segment=index;s.last.offset=offset;if(offset>=item.limit){this._fault('SEGMENT_LIMIT',`세그먼트 s${index}의 오프셋 ${offset}이 경계 ${item.limit} 이상입니다.`);return;}if(!item[access]){this._fault('PROTECTION',`세그먼트 s${index}의 접근 권한이 없습니다.`);return;}if(!item.present){this._startLoad('segment',index,s.stage);return;}physical=item.base+offset;s.last.label=`s${index}: 기준 ${item.base} + 오프셋 ${offset} = ${physical}`;}
        s.regs.PAR=physical;s.last.physical=physical;this._transfer('MAR','MMU',address,'address');this._transfer('MMU','PAR',physical,'address');this._transfer('PAR','ADDRESS_BUS',physical,'address');this._bus('ADDRESS','PAR','RAM',physical,null);s.stage=nextStage;
    }
    _read(nextStage){const s=this.state,value=s.ram[s.regs.PAR];if(value===null||value===undefined){this._fault('UNMAPPED_PHYSICAL','매핑되지 않은 물리 메모리를 읽으려 했습니다.');return;}this._driveCommonBus('RAM',['MDR']);s.last.label=`RAM[${s.regs.PAR}] → MDR`;s.last.physical=s.regs.PAR;s.last.logical=s.regs.MAR;s.last.kind='memory';this._bus('READ','RAM','MDR',s.regs.PAR,value);this._transfer('RAM','DATA_BUS',value);this._transfer('DATA_BUS','MDR',value);s.stage=nextStage;}
    _flags(value,carry=false){this.state.regs.FLAGS=(value===0?1:0)|(value&32768?2:0)|(carry?4:0);}
    _arithmetic(name,left,right,result,carry=false){const s=this.state;s.regs.AC=word(result);this._flags(s.regs.AC,carry);s.alu={operation:name,left,right,result:s.regs.AC};this._transfer('AC','ALU',left);this._transfer(name==='LDI'?'IR':'MDR','ALU',right);this._transfer('ALU','AC',s.regs.AC);s.last.label=`${name}: AC ← ${s.regs.AC}`;s.last.kind='alu';}
    _finishInstruction(){this.state.metrics.instructions++;if(this.state.status==='paused')this.state.stage='fetch-address';}
    _execute(){
        const s=this.state,{name,operand}=s.decoded,r=s.regs;
        if(name==='LDA')this._arithmetic(name,r.AC,r.MDR,r.MDR);
        else if(name==='LDI')this._arithmetic(name,r.AC,operand,operand);
        else if(name==='ADD')this._arithmetic(name,r.AC,r.MDR,r.AC+r.MDR,r.AC+r.MDR>65535);
        else if(name==='SUB')this._arithmetic(name,r.AC,r.MDR,r.AC-r.MDR,r.AC>=r.MDR);
        else if(name==='AND')this._arithmetic(name,r.AC,r.MDR,r.AC&r.MDR);
        else if(name==='XOR')this._arithmetic(name,r.AC,r.MDR,r.AC^r.MDR);
        else if(['JMP','JZ','JN'].includes(name)){const take=name==='JMP'||name==='JZ'&&Boolean(r.FLAGS&1)||name==='JN'&&Boolean(r.FLAGS&2);if(take){this._driveCommonBus('IR',['PC']);this._transfer('IR','PC',operand,'address');}s.last.label=take?`${name}: PC ← ${operand}`:`${name}: 분기 조건 불충족`;}
        else if(name==='OUT'){s.output.push(r.AC);if(s.output.length>200)s.output.shift();this._transfer('AC','OUTPUT',r.AC);this._bus('OUTPUT','AC','OUTPUT',null,r.AC);s.last.label=`출력 ← ${r.AC}`;}
        else if(name==='IN'){if(!s.input.length){s.status='waiting';s.last.label='입력 값을 기다립니다.';return;}r.AC=s.input.shift();this._flags(r.AC);this._transfer('INPUT','AC',r.AC);this._bus('INPUT','INPUT','AC',null,r.AC);s.last.label=`입력 → AC ${r.AC}`;}
        else if(name==='HLT'){s.status='halted';s.stage='halted';s.last.label='HLT: CPU가 정지했습니다.';}
        else if(name==='SYNC'){s.flushQueue=this._dirtyUnits();s.last.label=s.flushQueue.length?'변경된 메모리를 디스크에 기록합니다.':'기록할 변경이 없습니다.';}
        else if(name==='NOP')s.last.label='NOP';
        else {this._fault('INVALID_OPCODE','지원하지 않는 명령 코드입니다.');return;}
        this._finishInstruction();
    }
    _dirtyUnits(){const s=this.state;return (this.config.memoryMode==='paging'?s.pages:s.segments).filter(item=>item.present&&item.dirty).map(item=>({unit:this.config.memoryMode==='paging'?'page':'segment',index:item.index}));}
    _startWriteback(){const s=this.state,queued=s.flushQueue.shift(),item=queued.unit==='page'?s.pages[queued.index]:s.segments[queued.index],targetStart=item.diskStart,sourceStart=queued.unit==='page'?item.frame*16:item.base;s.io={kind:'writeback',...queued,remaining:this.config.ioLatency,total:this.config.ioLatency,targetStart,sourceStart,length:item.length,resumeStage:s.stage,words:s.ram.slice(sourceStart,sourceStart+item.length)};s.stage='io-wait';s.last.kind='io';s.last.label=`${queued.unit==='page'?'페이지':'세그먼트'} ${queued.index}의 기록 요청`;this._bus('IO','RAM','DISK',targetStart,null);}
    _advanceIO(){const s=this.state,io=s.io;s.last.kind='io';s.last[io.unit==='page'?'page':'segment']=io.index;s.last.label=`${io.kind==='writeback'?'디스크 기록':'디스크 반입'} · ${io.remaining}틱 남음`;this._bus('IO',io.kind==='writeback'?'RAM':'DISK',io.kind==='writeback'?'DISK':'RAM',io.targetStart,null);io.remaining--;
        if(io.remaining>0)return;
        const item=io.unit==='page'?s.pages[io.index]:s.segments[io.index],data=io.kind==='writeback'?io.words:s.disk.words.slice(io.sourceStart,io.sourceStart+io.length);
        for(let i=0;i<io.length;i++)if(io.kind==='writeback')s.disk.words[io.targetStart+i]=data[i];else s.ram[io.targetStart+i]=data[i];
        if(io.kind==='writeback'){item.dirty=false;s.metrics.diskWrites++;}else{item.present=true;item.dirty=false;if(io.unit==='page'){item.frame=io.targetStart/16;s.frames[item.frame].page=io.index;}else item.base=io.targetStart;s.metrics.diskReads++;}
        this._transfer(io.kind==='writeback'?'RAM':'DISK',io.kind==='writeback'?'DISK':'RAM',data[0]??0,'data',{count:io.length,words:[...data]});s.last.label=io.kind==='writeback'?`${io.length}워드 디스크 기록 완료`:`${io.length}워드 RAM 반입 완료`;s.last.physical=io.kind==='writeback'?io.sourceStart:io.targetStart;s.buses.data=data[0]??0;s.stage=io.resumeStage;s.io=null;
        if(!s.flushQueue.length&&s.flushReturnStatus){s.status=s.flushReturnStatus;s.flushReturnStatus=null;}
    }
    _tick(){
        const s=this.state;if(s.time>=4096){s.status='limit';return false;}if(['halted','fault','limit','waiting'].includes(s.status)&&!s.io&&!s.flushQueue.length)return false;
        const before={...s.regs};s.last={label:'',transfers:[],changedRegs:[],logical:null,physical:null,page:null,segment:null,offset:null,kind:'transfer'};s.commonBus=idleCommonBus();s.buses={address:null,data:null,control:'IDLE',from:null,to:null,active:false};s.alu={operation:null,left:null,right:null,result:null};s.regs.SC=Math.max(0,STAGES.indexOf(s.stage));
        try{
            if(s.io)this._advanceIO();
            else if(s.flushQueue.length)this._startWriteback();
            else if(s.stage==='fetch-address'){this._driveCommonBus('PC',['MAR']);s.last.logical=s.regs.PC;this._transfer('PC','MAR',s.regs.PC,'address');s.last.label='PC → MAR';s.stage='fetch-translate';}
            else if(s.stage==='fetch-translate')this._translate('execute','fetch-read');
            else if(s.stage==='fetch-read')this._read('decode');
            else if(s.stage==='decode'){const opcode=s.regs.MDR>>>12,name=NAMES[opcode];this._driveCommonBus('MDR',['IR'],name?['PC']:[]);const operand=s.regs.IR&4095;if(!name){this._fault('INVALID_OPCODE',`정의되지 않은 명령 코드 ${opcode}`);}else{s.decoded={opcode,name,operand};this._transfer('MDR','IR',s.regs.IR);this._transfer('PC','PC',s.regs.PC,'address');s.last.label=`IR ← MDR, PC + 1 · ${name}`;s.stage=MEMORY_OPS.has(name)?'operand-address':'execute';}}
            else if(s.stage==='operand-address'){if(s.decoded.operand>255)this._fault('ADDRESS_RANGE','피연산자 주소가 8비트 범위를 벗어납니다.',s.decoded.operand);else{this._driveCommonBus('IR',['MAR']);s.last.logical=s.regs.MAR;this._transfer('IR','MAR',s.regs.MAR,'address');s.last.label='IR의 주소 → MAR';s.stage='operand-translate';}}
            else if(s.stage==='operand-translate')this._translate(s.decoded.name==='STA'?'write':'read',s.decoded.name==='STA'?'store-data':'operand-read');
            else if(s.stage==='operand-read')this._read('execute');
            else if(s.stage==='store-data'){this._driveCommonBus('AC',['MDR']);this._transfer('AC','MDR',s.regs.AC);s.last.label='AC → MDR';s.stage='store-write';}
            else if(s.stage==='store-write'){this._driveCommonBus('MDR',['RAM']);const item=this.config.memoryMode==='paging'?s.pages[Math.floor(s.regs.MAR/16)]:s.segments[Math.floor(s.regs.MAR/64)];item.dirty=true;this._bus('WRITE','MDR','RAM',s.regs.PAR,s.regs.MDR);this._transfer('MDR','DATA_BUS',s.regs.MDR);this._transfer('DATA_BUS','RAM',s.regs.MDR);s.last.physical=s.regs.PAR;s.last.logical=s.regs.MAR;s.last.kind='memory';s.last.label=`MDR → RAM[${s.regs.PAR}]`;this._finishInstruction();}
            else if(s.stage==='execute')this._execute();else this._fault('CONTROL_STATE','정의되지 않은 제어 상태입니다.');
        }catch(error){this._fault('DEVICE_ERROR',error.message);}
        s.time++;this.cursor=s.time;s.last.changedRegs=REGISTERS.filter(key=>s.regs[key]!==before[key]);if(s.time>=4096&&s.status==='paused'){s.status='limit';s.last.label='장치 실행 한도 4096틱입니다.';}return true;
    }
    _keepCheckpoint(){if(this.cursor%16===0)this.checkpoints.set(this.cursor,this._snapshot());while(this.checkpoints.size>129){const key=[...this.checkpoints.keys()].filter(tick=>tick!==0).sort((a,b)=>a-b)[0];this.checkpoints.delete(key);}}
    view(){return {schema:1,engine:HARDWARE_ENGINE,config:clone(this.config),state:this._snapshot(),cursor:this.cursor,end:this.end};}
    step(count=1){integer(count,0,500,'진행 틱 수');for(let i=0;i<count;i++){if(this.cursor<this.end){this.goto(this.cursor+1);continue;}if(!this._tick())break;this.end=this.cursor;this._keepCheckpoint();}return this.view();}
    goto(tick){integer(tick,0,4096,'복원 틱');tick=Math.min(tick,this.end);const base=Math.max(...[...this.checkpoints.keys()].filter(value=>value<=tick));this._restore(this.checkpoints.get(base));while(this.cursor<tick){if(!this._tick())throw new Error('저장된 실행 경계를 복원하지 못했습니다.');for(const command of this.commands.filter(item=>item.at===this.cursor))this._applyCommand(command);}return this.view();}
    previous(){return this.goto(Math.max(0,this.cursor-1));}
    _applyCommand(command){this.state.commonBus=idleCommonBus();if(command.kind==='input'){this.state.input.push(command.value);if(this.state.status==='waiting')this.state.status='paused';this.state.last={...this.state.last,label:`입력 장치에 ${command.value} 전달`,kind:'transfer',transfers:[{from:'INPUT',to:'INPUT_BUFFER',value:command.value,kind:'data'}],changedRegs:[]};}else if(command.kind==='flush'){const units=this._dirtyUnits();if(units.length){this.state.flushQueue=units;this.state.flushReturnStatus=this.state.status==='halted'||this.state.status==='waiting'?this.state.status:null;this.state.status='paused';this.state.last={...this.state.last,label:'변경된 메모리의 디스크 기록을 요청했습니다.',kind:'io',transfers:[],changedRegs:[]};}}}
    _command(kind,value){if(this.cursor>=4096)throw new Error('장치 실행 한도에 도달했습니다. 새 실행을 시작하세요.');this.commands=this.commands.filter(command=>command.at<=this.cursor);for(const key of this.checkpoints.keys())if(key>this.cursor)this.checkpoints.delete(key);this.end=this.cursor;const command={at:this.cursor,kind,...(value!==undefined?{value}:{})};this._applyCommand(command);this.commands.push(command);this.checkpoints.set(this.cursor,this._snapshot());return this.view();}
    input(value){integer(value,0,65535,'입력값');if(this.state.input.length>=64||this.commands.length>=1024)throw new Error('입력 기록 한도입니다.');return this._command('input',value);}
    flush(){if(this.state.io||this.state.flushQueue.length)throw new Error('진행 중인 저장장치 요청이 끝난 후 기록하세요.');if(this.state.status==='fault'||this.state.status==='limit')throw new Error('실패한 실행에서는 새 기록을 요청할 수 없습니다.');if(this.commands.length>=1024)throw new Error('입력 기록 한도입니다.');return this._command('flush');}
    export(){return {schema:1,engine:HARDWARE_ENGINE,options:clone(this.config),cursor:this.cursor,state:this._snapshot(),commands:clone(this.commands.filter(command=>command.at<=this.cursor))};}
    static load(project){
        if(!project||project.schema!==1||project.engine!==HARDWARE_ENGINE)throw new Error('지원하는 장치 저장 형식이 아닙니다.');const session=new HardwareSession(project.options??{});if(!project.state)return session;
        validateState(project.state,session.config);if(project.cursor!==undefined&&project.cursor!==project.state.time)throw new Error('장치 저장 시각이 일치하지 않습니다.');
        const commands=project.commands??[];if(!Array.isArray(commands)||commands.length>1024)throw new Error('장치 입력 기록을 확인하세요.');let lastAt=0;for(const command of commands){if(!command||!['input','flush'].includes(command.kind)||!Number.isInteger(command.at)||command.at<lastAt||command.at>project.state.time)throw new Error('장치 입력 기록을 확인하세요.');lastAt=command.at;if(command.kind==='input')integer(command.value,0,65535,'저장 입력값');}
        session.commands=clone(commands);for(const command of commands.filter(item=>item.at===0))session._applyCommand(command);session.checkpoints.set(0,session._snapshot());session._restore(project.state);session.end=session.cursor;session.checkpoints.set(session.cursor,session._snapshot());return session;
    }
}
function validateState(s,c){
    if(!s||typeof s!=='object'||!Number.isInteger(s.time)||s.time<0||s.time>4096||!['paused','halted','fault','limit','waiting'].includes(s.status)||!STAGES.includes(s.stage)||!s.regs)throw new Error('장치 체크포인트 구조를 확인하세요.');
    for(const name of REGISTERS)integer(s.regs[name],0,['PC','MAR'].includes(name)?255:name==='PAR'?c.physicalWords-1:name==='FLAGS'?7:name==='SC'?STAGES.length-1:65535,`레지스터 ${name}`);
    if(s.commonBus!==undefined){const bus=s.commonBus;if(!bus||typeof bus!=='object'||Array.isArray(bus)||typeof bus.active!=='boolean'||!Number.isInteger(bus.select)||bus.select<0||bus.select>7||!Number.isInteger(bus.value)||bus.value<0||bus.value>65535||!Array.isArray(bus.loads)||bus.loads.some(name=>!['MAR','PC','MDR','IR','AC','RAM'].includes(name))||new Set(bus.loads).size!==bus.loads.length||!Array.isArray(bus.increment)||bus.increment.some(name=>name!=='PC')||new Set(bus.increment).size!==bus.increment.length)throw new Error('공통 버스 제어 상태를 확인하세요.');if(bus.active){if(!Object.hasOwn(COMMON_SOURCES,bus.source)||COMMON_SOURCES[bus.source]!==bus.select)throw new Error('공통 버스 소스와 선택 코드가 일치하지 않습니다.');for(const destination of bus.loads){const mask=['MAR','PC'].includes(destination)?255:65535,expected=((bus.value&mask)+(bus.increment.includes(destination)?1:0))&mask,actual=destination==='RAM'?s.ram?.[s.regs.PAR]:s.regs[destination];if(actual!==expected)throw new Error('공통 버스 적재 값이 일치하지 않습니다.');}}else if(bus.source!==null||bus.select!==0||bus.value!==0||bus.loads.length||bus.increment.length)throw new Error('비활성 공통 버스 제어 상태를 확인하세요.');}
    if(!Array.isArray(s.ram)||s.ram.length!==c.physicalWords||s.ram.some(value=>value!==null&&(!Number.isInteger(value)||value<0||value>65535))||!s.disk||!Array.isArray(s.disk.words)||s.disk.words.length!==256||s.disk.words.some(value=>!Number.isInteger(value)||value<0||value>65535))throw new Error('장치 메모리 형식을 확인하세요.');
    if(!Array.isArray(s.pages)||s.pages.length!==16||!Array.isArray(s.frames)||s.frames.length!==c.physicalWords/16||!Array.isArray(s.segments)||s.segments.length!==4||!Array.isArray(s.input)||s.input.length>64||s.input.some(value=>!Number.isInteger(value)||value<0||value>65535)||!Array.isArray(s.output)||s.output.length>200||s.output.some(value=>!Number.isInteger(value)||value<0||value>65535)||!Array.isArray(s.flushQueue))throw new Error('장치 매핑 상태를 확인하세요.');
    for(let index=0;index<s.pages.length;index++){const page=s.pages[index];if(page.index!==index||page.length!==16||page.diskStart!==index*16||['present','dirty','read','write','execute'].some(key=>typeof page[key]!=='boolean')||!page.present&&page.frame!==null)throw new Error('페이지 표를 확인하세요.');if(page.present&&(!Number.isInteger(page.frame)||page.frame<0||page.frame>=s.frames.length||s.frames[page.frame]?.page!==index))throw new Error('프레임 매핑이 일치하지 않습니다.');}
    for(let index=0;index<s.frames.length;index++){const frame=s.frames[index];if(frame.index!==index||frame.page!==null&&(!Number.isInteger(frame.page)||!s.pages[frame.page]?.present||s.pages[frame.page].frame!==index))throw new Error('프레임 표를 확인하세요.');}
    const ranges=[];for(let index=0;index<s.segments.length;index++){const segment=s.segments[index];if(segment.index!==index||!Number.isInteger(segment.limit)||segment.limit<1||segment.limit>64||segment.length!==segment.limit||segment.diskStart!==index*64||['present','dirty','read','write','execute'].some(key=>typeof segment[key]!=='boolean')||!segment.present&&segment.base!==null)throw new Error('세그먼트 표를 확인하세요.');if(segment.present){if(!Number.isInteger(segment.base)||segment.base<0||segment.base+segment.limit>c.physicalWords||ranges.some(([start,end])=>segment.base<end&&start<segment.base+segment.limit))throw new Error('세그먼트 매핑이 겹치거나 범위를 벗어납니다.');ranges.push([segment.base,segment.base+segment.limit]);}}
    if(s.decoded&&(!Object.hasOwn(HARDWARE_OPCODES,s.decoded.name)||s.decoded.opcode!==HARDWARE_OPCODES[s.decoded.name]||!Number.isInteger(s.decoded.operand)||s.decoded.operand<0||s.decoded.operand>4095))throw new Error('명령 해석 상태를 확인하세요.');
    if(s.io){const io=s.io;if(!['page-in','segment-in','writeback'].includes(io.kind)||!['page','segment'].includes(io.unit)||!Number.isInteger(io.index)||io.index<0||io.index>=(io.unit==='page'?16:4)||!Number.isInteger(io.remaining)||io.remaining<1||io.remaining>c.ioLatency||!STAGES.includes(io.resumeStage)||!Number.isInteger(io.length)||io.length<1||io.length>64||!Number.isInteger(io.sourceStart)||!Number.isInteger(io.targetStart)||io.sourceStart<0||io.targetStart<0)throw new Error('저장장치 요청 상태를 확인하세요.');const sourceSize=io.kind==='writeback'?c.physicalWords:256,targetSize=io.kind==='writeback'?256:c.physicalWords;if(io.sourceStart+io.length>sourceSize||io.targetStart+io.length>targetSize||io.kind==='writeback'&&(!Array.isArray(io.words)||io.words.length!==io.length||io.words.some(value=>!Number.isInteger(value)||value<0||value>65535)))throw new Error('저장장치 전송 범위를 확인하세요.');}
    if(['operand-address','operand-translate','operand-read','execute','store-data','store-write'].includes(s.stage)&&!s.decoded||s.stage==='io-wait'&&!s.io)throw new Error('장치 제어 단계가 일치하지 않습니다.');
    if(s.flushReturnStatus!==null&&!['halted','waiting'].includes(s.flushReturnStatus)||s.flushQueue.length>16||s.flushQueue.some(item=>!item||item.unit!==(c.memoryMode==='paging'?'page':'segment')||!Number.isInteger(item.index)||item.index<0||item.index>=(item.unit==='page'?16:4)))throw new Error('기록 대기열을 확인하세요.');
    if(!s.buses||!['IDLE','READ','WRITE','IO','ADDRESS','INPUT','OUTPUT'].includes(s.buses.control)||typeof s.buses.active!=='boolean'||s.buses.address!==null&&(!Number.isInteger(s.buses.address)||s.buses.address<0||s.buses.address>255)||s.buses.data!==null&&(!Number.isInteger(s.buses.data)||s.buses.data<0||s.buses.data>65535)||!s.alu||!s.last||!Array.isArray(s.last.transfers)||s.last.transfers.length>32||typeof s.last.label!=='string'||s.last.label.length>512||!Array.isArray(s.last.changedRegs)||s.last.changedRegs.some(name=>!REGISTERS.includes(name))||!s.metrics)throw new Error('장치 관찰 상태를 확인하세요.');
    for(const transfer of s.last.transfers)if(!transfer||typeof transfer.from!=='string'||typeof transfer.to!=='string'||transfer.from.length>32||transfer.to.length>32||!Number.isInteger(transfer.value)||transfer.value<0||transfer.value>65535||!['address','data','control'].includes(transfer.kind))throw new Error('장치 전달 기록을 확인하세요.');
    for(const name of ['instructions','pageFaults','segmentFaults','diskReads','diskWrites'])integer(s.metrics[name],0,1000000,`장치 지표 ${name}`);
}
