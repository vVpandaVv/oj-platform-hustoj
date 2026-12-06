import {config,clone,chooseTask,diskChoice} from './algorithms.js?v=1.1.0-rc.2';
import {FileSystem,bytes,text} from './filesystem.js?v=1.1.0-rc.2';
import {Memory} from './memory.js?v=1.1.0-rc.2';
import {Concurrency} from './concurrency.js?v=1.1.0-rc.2';
export const ENGINE_VERSION='1.0.0-rc.1';
export class Kernel {
    constructor(scenario,overrides={}) {
        this.scenario=clone(scenario);this.c=config({...scenario.config,...overrides});
        if(this.c.replacement==='OPT'&&(!scenario.fixedReferences||scenario.processes?.length!==1||scenario.processes[0].code.some(op=>op.op!=='mem'||!Number.isInteger(op.address))))throw new Error('OPT는 단일 고정 참조열 실습에서만 선택할 수 있습니다.');
        this.s={version:ENGINE_VERSION,time:0,serial:0,nextTask:1,status:'paused',current:null,lastTask:null,contextLeft:0,tasks:[],groups:{0:{pid:0,uid:1000,gid:1000,cwd:'/home/student',fds:{},pages:{},pageLimit:64,readOnly:[]}},events:[],decisions:[],timeline:[],console:[],metrics:{userTicks:0,kernelTicks:0,contextTicks:0,idleTicks:0,switches:0,pageFaults:0,pageHits:0,bytesRead:0,bytesWritten:0,headDistance:0,spinTicks:0},io:{queue:[],active:null,head:this.c.head,direction:this.c.direction,next:1},deadlock:{tasks:[],edges:[]}};
        if(this.c.scheduler==='PREEMPTIVE'&&this.c.aging)this.s.priorityAgingRule='dispatch';
        this.fs=new FileSystem(this);this.memory=new Memory(this);this.concurrent=new Concurrency(this);this.memory.init(scenario.holes);this.fs.init(scenario.files??[]);this.concurrent.init(scenario);
        for(const p of scenario.processes??[])this.spawn(p);
        for(const request of scenario.diskRequests??[])this.queueIO({kind:'trace',track:request,action:'trace'});
        if(scenario.initialResourceState){const r=this.s.resources;for(let i=0;i<this.s.tasks.length;i++){const id=this.s.tasks[i].id;r.allocation[id]=clone(scenario.initialResourceState.allocation[i]);r.requests[id]=clone(scenario.initialResourceState.requests[i]);this.s.tasks[i].state='blocked';this.s.tasks[i].wait={type:'resource',vector:r.requests[id]};}r.available=clone(scenario.initialResourceState.available);}
        if(scenario.setup==='permissions')this.s.fs.nodes[this.s.fs.paths['/home/student']].mode=448;
        for(const event of this.s.events)event.time=0;
        this.scenarioHash=JSON.stringify(this.scenario);
    }
    group(task){return this.s.groups[task.pid??0];}
    value(task,value){if(typeof value==='string'&&value.startsWith('$'))return task.locals[value.slice(1)]??0;return value;}
    event(type,message,data={}){const id=++this.s.serial;this.s.events.push({id,time:this.eventBoundary??this.s.time,type,message,cause:this.currentCause??null,...data});return id;}
    decision(domain,reason,data={}){this.s.decisions.push({id:++this.s.serial,domain,reason,...data});}
    output(value){this.s.console.push(typeof value==='string'?value:JSON.stringify(value));if(this.s.console.length>200)this.s.console.shift();}
    spawn(input,parent=null,thread=false){
        const live=this.s.tasks.filter(t=>!['exited','reaped'].includes(t.state));
        if(live.length>=64||!thread&&new Set(live.map(t=>t.pid)).size>=32||this.s.tasks.length>=512)throw new Error('동시 작업 또는 실행 이력 한도에 도달했습니다.');
        const declared=input.maximum,usesResource=(input.code??[]).some(op=>op.op==='request');
        if(this.c.deadlock==='BANKER'&&usesResource&&!Array.isArray(declared))throw new Error('은행원 알고리즘에는 최대 자원 요구량을 사전에 선언해야 합니다.');
        if(declared&&(!Array.isArray(declared)||declared.length!==this.s.resources.total.length||declared.some((n,i)=>!Number.isInteger(n)||n<0||n>this.s.resources.total[i])))throw new Error('최대 자원 요구량을 확인하세요.');
        const id=this.s.nextTask++,pid=thread?parent.pid:id,code=clone(input.code??[]);
        if(!thread){const pg=parent?this.group(parent):this.s.groups[0];this.s.groups[pid]={pid,ppid:parent?.pid??0,uid:input.uid??pg.uid,gid:input.gid??pg.gid,cwd:pg.cwd,fds:clone(input.fds??pg.fds),pages:{},pageLimit:input.pageLimit??64,readOnly:input.readOnly??[]};}
        const task={id,pid,parent:parent?.id??0,name:String(input.name??`P${id}`).slice(0,60),code,pc:0,locals:{},arrival:input.arrival??(this.s.time+(this.executing?1:0)),state:'new',wait:null,priority:input.priority??10,level:input.level??0,levelUsed:0,budget:0,remaining:code[0]?.op==='cpu'?code[0].ticks:1,readyOrder:0,readyAt:0,response:null,finishedAt:null,cpuTime:0,kernelTime:0,readyTime:0,waitTimes:{},aging:this.c.aging,faultPC:null,error:null};
        this.s.tasks.push(task);this.concurrent.addTask(task,input.maximum);if(task.arrival<=this.s.time)this.ready(task);this.event('spawn',`${task.name} 생성`,{task:id,pid});return task;
    }
    ready(task){if(!task||['exited','reaped'].includes(task.state))return;task.state='ready';task.wait=null;task.readyAt=this.eventBoundary??this.s.time;task.readyOrder=++this.s.serial;this.remaining(task);}
    remaining(task){const op=task.code[task.pc];task.remaining=op?.op==='cpu'?(task.cpuLeft??op.ticks):1;}
    observe(){
        const s=this.s,out={'CPU':{task:s.current,context:s.contextLeft},'장치':{head:s.io.head,active:s.io.active?.id,remaining:s.io.active?.remaining,queue:s.io.queue.map(r=>r.id)},'가용 자원':s.resources.available,'공유 값':s.shared,'파이프':s.pipes,'메시지':s.mailboxes};
        for(const t of s.tasks)out[`작업 T${t.id}`]={state:t.state,pc:t.pc,remaining:t.remaining,budget:t.budget,wait:t.wait,locals:t.locals};
        for(const f of s.frames)out[`프레임 ${f.index}`]={kind:f.kind??'free',key:f.key,busy:f.busy,dirty:f.dirty,ref:f.ref,frequency:f.frequency,values:f.values};
        for(const [name,lock] of Object.entries(s.locks))out[`잠금 ${name}`]=lock;
        for(const [id,d] of Object.entries(s.fs.open))out[`열린 파일 ${id}`]={inode:d.node,offset:d.offset};
        for(const n of Object.values(s.fs.nodes).filter(n=>n.type==='file')){let hash=0;for(const byte of n.data)hash=(Math.imul(hash,31)+byte)|0;out[`파일 inode ${n.id}`]={length:n.data.length,hash,blocks:n.blocks,links:n.links};}
        return clone(out);
    }
    block(task,type,data={}){task.state='blocked';task.wait={type,...data};if(this.s.current===task.id)this.s.current=null;this.event('block',`${task.name}: ${data.reason??type} 대기`,{task:task.id,wait:clone(task.wait)});}
    wake(task){if(task?.state==='stopped'){task.wait=null;return;}if(task?.state==='blocked'){this.ready(task);this.event('wake',`${task.name}: 다시 준비`,{task:task.id});}}
    wakeType(type){for(const t of this.s.tasks)if(t.wait?.type===type)this.wake(t);}
    wakePipes(){this.wakeType('pipe');}
    clearFrame(frame){this.memory.clear(frame);}
    queueIO(input){
        const io=this.s.io,order=++this.s.serial,id=io.next++,track=input.track??((input.block??0)%this.c.tracks);
        const existing=[io.active,...io.queue].find(r=>r&&input.dedupe&&r.dedupe===input.dedupe);if(existing)return existing.id;
        const request={...input,id,order,track,issued:this.eventBoundary??this.s.time,cause:this.currentCause??null};io.queue.push(request);this.event('io-request',`${request.kind} 요청 #${id}`,{request:id,block:request.block,track,file:request.file,task:request.task});return id;
    }
    cache(task,block,file){
        let frame=this.s.frames.find(f=>f.kind==='cache'&&f.block===block);
        if(frame){if(frame.busy){this.block(task,'cache',{block});return false;}frame.ref=true;frame.frequency++;frame.last=++this.s.serial;return true;}
        frame=this.memory.frame(task);if(!frame)return false;
        Object.assign(frame,{kind:'cache',block,file,key:`file:${block}`,dirty:false,busy:true,ref:true,frequency:1,loaded:++this.s.serial,last:this.s.serial});
        this.queueIO({kind:'read',block,file,task:task.id,frame:frame.index,action:'cache',dedupe:`cache:${block}`});this.block(task,'cache',{block,file});return false;
    }
    flush(frame){
        if(frame.busy||!frame.dirty)return;
        const node=this.s.fs.nodes[frame.file];if(!node){this.clearFrame(frame);return;}
        const logical=node.blocks.indexOf(frame.block);if(logical<0){frame.dirty=false;return;}
        frame.busy=true;
        this.queueIO({kind:'write',block:frame.block,file:frame.file,frame:frame.index,logical,data:node.data.slice(logical*this.fs.payload(),(logical+1)*this.fs.payload()),action:'flush'});
    }
    advanceIO(){
        const io=this.s.io;
        if(!io.active&&io.queue.length){
            const choice=this.c.device==='hdd'?diskChoice(io.queue,io.head,io.direction,this.c.disk,this.c.tracks):{request:io.queue[0],target:io.queue[0].track,direction:io.direction,reason:'고정 지연 장치: 도착 순서'};
            io.direction=choice.direction;this.decision('disk',choice.reason,{head:io.head,target:choice.target,candidates:io.queue.map(r=>({id:r.id,track:r.track,order:r.order}))});
            if(choice.request){io.queue=io.queue.filter(r=>r.id!==choice.request.id);io.active={...choice.request,target:choice.target,remaining:this.c.device==='hdd'?Math.abs(io.head-choice.target)*this.c.seekCost+this.c.transferCost:this.c.ioLatency,seekRemaining:Math.abs(io.head-choice.target)*this.c.seekCost,start:this.s.time};}
            else io.active={kind:'move',action:'move',target:choice.target,remaining:Math.abs(io.head-choice.target)*this.c.seekCost,seekRemaining:Math.abs(io.head-choice.target)*this.c.seekCost,start:this.s.time};
        }
        const r=io.active;if(!r)return;
        if(this.c.device==='hdd'&&r.seekRemaining>0){r.seekRemaining--;if(r.seekRemaining%this.c.seekCost===0&&io.head!==r.target){io.head+=Math.sign(r.target-io.head);this.s.metrics.headDistance++;}}
        r.remaining--;if(r.remaining<=0){io.active=null;return r;}return null;
    }
    finishIO(r){
        const frame=this.s.frames[r.frame];this.event('io-complete',`${r.kind} 요청 #${r.id??'이동'} 완료`,{request:r.id,block:r.block,track:r.track,file:r.file,task:r.task,frame:r.frame,issuedAt:r.issued,cause:r.cause});
        if(r.action==='cache'&&frame){frame.busy=false;this.wakeType('cache');}
        if(r.action==='flush'&&frame){this.fs.diskWrite(r);frame.busy=false;frame.dirty=false;this.wakeType('sync');this.wakeType('memory');this.wakeType('cache');}
        if(r.action==='evict'&&frame){if(this.s.swap[r.slot])this.s.swap[r.slot].persisted=true;this.clearFrame(frame);this.wakeType('memory');this.wakeType('page');}
        if(r.action==='page'&&frame){frame.values=clone(this.s.swap[r.slot]?.values??{});frame.busy=false;this.wakeType('page');}
        if(r.action==='sleep-io'){const task=this.s.tasks.find(t=>t.id===r.task);if(task){task.pc++;this.wake(task);}}
        if(frame?.kind==='anon'&&!this.s.tasks.some(t=>t.pid===frame.pid&&!['exited','reaped'].includes(t.state))){const map=this.s.groups[frame.pid]?.pages[frame.page];if(map?.swap!==null&&map?.swap!==undefined)this.s.swap[map.swap]=null;this.clearFrame(frame);}
        if(r.file)this.fs.collect(r.file);
    }
    futureReferences(task){if(!this.scenario.fixedReferences)return [];return task.code.slice(task.pc+1).filter(op=>op.op==='mem').map(op=>`${task.pid}:${Math.floor(op.address/this.c.pageSize)}`);}
    exit(task,code=0,whole=false){
        const group=this.group(task),members=whole?this.s.tasks.filter(t=>t.pid===task.pid):[task];
        for(const t of members){if(['exited','reaped'].includes(t.state))continue;t.state='exited';t.wait=null;t.exitCode=code;t.finishedAt=this.s.time+1;this.concurrent.releaseTask(t);if(this.s.current===t.id)this.s.current=null;}
        if(!this.s.tasks.some(t=>t.pid===task.pid&&!['exited','reaped'].includes(t.state))){for(const fd of Object.keys(group.fds)){try{this.fs.close(task,fd);}catch{delete group.fds[fd];}}this.memory.release(task.pid);}
        this.wakeType('wait');this.event('exit',`${task.name}: 종료 ${code}`,{task:task.id});
    }
    operation(task,op){
        const val=v=>this.value(task,v),g=this.group(task);
        switch(op.op){
        case 'cpu':task.cpuLeft??=op.ticks;if(!Number.isInteger(task.cpuLeft)||task.cpuLeft<1)throw new Error('EINVAL_CPU');task.cpuLeft--;if(task.cpuLeft){task.remaining=task.cpuLeft;return {advance:false};}delete task.cpuLeft;return {value:0};
        case 'set':return {value:val(op.value),variable:op.variable};
        case 'add':return {value:Number(task.locals[op.variable]??0)+Number(val(op.value)),variable:op.variable};
        case 'length':return {value:bytes(val(op.value)).length,variable:op.variable};
        case 'slice':return {value:bytes(val(op.value)).slice(Number(val(op.start))),variable:op.variable};
        case 'jump':task.pc=op.target;return {advance:false};
        case 'branch':{const a=val(op.left),b=val(op.right),yes=op.compare==='=='?a===b:op.compare==='!='?a!==b:op.compare==='<'?a<b:op.compare==='>'?a>b:op.compare==='<='?a<=b:a>=b;if(yes){task.pc=op.target;return {advance:false};}return {value:0};}
        case 'sleep':this.block(task,'timer',{until:this.s.time+1+op.ticks});task.pc++;return null;
        case 'io':this.queueIO({kind:'device',block:op.block??0,action:'sleep-io',task:task.id});this.block(task,'io',{});return null;
        case 'mem':return this.memory.access(task,Number(val(op.address)),Boolean(op.write),val(op.value));
        case 'reserve':{const start=g.pageLimit*this.c.pageSize;g.pageLimit+=op.pages??1;return {value:start};}
        case 'unmap':{const p=Math.floor(Number(val(op.address))/this.c.pageSize),map=g.pages[p];if(map?.frame!==null&&map?.frame!==undefined)this.clearFrame(this.s.frames[map.frame]);if(map?.swap!==null&&map?.swap!==undefined)this.s.swap[map.swap]=null;delete g.pages[p];g.invalid??=[];g.invalid.push(p);return {value:0};}
        case 'alloc':return {value:this.memory.allocate(task,Number(val(op.size)))};
        case 'free':return {value:this.memory.free(task,Number(val(op.address)))};
        case 'open':{const fd=this.fs.open(task,String(val(op.path)),op.mode??'read');return fd===null?null:{value:fd};}
        case 'close':return {value:this.fs.close(task,val(op.fd))};
        case 'dup2':{const old=val(op.fd),target=op.targetFd,ref=g.fds[old];if(!ref||!Number.isInteger(target)||target<0||target>63)throw new Error('EBADF');if(old===target)return {value:target};if(g.fds[target])this.fs.close(task,target);g.fds[target]=clone(ref);return {value:target};}
        case 'read':{const ref=g.fds[val(op.fd)];if(ref?.type?.startsWith('pipe'))return this.concurrent.pipe(task,op);const data=this.fs.read(task,val(op.fd),Number(val(op.length??64)));return data===null?null:{value:data};}
        case 'write':{const ref=g.fds[val(op.fd)];if(ref?.type?.startsWith('pipe'))return this.concurrent.pipe(task,op);if(!ref&&(val(op.fd)===1||val(op.fd)===2)){this.output(text(val(op.data)));return {value:bytes(val(op.data)).length};}const n=this.fs.write(task,val(op.fd),val(op.data));return n===null?null:{value:n};}
        case 'seek':{const d=this.fs.description(task,val(op.fd)),offset=Number(val(op.offset));if(!Number.isInteger(offset)||offset<0)throw new Error('EINVAL_OFFSET');d.offset=offset;return {value:offset};}
        case 'fsync':return this.fs.sync(task,val(op.fd))?{value:0}:null;
        case 'unlink':return {value:this.fs.unlink(task,String(val(op.path)))};
        case 'mkdir':return {value:this.fs.mkdir(task,String(val(op.path)))};
        case 'chmod':return {value:this.fs.chmod(task,String(val(op.path)),Number(op.mode))};
        case 'cd':{const {node,path}=this.fs.resolve(task,String(val(op.path)),1);if(node.type!=='dir')throw new Error('ENOTDIR');g.cwd=path;this.s.groups[0].cwd=path;return {value:0};}
        case 'list':{const path=this.fs.resolve(task,String(val(op.path??'.')),4).path;this.output(Object.entries(this.s.fs.paths).filter(([p])=>this.fs.parent(p)===path&&p!==path).map(([p,id])=>`${this.s.fs.nodes[id].mode.toString(8)} ${p}`).join('\n'));return {value:0};}
        case 'print':this.output(Array.isArray(val(op.value))?text(val(op.value)):String(val(op.value)));return {value:0};
        case 'ps':case 'jobs':this.output(this.s.tasks.map(t=>`${t.id}\t${t.name}\t${t.state}`).join('\n'));return {value:0};
        case 'pwd':this.output(g.cwd);return {value:0};
        case 'fork':{const child=this.spawn({name:`${task.name} 자식`,code:task.code,maximum:clone(this.s.resources.maximum[task.id])},task);child.pc=op.target??task.pc+1;child.locals=clone(task.locals);child.locals[op.variable??'child']=0;const cg=this.group(child);cg.pageLimit=g.pageLimit;cg.readOnly=[...g.readOnly];cg.invalid=[...(g.invalid??[])];for(const [page,map] of Object.entries(g.pages)){const source=map.frame!==null?this.s.frames[map.frame]?.values:this.s.swap[map.swap]?.values??map.initial;if(source)cg.pages[page]={frame:null,swap:null,initial:clone(source)};}this.remaining(child);return {value:child.pid,variable:op.variable??'child'};}
        case 'spawn':{const code=this.scenario.programs?.[op.program];if(!code)throw new Error('ENOENT_PROGRAM');const child=this.spawn({name:op.name??op.program,code,priority:task.priority},task,true);return {value:child.id};}
        case 'exec':{const code=this.scenario.programs?.[op.program];if(!code)throw new Error('ENOENT_PROGRAM');this.memory.release(task.pid);g.pages={};task.code=clone(code);task.pc=0;task.locals={};return {advance:false};}
        case 'wait':{const children=this.s.tasks.filter(t=>t.parent===task.id&&t.pid!==task.pid&&t.state!=='reaped');const done=children.find(t=>t.state==='exited');if(done){done.state='reaped';return {value:done.exitCode};}if(!children.length)throw new Error('ECHILD');this.block(task,'wait',{});return null;}
        case 'join':{const others=this.s.tasks.filter(t=>t.pid===task.pid&&t.id!==task.id);if(others.some(t=>!['exited','reaped'].includes(t.state))){this.block(task,'wait',{});return null;}return {value:0};}
        case 'exit':this.exit(task,Number(val(op.code??0)),true);return {advance:false};
        case 'thread_exit':this.exit(task,Number(val(op.code??0)));return {advance:false};
        case 'request':case 'release':return this.concurrent.resource(task,op);
        case 'lock':case 'unlock':return this.concurrent.lock(task,op);
        case 'sem_wait':case 'post':return this.concurrent.semaphore(task,op);
        case 'pipe':return this.concurrent.pipe(task,op);
        case 'send':case 'receive':return this.concurrent.message(task,op);
        case 'rwlock':case 'rwunlock':return this.concurrent.rwlock(task,op);
        case 'load':return {value:this.s.shared[op.name]??0};
        case 'store':this.concurrent.shared(op.name,val(op.value));return {value:0};
        case 'push_shared':if(!Array.isArray(this.s.shared[op.name]))throw new Error('EINVAL_SHARED');this.concurrent.shared(op.name,[...this.s.shared[op.name],val(op.value)]);return {value:0};
        case 'pop_shared':{const data=this.s.shared[op.name];if(!Array.isArray(data)||!data.length)throw new Error('EEMPTY_SHARED');const first=data[0];this.concurrent.shared(op.name,data.slice(1));return {value:first};}
        default:throw new Error(`지원하지 않는 명령: ${op.op}`);
        }
    }
    execute(task){
        const op=task.code[task.pc];if(!op){this.exit(task);return;}
        const user=['cpu','set','add','branch','jump','load','store','length','slice'].includes(op.op);task.cpuTime++;if(user)this.s.metrics.userTicks++;else{task.kernelTime++;this.s.metrics.kernelTicks++;}
        const descriptorInfo=['read','write'].includes(op.op)?{resolvedFd:this.value(task,op.fd),descriptor:clone(this.group(task).fds[this.value(task,op.fd)]??null)}:{};
        this.currentCause=this.event('instruction',`${task.name}: ${op.op}`,{task:task.id,pc:task.pc,operation:clone(op),...descriptorInfo});
        this.executing=true;try{
            const result=this.operation(task,op);if(result){if(Object.hasOwn(result,'value')){task.locals.last=result.value;if(op.result||result.variable)task.locals[op.result??result.variable]=result.value;}if(result.advance!==false)task.pc++;}
        }catch(error){task.locals.errno=error.message;task.locals.last=-1;if(op.result)task.locals[op.result]=-1;task.error=error.message;this.event('error',`${task.name}: ${error.message}`,{task:task.id});task.pc++;if(error.message.startsWith('EFAULT')||error.message.startsWith('지원하지'))this.exit(task,1);}finally{this.executing=false;this.currentCause=null;}
        if(task.state==='running'&&task.pc>=task.code.length)this.exit(task);
        this.remaining(task);
    }
    step(capture=true){
        if(['complete','deadlock','limit'].includes(this.s.status))return capture?this.snapshot():null;
        const before=this.observe();this.eventBoundary=this.s.time;this.s.events=[];this.s.decisions=[];this.s.status='paused';
        for(const t of this.s.tasks){if(t.state==='new'&&t.arrival<=this.s.time)this.ready(t);if(t.wait?.type==='timer'&&t.wait.until<=this.s.time)this.wake(t);}
        if(this.s.time===0&&this.scenario.initialResourceState)for(const t of this.s.tasks)if(t.wait?.vector?.every((n,i)=>n<=this.s.resources.available[i]))this.wake(t);
        if(this.c.scheduler==='MLFQ'&&this.s.time>0&&this.s.time%this.c.boostPeriod===0){for(const t of this.s.tasks){t.level=0;t.levelUsed=0;}this.event('boost','MLFQ 전체 큐 승격');}
        let current=this.s.tasks.find(t=>t.id===this.s.current),choice=chooseTask(this.s.tasks,this.c.scheduler,this.s.time,this.c.quantum);
        const candidate=this.s.tasks.find(t=>t.id===choice.id);
        if(current&&this.s.contextLeft===0){
            const expired=['RR','MLFQ'].includes(this.c.scheduler)&&current.budget<=0;
            // Keep the priority actually awarded at dispatch while the task is running.
            // A ready task gains priority only for time spent in its current wait.
            const priorityWins=this.s.priorityAgingRule==='dispatch'
                ? choice.candidates[0]?.priority < (current.dispatchPriority??current.priority)
                : candidate?.priority < current.priority;
            const preempt=candidate&&(this.c.scheduler==='SRTF'&&candidate.remaining<current.remaining||this.c.scheduler==='PREEMPTIVE'&&priorityWins||['MLQ','MLFQ'].includes(this.c.scheduler)&&candidate.level<current.level);
            if(expired||preempt){
                const priorityComparison=this.s.priorityAgingRule==='dispatch'&&priorityWins
                    ? {previousTask:current.id,previousPriority:current.dispatchPriority??current.priority,
                        candidate:candidate.id,basePriority:candidate.priority,effectivePriority:choice.candidates[0].priority}
                    : {};
                if(expired&&this.c.scheduler==='MLFQ'){current.level=Math.min(2,current.level+1);current.levelUsed=0;}
                this.ready(current);this.s.current=null;current=null;this.event('preempt','현재 작업을 준비 큐로 이동',priorityComparison);
            }
        }
        const completedIO=this.advanceIO();
        if(!current&&this.s.current===null){choice=chooseTask(this.s.tasks,this.c.scheduler,this.s.time,this.c.quantum);if(choice.id!==null){current=this.s.tasks.find(t=>t.id===choice.id);current.state='running';this.s.current=current.id;
            if(this.s.priorityAgingRule==='dispatch')current.dispatchPriority=choice.candidates[0].priority;
            current.budget=this.c.scheduler==='MLFQ'?this.c.quantum*2**current.level-current.levelUsed:this.c.quantum;const switched=this.s.lastTask!==null&&this.s.lastTask!==current.id;this.s.contextLeft=switched?this.c.contextCost:0;if(switched)this.s.metrics.switches++;this.s.lastTask=current.id;this.decision('scheduler',choice.reason,{candidates:choice.candidates,selected:current.id});}}
        for(const t of this.s.tasks)if(t.state==='ready')t.readyTime++;else if(t.state==='blocked'){const type=t.wait.type;t.waitTimes[type]=(t.waitTimes[type]??0)+1;}
        this.eventBoundary=this.s.time+1;if(current){
            if(this.s.contextLeft>0){this.s.contextLeft--;this.s.metrics.contextTicks++;this.s.timeline.push({time:this.s.time,task:current.id,kind:'context'});}
            else{current.response??=this.s.time-current.arrival;current.budget--;current.levelUsed++;this.s.timeline.push({time:this.s.time,task:current.id,kind:'run'});this.execute(current);}
        }else{this.s.metrics.idleTicks++;this.s.timeline.push({time:this.s.time,task:null,kind:'idle'});}
        if(completedIO)this.finishIO(completedIO);
        if(this.s.time%8===7){const dirty=this.s.frames.find(f=>f.kind==='cache'&&f.dirty&&!f.busy&&this.s.time-f.dirtyAt>4);if(dirty)this.flush(dirty);}
        this.s.time++;if(this.s.timeline.length>2000)this.s.timeline.shift();this.concurrent.detect();
        const live=this.s.tasks.filter(t=>!['exited','reaped'].includes(t.state));
        if(!live.length&&!this.s.io.active&&!this.s.io.queue.length)this.s.status='complete';
        else if(live.length&&live.every(t=>t.state==='blocked')&&!this.s.io.active&&!this.s.io.queue.length&&!live.some(t=>t.wait?.type==='timer'))this.s.status=this.s.deadlock.tasks.length?'deadlock':'waiting';
        if(this.s.time>=1000000)this.s.status='limit';
        const after=this.observe(),keys=[...new Set([...Object.keys(before),...Object.keys(after)])];this.s.change={time:this.s.time,rows:keys.filter(key=>JSON.stringify(before[key])!==JSON.stringify(after[key])).map(key=>({object:key,before:before[key]??null,after:after[key]??null}))};this.eventBoundary=null;return capture?this.snapshot():null;
    }
    snapshot(){return {config:clone(this.c),state:clone(this.s)};}
    restore(snapshot){if(snapshot.state.version!==ENGINE_VERSION)throw new Error('다른 엔진 버전의 체크포인트입니다.');this.c=config(snapshot.config);this.s=clone(snapshot.state);const shared=this.s.frames.find(f=>f.kind==='shared');if(shared)shared.values=this.s.shared;return this.snapshot();}
    command(input){
        if(this.c.replacement==='OPT'&&['spawn','pipeline','memory'].includes(input.type))throw new Error('OPT 비교에서는 참조열을 고정합니다. 다른 페이지 정책을 선택해 자유 작업을 추가하세요.');
        this.s.status='paused';this.s.events=[];this.s.decisions=[];
        const t=this.s.tasks.find(t=>t.id===input.task);
        if(input.type==='stop'&&t&&!['exited','reaped'].includes(t.state)){t.state='stopped';if(this.s.current===t.id)this.s.current=null;}
        else if(input.type==='resume'&&t&&t.state==='stopped'){if(t.wait)t.state='blocked';else this.ready(t);}
        else if(input.type==='kill'&&t)this.exit(t,input.signal==='INT'?130:143,true);
        else if(input.type==='close'&&t)this.fs.close(t,input.fd);
        else if(input.type==='spawn')this.spawn(input.process);
        else if(input.type==='memory'&&t&&!['exited','reaped'].includes(t.state))this.spawn({name:`메모리 관찰 T${t.id}`,code:[{op:'mem',address:input.address,write:Boolean(input.write),value:input.value??0,result:'observed'}]},t,true);
        else if(input.type==='pipeline'){const definitions=input.commands;if(!Array.isArray(definitions)||definitions.length>8)throw new Error('파이프 작업 한도입니다.');const pipes=[];for(let i=0;i<definitions.length-1;i++){const name=`shell-${++this.s.serial}`;this.s.pipes[name]={data:[],capacity:this.c.pipeCapacity};pipes.push(name);}for(let i=0;i<definitions.length;i++){const fds={};if(i>0)fds[0]={type:'pipe-read',id:pipes[i-1]};if(i<pipes.length)fds[1]={type:'pipe-write',id:pipes[i]};this.spawn({...definitions[i],fds});}}
        else if(input.type==='crash'){for(const task of [...this.s.tasks])if(!['exited','reaped'].includes(task.state))this.exit(task,137);this.s.io.queue=[];this.s.io.active=null;this.s.frames.filter(f=>!f.pinned).forEach(f=>this.clearFrame(f));this.s.shared=clone(this.scenario.shared??{counter:0});this.s.frames.find(f=>f.kind==='shared').values=this.s.shared;this.s.swap.fill(null);this.fs.crash();this.s.status='complete';this.event('crash','가상 전원 차단: 완료된 디스크 기록만 보존');}
        else if(input.type==='chmod'){const fake={pid:0};const old=this.s.groups[0].uid;this.s.groups[0].uid=0;try{this.fs.chmod(fake,input.path,input.mode);}finally{this.s.groups[0].uid=old;}}
        else if(input.type==='user'){this.s.groups[0].uid=input.uid;this.s.groups[0].gid=input.gid??input.uid;}
        else throw new Error('지원하지 않는 실험 조작입니다.');return this.snapshot();
    }
}
