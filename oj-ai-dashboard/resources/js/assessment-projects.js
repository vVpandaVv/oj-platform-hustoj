(() => {
  'use strict';
  const root = document.querySelector('#oj-ai-projects');
  if (!root) return;
  const content = root.querySelector('[data-project-content]');
  const notice = root.querySelector('[data-project-notice]');
  const dialog = root.querySelector('[data-project-dialog]');
  const query = new URLSearchParams(location.search);
  const validId = value => /^[0-9A-HJKMNP-TV-Z]{26}$/.test(String(value || ''));
  const canDesign=root.dataset.canDesign==='1', canDeploy=root.dataset.canAssignment==='1', canReceipts=root.dataset.canSubmissions==='1';
  const views=[...(canDesign?[['active','작업본']]:[]),...(canDeploy?[['deployed','배포본']]:[]),...(canDesign?[['archived','보관함']]:[])];
  const state = { project:null, draft:null, items:[], dirty:false, busy:false, editVersion:0, stage:root.dataset.projectStage, worksheetId:root.dataset.projectWorksheet || query.get('worksheet_id') || '', search:'', listView:views.find(([key])=>key===query.get('list'))?.[0] || views[0]?.[0] };
  let listRequest = 0;
  const pendingCommands = new Map();
  const copy = value => JSON.parse(JSON.stringify(value));
  const escape = value => String(value ?? '').replace(/[&<>"']/g, x=>({'&':'&amp;','<':'&lt;','>':'&gt;','"':'&quot;',"'":'&#39;'}[x]));
  const icon = name => `<svg class="ojp-icon" aria-hidden="true" focusable="false"><use href="${escape(root.dataset.iconUrl)}#${name}"></use></svg>`;
  const button = (action,label,options='') => {
    if(action==='template'&&root.dataset.canTemplate==='0')return '';
    const match=options.match(/class="([^"]*)"/), classes=match?.[1]||'';
    const primitive=classes.split(/\s+/).includes('primary')?' ojp-button--primary':classes.split(/\s+/).includes('icon')?' ojp-icon-button ojp-button--plain':'';
    return `<button type="button" class="ojp-button${primitive} ${classes}" data-action="${action}" ${options.replace(/class="[^"]*"/,'')}>${label}</button>`;
  };
  const remove = (action,label,attrs='') => button(action,icon('trash'),`class="icon" title="${label}" aria-label="${label}" ${attrs}`);
  const id = () => [...crypto.getRandomValues(new Uint8Array(26))].map(n=>'0123456789ABCDEFGHJKMNPQRSTVWXYZ'[n%32]).join('');
  const message = (text='',error=false) => { notice.textContent=text; notice.hidden=!text; notice.classList.toggle('error',error); };
  const path = (route,params={}) => { const url=new URL(route,new URL(root.dataset.consoleBase,location.href)); for(const [k,v] of Object.entries(params))if(v)url.searchParams.set(k,String(v));return url.href; };
  const projectUrl = (projectId,stage='criteria',worksheetId='') => {
    const params={project_id:projectId,stage,worksheet_id:worksheetId};
    const selection=window.OJAIWorkflow?.read();
    if(selection?.projectId===projectId){
      if(selection.context)for(const key of ['type','id','revision'])params['context_'+key]=selection.context[key];
      if(worksheetId && worksheetId===selection.worksheetId){
        params.assignment_id=selection.assignmentId;
        params.publication_id=selection.publicationId;
        params.publication_hash=selection.publicationHash;
      }
    }
    return path('projects',params);
  };
  const navigate = href => { if (document.dispatchEvent(new CustomEvent('ojai:before-navigation',{cancelable:true,detail:{href}}))) location.assign(href); };
  root.addEventListener('keydown',event=>{
    const menu=event.target.closest('.oj-ai-task-menu[open]');
    if(event.key==='Escape' && menu){event.preventDefault();menu.open=false;menu.querySelector('summary').focus();}
  });
  document.addEventListener('click',event=>{
    if(event.target.closest('dialog'))return;
    for(const menu of root.querySelectorAll('.oj-ai-task-menu[open]')){
      if(!menu.contains(event.target))menu.open=false;
    }
  });
  async function api(route,body) {
    const intent=body?JSON.stringify([route,body.expected,body.payload]):null;
    if(intent){if(!pendingCommands.has(intent))pendingCommands.set(intent,copy(body));body=pendingCommands.get(intent);}
    const controller = new AbortController(); const timeout=setTimeout(()=>controller.abort(),30000);
    try {
      const response=await fetch(root.dataset.apiBase.replace(/\/$/,'')+route,{method:body?'POST':'GET',credentials:'same-origin',signal:controller.signal,headers:{'X-WP-Nonce':root.dataset.nonce,...(body?{'Content-Type':'application/json','Idempotency-Key':body.command_id}:{})},body:body?JSON.stringify(body):undefined});
      let value;try{value=await response.json();}catch{throw Error('서버 응답을 읽지 못했습니다. 시스템 상태를 확인해 주세요.');}
      if(!response.ok||value.ok===false){const error=Error(value.message||value.error?.message||'평가를 처리하지 못했습니다.');error.status=response.status;throw error;}
      if(intent)pendingCommands.delete(intent);
      return value;
    } catch(error){if(error.name==='AbortError')throw Error('응답 시간이 초과되었습니다. 입력 내용은 유지됩니다. 같은 작업을 다시 시도해 주세요.');throw error;}
    finally{clearTimeout(timeout);}
  }
  const command = (expected,payload) => ({command_id:crypto.randomUUID(),expected,payload});
  const badge = (status,number) => `<span class="ojp-badge badge ${status==='confirmed'?'confirmed':''}">${status==='confirmed'?'기준 확정':'작성 중'}${number?' · '+escape(number)+'차':''}</span>`;
  const ask = (options,fallback) => window.OJP && typeof window.OJP.confirm === 'function' ? window.OJP.confirm(options) : Promise.resolve(window.confirm(fallback));
  const canLeave = () => !state.dirty || confirm('저장하지 않은 평가 기준이 있습니다. 변경 내용을 버리고 이동할까요?');
  function changed(){state.dirty=true;state.editVersion++;const label=root.querySelector('[data-save-state]');if(label)label.textContent='저장하지 않은 변경';}
  async function loadList() {
    const request=++listRequest;const view=state.listView;
    if(view==='deployed'){
      if(!canDeploy) throw Error('배포 목록을 볼 권한이 없습니다.');
      let allowed=0,denied=0;
      const rows=await window.OJAIReceiptStudio.deployments(async route=>{
        if(request!==listRequest)return {data:{items:[]},meta:{}};
        if(!route.startsWith('/assignments?'))return api(route);
        try{const page=await api(route);allowed++;return page;}
        catch(error){if(error.status!==403)throw error;denied++;return {data:{items:[]},meta:{}};}
      });
      if(request!==listRequest)return null;
      if(denied&&!allowed)throw Error('배포 목록을 볼 수 있는 대상이 없습니다.');
      state.items=rows;return rows;
    }
    const items=[];const seen=new Set();let cursor='';
    do{const response=await api('/assessment-projects?archived='+(view==='archived'?'1':'0')+(cursor?'&cursor='+encodeURIComponent(cursor):''));if(request!==listRequest)return null;if(!Array.isArray(response.data?.projects))throw Error('평가 목록 형식을 확인할 수 없습니다.');items.push(...response.data.projects);cursor=response.meta?.next_cursor;if(cursor&&seen.has(String(cursor)))throw Error('평가 목록을 다시 불러와 주세요.');seen.add(String(cursor));}while(cursor);
    state.items=items;return items;
  }
  async function load(projectId) {
    if(!root.querySelector('[data-project-stage-body] > *'))message('평가를 불러오는 중입니다.');
    if(projectId){const response=await api('/assessment-projects/'+projectId);state.project=response.data.project;state.draft=copy(state.project.configuration);state.titleDraft=state.project.title;state.dirty=false;}
    else{state.project=null;await loadList();}
    render();message();
  }
  function renderList() {
    const items=filteredItems();
    const meta=root.querySelector('[data-project-meta]');if(meta)meta.textContent=`${state.listView==='archived'?'보관된 평가':state.listView==='deployed'?'배포본':'작업본'} ${state.items.length}개`;
    const actions=root.querySelector('[data-project-actions]');if(actions)actions.innerHTML=`${canDesign?button('new',icon('plus')+' 새 평가','class="primary ojp-button ojp-button--primary"'):''}${canDesign && window.OJAssessmentShare ? button('share-upload','평가 업로드') : ''}${button('reload',icon('refresh-cw'),'class="icon" title="새로고침" aria-label="새로고침"')}`;
    content.innerHTML=`<section class="oj-ai-project-list-workspace" data-ojp-workspace-kind="list"><div class="ojp-workspace__toolbar list-toolbar" data-assessment-toolbar><fieldset class="list-switch"><legend class="screen-reader-text">평가 목록 구분</legend>${views.map(([value,label])=>`<label><input type="radio" name="project-list-view" value="${value}" ${state.listView===value?'checked':''}><span>${label}</span></label>`).join('')}</fieldset><label class="ojp-field search"><span>평가 찾기</span><input class="ojp-input" type="search" data-field="search" value="${escape(state.search)}" placeholder="평가 이름 또는 그룹"></label></div><section class="oj-ai-project-list-results ojp-table-wrap" role="region" tabindex="0" aria-label="평가 목록 · 열이 많으면 좌우로 이동" data-internal-scroll data-list-table>${listTable(items)}</section></section>`;
  }
  const archiveButton = item => (window.OJAssessmentShare ? button('share-download','평가 다운로드',`data-id="${escape(item.project_id)}"`) : '') + button(item.archived?'restore':'archive',icon(item.archived?'archive-restore':'archive')+(item.archived?' 복원':' 보관'),`data-id="${escape(item.project_id)}" title="${item.archived?'활성 목록으로 복원':'보관함으로 이동'}"`);
  function filteredItems(){const q=state.search.trim().toLocaleLowerCase();return state.items.filter(item=>[item.title,item.context?.label].some(v=>String(v||'').toLocaleLowerCase().includes(q)));}
  function listTable(items) {
    if(state.listView==='deployed') return items.length?`<table class="ojp-table table"><thead><tr><th>배포 활동지</th><th>발행본 버전</th><th>그룹</th><th>제출 / 대상</th></tr></thead><tbody>${items.map(row=>{
      const scope={worksheet_id:row.worksheet_id,assignment_id:row.id,context_type:row.context.type,context_id:row.context.id,context_revision:row.context.revision,publication_id:row.worksheet_publication_id,publication_hash:row.publication_hash};
      const count=escape(row.progress.submitted)+' / '+escape(row.target_count);
      return `<tr><td><a class="ojp-table-title" href="${escape(path('assignments',{...scope,stage:'assignment'}))}">${escape(row.title)}</a></td><td>${escape(row.publication_hash.slice(0,12))}</td><td>${escape(row.context.label)}</td><td>${canReceipts?`<a class="ojp-action-link" href="${escape(path('assignments',{...scope,stage:'submissions'}))}" aria-label="${escape(row.context.label+' '+row.title+' 제출 현황: '+count)}">${count}</a>`:count}</td></tr>`;
    }).join('')}</tbody></table>`:'<p class="empty">조회할 배포본이 없습니다.</p>';
    return items.length?`<table class="ojp-table table"><thead><tr><th>평가</th><th>기준</th><th>활동지</th><th>관리</th></tr></thead><tbody>${items.map(item=>`<tr><td><a class="ojp-table-title" href="${escape(projectUrl(item.project_id,''))}">${escape(item.title)}</a></td><td>${badge(item.state,item.revision_no)}</td><td>${item.worksheet_count}개</td><td><div class="actions">${button('copy','기준 복사',`data-id="${escape(item.project_id)}"`)}${archiveButton(item)}</div></td></tr>`).join('')}</tbody></table>`:`<div class="empty">${state.search?'검색 결과가 없습니다.':state.listView==='archived'?'보관된 평가가 없습니다.':'활성 평가가 없습니다.'}</div>`;
  }
  function overview(p) {
    const d=p.configuration;
    const list=(items,format,empty)=>items.length?`<ul>${items.slice(0,3).map(item=>`<li>${format(item)}</li>`).join('')}</ul>${items.length>3?`<small>외 ${items.length-3}개</small>`:''}`:`<p>${empty}</p>`;
    return `<section data-project-overview><h2>활동 개요</h2><dl><div><dt>학습 목표</dt><dd>${list(d.learning_goals,g=>escape(g.text),'등록된 목표 없음')}</dd></div><div><dt>평가 기준 · 총 ${escape(d.total_points)}점</dt><dd>${list(d.criteria,c=>escape(c.label),'등록된 기준 없음')}</dd></div></dl>${designLibrary(p)}</section>`;
  }
  function designLibrary(p) {
    const locked=p.state==='confirmed'?'':'disabled title="먼저 평가 기준을 확정해 주세요."';
    return `<section data-design-library aria-label="프로젝트 활동지"><div class="section-heading"><h2>활동지</h2><div class="actions">${button('new-worksheet',icon('plus')+' 활동지 추가',locked)}${button('copy-worksheet','기존 활동지 복사',locked)}</div></div>${p.worksheets.length?`<table class="ojp-table table"><thead><tr><th scope="col">활동지</th><th scope="col">연결 기준</th><th scope="col">성적표</th></tr></thead><tbody>${p.worksheets.map(w=>`<tr><th scope="row"><a class="ojp-table-title" href="${escape(projectUrl(p.project_id,'author',w.worksheet_id))}">${escape(w.title)}</a></th><td>${pinButton(w)}</td><td>${button('gradebook-mode','반영 설정',`data-worksheet="${escape(w.worksheet_id)}"`)}</td></tr>`).join('')}</tbody></table>`:'<p>등록된 활동지가 없습니다.</p>'}</section>`;
  }
  const pinButton=w=>button('criteria-info',escape(w.criteria_revision_no)+'차 기준',`data-worksheet="${escape(w.worksheet_id)}"`);
  const reviewStates={requested:'점검 요청됨',queued:'점검 대기',running:'점검 중',review_required:'교사 검토 필요',reviewed:'점검 완료',failed:'점검 실패',cancelled:'점검 취소'};
  let closeInlineReview=null;
  async function rowReview(trigger) {
    const w=state.project.worksheets.find(item=>item.worksheet_id===trigger.dataset.worksheet);
    const mode=trigger.dataset.mode, canCheck=root.hasAttribute('data-current-checks');
    if(!w || !validId(w.revision_id) || dialog.open || (!canCheck && mode!=='questions'))return;
    const titles={questions:'문항 목록',result:'점검 결과',history:'점검 이력',run:'점검 실행'};
    closeInlineReview?.(false);
    const inline=mode==='run', detailRow=inline?document.createElement('tr'):null;
    const surface=inline?detailRow.insertCell():dialog;
    if(inline){
      detailRow.dataset.reviewConfirmation='';
      surface.colSpan=trigger.closest('tr').cells.length;
      trigger.closest('tr').after(detailRow);trigger.setAttribute('aria-expanded','true');
    }
    surface.innerHTML=`<header><h2 id="${inline?'project-review-confirm-title':'project-dialog-title'}" tabindex="-1">${escape(w.title)} · ${titles[mode]}</h2>${inline?'<button type="button" class="ojp-button ojp-button--plain" data-close-inline>닫기</button>':button('close-dialog','닫기','autofocus')}</header><div data-review-pane aria-live="polite"></div>`;
    const pane=surface.querySelector('[data-review-pane]'), urls=new Set(), closeButton=surface.querySelector('header button');
    let generation=0, posting=false;
    const prevent=e=>{if(posting)e.preventDefault();};
    const cleanup=(restore=true)=>{
      if(posting)return;
      generation++;urls.forEach(u=>URL.revokeObjectURL(u));pane.replaceChildren();
      if(inline){closeInlineReview=null;detailRow.remove();if(trigger.dataset.mode==='run')trigger.setAttribute('aria-expanded','false');else trigger.removeAttribute('aria-expanded');}
      else dialog.removeEventListener('cancel',prevent);
      if(restore)trigger.focus({preventScroll:true});
    };
    if(inline){
      closeInlineReview=cleanup;closeButton.onclick=()=>cleanup();
      surface.addEventListener('keydown',e=>{if(e.key==='Escape'){e.preventDefault();cleanup();}});
      surface.querySelector('h2').focus();
    }else{
      dialog.addEventListener('cancel',prevent);
      dialog.addEventListener('close',()=>cleanup(),{once:true});
      dialog.showModal();
    }
    const scopedError=()=>Error('선택한 활동지의 버전 또는 접근 권한을 확인할 수 없습니다.');
    const validItem=(item,current)=>validId(item?.id)&&item.worksheet?.id===w.worksheet_id&&validId(item.revision?.id)&&(!current || (item.revision.id===w.revision_id && item.is_stale===false));
    const listPath=(view,cursor='')=>'/worksheet-evaluations?'+new URLSearchParams({worksheet_id:w.worksheet_id,view,limit:view==='latest'?'1':'30',...(view==='latest'?{revision_id:w.revision_id}:{}),...(cursor?{cursor}:{})});
    const display=(title,html)=>{surface.querySelector('h2').textContent=w.title+' · '+title;pane.innerHTML=html;};
    const local=(name,label,idx='')=>`<button type="button" class="ojp-button ojp-button--plain" data-review-local="${name}" data-index="${idx}">${escape(label)}</button>`;
    let findings=[],questions=[],entries=[],cursor='',scrollback=null,revision=null;
    const run=async fn=>{const seq=++generation;const current=()=>seq===generation && (inline?detailRow.isConnected:dialog.open);
      try{await fn(current);}catch(e){if(current())display(titles[mode],`<p role="alert">${escape(e.message)}</p>`);}
    };
    function result(detail,historical){
      findings=detail.result?.findings||[];
      const ev=detail.evaluation, reviews=detail.reviews||[];
      const ratings={ready:'양호',needs_attention:'확인 필요',action_required:'수정 필요',safety_review:'안전 검토',not_assessable:'판정 어려움'};
      const summary=detail.result?.overall_status?`<p>AI 판정: ${escape(ratings[detail.result.overall_status]||detail.result.overall_status)}</p>`:'';
      display(historical?'이력 상세':'현재 버전 점검 결과',`<p>${escape(reviewStates[ev.state]||ev.state)} · ${escape(ev.updated_at_utc)} UTC</p>${summary}${detail.result?`<p>지적 ${findings.length}개</p><ul>${findings.map((f,i)=>'<li>'+local('finding',f.title,i)+'</li>').join('')}</ul>`:'<p>아직 점검 결과가 없습니다.</p>'}${reviews.length?`<h3>교사 검토 이력</h3><ol>${reviews.map(r=>`<li>${escape(r.review_no)}차 · ${r.decision==='completed'?'완료':'진행 중'} · ${escape(r.created_at_utc)} UTC</li>`).join('')}</ol>`:''}${historical?local('back-history','이력 목록'):''}`);
      scrollback=()=>result(detail,historical);
    }
    async function readDetail(item,current,historical=false){
      const detail=(await api('/worksheet-evaluations/'+item.id)).data;
      if(!current())return;
      if(!validItem(detail?.evaluation,!historical)||detail.evaluation.id!==item.id||detail.evaluation.revision.id!==item.revision.id)throw scopedError();
      result(detail,historical);
    }
    function historyView(){
      display('점검 이력',entries.length?`<ol>${entries.map((e,i)=>'<li>'+local('previous',`버전 ${e.revision.revision_no} · ${reviewStates[e.state]||e.state} · ${e.updated_at_utc} UTC`,i)+'</li>').join('')}</ol>${cursor?local('more','이력 더 보기'):''}`:'<p>기록된 점검이 없습니다.</p>');
    }
    async function historyPage(current){
      const page=await api(listPath('history',cursor));if(!current())return;
      if(!Array.isArray(page.data?.items)||page.data.items.some(e=>!validItem(e,false)))throw scopedError();
      const next=page.meta?.next_cursor||'';
      if(next && next===cursor)throw scopedError();
      entries.push(...page.data.items);cursor=next;historyView();
    }
    const textOf=n=>n?.text??(n?.children||[]).map(textOf).join('');
    const isResponse=n=>['oj_ai_response','hws_response','response_field'].includes(n.type);
    const hasResponse=n=>isResponse(n)||(n.children||[]).some(hasResponse);
    function questionList(nodes){
      for(const n of nodes){
        if(isResponse(n)||n.type==='hws_question'||(n.type==='callout'&&n.tone==='notice'&&n.icon==='idea'&&hasResponse(n)))questions.push(n);
        else if(Array.isArray(n.children))questionList(n.children);
      }
    }
    function questionView(){display('문항 목록',questions.length?`<ol>${questions.map((n,i)=>'<li>'+local('question',textOf(n.children?.find(c=>['h2','h3','p'].includes(c.type)))||n.label||`문항 ${i+1}`,i)+'</li>').join('')}</ol>`:'<p>등록된 문항이 없습니다.</p>');}
    async function questionNode(n,current){
      if(typeof n.text==='string')return escape(n.text);
      if(isResponse(n))return `<fieldset disabled><legend>${escape(n.label||'응답')}</legend><p>${escape(n.help_text)}</p>${(n.constraints?.options||[]).map(o=>'<p>'+escape(o.label)+'</p>').join('')}</fieldset>`;
      if(n.type==='equation')return escape(n.tex);
      if(['img','audio','video','file','oj_ai_drawing'].includes(n.type)){
        if(!validId(n.asset_id))throw scopedError();
        const r=await fetch(root.dataset.apiBase.replace(/\/$/,'')+'/worksheet-assets/'+n.asset_id+'/content?'+new URLSearchParams({source_type:'revision',source_id:w.revision_id}),{credentials:'same-origin',headers:{'X-WP-Nonce':root.dataset.nonce}});
        if(!r.ok)throw Error('첨부 파일을 열 수 없습니다.');
        const blob=await r.blob();if(!current())return '';
        const url=URL.createObjectURL(blob);urls.add(url);
        if(['img','oj_ai_drawing'].includes(n.type))return `<img src="${escape(url)}" alt="${escape(n.alt||'문항 이미지')}">`;
        if(['audio','video'].includes(n.type))return `<${n.type} controls src="${escape(url)}"></${n.type}>`;
        return `<a download href="${escape(url)}">${escape(n.name||'첨부 파일')}</a>`;
      }
      const tag=['p','h2','h3','table','thead','tbody','tr','td','th','ul','ol','li','blockquote'].includes(n.type)?n.type:'div';
      const children=[];for(const child of n.children||[]){if(!current())break;children.push(await questionNode(child,current));}
      return `<${tag}>${children.join('')}</${tag}>`;
    }
    async function latest(current){
      const page=await api(listPath('latest'));if(!current())return null;
      if(!Array.isArray(page.data?.items)||page.data.items.length>1||page.data.items.some(e=>!validItem(e,true)))throw scopedError();
      return page.data.items[0]||null;
    }
    function updateRow(item){
      const checks=JSON.parse(root.dataset.currentChecks).filter(c=>c.worksheet_id!==w.worksheet_id);
      checks.push({worksheet_id:w.worksheet_id,revision_id:item.revision.id,state:item.state,updated_at_utc:item.updated_at_utc});root.dataset.currentChecks=JSON.stringify(checks);
      const row=trigger.closest('tr'),replacement=document.createElement('template');replacement.innerHTML=reviewRows(state.project);
      const updated=replacement.content.querySelector(`tr[data-review-worksheet="${w.worksheet_id}"]`);
      if(row&&updated){row.cells[2].replaceChildren(...updated.cells[2].childNodes);trigger.dataset.mode='result';trigger.textContent='점검 결과';trigger.setAttribute('aria-haspopup','dialog');}
    }
    async function start(current){
      const existing=await latest(current);if(!current())return;
      if(existing){updateRow(existing);cleanup();await rowReview(trigger);return;}
      const consent=(await api('/settings/external-ai-consent')).data?.external_ai_consent?.consent;
      if(!current())return;
      if(consent?.effective!==true||consent.state!=='approved')throw Error('설정에서 외부 AI 처리 동의를 먼저 승인해 주세요.');
      const worksheet=(await api('/worksheets/'+w.worksheet_id)).data?.worksheet;
      if(!current())return;
      if(worksheet?.id!==w.worksheet_id||worksheet.current_revision_id!==w.revision_id)throw scopedError();
      revision=(await api('/worksheet-revisions/'+w.revision_id)).data?.revision;
      if(!current())return;
      if(revision?.id!==w.revision_id||!/^[a-f0-9]{64}$/.test(revision.document_hash))throw scopedError();
      display('점검 실행',`<p>활동지 버전 ${escape(revision.revision_no)}의 문항과 평가 기준을 설정된 외부 AI로 전송합니다.</p><label><input type="checkbox" data-review-ack> 이 활동지의 외부 AI 처리를 확인합니다.</label><button type="button" class="ojp-button ojp-button--primary" data-review-local="enqueue" disabled>확인 후 점검 시작</button>`);
    }
    pane.addEventListener('change',e=>{if(e.target.matches('[data-review-ack]'))pane.querySelector('[data-review-local="enqueue"]').disabled=!e.target.checked;});
    pane.addEventListener('click',e=>{
      const b=e.target.closest('[data-review-local]');if(!b||posting)return;
      const i=Number(b.dataset.index);
      run(async current=>{
        switch(b.dataset.reviewLocal){
          case 'enqueue':{
            if(!canCheck||!revision||!pane.querySelector('[data-review-ack]')?.checked)return;
            posting=true;state.busy=true;b.disabled=true;closeButton.disabled=true;
            try{
              const enqueue=window.OJAIWorksheetEvaluationWorkbench?.enqueueCommand;
              if(typeof enqueue!=='function')throw Error('점검 기능을 불러오지 못했습니다.');
              await api('/worksheet-revisions/'+revision.id+'/commands/evaluate',enqueue(crypto.randomUUID(),revision));
              const item=await latest(current);if(!current())return;
              if(!item){display('점검 요청','<p>요청이 접수되었습니다. 다시 열어 처리 상태를 확인하세요.</p>');return;}
              updateRow(item);
              display('점검 요청',`<p role="status">요청이 접수되었습니다. ${escape(reviewStates[item.state]||item.state)}</p>`);
            }finally{posting=false;state.busy=false;closeButton.disabled=false;}
            break;
          }
          case 'finding':{const f=findings[i];if(f)display(f.title,`<p>${escape(f.rationale)}</p>${(f.evidence||[]).map(x=>x.quote?'<blockquote>'+escape(x.quote)+'</blockquote>':'').join('')}<p>${escape(f.recommendation)}</p>${local('back-result','결과로')}`);break;}
          case 'back-result':scrollback?.();break;
          case 'more':await historyPage(current);break;
          case 'previous':if(entries[i])await readDetail(entries[i],current,true);break;
          case 'back-history':historyView();break;
          case 'question':{const html=await questionNode(questions[i],current);if(current())display('문항 '+(i+1),html+local('back-questions','문항 목록'));break;}
          case 'back-questions':questionView();break;
        }
      });
    });
    pane.textContent='불러오는 중입니다.';
    await run(async current=>{
      if(mode==='run'){await start(current);return;}
      if(mode==='history'){await historyPage(current);return;}
      if(mode==='result'){const item=await latest(current);if(!current())return;if(item)await readDetail(item,current);else display('점검 결과','<p>현재 버전 기록 없음</p>');return;}
      const data=(await api('/worksheet-revisions/'+w.revision_id+'/preview?projection=student')).data;
      if(!current())return;
      const projection=data?.preview?.projection,doc=projection?.student_document;
      if(data?.worksheet_id!==w.worksheet_id||data.revision?.id!==w.revision_id||projection?.kind!=='student'||doc?.schema_id!=='oj_ai.student_document'||!Array.isArray(doc.payload?.nodes))throw scopedError();
      questionList(doc.payload.nodes);questionView();
    });
  }
  function reviewRows(p) {
    const canCheck=root.hasAttribute('data-current-checks');
    const results=new Map(JSON.parse(root.dataset.currentChecks || '[]').map(r=>[r.worksheet_id,r]));
    const rows=p.worksheets.map(w=>{
      const open=(mode,label)=>button('row-review',label,`data-mode="${mode}" data-worksheet="${escape(w.worksheet_id)}" ${mode==='run'?'aria-expanded="false"':'aria-haspopup="dialog"'}`);
      const latest=results.get(w.worksheet_id);
      const check=latest?.revision_id===w.revision_id?latest:null;
      return `<tr data-review-worksheet="${escape(w.worksheet_id)}"><th scope="row">${open('questions',escape(w.title))}<br><small><a class="ojp-action-link" href="${escape(projectUrl(p.project_id,'review',w.worksheet_id))}">개별 화면</a></small></th><td>${pinButton(w)}</td>${canCheck?`<td>${check?escape(reviewStates[check.state]||'상태 확인 필요'):'현재 버전 기록 없음'}${check?.updated_at_utc?`<br><small>${escape(check.updated_at_utc)} UTC</small>`:''}</td><td><div class="actions">${check?open('result','점검 결과'):open('run','점검 실행')}${open('history','이력')}</div></td>`:''}</tr>`;
    }).join('');
    return `<section data-project-review-list><h2>활동지 검토</h2>${rows?`<div class="oj-ai-review-table" data-internal-scroll role="region" tabindex="0" aria-label="활동지 검토 목록 · 열이 많으면 좌우로 이동"><table class="ojp-table table"><thead><tr><th scope="col">활동지</th><th scope="col">연결 기준</th>${canCheck?'<th scope="col">현재 버전 점검</th><th scope="col">점검 작업</th>':''}</tr></thead><tbody>${rows}</tbody></table></div>`:'<p>등록된 활동지가 없습니다.</p>'}</section>`;
  }
  async function showCriteria(worksheetId) {
    let p=state.project;
    if(worksheetId){
      const w=p.worksheets.find(row=>row.worksheet_id===worksheetId);
      const pinned=(await api('/worksheets/'+encodeURIComponent(worksheetId)+'/assessment-project')).data?.project;
      if(!w || !pinned || pinned.project_id!==p.project_id || pinned.revision_id!==w.project_revision_id)throw Error('연결된 기준이 변경되었습니다. 새로고침해 주세요.');
      p=pinned;
    }
    const d=p.configuration, list=items=>items.length?'<ul>'+items.map(i=>'<li>'+i+'</li>').join('')+'</ul>':'<p>등록된 내용 없음</p>';
    dialog.innerHTML=`<header><h2 id="project-dialog-title">${worksheetId?'활동지 연결 기준':'프로젝트 평가 기준'} · ${escape(p.revision_no)}차</h2>${button('close-dialog','닫기','autofocus')}</header><h3>학습 목표</h3>${list(d.learning_goals.map(g=>escape(g.text)))}<h3>성취기준</h3>${list(d.achievement_standards.map(s=>escape([s.code,s.text].filter(Boolean).join(' '))))}<h3>평가 항목 · 총 ${escape(d.total_points)}점</h3>${d.criteria.map(c=>`<section><h4>${escape(c.label)}</h4><p>${escape(c.description)}</p>${list(c.levels.map(l=>escape(l.label)+' · '+escape(l.points)+'점'))}</section>`).join('')}`;
    dialog.showModal();
  }
  function render() {
    if(!state.project){renderList();return;}
    const p=state.project;
    const back=root.querySelector('[data-project-header] [data-return]');
    if(back)back.href=path('projects',p.archived?{list:'archived'}:{});
    const title=root.querySelector('[data-project-title]');if(title)title.textContent=p.title;
    const meta=root.querySelector('[data-project-meta]');if(meta)meta.innerHTML=`${p.archived?'<span class="ojp-badge badge archived">보관됨</span> ':''}${['criteria','overview'].includes(state.stage)?badge(p.state,p.revision_no):''}`;
    const actions=root.querySelector('[data-project-actions]');
    if(actions)actions.innerHTML=state.stage==='overview'?`<details class="oj-ai-task-menu"><summary>평가 관리</summary><div>${button('criteria-info','기준 보기')}${button('copy','이 평가 기준 복사',`data-id="${escape(p.project_id)}"`)}${archiveButton(p)}${button('reload','새로고침')}</div></details>`:'';
    if (!state.worksheetId && p.worksheets.length) state.worksheetId=p.worksheets[0].worksheet_id;
    const picker=root.querySelector('[data-project-selection]');
    const choose=root.dataset.reviewList!=='1' && !['overview','criteria','author'].includes(state.stage) && p.worksheets.length>1;
    picker.innerHTML=choose?`<div class="oj-ai-project-workspace__selection"><label>활동지<select class="ojp-select" aria-label="현재 평가의 활동지" data-project-worksheet-select>${p.worksheets.map(w=>`<option value="${escape(w.worksheet_id)}" ${w.worksheet_id===state.worksheetId?'selected':''}>${escape(w.title)}</option>`).join('')}</select></label></div>`:'';
    content.innerHTML=root.dataset.authorList==='1'?designLibrary(p):root.dataset.reviewList==='1'?reviewRows(p):state.stage==='overview'?overview(p):state.stage==='criteria'?`<div data-stage-content>${criteriaForm()}</div>`:(!p.worksheets.length?'<p class="empty">이 평가에 등록된 활동지가 없습니다.</p>':'');
    window.OJAIWorkflow?.setSelection({projectId:p.project_id,projectTitle:p.title,worksheetId:state.worksheetId});
    window.OJAIWorkflow?.setStage(state.stage);
    mountExceptionScores();
  }
  function criteriaForm() {
    const d=state.draft;
    return `<div class="oj-ai-criteria-workspace ojp-workspace__body"><form class="oj-ai-criteria-form ojp-form-stack" data-criteria-form>
      <section class="ojp-workspace__section"><h2>평가 이름</h2><label class="ojp-field"><span>평가 이름 · 필수</span><input class="ojp-input" data-field="title" value="${escape(state.project.title)}" maxlength="255" required></label></section>
      <section class="ojp-workspace__section"><header class="ojp-workspace__section-heading"><h2>학습 목표</h2>${button('add-goal',icon('plus'),'class="icon" title="학습 목표 추가" aria-label="학습 목표 추가"')}</header>
        ${d.learning_goals.map((g,i)=>`<div class="oj-ai-criteria-entry"><label class="ojp-field"><span>목표 ${i+1}</span><textarea class="ojp-textarea" data-kind="goal" data-index="${i}" maxlength="1000">${escape(g.text)}</textarea></label>${remove('remove-goal','학습 목표 삭제',`data-index="${i}"`)}</div>`).join('')||'<p class="meta">등록된 학습 목표가 없습니다.</p>'}</section>
      <section class="ojp-workspace__section"><header class="ojp-workspace__section-heading"><h2>성취기준</h2>${button('add-standard',icon('plus'),'class="icon" title="성취기준 추가" aria-label="성취기준 추가"')}</header>
        ${d.achievement_standards.map((s,i)=>`<fieldset class="oj-ai-standard-entry"><legend>성취기준 ${i+1}</legend><label class="ojp-field"><span>코드 (선택)</span><input class="ojp-input" data-kind="standard" data-prop="code" data-index="${i}" maxlength="100" value="${escape(s.code)}"></label><label class="ojp-field"><span>성취기준 내용</span><textarea class="ojp-textarea" data-kind="standard" data-prop="text" data-index="${i}" maxlength="2000">${escape(s.text)}</textarea></label>${remove('remove-standard','성취기준 삭제',`data-index="${i}"`)}</fieldset>`).join('')||'<p class="meta">등록된 성취기준이 없습니다.</p>'}</section>
      <section class="ojp-workspace__section"><header class="ojp-workspace__section-heading"><h2>평가 기준</h2><div class="actions">${button('template','공통 기준 가져오기')}${button('add-criterion',icon('plus')+' 평가 항목 추가')}</div></header>${d.criteria.map(criterionForm).join('')||'<p class="meta">등록된 평가 항목이 없습니다.</p>'}</section>
      <footer class="ojp-workspace__footer footer"><div><strong>총점 <span data-total>${escape(d.total_points)}</span>점</strong><span class="meta" data-save-state>${state.dirty?'저장하지 않은 변경':'저장됨'}</span></div><div class="actions">${button('save',icon('save')+' 작업본 저장')}${button('confirm','기준 확정 · 활동지 작성','class="primary"')}</div></footer></form>
      <aside class="ojp-workspace__inspector oj-ai-criteria-history"><h2>기준 변경 이력</h2><ol>${(state.project.history||[]).map(r=>`<li>${badge(r.state,r.revision_no)}<time class="meta">${escape(r.created_at_utc)} UTC</time></li>`).join('')||'<li>아직 변경 이력이 없습니다.</li>'}</ol></aside></div>`;
  }
  function criterionForm(c,i) {
    return `<fieldset class="oj-ai-criterion"><legend>평가 항목 ${i+1}</legend><header class="ojp-workspace__section-heading"><label class="ojp-field"><span>항목 이름</span><input class="ojp-input" data-kind="criterion" data-prop="label" data-index="${i}" maxlength="120" value="${escape(c.label)}"></label>${remove('remove-criterion','평가 항목 삭제',`data-index="${i}"`)}</header><label class="ojp-field"><span>평가 방법</span><textarea class="ojp-textarea" data-kind="criterion" data-prop="description" data-index="${i}" maxlength="1000">${escape(c.description)}</textarea></label><section class="oj-ai-rubric-levels" aria-label="등급별 수행 기준과 점수">${c.levels.map((l,j)=>`<div class="oj-ai-rubric-level"><label class="ojp-field"><span>등급별 수행 기준 ${j+1}</span><textarea class="ojp-textarea" data-kind="level" data-prop="label" data-index="${i}" data-level="${j}" maxlength="500">${escape(l.label)}</textarea></label><label class="ojp-field"><span>점수</span><input class="ojp-input" type="number" min="0" max="100000" step="0.01" data-kind="level" data-prop="points" data-index="${i}" data-level="${j}" value="${escape(l.points)}"></label>${remove('remove-level','등급 삭제',`data-index="${i}" data-level="${j}"`)}</div>`).join('')}<div>${button('add-level','등급 추가',`data-index="${i}"`)}</div></section></fieldset>`;
  }
  function totals(){let sum=0;for(const [i,c] of state.draft.criteria.entries()){c.position=i;for(const [j,l] of c.levels.entries())l.position=j;const max=Math.max(0,...c.levels.map(l=>Math.round(Number(l.points)*100)));c.maximum_points=Number.isFinite(max)?String(max/100):'';sum+=max;}state.draft.total_points=Number.isFinite(sum)?String(sum/100):'';const node=root.querySelector('[data-total]');if(node)node.textContent=state.draft.total_points;}
  function mountExceptionScores() {
    const footer=root.querySelector('[data-criteria-form] > footer');
    if(!footer)return;
    const scores=state.draft.exception_scores||{};
    footer.insertAdjacentHTML('beforebegin',`<section class="band" data-exception-scores><h2>별도 점수</h2><div class="paired">${[['not_submitted','미제출 점수'],['long_absence','장기결석 점수']].map(([key,label])=>`<label>${label}<input class="ojp-input" type="number" min="0" max="${escape(state.draft.total_points)}" step="0.0001" placeholder="미설정" data-kind="exception" data-prop="${key}" value="${escape(scores[key]??'')}"></label>`).join('')}</div></section>`);
  }
  function repaintCriteria(){totals();root.querySelector('[data-stage-content]').innerHTML=criteriaForm();mountExceptionScores();}
  async function save(confirmed) {
    if(!root.querySelector('[data-criteria-form]').reportValidity())return;
    totals(); const title=root.querySelector('[data-field=title]').value.trim();
    const editVersion=state.editVersion;
    const body=command({revision_id:state.project.current_revision_id},{title,configuration:copy(state.draft),state:confirmed?'confirmed':'draft'});
    message();root.setAttribute('aria-busy','true');
    root.querySelector('[data-save-state]').textContent='저장 중';
    try {
      const result=await api('/assessment-projects/'+state.project.project_id+'/revisions',body);
      const laterTitle=state.project.title;
      state.project=result.data.project;state.dirty=state.editVersion!==editVersion;
      if(state.dirty){
        state.project.title=laterTitle;
        render();message('저장했습니다. 이후 추가한 변경 내용은 아직 저장되지 않았습니다.');return;
      }
      state.draft=copy(state.project.configuration);
      if(confirmed)setStage('author');else render();message(confirmed?'평가 기준을 확정했습니다.':'평가 기준 작업본을 저장했습니다.');
    } finally {
      root.removeAttribute('aria-busy');
      const label=root.querySelector('[data-save-state]');if(label)label.textContent=state.dirty?'저장하지 않은 변경':'저장됨';
    }
  }
  function setStage(stage){navigate(projectUrl(state.project.project_id,stage,stage==='author'?'':state.worksheetId));}
  function openDialog(title,body,submit,callback) {
    dialog.innerHTML=`<form method="dialog"><header><h2 id="project-dialog-title">${title}</h2>${button('close-dialog',icon('x'),'class="icon" title="닫기" aria-label="닫기"')}</header>${body}<p class="dialog-error" role="alert"></p><footer class="actions">${button('close-dialog','취소')}<button type="submit" class="ojp-button ojp-button--primary primary">${submit}</button></footer></form>`;
    dialog.querySelector('form').addEventListener('submit',async event=>{
      event.preventDefault();if(state.busy)return;
      const data=new FormData(event.target);
      const controls=[...dialog.querySelectorAll('input,select,textarea,button')].map(control=>[control,control.disabled]);
      const submitButton=dialog.querySelector('[type=submit]');
      const label=submitButton.textContent;
      controls.forEach(([control])=>{control.disabled=true;});
      submitButton.textContent='처리 중';dialog.setAttribute('aria-busy','true');
      dialog.querySelector('.dialog-error').textContent='';state.busy=true;
      try{await callback(data);dialog.close();}
      catch(error){dialog.querySelector('.dialog-error').textContent=error.message;}
      finally{
        state.busy=false;dialog.removeAttribute('aria-busy');
        controls.forEach(([control,disabled])=>{control.disabled=disabled;});
        submitButton.textContent=label;
        if(dialog.open)submitButton.focus();
      }
    });
    dialog.showModal();dialog.querySelector('input,select,textarea')?.focus();
  }
  async function newProject(sourceId=null) {
    let source=null;if(sourceId){const r=await api('/assessment-projects/'+sourceId);source=r.data.project;}
    openDialog(source?'평가 기준 복사':'새 평가',`<label>평가 이름<input class="ojp-input" name="title" required maxlength="255" value="${escape(source?source.title+' 복사':'')}"></label>`,source?'복사':'만들기',async form=>{
      const result=await api('/assessment-projects',command({expected_state:'absent'},{title:form.get('title'),copy_from:source?.project_id||null,source_revision_id:source?.revision_id||null}));
      location.assign(projectUrl(result.data.project.project_id));
    });
  }
  function archiveProject(projectId,archived) {
    const item=state.project||state.items.find(p=>p.project_id===projectId);
    if(!item||item.project_id!==projectId||!Number.isSafeInteger(item.lock_version))throw Error('평가 목록을 새로고침한 뒤 다시 시도해 주세요.');
    openDialog(archived?'평가 보관':'평가 복원',`<p><strong>${escape(item.title)}</strong></p><p>${archived?'활성 목록에서 제외하고 보관함으로 옮깁니다.':'활성 목록으로 되돌립니다.'}</p><p>활동지·제출·평가 기록은 유지됩니다. 진행 중인 배포와 학생의 접근은 변경되지 않습니다.</p>`,archived?'보관':'복원',async()=>{
      const result=await api('/assessment-projects/'+projectId+'/archive',command({lock_version:item.lock_version},{archived}));
      if(state.project){state.project=result.data.project;state.draft=copy(state.project.configuration);state.dirty=false;render();}
      else{state.items=state.items.filter(p=>p.project_id!==projectId);renderList();}
      message(archived?'평가를 보관했습니다.':'평가를 활성 목록으로 복원했습니다.');
      dialog.addEventListener('close',()=>root.querySelector(state.project?`[data-action="${archived?'restore':'archive'}"]`:'[name="project-list-view"]:checked')?.focus(),{once:true});
    });
  }
  async function importTemplate() {
    const r=await api('/settings/rubrics');const subject=r.data?.rubrics?.subjects?.find(s=>s.subject_type==='student_submission');const templates=subject?.revisions?.filter(r=>Array.isArray(r.value?.criteria))||[];
    if(!templates.length)throw Error('가져올 공통 기준이 없습니다.');
    openDialog('공통 기준 가져오기',`<label>기준 버전<select class="ojp-select" name="revision">${templates.map((r,i)=>`<option value="${i}">${r.revision_no}차 · ${escape(r.state==='active'?'사용 중':r.state==='retired'?'이전 버전':'작업본')}</option>`).join('')}</select></label>`,'가져오기',async form=>{
      const chosen=templates[Number(form.get('revision'))];if(!chosen)throw Error('기준을 선택해 주세요.');
      if(state.draft.criteria.length&&!(await ask({title:'평가 항목을 교체할까요?',message:'현재 평가 항목을 선택한 공통 기준의 복사본으로 교체합니다.',confirmLabel:'교체'},'현재 평가 항목을 선택한 공통 기준의 복사본으로 교체할까요?')))return;
      state.draft.criteria=copy(chosen.value.criteria).map(c=>({...c,criterion_id:id(),description:c.description||'',levels:(c.levels||[]).map(l=>({...l,level_key:id()}))}));
      delete state.draft.exception_scores;
      if(chosen.value.exception_scores)state.draft.exception_scores=copy(chosen.value.exception_scores);
      changed();repaintCriteria();
    });
  }
  async function copyWorksheet() {
    const items=[];let cursor='';const seen=new Set();
    do { const r=await api('/worksheets?limit=100'+(cursor?'&cursor='+encodeURIComponent(cursor):''));
      if(!Array.isArray(r.data?.items))throw Error('활동지 목록을 읽지 못했습니다.');
      items.push(...r.data.items);cursor=r.meta?.next_cursor;
      if(cursor&&seen.has(cursor))throw Error('활동지 목록을 다시 불러와 주세요.');seen.add(cursor);
    } while(cursor);
    if(!items.length)throw Error('복사할 활동지가 없습니다.');
    openDialog('기존 활동지 복사',`<label>활동지<select class="ojp-select" name="source">${items.map((w,i)=>`<option value="${i}">${escape(w.title)}</option>`).join('')}</select></label>`,'이 평가에 복사',async form=>{
      const source=items[Number(form.get('source'))];
      const response=await api('/worksheets/'+source.id);const w=response.data.worksheet;
      const r=await api('/assessment-projects/'+state.project.project_id+'/worksheets/copy',command({revision_id:state.project.revision_id},{worksheet_id:w.id,revision_id:w.current_revision_id,state:w.state}));
      navigate(projectUrl(state.project.project_id,'author',r.data.worksheet_id));
    });
  }
  root.addEventListener('input',event=>{
    if(event.target.closest('[data-project-stage-body]'))return;
    const e=event.target; if(e.dataset.field==='search'){state.search=e.value;root.querySelector('[data-list-table]').innerHTML=listTable(filteredItems());return;}
    if(e.dataset.field==='title'){state.project.title=e.value;changed();return;}
    const i=Number(e.dataset.index),j=Number(e.dataset.level),kind=e.dataset.kind;
    if(kind==='goal')state.draft.learning_goals[i].text=e.value;
    else if(kind==='standard')state.draft.achievement_standards[i][e.dataset.prop]=e.value;
    else if(kind==='criterion')state.draft.criteria[i][e.dataset.prop]=e.value;
    else if(kind==='level')state.draft.criteria[i].levels[j][e.dataset.prop]=e.value;
    else if(kind==='exception'){state.draft.exception_scores??={not_submitted:null,long_absence:null};state.draft.exception_scores[e.dataset.prop]=e.value===''?null:e.value;}
    else return;changed();totals();
    root.querySelectorAll('[data-kind="exception"]').forEach(control=>{control.max=state.draft.total_points;});
  });
  root.addEventListener('click',async event=>{
    if(event.target.closest('[data-project-stage-body]'))return;
    const b=event.target.closest('[data-action]');if(!b)return;const action=b.dataset.action;if(state.busy)return;if(action==='close-dialog'){dialog.close();return;}
    try{
      const i=Number(b.dataset.index),j=Number(b.dataset.level);
      if(action==='row-review'){await rowReview(b);return;}
      if(action==='criteria-info'){state.busy=true;try{await showCriteria(b.dataset.worksheet);}finally{state.busy=false;}return;}
      if(action==='share-upload'){await window.OJAssessmentShare.upload('oj-ai-dashboard');return;}
      if(action==='share-download'){await window.OJAssessmentShare.download('oj-ai-dashboard',b.dataset.id);return;}
      if(action==='stage'){if(state.dirty){message('기준 변경 내용을 저장한 뒤 이동해 주세요.',true);return;}setStage(b.dataset.stage);return;}
      if(action==='reload'){if(canLeave())navigate(location.href);return;}
      if(action==='new'||action==='copy'){if(canLeave())await newProject(action==='copy'?b.dataset.id:null);return;}
      if(action==='archive'||action==='restore'){if(document.dispatchEvent(new CustomEvent('ojai:before-navigation',{cancelable:true,detail:{href:location.href}})))archiveProject(b.dataset.id,action==='archive');return;}
      if(action==='template'){await importTemplate();return;}
      if(action==='gradebook-mode'){
        const sheet=state.project.worksheets.find(w=>w.worksheet_id===(b.dataset.worksheet||state.worksheetId));
        if(!sheet)return;
        const route='/worksheets/'+sheet.worksheet_id+'/gradebook-mode';
        b.disabled=true;
        const current=(await api(route)).data.mode;
        const modes={auto:'배포본의 채점 기준에 따라 자동 구분',writing:'작성 전용 활동지 · 성적표에서 제외',graded:'채점용 평가지 · 성적표에 포함'};
        if(!Object.hasOwn(modes,current))throw Error('성적표 구분을 확인할 수 없습니다.');
        openDialog('성적표 반영 설정',`<p><strong>${escape(sheet.title)}</strong></p><label>활동지 구분<select class="ojp-select" name="mode">${Object.entries(modes).map(([key,label])=>`<option value="${key}" ${key===current?'selected':''}>${label}</option>`).join('')}</select></label><p>이 활동지를 배포한 모든 그룹에 적용됩니다. 제출 기록과 점수 공개 상태는 바뀌지 않습니다.</p>`,'저장',async form=>{
          await api(route,command({mode:current},{mode:form.get('mode')}));
          message('성적표 반영 설정을 저장했습니다.');
        });return;
      }
      if(action==='copy-worksheet'){if(document.dispatchEvent(new CustomEvent('ojai:before-navigation',{cancelable:true,detail:{href:location.href}})))await copyWorksheet();return;}
      if(action==='new-worksheet'){
        if(!document.dispatchEvent(new CustomEvent('ojai:before-navigation',{cancelable:true,detail:{href:location.href}})))return;
        openDialog('활동지 추가',`<label>활동지 이름<input class="ojp-input" name="title" maxlength="255" required></label>`,'만들기',async form=>{const r=await api('/assessment-projects/'+state.project.project_id+'/worksheets',command({revision_id:state.project.revision_id},{title:form.get('title')}));navigate(projectUrl(state.project.project_id,'author',r.data.worksheet_id));});return;
      }
      if(action==='save'||action==='confirm'){state.busy=true;b.disabled=true;await save(action==='confirm');return;}
      const d=state.draft;
      if(action==='add-goal')d.learning_goals.push({goal_id:id(),text:''});
      else if(action==='remove-goal')d.learning_goals.splice(i,1);
      else if(action==='add-standard')d.achievement_standards.push({standard_id:id(),code:'',text:''});
      else if(action==='remove-standard')d.achievement_standards.splice(i,1);
      else if(action==='add-criterion')d.criteria.push({criterion_id:id(),label:'',description:'',scope:'submission',maximum_points:'1',position:d.criteria.length,levels:[{level_key:id(),label:'',points:'1',position:0},{level_key:id(),label:'',points:'0',position:1}]});
      else if(action==='remove-criterion')d.criteria.splice(i,1);
      else if(action==='add-level'){if(d.criteria[i].levels.length>=10)throw Error('등급은 최대 10개까지 추가할 수 있습니다.');d.criteria[i].levels.push({level_key:id(),label:'',points:'0',position:d.criteria[i].levels.length});}
      else if(action==='remove-level'){if(d.criteria[i].levels.length<=2)throw Error('등급은 최소 2개가 필요합니다.');d.criteria[i].levels.splice(j,1);}
      else return;
      changed();repaintCriteria();
    }catch(error){message(error.message,true);}finally{state.busy=false;b.disabled=false;}
  });
  root.addEventListener('change', async event => {
    if(event.target.matches('[name="project-list-view"]')) {
      if(!views.some(([key])=>key===event.target.value))return;
      state.listView=event.target.value;state.items=[];
      const url=new URL(location.href);if(state.listView!=='active')url.searchParams.set('list',state.listView);else url.searchParams.delete('list');history.replaceState(null,'',url.href);
      renderList();root.querySelector('[data-list-table]').replaceChildren();root.querySelector('[data-project-meta]').textContent='';message('평가를 불러오는 중입니다.');
      try{if(await loadList()){renderList();message();root.querySelector(`[name="project-list-view"][value="${state.listView}"]`)?.focus();}}
      catch(error){if(event.target.value===state.listView)message(error.message,true);}return;
    }
    if(event.target.matches('[data-project-worksheet-select]')) {
      const chosen=event.target.value;
      if(!state.project.worksheets.some(w=>w.worksheet_id===chosen))return;
      if(canLeave())navigate(projectUrl(state.project.project_id,state.stage,chosen));
      event.target.value=state.worksheetId;return;
    }
  });
  window.addEventListener('beforeunload',event=>{if(state.dirty){event.preventDefault();event.returnValue='';}});
  dialog.addEventListener('cancel',event=>{if(state.busy)event.preventDefault();});
  document.addEventListener('ojai:before-navigation',event=>{if(!canLeave())event.preventDefault();});
  content.addEventListener('submit',event=>event.preventDefault());
  const projectId=query.get('project_id');
  if(projectId&&!validId(projectId)){message('평가 주소가 올바르지 않습니다.',true);return;}
  load(projectId).catch(error=>{
    content.innerHTML=button('reload',icon('refresh-cw')+' 다시 불러오기');
    message(error.message,true);
  });
})();
