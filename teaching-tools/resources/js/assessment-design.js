(() => {
    'use strict';
    window.HttAssessmentDesign = function (root, tool, request, read, apply, onError) {
        const panel = root.querySelector('[data-assessment-designs]');
        if (!panel) return;
        const title = panel.querySelector('input');
        const select = panel.querySelector('select');
        const download = panel.querySelector('[data-design-download]');
        const save = panel.querySelector('[data-design-save]');
        let designs = [];
        const participation = root.querySelector('[data-participation-assessment]');
        const participationHost = root.querySelector('[data-htt-participation-settings]');
        function participationSettings(row) {
            if (!participation || !participationHost) return;
            participation.disabled = !row;
            participation.checked = Boolean(row)&&row.data.mode==='live';
            participationHost.hidden = !row;
            participationHost.__ojpParticipationSettings?.destroy();
            participationHost.replaceChildren();
            const assets = document.querySelector('[data-htt-participation-assets]');
            if (row && assets && window.OJP?.participation) {
                const config = JSON.parse(assets.textContent);
                window.OJP.participation.mountSettings(participationHost, {...config,scope:{source:'teaching-tools',assignment:`design:${tool}:${row.ref}`,deployment:'draft'}});
            }
        }
        function openSelected() {
            const row = designs.find(item => item.ref === select.value);
            download.disabled = !row;
            root.dataset.assessmentDesignRef = row ? row.ref : '';
            participationSettings(row);
            if (row) {
                apply(row.data);
                title.value = row.data.title;
            }
        }
        async function load(ref) {
            designs = await request('/assessment-designs/'+tool, 'GET');
            select.replaceChildren(new Option('저장된 평가 선택', ''));
            for (const row of designs) select.add(new Option(row.data.title, row.ref));
            select.value = ref || '';
            openSelected();
        }
        select.addEventListener('change', function(){
            if(participationHost?.__ojpParticipationSettings?.isDirty()){
                select.value=root.dataset.assessmentDesignRef||'';onError('참여 규칙을 먼저 저장한 뒤 다른 평가를 선택하세요.');return;
            }
            openSelected();
        });
        download.addEventListener('click', () => window.OJAssessmentShare?.download('teaching-tools-'+tool, select.value));
        save.addEventListener('click', async () => {
            save.disabled = true;
            try {
                const data = read();
                const name = title.value.trim() || data.question || data.problems?.[0]?.title;
                const result = await request('/assessment-designs/'+tool, 'POST', {...data, title:name});
                await load(result.ref);
            } catch(e) { onError(e.message); }
            finally { save.disabled = false; }
        });
        load(new URLSearchParams(location.search).get('design')).catch(e => onError(e.message));
    };
})();
