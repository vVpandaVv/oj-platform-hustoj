'use strict';
// One real student event/HB -> native REST/Store/SQLite -> real teacher poll slice.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawn,spawnSync}=require('node:child_process'),{createInterface}=require('node:readline');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const addon=path.resolve(__dirname,'..'),root=path.dirname(addon),core=path.join(root,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(root,'_notes/verification/essay-focus-alerts-20261205/teacher/native-integration');fs.mkdirSync(out,{recursive:true});
const relative=['assets/app.js','assets/teacher.js','assets/app.css','src/Rest.php','src/Store.php','src/FocusSignals.php','src/Grading.php','src/DeploymentReport.php','tests/focus-native-browser.cjs','tests/fixtures/focus-native-rpc.php'];
const hashes=()=>Object.fromEntries(relative.map(f=>['oj-essay-interview/'+f,crypto.createHash('sha256').update(fs.readFileSync(path.join(addon,f))).digest('hex')]));
const result={status:'running',sourceBefore:hashes(),checks:[],calls:[],pageErrors:[],limits:[
 'Actual student app.js raw/heartbeat producers, actual registered native REST callbacks, Store/FocusSignals/Grading/DeploymentReport and SQLite, actual teacher Page/WorkbenchBar/ConsoleShell and automatic 2-second poll.',
 'The existing Store test fixture supplies isolated accounts/roster/runtime-publication boundary. WordPress HTTP authentication/nonce middleware is not booted; production callback/domain authorization is retained.',
 'Synthetic active session and retake are inserted only in ephemeral test SQLite. No AI generation, answer, score, publication, live endpoint or operational student attempt.',
 'Student visibility and focus are explicit getter/event shims; real Chrome fullscreen is used. A return heartbeat is triggered through the app online handler with raw return callbacks deliberately absent until recovery is observed.'
]};
const php=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'fixtures/focus-native-rpc.php')],{env:{...process.env,PHP_INI_SCAN_DIR:''},windowsHide:true,stdio:['pipe','pipe','pipe']});
const pending=[],stderr=[];php.stderr.on('data',b=>stderr.push(b.toString()));
createInterface({input:php.stdout}).on('line',line=>{const q=pending.shift();if(!q)return;try{q.resolve(JSON.parse(line));}catch(e){q.reject(e);}});
php.on('exit',code=>pending.splice(0).forEach(q=>q.reject(Error('PHP fixture exited '+code))));
const rpc=(actor,method,p,body={},query={})=>new Promise((resolve,reject)=>{pending.push({resolve,reject});php.stdin.write(JSON.stringify({actor,method,path:p,body,query})+'\n');});
const check=(label,value)=>{assert.ok(value,label);result.checks.push(label);};
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
async function until(fn){const end=Date.now()+12000;while(!(await fn())){if(Date.now()>end)throw Error('Integration boundary timed out');await sleep(40);}}
let browser,student,teacher,studentContext,teacherContext,meta;
async function inspect(){const r=await rpc(1,'GET','/fixture/inspect');assert.equal(r.status,200,JSON.stringify(r));return r.body;}
async function signalAway(){await student.evaluate(()=>{window.fixtureHidden=true;document.dispatchEvent(new Event('visibilitychange'));window.fixtureFocused=false;dispatchEvent(new Event('blur'));});}
async function snapshotPresent(){await student.evaluate(()=>{window.fixtureHidden=false;window.fixtureFocused=true;dispatchEvent(new Event('online'));});}
async function main(){
 const context=await rpc(1,'GET','/fixture/context');assert.equal(context.status,200,JSON.stringify(context));meta=context.body;
 const render=spawnSync(process.env.PHP_BINARY||'D:/php/php.exe',[path.join(__dirname,'fixtures/teacher-console-shell.php')],{env:{...process.env,PHP_INI_SCAN_DIR:''},encoding:'utf8',windowsHide:true});assert.equal(render.status,0,render.stderr);
 fs.writeFileSync(path.join(out,'teacher-actual-console.html'),render.stdout);
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 async function surface(actor){
  const c=await browser.newContext({viewport:{width:actor===1?390:430,height:844},locale:'ko-KR'});
  await c.addInitScript(()=>{window.fixtureHidden=false;window.fixtureFocused=true;Object.defineProperty(document,'hidden',{configurable:true,get:()=>window.fixtureHidden});document.hasFocus=()=>window.fixtureFocused;});
  await c.route('**/*',async route=>{
   const req=route.request(),url=new URL(req.url());if(url.hostname!=='native-focus.test')return route.abort('blockedbyclient');
   if(url.pathname.startsWith('/api/')) {
    const body=req.postDataJSON()||{},p=url.pathname.slice(4),call={actor,method:req.method(),path:p,body,query:Object.fromEntries(url.searchParams)};result.calls.push(call);
    const r=await rpc(actor,call.method,p,body,call.query);call.status=r.status;call.response=r.body;
    return route.fulfill({status:r.status,json:r.body});
   }
   let file;if(url.pathname.startsWith('/resources/'))file=path.join(core,url.pathname);else if(url.pathname.startsWith('/assets/'))file=path.join(addon,url.pathname);
   if(file&&fs.existsSync(file))return route.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':file.endsWith('.js')?'text/javascript':file.endsWith('.svg')?'image/svg+xml':'application/octet-stream'});
   if(url.pathname==='/teacher')return route.fulfill({contentType:'text/html; charset=utf-8',body:render.stdout});
   if(url.pathname==='/student')return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko"><head><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/assets/app.css"></head><body class="ojp-app"><div class="ojei" data-ojei data-config=\''+JSON.stringify({api:'/api/',nonce:'isolated-fixture',student:true,teacher:false,userId:2})+'\'></div><script src="/resources/ui/js/oj-ui.js"></script><script src="/assets/app.js"></script></body></html>'});
   return route.fulfill({status:404,body:''});
  });
  const p=await c.newPage();p.setDefaultTimeout(12000);p.on('pageerror',e=>result.pageErrors.push(e.message));return[c,p];
 }
 [teacherContext,teacher]=await surface(1);await teacher.goto('https://native-focus.test/teacher?assignment_id='+meta.assignment+'&step=submissions');
 await teacher.locator('tbody[data-student="2"]').waitFor();
 [studentContext,student]=await surface(2);await student.goto('https://native-focus.test/student?assignment_id='+meta.assignment);
 await student.getByRole('button',{name:'전체화면으로 이어하기',exact:true}).click();await student.locator('.ojei-composer textarea').waitFor();
 await until(()=>result.calls.some(c=>c.actor===2&&c.body.event==='heartbeat'&&c.status===200));
 await until(async()=>{const r=await rpc(1,'GET','/assignments/'+meta.assignment+'/submissions');return r.status===200&&r.body.students[0].focus.state==='present'&&r.body.students[0].departures===0;});
 check('Actual active learner resumes fullscreen with heartbeat, without AI/advance',result.calls.every(c=>!c.path.endsWith('/advance')));
 const first=await inspect();assert.equal(first.firstSessionUnchanged,true);
 await signalAway();await until(()=>result.calls.some(c=>c.body.event==='hidden'&&c.status===200)&&result.calls.some(c=>c.body.event==='blur'&&c.status===200));
 const row=teacher.locator('tbody[data-student="2"]');await row.getByText('이탈 중',{exact:true}).waitFor();
 check('Real hidden plus blur becomes exactly one episode in automatic teacher submissions poll',/이탈 1회/.test(await row.innerText())&&/새 이탈 1명/.test(await teacher.locator('.ojei-focus-summary').innerText()));
 const away=await inspect();check('Raw event rows retain both independent observations and immutable session/grade data',away.events.filter(e=>e.event_name==='hidden'||e.event_name==='blur').length===2&&away.firstSessionUnchanged);
 const returnAt=result.calls.length,previousBeats=result.calls.filter(c=>c.body.event==='heartbeat').length;await snapshotPresent();
 await until(()=>result.calls.filter(c=>c.body.event==='heartbeat'&&c.status===200).length>previousBeats);await row.getByText('복귀 확인',{exact:true}).waitFor();
 const returned=await inspect();
 check('Actual heartbeat snapshot returns the learner without needing raw return callbacks',returned.events.some(e=>e.event_name==='presence_return')&&!result.calls.slice(returnAt).some(c=>['visible','focus'].includes(c.body.event))&&/이탈 1회/.test(await row.innerText()));
 const beforeAck=returned.events;await teacher.locator('.ojei-focus-heading button').evaluate(n=>n.click());
 const afterAck=await inspect();check('Teacher acknowledgement clears only local warning and preserves all SQLite events',JSON.stringify(beforeAck)===JSON.stringify(afterAck.events)&&/새 이탈 0명/.test(await teacher.locator('.ojei-focus-summary').innerText()));
 await student.evaluate(()=>{document.dispatchEvent(new Event('visibilitychange'));dispatchEvent(new Event('focus'));});await until(()=>result.calls.some(c=>c.body.event==='focus'&&c.status===200));
 await signalAway();await row.getByText('이탈 2회',{exact:true}).waitFor();
 check('A second real leave creates a fresh warning after prior acknowledgement',/새 이탈 1명/.test(await teacher.locator('.ojei-focus-summary').innerText()));
 const beforeRetake=await inspect();check('Second episode observation still leaves every original session field unchanged',beforeRetake.firstSessionUnchanged);
 const retake=await rpc(1,'POST','/fixture/retake');assert.equal(retake.status,200,JSON.stringify(retake));
 const beforeOld=await inspect();await snapshotPresent();
 await until(()=>result.calls.some(c=>c.body.event==='heartbeat'&&c.body.attempt===1&&c.status===409));
 const final=await inspect();check('Actual old learner heartbeat receives exact stale-attempt 409 and cannot mutate the new retake',result.calls.some(c=>c.body.event==='heartbeat'&&c.status===409&&c.response.code==='essay_event_attempt')&&final.currentAttempt===2&&JSON.stringify(beforeOld.events)===JSON.stringify(final.events));
 await teacher.locator('tbody[data-student="2"][data-attempt="2"]').waitFor();
 check('Actual teacher poll adopts fresh attempt with zero inherited episodes',/현재 상태 미확인/.test(await row.innerText())&&!/이탈 중|이탈 2회/.test(await row.innerText()));
 check('No answer/grade/publication mutations, script errors or external requests',result.pageErrors.length===0&&result.calls.filter(c=>c.method==='POST').every(c=>c.path.endsWith('/events')));
 result.beforeRetake=beforeRetake;result.finalSql=final;
 await teacher.screenshot({path:path.join(out,'teacher-retake-390.png'),fullPage:true});result.status='passed';
}
main().catch(async e=>{result.status='failed';result.error=e.stack;process.exitCode=1;await teacher?.screenshot({path:path.join(out,'failure-teacher.png'),fullPage:true}).catch(()=>{});await student?.screenshot({path:path.join(out,'failure-student.png'),fullPage:true}).catch(()=>{});})
 .finally(async()=>{await browser?.close();php.stdin.end();php.kill();result.stderr=stderr;result.sourceAfter=hashes();result.sourceStable=JSON.stringify(result.sourceBefore)===JSON.stringify(result.sourceAfter);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({status:result.status,checks:result.checks.length,sourceStable:result.sourceStable,error:result.error}));});
