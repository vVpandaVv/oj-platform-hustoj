'use strict';
const assert=require('node:assert/strict'),{spawn}=require('node:child_process'),{once}=require('node:events'),fs=require('node:fs'),path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||process.env.OJAI_PLAYWRIGHT_MODULE||'playwright');
const platform=process.env.OJ_PLATFORM_PATH||path.resolve(__dirname,'../../oj-integration-rebuild/oj-platform');
const pages=buffer=>(buffer.toString('latin1').match(/\/Type\s*\/Page(?![s\w])/g)||[]).length;
(async()=>{
 const port='33479',origin='http://127.0.0.1:'+port,project='00000000-0000-4000-8000-000000000001';
 const server=spawn(process.execPath,[path.join(__dirname,'projects-browser-server.cjs')],{env:{...process.env,OCL_PROJECTS_PORT:port,OCL_FIXTURE_GROUP_REPORT:'1'},windowsHide:true,stdio:['ignore','pipe','inherit']});
 let browser;
 try{
  await Promise.race([once(server.stdout,'data'),once(server,'exit').then(()=>{throw Error('Fixture startup failed');})]);
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH||process.env.CHROME_PATH||process.env.OJAI_BROWSER_EXECUTABLE});
  const context=await browser.newContext({viewport:{width:1366,height:900}}),page=await context.newPage(),errors=[],originalRequests=[];
  page.on('pageerror',e=>errors.push(e.message));
  let mode='normal';
  const ownText='print("<img src=x onerror=alert(1)>")\n'+'print("long original line")\n'.repeat(180);
  await context.route(origin+'/api/projects/'+project+'/learners/*?view=submissions',async route=>{
   const uid=Number(new URL(route.request().url()).pathname.split('/').pop());originalRequests.push(uid);
   if(mode==='denied')return route.fulfill({status:403,json:{message:'Forbidden'}});
   const id=uid===10?2:1;
   return route.fulfill({json:{submissions:mode==='missing'?[]:[{id:999,userId:uid,snapshot:[{type:'code',role:'work',code:'WRONG ATTEMPT'}]},
    {id,userId:mode==='wrong'?999:uid,attemptNo:mode==='attempt'?2:1,submittedAt:mode==='time'?'changed':(uid===10?'2026-11-23 09:51:00':'2026-11-23 09:41:00'),snapshot:mode==='empty'?[]:[
     {id:'student-code',type:'code',role:'work',code:uid===10?ownText:'OTHER STUDENT ORIGINAL'},
     {id:'answer',type:'text',role:'work',code:'Student answer <script>bad()</script>',outputs:[{text:'AI META'}]},
     {id:'guide',type:'text',role:'guide',code:'TEACHER PROMPT'},
     {id:'locked',type:'code',role:'work',locked:true,code:'PRIVATE ANSWER'},
     {id:'check',type:'code',role:'check',code:'HIDDEN TEST'},
    ],reflection:mode==='empty'?{}:{'q-hard':'Student reflection <b>literal</b>','unknown':'ARBITRARY PRIVATE FIELD'},aiDraft:{secret:'AI META'}}]}});
  });
  const url=origin+'/teacher?view=assignment&id='+project+'&stage=publish';
  async function openNative(url){await page.goto(url);await page.getByRole('alert').filter({hasText:'공통 평가 서비스가 없는 격리 시험입니다.'}).waitFor();const legacy=page.locator(new URL(url).searchParams.get('stage')==='report'?'details.ocl-legacy-report':'details.ocl-legacy-publication');await legacy.locator(':scope > summary').click();assert.equal(await legacy.getAttribute('open'),'');}
  await openNative(url);const bar=page.getByRole('toolbar',{name:'일괄 처리'}),option=bar.getByRole('checkbox',{name:'학생 작성 내용 포함'}),print=bar.getByRole('button',{name:'학생별 보고서 출력'});
  await bar.getByText('선택 0명 / 전체 3명').waitFor();assert.equal(await option.isChecked(),false);
  // Only one student selected; the report endpoint supplies the exact submission id.
  await page.locator('.ocl-workbench-item').filter({hasText:'김하늘'}).locator('input[type=checkbox]').check();
  await page.addScriptTag({content:fs.readFileSync(path.join(platform,'resources/ui/js/oj-ui.js'),'utf8')});
  await page.evaluate(()=>{window.print=()=>{};window.__workCalls=[];const render=OJP.reportStudentWork;OJP.reportStudentWork=data=>{window.__workCalls.push(data);return render(data);};});
  const printed=()=>page.locator('[data-ojp-print-root] article.ojp-report-sheet');
  const cleanup=()=>page.evaluate(()=>window.dispatchEvent(new Event('afterprint')));
  await print.click();await printed().first().waitFor({state:'attached'});assert.equal(await printed().count(),1);assert.deepEqual(originalRequests,[]);assert.equal(await page.evaluate(()=>__workCalls.length),0);await cleanup();
  await option.check();await print.click();await page.locator('[data-ojp-print-root] .ojp-report-sheet--student-work').waitFor({state:'attached'});
  assert.deepEqual(originalRequests,[10]);assert.equal(await printed().count(),2);
  const appendix=page.locator('[data-ojp-print-root] .ojp-report-sheet--student-work');
  assert.equal(await appendix.locator('.ojp-report-sheet__student').innerText(),'김하늘');
  assert.equal(await appendix.locator('pre').first().textContent(),ownText);assert.equal(await appendix.locator('img,script,b').count(),0);
  const text=await appendix.textContent();assert(text.includes('Student answer <script>bad()</script>'));assert(text.includes('Student reflection <b>literal</b>'));
  assert(!/OTHER STUDENT|WRONG ATTEMPT|TEACHER PROMPT|PRIVATE ANSWER|HIDDEN TEST|AI META|ARBITRARY PRIVATE/.test(text));
  await page.emulateMedia({media:'print'});assert(pages(await page.pdf({format:'A4'}))>=4,'long appendix flows beyond the normal sheet');await page.emulateMedia({media:'screen'});await cleanup();
  for(const state of ['empty','missing','denied']){
   mode=state;await print.click();await appendix.waitFor({state:'attached'});
   assert.match(await appendix.textContent(),state==='empty'?/저장된 학생 작성 내용이 없습니다/:/불러오지 못했습니다/);await cleanup();
  }
  for(const state of ['wrong','attempt','time']){
   mode=state;await print.click();await page.getByRole('alert').filter({hasText:'보고서와 제출 원문이 달라'}).waitFor();
   await page.waitForFunction(()=>[...document.querySelectorAll('[role=toolbar] button')].find(b=>b.textContent==='학생별 보고서 출력')?.disabled===false);assert.equal(await printed().count(),0);
  }
  mode='normal';
  // Older core: same escaped DOM appendix, popup fallback, no raw student HTML.
  await page.evaluate(()=>{delete window.OJP;const open=window.open;window.open=function(){const w=open.apply(this,arguments);if(w)w.print=()=>{};return w;};});
  const [popup]=await Promise.all([context.waitForEvent('page'),print.click()]);
  await popup.locator('.ojp-report-sheet--student-work').waitFor();assert.equal(await popup.locator('article.ojp-report-sheet').count(),2);
  assert.equal(await popup.locator('.ojp-report-sheet--student-work pre').first().textContent(),ownText);assert.equal(await popup.locator('img,script').count(),0);
  await popup.emulateMedia({media:'print'});assert(pages(await popup.pdf({format:'A4'}))>=4);await popup.close();
  // Both print action areas expose a default-off control, also on a narrow screen.
  for(const stage of ['publish','report']){
   const id=stage==='report'?'00000000-0000-4000-8000-000000000002':project;
   await page.setViewportSize({width:390,height:844});await openNative(origin+'/teacher?view=assignment&id='+id+'&stage='+stage+'&scheme=dark');
   await page.getByRole('toolbar',{name:'일괄 처리'}).getByRole('checkbox',{name:'학생 작성 내용 포함'}).waitFor();
   assert.equal(await page.getByRole('toolbar').getByRole('checkbox',{name:'학생 작성 내용 포함'}).isChecked(),false);
   assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  }
  assert.deepEqual(errors,[]);console.log('[student-work-report-browser] passed: default off/no fetch, exact student/submission, empty/denied, escaping, long appendix, fallback, 390px');
 }finally{if(browser)await browser.close();server.kill();await once(server,'exit');}
})().catch(e=>{console.error(e);process.exitCode=1;});
