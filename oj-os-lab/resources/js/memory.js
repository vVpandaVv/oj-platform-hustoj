import { allocateHole, chooseVictim, clone } from './algorithms.js?v=1.1.0-rc.2';
export class Memory {
    constructor(kernel) { this.k=kernel; }
    get s(){return this.k.s;} get c(){return this.k.c;}
    init(holes) {
        this.s.frames=Array.from({length:this.c.frames},(_,index)=>({index,kind:null}));
        this.s.frames.push({index:this.c.frames,kind:'kernel',pinned:true,key:'kernel',values:{}},{index:this.c.frames+1,kind:'shared',pinned:true,key:'shared',values:{}});
        this.s.swap=Array(this.c.swapSlots).fill(null);this.s.clock=0;this.s.nextFit=0;this.s.contiguousValues={};
        let start=0;this.s.holes=[];
        for(const size of holes??[this.c.memoryUnits]) {this.s.holes.push({start,size,free:true,owner:null});start+=size;if(holes){this.s.holes.push({start,size:1,free:false,owner:'reserved'});start++;}}
    }
    mapping(task,page) {const g=this.k.group(task);return g.pages[page]??(g.pages[page]={frame:null,swap:null});}
    clear(frame) {
        if(frame.kind==='anon') {const map=this.s.groups[frame.pid]?.pages[frame.page];if(map?.frame===frame.index)map.frame=null;}
        const index=frame.index;for(const key of Object.keys(frame))delete frame[key];Object.assign(frame,{index,kind:null});
    }
    frame(task) {
        let free=this.s.frames.find(f=>!f.kind);
        if(free)return free;
        const future=this.k.futureReferences(task),choice=chooseVictim(this.s.frames,this.c.replacement,this.s.clock,future);
        this.k.decision('memory',choice.reason,{candidates:choice.trace});this.s.clock=choice.hand;
        for(const entry of choice.trace)if(entry.action==='참조 비트 1 → 0, 다음 후보')this.s.frames[entry.frame].ref=false;
        if(choice.index<0) {if(this.s.io.active||this.s.io.queue.length){this.k.block(task,'memory',{});return null;}throw new Error('ENOMEM');}
        free=this.s.frames[choice.index];
        if(free.dirty) {
            if(free.kind==='cache')this.k.flush(free);
            else {
                const map=this.s.groups[free.pid].pages[free.page];let slot=map.swap;
                if(slot===null)slot=this.s.swap.indexOf(null);
                if(slot<0)throw new Error('ENOMEM_SWAP');
                map.swap=slot;this.s.swap[slot]={values:clone(free.values),persisted:false};free.busy=true;
                this.k.queueIO({kind:'swap-out',block:this.c.blocks+slot,action:'evict',frame:free.index,slot,task:task.id});
            }
            this.k.block(task,'memory',{});return null;
        }
        this.clear(free);return free;
    }
    access(task,address,write=false,value=0) {
        if(this.c.memoryMode==='contiguous'){
            const hole=this.s.holes.find(h=>!h.free&&address>=h.start&&address<h.start+h.size&&this.s.tasks.find(t=>t.id===h.owner)?.pid===task.pid);
            if(!Number.isInteger(address)||!hole)throw new Error('EFAULT_PROTECTION');if(write)this.s.contiguousValues[address]=value;this.k.decision('allocation',`소유한 연속 영역 ${hole.start}~${hole.start+hole.size-1} 접근`,{address,write});return {value:this.s.contiguousValues[address]??0};
        }
        const g=this.k.group(task),page=Math.floor(address/this.c.pageSize),offset=address%this.c.pageSize;
        if(!Number.isInteger(address)||address<0||page>=g.pageLimit||g.invalid?.includes(page)||write&&g.readOnly.includes(page))throw new Error('EFAULT_PROTECTION');
        const map=this.mapping(task,page);let frame=map.frame===null?null:this.s.frames[map.frame];
        if(frame?.busy){this.k.block(task,'page',{pid:g.pid,page});return null;}
        if(!frame) {
            if(task.faultPC!==task.pc) {this.s.metrics.pageFaults++;task.faultPC=task.pc;this.k.event('page-fault',`${task.name}: 페이지 ${page} 부재`,{task:task.id,page,address});}
            frame=this.frame(task);if(!frame)return null;
            Object.assign(frame,{kind:'anon',pid:g.pid,page,key:`${g.pid}:${page}`,values:clone(map.initial??{}),dirty:false,ref:true,frequency:0,loaded:++this.s.serial,last:this.s.serial,busy:false});map.frame=frame.index;
            if(map.swap!==null) {frame.busy=true;this.k.queueIO({kind:'swap-in',block:this.c.blocks+map.swap,action:'page',frame:frame.index,slot:map.swap,pid:g.pid,page,task:task.id});this.k.block(task,'page',{pid:g.pid,page});return null;}
            this.k.decision('memory',`페이지 ${page}: 새 프레임 ${frame.index}을 0으로 채움`,{zeroFill:true,page,frame:frame.index});
        } else if(task.faultPC!==task.pc)this.s.metrics.pageHits++;
        frame.ref=true;frame.last=++this.s.serial;frame.frequency++;task.faultPC=null;
        if(write){frame.values[offset]=value;frame.dirty=true;}
        this.k.decision('memory',`${address} → 페이지 ${page} → 프레임 ${frame.index}`,{address,page,frame:frame.index,offset,write,value:frame.values[offset]??0});
        return {value:frame.values[offset]??0};
    }
    allocate(task,size) {
        if(this.c.memoryMode!=='contiguous')throw new Error('EPROFILE_CONTIGUOUS');
        if(!Number.isInteger(size)||size<1)throw new Error('EINVAL_SIZE');
        const choice=allocateHole(this.s.holes,size,this.c.allocation,this.s.nextFit);this.k.decision('allocation',choice.reason,{candidates:choice.trace});
        if(choice.index<0)throw new Error('ENOMEM_CONTIGUOUS');
        const hole=this.s.holes[choice.index],start=choice.start,parts=[];
        if(start>hole.start)parts.push({start:hole.start,size:start-hole.start,free:true,owner:null});
        parts.push({start,size,free:false,owner:task.id});
        if(start+size<hole.start+hole.size)parts.push({start:start+size,size:hole.start+hole.size-start-size,free:true,owner:null});
        this.s.holes.splice(choice.index,1,...parts);this.s.nextFit=start+size;return start;
    }
    free(task,address) {
        const hole=this.s.holes.find(h=>h.start===address&&!h.free&&this.s.tasks.find(t=>t.id===h.owner)?.pid===task.pid);if(!hole)throw new Error('EINVAL_ADDRESS');for(const key of Object.keys(this.s.contiguousValues))if(Number(key)>=hole.start&&Number(key)<hole.start+hole.size)delete this.s.contiguousValues[key];hole.free=true;hole.owner=null;
        for(let i=0;i<this.s.holes.length-1;) {const a=this.s.holes[i],b=this.s.holes[i+1];if(a.free&&b.free&&a.start+a.size===b.start){a.size+=b.size;this.s.holes.splice(i+1,1);}else i++;}return 0;
    }
    release(pid) {
        for(const hole of this.s.holes.filter(h=>!h.free&&this.s.tasks.find(t=>t.id===h.owner)?.pid===pid)){const owner=this.s.tasks.find(t=>t.id===hole.owner);if(owner)this.free(owner,hole.start);}
        for(const frame of this.s.frames)if(frame.kind==='anon'&&frame.pid===pid&&!frame.busy)this.clear(frame);
        const g=this.s.groups[pid];if(g)for(const map of Object.values(g.pages))if(map.swap!==null)this.s.swap[map.swap]=null;
    }
}
