'use strict';
// Production UI + native REST/Roster/SQLite + SocraticAI; deterministic AI/provider and WP identity boundaries.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawn}=require('node:child_process'),{createInterface}=require('node:readline'),{chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const project=path.resolve(__dirname,'../..'),addon=path.dirname(__dirname),core=path.join(project,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(project,'_notes/verification/essay-topic-pacing-20261205/ui/browser');fs.mkdirSync(out,{recursive:true});
const rpcPath=process.env.OJEI_SOCRATIC_RPC||path.join(__dirname,'fixtures/socratic-rpc.php');
const sourceFiles=['assets/app.js','assets/teacher.js','assets/app.css','assets/workflow.js'].map(f=>path.join(addon,f));
const sha=f=>crypto.createHash('sha256').update(fs.readFileSync(f)).digest('hex'),hashes=()=>Object.fromEntries(sourceFiles.map(f=>[path.relative(project,f).replaceAll('\\','/'),sha(f)]));
const result={status:'running',sourceBefore:hashes(),checks:[],states:[],calls:[],setup:[],pageErrors:[],limits:['Native REST callbacks, actual Roster and actual SQLite string-ID database, production SocraticAI and app UI. WordPress live identity/membership and InterviewAI/provider responses are explicit synthetic boundaries.','Production InterviewAI/AddonAiTaskRequestV1 and provider safety contracts are verified separately in tests/socratic-ai.php. This browser does not call an external model.','Outer WordPress ConsoleShell is not reconstructed. Operational assessment 28 is never read or written.']};
const php=spawn(process.env.PHP_BINARY||'D:/php/php.exe',['-d','extension=pdo_sqlite',rpcPath],{windowsHide:true,stdio:['pipe','pipe','pipe'],env:{...process.env,PHP_INI_SCAN_DIR:''}}),queue=[],stderr=[];
php.stderr.on('data',b=>stderr.push(b.toString()));createInterface({input:php.stdout}).on('line',line=>{const p=queue.shift();if(!p)return;try{p.resolve(JSON.parse(line));}catch(e){p.reject(e);}});php.on('exit',code=>{for(const p of queue.splice(0))p.reject(Error('PHP exited '+code));});
const rpc=(actor,method,p,body={},query={})=>new Promise((resolve,reject)=>{queue.push({resolve,reject});php.stdin.write(JSON.stringify({actor,method,path:p,body,query})+'\n');});
const check=(name,ok)=>{assert.ok(ok,name);result.checks.push(name);};
let browser,lastPage;
async function setup(p,body){const r=await rpc(1,'POST',p,body);result.setup.push({p,status:r.status});assert.equal(r.status,200,JSON.stringify(r));return r.body;}
async function open(role,actor,width,scheme,id,step='',clock=false){
 const mobile=width<500,context=await browser.newContext({viewport:{width,height:mobile?844:1000},locale:'ko-KR',isMobile:mobile,hasTouch:mobile,deviceScaleFactor:1});
 await context.route('**/*',async route=>{
  const req=route.request(),u=new URL(req.url());if(u.hostname!=='socratic.test')return route.abort('blockedbyclient');
  if(u.pathname.startsWith('/api/')){const call={actor,method:req.method(),p:u.pathname.slice(4),query:Object.fromEntries(u.searchParams),body:req.postDataJSON()||{}};result.calls.push(call);const r=await rpc(actor,call.method,call.p,call.body,call.query);call.status=r.status;if(r.status>=400)call.error=r.body;return route.fulfill({status:r.status,json:r.body});}
  let f;if(u.pathname.startsWith('/resources/'))f=path.join(core,u.pathname);else if(u.pathname.startsWith('/assets/'))f=path.join(addon,u.pathname);else if(u.pathname.startsWith('/core/'))f=path.join(core,'resources/features/assessment-workflow',u.pathname.slice(6));
  if(f&&fs.existsSync(f))return route.fulfill({path:f,contentType:f.endsWith('.css')?'text/css':f.endsWith('.js')?'text/javascript':f.endsWith('.woff2')?'font/woff2':'application/octet-stream'});
  if(!['/student','/teacher'].includes(u.pathname))return route.fulfill({status:404,body:''});
  const cfg={api:'/api/',nonce:'synthetic-native-rest',teacher:role==='teacher',student:role==='student',userId:actor};return route.fulfill({contentType:'text/html; charset=utf-8',body:'<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/resources/ui/css/oj-ui-system.css"><link rel="stylesheet" href="/assets/app.css"></head><body class="ojp-app"><div class="ojei" data-ojei data-config=\''+JSON.stringify(cfg)+'\'></div><script src="/resources/ui/js/oj-ui.js"></script><script src="/assets/workflow.js"></script><script src="/assets/teacher.js"></script><script src="/assets/app.js"></script></body></html>'});
 });
 const page=await context.newPage();lastPage=page;page.setDefaultTimeout(12000);page.on('pageerror',e=>result.pageErrors.push(e.message));if(clock)await page.clock.install();
 await page.goto('https://socratic.test/'+role+'?assignment_id='+id+(step?'&step='+step:''));await page.locator('.ojei-content').waitFor();await page.evaluate(s=>OJP.theme.setScheme(s),scheme);return {context,page};
}
async function main(){
 result.limits.push('Fixture-only per-assignment namespace time() advances server now; original started_at/deadline_at remain unchanged. Browser clock only exercises the existing whole-session timer.');
 const marker={kind:'topic_time',version:1,reviewPercent:10};
 const labels=['디지털 참여','디지털 이용 규칙','개인정보 보호'];
 const standards=labels.map((text,i)=>({code:'9정05-0'+(i+1),text}));
 async function create(title,minutes,paced){
  let s=await setup('/assignments',{title,persona:{subject:'정보',name:'교사',tone:'calm'}});
  s=await setup('/assignments/'+s.id+'/content',{revision:s.revision,title,topic:'각 상황에서 자신의 판단과 까닭을 설명하세요.',materials:[{name:'교사용 개념',text:'디지털 환경에서는 개인과 공동체가 함께 참여한다.'}],units:labels.map((title,i)=>({id:'u'+(i+1),kind:'concept',title,statement:'주제 '+(i+1)+'의 관계를 탐구한다.',public:false,core:true,checked:true})),outOfScope:'',persona:s.persona,confirm:true});
  s=await setup('/assignments/'+s.id+'/criteria',{revision:s.revision,learningGoals:['상황에 맞는 판단을 근거로 설명한다.'],standards,rubric:labels.map((label,i)=>({label,goal:'주제 '+(i+1)+'의 판단과 실행 방안을 연결한다.',units:['u'+(i+1)],standardCodes:[standards[i].code],unobservedScore:2,levels:[{score:0,achievementLevel:'추가 확인',description:'해당 판단을 확인하기 어렵다.'},{score:2,achievementLevel:'기초',description:'관련 조건을 일부 구별한다.'},{score:10,achievementLevel:'충분',description:'주제의 조건과 대안을 이유에 연결한다.'}]})),confirm:true});
  const plan={kind:'socratic',version:1,...(paced?{pacing:marker}:{}),criteria:labels.map((label,i)=>({evidence:label+' 상황에서 학생의 판단과 근거가 어떻게 연결되는지 살핀다.',publicContext:['학급 작품을 온라인 전시한다. 기기가 없는 친구도 함께 참여하려 한다.','학급 대화방에서 약속을 정한다. 서로 다른 의견이 올라온다.','동아리 참가 신청을 받는다. 필요한 정보를 정하고 보관 방법을 결정하려 한다.'][i]}))};
  s=await setup('/assignments/'+s.id+'/design',{revision:s.revision,mode:'socratic',limit:null,durationMinutes:minutes,blueprint:plan,approve:true});
  check(title+' explicit plan marker preserved',Object.hasOwn(s.blueprint,'pacing')===paced);
  await setup('/assignments/'+s.id+'/deploy',{revision:s.revision,targets:[{type:'group',id:'group:31'}],opensAt:null,closesAt:'2030-12-31T23:00:00Z'});return s.id;
 }
 const paced=await create('주제 권장시간40분',40,true),untimed=await create('시간 제한 없는 연결 문답',0,true),old=await create('기존 무표식 문답',40,false);result.assignments={paced,untimed,old};
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 for(const width of [320,1440])for(const scheme of ['light','dark']){
  const {context,page}=await open('teacher',1,width,scheme,paced,'design');await page.locator('[data-topic-pacing-description]').waitFor();
  check(width+scheme+' actual plan shows 12 minute topics plus 4 minute review',(await page.locator('[data-topic-pacing-description]').textContent()).includes('주제별 권장 약 12분 · 마지막 재확인 약 4분'));
  check(width+scheme+' teacher guide has no overflow and uses real scheme',await page.evaluate(s=>document.documentElement.dataset.ojpScheme===s&&document.documentElement.scrollWidth<=innerWidth+1,scheme));
  result.states.push({role:'teacher-paced',width,scheme});await page.screenshot({path:path.join(out,'teacher-paced-'+width+'-'+scheme+'.png'),fullPage:true});await context.close();
 }
 const oldBefore=await rpc(1,'GET','/assignments/'+old+'/detail');
 let {context,page}=await open('teacher',1,320,'dark',old,'design');await page.locator('[data-topic-pacing-description]').waitFor();
 check('Read-only old deployment explicitly preserves its original progression',(await page.locator('[data-topic-pacing-description]').textContent()).includes('기존 배포본은 주제별 시간배분 없이 원래 진행 방식'));
 await page.screenshot({path:path.join(out,'old-unmarked-teacher-320-dark.png'),fullPage:true});await context.close();
 ({context,page}=await open('student',6,320,'light',old));await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-bubble[data-kind=question]').waitFor();
 const oldSession=await rpc(6,'GET','/assignments/'+old+'/session');check('Old running session has no new pacing key or student topic display',!Object.hasOwn(oldSession.body,'currentPacing')&&await page.locator('[data-student-topic]').isHidden());
 const oldAfter=await rpc(1,'GET','/assignments/'+old+'/detail');check('Read and ordinary old-session start do not upgrade its definition',JSON.stringify(oldBefore.body.blueprint)===JSON.stringify(oldAfter.body.blueprint)&&!Object.hasOwn(oldAfter.body.blueprint,'pacing'));await context.close();
 ({context,page}=await open('student',6,390,'dark',untimed));await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-bubble[data-kind=question]').waitFor();
 const infinite=await rpc(6,'GET','/assignments/'+untimed+'/session');check('Untimed personal duration ignores a future group deadline for topic budgeting',infinite.body.currentPacing.phase==='untimed'&&infinite.body.currentPacing.recommendedSeconds===null&&infinite.body.currentPacing.remainingSeconds===null&&infinite.body.currentPacing.reviewReservedSeconds===null);
 check('Untimed student shows a topic without a separate time budget',(await page.locator('[data-student-topic]').textContent())==='현재 주제 · '+labels[0]&&!/분|초/.test(await page.locator('[data-student-topic]').textContent()));await context.close();
 ({context,page}=await open('student',7,320,'dark',paced));await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-bubble[data-kind=question]').waitFor();
 check('320 dark current-topic notice wraps without overflow and uses the real theme',await page.locator('[data-student-topic]').textContent()==='현재 주제 · '+labels[0]&&await page.evaluate(()=>document.documentElement.dataset.ojpScheme==='dark'&&document.documentElement.scrollWidth<=innerWidth+1));
 result.states.push({role:'student-paced',width:320,scheme:'dark'});await page.screenshot({path:path.join(out,'student-topic-320-dark.png'),fullPage:true});await context.close();
 ({context,page}=await open('student',6,390,'light',paced,'',true));await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-bubble[data-kind=question]').waitFor();
 const state=async()=>{const r=await rpc(6,'GET','/assignments/'+paced+'/session');assert.equal(r.status,200);return r.body;};
 const s0=await state(),clockBefore=(await rpc(1,'POST','/fixture/clock.state',{assignment:paced,student:6})).body;
 result.phases=[s0.currentPacing];check('Initial server budget reserves 4 minutes and about 12 for the first topic',s0.currentPacing.criterionIndex===1&&Math.abs(s0.currentPacing.recommendedSeconds-720)<=2&&s0.currentPacing.reviewReservedSeconds===240);
 const input=page.locator('.ojei-composer textarea');let issued=1;
 async function answer(text){await input.fill(text);await page.locator('.ojei-composer').getByRole('button',{name:'보내기',exact:true}).click();issued++;await page.waitForFunction(n=>document.querySelectorAll('.ojei-bubble[data-kind=question]').length===n,issued);await page.waitForFunction(()=>!document.querySelector('.ojei-composer textarea').readOnly);return state();}
 let s=await answer('기기가 없어도 참여할 방법이 필요해요.');check('A short unresolved answer stays connected to the current topic',s.currentPacing.criterionIndex===1&&s.currentPacing.phase==='topic'&&s.status==='active');
 await rpc(1,'POST','/fixture/clock.advance',{assignment:paced,seconds:30});await rpc(1,'POST','/fixture/socratic-provider',{settledCriteria:[1]});
 s=await answer('함께 사용하는 장치를 마련하면 기기가 없는 친구도 작품을 올릴 수 있어요.');result.phases.push(s.currentPacing);
 check('Sufficient evidence moves early and reallocates saved time',s.currentPacing.criterionIndex===2&&s.currentPacing.recommendedSeconds>720&&s.status==='active');
 const budget=s.currentPacing.recommendedSeconds;
 await input.fill('권장시간이 지나도 작성 중인 현재 답변');const beforeBoundary=await page.locator('[data-student-topic]').textContent();
 await rpc(1,'POST','/fixture/clock.advance',{assignment:paced,seconds:budget+5});
 check('Soft time boundary never interrupts the current answer or changes the client topic early',await input.inputValue()==='권장시간이 지나도 작성 중인 현재 답변'&&await page.locator('[data-student-topic]').textContent()===beforeBoundary);
 s=await answer('서로 다른 의견을 들을 규칙을 먼저 정하겠어요.');result.phases.push(s.currentPacing);
 check('Topic budget changes scope only after receiving the current answer',s.currentPacing.criterionIndex===3&&s.status==='active'&&s.grade===null);
 await rpc(1,'POST','/fixture/clock.advance',{assignment:paced,seconds:Math.max(0,2161-30-budget-5)});
 s=await answer('신청에 꼭 필요한 항목만 받겠어요.');result.phases.push(s.currentPacing);
 check('Final review revisits an already asked but unresolved topic',s.currentPacing.phase==='review'&&s.currentPacing.criterionIndex===2&&s.status==='active'&&s.grade===null);
 check('Student topic notice consumes server review state without introducing a timer',(await page.locator('[data-student-topic]').textContent())==='마지막 재확인 · '+labels[1]&&!/분|초|마감/.test(await page.locator('[data-student-topic]').textContent()));
 await page.screenshot({path:path.join(out,'student-review-390-light.png'),fullPage:true});
 const clockAfter=(await rpc(1,'POST','/fixture/clock.state',{assignment:paced,student:6})).body;check('Server-clock scenario preserves original session start and deadline bytes',JSON.stringify(clockAfter)===JSON.stringify(clockBefore));
 await rpc(1,'POST','/fixture/clock.advance',{assignment:paced,seconds:360});const deadlineResponse=page.waitForResponse(r=>new URL(r.url()).pathname.endsWith('/advance')&&r.request().method()==='POST'&&r.status()===200);await page.clock.fastForward(400000);await deadlineResponse;
 const completed=page.locator('[data-ojei-completion="completed"]');
 await completed.getByRole('heading',{name:'평가 응시 완료',exact:true}).waitFor();
 check('Student completion shows the whole-session time-limit reason',await completed.getByText('응시 시간이 끝나 문답을 마쳤습니다.',{exact:true}).isVisible());
 const ended=await state(),monitor=await rpc(1,'GET','/assignments/'+paced+'/monitor',{}, {rosterScope:'current',student:6});
 check('Only the whole-session deadline and original final-answer grace finish the assessment',ended.status==='graded'&&ended.closedReason==='time_limit');
 check('Whole-session completion preserves verified score and applies rubric base only to remaining gaps',monitor.body.detail.grade.items[0].score===10&&!monitor.body.detail.grade.items[0].baseScoreApplied&&monitor.body.detail.grade.items.slice(1).every(i=>i.score===2&&i.baseScoreApplied)&&monitor.body.detail.grade.total===14);
 result.finalGrade=monitor.body.detail.grade;await context.close();
 check('No page script errors',result.pageErrors.length===0);result.status='passed';
}
main().catch(async e=>{result.status='failed';result.error=e.stack;process.exitCode=1;if(lastPage&&!lastPage.isClosed())await lastPage.screenshot({path:path.join(out,'failure.png'),fullPage:true});}).finally(async()=>{await browser?.close();php.stdin.end();php.kill();result.stderr=stderr;result.sourceAfter=hashes();result.sourceStable=JSON.stringify(result.sourceBefore)===JSON.stringify(result.sourceAfter);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({status:result.status,checks:result.checks.length,states:result.states.length,error:result.error,sourceStable:result.sourceStable}));});
