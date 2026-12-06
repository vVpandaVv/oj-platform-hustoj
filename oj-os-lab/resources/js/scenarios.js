import {labels} from './programs.js?v=1.1.0-rc.2';
import {clone} from './algorithms.js?v=1.1.0-rc.2';
const cpu=ticks=>({op:'cpu',ticks}),sleep=ticks=>({op:'sleep',ticks}),mem=(page,value)=>({op:'mem',address:page*256,write:value!==undefined,value:value??0,result:'value'});
const file={path:'/home/student/input.txt',content:'운영체제에서 파일과 메모리와 CPU는 함께 동작합니다.\n'.repeat(16)};
export const copyProgram=labels([
    {op:'open',path:file.path,mode:'read',result:'input'},{op:'open',path:'/home/student/output.txt',mode:'write',result:'output'},
    {op:'label',name:'read'},{op:'read',fd:'$input',length:64,result:'chunk'},{op:'length',value:'$chunk',variable:'length'},{op:'branch',left:'$length',compare:'==',right:0,target:'done'},
    {op:'set',variable:'offset',value:0},{op:'label',name:'write'},{op:'slice',value:'$chunk',start:'$offset',variable:'remaining'},{op:'write',fd:'$output',data:'$remaining',result:'written'},
    {op:'branch',left:'$written',compare:'<=',right:0,target:'error'},{op:'add',variable:'offset',value:'$written'},{op:'branch',left:'$offset',compare:'<',right:'$length',target:'write'},{op:'jump',target:'read'},
    {op:'label',name:'done'},{op:'fsync',fd:'$output'},{op:'close',fd:'$input'},{op:'close',fd:'$output'},{op:'exit',code:0},{op:'label',name:'error'},{op:'exit',code:1}
]);
const readProgram=[{op:'open',path:file.path,result:'fd'},{op:'read',fd:'$fd',length:64,result:'data'},{op:'print',value:'$data'},{op:'close',fd:'$fd'}];
const refs=[1,2,3,4,1,2,5,1,2,3,4,5];
const memoryWork=Array.from({length:3},(_,round)=>Array.from({length:8},(_,page)=>mem(page,round+page))).flat();
const requestPair=(a,b)=>[{op:'request',resource:a},{op:'request',resource:b},cpu(1),{op:'release',vector:[1,1]}];
const counter=labels([{op:'set',variable:'i',value:0},{op:'label',name:'loop'},{op:'lock',name:'counter'},{op:'load',name:'counter',result:'x'},{op:'add',variable:'x',value:1},{op:'store',name:'counter',value:'$x'},{op:'unlock',name:'counter'},{op:'add',variable:'i',value:1},{op:'branch',left:'$i',compare:'<',right:10,target:'loop'},{op:'thread_exit'}]);
const threadParent=[{op:'spawn',program:'worker',name:'작업자 A'},{op:'spawn',program:'worker',name:'작업자 B'},{op:'join'}];
const producer=Array.from({length:5},(_,i)=>[{op:'sem_wait',name:'empty'},{op:'lock',name:'buffer'},{op:'push_shared',name:'buffer',value:i},{op:'unlock',name:'buffer'},{op:'post',name:'full'}]).flat();
const consumer=Array.from({length:5},()=>[{op:'sem_wait',name:'full'},{op:'lock',name:'buffer'},{op:'pop_shared',name:'buffer',result:'item'},{op:'print',value:'$item'},{op:'unlock',name:'buffer'},{op:'post',name:'empty'}]).flat();
const p=(name,code,extra={})=>({name,code,...extra});
const definitions=[
 ['프로그램의 일생','프로세스', '실행·타이머 대기·준비·종료·회수를 틱마다 관찰하세요.',{processes:[p('주 작업',[cpu(3),sleep(5),cpu(2)]),p('보조 계산',[cpu(12)])],objective:'complete'}],
 ['긴 작업 옆의 짧은 작업','스케줄링','같은 작업의 최초 반응 시간을 FCFS와 RR로 비교하세요.',{config:{scheduler:'FCFS',contextCost:0,quantum:2},processes:[p('A',[cpu(12)]),p('B',[cpu(2)]),p('C',[cpu(2)])],compare:{scheduler:'RR'}}],
 ['타임 슬라이스와 교환 비용','스케줄링','RR 1틱과 4틱에서 문맥 교환과 완료 시간을 비교하세요.',{config:{scheduler:'RR',quantum:1,contextCost:1},processes:[p('A',[cpu(8)]),p('B',[cpu(8)]),p('C',[cpu(8)])],compare:{quantum:4}}],
 ['I/O를 기다리는 동안','파일·장치','파일 읽기가 대기할 때 다른 작업이 CPU를 사용하는지 확인하세요.',{files:[file],processes:[p('파일 읽기',readProgram),p('계산',[cpu(30)])]}],
 ['중지와 종료','프로세스','프로세스를 중지·재개하고 종료 정보가 회수되는 차이를 관찰하세요.',{programs:{child:[cpu(20)]},processes:[p('부모',labels([{op:'fork',variable:'child'},{op:'branch',left:'$child',compare:'==',right:0,target:'child'},{op:'wait'},{op:'exit'},{op:'label',name:'child'},{op:'exec',program:'child'}]))]}],
 ['같은 주소의 다른 값','메모리','같은 가상 주소에 서로 다른 값을 기록하고 읽어 보세요.',{processes:[p('주소 공간 A',[mem(0,10),mem(0)]),p('주소 공간 B',[mem(0,20),mem(0)])],objective:'isolation'}],
 ['세 종류의 메모리 접근','메모리','0 채움·스왑 반입·보호 오류를 구분하세요.',{config:{frames:3,replacement:'FIFO'},processes:[p('메모리 접근',[mem(0,7),mem(1),mem(2),mem(3),mem(4),mem(0),mem(99)],{pageLimit:8})],objective:'protection'}],
 ['FIFO와 프레임 수','메모리','같은 참조열에서 3프레임과 4프레임의 폴트 수를 비교하세요.',{fixedReferences:true,config:{frames:3,replacement:'FIFO',contextCost:0},processes:[p('참조열',refs.map(n=>mem(n)))],compare:{frames:4},objective:'references'}],
 ['메모리가 부족한 컴퓨터','통합 진단','스왑과 파일 복사가 같은 장치에서 경합하는 원인을 추적하세요.',{config:{frames:3,ioLatency:3},files:[file],processes:[p('파일 복사',copyProgram),p('큰 작업 집합',memoryWork)],compare:{frames:16},objective:'copy'}],
 ['읽기 권한이 있는데 열리지 않음','파일·권한','파일 권한과 상위 디렉터리의 탐색 권한을 구분하세요.',{files:[file],processes:[p('접근 검사',[{op:'open',path:file.path,result:'fd'}],{uid:2000,gid:2000})],setup:'permissions',objective:'permission'}],
 ['삭제했는데 공간이 남음','파일·장치','이름 삭제 후 열린 참조를 닫을 때 블록이 회수되는지 관찰하세요.',{files:[file],processes:[p('파일 보유',[{op:'open',path:file.path,result:'fd'},sleep(25),{op:'close',fd:'$fd'}]),p('이름 삭제',[{op:'unlink',path:file.path}],{arrival:2})],objective:'orphan'}],
 ['버퍼 기록과 전원 차단','파일·장치','write 직후와 fsync 완료 후의 가상 전원 차단을 비교하세요.',{files:[{path:'/home/student/state.txt',content:'OLD'}],processes:[p('파일 저장',[{op:'open',path:'/home/student/state.txt',mode:'readwrite',result:'fd'},{op:'write',fd:'$fd',data:'NEW'},sleep(4),{op:'fsync',fd:'$fd'},{op:'close',fd:'$fd'}])],objective:'durability'}],
 ['디스크가 꽉 찬 복사','파일·장치','부분 쓰기와 공간 부족을 파일 내용·반환값으로 확인하세요.',{config:{blocks:8,fileAllocation:'LINKED'},files:[file,{path:'/tmp/filler.txt',content:'x'.repeat(256)}],processes:[p('파일 복사',copyProgram)],objective:'diskfull'}],
 ['가득 찬 파이프','통신','유한 파이프의 대기·깨우기와 마지막 쓰기 참조의 EOF를 관찰하세요.',{config:{pipeCapacity:8},pipes:{channel:{capacity:8}},processes:[p('생산자',Array.from({length:4},()=>({op:'write',fd:4,data:'12345678'})),{fds:{4:{type:'pipe-write',id:'channel'}}}),p('소비자',[sleep(8),...Array.from({length:5},()=>[{op:'read',fd:3,length:8,result:'data'},{op:'print',value:'$data'}]).flat()],{fds:{3:{type:'pipe-read',id:'channel'}}})]}],
 ['사라진 카운터 증가','동기화','잠금 유무에 따라 공유 카운터의 값이 달라지는 틱을 찾으세요.',{config:{scheduler:'RR',quantum:1,contextCost:0,locking:'NONE'},programs:{worker:counter},processes:[p('작업 관리자',threadParent)],compare:{locking:'MUTEX'},objective:'counter'}],
 ['서로 기다리는 두 잠금','교착상태','A→B와 B→A 요청의 대기 관계가 순환하는 장면을 보세요.',{config:{quantum:1,contextCost:0},processes:[p('P1',[{op:'lock',name:'A'},{op:'lock',name:'B'},{op:'unlock',name:'B'},{op:'unlock',name:'A'}]),p('P2',[{op:'lock',name:'B'},{op:'lock',name:'A'},{op:'unlock',name:'A'},{op:'unlock',name:'B'}])],objective:'deadlock'}],
 ['생산자와 소비자의 협력','동기화','empty·full 세마포어와 뮤텍스의 역할을 확인하세요.',{config:{quantum:1,contextCost:0},shared:{buffer:[]},semaphores:{empty:{value:3,queue:[]},full:{value:0,queue:[]}},processes:[p('생산자',producer),p('소비자',consumer)],objective:'buffer'}],
 ['자식 프로그램과 열린 파일','프로세스','fork·exec·wait와 상속한 파일 오프셋의 관계를 관찰하세요.',{files:[file],programs:{child:[{op:'read',fd:3,length:12,result:'data'},{op:'print',value:'$data'}]},processes:[p('부모',labels([{op:'open',path:file.path,result:'fd'},{op:'fork',variable:'child'},{op:'branch',left:'$child',compare:'==',right:0,target:'child'},{op:'read',fd:'$fd',length:12,result:'data'},{op:'wait'},{op:'exit'},{op:'label',name:'child'},{op:'exec',program:'child'}]))]}],
 ['느려진 컴퓨터 복구','통합 진단','CPU·페이지 교체·장치 경합의 원인을 증거로 설명하세요.',{config:{quantum:16,frames:4,ioLatency:3},files:[file],processes:[p('파일 복사',copyProgram),p('메모리 부하',memoryWork),p('긴 계산',[cpu(60)]),p('사용자 작업',[sleep(3),cpu(2)],{arrival:2})],compare:{quantum:2,frames:16},objective:'copy'}],
 ['멈춘 데이터 처리 복구','통신','EOF를 막는 불필요한 쓰기 참조를 찾아 닫으세요.',{pipes:{channel:{capacity:64}},processes:[p('입력 생산자',[{op:'write',fd:4,data:'complete'}],{fds:{4:{type:'pipe-write',id:'channel'}}}),p('결과 소비자',[{op:'read',fd:3,length:64,result:'a'},{op:'read',fd:3,length:64,result:'eof'}],{fds:{3:{type:'pipe-read',id:'channel'}}}),p('참조 보유자',[cpu(1),{op:'jump',target:0}],{fds:{4:{type:'pipe-write',id:'channel'}}})],objective:'eof'}],
 ['선점하면 언제 달라지는가','스케줄링','짧은 작업이 도착한 틱의 SJF와 SRTF 선택을 비교하세요.',{config:{scheduler:'SJF',contextCost:0},processes:[p('P1',[cpu(8)]),p('P2',[cpu(2)],{arrival:1})],compare:{scheduler:'SRTF'}}],
 ['여러 준비 큐','스케줄링','고정 큐와 피드백 큐의 강등·승격·기아 완화를 관찰하세요.',{config:{scheduler:'MLQ',quantum:2,contextCost:0,boostPeriod:16},processes:[p('계산',[cpu(30)]),p('대화형',[cpu(1),sleep(4),cpu(1),sleep(4),cpu(1)]),p('낮은 큐',[cpu(4)],{level:2,priority:20})],compare:{scheduler:'MLFQ'}}],
 ['어떤 페이지를 내보낼까','메모리','FIFO·LRU·LFU·Clock·OPT의 최초 선택 차이를 찾으세요.',{fixedReferences:true,config:{frames:3,replacement:'LRU',contextCost:0},processes:[p('참조열',refs.map(n=>mem(n)))],compare:{replacement:'CLOCK'},objective:'references'}],
 ['충분한 총 공간과 할당 실패','메모리','빈 영역 탐색과 분할을 네 가지 Fit 알고리즘으로 비교하세요.',{holes:[100,500,200,300,600],config:{memoryMode:'contiguous',allocation:'FIRST',contextCost:0,memoryUnits:1705},processes:[p('연속 할당',[212,417,112,426].map(size=>({op:'alloc',size})))],compare:{allocation:'BEST'},objective:'allocation'}],
 ['같은 자원 요청의 다른 결과','교착상태','탐지·순서 예방·은행원 회피의 요청 승인 여부를 비교하세요.',{resources:{A:1,B:1},config:{quantum:1,contextCost:0,deadlock:'DETECT'},processes:[p('P1',requestPair('A','B'),{maximum:[1,1]}),p('P2',requestPair('B','A'),{maximum:[1,1]})],compare:{deadlock:'BANKER'},objective:'resource'}],
 ['순환이 있어도 진행 가능한 자원','교착상태','다중 인스턴스 자원을 단일 잠금 그래프와 구분하세요.',{resources:{A:2,B:1},initialResourceState:{allocation:[[1,0],[0,1]],requests:[[0,1],[1,0]],available:[1,0]},processes:[p('P1',[{op:'request',resource:'B'},{op:'release',vector:[1,1]}],{maximum:[1,1]}),p('P2',[{op:'request',resource:'A'},{op:'release',vector:[1,1]}],{maximum:[1,1]})]}],
 ['디스크 헤드의 이동','파일·장치','FCFS·SSTF·SCAN 계열의 헤드 경로와 이동량을 비교하세요.',{config:{device:'hdd',disk:'FCFS',head:53,tracks:200},diskRequests:[98,183,37,122,14,124,65,67],processes:[],compare:{disk:'SSTF'},objective:'disk'}],
 ['파일의 네 번째 블록 찾기','파일·장치','파일 논리 블록에서 물리 블록까지 참조한 경로를 비교하세요.',{files:[file],config:{fileAllocation:'LINKED',frames:8},processes:[p('임의 접근',[{op:'open',path:file.path,result:'fd'},{op:'seek',fd:'$fd',offset:780},{op:'read',fd:'$fd',length:1,result:'data'},{op:'close',fd:'$fd'}])],compare:{fileAllocation:'INDEXED'}}],
 ['계속 들어오는 독자와 작성자','파일·권한','읽기·쓰기 요청의 진입과 기아 가능성을 비교하세요.',{files:[{path:'/home/student/shared.txt',content:'start'}],config:{quantum:1,contextCost:0,readers:'READERS'},processes:[p('작성자',[{op:'rwlock',mode:'write'},{op:'open',path:'/home/student/shared.txt',mode:'append',result:'fd'},{op:'write',fd:'$fd',data:' + writer'},{op:'fsync',fd:'$fd'},{op:'close',fd:'$fd'},{op:'rwunlock'}],{arrival:1}),...Array.from({length:6},(_,i)=>p(`독자 ${i+1}`,[{op:'rwlock',mode:'read'},{op:'open',path:'/home/student/shared.txt',result:'fd'},{op:'read',fd:'$fd',length:64,result:'content'},cpu(2),{op:'close',fd:'$fd'},{op:'rwunlock'}],{arrival:i}))],compare:{readers:'FAIR'}}],
 ['중요한 메시지의 순서','통신','FIFO와 우선순위 큐에서 다음 수신 메시지를 비교하세요.',{mailboxes:{messages:{capacity:4}},processes:[p('송신자',[{op:'send',name:'messages',data:'낮음',priority:1},{op:'send',name:'messages',data:'높음',priority:9},{op:'send',name:'messages',data:'보통',priority:5}]),p('수신자',[sleep(8),...Array.from({length:3},()=>[{op:'receive',name:'messages',result:'message'},{op:'print',value:'$message'}]).flat()])],compare:{messages:'PRIORITY'}}],
 ['기다리는 동안 CPU를 쓰는가','동기화','블로킹·스핀·Peterson의 대기 방식과 임계 구역을 비교하세요.',{config:{quantum:1,contextCost:0,locking:'MUTEX'},programs:{worker:counter},processes:[p('작업 관리자',threadParent)],compare:{locking:'TAS'},objective:'counter'}],
 ['세 정책이 만나는 장면','통합 진단','CPU·메모리·디스크 정책을 하나씩 바꾸며 인과관계를 추적하세요.',{files:[file],config:{frames:4,device:'hdd',quantum:4},processes:[p('파일 복사',copyProgram),p('메모리 작업',memoryWork),p('계산',[cpu(24)])],compare:{replacement:'CLOCK'},objective:'copy'}],
];
export const SCENARIOS=definitions.map(([title,category,goal,data],i)=>({id:`l${String(i+1).padStart(2,'0')}`,title,category,goal,objective:'complete',...data}));
export function scenario(id){const found=SCENARIOS.find(s=>s.id===id);if(!found)throw new Error('등록된 실습이 아닙니다.');return clone(found);}
export function selfCheck(scenario,s){
    if(scenario.checks?.length){
        const results=scenario.checks.map(c=>{if(c.type==='file'){const n=s.fs.nodes[s.fs.paths[c.path]];return n?.data?.join(',')===[...new TextEncoder().encode(c.value)].join(',');}if(c.type==='shared')return JSON.stringify(s.shared[c.name])===JSON.stringify(c.value);if(c.type==='finished')return s.tasks.some(t=>t.name===c.name&&['exited','reaped'].includes(t.state));if(c.type==='metric')return Number.isFinite(s.metrics[c.name])&&s.metrics[c.name]<=c.max;if(c.type==='no-deadlock')return s.status==='complete'&&!s.deadlock.tasks.length;return false;});return {passed:results.every(Boolean),detail:`예제 완료 조건 ${results.filter(Boolean).length}/${results.length} 충족`};
    }
    const done=s.status==='complete',tasks=s.tasks,kind=scenario.objective;let passed=done,detail=done?'모든 작업과 장치 요청이 완료되었습니다.':'아직 실행 중이거나 해결할 대기가 남아 있습니다.';
    if(kind==='isolation'){passed=tasks[0]?.locals.value===10&&tasks[1]?.locals.value===20;detail='두 프로세스의 같은 가상 주소에서 10과 20을 각각 읽습니다.';}
    if(kind==='counter'){passed=s.shared.counter===20&&done;detail=`공유 카운터 ${s.shared.counter}/20 · 잠금과 실행 순서를 확인하세요.`;}
    if(kind==='deadlock'||kind==='resource'){passed=s.deadlock.tasks.length>0||done;detail=s.deadlock.tasks.length?`교착 확인: ${s.deadlock.tasks.join(', ')}`:'요청 처리·종료 결과를 비교하세요.';}
    if(kind==='copy'){const a=s.fs.nodes[s.fs.paths[file.path]],b=s.fs.nodes[s.fs.paths['/home/student/output.txt']];passed=Boolean(done&&a&&b&&JSON.stringify(a.data)===JSON.stringify(b.data));detail='입출력 완료와 원본·복사본의 바이트 일치를 함께 검사합니다.';}
    if(kind==='protection'){passed=tasks.some(t=>t.error==='EFAULT_PROTECTION');detail='유효하지 않은 주소의 보호 오류가 발생해야 합니다.';}
    if(kind==='permission'){passed=tasks.some(t=>t.error==='EACCES')||done&&tasks.some(t=>t.locals.fd>=3);detail='오류가 난 경로와 권한을 확인하고 조건을 바꿔 다시 실험하세요.';}
    if(kind==='orphan'){passed=!Object.values(s.fs.nodes).some(n=>n.type==='file');detail='마지막 열린 참조를 닫은 뒤 파일 객체와 블록을 회수합니다.';}
    if(kind==='durability'){const n=s.fs.nodes[s.fs.paths['/home/student/state.txt']];passed=n?.diskData?.slice(0,3).join(',')==='78,69,87';detail='영속 기록의 처음 세 바이트가 NEW인지 확인합니다.';}
    if(kind==='diskfull'){passed=tasks.some(t=>t.exitCode===1||t.error?.startsWith('ENOSPC'));detail='공간 부족과 부분 복사 결과가 실제로 반영되어야 합니다.';}
    if(kind==='buffer'){passed=done&&s.shared.buffer?.length===0;detail='생산한 다섯 항목을 한 번씩 소비하고 버퍼가 비어야 합니다.';}
    if(kind==='eof'){passed=tasks.find(t=>t.name==='결과 소비자')?.state==='exited';detail='불필요한 쓰기 참조를 닫아 소비자가 EOF를 받아야 합니다.';}
    if(kind==='references')detail=`페이지 폴트 ${s.metrics.pageFaults}회 · 적중 ${s.metrics.pageHits}회`;
    if(kind==='disk')detail=`헤드 이동 ${s.metrics.headDistance}트랙`;
    if(kind==='allocation')detail=`할당 결과: ${tasks[0]?.error??'모두 성공'}`;
    return {passed,detail};
}
