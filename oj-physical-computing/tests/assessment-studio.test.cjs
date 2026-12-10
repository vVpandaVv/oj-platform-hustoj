'use strict';
const test=require('node:test'), assert=require('node:assert/strict'),path=require('node:path');
const {studio}=require('./lib/studio-dom.cjs');
test('deployment archive and same-ID restore keep CAS and publication choices explicit',async t=>{
    const {w,d,click}=studio(t,path.resolve(__dirname,'../resources/js/physical-assessment.js'),'<div id="root"><header class="ojp-page-header"><h1></h1></header><p data-pc-status></p><main data-pc-content></main></div>');
    const root=d.querySelector('#root');root.dataset.config=JSON.stringify({mode:'teacher'});const page=new w.OJPhysicalAssessment.Page(root),log=[];let refreshed=0;
    page.api=async(route,data)=>{log.push([route,{...data}]);return{id:42,revision:8,state:data.archived?'archived':'closed'};};
    await page.archiveDeployment({id:42,title:'센서 평가',revision:7,state:'closed'},async()=>{refreshed++;});
    let dialog=d.querySelector('dialog[open]');assert.match(dialog.textContent,/학생 목록·원문·공개 결과/);assert.equal(log.length,0);await click('보관 확인',dialog);
    assert.deepEqual(log[0],['teacher/assessments/deployments/42/archive',{revision:7,archived:true}]);assert.equal(refreshed,1);assert.equal(dialog.open,false);
    await page.archiveDeployment({id:42,title:'센서 평가',revision:8,state:'archived'},async()=>{refreshed++;});dialog=d.querySelector('dialog[open]');assert.match(dialog.textContent,/미공개 결과는 계속 숨겨/);await click('보관 해제 확인',dialog);
    assert.deepEqual(log[1],['teacher/assessments/deployments/42/archive',{revision:8,archived:false}]);assert.equal(refreshed,2);assert.equal(page.schedule({state:'archived'}),'학생에게 숨김');
});
test('teacher checks one roster, goes back, confirms the same revision, then reads only receipts',async t=>{
    const {w,d,nav,click}=studio(t,path.resolve(__dirname,'../resources/js/physical-assessment.js'),
        '<div id="root"><header class="ojp-page-header"><div><h1></h1></div></header><p data-pc-status></p><main data-pc-content></main></div>');
    const root=d.querySelector('#root');root.dataset.config=JSON.stringify({mode:'teacher'});
    const page=new w.OJPhysicalAssessment.Page(root),log=[],base='teacher/assessments/deployments/42/receipts';
    page.api=async (route,data)=>{
        log.push([route,data]);
        if(route==='teacher/assessments?beforeId=0')return {items:[]};
        if(route==='teacher/groups?cursor=')return {items:[{id:7,title:'가반'},{id:8,title:'나반'}]};
        if(route.endsWith('/distribution-preview'))return {groupId:data.groupId,title:'나반',students:2,contextRevision:'v2',rosterRevision:'r4',confirmationKey:'a'.repeat(32)};
        if(route.endsWith('/distribute'))return {id:42};
        if(route===base+'/context')return {id:42,title:'회로 실험',state:'open',board:'arduino-uno',group_id:8};
        if(route===base+'/roster')return {items:[{displayName:'합성 학생',latest:{id:93}}]};
        if(route===base+'?beforeId=0')return {items:[{id:93,owner_id:20,created_at:'2026-11-27'}]};
        if(route===base+'/93')return {id:93,data:{project:{files:{'sketch.ino':'digitalWrite(3, HIGH);'}},explanation:'합성 회로 설명',objective:{scenarios:[]}}};
        throw Error('Unexpected route: '+route);
    };
    await page.home();assert.equal(d.querySelector('[aria-label="평가 단계"]'),null);
    await page.distribute({id:3,title:'회로 실험',revision:4});
    const dialog=d.querySelector('dialog'),radios=dialog.querySelectorAll('input[type=checkbox]');
    assert.equal(dialog.querySelectorAll('input[type=radio]').length,0);
    assert.equal(radios.length,2);radios[0].click();radios[1].click();radios[0].click();
    assert.equal(dialog.querySelectorAll(':checked').length,1);
    await click('다음',dialog);assert.match(dialog.textContent,/나반2명/);
    assert.ok(!log.some(([p])=>p.endsWith('/distribute')));
    await click('이전',dialog);assert.ok(radios[1].checked);await click('다음',dialog);await click('배포',dialog);
    const post=log.filter(([p])=>p.endsWith('/distribute'));assert.equal(post.length,1);
    assert.deepEqual({...post[0][1]},{revision:4,groupId:8,contextRevision:'v2',rosterRevision:'r4',confirmationKey:'a'.repeat(32),confirmed:true});
    nav('제출 현황');await click('제출 #93');nav('제출 현황');assert.match(root.textContent,/digitalWrite/);assert.match(root.textContent,/합성 회로 설명/);
    assert.deepEqual(log.slice(-3).map(([p])=>p),[base+'/context',base+'/roster',base+'/93']);
    const history=[...d.querySelectorAll('details')].find(n=>n.querySelector('summary')?.textContent==='제출 이력');
    assert.ok(history&&!history.open);assert.equal(history.querySelectorAll('article').length,0);
    history.open=true;history.dispatchEvent(new w.Event('toggle'));await new Promise(resolve=>setImmediate(resolve));
    assert.equal(log.at(-1)[0],base+'?beforeId=0');assert.equal(history.querySelectorAll('article').length,1);
});
test('teacher deploys to two checked groups one request at a time and retries only the failed group',async t=>{
    const {w,d,click}=studio(t,path.resolve(__dirname,'../resources/js/physical-assessment.js'),
        '<div id="root"><header class="ojp-page-header"><div><h1></h1></div></header><p data-pc-status></p><main data-pc-content></main></div>');
    const root=d.querySelector('#root');root.dataset.config=JSON.stringify({mode:'teacher'});
    const page=new w.OJPhysicalAssessment.Page(root),log=[];let inFlight=0,overlap=false,failNext=true,keys=0;
    page.api=async (route,data)=>{
        log.push([route,data]);if(inFlight)overlap=true;inFlight++;await new Promise(resolve=>setImmediate(resolve));inFlight--;
        if(route==='teacher/groups?cursor=')return {items:[{id:7,title:'가반'},{id:8,title:'나반'},{id:9,title:'다반'}]};
        if(route.endsWith('/distribution-preview')){if(data.groupId===9)throw Error('담당 그룹이 아닙니다.');keys++;return {groupId:data.groupId,title:{7:'가반',8:'나반'}[data.groupId],students:data.groupId-5,contextRevision:'c'+data.groupId,rosterRevision:'r'+data.groupId,confirmationKey:String(keys).repeat(32)};}
        if(route.endsWith('/distribute')){if(data.groupId===8&&failNext){failNext=false;throw Error('그룹 명단이 변경되었습니다.');}return {id:40+data.groupId};}
        if(route.startsWith('teacher/assessments/deployments/47'))return route.endsWith('/receipts/context')?{id:47,title:'회로 실험',state:'open',board:'micro-bit',group_id:7}:{items:[]};
        if(route.startsWith('teacher/assessments'))return {items:[]};
        throw Error('Unexpected route: '+route);
    };
    const tick=()=>new Promise(resolve=>setImmediate(resolve)),settle=async()=>{for(let i=0;i<20;i++)await tick();};
    // Cancel sends nothing.
    await page.distribute({id:3,title:'회로 실험',revision:4});let dialog=d.querySelector('dialog');
    dialog.querySelectorAll('input[type=checkbox]').forEach(b=>b.click());await click('취소',dialog);
    assert.equal(log.filter(([p])=>/distribut/.test(p)).length,0);assert.equal(dialog.open,false);
    log.length=0;await page.distribute({id:3,title:'회로 실험',revision:4});dialog=d.querySelector('dialog');
    dialog.querySelectorAll('input[type=checkbox]').forEach(b=>b.click());await click('다음',dialog);await settle();
    assert.deepEqual(log.filter(([p])=>p.endsWith('/distribution-preview')).map(([,b])=>b.groupId),[7,8,9]);
    assert.ok(!log.some(([p])=>p.endsWith('/distribute')));
    assert.match(dialog.textContent,/가반2명/);assert.match(dialog.textContent,/담당 그룹이 아닙니다/);assert.match(dialog.textContent,/미리보기에 실패한 1개 그룹을 빼고 배포합니다/);
    [...dialog.querySelectorAll('button')].find(b=>b.textContent==='배포').click();
    dialog.querySelector('[aria-label="닫기"]').click();const esc=new w.Event('cancel',{cancelable:true});dialog.dispatchEvent(esc);
    assert.equal(dialog.open,true,'A saving sheet stays open.');assert.equal(esc.defaultPrevented,true);await settle();
    let posts=log.filter(([p])=>p.endsWith('/distribute'));
    assert.deepEqual(posts.map(([,b])=>[b.groupId,b.confirmationKey]),[[7,'1'.repeat(32)],[8,'2'.repeat(32)]]);
    assert.equal(dialog.open,true);assert.match(dialog.querySelector('[data-pc-error]').textContent,/1개 그룹 배포 완료, 1개 그룹 실패/);
    assert.match(dialog.textContent,/배포 완료/);assert.match(dialog.textContent,/그룹 명단이 변경되었습니다/);
    await click('실패한 그룹 다시 배포',dialog);await settle();
    posts=log.filter(([p])=>p.endsWith('/distribute'));
    assert.deepEqual(posts.slice(2).map(([,b])=>[b.groupId,b.confirmationKey]),[[8,'2'.repeat(32)]],'Saved group is not sent again; the retry reuses its key.');
    assert.equal(overlap,false,'Requests must be sequential.');
    assert.equal(dialog.open,false);assert.ok(log.some(([p])=>p==='teacher/assessments/deployments/47/receipts/context'));
    assert.match(root.querySelector('[data-pc-status]').textContent,/2개 그룹에 배포했습니다.*1개 그룹은 배포하지 않았습니다/);
});
test('D-016 bulk score, feedback and release approvals stay separate and print one sheet per student',async t=>{
    const {w,d,click}=studio(t,path.resolve(__dirname,'../resources/js/physical-assessment.bundle.js'),
        '<div id="root" class="ojphysical"><header class="ojp-page-header"><div><h1></h1></div></header><p data-pc-status></p><main data-pc-content></main></div>');
    const root=d.querySelector('#root');root.dataset.config=JSON.stringify({mode:'teacher'});
    const page=new w.OJPhysicalAssessment.Page(root),log=[],settle=async()=>{for(let i=0;i<30;i++)await new Promise(r=>setImmediate(r));};
    page.scorePane=page.reportPane=async()=>{};
    const review=(approved,extra)=>({criteria:[{id:'execution',label:'동작',maxScore:60,score:60},{id:'reason',label:'설명',maxScore:40,score:30}],totalScore:90,feedback:'잘 설명했습니다.',strengths:'<b>센서</b> 비교',next:'',overall:'성실함',feedbackApproved:approved,...extra});
    const items=[
        {displayName:'가 <학생>',submission:{id:1,revision:3,state:'submitted',review:null,objectiveScore:100}},
        {displayName:'나학생',submission:{id:2,revision:4,state:'confirmed',review:review(false)}},
        {displayName:'다학생',submission:{id:3,revision:5,state:'confirmed',review:review(true)}},
        {displayName:'라학생',submission:{id:4,revision:6,state:'submitted',review:null,objectiveScore:50}},
        {displayName:'마학생',submission:null}];
    page.api=async (route,data)=>{
        log.push([route,data]);
        if(route==='teacher/assessments/deployments/42/results')return {items,nextCursor:null,contextRevision:'c',rosterRevision:'r',title:'회로 평가',target:'1반',criteria:[{id:'execution',label:'동작',maxScore:60,type:'execution'},{id:'reason',label:'설명',maxScore:40,type:'teacher'}]};
        if(route==='teacher/assessments/submissions/1/ai')return {available:true,result:{state:'ready',summary:'AI 요약',criteria:[{id:'reason',score:33,feedback:'근거'}]}};
        if(route==='teacher/assessments/submissions/4/ai')return {available:true,result:null};
        if(/\/(review|feedback|release)$/.test(route))return {};
        throw Error('Unexpected route: '+route);
    };
    const data=await page.loadResults(42);page.content.append(page.resultsPanel(42,data,'assessment'));
    const bar=d.querySelector('.ojp-bulk-approve');assert.equal(bar.getAttribute('role'),'toolbar');assert.match(bar.textContent,/선택 0명 \/ 전체 5명/);
    const modal=()=>[...d.querySelectorAll('dialog')].find(x=>x.open);
    const posts=()=>log.filter(([,b])=>b).map(([p])=>p);
    // 점수 일괄 승인: only the submitted learner with a full proposal.
    bar.querySelectorAll('button')[0].click();await settle();
    assert.match(modal().textContent,/대상 1명, 건너뜀 4명 \(이미 점수 승인 2명, 점수 제안 없음 1명, 미제출 1명\)/);
    await click('점수 승인',modal());await settle();
    assert.deepEqual(posts(),['teacher/assessments/submissions/1/review']);
    assert.deepEqual(JSON.parse(JSON.stringify(log.find(([p])=>p.endsWith('/1/review'))[1])),{revision:3,scores:{reason:33},approveFeedback:false},'D-017 score approval never applies or approves the AI feedback draft');
    assert.match(modal().textContent,/성공 1명 · 건너뜀 4명 · 실패 0명/);modal().close();
    // 피드백 일괄 승인: score-approved and written only.
    page.content.replaceChildren(page.resultsPanel(42,data,'report'));
    log.length=0;await click('피드백 일괄 승인',page.resultsView.section);await settle();
    assert.match(modal().textContent,/대상 1명, 건너뜀 4명 \(점수 미승인 2명, 이미 피드백 승인 1명, 미제출 1명\)/);
    await click('피드백 승인',modal());await settle();
    assert.deepEqual(log.filter(([,b])=>b).map(([p,b])=>[p,{...b}]),[['teacher/assessments/submissions/2/feedback',{revision:4,approve:true}]]);modal().close();
    // 결과 일괄 공개 on the checked learners only, with the score-only notice.
    log.length=0;const panel=page.resultsView.section;
    panel.querySelector('[aria-label="나학생 선택"]').click();[...panel.querySelectorAll('input[type=checkbox]')].find(b=>b.getAttribute('aria-label')==='가 <학생> 선택').click();
    assert.match(panel.querySelector('.ojp-bulk-approve__count').textContent,/선택 2명 \/ 전체 5명/);
    page.run(()=>page.releaseDialog(page.resultsView.state,[items[0],items[1]]));await settle();
    assert.match(modal().textContent,/대상 1명, 건너뜀 1명 \(점수 미승인 1명\)/);
    assert.match(modal().textContent,/피드백이 승인되지 않은 1명은 피드백 없이 공개됩니다/);
    assert.equal(modal().querySelector('[data-pc-release-notes]').checked,false,'Special-note publication is opt-in');
    await click('공개',modal());await settle();
    assert.deepEqual(posts(),['teacher/assessments/submissions/2/release']);modal().close();
    assert.deepEqual({...log.find(([p])=>p.endsWith('/2/release'))[1]},{revision:4,confirmed:true,scope:'criteria',feedback:true,includeNotes:false});
    // Cancel sends nothing.
    log.length=0;page.run(()=>page.bulkFeedback(page.resultsView.state));await settle();modal().close();await settle();assert.deepEqual(posts(),[]);
    // 학생별 보고서 출력: one escaped sheet per submitted learner, standard sections.
    let printed=null;w.OJP={printReports:(sheets,o)=>{printed={sheets,o};return true;}};
    await page.printResults({meta:data.meta,items,selected:new Set()});
    assert.equal(printed.sheets.length,4);assert.equal(printed.o.title,'회로 평가 학생별 보고서');
    const second=printed.sheets[1];assert.deepEqual([...second.querySelectorAll('h3')].map(h=>h.textContent),['피드백','잘한 점','다음에 해볼 것','종합 의견','특기사항']);
    assert.equal(second.querySelector('.ojp-report-sheet__score strong').textContent,'90 / 100');
    assert.equal(second.querySelectorAll('.ojp-report-sheet__empty').length,2);assert.match(second.querySelector('.ojp-report-sheet__foot').textContent,/점수 승인 · 피드백 미승인 · 미공개/);
    assert.equal(printed.sheets[0].querySelector('.ojp-report-sheet__student').textContent,'가 <학생>');assert.equal(printed.sheets[0].querySelector('b'),null);
    assert.equal(second.querySelector('b'),null,'Teacher text is escaped');
    assert.match(printed.sheets[0].querySelector('.ojp-report-sheet__score strong').textContent,/승인 전/);
});
test('D-016 특기사항 일괄 승인 approves only saved drafts and leaves score, feedback and release alone',async t=>{
    const {w,d,click}=studio(t,path.resolve(__dirname,'../resources/js/physical-assessment.bundle.js'),
        '<div id="root" class="ojphysical"><header class="ojp-page-header"><div><h1></h1></div></header><p data-pc-status></p><main data-pc-content></main></div>');
    const root=d.querySelector('#root');root.dataset.config=JSON.stringify({mode:'teacher'});
    const page=new w.OJPhysicalAssessment.Page(root),log=[],settle=async()=>{for(let i=0;i<30;i++)await new Promise(r=>setImmediate(r));};
    page.reportPane=async()=>{};
    const review={criteria:[{id:'reason',label:'설명',maxScore:40,score:30}],totalScore:30,feedback:'',feedbackApproved:false};
    const items=[['가학생',1,'confirmed'],['나학생',2,'confirmed'],['다학생',3,'released'],['라학생',4,'confirmed'],['마학생',5,'submitted'],['바학생',6,'confirmed']]
        .map(([displayName,id,state])=>({displayName,submission:{id,revision:id+10,state,review:state==='submitted'?null:review}})).concat([{displayName:'사학생',submission:null}]);
    const notes={1:'draft',2:'empty',3:'approved',4:'stale'},base='teacher/assessments/deployments/42/records/';
    page.api=async (route,data)=>{
        log.push([route,data]);
        if(route==='teacher/assessments/deployments/42/results')return {items,nextCursor:null,contextRevision:'c',rosterRevision:'r',title:'회로 평가',target:'1반',criteria:[{id:'reason',label:'설명',maxScore:40,type:'teacher'}]};
        const m=route.startsWith(base)&&Number(route.slice(base.length));
        if(m===6)throw Error('이 학생의 최신 제출에서 특기사항을 여세요.');
        if(m&&!data)return {closed:true,reason:'',state:notes[m],revision:m===2?0:m+100,sourceHash:'h'+m,text:'문장'};
        if(m&&data)return {state:'approved'};
        throw Error('Unexpected route: '+route);
    };
    const data=await page.loadResults(42);page.content.append(page.resultsPanel(42,data,'report'));
    const bar=d.querySelector('.ojp-bulk-approve'),modal=()=>[...d.querySelectorAll('dialog')].find(x=>x.open),posts=()=>log.filter(([,b])=>b);
    const run=[...bar.querySelectorAll('button')].find(b=>b.textContent==='특기사항 일괄 승인');assert.ok(run);
    // Cancel sends nothing.
    run.click();await settle();
    assert.match(modal().textContent,/대상 1명, 건너뜀 6명 \(특기사항 미작성 1명, 이미 승인 1명, 근거 변경 · 재확인 필요 1명, 교사 평가 미확정 1명, 특기사항 확인 실패 1명, 미제출 1명\)/);
    assert.match(modal().textContent,/점수·피드백 승인과 공개 상태는 바꾸지 않/);
    modal().close();await settle();assert.deepEqual(posts(),[]);
    assert.equal(log.filter(([p])=>p===base+'5').length,0,'Unscored learners are skipped without a request');
    log.length=0;await click('특기사항 일괄 승인',page.resultsView.section);await settle();await click('특기사항 승인',modal());await settle();
    assert.deepEqual(posts().map(([p,b])=>[p,{...b}]),[[base+'1',{action:'approve',revision:101,sourceHash:'h1'}]]);
    assert.ok(!log.some(([p])=>/\/(review|feedback|release)$/.test(p)),'Score, feedback and release are untouched');
    assert.match(modal().textContent,/성공 1명 · 건너뜀 6명 · 실패 0명/);assert.match(modal().textContent,/바학생 건너뜀 · 특기사항 확인 실패/);modal().close();
    // Checked learners only; an open deployment stops after the first read.
    log.length=0;const panel=page.resultsView.section;
    for(const n of ['가학생','나학생','라학생'])panel.querySelector(`[aria-label="${n} 선택"]`).click();
    page.api=async (route,data)=>{log.push([route,data]);return {closed:false,reason:'활동 마감 전',state:'empty',revision:0,sourceHash:'x'};};
    page.run(()=>page.bulkPupilNotes(page.resultsView.state));await settle();
    assert.equal(log.length,1);assert.match(modal().textContent,/특기사항 일괄 승인 결과/);assert.match(modal().textContent,/건너뜀 3명/);assert.deepEqual(posts(),[]);
});
