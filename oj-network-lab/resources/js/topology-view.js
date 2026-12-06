export const MIN_ZOOM = 0.1, MAX_ZOOM = 4;
export class TopologyView {
    constructor() { this.width = 1; this.height = 1; this.x = 0; this.y = 0; this.zoom = 1; }
    resize(width, height) { const center = this.world(this.width / 2, this.height / 2); this.width = Math.max(1, width); this.height = Math.max(1, height); this.at(this.zoom, center, {x: this.width / 2, y: this.height / 2}); }
    world(x, y) { return {x: this.x + x / this.zoom, y: this.y + y / this.zoom}; }
    at(zoom, world, pixel) { this.zoom = Math.max(MIN_ZOOM, Math.min(MAX_ZOOM, zoom)); this.x = world.x - pixel.x / this.zoom; this.y = world.y - pixel.y / this.zoom; }
    scale(factor, pixel = {x: this.width / 2, y: this.height / 2}) { this.at(this.zoom * factor, this.world(pixel.x, pixel.y), pixel); }
    pan(dx, dy) { this.x -= dx / this.zoom; this.y -= dy / this.zoom; }
    fit(nodes) {
        const left = nodes.length ? Math.min(...nodes.map(n => n.x - 85)) : -85, right = nodes.length ? Math.max(...nodes.map(n => n.x + 85)) : 1085;
        const top = nodes.length ? Math.min(...nodes.map(n => n.y - 70)) : -65, bottom = nodes.length ? Math.max(...nodes.map(n => n.y + 115)) : 525;
        const width = Math.max(260, right - left), height = Math.max(220, bottom - top);
        this.at(Math.min(this.width / width, this.height / height), {x: (left + right) / 2, y: (top + bottom) / 2}, {x: this.width / 2, y: this.height / 2});
    }
    get box() { return `${this.x} ${this.y} ${this.width / this.zoom} ${this.height / this.zoom}`; }
}
