'use strict';
const test=require('node:test'),assert=require('node:assert/strict'),path=require('node:path');
const fs=require('node:fs');
const {JSDOM}=require('jsdom');
test('saved questions and levels, several groups deployed in order with retry, receipt-only transcript',async t=>{
    const dom=new JSDOM('<div id="root"></div>',{url:'https://essay.invalid/?assignment_id=3&step=overview',runScripts:'outside-only'});
    t.after(()=>dom.window.close());
    const w=dom.window,d=w.document,tick=()=>new Promise(resolve=>setImmediate(resolve));
    w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
    w.HTMLDialogElement.prototype.close=function(){this.open=false;this.dispatchEvent(new w.Event('close'));};
    w.eval(fs.readFileSync(path.resolve(__dirname,'../assets/teacher.js'),'utf8'));
    async function click(label,where=d){
        const b=[...where.querySelectorAll('button')].find(n=>!n.closest('[hidden]') && (n.getAttribute('aria-label') || n.textContent)===label);
        assert.ok(b,'Missing button: '+label);assert.equal(b.disabled,false,label);b.click();await tick();
    }
    function nav(active){
        const bars=d.querySelectorAll('nav.ojp-assessment-steps[data-ojp-teacher-phases="v1"][aria-label="평가 단계"]');assert.equal(bars.length,1);
        assert.ok(bars[0].previousElementSibling.matches('header,.ojp-addon-workbench'));
        assert.deepEqual([...bars[0].children].map(n=>n.textContent),['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서']);
        assert.equal(bars[0].querySelector('[aria-current=step]').textContent,active);
        assert.deepEqual([...bars[0].children].map(n=>n.dataset.step),['goals','design','review','deploy','submissions','grading','report']);
    }
    const assignment={id:3,title:'실험 문답',status:'criteria_confirmed',revision:4,mode:'fixed',limit:3,targets:[],
        rubric:[{label:'비교',max:10,goal:'근거 찾기',levels:[{score:10,description:'조건을 일치시킨다'}],coreQuestions:[{question:'무엇을 비교하나요?',followUp:'조건은 같은가요?'}]}]};
    const calls=[], receipt='assignments/3/targets/10/submissions', deployedTargets=[];let failOnce=true,revision=5;
    w.fetch=async (url,opts)=>{
        const p=url.pathname.slice(5),q=url.searchParams,body=opts.body&&JSON.parse(opts.body);
        calls.push({p,body});let value;
        if(p==='assignments/3/detail')value=assignment;
        else if(p==='assignments/3/design')value={...assignment,status:'design_approved',revision:5};
        else if(p==='contexts')value=[{type:'group',id:'g1',label:'가반'},{type:'group',id:'g2',label:'나반'}];
        else if(p.endsWith('/preview')){const g=body.targets[0].id;value={new:2,already:1,targets:[{label:g==='g1'?'가반':'나반',students:3,contextRevision:'v-'+g,rosterRevision:'r-'+g}]};}
        else if(p.endsWith('/deploy')){
            // The fixture server takes one group per request, raises the revision and rejects 나반 once.
            const g=body.targets[0].id;if(g==='g2'&&failOnce){failOnce=false;return {ok:false,status:409,json:async()=>({message:'나반 명단이 바뀌었습니다.'})};}
            assert.equal(body.revision,revision);revision++;deployedTargets.push({id:9+deployedTargets.length+1,type:'group',contextId:g,label:g==='g1'?'가반':'나반'});
            value={...assignment,status:'deployed',revision,targets:[...deployedTargets]};
        }
        else if(p==='assignments/3/submissions'){assert.equal(q.has('target'),false,'Default receipt scope is the whole assessment');value={students:[{student:20,name:'합성 학생',targetId:10,attempt:1,status:'graded',submitted:true,answers:1,at:null}]};}
        else if(p===receipt)value=q.has('student')?{attempt:1,messages:[{label:'학생 첫 답변',text:'합성 답변 원문',turn:1}]}:{students:[{student:20,name:'합성 학생',attempt:1,submitted:true,answers:1}]};
        else throw Error('Unexpected route: '+p);
        return {ok:true,json:async()=>value};
    };
    w.OJEssayTeacher(d.querySelector('#root'),{api:'/api/',nonce:'fixture'});await tick();
    assert.match(d.querySelector('.ojei-content').textContent,/저장된 질문 예시무엇을 비교하나요/);
    await click('검토');nav('검토');
    for(const phrase of ['조건을 일치시킨다','무엇을 비교하나요?','조건은 같은가요?'])assert.ok(d.body.textContent.includes(phrase));
    await click('검토 확정 · 배포로');nav('배포');
    assert.equal(calls.at(-1).body.approve,true);assert.equal(calls.at(-1).body.questions[0][0].question,'무엇을 비교하나요?');
    const sent=()=>calls.filter(c=>/\/(preview|deploy)$/.test(c.p));
    // Cancel before and after the roster check: no deployment request is sent.
    await click('새 배포');let dialog=d.querySelector('dialog.ojp-side-sheet#ojei-deploy-sheet');
    dialog.querySelectorAll('input[type=checkbox]')[0].click();await click('취소',dialog);assert.equal(dialog.open,false);assert.equal(sent().length,0);
    await click('새 배포');dialog.querySelectorAll('input[type=checkbox]')[0].click();await click('다음',dialog);await tick();await click('닫기',dialog);
    assert.equal(dialog.open,false);assert.ok(!calls.some(c=>c.p.endsWith('/deploy')));nav('배포');calls.length=0;
    await click('새 배포');dialog=d.querySelector('dialog.ojp-side-sheet#ojei-deploy-sheet');const rs=dialog.querySelectorAll('input[type=checkbox]');
    assert.equal(dialog.open,true);assert.equal(d.getElementById(dialog.getAttribute('aria-labelledby')).textContent,'새 배포');
    assert.deepEqual([...dialog.querySelectorAll('.ojp-side-sheet__body legend')].map(n=>n.textContent),['그룹','기간']);
    assert.deepEqual([...dialog.querySelectorAll('[data-ojp-dialog-close]')].map(n=>n.getAttribute('aria-label')||n.textContent),['닫기','취소']);
    assert.ok(dialog.querySelector('.ojp-side-sheet__foot .ojp-button--primary'));
    assert.equal(rs.length,2);assert.equal(dialog.querySelectorAll('input[type=radio]').length,0);
    rs[0].click();rs[1].click();assert.equal(dialog.querySelectorAll(':checked').length,2);
    await click('다음',dialog);await tick();assert.match(dialog.textContent,/가반 3명/);assert.match(dialog.textContent,/나반 3명/);assert.match(dialog.textContent,/이미 배포 1명/);
    await click('이전',dialog);assert.ok(rs[0].checked&&rs[1].checked);calls.length=0;await click('다음',dialog);await tick();
    // One preview per checked group, in order.
    assert.deepEqual(sent().map(c=>[c.p.split('/').pop(),c.body.targets]),[['preview',[{type:'group',id:'g1'}]],['preview',[{type:'group',id:'g2'}]]]);
    assert.ok(!calls.some(c=>c.p.endsWith('/deploy')));await click('2개 그룹에 배포',dialog);await tick();
    // 가반 succeeds with revision 5, 나반 fails with revision 6; the sheet stays open with per-group results.
    let deploys=calls.filter(c=>c.p.endsWith('/deploy'));
    assert.deepEqual(deploys.map(c=>[c.body.targets[0].id,c.body.revision,c.body.contextRevision,c.body.rosterRevision]),[['g1',5,'v-g1','r-g1'],['g2',6,'v-g2','r-g2']]);
    const preview=calls.find(c=>c.p.endsWith('/preview')).body;assert.deepEqual(deploys[0].body,{...preview,contextRevision:'v-g1',rosterRevision:'r-g1'});
    assert.equal(dialog.open,true);assert.match(dialog.querySelector('[data-group=g1]').textContent,/배포 완료/);assert.match(dialog.querySelector('[data-group=g2]').textContent,/배포 실패 · 나반 명단이 바뀌었습니다/);
    await click('남은 1개 그룹 다시 배포',dialog);await tick();
    deploys=calls.filter(c=>c.p.endsWith('/deploy'));
    assert.deepEqual(deploys.slice(2).map(c=>[c.body.targets[0].id,c.body.revision]),[['g2',6]],'retry sends only the failed group');
    assert.deepEqual(deployedTargets.map(t=>t.contextId),['g1','g2']);
    nav('제출 현황');assert.equal(d.querySelector('[aria-label="배포 범위 거르기"]').value,'0');await click('합성 학생 · 문답 원문');assert.match(d.querySelector('.ojei-receipt .ojei-original').textContent,/합성 답변 원문/);
    assert.equal(dialog.open,false);await click('합성 학생 · 문답 원문');assert.ok(d.querySelector('.ojei-original').hidden);
    assert.deepEqual(calls.slice(-2).map(c=>c.p),['assignments/3/submissions',receipt]);assert.ok(!calls.some(c=>/monitor|grade|report|ai\//.test(c.p)));
});
