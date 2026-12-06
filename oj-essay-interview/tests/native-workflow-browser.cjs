'use strict';
// Actual shipped native DOM + real PHP/SQLite native/shared service. AI is a test boundary.
const assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path'),{spawn}=require('node:child_process'),{createInterface}=require('node:readline');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const root=path.resolve(__dirname,'..'),core=path.resolve(root,'../oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.resolve(root,'../_notes/verification/assessment-native-rollout-20261203/essay');fs.mkdirSync(out,{recursive:true});
const php=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'workflow-browser.php')],{windowsHide:true,stdio:['pipe','pipe','inherit']});
const pending=[];createInterface({input:php.stdout}).on('line',line=>{const p=pending.shift();try{p.resolve(JSON.parse(line));}catch(e){p.reject(e);}});
php.on('exit',code=>{for(const p of pending.splice(0))p.reject(Error('PHP fixture stopped '+code));});
function api(actor,method,url,body={}){return new Promise((resolve,reject)=>{pending.push({resolve,reject});php.stdin.write(JSON.stringify({actor,method,path:url.pathname.slice(4),query:Object.fromEntries(url.searchParams),body})+'\n');});}
let browser,page,checkboxDelta;const checks=[],errors=[],calls=[];
async function run(){
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 const context=await browser.newContext({viewport:{width:1440,height:1000},locale:'ko-KR'});
 await context.route('**/*',async route=>{
  const request=route.request(),url=new URL(request.url());assert.equal(url.hostname,'essay.test','No external request');
  if(url.pathname.startsWith('/resources/')){const file=path.resolve(core,'.'+decodeURIComponent(url.pathname));if(!file.startsWith(path.join(core,'resources')+path.sep)||!fs.existsSync(file))return route.fulfill({status:404,body:''});const ext=path.extname(file);return route.fulfill({path:file,contentType:ext==='.css'?'text/css':ext==='.js'?'text/javascript':ext==='.woff2'?'font/woff2':ext==='.svg'?'image/svg+xml':'application/octet-stream'});}
  if(url.pathname.startsWith('/api/')){const actor=new URL(request.frame().url()).pathname==='/student'?6:1,body=request.postDataJSON()||{};calls.push({actor,path:url.pathname,body});const r=await api(actor,request.method(),url,body);if(r.status>=400)console.error(url.pathname,body,r);return route.fulfill({status:r.status,json:r.body});}
  const assets={'/app.css':path.join(root,'assets/app.css'),'/teacher.js':path.join(root,'assets/teacher.js'),'/app.js':path.join(root,'assets/app.js'),'/workflow.js':path.join(root,'assets/workflow.js'),'/platform.css':path.join(core,'resources/ui/css/oj-ui-system.css'),'/platform.js':path.join(core,'resources/ui/js/oj-ui.js')};
  const file=assets[url.pathname]||(url.pathname.startsWith('/core/')?path.join(core,'resources/features/assessment-workflow',url.pathname.slice(6)):null);
  if(file&&fs.existsSync(file))return route.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':'application/javascript'});
  if(url.pathname!=='/teacher'&&url.pathname!=='/student')return route.fulfill({status:404,body:''});
  const teacher=url.pathname==='/teacher',cfg={api:'/api/',nonce:'fixture',teacher,student:!teacher,userId:teacher?1:6};
  return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/app.css"></head><body class="ojp-app"><div class="ojei" data-ojei data-config=\''+JSON.stringify(cfg)+'\'></div><script src="/resources/ui/js/oj-ui.js"></script><script src="/workflow.js"></script><script src="/teacher.js"></script><script src="/app.js"></script></body></html>'});
 });
 page=await context.newPage();page.on('pageerror',e=>errors.push(e.message));page.setDefaultTimeout(10000);
 const url='https://essay.test/teacher?assignment_id=1&step=grading&target_id=1&student=6';
 const button=(name,scope=page)=>scope.getByRole('button',{name,exact:true});
 const side=()=>page.locator('.ojei-grade-side'),reason=()=>side().getByRole('textbox',{name:'근거 판단 근거',exact:true});
 const save=async()=>{await button('초안 저장',side()).click();await side().getByText('교사 초안을 저장했습니다. 공식 점수·문서 승인·학생 공개는 실행하지 않았습니다.',{exact:true}).waitFor();};
 await page.goto(url);await button('초안 저장',side()).waitFor();await assert.doesNotReject(()=>button('초안 저장',side()).waitFor({state:'visible'}));
 await side().getByRole('radio',{name:'0',exact:true}).click();await reason().fill('A 학생의 0점 초안');await save();
 assert.equal(calls.filter(c=>c.path.endsWith('/grades')).length,0);checks.push('draft0-separate-from-native-confirm');
 await button('저장 후 다음 학생',side()).click();await page.waitForURL(/student=7/);await reason().fill('B 학생의 독립 초안');await side().getByRole('radio',{name:'10',exact:true}).click();await save();
 await page.reload();await page.getByText('학생별 서버 초안을 복원했습니다.',{exact:false}).waitFor();assert.equal(await reason().inputValue(),'B 학생의 독립 초안');
 await page.locator('.ojei-grade-pick').filter({hasText:'김'}).click();await page.waitForURL(/student=6/);await page.getByText('학생별 서버 초안을 복원했습니다.',{exact:false}).waitFor();assert.equal(await reason().inputValue(),'A 학생의 0점 초안');assert.equal(await side().getByRole('radio',{name:'0',exact:true}).getAttribute('aria-checked'),'true');checks.push('A-B-reload-durable-drafts');
 await reason().fill('아직 저장하지 않은 A');await page.locator('.ojei-grade-pick').filter({hasText:'이'}).click();
 const guard=page.getByRole('dialog',{name:'채점 초안을 저장할까요?'});await guard.waitFor();await button('계속 편집',guard).click();assert.equal(await reason().inputValue(),'아직 저장하지 않은 A');
 await page.locator('.ojei-grade-pick').filter({hasText:'이'}).click();await button('초안 저장 후 이동',guard).click();await page.waitForURL(/student=7/);checks.push('unsaved-switch-save-discard-cancel');
 await reason().fill('버릴 B 입력');await page.locator('.ojei-grade-pick').filter({hasText:'김'}).click();await button('변경 버리기',guard).click();await page.waitForURL(/student=6/);await page.getByText('학생별 서버 초안을 복원했습니다.',{exact:false}).waitFor();
 for(const width of [1440,768,390,320])for(const theme of ['light','dark']){
  await page.setViewportSize({width,height:1000});await page.emulateMedia({colorScheme:theme});await page.evaluate(theme=>{window.OJP.theme.setScheme(theme);if(window.OJP.theme.get().resolvedScheme!==theme)throw Error('Official theme mode mismatch');},theme);
  const overflow=await page.evaluate(()=>Math.max(document.documentElement.scrollWidth-innerWidth,document.body.scrollWidth-innerWidth));assert.ok(overflow<=1,'Native grading overflow '+width+' '+theme);
  if(width<1024){const panes=page.getByRole('group',{name:'채점 영역',exact:true});await panes.getByRole('button',{name:'학생',exact:true}).click();assert.equal(await page.locator('.ojei-grade-list').isVisible(),true);assert.equal(await side().isVisible(),false);await panes.getByRole('button',{name:'제출·근거',exact:true}).click();assert.equal(await page.locator('.ojei-grade-main').isVisible(),true);await panes.getByRole('button',{name:'루브릭',exact:true}).click();}
  assert.ok(await reason().isVisible());await reason().focus();assert.equal(await reason().evaluate(n=>document.activeElement===n),true);
 }
 await page.setViewportSize({width:1440,height:1000});await button('학생 명단 접기').click();assert.equal(await page.locator('.ojei-grade-list').isVisible(),false);assert.equal(await reason().inputValue(),'아직 저장하지 않은 A');await button('학생 명단 열기').click();checks.push('native-three-pane-roster-fold-4width-2theme-keyboard');
 await page.setViewportSize({width:1440,height:1000});await side().screenshot({path:path.join(out,'native-grading-desktop.png')});
 await button('점수 승인',side()).click();await page.locator('.ojei-notice').getByText(/점수를 승인해 비공개로 저장/).waitFor();assert.equal(calls.filter(c=>c.path.endsWith('/grades')).length,1);checks.push('official-score-only-original-endpoint');
 await page.locator('[data-step=report]').click();const host=page.locator('.ojei-common-documents');await host.locator('[data-af-step=report]').waitFor();
 assert.ok(await page.locator('[data-legacy-report] > summary').isVisible());
 await host.getByLabel('보고서 초안',{exact:true}).fill('확정된 0점과 실제 원문에 근거한 독립 보고서');await host.getByLabel('학생 제출물 함께 표시',{exact:true}).check();
 await button('초안 저장',host).click();await page.waitForFunction(()=>document.querySelector('.ojei-common-documents [data-af-status]')?.textContent.includes('저장'));await button('이 초안 승인',host).click();await host.getByText('현재 승인판',{exact:true}).waitFor();
 let state=await host.evaluate(h=>h.workflowController.getState());assert.ok(state.outputs.report.approved);assert.equal(state.outputs.feedback?.draft,undefined);checks.push('report-independent-approved-frozen-submission');
 await host.locator('[data-af-step=note]').click();await host.getByLabel('특기사항 초안',{exact:true}).fill('문답 활동 근거를 확인한 특기사항');await button('초안 저장',host).click();await button('이 초안 승인',host).click();await host.getByText('현재 승인판',{exact:true}).waitFor();
 await host.locator('[data-af-step=feedback]').click();await host.getByLabel('피드백 초안',{exact:true}).fill('피드백도 별도 승인');await button('초안 저장',host).click();await button('이 초안 승인',host).click();await host.getByText('현재 승인판',{exact:true}).waitFor();checks.push('feedback-note-independent-save-approve');
 await host.locator('[data-af-step=publication]').click();await host.getByLabel('확정 점수',{exact:true}).uncheck();await host.getByLabel('승인 보고서',{exact:true}).check();await button('선택한 승인판 공개',host).click();await host.getByText(/현재 공개일/).waitFor();
 const student=await context.newPage();student.on('pageerror',e=>errors.push(e.message));await student.goto('https://essay.test/student?assignment_id=1');await student.getByRole('heading',{name:'내 결과',exact:true}).waitFor();assert.equal(await student.getByText('확정된 0점과 실제 원문에 근거한 독립 보고서',{exact:true}).count(),1);assert.equal(await student.locator('.ojei-score > strong').count(),0);await student.getByRole('button',{name:'공개 보고서 PDF 다운로드'}).waitFor();checks.push('student-report-only-publication-no-private-score');
 const [download]=await Promise.all([student.waitForEvent('download'),student.getByRole('button',{name:'공개 보고서 PDF 다운로드'}).click()]);await download.saveAs(path.join(out,'essay-published-report.pdf'));assert.equal(fs.readFileSync(path.join(out,'essay-published-report.pdf')).subarray(0,4).toString(),'%PDF');checks.push('actual-published-report-pdf-download');
 const publicState=await student.evaluate(async()=>{const r=await fetch('/api/assignments/1/workflow');return r.json();});assert.ok(publicState.publication.report.submissionSnapshot.payload.messages.every(m=>!m.canonicalText));
 await button('공개 회수',host).click();await host.getByText('학생에게 공개한 결과가 없습니다.',{exact:true}).waitFor();
 const denied=await student.evaluate(async context=>{const r=await fetch('/api/assignments/1/workflow',{method:'POST',headers:{'Content-Type':'application/json'},body:JSON.stringify({command:{action:'report.read',context,version:'published'}})});return r.status;},publicState.context);assert.ok([403,404,409].includes(denied));checks.push('revocation-rejects-direct-pdf');
 await student.reload();assert.equal(await student.getByRole('button',{name:'공개 보고서 PDF 다운로드'}).count(),0);
 await api(1,'POST',new URL('https://essay.test/api/fixture/downgrade'));
 const unavailable=await student.evaluate(async()=>{const r=await fetch('/api/assignments/1/session');return r.status;});assert.equal(unavailable,503);checks.push('missing-gateway-503-no-legacy-revival');
 await page.setViewportSize({width:390,height:1000});checkboxDelta=await host.locator('[data-af-review] label:has(input[type=checkbox])').first().evaluate(label=>{const box=label.querySelector('input'),span=label.querySelector('span'),b=box.getBoundingClientRect(),s=span.getBoundingClientRect();return {width:b.width,height:b.height,labelHeight:label.getBoundingClientRect().height,centerDifference:Math.abs((b.top+b.bottom-s.top-s.bottom)/2),gap:b.left>=s.right?b.left-s.right:s.left>=b.right?s.left-b.right:0};});assert.equal(checkboxDelta.width,18);assert.equal(checkboxDelta.height,18);assert.ok(checkboxDelta.labelHeight>=32&&checkboxDelta.centerDifference<=3&&checkboxDelta.gap<=12);await host.screenshot({path:path.join(out,'native-documents-mobile.png')});
 assert.deepEqual(errors,[]);console.log('PASS '+checks.length+' native essay workflow/browser checks.');
}
run().catch(async error=>{console.error(error);if(page)console.error('UI STATUS:',await page.locator('.ojei-common-documents').innerText().catch(()=>''));console.error('LAST CALLS:',JSON.stringify(calls.slice(-5)));process.exitCode=1;}).finally(async()=>{fs.writeFileSync(path.join(out,'native-workflow-browser.json'),JSON.stringify({status:process.exitCode?'failed':'passed',checks,errors,checkboxDelta,sharedCssSha256:require('node:crypto').createHash('sha256').update(fs.readFileSync(path.join(core,'resources/features/assessment-workflow/workspace.css'))).digest('hex'),limits:['Private PHP/SQLite and fixture identities; deterministic AI boundary; no live model or school service.','One actual published essay PDF is downloaded; shared multi-page typography/render verification is separately root-owned.']},null,2)+'\n');if(browser)await browser.close();php.stdin.end();});
