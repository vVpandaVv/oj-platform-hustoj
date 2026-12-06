const encoder=new TextEncoder(), decoder=new TextDecoder();
export const bytes = value => Array.isArray(value) ? value.map(n=>Number(n)&255) : [...encoder.encode(String(value ?? ''))];
export const text = value => decoder.decode(new Uint8Array(bytes(value)));
export class FileError extends Error { constructor(code) { super(code); this.code=code; } }
export class FileSystem {
    constructor(kernel) { this.k=kernel; }
    get s() { return this.k.s.fs; }
    get c() { return this.k.c; }
    init(files=[]) {
        this.k.s.fs={nodes:{},paths:{},open:{},nextNode:1,nextOpen:1,used:Array(this.c.blocks).fill(null)};
        for(const path of ['/','/home','/home/student','/tmp','/bin']) this.create(path,'dir',path==='/tmp'?511:493,0,0,true);
        this.s.nodes[this.s.paths['/home/student']].uid=1000;this.s.nodes[this.s.paths['/home/student']].gid=1000;
        for(const f of files) {
            const node=this.create(f.path,'file',f.mode??420,f.uid??1000,f.gid??1000,true);
            node.data=bytes(f.content??''); this.resize(node,Math.ceil(node.data.length/this.payload())); node.diskData=[...node.data]; node.diskBlocks=[...node.blocks]; node.diskIndex=node.index;
        }
        for(const node of Object.values(this.s.nodes)) node.persisted=true;
    }
    path(input, cwd='/home/student') {
        const parts=(String(input).startsWith('/')?String(input):cwd+'/'+input).split('/'), out=[];
        for(const p of parts) { if(!p||p==='.') continue; if(p==='..') out.pop(); else out.push(p); }
        return '/'+out.join('/');
    }
    parent(path) { return path.slice(0,path.lastIndexOf('/'))||'/'; }
    permitted(node,group,bit) { if(group.uid===0) return true; const shift=node.uid===group.uid?6:node.gid===group.gid?3:0; return Boolean(((node.mode>>shift)&7)&bit); }
    resolve(task,input,access=0) {
        const group=this.k.group(task), path=this.path(input,group.cwd), parts=path.split('/').filter(Boolean); let current='/';
        for(const part of parts) {
            const directory=this.s.nodes[this.s.paths[current]];
            if(!directory) throw new FileError('ENOENT');
            if(directory.type!=='dir') throw new FileError('ENOTDIR');
            if(!this.permitted(directory,group,1)) throw new FileError('EACCES');
            current=current==='/'?'/'+part:current+'/'+part;
        }
        const node=this.s.nodes[this.s.paths[path]];
        if(!node) throw new FileError('ENOENT');
        if(access&&!this.permitted(node,group,access)) throw new FileError('EACCES');
        return {node,path};
    }
    create(path,type='file',mode=420,uid=1000,gid=1000,persisted=false) {
        if(this.s.paths[path]) throw new FileError('EEXIST');
        const id=this.s.nextNode++, node={id,type,mode,uid,gid,data:[],diskData:[],blocks:[],diskBlocks:[],index:null,diskIndex:null,persisted,links:1};
        this.s.nodes[id]=node; this.s.paths[path]=id; return node;
    }
    payload() { return this.c.fileAllocation==='LINKED'?this.c.blockSize-4:this.c.blockSize; }
    freeBlock(owner) { const block=this.s.used.indexOf(null); if(block<0) throw new FileError('ENOSPC');this.s.used[block]=owner;return block; }
    resize(node,count) {
        if(count>256) throw new FileError('EFBIG');
        if(this.c.fileAllocation==='INDEXED'&&count>Math.floor(this.c.blockSize/4)) throw new FileError('EFBIG');
        if(count&&this.c.fileAllocation==='INDEXED'&&node.index===null) node.index=this.freeBlock(`index:${node.id}`);
        while(node.blocks.length<count) {
            let block;
            if(this.c.fileAllocation==='CONTIGUOUS'&&node.blocks.length) {
                block=node.blocks.at(-1)+1;
                if(block>=this.s.used.length||this.s.used[block]!==null) throw new FileError('ENOSPC_CONTIGUOUS');
                this.s.used[block]=`file:${node.id}`;
            } else block=this.freeBlock(`file:${node.id}`);
            node.blocks.push(block);
        }
    }
    open(task,path,mode='read') {
        if(!['read','readwrite','write','append','directory'].includes(mode))throw new FileError('EINVAL_MODE');
        const g=this.k.group(task), normalized=this.path(path,g.cwd); let node;
        try { node=this.resolve(task,normalized,mode==='read'||mode==='directory'?4:mode==='readwrite'?6:2).node; }
        catch(e) {
            if(e.code!=='ENOENT'||mode==='read') throw e;
            this.resolve(task,this.parent(normalized),3); node=this.create(normalized,'file',420,g.uid,g.gid);
        }
        if(node.type!=='file'&&mode!=='directory') throw new FileError('EISDIR');
        if(node.type==='file'&&mode==='directory')throw new FileError('ENOTDIR');
        if(mode==='write'){
            if(this.k.s.io.active?.file===node.id||this.k.s.io.queue.some(r=>r.file===node.id)){this.k.block(task,'cache',{file:node.id,reason:'기존 파일 I/O 완료 대기'});return null;}
            for(const frame of this.k.s.frames)if(frame.kind==='cache'&&frame.file===node.id)this.k.clearFrame(frame);
            for(const block of [...node.blocks,node.index].filter(b=>b!==null))this.s.used[block]=null;
            node.blocks=[];node.index=null;node.data=[];
        }
        const id=this.s.nextOpen++;this.s.open[id]={id,node:node.id,mode,offset:mode==='append'?node.data.length:0};
        let fd=3;while(Object.hasOwn(g.fds,fd))fd++;g.fds[fd]={type:'file',id}; return fd;
    }
    description(task,fd) { const ref=this.k.group(task).fds[fd]; const d=ref?.type==='file'?this.s.open[ref.id]:null; if(!d)throw new FileError('EBADF');return d; }
    traversal(node,logical) {
        if(this.c.fileAllocation==='LINKED') return node.blocks.slice(0,logical+1);
        if(this.c.fileAllocation==='INDEXED') return [node.index,node.blocks[logical]].filter(n=>n!==null&&n!==undefined);
        return [node.blocks[logical]].filter(n=>n!==undefined);
    }
    read(task,fd,length) {
        const d=this.description(task,fd),node=this.s.nodes[d.node];
        if(!node||d.mode==='write')throw new FileError('EBADF');
        if(d.offset>=node.data.length){delete task.fileWalk;return [];}
        const logical=Math.floor(d.offset/this.payload());
        const walk=this.traversal(node,logical);task.fileWalk??={fd,offset:d.offset,index:0};if(task.fileWalk.fd!==fd||task.fileWalk.offset!==d.offset)task.fileWalk={fd,offset:d.offset,index:0};
        while(task.fileWalk.index<walk.length) {const block=walk[task.fileWalk.index];
            this.k.decision('file',`논리 블록 ${logical} → 물리 블록 ${block}`,{file:node.id,logical,block,layout:this.c.fileAllocation});
            if(!this.k.cache(task,block,node.id))return null;
            task.fileWalk.index++;
        }
        const count=Math.min(length,this.payload()-(d.offset%this.payload()),node.data.length-d.offset),out=node.data.slice(d.offset,d.offset+count);
        d.offset+=count;delete task.fileWalk;this.k.s.metrics.bytesRead+=count;return out;
    }
    write(task,fd,input) {
        const d=this.description(task,fd),node=this.s.nodes[d.node],data=bytes(input);
        if(!node||d.mode==='read')throw new FileError('EBADF');
        if(!data.length)return 0;
        if(d.mode==='append')d.offset=node.data.length;
        const logical=Math.floor(d.offset/this.payload());this.resize(node,logical+1);
        const block=node.blocks[logical];if(!this.k.cache(task,block,node.id))return null;
        const count=Math.min(data.length,this.payload()-(d.offset%this.payload()));
        while(node.data.length<d.offset)node.data.push(0);
        for(let i=0;i<count;i++)node.data[d.offset+i]=data[i];
        d.offset+=count;
        const frame=this.k.s.frames.find(f=>f.kind==='cache'&&f.block===block);frame.dirty=true;frame.dirtyAt=this.k.s.time;frame.last=++this.k.s.serial;
        this.k.s.metrics.bytesWritten+=count;return count;
    }
    sync(task,fd) {
        const d=this.description(task,fd),node=this.s.nodes[d.node];
        if(node.type==='dir') {
            for(const [path,id] of Object.entries(this.s.paths)) if(this.parent(path)===this.findPath(node.id)) this.s.nodes[id].persisted=true;
            return true;
        }
        const dirty=this.k.s.frames.find(f=>f.kind==='cache'&&f.file===node.id&&f.dirty);
        if(dirty) { if(!dirty.busy)this.k.flush(dirty);this.k.block(task,'sync',{file:node.id});return false; }
        if(this.k.s.io.queue.some(r=>r.file===node.id&&r.kind==='write')||this.k.s.io.active?.file===node.id&&this.k.s.io.active?.kind==='write') {this.k.block(task,'sync',{file:node.id});return false;}
        node.diskData.length=node.data.length;node.diskBlocks=[...node.blocks];node.diskIndex=node.index;return true;
    }
    diskWrite(request) {
        const node=this.s.nodes[request.file];if(!node)return;
        const offset=request.logical*this.payload();
        for(let i=0;i<request.data.length;i++)node.diskData[offset+i]=request.data[i];
    }
    close(task,fd) {
        const g=this.k.group(task),ref=g.fds[fd];if(!ref)throw new FileError('EBADF');delete g.fds[fd];
        if(ref.type==='file'&&!Object.values(this.k.s.groups).some(p=>Object.values(p.fds).some(f=>f.type==='file'&&f.id===ref.id))) {
            const node=this.s.open[ref.id]?.node;delete this.s.open[ref.id];this.collect(node);
        }
        this.k.wakePipes();return 0;
    }
    collect(id) {
        const node=this.s.nodes[id];if(!node||node.links||Object.values(this.s.open).some(d=>d.node===id)||this.k.s.io.active?.file===id||this.k.s.io.queue.some(r=>r.file===id))return;
        for(const block of [...node.blocks,node.index].filter(n=>n!==null))this.s.used[block]=null;
        for(const frame of this.k.s.frames)if(frame.kind==='cache'&&frame.file===id&&!frame.busy)this.k.clearFrame(frame);
        delete this.s.nodes[id];
    }
    unlink(task,path) {
        const {node,path:normalized}=this.resolve(task,path);this.resolve(task,this.parent(normalized),3);
        if(node.type==='dir')throw new FileError('EISDIR');delete this.s.paths[normalized];node.links--;this.collect(node.id);return 0;
    }
    chmod(task,path,mode) { const node=this.resolve(task,path).node,g=this.k.group(task);if(g.uid!==0&&g.uid!==node.uid)throw new FileError('EPERM');node.mode=mode&511;return 0; }
    mkdir(task,path) { const g=this.k.group(task),p=this.path(path,g.cwd);this.resolve(task,this.parent(p),3);return this.create(p,'dir',493,g.uid,g.gid).id; }
    findPath(id) { return Object.keys(this.s.paths).find(p=>this.s.paths[p]===id)??'(삭제된 이름)'; }
    crash() {
        this.s.open={};this.s.used.fill(null);
        for(const [path,id] of Object.entries(this.s.paths))if(!this.s.nodes[id]?.persisted)delete this.s.paths[path];
        const ids=new Set(Object.values(this.s.paths));
        for(const [id,node] of Object.entries(this.s.nodes)) {
            if(!ids.has(Number(id))) {delete this.s.nodes[id];continue;}
            node.data=[...node.diskData];node.blocks=[...node.diskBlocks];node.index=node.diskIndex;
            for(const block of node.blocks)this.s.used[block]=`file:${id}`;if(node.index!==null)this.s.used[node.index]=`index:${id}`;
        }
    }
}
