import {validateProject} from './model.js';

export function bindTeacherDesign(button, currentProject, reportError) {
    if (!button) return;
    button.addEventListener('click', async () => {
        button.disabled = true;
        try {
            const project = validateProject(structuredClone(currentProject()));
            if (project.exercise) {
                project.exercise.attempts = 0;
                project.exercise.solved = false;
            }
            const form = new FormData();
            form.set('action', 'oj_logic_save_design');
            form.set('nonce', button.dataset.nonce);
            form.set('project', JSON.stringify(project));
            const response = await fetch(button.dataset.endpoint, {method:'POST', body:form, credentials:'same-origin'});
            const result = await response.json();
            if (!result.success) throw new Error(result.data?.message || '회로 설계를 저장하지 못했습니다.');
            window.location.assign(result.data.url);
        } catch (error) {
            reportError(error);
        } finally {
            button.disabled = false;
        }
    });
}

