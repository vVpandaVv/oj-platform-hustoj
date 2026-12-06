(() => {
    'use strict';
    const {endpoint, nonce} = document.currentScript.dataset;
    let notice;
    function message(text, error) {
        if (!notice) {
            notice = document.createElement('p');
            notice.setAttribute('role', 'status');
        }
        const target = document.activeElement;
        if (!notice.isConnected) {
            if (target && (target.tagName === 'BUTTON' || target.tagName === 'A')) target.after(notice);
            else (document.querySelector('main') || document.body).prepend(notice);
        }
        notice.className = error ? 'ojp-notice ojp-notice-error' : 'ojp-notice';
        notice.textContent = text;
    }

    async function request(form, retry) {
        form.set('action', 'oj_assessment_share_v2');
        form.set('nonce', nonce);
        let response;
        try {
            response = await fetch(endpoint, {method:'POST', credentials:'same-origin', body:form});
        } catch (error) {
            if (retry) return request(form, false);
            throw new Error('서버에 연결하지 못했습니다. 연결 상태를 확인해 주세요.');
        }
        if (!response.ok || response.headers.get('content-type')?.includes('application/json')) {
            const json = await response.json().catch(() => null);
            if (response.ok && json?.success) return json.data;
            throw new Error(json?.data?.message || '평가 파일 처리에 실패했습니다. 교사 화면을 다시 열어 주세요.');
        }
        return response;
    }

    async function download(kind, ref) {
        const form = new FormData();
        form.set('kind', kind);
        form.set('ref', ref);
        form.set('operation', 'export');
        try {
            const response = await request(form, false);
            if (!(response instanceof Response) || !response.headers.get('content-type')?.includes('application/zip')) {
                throw new Error('내려받을 평가 파일이 없습니다.');
            }
            const link = document.createElement('a');
            const name = response.headers.get('content-disposition')?.match(/filename\*=UTF-8''([^;]+)/i);
            link.download = name ? decodeURIComponent(name[1]) : '평가.ojeval.zip';
            link.href = URL.createObjectURL(await response.blob());
            document.body.append(link);
            link.click();
            link.remove();
            setTimeout(() => URL.revokeObjectURL(link.href), 60000);
            message('평가 파일을 내려받았습니다.');
        } catch (error) { message(error.message, true); }
    }

    const pendingUploads = new Map();
    async function uploadReceipt(file, kind) {
        let fingerprint = JSON.stringify([file.name,file.size,file.lastModified]);
        if (crypto.subtle) {
            const digest = await crypto.subtle.digest('SHA-256',await file.arrayBuffer());
            fingerprint = Array.from(new Uint8Array(digest), byte => byte.toString(16).padStart(2,'0')).join('');
        }
        const key = 'oj_assessment_pending:' + kind + ':' + fingerprint;
        let entry = pendingUploads.get(key);
        try { entry = JSON.parse(sessionStorage.getItem(key)) || entry; } catch {}
        if (!entry || entry.expires <= Date.now()) {
            const id = typeof crypto.randomUUID === 'function' ? crypto.randomUUID() :
                Array.from(crypto.getRandomValues(new Uint8Array(18)), byte => byte.toString(16).padStart(2,'0')).join('');
            entry = {id,expires:Date.now()+2*24*60*60*1000};
            pendingUploads.set(key,entry);
            try { sessionStorage.setItem(key,JSON.stringify(entry)); } catch {}
        }
        return {id:entry.id, completed() {
            pendingUploads.delete(key);
            try { sessionStorage.removeItem(key); } catch {}
        }};
    }

    function upload(kind) {
        const input = document.createElement('input');
        input.type = 'file';
        input.accept = '.ojeval.zip,.zip';
        input.addEventListener('change', async () => {
            const file = input.files[0];
            if (!file) return;
            const form = new FormData();
            form.set('kind', kind);
            form.set('operation', 'import');
            form.set('assessment', file);
            message('평가 파일을 확인하고 있습니다.');
            try {
                const receipt = await uploadReceipt(file,kind);
                form.set('request_id',receipt.id);
                const result = await request(form, true);
                const target = new URL(result.url, location.href);
                if (target.origin !== location.origin) throw new Error('평가 목록 주소를 확인할 수 없습니다.');
                receipt.completed();
                try { sessionStorage.setItem('oj_assessment_import_location',target.pathname+target.search); } catch {}
                location.assign(target.href);
            } catch (error) { message(error.message, true); }
        }, {once:true});
        input.click();
    }

    function showImported() {
        try {
            const key = 'oj_assessment_import_location';
            if (sessionStorage.getItem(key) !== location.pathname+location.search) return;
            sessionStorage.removeItem(key);
            message('평가를 새 사본으로 가져왔습니다.');
        } catch {}
    }
    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', showImported, {once:true});
    else showImported();
    window.OJAssessmentShare = Object.freeze({upload, download});
    document.addEventListener('click', event => {
        const button = event.target.closest?.('[data-oj-share-kind]');
        if (!button) return;
        event.preventDefault();
        const {ojShareKind:kind, ojShareRef:ref} = button.dataset;
        if (ref !== undefined) download(kind, ref);
        else upload(kind);
    });
})();
