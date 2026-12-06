'use strict';
// Actual Page/ConsoleShell/JS + native SQLite Store + real shared service/dispatcher.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawn}=require('node:child_process'),{createInterface}=require('node:readline');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const addon=path.resolve(__dirname,'..'),root=path.dirname(addon),core=path.join(root,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(root,'_notes/verification/assessment-participation-implementation-20261205/essay-browser-attempt01');
if(fs.existsSync(path.join(out,'results.json')))throw Error('Preserve earlier browser evidence; use a new output path.');
fs.mkdirSync(out,{recursive:true});
const report={status:'running',checks:[],calls:[],errors:[],limits:['Actual native SQL/Store/Rest callback, actual platform participation service/dispatch and actual app/teacher/shared JS/CSS; the account/roster and WordPress HTTP/nonce boundary are isolated fixture providers.','Native browser visibility/focus are explicit event/getter shims. External AI is a process-local response boundary. No operating school account, assessment, answer, grade or endpoint is used.']};
const sourcePaths=['src/Participation.php','src/Store.php','assets/app.js','assets/teacher.js'].map(f=>path.join(addon,f)).concat(['modules/AssessmentParticipation/Application/ParticipationService.php','resources/features/assessment-participation/workspace.js','resources/features/assessment-participation/workspace.css'].map(f=>path.join(core,f)));
const sourceSnapshot=()=>Object.fromEntries(sourcePaths.map(f=>[path.relative(root,f).replaceAll('\\','/'),crypto.createHash('sha256').update(fs.readFileSync(f)).digest('hex')]));
report.sourceBefore=sourceSnapshot();
const pending=[],stderr=[];
const php=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'fixtures/participation-native-rpc.php')],{env:{...process.env,PHP_INI_SCAN_DIR:''},windowsHide:true,stdio:['pipe','pipe','pipe']});
php.stderr.on('data',b=>stderr.push(b.toString()));
createInterface({input:php.stdout}).on('line',line=>{const q=pending.shift();if(!q)return;try{q.resolve(JSON.parse(line));}catch(e){q.reject(Error(line));}});
php.on('exit',code=>pending.splice(0).forEach(q=>q.reject(Error('Native fixture exited '+code+' '+stderr.join('')))));
const rpc=(actor,method,p,body={},query={},headers={})=>new Promise((resolve,reject)=>{pending.push({resolve,reject});php.stdin.write(JSON.stringify({actor,method,path:p,body,query,headers})+'\n');});
const check=(label,ok)=>{assert.ok(ok,label);report.checks.push(label);};
const until=async fn=>{const deadline=Date.now()+12000;while(!await fn()){if(Date.now()>deadline)throw Error('Native participation observation timed out.');await new Promise(resolve=>setTimeout(resolve,60));}};
let browser;
async function main(){
 const meta=(await rpc(1,'GET','/fixture/context')).body;
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 async function pageFor(actor,width){
  const context=await browser.newContext({viewport:{width,height:844},locale:'ko-KR',isMobile:actor===6,hasTouch:actor===6});
  await context.addInitScript(()=>{window.fixtureHidden=false;window.fixtureFocused=true;Object.defineProperty(document,'hidden',{configurable:true,get:()=>window.fixtureHidden});document.hasFocus=()=>window.fixtureFocused;});
  await context.route('**/*',async route=>{
   const req=route.request(),u=new URL(req.url());if(u.hostname!=='participation.test')return route.abort();
   if(u.pathname.startsWith('/api/')||u.pathname==='/common'){
    const p=u.pathname==='/common'?'/common':u.pathname.slice(4),body=req.postDataJSON()||{},query=Object.fromEntries(u.searchParams);const r=await rpc(actor,req.method(),p,body,query,req.headers());
    report.calls.push({actor,path:p,action:body.action,status:r.status,...(body.action==='monitor'?{response:r.body}:{}),...(body.action==='events'?{events:body.payload?.batch,reply:r.body}: {})});return route.fulfill({status:r.status,json:r.body});
   }
   const file=u.pathname.startsWith('/resources/')?path.join(core,u.pathname):u.pathname.startsWith('/assets/')?path.join(addon,u.pathname):null;
   if(file&&fs.existsSync(file))return route.fulfill({path:file,contentType:file.endsWith('.js')?'text/javascript':file.endsWith('.css')?'text/css':'image/svg+xml'});
   if(u.pathname==='/teacher'||u.pathname==='/student'){
    const r=await rpc(actor,'GET','/fixture/page');assert.equal(r.status,200,JSON.stringify(r));return route.fulfill({contentType:'text/html; charset=utf-8',body:r.body.html});
   }
   return route.fulfill({status:404,body:''});
  });
  const page=await context.newPage();page.setDefaultTimeout(15000);page.on('pageerror',e=>report.errors.push(e.message));return page;
 }
 const teacher=await pageFor(1,1440),student=await pageFor(6,390);
 await teacher.goto('https://participation.test/teacher?assignment_id='+meta.assignment+'&step=design');
 const settings=teacher.locator('[data-ojei-participation-settings]');await settings.waitFor();
 await teacher.waitForFunction(()=>document.querySelector('[data-ojei-participation-settings] input[type=checkbox]:not(:disabled)'));
 check('A deployed teacher view exposes editable settings for the next immutable publication.',await settings.locator('input[type=checkbox]').first().isEnabled());
 await teacher.screenshot({path:path.join(out,'teacher-settings-desktop.png'),fullPage:true});
 await student.goto('https://participation.test/student?assignment_id='+meta.assignment);
 await student.getByRole('button',{name:'평가 시작',exact:true}).click();
 await student.getByText('도시의 녹지가 기온에 미치는 영향을 근거와 함께 설명해 주세요.',{exact:true}).waitFor();
 let state=(await rpc(1,'GET','/fixture/inspect')).body;
 check('The actual mobile native start creates one real active native attempt and one active common parent.',state.native.status==='active'&&state.common.length===1&&state.common[0].status==='active');
 check('Optional fullscreen permits mobile answer entry without forcing a fullscreen API.',await student.locator('textarea').first().isEditable());
 check('Managed assessment uses the shared collector and sends no legacy native screen events.',state.rawEvents===0&&await student.locator('.ojp-participation-banner').count()===1);
 await student.screenshot({path:path.join(out,'student-mobile-active.png'),fullPage:true});
 check('The actual mobile assessment has no page-width overflow.',await student.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
 await teacher.goto('https://participation.test/teacher?assignment_id='+meta.assignment+'&step=submissions');
 await teacher.locator('.ojp-participation-monitor__list').getByText('평가 화면 확인',{exact:false}).first().waitFor();
 await student.evaluate(()=>{window.fixtureHidden=true;document.dispatchEvent(new Event('visibilitychange'));window.fixtureFocused=false;dispatchEvent(new Event('blur'));});
 await until(async()=>{state=(await rpc(1,'GET','/fixture/inspect')).body;return state.observations.some(e=>e.kind==='hidden')&&state.observations.some(e=>e.kind==='blur');});
 report.observedState=state;
 await teacher.locator('.ojp-participation-monitor__list').getByText('마지막 확인: 평가 화면 이탈',{exact:true}).first().waitFor();
 check('Actual shared observation producers reach the native-bound common ledger and the teacher poll.',state.observations.some(e=>e.kind==='hidden')&&state.observations.some(e=>e.kind==='blur'));
 check('Same observation does not mutate native answers, score or turn.',state.native.turn===1&&state.native.grade===null&&JSON.parse(state.native.transcript).length===1);
 await teacher.screenshot({path:path.join(out,'teacher-monitor-desktop.png'),fullPage:true});
 await student.evaluate(()=>{window.fixtureHidden=false;document.dispatchEvent(new Event('visibilitychange'));window.fixtureFocused=true;dispatchEvent(new Event('focus'));});
 await teacher.locator('.ojp-participation-monitor__list').getByText('평가 화면 확인',{exact:true}).first().waitFor();
 check('The existing teacher view shows live return through the same common participation.',true);
 for(const width of [390,320]){
  await teacher.setViewportSize({width,height:844});await student.setViewportSize({width,height:844});
  check('Native student and teacher pages fit '+width+'px.',await teacher.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1)&&await student.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  await teacher.screenshot({path:path.join(out,'teacher-monitor-'+width+'.png'),fullPage:true});
 }
 await student.emulateMedia({colorScheme:'dark'});await teacher.emulateMedia({colorScheme:'dark'});
 await student.screenshot({path:path.join(out,'student-mobile-dark.png'),fullPage:true});
 await teacher.screenshot({path:path.join(out,'teacher-monitor-mobile-dark.png'),fullPage:true});
 report.sourceAfter=sourceSnapshot();check('The actual tested source remained unchanged during the browser run.',JSON.stringify(report.sourceBefore)===JSON.stringify(report.sourceAfter));
 check('No unexpected browser exception.',report.errors.length===0);
 report.status='passed';report.stderr=stderr.join('');
}
main().catch(e=>{report.status='failed';report.error=String(e.stack||e);process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();php.stdin.end();if(php.exitCode===null)php.kill();report.stderr=stderr.join('');fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(report,null,2));process.stdout.write(JSON.stringify({status:report.status,checks:report.checks.length,error:report.error,out})+'\n');});
