const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {createInterface} = require('node:readline');
const path = require('node:path');
const fs = require('node:fs/promises');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

async function verifyReceiptLayout(page) {
    const labels=['학생','제출 여부','제출 시각','원문'];
    const table=page.getByRole('table',{name:'학생별 제출 현황'});
    const first=table.locator('tbody').first(), open=first.getByRole('button',{name:'가나 · 문답 원문'});
    await open.waitFor();
    assert.ok(await table.evaluate(t=>t.hasAttribute('data-ojp-teacher-receipts')));
    assert.equal(await page.locator('[data-ojp-teacher-receipts]').count(),1);
    assert.equal(await page.locator('[data-ojp-teacher-report]').count(),0);
    for (const width of [1440,390,320]) {
        await page.setViewportSize({width,height:850});
        const mobile=width<500;
        assert.deepEqual(await table.getByRole('columnheader').allTextContents(),labels);
        assert.equal(await table.getByRole('rowheader').count(),4);
        const actual=await table.evaluate(t=>{
            const rect=n=>n.getBoundingClientRect(), cs=n=>getComputedStyle(n);
            const heads=[...t.tHead.rows[0].cells], rows=[...t.tBodies].map(b=>b.rows[0]), cells=[...rows[0].cells];
            return {
                display:cs(t).display, rowDisplay:cs(rows[0]).display, headClipped:rect(t.tHead).height<=1,
                groupBorder:cs(t.tBodies[0]).borderTopWidth,
                aligned:rows.every(row=>[...row.cells].every((c,i)=>Math.abs(rect(c).left-rect(heads[i]).left)<1 && Math.abs(rect(c).width-rect(heads[i]).width)<1)),
                sameLine:rows.every(row=>[...row.cells].every(c=>Math.abs(rect(c).top-rect(row.cells[0]).top)<1)),
                labels:cells.map(c=>c.querySelector('.ojei-receipt-label')).filter(n=>n.getClientRects().length).map(n=>n.textContent),
                mobileGrid:rect(cells[2]).top>=rect(cells[0]).bottom && rect(cells[1]).left>=rect(cells[0]).right,
                scope:heads.every(h=>h.scope==='col') && rows.every(r=>r.cells[0].scope==='row'),
                overflow:Math.max(0,document.documentElement.scrollWidth-innerWidth,rect(t).right-innerWidth),
                values:rows.map(r=>[...r.cells].map(c=>c.lastElementChild.textContent)),
                timestamps:rows.map(r=>r.querySelector('time')?.dateTime ?? null)
            };
        });
        assert.equal(actual.scope,true);assert.equal(actual.overflow,0);
        assert.deepEqual(actual.labels,mobile?labels:[]);
        assert.equal(actual.headClipped,mobile);
        if(mobile){
            assert.equal(actual.rowDisplay,'grid');assert.ok(actual.mobileGrid);assert.equal(actual.groupBorder,'1px');
        }else{
            assert.equal(actual.display,'table');assert.equal(actual.rowDisplay,'table-row');assert.ok(actual.aligned && actual.sameLine);
        }
        assert.deepEqual(actual.values[0].slice(0,2),['가나','제출1회차 · 응답 2개']);
        assert.deepEqual(actual.values[2].slice(0,3),['마바','진행 중1회차 · 응답 2개','기록 없음']);
        assert.deepEqual(actual.timestamps,['2026-01-01T01:04:00Z','2026-01-01T01:04:00Z',null,null]);
        assert.doesNotMatch(await table.innerText(),/확정 [0-9]+점|판단 근거|특기사항|비공개 원안/);
        await open.press('Enter');
        await first.getByText('같은 시간에 측정해요.',{exact:true}).waitFor();
        assert.equal(await open.getAttribute('aria-expanded'),'true');
        assert.ok(await first.evaluate(b=>{
            const [summary,detail]=b.rows,panel=detail.querySelector('.ojei-original');
            return detail.cells[0].colSpan===4 && detail.cells[0].headers===summary.cells[0].id &&
                summary.querySelector('button').getAttribute('aria-controls')===panel.id &&
                panel.querySelectorAll('li').length===4 && panel.getBoundingClientRect().top>=summary.getBoundingClientRect().bottom-1 &&
                panel.getBoundingClientRect().bottom<=b.nextElementSibling.getBoundingClientRect().top+1;
        }));
        assert.equal(await page.getByRole('dialog').count(),0);
        assert.doesNotMatch(await first.innerText(),/확정 [0-9]+점|측정 횟수는 제시하지 않았다|비공개 원안/);
        await open.press('Enter');assert.ok(await first.locator('.ojei-original').isHidden());
        assert.equal(await open.getAttribute('aria-expanded'),'false');
        console.log('receipt layout',width,actual.rowDisplay,'visible field labels',actual.labels.length,'overflow',actual.overflow);
    }
}

