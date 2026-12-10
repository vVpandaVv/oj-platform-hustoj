'use strict';
const test=require('node:test'),assert=require('node:assert/strict'),fs=require('node:fs'),path=require('node:path');
const {JSDOM}=require('jsdom');
const tick=()=>new Promise(resolve=>setImmediate(resolve));
function fixture(t,step='design'){
 const dom=new JSDOM('<div id="root"></div>',{url:'https://essay.invalid/?assignment_id=3&step='+step,runScripts:'outside-only'});t.after(()=>dom.window.close());
 const w=dom.window,d=w.document;w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
 w.OJP={confirm:()=>Promise.resolve(true)};
 const assignment={id:3,title:'성취 수행 문답',topic:'상황을 살피고 자신의 생각을 말해 보세요.',status:'criteria_confirmed',revision:4,mode:'socratic',limit:null,durationMinutes:40,targets:[],aiAvailable:true,
  dialoguePolicy:{kind:'socratic',version:1},standards:[{code:'9정05-01',text:'디지털 사회의 변화를 탐구한다.'}],learningGoals:['참여를 넓히는 대안을 판단한다.'],units:[{id:'u1',kind:'concept',title:'참여',statement:'참여를 넓힌다.',core:true,public:false,checked:true}],
  settings:{practice:false,reflection:true,publishImmediately:false,revealAfterClose:false,signalThreshold:3,engine:3},
  rubric:[{label:'참여 대안',goal:'이유와 대안을 연결한다.',max:10,units:['u1'],standardCodes:['9정05-01'],unobservedScore:2,levels:[{score:2,achievementLevel:'기초',description:'문제를 구별한다.'},{score:10,achievementLevel:'충분',description:'원인과 대안을 근거로 연결한다.'}]}],
  blueprint:{kind:'socratic',version:1,criteria:[{evidence:'참여를 가로막는 조건과 대안을 연결하는 수행',publicContext:'동아리가 작품을 온라인으로 공개한다. 스마트폰이 없는 학생도 있다.'}]}};
 const calls=[];
 w.fetch=async(url,opts)=>{const p=url.pathname.slice(5),body=opts.body&&JSON.parse(opts.body);calls.push({p,body});let value;
  if(p==='assignments/3/detail')value=assignment;
  else if(p==='assignments/3/design'){assert.equal(body.mode,'socratic');assert.equal(body.limit,null);assert.equal(body.blueprint.kind,'socratic');assert.equal(body.blueprint.version,1);assert.equal(Object.hasOwn(body,'questions'),false);Object.assign(assignment,{revision:assignment.revision+1,blueprint:body.blueprint,status:body.approve?'design_approved':'criteria_confirmed'});value=assignment;}
  else if(p==='assignments/3/criteria'){Object.assign(assignment,{rubric:body.rubric,standards:body.standards,learningGoals:body.learningGoals,revision:assignment.revision+1});value=assignment;}
  else if(p==='assignments/3/settings'){assignment.settings={...assignment.settings,...body.settings};value=assignment;}
  else if(p==='assignments/3/ai/rubric')value={rubric:assignment.rubric};
  else if(p==='assignments/3/rehearse')value={question:'이 상황에서 어떤 판단을 하겠어요?',ledger:{},basis:{mode:'socratic',criterion:'참여 대안',purpose:'diagnose',gap:''}};
  else throw Error('Unexpected route '+p);
  return {ok:true,status:200,json:async()=>value};};
 w.eval(fs.readFileSync(path.resolve(__dirname,'../assets/teacher.js'),'utf8'));
 w.OJEssayTeacher(d.getElementById('root'),{api:'/api/',nonce:'fixture'});
 const click=async(label,where=d)=>{const b=[...where.querySelectorAll('button')].find(n=>!n.closest('[hidden]')&&(n.getAttribute('aria-label')||n.textContent)===label);assert.ok(b,'Missing '+label);assert.equal(b.disabled,false);b.click();await tick();};
 return {w,d,assignment,calls,click};
}
test('socratic performance plan has no scripted questions or numeric limit and review preserves policy',async t=>{
 const f=fixture(t);await tick();const {d,calls,click}=f;
 assert.equal(d.querySelector('[data-mode=socratic]').getAttribute('aria-pressed'),'true');
 const labels=[...d.querySelectorAll('.ojei-content label>span')].map(n=>n.textContent);
 assert.ok(!labels.some(s=>s.includes('최대 질문')||s==='공통 질문'||s==='시작 질문'));
 assert.ok(labels.includes('확인할 수행과 근거'));assert.ok(labels.includes('학생에게 공개할 맥락'));
 assert.match(d.querySelector('.ojei-content').textContent,/9정05-01/);assert.match(d.querySelector('.ojei-content').textContent,/기초 · 2점/);
 const evidence=[...d.querySelectorAll('label')].find(n=>n.firstChild?.textContent==='확인할 수행과 근거').querySelector('textarea');evidence.value='학생이 제시한 제약과 실행 가능한 대안의 관계';evidence.dispatchEvent(new f.w.Event('input',{bubbles:true}));
 await click('저장 후 검토');assert.equal(calls.at(-1).body.blueprint.criteria[0].evidence,evidence.value);assert.deepEqual(calls.at(-1).body.blueprint.pacing,{kind:'topic_time',version:1,reviewPercent:10});assert.match(d.querySelector('.ojei-content').textContent,/질문 상한없음/);
 assert.doesNotMatch(d.querySelector('.ojei-content').textContent,/연결된 발문이 없습니다|null문항/);
 await click('검토 확정 · 배포로');assert.equal(calls.at(-1).body.approve,true);assert.equal(calls.at(-1).body.limit,null);assert.equal(calls.at(-1).body.blueprint.criteria[0].publicContext,f.assignment.blueprint.criteria[0].publicContext);
});
test('rubric standard links and achievement names survive teacher edits and draft AI receives unsaved standards',async t=>{
 const f=fixture(t,'goals');await tick();const {d,w,calls,click}=f;
 const label=n=>[...d.querySelectorAll('label')].find(l=>l.firstChild?.textContent===n);
 const base=label('시간 종료 시 기본점수').querySelector('select');assert.equal(base.value,'2');
 const names=[...d.querySelectorAll('label')].filter(l=>l.firstChild?.textContent==='성취수준 이름').map(l=>l.querySelector('input'));assert.deepEqual(names.map(n=>n.value),['기초','충분']);
 names[0].value='관찰 기초';names[0].dispatchEvent(new w.Event('input',{bubbles:true}));
 await click('임시 저장');const saved=calls.at(-1).body;assert.deepEqual(saved.rubric[0].standardCodes,['9정05-01']);assert.equal(saved.rubric[0].levels[0].achievementLevel,'관찰 기초');assert.equal(saved.rubric[0].unobservedScore,2);
 const code=d.querySelector('[aria-label="성취기준 코드"]');code.value='9정05-03';code.dispatchEvent(new w.Event('input',{bubbles:true}));
 await click('AI 초안');assert.equal(calls.at(-1).p,'assignments/3/ai/rubric');assert.equal(calls.at(-1).body.standards[0].code,'9정05-03');assert.deepEqual(calls.at(-1).body.learningGoals,['참여를 넓히는 대안을 판단한다.']);
});
test('socratic ignores inherited automatic publication without silently saving settings',async t=>{
 const f=fixture(t);f.assignment.settings.publishImmediately=true;await tick();
 const box=[...f.d.querySelectorAll('.ojei-settings label')].find(l=>l.textContent.includes('자동 공개 사용 안 함')).querySelector('input');
 assert.equal(box.disabled,true);assert.equal(box.checked,false);assert.match(f.d.querySelector('.ojei-settings').textContent,/기존 자동 공개 저장값은 이 방식에서 사용하지 않습니다/);
 assert.equal(f.calls.filter(c=>c.p.endsWith('/settings')).length,0);assert.equal(f.assignment.settings.publishImmediately,true);
 await f.click('저장',f.d.querySelector('.ojei-settings'));assert.equal(f.calls.at(-1).body.settings.publishImmediately,false);assert.equal(f.assignment.settings.publishImmediately,false);
});
test('40 minutes and three criteria show a soft 12 minute topic guide and 4 minute review',async t=>{
 const f=fixture(t);f.assignment.rubric=Array.from({length:3},(_,i)=>({...f.assignment.rubric[0],label:'주제 '+(i+1)}));
 f.assignment.blueprint.criteria=Array.from({length:3},()=>({...f.assignment.blueprint.criteria[0]}));await tick();
 const guide=f.d.querySelector('[data-topic-pacing-description]').textContent;
 assert.match(guide,/주제별 권장 약 12분 · 마지막 재확인 약 4분/);
 assert.match(guide,/질문이 나온 뒤 답을 제출할 때까지/);
 assert.match(guide,/전체 마감 전에는 주제 권장시간이 지나도 작성 중인 답변을 끊지 않습니다/);
 assert.match(guide,/답변을 받은 뒤 다음 주제로 넘어갈지 정합니다/);
 assert.match(guide,/AI 응답을 기다리는 동안에도 전체 마감 시각은 유지/);
 const timed=[...f.d.querySelectorAll('label')].find(n=>n.textContent==='응시 시간 제한 사용').querySelector('input');timed.click();
 assert.match(f.d.querySelector('[data-topic-pacing-description]').textContent,/시간 제한 없이 근거를 따라/);
 assert.doesNotMatch(f.d.querySelector('[data-topic-pacing-description]').textContent,/12분|4분/);
 await f.click('임시 저장');assert.equal(f.calls.at(-1).body.durationMinutes,0);assert.deepEqual(f.calls.at(-1).body.blueprint.pacing,{kind:'topic_time',version:1,reviewPercent:10});
});
test('unmarked deployed plan remains unmarked in read-only design and rehearsal',async t=>{
 const f=fixture(t);f.assignment.status='deployed';const original=JSON.stringify(f.assignment.blueprint);await tick();
 assert.match(f.d.querySelector('[data-topic-pacing-description]').textContent,/기존 배포본.*원래 진행 방식/);
 assert.equal(JSON.stringify(f.assignment.blueprint),original);assert.equal(f.calls.filter(c=>c.p.endsWith('/design')).length,0);
 await f.click('직접 해 보기');assert.equal(f.calls.at(-1).p,'assignments/3/rehearse');assert.equal(Object.hasOwn(f.calls.at(-1).body.blueprint,'pacing'),false);assert.equal(JSON.stringify(f.assignment.blueprint),original);
});
test('review of deployed unmarked plan describes its original policy without adding a marker',async t=>{
 const f=fixture(t,'review');f.assignment.status='deployed';const original=JSON.stringify(f.assignment.blueprint);await tick();
 assert.match(f.d.querySelector('.ojei-content').textContent,/기존 배포본은 주제별 시간배분 없이 원래 진행 방식/);
 assert.equal(JSON.stringify(f.assignment.blueprint),original);assert.equal(f.calls.filter(c=>c.p.endsWith('/design')).length,0);
});
