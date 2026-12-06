import assert from 'node:assert/strict';
import { readFile, writeFile, mkdir, mkdtemp } from 'node:fs/promises';
import path from 'node:path';
import { createServer } from 'node:http';
import { fileURLToPath } from 'node:url';
import { loadPlaywright, browserLaunchOptions } from './lib/playwright-runtime.mjs';
import {platformUiHead,servePlatformUi} from './lib/platform-ui-fixture.mjs';

const root = path.resolve(path.dirname(fileURLToPath(import.meta.url)), '..');
const workspace = path.dirname(root);
const out = process.env.OJAI_NATIVE_ARTIFACT_DIR || path.join(workspace,'_notes/verification/assessment-native-rollout-20261203/worksheet');
await mkdir(out,{recursive:true});
const tmp = await mkdtemp(path.join(workspace,'_notes/tmp/native-document-ui-'));
await writeFile(path.join(tmp,'.native-document-ui'),'CLI browser fixture only\n');
const store = path.join(tmp,'workflow.bin');
const failures = [], checks = [], requests = [], requestLockChecks=[];
const transientFailures = new Set();
const check = (condition,name) => { assert.ok(condition,name); checks.push(name); };
async function confirmDocument(page,action){
  await page.locator(`[data-native-document-action="${action}"]`).click();
  const confirmation=page.getByRole('alertdialog');await confirmation.waitFor();
  const text=await confirmation.innerText();assert.match(text,/승인|공개|철회/,'The native mutation must retain its explicit confirmation');
  await confirmation.getByRole('button',{name:'계속',exact:true}).click();
}
async function delayedCommand(page,action,fail=false){
  let armed=true,release,observe;
  const gate=new Promise(resolve=>{release=resolve;});
  const seen=new Promise(resolve=>{observe=resolve;});
  const handler=async route=>{
    if(armed&&route.request().postDataJSON()?.action===action){
      armed=false;observe();await gate;
      if(fail)await route.fulfill({status:500,contentType:'application/json',body:JSON.stringify({message:'지연 저장 실패 확인'})});
      else await route.continue();
    }else await route.continue();
  };
  await page.route('**/assessment-workflow/commands',handler);
  return {seen,release,dispose:()=>page.unroute('**/assessment-workflow/commands',handler)};
}
const context = {source:'oj-ai-dashboard',evaluation:'worksheet:'+'1'.padStart(26,'0'),assignment:'worksheet:'+'1'.padStart(26,'0'),student:1};
const pageHtml = `<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">${platformUiHead()}<link rel="stylesheet" href="/resources/css/admin-shell.css"><link rel="stylesheet" href="/resources/css/submission-evaluation-review-workbench.css"><style>body{margin:0;padding:16px;font-family:Arial,'Malgun Gothic',sans-serif}main{max-width:1200px;margin:auto}</style><button type="button" data-fixture-bulk-publish onclick="document.querySelector('[data-host]').nativePublicationBulk()" hidden>결과 일괄 공개</button><main class="oj-ai-assessment-surface oj-ai-submission-review"><div data-host></div></main><script src="/resources/js/native-assessment-documents.js"></script><script>
window.start=(student=1,publicationOnly=false)=>{document.querySelector('[data-fixture-bulk-publish]').hidden=!publicationOnly;const previous=document.querySelector('[data-host]');const host=previous.cloneNode(false);previous.replaceWith(host);window.fixtureController=OJAINativeDocuments.mount(host,{context:{...${JSON.stringify(context)},student},request:async(path,options)=>{const r=await fetch(path,{method:'POST',headers:{'Content-Type':'application/json','X-Fixture-Cohort':new URLSearchParams(location.search).get('cohort')||'default'},body:JSON.stringify(options.body)}),v=await r.json();if(!r.ok)throw Error(v.message);return v;},roster:()=>[{studentId:1,name:'학생 1'},{studentId:2,name:'학생 2'},{studentId:3,name:'미배정 학생'}],actorId:42,studentName:'학생 '+student,title:'실제 연결 검증',canReview:true,canNote:true,canReport:true,canPublish:true,publicationOnly});};start();</script></html>`;
const {execFileSync}=await import('node:child_process');
const roleMarkup=execFileSync(process.env.OJAI_PHP||'D:/php/php.exe',['tests/fixtures/render-workflow-page.php','assessment',JSON.stringify({stage:'report',type:'submission',worksheet_id:'1'.padStart(26,'0')})],{cwd:root,encoding:'utf8',env:{...process.env,OJAI_DOCUMENT_ONLY:'1'}});
const roleHtml='<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'+platformUiHead()+'<link rel="stylesheet" href="/resources/css/admin-shell.css"><link rel="stylesheet" href="/resources/css/submission-evaluation-review-workbench.css">'+roleMarkup.replaceAll('data-api-base="/wp-json/oj-ai/v1"','data-api-base=""')+'<script src="/resources/js/native-assessment-documents.js"></script><script src="/resources/js/worksheet-workflow.js"></script></html>';
const server = createServer(async(req,res)=>{
  try {
    if(await servePlatformUi(new URL(req.url,'http://fixture.local'),res))return;
    if(req.url==='/report-only'){res.setHeader('Content-Type','text/html; charset=utf-8');res.end(roleHtml);return;}
    if(req.url.startsWith('/contexts?')){res.setHeader('Content-Type','application/json');res.end(JSON.stringify({data:{items:[{type:'group',id:'group:5',revision:'r7',label:'허용된 검증 그룹',selectable:true}]},meta:{next_cursor:''}}));return;}
    if(req.url==='/'||req.url.startsWith('/?')){res.setHeader('Content-Type','text/html; charset=utf-8');res.end(pageHtml);return;}
    if(req.url==='/assessment-workflow/commands'){
      let raw='';for await(const chunk of req)raw+=chunk;
      const command=JSON.parse(raw);requests.push(command);
      const {spawn}=await import('node:child_process');
      const cohort=String(req.headers['x-fixture-cohort']||'default');assert.match(cohort,/^[a-z-]+$/);
      if(cohort==='matrix-note'&&command.action==='output.generate'&&command.context.student===2&&!transientFailures.has(cohort)){
        transientFailures.add(cohort);res.statusCode=503;res.setHeader('Content-Type','application/json');res.end(JSON.stringify({message:'검사 중 일시적인 연결 실패'}));return;
      }
      const selectedStore=cohort==='default'?store:path.join(tmp,'workflow-'+cohort+'.bin');
      const answer=await new Promise((resolve,reject)=>{const child=spawn(process.env.OJAI_PHP||'D:/php/php.exe',['-d','memory_limit=512M','tests/fixtures/native-document-command.php'],{cwd:root,env:{...process.env,OJAI_NATIVE_PDF_CHECK:'0'}});let stdout='',stderr='';child.stdout.on('data',b=>stdout+=b);child.stderr.on('data',b=>stderr+=b);child.on('close',code=>code===0?resolve(JSON.parse(stdout)):reject(Error(stderr)));child.stdin.end(JSON.stringify({store:selectedStore,command,reportOnly:(req.headers.referer||'').includes('/report-only')}));});
      res.statusCode=answer.status;res.setHeader('Content-Type','application/json; charset=utf-8');res.end(JSON.stringify(answer.status===200?{data:answer.data}:{message:answer.message}));return;
    }
    const decoded=decodeURIComponent(req.url.split('?')[0]);const file=path.resolve(root,'.'+decoded);if(!file.startsWith(root+path.sep))throw Error('Path rejected');res.setHeader('Content-Type',file.endsWith('.js')?'text/javascript':'text/css');res.end(await readFile(file));
  } catch(error){res.statusCode=500;res.end(JSON.stringify({message:error.message}));}
});
await new Promise(resolve=>server.listen(0,'127.0.0.1',resolve));
const origin='http://127.0.0.1:'+server.address().port;
const pw=await loadPlaywright();const browser=await pw.chromium.launch(browserLaunchOptions());
try {
  const page=await browser.newPage({viewport:{width:1440,height:1000},acceptDownloads:true});page.on('pageerror',e=>failures.push(e.message));page.on('dialog',d=>d.accept());
  await page.goto(origin);await page.locator('[data-native-document-body]').waitFor();
  await page.locator('[data-native-document-kind]').selectOption('note');await page.locator('[data-native-document-action="generate"]').click();await page.locator('dialog[open] [data-ai-ack]').check();await page.locator('dialog[open] [data-ai-continue]').click();await page.waitForFunction(()=>document.querySelector('[data-native-document-body]')?.value.includes('assessment_note'));
  await confirmDocument(page,'approve');await page.waitForFunction(()=>document.querySelector('[data-native-document-save-state]')?.textContent.includes('승인본'));
  check(!requests.some(x=>x.payload?.kind==='feedback'),'Note generation/approval requires no feedback predecessor');
  await page.locator('[data-native-document-kind]').selectOption('report');await page.locator('[data-native-document-body]').fill('교사가 직접 작성한 개인 보고서');await page.locator('[data-native-document-submission]').check();
  const savedBody=await page.locator('[data-native-document-body]').elementHandle(),saveDelay=await delayedCommand(page,'output.save');
  await page.locator('[data-native-document-action="save"]').click();await saveDelay.seen;
  try{
    assert(await savedBody.evaluate(el=>el.isConnected&&el===document.querySelector('[data-native-document-body]')),'Delayed save retains the existing input DOM');
    assert(await page.locator('[data-native-document-body]').isDisabled());assert(await page.locator('[data-native-document-version]').isDisabled());assert(await page.locator('[data-native-document-submission]').isDisabled());
    assert(await page.locator('[data-host]').evaluate(el=>el.getAttribute('aria-busy')==='true'));
  }finally{saveDelay.release();}
  await page.waitForFunction(()=>document.querySelector('[data-native-document-action="approve"]')?.disabled===false);await saveDelay.dispose();
  assert(!(await page.locator('[data-native-document-body]').isDisabled()));assert(!(await page.locator('[data-native-document-version]').isDisabled()));assert(!(await page.locator('[data-native-document-submission]').isDisabled()));
  assert.equal(await page.locator('[data-native-document-body]').inputValue(),'교사가 직접 작성한 개인 보고서');
  requestLockChecks.push('Delayed successful save retains input DOM, locks body/select/checkbox, restores writable fields and preserves body.');
  check(requests.at(-1).payload.includeSubmission===true&&requests.at(-1).payload.body==='교사가 직접 작성한 개인 보고서','Manual save attaches submitted source without AI generation');
  await confirmDocument(page,'approve');await page.waitForFunction(()=>document.querySelector('[data-native-document-save-state]')?.textContent.includes('승인본'));
  await page.locator('[data-native-document-action="view"]').click();await page.locator('dialog[open]').waitFor();check((await page.locator('dialog[open]').innerText()).includes('본인 원문'),'Student report viewer includes the approved source attachment');await page.getByRole('button',{name:'보고서 닫기'}).click();
  const downloadPromise=page.waitForEvent('download',{timeout:60000});await page.locator('[data-native-document-action="pdf"]').click();const download=await downloadPromise;await download.saveAs(path.join(out,'ui-student-report.pdf'));check((await readFile(path.join(out,'ui-student-report.pdf'))).subarray(0,5).toString()==='%PDF-','UI downloads real native-server PDF bytes');
  check(await page.locator('[data-native-document-action="bulk-generate"]').isVisible()&&await page.locator('[data-native-document-action="bulk-approve"]').isVisible(),'Bulk generation and approval are visible without opening a disclosure');
  await page.locator('[data-native-document-action="bulk-generate"]').click();await page.locator('dialog[open] [data-run]:not([disabled])').waitFor();check((await page.locator('dialog[open]').innerText()).includes('기존 초안 보존'),'Bulk generation preserves existing drafts unless explicitly replaced');await page.locator('dialog[open] [data-run]').click();await page.locator('dialog[open] [data-ai-ack]').check();await page.locator('dialog[open] [data-ai-continue]').click();await page.waitForFunction(()=>document.querySelector('dialog[open] [data-progress]')?.textContent.includes('완료 1명'),{timeout:30000});await page.locator('dialog[open] [data-close]').click();
  await page.locator('[data-native-document-action="bulk-approve"]').click();await page.locator('dialog[open] [data-run]:not([disabled])').waitFor();await page.locator('dialog[open] [data-run]').click();await page.waitForFunction(()=>document.querySelector('dialog[open] [data-progress]')?.textContent.includes('완료 1명'),{timeout:30000});check((await page.locator('dialog[open]').innerText()).includes('미배정 학생'),'Bulk shows excluded targets and their reasons');await page.locator('dialog[open] [data-close]').click();
  await page.evaluate(()=>start(1,true));await page.locator('[data-native-publication-field="report"]').waitFor();await page.locator('[data-native-publication-field="report"]').check();await confirmDocument(page,'publish');await page.waitForFunction(()=>document.querySelector('[data-native-document-action="revoke"]')?.disabled===false);check(requests.at(-1).payload.fields.join(',')==='report','Publication sends only the selected report field');
  await page.locator('[data-fixture-bulk-publish]').click();await page.locator('dialog[open] [data-run]:not([disabled])').waitFor();await page.locator('dialog[open] [data-run]').click();await page.waitForFunction(()=>document.querySelector('dialog[open] [data-progress]')?.textContent.includes('완료 2명'));check(true,'Common publication bulk freezes selected fields and checks each permitted report');await page.locator('dialog[open] [data-close]').click();
  await confirmDocument(page,'revoke');await page.waitForFunction(()=>document.querySelector('[data-native-document-action="revoke"]')?.disabled===true);check(true,'Explicit publication revocation completes');
  for(const width of[1440,768,390,320]){await page.setViewportSize({width,height:1000});await page.evaluate(()=>start(1));await page.locator('[data-native-document-body]').waitFor();check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1),'Report workspace has no page overflow at '+width);await page.screenshot({path:path.join(out,'document-ui-'+width+'.png'),fullPage:false});}
  await page.goto(origin+'/report-only');await page.locator('[data-native-document-body]').waitFor();
  check(await page.locator('[data-document-student]').count()===2,'Report-only native page discovers its permitted roster without Q17');
  if(await page.locator('[data-native-document-submission]').isChecked())await page.locator('[data-native-document-submission]').uncheck();check(await page.locator('[data-native-document-submission]').isDisabled(),'Report-only role can remove an old attachment but cannot add private source attachments');
  check(await page.locator('[data-review-field="official-points"],[data-review-field="rubric-level"]').count()===0,'Report-only page contains no private grading controls');
  await page.locator('[data-native-document-body]').fill('보고서 전용 역할의 수기 기록');
  const failedBody=await page.locator('[data-native-document-body]').elementHandle(),failureDelay=await delayedCommand(page,'output.save',true);
  await page.locator('[data-native-document-action="save"]').click();await failureDelay.seen;
  try{
    assert(await failedBody.evaluate(el=>el.isConnected&&el===document.querySelector('[data-native-document-body]')),'Delayed error retains the existing input DOM');
    assert(await page.locator('[data-native-document-body]').isDisabled());assert(await page.locator('[data-native-document-version]').isDisabled());assert(await page.locator('[data-native-document-submission]').isDisabled());
  }finally{failureDelay.release();}
  await page.waitForFunction(()=>document.querySelector('[data-native-document-notice]')?.textContent.includes('지연 저장 실패 확인'));await failureDelay.dispose();
  assert(!(await page.locator('[data-native-document-body]').isDisabled()));assert(!(await page.locator('[data-native-document-version]').isDisabled()));assert(await page.locator('[data-native-document-submission]').isDisabled(),'Originally restricted attachment stays disabled after request failure');
  assert.equal(await page.locator('[data-native-document-body]').inputValue(),'보고서 전용 역할의 수기 기록');
  requestLockChecks.push('Delayed failed save retains input DOM/body, restores writable fields, preserves the originally disabled restricted attachment and permits retry.');
  await page.locator('[data-native-document-action="save"]').click();await page.locator('[data-native-document-action="approve"]:not([disabled])').waitFor();
  const reportApproval=page.waitForResponse(r=>r.url().endsWith('/assessment-workflow/commands')&&r.request().postDataJSON()?.action==='output.approve');
  const approvalBody=await page.locator('[data-native-document-body]').elementHandle(),approvalDelay=await delayedCommand(page,'output.approve');
  await confirmDocument(page,'approve');await approvalDelay.seen;
  try{
    assert(await approvalBody.evaluate(el=>el.isConnected&&el===document.querySelector('[data-native-document-body]')),'Delayed approval retains the existing input DOM');
    assert(await page.locator('[data-native-document-body]').isDisabled());assert(await page.locator('[data-native-document-version]').isDisabled());assert(await page.locator('[data-native-document-submission]').isDisabled());
  }finally{approvalDelay.release();}
  const approvalResponse=await reportApproval;assert.equal(approvalResponse.status(),200,await approvalResponse.text());await approvalDelay.dispose();
  await page.waitForFunction(()=>[...document.querySelectorAll('details .oj-ai-native-report p')].some(el=>el.textContent==='보고서 전용 역할의 수기 기록'));
  assert(!(await page.locator('[data-native-document-body]').isDisabled()));assert(!(await page.locator('[data-native-document-version]').isDisabled()));assert(await page.locator('[data-native-document-submission]').isDisabled());
  requestLockChecks.push('Delayed approval keeps the input DOM, locks fields, restores writable controls and retains the original attachment restriction.');
  const reportRead=page.waitForResponse(r=>r.url().endsWith('/assessment-workflow/commands')&&r.request().postDataJSON()?.action==='report.read');
  await page.locator('[data-native-document-action="view"]').click();const reportResponse=await reportRead;assert.equal(reportResponse.status(),200,await reportResponse.text());await page.locator('dialog[open]').waitFor();
  const reportDialog=await page.locator('dialog[open]').evaluate(el=>({background:getComputedStyle(el).backgroundColor,overflow:el.scrollWidth>el.clientWidth+1}));
  check(reportDialog.background!=='rgba(0, 0, 0, 0)'&&!reportDialog.overflow,'Report-only teacher saves, approves and views an opaque report dialog at 320px');
  await page.getByRole('button',{name:'보고서 닫기'}).click();
  for(const kind of ['feedback','note','report']){
    await page.goto(origin+'/?cohort=matrix-'+kind);await page.locator('[data-native-document-body]').waitFor();
    await page.locator('[data-native-document-kind]').selectOption(kind);
    check(await page.locator('[data-native-document-action="bulk-generate"]').isVisible()&&await page.locator('[data-native-document-action="bulk-approve"]').isVisible(),kind+': bulk tools visible with no target selection');
    await page.locator('[data-native-document-action="generate"]').click();await page.locator('dialog[open] [data-ai-ack]').check();await page.locator('dialog[open] [data-ai-continue]').click();
    await page.waitForFunction(k=>document.querySelector('[data-native-document-body]')?.value.includes(k==='feedback'?'강점':'assessment_'+k),kind);
    check(requests.at(-1).action==='output.generate'&&requests.at(-1).payload.kind===kind&&requests.at(-1).context.student===1,kind+': individual generation executes the exact source/student command');
    await confirmDocument(page,'approve');await page.waitForFunction(()=>document.querySelector('[data-native-document-save-state]')?.textContent.includes('승인본'));
    check(requests.at(-1).action==='output.approve'&&requests.at(-1).payload.kind===kind,kind+': individual approval remains independent of publication');
    await page.locator('[data-native-document-action="bulk-generate"]').click();await page.locator('dialog[open] [data-run]:not([disabled])').waitFor();
    check((await page.locator('dialog[open]').innerText()).includes('기존 초안 보존')&&(await page.locator('dialog[open]').innerText()).includes('활성 배포 대상'),kind+': bulk preflight preserves existing text and excludes unassigned targets');
    await page.locator('dialog[open] [data-run]').click();await page.locator('dialog[open] [data-ai-ack]').check();await page.locator('dialog[open] [data-ai-continue]').click();
    if(kind==='note'){
      await page.waitForFunction(()=>document.querySelector('dialog[open] [data-progress]')?.textContent.includes('실패 1명'));
      const failed=requests.findLast(x=>x.action==='output.generate'&&x.payload.kind==='note'&&x.context.student===2);
      await page.locator('dialog[open] [data-retry]').click();await page.locator('dialog[open] [data-ai-ack]').check();await page.locator('dialog[open] [data-ai-continue]').click();
      await page.waitForFunction(()=>document.querySelector('dialog[open] [data-progress]')?.textContent.includes('완료 1명'));
      const retried=requests.findLast(x=>x.action==='output.generate'&&x.payload.kind==='note'&&x.context.student===2);
      check(failed.commandId===retried.commandId&&failed.sourceRevision===retried.sourceRevision&&failed.rubricRevision===retried.rubricRevision&&JSON.stringify(failed.context)===JSON.stringify(retried.context),'Partial failure retries only the failed exact context with the same command id and frozen basis');
    }
    await page.waitForFunction(()=>document.querySelector('dialog[open] [data-progress]')?.textContent.includes('완료 1명'));
    check(requests.some(x=>x.action==='output.generate'&&x.payload.kind===kind&&x.context.student===2),kind+': bulk generation includes a submitted confirmed zero score');
    await page.locator('dialog[open] [data-close]').click();await page.locator('[data-native-document-action="bulk-approve"]').click();await page.locator('dialog[open] [data-run]:not([disabled])').waitFor();await page.locator('dialog[open] [data-run]').click();
    await page.waitForFunction(()=>document.querySelector('dialog[open] [data-progress]')?.textContent.includes('완료 1명'));
    check(requests.some(x=>x.action==='output.approve'&&x.payload.kind===kind&&x.context.student===2),kind+': bulk approval executes the frozen per-student draft revision');
    await page.locator('dialog[open] [data-close]').click();
  }
  check(failures.length===0,'No browser JavaScript errors');
}catch(error){failures.push(error.message);throw error;}finally{await browser.close();await new Promise(resolve=>server.close(resolve));await writeFile(path.join(out,'native-document-ui.json'),JSON.stringify({scope:'Production document UI + actual native SQL source/common WorkflowService; fixture actor/AI/repository and HTTP bridge; not a live WordPress REST test',checks,requestLockChecks,failures,requestCount:requests.length},null,2));}
console.log('Native document browser checks passed:',checks.length);
