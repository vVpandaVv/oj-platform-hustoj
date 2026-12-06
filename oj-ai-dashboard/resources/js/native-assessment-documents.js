(() => {
  'use strict';
  const labels = { feedback: '피드백', note: '특기사항', report: '보고서' };
  const localDrafts = new Map();
  const e = value => String(value ?? '').replace(/[&<>"']/g, x => ({ '&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;' }[x]));
  const button = (action, label, primary = false, disabled = false) => `<button type="button" data-native-document-action="${action}" class="ojp-button ${primary ? 'ojp-button--primary oj-ai-submission-review__primary' : 'oj-ai-submission-review__secondary'}" ${disabled ? 'disabled' : ''}>${label}</button>`;
  const ask = async (title, message) => window.OJP?.confirm ? window.OJP.confirm({ title, message, confirmLabel: '계속' }) : window.confirm(message);
  const same = (a, b) => JSON.stringify(a) === JSON.stringify(b);
  const scalar = value => {
    if (value === null || value === undefined) return '미작성';
    if (typeof value !== 'object') return String(value);
    if (Array.isArray(value)) return value.map(scalar).join(' · ');
    return Object.entries(value).filter(([key]) => ['text','value','label','selected','filename','original_name','rows','cells'].includes(key)).map(([,x]) => scalar(x)).join(' · ') || '첨부 자료 · 원본 활동지에서 확인';
  };
  const submissionHtml = report => report?.includeSubmission && report.submissionSnapshot
    ? `<section class="oj-ai-native-report__submission"><h3>학생 제출물</h3>${(report.submissionSnapshot.payload?.responses || []).map((r,i) => `<article><h4>${e(r.label || `문항 ${i+1}`)}</h4><p>${e(scalar(r.answer)).replace(/\n/g,'<br>')}</p></article>`).join('')}</section>` : '';

  function mount(host, config) {
    const { context, request, roster, actorId, canReview, canNote, canReport, canPublish, publicationOnly = false } = config;
    const allowed = Object.keys(labels).filter(kind => ({ feedback:canReview, note:canNote, report:canReport })[kind]);
    let editVersion=0,inFlightEdit=0,bulkDialog=null;
    let view = null, kind = allowed.includes('report') ? 'report' : allowed[0], busy = false, error = '', dirty = false, plan = null, stop = false;
    const key = `oj-ai-native-document:${actorId}:${context.assignment}:${context.student}`;
    let options = { include:[], includeSubmission:false }, body = '';
    const pending = new Map();
    let activeRequests=0;
    const lockedControls=new Map();
    const lockCurrentControls=()=>{
      host.querySelectorAll('button,input,select,textarea').forEach(control=>{
        if(!lockedControls.has(control))lockedControls.set(control,control.disabled);
        control.disabled=true;
      });
    };
    const beginRequest=()=>{activeRequests++;lockCurrentControls();host.setAttribute('aria-busy','true');};
    const endRequest=()=>{
      if(--activeRequests>0)return;
      lockedControls.forEach((disabled,control)=>{if(control.isConnected)control.disabled=disabled;});
      lockedControls.clear();host.removeAttribute('aria-busy');
    };
    const command = async data => {
      const intent = JSON.stringify(data);
      if (!pending.has(intent)) pending.set(intent, { ...data, commandId:crypto.randomUUID() });
      const value = pending.get(intent);
      beginRequest();
      try{
        const response = await request('/assessment-workflow/commands', { method:'POST', idempotencyKey:value.commandId, body:value });
        pending.delete(intent);
        return response.data;
      }finally{endRequest();}
    };
    const output = () => view?.outputs?.[kind] || {};
    const basis = () => ({ sourceRevision:view?.source?.sourceRevision, rubricRevision:view?.source?.rubricRevision });
    const saveLocal = () => {
      const current = { kind, body, options, basis:basis(), dirty };
      localDrafts.set(key+':'+kind,current);
      try { sessionStorage.setItem(key+':'+kind,JSON.stringify(current)); } catch (_) { /* Server save remains authoritative. */ }
    };
    const draftFromView = () => {
      const current = output().draft || output().approved;
      body = current?.body || '';
      options = { include:Object.keys(current?.includes || {}), includeSubmission:current?.includeSubmission === true };
      dirty = false;
    };
    const update = data => { view = data; if(editVersion===inFlightEdit)draftFromView();else{dirty=true;error='저장 중 추가한 변경은 아직 저장되지 않았습니다. 입력 내용은 유지했습니다.';} saveLocal(); render(); };
    const read = async () => command({ action:'read', context });
    const write = async (action, payload) => {
      if (!view) throw Error('현재 평가 자료를 불러오세요.');
      return command({ action, context, expectedRevision:view.revision, ...basis(), payload });
    };
    const confirmed = () => !!view?.confirmedGrade && (view?.source?.hasSubmission === true || view?.source?.metadata?.hasOfficialSubmission === true);
    const notice = text => { const n = host.querySelector('[data-native-document-notice],[data-native-bulk-notice]'); if (n) { n.textContent = text; n.hidden = !text; } };
    const restore = () => {
      let cached = localDrafts.get(key+':'+kind);
      if (!cached) { try { cached = JSON.parse(sessionStorage.getItem(key+':'+kind) || 'null'); } catch (_) { /* Ignore malformed browser state. */ } }
      if (cached?.dirty && same(cached.basis,basis()) && allowed.includes(cached.kind)) {
        ({ kind, body, options, dirty } = cached);
        error = '이 학생의 저장하지 않은 초안을 복원했습니다. 서버에 저장하려면 초안 저장을 누르세요.';
      }
    };
    const currentDocument = (document,current=view) => !!document && same(document.basis,{sourceRevision:current?.source?.sourceRevision,rubricRevision:current?.source?.rubricRevision}) && document.gradeRevision===current?.confirmedGrade?.revision;
    const status = document => document?.draft && !currentDocument(document.draft) ? '오래된 초안 · 현재 확정 근거로 다시 작성·검토 필요' : !document?.draft ? (document?.approved ? '승인본 있음' : '미생성')
      : document.approved?.revision === document.draft.revision ? '승인됨' : '초안 · 승인본 별도 보존';
    function render() {
      if (!host.isConnected) return;
      if (config.bulkOnly) {
        const empty = !roster().length;
        const reportOptions=kind==='report'?`<div class="oj-ai-native-documents__options oj-ai-native-documents__options--bulk" role="group" aria-label="일괄 보고서에 함께 표시"><span>일괄 보고서에 함께 표시</span><div class="oj-ai-native-documents__option-items">${['feedback','note'].filter(k=>allowed.includes(k)).map(k=>`<label><input class="ojp-input" type="checkbox" data-native-bulk-include="${k}" ${options.include.includes(k)?'checked':''}>승인된 ${labels[k]}</label>`).join('')}<label><input class="ojp-input" type="checkbox" data-native-bulk-submission ${options.includeSubmission?'checked':''}>학생 제출물 함께 표시</label></div></div>`:'';
        host.innerHTML = `<div class="oj-ai-native-documents__bulk-heading"><div class="oj-ai-native-documents__tools" aria-label="문서 일괄 처리"><label>일괄 문서 종류<select class="ojp-select" data-native-bulk-kind>${allowed.map(k=>`<option value="${k}" ${k===kind?'selected':''}>${labels[k]}</option>`).join('')}</select></label><div class="oj-ai-native-documents__bulk-actions">${button('bulk-generate',`${labels[kind]} 일괄 생성`,false,busy||empty||!view)}${button('bulk-approve',`${labels[kind]} 일괄 승인`,false,busy||empty||!view)}</div></div><p class="oj-ai-native-documents__scope">현재 명단 ${roster().length}건 · 실행 전 대상 선택</p></div>${reportOptions}<p data-native-bulk-notice role="status" ${error?'':'hidden'}>${e(error)}</p>`;
        if(activeRequests)lockCurrentControls();
        return;
      }
      if (!view) { host.innerHTML = `<p role="status">${e(error || '학생별 문서를 불러오는 중입니다.')}</p>`; return; }
      const metadata = view.source?.metadata || {}, doc = output(), valid = confirmed();
      if (publicationOnly) { renderPublication();if(activeRequests)lockCurrentControls();return; }
      if (!allowed.length) { const url=new URL(location.href);url.searchParams.set('stage','release');host.innerHTML=`<p>이 계정은 문서 작성 권한이 없습니다.</p>${canPublish?`<a class="ojp-action-link" href="${e(url.href)}">결과 공개 단계로 이동</a>`:''}`;return; }
      const kindControls = `<label class="ojp-field">개별 문서 종류<select class="ojp-select" data-native-document-kind>${allowed.map(k => `<option value="${k}" ${k === kind ? 'selected' : ''}>${labels[k]}</option>`).join('')}</select></label>`;
      host.innerHTML = `<header class="ojp-workspace__section-heading oj-ai-native-documents__header"><div><h2>${e(metadata.studentName || config.studentName)} · 학생별 문서</h2><p>${e(metadata.title || config.title || '')} · ${view.confirmedGrade ? `확정 ${e(view.confirmedGrade.grade.total)} / ${e(view.confirmedGrade.grade.maximum)}점` : '채점 미확정'}</p></div></header>
        ${!valid ? '<p class="oj-ai-submission-review__warning">공식 제출물의 점수를 확정한 후 문서를 작성할 수 있습니다. 미제출 학생은 생성·승인·공개 대상에서 제외됩니다.</p>' : ''}
        <div class="ojp-workspace__toolbar oj-ai-native-documents__tools" aria-label="${labels[kind]} 작성 도구"><div class="oj-ai-native-documents__kinds" role="group" aria-label="문서 종류">${kindControls}</div>${button('generate',`${labels[kind]} 개별 생성`,false,busy || !valid)}</div>
        <p data-native-document-notice role="status" aria-live="polite">${e(error || status(doc))}</p>
        ${kind === 'report' ? `<fieldset class="oj-ai-native-documents__options"><legend>보고서에 함께 표시</legend>${['feedback','note'].filter(k => allowed.includes(k)).map(k => `<label><input class="ojp-input" type="checkbox" data-native-document-include="${k}" ${options.include.includes(k) ? 'checked' : ''}>승인된 ${labels[k]}</label>`).join('')}<label><input class="ojp-input" type="checkbox" data-native-document-submission ${view.source?.metadata?.submissionAvailable===false&&!options.includeSubmission?'disabled':''} ${options.includeSubmission ? 'checked' : ''}>학생 제출물 함께 표시</label><p>선택한 승인 문구와 제출물의 현재 판을 저장합니다. 새 초안을 작성해도 이전 승인본·공개본은 유지됩니다.</p></fieldset>` : ''}
        <section class="ojp-workspace__main oj-ai-native-documents__editor"><label class="ojp-field oj-ai-native-documents__body"><span>${labels[kind]} 초안</span><textarea class="ojp-textarea" data-native-document-body maxlength="16000" ${!valid ? 'disabled' : ''}>${e(body)}</textarea></label></section>
        <footer class="ojp-workspace__footer oj-ai-native-documents__savebar"><p data-native-document-save-state>${dirty ? '저장하지 않은 변경' : doc.draft ? `저장된 초안 ${e(doc.draft.revision)}` : '아직 저장된 초안 없음'} · ${doc.approved ? `승인본 ${e(doc.approved.revision)} 보존 중` : '승인 전'}</p><div class="oj-ai-native-documents__tools" aria-label="${labels[kind]} 저장과 승인">${button('save','초안 저장',true,busy || !valid)}${button('approve',`${labels[kind]} 개별 승인`,false,busy || dirty || !doc.draft?.body?.trim() || !currentDocument(doc.draft))}${config.bulkToolbar?'':`<span class="oj-ai-native-documents__bulk" data-native-bulk-tools>${button('bulk-generate',`${labels[kind]} 일괄 생성`,false,busy)}${button('bulk-approve',`${labels[kind]} 일괄 승인`,false,busy)}</span>`}</div></footer>
        ${kind === 'report' ? `<section class="ojp-workspace__section"><h3>저장된 학생별 보고서</h3><div class="oj-ai-native-documents__tools"><label class="ojp-field">볼 보고서<select class="ojp-select" data-native-document-version>${doc.draft ? '<option value="draft">저장된 초안</option>' : ''}${doc.approved ? '<option value="approved" selected>승인본</option>' : ''}${view.publication?.report ? '<option value="published">학생 공개본</option>' : ''}</select></label>${button('view','학생별 보고서 보기',false,busy || (!doc.approved && !doc.draft))}${button('pdf','PDF 다운로드',false,busy || (!doc.approved && !doc.draft) || (doc.approved||doc.draft)?.attachmentRestricted===true)}</div></section>` : ''}
        ${doc.approved ? `<details><summary>현재 승인된 ${labels[kind]} 보기</summary><div class="oj-ai-native-report"><p>${e(doc.approved.body).replace(/\n/g,'<br>')}</p>${doc.approved.attachmentRestricted?'<p>이 보고서의 제출물은 원문 열람 권한이 필요합니다.</p>':submissionHtml(doc.approved)}</div></details>` : ''}
        ${config.legacy ? '<button type="button" data-native-document-action="legacy" class="ojp-button ojp-button--plain oj-ai-submission-review__secondary">기존 피드백·특기사항 이력</button>' : ''}`;
      if(activeRequests)lockCurrentControls();
    }
    function renderPublication() {
      const published = view.publication, metadata = view.source?.metadata || {};
      host.innerHTML = `<header><h2>${e(metadata.studentName || config.studentName)} · 결과 공개</h2><p>${published ? '공개본이 있습니다. 새 선택을 적용하기 전까지 이전 공개본이 유지됩니다.' : '아직 공개된 결과가 없습니다.'}</p></header><p data-native-document-notice role="status">${e(error)}</p><fieldset class="oj-ai-native-documents__options"><legend>학생에게 공개할 항목</legend>${['score','rubric',...allowed].map(k => `<label><input class="ojp-input" type="checkbox" data-native-publication-field="${k}" ${published?.fields?.includes(k) ? 'checked' : ''} ${(!canPublish || (k in labels && !view.outputs?.[k]?.approved)) ? 'disabled' : ''}>${({score:'확정 점수',rubric:'루브릭',...labels})[k]}</label>`).join('')}</fieldset><div class="oj-ai-native-documents__tools">${button('publish','선택 항목 공개',true,busy || !canPublish || !confirmed())}${button('revoke','공개 철회',false,busy || !canPublish || !published)}${published?.report ? button('view-published','학생 공개 보고서 보기') : ''}</div><p>문서 저장·승인과 학생 공개는 별도 작업입니다. 공개된 판만 학생 결과에 바로 표시됩니다.</p>`;
    }
    async function authorizeAI(contexts) {
      const task = {feedback:'assessment_feedback',note:'assessment_note',report:'assessment_report'}[kind];
      const preview = await command({action:'ai.routing',context:contexts[0],task});
      const entries = preview.destinations || [];
      if (!entries.length) throw Error('현재 AI 전송 목적지를 확인할 수 없습니다.');
      const canManage = view.source?.metadata?.canManageAiConsent === true;
      return new Promise(resolve => {
        const dialog=document.createElement('dialog');dialog.className='ojp-dialog oj-ai-native-report-dialog';
        const names=contexts.map(c=>c.student===context.student ? (config.studentName || view.source.metadata.studentName) : roster().find(x=>x.studentId===c.student)?.name || `학생 #${c.student}`);
        dialog.innerHTML=`<form method="dialog"><header><h2>${labels[kind]} AI 전송 확인</h2><button class="ojp-button" value="cancel" aria-label="AI 전송 취소">닫기</button></header></form><p>선택 학생 ${contexts.length}명: ${names.map(e).join(' · ')}</p><p>공식 제출 응답과 루브릭·확정 점수, 요청한 승인 문구를 다음 AI에 전송합니다. 직접 작성·승인·PDF에는 이 동의가 필요하지 않습니다.</p><div>${entries.map((entry,i)=>`<section><h3>${entry.destination.role==='fallback'?'대체 경로':'기본 경로'}</h3><dl><dt>작업</dt><dd>${e(entry.destination.task_key)}</dd><dt>제공자 / 모델</dt><dd>${e(entry.destination.provider_key)} / ${e(entry.destination.model_key)}</dd><dt>연결 프로필</dt><dd>${e(entry.destination.profile_key)}</dd></dl><details><summary>배정 판 확인</summary><p>${e(entry.destination.profile_fingerprint)} · ${e(entry.destination.routing_revision)}</p></details><p data-consent-state="${i}">${entry.approved?'이 목적지에 대한 동의가 저장되어 있습니다.':'이 새 작업·목적지의 동의를 별도로 저장합니다.'}</p>${entry.approved&&canManage?`<button class="ojp-button" type="button" data-revoke-consent="${i}">이 목적지 동의 철회</button>`:''}</section>`).join('')}</div><p data-consent-error role="alert"></p><label><input class="ojp-input" type="checkbox" data-ai-ack>이 작업·목적지와 선택 학생 범위의 외부 AI 처리를 확인하고 동의합니다.</label><footer><button class="ojp-button" type="button" data-ai-cancel>취소</button><button class="ojp-button" type="button" data-ai-continue disabled>동의하고 생성</button></footer>`;
        host.append(dialog);let result=null;
        dialog.addEventListener('close',()=>{dialog.remove();resolve(result);},{once:true});
        dialog.querySelector('[data-ai-cancel]').onclick=()=>dialog.close();
        dialog.querySelector('[data-ai-ack]').onchange=event=>{dialog.querySelector('[data-ai-continue]').disabled=!event.target.checked;};
        dialog.querySelectorAll('[data-revoke-consent]').forEach(button=>button.onclick=async()=>{try{const i=Number(button.dataset.revokeConsent),entry=entries[i];await command({action:'ai.consent.revoke',context:contexts[0],task,destination:entry.destination,expectedConsentHash:entry.consent?.consent_hash});entry.approved=false;entry.consent=null;button.disabled=true;dialog.querySelector('[data-ai-ack]').checked=false;dialog.querySelector('[data-ai-continue]').disabled=true;dialog.querySelector(`[data-consent-state="${i}"]`).textContent='동의를 철회했습니다. 새로 동의하기 전에는 전송하지 않습니다.';}catch(error){dialog.querySelector('[data-consent-error]').textContent=error.message;}});
        dialog.querySelector('[data-ai-continue]').onclick=async event=>{
          event.target.disabled=true;
          try {
            if(entries.some(x=>!x.approved)&&!canManage)throw Error('이 새 AI 작업의 목적지 동의 권한이 없습니다. 정책 관리 교사에게 확인하세요. 직접 작성은 계속 사용할 수 있습니다.');
            for(const entry of entries.filter(x=>!x.approved))await command({action:'ai.consent.approve',context:contexts[0],task,destination:entry.destination,acknowledged:true,expectedConsentHash:entry.consent?.consent_hash || null});
            result={approved:true,destinations:entries.map(x=>x.destination),contexts};dialog.close();
          }catch(error){dialog.querySelector('[data-consent-error]').textContent=error.message;event.target.disabled=false;}
        };dialog.showModal();
      });
    }
    async function viewReport(version, pdf = false) {
      const expected = version === 'published' ? view.publication?.report : view.outputs?.report?.[version];
      const snapshot = await command({ action:pdf ? 'report.pdf' : 'report.read', context, version, reportRevision:expected?.revision });
      if (pdf) {
        const bytes = Uint8Array.from(atob(snapshot.base64), c => c.charCodeAt(0));
        if (new TextDecoder().decode(bytes.slice(0,5)) !== '%PDF-') throw Error('PDF 파일 응답을 확인하세요.');
        const url = URL.createObjectURL(new Blob([bytes],{type:'application/pdf'})), link = document.createElement('a');
        link.href = url; link.download = snapshot.filename; link.click(); setTimeout(() => URL.revokeObjectURL(url),30000); return;
      }
      const dialog = document.createElement('dialog'); dialog.className = 'ojp-dialog oj-ai-native-report-dialog';
      dialog.innerHTML = `<form method="dialog"><header><h2>${e(snapshot.studentName || config.studentName)} · 보고서</h2><button class="ojp-button" type="submit" aria-label="보고서 닫기">닫기</button></header></form><article class="oj-ai-native-report"><p>${e(snapshot.title || '')} · ${{draft:'초안',approved:'승인본',published:'공개본'}[version]}</p><h3>보고서</h3><p>${e(snapshot.report.body).replace(/\n/g,'<br>')}</p>${submissionHtml(snapshot.report)}</article>`;
      host.append(dialog); dialog.addEventListener('close',()=>{dialog.remove();host.querySelector('[data-native-document-action="view"]')?.focus();},{once:true}); dialog.showModal();
    }
    async function prepareBulk(action, trigger = document.activeElement) {
      if(bulkDialog?.open){bulkDialog.focus();return;}
      if(busy)return;
      const returnFocus=trigger;const returnAction=returnFocus?.dataset.nativeDocumentAction;let executed=false;
      const publishing = action === 'publication.save';
      const fields = publishing ? [...host.querySelectorAll('[data-native-publication-field]:checked')].map(x=>x.dataset.nativePublicationField) : [];
      if(publishing && !fields.length)throw Error('일괄 공개할 항목을 먼저 선택하세요.');
      const bulkLabel = publishing ? '결과 공개' : labels[kind];
      const entries = [...new Map(roster().filter(x => x.studentId > 0).map(x => [JSON.stringify(x.context || {...context,student:x.studentId}),x])).values()];
      const dialog = document.createElement('dialog'); dialog.className = 'ojp-dialog oj-ai-native-report-dialog oj-ai-native-documents__bulk-dialog';
      dialog.innerHTML = `<header class="ojp-dialog__header"><h2>${bulkLabel} ${publishing ? '일괄 처리' : action === 'output.generate' ? '일괄 생성' : '일괄 승인'}</h2><button class="ojp-button" type="button" data-close>닫기</button></header><div class="ojp-dialog__body"><p class="oj-ai-native-documents__bulk-scope">현재 표시한 명단 ${entries.length}명${entries.length>100?` 중 앞 100명 · 초과 ${entries.length-100}명은 이번 작업에서 제외`:''} · ${publishing ? '공개 항목 '+fields.map(k=>labels[k]||({score:'확정 점수',rubric:'루브릭'})[k]).map(e).join(' · ') : '문서 종류 '+labels[kind]}. 선택 대상의 제출·확정 채점·문서판을 확인합니다.</p><div data-targets aria-label="일괄 처리 대상">대상 확인 중...</div></div><footer class="ojp-dialog__footer"><p class="ojp-notice" data-progress role="status" aria-live="polite" hidden></p><div class="oj-ai-native-documents__bulk-actions"><button class="ojp-button ojp-button--primary" type="button" data-run disabled>선택 대상 처리</button><button class="ojp-button" type="button" data-stop hidden>현재 요청 후 중지</button><button class="ojp-button" type="button" data-retry hidden>실패 항목만 재시도</button></div></footer>`;
      bulkDialog=dialog;host.append(dialog);dialog.querySelector('[data-close]').onclick=()=>{if(busy){stop=true;return;}dialog.close();};dialog.addEventListener('cancel',event=>{if(busy){event.preventDefault();stop=true;}});dialog.addEventListener('close',()=>{bulkDialog=null;dialog.remove();if(executed)render();if(returnFocus?.isConnected)returnFocus.focus();else if(returnAction)host.querySelector(`[data-native-document-action="${returnAction}"]`)?.focus();},{once:true});dialog.showModal();
      const targets=[];
      for (const entry of entries.slice(0,100)) {
        const targetContext=entry.context || {...context,student:entry.studentId};
        try {
          const current=await command({action:'read',context:targetContext});
          let reason = (current.source?.hasSubmission !== true && current.source?.metadata?.hasOfficialSubmission !== true) ? '공식 제출물 없음' : !current.confirmedGrade ? '점수 미확정' : '';
          if (!reason && !publishing && Array.isArray(current.source?.metadata?.allowedOutputKinds) && !current.source.metadata.allowedOutputKinds.includes(kind)) reason='이 문서 종류의 권한 없음';
          if(!reason && publishing){if(!current.source?.metadata?.canPublish)reason='공개 권한 없음';else{const missing=fields.filter(k=>k in labels).filter(k=>!currentDocument(current.outputs?.[k]?.approved,current)||current.outputs?.[k]?.approved?.attachmentRestricted);if(missing.length)reason=missing.map(k=>`현재 판의 승인된 ${labels[k]} 없음`).join(' · ');}}
          if(!reason && action==='output.approve' && current.outputs?.[kind]?.draft?.attachmentRestricted)reason='원문 첨부판 열람 권한 필요 · 개별 화면에서 첨부 제외 후 저장';
          if (!reason && action === 'output.approve' && !current.outputs?.[kind]?.draft?.body?.trim()) reason='승인할 초안 없음';
          if (!reason && action === 'output.approve' && !currentDocument(current.outputs[kind].draft,current)) reason='현재 제출·채점판과 다른 오래된 초안';
          if (!reason && kind==='report') {const missing=options.include.filter(k=>!currentDocument(current.outputs?.[k]?.approved,current));if(missing.length)reason=missing.map(k=>`현재 판의 승인된 ${labels[k]} 없음`).join(' · ');if(action==='output.generate'&&options.includeSubmission&&current.source?.metadata?.submissionAvailable===false)reason='제출물 열람 권한 또는 현재 제출물 확인 필요';}
          if (!reason && action === 'output.approve' && current.outputs?.[kind]?.approved?.revision === current.outputs?.[kind]?.draft?.revision) reason='이미 같은 판 승인됨';
          if (!reason && action === 'output.generate' && current.outputs?.[kind]?.draft?.body?.trim()) reason='기존 초안 보존 · 개별 화면에서 재생성 여부 확인';
          targets.push({entry,context:targetContext,current,reason,commandId:crypto.randomUUID(),status:reason?'skipped':'ready'});
        } catch (failure) { targets.push({entry,context:targetContext,reason:failure.message,status:'skipped'}); }
      }
      plan={action,kind,targets,payload:publishing?{fields}:{kind,...(kind==='report'?options:{})}};
      const paint=()=>{dialog.querySelector('[data-targets]').innerHTML=targets.map((t,i)=>{
        const grade=t.current?.confirmedGrade,document=t.current?.outputs?.[kind],stateLabel={ready:'처리 가능',running:'처리 중',success:'완료',failed:'실패',skipped:'제외'}[t.status];
        const summary=[t.current?.source?.hasSubmission===true||t.current?.source?.metadata?.hasOfficialSubmission===true?'공식 제출 확인':'제출물 확인 필요',grade?`확정 ${grade.grade.total} / ${grade.grade.maximum}점`:'점수 미확정',document?.draft?(document.approved?.revision===document.draft.revision?'문서 승인됨':'저장된 초안 있음'):(document?.approved?'이전 승인본 있음':'문서 미생성')].join(' · ');
        return `<label class="oj-ai-native-documents__target" data-grade-revision="${e(grade?.revision)}" data-source-revision="${e(t.current?.source?.sourceRevision)}" data-rubric-revision="${e(t.current?.source?.rubricRevision)}" data-document-revision="${e(document?.draft?.revision)}"><input class="ojp-input" type="checkbox" data-target="${i}" ${t.status==='ready'?'checked':''} ${t.status==='skipped'?'disabled':''}><span><strong>${e(t.entry.name)}</strong>${t.entry.assignmentTitle?`<span>${e(t.entry.assignmentTitle)}</span>`:''}<span class="oj-ai-native-documents__target-meta">${e(summary)} · ${e(stateLabel)}</span>${t.reason&&t.reason!==stateLabel?`<span>${e(t.reason)}</span>`:''}</span></label>`;
      }).join('');dialog.querySelector('[data-run]').disabled=busy||!targets.some(t=>t.status==='ready');};paint();
      const progress=(message,tone='neutral')=>{const element=dialog.querySelector('[data-progress]');element.hidden=!message;element.textContent=message;element.dataset.tone=tone;};
      const execute=async retry=>{
        const selected=retry ? targets.filter(t=>t.status==='failed') : [...dialog.querySelectorAll('[data-target]:checked')].map(x=>targets[Number(x.dataset.target)]);
        if(!selected.length)return;
        let aiConsent=null;
        if(plan.action==='output.generate'){try{aiConsent=await authorizeAI(selected.map(x=>x.context));if(!aiConsent)return;}catch(error){progress(error.message,'danger');return;}}
        executed=true;busy=true;stop=false;dialog.querySelector('[data-run]').disabled=true;dialog.querySelector('[data-stop]').hidden=false;
        for(const target of selected){if(stop)break;target.status='running';progress(`${target.entry.name} 처리 중`);
          const payload={...plan.payload,...(aiConsent?{aiConsent}:{})};if(plan.action==='output.approve')payload.outputRevision=target.current.outputs[plan.kind].draft.revision;
          const frozen={action:plan.action,context:target.context,commandId:target.commandId,expectedRevision:target.current.revision,sourceRevision:target.current.source.sourceRevision,rubricRevision:target.current.source.rubricRevision,payload};
          try{await request('/assessment-workflow/commands',{method:'POST',idempotencyKey:target.commandId,body:frozen});target.status='success';target.reason='완료';}
          catch(failure){target.status='failed';target.reason=failure.message;}
        }
        try{view=await read();if(!dirty)draftFromView();}catch(failure){error='처리 후 자료를 다시 불러오지 못했습니다. '+failure.message;}
        busy=false;paint();dialog.querySelector('[data-stop]').hidden=true;dialog.querySelector('[data-retry]').hidden=!targets.some(t=>t.status==='failed');
        progress(`완료 ${targets.filter(t=>t.status==='success').length}명 · 실패 ${targets.filter(t=>t.status==='failed').length}명 · 제외 ${targets.filter(t=>t.status==='skipped').length}명 · 미처리 ${targets.filter(t=>t.status==='ready').length}명`,targets.some(t=>t.status==='failed')?'danger':'neutral');
      };
      dialog.querySelector('[data-run]').onclick=()=>execute(false);dialog.querySelector('[data-retry]').onclick=()=>execute(true);dialog.querySelector('[data-stop]').onclick=()=>{stop=true;};
    }
    host.addEventListener('input',event=>{
      if(event.target.matches('[data-native-document-body]'))body=event.target.value;
      else return;
      dirty=true;editVersion++;saveLocal();const status=host.querySelector('[data-native-document-save-state]');if(status)status.textContent='저장하지 않은 변경';host.querySelector('[data-native-document-action="approve"]')?.setAttribute('disabled','');
    });
    host.addEventListener('change',event=>{
      if(event.target.matches('select[data-native-document-kind],select[data-native-bulk-kind]')){if(busy)return;saveLocal();kind=event.target.value;draftFromView();restore();render();host.querySelector('[data-native-document-kind],[data-native-bulk-kind]')?.focus();return;}
      if(event.target.matches('[data-native-document-version]')){const version=event.target.value;const selected=version==='published'?view.publication?.report:output()[version];const pdf=host.querySelector('[data-native-document-action="pdf"]');if(pdf)pdf.disabled=busy||!selected||selected.attachmentRestricted===true;return;}
      if(event.target.matches('[data-native-document-submission]')&&!config.bulkOnly&&view.source?.metadata?.submissionAvailable===false){event.target.checked=false;event.target.disabled=true;}
      if(event.target.matches('[data-native-document-include],[data-native-document-submission],[data-native-bulk-include],[data-native-bulk-submission]')){
        options={include:[...host.querySelectorAll('[data-native-document-include]:checked,[data-native-bulk-include]:checked')].map(x=>x.dataset.nativeDocumentInclude||x.dataset.nativeBulkInclude),includeSubmission:host.querySelector('[data-native-document-submission],[data-native-bulk-submission]')?.checked===true};if(config.bulkOnly){notice('선택한 자료는 일괄 생성 전 학생별로 확인합니다. 승인 시에는 각 학생의 저장된 초안 판을 사용합니다.');return;}dirty=true;editVersion++;saveLocal();notice('함께 표시할 자료 선택을 초안 저장으로 적용하세요.');host.querySelector('[data-native-document-action="approve"]')?.setAttribute('disabled','');
      }
    });
    host.addEventListener('click',async event=>{
      const action=event.target.closest('[data-native-document-action]')?.dataset.nativeDocumentAction;if(!action||busy)return;
      try{
        error='';
        if(action==='legacy'){config.legacy?.();return;}
        if(action==='bulk-generate'||action==='bulk-approve'){await prepareBulk(action==='bulk-generate'?'output.generate':'output.approve',event.target.closest('[data-native-document-action]'));return;}
        if(['view','pdf','view-published'].includes(action)){await viewReport(action==='view-published'?'published':(host.querySelector('[data-native-document-version]')?.value || (output().approved?'approved':'draft')),action==='pdf');return;}
        busy=true;inFlightEdit=editVersion;host.querySelectorAll('button').forEach(control=>{control.disabled=true;});
        if(action==='generate'){
          const replace=!!output().draft?.body?.trim();if(replace&&!await ask('초안을 다시 생성할까요?','저장된 초안은 새 AI 초안으로 대체됩니다. 승인본과 학생 공개본은 유지됩니다.'))return;
          const aiConsent=await authorizeAI([context]);if(!aiConsent)return;
          update(await write('output.generate',{kind,aiConsent,replaceDraft:replace,reason:replace?'교사가 기존 초안 대체를 확인함':undefined,...(kind==='report'?options:{})}));
        }else if(action==='save'){update(await write('output.save',{kind,body,...(kind==='report'?options:{})}));}
        else if(action==='approve'){if(dirty)throw Error('변경한 초안을 먼저 저장하세요.');if(await ask(`${labels[kind]} 승인`,`저장된 ${labels[kind]} 초안 ${output().draft.revision}을 승인할까요? 학생 공개는 별도입니다.`))update(await write('output.approve',{kind,outputRevision:output().draft.revision}));}
        else if(action==='publish'){
          const fields=[...host.querySelectorAll('[data-native-publication-field]:checked')].map(x=>x.dataset.nativePublicationField);if(!fields.length)throw Error('공개할 항목을 선택하세요.');
          if(await ask('학생에게 공개할까요?',`${config.studentName}에게 선택한 ${fields.map(k=>labels[k]||({score:'점수',rubric:'루브릭'})[k]).join(' · ')}만 공개합니다.`))update(await write('publication.save',{fields}));
        }else if(action==='revoke'&&await ask('공개를 철회할까요?','현재 학생 공개본을 회수합니다. 교사 승인본은 보존됩니다.'))update(await write('publication.save',{revoke:true}));
      }catch(failure){error=failure.message;notice(error);}finally{busy=false;if(host.isConnected && ['generate','save','approve','publish','revoke'].includes(action)){render();host.querySelector(`[data-native-document-action="${action}"]`)?.focus();}}
    });
    const anyDirty=()=>dirty||[...localDrafts].some(([id,draft])=>id.startsWith(key+':')&&draft.dirty);
    host.nativePublicationBulk=()=>prepareBulk('publication.save');
    host.nativeDocumentDirty=anyDirty;
    host.nativeDocumentPreserve=saveLocal;
    host.nativeDocumentRefresh=()=>{if(!bulkDialog&&!busy)render();};
    host.innerHTML='<p role="status">학생별 문서를 불러오는 중입니다.</p>';
    if(config.bulkOnly)render();
    read().then(data=>{view=data;draftFromView();restore();render();}).catch(failure=>{error=failure.message;render();});
    return {hasChanges:anyDirty,preserve:saveLocal};
  }
  async function mountScope(root) {
    const groups=root.querySelector('[data-native-context]'),assignments=root.querySelector('[data-native-assignment]'),list=root.querySelector('[data-native-roster]'),status=root.querySelector('[data-native-scope-status]');
    let detail=root.querySelector('[data-native-document-detail]');
    let contexts=[],scopes=[],roster=[],active='',selectedAssignment='',selectedGroup='',epoch=0;
    const request=async(route,options={})=>{const id=options.idempotencyKey||crypto.randomUUID();const response=await fetch(root.dataset.apiBase.replace(/\/$/,'')+route,{credentials:'same-origin',method:options.method||'GET',headers:{'X-WP-Nonce':root.dataset.nonce,...(options.body?{'Content-Type':'application/json','Idempotency-Key':id}:{})},body:options.body?JSON.stringify({...options.body,commandId:id}):undefined});const value=await response.json();if(!response.ok)throw Object.assign(Error(value.message||'현재 문서 자료를 불러올 수 없습니다.'),{status:response.status});return value;};
    const command=async(body)=>(await request('/assessment-workflow/commands',{method:'POST',body})).data;
    const context=(assignment,student)=>({source:'oj-ai-dashboard',evaluation:'worksheet:'+assignment,assignment:'worksheet:'+assignment,student});
    const canLeave=()=>{if(!detail.nativeDocumentDirty?.())return true;if(!confirm('저장하지 않은 문서 초안이 있습니다. 이 브라우저에 학생별로 보관하고 이동할까요? 서버 저장은 별도입니다.'))return false;detail.nativeDocumentPreserve?.();return true;};
    const rowKey=row=>`${row.assignment.id}:${row.id}`;
    const paintRoster=()=>{
      list.innerHTML=roster.map(s=>`<button type="button" class="ojp-button oj-ai-submission-review__list-item" data-document-student="${s.id}" data-document-assignment="${e(s.assignment.id)}" aria-current="${String(rowKey(s)===active)}"><strong>${e(s.name)}</strong><span class="oj-ai-submission-review__assignment">${e(s.group.label)} · ${e(s.assignment.title)}</span></button>`).join('');
      root.querySelector('[data-native-roster-more]').hidden=true;
    };
    const selectStudent=row=>{
      if(!row||!canLeave())return;
      active=rowKey(row);paintRoster();const next=detail.cloneNode(false);detail.replaceWith(next);detail=next;
      mount(detail,{context:context(row.assignment.id,row.id),request,roster:documentRoster,bulkToolbar:root.dataset.nativeStage!=='release',actorId:root.dataset.actorId,studentName:row.name,title:row.assignment.title,canReview:false,canNote:root.dataset.canNote==='1',canReport:root.dataset.canReport==='1',canPublish:root.dataset.canPublish==='1',publicationOnly:root.dataset.nativeStage==='release'});
    };
    function documentRoster(){return roster.map(s=>({studentId:s.id,name:s.name,assignmentTitle:`${s.group.label} · ${s.assignment.title}`,context:context(s.assignment.id,s.id)}));}
    function renderBulk(scope){
      if(root.dataset.nativeStage==='release')return;
      const previous=root.querySelector('[data-native-document-bulk]'),tools=document.createElement('section');
      tools.dataset.nativeDocumentBulk='';tools.className='oj-ai-native-documents';
      if(previous)previous.replaceWith(tools);else {const filters=root.querySelector('.oj-ai-submission-review__filters');(filters.closest('.oj-ai-native-review-tools')||filters).after(tools);}
      if(!scope){tools.textContent='배정 대상 0건 · 문서 일괄 생성·승인 대상이 없습니다.';return;}
      mount(tools,{bulkOnly:true,context:context(scope.assignment.id,0),request,roster:documentRoster,actorId:root.dataset.actorId,canReview:false,canNote:root.dataset.canNote==='1',canReport:root.dataset.canReport==='1',canPublish:root.dataset.canPublish==='1'});
    }
    async function collectPages(readPage, cursorKey) {
      const items=[],seen=new Set();let cursor='',revision='';
      for(let page=0;page<50;page++){
        const value=await readPage(cursor,revision);
        if(!Array.isArray(value.items))throw Error('명단 목록을 확인하지 못했습니다.');
        items.push(...value.items);revision=value.rosterRevision||revision;
        cursor=value[cursorKey]||'';if(!cursor)return items;
        if(seen.has(cursor))throw Error('명단 위치가 변경되었습니다. 다시 불러와 주세요.');seen.add(cursor);
      }
      throw Error('목록 범위가 큽니다. 그룹·배포로 범위를 좁혀 주세요. 일부 명단으로 작업하지 않았습니다.');
    }
    async function loadRoster(){
      const current=++epoch;roster=[];active='';paintRoster();detail.replaceChildren();
      const selectedGroupContext=groups.value===''?null:contexts[Number(groups.value)];
      window.OJAIWorkflow?.setSelection({worksheetId:root.dataset.selectedWorksheet||'',context:selectedGroupContext,assignmentId:assignments.value});
      const selected=scopes.filter(s=>(!selectedGroupContext||s.group===selectedGroupContext)&&(!assignments.value||s.assignment.id===assignments.value));
      if(!root.dataset.selectedWorksheet&&!assignments.value){status.textContent='평가할 배포를 선택하세요. 그룹은 선택 필터입니다.';return;}
      status.textContent='이 평가의 배정 명단을 불러오는 중입니다.';
      try{
        const collected=new Array(selected.length);let slot=0;
        async function next(){while(slot<selected.length){const index=slot++,scope=selected[index];
          const students=await collectPages(async(cursor,revision)=>{
            const value=await command({action:'read',context:{...context(scope.assignment.id,0),...(cursor?{rosterCursor:cursor,rosterRevision:revision}:{})}});
            return {...value.source.metadata,items:value.source.metadata.students};
          },'nextRosterCursor');
          collected[index]=students.map(s=>({...s,...scope}));
        }}
        await Promise.all(Array.from({length:Math.min(4,selected.length)},next));if(current!==epoch)return;
        roster=collected.flat();paintRoster();renderBulk(selected[0]);status.textContent=`이 평가의 배정 대상 ${roster.length}건 · 배포 ${selected.length}개`;
        if(roster.length)selectStudent(roster.find(s=>String(s.id)===root.dataset.selectedStudent)||roster[0]);
      }catch(error){if(current!==epoch)return;roster=[];paintRoster();status.textContent=error.message;}
    }
    function paintAssignments(){
      const c=groups.value===''?null:contexts[Number(groups.value)],visible=scopes.filter(s=>!c||s.group===c);
      assignments.innerHTML=`<option value="">${root.dataset.selectedWorksheet?'모든 배포':'평가 배포 선택'}</option>`+visible.map(s=>`<option value="${e(s.assignment.id)}">${e(s.group.label)} · ${e(s.assignment.title)} · ${{scheduled:'예약',open:'진행',closed:'종료'}[s.assignment.state]||e(s.assignment.state)}</option>`).join('');
      if(visible.some(s=>s.assignment.id===selectedAssignment))assignments.value=selectedAssignment;
      else selectedAssignment='';
    }
    groups.onchange=()=>{if(!canLeave()){groups.value=selectedGroup;return;}selectedGroup=groups.value;selectedAssignment='';paintAssignments();loadRoster();};
    assignments.onchange=()=>{if(!canLeave()){assignments.value=selectedAssignment;return;}selectedAssignment=assignments.value;loadRoster();};
    list.onclick=event=>{const b=event.target.closest('[data-document-student]');if(b)selectStudent(roster.find(s=>s.id===Number(b.dataset.documentStudent)&&s.assignment.id===b.dataset.documentAssignment));};
    root.querySelector('[data-native-assignment-more]').hidden=true;
    try{
      contexts=(await window.OJAIWorkflow.allPages(request,'/contexts?limit=100')).filter(x=>x.selectable);
      const found=new Array(contexts.length);let slot=0;
      async function next(){while(slot<contexts.length){const index=slot++,group=contexts[index];
        try{const rows=await collectPages(cursor=>command({action:'scope.list',scope:{context_type:group.type,context_id:group.id,context_revision:group.revision,worksheet_id:root.dataset.selectedWorksheet||'',cursor}}),'nextCursor');found[index]=rows.map(assignment=>({group,assignment}));}
        catch(error){if(error.status===403)found[index]=[];else throw error;}
      }}
      await Promise.all(Array.from({length:Math.min(4,contexts.length)},next));scopes=found.flat();
      contexts=contexts.filter(c=>scopes.some(s=>s.group===c));
      groups.innerHTML='<option value="">모든 그룹·수업</option>'+contexts.map((c,i)=>`<option value="${i}">${e(c.label)}</option>`).join('');
      const q=new URLSearchParams(location.search),wanted=contexts.findIndex(c=>c.id===q.get('context_id')&&(!q.get('context_revision')||c.revision===q.get('context_revision')));
      groups.value=wanted>=0?String(wanted):'';selectedGroup=groups.value;selectedAssignment=root.dataset.selectedAssignment||'';paintAssignments();await loadRoster();
    }catch(error){status.textContent=error.message;}
  }
  window.addEventListener('DOMContentLoaded',()=>document.querySelectorAll('[data-native-document-workspace]').forEach(mountScope));
  document.addEventListener('click',async event=>{
    const button=event.target.closest('[data-worksheet-public-pdf]');if(!button||button.disabled)return;
    const status=button.parentElement.querySelector('[data-worksheet-public-pdf-status]');button.disabled=true;if(status)status.textContent='PDF를 만드는 중입니다.';
    try{const context=JSON.parse(button.dataset.context);const id=crypto.randomUUID();const response=await fetch(button.dataset.api,{method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json','X-WP-Nonce':button.dataset.nonce,'Idempotency-Key':id},body:JSON.stringify({action:'report.pdf',audience:'student',context,version:'published',reportRevision:button.dataset.reportRevision,commandId:id})});const value=await response.json();if(!response.ok)throw Error(value.message||'보고서 PDF를 만들지 못했습니다.');const bytes=Uint8Array.from(atob(value.data.base64),c=>c.charCodeAt(0));if(new TextDecoder().decode(bytes.slice(0,5))!=='%PDF-')throw Error('PDF 파일을 확인하지 못했습니다.');const url=URL.createObjectURL(new Blob([bytes],{type:'application/pdf'})),link=document.createElement('a');link.href=url;link.download=value.data.filename;link.click();setTimeout(()=>URL.revokeObjectURL(url),30000);if(status)status.textContent='보고서 PDF를 다운로드했습니다.';
    }catch(error){if(status)status.textContent=error.message;}finally{button.disabled=false;}
  });
  window.OJAINativeDocuments=Object.freeze({mount,submissionHtml});
})();
