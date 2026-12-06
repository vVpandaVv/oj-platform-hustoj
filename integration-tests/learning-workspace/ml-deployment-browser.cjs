'use strict';
// Run with node; set PHP_BINARY, PLAYWRIGHT_PATH and PLAYWRIGHT_EXECUTABLE_PATH for non-default installations.
// Optional ML_BROWSER_EVIDENCE stores screenshots. All requests are intercepted; there is no live site or AI.
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs');
const path = require('node:path');
const readline = require('node:readline');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname,'../..'), core = 'oj-integration-rebuild/oj-platform/resources/ui';
const ml = 'oj-ml-playgrounds/resources', origin = 'http://127.0.0.1:41713';
const assignments = '/oj-console/addons/oj-ml-playgrounds/assignments', results = assignments.replace('assignments','results');
const uuid='33111111-1111-4111-8111-111111111111', marker='PRIVATE_ML_GRADE_21';
const css=['addon','display-mode','assignment-authoring','review-workspace','results-workspace','bulk-review','review-insights','student-notes','review-publication'];
const js=['public-pc','public-pc-bootstrap','portfolio-bridge','teacher-workflow','rubric-tools','assignment-policy-tools','display-mode','assignment-authoring','review-publication','review-workspace','results-workspace','bulk-review','review-insights','review-controls','review-recovery','student-notes','deployment-report','addon'];
const styles=[core+'/css/oj-ui-system.css',...css.map(x=>ml+'/css/'+x+'.css')];
const scripts=[core+'/js/oj-ui.js',...js.map(x=>ml+'/js/'+x+'.js')];
function database() {
    const child=spawn(process.env.PHP_BINARY || 'php',['-d','extension=pdo_sqlite',path.join(__dirname,'ml-deployment-browser-fixture.php')],{cwd:root,windowsHide:true});
    const pending=[], done=once(child,'close'); let stderr='';
    child.stderr.on('data',b=>{stderr+=b;});
    readline.createInterface({input:child.stdout}).on('line',line=>{
        if (/^OJ ML manual\/absent learner grade SQL, .* passed \(\d+ checks\)\.$/.test(line)) return;
        const task=pending.shift(); try {const result=JSON.parse(line); if(result.error)throw Error(result.error); task.resolve(result.ok);} catch(e){task.reject(e);}
    });
    done.then(()=>pending.splice(0).forEach(t=>t.reject(Error(stderr || 'PHP fixture exited'))),e=>pending.splice(0).forEach(t=>t.reject(e)));
    return {call(op,params={}){return new Promise((resolve,reject)=>{pending.push({resolve,reject});child.stdin.write(JSON.stringify({op,params})+'\n');});},
        async close(){child.stdin.end();const [code]=await done;assert.equal(code,0,stderr);}};
}
function shell(isResults,id,header) {
    return '<!doctype html><html lang="ko"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        +styles.map(f=>'<link rel="stylesheet" href="/asset/'+f+'">').join('')+'</head><body class="ojp-app"><main class="ojp-shell">'
        +header
        +'<section class="oj-ml-app" data-platform-local-nav="1" data-rest-root="/api/" data-rest-nonce="local-test" data-can-review="1" data-can-manage="1" data-can-report="1" data-oj-ml-page="console-'+(isResults?'results':'assignments')+'" data-assignment-id="'+(id||'')+'" data-console-assignments-url="'+assignments+'" data-console-results-url="'+results+'?assignment_id={assignment_id}"><p role="status" data-oj-ml-status></p></section></main>'
        +scripts.map(f=>'<script src="/asset/'+f+'"></script>').join('')+'</body></html>';
}
const keys=(obj,allowed)=>assert.deepEqual(Object.keys(obj).sort(),allowed.split(' ').sort());
async function run(browser,width) {
    const db=database(), ctx=await browser.newContext({viewport:{width,height:width<=390?844:900},hasTouch:width<=390,locale:'ko-KR',timezoneId:'America/Los_Angeles',serviceWorkers:'block'});
    const page=await ctx.newPage(), issues=[], layout=[], writes=[], reads=[];
    page.setDefaultTimeout(9000);
    const nav=page.getByRole('navigation',{name:'평가 단계',exact:true});
    const clickStep=name=>nav.getByRole('button',{name,exact:true}).click();
    const table=page.getByRole('table',{name:'학생별 제출 현황',exact:true});
    async function receiptTable(expected) {
        await table.waitFor();await page.waitForFunction(n=>document.querySelectorAll('.oj-ml-receipt-table tr[data-receipt-row]').length===n,expected);
        assert.deepEqual(await table.getByRole('columnheader').allTextContents(),['학생','상태','제출 시각','원문']);
        assert.equal(await page.locator('table[data-ojp-teacher-receipts]:visible').count(),1);
        const metrics=await table.evaluate(t=>{
            const box=e=>e.getBoundingClientRect(),header=[...t.tHead.rows[0].cells],rows=[...t.querySelectorAll('tr[data-receipt-row]')];
            return {type:getComputedStyle(t).display,fits:document.documentElement.scrollWidth<=innerWidth+1&&box(t).left>=0&&box(t).right<=innerWidth+1,
                headers:header.every(c=>c.scope==='col'&&getComputedStyle(c).display==='table-cell'&&box(c).width>=32&&box(c).height>0),
                aligned:rows.every(r=>r.cells.length===4&&r.cells[0].scope==='row'&&getComputedStyle(r).display==='table-row'&&[...r.cells].every((c,i)=>
                    getComputedStyle(c).display==='table-cell'&&Math.abs(box(c).left-box(header[i]).left)<=1&&Math.abs(box(c).right-box(header[i]).right)<=1)),
                rawList:t.parentNode.querySelectorAll(':scope > ul > li').length};
        });
        assert.deepEqual(metrics,{type:'table',fits:true,headers:true,aligned:true,rawList:0});
    }
    const image=async name=>{if(process.env.ML_BROWSER_EVIDENCE){fs.mkdirSync(process.env.ML_BROWSER_EVIDENCE,{recursive:true});await page.screenshot({path:path.join(process.env.ML_BROWSER_EVIDENCE,width+'-'+name+'.png')});}};
    async function stage(name) {
        await nav.locator('[aria-current="step"]').filter({hasText:new RegExp('^'+name+'$')}).waitFor();
        assert.equal(await nav.count(),1);assert.equal(await nav.locator('[aria-current="step"]').count(),1);
        if(new URL(page.url()).pathname===results) {
            assert.equal(await page.getByRole('combobox',{name:'대상 그룹'}).count(),0);
            assert.equal(await page.getByRole('combobox',{name:'과제 선택'}).count(),0);
        }
        assert.deepEqual(await nav.locator(':scope > *').allTextContents(),['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서','공개']);
        const metrics=await nav.evaluate(n=>{
            const box=n.getBoundingClientRect(), header=n.closest('[data-oj-ml-item-nav]').previousElementSibling;
            const controls=[...n.children], active=n.querySelector('[aria-current="step"]');
            return {width:innerWidth,documentWidth:document.documentElement.scrollWidth,
                core:n.dataset.ojpTeacherPhases==='v1' && getComputedStyle(n).counterReset.includes('ojp-teacher-phase'),
                badges:controls.every(c=>getComputedStyle(c,'::before').content.includes('counter')),
                separate:header.matches('header') && !!header.querySelector('[data-oj-ml-workbar-actions]') && box.top>=header.getBoundingClientRect().bottom-1,
                singleRow:new Set(controls.map(c=>Math.round(c.getBoundingClientRect().top))).size===1,
                fits:box.left>=-1 && box.right<=innerWidth+1,
                active:getComputedStyle(active).borderBottomColor!==getComputedStyle(controls.find(c=>c!==active)).borderBottomColor};
        });
        assert.equal(metrics.core,true);assert.equal(metrics.badges,true);assert.equal(metrics.width,width);
        assert(metrics.separate && metrics.singleRow && metrics.fits && metrics.active,JSON.stringify(metrics));
        if(name==='보고서')assert.equal(await page.locator('[data-ojp-teacher-report]:visible textarea[name=evidence]').count(),1);
        if(metrics.documentWidth>width+1)layout.push(name+': '+metrics.documentWidth+'px > '+width+'px');
    }
    try {
        const draft=await db.call('draft'); let deployed;
        page.on('pageerror',e=>issues.push(e.message));
        await ctx.route('**/*',async route=>{
            const req=route.request(), u=new URL(req.url()), p=u.pathname;
            try {
                assert.equal(u.origin,origin,'Off-fixture request: '+u.href);
                if(p.startsWith('/asset/')){
                    const f=p.slice(7),font=new RegExp('^'+core+'/fonts/pretendard/[A-Za-z0-9._-]+\\.woff2$').test(f);
                    assert(styles.includes(f)||scripts.includes(f)||font,'Unexpected asset '+f);
                    return await route.fulfill({body:fs.readFileSync(path.join(root,f)),contentType:font?'font/woff2':f.endsWith('.css')?'text/css':'text/javascript; charset=utf-8'});
                }
                if([assignments,results].includes(p)){
                    const id=Number(u.searchParams.get('assignment_id'));
                    const header=await db.call('header',{results:p===results,item:!!id});
                    return await route.fulfill({body:shell(p===results,id,header),contentType:'text/html; charset=utf-8'});
                }
                if(p==='/favicon.ico')return await route.fulfill({status:204});
                let data;
                if(req.method()==='GET'){
                    reads.push(u.pathname+u.search);
                    if(p==='/api/console/contexts') data={items:['8','9'].map((id,i)=>({id,type:'group',label:i?'그룹 B':'그룹 A',lifecycleState:'active'}))};
                    else if(p==='/api/console/assignments')data=await db.call('list',Object.fromEntries(u.searchParams));
                    else if(p==='/api/console/assignments/'+draft.id)data={assignment:draft};
                    else if(deployed && p==='/api/console/assignments/'+deployed.id)data={assignment:deployed};
                    else if(p==='/api/console/report-assignment-options')data=await db.call('options');
                    else if(deployed && p==='/api/console/assignments/'+deployed.id+'/results')data=await db.call('results',{...Object.fromEntries(u.searchParams),id:deployed.id});
                    else if(['/api/console/datasets','/api/console/template-library'].includes(p))data={items:[]};
                    else throw Error('Unexpected GET '+p);
                } else if(deployed && p==='/api/console/assignments/'+deployed.id+'/deployment-report' && req.method()==='POST' && req.postDataJSON().action==='load'){
                    reads.push(p);data=await db.call('report',{id:deployed.id});
                } else if(req.method()==='POST' && p==='/api/console/attempts/'+uuid+'/preview'){
                    reads.push(p);data=await db.call('preview',{uuid});
                } else {
                    assert.equal(req.method(),'POST');const body=req.postDataJSON();writes.push({p,body});
                    if(p==='/api/console/assignments/'+draft.id+'/publish'){
                        data=await db.call('publish',{id:draft.id,body});if(body.action==='confirm')deployed=data.assignment;
                    } else if(['review','release'].some(action=>p==='/api/console/attempts/'+uuid+'/'+action))data=await db.call(p.split('/').pop(),{uuid,body});
                    else throw Error('Unexpected mutation '+p);
                }
                await route.fulfill({json:{data}});
            } catch(e){issues.push(String(e));await route.fulfill({status:500,json:{message:String(e)}});}
        });
        await page.goto(origin+assignments+'?assignment_id='+draft.id+'&step=deploy');await stage('배포');
        assert.equal(await page.getByRole('button',{name:'넓게 보기',exact:true}).getAttribute('aria-pressed'),'false');
        await page.locator('[data-deployment-publish]').click();const dialog=page.getByRole('dialog'), picker=dialog.getByRole('combobox');
        assert.equal(await picker.count(),1);
        await dialog.evaluate(d=>{d.addEventListener('change',e=>{if(e.target.name==='context')d.dataset.testChanges=String(Number(d.dataset.testChanges||0)+1);});});
        await picker.selectOption({label:'그룹 B [그룹]'});
        await dialog.locator('[name=opensAt]').fill('2026-05-10T09:00');await dialog.locator('[name=dueAt]').fill('2099-05-11T10:00');
        const summary=dialog.locator('[data-deploy-summary]'),next=dialog.locator('[data-next]');
        await next.click();await summary.waitFor();assert.match(await summary.innerText(),/그룹 B/);assert.match(await summary.innerText(),/29명/);
        assert.equal(await dialog.getByRole('combobox').count(),0);await image('deployment-review');
        await dialog.locator('[data-back]').click();assert.equal(await picker.locator('option:checked').getAttribute('data-context-id'),'9');
        assert.equal(await dialog.locator('[name=dueAt]').inputValue(),'2099-05-11T10:00');await next.click();await summary.waitFor();
        assert.equal(await dialog.getByRole('combobox').count(),0);assert.deepEqual(writes.map(w=>w.body.action),['preview','preview']);
        assert.equal(await dialog.getAttribute('data-test-changes'),'1');
        const receiptResponse=()=>page.waitForResponse(r=>r.url().includes('/results?') && new URL(r.url()).searchParams.get('view')==='submissions');
        const first=receiptResponse();await next.click();const initial=(await (await first).json()).data;
        await stage('제출 현황');assert.notEqual(deployed.id,draft.id);assert.equal(initial.assignment.id,deployed.id);
        assert.equal(deployed.contextId,'9');assert.equal(new Date(deployed.opensAt).toISOString(),'2026-05-10T00:00:00.000Z');
        assert.deepEqual(writes.map(w=>w.body.action),['preview','preview','confirm']);assert(writes.every(w=>w.body.contextId==='9'));
        assert.deepEqual(initial.items.map(r=>r.receivedAt),Array(29).fill(null));
        assert.deepEqual(initial.counts,{all:29,submitted:0,not_submitted:29,in_progress:0});
        await db.call('seed');const second=receiptResponse();await page.locator('[data-reload-receipts]').click();const data=(await (await second).json()).data;
        keys(data,'assignment items page perPage total counts');keys(data.assignment,'id title');assert.equal(data.total,29);
        assert.deepEqual(data.counts,{all:29,submitted:1,not_submitted:28,in_progress:1});await receiptTable(29);
        const wide=page.getByRole('button',{name:'넓게 보기',exact:true});
        const header=page.locator('[data-ojp-workbar]');
        assert.equal(await header.getByRole('navigation',{name:'현재 위치'}).getByRole('link').innerText(),'ML 실습 과제');
        assert.equal(await header.getByRole('heading',{level:1}).innerText(),deployed.title);
        const headerLayout=await header.evaluate(h=>({height:h.offsetHeight,children:[...h.children].map(c=>[c.tagName,c.offsetTop,c.offsetHeight])}));
        await image('receipt-header');
        assert(headerLayout.height <= (width<=390?205:115),'compact title and wrapped stages '+JSON.stringify(headerLayout));
        assert.equal(await page.locator('[data-ojp-layout="wide"]').count(),0);
        assert.equal(await page.getByRole('combobox',{name:'과제 선택'}).count(),0);
        const shellWidth=()=>page.locator('.ojp-shell').evaluate(s=>s.getBoundingClientRect().width);
        const normalWidth=await shellWidth();
        await wide.click(); assert.equal(await wide.getAttribute('aria-pressed'),'true'); await receiptTable(29);
        const wideWidth=await shellWidth();assert(width>1000 ? wideWidth>normalWidth : wideWidth>=normalWidth);
        await wide.click(); assert.equal(await page.locator('[data-ojp-layout="wide"]').count(),0);
        assert.equal(await shellWidth(),normalWidth);
        for(const row of data.items)keys(row,'userId displayName receivedAt openAttempt previewId');
        assert.deepEqual(data.items.map(r=>r.userId),Array.from({length:29},(_,i)=>21+i));assert(data.items[0].receivedAt);assert.equal(data.items[0].previewId,uuid);assert.equal(data.items[1].receivedAt,null);assert.equal(data.items[1].previewId,null);
        const missing=page.locator('[data-receipt-row]').filter({hasText:'연습 학생 22'});
        assert.match(await missing.innerText(),/미제출/);assert.equal(await missing.getByRole('button').count(),0);
        assert(!JSON.stringify(data).includes(marker));assert(!(await page.content()).includes(marker));
        assert.equal(await page.locator('[data-oj-ml-review-form],[data-publish-selected]').count(),0);
        assert(reads.filter(u=>u.includes('/results?')).every(u=>u.includes('view=submissions')));await image('receipts');
        const row=page.locator('[data-receipt-row]').filter({hasText:'연습 학생 21'}), open=row.getByRole('button',{name:'연습 학생 21 제출 원문'});
        await open.click();
        const detail=row.locator('xpath=following-sibling::tr[1]');
        assert.equal(await detail.getAttribute('id'),await open.getAttribute('aria-controls'));assert.equal(await detail.locator('td').getAttribute('colspan'),'4');
        await detail.getByRole('heading',{name:'ML_SOURCE_21'}).waitFor();assert.equal(await open.getAttribute('aria-expanded'),'true');
        await receiptTable(29);
        await open.click();assert.equal(await open.getAttribute('aria-expanded'),'false');
        assert.equal(reads.filter(u=>u.endsWith('/preview')).length,1);
        await db.call('private-review');
        assert(!(await page.content()).includes(marker));
        await clickStep('공개');await page.locator('[data-publish-selected]').waitFor();assert.equal(await page.locator('[data-publish-row]').count(),0);
        await clickStep('평가');
        if(width<=390){
            await page.getByLabel('현재 학생 선택',{exact:true}).selectOption('21');
            await page.locator('[data-review-pane="grading"]:visible').click();
        }
        else await page.locator('[data-roster-open="21"]').click();
        const form=page.locator('[data-review-user-id="21"]');
        await stage('평가');assert.equal(await form.locator('[name=feedback]').inputValue(),marker);
        await image('grading');
        assert.equal(await page.locator('[data-publish-selected]').count(),0);
        const [saved]=await Promise.all([page.waitForResponse(r=>r.url().endsWith('/review') && r.request().method()==='POST'),form.locator('[data-review-action=confirm]').click()]);
        assert.equal((await saved.json()).data.review.status,'draft');
        await form.locator('[data-review-action=confirm]:enabled').waitFor();assert.equal(await db.call('published'),null);
        await clickStep('보고서');await stage('보고서');
        await page.waitForFunction(id=>document.querySelector('.oj-ml-deployment-report [name=evidence]')?.value==='REPORT_DEPLOYMENT_'+id,deployed.id);
        assert.equal(new URL(page.url()).searchParams.get('assignment_id'),String(deployed.id));
        assert.equal(await page.getByRole('combobox',{name:'과제 선택'}).count(),0);
        await page.reload(); await stage('보고서');
        await page.waitForFunction(id=>document.querySelector('.oj-ml-deployment-report [name=evidence]')?.value==='REPORT_DEPLOYMENT_'+id,deployed.id);
        await clickStep('공개');const box=page.locator('[data-publish-row]');await box.waitFor();await stage('공개');
        assert.equal(await box.count(),1);assert.equal(await page.locator('[data-oj-ml-review-form]').count(),0);
        await image('publication');
        await box.check();await page.locator('[data-publish-selected]').click();const alert=page.getByRole('alertdialog');
        await alert.getByRole('button',{name:'취소'}).click();assert.equal(await db.call('published'),null);
        await page.locator('[data-publish-selected]').click();await alert.getByRole('button',{name:'학생 공개',exact:true}).click();
        await page.getByText('1명 공개 완료',{exact:true}).waitFor();assert.equal((await db.call('published')).feedback,marker);
        assert.deepEqual(writes.map(w=>w.body.action || w.p.split('/').pop()),['preview','preview','confirm','review','release']);
        const last=receiptResponse();await clickStep('제출 현황');assert.deepEqual((await (await last).json()).data,data);
        await page.locator('[data-receipt]').first().waitFor();assert(!(await page.content()).includes(marker));
        await page.goBack();await stage('배포');assert.equal(new URL(page.url()).pathname,assignments);
        await page.goto(origin+assignments);
        const title=page.locator('[data-open-assignment="'+deployed.id+'"]'), listRow=title.locator('xpath=ancestor::tr'), count=listRow.locator('[data-submission-count]');
        await title.waitFor();
        assert.equal(await page.getByRole('button',{name:'넓게 보기',exact:true}).getAttribute('aria-pressed'),'false');
        assert.equal(await page.getByRole('tab',{name:'배포됨'}).getAttribute('aria-selected'),'true');
        assert.equal(await page.locator('[data-open-assignment="'+draft.id+'"]').count(),0);
        await page.getByRole('tab',{name:'작성 중'}).click(); await page.locator('[data-open-assignment="'+draft.id+'"]').waitFor();
        assert.equal(await title.count(),0);
        await page.getByRole('tab',{name:'보관'}).click();await page.locator('[data-oj-ml-assignment-list][aria-busy=false]').waitFor();assert.equal(await title.count(),0);
        await page.getByRole('tab',{name:'배포됨'}).click();await title.waitFor();
        const reloaded=page.waitForResponse(r=>r.url().includes('/api/console/assignments?')&&r.url().includes('status=deployed'));
        await page.getByRole('button',{name:'목록 새로고침'}).click();await reloaded;await title.waitFor();
        assert.equal(await count.innerText(),'1명');const beforeReads=reads.length,beforeWrites=writes.length;
        await title.click();await page.getByRole('heading',{name:'활동 개요'}).waitFor();
        const overview=page.locator('[data-assignment-overview]');
        assert.match(await overview.innerText(),/두 모델의 예측 결과를 비교/);assert.match(await overview.innerText(),/K-최근접 이웃/);
        assert.equal(reads.slice(beforeReads).filter(u=>u.includes('/results?')||u.endsWith('/preview')).length,0);
        assert.equal(await page.locator('[data-assignment-overview] form').count(),0);
        async function countAfterBack() {
            await page.goBack();await count.waitFor();assert.equal(new URL(page.url()).pathname,assignments);
            await count.scrollIntoViewIfNeeded();assert(await count.evaluate(a=>{const r=a.getBoundingClientRect();return a.contains(document.elementFromPoint(r.x+r.width/2,r.y+r.height/2));}));
            const response=receiptResponse();await count.click();
            await page.waitForURL(u=>u.pathname===results&&u.searchParams.get('assignment_id')===String(deployed.id)&&u.searchParams.get('ml_status')==='submitted');
            const received=(await (await response).json()).data;assert.equal(received.assignment.id,deployed.id);assert.equal(received.total,1);
            assert.deepEqual(received.items.map(r=>r.userId),[21]);await receiptTable(1);
        }
        await countAfterBack();
        const filters=page.getByRole('group',{name:'과제 전체 제출 상태'});
        assert.equal(await filters.getByRole('button',{name:'제출 1명',exact:true}).getAttribute('aria-pressed'),'true');
        const notSubmitted=filters.getByRole('button',{name:'미제출 28명',exact:true});
        await notSubmitted.click();await receiptTable(28);assert.equal(await notSubmitted.getAttribute('aria-pressed'),'true');
        assert.equal(await table.locator('time,button').count(),0);assert.equal(new URL(page.url()).searchParams.get('ml_status'),'not_submitted');
        await filters.getByRole('button',{name:'미제출 중 시도 중 1명',exact:true}).click();await receiptTable(1);
        assert.match(await table.innerText(),/연습 학생 23/);assert.match(await table.innerText(),/제출 시도 중/);assert.equal(await table.locator('time,button').count(),0);
        await filters.getByRole('button',{name:'전체 29명',exact:true}).click();await receiptTable(29);
        await countAfterBack();
        await page.goBack();await title.waitFor();assert.equal(writes.length,beforeWrites);
        assert.equal(writes.filter(w=>w.body.action==='confirm').length,1);
        await page.goto(origin+results);
        const directoryLink=page.getByRole('link',{name:deployed.title,exact:true});
        await directoryLink.click();await receiptTable(29);assert.equal(new URL(page.url()).searchParams.get('assignment_id'),String(deployed.id));
        assert.deepEqual(issues,[]);console.log('PASS '+width+'px: scoped lists; 29 aligned rows; Back + one click twice; inline ungraded original; manual width '+normalWidth+' -> '+wideWidth+' -> '+normalWidth+'; same deployment grade/report/reload/publish.');
        return layout;
    } catch(e){throw Error(width+'px '+e.message+' | '+issues.join('; ')+' | '+await page.locator('[data-oj-ml-status]').allTextContents(),{cause:e});}
    finally{await ctx.close();await db.close();}
}
(async()=>{const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
    try{console.log('Chromium '+browser.version());const layout=[];for(const width of [1366,390,320])layout.push(...await run(browser,width));assert.deepEqual(layout,[],'Page overflow');}
    finally{await browser.close();}
})().catch(e=>{console.error(e);process.exitCode=1;});
