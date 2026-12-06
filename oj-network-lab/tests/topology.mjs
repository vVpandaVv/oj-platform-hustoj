import assert from 'node:assert/strict';
import {TopologyHistory} from '../resources/js/topology-history.js';
import {TopologyView} from '../resources/js/topology-view.js';
import {applyTopologyEdit} from '../resources/js/topology-edit.js';
import {Engine} from '../resources/js/engine.js';
import {TopologySelection, moveSelection, nodesInRectangle} from '../resources/js/topology-selection.js';
import {scenario} from '../resources/js/scenarios.js';
import {validateProject, clone, newNode} from '../resources/js/model.js';

let checks = 0;
function test(name, run) { run(); checks++; console.log('OK ' + name); }
test('move undo preserves newer addresses, services and startup configuration', () => {
    const history = new TopologyHistory(), before = scenario('lan'), moved = clone(before); moved.nodes[0].x += 50; history.record(before, moved);
    moved.nodes[0].interfaces[0].address = '192.168.10.99/24'; moved.nodes[0].services.http = {port: 8080, body: 'new'};
    const undone = history.prepare(moved, 'undo'); assert.equal(undone.nodes[0].x, before.nodes[0].x); assert.equal(undone.nodes[0].interfaces[0].address, '192.168.10.99/24'); assert.deepEqual(undone.nodes[0].services, moved.nodes[0].services);
    assert(history.canUndo && !history.canRedo, 'prepare does not advance before worker acknowledgement'); history.accept('undo');
    assert.deepEqual(history.prepare(undone, 'redo'), moved); history.accept('redo'); assert(history.canUndo && !history.canRedo);
});
test('links can be removed, restored, toggled and redone without changing node settings', () => {
    const h = new TopologyHistory(), a = scenario('lan'), b = clone(a); b.links.pop(); h.record(a, b); const c = h.prepare(b, 'undo'); assert.equal(c.links.length, a.links.length); h.accept('undo');
    assert.equal(h.prepare(c, 'redo').links.length, b.links.length); h.accept('redo');
    const d = clone(b); d.links[0].up = false; h.record(b, d); assert.equal(h.prepare(d, 'undo').links[0].up, true);
});
test('new movement invalidates redo while unrelated CLI configuration keeps it', () => {
    const h = new TopologyHistory(), a = scenario('lan'), b = clone(a); b.nodes[0].y += 10; h.record(a, b); const c = h.prepare(b, 'undo'); h.accept('undo');
    const d = clone(c); d.nodes[0].name = 'renamed'; h.record(c, d); assert(h.canRedo);
    const e = clone(d); e.nodes[1].y += 20; h.record(d, e); assert(!h.canRedo); assert(h.canUndo);
});
test('device deletion and movement remain separate reversible edits', () => {
    const h = new TopologyHistory(), a = scenario('lan'), b = clone(a); b.nodes[0].y += 10; h.record(a, b); const c = clone(b), id = c.nodes.pop().id; c.links = c.links.filter(l => l.a.node !== id && l.b.node !== id); h.record(b, c);
    assert.deepEqual(h.prepare(c, 'undo'), b); h.accept('undo', c, b); assert.deepEqual(h.prepare(b, 'undo'), a); h.clear(); assert.equal(h.prepare(a, 'undo'), null);
});
test('conflicting edits fail without advancing cursor and limits bound retained entries', () => {
    const h = new TopologyHistory(3), a = scenario('lan'); let p = a;
    for (let i = 0; i < 10; i++) { const next = clone(p); next.nodes[0].x++; h.record(p, next); p = next; }
    assert.equal(h.entries.length, 3); const changed = clone(p); changed.nodes[0].x++; assert.throws(() => h.prepare(changed, 'undo')); assert.equal(h.cursor, 3); assert.deepEqual(validateProject(h.prepare(p, 'undo')).nodes[0].x, p.nodes[0].x - 1);
});
test('restored cable still passes current port occupancy validation', () => {
    const h = new TopologyHistory(), a = scenario('lan'), b = clone(a); const link = b.links.pop(); h.record(a, b); b.links.push({...link, id: 'conflicting'}); assert.throws(() => validateProject(h.prepare(b, 'undo'))); assert.equal(h.cursor, 1);
});
test('zoom keeps the pointer world position fixed and respects bounds', () => {
    const v = new TopologyView(); v.resize(1200, 600); v.fit(scenario('lan').nodes); const pixel = {x: 123, y: 456}, before = v.world(pixel.x, pixel.y); v.scale(1.25, pixel); const after = v.world(pixel.x, pixel.y); assert(Math.abs(before.x - after.x) < 1e-9 && Math.abs(before.y - after.y) < 1e-9);
    v.scale(1000); assert.equal(v.zoom, 4); v.scale(0.000001); assert.equal(v.zoom, 0.1);
});
test('fit includes boundary devices and resize preserves the manual center and scale', () => {
    const v = new TopologyView(); v.resize(350, 400); const nodes = [{x: 0, y: 0}, {x: 1400, y: 900}]; v.fit(nodes);
    for (const n of nodes) { assert(v.x <= n.x - 60); assert(v.y <= n.y - 50); assert(v.x + v.width / v.zoom >= n.x + 60); assert(v.y + v.height / v.zoom >= n.y + 85); }
    const center = v.world(v.width / 2, v.height / 2), scale = v.zoom; v.resize(1400, 800); assert.equal(v.zoom, scale); const next = v.world(700, 400); assert(Math.abs(center.x - next.x) < 1e-9 && Math.abs(center.y - next.y) < 1e-9);
    v.pan(100, 25); assert(Math.abs(v.world(700, 400).x - (center.x - 100 / scale)) < 1e-9);
});
test('worker merge keeps CLI changes and DHCP leases newer than the UI snapshot', () => {
    const e = new Engine(scenario('windows')), request = e.export(); request.nodes[0].x += 25;
    const latest = e.export(); latest.nodes[0].interfaces[0].address = '192.168.10.121/24'; latest.nodes[0].windows.adapters[0].leaseDns = '192.168.10.1'; latest.nodes[0].windows.adapters[0].dns = '192.168.10.1'; latest.nodes[0].windows.adapters[0].category = 'Private'; latest.nodes[0].name = 'LATEST'; e.configure(latest);
    e.configure(applyTopologyEdit(e.export(), request)); const saved = e.export(); assert.equal(saved.nodes[0].x, request.nodes[0].x); assert.equal(saved.nodes[0].interfaces[0].address, '192.168.10.121/24'); assert.deepEqual(saved.nodes[0].windows, latest.nodes[0].windows); assert.equal(saved.nodes[0].name, 'LATEST');
});
test('worker merge rejects stale node sets and invalid geometry atomically', () => {
    const e = new Engine(scenario('lan')), before = e.export(), request = clone(before); request.nodes.pop(); assert.throws(() => applyTopologyEdit(e.export(), request));
    const invalid = clone(before); invalid.nodes[0].x = -1; assert.throws(() => e.configure(applyTopologyEdit(e.export(), invalid))); assert.deepEqual(e.export(), before);
});
test('group movement clamps the whole group without changing relative layout', () => {
    const nodes = [{id:'a',x:20,y:10},{id:'b',x:1300,y:850},{id:'c',x:300,y:300}], positions = clone(nodes.slice(0,2));
    moveSelection(nodes,positions,500,500); assert.equal(nodes[0].x,120); assert.equal(nodes[1].x,1400); assert.equal(nodes[1].x-nodes[0].x,1280); assert.equal(nodes[1].y,900); assert.deepEqual(nodes[2],{id:'c',x:300,y:300});
    moveSelection(nodes,positions,-500,-500); assert.equal(nodes[0].x,0); assert.equal(nodes[0].y,0); assert.equal(nodes[1].y-nodes[0].y,840);
});
test('selection toggles, rectangle intersection and pruning do not mutate devices', () => {
    const nodes = [{id:'a',x:100,y:100},{id:'b',x:400,y:200}], before=clone(nodes), s=new TopologySelection(); s.only('a');s.toggle('b');assert.equal(s.size,2);s.toggle('a');assert(!s.has('a'));
    assert.deepEqual(nodesInRectangle(nodes,{x:350,y:150},{x:450,y:250}),['b']);s.replace(['a','b','missing']);s.prune(nodes);assert.equal(s.size,2);assert.deepEqual(nodes,before);
});
test('multi-device deletion restores exact order, settings and all incident links', () => {
    const h=new TopologyHistory(), a=validateProject(scenario('windows')), b=clone(a), ids=new Set(['n2','n4']);b.nodes=b.nodes.filter(n=>!ids.has(n.id));b.links=b.links.filter(l=>!ids.has(l.a.node)&&!ids.has(l.b.node));h.record(a,b);
    const restored=validateProject(h.prepare(b,'undo'));assert.deepEqual(restored,a);h.accept('undo',b,restored);assert.deepEqual(validateProject(h.prepare(restored,'redo')),b);
    const vpn=validateProject(scenario('ipsec')), removed=clone(vpn), fw=removed.nodes.find(n=>n.profile==='fortios').id;removed.nodes=removed.nodes.filter(n=>n.id!==fw);removed.links=removed.links.filter(l=>l.a.node!==fw&&l.b.node!==fw);h.clear();h.record(vpn,removed);assert.deepEqual(validateProject(h.prepare(removed,'undo')),vpn);
});
test('undo creation and redo preserve the latest configuration of that device', () => {
    const h=new TopologyHistory(), a=validateProject(scenario('empty')), b=clone(a);b.nodes.push(newNode('pc',1));const created=validateProject(b);h.record(a,created);
    const configured=clone(created);configured.nodes[0].interfaces[0].address='10.0.0.9/24';configured.nodes[0].services.http={port:8080,body:'latest'};const undone=h.prepare(configured,'undo');h.accept('undo',configured,undone);
    assert.deepEqual(h.prepare(undone,'redo'),configured);assert.equal(h.entries.length,1);
});
test('reused device identifiers remain safe through add-delete-add undo and redo', () => {
    const h=new TopologyHistory(), a=validateProject(scenario('empty')), b=clone(a);b.nodes.push(newNode('pc',1));const first=validateProject(b);h.record(a,first);h.record(first,a);const c=clone(a);c.nodes.push(newNode('server',1));const second=validateProject(c);h.record(a,second);
    let p=second;for(let i=0;i<3;i++){const next=h.prepare(p,'undo');h.accept('undo',p,next);p=next;}assert.deepEqual(p,a);
    for(let i=0;i<3;i++){const next=h.prepare(p,'redo');h.accept('redo',p,next);p=next;}assert.deepEqual(p,second);
});
test('lifecycle merge uses current configuration for surviving devices and snapshots for restores', () => {
    const e=new Engine(scenario('windows')), requested=e.export(), ids=requested.nodes.map(n=>n.id);requested.nodes=requested.nodes.filter(n=>n.id!=='n4');requested.links=requested.links.filter(l=>l.a.node!=='n4'&&l.b.node!=='n4');
    const latest=e.export();latest.nodes[0].interfaces[0].address='192.168.10.130/24';e.configure(latest);e.configure(applyTopologyEdit(e.export(),requested,ids));assert.equal(e.export().nodes[0].interfaces[0].address,'192.168.10.130/24');assert(!e.export().nodes.some(n=>n.id==='n4'));
    assert.throws(()=>applyTopologyEdit(e.export(),requested,ids));
});
test('snapshot byte budget also bounds retained lifecycle history', () => {
    const h=new TopologyHistory(50,3500), empty=validateProject(scenario('empty')), added=clone(empty);added.nodes.push(newNode('pc',1));let p=empty;
    for(let i=0;i<40;i++){const next=i%2?empty:validateProject(added);h.record(p,next);p=next;}assert(h.bytes<=3500);assert(h.entries.length<40);assert(h.canUndo);
});
console.log(`${checks} topology history/view checks passed.`);
