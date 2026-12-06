// 특기사항 일괄 승인 (D-016 follow-up): real PHP/SQLite REST callbacks behind the teacher report step.
// 가나 has a teacher-saved draft, 다라 only the automatic draft (tests/report.php --browser --bulk-notes).
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {createInterface} = require('node:readline');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const shots = process.env.OJEI_SHOTS || '';

async function run() {
    const server = spawn(process.execPath, [path.join(__dirname, 'workflow-browser-server.cjs')], {
        env: {...process.env, OJEI_PORT: '0'}, stdio: ['ignore', 'pipe', 'inherit'], windowsHide: true,
    });
    const db = spawn(process.env.PHP_BINARY || 'php', ['-d', 'extension=pdo_sqlite', path.join(__dirname, 'report.php'), '--browser', '--bulk-notes'],
        {stdio: ['pipe', 'pipe', 'inherit'], windowsHide: true});
    const requests = [];
    createInterface({input: db.stdout}).on('line', line => requests.shift()(JSON.parse(line)));
    let browser;
    try {
        const base = await new Promise((resolve, reject) => {
            server.once('error', reject);
            server.stdout.once('data', chunk => resolve(String(chunk).match(/http:\/\/localhost:\d+/)[0]));
        });
        browser = await chromium.launch({executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH});
        const context = await browser.newContext({viewport: {width: 1366, height: 900}, colorScheme: 'light'});
        context.setDefaultTimeout(Number(process.env.OJEI_BROWSER_TIMEOUT_MS) || 8000);
        const writes = [];
        await context.route('**/api/**', async route => {
            const req = route.request(), url = new URL(req.url());
            const m = url.pathname.match(/^\/api\/assignments\/(\d+)\/(?:targets\/(\d+)\/)?(.+)$/);
            if (!m && url.pathname !== '/api/assignments') return route.abort();
            if (req.method() !== 'GET') writes.push(m?.[3]);
            const result = await new Promise(resolve => {
                requests.push(resolve);
                db.stdin.write(JSON.stringify({method: req.method(), action: m?.[3] || 'listing', url: {id: +(m?.[1] || 0), target: +(m?.[2] || 0)},
                    query: Object.fromEntries(url.searchParams), body: req.postDataJSON() || {}}) + '\n');
            });
            await route.fulfill({status: result.status, json: result.body});
        });
        const page = await context.newPage();
        const errors = [];
        page.on('pageerror', e => errors.push(e.message));
        page.on('dialog', () => errors.push('window.confirm used'));
        const note = async student => page.evaluate(async s => (await fetch('/api/assignments/1/targets/1/notes/' + s)).json(), student);
        const monitor = async () => page.evaluate(async () => {
            const data = await (await fetch('/api/assignments/1/monitor?target=1')).json();
            return data.students.map(({studentId, aiTotal, teacherTotal, scoreApproved, feedbackApproved, publishedFeedback, release}) =>
                ({studentId, aiTotal, teacherTotal, scoreApproved, feedbackApproved, publishedFeedback, release}));
        });
        const bar = page.getByRole('toolbar', {name: '일괄 처리'});
        const bulk = bar.getByRole('button', {name: '특기사항 일괄 승인'});

        await page.goto(base + '/teacher?assignment_id=1&step=report&target_id=1');
        await page.locator('[data-legacy-report] > summary').click();
        await page.getByRole('heading', {name: '보고서', exact: true}).waitFor();
        // The retake belongs to another deployment; only current latest-attempt learners appear here.
        try { await bar.getByText('선택 0명 / 전체 3명').waitFor(); }
        catch (error) { throw new Error(error.message + '\nReport state: ' + await page.locator('.ojei-content').innerText()); }
        const gradesBefore = JSON.stringify(await monitor());

        // Cancelling the addon's own <dialog> sends nothing.
        await bulk.click();
        const ask = page.getByRole('dialog', {name: '특기사항 일괄 승인을 할까요?'});
        await ask.getByText('대상 1명, 건너뜀 1명(교사 저장 전 초안 1명).').waitFor();
        await ask.getByRole('button', {name: '취소'}).click();
        await ask.waitFor({state: 'hidden'});
        assert.deepEqual(writes, [], 'cancel sends no request');
        assert.equal((await note(2)).approved, false);

        await bulk.click();
        await ask.getByRole('button', {name: '특기사항 일괄 승인'}).click();
        const results = page.getByRole('dialog', {name: '특기사항 일괄 승인 결과'});
        await results.getByText('가나 · 완료', {exact: true}).waitFor();
        await results.getByText('완료 1명 · 건너뜀 0명 · 실패 0명').waitFor();
        await results.getByRole('button', {name: '닫기'}).last().click();
        assert.deepEqual(writes, ['notes/approve']);
        const kim = await note(2), da = await note(3);
        assert.ok(kim.approved && !kim.included && kim.text === '측정 조건을 같게 맞추어 비교함.', 'teacher-saved draft approved, not included');
        assert.ok(!da.approved && da.bulkSkip === '교사 저장 전 초안', 'automatic draft stays unapproved');
        assert.equal(JSON.stringify(await monitor()), gradesBefore, 'scores, feedback and publication unchanged');
        await page.locator('.ojei-grade-row').filter({has: page.getByRole('checkbox', {name: '가나 선택'})}).getByText('특기사항 승인', {exact: true}).waitFor();

        // Checked students only: 다라's automatic draft is reported as skipped, nothing is sent.
        await page.getByRole('checkbox', {name: '다라 선택'}).check();
        await bar.getByText('선택 1명 / 전체 3명').waitFor();
        await bulk.click();
        await page.locator('.ojei-notice').getByText(/특기사항 일괄 승인 대상이 없습니다\. 건너뜀 1명\(교사 저장 전 초안 1명\)/).waitFor();
        assert.deepEqual(writes, ['notes/approve']);

        const layout = async () => page.evaluate(() => {
            const bar = document.querySelector('.ojp-bulk-approve'), button = bar.querySelector('button'), heading = document.querySelector('.ojei-section-head h3');
            const r = n => n.getBoundingClientRect();
            return {overflow: document.documentElement.scrollWidth - innerWidth, barRight: r(bar).right - innerWidth, wrap: getComputedStyle(bar).flexWrap,
                buttonFits: button.scrollWidth <= button.clientWidth + 1, headingWidth: r(heading).width, headingLines: Math.round(r(heading).height / parseFloat(getComputedStyle(heading).lineHeight || '24'))};
        });
        const wide = await layout();
        assert.ok(wide.overflow <= 0 && wide.barRight <= 0 && wide.wrap === 'wrap' && wide.buttonFits, '1366 light bar fits: ' + JSON.stringify(wide));
        if (shots) await page.screenshot({path: path.join(shots, 'note-bulk-1366-light.png'), fullPage: true});
        await page.setViewportSize({width: 390, height: 844});
        await page.emulateMedia({colorScheme: 'dark'});
        await page.goto(base + '/teacher?ojp=1&assignment_id=1&step=report&target_id=1');
        await page.locator('[data-legacy-report] > summary').click();
        await bulk.waitFor();
        const narrow = await layout();
        assert.ok(narrow.overflow <= 0 && narrow.barRight <= 0 && narrow.buttonFits && narrow.headingWidth > 0 && narrow.headingLines <= 2, '390 dark bar fits: ' + JSON.stringify(narrow));
        if (shots) await page.screenshot({path: path.join(shots, 'note-bulk-390-dark.png'), fullPage: true});
        // With the platform sheet (OJP.confirm): nothing left to approve, so the notice reports the skipped students.
        await bulk.click();
        await page.locator('.ojei-notice').getByText(/특기사항 일괄 승인 대상이 없습니다\. 건너뜀 2명\(이미 승인됨 1명, 교사 저장 전 초안 1명\)/).waitFor();
        assert.deepEqual(writes, ['notes/approve']);
        assert.deepEqual(errors, []);
        console.log('PASS 특기사항 일괄 승인: cancel sends nothing, saved draft only, other approvals untouched, checked selection, 1366 light / 390 dark', JSON.stringify({wide, narrow}));
    } finally {
        if (browser) await browser.close();
        db.stdin.end(); server.kill(); db.kill();
    }
}
run().catch(e => { console.error(e); process.exitCode = 1; });
