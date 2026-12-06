'use strict';
// Node DOM only. Run production JS against the rendered handler and local SQL-backed REST fixture.
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const {setTimeout: delay} = require('node:timers/promises');
const {JSDOM} = require(require.resolve('jsdom',{paths:[__dirname,path.resolve(__dirname,'../../oj-physical-computing/runner')]}));
const root = path.resolve(__dirname,'../..');
const db = path.join(root,'_notes/tmp/focus-tracker-tests','workspace-'+process.pid+'-'+Date.now()+'.sqlite');
async function until(test) {
    for (let i=0;i<240;i++) { if (await test()) return; await delay(25); }
    throw Error('Timed out: '+test);
}
(async () => {
    const socket = net.createServer(); socket.listen(0,'127.0.0.1'); await once(socket,'listening');
    const host = '127.0.0.1:'+socket.address().port, base = 'http://'+host;
    await new Promise(resolve=>socket.close(resolve));
    const server = spawn(process.env.PHP_BINARY || (process.platform==='win32'?'D:/php/php.exe':'php'),
        ['-d','extension=pdo_sqlite','-S',host,path.join(__dirname,'http-fixture.php')],
        {windowsHide:true, env:{...process.env,FOCUS_TRACKER_TEST_DB:db},stdio:'ignore'});
    let dom;
    try {
        await until(()=>fetch(base+'/__test/state').then(r=>r.ok).catch(()=>false));
        assert.ok((await fetch(base+'/__test/statistics-seed',{method:'POST'})).ok);
        dom = new JSDOM(await (await fetch(base+'/__test/dashboard')).text(),{url:base,runScripts:'outside-only'});
        const w=dom.window, doc=w.document, nav=doc.querySelector('nav.ojp-assessment-steps[aria-label="평가 단계"]');
        assert.equal(doc.querySelectorAll('nav[aria-label="평가 단계"]').length,1);
        assert.equal(nav.dataset.ojpTeacherPhases,'v1');
        const header=doc.querySelector('[data-ftk-dashboard] > header');
        assert.ok(header && header.compareDocumentPosition(nav) & w.Node.DOCUMENT_POSITION_FOLLOWING);
        assert.ok(header.querySelector('[popovertarget="ftk-view-options"]'));
        assert.ok(doc.querySelector('#ftk-view-options[popover] [data-field=wide]'));
        assert.deepEqual([...nav.querySelectorAll('button')].map(b=>b.textContent.trim()),['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서']);
        const current=()=>nav.querySelector('[aria-current="step"]')?.dataset.stage || 'list';
        const f=k=>doc.querySelector('[data-field="'+k+'"]'), a=k=>doc.querySelector('[data-action="'+k+'"]');
        const stage=k=>nav.querySelector('[data-stage="'+k+'"]').click();
        w.HTMLDialogElement.prototype.showModal=function(){this.open=true;};
        w.HTMLDialogElement.prototype.close=function(){this.open=false; this.dispatchEvent(new w.Event('close'));};
        const writes=[];
        let finishLoad;
        const holdDesign=new Promise(resolve=>{finishLoad=resolve;});
        w.fetch=async (url, init)=>{
            const pathname=new URL(url,base).pathname;
            assert.ok(pathname.startsWith('/wp-json/focus-tracker/v1/'));
            if(init.method==='GET' && pathname.endsWith('/observation-design')) await holdDesign;
            if(init.method==='POST') writes.push([pathname,JSON.parse(init.body)]);
            return fetch(base+pathname+new URL(url,base).search,init);
        };
        for (const asset of ['observation-report','teacher-journal','observation-workspace','dashboard']) {
            w.eval(fs.readFileSync(path.join(__dirname,'../resources/js',asset+'.js'),'utf8'));
        }
        assert.equal(current(),'list'); await until(()=>f('context').options.length>2);
        stage('criteria');
        assert.equal(f('create-form').getAttribute('aria-busy'),'true');
        assert.ok(f('name').disabled && f('weight-activity').disabled);
        stage('design'); assert.ok(f('name').disabled);
        finishLoad(); await until(()=>!f('create-form').inert);
        assert.ok(!f('name').disabled && !f('weight-activity').disabled);
        stage('criteria');
        f('weight-activity').value='0'; stage('design');
        f('name').value='두 문제 관찰'; f('problem-ids').value='123,124';
        doc.querySelector('[data-target-pages="create"] textarea').value='/problems/123';
        f('create-form').dispatchEvent(new w.Event('submit',{cancelable:true}));
        await until(()=>current()==='review' && !a('open-deploy').disabled);
        assert.ok(f('review-summary').textContent.includes('/problems/123'));
        assert.equal(writes.length,1); assert.ok(!('context_id' in writes[0][1]));
        a('open-deploy').click(); assert.equal(current(),'deploy');
        f('context').value='group:group:2'; f('starts-at').value='2030-05-10T10:00'; f('ends-at').value='2030-05-10T09:00';
        a('review-deploy').click(); assert.ok(f('deploy-error').textContent.includes('뒤'));
        f('ends-at').value='2030-05-10T10:45'; a('review-deploy').click();
        await until(()=>!f('deploy-summary').hidden);
        assert.match(f('deploy-summary').textContent,/현재 인원\d+명/);
        assert.equal(doc.querySelectorAll('[data-field="context"]').length,1);
        assert.ok(f('deploy-inputs').hidden && !f('deploy-summary').querySelector('input,select'));
        assert.ok(f('deploy-summary').textContent.includes(f('context').selectedOptions[0].textContent));
        a('back-deploy').click(); assert.equal(f('context').value,'group:group:2');
        a('review-deploy').click(); await until(()=>!f('deploy-summary').hidden); assert.equal(writes.length,1);
        a('confirm-deploy').click(); a('confirm-deploy').click();
        await until(()=>current()==='receipts' && !f('receipts-panel').hidden && f('receipts-body').textContent && !f('receipts-body').textContent.includes('불러오는 중'));
        const activity=new URL(w.location.href).searchParams.get('activity');
        assert.equal(doc.querySelectorAll('[data-ojp-teacher-receipts]').length,1);
        assert.equal(f('receipts-body').closest('table'),doc.querySelector('[data-ojp-teacher-receipts]'));
        assert.ok(Number(activity)>0 && f('assignment-choice').hidden);
        stage('design'); stage('deploy'); stage('roster');
        await until(()=>current()==='roster' && !!f('scores-body').querySelector('[data-f="name"]'));
        assert.equal(writes.length,2); assert.equal(writes[1][1].context_id,'group:2');
        assert.deepEqual(Object.keys(writes[1][1]).sort(),['assessment_mode','context_id','context_type','design_revision','ends_at','starts_at']);
        assert.equal(writes[1][1].assessment_mode,false,'A normal observation does not opt into reviewed rubric assessment.');
        stage('report'); assert.ok(!f('report-panel').hidden && f('report-tools').textContent.includes('교사 전용'));
        assert.equal(doc.querySelectorAll('[data-ojp-teacher-report]').length,1);
        assert.equal(f('report-tools').closest('[data-ojp-teacher-report]'),f('report-panel'));
        assert.equal(new URL(w.location.href).searchParams.get('activity'),activity);
        f('report-tools').querySelector('button').click();
        await until(()=>doc.querySelector('dialog.ftk-journal textarea'));
        assert.equal(writes.at(-1)[0],'/wp-json/focus-tracker/v1/activities/'+activity+'/teacher-journal');
        assert.equal(writes.at(-1)[1].action,'open');
        if (process.argv.includes('--browser')) {
            const {chromium}=require(process.env.PLAYWRIGHT_MODULE_PATH || 'playwright');
            const browser=await chromium.launch({headless:true,executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
            try {
                for (const width of [1366,390,320]) {
                    const page=await browser.newPage({viewport:{width,height:844},hasTouch:width<600,colorScheme:width<600?'dark':'light'});
                    await page.goto(base+'/__test/dashboard?design=primary&activity='+activity+'&view=criteria');
                    const phases=page.locator('nav[data-ojp-teacher-phases="v1"]');
                    await phases.locator('[aria-current=step]').waitFor();
                    assert.equal(await phases.count(),1);
                    assert.ok(await phases.evaluate(n=>{
                        const box=n.getBoundingClientRect(), buttons=[...n.children];
                        return n.previousElementSibling.matches('header') && box.top>=n.previousElementSibling.getBoundingClientRect().bottom-1
                            && box.right<=innerWidth+1 && new Set(buttons.map(b=>Math.round(b.getBoundingClientRect().top))).size===1
                            && buttons.every(b=>getComputedStyle(b,'::before').content.includes('counter'));
                    }), 'Core numbered row below tools at '+width);
                    await page.waitForFunction(()=>document.querySelector('[data-field=name]')?.value==='두 문제 관찰');
                    const density=await page.locator('[data-ftk-dashboard]').evaluate(root=>{
                        const read=()=>{
                            const section=root.querySelector('[data-field=design-panel]'), save=root.querySelector('[data-action=save-design]');
                            return {form:Math.round(section.getBoundingClientRect().height),gap:parseFloat(getComputedStyle(section).marginTop),
                                control:Math.round(save.getBoundingClientRect().height),radius:parseFloat(getComputedStyle(save).borderRadius),
                                clipped:save.scrollHeight>save.clientHeight+1 || document.documentElement.scrollWidth>innerWidth+1};
                        };
                        if(root.dataset.ojpTeacherWorkspace!=='compact') throw Error('Missing SSR compact scope');
                        root.removeAttribute('data-ojp-teacher-workspace'); const before=read();
                        root.dataset.ojpTeacherWorkspace='compact'; return {before,after:read()};
                    });
                    console.log('Focus criteria '+width+'px '+JSON.stringify(density));
                    assert(density.after.gap<density.before.gap && density.after.radius<=4 && !density.after.clipped);
                    assert(density.after.control>=(width<600?44:32));
                    await phases.getByRole('button',{name:'제출 현황',exact:true}).click();
                    await page.locator('table[data-ojp-teacher-receipts]:visible tbody tr').first().waitFor();
                    await phases.getByRole('button',{name:'보고서',exact:true}).click();
                    await page.locator('[data-ojp-teacher-report]:visible').getByRole('button',{name:'교사 전용 배포 보고서'}).click();
                    await page.locator('dialog.ftk-journal textarea').waitFor();
                    assert.ok(await page.locator('dialog.ftk-journal').evaluate(d=>d.closest('[data-ojp-teacher-workspace=compact]') &&
                        d.scrollWidth<=d.clientWidth+1 && [...d.querySelectorAll('button')].filter(b=>b.offsetWidth).every(b=>b.scrollHeight<=b.clientHeight+1)));
                    assert.equal(new URL(page.url()).searchParams.get('activity'),activity);
                    console.log('Focus Chrome: separate numbered phases, participation table and private report editor at '+width+'px.');
                    await page.close();
                }
            } finally {await browser.close();}
        }
        async function revisit(params,check) {
            const other=new JSDOM(await (await fetch(base+'/__test/dashboard')).text(),{url:base+'/?'+params,runScripts:'outside-only'});
            const win=other.window, el=k=>win.document.querySelector('[data-field="'+k+'"]');
            let pending=0;
            try {
                win.fetch=async (...args)=>{
                    pending++;
                    try {
                        const result=await w.fetch(...args);
                        await result.clone().text();
                        return result;
                    } finally {pending--;}
                };
                for(const asset of ['observation-report','teacher-journal','observation-workspace','dashboard'])
                    win.eval(fs.readFileSync(path.join(__dirname,'../resources/js',asset+'.js'),'utf8'));
                await check(win,el);
            } finally {await until(()=>pending===0); await delay(25); other.window.close();}
        }
        await revisit('design=primary&view=roster', async (win,el)=>{
            await until(()=>el('scores-body').querySelector('[data-f="name"]'));
            assert.equal(new URL(win.location.href).searchParams.get('activity'),activity);
            assert.ok(el('assignment-choice').hidden);
        });
        await revisit('design=primary&activity=999999&view=roster', async (win,el)=>{
            await until(()=>el('messages').textContent.includes('이 배정을 열 수 없습니다.'));
            assert.ok(el('scores-panel').hidden && !new URL(win.location.href).searchParams.has('activity'));
        });
        const extra=await w.fetch(base+'/wp-json/focus-tracker/v1/activities',{method:'POST',headers:{'Content-Type':'application/json'},
            body:JSON.stringify({...writes[1][1],starts_at:'2030-05-11T10:00:00Z',ends_at:'2030-05-11T10:45:00Z'})});
        assert.ok(extra.ok);
        await revisit('design=primary&view=roster',async (win,el)=>{
            await until(()=>el('assignment').options.length===3);
            assert.ok(el('assignment-choice').open && !el('assignment').value && el('scores-panel').hidden);
            el('assignment').value=activity; el('assignment').dispatchEvent(new win.Event('change'));
            await until(()=>el('scores-body').querySelector('[data-f="name"]'));
            assert.equal(new URL(win.location.href).searchParams.get('activity'),activity);
        });
        const readout=w.FocusObservation.view({windowStartsAtMs:0,windowEndsAtMs:9000,categorySpans:[],
            markers:[{type:'submit',occurredAt:6000},{type:'run',occurredAt:2000}]});
        assert.ok(readout.includes('상세 관측 자료 없음') && readout.indexOf('0분 2초')<readout.indexOf('0분 6초'));
        console.log('Observation workspace: seven stages, saved review, one group, backward navigation, invalid schedule, one confirmed deployment, real roster and private report entry passed.');
    } finally {
        dom?.window.close();
        if (server.exitCode===null && server.signalCode===null) { const stopped=once(server,'exit'); server.kill(); await stopped; }
        for (const suffix of ['','-journal','-wal','-shm']) fs.rmSync(db+suffix,{force:true});
    }
})().catch(e=>{console.error(e);process.exitCode=1;});
