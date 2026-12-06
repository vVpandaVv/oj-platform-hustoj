'use strict';
// Page markup and assets from the fixture; every API response from real WP REST over stdin/stdout.
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {createInterface} = require('node:readline');
const {once} = require('node:events');
const fs = require('node:fs/promises');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

(async () => {
    const port = '33474', origin = 'http://127.0.0.1:' + port;
    const server = spawn(process.execPath, [path.join(__dirname,'projects-browser-server.cjs')], {
        env:{...process.env,OCL_PROJECTS_PORT:port}, windowsHide:true, stdio:['ignore','pipe','inherit']
    });
    const replies = createInterface({input:process.stdin})[Symbol.asyncIterator]();
    let browser, tail = Promise.resolve();
    try {
        await Promise.race([once(server.stdout,'data'),once(server,'exit').then(()=>{throw Error('Fixture startup failed');})]);
        browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
        const context = await browser.newContext({viewport:{width:390,height:844},colorScheme:'dark'});
        await context.route(origin+'/api/**', route => {
            const task = tail.then(async () => {
                const req = route.request();
                process.stdout.write(JSON.stringify({method:req.method(),path:req.url().split('/api')[1],params:req.postDataJSON()})+'\n');
                const reply = JSON.parse((await replies.next()).value);
                await route.fulfill({status:reply.status,json:reply.data});
            });
            tail = task;
            return task;
        });
        const page = await context.newPage(), peer = await context.newPage(), errors = [];
        async function openNativeReport(target) {
            const legacy=target.locator('.ocl-legacy-report');
            await legacy.waitFor();
            if(!await legacy.getAttribute('open'))await legacy.locator(':scope > summary').click();
            await legacy.getByRole('heading',{name:'배포 보고서 · 교사 전용',exact:true}).waitFor();
        }
        async function openSettings(target) {
            const menu=target.locator('.ocl-utilities');
            if(!await menu.getAttribute('open'))await menu.locator(':scope > summary').click();
            await menu.getByRole('button',{name:'세부 설정',exact:true}).click();
        }
        context.on('page', p=>p.on('pageerror',e=>errors.push(e.message)));
        page.on('pageerror', e=>errors.push(e.message));
        const url = origin+'/teacher?view=assignment&id='+process.argv[2];
        await page.goto(url);
        await page.getByRole('button',{name:/원문 열기$/}).first().click();
        await page.getByText('반복문',{exact:true}).waitFor();
        assert.equal(await page.getByText('저장 (비공개)',{exact:true}).count(),0);
        await page.getByRole('link',{name:'보고서',exact:true}).click();
        await peer.goto(url+'&stage=report');
        await openNativeReport(page);await openNativeReport(peer);
        const obs = p=>p.getByLabel('관찰한 점',{exact:true});
        await peer.getByText(/저장본 1 ·/).waitFor();
        assert.equal(await peer.locator('[data-ojp-teacher-report]').count(),1);
        await peer.locator('[data-ojp-teacher-report]').getByRole('heading',{name:'배포 보고서 · 교사 전용'}).waitFor();
        assert.equal(await peer.locator('[data-ojp-teacher-receipts]').count(),0);
        await peer.locator('[aria-label="최근 제출 집계"] li').filter({hasText:/제출 1명 · 미제출/}).waitFor();
        page.on('dialog', dialog=>dialog.accept());
        await page.getByRole('button',{name:'활동 근거로 초안 채우기'}).click();
        await page.getByText('근거 초안 · 아직 저장하지 않음').waitFor();
        assert.match(await page.getByLabel('활동 결과와 근거').inputValue(),/1\/2 통과/);
        await obs(page).fill('브라우저에서 저장한 관찰');
        await page.getByRole('button',{name:'보고서 저장'}).click();
        await page.getByText(/저장본 2 ·/).waitFor();
        await obs(peer).fill('충돌한 입력');
        await peer.getByRole('button',{name:'보고서 저장'}).click();
        await peer.getByText(/다른 교사가 먼저 저장/).waitFor();
        assert.equal(await obs(peer).inputValue(),'충돌한 입력');
        await page.getByRole('button',{name:'세특 · 교사 전용'}).click();
        await page.getByRole('button',{name:'학생별 특기사항'}).click();
        const dialog=page.getByRole('dialog');
        await dialog.getByRole('button',{name:'현재 근거로 기록 준비'}).click();
        assert.match(await dialog.getByLabel('활동별 세특 초안').inputValue(),/반복문/);
        await dialog.getByLabel('활동별 세특 초안').fill('검토한 학생별 기록');
        await dialog.getByLabel('추가 관찰 메모 (선택)').fill('파일에 넣지 않을 메모');
        await dialog.getByRole('button',{name:'초안 저장'}).click();
        await dialog.getByText('저장된 초안',{exact:true}).waitFor();
        await dialog.getByLabel('원문과 확정 평가를 대조했습니다.').check();
        await dialog.getByRole('button',{name:'교사 승인'}).click();
        await dialog.getByText('교사 승인 · 보고서 미포함').waitFor();
        await dialog.getByRole('button',{name:'교사 보고서에 포함'}).click();
        await dialog.getByText('교사 보고서에 포함됨').waitFor();
        await page.keyboard.press('Escape');
        await page.getByText('검토한 학생별 기록',{exact:true}).waitFor();
        const downloaded = peer.waitForEvent('download');
        await peer.getByRole('button',{name:'저장본 내려받기'}).click();
        const text = await fs.readFile(await (await downloaded).path(),'utf8');
        assert.match(text,/브라우저에서 저장한 관찰/); assert.doesNotMatch(text,/충돌한 입력/);
        assert.match(text,/검토한 학생별 기록/); assert.doesNotMatch(text,/파일에 넣지 않을 메모/);
        await page.reload();await openNativeReport(page);await page.getByText(/저장본 2 ·/).waitFor();
        assert.equal(await obs(page).inputValue(),'브라우저에서 저장한 관찰');
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
        await page.setViewportSize({width:1280,height:800});
        await page.emulateMedia({colorScheme:'light'});
        assert.ok(await page.getByRole('button',{name:'보고서 저장'}).isVisible());
        assert.ok(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth));
        await openSettings(page);
        await dialog.getByLabel('기록 방향').selectOption('implementation');
        await dialog.getByLabel('학생의 실행 출력').uncheck();
        await dialog.getByLabel('평가 화면에 점수 제안 표시').uncheck();
        await dialog.getByRole('button',{name:'저장',exact:true}).click();
        await dialog.waitFor({state:'hidden'});
        await page.reload();
        await openNativeReport(page);await openSettings(page);
        assert.equal(await dialog.getByLabel('기록 방향').inputValue(),'implementation');
        assert.equal(await dialog.getByLabel('학생의 실행 출력').isChecked(),false);
        assert.equal(await dialog.getByLabel('평가 화면에 점수 제안 표시').isChecked(),false);
        await page.keyboard.press('Escape');
        await page.getByText('검토한 학생별 기록',{exact:true}).waitFor();
        assert.deepEqual(errors,[]);
    } finally {
        if (browser) await browser.close();
        server.kill(); process.stdin.destroy();
    }
})().catch(e=>{console.error(e);process.exitCode=1;});
