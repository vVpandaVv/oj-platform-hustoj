import assert from 'node:assert/strict';
import { emptyProject, makeNode, validateProject, WORLD, height, noteAt } from '../resources/js/model.js';
import { example } from '../resources/js/examples.js';
import { constrainView, placeAtPointer } from '../resources/js/viewport.js';
import { routeCircuit } from '../resources/js/router.js';
import { createEngine } from '../resources/js/modes.js';
import { schematicSVG } from '../resources/js/schematic.js';

globalThis.document = { querySelectorAll: () => [] };
const { LogicLab } = await import('../resources/js/app.js');
const rect = { left: 50, top: 90, width: 800, height: 400, right: 850, bottom: 490 };
const surface = {
    getBoundingClientRect: () => rect, dataset: {}, style: {},
    classList: { remove() {}, toggle() {} },
};
const app = Object.assign(Object.create(LogicLab.prototype), {
    project: example('half'), view: { x: 0, y: 0 }, zoom: 1, history: [], future: [],
    $: () => surface, renderCanvas() { this.view = constrainView(this.view, rect.width / this.zoom, rect.height / this.zoom); },
    update() {}, say() {},
});
app.route = routeCircuit(app.project);
app.engine = createEngine(app.project);
const before = structuredClone(app.project);
app.setZoom(0.1);
assert.ok(app.view.x < 0 && app.view.y < 0);
const left = { clientX: 80, clientY: 125 }, right = { clientX: 815, clientY: 450 };
for (const [target, type] of [[left, 'SWITCH'], [right, 'LED']]) {
    const button = { dataset: { type } };
    app.pointerDown({ button: 0, target: { closest: sel => sel.includes('[data-type]') ? button : null },
        clientX: 0, clientY: 0, preventDefault() {} });
    app.pointerMove(target);
    await app.pointerUp(target);
    assert.equal(app.project.nodes.at(-1).type, type);
}
const [source, sink] = app.project.nodes.slice(-2);
assert.ok(source.x < 0 && source.y < 0);
assert.ok(sink.x > 2400 && sink.y > 1440);
assert.deepEqual(app.project.nodes.slice(0, before.nodes.length), before.nodes);
assert.deepEqual(app.project.settings, before.settings);
assert.deepEqual(app.route.segments, routeCircuit(before).segments);
app.connect({ node: source.id, pin: 'Q', output: true }, { node: sink.id, pin: 'A', output: false });
assert.equal(app.project.wires.length, before.wires.length + 1);
assert.deepEqual(app.route.failures, []);
assert.equal(app.engine.input(sink.id, 'A'), 0);
app.engine.setInput(source.id, 1);
assert.equal(app.engine.input(sink.id, 'A'), 1);
app.view = { x: -9500, y: -7500 };
app.addVisible('DFF');
assert.ok(app.project.nodes.at(-1).x < -9000 && app.project.nodes.at(-1).y < -7000);

const wire = app.project.wires.at(-1);
wire.path = [{ x: -1800, y: -840, waypoint: true }, { x: 2640, y: -840 }];
app.project.notes = [{ id: 'note1', text: '확장 영역', ...noteAt(-2400, -1440) }];
const restored = validateProject(JSON.parse(JSON.stringify(app.project)));
assert.deepEqual(restored.nodes, app.project.nodes);
const connections = project => project.wires.map(({ from, to, path }) => ({ from, to, path }));
assert.deepEqual(connections(restored), connections(app.project));
assert.deepEqual(restored.notes, app.project.notes);
assert.deepEqual(routeCircuit(restored).failures, []);
assert.match(schematicSVG(restored), /확장 영역/);

for (const [x, y] of [[WORLD.left, WORLD.top], [WORLD.right, WORLD.bottom]]) {
    const node = placeAtPointer(makeNode('SPLIT', 0, 0, 'split'), { x, y });
    node.config.width = 16;
    placeAtPointer(node, { x, y });
    const project = emptyProject();
    project.nodes.push(node);
    assert.ok(node.x >= WORLD.left && node.x + 120 <= WORLD.right && node.y >= WORLD.top && node.y + height(node) <= WORLD.bottom);
    assert.equal(validateProject(project).nodes[0].x, node.x);
}
console.log('Workspace checks passed: zoom, library pointer drops on both sides, keyboard addition, long wiring, simulation, bounds, JSON and SVG.');
