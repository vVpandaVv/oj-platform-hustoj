const OPS=new Set('cpu set add length slice jump branch sleep io mem reserve unmap alloc free open close dup2 read write seek fsync unlink mkdir chmod cd list print ps jobs pwd fork spawn exec wait join exit thread_exit request release lock unlock sem_wait post pipe send receive rwlock rwunlock load store push_shared pop_shared'.split(' '));
export function validateCode(code){
    if(!Array.isArray(code)||code.length>4096)throw new Error('프로그램은 최대 4096개 명령입니다.');
    for(const [i,op] of code.entries()){
        if(!op||typeof op!=='object'||!OPS.has(op.op))throw new Error(`${i+1}번째 명령을 확인하세요.`);
        if(['jump','branch'].includes(op.op)&&(!Number.isInteger(op.target)||op.target<0||op.target>=code.length))throw new Error(`${i+1}번째 분기 목적지가 잘못되었습니다.`);
        if(['cpu','sleep'].includes(op.op)&&(!Number.isInteger(op.ticks)||op.ticks<1||op.ticks>100000))throw new Error(`${i+1}번째 실행 길이를 확인하세요.`);
        if(op.variable&&!/^[a-zA-Z][a-zA-Z0-9_]{0,31}$/.test(op.variable))throw new Error('변수 이름은 영문자로 시작해 주세요.');
    }return code;
}
export function labels(instructions){
    const positions={},code=[];for(const op of instructions)if(op.op==='label')positions[op.name]=code.length;else code.push({...op});
    for(const op of code)if(typeof op.target==='string'){if(!Object.hasOwn(positions,op.target))throw new Error(`없는 분기 이름: ${op.target}`);op.target=positions[op.target];}return validateCode(code);
}
const atom=s=>s?.startsWith('$')?s:/^-?\d+$/.test(s??'')?Number(s):s;
export function compile(source){
    if(typeof source!=='string'||source.length>131072)throw new Error('프로그램 원문은 128KiB 이하여야 합니다.');
    if(source.trim().startsWith('['))return validateCode(JSON.parse(source));
    const code=[];
    for(const [index,line] of source.split(/\r?\n/).entries()){
        const trimmed=line.trim();if(!trimmed||trimmed.startsWith('#'))continue;
        if(/^[A-Za-z][\w-]*:$/.test(trimmed)){code.push({op:'label',name:trimmed.slice(0,-1)});continue;}
        const tokens=trimmed.match(/"(?:[^"\\]|\\.)*"|'[^']*'|\S+/g)?.map(t=>t.startsWith('"')?JSON.parse(t):t.startsWith("'")?t.slice(1,-1):t)??[];
        const [name,...a]=tokens;let op;
        switch(name){
        case 'cpu':case 'sleep':op={op:name,ticks:Number(a[0])};break;
        case 'set':case 'add':op={op:name,variable:a[0],value:atom(a[1])};break;
        case 'goto':op={op:'jump',target:a[0]};break;
        case 'if':if(a[3]!=='goto')throw new Error(`${index+1}행: if 값 비교 값 goto 이름`);op={op:'branch',left:atom(a[0]),compare:a[1],right:atom(a[2]),target:a[4]};break;
        case 'mem':op={op:'mem',address:atom(a[0]),write:a[1]==='write',value:atom(a[2]??'0'),result:a[3]};break;
        case 'open':op={op:name,result:a[0],path:a[1],mode:a[2]??'read'};break;
        case 'read':op={op:name,result:a[0],fd:atom(a[1]),length:atom(a[2]??'64')};break;
        case 'write':op={op:name,fd:atom(a[0]),data:atom(a[1]),result:a[2]};break;
        case 'close':case 'fsync':op={op:name,fd:atom(a[0])};break;
        case 'seek':op={op:name,fd:atom(a[0]),offset:atom(a[1])};break;
        case 'print':op={op:name,value:atom(a[0])};break;
        case 'lock':case 'unlock':case 'sem_wait':case 'post':case 'rwunlock':op={op:name,name:a[0]};break;
        case 'rwlock':op={op:name,name:a[0],mode:a[1]??'read'};break;
        case 'load':op={op:name,name:a[1],result:a[0]};break;
        case 'store':op={op:name,name:a[0],value:atom(a[1])};break;
        case 'request':case 'release':op={op:name,resource:a[0],count:Number(a[1]??1)};break;
        case 'send':op={op:name,name:a[0],data:atom(a[1]),priority:Number(a[2]??0)};break;
        case 'receive':op={op:name,name:a[0],result:a[1]};break;
        case 'spawn':case 'exec':op={op:name,program:a[0]};break;
        case 'fork':op={op:name,variable:a[0]??'child'};break;
        case 'alloc':op={op:name,size:atom(a[0]),result:a[1]};break;
        case 'free':op={op:name,address:atom(a[0])};break;
        case 'exit':case 'thread_exit':op={op:name,code:atom(a[0]??'0')};break;
        case 'wait':case 'join':op={op:name};break;
        default:throw new Error(`${index+1}행: 알 수 없는 명령 ${name}`);
        }code.push(op);
    }return labels(code);
}
export const sourceOf=code=>JSON.stringify(code,null,2);
