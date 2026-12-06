'use strict';
const assert=require('node:assert/strict'),path=require('node:path'),fs=require('node:fs');
const {spawn}=require('node:child_process'),{createInterface}=require('node:readline');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const root=path.resolve(__dirname,'..'),http=require('node:http'),api='/api/';
(async()=>{
 const php=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'deployment-report.php'),'--bridge'],{stdio:['pipe','pipe','inherit']});
 const lines=createInterface({input:php.stdout})[Symbol.asyncIterator]();let browser,server,queue=Promise.resolve();
 try{
  const fixture=JSON.parse((await lines.next()).value);
  browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||'C:/Users/user/AppData/Local/ms-playwright/chromium-1223/chrome-win64/chrome.exe'});
  const ctx=await browser.newContext(),errors=[];
  ctx.on('page',p=>p.on('pageerror',e=>errors.push(e.message)));
  server=http.createServer(async(req,res)=>{try{
   const u=new URL(req.url,'http://localhost');
   function send(status,type,body){res.writeHead(status,{'Content-Type':type});return res.end(body);}
   if(u.pathname.startsWith(api)){
    let input='';for await(const chunk of req)input+=chunk;
    const job=queue.then(async()=>{
     php.stdin.write(JSON.stringify([u.pathname.slice(api.length)+u.search,req.method,input?JSON.parse(input):null,10,req.headers['x-wp-nonce']])+'\n');
     return JSON.parse((await lines.next()).value);
    });queue=job.then(()=>{},()=>{});const [status,body]=await job;return send(status,'application/json; charset=utf-8',JSON.stringify(body));
   }
   const resources={'/app.js':'resources/js/physical-assessment.bundle.js','/base.js':'resources/js/physical-computing.js','/base.css':'resources/css/physical-computing.css','/pc.css':'resources/css/physical.css','/platform.css':'../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'};
   resources['/shell.js']='../oj-integration-rebuild/oj-platform/resources/ui/js/oj-ui.js';
   if(Object.hasOwn(resources,u.pathname))return send(200,u.pathname.endsWith('.js')?'application/javascript; charset=utf-8':'text/css',fs.readFileSync(path.join(root,resources[u.pathname])));
   if(/^\/fonts\/pretendard\/PretendardVariable\.subset\.\d+\.woff2$/.test(u.pathname))return send(200,'font/woff2',fs.readFileSync(path.join(root,'../oj-integration-rebuild/oj-platform/resources/ui',u.pathname)));
   if(u.pathname!=='/')return send(404,'text/plain','Not found');
   return send(200,'text/html; charset=utf-8',`<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/platform.css"><link rel="stylesheet" href="/base.css"><link rel="stylesheet" href="/pc.css"><div class="ojp-console-layout"><aside class="ojp-console-sidebar"></aside><div class="ojp-console-main"><div class="ojp-shell"><div class="ojphysical ojpc-assessment" data-oj-physical-assessment data-ojp-teacher-workspace="compact" data-config='{"mode":"teacher","restUrl":"/api/","nonce":"valid-rest"}'>${fixture.bar}<p data-pc-status></p><main data-pc-content></main></div></div></div></div><script src="/shell.js"></script><script src="/base.js"></script><script src="/app.js"></script></html>`);
  }catch(e){res.writeHead(500);res.end(JSON.stringify({message:e.message}));}});
  await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const origin='http://127.0.0.1:'+server.address().port;
  const button=(p,name)=>p.getByRole('button',{name,exact:true}), click=async(p,name)=>{await button(p,name).click();await idle(p);};
  const idle=p=>p.waitForFunction(()=>!document.querySelector('[data-oj-physical-assessment]').hasAttribute('aria-busy'));
  async function open(p,inspect){
   p.setDefaultTimeout(30000);await p.goto(origin);
   if(inspect){
    const title=p.getByRole('link',{name:'핀 입력 채점',exact:true});await title.click();
    await p.getByRole('heading',{name:'활동 개요'}).waitFor();assert.match(await p.locator('main').innerText(),/공개 예제/);
    assert.match(await p.locator('main').innerText(),/동작 검사 60점/);await p.goBack();
    await p.getByRole('link',{name:'제출 4건'}).click();await p.getByRole('link',{name:'제출 1건'}).waitFor();
    await p.getByRole('link',{name:'핀 입력 채점',exact:true}).last().click();await p.getByRole('heading',{name:'활동 개요'}).waitFor();
    assert.match(await p.locator('.ojp-page-header').innerText(),/배포본 v2/);await p.goBack();
   }else{await p.getByRole('combobox',{name:'상태',exact:true}).selectOption({label:'배포본'});await idle(p);}
   await p.getByRole('link',{name:'제출 3건'}).click();await idle(p);
   if(inspect){
    const nav=p.getByRole('navigation',{name:'평가 단계'});
    const touch=await p.context().newCDPSession(p);
    for(const width of [1440,320]){
     await touch.send('Emulation.setTouchEmulationEnabled',{enabled:width===320});
     await p.evaluate(mobile=>document.documentElement.dataset.ojpScheme=mobile?'dark':'light',width===320);
     await p.setViewportSize({width,height:800});const stages=nav.locator('button');
     const metrics=await p.locator('[data-ojp-teacher-receipts]').evaluate(list=>{
      const root=list.closest('[data-ojp-teacher-workspace]'),button=list.querySelector('button');
      function read(){return {rows:list.children.length,height:Math.round(list.getBoundingClientRect().height),action:button.offsetHeight,clipped:button.scrollWidth>button.clientWidth+1};}
      root.removeAttribute('data-ojp-teacher-workspace');const before=read();root.dataset.ojpTeacherWorkspace='compact';return {before,after:read(),coarse:matchMedia('(pointer:coarse)').matches};
     });
     assert(metrics.after.rows>1&&metrics.after.height<metrics.before.height,JSON.stringify(metrics));
     assert(!metrics.after.clipped&&metrics.after.action>=(metrics.coarse?44:32),JSON.stringify(metrics));console.log('Physical roster',width,metrics);
     assert.equal(await stages.count(),7);assert.equal(await nav.locator('[aria-current="step"]').getAttribute('aria-label'),'제출 현황');
     assert.equal(await p.locator('[data-ojp-teacher-phases="v1"]').count(),1);
     assert(await nav.evaluate(n=>n.previousElementSibling.matches('.ojp-addon-workbench')&&n.getBoundingClientRect().top>=n.previousElementSibling.getBoundingClientRect().bottom-1));
     assert.equal(await nav.locator('.ojp-step-index,.ojpc-workflow-stage').count(),0);
     const bounds=await stages.evaluateAll(ns=>ns.map(n=>{const r=n.getBoundingClientRect();return [r.left,r.top,r.right,r.height];}));
     assert(bounds.every(([x,y,right,h])=>right>x&&h>0));assert.equal(new Set(bounds.map(b=>Math.round(b[1]))).size,1);
     assert(await nav.evaluate(n=>n.clientWidth<=innerWidth&&document.documentElement.scrollWidth<=innerWidth+1));
    }
    await touch.send('Emulation.setTouchEmulationEnabled',{enabled:false});await touch.detach();
    const history=p.locator('details').filter({has:p.locator('summary',{hasText:'제출 이력'})});
    assert.equal(await p.locator('[data-ojp-teacher-receipts]').count(),1);
    assert(await p.locator('[data-ojp-teacher-receipts]').getByRole('button',{name:'제출 #'+fixture.submission,exact:true}).isVisible());
    assert.equal(await p.locator('[data-ojp-teacher-report]').count(),0);
    assert(!(await history.evaluate(n=>n.open)));assert.equal(await history.locator('article').count(),0);
    await history.locator('summary').click();await history.locator('article').first().waitFor();
    assert(await history.locator('article').count()>1);await history.locator('summary').click();
    assert.equal(await history.locator('article:visible').count(),0);
    const tr=p.locator('li').filter({has:button(p,'제출 #'+fixture.submission)});
    await button(tr,'제출 #'+fixture.submission).click();await tr.getByText('최신 센서 설명',{exact:true}).waitFor();
    assert.equal(await tr.locator('[aria-expanded="true"]').count(),1);assert.equal(await p.locator('li').filter({hasText:'최신 센서 설명'}).count(),1);
    assert(!/비공개 확정 피드백|비밀 입력|다른 배포 근거/.test(await tr.innerText()));
    await button(tr,'제출 #'+fixture.submission).click();assert.equal(await tr.locator('pre').count(),0);
    await button(p,'학생 더 보기').click();
    const pending=p.locator('li').filter({hasText:'실습생 28'});await pending.waitFor();
    const paths=[],track=req=>{if(new URL(req.url()).pathname.startsWith(api))paths.push(new URL(req.url()).pathname);};
    p.on('request',track);
    try{
     await pending.getByRole('button',{name:/제출 #/}).click();await pending.getByText('둘째 페이지 설명',{exact:true}).waitFor();
     assert.equal(paths.length,1);assert.match(paths[0],new RegExp('/deployments/'+fixture.id+'/receipts/[0-9]+$'));
     assert.equal(await p.locator('li').filter({hasText:'둘째 페이지 설명'}).count(),1);
     assert(!/비공개 확정 피드백|비밀 입력|다른 배포 근거/.test(await pending.innerText()));
    }finally{p.off('request',track);}
    await p.setViewportSize({width:1280,height:900});
    assert.equal(await p.locator('[data-pc-score]').count(),0);assert(!/비밀 입력|901/.test(await p.locator('main').innerText()));
   }
   await click(p,'보고서');
   await click(p,'배포 보고서');
   assert.equal(await p.locator('[data-ojp-teacher-report]').count(),1);
   assert(await p.locator('[data-ojp-teacher-report]').getByText('배포 보고서',{exact:true}).isVisible());
   assert.equal(await p.locator('[data-ojp-teacher-receipts]').count(),0);
  }
  const a=await ctx.newPage(),b=await ctx.newPage();
  await b.setViewportSize({width:1600,height:900});await b.goto(origin);await idle(b);
  const widthButton=button(b,'넓게 보기'),shell=b.locator('.ojp-shell');assert.equal(await widthButton.count(),1);
  assert.equal(await widthButton.getAttribute('aria-pressed'),'false');const normal=(await shell.boundingBox()).width;
  await widthButton.click();assert((await shell.boundingBox()).width>normal);await widthButton.click();assert.equal((await shell.boundingBox()).width,normal);
  await click(b,'보관');await click(b,'보관 확인');await b.getByRole('combobox',{name:'상태',exact:true}).selectOption({label:'보관'});await idle(b);await click(b,'복원');await click(b,'복원 확인');
  await b.getByRole('combobox',{name:'상태',exact:true}).selectOption({label:'작업본'});await idle(b);await b.getByRole('link',{name:'핀 입력 채점'}).click();
  const nav=b.getByRole('navigation',{name:'평가 단계'});await button(nav,'배포').click();await idle(b);
  const second=b.locator('.ojpc-row').filter({hasText:'센서 실습반'});await second.getByRole('link',{name:'제출 1건'}).waitFor();
  assert.match(await second.innerText(),/시작 .*UTC/);assert.equal(await b.getByRole('radio').count(),0);
  assert.equal(await b.locator('h1').count(),1);assert.equal(await b.locator('h1').evaluate(n=>getComputedStyle(n).fontSize),'18px');
  assert.equal(await b.locator('.ojp-workbar-switch').evaluate(n=>n.open),false);assert.equal(await b.locator('.ojp-addon-workbench + nav[aria-label="평가 단계"]').count(),1);
  await button(second,'제출 마감').click();await b.getByRole('dialog').getByRole('button',{name:'닫기'}).click();
  await second.getByRole('link',{name:'제출 1건'}).click();await idle(b);
  await click(b,'새로고침');await b.getByText('제출 1건 · 재제출 포함',{exact:true}).waitFor();
  // D-015/D-016: seven phases; 결과 일괄 공개 is the 보고서 phase's primary command, the former release address opens 보고서.
  assert.deepEqual(await nav.locator(':scope > [data-stage]').evaluateAll(n=>n.map(b=>b.getAttribute('aria-label'))),['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서']);
  await button(nav,'보고서').click();await idle(b);
  assert.equal(await b.getByRole('toolbar',{name:'일괄 처리'}).locator('.ojp-button--primary').innerText(),'결과 일괄 공개');assert.equal(await button(b,'학생별 보고서 출력').count(),1);
  const legacy=new URL(b.url());legacy.searchParams.set('view','release');await b.goto(legacy.href);
  await b.getByRole('heading',{name:'학생별 보고서',exact:true}).waitFor();await idle(b);assert.equal(await nav.locator('[aria-current="step"]').getAttribute('aria-label'),'보고서');
  for(const [stage,view] of [['평가','assessment'],['보고서','report'],['제출 현황','receipts']]){
   await button(nav,stage).click();await idle(b);const url=new URL(b.url());assert.equal(url.searchParams.get('deployment_id'),String(fixture.other));assert.equal(url.searchParams.get('view'),view);
   assert.equal(await nav.locator('[aria-current="step"]').getAttribute('aria-label'),stage);assert.equal(await b.getByRole('radio').count(),0);
   await b.reload();await button(nav,stage).waitFor();await idle(b);assert.equal(await nav.locator('[aria-current="step"]').getAttribute('aria-label'),stage);
  }
  const writes=[];b.on('request',req=>{if(req.method()==='POST')writes.push(new URL(req.url()).pathname);});
  await button(nav,'평가').click();await idle(b);assert.equal(await b.getByRole('toolbar',{name:'일괄 처리'}).count(),1);
  await b.locator('[data-pc-score="reason"]').fill('29');
  // D-016: 점수 승인 alone; the feedback bundle stays unapproved and 결과 일괄 공개 says only the score is published.
  await click(b,'점수 승인');assert.match(await b.locator('[data-pc-approval]').innerText(),/점수 승인/);
  await button(nav,'보고서').click();await b.getByRole('heading',{name:'학생별 보고서',exact:true}).waitFor();await idle(b);
  await b.locator('[data-pc-feedback]').fill('둘째 배포 확인');await b.locator('[data-pc-strengths]').fill('핀 연결을 정확히 설명함');await click(b,'피드백 저장');
  assert.match(await b.locator('.ojp-bulk-approve__count').innerText(),/선택 0명 \/ 전체 10명/);
  await button(b.getByRole('toolbar',{name:'일괄 처리'}),'결과 일괄 공개').click();const sheet=b.locator('[data-pc-release-dialog]');await sheet.waitFor();
  assert.match(await sheet.innerText(),/대상 1명, 건너뜀 9명 \(미제출 9명\)\..*피드백이 승인되지 않은 1명은 피드백 없이 공개됩니다/s);
  assert.equal(await sheet.locator('[data-pc-release-notes]').isChecked(),false);
  await button(sheet,'공개').click();const outcome=b.getByRole('dialog',{name:'결과 일괄 공개 결과'});await outcome.waitFor();assert.match(await outcome.innerText(),/성공 1명 · 건너뜀 9명 · 실패 0명/);
  await button(outcome,'닫기').click();await idle(b);assert.match(await b.locator('.ojpc-roster-list').innerText(),/공개/);
  const graded=writes.find(p=>p.endsWith('/review'));assert.ok(graded);assert.deepEqual(writes,[graded,graded.replace(/review$/,'feedback'),graded.replace(/review$/,'release')]);
  assert.equal(new URL(b.url()).searchParams.get('deployment_id'),String(fixture.other));
  await button(nav,'배포').click();await button(second,'제출 마감').click();await button(b.getByRole('dialog'),'마감').click();await idle(b);
  await button(b,'새로고침').click();await idle(b);assert.match(await second.innerText(),/제출 마감/);
  assert.equal(await button(second,'제출 마감').count(),0);assert.equal(await button(b.locator('.ojpc-row').filter({hasText:'회로 실습반'}),'제출 마감').count(),1);
  assert.equal(writes.at(-1),api+'teacher/assessments/deployments/'+fixture.other+'/close');assert.deepEqual(errors,[]);
  console.log('[deployment-flow] shared shell width, archive/restore, two authorized groups, selected deployment survives all four stages and reload, private review then explicit publish, close only selected group');
  if(process.argv.includes('--deployment-only'))return;
  await open(a,true);
  await b.goto(origin+'/?deployment_id='+fixture.id);
  await click(b,'보고서');
  // Per-student report: one A4 page per student, light 1366 and dark 390 without overflow.
  await b.getByRole('heading',{name:'학생별 보고서',exact:true}).waitFor();await idle(b);
  for(const [width,scheme] of [[1366,'light'],[390,'dark']]){
   await b.setViewportSize({width,height:900});await b.emulateMedia({colorScheme:scheme});await b.evaluate(s=>document.documentElement.dataset.ojpScheme=s,scheme);
   assert(await b.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Report overflows at '+width);
   assert(await b.locator('.ojp-bulk-approve').evaluate(n=>n.getBoundingClientRect().right<=innerWidth+1));
   // D-016 follow-up: 특기사항 일괄 승인 sits in the report bar; the bar wraps instead of squeezing the buttons.
   const noteBulk=button(b.locator('.ojp-bulk-approve'),'특기사항 일괄 승인');assert.equal(await noteBulk.count(),1);
   assert(await noteBulk.evaluate(n=>{const r=n.getBoundingClientRect(),bar=n.closest('.ojp-bulk-approve').getBoundingClientRect();return r.right<=bar.right+1&&r.height<64&&n.scrollWidth<=n.clientWidth+1;}),'Note bulk button squeezed at '+width);
   await b.screenshot({path:path.join(root,'../_notes/tmp/d015-report/oj-physical-computing/report-'+width+'.png'),fullPage:true}).catch(()=>{});
  }
  await b.setViewportSize({width:1366,height:900});await b.evaluate(()=>{window.print=()=>{};});await click(b,'학생별 보고서 출력');
  assert.equal(await b.locator('[data-ojp-print-root] .ojp-report-sheet').count(),2);
  assert.deepEqual(await b.locator('[data-ojp-print-root] .ojp-report-sheet').first().locator('h3').allInnerTexts(),['피드백','잘한 점','다음에 해볼 것','종합 의견','특기사항']);
  await b.emulateMedia({media:'print',colorScheme:'light'});const pdf=(await b.pdf({format:'A4'})).toString('latin1');await b.emulateMedia({media:'screen'});
  assert.equal((pdf.match(/\/Type\s*\/Page[^s]/g)||[]).length,2,'One printed page per student');
  console.log('[browser-report] D-016 per-student print: 2 students → 2 A4 pages');
  await b.evaluate(()=>window.dispatchEvent(new Event('afterprint')));await click(b,'배포 보고서');
  assert(await button(a,'저장본 내려받기').isDisabled());await click(a,'활동 근거로 초안 채우기');
  const evidence=a.getByLabel('활동 결과와 근거'),draft=await evidence.inputValue();
  for(const fact of ['micro:bit','센서 (핀 0)','최신 센서 설명','둘째 페이지 설명','미제출 8명','제출 후 미확정 1명','확정 1명','평균 31 / 40점','basic.forever','공개 예제: 통과'])assert(draft.includes(fact),fact);
  assert(!/901|이전 제출 문장|다른 배포 근거/.test(draft));
  await a.getByLabel('관찰한 점').fill('보드 관찰 메모');await a.getByLabel('다음 수업에서 보완할 점').fill('입출력 설명 보완');await click(a,'보고서 저장');
  await b.getByLabel('관찰한 점').fill('충돌 후 보존');await click(b,'보고서 저장');assert.match(await b.locator('[data-pc-status]').innerText(),/다른 창/);assert.equal(await b.getByLabel('관찰한 점').inputValue(),'충돌 후 보존');
  await click(b,'저장본 다시 열기');await click(b,'계속 진행');assert.equal(await b.getByLabel('관찰한 점').inputValue(),'보드 관찰 메모');
  await a.getByLabel('관찰한 점').fill('미저장 값');const transfer=a.waitForEvent('download');await click(a,'저장본 내려받기');
  const file=await transfer,content=fs.readFileSync(await file.path(),'utf8');assert(content.includes('보드 관찰 메모')&&!content.includes('미저장 값'));assert.match(file.suggestedFilename(),/-v1\.txt$/);
  await a.reload();await open(a,false);assert.equal(await a.getByLabel('활동 결과와 근거').inputValue(),draft);
  await a.emulateMedia({colorScheme:'dark'});await a.evaluate(()=>document.documentElement.setAttribute('data-ojp-scheme','dark'));await a.setViewportSize({width:320,height:640});assert(await a.getByLabel('다음 수업에서 보완할 점').isVisible());assert(await a.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Mobile report overflows viewport');
  const dialog=name=>a.getByRole('dialog',{name,exact:true});
  await dialog('배포 보고서').getByRole('button',{name:'닫기'}).click();
  assert.match(await a.locator('.ojpc-note-panel').innerText(),/활동 마감 전/);
  assert.equal(await a.locator('.ojpc-note-panel textarea').count(),0);
  await click(a,'제출 현황');await click(a,'제출 마감');await click(a,'마감');await click(a,'보고서');
  await click(a,'세부 설정');const settings=dialog('세부 설정');await settings.getByLabel('제출 코드').uncheck();await click(a,'설정 저장');
  await click(a,'세부 설정');assert.equal(await settings.getByLabel('제출 코드').isChecked(),false);await settings.getByRole('button',{name:'닫기'}).click();
  async function openPupil(){
   await a.locator('.ojpc-roster-card__open').filter({hasText:'실습생 20'}).click();await idle(a);
  }
  assert.equal(await a.locator('.ojpc-roster-card').count(),10,'The report workbench loads both authorized roster pages');
  await a.locator('.ojpc-roster-card__open').filter({hasText:'실습생 28'}).click();await idle(a);assert.match(await a.locator('.ojpc-note-panel').innerText(),/교사 평가 미확정/);
  await a.locator('.ojpc-roster-card__open').filter({hasText:'실습생 29'}).click();await idle(a);assert.equal(await a.locator('.ojpc-note-panel').count(),0,'Missing submissions have no note editor');
  await openPupil();const note=a.locator('.ojpc-note-panel'),text=note.getByLabel('특기사항 문장');
  await note.locator('summary').filter({hasText:'선택한 근거 원문'}).click();
  assert.match(await text.inputValue(),/최신 센서 설명/);assert.match(await note.innerText(),/공개 예제: 통과/);assert(!/basic.forever|비밀 입력|901/.test(await note.innerText()));
  const sentence='검사 결과를 센서 설명과 대조함.';await text.fill(sentence);
  assert(await button(note,'특기사항 승인').isDisabled());await click(a,'초안 저장');await click(a,'특기사항 승인');
  assert(!await a.locator('main').innerText().then(t=>t.includes(sentence)));await click(a,'보고서에 포함');
  await click(a,'배포 보고서');assert((await dialog('배포 보고서').innerText()).includes(sentence));
  async function download(){const pending=a.waitForEvent('download');await click(a,'저장본 내려받기');return fs.readFileSync(await (await pending).path(),'utf8');}
  assert((await download()).includes(sentence));await dialog('배포 보고서').getByRole('button',{name:'닫기'}).click();await openPupil();assert.equal(await text.inputValue(),sentence);await click(a,'배포 보고서');
  const review=await b.evaluate(async sub=>{const ui=document.querySelector('[data-oj-physical-assessment]').ojPhysicalAssessment,path='teacher/assessments/submissions/'+sub,r=await ui.api(path);return ui.api(path+'/review',{revision:r.revision,scores:{reason:23},feedback:'재확정'});},fixture.submission);
  assert.equal(review.score,83);assert(!(await download()).includes(sentence),'Never export stale records displayed by an already open window');
  await dialog('배포 보고서').getByRole('button',{name:'닫기'}).click();await click(a,'배포 보고서');assert(!(await dialog('배포 보고서').innerText()).includes(sentence));await dialog('배포 보고서').getByRole('button',{name:'닫기'}).click();await openPupil();
  assert.match(await note.innerText(),/근거 변경/);assert.equal(await text.inputValue(),sentence);assert(await button(note,'보고서에 포함').isDisabled());
  // 특기사항 일괄 승인: a stale note is skipped, a re-saved draft is approved through the per-student endpoint, the score stays.
  const noteWrites=[];a.on('request',req=>{if(req.method()==='POST')noteWrites.push(new URL(req.url()).pathname);});
  await button(a.locator('.ojp-bulk-approve'),'특기사항 일괄 승인').click();const skipped=a.getByRole('dialog',{name:'특기사항 일괄 승인 결과'});await skipped.waitFor();
  assert.match(await skipped.innerText(),/실습생 20\s*건너뜀 · 근거 변경 · 재확인 필요/);await skipped.getByRole('button',{name:'닫기'}).click();
  await openPupil();await click(a,'초안 저장');
  await button(a.locator('.ojp-bulk-approve'),'특기사항 일괄 승인').click();let confirmNote=a.getByRole('alertdialog');await confirmNote.waitFor();
  await a.keyboard.press('Escape');await confirmNote.waitFor({state:'hidden'});await idle(a);
  assert.deepEqual(noteWrites,[api+'teacher/assessments/deployments/'+fixture.id+'/records/'+fixture.submission],'Stale skip and cancel send nothing; only the draft save');noteWrites.length=0;
  await button(a.locator('.ojp-bulk-approve'),'특기사항 일괄 승인').click();confirmNote=a.getByRole('alertdialog');await confirmNote.waitFor();
  assert.match(await confirmNote.innerText(),/대상 1명, 건너뜀 9명 \(미제출 8명, 교사 평가 미확정 1명\)/);await button(confirmNote,'특기사항 승인').click();
  const noteOutcome=a.getByRole('dialog',{name:'특기사항 일괄 승인 결과'});await noteOutcome.waitFor();assert.match(await noteOutcome.innerText(),/성공 1명 · 건너뜀 9명 · 실패 0명/);
  assert.deepEqual(noteWrites,[api+'teacher/assessments/deployments/'+fixture.id+'/records/'+fixture.submission]);await noteOutcome.getByRole('button',{name:'닫기'}).click();
  assert.equal(await b.evaluate(async sub=>(await document.querySelector('[data-oj-physical-assessment]').ojPhysicalAssessment.api('teacher/assessments/submissions/'+sub)).score,fixture.submission),83,'Note approval leaves the score');
  await openPupil();assert.match(await note.innerText(),/승인 · 보고서 미포함/);
  assert.deepEqual(errors,[]);console.log('[browser-report] passed: PHP routes + SQLite, mobile, two windows, settings, closed confirmed pupil original/edit/save/approve/include, stale export exclusion');
 }finally{if(browser)await browser.close();if(server)await new Promise(resolve=>server.close(resolve));php.stdin.end();php.kill();}
})().catch(e=>{console.error(e);process.exitCode=1;});
