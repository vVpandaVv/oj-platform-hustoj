// Apply view/editor changes to the worker's latest state, not a stale UI snapshot.
export function applyTopologyEdit(current, requested, baseIds) {
    if (!Array.isArray(requested?.nodes) || !Array.isArray(requested?.links)) throw new Error('구성도 편집 형식을 확인하세요.');
    const nodes = new Map(requested.nodes.map(n => [n.id, n]));
    const lifecycle = baseIds !== undefined;
    if (!lifecycle) baseIds = current.nodes.map(n => n.id);
    if (!Array.isArray(baseIds)) throw new Error('구성도 편집 기준을 확인하세요.');
    const base = new Set(baseIds);
    if (base.size !== baseIds.length || nodes.size !== requested.nodes.length || base.size !== current.nodes.length || current.nodes.some(n => !base.has(n.id)) || !lifecycle && (nodes.size !== base.size || [...base].some(id => !nodes.has(id)))) throw new Error('장비 구성이 바뀌어 이 편집을 적용할 수 없습니다.');
    const next = JSON.parse(JSON.stringify(current));
    const latest = new Map(next.nodes.map(n => [n.id, n]));
    next.nodes = requested.nodes.map(position => { const n = latest.get(position.id); return n ? {...n, x: position.x, y: position.y} : JSON.parse(JSON.stringify(position)); });
    next.links = JSON.parse(JSON.stringify(requested.links));
    return next;
}
