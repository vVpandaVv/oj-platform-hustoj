import {operations} from './operations-config.js?ver=2.0.0-rc.5';
import {capacityEnabled,capacityDrop} from './capacity.js?ver=2.0.0-rc.5';
const packet=f=>f.packet||f;
export function qosBytes(e,n){return Object.values(e.rt(n).qos||{}).reduce((sum,s)=>sum+s.bytes,0);}
function state(e,n,f){const rt=e.rt(n);rt.qos??=Object.create(null);return rt.qos[f.name]??={epoch:e.qosSerial=(e.qosSerial||0)+1,bytes:0,free:0,armed:false,virtual:0,sequence:0,classes:operations(n).qos.classes.map(c=>({name:c.name,queue:[],bytes:0,finish:0,nextAt:0,tokens:c.burstBytes,tokenAt:e.now,sent:0,drops:0,waitMs:0}))};}
export function enqueueQoS(e,n,f,frame){
    const q=operations(n).qos;if(!q.enabled)return false;const s=state(e,n,f),p=packet(frame),bytes=Math.max(64,p.size||84),index=Math.max(0,q.classes.findIndex(c=>c.dscp.includes(p.dscp||0)||c.ports.includes(p.dport)||c.ports.includes(p.sport))),i=q.classes.some(c=>c.dscp.includes(p.dscp||0)||c.ports.includes(p.dport)||c.ports.includes(p.sport))?index:q.classes.length-1,c=q.classes[i],v=s.classes[i];
    const drop=reason=>{v.drops++;e.log(n,'drop',p,`QoS ${c.name}: ${reason}`,f.name);};
    if(c.policeMbps){v.tokens=Math.min(c.burstBytes,v.tokens+(e.now-v.tokenAt)*c.policeMbps*125);v.tokenAt=e.now;if(v.tokens<bytes){drop('policing 토큰 부족');return true;}v.tokens-=bytes;}
    const idle=!s.bytes&&s.free<=e.now&&v.nextAt<=e.now;
    if(!idle){if(v.bytes+bytes>c.queueBytes){drop('클래스 대기 큐 초과');return true;}const rt=e.rt(n).capacity,used=rt.reservations.filter(r=>r.until>e.now).reduce((sum,r)=>sum+r.bytes,0)+qosBytes(e,n);if(capacityEnabled(n)&&used+bytes>n.hardware.capacity.bufferBytes){capacityDrop(e,n,'buffer',p,'QoS 공유 대기 버퍼',f.name);return true;}if(s.classes.reduce((sum,v)=>sum+v.queue.length,0)>=256){capacityDrop(e,n,'safety',p,'포트 QoS 대기 256개',f.name);return true;}if(capacityEnabled(n))rt.peakBytes=Math.max(rt.peakBytes,used+bytes);}
    v.finish=Math.max(s.virtual,v.finish)+bytes/c.weight;v.queue.push({frame,bytes,at:e.now,order:++s.sequence,finish:v.finish});v.bytes+=bytes;s.bytes+=bytes;
    if(!s.armed)drainQoS(e,{node:n.id,port:f.name,epoch:s.epoch});return true;
}
export function drainQoS(e,{node,port,epoch}){
    const n=e.project.nodes.find(n=>n.id===node),f=n?.interfaces.find(f=>f.name===port),s=n&&e.rt(n).qos?.[port];if(!f||!s||s.epoch!==epoch)return;s.armed=false;const q=operations(n).qos;if(!q.enabled)return;
    // Dispatch at most one millisecond of serialization work per event. This
    // preserves sub-ms link capacity without scheduling one timer per packet.
    const link=e.project.links.find(l=>l.a.node===node&&l.a.port===port||l.b.node===node&&l.b.port===port),busyKey=link?`${link.id}/${node}`:`wireless/${node}/${port}`;
    for(let budget=0;budget<256;budget++){
        const candidates=s.classes.map((v,i)=>({v,c:q.classes[i]})).filter(x=>x.v.queue.length);if(!candidates.length)return;
        const start=Math.max(e.now,s.free,Math.min(...candidates.map(x=>x.v.nextAt)));
        if(start>=e.now+1){s.armed=true;e.schedule(Math.max(1,start-e.now),'qosDrain',{node,port,epoch});return;}
        const ready=candidates.filter(x=>x.v.nextAt<=start);
        ready.sort((a,b)=>q.mode==='priority'?a.c.priority-b.c.priority||a.v.queue[0].order-b.v.queue[0].order:q.mode==='weighted'?a.v.queue[0].finish-b.v.queue[0].finish:a.v.queue[0].order-b.v.queue[0].order);
        const {v,c}=ready[0],item=v.queue.shift();v.bytes-=item.bytes;s.bytes-=item.bytes;s.virtual=item.finish;v.waitMs+=start-item.at;v.sent++;if(c.shapeMbps)v.nextAt=start+item.bytes*8/(c.shapeMbps*1000);
        e.busy.set(busyKey,Math.max(e.busy.get(busyKey)||0,start));
        e.log(n,'qos',packet(item.frame),`${c.name} ${q.mode} · 대기 ${Math.round(start-item.at)}ms`,port);e.sendFrame(n,f,item.frame,true);s.free=Math.max(e.now,e.busy.get(busyKey)||e.now);
    }
    if(s.bytes){s.armed=true;e.schedule(Math.max(1,s.free-e.now),'qosDrain',{node,port,epoch});}
}
export function qosStatus(e,n){return Object.entries(e.rt(n).qos||{}).map(([port,s])=>({port,queueBytes:s.bytes,classes:s.classes.map(v=>({name:v.name,queued:v.queue.length,bytes:v.bytes,sent:v.sent,drops:v.drops,totalWaitMs:v.waitMs}))}));}
