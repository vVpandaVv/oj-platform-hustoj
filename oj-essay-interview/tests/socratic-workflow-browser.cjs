'use strict';
// Production UI + native REST/Roster/SQLite + SocraticAI; deterministic AI/provider and WP identity boundaries.
const fs=require('node:fs'),path=require('node:path'),assert=require('node:assert/strict'),crypto=require('node:crypto');
const {spawn}=require('node:child_process'),{createInterface}=require('node:readline'),{chromium}=require(process.env.PLAYWRIGHT_PATH||'playwright');
const project=path.resolve(__dirname,'../..'),addon=path.dirname(__dirname),core=path.join(project,'oj-integration-rebuild/oj-platform');
const out=process.env.OJEI_OUTPUT||path.join(project,'_notes/verification/essay-socratic-achievement-20261205/ui/browser');fs.mkdirSync(out,{recursive:true});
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
 let s=await setup('/assignments',{title:'성취기준 기반 소크라테스 문답',persona:{subject:'정보',name:'교사',tone:'calm'}});check('New assignment defaults to explicit socratic policy with null limit',s.mode==='socratic'&&s.limit===null&&s.dialoguePolicy?.kind==='socratic');
 s=await setup('/assignments/'+s.id+'/content',{revision:s.revision,title:s.title,topic:'생활 속 디지털 참여를 생각하며 자신의 판단을 설명하세요.',materials:[{name:'교사용 개념',text:'매체의 발전은 정보 이용 방식에 영향을 준다.'}],units:[{id:'u1',kind:'concept',title:'참여 조건',statement:'참여를 어렵게 하는 조건을 분석한다.',public:false,core:true,checked:true}],outOfScope:'',persona:s.persona,learningGoals:['디지털 참여를 넓히는 대안을 판단한다.'],standards:[{code:'9정05-01',text:'디지털 사회의 특성과 변화를 탐구한다.'}],confirm:true});
 s=await setup('/assignments/'+s.id+'/criteria',{revision:s.revision,learningGoals:['디지털 참여를 넓히는 대안을 판단한다.'],standards:[{code:'9정05-01',text:'디지털 사회의 특성과 변화를 탐구한다.'}],rubric:[{label:'참여 대안',goal:'참여의 제약과 실행 가능한 대안을 연결한다.',units:['u1'],standardCodes:['9정05-01'],unobservedScore:2,levels:[{score:0,achievementLevel:'추가 확인',description:'사례와 관련된 판단을 확인하기 어렵다.'},{score:2,achievementLevel:'기초',description:'일부 제약을 구별한다.'},{score:10,achievementLevel:'충분',description:'제약의 원인과 적절한 대안을 근거로 연결한다.'}]}],confirm:true});
 const id=s.id;result.assignment=id;
 browser=await chromium.launch({headless:true,executablePath:process.env.CHROMIUM_PATH||'C:/Program Files/Google/Chrome/Application/chrome.exe'});
 let {context,page}=await open('teacher',1,1440,'light',id,'design');await page.getByLabel('확인할 수행과 근거',{exact:true}).waitFor();
 check('No scripted question or question-limit inputs in new mode',await page.getByLabel('최대 질문 수 (2~32)',{exact:true}).count()===0&&await page.getByLabel('공통 질문',{exact:true}).count()===0);
 await page.getByLabel('확인할 수행과 근거',{exact:true}).fill('학생이 사례에서 제약을 찾아 제안한 방법과 그 이유를 연결하는지 확인한다.');
 await page.getByLabel('학생에게 공개할 맥락',{exact:true}).fill('동아리가 작품을 온라인으로 전시한다. 스마트폰이 없는 학생과 작은 글씨를 읽기 어려운 학생도 함께 참여하려고 한다.');
 await page.getByLabel('응시 시간 제한 사용',{exact:true}).check();await page.getByLabel('학생 한 명의 응시 시간 (분)',{exact:true}).fill('40');
 await page.getByRole('button',{name:'저장 후 검토',exact:true}).click();await page.waitForURL(u=>u.searchParams.get('step')==='review');check('Teacher review exposes standard and achievement names without null question count',(await page.locator('.ojei-content').textContent()).includes('9정05-01')&&!(await page.locator('.ojei-content').textContent()).includes('null문항'));
 await page.locator('.ojei-review-details summary').click();await page.screenshot({path:path.join(out,'teacher-plan-1440-light.png'),fullPage:true});
 await page.getByRole('button',{name:'검토 확정 · 배포로',exact:true}).click();await page.waitForURL(u=>u.searchParams.get('step')==='deploy');
 const approved=await rpc(1,'GET','/assignments/'+id+'/detail');check('Actual approved plan preserves null policy and criterion links',approved.body.mode==='socratic'&&approved.body.limit===null&&approved.body.blueprint.kind==='socratic'&&approved.body.rubric[0].standardCodes[0]==='9정05-01');
 await setup('/assignments/'+id+'/deploy',{revision:approved.body.revision,targets:[{type:'group',id:'group:31'}],opensAt:null,closesAt:'2030-12-31T23:00:00Z'});await context.close();
 for(const width of [320,390,768,1440])for(const scheme of ['light','dark']){
  ({context,page}=await open('teacher',1,width,scheme,id,'design'));await page.getByLabel('확인할 수행과 근거',{exact:true}).waitFor();
  check(width+scheme+' teacher plan keeps criteria links and avoids overflow',await page.evaluate(s=>document.documentElement.dataset.ojpScheme===s&&document.documentElement.scrollWidth<=innerWidth+1,scheme)&&(await page.locator('.ojei-content').textContent()).includes('9정05-01'));
  check(width+scheme+' deployed plan fields are immutable',await page.getByLabel('확인할 수행과 근거',{exact:true}).isDisabled()&&await page.locator('[data-mode=socratic]').isDisabled());
  check(width+scheme+' no conditional placeholder text leaks into plan',await page.locator('.ojei-content').evaluate(n=>![...n.childNodes].some(child=>child.nodeType===Node.TEXT_NODE&&child.textContent.trim()==='null')));
  const auto=page.getByLabel('자동 공개 사용 안 함 · 교사 검토 후 직접 공개',{exact:true});check(width+scheme+' automatic publication is explicitly disabled',await auto.isDisabled()&&!await auto.isChecked());
  result.states.push({role:'teacher-plan',width,scheme});await page.screenshot({path:path.join(out,'teacher-plan-'+width+'-'+scheme+'.png'),fullPage:true});await context.close();
  ({context,page}=await open('student',6,width,scheme,id));await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).waitFor();
  const text=await page.locator('.ojei-content').textContent();check(width+scheme+' start has unlimited label without invented numeric cap',text.includes('질문 수 상한 없음')&&!/최대\s*(?:null|0|32)문항/.test(text));
  check(width+scheme+' real theme and no horizontal overflow',await page.evaluate(s=>document.documentElement.dataset.ojpScheme===s&&document.documentElement.scrollWidth<=innerWidth+1,scheme));
  result.states.push({role:'student-start',width,scheme});await page.screenshot({path:path.join(out,'start-'+width+'-'+scheme+'.png'),fullPage:true});await context.close();
 }
 ({context,page}=await open('student',6,320,'light',id));await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-bubble[data-kind=question]').waitFor();
 check('First question dynamically traverses production SocraticAI provider route',(await rpc(1,'POST','/fixture/socratic-provider',{})).body.calls.some(c=>c.mode==='socratic_question'));
 check('Public situation is shown alongside dynamic question',await page.locator('.ojei-reading-text').allTextContents().then(a=>a.some(t=>t.includes('스마트폰이 없는 학생'))));
 const input=page.locator('.ojei-composer textarea');
 for(let turn=1;turn<=34;turn++){
  await input.fill(turn===1?'몰라요.':turn===2?'무슨 뜻인가요?':'조금 더 생각해 볼게요.');await page.locator('.ojei-composer').getByRole('button',{name:'보내기',exact:true}).click();
  await page.waitForFunction(n=>document.querySelectorAll('.ojei-bubble[data-kind=question]').length===n,turn+1);await page.waitForFunction(()=>!document.querySelector('.ojei-composer textarea').readOnly);
 }
 const ongoing=await rpc(6,'GET','/assignments/'+id+'/session');check('More than 32 questions and short/asks-back answers do not force completion',ongoing.body.status==='active'&&ongoing.body.turn===35&&ongoing.body.limit===null);
 check('Ongoing counter contains question number without denominator',(await page.locator('.ojei-chat-topic').textContent()).includes('질문 35')&&!(await page.locator('.ojei-chat-topic').textContent()).includes('/ null'));
 await input.fill('전송하지 않은 고유 초안');const offset=result.calls.length;await page.getByRole('button',{name:'평가 마치기',exact:true}).click();const stop=page.getByRole('dialog',{name:'평가를 마칠까요?',exact:true});await stop.waitFor();await page.keyboard.press('Escape');await stop.waitFor({state:'hidden'});
 check('Stop Escape leaves answer draft and sends no mutation',await input.inputValue()==='전송하지 않은 고유 초안'&&result.calls.slice(offset).every(c=>c.method==='GET'));
 await page.getByRole('button',{name:'평가 마치기',exact:true}).click();await stop.getByRole('button',{name:'받은 답변만으로 마치기',exact:true}).click();await page.getByRole('heading',{name:'평가 안내',exact:true}).waitFor();
 const stopped=await rpc(6,'GET','/assignments/'+id+'/session');check('Explicit stop uses actual attempt/turn without posting draft',stopped.body.status==='graded'&&stopped.body.closedReason==='student_stop'&&result.calls.findLast(c=>c.p.endsWith('/stop')).body.answer===undefined);
 await page.getByText('전송하지 않은 작성 내용',{exact:true}).click();check('Unsent answer is separately retained locally and absent from received transcript',(await page.locator('.ojei-content').textContent()).includes('전송하지 않은 고유 초안')&&!JSON.stringify(stopped.body.messages).includes('전송하지 않은 고유 초안'));
 await page.screenshot({path:path.join(out,'student-stopped-local-draft-320-light.png'),fullPage:true});await context.close();
 ({context,page}=await open('teacher',1,1440,'light',id,'grading'));await page.locator('.ojei-grade-side [role=radiogroup]').waitFor();
 check('Teacher sees deferred judgement and zero remains an available explicit rubric level',(await page.locator('.ojei-grade-side').textContent()).includes('판정 유보')&&await page.locator('.ojei-grade-side [role=radio][data-score="0"]').count()===1&&await page.locator('.ojei-grade-side [role=radio][aria-checked=true]').count()===0);
 await page.screenshot({path:path.join(out,'teacher-deferred-1440-light.png'),fullPage:true});
 await page.locator('.ojei-grade-side [role=radio][data-score="10"]').click();await page.getByRole('textbox',{name:'참여 대안 판단 근거',exact:true}).fill('학생의 실제 문답 전체를 검토하고 등록된 충분 수행을 확인했다.');
 await page.locator('.ojei-grade-side').getByRole('button',{name:'점수 승인',exact:true}).click();await page.locator('.ojei-notice').getByText(/점수를 승인해 비공개로 저장/).waitFor();
 const confirmed=await rpc(1,'GET','/assignments/'+id+'/monitor',{}, {rosterScope:'current',student:6});check('Teacher direct rubric selection resolves null without converting it to zero',confirmed.body.detail.teacherGrade.total===10&&confirmed.body.detail.teacherGrade.complete===true);
 await page.locator('[data-step=report]').click();const host=page.locator('.ojei-common-documents');await host.locator('[data-af-step=report]').waitFor();
 for(const [kind,label,text] of [['report','보고서 초안','새 소크라테스 문답 원문을 검토한 독립 보고서'],['feedback','피드백 초안','학생이 한 말과 후속 문답에 근거한 피드백'],['note','특기사항 초안','문답에서 확인한 수행을 기록함.']]){
  await host.locator('[data-af-step='+kind+']').click();await host.getByLabel(label,{exact:true}).fill(text);await host.getByRole('button',{name:'초안 저장',exact:true}).click();await host.getByRole('button',{name:'이 초안 승인',exact:true}).click();await host.getByText('현재 승인판',{exact:true}).waitFor();
 }
 const docs=await host.evaluate(h=>h.workflowController.getState());check('All three independent documents still approve in the same new assessment',['feedback','note','report'].every(k=>!!docs.outputs[k].approved));
 await host.locator('[data-af-step=publication]').click();await host.getByLabel('승인 보고서',{exact:true}).check();await host.getByRole('button',{name:'선택한 승인판 공개',exact:true}).click();await host.getByText(/현재 공개일/).waitFor();
 const own=await open('student',6,390,'dark',id);await own.page.getByRole('button',{name:'공개 보고서 PDF 다운로드',exact:true}).waitFor();const download=own.page.waitForEvent('download');await own.page.getByRole('button',{name:'공개 보고서 PDF 다운로드',exact:true}).click();const pdf=await download;await pdf.saveAs(path.join(out,'socratic-approved-publication.pdf'));check('New assessment uses the existing public report and actual PDF download',fs.readFileSync(path.join(out,'socratic-approved-publication.pdf')).subarray(0,4).toString()==='%PDF');await own.context.close();await context.close();
 const twins=[];for(let i=0;i<2;i++){const copy=await setup('/assignments/'+id+'/copy',{});await setup('/assignments/'+copy.id+'/deploy',{revision:copy.revision,targets:[{type:'group',id:'group:31'}],opensAt:null,closesAt:'2030-12-31T23:00:00Z'});twins.push(copy.id);}
 const [a,b]=twins;({context,page}=await open('student',8,320,'light',a,'',true));await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-bubble[data-kind=question]').waitFor();
 await page.locator('.ojei-composer textarea').fill('A에만 속한 미전송 답변');
 await context.route('**/api/assignments/'+a+'/stop',route=>{result.calls.push({actor:8,method:'POST',p:'/assignments/'+a+'/stop',body:route.request().postDataJSON(),status:503,injectedTransportFailure:true});return route.fulfill({status:503,json:{message:'격리된 종료 응답 불확실 경계'}});});
 await context.route('**/api/assignments/'+a+'/session',route=>route.fulfill({status:503,json:{message:'격리된 상태 조회 불가'}}));
 await page.getByRole('button',{name:'평가 마치기',exact:true}).click();await page.getByRole('dialog',{name:'평가를 마칠까요?',exact:true}).getByRole('button',{name:'현재 답변을 보내고 마치기',exact:true}).click();await page.getByRole('button',{name:'종료 결과 다시 확인',exact:true}).waitFor();
 check('Uncertain stop holds the original evaluation payload',await page.locator('.ojei-composer textarea').getAttribute('readonly')!==null&&result.calls.findLast(c=>c.injectedTransportFailure).body.answer==='A에만 속한 미전송 답변');
 await rpc(1,'POST','/fixture/socratic-expire',{assignment:a,student:8});await page.clock.fastForward(40*60*1000+121000);await page.getByRole('link',{name:'평가 목록',exact:true}).waitFor();await page.getByRole('link',{name:'평가 목록',exact:true}).click();
 await page.locator('.ojei-task-list a[href*="assignment_id='+b+'"]').click();await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).waitFor();
 await page.getByRole('button',{name:'전체화면으로 시작',exact:true}).click();await page.locator('.ojei-bubble[data-kind=question]').waitFor();check('Other evaluation with identical attempt and turn is not frozen by old stop',await page.getByRole('button',{name:'종료 결과 다시 확인',exact:true}).count()===0&&await page.getByRole('button',{name:'평가 마치기',exact:true}).isEnabled());
 await page.locator('.ojei-composer textarea').fill('B의 마지막 답변만 보냅니다.');await page.getByRole('button',{name:'평가 마치기',exact:true}).click();await page.getByRole('dialog',{name:'평가를 마칠까요?',exact:true}).getByRole('button',{name:'현재 답변을 보내고 마치기',exact:true}).click();await page.getByRole('heading',{name:'평가 안내',exact:true}).waitFor();
 const bStop=result.calls.findLast(c=>c.p==='/assignments/'+b+'/stop');check('Cross-evaluation retry cannot send A answer to B endpoint',bStop?.body.attempt===1&&bStop.body.turn===1&&bStop.body.answer==='B의 마지막 답변만 보냅니다.'&&!JSON.stringify(bStop.body).includes('A에만'));
 const bState=await rpc(8,'GET','/assignments/'+b+'/session');check('Explicit final answer is received exactly once by the selected evaluation',bState.body.messages.filter(m=>m.role==='student'&&m.text==='B의 마지막 답변만 보냅니다.').length===1);
 result.crossEvaluation={a,b,attempt:1,turn:1,passed:true};await page.screenshot({path:path.join(out,'cross-evaluation-stop-b-320-light.png'),fullPage:true});await context.close();
 ({context,page}=await open('teacher',1,390,'dark',a,'grading'));await page.locator('.ojei-grade-side [role=radiogroup]').waitFor({state:'attached'});await page.getByRole('group',{name:'채점 영역',exact:true}).getByRole('button',{name:'루브릭',exact:true}).click();await page.locator('.ojei-grade-side [role=radiogroup]').waitFor();
 const expired=await rpc(1,'GET','/assignments/'+a+'/monitor',{}, {rosterScope:'current',student:8});
 check('Timed incomplete observation uses the selected nonzero base score',expired.body.detail.grade.items[0].score===2&&expired.body.detail.grade.items[0].baseScoreApplied===true&&expired.body.detail.grade.total===2);
 check('Time base score is labelled separately from observed achievement in mobile grading',(await page.locator('.ojei-grade-side').textContent()).includes('시간 기본점수 2점')&&(await page.locator('.ojei-grade-side').textContent()).includes('성취가 확인된 점수는 아닙니다'));
 await page.screenshot({path:path.join(out,'teacher-time-base-390-dark.png'),fullPage:true});await context.close();
 check('No page script errors',result.pageErrors.length===0);result.status='passed';
}
main().catch(async e=>{result.status='failed';result.error=e.stack;process.exitCode=1;if(lastPage&&!lastPage.isClosed())await lastPage.screenshot({path:path.join(out,'failure.png'),fullPage:true});}).finally(async()=>{await browser?.close();php.stdin.end();php.kill();result.stderr=stderr;result.sourceAfter=hashes();result.sourceStable=JSON.stringify(result.sourceBefore)===JSON.stringify(result.sourceAfter);fs.writeFileSync(path.join(out,'results.json'),JSON.stringify(result,null,2)+'\n');console.log(JSON.stringify({status:result.status,checks:result.checks.length,states:result.states.length,error:result.error,sourceStable:result.sourceStable}));});
