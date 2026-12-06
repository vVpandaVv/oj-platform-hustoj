export class TopologySelection {
    constructor() { this.ids = new Set(); }
    replace(ids) { this.ids = new Set(ids); }
    only(id) { this.replace(id ? [id] : []); }
    toggle(id) { if (this.ids.has(id)) this.ids.delete(id); else this.ids.add(id); }
    prune(nodes) { const available = new Set(nodes.map(n => n.id)); this.replace([...this.ids].filter(id => available.has(id))); }
    get size() { return this.ids.size; }
    has(id) { return this.ids.has(id); }
}
export function nodesInRectangle(nodes, a, b) {
    const left = Math.min(a.x, b.x), right = Math.max(a.x, b.x), top = Math.min(a.y, b.y), bottom = Math.max(a.y, b.y);
    return nodes.filter(n => n.x + 52 >= left && n.x - 52 <= right && n.y + 85 >= top && n.y - 46 <= bottom).map(n => n.id);
}
export function moveSelection(nodes, positions, dx, dy) {
    if (!positions.length) return;
    dx = Math.round(Math.max(-Math.min(...positions.map(n => n.x)), Math.min(1400 - Math.max(...positions.map(n => n.x)), dx)));
    dy = Math.round(Math.max(-Math.min(...positions.map(n => n.y)), Math.min(900 - Math.max(...positions.map(n => n.y)), dy)));
    for (const position of positions) { const n = nodes.find(n => n.id === position.id); if (n) { n.x = position.x + dx; n.y = position.y + dy; } }
}
