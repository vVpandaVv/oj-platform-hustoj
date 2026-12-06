/*
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Additional permission: see PLATFORM-LINKING-EXCEPTION.txt.
 */
(function (w) {
    'use strict';
    // Identical stateless widget in each standalone add-on package.
    w.OJActivityDesignReviewV1 = function (host, options) {
        function node(tag, text, cls) {
            var n = document.createElement(tag);
            if (text) n.textContent = text;
            if (cls) n.className = cls;
            return n;
        }
        var section = node('section', '', 'ojp-section'), heading = node('h3','활동 설계 AI 검토');
        var submit = node('button','AI 검토 요청','ojp-button ojp-button--primary'), status = node('p'), out = node('div');
        submit.type='button'; status.setAttribute('role','status'); section.dataset.assessmentDesignReview='';
        section.append(heading,node('p','저장한 평가 기준과 활동 안내·공개 예시만 전송합니다. 학생 자료와 비공개 채점 사례는 보내지 않습니다.','ojp-field-help'),submit,status,out);
        host.appendChild(section);
        submit.addEventListener('click',async function () {
            if (submit.disabled) return;
            if (options.dirty && options.dirty()) { status.textContent='변경한 내용을 먼저 저장해 주세요.'; return; }
            submit.disabled=true; out.replaceChildren(); status.textContent='AI 연결을 확인하고 있습니다.';
            try {
                var routing=await options.post({action:'status',revision:options.revision});
                if (!section.isConnected) return;
                status.textContent='평가 기준과 활동 설계를 검토하고 있습니다.';
                var key=Array.from(w.crypto.getRandomValues(new Uint8Array(16)),function(b){return b.toString(16).padStart(2,'0');}).join('');
                var reply=await options.post({action:'generate',revision:options.revision,fingerprint:routing.fingerprint,requestId:key});
                if (!section.isConnected) return;
                reply.items.forEach(function (r) {
                    var entry=node('section'), dl=node('dl'); entry.appendChild(node('h4',r.title+' · '+({aligned:'충족',partial:'부분 충족',missing:'근거 부족'})[r.alignment]));
                    dl.append(node('dt','판단 근거'),node('dd',r.evidence),node('dt','개선 제안'),node('dd',r.suggestion));entry.appendChild(dl);out.appendChild(entry);
                });
                status.textContent=reply.items.length+'개 기준 검토 완료';
            } catch (err) { status.textContent=err.message || 'AI 검토를 완료하지 못했습니다.'; }
            finally { submit.disabled=false; }
        });
    };
})(window);
