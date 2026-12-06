/**
 * Student self-view page behind [data-ftk-self-view]
 * (Addon\Self_View_Page_Handler) — see docs/DESIGN.md §8/§10 Phase 2.
 */
(function () {
    'use strict';

    document.addEventListener('DOMContentLoaded', function () {
        var root = document.querySelector('[data-ftk-self-view]');
        if (!root) {
            return;
        }

        var config = JSON.parse(root.getAttribute('data-config') || '{}');
        var summaryEl = root.querySelector('[data-field="summary"]');
        var state = root.querySelector('[data-field="observation-state"]');
        const participationAssets=document.querySelector('[data-ftk-participation-assets]');
        if(participationAssets){
            const section=document.createElement('section');section.className='ojp-workspace__section';root.querySelector('header').after(section);
            const heading=document.createElement('h2');heading.textContent='배정된 평가 활동';section.append(heading);
            const list=document.createElement('div'),message=document.createElement('p');message.setAttribute('role','status');section.append(list,message);
            const working=new Map();let busy=false;
            async function assessmentRequest(path,body){
                const response=await fetch(config.restUrl+path,{method:body?'POST':'GET',credentials:'same-origin',headers:{'X-WP-Nonce':config.nonce,'Content-Type':'application/json'},...(body?{body:JSON.stringify(body)}:{})});
                const data=await response.json();if(!response.ok)throw new Error(data.message||'평가 참여 연결을 확인하세요.');return data;
            }
            async function loadAssessments(){
                const data=await assessmentRequest('/assessment-activities');list.replaceChildren();
                for(const activity of data.activities){
                    const row=document.createElement('div');row.className='ojp-workspace__actions';
                    const title=document.createElement('strong');title.textContent=activity.title;row.append(title);
                    const button=document.createElement('button');button.type='button';button.className='ojp-button';button.textContent=activity.status==='not_started'?'평가 활동 시작':activity.status==='finished'?'평가 활동 완료':'평가 활동 이어 하기';button.disabled=activity.status==='finished';row.append(button);
                    button.addEventListener('click',async()=>{
                        if(busy)return;busy=true;button.disabled=true;
                        try{
                            const options=activity.status==='not_started'&&window.OJP?.participation?.preflight?await window.OJP.participation.preflight(activity.scope):{fullscreenSupported:Boolean(document.fullscreenEnabled),fullscreenReady:Boolean(document.fullscreenElement)};
                            const result=await assessmentRequest('/assessment-activities/'+activity.id+'/'+(activity.status==='not_started'?'start':'resume'),{participation:options});working.set(activity.id,result.working);
                            document.dispatchEvent(new Event('ojp:participation:changed'));message.textContent='평가 활동을 진행 중입니다. 일반 집중도 관찰 기록과 별도의 참여 규칙이 적용됩니다.';
                            let finish=row.querySelector('[data-finish-assessment]');if(!finish){finish=document.createElement('button');finish.type='button';finish.className='ojp-button';finish.textContent='평가 활동 마치기';finish.dataset.finishAssessment='';row.append(finish);
                                finish.addEventListener('click',async()=>{
                                    if(busy)return;const confirmed=await window.OJP?.confirm?.('이 평가 활동을 마칠까요? 일반 관찰 기록과 점수는 바꾸지 않습니다.');if(!confirmed)return;busy=true;
                                    try{await assessmentRequest('/assessment-activities/'+activity.id+'/end',{generation:working.get(activity.id).generation});document.dispatchEvent(new Event('ojp:participation:changed'));await loadAssessments();message.textContent='평가 활동을 마쳤습니다.';}catch(error){message.textContent=error.message;}finally{busy=false;}
                                });}
                        }catch(error){message.textContent=error.message;}finally{busy=false;button.disabled=false;}
                    });list.append(row);
                }
                if(!data.activities.length){const p=document.createElement('p');p.textContent='현재 시작할 평가 활동이 없습니다. 일반 관찰은 원래 방식으로 기록됩니다.';list.append(p);}
            }
            loadAssessments().catch(error=>{message.textContent=error.message;});
        }

        function emptyState(title, message) {
            state.textContent = title;
            summaryEl.innerHTML = '<div class="ojp-empty-state"><div><strong></strong><p></p></div></div>';
            summaryEl.querySelector('strong').textContent = title;
            summaryEl.querySelector('p').textContent = message;
        }

        function renderChecks(data) {
            if (!data) { return; }
            var section = document.createElement('section');
            section.className = 'ftk-checks-panel';
            var heading = document.createElement('h2');
            heading.textContent = '자동 학습 확인 · 최근 24시간';
            section.appendChild(heading);
            var detail = document.createElement('p');
            if (data.available === false) {
                detail.textContent = '학습 확인 기록을 불러오지 못했습니다.';
            } else {
                var counts = data.counts || {};
                var labels = {correct: '정답 확인', incorrect: '오답', unknown: '모름', skipped: '건너뛰기', unanswered: '무응답', pending: '응답 대기', invalidated: '취소'};
                detail.textContent = Object.keys(labels).map(function (key) { return labels[key] + ' ' + Number(counts[key] || 0) + '건'; }).join(' · ');
            }
            section.appendChild(detail);
            var note = document.createElement('p');
            note.className = 'ojp-muted';
            note.textContent = '문항별 응답 기록이며 집중 점수와 별개입니다. 오답·모름·무응답을 미집중으로 판단하지 않습니다.';
            section.appendChild(note);
            summaryEl.appendChild(section);
        }

        fetch(config.restUrl + '/me/summary', {
            headers: { 'X-WP-Nonce': config.nonce },
            credentials: 'same-origin',
        })
            .then(function (response) {
                if (!response.ok) { throw new Error('요약을 불러오지 못했습니다.'); }
                return response.json();
            })
            .then(function (data) {
                if (!data.hasActivity) {
                    emptyState('아직 기록된 활동이 없습니다', '선생님이 연 활동 시간에 학습 페이지를 이용하면 여기에 참여 기록이 표시됩니다.');
                    renderChecks(data.learningChecks);
                    return;
                }

                summaryEl.innerHTML = '<article class="ftk-observation-summary"><header><h2></h2></header>'
                    + '<dl class="ftk-self-metrics"><div><dt>화면 활성률</dt><dd data-f="focus"></dd></div>'
                    + '<div><dt>이탈 횟수</dt><dd data-f="blur"></dd></div>'
                    + '<div><dt>평균 복귀시간</dt><dd data-f="recovery"></dd></div>'
                    + '<div><dt>입력·제출 활동률</dt><dd data-f="activity"></dd></div></dl>'
                    + '<footer><p class="ftk-self-total">참여 지표 <strong data-f="total"></strong></p>'
                    + '<p data-f="status" class="ojp-muted"></p></footer></article>';

                var available = data.dataStatus !== 'no_data' && data.dataStatus !== 'unavailable';
                var scoreAvailable = available && data.dataStatus !== 'incomplete' && !data.hasDeliveryGaps && !data.hasObservationGaps
                    && data.scoreEligible !== false && typeof data.scoreTotal === 'number';
                summaryEl.querySelector('h2').textContent = data.activityName;
                state.textContent = ({provisional:'관찰 진행 중',complete:'관찰 종료',incomplete:'일부 기록 누락',archived:'보관됨',no_data:'관측 자료 없음',unavailable:'조회 불가'})[data.dataStatus] || '';
                summaryEl.querySelector('[data-f="focus"]').textContent = available ? Number(data.focusRatio).toFixed(1) + '%' : '—';
                summaryEl.querySelector('[data-f="blur"]').textContent = available ? data.blurCount + '회' : '—';
                summaryEl.querySelector('[data-f="recovery"]').textContent = available ? Number(data.avgRecoverySeconds).toFixed(1) + '초' : '—';
                summaryEl.querySelector('[data-f="activity"]').textContent = available && data.activityEligible === false ? '미평가'
                    : (available && typeof data.activityWindowRatio === 'number' ? Number(data.activityWindowRatio).toFixed(1) + '%' : '—');
                summaryEl.querySelector('[data-f="total"]').textContent = available && data.scoreEligible === false ? '미평가' : (scoreAvailable ? Number(data.scoreTotal).toFixed(1) : '—');
                var label = ({ provisional: '진행 중인 지표입니다.', complete: '활동 종료 후 계산한 지표입니다.', incomplete: '기록 일부가 누락되어 지표를 확정할 수 없습니다.',
                    archived: '보관 기간이 끝나 최종 집계만 남아 있습니다.', no_data: '관측 자료가 없습니다. 미참여로 단정할 수 없습니다.', unavailable: '원시 기록이 없어 지표를 계산할 수 없습니다.' })[data.dataStatus] || '';
                summaryEl.querySelector('[data-f="status"]').textContent = label
                    + (available && data.activityEligible === false ? ' 이 활동의 페이지는 입력·제출 활동률을 평가하지 않습니다.' : '')
                    + (available && data.scoreEligible === false ? ' 설정된 가중치에 평가할 항목이 없어 참여 지표를 산출하지 않습니다.'
                        : (available && data.activityEligible === false ? ' 화면 활성·복귀 기록으로 참여 지표를 계산합니다.' : ''))
                    + ' 페이지 범주 이동만으로 감점하거나 미집중으로 판단하지 않습니다.'
                    + (data.needsReview ? ' 선생님이 수업 맥락과 함께 확인해야 합니다.' : '');
                renderChecks(data.learningChecks);
            })
            .catch(function () {
                emptyState('요약을 불러오지 못했습니다', '잠시 후 화면을 새로 고쳐 주세요.');
            });
    });
})();
