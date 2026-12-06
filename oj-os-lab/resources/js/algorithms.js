export const POLICIES = {
    scheduler: { FCFS: 'FCFS · 도착 순서', SJF: 'SJF · 짧은 버스트', SRTF: 'SRTF · 짧은 잔여 시간', RR: 'RR · 순환 배분', PRIORITY: '우선순위 · 비선점', PREEMPTIVE: '우선순위 · 선점', MLQ: 'MLQ · 고정 다중 큐', MLFQ: 'MLFQ · 피드백 큐' },
    replacement: { FIFO: 'FIFO', LRU: 'LRU', LFU: 'LFU', CLOCK: 'Clock', OPT: 'OPT · 미래 참조 비교' },
    allocation: { FIRST: 'First Fit', NEXT: 'Next Fit', BEST: 'Best Fit', WORST: 'Worst Fit' },
    deadlock: { DETECT: '탐지', ORDER: '자원 순서 예방', BANKER: '은행원 회피' },
    disk: { FCFS: 'FCFS', SSTF: 'SSTF', SCAN: 'SCAN', CSCAN: 'C-SCAN', LOOK: 'LOOK', CLOOK: 'C-LOOK' },
    fileAllocation: { CONTIGUOUS: '연속 할당', LINKED: '연결 할당', INDEXED: '인덱스 할당' },
    locking: { NONE: '잠금 없음 · 비교 기준', MUTEX: '블로킹 뮤텍스', TAS: 'Test-and-Set 스핀락', PETERSON: 'Peterson · 두 작업' },
    readers: { READERS: '독자 우선', WRITERS: '작성자 우선', FAIR: '도착 순서 공정 잠금' },
    messages: { FIFO: 'FIFO 메시지', PRIORITY: '우선순위 메시지' },
};
export const DEFAULTS = Object.freeze({ scheduler: 'RR', quantum: 4, contextCost: 1, replacement: 'LRU', frames: 16, pageSize: 256, swapSlots: 64, allocation: 'FIRST', memoryMode: 'paged', memoryUnits: 1700, deadlock: 'DETECT', disk: 'FCFS', device: 'fixed', ioLatency: 5, tracks: 200, head: 53, direction: 1, seekCost: 1, transferCost: 1, blocks: 256, blockSize: 256, fileAllocation: 'INDEXED', locking: 'MUTEX', readers: 'FAIR', messages: 'FIFO', pipeCapacity: 64, boostPeriod: 32, aging: false });
export const clone = value => structuredClone(value);
export function config(input = {}) {
    const out = { ...DEFAULTS, ...input };
    for (const [key, choices] of Object.entries(POLICIES)) if (!Object.hasOwn(choices, out[key])) throw new Error(`알 수 없는 정책: ${key}`);
    for (const [key, low, high] of [['quantum',1,64],['contextCost',0,20],['frames',3,256],['pageSize',16,4096],['swapSlots',0,256],['memoryUnits',1,65536],['ioLatency',1,100],['tracks',2,1000],['blocks',8,1024],['blockSize',16,4096],['pipeCapacity',1,4096],['boostPeriod',1,1024],['seekCost',1,10],['transferCost',1,100]]) {
        if (!Number.isInteger(out[key]) || out[key] < low || out[key] > high) throw new Error(`${key}: ${low}~${high} 정수가 필요합니다.`);
    }
    if (!['paged','contiguous'].includes(out.memoryMode) || !['fixed','hdd'].includes(out.device)) throw new Error('메모리·장치 프로필을 확인하세요.');
    if (!Number.isInteger(out.head) || out.head < 0 || out.head >= out.tracks || ![1,-1].includes(out.direction)) throw new Error('헤드 위치·방향을 확인하세요.');
    return out;
}
export function chooseTask(tasks, policy, now, quantum) {
    const ready = tasks.filter(t => t.state === 'ready');
    const values = ready.map(t => ({ id: t.id, order: t.readyOrder, remaining: t.remaining ?? 1, priority: t.priority - (t.aging ? Math.floor((now - t.readyAt) / 10) : 0), queue: t.level ?? 0 }));
    const score = t => policy === 'SJF' || policy === 'SRTF' ? t.remaining : ['PRIORITY','PREEMPTIVE'].includes(policy) ? t.priority : ['MLQ','MLFQ'].includes(policy) ? t.queue : t.order;
    values.sort((a,b) => score(a) - score(b) || a.order - b.order || a.id - b.id);
    return { id: values[0]?.id ?? null, candidates: values, reason: ready.length ? `${policy}: ${values[0].id}번 작업 선택, 비교값 ${score(values[0])}` : '실행 가능한 준비 작업이 없습니다.', slice: policy === 'MLFQ' ? quantum * 2 ** (values[0]?.queue ?? 0) : quantum };
}
export function chooseVictim(frames, policy, hand = 0, future = []) {
    const candidates = frames.filter(f => f.kind && !f.busy && !f.pinned);
    const trace = [];
    if (!candidates.length) return { index: -1, hand, trace, reason: '교체 가능한 프레임이 없습니다.' };
    let selected;
    if (policy === 'CLOCK') {
        let cursor = hand;
        const refs = new Map(candidates.map(f => [f.index, f.ref]));
        for (let i = 0; i < frames.length * 2 + 1; i++) {
            const f = frames[cursor]; cursor = (cursor + 1) % frames.length;
            if (!refs.has(f.index)) { trace.push({ frame:f.index, action:'고정/입출력 프레임 제외' }); continue; }
            if (refs.get(f.index)) { refs.set(f.index, false); trace.push({ frame:f.index, action:'참조 비트 1 → 0, 다음 후보' }); }
            else { selected=f; hand=cursor; trace.push({ frame:f.index, action:'참조 비트 0, 교체 선택' }); break; }
        }
    } else {
        const score = f => policy === 'LRU' ? f.last : policy === 'LFU' ? f.frequency : policy === 'OPT' ? (future.findIndex(x => x === f.key) < 0 ? -Infinity : -future.findIndex(x => x === f.key)) : f.loaded;
        candidates.sort((a,b) => score(a) - score(b) || a.loaded - b.loaded || a.index - b.index);
        selected = candidates[0];
        trace.push(...candidates.map(f => ({ frame:f.index, value:Number.isFinite(score(f))?score(f):'미래 참조 없음', key:f.key, action: f === selected ? '교체 선택' : '유지' })));
    }
    return { index:selected?.index ?? -1, hand, trace, reason:`${policy}: 프레임 ${selected?.index} 선택` };
}
export function allocateHole(holes, size, policy, cursor = 0) {
    let candidates = holes.map((h,i) => ({ ...h, index:i })).filter(h => h.free);
    if (policy === 'NEXT') {
        const tail=candidates.flatMap(h=>h.start>=cursor?[h]:h.start+h.size>cursor?[{...h,start:cursor,size:h.start+h.size-cursor}]:[]);
        const head=candidates.filter(h=>h.start<cursor);candidates=[...tail,...head];
    }
    const trace = candidates.map(h => ({ start:h.start, size:h.size, fits:h.size >= size }));
    const fitting = candidates.filter(h => h.size >= size);
    if (policy === 'BEST') fitting.sort((a,b) => a.size-b.size || a.start-b.start);
    if (policy === 'WORST') fitting.sort((a,b) => b.size-a.size || a.start-b.start);
    const choice = fitting[0];
    return { index:choice?.index ?? -1, start:choice?.start ?? null, trace, reason: choice ? `${policy}: ${choice.start}부터 ${size}단위 할당` : '총 빈 공간과 별개로 충분한 연속 영역이 없습니다.' };
}
export function safety(available, allocation, maximum) {
    const work=[...available], finished=allocation.map(() => false), sequence=[], trace=[];
    const need=allocation.map((row,i) => row.map((n,j) => maximum[i][j]-n));
    if (available.some(n=>!Number.isInteger(n)||n<0) || need.some(row=>row.some(n=>!Number.isInteger(n)||n<0))) throw new Error('가용량·최대 요구량을 확인하세요.');
    for (let pass=0; pass<allocation.length; pass++) {
        let progress=false;
        for (let i=0;i<allocation.length;i++) if (!finished[i]) {
            const fits=need[i].every((n,j)=>n<=work[j]);
            trace.push({ process:i, need:[...need[i]], work:[...work], fits });
            if (fits) { finished[i]=true; sequence.push(i); allocation[i].forEach((n,j)=>{work[j]+=n;}); progress=true; }
        }
        if (!progress) break;
    }
    return { safe:finished.every(Boolean), sequence, need, trace, work };
}
export function detectResources(available, allocation, requests) {
    const work=[...available], done=allocation.map(row=>row.every(n=>n===0)), trace=[];
    for(let pass=0;pass<allocation.length;pass++) {
        let progress=false;
        for(let i=0;i<allocation.length;i++) if(!done[i]) {
            const fits=requests[i].every((n,j)=>n<=work[j]); trace.push({process:i,work:[...work],request:requests[i],fits});
            if(fits) { allocation[i].forEach((n,j)=>{work[j]+=n;});done[i]=true;progress=true; }
        }
        if(!progress) break;
    }
    return { deadlocked:done.flatMap((yes,i)=>yes?[]:[i]), trace };
}
export function graphCycles(edges) {
    const nodes=[...new Set(edges.flat())], found=new Set();
    function visit(node,path) { const i=path.indexOf(node); if(i>=0) { path.slice(i).forEach(x=>found.add(x)); return; } for(const [,next] of edges.filter(e=>e[0]===node)) visit(next,[...path,node]); }
    for(const n of nodes) visit(n,[]);
    return [...found];
}
export function diskChoice(queue, head, direction, policy, tracks) {
    if(!queue.length) return null;
    const requests=[...queue].sort((a,b)=>a.order-b.order);
    if(policy==='FCFS') return { request:requests[0], target:requests[0].track, direction, reason:'가장 먼저 들어온 요청' };
    if(policy==='SSTF') { requests.sort((a,b)=>Math.abs(a.track-head)-Math.abs(b.track-head)||a.order-b.order); return {request:requests[0],target:requests[0].track,direction,reason:'현재 헤드에서 가장 가까운 요청'}; }
    const ahead=requests.filter(r=>(r.track-head)*direction>=0).sort((a,b)=>(a.track-b.track)*direction||a.order-b.order);
    if(ahead.length) return {request:ahead[0],target:ahead[0].track,direction,reason:`${policy}: 현재 이동 방향의 다음 요청`};
    if(policy==='LOOK') return diskChoice(queue,head,-direction,policy,tracks);
    if(policy==='CLOOK') { const pick=[...requests].sort((a,b)=>(a.track-b.track)*direction)[0]; return {request:pick,target:pick.track,direction,wrap:true,reason:'요청 끝에서 반대편 첫 요청으로 복귀'}; }
    const edge=direction===1?tracks-1:0;
    if(head!==edge) return { request:null,target:edge,direction,reason:`${policy}: 디스크 끝까지 이동` };
    if(policy==='SCAN') return diskChoice(queue,head,-direction,policy,tracks);
    return { request:null,target:direction===1?0:tracks-1,direction,wrap:true,reason:'반대편 끝으로 복귀 (이동 비용 포함)' };
}
