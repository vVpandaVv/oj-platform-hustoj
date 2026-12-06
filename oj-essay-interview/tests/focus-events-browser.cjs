'use strict';
// Production learner app in Chrome. Transport/session/OS-event fixtures are explicit; no live students.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const project=path.resolve(__dirname,'../..'),addon=path.dirname(__dirname),core=path.join(project,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(project,'_notes/verification/essay-focus-presence-20261205/student/browser');fs.mkdirSync(out,{recursive:true});
const files=['assets/app.js','tests/focus-events-browser.cjs'].map(f=>path.join(addon,f));
const hashes=()=>Object.fromEntries(files.map(f=>[path.relative(project,f).replaceAll('\\','/'),crypto.createHash('sha256').update(fs.readFileSync(f)).digest('hex')]));
const result={status:'running',sourceBefore:hashes(),checks:[],calls:[],pageErrors:[],limits:['Actual production app.js and installed Chrome; deterministic HTTP session/event responses and controlled browser clock. Server aggregation/transient persistence and permission checks are separately backend-owned.','Rapid OS signals are dispatched in Chrome with explicit document visibility/focus/online getter fixtures; real fullscreen entry/exit and reload/navigation are also exercised.','No operational endpoint, live student attempt, external AI, screenshot/history collection or score calculation.']};
const check=(name,ok)=>{assert.ok(ok,name);result.checks.push(name);};
const wait=ms=>new Promise(resolve=>setTimeout(resolve,ms));
async function until(fn){const end=Date.now()+4000;while(!fn()){if(Date.now()>end)throw Error('Expected transport condition timed out');await wait(10);}await wait(10);}
let browser,context,page,held=[],rawMode='',hangHeartbeat=false,gradeNext=false,processing=false;
const now=()=>new Date().toISOString();
const assignments=[1,2].map(id=>({id,title:'연결 확인 평가 '+id,topic:'자신의 판단과 까닭을 설명하세요.',status:'deployed',mode:'fixed',limit:3,durationMinutes:0,rubric:[{label:'판단',max:10}],practice:false}));
const sessions=new Map(assignments.map(a=>[a.id,{...a,status:'assigned',attempt:1,turn:0,window:'open',serverNow:now(),deadlineAt:null,finalAnswerUntil:null,messages:[],readings:{materials:{},turns:{}},needsRubric:false,needsCoreQuestions:false,canTestWindowed:true,helpEnabled:false,canStop:false}]));
const beats=()=>result.calls.filter(c=>c.body?.event==='heartbeat'),raws=()=>result.calls.filter(c=>c.body?.event&&c.body.event!=='heartbeat');
async function pulse(ms){await page.clock.runFor(ms);await wait(30);}
async function signal(name,value){await page.evaluate(({name,value})=>{
 if(name==='hidden'||name==='visible'){window.fixtureHidden=value;document.dispatchEvent(new Event('visibilitychange'));}
 else if(name==='offline'||name==='online'){window.fixtureOnline=value;window.dispatchEvent(new Event(name));}
 else if(name==='blur'||name==='focus'){window.fixtureFocused=value;window.dispatchEvent(new Event(name));}
 else window.dispatchEvent(new Event(name));
},{name,value});await wait(20);}
async function releaseHeld(){for(const route of held.splice(0))await route.fulfill({json:{recorded:true}}).catch(()=>{});}
async function main(){
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 context=await browser.newContext({viewport:{width:390,height:844},locale:'ko-KR',hasTouch:true,isMobile:true});
 await context.addInitScript(()=>{
  window.fixtureHidden=false;window.fixtureFocused=true;window.fixtureOnline=true;
  Object.defineProperty(document,'hidden',{configurable:true,get:()=>window.fixtureHidden});
  document.hasFocus=()=>window.fixtureFocused;
  Object.defineProperty(navigator,'onLine',{configurable:true,get:()=>window.fixtureOnline});
 });
 await context.route('**/*',async route=>{
  const req=route.request(),u=new URL(req.url());if(u.hostname!=='focus.test')return route.abort('blockedbyclient');
  if(u.pathname.startsWith('/api/')){
   const body=req.postDataJSON()||{},call={path:u.pathname,method:req.method(),body};result.calls.push(call);
   if(u.pathname==='/api/assignments')return route.fulfill({json:assignments.map(a=>({...a,status:sessions.get(a.id).status}))});
   const match=/^\/api\/assignments\/(\d+)\/(session|advance|events)$/.exec(u.pathname);if(!match)throw Error('Unexpected API route '+u.pathname);
   const id=Number(match[1]),kind=match[2],s=sessions.get(id);let response;
   if(kind==='session')response={...s,serverNow:now()};
   if(kind==='advance'){
    if(gradeNext){gradeNext=false;s.status='graded';s.closedReason='complete';}
    else {s.status=processing?'processing':'active';if(body.answer!==null&&body.answer!==undefined)s.messages.push({role:'student',text:body.answer});s.turn++;s.messages.push({role:'assistant',text:'어떤 이유로 그렇게 판단했나요?'});}
    response={...s,serverNow:now()};
   }
   if(kind==='events'){
    call.keepaliveHeader=req.headers()['x-wp-nonce'];
    if(body.event==='heartbeat'){
     if(hangHeartbeat){held.push(route);return;}
     call.status=200;return route.fulfill({json:{recorded:false,presence:true}});
    }
    if(rawMode==='network'){call.status='network';return route.abort('failed');}
    if(rawMode==='503'){call.status=503;return route.fulfill({status:503,json:{code:'fixture_unavailable',message:'격리된 전송 실패'}});}
    if(rawMode==='409'){call.status=409;return route.fulfill({status:409,json:{code:'fixture_other_conflict',message:'다른 충돌'}});}
    if(body.attempt!==undefined&&body.attempt!==s.attempt){call.status=409;return route.fulfill({status:409,json:{code:'essay_event_attempt',message:'이전 회차'}});}
    call.status=200;return route.fulfill({json:{recorded:true}});
   }
   call.status=200;return route.fulfill({json:response});
  }
  let f;if(u.pathname.startsWith('/resources/'))f=path.join(core,u.pathname);else if(u.pathname==='/app.js')f=path.join(addon,'assets/app.js');else if(u.pathname==='/app.css')f=path.join(addon,'assets/app.css');
  if(f&&fs.existsSync(f))return route.fulfill({path:f,contentType:f.endsWith('.css')?'text/css':f.endsWith('.js')?'text/javascript':f.endsWith('.woff2')?'font/woff2':'application/octet-stream'});
  return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/app.css"></head><body class="ojp-app"><div class="ojei" data-ojei data-config=\'{"api":"/api/","nonce":"isolated-student","userId":6,"student":true}\'></div><script src="/resources/ui/js/oj-ui.js"></script><script src="/app.js"></script></body></html>'});
 });
 page=await context.newPage();page.setDefaultTimeout(10000);page.on('pageerror',e=>result.pageErrors.push(e.message));await page.clock.install();
 await page.goto('https://focus.test/student?assignment_id=1');await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).waitFor();await pulse(45000);
 check('Assigned intro has no heartbeat or raw tracking interval',beats().length===0&&raws().length===0);
 await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-composer textarea').waitFor();await until(()=>beats().length>=1&&raws().some(c=>c.body.event==='fullscreen_enter'));
 check('First heartbeat follows actual active response, never the assigned intro',result.calls.findIndex(c=>c.path.endsWith('/advance'))<result.calls.findIndex(c=>c.body?.event==='heartbeat'));
 const entry=raws().filter(c=>c.body.event==='fullscreen_enter');check('Actual initial fullscreen transition is logged exactly once',entry.length===1&&entry[0].body.state.fullscreen===true&&entry[0].body.state.fullscreenRequired===true);
 check('Heartbeat carries only event identity, attempt, turn, time and four booleans',beats().every(c=>Object.keys(c.body).sort().join(',')==='attempt,event,eventId,occurredAt,state,turn'&&c.body.attempt===1&&Object.keys(c.body.state).sort().join(',')==='focused,fullscreen,fullscreenRequired,hidden'&&Object.values(c.body.state).every(v=>typeof v==='boolean')));
 check('Precise event IDs derive milliseconds from the exact captured observation time',result.calls.filter(c=>c.body?.event).every(c=>{const m=/^f2_([0-9]+)_[A-Za-z0-9_-]+$/.exec(c.body.eventId);return !!m&&Number(m[1])===Date.parse(c.body.occurredAt)&&c.body.eventId.length<=64;}));
 let b=beats().length;await pulse(15000);await until(()=>beats().length>b);check('Visible active learner sends the next lightweight heartbeat after 15 seconds',beats().length===b+1);
 const rawBefore=raws().length;await signal('blur',false);await signal('blur',false);await signal('hidden',true);await signal('hidden',true);await signal('visible',false);await signal('visible',false);await signal('focus',true);await signal('focus',true);await wait(50);
 const rapid=raws().slice(rawBefore);check('Rapid duplicate native signals retain one raw event per changed axis',rapid.map(c=>c.body.event).join(',')==='blur,hidden,visible,focus');
 check('Raw snapshots preserve event facts and capture-time attempt',rapid[0].body.state.focused===false&&rapid[1].body.state.hidden===true&&rapid[2].body.state.hidden===false&&rapid[3].body.state.focused===true&&rapid.every(c=>c.body.attempt===1));
 await page.locator('.ojei-composer textarea').fill('보존할 학생 초안');
 rawMode='503';const hbBefore=beats().length;await signal('blur',false);await pulse(15000);await until(()=>beats().length>hbBefore);check('Failed durable raw event does not block independent heartbeat',raws().some(c=>c.status===503)&&beats().length>hbBefore);
 const stored=await page.evaluate(()=>Object.keys(localStorage).filter(k=>k.includes(':event:')).map(k=>JSON.parse(localStorage.getItem(k))));check('Only raw metadata is durable; heartbeat and answer text never enter that queue',stored.length>0&&stored.every(e=>e.event!=='heartbeat'&&!JSON.stringify(e).includes('보존할 학생 초안')));
 const pending=stored[0];rawMode='';await signal('online',true);await until(()=>raws().some(c=>c.body.eventId===pending.eventId&&c.status===200));
 const replay=raws().filter(c=>c.body.eventId===pending.eventId);check('Durable retry preserves original ID, timestamp, attempt and state',replay.length>=2&&replay.every(c=>JSON.stringify(c.body.state)===JSON.stringify(pending.state)&&c.body.attempt===pending.attempt&&c.body.occurredAt===pending.occurredAt));
 await signal('focus',true);check('Focus return retains unsent answer draft',await page.locator('.ojei-composer textarea').inputValue()==='보존할 학생 초안');
 // BFCache can restore without delivering intermediate fullscreen/visibility events to this app.
 const fsBefore=raws().filter(c=>c.body.event==='fullscreen_enter').length,fsExitBefore=raws().filter(c=>c.body.event==='fullscreen_exit').length;
 await signal('pagehide');await page.evaluate(async()=>{document.addEventListener('fullscreenchange',event=>event.stopImmediatePropagation(),{capture:true,once:true});await document.exitFullscreen();});await signal('pageshow');
 await page.getByRole('button',{name:'전체화면으로 복귀',exact:true}).waitFor();
 check('BFCache snapshot without required fullscreen pauses the composer without inventing a raw transition',await page.locator('.ojei-composer textarea').count()===0&&raws().filter(c=>c.body.event==='fullscreen_exit').length===fsExitBefore);
 await page.getByRole('button',{name:'전체화면으로 복귀',exact:true}).click();await page.locator('.ojei-composer textarea').waitFor();await until(()=>raws().filter(c=>c.body.event==='fullscreen_enter').length>fsBefore);
 check('Actual fullscreen re-entry after BFCache keeps the draft and logs one real entry',await page.locator('.ojei-composer textarea').inputValue()==='보존할 학생 초안'&&raws().filter(c=>c.body.event==='fullscreen_enter').length===fsBefore+1);
 // A presence timeout must release its own slot while leaving durable raw events unblocked.
 hangHeartbeat=true;b=beats().length;await pulse(15000);await until(()=>held.length>0);const timedOut=held[0];await pulse(8001);await pulse(15000);check('A hung heartbeat times out and permits the next heartbeat',beats().length>=b+2);hangHeartbeat=false;await releaseHeld();await wait(30);
 const timeoutRawBefore=raws().length;await signal('blur',false);await until(()=>raws().length>timeoutRawBefore);check('Heartbeat timeout never consumes or blocks raw event FIFO',raws().at(-1).body.event==='blur'&&raws().at(-1).status===200);await signal('focus',true);
 rawMode='network';await signal('offline',false);b=beats().length;await signal('blur',false);await signal('hidden',true);await pulse(60000);check('Offline/hidden learner does not accumulate queued or attempted heartbeats',beats().length===b&&await page.evaluate(()=>Object.keys(localStorage).filter(k=>k.includes(':event:')).every(k=>JSON.parse(localStorage.getItem(k)).event!=='heartbeat')));
 const offlineEntries=await page.evaluate(()=>Object.keys(localStorage).filter(k=>k.includes(':event:')).map(k=>JSON.parse(localStorage.getItem(k))));check('Offline raw events remain durably scoped to original attempt',offlineEntries.length>=2&&offlineEntries.every(e=>e.assignmentId===1&&e.attempt===1));
 sessions.get(1).attempt=2;rawMode='409';await signal('online',true);await pulse(5000);check('Generic 409 remains retryable and is not discarded',await page.evaluate(()=>Object.keys(localStorage).filter(k=>k.includes(':event:')).length)>=offlineEntries.length);
 rawMode='';await pulse(5000);await until(()=>raws().filter(c=>c.status===409).some(c=>c.body.eventId===offlineEntries[0].eventId));await wait(50);check('Exact stale-attempt 409 discards obsolete entries without blocking later FIFO',await page.evaluate(()=>Object.keys(localStorage).filter(k=>k.includes(':event:')).length)===0);
 await signal('visible',false);await signal('focus',true);await page.reload();await page.getByRole('button',{name:'전체화면으로 이어하기',exact:true}).waitFor();b=beats().length;await pulse(30000);check('Reload baseline waits for explicit resume and emits no synthetic tracking',beats().length===b);
 const enterCount=raws().filter(c=>c.body.event==='fullscreen_enter').length;await page.getByRole('button',{name:'현재 창에서 교사 테스트',exact:true}).click();await page.locator('.ojei-composer textarea').waitFor();await until(()=>beats().length>b);check('Windowed resume reports current attempt and does not invent fullscreen entry',raws().filter(c=>c.body.event==='fullscreen_enter').length===enterCount&&beats().at(-1).body.attempt===2&&beats().at(-1).body.state.fullscreenRequired===false);
 // pagehide can precede document.hidden; retain its authoritative leave fact.
 const pagehideAt=raws().length;await signal('pagehide');await until(()=>raws().length>pagehideAt);check('Pagehide records hidden even before DOM visibility flips',raws().at(-1).body.event==='hidden'&&raws().at(-1).body.state.hidden===true&&await page.evaluate(()=>document.hidden===false));
 b=beats().length;await pulse(30000);check('Pagehide cleans up heartbeat interval',beats().length===b);await signal('pageshow');await until(()=>beats().length>b);
 check('Pageshow resumes presence without a synthetic raw fullscreen transition',raws().filter(c=>c.body.event==='fullscreen_enter').length===enterCount);
 const secondHide=raws().length;await signal('pagehide');await until(()=>raws().length>secondHide);check('Repeated pagehide after pageshow resets its baseline and records another real leave',raws().length===secondHide+1&&raws().at(-1).body.event==='hidden'&&raws().at(-1).body.state.hidden===true);await signal('pageshow');
 // Keep a heartbeat in flight across finish -> list -> another assignment in the same mounted app.
 hangHeartbeat=true;await pulse(15000);await until(()=>held.length>0);const aBeats=beats().filter(c=>c.path==='/api/assignments/1/events').length;gradeNext=true;
 await page.locator('.ojei-composer textarea').fill('이 답변으로 응시를 마칩니다.');await page.locator('.ojei-composer').getByRole('button',{name:'보내기',exact:true}).click();await page.getByRole('link',{name:'평가 목록',exact:true}).waitFor();
 b=beats().length;await pulse(30000);check('Graded finish cancels presence and its heartbeat timeout',beats().length===b);
 await page.getByRole('link',{name:'평가 목록',exact:true}).click();await page.locator('.ojei-task-list').waitFor();b=beats().length;await pulse(30000);check('List/new-view has no heartbeat interval',beats().length===b);
 await page.locator('.ojei-task-list a[href*="assignment_id=2"]').click();await page.getByRole('button',{name:'현재 창에서 교사 테스트',exact:true}).waitFor();hangHeartbeat=false;processing=true;await page.getByRole('button',{name:'현재 창에서 교사 테스트',exact:true}).click();await page.locator('.ojei-composer textarea').waitFor({state:'attached'});await until(()=>beats().some(c=>c.path==='/api/assignments/2/events'));
 await releaseHeld();await pulse(15000);check('Late old heartbeat cannot resurrect old scope or block the new assignment',beats().filter(c=>c.path==='/api/assignments/1/events').length===aBeats&&beats().filter(c=>c.path==='/api/assignments/2/events').length>=2);
 check('Presence continues while the active attempt is processing',sessions.get(2).status==='processing'&&beats().filter(c=>c.path==='/api/assignments/2/events').length>=2);
 check('No heartbeat is ever in persistent raw event storage',await page.evaluate(()=>Object.keys(localStorage).filter(k=>k.includes(':event:')).every(k=>JSON.parse(localStorage.getItem(k)).event!=='heartbeat')));
 const legacy={assignmentId:1,event:'visible',eventId:'legacy-queue-7',occurredAt:'2026-12-05T00:00:00.123Z',turn:1};
 await page.evaluate(value=>localStorage.setItem('oj-essay:https://focus.test/api/:6:event:'+value.eventId,JSON.stringify(value)),legacy);await page.reload();await until(()=>raws().some(c=>c.body.eventId===legacy.eventId));
 const old=raws().find(c=>c.body.eventId===legacy.eventId);check('Legacy durable entries replay unchanged without invented attempt or state',old.body.eventId===legacy.eventId&&old.body.occurredAt===legacy.occurredAt&&!Object.hasOwn(old.body,'attempt')&&!Object.hasOwn(old.body,'state'));
 check('No page errors',result.pageErrors.length===0);result.status='passed';
 await page.screenshot({path:path.join(out,'active-second-assignment-390.png'),fullPage:true});
}
main().catch(async error=>{result.status='failed';result.error=error.stack;process.exitCode=1;if(page&&!page.isClosed())await page.screenshot({path:path.join(out,'failure.png'),fullPage:true}).catch(()=>{});}).finally(async()=>{await releaseHeld();await browser?.close();result.sourceAfter=hashes();result.sourceStable=JSON.stringify(result.sourceBefore)===JSON.stringify(result.sourceAfter);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({status:result.status,checks:result.checks.length,error:result.error,sourceStable:result.sourceStable}));});
