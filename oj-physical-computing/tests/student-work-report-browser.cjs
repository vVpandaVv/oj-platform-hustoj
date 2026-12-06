'use strict';
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),http=require('node:http'),{spawn}=require('node:child_process'),{createInterface}=require('node:readline');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||process.env.OJAI_PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(__dirname,'..'),platform=path.resolve(root,'../oj-integration-rebuild/oj-platform');
const pages=buffer=>(buffer.toString('latin1').match(/\/Type\s*\/Page(?![s\w])/g)||[]).length;
(async()=>{
 const php=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'deployment-report.php'),'--bridge'],{stdio:['pipe','pipe','inherit'],windowsHide:true});
 const lines=createInterface({input:php.stdout})[Symbol.asyncIterator]();let browser,server,queue=Promise.resolve();
 function dispatch(route,method='GET',body=null,actor=10,nonce='valid-rest'){
  const job=queue.then(async()=>{php.stdin.write(JSON.stringify([route,method,body,actor,nonce])+'\n');return JSON.parse((await lines.next()).value);});queue=job.then(()=>{},()=>{});return job;
 }
 try{
  const fixture=JSON.parse((await lines.next()).value);
  server=http.createServer(async(req,res)=>{try{
   const url=new URL(req.url,'http://localhost');const send=(status,type,body)=>{res.writeHead(status,{'Content-Type':type});res.end(body);};
   if(url.pathname.startsWith('/api/')){
    let input='';for await(const chunk of req)input+=chunk;
    const [status,body]=await dispatch(url.pathname.slice(5)+url.search,req.method,input?JSON.parse(input):null,10,req.headers['x-wp-nonce']);return send(status,'application/json; charset=utf-8',JSON.stringify(body));
   }
   const resources={'/app.js':root+'/resources/js/physical-assessment.bundle.js','/base.js':root+'/resources/js/physical-computing.js','/base.css':root+'/resources/css/physical-computing.css','/pc.css':root+'/resources/css/physical.css','/platform.css':platform+'/resources/ui/css/oj-ui-system.css','/shell.js':platform+'/resources/ui/js/oj-ui.js'};
   if(resources[url.pathname])return send(200,url.pathname.endsWith('.js')?'application/javascript; charset=utf-8':'text/css',fs.readFileSync(resources[url.pathname]));
   if(url.pathname.startsWith('/fonts/'))return send(200,'font/woff2',fs.readFileSync(platform+'/resources/ui'+url.pathname));
   if(url.pathname!=='/')return send(404,'text/plain','Not found');
   send(200,'text/html; charset=utf-8',`<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/platform.css"><link rel="stylesheet" href="/base.css"><link rel="stylesheet" href="/pc.css"><body class="ojp-app"><div class="ojp-shell"><div class="ojphysical ojpc-assessment" data-oj-physical-assessment data-config='{"mode":"teacher","userId":10,"restUrl":"/api/","nonce":"valid-rest"}'>${fixture.bar}<p data-pc-status></p><main data-pc-content></main></div></div><script src="/shell.js"></script><script src="/base.js"></script><script src="/app.js"></script></body></html>`);
  }catch(e){res.writeHead(500);res.end(JSON.stringify({message:e.message}));}});
  await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));const origin='http://127.0.0.1:'+server.address().port;
  browser=await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH||process.env.CHROME_PATH||process.env.OJAI_BROWSER_EXECUTABLE});
  const context=await browser.newContext({viewport:{width:1366,height:900}}),page=await context.newPage(),errors=[],reads=[];
  page.on('pageerror',e=>errors.push(e.message));page.on('request',r=>{if(/\/receipts\/\d+$/.test(r.url()))reads.push(r.url());});
  const url=origin+'/?deployment_id='+fixture.id+'&view=report';
  async function openNativeReport(){
   const unavailable=page.waitForResponse(response=>/\/students\/\d+\/workflow$/.test(new URL(response.url()).pathname));
   await page.goto(url);const response=await unavailable;assert.equal(response.status(),503,'The isolated PHP fixture explicitly lacks the shared workflow service.');
   const failure=await response.json();assert.equal(typeof failure.message,'string');await page.locator('p.ojpc-dialog-error').filter({hasText:failure.message}).waitFor();
   const summary=page.getByText('기존 보고서·특기사항 기록',{exact:true});await summary.click();assert.equal(await summary.locator('..').getAttribute('open'),'');
  }
  await openNativeReport();
  const bar=page.getByRole('toolbar',{name:'일괄 처리'}),option=bar.getByRole('checkbox',{name:'학생 작성 내용 포함'}),print=bar.getByRole('button',{name:'학생별 보고서 출력'});
  await option.waitFor();assert.equal(await option.isChecked(),false);
  await page.getByRole('checkbox',{name:'실습생 20 선택',exact:true}).check();
  await page.evaluate(()=>{window.print=()=>{};window.__workCalls=[];const render=OJP.reportStudentWork;OJP.reportStudentWork=data=>{window.__workCalls.push(data);return render(data);};});
  const printed=()=>page.locator('[data-ojp-print-root] article.ojp-report-sheet'),appendix=page.locator('[data-ojp-print-root] .ojp-report-sheet--student-work');
  const cleanup=()=>page.evaluate(()=>window.dispatchEvent(new Event('afterprint')));
  await print.click();await printed().first().waitFor({state:'attached'});assert.equal(await printed().count(),1);assert.deepEqual(reads,[]);await cleanup();
  await option.check();await print.click();await appendix.waitFor({state:'attached'});
  assert.equal(reads.length,1);assert(reads[0].endsWith('/deployments/'+fixture.id+'/receipts/'+fixture.submission));assert.equal(await printed().count(),2);
  assert.equal(await appendix.locator('.ojp-report-sheet__student').textContent(),'실습생 20');
  assert((await appendix.textContent()).includes('최신 센서 설명'));assert(!(await appendix.textContent()).includes('비공개 확정 피드백'));await cleanup();
  const stored=await page.evaluate(async route=>(await fetch(route,{headers:{'X-WP-Nonce':'valid-rest'}})).json(),'/api/teacher/assessments/deployments/'+fixture.id+'/receipts/'+fixture.submission);
  // Exercise shared rendering and pagination with only the selected receipt changed.
  const original='// <img src=x onerror=alert(1)>\n'+'basic.pause(20);\n'.repeat(180);
  let mode='long';await context.route(origin+'/api/teacher/assessments/deployments/'+fixture.id+'/receipts/'+fixture.submission,route=>{
   if(mode==='denied')return route.fulfill({status:403,json:{message:'Forbidden'}});
   return route.fulfill({json:{...stored,id:mode==='wrong'?999:fixture.submission,created_at:mode==='time'?'changed':stored.created_at,data:{project:{files:mode==='empty'?{}:{'main.ts':original,'pxt.json':'PRIVATE METADATA','main.blocks':'BLOCK XML'}},explanation:mode==='empty'?'':'Student explanation <script>bad()</script>',referenceProject:'PRIVATE ANSWER',ai:'AI META'}}});
  });
  await print.click();await appendix.waitFor({state:'attached'});assert.equal(await appendix.locator('pre').first().textContent(),original);
  assert.equal(await appendix.locator('img,script').count(),0);assert(!/PRIVATE METADATA|BLOCK XML|PRIVATE ANSWER|AI META/.test(await appendix.textContent()));
  await page.emulateMedia({media:'print'});
  const printGeometry=await appendix.locator('pre').first().evaluate(n=>{const s=getComputedStyle(n);return{width:n.getBoundingClientRect().width,height:n.getBoundingClientRect().height,scroll:n.scrollHeight,font:s.fontSize,lineHeight:s.lineHeight,overflow:s.overflow,maxHeight:s.maxHeight,display:s.display,last:n.textContent.slice(-40)};});
  const longPdf=await page.pdf({format:'A4'}),proofDir=process.env.PHYSICAL_UI_TEST_OUTPUT||path.join(root,'../_notes/verification/clean-workspace-rebuild-20261204/labs/physical/report');fs.mkdirSync(proofDir,{recursive:true});fs.writeFileSync(path.join(proofDir,'native-student-work-long.pdf'),longPdf);
  console.log('Native long-code print geometry',JSON.stringify(printGeometry),'PDF pages',pages(longPdf));
  assert(pages(longPdf)>=4);await page.emulateMedia({media:'screen'});await cleanup();
  for(const state of ['empty','denied']){mode=state;await print.click();await appendix.waitFor({state:'attached'});assert.match(await appendix.textContent(),state==='empty'?/저장된 학생 작성 내용이 없습니다/:/불러오지 못했습니다/);await cleanup();}
  for(const state of ['wrong','time']){mode=state;await print.click();await page.locator('[data-pc-status]').filter({hasText:'보고서와 제출 원문이 달라'}).waitFor();await page.waitForFunction(()=>!document.querySelector('[data-oj-physical-assessment]').hasAttribute('aria-busy'));assert.equal(await printed().count(),0);}
  mode='long';await page.evaluate(()=>{delete window.OJP;const open=window.open;window.open=function(){const w=open.apply(this,arguments);if(w)w.print=()=>{};return w;};});
  const [popup]=await Promise.all([context.waitForEvent('page'),print.click()]);await popup.locator('.ojp-report-sheet--student-work').waitFor();
  assert.equal(await popup.locator('.ojp-report-sheet--student-work pre').first().textContent(),original);assert.equal(await popup.locator('img,script').count(),0);await popup.close();
  await page.setViewportSize({width:390,height:844});await openNativeReport();await option.waitFor();assert.equal(await option.isChecked(),false);
  assert(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  // The same real PHP/SQLite fixture also protects native feedback drafts.
  // Native writes use the actual REST dispatcher; only explicit failure/changed-
  // revision responses below are injected, never a fabricated successful save.
  await page.setViewportSize({width:1280,height:900});
  const roster=await page.evaluate(()=>document.querySelector('[data-oj-physical-assessment]').ojPhysicalAssessment.resultsView.state.items);
  const second=roster.find(item=>item.userId===28);assert(second?.submission);
  const [prepared]=await dispatch('teacher/assessments/submissions/'+second.submission.id+'/review','POST',{revision:second.submission.revision,scores:{reason:30},approveFeedback:false});assert.equal(prepared,200);
  await openNativeReport();
  const field=()=>page.locator('.ojpc-detail [data-pc-feedback]'),pick=id=>page.locator('.ojpc-roster-card__open').filter({hasText:'실습생 '+id});
  const idle=()=>page.waitForFunction(()=>!document.querySelector('[data-oj-physical-assessment]').hasAttribute('aria-busy'));
  const guard=()=>page.getByRole('dialog',{name:'피드백 초안을 저장할까요?',exact:true});
  async function move(id){await pick(id).click();if(await guard().count())await guard().getByRole('button',{name:'저장하지 않고 이동',exact:true}).click();await idle();}
  async function phase(name){await page.locator('nav[data-ojp-teacher-phases="v1"] [data-stage="'+name+'"]').click();await idle();}
  async function openLegacy(){const summary=page.getByText('기존 보고서·특기사항 기록',{exact:true});if(await summary.locator('..').getAttribute('open')===null)await summary.click();}
  await field().fill('학생20 미저장 피드백 A');await pick(28).click();await guard().waitFor();
  await page.keyboard.press('Escape');await idle();assert.equal(await field().inputValue(),'학생20 미저장 피드백 A');
  await move(28);assert.notEqual(await field().inputValue(),'학생20 미저장 피드백 A');await field().fill('학생28 미저장 피드백 B');
  await move(20);assert.equal(await field().inputValue(),'학생20 미저장 피드백 A');
  const feedbackPath='/api/teacher/assessments/submissions/'+fixture.submission+'/feedback';let fault='none',denyRead=false,started,resume;
  await context.route(origin+feedbackPath,async route=>{
   if(fault==='hold'){started();await new Promise(resolve=>{resume=resolve;});return route.fulfill({status:503,json:{message:'저장 실패 주입 · 원본을 바꾸지 않았습니다.'}});}
   if(fault==='denied')return route.fulfill({status:403,json:{message:'학생20 피드백 권한을 회수했습니다.'}});
   return route.continue();
  });
  await context.route(origin+feedbackPath.replace('/feedback',''),route=>denyRead?route.fulfill({status:403,json:{message:'학생20 자료 열람 권한을 회수했습니다.'}}):route.continue());
  fault='hold';const waiting=new Promise(resolve=>{started=resolve;});await page.getByRole('button',{name:'피드백 저장',exact:true}).click();await waiting;
  try{assert(await page.locator('.ojpc-detail .ojpc-feedback-panel textarea').evaluateAll(nodes=>nodes.length===4&&nodes.every(node=>node.disabled)));assert.equal(await field().inputValue(),'학생20 미저장 피드백 A');}finally{resume();}
  await idle();assert.equal(await field().inputValue(),'학생20 미저장 피드백 A');assert(await page.locator('.ojpc-detail .ojpc-feedback-panel textarea').evaluateAll(nodes=>nodes.every(node=>!node.disabled)));
  const [originalStatus,originalRow]=await dispatch('teacher/assessments/submissions/'+fixture.submission);assert.equal(originalStatus,200);assert.equal(originalRow.data.review.feedback,'비공개 확정 피드백','Failed save cannot modify the server original.');
  fault='denied';await page.getByRole('button',{name:'피드백 저장',exact:true}).click();await idle();assert(await field().isDisabled());assert.equal(await field().inputValue(),'학생20 미저장 피드백 A');
  denyRead=true;await move(28);assert.equal(await field().inputValue(),'학생28 미저장 피드백 B');await move(20);
  assert.equal(await page.locator('.ojpc-detail textarea').count(),0,'Denied student selection must clear the previously selected student body.');
  await page.locator('.ojpc-detail .ojpc-dialog-error').filter({hasText:'열람 권한을 회수'}).waitFor();
  denyRead=false;fault='none';await move(20);assert.equal(await field().inputValue(),'학생20 미저장 피드백 A');assert.equal(await field().isDisabled(),false);
  const [concurrentStatus,concurrent]=await dispatch('teacher/assessments/submissions/'+fixture.submission+'/feedback','POST',{revision:originalRow.revision,feedback:'다른 탭에서 저장한 피드백',approve:false});assert.equal(concurrentStatus,200);
  await page.getByRole('button',{name:'피드백 저장',exact:true}).click();await idle();assert.equal(await field().inputValue(),'학생20 미저장 피드백 A');assert.equal(await field().isDisabled(),false);
  const [conflictStatus,conflictRow]=await dispatch('teacher/assessments/submissions/'+fixture.submission);assert.equal(conflictStatus,200);assert.equal(conflictRow.data.review.feedback,'다른 탭에서 저장한 피드백');assert.equal(conflictRow.revision,concurrent.revision,'A real CAS conflict preserves both server original and local draft.');
  // A genuinely new SQLite submission uses the fixture's existing real service
  // and declared runner double; the external execution service is not configured.
  const [submitted,newSubmission]=await dispatch('__fixture/next-submission','POST',{project:originalRow.data.project,explanation:'새 제출판의 센서 설명',submissionKey:'native-feedback-draft-new-submission'},20);assert.equal(submitted,200,JSON.stringify(newSubmission));assert.notEqual(newSubmission.id,fixture.submission);
  const [confirmed]=await dispatch('teacher/assessments/submissions/'+newSubmission.id+'/review','POST',{revision:newSubmission.revision,scores:{reason:29},approveFeedback:false});assert.equal(confirmed,200);
  await phase('assessment');await phase('report');await openLegacy();assert.equal(await field().inputValue(),'','An old submission draft cannot overwrite the new submission.');
  await page.getByRole('button',{name:'보관 피드백 초안 보기',exact:true}).click();
  const archived=page.getByRole('dialog',{name:'이전 판의 피드백 초안',exact:true});assert.match(await archived.getByRole('textbox',{name:'이전 판의 피드백 초안',exact:true}).inputValue(),/학생20 미저장 피드백 A/);assert(await archived.getByRole('textbox').evaluate(node=>node.readOnly));
  await archived.getByRole('button',{name:'닫기',exact:true}).click();assert.equal(await field().inputValue(),'');
  await field().fill('새 제출판의 미저장 피드백');
  await context.route(origin+'/api/teacher/assessments/deployments/'+fixture.id,async route=>{const response=await route.fetch(),data=await response.json();assert.equal(response.status(),200);data.data.sheetRevision++;await route.fulfill({response,json:data});});
  await phase('assessment');await phase('report');await openLegacy();assert.equal(await field().inputValue(),'','A changed pinned rubric revision cannot receive an old draft.');
  await page.getByRole('button',{name:'보관 피드백 초안 보기',exact:true}).click();assert.match(await archived.getByRole('textbox').inputValue(),/새 제출판의 미저장 피드백/);await archived.getByRole('button',{name:'닫기',exact:true}).click();
  await field().fill('새 판에 직접 저장한 피드백');await page.getByRole('button',{name:'피드백 저장',exact:true}).click();await idle();
  const [savedStatus,saved]=await dispatch('teacher/assessments/submissions/'+newSubmission.id);assert.equal(savedStatus,200);assert.equal(saved.data.review.feedback,'새 판에 직접 저장한 피드백');assert.equal(saved.data.review.feedbackApproved,false,'A successful native save never approves or publishes.');assert.equal(saved.state,'confirmed');
  await pick(28).click();await idle();assert.equal(await guard().count(),0,'A successful save clears this version’s dirty state.');await move(20);assert.equal(await field().inputValue(),'새 판에 직접 저장한 피드백');
  await field().fill('이동하면서 저장한 학생20 피드백');await pick(28).click();await guard().getByRole('button',{name:'초안 저장 후 이동',exact:true}).click();await idle();
  assert.match(await page.locator('.ojpc-detail h3').textContent(),/실습생 28/,'Save-and-move must select the requested pupil in the live refreshed workbench.');assert.notEqual(await field().inputValue(),'이동하면서 저장한 학생20 피드백');
  const [movedStatus,moved]=await dispatch('teacher/assessments/submissions/'+newSubmission.id);assert.equal(movedStatus,200);assert.equal(moved.data.review.feedback,'이동하면서 저장한 학생20 피드백');assert.equal(moved.data.review.feedbackApproved,false);assert.equal(moved.state,'confirmed');
  assert.deepEqual(errors,[]);console.log('[physical-student-work-report-browser] passed: real scoped receipt, default off/no fetch, exact student, long escaped appendix, missing/denied, fallback, 390px');
  console.log('[physical-native-feedback-drafts] passed: student isolation, Escape/cancel, pending input lock, failed save, revoked read/write, real CAS conflict, real new submission, pinned-rubric revision, read-only archive, save cleanup/save-and-move, no approval/publication');
 }finally{if(browser)await browser.close();if(server)await new Promise(resolve=>server.close(resolve));php.stdin.end();php.kill();}
})().catch(e=>{console.error(e);process.exitCode=1;});
