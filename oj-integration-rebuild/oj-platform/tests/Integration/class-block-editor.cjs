// Offline DOM test: actual PHP edit/picker/POST/student handlers, no browser or HTTP server.
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {createInterface} = require('node:readline');
const {readFileSync} = require('node:fs');
const path = require('node:path');
const {JSDOM} = require('jsdom');
const php = spawn(process.env.OJ_PHP || 'php',['-d','extension=pdo_sqlite',path.join(__dirname,'../Visual/class-workspace-render.php')],
  {stdio:['pipe','pipe','inherit'],windowsHide:true,env:{...process.env,OJ_CLASS_BLOCK_DOM:'1'}});
const lines=createInterface({input:php.stdout})[Symbol.asyncIterator]();
const request=async (url,body)=>{
  php.stdin.write(JSON.stringify({url,body})+'\n');
  const line=await lines.next(); assert.equal(line.done,false,'PHP fixture returned a response'); return JSON.parse(line.value);
};
const url='/oj-console/classes/205/edit';
(async()=>{
  const dom=new JSDOM((await request(url)).body,{url:'https://fixture.test'+url,runScripts:'outside-only'});
  const w=dom.window, d=w.document, root=d.querySelector('[data-class-blocks]'), form=root.closest('form');
  const dia=root.querySelector('dialog');
  dia.showModal=()=>dia.setAttribute('open','');
  dia.close=()=>{dia.removeAttribute('open');dia.dispatchEvent(new w.Event('close'));};
  let pending;
  w.fetch=async address=>{const u=new URL(address);const r=await (pending=request(u.pathname+u.search));
    return {ok:true,json:async()=>JSON.parse(r.body)};};
  w.eval(readFileSync(path.join(__dirname,'../../resources/features/class-blocks/editor.js'),'utf8'));
  const press=(text,node=dia)=>{const b=[...node.querySelectorAll('button')].find(b=>b.textContent===text);
    assert.ok(b,'button: '+text);assert.equal(b.disabled,false);b.click();};
  const layout=()=>JSON.parse(form.elements.class_blocks.value);
  press('차시 구분 추가',root);dia.querySelector('input').value='실측 수업';press('구성에 반영');
  press('수업 문제 관리',root);
  form.elements.problem_ids.value='305';press('목록에 문제 추가');
  assert.ok(form.elements.namedItem('problem_available_from[305]'));
  form.elements.namedItem('problem_remove[305]').checked=true;press('구성에 반영');
  press('문제 묶음 만들기',root);dia.querySelector('input').value='조건 읽기';
  const boxes=[...dia.querySelectorAll('input[type=checkbox]')];boxes[0].click();boxes[2].click();press('구성에 반영');
  press('활동 추가',root);press('활동 실습실');await pending;await new Promise(r=>setImmediate(r));
  assert.equal(dia.querySelector('[data-ref=foreign]'),null);
  dia.querySelector('[data-ref=r1]').click();dia.querySelector('[data-ref=r2]').click();press('선택한 원본 연결');
  press('활동 추가',root);press('결과 확인');press('구성에 반영');
  const items=()=>[...root.querySelectorAll('[data-block-list] > li')];
  press('↑',items()[2]);
  assert.deepEqual(layout().map(b=>b.type),['unit','activity','problems','results']);
  press('편집',items()[2]);dia.querySelector('input').value='다시 정렬한 묶음';press('구성에 반영');
  press('활동 추가',root);press('함께 읽기');await pending;await new Promise(r=>setImmediate(r));
  const leaf=dia.querySelector('[data-ref=r1]');
  assert.equal(leaf.closest('details').querySelector('summary').textContent,'자료');
  leaf.click();press('선택한 원본 연결');
  press('활동 추가',root);[...dia.querySelectorAll('button')].find(b=>b.textContent.startsWith('공동 프로젝트')).click();
  await pending;await new Promise(r=>setImmediate(r));
  for(const ref of ['r1','r2','generic'])dia.querySelector('[data-ref='+ref+']').click();
  press('선택한 원본 연결');
  assert.deepEqual(layout().at(-1).items.map(it=>it.ref),['r2','generic'],'one selected deployment per group');
  const data=new w.URLSearchParams(new w.FormData(form)).toString();
  const save=await request('/action',data);assert.equal(save.location,url);
  const student=(await request('/classes/205')).body;
  assert.ok(student.includes('다시 정렬한 묶음') && student.includes('/one/studio/r1') && !student.includes('/one/studio/r2'));
  assert.ok(student.includes('내 풀이 결과') && !student.includes('그 밖의 수업 문제') && student.includes('/submit/301?class_id=205'));
  assert.ok(!student.includes('/submit/304?class_id=205') && (await request('/classes/205?type=problems')).body.includes('/submit/304?class_id=205'));
  const loaded=new JSDOM((await request(url)).body).window.document.querySelector('[data-class-blocks]');
  assert.deepEqual(JSON.parse(loaded.dataset.seed).blocks,layout());

  // Exercise non-2xx fetch responses and non-adjacent cursors without changing the saved fixture.
  const row=ref=>({ref,title:ref,kind:'레슨',group_id:0});
  const calls=[];
  let mode='pages', failOnce=true;
  w.fetch=async address=>{
    const params=new URL(address).searchParams,n=Number(params.get('page'));calls.push(n);
    if(mode==='range'){
      if(params.get('scan')==='backward'){
        assert.equal(n,8);
        if(failOnce){failOnce=false;return {ok:false,status:503,json:async()=>({status:'unavailable',trace_id:'reverse'})};}
        return {ok:true,json:async()=>({status:'ok',choices:[{...row('kept'),kind:'실습'}],page:1,next_range:9})};
      }
      assert.ok(n===1 || n===9);
      return {ok:true,json:async()=>(n===1?{status:'ok',choices:[{...row('kept'),kind:'실습'}],page:1,next_range:9}:
        {status:'range',choices:[],page:9,previous_range:8,next_range:17})};
    }
    if(mode==='denied')return {ok:false,status:403};
    if(mode==='empty')return {ok:true,json:async()=>({status:'empty',choices:[],page:1,next_page:null})};
    if(n===3 && failOnce){failOnce=false;return {ok:false,status:503,json:async()=>({status:'unavailable',trace_id:'test-trace'})};}
    return {ok:true,json:async()=>({status:'ok',choices:[row('leaf'+n)],page:n,previous_page:n===3?1:null,next_page:n===1?3:null})};
  };
  const settled=()=>new Promise(r=>setImmediate(r));
  const openReading=async()=>{press('활동 추가',root);press('함께 읽기');await settled();};
  await openReading();dia.querySelector('[data-ref=leaf1]').click();
  press('목차 더 보기');await settled();
  assert.ok(dia.textContent.includes('추적 ID: test-trace') && !dia.textContent.includes('선택할 자료가 없습니다.'));
  press('다시 조회');await settled();
  assert.deepEqual(calls,[1,3,3]);
  assert.ok(dia.querySelector('[data-ref=leaf1]').checked && dia.querySelector('[data-ref=leaf3]'));
  assert.ok(!dia.textContent.includes('다시 조회') && !dia.textContent.includes('목차 더 보기'));
  press('닫기');mode='empty';await openReading();
  assert.ok(dia.textContent.includes('선택할 자료가 없습니다.') && !dia.textContent.includes('다시 조회'));
  press('닫기');mode='denied';await openReading();
  assert.ok(dia.textContent.includes('권한을 요청') && !dia.textContent.includes('다시 조회') && !dia.textContent.includes('추적 ID'));
  assert.ok([...dia.querySelectorAll('[role=status]')].some(s=>s.textContent.includes('관리 권한을 요청')));
  assert.ok(dia.contains(d.activeElement) && !dia.querySelector('[data-ref]'));
  press('닫기');mode='range';failOnce=true;
  press('활동 추가',root);press('활동 실습실');await settled();
  dia.querySelector('[data-ref=kept]').click();
  press('다음 범위 확인');await settled();
  assert.ok(dia.textContent.includes('이 범위에는') && !dia.textContent.includes('자료를 만들거나'));
  assert.ok(![...dia.querySelectorAll('button')].some(b=>['이전','다음'].includes(b.textContent)));
  press('이전 범위 확인');await settled();press('다시 조회');await settled();
  assert.ok(dia.querySelector('[data-ref=kept]').checked);
  assert.deepEqual(calls.slice(-4),[1,9,8,8]);
  press('닫기');
  let resolveFetch;
  w.fetch=()=>new Promise(resolve=>{resolveFetch=resolve;});
  press('활동 추가',root);press('활동 실습실');
  assert.equal(d.activeElement.textContent,'자료 목록');
  const optionalTitle=dia.querySelector('input.ojp-input');
  optionalTitle.focus();
  const sameTitle=ref=>({ref,title:'관측',kind:'실습',context:'환경 / 2장',group:'가반',group_id:101});
  resolveFetch({ok:true,json:async()=>({status:'ok',page:1,next_range:9,choices:['design:12','opaque-a','opaque-b'].map(sameTitle)})});
  await settled();
  assert.equal(d.activeElement,optionalTitle,'finishing an async load does not steal focus from the title field');
  const inputs=[...dia.querySelectorAll('input[data-ref]')],names=inputs.map(c=>c.labels[0].textContent);
  assert.ok(names[0].includes('설계 12번') && names.every(n=>n.includes('환경 / 2장') && n.includes('가반')));
  assert.ok(!names.join(' ').includes('opaque-') && new Set(names).size===3,'same-title controls have useful, unique visible labels');
  inputs.forEach(c=>c.click());
  const removals=()=>[...dia.querySelectorAll('.ojp-block-selected button')];
  assert.equal(new Set(removals().map(b=>b.getAttribute('aria-label'))).size,3);
  removals()[1].click();
  assert.equal(d.activeElement,removals()[1],'removing one of several choices preserves keyboard position');
  press('다음 범위 확인');
  resolveFetch({ok:false,status:403});await settled();
  removals()[0].click();
  assert.ok([...dia.querySelectorAll('button')].find(b=>b.textContent==='선택한 원본 연결').disabled,
    'removing a selection after revocation cannot re-enable linking');
  dom.window.close();console.log('In-place class blocks: picker focus, denial status, labels, pagination, save, reload and student scope passed.');
})().catch(err=>{console.error(err);process.exitCode=1;}).finally(()=>php.stdin.end());
