import { safety, detectResources, graphCycles, clone } from './algorithms.js?v=1.1.0-rc.2';
import { bytes } from './filesystem.js?v=1.1.0-rc.2';
export class Concurrency {
    constructor(kernel){this.k=kernel;}get s(){return this.k.s;}get c(){return this.k.c;}
    init(scenario){
        const names=Object.keys(scenario.resources??{A:1,B:1}),total=names.map(n=>(scenario.resources??{A:1,B:1})[n]);
        this.s.resources={names,total,available:[...total],allocation:{},maximum:{},requests:{},safety:null};this.s.locks={};this.s.semaphores=clone(scenario.semaphores??{});this.s.shared=clone(scenario.shared??{counter:0});this.s.pipes={};this.s.mailboxes={};this.s.rw={};
        for(const [name,p] of Object.entries(scenario.pipes??{}))this.s.pipes[name]={data:[],capacity:p.capacity??this.c.pipeCapacity};
        for(const [name,q] of Object.entries(scenario.mailboxes??{}))this.s.mailboxes[name]={data:[],capacity:q.capacity??4};
        if(new TextEncoder().encode(JSON.stringify(this.s.shared)).length>this.c.pageSize)throw new Error('ENOMEM_SHARED');this.s.frames.find(f=>f.kind==='shared').values=this.s.shared;
    }
    shared(name,value){const next={...this.s.shared,[name]:value};if(new TextEncoder().encode(JSON.stringify(next)).length>this.c.pageSize)throw new Error('ENOMEM_SHARED');this.s.shared=next;this.s.frames.find(f=>f.kind==='shared').values=next;}
    addTask(task,maximum){const r=this.s.resources;r.allocation[task.id]=r.names.map(()=>0);r.maximum[task.id]=maximum??[...r.total];r.requests[task.id]=r.names.map(()=>0);}
    resource(task,op){
        const r=this.s.resources,vector=r.names.map((n,i)=>op.vector?.[i]??(n===op.resource?(op.count??1):0)),owned=r.allocation[task.id];
        if(vector.some(n=>!Number.isInteger(n)||n<0))throw new Error('EINVAL_RESOURCE');
        if(op.op==='release'){
            if(vector.some((n,i)=>n>owned[i]))throw new Error('EPERM_RESOURCE');vector.forEach((n,i)=>{owned[i]-=n;r.available[i]+=n;});this.k.wakeType('resource');return {value:0};
        }
        r.requests[task.id]=vector;
        if(this.c.deadlock==='ORDER') {const last=Math.max(-1,...owned.flatMap((n,i)=>n?[i]:[]));if(vector.some((n,i)=>n&&i<last))throw new Error('EORDER');}
        if(vector.some((n,i)=>n>r.total[i]||n+owned[i]>r.maximum[task.id][i]))throw new Error('ECLAIM');
        if(vector.some((n,i)=>n>r.available[i])){this.k.block(task,'resource',{vector,reason:'가용 자원 부족'});return null;}
        const ids=this.s.tasks.filter(t=>!['exited','reaped'].includes(t.state)).map(t=>t.id);
        if(this.c.deadlock==='BANKER'){
            const available=r.available.map((n,i)=>n-vector[i]),allocation=ids.map(id=>r.allocation[id].map((n,i)=>n+(id===task.id?vector[i]:0))),maximum=ids.map(id=>r.maximum[id]);
            const result=safety(available,allocation,maximum);r.safety={...result,taskIds:ids,tentative:true};
            this.k.decision('banker',result.safe?'안전 순서가 있어 승인':'승인하면 안전 순서가 없어 보류',{available,allocation,maximum,...result,taskIds:ids});
            if(!result.safe){this.k.block(task,'resource',{vector,reason:'안전성 때문에 보류'});return null;}
        }
        vector.forEach((n,i)=>{r.available[i]-=n;owned[i]+=n;});r.requests[task.id]=r.names.map(()=>0);this.k.event('resource',`${task.name}: 자원 요청 승인`,{task:task.id,vector});return {value:0};
    }
    releaseTask(task){
        const r=this.s.resources;r.allocation[task.id]?.forEach((n,i)=>{r.available[i]+=n;});r.allocation[task.id]=r.names.map(()=>0);r.requests[task.id]=r.names.map(()=>0);this.k.wakeType('resource');
        for(const lock of Object.values(this.s.locks)){lock.queue=lock.queue.filter(id=>id!==task.id);if(lock.owner===task.id)lock.ownerDied=true;}
        for(const sem of Object.values(this.s.semaphores))sem.queue=sem.queue.filter(id=>id!==task.id);
        for(const lock of Object.values(this.s.rw)){lock.readers=lock.readers.filter(id=>id!==task.id);lock.queue=lock.queue.filter(x=>x.task!==task.id);if(lock.writer===task.id)lock.poisoned=true;}
    }
    lock(task,op){
        if(this.c.locking==='NONE')return {value:0};
        const name=op.name??'mutex',lock=this.s.locks[name]??(this.s.locks[name]={owner:null,queue:[],flag:{},turn:null,ownerDied:false});
        if(op.op==='unlock'){
            if(lock.owner!==task.id)throw new Error('EPERM_LOCK');lock.owner=null;lock.flag[task.id]=false;task.peterson=null;
            if(lock.queue.length)this.k.wake(this.s.tasks.find(t=>t.id===lock.queue[0]));return {value:0};
        }
        if(lock.ownerDied){this.k.block(task,'lock',{name,reason:'소유자 비정상 종료·복구 필요'});return null;}
        if(this.c.locking==='PETERSON'){
            const peers=this.s.tasks.filter(t=>t.pid===task.pid&&t.code.some(o=>o.op==='lock')&&!['exited','reaped'].includes(t.state));if(peers.length>2)throw new Error('EPETERSON_TWO_TASKS');
            const other=peers.find(t=>t.id!==task.id)?.id??-1;
            const phase=task.peterson??0;
            if(phase===0){lock.flag[task.id]=true;task.peterson=1;this.k.decision('lock','자신의 flag를 true로 설정',{name,task:task.id});return {advance:false};}
            if(phase===1){lock.turn=other;task.peterson=2;this.k.decision('lock','상대에게 turn 양보',{name,turn:other});return {advance:false};}
            if(lock.flag[other]&&lock.turn===other){this.s.metrics.spinTicks++;this.k.decision('lock','상대 flag와 turn 때문에 반복 검사',{name,flag:clone(lock.flag),turn:lock.turn});return {advance:false};}
            lock.owner=task.id;return {value:0};
        }
        const first=lock.queue[0];
        if(lock.owner===null&&(!first||first===task.id)){lock.owner=task.id;lock.queue=lock.queue.filter(id=>id!==task.id);this.k.decision('lock',`${name}: 잠금 획득`,{owner:task.id});return {value:0};}
        if(this.c.locking==='TAS'){this.s.metrics.spinTicks++;this.k.decision('lock','Test-and-Set 실패, CPU를 사용해 재시도',{name,owner:lock.owner});return {advance:false};}
        if(!lock.queue.includes(task.id))lock.queue.push(task.id);this.k.block(task,'lock',{name,owner:lock.owner});return null;
    }
    semaphore(task,op){
        const name=op.name??'sem',sem=this.s.semaphores[name]??(this.s.semaphores[name]={value:op.initial??1,queue:[]});
        if(op.op==='post'){
            const next=sem.queue.shift();if(next){const t=this.s.tasks.find(t=>t.id===next);if(t){t.pc++;t.locals.last=0;this.k.wake(t);}}else sem.value++;return {value:0};
        }
        if(sem.value>0){sem.value--;return {value:0};}if(!sem.queue.includes(task.id))sem.queue.push(task.id);this.k.block(task,'semaphore',{name});return null;
    }
    pipe(task,op){
        const g=this.k.group(task);
        if(op.op==='pipe'){
            const name=op.name??`pipe-${++this.s.serial}`;if(this.s.pipes[name])throw new Error('EEXIST_PIPE');this.s.pipes[name]={data:[],capacity:op.capacity??this.c.pipeCapacity};
            let read=3;while(g.fds[read])read++;g.fds[read]={type:'pipe-read',id:name};let write=read+1;while(g.fds[write])write++;g.fds[write]={type:'pipe-write',id:name};task.locals[op.readVar??'reader']=read;task.locals[op.writeVar??'writer']=write;return {value:0};
        }
        const fd=this.k.value(task,op.fd),ref=g.fds[fd],writing=op.op==='write';
        if(!ref||ref.type!==(writing?'pipe-write':'pipe-read'))throw new Error('EBADF');
        const pipe=this.s.pipes[ref.id],refs=Object.values(this.s.groups).flatMap(p=>Object.values(p.fds)).filter(f=>f.id===ref.id);
        if(writing){
            if(!refs.some(f=>f.type==='pipe-read'))throw new Error('EPIPE');const data=bytes(this.k.value(task,op.data)),space=pipe.capacity-pipe.data.length;
            if(!space||data.length<=Math.min(64,pipe.capacity)&&space<data.length){if(op.nonblocking)throw new Error('EAGAIN');this.k.block(task,'pipe',{name:ref.id,operation:'write'});return null;}
            const count=Math.min(space,data.length);pipe.data.push(...data.slice(0,count));this.k.wakePipes();return {value:count};
        }
        if(!pipe.data.length){if(!refs.some(f=>f.type==='pipe-write'))return {value:[]};if(op.nonblocking)throw new Error('EAGAIN');this.k.block(task,'pipe',{name:ref.id,operation:'read'});return null;}
        const data=pipe.data.splice(0,op.length??64);this.k.wakePipes();return {value:data};
    }
    message(task,op){
        const name=op.name??'messages',q=this.s.mailboxes[name]??(this.s.mailboxes[name]={data:[],capacity:op.capacity??4});
        if(op.op==='send'){
            if(q.data.length>=q.capacity){if(op.nonblocking)throw new Error('EAGAIN');this.k.block(task,'message',{name});return null;}
            q.data.push({payload:this.k.value(task,op.data),priority:op.priority??0,order:++this.s.serial,sender:task.pid});this.k.wakeType('message');return {value:0};
        }
        if(!q.data.length){if(op.nonblocking)throw new Error('EAGAIN');this.k.block(task,'message',{name});return null;}
        q.data.sort((a,b)=>(this.c.messages==='PRIORITY'?b.priority-a.priority:0)||a.order-b.order);const message=q.data.shift();this.k.decision('message',`${this.c.messages}: 다음 메시지 선택`,{name,message,candidates:clone(q.data)});this.k.wakeType('message');return {value:message.payload};
    }
    rwlock(task,op){
        const name=op.name??'file-lock',lock=this.s.rw[name]??(this.s.rw[name]={readers:[],writer:null,queue:[],poisoned:false});
        if(op.op==='rwunlock') {if(lock.writer===task.id)lock.writer=null;else lock.readers=lock.readers.filter(id=>id!==task.id);this.k.wakeType('rwlock');return {value:0};}
        let request=lock.queue.find(x=>x.task===task.id);if(!request){request={task:task.id,mode:op.mode??'read',order:++this.s.serial};lock.queue.push(request);}
        const earlier=lock.queue.filter(x=>x.order<request.order),writer=lock.queue.some(x=>x.mode==='write');
        const can=request.mode==='write'?!lock.writer&&!lock.readers.length&&(this.c.readers==='FAIR'?!earlier.length:!lock.queue.some(x=>x.mode==='write'&&x.order<request.order)):!lock.writer&&(this.c.readers==='READERS'||this.c.readers==='WRITERS'&&!writer||this.c.readers==='FAIR'&&!earlier.some(x=>x.mode==='write'));
        if(!can||lock.poisoned){this.k.block(task,'rwlock',{name,reason:'독자·작성자 진입 정책'});return null;}
        lock.queue=lock.queue.filter(x=>x!==request);if(request.mode==='read')lock.readers.push(task.id);else lock.writer=task.id;return {value:0};
    }
    detect(){
        const r=this.s.resources,ids=this.s.tasks.filter(t=>!['exited','reaped'].includes(t.state)).map(t=>t.id);
        const result=detectResources(r.available,ids.map(id=>r.allocation[id]),ids.map(id=>r.requests[id]));
        const edges=[];for(const t of this.s.tasks)if(t.wait?.type==='lock'){const owner=this.s.locks[t.wait.name]?.owner;if(owner)edges.push([t.id,owner]);}
        const locked=[...new Set([...result.deadlocked.map(i=>ids[i]),...graphCycles(edges)])];this.s.deadlock={tasks:locked,edges,trace:result.trace};
        return locked;
    }
}
