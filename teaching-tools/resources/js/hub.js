(() => {
    const input = document.querySelector('[data-htt-tool-search]');
    if (!input) return;
    const hub = input.closest('.htt-console-hub');
    const tiles = [...hub.querySelectorAll('.htt-app-grid > li')];
    input.addEventListener('input', () => {
        const term = input.value.trim().toLocaleLowerCase();
        let count = 0;
        for (const tile of tiles) {
            tile.hidden = !tile.textContent.toLocaleLowerCase().includes(term);
            if (!tile.hidden) count++;
        }
        hub.querySelector('[data-htt-tool-count]').textContent = count ? count + '개' : '검색 결과 없음';
    });
})();
