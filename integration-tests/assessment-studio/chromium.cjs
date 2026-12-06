// Integration check only. Neither addon's native verifier imports this file.
// Every browser request is fulfilled locally; no site or AI connection.
'use strict';
const assert=require('node:assert/strict'), fs=require('node:fs'), os=require('node:os'), path=require('node:path');
const {chromium}=require(process.env.PLAYWRIGHT_MODULE||'playwright');
const root=path.resolve(__dirname,'../..'), origin='http://studio.invalid';
const labels=['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서','공개'];
const essay={id:3,title:'합성 실험 문답',status:'design_approved',revision:4,mode:'fixed',limit:3,targets:[],
    rubric:[{label:'측정 근거',max:10,levels:[{score:10,description:'조건 통제'}],coreQuestions:[{question:'측정 조건은?',followUp:'시간은 같나요?'}]}]};
const physical={id:3,title:'합성 회로',revision:4,state:'validated',board:'arduino-uno',data:{exercise:{title:'합성 회로',description:'센서 입력에 따라 LED를 제어합니다.',scenarios:[{name:'핀 출력',visible:true,assertions:[{}]}]},
    rubric:[{type:'execution',label:'동작 근거',maxScore:100,description:'출력 일치'}],validation:{referenceChecked:true}}};
const groups=[{id:7,title:'합성 가반'},{id:8,title:'합성 나반'}];
const pc='teacher/assessments/deployments/42/receipts',ei='assignments/3/targets/10/submissions';
const required={physical:[pc+'/context',pc+'/roster',pc,pc+'/93'],essay:[ei,ei]};
function fixture(plugin,key,url,body,distributed) {
    if(plugin==='physical'){
        if(key==='teacher/assessments'){
            const {id,title,revision,state,board}=physical;
            return {items:[{id,title,revision,state,board,...(distributed?{receiptSummary:{count:1,deployment:42}}:{})}]};
        }
        if(key==='teacher/assessments/3')return physical;
        if(key==='teacher/assessments/deployments'){assert.equal(url.searchParams.get('sheet_id'),'3');return {items:[]};}
        if(key==='teacher/groups')return {items:groups};
        if(key.endsWith('/distribution-preview')){assert.equal(body.groupId,8);return {groupId:8,title:groups[1].title,students:2,contextRevision:'v2',rosterRevision:'r4',confirmationKey:'a'.repeat(32)};}
        if(key.endsWith('/distribute')){assert.deepEqual(body,{revision:4,groupId:8,contextRevision:'v2',rosterRevision:'r4',confirmationKey:'a'.repeat(32),confirmed:true});return {id:42};}
        if(key===pc+'/context')return {id:42,title:physical.title,state:'open',group_id:8,board:'arduino-uno'};
        if(key===pc+'/roster')return {items:[{displayName:'합성 학생',latest:{id:93,created_at:'2026-11-27 09:12:00'}},{displayName:'미제출 학생',latest:null}]};
        if(key===pc)return {items:[{id:93,owner_id:20,created_at:'2026-11-27 09:12:00'}]};
        if(key===pc+'/93')return {id:93,board:'arduino-uno',created_at:'2026-11-27 09:12:00',data:{project:{files:{'sketch.ino':'digitalWrite(3,HIGH);'}},explanation:'합성 원문',objective:{scenarios:[]}}};
    }else{
        const item=distributed?{...essay,status:'deployed',revision:5,targets:[{id:10,label:groups[1].title}]}:essay;
        if(key==='assignments')return [{...item,targets:item.targets.map(t=>t.label),counts:{students:2,notStarted:1},
            nextStep:'review',receipts:distributed?[{id:10,label:groups[1].title,submitted:1}]:[]}];
        if(key==='assignments/3/detail')return item;
        if(key==='contexts')return groups.map(g=>({id:'g'+g.id,label:g.title,type:'group'}));
        if(key.endsWith('/preview')){assert.deepEqual(body.targets,[{type:'group',id:'g8'}]);return {new:2,already:0,targets:[{label:groups[1].title,students:2,contextRevision:'v2',rosterRevision:'r4'}]};}
        if(key.endsWith('/deploy')){assert.deepEqual(body.targets,[{type:'group',id:'g8'}]);assert.equal(body.rosterRevision,'r4');assert.equal(body.contextRevision,'v2');assert.equal(body.revision,4);
            return {...essay,status:'deployed',revision:5,targets:[{id:10,label:groups[1].title}]};}
        if(key===ei)return url.searchParams.get('student')==='20'?{attempt:1,messages:[{label:'학생 첫 답변',turn:1,text:'합성 원문'}]}:{students:[{student:20,name:'합성 학생',submitted:true,answers:1,attempt:1}]};
    }
    throw Error('Unrecognized API: '+key);
}
async function visibleStages(nav,width) {
    const positions=[];
    for(const label of labels){
        const control=nav.getByRole('button',{name:label,exact:true})
            .or(nav.getByRole('link',{name:label,exact:true}));
        assert.equal(await control.count(),1,label);
        assert.ok(await control.isVisible(),label+' must not be in a closed menu');
        const pos=await control.boundingBox();
        assert.ok(pos && pos.x>=-1 && pos.x+pos.width<=width+1,label+' outside viewport');
        positions.push(Math.round(pos.y+pos.height/2));
    }
    if(width>=1200)assert.ok(Math.max(...positions)-Math.min(...positions)<8,'Desktop phases should share one line');
}
async function run(browser,plugin,width,evidence){
    const context=await browser.newContext({serviceWorkers:'block',viewport:{width,height:900}});
    try{
        const page=await context.newPage(),errors=[],calls=[],isPC=plugin==='physical';
        page.setDefaultTimeout(7000);page.on('pageerror',e=>errors.push(e.message));
        const src=isPC?'oj-physical-computing/resources/js/physical-assessment.bundle.js':'oj-essay-interview/assets/teacher.js';
        const css=isPC?'oj-physical-computing/resources/css/physical.css':'oj-essay-interview/assets/app.css';
        const assets={'/plugin.js':src,'/plugin.css':css,'/core.css':'oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'};
        if(isPC){assets['/practice.js']='oj-physical-computing/resources/js/physical-computing.js';assets['/practice.css']='oj-physical-computing/resources/css/physical-computing.css';}
        const app=isPC?'<div class="ojphysical" data-oj-physical-assessment data-config=\'{"mode":"teacher","restUrl":"/api/","nonce":"fixture"}\'><header class="ojp-page-header"><div><h1>평가</h1></div></header><p data-pc-status></p><main data-pc-content></main></div>':'<div id="essay" class="ojei"></div>';
        await context.route('**/*',async route=>{
            const url=new URL(route.request().url()),p=url.pathname;
            try{
                assert.equal(url.origin,origin,'off-site request');
                if(p==='/')return await route.fulfill({contentType:'text/html;charset=utf-8',body:'<!doctype html><html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width"><link rel="stylesheet" href="/core.css">'+(isPC?'<link rel="stylesheet" href="/practice.css">':'')+'<link rel="stylesheet" href="/plugin.css"><body>'+app+(isPC?'<script src="/practice.js"></script>':'')+'<script src="/plugin.js"></script>'+(isPC?'':'<script>OJEssayTeacher(document.querySelector("#essay"),{api:"/api/",nonce:"fixture"})</script>')+'</body></html>'});
                if(assets[p])return await route.fulfill({path:path.join(root,assets[p]),contentType:p.endsWith('.js')?'application/javascript;charset=utf-8':'text/css;charset=utf-8'});
                if(/^\/fonts\/pretendard\/PretendardVariable\.subset\.\d+\.woff2$/.test(p))return await route.fulfill({path:path.join(root,'oj-integration-rebuild/oj-platform/resources/ui',p),contentType:'font/woff2'});
                if(p==='/favicon.ico')return await route.fulfill({status:204});
                assert.ok(p.startsWith('/api/'),p);const key=p.slice(5);calls.push(key);
                await route.fulfill({json:fixture(plugin,key,url,route.request().postDataJSON(),calls.includes(isPC?'teacher/assessments/3/distribute':'assignments/3/deploy'))});
            }catch(e){errors.push(e.message);await route.fulfill({status:500,json:{message:e.message}});}
        });
        const btn=(scope,label)=>scope.getByRole('button',{name:label,exact:true});
        const snap=async name=>{if(evidence)await page.screenshot({path:path.join(evidence,plugin+'-'+width+'-'+name+'.png')});};
        const nav=page.getByRole('navigation',{name:'평가 단계',exact:true});
        await page.goto(origin);
        if(isPC){
            await page.getByRole('link',{name:physical.title,exact:true}).click();
            await page.getByRole('heading',{name:'활동 개요'}).waitFor();await page.getByText(physical.data.exercise.description,{exact:true}).waitFor();
            assert.match(page.url(),/sheet_id=3/);await visibleStages(nav,width);
            await btn(nav,'검토').click();await page.locator('summary').filter({hasText:'동작 근거'}).click();await page.getByText('공개 · 핀 출력',{exact:true}).waitFor();
            await btn(page,'다음: 배포').click();await page.getByRole('heading',{name:'배포 목록'}).waitFor();assert.equal(await page.getByRole('radio').count(),0);await btn(page,'새 배포').click();
        }
        else{
            const row=page.locator('.ojei-row').filter({has:page.getByRole('link',{name:essay.title,exact:true})});
            await btn(row,'복제').waitFor();await btn(row,'평가 보관').waitFor();
            await row.getByRole('link',{name:essay.title,exact:true}).click();
            await page.getByRole('heading',{name:'활동 개요'}).waitFor();await page.getByText('측정 조건은?',{exact:true}).waitFor();
            await visibleStages(nav,width);
            const boxes=await nav.getByRole('button').evaluateAll(nodes=>nodes.map(n=>n.getBoundingClientRect().y));
            assert.equal(boxes.length,11);assert.equal(new Set(boxes).size===1,width>=1200);
            await btn(nav,'검토').click();await page.getByText('평가 기준·문항 상세',{exact:true}).click();
            await page.getByText('공통 질문 · 측정 조건은?',{exact:true}).waitFor();await btn(page,'배포로').click();await btn(page,'새 배포').click();
        }
        const dialog=page.getByRole('dialog'),radios=dialog.getByRole('radio');
        await radios.nth(1).waitFor();assert.equal(await radios.count(),2);
        await radios.nth(0).check();await radios.nth(1).check();assert.equal(await dialog.locator('input:checked').count(),1);
        await btn(dialog,'다음').click();const commit=btn(dialog,isPC?'배포':'2명에게 배포');await commit.waitFor();
        assert.ok((await dialog.innerText()).includes('합성 나반'));assert.equal(await radios.count(),0);
        assert.equal(await dialog.getByRole('checkbox').count(),0);await snap('confirmation');
        assert.ok(!calls.some(c=>/\/(deploy|distribute)$/.test(c)));
        await btn(dialog,'이전').click();assert.ok(await radios.nth(1).isChecked());await btn(dialog,'다음').click();await commit.click();
        await btn(page,isPC?'제출 원문':'합성 학생 · 문답 원문').waitFor();
        assert.equal(await nav.count(),1);assert.ok(await nav.evaluate(n=>n.classList.contains('ojp-assessment-steps')));
        await visibleStages(nav,width);
        const current=nav.locator('[aria-current="step"]');
        assert.equal(await current.count(),1);
        assert.match((await current.getAttribute('aria-label')) || (await current.innerText()),/제출 현황/);await snap('status');
        if(isPC){
            const row=page.getByRole('listitem').filter({hasText:'합성 학생'}),open=btn(row,'제출 #93');
            const missing=page.getByRole('listitem').filter({hasText:'미제출 학생'}),history=page.getByRole('article').filter({has:btn(page,'제출 원문')});
            let columns;
            for(const [item,values] of [[row,['합성 학생','제출','2026-11-27 09:12:00','제출 #93']],
                [missing,['미제출 학생','미제출','해당 없음','없음']],[history,['학생 #20','제출','2026-11-27 09:12:00','제출 #93\n제출 원문']]]){
                const view=await item.evaluate(n=>{
                    const dl=n.querySelector('dl'),rect=el=>{const r=el.getBoundingClientRect();return {x:r.left,y:r.top,right:r.right,bottom:r.bottom,width:r.width,height:r.height};};
                    return {display:getComputedStyle(dl).display,border:parseFloat(getComputedStyle(n).borderBottomWidth),row:rect(n),
                        fields:[...dl.children].map(pair=>{const dt=pair.querySelector('dt'),dd=pair.querySelector('dd');return {label:dt.innerText,value:dd.innerText,labelBox:rect(dt),box:rect(dd)};})};
                });
                assert.equal(view.display,'grid');assert.ok(view.border>=1);assert.deepEqual(view.fields.map(f=>f.label),['학생','상태','제출 시각 (UTC)','원문']);
                assert.deepEqual(view.fields.map(f=>f.value.replace(/\s+/g,' ').trim()),values.map(v=>v.replace(/\s+/g,' ')));
                const boxes=view.fields.map(f=>f.labelBox),x=boxes.map(b=>Math.round(b.x)),y=boxes.map(b=>Math.round(b.y));
                for(const f of view.fields)for(const b of [f.box,f.labelBox])assert.ok(b.height>0&&b.width>0&&b.x>=0&&b.right<=width+1&&b.bottom<=view.row.bottom+1);
                if(width>=1200){assert.equal(new Set(y).size,1);assert.equal(new Set(x).size,4);}
                else{assert.deepEqual(x.slice(0,2),x.slice(2));assert.ok(x[1]>x[0]&&y[0]===y[1]&&y[2]===y[3]&&y[2]>=Math.max(view.fields[0].box.bottom,view.fields[1].box.bottom)-1);}
                if(item===row)columns=x;else if(item===missing)assert.deepEqual(x,columns,'Pupil columns must align between rows');
            }
            assert.equal(await missing.getByRole('button').count(),0);
            await open.click();await row.getByText('합성 원문',{exact:true}).waitFor();
            const panel=row.getByRole('region',{name:'제출 #93 원문'}),region=await panel.boundingBox(),summary=await row.locator('dl').boundingBox(),next=await missing.boundingBox();
            assert.ok(region.y>=summary.y+summary.height-1&&region.y+region.height<=next.y+1&&region.x>=0&&region.x+region.width<=width+1);
            assert.equal(await missing.getByText('합성 원문',{exact:true}).count(),0);await snap('receipt-open');
            console.log('physical receipts',width,'field x:',columns.join(', '),'inline panel ends:',Math.round(region.y+region.height),'next row starts:',Math.round(next.y));
            assert.match(await row.innerText(),/digitalWrite/);assert.equal(await open.getAttribute('aria-expanded'),'true');
            assert.equal(await row.locator('[data-pc-score],[data-pc-feedback]').count(),0);await open.click();assert.equal(await row.locator('pre').count(),0);
        }else{
            const table=page.getByRole('table',{name:'학생별 제출 현황'});
            assert.deepEqual(await table.getByRole('columnheader').allTextContents(),['학생','제출 상태','회차·응답 수','제출 시각','원문']);
            const row=table.locator('tbody').filter({has:page.getByRole('rowheader',{name:'합성 학생',exact:true})}),open=btn(row,'합성 학생 · 문답 원문');
            const layout=await row.evaluate(b=>{
                const r=b.rows[0],heads=b.parentElement.tHead.rows[0].cells,rect=n=>n.getBoundingClientRect();
                return {display:getComputedStyle(r).display,aligned:[...r.cells].every((c,i)=>Math.abs(rect(c).left-rect(heads[i]).left)<1),
                    labels:[...r.querySelectorAll('.ojei-receipt-label')].filter(n=>n.getClientRects().length).length,
                    width:rect(b).width,right:rect(b).right};
            });
            assert.equal(layout.display,width>=1200?'table-row':'grid');assert.equal(layout.labels,width>=1200?0:5);
            if(width>=1200)assert.ok(layout.aligned);
            assert.ok(layout.width>0 && layout.right<=width+1);
            await open.click();await row.getByText('합성 원문',{exact:true}).waitFor();
            assert.equal(await open.getAttribute('aria-expanded'),'true');assert.equal(await page.getByRole('dialog').count(),0);
            await open.click();assert.equal(await row.getByText('합성 원문',{exact:true}).count(),0);
        }
        const writes=calls.filter(c=>/\/(deploy|distribute)$/.test(c));assert.equal(writes.length,1);
        const subsequent=calls.slice(calls.indexOf(writes[0])+1);assert.deepEqual(subsequent,required[plugin]);assert.deepEqual(errors,[]);
        if(isPC){
            await page.goto(origin);await page.getByRole('link',{name:'제출 1건',exact:true}).click();
            await btn(page,'제출 #93').waitFor();assert.equal(new URL(page.url()).searchParams.get('deployment_id'),'42');
            assert.equal(calls.filter(c=>c.endsWith('/distribute')).length,1);assert.deepEqual(errors,[]);
        }
        if(!isPC){
            await page.goto(origin);
            const row=page.locator('.ojei-row').filter({has:page.getByRole('link',{name:essay.title,exact:true})});
            await row.getByRole('link',{name:/합성 나반 · 제출 1명/}).click();
            await btn(page,'합성 학생 · 문답 원문').waitFor();
            assert.equal(new URL(page.url()).searchParams.get('target_id'),'10');assert.equal(calls.filter(c=>c.endsWith('/deploy')).length,1);
            assert.deepEqual(errors,[]);
        }
        console.log(plugin,width,'one selected, zero confirmation controls, one write; status/detail:',subsequent.join(', '));
    }finally{await context.close();}
}
(async()=>{const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE||undefined});
    const evidence=process.argv.includes('--evidence')?fs.mkdtempSync(path.join(os.tmpdir(),'oj-studio-')):null;
    try{const onlyPhysical=process.argv.includes('--physical'),onlyEssay=process.argv.includes('--essay');console.log('Chromium',browser.version(),evidence||'');for(const width of onlyPhysical||onlyEssay?[1280,390,320]:[1280,390])for(const plugin of onlyPhysical?['physical']:onlyEssay?['essay']:['physical','essay'])await run(browser,plugin,width,evidence);}
    finally{await browser.close();}
})().catch(error=>{console.error(error);process.exitCode=1;});
