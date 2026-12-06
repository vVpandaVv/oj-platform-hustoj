const copy = value => JSON.parse(JSON.stringify(value));
const same = (a, b) => JSON.stringify(a ?? null) === JSON.stringify(b ?? null);
const cost = value => new TextEncoder().encode(JSON.stringify(value)).length;

// Existing devices use coordinate deltas. Lifecycle edits retain complete device settings.
export class TopologyHistory {
    constructor(limit = 50, byteLimit = 4 * 1024 * 1024) { this.limit = limit; this.byteLimit = byteLimit; this.clear(); }
    clear() { this.entries = []; this.cursor = 0; this.bytes = 0; }
    get canUndo() { return this.cursor > 0; }
    get canRedo() { return this.cursor < this.entries.length; }
    trim() {
        while (this.entries.length && (this.entries.length > this.limit || this.bytes > this.byteLimit)) {
            const i = this.cursor ? 0 : this.entries.length - 1;
            this.bytes -= cost(this.entries[i]); this.entries.splice(i, 1); if (i === 0 && this.cursor) this.cursor--;
        }
    }
    record(before, after) {
        const oldNodes = new Map(before.nodes.map(n => [n.id, n])), newNodes = new Map(after.nodes.map(n => [n.id, n]));
        const nodeIds = new Set([...oldNodes.keys(), ...newNodes.keys()]);
        const nodes = [...nodeIds].flatMap(id => oldNodes.has(id) === newNodes.has(id) ? [] : [{id, before: oldNodes.get(id) || null, after: newNodes.get(id) || null, beforeIndex: before.nodes.findIndex(n => n.id === id), afterIndex: after.nodes.findIndex(n => n.id === id)}]);
        const moves = after.nodes.flatMap(n => { const old = oldNodes.get(n.id); return !old || old.x === n.x && old.y === n.y ? [] : [{id: n.id, before: {x: old.x, y: old.y}, after: {x: n.x, y: n.y}}]; });
        const ids = new Set([...before.links, ...after.links].map(l => l.id));
        const links = [...ids].flatMap(id => { const old = before.links.find(l => l.id === id), next = after.links.find(l => l.id === id); return same(old, next) ? [] : [{id, before: old || null, after: next || null, beforeIndex: before.links.findIndex(l => l.id === id), afterIndex: after.links.findIndex(l => l.id === id)}]; });
        if (!nodes.length && !moves.length && !links.length) return;
        for (const entry of this.entries.splice(this.cursor)) this.bytes -= cost(entry);
        const entry = copy({nodes, moves, links}); this.entries.push(entry); this.bytes += cost(entry); this.cursor = this.entries.length; this.trim();
    }
    entry(direction) { return direction === 'undo' ? this.entries[this.cursor - 1] : direction === 'redo' ? this.entries[this.cursor] : null; }
    targets(direction) { const entry = this.entry(direction), to = direction === 'undo' ? 'before' : 'after'; return entry ? [...new Set([...entry.moves.map(m => m.id), ...entry.nodes.filter(n => n[to]).map(n => n.id)])] : []; }
    prepare(project, direction) {
        if (!['undo', 'redo'].includes(direction)) throw new Error('지원하지 않는 편집 이력입니다.');
        const entry = this.entry(direction); if (!entry) return null;
        const from = direction === 'undo' ? 'after' : 'before', to = direction === 'undo' ? 'before' : 'after', next = copy(project);
        for (const node of entry.nodes) {
            const current = next.nodes.find(n => n.id === node.id);
            if (node[from] ? !current : !!current) throw new Error('장비 구성이 바뀌어 이 편집을 복원할 수 없습니다.');
            if (node[from]) next.nodes = next.nodes.filter(n => n.id !== node.id);
        }
        for (const node of entry.nodes.filter(n => n[to]).sort((a, b) => a[to + 'Index'] - b[to + 'Index'])) next.nodes.splice(Math.max(0, node[to + 'Index']), 0, copy(node[to]));
        for (const move of entry.moves) { const node = next.nodes.find(n => n.id === move.id); if (!node || !same({x: node.x, y: node.y}, move[from])) throw new Error('구성도가 바뀌어 이 편집을 복원할 수 없습니다.'); Object.assign(node, move[to]); }
        for (const link of entry.links) { const current = next.links.find(l => l.id === link.id) || null; if (!same(current, link[from])) throw new Error('케이블이 바뀌어 이 편집을 복원할 수 없습니다.'); next.links = next.links.filter(l => l.id !== link.id); }
        for (const link of entry.links.filter(l => l[to]).sort((a, b) => a[to + 'Index'] - b[to + 'Index'])) next.links.splice(Math.max(0, link[to + 'Index']), 0, copy(link[to]));
        return next;
    }
    accept(direction, before, after) {
        const entry = this.entry(direction); if (!entry) return;
        const from = direction === 'undo' ? 'after' : 'before';
        if (before && after) {
            this.bytes -= cost(entry);
            for (const node of entry.nodes) { const latest = before.nodes.find(n => n.id === node.id); if (latest && !after.nodes.some(n => n.id === node.id)) node[from] = copy(latest); }
            this.bytes += cost(entry);
        }
        this.cursor += direction === 'undo' ? -1 : 1; this.trim();
    }
}
