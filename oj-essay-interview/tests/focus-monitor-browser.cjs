'use strict';
// Real Page -> WorkbenchBar -> ConsoleShell and shipped assets. REST focus projections are explicit fixtures;
// server normalization/ACL/heartbeat tests live in the PHP suite. No live student attempts or database writes.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawnSync}=require('node:child_process');
const {chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const addon=path.resolve(__dirname,'..'),project=path.dirname(addon),core=path.join(project,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(project,'_notes/verification/essay-focus-alerts-20261205/teacher/browser');
fs.mkdirSync(out,{recursive:true});
const sha=f=>crypto.createHash('sha256').update(fs.readFileSync(f)).digest('hex');
const files=['assets/teacher.js','assets/app.css','tests/focus-monitor-browser.cjs'].map(p=>path.join(addon,p));
const source=()=>Object.fromEntries(files.map(p=>[path.relative(project,p).replaceAll('\\','/'),sha(p)]));
const result={status:'running',checks:[],states:[],errors:[],calls:[],sourceBefore:source(),limits:[
 'Actual PHP Page/WorkbenchBar/ConsoleShell and production JavaScript/CSS; account/navigation/REST state are isolated contract fixtures.',
 'Visibility is controlled by a documented Document.hidden shim and visibilitychange event. Actual OS app backgrounding is not claimed.',
 'No push notification, sound, student attempt, actual AI call, grade penalty or database mutation. Server transition ordering/permissions are separately tested in PHP.'
]};
const check=(label,value)=>{assert.ok(value,label);result.checks.push(label);};
const rendered=spawnSync(process.env.PHP_BINARY||'D:/php/php.exe',[path.join(__dirname,'fixtures/teacher-console-shell.php')],{env:{...process.env,PHP_INI_SCAN_DIR:''},encoding:'utf8',windowsHide:true});
assert.equal(rendered.status,0,rendered.stderr);fs.writeFileSync(path.join(out,'actual-console-shell.html'),rendered.stdout);
const assignment={id:3,title:'합성 평가 · 응시 신호 검증',status:'deployed',revision:4,mode:'fixed',limit:6,rubric:[],settings:{},
 targets:[{id:10,type:'group',label:'합성 그룹',students:4}],receipts:[{id:10,type:'group',label:'합성 그룹',students:4}]};
const date=n=>new Date(Date.UTC(2026,11,5,8,0,n)).toISOString();
const row=(student,name,state,departures,id,extra={})=>({student,name,targetId:10,attempt:1,status:'active',submitted:false,answers:1,at:null,
 focus:{state,departures,lastDepartureAt:departures?date(departures):null,lastReturnAt:state==='present'&&departures?date(departures+1):null,lastSeenAt:date(0),connection:'recent',lastEventId:id,delayedEvents:0,...extra}});
let rows=[],fail=false,hold=null,active=0,maxActive=0,page,context,browser;
function reset(){rows=[row(20,'가상 학생 가','away',1,10),row(21,'가상 학생 나','present',2,20),row(22,'가상 학생 다','unknown',0,30,{connection:'delayed'}),{student:23,name:'구형 응답 학생',targetId:10,attempt:1,answers:0,departures:7,submitted:false}];fail=false;}
async function open(width,scheme){
 reset();context=await browser.newContext({viewport:{width,height:width<500?844:1000},isMobile:width<500,hasTouch:width<500,colorScheme:scheme,locale:'ko-KR'});
 await context.addInitScript(s=>{localStorage.setItem('ojp-color-scheme',s);window.__focusHidden=false;Object.defineProperty(Document.prototype,'hidden',{configurable:true,get(){return window.__focusHidden;}});},scheme);
 await context.route('**/*',async route=>{
  const req=route.request(),url=new URL(req.url());if(url.hostname!=='focus.test')return route.abort('blockedbyclient');
  if(url.pathname.startsWith('/api/')){
   const call={p:url.pathname.slice(5),query:Object.fromEntries(url.searchParams),method:req.method()};result.calls.push(call);assert.equal(call.method,'GET','Teacher observations never write records');
   if(call.p==='assignments/3/detail')return route.fulfill({json:assignment});
   if(call.p==='assignments/3/submissions'){
    active++;maxActive=Math.max(maxActive,active);const payload=structuredClone(rows);if(hold)await hold.promise;
    active--;return route.fulfill(fail?{status:503,json:{message:'합성 연결 지연'}}:{json:{students:payload,serverCheckedAt:new Date().toISOString()}});
   }
   if(call.p==='assignments/3/monitor'){
    if(!url.searchParams.has('student'))return route.fulfill({json:{students:rows.map(s=>({...s,studentId:s.student,status:s.status||'active',max:10,teacherTotal:null,aiTotal:null,release:'none'})),checkedAt:new Date().toISOString()}});
    return route.fulfill({json:{detail:{attempt:Number(url.searchParams.get('attempt')),attempts:[{attempt:1}],events:[{event:'presence_away',detail:4,turn:1,at:date(1)},{event:'presence_return',detail:2,turn:1,at:date(2)},{event:'paste',detail:16,turn:1,at:date(3)}],messages:[]}}});
   }
   if(call.p==='assignments/3/targets/10/submissions')return route.fulfill({json:{attempt:1,messages:[{label:'학생 첫 답변',turn:1,text:'보존하는 합성 원문'}]}});
   throw Error('Unexpected API '+call.p);
  }
  let file;if(url.pathname.startsWith('/resources/'))file=path.join(core,url.pathname);else if(url.pathname.startsWith('/assets/'))file=path.join(addon,url.pathname);
  if(file&&fs.existsSync(file))return route.fulfill({path:file,contentType:file.endsWith('.css')?'text/css':file.endsWith('.js')?'text/javascript':file.endsWith('.svg')?'image/svg+xml':'application/octet-stream'});
  if(url.pathname==='/teacher')return route.fulfill({contentType:'text/html; charset=utf-8',body:rendered.stdout});
  return route.fulfill({status:404,body:''});
 });
 page=await context.newPage();page.setDefaultTimeout(10000);page.on('pageerror',e=>result.errors.push(e.message));
 await page.goto('https://focus.test/teacher?assignment_id=3&step=submissions');await page.locator('tbody[data-student="20"]').waitFor();
 await page.evaluate(()=>document.fonts.ready);
}
const summary=()=>page.locator('.ojei-focus-summary').innerText();
const student=n=>page.locator('tbody[data-student="'+n+'"]');
async function refresh(){const count=result.calls.filter(c=>c.p==='assignments/3/submissions').length;await page.getByRole('button',{name:'새로고침',exact:true}).click();await page.waitForFunction(()=>!document.querySelector('.ojei-content').textContent.includes('불러오는 중입니다.'));await until(()=>result.calls.filter(c=>c.p==='assignments/3/submissions').length>count);await page.waitForTimeout(80);}
async function until(test){const end=Date.now()+10000;while(!test()){if(Date.now()>end)throw Error('Timed out waiting for test boundary');await new Promise(r=>setTimeout(r,20));}}
async function inspect(width,scheme){
 await open(width,scheme);const label=width+' '+scheme;
 check(label+' initial away warns; prior returned history does not replay',/새 이탈 1명/.test(await summary())&&await student(21).getByText('새 이탈 · 확인 필요',{exact:true}).count()===0);
 check(label+' delayed connection is explicit without away',/연결 확인 지연 · 현재 상태 미확인/.test(await student(22).innerText()));
 check(label+' old API count stays unknown, never falsely present',/이탈 기록 7회 · 현재 상태 미확인/.test(await student(23).innerText()));
 const m=await page.evaluate(()=>({width:innerWidth,scrollWidth:document.documentElement.scrollWidth,watch:(()=>{const r=document.querySelector('.ojei-focus-watch').getBoundingClientRect();return{x:r.x,right:r.right};})(),coarse:matchMedia('(pointer:coarse)').matches,
 buttons:[...document.querySelectorAll('.ojei-focus-watch button,.ojei-focus-state button')].filter(n=>n.getClientRects().length&&!n.hidden).map(n=>{const r=n.getBoundingClientRect();return{height:r.height,right:r.right,paint:getComputedStyle(n).borderTopStyle};})}));
 check(label+' warning fits viewport and uses painted accessible controls',m.scrollWidth<=width+1&&m.watch.right<=width+1&&m.buttons.every(b=>b.right<=width+1&&b.height>=(m.coarse?44:32)-1&&b.paint!=='outset'));
 result.states.push({width,scheme,...m});await page.screenshot({path:path.join(out,'warnings-'+width+'-'+scheme+'.png'),fullPage:true});
 await page.goto('https://focus.test/teacher?assignment_id=3&step=progress');await page.locator('.ojei-list [data-student="20"][data-attempt]').waitFor();
 check(label+' legacy progress shares prominent warning state and acknowledgement',/새 이탈 1명/.test(await summary())&&await page.locator('.ojei-list [data-student="20"] .ojei-focus-state').getByText('이탈 중',{exact:true}).count()===1);
 const p=await page.evaluate(()=>({width:innerWidth,scrollWidth:document.documentElement.scrollWidth,watchRight:document.querySelector('.ojei-focus-watch').getBoundingClientRect().right}));
 check(label+' legacy progress compact warning fits viewport',p.scrollWidth<=width+1&&p.watchRight<=width+1);result.states.push({width,scheme,step:'progress',...p});
 await page.screenshot({path:path.join(out,'progress-'+width+'-'+scheme+'.png'),fullPage:true});
 await context.close();
}
async function behavior(){
 await open(390,'light');
 const a=student(20);await a.getByRole('button',{name:'가상 학생 가 · 경고 확인'}).click();
 check('Acknowledgement removes new warning without changing away/history',/새 이탈 0명/.test(await summary())&&/이탈 중/.test(await a.innerText())&&/이탈 1회/.test(await a.innerText()));
 await page.reload();await a.waitFor();check('Acknowledgement survives revisit in same teacher session',/새 이탈 0명/.test(await summary()));
 await page.evaluate(()=>{window.__announcements=0;new MutationObserver(()=>window.__announcements++).observe(document.querySelector('.ojei-focus-announcement'),{childList:true,characterData:true,subtree:true});});await refresh();
 check('Unchanged polling does not repeat polite warning announcements',await page.evaluate(()=>window.__announcements===0));
 rows[0]=row(20,'가상 학생 가','present',2,11);await refresh();check('New departure warns even if already returned before polling',/새 이탈 1명/.test(await summary())&&/복귀 확인/.test(await a.innerText()));
 await page.locator('[aria-label="응시 신호 거르기"]').selectOption('attention');
 await page.locator('[aria-label="학생 이름 검색"]').fill('가상 학생');
 const record=a.getByRole('button',{name:'기록 보기',exact:true});await record.focus();await page.keyboard.press('Enter');
 await page.getByRole('dialog',{name:'가상 학생 가 · 기록',exact:true}).waitFor();
 const raw=result.calls.findLast(c=>c.p==='assignments/3/monitor');check('Record lookup retains actual student/target/attempt',raw.query.student==='20'&&raw.query.target==='10'&&raw.query.attempt==='1');
 await page.evaluate(()=>{window.__recordNode=document.querySelector('tbody[data-student="20"]');window.__focused=document.activeElement;});
 rows[0]=row(20,'가상 학생 가','away',3,12);await page.waitForTimeout(2300);
 check('Automatic 2s poll keeps record dialog, focus and exact row node',await page.evaluate(()=>document.querySelector('dialog.ojei-dialog')?.open&&window.__recordNode===document.querySelector('tbody[data-student="20"]')&&window.__focused===document.activeElement));
 await page.keyboard.press('Escape');check('Record Escape restores the same keyboard trigger',await record.evaluate(n=>document.activeElement===n));
 check('Polling preserves search and attention selection',await page.locator('[aria-label="학생 이름 검색"]').inputValue()==='가상 학생'&&await page.locator('[aria-label="응시 신호 거르기"]').inputValue()==='attention');
 rows[0]=row(20,'가상 학생 가','present',1,9);await refresh();check('Older event highwater cannot overwrite latest away state',/이탈 중/.test(await a.innerText())&&/이탈 3회/.test(await a.innerText()));
 fail=true;await refresh();check('Transport failure retains records and labels connection delay',/연결 지연 · 갱신 실패/.test(await summary())&&await a.count()===1);
 fail=false;rows[0]=row(20,'가상 학생 가','present',3,13);await refresh();check('Recovery clears fetch delay without erasing warning acknowledgement/history',!(await summary()).includes('갱신 실패')&&/복귀 확인/.test(await a.innerText()));
 const initialCount=result.calls.filter(c=>c.p==='assignments/3/submissions').length;
 await page.evaluate(()=>{window.__focusHidden=true;document.dispatchEvent(new Event('visibilitychange'));});await page.waitForTimeout(2200);
 check('Hidden teacher page pauses polling',result.calls.filter(c=>c.p==='assignments/3/submissions').length===initialCount);
 let resolve;hold={promise:new Promise(r=>{resolve=r;})};
 await page.evaluate(()=>{window.__focusHidden=false;document.dispatchEvent(new Event('visibilitychange'));});await until(()=>active===1);
 await page.evaluate(()=>{dispatchEvent(new Event('focus'));dispatchEvent(new Event('focus'));});await page.waitForTimeout(80);
 check('Visible refresh never overlaps in-flight request',maxActive===1);resolve();hold=null;await until(()=>active===0);await page.waitForTimeout(150);
 await page.locator('[aria-label="응시 신호 거르기"]').selectOption('all');rows[0]={...row(20,'가상 학생 가','away',1,1),attempt:2,targetId:10};await refresh();
 check('Retake acknowledgement is isolated from prior attempt',await a.getAttribute('data-attempt')==='2'&&/새 이탈 · 확인 필요/.test(await a.innerText()));
 await a.getByRole('button',{name:'가상 학생 가 · 경고 확인'}).click();
 rows[0]={...row(20,'가상 학생 가','present',2,2),attempt:2};await refresh();await a.getByRole('button',{name:'가상 학생 가 · 경고 확인'}).click();
 rows[0]={...row(20,'가상 학생 가','present',1,3),attempt:2};await refresh();
 check('Late episode-count correction downward never invents a new departure',/새 이탈 0명/.test(await summary()));
 rows[0]={...row(20,'가상 학생 가','away',0,4,{lastDepartureAt:date(10)}),attempt:2};await refresh();
 check('Zero observed departure counter is not fabricated into an episode',/새 이탈 0명/.test(await summary()));
 rows[0]={...row(20,'가상 학생 가','away',1,5,{lastDepartureAt:date(11),connection:'delayed'}),attempt:2};await refresh();
 check('Delayed away is last-observed state, never asserted currently away',/연결 확인 지연 · 마지막 확인: 이탈/.test(await a.innerText())&&/이탈 중 0명/.test(await summary()));
 await a.getByRole('button',{name:'가상 학생 가 · 경고 확인'}).click();
 rows[0]={...row(20,'가상 학생 가','away',1,6,{lastDepartureAt:date(12)}),attempt:2};await refresh();
 check('Same count with genuinely newer departure time warns again',/새 이탈 · 확인 필요/.test(await a.innerText()));
 rows[0]={...row(20,'가상 학생 가','unknown',1,7,{connection:'delayed'}),attempt:2,status:'graded',submitted:true};await refresh();
 check('Finished attempt preserves history without stale connection warning',!/연결 확인 지연/.test(await a.innerText())&&/이탈 1회/.test(await a.innerText()));
 const ackAll=page.locator('.ojei-focus-heading button');await ackAll.focus();await page.keyboard.press('Enter');
 check('Keyboard acknowledge-all keeps its focused control instead of dropping to body',await ackAll.innerText()==='확인됨'&&await ackAll.evaluate(n=>document.activeElement===n&&!n.hidden&&n.getAttribute('aria-disabled')==='true'));
 check('Acknowledging warning changes no source record or grade',rows[0].focus.departures===1&&result.calls.every(c=>c.method==='GET'));
 await context.close();
}
async function legacyBehavior(){
 await open(390,'dark');rows[1].needsFinalize=true;
 await page.goto('https://focus.test/teacher?assignment_id=3&step=progress');const r=page.locator('.ojei-list [data-student="20"][data-attempt]');await r.waitFor();
 check('Legacy pending-finalize action remains available',await page.getByRole('button',{name:'마감 채점 실행',exact:true}).isVisible());
 const record=r.getByRole('button',{name:'기록 보기',exact:true});await record.focus();await page.keyboard.press('Enter');await page.getByRole('dialog',{name:'가상 학생 가 · 기록',exact:true}).waitFor();
 check('Normalized presence records use Korean labels',await page.getByRole('dialog').getByText(/평가 화면 이탈 확인/).count()===1&&await page.getByRole('dialog').getByText(/평가 화면 복귀 확인/).count()===1);
 const events=await page.getByRole('dialog').innerText();check('Only paste displays character count; internal presence masks never look like written text',events.includes('붙여넣기 16자')&&!events.includes('4자')&&!events.includes('2자'));
 await page.evaluate(()=>{window.__legacyNode=document.querySelector('.ojei-list [data-student="20"][data-attempt]');window.__legacyButton=window.__legacyNode.querySelector('.ojei-row-tools button');window.__legacyFocus=document.activeElement;});
 rows[0]=row(20,'가상 학생 가','away',2,11);await page.waitForTimeout(2300);
 check('Legacy automatic 2s refresh preserves record window, focus, row and button',await page.evaluate(()=>document.querySelector('dialog.ojei-dialog').open&&window.__legacyNode===document.querySelector('.ojei-list [data-student="20"][data-attempt]')&&window.__legacyButton===window.__legacyNode.querySelector('.ojei-row-tools button')&&window.__legacyFocus===document.activeElement));
 await page.keyboard.press('Escape');check('Legacy raw record Escape returns keyboard focus',await record.evaluate(n=>document.activeElement===n));
 await r.getByRole('button',{name:'가상 학생 가 · 경고 확인'}).click();check('Legacy acknowledgement preserves original count and active badge',/새 이탈 0명/.test(await summary())&&/이탈 2회/.test(await r.innerText())&&/이탈 중/.test(await r.innerText()));
 await context.close();
}
(async()=>{browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});for(const width of [320,390,768,1440])for(const scheme of ['light','dark'])await inspect(width,scheme);await behavior();await legacyBehavior();check('No script errors or write requests',result.errors.length===0&&result.calls.every(c=>c.method==='GET'));result.status='passed';})()
 .catch(async e=>{result.status='failed';result.error=e.stack;process.exitCode=1;await page?.screenshot({path:path.join(out,'failure.png'),fullPage:true}).catch(()=>{});})
 .finally(async()=>{await browser?.close();result.sourceAfter=source();result.sourceStable=JSON.stringify(result.sourceBefore)===JSON.stringify(result.sourceAfter);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({status:result.status,checks:result.checks.length,states:result.states.length,maxConcurrentRequests:maxActive,sourceStable:result.sourceStable,error:result.error}));});
