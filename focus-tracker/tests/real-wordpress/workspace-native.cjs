'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const crypto = require('node:crypto');
const { openDeployment, confirmDeployment } = require('../observation-steps.cjs');
const [fixturePath, out, playwrightPath, executablePath] = process.argv.slice(2);
const fixture = JSON.parse(fs.readFileSync(fixturePath));
const base = 'http://127.0.0.1:33918';
assert.equal(fixture.baseUrl, base);
const url = base + '/oj-console/addons/focus-tracker';
const root = path.resolve(__dirname, '../../..');
const hash = b => crypto.createHash('sha256').update(b).digest('hex');
const report = {checks:[], assets:{}, samples:{}, requests:[], externalBlocked:0};
const check = (name, ok) => { assert.ok(ok, name); report.checks.push(name); console.log('Passed:',name); };
const date = ms => new Date(ms + 9*3600000).toISOString().slice(0,16);
const field = key => '[data-field="' + key + '"]';
const action = key => '[data-action="' + key + '"]';
const expectedRows = 'userId displayName totalActiveSeconds totalHiddenSeconds focusRatio blurCount avgRecoverySeconds activityWindowRatio scoreFocus scoreSelfreg scoreActivity activityEligible scoreTotal scoreEligible needsReview dataStatus finalized hasDeliveryGaps hasObservationGaps abandonedWithoutReturn'.split(' ').sort();
const privateText = 'NATIVE-PRIVATE-REPORT';
function status(body) {
    assert.deepEqual(Object.keys(body).sort(), ['activity','rows']);
    assert.deepEqual(Object.keys(body.activity).sort(), ['id','name','status','weightFocus','weightSelfreg','weightActivity'].sort());
    assert.equal(body.rows.length, 2);
    body.rows.forEach(row => assert.deepEqual(Object.keys(row).sort(), expectedRows));
    assert.ok(!JSON.stringify(body).includes('NATIVE-PRIVATE'));
    report.samples.statusRowFields = Object.keys(body.rows[0]).sort();
}
(async () => {
    const browser = await require(playwrightPath).chromium.launch({headless:true, executablePath,
        args:['--disable-background-networking','--disable-component-update','--no-first-run']});
    report.chromium = browser.version();
    let page;
    try {
        const errors = [];
        async function login(account) {
            const context = await browser.newContext({timezoneId:'Asia/Seoul', viewport:{width:1280,height:900}, serviceWorkers:'block'});
            await context.route('**/*', route => {
                if (new URL(route.request().url()).origin === base) return route.continue();
                report.externalBlocked++; return route.abort();
            });
            const tab = await context.newPage();
            tab.setDefaultTimeout(45000);
            tab.on('pageerror', e=>errors.push(e.message));
            await tab.goto(base+'/login');
            const form = tab.locator('form').filter({has:tab.locator('input[value="oj_login"]')});
            await form.locator('[name="user_login"]').fill(account.username);
            await form.locator('[name="password"]').fill(account.password);
            await form.getByRole('button',{name:'로그인',exact:true}).click();
            await tab.waitForLoadState('domcontentloaded');
            assert.ok((await context.cookies(base)).some(c=>c.name.startsWith('wordpress_logged_in_')));
            return tab;
        }
        page = await login(fixture.teacher);
        const assetTasks = [];
        page.on('response', response=>{
            const u = new URL(response.url()), pathname = u.pathname;
            const api = (u.searchParams.get('rest_route') || pathname).split('/focus-tracker/v1/')[1];
            if (api) report.requests.push({method:response.request().method(),route:api,status:response.status()});
            const source = pathname.split('/wp-content/plugins/')[1];
            if (!source || !/(oj-ui-system\.css|oj-ui\.js|observation-workspace\.js|dashboard\.js|teacher-journal\.js)$/.test(source)) return;
            assetTasks.push(response.body().then(buf=>{
                const local = path.join(root,source.startsWith('oj-platform/') ? 'oj-integration-rebuild' : '',source);
                return [source,hash(buf),hash(fs.readFileSync(local))];
            }).catch(e=>[source,'unavailable',e.message]));
        });
        await page.goto(url);
        const dash = page.locator('[data-ftk-dashboard]');
        await dash.waitFor();
        const nav = dash.locator('nav.ojp-assessment-steps[aria-label="평가 단계"]');
        assert.equal(await nav.count(),1);
        const labels = ['목록','평가 기준','활동 설계','검토','배포','관찰 현황','보고서'];
        assert.deepEqual(await nav.locator('button').allTextContents(),labels);
        async function stage(key) {
            await page.waitForFunction(k=>document.querySelector('[data-field="stage"] [aria-current="step"]')?.dataset.stage===k,key);
            assert.equal(await nav.locator('[aria-current="step"]').count(),1);
        }
        await stage('list');
        report.samples.stageStyle = await nav.evaluate(el=>({display:getComputedStyle(el).display,
            wrap:getComputedStyle(el).flexWrap, selected:el.querySelector('[aria-current="step"]').dataset.stage}));
        check('Stage buttons share the wrapping navigation',report.samples.stageStyle.display==='flex'
            && report.samples.stageStyle.wrap==='wrap' && report.samples.stageStyle.selected==='list');
        const config = await dash.evaluate(el=>JSON.parse(el.dataset.config));
        assert.equal(new URL(config.restUrl).origin,base);
        const responseFor = (pattern, method='GET')=>page.waitForResponse(r=>r.request().method()===method && pattern.test(decodeURIComponent(r.url())));
        await nav.locator('[data-stage="criteria"]').click();
        await stage('criteria');
        await dash.locator(field('weight-focus')).fill('50');
        await dash.locator(field('weight-selfreg')).fill('30');
        await dash.locator(field('weight-activity')).fill('20');
        const dialog = await openDeployment(page,'Native observation', '123', ['/problems/123']);
        await stage('deploy');
        const group = dialog.locator(field('context'));
        await group.evaluate(el=>{ window.nativeGroupChanges=0; el.addEventListener('change',()=>window.nativeGroupChanges++); });
        await group.selectOption({label:fixture.group.label});
        const selected = await group.inputValue();
        const start = date(Date.now()-15*60000), end = date(Date.now()+35*60000);
        await dialog.locator(field('starts-at')).fill(start);
        await dialog.locator(field('ends-at')).fill(end);
        const preview = responseFor(/scope=review/);
        await dialog.locator(action('review-deploy')).click();
        const review = await preview;
        assert.equal(review.status(),200);
        assert.deepEqual(await review.json(),{learnerCount:2});
        report.samples.reviewFields=['learnerCount'];
        const summary = dialog.locator(field('deploy-summary'));
        await summary.getByText('2명',{exact:true}).waitFor();
        assert.ok((await summary.textContent()).includes('/problems/123'));
        await page.screenshot({path:path.join(out,'01-group-review.png')});
        await dialog.locator(action('back-deploy')).click();
        assert.equal(await group.inputValue(),selected);
        assert.equal(await dialog.locator(field('starts-at')).inputValue(),start);
        const created = responseFor(/\/activities(?:\?|$)/,'POST');
        const roster = responseFor(/\/scores(?:\?|$)/);
        await confirmDeployment(dialog);
        const result = await created;
        report.samples.groupChanges=await page.evaluate(()=>window.nativeGroupChanges);
        check('Single group change survives review/back; one successful native deployment',result.ok() && report.samples.groupChanges===1);
        const record = await result.json();
        assert.equal(record.designVersion,1);
        status(await (await roster).json());
        await stage('roster');
        const buttons = dash.locator(action('view-timeline'));
        await buttons.first().waitFor();
        await page.screenshot({path:path.join(out,'02-roster.png')});
        const timeline = responseFor(/\/timeline(?:\?|$)/);
        // Resolve the actual row by the production response order, not a display-name convention.
        const index = (await (await roster).json()).rows.findIndex(r=>r.userId===fixture.students[0].userId);
        assert.ok(index>=0);
        await buttons.nth(index).click();
        const data = await (await timeline).json();
        report.samples.timeline = {spans:data.spans.length, pageSpans:data.categorySpans.length,
            pages:data.pages.length, runMarkers:data.markers.filter(m=>m.type==='run').length};
        check('Observed time, page, activity and event evidence',Object.values(report.samples.timeline).every(n=>n>0));
        const chart = dash.locator(field('timeline-chart'));
        await chart.locator('svg circle.ftk-tl-run').waitFor();
        await chart.getByText('페이지 범주 전환과 관측 구간 보기',{exact:true}).click();
        await chart.getByText('페이지 방문 기록(탭별)',{exact:true}).click();
        await chart.locator('[data-page-visits] tbody tr').first().waitFor();
        await chart.screenshot({path:path.join(out,'03-timeline.png')});
        const individual = page.waitForEvent('download');
        await chart.getByRole('button',{name:'학생 관찰 보고서 내려받기'}).click();
        const observation = fs.readFileSync(await (await individual).path());
        check('Individual evidence export contains the observed page',observation.toString('utf8').includes('123'));
        report.samples.individualExportSha256=hash(observation);
        await dash.locator(action('close-timeline')).click();
        await nav.locator('[data-stage="report"]').click();
        await stage('report');
        const opener = dash.getByRole('button',{name:'교사 전용 배포 보고서'});
        await opener.click();
        let journal = dash.locator('dialog.ftk-journal');
        await journal.getByRole('button',{name:'활동 근거로 초안 채우기'}).click();
        await page.waitForFunction(()=>document.querySelector('dialog.ftk-journal textarea')?.value.length>0);
        const editor = journal.locator('textarea');
        await editor.fill((await editor.inputValue())+'\n'+privateText);
        await journal.getByRole('button',{name:'보고서 저장'}).click();
        await journal.getByText('서버 저장본',{exact:true}).waitFor();
        await journal.getByRole('button',{name:'닫기',exact:true}).click();
        await page.reload();
        await page.getByRole('button',{name:'Native observation',exact:true}).click();
        await nav.locator('[data-stage="report"]').click();
        await opener.click();
        await journal.getByText('서버 저장본',{exact:true}).waitFor();
        assert.ok((await journal.locator('textarea').inputValue()).includes(privateText));
        await page.setViewportSize({width:390,height:844});
        await page.screenshot({path:path.join(out,'04-report-mobile.png')});
        const download = page.waitForEvent('download');
        await journal.getByRole('button',{name:'저장본 내려받기'}).click();
        const file = fs.readFileSync(await (await download).path());
        check('Teacher evidence draft/save/reload/download',file.toString('utf8').includes(privateText));
        report.samples.downloadSha256 = hash(file);
        await journal.getByRole('button',{name:'닫기',exact:true}).click();
        const clean = responseFor(/\/scores(?:\?|$)/);
        await nav.locator('[data-stage="roster"]').click();
        status(await (await clean).json());
        check('Status allowlist excludes private journal fields after saving',true);
        const learner = await login(fixture.students[0]);
        const denied = await learner.evaluate(async ({api,id})=>{
            const nonce = await (await fetch('/wp-admin/admin-ajax.php?action=rest-nonce')).text();
            if (!/^[a-z0-9]{10}$/i.test(nonce)) throw Error('No learner nonce');
            const r = await fetch(api+'/activities/'+id+'/teacher-journal',{method:'POST',
                headers:{'Content-Type':'application/json','X-WP-Nonce':nonce},body:JSON.stringify({action:'open',student:0})});
            return {status:r.status, code:(await r.json()).code};
        }, {api:config.restUrl,id:record.id});
        check('An authenticated learner cannot read the teacher report',denied.status===403);
        report.samples.learnerDenied=denied;
        for (const [key, actual, source] of await Promise.all(assetTasks)) {
            assert.equal(actual,source,key); report.assets[key]=actual;
        }
        check('Production core stylesheet and JS loaded byte-for-byte from local sources',
            ['oj-platform/resources/ui/css/oj-ui-system.css','oj-platform/resources/ui/js/oj-ui.js'].every(k=>report.assets[k]));
        assert.deepEqual(errors,[]);
        report.stages=labels; report.passed=true;
    } catch (e) {
        if (page && !page.isClosed()) {
            await page.screenshot({path:path.join(out,'failure.png')}).catch(()=>{});
            console.error('Last console state:',await page.locator('[data-field="messages"],[data-field="deploy-error"]').allTextContents());
            report.lastStage = await page.locator('[data-stage][aria-current="step"]').getAttribute('data-stage',{timeout:1000}).catch(()=>null);
        }
        throw e;
    } finally {
        fs.writeFileSync(path.join(out,'browser.json'),JSON.stringify(report,null,2)+'\n');
        await browser.close();
    }
})().catch(e=>{console.error(e);process.exitCode=1;});
