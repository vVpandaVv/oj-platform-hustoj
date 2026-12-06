(function () {
    'use strict';
    function mount() {
        document.querySelectorAll('form[data-ojp-quiz-participation]').forEach(form => {
            if (form.dataset.ojpQuizMounted) return;
            form.dataset.ojpQuizMounted = 'true';
            let pending = false;
            form.addEventListener('submit', async event => {
                if (form.dataset.ojpQuizReady === 'true') return;
                event.preventDefault();
                if (pending) return;
                pending = true;
                const submitter = event.submitter;
                let message = form.querySelector('[data-ojp-quiz-participation-error]');
                try {
                    const scope = JSON.parse(form.dataset.ojpQuizParticipation);
                    if (!window.OJP?.participation?.preflight) throw new Error('응시 시작 도구를 불러오지 못했습니다. 새로고침해 주세요.');
                    const ready = await window.OJP.participation.preflight(scope);
                    for (const [name, value] of Object.entries({ _ojp_fullscreen_supported: ready.fullscreenSupported, _ojp_fullscreen_ready: ready.fullscreenReady })) {
                        let field = form.elements.namedItem(name);
                        if (!field) { field = document.createElement('input'); field.type = 'hidden'; field.name = name; form.append(field); }
                        field.value = value ? '1' : '0';
                    }
                    form.dataset.ojpQuizReady = 'true';
                    if (message) message.remove();
                    form.requestSubmit(submitter || undefined);
                } catch (error) {
                    if (!message) { message = document.createElement('p'); message.className = 'ojp-notice ojp-notice--error'; message.setAttribute('role', 'alert'); message.dataset.ojpQuizParticipationError = 'true'; form.append(message); }
                    message.textContent = error.message;
                } finally { pending = false; }
            });
        });
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', mount, { once: true }); else mount();
}());
