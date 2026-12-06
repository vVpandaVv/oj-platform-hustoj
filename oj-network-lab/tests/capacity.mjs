import assert from 'node:assert/strict';
import {Engine} from '../resources/js/engine.js';
import {scenario} from '../resources/js/scenarios.js';
import {clone,validateProject,VERSION} from '../resources/js/model.js';
import {capacityDefaults,CAPACITY_FIELDS,CAPACITY_PRESETS} from '../resources/js/capacity-config.js';
import {capacityStatus,capacityRuntime} from '../resources/js/capacity.js';
let passed=0;const test=(name,fn)=>{fn();passed++;console.log('OK '+name);};
const limits=values=>({...capacityDefaults(),enabled:true,...values});
function run(e,id,line){e.execute(id,line);e.run();return [...e.jobs.values()].at(-1);}
function bench(values,count=32,flows=1){const p=scenario('lan');p.nodes[1].hardware.capacity=limits(values);const e=new Engine(p);run(e,'n1','ping 192.168.10.20');const j=e.startLoad('n1',{target:'192.168.10.20',count,size:512,pps:10000,flows});e.run();return{e,j,s:capacityStatus(e,e.node('n2'))};}
test('capacity values are strict and legacy hardware retains disabled limits',()=>{
    const p=scenario('lan');assert(!p.nodes[1].hardware.capacity.enabled);for(const preset of Object.values(CAPACITY_PRESETS)){const q=clone(p);q.nodes[1].hardware.capacity=preset.values;assert.deepEqual(validateProject(q).nodes[1].hardware.capacity,preset.values);}
    for(const [k,f] of Object.entries(CAPACITY_FIELDS)){for(const v of [f.min-1,f.max+1,'1',null,1.5]){const q=clone(p);q.nodes[1].hardware.capacity=limits({[k]:v});assert.throws(()=>validateProject(q));}}
});
test('same offered traffic exposes independent Mbps and pps bottlenecks',()=>{
    const fast=bench({mbps:1000,pps:1000000}),bytes=bench({mbps:1,pps:1000000}),packets=bench({mbps:1000,pps:100});
    assert.equal(fast.j.received.length,32);assert.equal(bytes.j.received.length,32);assert.equal(packets.j.received.length,32);assert(bytes.j.elapsed>fast.j.elapsed);assert(packets.j.elapsed>fast.j.elapsed);assert(bytes.s.maxWaitMs>fast.s.maxWaitMs);assert(packets.s.maxWaitMs>fast.s.maxWaitMs);
});
test('small shared buffer loses packets while larger buffer queues and delivers',()=>{
    const small=bench({pps:100,bufferBytes:0}),large=bench({pps:100,bufferBytes:65536});assert(small.j.loss>0);assert(small.s.drops.buffer>0);assert.equal(large.j.loss,0);assert(large.s.peakBytes>0&&large.s.peakBytes<=65536);
});
test('tail drop keeps accepted frames in FIFO order',()=>{
    const p=scenario('lan');p.nodes[2].hardware.capacity=limits({pps:1,bufferBytes:128});const e=new Engine(p),n=e.node('n3');for(let i=1;i<=3;i++)e.receiveFrame({target:{node:n.id,port:'eth0'},hops:1,frame:{type:'IPv4',srcMAC:p.nodes[1].interfaces[1].mac,dstMAC:n.interfaces[0].mac,packet:e.packet('UDP','192.168.10.10','192.168.10.20',{id:'test'+i,size:128})}});
    assert.equal(capacityStatus(e,n).drops.buffer,1);e.run();assert.deepEqual(e.trace.filter(t=>t.node===n.id&&t.action==='rx'&&t.packet.startsWith('test')).map(t=>t.packet),['test1','test2']);
});
test('outbound contention also consumes the device shared buffer',()=>{
    const p=scenario('lan');p.nodes[0].hardware.capacity=limits({bufferBytes:0});p.links[0].rate=1;const e=new Engine(p),n=e.node('n1'),f=n.interfaces[0],frame={type:'IPv4',srcMAC:f.mac,dstMAC:'ff:ff:ff:ff:ff:ff',packet:e.packet('UDP','192.168.10.10','192.168.10.20',{size:1500})};e.sendFrame(n,f,frame);e.sendFrame(n,f,frame);assert.equal(capacityStatus(e,n).drops.buffer,1);assert.equal(e.queue.length,1);
});
test('MAC learning exhaustion causes flooding rather than fabricated loss',()=>{
    const p=scenario('lan');p.nodes[1].hardware.capacity=limits({mac:1});const e=new Engine(p);assert.equal(run(e,'n1','ping 192.168.10.20').results.length,1);assert.equal(e.rt('n2').fdb.size,1);assert(capacityStatus(e,e.node('n2')).macLearningMisses>0);e.trace=[];run(e,'n1','ping 192.168.10.20');assert(e.trace.some(t=>t.node==='n4'&&t.action==='rx'&&t.protocol==='ICMP'));
    const q=e.export();q.nodes[1].hardware.capacity.mac=8;e.configure(q);run(e,'n1','ping 192.168.10.20');e.trace=[];run(e,'n1','ping 192.168.10.20');assert(!e.trace.some(t=>t.node==='n4'&&t.action==='rx'&&t.protocol==='ICMP'));
});
test('neighbor table exhaustion prevents new resolution and recovers after increase',()=>{
    const p=scenario('routing');p.nodes[2].hardware.capacity=limits({neighbors:1});const e=new Engine(p);assert.equal(run(e,'n1','ping 192.168.20.10').results.length,0);assert(capacityStatus(e,e.node('n3')).drops.neighbors>0);assert(e.rt('n3').arp.size<=1);const q=e.export();q.nodes[2].hardware.capacity.neighbors=8;e.configure(q);assert.equal(run(e,'n1','ping 192.168.20.10').results.length,1);
});
test('FIB limit leaves configuration intact and omits excess forwarding prefixes',()=>{
    const p=scenario('routing');p.nodes[2].hardware.capacity=limits({routes:1});const e=new Engine(p),before=clone(e.node('n3').interfaces);assert.equal(run(e,'n1','ping 192.168.20.10').results.length,0);assert(capacityStatus(e,e.node('n3')).uninstalledRoutes>0);assert(capacityStatus(e,e.node('n3')).drops.routes>0);assert.deepEqual(e.node('n3').interfaces,before);const q=e.export();q.nodes[2].hardware.capacity.routes=8;e.configure(q);assert.equal(run(e,'n1','ping 192.168.20.10').results.length,1);
});
test('sessions count both directions once and allow existing flows at capacity',()=>{
    const p=scenario('lan');p.nodes[2].hardware.capacity=limits({sessions:1});const e=new Engine(p),n=e.node('n3'),a=e.packet('UDP','192.168.10.10','192.168.10.20',{sport:40000,dport:9000});assert(e.connectionState(n,a));assert(e.connectionState(n,{...a,src:a.dst,dst:a.src,sport:a.dport,dport:a.sport}));assert.equal(capacityStatus(e,n).sessions,1);assert.equal(e.rt(n).conn.size,2);assert.equal(e.connectionState(n,{...a,sport:40001}),null);assert(e.connectionState(n,a));e.now+=60001;assert(e.connectionState(n,{...a,sport:40001}));
});
test('new-session token budget rejects bursts and replenishes in virtual time',()=>{
    const p=scenario('lan');p.nodes[2].hardware.capacity=limits({sessions:8,newSessions:1});const e=new Engine(p),n=e.node('n3'),a=e.packet('UDP','192.168.10.10','192.168.10.20',{sport:40000,dport:9000});assert(e.connectionState(n,a));assert.equal(e.connectionState(n,{...a,sport:40001}),null);assert(e.connectionState(n,a));e.now+=1000;assert(e.connectionState(n,{...a,sport:40001}));assert.equal(capacityStatus(e,n).drops.newSessions,1);
});
test('NAT capacity rejects new mappings without evicting established bindings',()=>{
    const p=scenario('firewall'),fw=p.nodes[2];fw.hardware.capacity=limits({nat:1});fw.rules.find(r=>r.match?.dport===80).match={src:'192.168.10.0/24',protocol:'UDP',dport:9000};const e=new Engine(p);run(e,'n1','ping 203.0.113.10');const j=e.startLoad('n1',{target:'203.0.113.10',count:16,size:512,pps:1000,flows:4});e.run();assert(j.received.length>0&&j.received.length<16);assert.equal(e.rt('n3').nat.length,1);assert(capacityStatus(e,e.node('n3')).drops.nat>0);const old=e.rt('n3').nat[0];assert.equal(old.before.sport,40000);
});
test('capacity setting changes and cancellation invalidate queued device work',()=>{
    const p=scenario('lan');p.nodes[2].hardware.capacity=limits({pps:1});const e=new Engine(p),n=e.node('n3');e.receiveFrame({target:{node:n.id,port:'eth0'},hops:1,frame:{type:'ARP',srcMAC:p.nodes[1].interfaces[1].mac,dstMAC:n.interfaces[0].mac,senderIP:'0.0.0.0',targetIP:'1.2.3.4',op:'request'}});assert.equal(e.rt(n).capacity.inFlight,1);const q=e.export();q.nodes[2].hardware.capacity.pps=100;e.configure(q);e.run();assert.equal(e.rt(n).capacity.processed,0);e.cancel();assert.equal(e.rt(n).capacity.inFlight,0);assert.equal(e.busy.size,0);
});
test('load generator is bounded, cancelable and does not change saved configuration',()=>{
    const e=new Engine(scenario('lan')),before=e.export();for(const options of [{target:'1.2.3.4',count:513},{target:'bad'},{target:'1.2.3.4',flows:33}])assert.throws(()=>e.startLoad('n1',options));e.startLoad('n1',{target:'192.168.10.20'});assert.throws(()=>e.startLoad('n1',{target:'192.168.10.20'}));assert(e.queue.length<=1);e.cancel();e.run();assert.deepEqual(e.export(),before);assert(![...e.jobs.values()].some(j=>j.status==='pending'));
});
test('multiple UDP flows demonstrate session capacity and new-session rate loss',()=>{
    const trial=(sessions,newSessions)=>{const p=scenario('lan');p.nodes[2].hardware.capacity=limits({sessions,newSessions});const e=new Engine(p);run(e,'n1','ping 192.168.10.20');e.rt('n3').conn.clear();const j=e.startLoad('n1',{target:'192.168.10.20',count:16,size:512,pps:10000,flows:4});e.run();return{j,s:capacityStatus(e,e.node('n3'))};};
    const one=trial(1,10000),many=trial(8,10000),slow=trial(8,1);assert(one.j.received.length>0&&one.j.received.length<16);assert(one.s.drops.sessions>0);assert.equal(many.j.received.length,16);assert(slow.j.received.length<16&&slow.s.drops.newSessions>0);
});
test('IPv6 shares neighbor, forwarding and session capacity',()=>{
    const e=new Engine(scenario('ipv6'));for(const [id,lines] of [['n1',['ip -6 addr add 2001:db8:10::10/64 dev eth0','ip -6 route add default via 2001:db8:10::1 dev eth0']],['n2',['ip -6 addr add 2001:db8:10::1/64 dev eth0','ip -6 addr add 2001:db8:20::1/64 dev eth1','sysctl -w net.ipv6.conf.all.forwarding=1']],['n3',['ip -6 addr add 2001:db8:20::10/64 dev eth0','ip -6 route add default via 2001:db8:20::1 dev eth0']]])for(const line of lines)e.execute(id,line);
    let p=e.export();p.nodes[1].hardware.capacity=limits({routes:1});e.configure(p);assert.equal(run(e,'n1','ping -6 2001:db8:20::10').results.length,0);assert(capacityStatus(e,e.node('n2')).drops.routes>0);
    p=e.export();p.nodes[1].hardware.capacity=limits({neighbors:1});e.configure(p);assert.equal(run(e,'n1','ping -6 2001:db8:20::10').results.length,0);assert(capacityStatus(e,e.node('n2')).drops.neighbors>0);
    p=e.export();p.nodes[1].hardware.capacity=limits({});e.configure(p);assert.equal(run(e,'n1','ping -6 2001:db8:20::10').results.length,1);assert(capacityStatus(e,e.node('n2')).sessions>0);
});
test('hardware changes cancel active load measurements and reboot preserves limits',()=>{
    const p=scenario('ios-switch');p.nodes[1].hardware.capacity=limits({pps:123,bufferBytes:4096});const e=new Engine(p);e.startLoad('n1',{target:'192.168.10.20'});const q=e.export();q.nodes[1].hardware.capacity.pps=456;e.configure(q);assert.equal([...e.jobs.values()].find(j=>j.type==='load').status,'cancelled');
    for(const line of ['enable','reload',''])e.execute('n2',line);assert.equal(e.node('n2').hardware.capacity.pps,456);assert(!Object.hasOwn(e.node('n2').startup,'hardware'));
});
test('policy installation over capacity fails atomically instead of skipping security rules',()=>{
    const p=scenario('firewall'),e=new Engine(p),before=e.export();p.nodes[2].hardware.capacity=limits({policies:1});assert.throws(()=>e.configure(p),/정책/);assert.deepEqual(e.export(),before);assert.equal(e.node('n3').rules.length,3);
});
test('TCP establishment and reply share a slot while another connection is rejected',()=>{
    const p=scenario('routing');p.nodes[3].hardware.capacity=limits({sessions:1});const e=new Engine(p),first=run(e,'n1','curl http://192.168.20.10');assert(first.response);assert.equal(capacityStatus(e,e.node('n4')).sessions,1);const second=run(e,'n1','curl http://192.168.20.10');assert.equal(second.response,undefined);assert(capacityStatus(e,e.node('n4')).drops.sessions>0);assert.equal(e.rt('n4').tcp.size,1);
});
test('conntrack flush frees tracking and NAT capacity without persisting runtime changes',()=>{
    const e=new Engine(scenario('firewall'));run(e,'n1','curl http://203.0.113.10');const before=e.export(),revision=e.revision;assert(e.rt('n3').nat.length>0);assert(e.execute('n3','conntrack -F').includes('flow entries have been deleted'));assert.equal(e.rt('n3').nat.length,0);assert.equal(e.rt('n3').conn.size,0);assert.deepEqual(e.export(),before);assert.equal(e.revision,revision);
});
test('DNAT load delivery records the translated endpoint separately from requested address',()=>{
    const e=new Engine(scenario('firewall'));for(const line of ['nft add chain ip nat prere { type nat hook prerouting priority -100 ; policy accept ; }','nft add rule ip nat prere ip daddr 203.0.113.1 udp dport 9000 dnat to 203.0.113.10:9000','nft add rule inet filter forward ip saddr 192.168.10.0/24 udp dport 9000 accept'])e.execute('n3',line);
    const j=e.startLoad('n1',{target:'203.0.113.1',count:8,size:512,pps:10000,flows:1});e.run();assert.equal(j.received.length,8);assert.deepEqual(j.receivers,[{node:'n4',ip:'203.0.113.10'}]);assert.equal(j.dest,'203.0.113.1');
});
console.log(`${passed} capacity and load behavior checks passed (${VERSION}).`);