async function run() {
    const server = spawn(process.execPath, [path.join(__dirname, 'workflow-browser-server.cjs')], {
        env: {...process.env, OJEI_PORT:'0'}, stdio:['ignore','pipe','inherit'], windowsHide:true,
    });
    const db = spawn(process.env.PHP_BINARY || 'php', ['-d','extension=pdo_sqlite',path.join(__dirname,'report.php'),'--browser'],
        {stdio:['pipe','pipe','inherit'],windowsHide:true});
    const requests = [];
    createInterface({input:db.stdout}).on('line', line => requests.shift()(JSON.parse(line)));
    let browser;
    try {
        const base = await new Promise((resolve,reject) => {
            server.once('error',reject);
            server.stdout.once('data', chunk => resolve(String(chunk).match(/http:\/\/localhost:\d+/)[0]));
        });
        browser = await chromium.launch({executablePath:process.env.PLAYWRIGHT_EXECUTABLE_PATH});
        const context = await browser.newContext();
        const reads=[];
        context.setDefaultTimeout(Number(process.env.OJEI_BROWSER_TIMEOUT_MS) || 7000);
        await context.route('**/api/**', async route => {
            const req = route.request(), url = new URL(req.url());
            const m = url.pathname.match(/^\/api\/assignments\/(\d+)\/(?:targets\/(\d+)\/)?(.+)$/);
            if (!m && url.pathname !== '/api/assignments') return route.abort();
            reads.push([req.method(),url.pathname,url.searchParams.get('target')]);
            const result = await new Promise(resolve => {
                requests.push(resolve);
                db.stdin.write(JSON.stringify({method:req.method(), action:m?.[3] || 'listing',url:{id:+(m?.[1] || 0),target:+(m?.[2] || 0)},
                    query:Object.fromEntries(url.searchParams),body:req.postDataJSON() || {}}) + '\n');
            });
            if (m?.[3]==='submissions' && result.status===200) {
                const safe=['student','name','attempt','answers','submitted','at'];
                if(url.searchParams.has('student')){
                    assert.deepEqual(Object.keys(result.body).sort(),[...safe,'messages'].sort());
                    for(const msg of result.body.messages)assert.deepEqual(Object.keys(msg).sort(),['at','label','text','turn']);
                }else{
                    assert.deepEqual(Object.keys(result.body),['students']);
                    for(const row of result.body.students)assert.deepEqual(Object.keys(row).sort(),[...safe].sort());
                }
            }
            await route.fulfill({status:result.status,json:result.body});
        });
        const first = await context.newPage(), second = await context.newPage();
        await first.goto(base + '/teacher');
        const title = first.getByRole('link',{name:'과학 문답',exact:true});
        await title.click(); await first.getByRole('heading',{name:'활동 개요'}).waitFor();
        assert.ok(!new URL(first.url()).searchParams.has('essay_width'));
        const directory=first.locator('.ojei-row').filter({hasText:'재응시 · 배포 #2'});
        await directory.getByRole('link',{name:'제출 0명'}).waitFor();
        assert.equal(await directory.getByRole('link').count(),3, 'D-017 publishes from the report step rather than a fourth deployment link.');
        // D-015: no addon width control; only the platform shell's 넓게 보기 (absent in this fixture) widens the page.
        assert.equal(await first.getByRole('button',{name:/넓게 보기|기본 너비/}).count(),0);
        await directory.getByRole('link',{name:'평가',exact:true}).click();
        await first.getByLabel('학생 거르기').waitFor();
        assert.equal(await first.getByRole('combobox',{name:/^배포본/}).inputValue(),'2');
        for(const stage of ['보고서','평가','제출 현황']){
            await first.getByRole('navigation',{name:'평가 단계'}).getByRole('button',{name:stage,exact:true}).click();
            if(stage==='보고서'){
                await first.locator('[data-legacy-report] > summary').click();
                await first.getByRole('button',{name:'배포 보고서',exact:true}).click();
                await first.locator('[data-ojp-teacher-report]').getByRole('heading',{name:'배포 보고서 · 교사 전용'}).waitFor();
                assert.equal(await first.locator('[data-ojp-teacher-report]').count(),1);
                assert.equal(await first.locator('[data-ojp-teacher-receipts]').count(),0);
            }
            if(stage==='보고서'){
                await first.getByRole('navigation',{name:'평가 단계'}).getByRole('button',{name:'보고서',exact:true}).click();
                await first.locator('[data-legacy-report] > summary').click();
                await first.getByRole('button',{name:'결과 일괄 공개',exact:true}).click();
                await first.getByRole('dialog',{name:'결과 일괄 공개',exact:true}).waitFor();
                assert.equal(await first.getByRole('navigation',{name:'평가 단계'}).locator('[aria-current="step"]').textContent(),'보고서');
                await first.getByRole('dialog',{name:'결과 일괄 공개',exact:true}).getByRole('button',{name:'취소',exact:true}).click();
            }
            assert.equal(await first.getByRole('combobox',{name:/^배포본/}).inputValue(),'2');
            assert.ok(!new URL(first.url()).searchParams.has('essay_width'));
        }
        const beforeRefresh=reads.length;
        await first.getByRole('button',{name:'김 · 문답 원문'}).waitFor();
        await Promise.all([
            first.waitForResponse(res=>new URL(res.url()).pathname.endsWith('/targets/2/submissions') && res.ok()),
            first.getByRole('button',{name:'새로고침',exact:true}).click()
        ]);
        await first.getByRole('button',{name:'김 · 문답 원문'}).waitFor();
        assert.ok(reads.slice(beforeRefresh).some(([,url])=>url.endsWith('/detail')));
        assert.ok(reads.some(([,url,target])=>url.endsWith('/monitor') && target==='2'));
        assert.ok(reads.every(([method])=>method==='GET'),'Navigation, explicit width and manual refresh never write');
        assert.equal(await first.getByRole('button',{name:'가나 · 문답 원문'}).count(),0);
        assert.equal(new URL(first.url()).searchParams.get('target_id'),'2');
        const nav = first.getByRole('navigation',{name:'평가 단계'});
        assert.equal(await first.locator('nav[data-ojp-teacher-phases="v1"]').count(),1);
        assert.deepEqual(await nav.getByRole('button').allTextContents(),['평가 기준','활동 설계','검토','배포','제출 현황','평가','보고서']);
        assert.equal(await nav.getByRole('button').count(),7);
        for (const width of [1440,390,320]) {
            await first.setViewportSize({width,height:850});
            const tops = await nav.locator('button').evaluateAll(nodes=>nodes.map(n=>Math.round(n.getBoundingClientRect().top)));
            assert.ok(await nav.evaluate(n=>n.previousElementSibling.matches('header,.ojp-addon-workbench') &&
                !n.closest('header,.ojp-addon-workbench') && n.getBoundingClientRect().top>=n.previousElementSibling.getBoundingClientRect().bottom-1));
            assert.equal(new Set(tops).size,1);
            assert.ok(await first.evaluate(()=>document.documentElement.scrollWidth<=innerWidth+1));
        }
        await first.getByRole('link',{name:/평가 목록/}).click();
        await first.getByRole('link',{name:/재응시 · 제출 0명/}).click();
        await first.getByRole('button',{name:'김 · 문답 원문'}).click();
        await first.locator('.ojei-receipt').filter({hasText:'김'}).getByText('별도 배포 답변',{exact:true}).waitFor();
        assert.equal(await first.getByRole('combobox',{name:/^배포본/}).inputValue(),'2');
        assert.equal(await first.getByRole('dialog').count(),0);
        await first.getByRole('combobox',{name:/^배포본/}).selectOption('1');
        await verifyReceiptLayout(first);
        await first.setViewportSize({width:1280,height:850});
        const errors = [];
        for (const page of [first, second]) {
            page.on('pageerror', e => errors.push(e.message));
            page.on('dialog', d => d.accept());
            await page.goto(base + '/teacher?assignment_id=1&step=teacherReport&target_id=1');
            await page.getByText('아직 저장본 없음', {exact:true}).waitFor();
        }
        const btn = (page,name) => page.getByRole('button',{name,exact:true});
        const observation = p => p.getByLabel('관찰한 점',{exact:true});
        const download = p => btn(p,'저장본 내려받기');
        assert.ok(await download(first).isDisabled());
        await btn(first,'활동 근거로 초안 채우기').click();
        await first.getByText('아직 저장본 없음 · 저장하지 않은 변경',{exact:true}).waitFor();
        assert.match(await first.getByLabel('활동 결과와 근거',{exact:true}).inputValue(), /2번 후속 질문: 조건은 어떻게 맞출까\?/);
        await first.getByText('학생별 제출·확정 상태와 문답 원문',{exact:true}).click();
        await first.getByLabel('학생 이름 검색').fill('가나');
        await btn(first,'가나 · 문답 원문').click();
        const source = first.locator('.ojei-original:not([hidden])');
        await source.getByText('같은 시간에 측정해요.',{exact:true}).waitFor();
        const density=await first.locator('[data-ojp-teacher-workspace="compact"]').evaluate(root=>{
            const report=root.querySelector('[data-ojp-teacher-report]'), open=report.querySelector('[aria-expanded=true]'),
                evidence=report.querySelector('textarea'), row=report.querySelector('.ojei-receipt-summary');
            const read=()=>({height:Math.round(report.getBoundingClientRect().height),row:row.offsetHeight,action:open.offsetHeight,
                gap:getComputedStyle(report).gap,radius:getComputedStyle(open).borderRadius,evidence:evidence.value.length});
            root.removeAttribute('data-ojp-density');const before=read();
            root.dataset.ojpDensity='compact';return {before,after:read()};
        });
        console.log('Essay report with expanded transcript:',JSON.stringify(density));
        assert.ok(density.after.height<density.before.height && density.after.evidence>0);
        assert.equal(density.after.evidence,density.before.evidence);assert.equal(density.after.radius,'4px');
        assert.ok(!(await source.innerText()).includes('측정 횟수는 제시하지 않았다.'));
        await btn(first,'확정 평가 근거').click();
        await first.getByRole('dialog').getByText('판단 근거: 측정 횟수는 제시하지 않았다.',{exact:true}).waitFor();
        const evidenceDialog=first.getByRole('dialog');
        assert.equal(await evidenceDialog.evaluate(d=>getComputedStyle(d).borderRadius),'12px');
        const touch=await first.context().newCDPSession(first);
        await touch.send('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:1});
        await first.setViewportSize({width:320,height:844});await first.emulateMedia({colorScheme:'dark'});
        assert.ok(await evidenceDialog.evaluate(d=>{
            const b=d.querySelector('.ojei-dialog-close'),title=d.querySelector('h2,h3'),old=title.textContent;
            title.textContent=old.repeat(12);
            const fits=matchMedia('(pointer: coarse)').matches && b.offsetHeight>=44 && b.clientHeight>=b.scrollHeight-1
                && d.scrollWidth<=d.clientWidth+1 && document.documentElement.scrollWidth<=innerWidth+1;
            title.textContent=old;return fits;
        }),'long title and coarse-pointer dialog action fit at 320px');
        await touch.send('Emulation.setTouchEmulationEnabled',{enabled:false});await touch.detach();
        await first.setViewportSize({width:1280,height:850});await first.emulateMedia({colorScheme:'light'});
        await first.keyboard.press('Escape');
        await observation(first).fill('공개하지 않을 관찰');
        await first.getByLabel('다음 수업에서 보완할 점').fill('반복 측정');
        await btn(first,'보고서 저장').click();
        await first.getByText(/^저장본 1 ·/).waitFor();
        await observation(second).fill('다른 창의 수정');
        await btn(second,'보고서 저장').click();
        await second.getByText(/다른 창에서 먼저 저장했습니다/).waitFor();
        assert.equal(await observation(second).inputValue(),'다른 창의 수정');
        await btn(second,'저장본 다시 열기').click();
        await second.getByText(/^저장본 1 ·/).waitFor();
        assert.equal(await observation(second).inputValue(),'공개하지 않을 관찰');
        await observation(first).fill('미저장 문구');
        const waiting = first.waitForEvent('download');
        await download(first).click();
        const file = await waiting;
        const contents = await fs.readFile(await file.path(),'utf8');
        assert.match(file.suggestedFilename(), /배포1_v1\.txt$/);
        assert.ok(contents.includes('공개하지 않을 관찰') && !contents.includes('미저장 문구'));
        await second.setViewportSize({width:390,height:844}); await second.emulateMedia({colorScheme:'dark'});
        await second.getByRole('combobox',{name:/^배포본/}).selectOption('2');
        await second.getByText('아직 저장본 없음',{exact:true}).waitFor();
        assert.equal(await observation(second).inputValue(),'');
        assert.ok(await download(second).isDisabled());
        assert.ok(await second.evaluate(() => document.documentElement.scrollWidth <= innerWidth));
        await second.getByRole('navigation',{name:'평가 단계'}).getByRole('button',{name:'제출 현황'}).click();
        await second.getByLabel('제출 여부',{exact:true}).waitFor();
        await btn(second,'김 · 문답 원문').click();
        await second.locator('.ojei-receipt').getByText('별도 배포 답변',{exact:true}).waitFor();
        await second.getByRole('combobox',{name:/^배포본/}).selectOption('1');
        await second.getByLabel('학생 이름 검색').fill('가나');
        await btn(second,'가나 · 문답 원문').click();
        await second.locator('.ojei-receipt').getByText('조건은 어떻게 맞출까?',{exact:true}).waitFor();
        assert.ok(!(await second.locator('.ojei-content').innerText()).includes('확정 0점'));
        await btn(second,'가나 · 문답 원문').click();
        await second.getByRole('navigation',{name:'평가 단계'}).getByRole('button',{name:'보고서'}).click();
        await second.locator('[data-legacy-report] > summary').click();
        await btn(second,'배포 보고서').click();
        await second.getByText('평가 옵션',{exact:true}).click();await btn(second,'설정').click();
        const dialog = second.getByRole('dialog');
        await dialog.getByLabel('학생 첫 답변').uncheck();
        await dialog.getByLabel('초안 작성 방향').selectOption('sequence');
        await btn(dialog,'저장').click();
        await dialog.waitFor({state:'hidden'});
        await btn(second,'학생별 보고서로').click();
        await second.locator('[data-legacy-report] > summary').click();
        const noteSection = second.locator('.ojei-report-section').filter({has: second.getByRole('heading',{name:'특기사항',exact:true})});
        const sentence = noteSection.getByRole('textbox',{name:'특기사항',exact:true});
        assert.ok((await sentence.inputValue()).includes('같은 시간에 측정해요.'));
        assert.ok(!(await sentence.inputValue()).includes('그늘에 온도계'));
        assert.ok(!(await noteSection.innerText()).includes('조건은 어떻게 맞출까?'));
        await sentence.fill('비교 조건을 정해 답함.');
        await btn(noteSection,'저장').click();
        await second.locator('.ojei-notice').getByText(/특기사항을 저장했습니다/).waitFor();
        assert.ok(await btn(noteSection,'배포 보고서에 포함').isDisabled());
        await btn(noteSection,'특기사항 승인').click();
        await second.locator('.ojei-notice').getByText(/특기사항을 승인했습니다/).waitFor();
        await btn(noteSection,'배포 보고서에 포함').click();
        await second.locator('.ojei-notice').getByText(/특기사항을 배포 보고서에 포함했습니다/).waitFor();
        assert.ok(await noteSection.evaluate(el => el.scrollWidth <= el.clientWidth + 1));
        await btn(second,'배포 보고서').click();
        await second.getByText('교사 보고서에 포함할 특기사항',{exact:true}).waitFor();
        await btn(second,'보고서 저장').click();
        await second.getByText(/^저장본 2 ·/).waitFor();
        const savedFile = second.waitForEvent('download');
        await download(second).click();
        const actual = await fs.readFile(await (await savedFile).path(),'utf8');
        assert.ok(actual.includes('학생별 특기사항 · 가나\n비교 조건을 정해 답함.'));
        await second.reload();
        await btn(second,'학생별 보고서로').click();
        await second.locator('[data-legacy-report] > summary').click();
        await btn(noteSection,'배포 보고서 포함 해제').waitFor();
        assert.equal(await sentence.inputValue(),'비교 조건을 정해 답함.');
        await btn(noteSection,'배포 보고서 포함 해제').click();
        await second.locator('.ojei-notice').getByText(/특기사항을 배포 보고서에서 뺐습니다/).waitFor();
        await btn(second,'배포 보고서').click();
        const revokedFile = second.waitForEvent('download');
        await download(second).click();
        assert.ok(!(await fs.readFile(await (await revokedFile).path(),'utf8')).includes('비교 조건을 정해 답함.'));
        assert.deepEqual(errors,[]);
        console.log('PASS real PHP/SQLite report UI: scope, CAS, saved TXT, individual note settings, approval, inclusion and withdrawal on mobile');
    } finally {
        if (browser) await browser.close();
        db.stdin.end(); server.kill(); db.kill();
    }
}
run().catch(e => {console.error(e); process.exitCode = 1;});
