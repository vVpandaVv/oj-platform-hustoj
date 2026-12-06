import {Kernel,ENGINE_VERSION} from './kernel.js?v=1.1.0-rc.2';
import {clone,config} from './algorithms.js?v=1.1.0-rc.2';
import {validateCode} from './programs.js?v=1.1.0-rc.2';
import {selfCheck} from './scenarios.js?v=1.1.0-rc.2';
export function validateDefinition(input){
    if(!input||typeof input!=='object'||typeof input.title!=='string'||input.title.length>80)throw new Error('실습 제목을 확인하세요.');
    if(!Array.isArray(input.processes)||input.processes.length>32)throw new Error('프로세스는 최대 32개입니다.');
    config(input.config??{});
    for(const p of input.processes){validateCode(p.code);if(p.arrival!==undefined&&(!Number.isInteger(p.arrival)||p.arrival<0||p.arrival>100000))throw new Error('도착 시각을 확인하세요.');}
    for(const code of Object.values(input.programs??{}))validateCode(code);
    if(input.checks&&(!Array.isArray(input.checks)||input.checks.length>32||input.checks.some(c=>!['file','shared','finished','metric','no-deadlock'].includes(c.type))))throw new Error('지원하는 완료 조건을 확인하세요.');
    for(const f of input.files??[])if(typeof f.path!=='string'||typeof f.content!=='string'||f.content.length>65536)throw new Error('파일 내용은 64KiB 이하여야 합니다.');
    return clone(input);
}
export class Session {
    constructor(definition,overrides={}){this.definition=validateDefinition(definition);this.overrides=clone(overrides);this.kernel=new Kernel(this.definition,overrides);this.cursor=0;this.end=0;this.inputs=[];this.checkpoints=new Map([[0,this.kernel.snapshot()]]);}
    step(count=1){
        for(let i=0;i<Math.max(0,Math.min(500,count));i++){
            if(this.cursor<this.end){this.goto(this.cursor+1);continue;}
            if(['complete','deadlock','limit','waiting'].includes(this.kernel.s.status))break;
            this.kernel.step(false);this.cursor=this.kernel.s.time;this.end=Math.max(this.end,this.cursor);
            if(this.cursor%32===0)this.checkpoints.set(this.cursor,this.kernel.snapshot());
            if(this.checkpoints.size>256){const oldest=[...this.checkpoints.keys()].filter(t=>t!==0).sort((a,b)=>a-b)[0];this.checkpoints.delete(oldest);}
        }return this.view();
    }
    goto(tick){
        tick=Math.max(0,Math.min(this.end,Math.floor(tick)));const base=Math.max(...[...this.checkpoints.keys()].filter(t=>t<=tick));
        this.kernel.restore(this.checkpoints.get(base));this.cursor=base;
        while(this.cursor<tick){this.kernel.step(false);this.cursor=this.kernel.s.time;for(const input of this.inputs.filter(x=>x.at===this.cursor))this.kernel.command(input.command);}
        return this.view();
    }
    command(command){
        this.inputs=this.inputs.filter(x=>x.at<=this.cursor);for(const key of this.checkpoints.keys())if(key>this.cursor)this.checkpoints.delete(key);this.end=this.cursor;
        this.kernel.command(clone(command));this.inputs.push({at:this.cursor,command:clone(command)});this.checkpoints.set(this.cursor,this.kernel.snapshot());return this.view();
    }
    view(){return {...this.kernel.snapshot(),cursor:this.cursor,end:this.end,check:selfCheck(this.definition,this.kernel.s)};}
    export(title=this.definition.title){return {schema:1,engine:ENGINE_VERSION,title:String(title).slice(0,80),definition:clone(this.definition),overrides:clone(this.overrides),inputs:clone(this.inputs),cursor:this.cursor,checkpoint:this.kernel.snapshot()};}
    static load(project){
        if(!project||project.schema!==1||project.engine!==ENGINE_VERSION)throw new Error('지원하는 프로젝트·엔진 버전이 아닙니다.');
        const session=new Session(project.definition,project.overrides??{}),snapshot=project.checkpoint;
        // Old recordings reproduce their historical priority decisions when seeking back to zero.
        const initialKernel=()=>{
            const kernel=new Kernel(session.definition,session.overrides);
            if(snapshot&&!snapshot.state?.priorityAgingRule)delete kernel.s.priorityAgingRule;
            return kernel;
        };
        if(snapshot){
            const s=snapshot.state;
            if(!s||!Number.isInteger(s.time)||s.time<0||s.time>1000000||!Array.isArray(s.tasks)||s.tasks.length>512||!Array.isArray(s.frames)||s.frames.length!==config(snapshot.config).frames+2||s.frames.some((f,i)=>f.index!==i)||!s.groups||!s.fs||!s.io)throw new Error('체크포인트 구조를 확인하세요.');
            for(const t of s.tasks){validateCode(t.code);if(!s.groups[t.pid]||!Number.isInteger(t.pc)||t.pc<0||t.pc>t.code.length)throw new Error('작업 상태가 올바르지 않습니다.');}
            session.kernel.restore(snapshot);session.cursor=s.time;session.end=s.time;session.checkpoints=new Map([[s.time,session.kernel.snapshot()]]);
            if(s.time!==0)session.checkpoints.set(0,initialKernel().snapshot());
        }
        session.inputs=clone(project.inputs??[]);if(session.inputs.length>10000)throw new Error('입력 이력이 너무 큽니다.');
        for(const item of session.inputs)if(!Number.isInteger(item.at)||item.at<0||item.at>session.cursor||!item.command)throw new Error('입력 이력을 확인하세요.');
        if(session.inputs.some(x=>x.at===0)){const initial=initialKernel();for(const input of session.inputs.filter(x=>x.at===0))initial.command(input.command);session.checkpoints.set(0,initial.snapshot());}
        return session;
    }
}
export function meaningful(view){const s=view.state;return JSON.stringify({cpu:s.current,phase:s.contextLeft,tasks:s.tasks.map(t=>({id:t.id,state:t.state,pc:t.pc,wait:t.wait,locals:t.locals})),frames:s.frames.map(f=>({kind:f.kind,key:f.key,dirty:f.dirty,busy:f.busy})),resources:s.resources.allocation,head:s.io.head,queue:s.io.queue.map(r=>r.track),pipes:s.pipes,messages:s.mailboxes});}
