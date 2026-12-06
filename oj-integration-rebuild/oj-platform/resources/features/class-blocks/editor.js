(() => {
  'use strict';
  const el = (tag, text, cls) => {
    const node = document.createElement(tag);
    if (text !== undefined) node.textContent = text;
    if (cls) node.className = cls;
    return node;
  };
  const button = (text, run, title, primary = false) => {
    const b = el('button', text, 'ojp-button' + (primary ? ' ojp-button--primary' : ''));
    b.type = 'button';
    if (title) { b.title = title; b.setAttribute('aria-label', title); }
    b.addEventListener('click', run);
    return b;
  };
  const field = (title, input) => { const l = el('label', undefined, 'ojp-field'); l.append(el('span',title),input); return l; };
  const heading = text => { const i = el('input', undefined, 'ojp-input'); i.maxLength = 100; i.value = text; return i; };
  const titles = {unit:'차시 구분',problems:'프로그래밍 문제 묶음',activity:'활동',results:'결과 확인'};

  function init(root) {
    const seed = JSON.parse(root.dataset.seed);
    const blocks = seed.blocks, providers = new Map(Object.entries(seed.providers));
    const labels = new Map();
    for (const [p, refs] of Object.entries(seed.labels)) for (const [r, row] of Object.entries(refs)) labels.set(p+'/'+r,row);
    const form = root.closest('form'), dialog = root.querySelector('dialog');
    const body = dialog.querySelector('[data-block-body]'), msg = dialog.querySelector('[data-block-error]');
    const list = root.querySelector('[data-block-list]'), notice = root.querySelector('[data-block-notice]');
    const payload = form.elements.namedItem('class_blocks');
    const ruleDetails = form.querySelector('[data-class-problem-settings]');
    const rules = ruleDetails.querySelector('.ojp-class-problem-editor');
    let sequence = 0, returnTo = null, focusIndex = null;
    let drafts = null, backStep = null;
    const historyKey='classPicker:'+Math.random().toString(36).slice(2);
    let guarded=false, releasing=false;
    // A single same-document entry lets Back unwind the picker without losing the outer form.
    function guardHistory(){
      if(guarded || releasing)return;
      history.pushState({...history.state,classPicker:historyKey},'');guarded=true;
    }
    window.addEventListener('popstate',()=>{
      if(releasing){releasing=false;if(dialog.open)guardHistory();return;}
      if(!guarded || !dialog.open || history.state?.classPicker===historyKey)return;
      guarded=false;
      if(backStep){guardHistory();backStep();}else close();
    });
    const ctl = (action) => root.querySelector('[data-block-'+action+']');
    const labelOf = it => labels.get(it.provider+'/'+it.ref);
    const blocked = it => '사용할 수 없는 자료 · '+it.provider+' · '+it.ref;
    function master() {
      const ids = new Map();
      for (const input of form.querySelectorAll('[name="class_problem_ids[]"]')) {
        const id = Number(input.value), get = name => form.elements.namedItem(name+'['+id+']');
        if (get('problem_remove')?.checked) continue;
        const from = get('problem_available_from')?.value, until = get('problem_available_until')?.value;
        ids.set(id, {id, order:Number(get('problem_order')?.value)||ids.size+1,
          policy:[get('problem_visible')?.checked?'공개':'숨김',from && from+'부터',until && until+'까지'].filter(Boolean).join(' · ')});
      }
      for (const token of (form.elements.namedItem('problem_ids')?.value || '').trim().split(/[\s,]+/)) {
        const id = Number(token);
        if (/^\d+$/.test(token) && Number.isSafeInteger(id) && id>0 && !ids.has(id)) ids.set(id,{id,order:ids.size+1,policy:'새 문제 · 공개'});
      }
      return [...ids.values()].sort((a,b)=>a.order-b.order);
    }
    function close() { dialog.close(); }
    function panel(title) {
      ++sequence;
      backStep = null;
      if (!dialog.open) { returnTo = document.activeElement; dialog.showModal(); guardHistory(); }
      dialog.querySelector('h3').textContent = title;
      dialog.querySelector('[data-block-back]')?.remove();
      if (body.contains(rules)) ruleDetails.append(rules);
      body.replaceChildren(); msg.textContent = '';
    }
    dialog.addEventListener('close', () => {
      if(dialog.open)return;
      ++sequence;
      drafts = null; backStep = null;
      if(guarded && history.state?.classPicker===historyKey){
        guarded=false;releasing=true;history.back();
      }
      if (body.contains(rules)) ruleDetails.append(rules);
      (focusIndex === null ? returnTo : list.children[focusIndex]?.querySelector('[data-edit]') || ctl('add'))?.focus({preventScroll:true});
      focusIndex = null;
    });
    ctl('close').addEventListener('click',close);
    dialog.addEventListener('keydown',event=>{
      if(event.key!=='Escape'||event.isComposing)return;
      event.preventDefault();event.stopPropagation();
      if(!event.repeat){if(backStep)backStep();else close();}
    });
    dialog.addEventListener('cancel',event=>{
      if(backStep){event.preventDefault();backStep();}
    });
    function typeBack(key, snapshot) {
      if(!drafts)return null;
      const back=()=>{drafts.set(key,snapshot());chooser(key);};
      const control=button('활동 종류로 돌아가기',back);
      control.dataset.blockBack='';ctl('close').before(control);
      backStep=back; return back;
    }
    function write() {
      const ids = new Set(master().map(p=>p.id));
      payload.value = JSON.stringify(blocks.map(b => b.type !== 'problems' ? b :
        {...b,items:b.items.filter(i=>ids.has(i.problem))}).filter(b=>b.type!=='problems'||b.items.length));
    }
    function render() {
      list.replaceChildren();
      blocks.forEach((b,i) => {
        const li=el('li'), main=el('div',undefined,'ojp-block-main'), meta=el('small'), ops=el('div',undefined,'ojp-command-group');
        const rows=b.items.map(labelOf), first=rows[0];
        const name=b.title || (b.type==='activity' ? first?.title || blocked(b.items[0]) : titles[b.type]);
        meta.textContent=b.type==='activity' ? [providers.get(b.items[0].provider)||b.items[0].provider,first?.kind,
          b.items.length>1 ? b.items.length+'개 연결' : first?.context || first?.group].filter(Boolean).join(' · ') :
          titles[b.type]+(b.type==='problems'?' · '+b.items.length+'문제':'');
        main.append(meta,el('strong',name));
        if (b.type==='activity' && rows.some(r=>!r)) main.append(el('small','사용할 수 없는 자료 포함'));
        const edit=button('편집',()=>editBlock(i)); edit.dataset.edit='';
        ops.append(edit);
        for (const [d,t,a] of [[-1,'↑','위로 이동'],[1,'↓','아래로 이동']]) {
          const move=button(t,()=>{
            [blocks[i],blocks[i+d]]=[blocks[i+d],blocks[i]];
            render(); list.children[i+d].querySelector('[data-edit]').focus({preventScroll:true});
            notice.textContent=(i+d+1)+'번째로 이동 · 저장 전';
          },name+' '+a);
          move.disabled=!blocks[i+d]; ops.append(move);
        }
        ops.append(button('×',()=>{blocks.splice(i,1);render();(list.children[i]?.querySelector('[data-edit]')||ctl('add')).focus({preventScroll:true});notice.textContent='구성에서 제외 · 저장 전';},name+' 연결 제외'));
        li.append(el('span',String(i+1),'ojp-block-index'),main,ops); list.append(li);
      });
      write();
    }
    function apply(i,block) {
      if (i<0) { blocks.push(block); focusIndex=blocks.length-1; } else { blocks[i]=block; focusIndex=i; }
      render(); notice.textContent='수업 구성 변경 · 저장 전'; close();
    }
    function simple(type,i=-1) {
      panel(titles[type]); const name=heading(drafts?.get(type)?.name ?? blocks[i]?.title ?? (type==='results'?'영역별 풀이 결과':''));
      typeBack(type,()=>({name:name.value}));
      body.append(field(type==='unit'?'차시 제목':'블록 제목',name));
      if (type==='results') body.append(el('p','학생 본인의 수업 문제 묶음별 해결 수'));
      body.append(button('구성에 반영',()=>{ if (!name.value.trim()) {msg.textContent='제목을 입력하세요.';name.focus();return;}
        apply(i,{type,title:name.value.trim(),items:[]}); },null,true)); name.focus({preventScroll:true});
    }
    function bundle(i=-1) {
      panel(i<0?'문제 묶음 만들기':'문제 묶음 편집'); const draft=drafts?.get('problems');
      const name=heading(draft?.name ?? blocks[i]?.title ?? '연습 문제');
      const ids=new Set(draft?.ids ?? blocks[i]?.items.map(it=>it.problem) ?? []);
      const other=new Set(blocks.flatMap((b,j)=>j!==i && b.type==='problems'?b.items.map(it=>it.problem):[]));
      const options=[];
      typeBack('problems',()=>({name:name.value,ids:options.filter(([,c])=>c.checked).map(([id])=>id)}));
      body.append(field('묶음 이름',name));
      for (const p of master()) {
        const c=el('input'); c.type='checkbox'; c.checked=ids.has(p.id); c.disabled=other.has(p.id);
        options.push([p.id,c]); const l=el('label',undefined,'ojp-block-choice');
        l.append(c,el('span','문제 '+p.id+(seed.titles[p.id]?' · '+seed.titles[p.id]:'')+' · '+p.policy+(c.disabled?' · 다른 묶음':'')));body.append(l);
      }
      if (!options.length) body.append(el('p','수업 문제 관리에서 문제를 먼저 추가하세요.'));
      body.append(button('구성에 반영',()=>{const items=options.filter(([,c])=>c.checked&&!c.disabled).map(([problem])=>({problem}));
        if (!items.length||!name.value.trim()) {msg.textContent='묶음 이름과 문제를 선택하세요.';return;}
        apply(i,{type:'problems',title:name.value.trim(),items});},null,true));name.focus({preventScroll:true});
    }
    async function materials(p,i=-1) {
      panel(providers.get(p)||p);
      const key='provider:'+p, draft=drafts?.get(key);
      const picked=draft?.picked ?? new Map((blocks[i]?.items||[]).map(it=>[it.ref,labelOf(it)]));
      const other=new Set(blocks.flatMap((b,j)=>j!==i?b.items.filter(it=>it.provider===p).map(it=>it.ref):[]));
      const name=heading(draft?.name ?? blocks[i]?.title ?? '');
      const readingProvider=p==='readcontents-library';
      const trail=draft?.trail ?? [{ref:'',title:'읽기 주제',page:1}];
      const level=()=>trail[trail.length-1];
      const readingRows=draft?.readingRows ?? new Map(), expanded=draft?.expanded ?? new Set();
      const toTypes=typeBack(key,()=>({name:name.value,picked,trail,readingRows,expanded}));
      const pathNav=el('div',undefined,'ojp-command-group');
      if(readingProvider)body.append(pathNav);
      body.append(field('활동 제목 (선택)',name));
      const selected=el('div'), candidates=el('div'), pager=el('div',undefined,'ojp-command-group');
      const resultTitle=el('h4','자료 목록'), status=el('p');
      resultTitle.tabIndex=-1;
      status.setAttribute('role','status');
      body.append(selected,resultTitle,status,candidates,pager);
      const applyButton=button('선택한 원본 연결',()=>{
        if (!picked.size) {msg.textContent='연결할 원본을 선택하세요.';return;}
        apply(i,{type:'activity',title:name.value.trim(),items:[...picked.keys()].map(ref=>({provider:p,ref}))});
      },null,true);
      body.append(applyButton);
      const denied='이 도구의 수업 자료를 선택할 권한이 없습니다. 관리자에게 도구 관리 권한을 요청하세요.';
      const names=new Map();
      let selectionDenied=true;
      function qualifiers(row) {
        const design=/^design:([1-9]\d*)$/.exec(row.ref);
        return [design?'설계 '+design[1]+'번':row.ref==='workbench'?'기본 실습':row.kind,
          row.group_id?row.group:'',row.context,row.kind==='활동지' && row.group_id?row.ref:'',
          row.due_at?'마감 '+row.due_at:''].filter(Boolean);
      }
      function remember(row) {
        const key=JSON.stringify([row.title,...qualifiers(row)]);
        if(!names.has(key))names.set(key,new Map());
        const refs=names.get(key);
        if(!refs.has(row.ref))refs.set(row.ref,refs.size+1);
        return refs;
      }
      function description(row) {
        const parts=qualifiers(row), refs=remember(row);
        // Opaque refs are not useful spoken names. Number only otherwise indistinguishable items in this picker.
        if(refs.size>1)parts.push('동명 자료 '+refs.get(row.ref)+'번');
        return parts.join(' · ');
      }
      for(const row of picked.values())if(row)remember(row);
      function selection() {
        selected.replaceChildren();
        for (const [ref,row] of picked) {
          const l=el('div',undefined,'ojp-block-selected');
          const label=row?[row.title,description(row)].filter(Boolean).join(' · '):'사용할 수 없는 자료 · '+ref;
          l.append(el('span',label),button('×',()=>{
            const pos=[...picked.keys()].indexOf(ref);
            picked.delete(ref); selection();
            const buttons=selected.querySelectorAll('button');
            (buttons[Math.min(pos,buttons.length-1)]||resultTitle).focus();
          },label+' 선택 해제')); selected.append(l);
        }
        for (const c of candidates.querySelectorAll('input[data-ref]')) c.checked=picked.has(c.dataset.ref);
        applyButton.disabled=selectionDenied||!picked.size;
      }
      async function load(n,backward=false,focusRef='') {
        const seq=++sequence;
        level().page=n; level().backward=backward;
        backStep=toTypes; pathNav.replaceChildren();
        if(trail.length>1) {
          const up=()=>{const child=trail.pop();load(level().page,level().backward,child.ref);};
          backStep=up;
          pathNav.append(button(trail.length===2?'주제 목록으로 돌아가기':'장 목록으로 돌아가기',up),
            el('span',trail.slice(1).map(x=>x.title).join(' / ')));
        }
        resultTitle.textContent='자료 목록'; resultTitle.focus();
        status.textContent='자료 조회 중'; candidates.replaceChildren(); pager.replaceChildren(); msg.textContent='';
        const url=new URL(location.href); url.searchParams.delete('workspace'); url.searchParams.set('class_picker','1');
        url.searchParams.set('provider',p);url.searchParams.set('page',String(n));
        if(readingProvider)url.searchParams.set('browse_parent',level().ref);else url.searchParams.delete('browse_parent');
        if(backward)url.searchParams.set('scan','backward');else url.searchParams.delete('scan');
        let trace='';
        try {
          const reply=await fetch(url,{credentials:'same-origin',headers:{Accept:'application/json'}});
          if(seq!==sequence||!dialog.open)return;
          if(reply.status===403){selectionDenied=true;status.textContent=denied;applyButton.disabled=true;return;}
          const data=await reply.json(); if(seq!==sequence||!dialog.open)return;
          if (!reply.ok) {
            if(data.status==='unavailable' && typeof data.trace_id==='string')trace=data.trace_id;
            throw Error();
          }
          if (!Array.isArray(data.choices)) throw Error();
          selectionDenied=false;
          status.textContent='';
          level().page=data.page;level().backward=false;
          resultTitle.textContent='자료 목록 · '+data.page+'쪽';
          candidates.replaceChildren();
          const groups=new Map();
          const isReading=row=>['주제','장','절','레슨'].includes(row.kind);
          const hierarchical=readingProvider && (trail.length>1 || data.choices.some(row=>row.browse_ref===row.ref));
          if(hierarchical)resultTitle.textContent=['주제 목록','장 목록','레슨 목록'][trail.length-1]+' · '+data.page+'쪽';
          const readingPage=!hierarchical && (readingRows.size>0 || (data.choices.length>0 && data.choices.every(isReading)));
          if(readingPage && readingProvider && data.choices.length){
            status.textContent='전체 목차에서 선택하세요. 주제별 탐색은 읽기자료 업데이트 후 사용할 수 있습니다.';
          }
          if (readingPage) for(const row of data.choices)readingRows.set(row.ref,row);
          for(const row of data.choices)remember(row);
          function branch(path) {
            if (!path.length) return candidates;
            const key=JSON.stringify(path);
            if (!groups.has(key)) {
              const parent=branch(path.slice(0,-1)), details=el('details');
              details.open=expanded.has(key);
              details.addEventListener('toggle',()=>{if(details.isConnected){if(details.open)expanded.add(key);else expanded.delete(key);}});
              details.append(el('summary',path[path.length-1])); parent.append(details); groups.set(key,details);
            }
            return groups.get(key);
          }
          for (const row of readingPage ? readingRows.values() : data.choices) {
            labels.set(p+'/'+row.ref,row);
            const reading=readingPage && isReading(row);
            const worksheet=row.kind==='활동지' && row.group_id>0;
            const key=hierarchical ? row.kind : row.group || row.kind;
            let dest;
            if(reading){
              const path=(row.context || '').split(' / ').filter(Boolean);
              if(row.kind!=='레슨')path.push(row.title);
              dest=branch(path);
            } else if(!groups.has(key)){
              const sect=el('fieldset',undefined,'ojp-fieldset');sect.append(el('legend',key));candidates.append(sect);groups.set(key,sect);
            }
            const c=el('input');c.type=worksheet?'radio':'checkbox';if(worksheet)c.name='block-deployment-'+row.group_id;
            c.dataset.ref=row.ref;c.checked=picked.has(row.ref);c.disabled=other.has(row.ref);
            c.addEventListener('change',()=>{
              if(worksheet)for(const [ref,v] of picked)if(v?.group_id===row.group_id)picked.delete(ref);
              if(c.checked)picked.set(row.ref,row);else picked.delete(row.ref);
              selection();
            });
            const l=el('label',undefined,'ojp-block-choice'), t=el('span');
            t.append(el('strong',reading && row.kind!=='레슨' ? row.title+' 목차 연결' : row.title),
              el('small',[description(row),c.disabled?'이미 연결됨':''].filter(Boolean).join(' · ')));
            l.append(c,t);(dest||groups.get(key)).append(l);
            if(hierarchical && row.browse_ref===row.ref && trail.length<3){
              const open=button(row.title+' 열기',()=>{
                trail.push({ref:row.ref,title:row.title,page:1});load(1);
              });
              open.dataset.browseRef=row.ref;groups.get(key).append(open);
            }
          }
          if (!data.choices.length) {
            status.textContent = data.status === 'range' ? '이 범위에는 선택할 자료가 없습니다.'
              : p === 'oj-ai-dashboard' ? '연결할 활동지가 없습니다. 수업에 연결한 그룹과 AI 활동지의 배포 대상을 확인하세요.'
              : '선택할 자료가 없습니다. 도구에서 자료를 만들거나 수업에 연결된 그룹을 확인하세요.';
          }
          if(!readingPage && data.first_page)pager.append(button('첫 페이지',()=>load(data.first_page)));
          if(!readingPage && data.previous_page)pager.append(button('이전',()=>load(data.previous_page)));
          if(!readingPage && data.previous_range)pager.append(button('이전 범위 확인',()=>load(data.previous_range,true)));
          if(data.choices.length)pager.append(el('span',data.page+'쪽'));
          if(data.next_page)pager.append(button(readingPage?'목차 더 보기':'다음',()=>load(data.next_page)));
          if(data.next_range)pager.append(button('다음 범위 확인',()=>load(data.next_range)));
          selection();
          if(document.activeElement===resultTitle){
            const opened=[...candidates.querySelectorAll('[data-browse-ref]')].find(b=>b.dataset.browseRef===focusRef);
            (opened || candidates.querySelector('[data-browse-ref],summary,input:not(:disabled)'))?.focus({preventScroll:true});
          }
        } catch (_) {
          if(seq!==sequence||!dialog.open)return;
          status.textContent='자료 목록을 불러오지 못했습니다.'+(trace?' 추적 ID: '+trace:'');
          candidates.replaceChildren(button('다시 조회',()=>load(n,backward)));
        }
      }
      selection(); if(providers.has(p))await load(level().page,level().backward);else { resultTitle.focus(); status.textContent='현재 사용할 수 없는 도구입니다.'; }
    }
    function editBlock(i) { const b=blocks[i]; if(b.type==='activity')materials(b.items[0].provider,i);
      else if(b.type==='problems')bundle(i);else simple(b.type,i); }
    function chooser(key) {
      panel('이 수업에 활동 추가');
      const choices=el('div',undefined,'ojp-block-choices');body.append(choices);
      function option(id,label,run){const b=button(label,run);b.dataset.kind=id;choices.append(b);}
      option('problems','프로그래밍 문제 묶음',()=>bundle());
      for(const [p,label] of providers)option('provider:'+p,label,()=>materials(p));
      option('results','결과 확인',()=>simple('results'));option('unit','차시 구분',()=>simple('unit'));
      ([...choices.children].find(b=>b.dataset.kind===key)||choices.firstElementChild).focus({preventScroll:true});
      if(form.elements.namedItem('class_id').value==='0')body.append(el('p','도구 자료는 수업과 연결 그룹을 저장한 뒤 선택할 수 있습니다.'));
    }
    ctl('add').addEventListener('click',()=>{drafts=new Map();chooser();});ctl('bundle').addEventListener('click',()=>bundle());
    ctl('unit').addEventListener('click',()=>simple('unit'));
    function appendProblems() {
      const input=form.elements.namedItem('problem_ids');
      const tokens=input.value.trim().split(/[\s,]+/);
      if(tokens.some(t=>!/^\d+$/.test(t)||!Number.isSafeInteger(Number(t))||Number(t)<1)) {
        msg.textContent='추가할 문제 번호를 확인하세요.';return;
      }
      const host=rules.querySelector('.ojp-class-problem-list');
      const existing=new Set([...host.querySelectorAll('[name="class_problem_ids[]"]')].map(n=>Number(n.value)));
      let order=Math.max(0,...[...host.querySelectorAll('[name^="problem_order["]')].map(n=>Number(n.value)||0));
      for(const id of new Set(tokens.map(Number))) {
        if(existing.has(id))continue;
        const row=el('div',undefined,'ojp-class-problem-row');
        const control=(key,type,value)=>{
          const i=el('input');i.name=key==='id'?'class_problem_ids[]':key+'['+id+']';i.type=type;i.value=value;
          if(type==='number'){i.min='1';i.className='ojp-input';}
          if(type==='datetime-local'){i.step='1';i.className='ojp-input';}
          return i;
        };
        const visible=control('problem_visible','checkbox','1');visible.checked=true;
        row.append(control('id','hidden',id),control('problem_configured','hidden','1'),el('strong','문제 '+id),
          field('순서',control('problem_order','number',++order)),field('공개',visible),
          field('공개 시작',control('problem_available_from','datetime-local','')),
          field('공개 종료',control('problem_available_until','datetime-local','')),
          field('수업에서 제외',control('problem_remove','checkbox','1')));
        host.querySelector('.ojp-empty-state')?.remove();host.append(row);
      }
      input.value='';msg.textContent='문제 목록에 반영했습니다. 수업 저장 전입니다.';
    }
    ctl('rules').addEventListener('click',()=>{panel('수업 문제 관리');body.append(rules,button('목록에 문제 추가',appendProblems),button('구성에 반영',close,null,true));});
    form.addEventListener('submit',e=>{if(dialog.open){e.preventDefault();return;}write();});
    render();payload.disabled=false;ctl('tools').hidden=false;
  }
  document.querySelectorAll('[data-class-blocks]').forEach(init);
})();
