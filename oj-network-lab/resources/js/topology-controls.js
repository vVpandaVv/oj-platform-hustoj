import {TopologyView, MIN_ZOOM, MAX_ZOOM} from './topology-view.js?ver=2.0.0-rc.5';

export function createTopologyControls(root, {cancelGesture, error}) {
    const $ = s => root.querySelector(s), map = $('[data-map]'), panel = $('.nl-map-panel'), area = $('.nl-map-scroll');
    const view = new TopologyView(); let nodes = [], autoFit = true, enabled = false, fallback = false, oldOverflow = '', oldOverflowPriority = '', pinch = null, blockedTouch = false;
    const touches = new Map();
    const bar = document.createElement('div'); bar.className = 'nl-map-controls';
    bar.innerHTML = '<div class="nl-map-history" role="group" aria-label="구성도 편집 이력"><button class="ojp-button" type="button" data-topology-undo title="실행 취소 (Ctrl/⌘+Z)" aria-label="구성도 실행 취소">↶</button><button class="ojp-button" type="button" data-topology-redo title="다시 실행 (Ctrl/⌘+Shift+Z 또는 Ctrl+Y)" aria-label="구성도 다시 실행">↷</button></div><div class="nl-map-view" role="group" aria-label="구성도 보기"><button class="ojp-button" type="button" data-zoom="out" title="축소 (-)" aria-label="구성도 축소">−</button><button class="ojp-button" type="button" data-zoom="reset" title="실제 크기 (0)" aria-label="구성도 배율 100%" data-zoom-label>100%</button><button class="ojp-button" type="button" data-zoom="in" title="확대 (+), Ctrl/⌘+휠 또는 두 손가락 확대" aria-label="구성도 확대">＋</button><button class="ojp-button" type="button" data-zoom="fit" title="모든 장비를 화면에 맞춤">맞춤</button><button class="ojp-button" type="button" data-map-fullscreen aria-pressed="false" title="구성도 전체 화면" aria-label="구성도 전체 화면">⛶</button></div>';
    panel.querySelector('.nl-section-title').after(bar);
    function draw() {
        map.setAttribute('viewBox', view.box); $('[data-zoom-label]').textContent = `${Math.round(view.zoom * 100)}%`;
        $('[data-zoom="out"]').disabled = !enabled || view.zoom <= MIN_ZOOM + 1e-9; $('[data-zoom="in"]').disabled = !enabled || view.zoom >= MAX_ZOOM - 1e-9;
    }
    function resize() { view.resize(area.clientWidth, area.clientHeight); if (autoFit) view.fit(nodes); draw(); }
    function fit() { autoFit = true; view.fit(nodes); draw(); }
    function zoom(kind, pixel) { cancelGesture(); autoFit = false; if (kind === 'fit') { fit(); return; } view.scale(kind === 'in' ? 1.25 : kind === 'out' ? 0.8 : 1 / view.zoom, pixel); draw(); }
    const local = event => { const rect = map.getBoundingClientRect(); return {x: event.clientX - rect.left, y: event.clientY - rect.top}; };
    function fullState() { const active = document.fullscreenElement === root || fallback; root.classList.toggle('is-map-fullscreen', active); const b = $('[data-map-fullscreen]'); b.setAttribute('aria-pressed', String(active)); b.setAttribute('aria-label', active ? '전체 화면 닫기' : '구성도 전체 화면'); b.title = active ? '전체 화면 닫기 (Esc)' : '구성도 전체 화면'; b.textContent = active ? '⛶ 닫기' : '⛶'; requestAnimationFrame(resize); }
    function closeFallback() { if (!fallback) return; fallback = false; document.documentElement.style.setProperty('overflow', oldOverflow, oldOverflowPriority); fullState(); $('[data-map-fullscreen]').focus({preventScroll: true}); }
    async function fullscreen() {
        cancelGesture();
        if (fallback) { closeFallback(); return; }
        if (document.fullscreenElement === root) { await document.exitFullscreen(); fullState(); return; }
        try { if (!root.requestFullscreen || !document.fullscreenEnabled) throw new Error('no fullscreen'); await root.requestFullscreen(); }
        catch { oldOverflow = document.documentElement.style.getPropertyValue('overflow'); oldOverflowPriority = document.documentElement.style.getPropertyPriority('overflow'); document.documentElement.style.setProperty('overflow', 'hidden'); fallback = true; }
        fullState();
    }
    root.addEventListener('click', event => { const z = event.target.closest('[data-zoom]'); if (z) zoom(z.dataset.zoom); else if (event.target.closest('[data-map-fullscreen]')) fullscreen().catch(e => error(e.message)); });
    map.addEventListener('wheel', event => { if (!enabled || !(event.ctrlKey || event.metaKey) || !event.deltaY) return; event.preventDefault(); cancelGesture(); autoFit = false; view.scale(Math.exp(-Math.max(-200, Math.min(200, event.deltaY)) * 0.005), local(event)); draw(); }, {passive: false});
    document.addEventListener('fullscreenchange', fullState);
    document.addEventListener('keydown', event => { if (event.key === 'Escape' && !root.querySelector('dialog[open]')) { if (fallback) { closeFallback(); event.preventDefault(); } else if (document.fullscreenElement === root) { event.preventDefault(); document.exitFullscreen().then(fullState).catch(e => error(e.message)); } } });
    new ResizeObserver(resize).observe(area);
    function pointerDown(event) {
        if (event.pointerType !== 'touch') return false;
        touches.set(event.pointerId, local(event));
        if (touches.size >= 2) {
            cancelGesture(); autoFit = false; const [a, b] = [...touches.values()]; const center = {x: (a.x + b.x) / 2, y: (a.y + b.y) / 2};
            pinch = {distance: Math.max(1, Math.hypot(a.x - b.x, a.y - b.y)), zoom: view.zoom, world: view.world(center.x, center.y)}; blockedTouch = true; map.setPointerCapture(event.pointerId); return true;
        }
        return blockedTouch;
    }
    function pointerMove(event) {
        if (event.pointerType !== 'touch' || !touches.has(event.pointerId)) return false;
        touches.set(event.pointerId, local(event));
        if (pinch && touches.size >= 2) { const [a, b] = [...touches.values()]; view.at(pinch.zoom * Math.hypot(a.x - b.x, a.y - b.y) / pinch.distance, pinch.world, {x: (a.x + b.x) / 2, y: (a.y + b.y) / 2}); draw(); }
        return blockedTouch;
    }
    function pointerEnd(event) { const consumed = event.pointerType === 'touch' && blockedTouch; touches.delete(event.pointerId); if (touches.size < 2) pinch = null; if (!touches.size) blockedTouch = false; return consumed; }
    return {
        update(next, reset = false) { nodes = next; if (reset) { autoFit = true; touches.clear(); pinch = null; blockedTouch = false; } if (autoFit) view.fit(nodes); draw(); },
        sync(ready) { enabled = ready; draw(); }, freeze() { autoFit = false; }, pan(dx, dy) { autoFit = false; view.pan(dx, dy); draw(); }, pointerDown, pointerMove, pointerEnd,
        keyboard(event) { if (!enabled || event.ctrlKey || event.metaKey || event.altKey || !['+', '=', '-', '0'].includes(event.key)) return false; event.preventDefault(); zoom(event.key === '-' ? 'out' : event.key === '0' ? 'reset' : 'in'); return true; },
        async exitFullscreen() { if (fallback) closeFallback(); else if (document.fullscreenElement === root) { await document.exitFullscreen(); fullState(); } },
        get isFullscreen() { return fallback || document.fullscreenElement === root; }
    };
}
