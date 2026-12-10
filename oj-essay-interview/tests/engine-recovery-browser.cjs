'use strict';
// Production learner app -> actual native REST/Store/engines/SQLite. Provider and lost HTTP are explicit fixtures.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawn}=require('node:child_process'),{createInterface}=require('node:readline');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const addon=path.resolve(__dirname,'..'),root=path.dirname(addon),core=path.join(root,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(root,'_notes/verification/essay-ai-recovery-20261205/browser');fs.mkdirSync(out,{recursive:true});
const files=['assets/app.js','src/Store.php','src/InterviewAI.php','src/SocraticAI.php','tests/engine-recovery.php','tests/engine-recovery-browser.cjs','tests/fixtures/engine-recovery-rpc.php'];
const hashes=()=>Object.fromEntries(files.map(f=>['oj-essay-interview/'+f,crypto.createHash('sha256').update(fs.readFileSync(path.join(addon,f))).digest('hex')]));
const result={status:'running',sourceBefore:hashes(),checks:[],calls:[],pageErrors:[],limits:[
 'Actual app.js, native registered REST callbacks, Store/InterviewAI/SocraticAI and isolated SQLite. WordPress authentication/nonce middleware and provider receipt ledger are explicit fixture boundaries.',
 'Synthetic provider returns deterministic normalized proposals. Worker-only budget clock is controlled; native assessment time, scores and production deadline functions remain unchanged.',
 'Network response loss, failed state reads and one always-queued transport scenario are injected by Playwright after or instead of the noted native callback. No operational endpoint or real AI request.'
]};
const php=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',path.join(__dirname,'fixtures/engine-recovery-rpc.php')],{env:{...process.env,PHP_INI_SCAN_DIR:''},windowsHide:true,stdio:['pipe','pipe','pipe']});
const pending=[],stderr=[];php.stderr.on('data',b=>stderr.push(b.toString()));
createInterface({input:php.stdout}).on('line',line=>{const q=pending.shift();if(!q)return;try{q.resolve(JSON.parse(line));}catch(e){q.reject(e);}});
php.on('exit',code=>pending.splice(0).forEach(q=>q.reject(Error('PHP fixture exited '+code))));
const rpc=(method,p,body={},query={})=>new Promise((resolve,reject)=>{pending.push({resolve,reject});php.stdin.write(JSON.stringify({method,path:p,body,query})+'\n');});
const check=(name,value)=>{assert.ok(value,name);result.checks.push(name);};
const sleep=ms=>new Promise(r=>setTimeout(r,ms));
let browser,page,meta,loseAnswer=false,loseFinal=false,failReads=0,alwaysQueued=false,queuedState=null;
const posts=()=>result.calls.filter(c=>c.method==='POST'&&c.path.endsWith('/advance'));
async function pulse(ms){await page.clock.runFor(ms);await sleep(60);}
async function until(fn,limit=12000){const end=Date.now()+limit;while(!(await fn())){if(Date.now()>end)throw Error('Expected integration state timed out');await sleep(30);}}
async function settle(predicate,steps=14){for(let i=0;i<steps;i++){if(await predicate())return;await pulse(2000);}assert.ok(await predicate(),'Bounded fixture state did not settle');}
async function inspect(){const r=await rpc('GET','/fixture/inspect');assert.equal(r.status,200,JSON.stringify(r));return r.body;}
const input=()=>page.getByRole('textbox',{name:'나의 답변',exact:true});
async function open(id){queuedState=null;await page.goto('https://recovery.test/student?assignment_id='+id);await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).waitFor();await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();}
async function fresh(config={}){assert.equal((await rpc('POST','/fixture/provider',config)).status,200);const r=await rpc('POST','/fixture/new');await open(r.body.id);await until(()=>posts().some(c=>c.path==='/assignments/'+r.body.id+'/advance'&&c.status===200));return r.body.id;}
async function main(){
 meta=(await rpc('GET','/fixture/context')).body;
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 const context=await browser.newContext({viewport:{width:390,height:844},locale:'ko-KR',hasTouch:true,isMobile:true});
 await context.addInitScript(()=>{window.fixtureHidden=false;Object.defineProperty(document,'hidden',{get:()=>window.fixtureHidden});document.hasFocus=()=>true;});
 await context.route('**/*',async route=>{
  const req=route.request(),u=new URL(req.url());if(u.hostname!=='recovery.test')return route.abort('blockedbyclient');
  if(u.pathname.startsWith('/api/')){
   const body=req.postDataJSON()||{},call={method:req.method(),path:u.pathname.slice(4),body};result.calls.push(call);
   if(call.path.endsWith('/session')&&failReads>0){failReads--;call.injected='failed-state-read';return route.fulfill({status:503,json:{message:'격리된 상태 조회 실패'}});}
   if(call.path.endsWith('/advance')&&alwaysQueued&&queuedState){call.injected='queued-contract';return route.fulfill({json:queuedState});}
   const r=await rpc(call.method,call.path,body,Object.fromEntries(u.searchParams));call.status=r.status;
   if(call.path.endsWith('/advance')&&r.status===200){
    if(r.body.aiProgress?.state==='queued')queuedState=r.body;
    if((loseAnswer&&body.answer!==null)||(loseFinal&&r.body.status==='graded')){loseAnswer=false;if(r.body.status==='graded')loseFinal=false;call.injected='lost-response-after-native-commit';return route.abort('failed');}
   }
   return route.fulfill({status:r.status,json:r.body});
  }
  let file;if(u.pathname.startsWith('/resources/'))file=path.join(core,u.pathname);else if(u.pathname==='/app.js')file=path.join(addon,'assets/app.js');else if(u.pathname==='/app.css')file=path.join(addon,'assets/app.css');
  if(file&&fs.existsSync(file))return route.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':file.endsWith('.js')?'text/javascript':file.endsWith('.woff2')?'font/woff2':'application/octet-stream'});
  return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/app.css"></head><body class="ojp-app"><main class="ojei" data-ojei data-config=\'{"api":"/api/","nonce":"isolated-student","userId":6,"student":true}\'></main><script src="/resources/ui/js/oj-ui.js"></script><script src="/app.js"></script></body></html>'});
 });
 page=await context.newPage();page.setDefaultTimeout(10000);page.on('pageerror',e=>result.pageErrors.push(e.message));await page.clock.install();
 await open(meta.socratic);await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);
 check('Actual first question resumes its reviewed normalized stage without user double-start',posts().filter(c=>c.path.includes('/'+meta.socratic+'/')).length===2&&(await inspect()).providerCalls.length===2);
 await input().fill('두 선택의 영향을 살펴볼래요.');loseAnswer=true;failReads=2;const before=posts().length;
 await page.getByRole('button',{name:'보내기',exact:true}).click();await page.getByRole('button',{name:'저장 상태 다시 확인',exact:true}).waitFor();
 check('Lost answer response locks composer and offers a read-only state check',await input().getAttribute('readonly')!==null);
 await pulse(3000);await pulse(6000);await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);
 const answerPosts=posts().slice(before),snapshot=await inspect(),row=snapshot.rows.find(r=>Number(r.assignment_id)===meta.socratic);
 check('Repeated transport failures recover authoritative saved answer without resending it',answerPosts.filter(c=>c.body.answer!==null).length===1&&JSON.parse(row.transcript).filter(m=>m.role==='student').length===1&&row.turn===2);
 check('Every automatic continuation sends null answer and turn zero',answerPosts.filter(c=>!c.body.answer).every(c=>c.body.answer===null&&c.body.turn===0&&c.body.attempt===1));
 check('Authoritative successful recovery clears stale network error',await page.locator('.ojei-notice').innerText()==='');
 check('Observe and independent safety stages are each executed once across lost responses',snapshot.providerCalls.length===6);
 await open(meta.fixed);await input().waitFor();await input().fill('아직은 모르겠어요.');loseFinal=true;await page.getByRole('button',{name:'보내기',exact:true}).click();
 await settle(async()=>await page.getByText('평가 응시 완료',{exact:true}).count()>0);
 const committed=await inspect(),fixed=committed.rows.find(r=>Number(r.assignment_id)===meta.fixed),fixedPosts=posts().filter(c=>c.path.includes('/'+meta.fixed+'/'));
 check('Lost final response is resolved by actual session GET and committed zero grade remains',fixed.status==='graded'&&JSON.parse(fixed.grade).total===0&&fixedPosts.some(c=>c.injected==='lost-response-after-native-commit'));
 const totalCalls=committed.providerCalls.length,postCount=posts().length;await pulse(60000);check('Already graded authoritative state causes no more POST or AI execution',posts().length===postCount&&(await inspect()).providerCalls.length===totalCalls);
 const semantic=await fresh({badReview:true});await settle(async()=>await page.locator('.ojei-notice.ojei-problem').count()>0);let count=posts().length,cpu=(await inspect()).providerCalls.length;
 await pulse(60000);check('Confirmed semantic rejection does not auto-generate another candidate',posts().length===count&&(await inspect()).providerCalls.length===cpu);
 await rpc('POST','/fixture/provider',{});await page.getByRole('button',{name:'AI 응답 다시 요청',exact:true}).click();await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);
 check('Explicit retry can replace a completed rejected candidate using new SDK generation',(await inspect()).providerCalls.length===cpu+2&&await page.locator('.ojei-notice').innerText()==='');
 await fresh({uncertainMode:'socratic_question_review'});await settle(async()=>await page.locator('.ojei-notice.ojei-problem').count()>0);count=posts().length;cpu=(await inspect()).providerCalls.length;
 await pulse(60000);check('Uncertain SDK outcome never initiates automatic replacement',posts().length===count&&(await inspect()).providerCalls.length===cpu);
 await page.getByRole('button',{name:'AI 응답 다시 요청',exact:true}).click();await until(()=>posts().length>count);await sleep(100);
 check('Explicit uncertain retry retains original SDK request and performs no new provider CPU',(await inspect()).providerCalls.length===cpu);
 await rpc('POST','/fixture/provider',{});await fresh();alwaysQueued=true;const startCount=posts().length;
 await pulse(1000);const waitSamples=[];for(let i=0;i<6;i++){waitSamples.push([await page.getByRole('button',{name:'AI 응답 다시 요청',exact:true}).isHidden(),await page.getByText(/AI가 (첫 질문을 준비하|답변을 살펴보)고 있어요/).count()>0]);await pulse(300);}
 check('Queued continuation keeps the waiting state: no flashing retry button and the AI waiting note stays',waitSamples.every(([hidden,note])=>hidden&&note));
 await pulse(60000);await pulse(60000);await until(()=>posts().length>=startCount+10);count=posts().length;await pulse(60000);
 check('Queued-only automatic continuations are sent without backoff and have a finite ten-request bound',count===startCount+10&&posts().length===count);
 alwaysQueued=false;await page.getByRole('button',{name:'AI 응답 다시 요청',exact:true}).click();await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);
 check('Bounded continuation leaves an explicit recovery action instead of a permanent lock',await input().getAttribute('readonly')===null);
 await input().fill('연결 확인 중에도 보존할 답변');loseAnswer=true;failReads=5;const readStart=result.calls.length;await page.getByRole('button',{name:'보내기',exact:true}).click();await page.getByRole('button',{name:'저장 상태 다시 확인',exact:true}).waitFor();
 for(const ms of [3000,6000,12000,12000])await pulse(ms);await until(()=>result.calls.slice(readStart).filter(c=>c.injected==='failed-state-read').length===5);const reads=result.calls.length;count=posts().length;await pulse(60000);
 check('Failed authoritative reads stop after five checks and keep a manual GET-only recovery action',result.calls.slice(reads).filter(c=>c.path.endsWith('/session')).length===0&&posts().length===count&&await input().getAttribute('readonly')!==null);
 failReads=0;await page.getByRole('button',{name:'저장 상태 다시 확인',exact:true}).click();await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);
 await page.goto('https://recovery.test/student?assignment_id='+meta.socratic);await page.getByRole('button',{name:'전체화면으로 이어하기',exact:true}).click();await input().waitFor();
 await input().fill('다른 회차로 전송되면 안 되는 초안');loseAnswer=true;failReads=2;await page.getByRole('button',{name:'보내기',exact:true}).click();await page.getByRole('button',{name:'저장 상태 다시 확인',exact:true}).waitFor();
 await rpc('POST','/fixture/retake');failReads=0;count=posts().length;await page.getByRole('button',{name:'저장 상태 다시 확인',exact:true}).click();await sleep(100);await pulse(30000);
 check('A newer authoritative attempt clears old recovery without reposting an old answer',posts().length===count&&await page.locator('.ojei-notice').innerText()==='응시 회차가 변경되어 현재 서버 상태를 불러왔습니다.');
 await fresh();await page.evaluate(()=>{window.fixtureHidden=true;document.dispatchEvent(new Event('visibilitychange'));});count=posts().length;await pulse(15000);
 check('Hidden learner page pauses queued continuation without modifying native deadlines',posts().length===count);
 await page.evaluate(()=>{window.fixtureHidden=false;document.dispatchEvent(new Event('visibilitychange'));dispatchEvent(new Event('focus'));});await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);
 check('Returning focus resumes authoritative queued work without another answer',posts().length===count+1);
 const deadlineId=await fresh();await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);await input().fill('시간 안에 저장할 마지막 답변');await page.getByRole('button',{name:'보내기',exact:true}).click();await until(()=>queuedState?.messages.some(m=>m.text==='시간 안에 저장할 마지막 답변'));
 await rpc('POST','/fixture/expire',{id:deadlineId});await settle(async()=>await page.getByText('응시 시간이 끝나 문답을 마쳤습니다.',{exact:true}).count()>0);
 const ended=(await inspect()).rows.find(r=>Number(r.assignment_id)===deadlineId);
 check('Authoritative deadline grading continues queued work after UI tracking stops, preserving the final answer',ended.status==='graded'&&JSON.parse(ended.transcript).filter(m=>m.role==='student').length===1);
 await fresh();await settle(async()=>await input().isVisible()&&await input().getAttribute('readonly')===null);
 for(const width of [320,390,768,1440])for(const theme of ['light','dark']){
  await page.setViewportSize({width,height:900});await page.evaluate(theme=>window.OJP.theme.setScheme(theme),theme);
  check('Recovery conversation remains usable '+width+' '+theme,await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
  if(width===390)await page.screenshot({path:path.join(out,'recovered-'+width+'-'+theme+'.png')});
 }
 check('No uncaught student application exception',result.pageErrors.length===0);result.status='passed';
}
main().catch(async error=>{result.status='failed';result.error=String(error.stack||error);console.error(error);if(page){console.error(await page.locator('.ojei-notice').innerText().catch(()=>''));await page.screenshot({path:path.join(out,'failure.png')}).catch(()=>{});}process.exitCode=1;}).finally(async()=>{result.sourceAfter=hashes();result.sourceStable=JSON.stringify(result.sourceBefore)===JSON.stringify(result.sourceAfter);result.phpStderr=stderr.join('');fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(result,null,2)+'\n');if(browser)await browser.close();php.stdin.end();});
