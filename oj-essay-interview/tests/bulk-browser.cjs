// D-016: separate bulk score / feedback / publication approval and one printed page per student.
// Uses the in-memory fixture (tests/workflow-browser-server.cjs); business rules are verified by tests/store.php.
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const shots = process.env.OJEI_SHOTS || '';

async function test() {
    const server = spawn(process.execPath, [path.join(__dirname, 'workflow-browser-server.cjs')], {
        env: {...process.env, OJEI_PORT: '0'}, windowsHide: true, stdio: ['ignore', 'pipe', 'inherit'],
    });
    let browser;
    try {
        const origin = await new Promise((resolve, reject) => {
            server.once('error', reject);
            server.once('exit', code => reject(new Error('Fixture exited: ' + code)));
            server.stdout.once('data', data => resolve(String(data).match(/http:\/\/localhost:\d+/)[0]));
        });
        browser = await chromium.launch({headless: true, executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH});
        const context = await browser.newContext({viewport: {width: 1366, height: 900}, colorScheme: 'light'});
        // Printing is checked with emulated print media and a PDF, not the browser print dialog.
        await context.addInitScript(() => { window.print = () => { window.__printed = (window.__printed || 0) + 1; }; });
        const page = await context.newPage();
        page.setDefaultTimeout(8000);
        const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        // The fixture does not serve the platform web fonts; any other failed request is an error.
        page.on('response', response => { if (response.status() >= 400 && !response.url().includes('/fonts/')) errors.push(response.status() + ' ' + new URL(response.url()).pathname); });
        const monitor = async () => (await page.evaluate(async () => (await fetch('/api/assignments/10/monitor')).json())).students;
        const row = async id => (await monitor()).find(s => s.studentId === id);
        const status = page.locator('.ojei-notice');
        const sheet = page.locator('.ojp-sheet');
        const bar = page.getByRole('toolbar', {name: '일괄 처리'});

        // Without the platform sheet the confirmation is the addon's own <dialog> (never window.confirm); cancelling changes nothing.
        page.on('dialog', () => errors.push('window.confirm used'));
        await page.goto(origin + '/teacher?assignment_id=10&step=grading&target_id=1');
        await bar.getByRole('button', {name: '점수 일괄 승인'}).click();
        const own = page.getByRole('dialog', {name: '점수 일괄 승인을 할까요?'});
        await own.getByText('대상 1명, 건너뜀 1명(이미 점수 승인됨 1명).').waitFor();
        await own.getByRole('button', {name: '취소'}).click();
        assert.equal((await row(2)).release, 'proposed');
        await page.goto(origin + '/teacher?ojp=1&assignment_id=10&step=grading&target_id=1');
        await bar.getByText(/선택 0명 \/ 전체 3명/).waitFor();
        assert.equal(await bar.getByRole('button', {name: '피드백 일괄 승인'}).count(), 0, 'D-017 feedback actions belong to the report step.');
        const go = name => page.getByRole('navigation', {name: '평가 단계'}).getByRole('button', {name, exact: true}).click();
        // 피드백 일괄 승인 before any score approval: 김하늘 has only an AI proposal, 박지우 is already approved.
        await go('보고서');
        await page.locator('[data-legacy-report] > summary').click();
        await page.getByRole('checkbox', {name: '김하늘 선택'}).check();
        await bar.getByRole('button', {name: '피드백 일괄 승인'}).click();
        await status.getByText(/피드백 일괄 승인 대상이 없습니다.*점수 미승인 1명/).waitFor();

        await go('평가');
        await bar.getByRole('button', {name: '점수 일괄 승인'}).click();
        assert.match(await sheet.innerText(), /대상 1명, 건너뜀 1명\(이미 점수 승인됨 1명\)/);
        await sheet.getByRole('button', {name: '점수 일괄 승인'}).click();
        const results = page.getByRole('dialog', {name: '점수 일괄 승인 결과'});
        await results.getByText('김하늘 · 완료', {exact: true}).waitFor();
        await results.getByRole('button', {name: '닫기'}).last().click();
        let kim = await row(2);
        assert.ok(kim.scoreApproved && !kim.feedbackApproved && kim.release === 'saved', 'score approval neither approves feedback nor publishes');

        await go('보고서');
        await page.locator('[data-legacy-report] > summary').click();
        await page.getByRole('checkbox', {name: '김하늘 선택'}).check();
        await bar.getByText('선택 1명 / 전체 3명').waitFor();
        await bar.getByRole('button', {name: '피드백 일괄 승인'}).click();
        assert.match(await sheet.innerText(), /대상 1명, 건너뜀 0명/);
        await sheet.getByRole('button', {name: '피드백 일괄 승인'}).click();
        await page.getByRole('dialog', {name: '피드백 일괄 승인 결과'}).getByText('김하늘 · 완료', {exact: true}).waitFor();
        await page.keyboard.press('Escape');
        kim = await row(2);
        assert.ok(kim.scoreApproved && kim.feedbackApproved && kim.release === 'saved', 'feedback approval does not publish');

        // Report phase: 결과 일괄 공개 is the primary action, 학생별 보고서 출력 the secondary one.
        await bar.getByRole('button', {name: '학생별 보고서 출력'}).waitFor();
        await bar.getByRole('button', {name: '결과 일괄 공개'}).click();
        const publish = page.getByRole('dialog', {name: '결과 일괄 공개', exact: true});
        assert.match(await publish.innerText(), /대상 2명.*피드백 포함 2명 · 특기사항 포함 0명/s);
        await publish.getByRole('button', {name: '결과 공개', exact: true}).click();
        await page.getByRole('dialog', {name: '결과 일괄 공개 결과'}).getByText('완료 2명 · 건너뜀 0명 · 실패 0명').waitFor();
        await page.evaluate(() => document.querySelector('dialog.ojei-dialog[open]').dispatchEvent(new Event('close')));
        await page.getByRole('dialog', {name: '결과 일괄 공개 결과'}).getByText('완료 2명 · 건너뜀 0명 · 실패 0명').waitFor();
        await page.keyboard.press('Escape');
        assert.equal((await row(2)).release, 'published');

        await bar.getByRole('button', {name: '학생별 보고서 출력'}).click();
        await page.locator('[data-ojp-print-root] .ojp-report-sheet').nth(1).waitFor({state: 'attached'});
        const printed = page.locator('[data-ojp-print-root] .ojp-report-sheet');
        assert.equal(await printed.count(), 2);
        assert.deepEqual(await printed.first().locator('.ojp-report-sheet__section h3').allTextContents(), ['피드백', '잘한 점', '다음에 해볼 것', '종합 의견', '특기사항']);
        assert.match(await printed.first().locator('.ojp-report-sheet__foot').innerText(), /점수 승인 · 피드백 승인 · 공개됨/);
        await page.emulateMedia({media: 'print'});
        const pdf = await page.pdf({format: 'A4'});
        const pages = (pdf.toString('latin1').match(/\/Type\s*\/Page[^s]/g) || []).length;
        assert.equal(pages, 2, 'one printed page per student');
        await page.emulateMedia({media: 'screen'});
        await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));

        // 390 dark: no horizontal overflow and the bulk bar stays reachable.
        await page.setViewportSize({width: 390, height: 844});
        await page.emulateMedia({colorScheme: 'dark'});
        await page.goto(origin + '/teacher?ojp=1&assignment_id=10&step=grading&target_id=1');
        await bar.getByRole('button', {name: '점수 일괄 승인'}).waitFor();
        assert.ok(await page.evaluate(() => document.documentElement.scrollWidth <= window.innerWidth), 'no horizontal scroll at 390');
        assert.ok(await bar.getByRole('button', {name: '점수 일괄 승인'}).isVisible());
        if (shots) await page.screenshot({path: path.join(shots, 'grading-390-dark.png'), fullPage: true});
        await page.setViewportSize({width: 1366, height: 900});
        await page.emulateMedia({colorScheme: 'light'});
        await page.goto(origin + '/teacher?ojp=1&assignment_id=10&step=release&target_id=1');
        await page.locator('[data-legacy-report] > summary').click();
        await bar.getByRole('button', {name: '학생별 보고서 출력'}).waitFor();
        if (shots) await page.screenshot({path: path.join(shots, 'release-1366-light.png'), fullPage: true});

        // Without OJP (platform before 2.15.0): own <dialog> confirmation and a print window with the same classes.
        await page.goto(origin + '/teacher?assignment_id=10&step=release&target_id=1');
        await page.locator('[data-legacy-report] > summary').click();
        await bar.getByRole('button', {name: '학생별 보고서 출력'}).waitFor();
        const [popup] = await Promise.all([context.waitForEvent('page'), bar.getByRole('button', {name: '학생별 보고서 출력'}).click()]);
        await popup.locator('.ojp-report-sheet').nth(1).waitFor({state: 'attached'});
        assert.equal(await popup.locator('.ojp-report-sheet').count(), 2);
        await popup.emulateMedia({media: 'print'});
        const fallbackPages = ((await popup.pdf({format: 'A4'})).toString('latin1').match(/\/Type\s*\/Page[^s]/g) || []).length;
        assert.equal(fallbackPages, 2, 'fallback print window: one page per student');
        await popup.close();
        await bar.getByRole('button', {name: '결과 일괄 공개'}).click();
        assert.ok(await page.getByRole('dialog', {name: '결과 일괄 공개', exact: true}).getByRole('button', {name: '결과 공개', exact: true}).isDisabled(), 'nothing left to publish');
        assert.deepEqual(errors, []);
        console.log('PASS D-016 bulk score / feedback / publication approval, report sheets (OJP and fallback) and 1366 light / 390 dark');
    } finally {
        if (browser) await browser.close();
        server.kill();
    }
}
test().catch(error => { console.error(error); process.exitCode = 1; });
