'use strict';
const assert=require('node:assert/strict'),{spawn}=require('node:child_process'),{once}=require('node:events'),fs=require('node:fs'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const platform=process.env.OJ_PLATFORM_PATH||path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform');
const pdfPages=buffer=>(buffer.toString('latin1').match(/\/Type\s*\/Page(?![s\w])/g)||[]).length;
(async()=>{
 const port='33480',origin='http://127.0.0.1:'+port,id='00000000-0000-4000-8000-000000000002';
 const server=spawn(process.execPath,[path.join(__dirname,'projects-browser-server.cjs')],{env:{...process.env,OCL_PROJECTS_PORT:port,OCL_FIXTURE_GROUP_REPORT:'1'},windowsHide:true,stdio:['ignore','pipe','inherit']});let browser;
 try{
  await Promise.race([once(server.stdout,'data'),once(server,'exit').then(()=>{throw Error('Fixture startup failed');})]);
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
  const context=await browser.newContext(),page=await context.newPage(),errors=[],writes=[],originalReads=[];
  let state='approved',released=false;
  const note='승인한 개인 특기사항 <b>조건문</b> <img src=x onerror=alert(1)>';
  await context.route(origin+'/api/projects/'+id+'/report-sheets?*',async route=>{
   const response=await route.fetch(),data=await response.json();
   data.sheets=data.sheets.map(s=>({...s,note:s.userId===10?note:'다른 학생의 특기사항',noteStatus:s.userId===10?state:'approved',noteReleased:released,releasedAt:released?'2026-11-30 10:00:00':s.releasedAt}));
   await route.fulfill({response,json:data});
  });
  page.on('pageerror',e=>errors.push(e.message));page.on('request',r=>{if(r.method()!=='GET'&&r.url().includes('/api/'))writes.push(r.url());if(r.url().includes('view=submissions'))originalReads.push(r.url());});
  await page.goto(origin+'/teacher?view=assignment&id='+id+'&stage=publish');
  await page.getByRole('alert').filter({hasText:'공통 평가 서비스가 없는 격리 시험입니다.'}).waitFor();
  const legacy=page.locator('details.ocl-legacy-publication');await legacy.locator(':scope > summary').click();assert.equal(await legacy.getAttribute('open'),'');
  const bar=page.getByRole('toolbar',{name:'일괄 처리'}),print=bar.getByRole('button',{name:'학생별 보고서 출력'});
  await bar.getByText('선택 0명 / 전체 3명').waitFor();await page.locator('.ocl-workbench-item').filter({hasText:'김하늘'}).locator('input[type=checkbox]').check();
  assert.equal(await bar.getByRole('checkbox',{name:'학생 작성 내용 포함'}).isChecked(),false);
  await page.addScriptTag({content:fs.readFileSync(path.join(platform,'resources/ui/js/oj-ui.js'),'utf8')});await page.evaluate(()=>{window.print=()=>{};});
  const sheet=page.locator('[data-ojp-print-root] article.ojp-report-sheet'),cleanup=()=>page.evaluate(()=>window.dispatchEvent(new Event('afterprint')));
  const section=()=>sheet.locator('section').filter({has:page.locator('h3').filter({hasText:/^특기사항$/})});
  await print.click();await sheet.waitFor({state:'attached'});
  assert.equal(await sheet.count(),1);assert.equal(await sheet.locator('.ojp-report-sheet__student').textContent(),'김하늘');
  assert.equal(await section().locator('p').textContent(),note);assert.equal(await sheet.locator('b,img').count(),0);assert(!(await sheet.textContent()).includes('다른 학생의 특기사항'));
  assert.match(await sheet.locator('footer').textContent(),/특기사항 승인 · 공개 미포함/);
  await page.emulateMedia({media:'print'});assert.equal(pdfPages(await page.pdf({format:'A4'})),1);await page.emulateMedia({media:'screen'});await cleanup();
  released=true;await print.click();await sheet.waitFor({state:'attached'});assert.match(await sheet.locator('footer').textContent(),/특기사항 승인 · 공개 포함/);await cleanup();
  for(const [status,placeholder]of [['draft','승인 전'],['stale','근거 변경 · 재확인 필요'],['none','작성하지 않음']]){
   state=status;released=false;await print.click();await sheet.waitFor({state:'attached'});
   assert.equal(await section().locator('p').textContent(),placeholder);assert(!(await sheet.textContent()).includes(note));assert.match(await sheet.locator('footer').textContent(),/특기사항 미승인 · 공개 미포함/);await cleanup();
  }
  state='approved';await page.evaluate(()=>{delete window.OJP;const open=window.open;window.open=function(){const w=open.apply(this,arguments);if(w)w.print=()=>{};return w;};});
  const [popup]=await Promise.all([context.waitForEvent('page'),print.click()]);await popup.locator('article.ojp-report-sheet').waitFor();
  assert.equal(await popup.locator('section').filter({has:popup.getByRole('heading',{name:'특기사항',exact:true})}).locator('p').textContent(),note);assert.equal(await popup.locator('b,img').count(),0);await popup.close();
  assert.deepEqual(writes,[],'teacher printing changes no approval or publication');assert.deepEqual(originalReads,[],'printing notes does not opt in to student originals');assert.deepEqual(errors,[]);
  console.log('[report-special-note-browser] passed: current approved note, draft/stale hidden, student isolation, escaped text, publication status, shared/fallback print, one-page PDF, no writes');
 }finally{if(browser)await browser.close();server.kill();await once(server,'exit');}
})().catch(e=>{console.error(e);process.exitCode=1;});
