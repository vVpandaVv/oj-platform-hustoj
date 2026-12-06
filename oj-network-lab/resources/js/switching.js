import {operations} from './operations-config.js?ver=2.0.0-rc.5';
import {linkState} from './hardware.js?ver=2.0.0-rc.5';
const vlanOK=(f,v)=>f.up&&f.kind==='ethernet'&&f.switchport!==false&&(f.mode==='access'?f.vlan===v:f.trunkAll||f.allowedVlans.includes(v));
const bridge=n=>`${String(operations(n).switching.priority).padStart(5,'0')}/${n.interfaces[0]?.mac||''}/${n.id}`;
export function bundleFor(n,port){return operations(n).switching.bundles.find(b=>b.ports.includes(port));}
export const portKey=(n,p)=>{const b=bundleFor(n,p);return b?`bundle${b.id}`:p;};
export function physicalPeer(e,n,port){const l=e.project.links.find(l=>l.a.node===n.id&&l.a.port===port||l.b.node===n.id&&l.b.port===port);if(!l||l.loss===100||l.impairment?.aLoss===100||l.impairment?.bLoss===100||!e.linkOperational(l))return null;return {link:l,end:l.a.node===n.id?l.b:l.a};}
export function bundleMembers(e,n,b){
    let peer='',remoteGroup='';const rows=[];
    for(const p of b.ports){const a=n.interfaces.find(f=>f.name===p),r=physicalPeer(e,n,p);if(!a||!r)continue;const other=e.node(r.end.node),f=other.interfaces.find(f=>f.name===r.end.port),rb=bundleFor(other,f.name);if(!rb)continue;
        if((b.mode==='on')!==(rb.mode==='on')||b.mode==='passive'&&rb.mode==='passive')continue;
        const signature=x=>JSON.stringify([x.mode,x.vlan,x.allowedVlans.slice().sort((a,b)=>a-b),!!x.trunkAll,x.switchport!==false]);if(signature(a)!==signature(f)||signature(a)!==signature(n.interfaces.find(f=>f.name===b.ports[0])))continue;
        const identity=other.id+'/'+rb.id;if(peer&&peer!==other.id||remoteGroup&&remoteGroup!==identity)continue;peer=other.id;remoteGroup=identity;
        const state=linkState(e.project,r.link);if(rows.length&&rows[0].rate!==state.rate)continue;rows.push({port:p,rate:state.rate,peer:other.id,remote:f.name,link:r.link.id});
    }return rows.sort((a,b)=>a.port.localeCompare(b.port));
}
function signature(e){return `${e.revision}/${e.operationsRevision||0}`;}
function reset(e){const stamp=signature(e);if(e.switchingCache?.stamp===stamp)return;const identity=JSON.stringify([e.project.nodes.map(n=>[n.id,n.type,n.interfaces.map(f=>[f.name,f.up,f.kind,f.vlan,f.mode,f.allowedVlans,f.switchport,f.trunkAll]),n.hardware.ports,operations(n).switching,operations(n).power,operations(n).wireless]),e.project.links.map(l=>[l.id,l.a,l.b,l.up,l.rate,l.loss===100,l.impairment?.aLoss===100,l.impairment?.bLoss===100]),[...e.faultState].filter(([k])=>k.startsWith('link/')||k.startsWith('power/'))]);if(e.switchingCache?.identity===identity){e.switchingCache.stamp=stamp;return;}e.switchingCache={stamp,identity,vlans:new Map(),ready:e.now+(e.project.nodes.some(n=>operations(n).switching.stp==='rstp')?300:0)};for(const n of e.project.nodes)e.rt(n).fdb.clear();}
export function spanningTree(e,vlan){
    reset(e);const cache=e.switchingCache;if(cache.vlans.has(vlan))return cache.vlans.get(vlan);
    const switches=e.project.nodes.filter(n=>n.type==='switch'),segments=[],seen=new Set();
    // Physical LAN components include hubs. Switch ports terminate each component.
    for(const n of switches)for(const f of n.interfaces.filter(f=>vlanOK(f,vlan))){const sk=n.id+'/'+f.name;if(seen.has(sk))continue;const ends=[],todo=[{node:n.id,port:f.name}],walk=new Set();
        while(todo.length){const a=todo.pop(),key=a.node+'/'+a.port;if(walk.has(key))continue;walk.add(key);const node=e.node(a.node),r=physicalPeer(e,node,a.port);if(!r)continue;const peer=e.node(r.end.node),pf=peer.interfaces.find(x=>x.name===r.end.port);
            if(node.type==='switch'&&vlanOK(node.interfaces.find(x=>x.name===a.port),vlan)){ends.push({node:node.id,port:a.port,key:portKey(node,a.port),rate:linkState(e.project,r.link).rate});seen.add(key);}
            if(peer.type==='hub'){for(const hp of peer.interfaces)if(hp.up&&hp.name!==pf.name)todo.push({node:peer.id,port:hp.name});}
            else if(peer.type==='switch'&&vlanOK(pf,vlan)){ends.push({node:peer.id,port:pf.name,key:portKey(peer,pf.name),rate:linkState(e.project,r.link).rate});seen.add(peer.id+'/'+pf.name);}
        }
        const unique=[...new Map(ends.map(a=>[a.node+'/'+a.key,a])).values()];if(unique.length>1&&!segments.some(s=>s.map(a=>a.node+'/'+a.key).sort().join(',')===unique.map(a=>a.node+'/'+a.key).sort().join(',')))segments.push(unique);
    }
    // LACP members form a single logical LAN edge and share one STP role.
    const merged=[];for(const s of segments){const k=s.map(a=>a.node+'/'+a.key).sort().join(',');const old=merged.find(x=>x.key===k);if(old)continue;merged.push({key:k,ends:s});}
    const distances=new Map(),roots=new Map(),parents=new Map(),remaining=new Set(switches.map(n=>n.id));
    while(remaining.size){const start=[...remaining].map(id=>e.node(id)).sort((a,b)=>bridge(a).localeCompare(bridge(b)))[0];distances.set(start.id,0);roots.set(start.id,start.id);const pending=new Set([start.id]);
        while(pending.size){const id=[...pending].sort((a,b)=>distances.get(a)-distances.get(b)||bridge(e.node(a)).localeCompare(bridge(e.node(b))))[0];pending.delete(id);remaining.delete(id);
            for(const s of merged.filter(s=>s.ends.some(a=>a.node===id)))for(const target of s.ends.filter(a=>a.node!==id)){
                const node=e.node(target.node),b=bundleFor(node,target.port),rate=b?bundleMembers(e,node,b).reduce((v,m)=>v+m.rate,0):target.rate;if(!rate)continue;
                const d=distances.get(id)+Math.max(1,Math.round(20000000/rate)),current=distances.get(target.node),tie=`${bridge(e.node(id))}/${target.key}`;
                if(current===undefined||d<current||d===current&&tie<(parents.get(target.node)?.tie||'~')){distances.set(target.node,d);roots.set(target.node,start.id);parents.set(target.node,{key:target.key,tie});pending.add(target.node);}
            }
        }
    }
    const result=new Map();for(const n of switches)for(const f of n.interfaces.filter(f=>vlanOK(f,vlan)))result.set(n.id+'/'+portKey(n,f.name),{role:'Designated',state:'forwarding',root:roots.get(n.id)||n.id,cost:distances.get(n.id)||0});
    for(const s of merged){const designated=s.ends.slice().sort((a,b)=>(distances.get(a.node)||0)-(distances.get(b.node)||0)||bridge(e.node(a.node)).localeCompare(bridge(e.node(b.node)))||a.key.localeCompare(b.key))[0];
        for(const a of s.ends){const n=e.node(a.node),key=a.node+'/'+a.key,role=parents.get(a.node)?.key===a.key?'Root':a===designated?'Designated':'Alternate';const guarded=operations(n).switching.bpduGuard.includes(a.port);result.set(key,{role:guarded?'BPDU-Guard':role,state:guarded||role==='Alternate'?'discarding':'forwarding',root:roots.get(a.node),cost:distances.get(a.node)||0});}
    }
    cache.vlans.set(vlan,result);return result;
}
export function switchingAllows(e,n,f,vlan){
    const b=bundleFor(n,f.name);if(b&&!bundleMembers(e,n,b).some(x=>x.port===f.name))return false;
    if(operations(n).switching.stp!=='rstp')return true;
    const roles=spanningTree(e,vlan),r=roles.get(n.id+'/'+portKey(n,f.name));if(r?.state==='discarding')return false;
    const peer=physicalPeer(e,n,f.name),inter=peer&&['switch','hub'].includes(e.node(peer.end.node).type);
    return e.now>=e.switchingCache.ready||!inter&&operations(n).switching.edge.includes(f.name);
}
export function selectEgress(e,n,candidates,frame,ingress=''){
    const groups=new Map(),p=frame.packet||frame,vlan=frame.tag??1;for(const f of candidates){if(portKey(n,f.name)===portKey(n,ingress))continue;if(!switchingAllows(e,n,f,frame.tag??f.vlan))continue;const key=portKey(n,f.name);if(!groups.has(key))groups.set(key,[]);groups.get(key).push(f);}
    let hash=2166136261;for(const c of `${p.src||frame.srcMAC}/${p.dst||frame.dstMAC}/${p.sport||0}/${p.dport||0}/${p.protocol||frame.type}/${vlan}`)hash=Math.imul(hash^c.charCodeAt(0),16777619)>>>0;
    return [...groups.values()].map(rows=>rows.sort((a,b)=>a.name.localeCompare(b.name))[hash%rows.length]);
}
export function switchingStatus(e,n){const vlans=[...new Set(n.interfaces.map(f=>f.vlan))].slice(0,64),ports=vlans.flatMap(v=>[...spanningTree(e,v)].filter(([key])=>key.startsWith(n.id+'/')).map(([key,r])=>({vlan:v,port:key.slice(n.id.length+1),...r})));return {mode:operations(n).switching.stp,converged:e.now>=e.switchingCache.ready,ports,bundles:operations(n).switching.bundles.map(b=>({...b,active:bundleMembers(e,n,b)}))};}
