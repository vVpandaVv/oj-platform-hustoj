import assert from 'node:assert/strict';
import {Engine} from '../resources/js/engine.js';
import {scenario} from '../resources/js/scenarios.js';
import {validateProject, clone, newNode, VERSION} from '../resources/js/model.js';
import {configureHardware, linkState, normalizeHardware} from '../resources/js/hardware.js';
import {assignProfile, configSnapshot} from '../resources/js/device-config.js';
let passed = 0; const test = (name, fn) => { fn(); passed++; console.log('OK ' + name); };
function run(e, id, line) { const j=e.start(e.node(id), 'ping', line, {count:1}); while(e.step(500)) {} return j; }
const setCount = (p, id, count, role='l3') => configureHardware(p.nodes.find(n=>n.id===id),p.links,{count,role,speed:1000,media:'copper'});
test('48 access plus 4 uplink inventory preserves addresses and both configurations',()=>{
    const p=scenario('ios-switch'), n=p.nodes[1]; setCount(p,n.id,52); n.hardware.ports[51]={name:'eth51',speed:10000,media:'fiber'};
    const valid=validateProject(p), sw=valid.nodes[1]; assert.equal(sw.interfaces.length,52);assert.equal(sw.startup.interfaces.length,52);assert.equal(sw.hardware.ports[51].media,'fiber'); assert.equal(valid.links.length,3);
    const e=new Engine(valid); assert.equal(run(e,'n1','192.168.10.20').results.length,1); e.execute('n2','enable'); e.execute('n2','reload'); e.execute('n2','');assert.equal(e.node('n2').interfaces.length,52);assert.equal(e.node('n2').hardware.ports[51].speed,10000);
});
test('removal protects attached cables, running and startup references',()=>{
    const p=scenario('ios-switch');assert.throws(()=>setCount(clone(p),'n2',2),/케이블/);setCount(p,'n2',24);p.nodes[1].startup.routes=[{dest:'10.0.0.0/24',via:'',dev:'eth23',metric:0}];assert.throws(()=>setCount(p,'n2',8),/경로/);
});
test('unused port contraction keeps retained ports, policies and cable endpoints',()=>{
    const p=scenario('ios-switch'), before=clone(p);setCount(p,'n2',48);setCount(p,'n2',8);const v=validateProject(p);assert.deepEqual(v.nodes[1].interfaces.slice(0,6),before.nodes[1].interfaces);assert.deepEqual(v.links,before.links);assert.equal(v.nodes[1].startup.interfaces.length,8);
});
test('Windows NIC expansion keeps existing firewall and adapter settings',()=>{
    const p=scenario('windows'), n=p.nodes[0], rules=clone(n.windows.rules);configureHardware(n,p.links,{count:24,role:'host'});const v=validateProject(p);assert.equal(v.nodes[0].windows.adapters.length,24);assert.deepEqual(v.nodes[0].windows.rules,rules);assert.equal(v.nodes[0].interfaces[0].address,n.interfaces[0].address);
});
test('malformed physical inventory, excess ports and optical speeds are rejected',()=>{
    const p=scenario('lan');for(const change of [n=>n.hardware.ports.push(n.hardware.ports[0]),n=>n.hardware.ports[0].speed=0,n=>n.hardware.ports[0].media='wireless',n=>{n.hardware.ports[0].media='fiber';n.hardware.ports[0].speed=2500;}]){const q=clone(p);change(q.nodes[0]);assert.throws(()=>validateProject(q));}assert.throws(()=>setCount(clone(p),'n2',53));
});
test('legacy inventories retain prior link capacity and routing capability',()=>{
    const p=scenario('lan');for(const n of p.nodes)delete n.hardware;p.engine='1.6.0-rc.1';const e=new Engine(p);assert.equal(e.node('n2').hardware.role,'l3');assert.equal(e.node('n1').hardware.ports[0].speed,10000);assert.equal(run(e,'n1','192.168.10.20').results.length,1);
});
test('copper negotiation and cable cap independently constrain serialization',()=>{
    const p=scenario('lan');p.nodes[0].hardware.ports[0].speed=100;p.nodes[1].hardware.ports[0].speed=1000;p.links[0].rate=10000;assert.equal(linkState(p,p.links[0]).rate,100);p.links[0].rate=10;assert.equal(linkState(p,p.links[0]).rate,10);
    const e=new Engine(p), f=e.node('n1').interfaces[0];e.sendFrame(e.node('n1'),f,{srcMAC:f.mac,dstMAC:'ff:ff:ff:ff:ff:ff',type:'IP',packet:{size:9000}});assert.equal(e.queue.items.find(x=>x.type==='frame').at,13); // 8ms serialization + 5ms propagation
});
test('media mismatch and fixed optical speed mismatch stop delivery and recover',()=>{
    const p=scenario('lan');p.nodes[0].hardware.ports[0].media='fiber';p.nodes[0].hardware.ports[0].speed=1000;const e=new Engine(p);assert(!e.portUp(e.node('n1'),e.node('n1').interfaces[0]));assert.equal(run(e,'n1','192.168.10.20').results.length,0);assert(e.trace.some(t=>t.detail.includes('매체 불일치')));
    const q=e.export();q.nodes[1].hardware.ports[0].media='fiber';q.nodes[1].hardware.ports[0].speed=10000;assert(linkState(q,q.links[0]).reason.includes('고정 속도'));q.nodes[1].hardware.ports[0].speed=1000;e.configure(q);assert.equal(run(e,'n1','192.168.10.20').results.length,1);
});
test('L2 role rejects CLI routing and routed ports atomically',()=>{
    const p=scenario('ios-switch');p.nodes[1].hardware.role='l2';const e=new Engine(p);e.execute('n2','enable');e.execute('n2','configure terminal');assert.throws(()=>e.execute('n2','ip routing'),/L2/);e.execute('n2','interface Gi1/0/1');assert.throws(()=>e.execute('n2','no switchport'),/L2/);assert(!e.node('n2').forwarding);assert(e.node('n2').interfaces[0].switchport);
});
test('L3 support enables routed ports while routing remains a separate control',()=>{
    const p=scenario('routing'), n=p.nodes[2];n.type='switch';assignProfile(n,'ios');n.forwarding=false;n.startup=configSnapshot(n);const e=new Engine(p);for(const line of ['enable','configure terminal','interface Gi1/0/1','no switchport','exit','interface Gi1/0/2','no switchport','end'])e.execute('n3',line);
    assert.equal(run(e,'n1','192.168.20.10').results.length,0);e.execute('n3','configure terminal');e.execute('n3','ip routing');e.execute('n3','end');assert.equal(run(e,'n1','192.168.20.10').results.length,1);
});
test('hardware cannot be replaced by a startup configuration',()=>{const p=scenario('ios-switch');p.nodes[1].startup.hardware={role:'l2',ports:[]};assert.throws(()=>validateProject(p),/하드웨어/);});
test('routing control plane observes physical media failure and alternate paths',()=>{
    const initial=scenario('ospf');for(const n of initial.nodes.filter(n=>n.type==='router'))n.ospf={process:1,routerId:`1.1.1.${n.id.slice(1)}`,networks:[{prefix:'0.0.0.0/0',area:0}],ports:[]};
    const e=new Engine(initial);e.run();const before=e.rt('n2').ospf.neighbors.length;assert(before>0);
    const p=e.export();p.nodes.find(n=>n.id==='n2').hardware.ports[1].media='fiber';e.configure(p);e.run();assert(e.rt('n2').ospf.neighbors.length<before);assert.equal(run(e,'n1','198.51.100.10').results.length,1);
});
console.log(`${passed} hardware and physical-link checks passed (${VERSION}).`);
