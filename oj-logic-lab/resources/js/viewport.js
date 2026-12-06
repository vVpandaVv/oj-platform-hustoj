import { GRID, WORLD, height, canPlace } from './model.js?v=1.0.4';

export function constrainView(view, width, height) {
    const origin = (start, size, min, max) => size >= max - min
        ? (min + max - size) / 2
        : Math.max(min, Math.min(max - size, start));
    return { x: origin(view.x, width, WORLD.left, WORLD.right), y: origin(view.y, height, WORLD.top, WORLD.bottom) };
}

export function placeAtPointer(node, pointer) {
    const snap = value => Math.round(value / GRID) * GRID;
    node.x = Math.max(WORLD.left + 36, Math.min(WORLD.right - 156, snap(pointer.x - 60)));
    node.y = Math.max(WORLD.top + 36, Math.min(WORLD.bottom - height(node) - 36, snap(pointer.y - height(node) / 2)));
    return node;
}

export function findVisiblePosition(node, nodes, view, width, heightAvailable) {
    const gridCeil = value => Math.ceil(value / GRID) * GRID;
    const left = gridCeil(Math.max(WORLD.left + 36, view.x + GRID));
    const top = gridCeil(Math.max(WORLD.top + 36, view.y + GRID));
    const right = Math.min(WORLD.right - 36, view.x + width) - 120;
    const bottom = Math.min(WORLD.bottom - 36, view.y + heightAvailable) - height(node);
    for (let y = top; y <= bottom; y += GRID) {
        for (let x = left; x <= right; x += GRID) {
            node.x = x;
            node.y = y;
            if (canPlace(nodes, node)) return node;
        }
    }
    return null;
}
