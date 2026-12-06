'use strict';
// D-016 (1.12.0-rc.12): separate bulk score / feedback / result approvals and
// per-learner report sheets, on the in-memory fixture (tests/projects-browser-server.cjs).
// 1.12.0-rc.13: 특기사항 일괄 승인 on the report stage of a group assignment (plan,
// cancel without any write, approve, per-learner results, no wrapping of button titles).
// Business rules are covered by tests/projects.php; this checks the screens:
// toolbar names and counts, the confirmation (own <dialog> without OJP), the
// per-learner results, one printed page per learner on both print paths, and
// no overflow or page errors at 1366 light and 390 dark.
// Run: NODE_PATH=<playwright> PLAYWRIGHT_EXECUTABLE_PATH=<chrome> node tests/bulk-report-browser.cjs
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const {once} = require('node:events');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');

const platform = process.env.OJ_PLATFORM_PATH || path.resolve(__dirname, '../../oj-integration-rebuild/oj-platform');
const pdfPages = buffer => (buffer.toString('latin1').match(/\/Type\s*\/Page(?![s\w])/g) || []).length;

(async () => {
    const port = '33476', origin = 'http://127.0.0.1:' + port;
    const server = spawn(process.execPath, [path.join(__dirname, 'projects-browser-server.cjs')], {env: {...process.env, OCL_PROJECTS_PORT: port, OCL_FIXTURE_GROUP_REPORT: '1'}, windowsHide: true, stdio: ['ignore', 'pipe', 'inherit']});
    let browser;
    try {
        await Promise.race([once(server.stdout, 'data'), once(server, 'exit').then(() => { throw Error('Fixture startup failed'); })]);
        browser = await chromium.launch({executablePath: process.env.PLAYWRIGHT_EXECUTABLE_PATH});
        const errors = [], unavailable = [];
        const context = await browser.newContext({viewport: {width: 1366, height: 900}, colorScheme: 'light'});
        context.on('page', p => { p.on('pageerror', e => errors.push(e.message)); p.on('response', r => { if (r.status() === 503 && /\/learners\/\d+\/workflow$/.test(new URL(r.url()).pathname)) unavailable.push(r.url()); else if (r.status() >= 400 && r.url().includes('/api/')) errors.push(r.status() + ' ' + r.url()); }); });
        const page = await context.newPage();
        const base = origin + '/teacher?view=assignment&id=00000000-0000-4000-8000-000000000001';
        const bar = () => page.getByRole('toolbar', {name: '일괄 처리'});
        const dialogFor = text => page.locator('dialog.ocl-confirm').filter({hasText: text});
        const reportUrl = origin + '/teacher?view=assignment&id=00000000-0000-4000-8000-000000000002&stage=report';
        const writes = [];
        async function openNative(p, url) {
            await p.goto(url);
            const stage = new URL(url).searchParams.get('stage');
            if (stage === 'report' || stage === 'publish') {
                await p.getByRole('alert').filter({hasText: '공통 평가 서비스가 없는 격리 시험입니다. 기존 점수·보고서 도구만 검증합니다.'}).waitFor();
                const legacy = p.locator(stage === 'report' ? 'details.ocl-legacy-report' : 'details.ocl-legacy-publication');
                await legacy.locator(':scope > summary').click();
                assert.equal(await legacy.getAttribute('open'), '');
            }
        }
        page.on('request', r => { if (r.method() !== 'GET' && r.url().includes('/api/')) writes.push(r.method() + ' ' + r.url() + ' ' + (r.postData() || '')); });
        // Toolbar buttons keep one line: the bar wraps instead of squeezing a title.
        const wrappedButtons = p => p.evaluate(() => [...document.querySelectorAll('[role=toolbar] button')].filter(b => {
            const range = document.createRange(); range.selectNodeContents(b);
            const lines = new Set([...range.getClientRects()].filter(r => r.width > 0).map(r => Math.round(r.top))).size;
            return b.scrollWidth > b.clientWidth + 1 || lines > 1;
        }).map(b => b.textContent));

        // 특기사항 일괄 승인: saved notes only; cancel writes nothing; other approvals untouched.
        await openNative(page, reportUrl);
        await bar().getByText('전체 3명 · 제출 2명').waitFor();
        assert.deepEqual(await bar().getByRole('button').allTextContents(), ['특기사항 일괄 승인', '결과 일괄 공개', '학생별 보고서 출력']);
        assert.deepEqual(await wrappedButtons(page), [], '1366 report toolbar titles stay on one line');
        await bar().getByRole('button', {name: '특기사항 일괄 승인'}).click();
        const confirmNote = dialogFor('특기사항 일괄 승인 · 대상 1명, 건너뜀 1명');
        await confirmNote.getByText(/건너뜀: 근거나 평가가 바뀌었습니다\. 다시 대조해 저장하세요\. 1명/).waitFor();
        await confirmNote.getByText(/점수·피드백 승인과 결과 공개는 바뀌지 않고/).waitFor();
        await confirmNote.getByRole('button', {name: '취소'}).click();
        await confirmNote.waitFor({state: 'detached'});
        assert.deepEqual(writes, [], 'cancelling makes no write request');
        await bar().getByRole('button', {name: '특기사항 일괄 승인'}).click();
        await dialogFor('대상 1명').getByRole('button', {name: '특기사항 일괄 승인'}).click();
        await page.getByText('성공 1명 · 건너뜀 1명').waitFor();
        await page.getByText('김하늘: 성공').waitFor();
        await page.getByText(/이서준: 건너뜀 — 근거나 평가가 바뀌었습니다/).waitFor();
        assert.equal(writes.length, 1);
        const sent = JSON.parse(writes[0].slice(writes[0].indexOf('{')));
        assert.deepEqual(sent, {action: 'approve_note', submissionIds: [3], notes: {3: {revision: 2, token: 't10'}}, verified: true, projectRevision: 1});
        await page.keyboard.press('Escape');
        const rowsAfter = await page.evaluate(() => fetch('/api/projects/00000000-0000-4000-8000-000000000002/learners').then(r => r.json()));
        assert.deepEqual(rowsAfter.rows.filter(r => r.submissionId).map(r => [r.state, r.feedbackApproved, r.released]), [['graded', false, false], ['graded', false, false]], 'note approval leaves score, feedback and release alone');
        await bar().getByRole('button', {name: '특기사항 일괄 승인'}).click();
        await page.getByText('성공 0명 · 건너뜀 2명').waitFor();
        await page.getByText(/김하늘: 건너뜀 — 이미 승인했습니다\./).waitFor();
        await page.keyboard.press('Escape');
        assert.equal(writes.length, 1, 'nothing to approve makes no write request');
        writes.length = 0;

        await page.goto(base + '&stage=grade');
        await bar().getByText('선택 0명 / 전체 3명').waitFor();
        for (const name of ['점수 일괄 승인', '피드백 일괄 승인']) assert.equal(await bar().getByRole('button', {name}).count(), 1, name);
        assert.equal(await bar().getByRole('button', {name: '결과 일괄 공개'}).count(), 0);

        // Nothing is score-approved yet: feedback approval has no target and makes no request.
        await bar().getByRole('button', {name: '피드백 일괄 승인'}).click();
        await page.getByText('성공 0명 · 건너뜀 2명').waitFor();
        assert.equal(await page.getByText('점수 미승인').count() >= 2, true);
        await page.keyboard.press('Escape');

        // Grade one learner with the feedback left unapproved.
        await page.locator('.ocl-workbench-row').filter({hasText: '김하늘'}).click();
        const form = page.locator('.ocl-grade-form');
        await form.waitFor();
        for (const radio of await form.locator('input[type=radio][value="0"]').all()) await radio.check();
        for (const input of await form.locator('[data-grade-evidence]').all()) await input.fill('원본 제출 코드의 조건문과 반복문을 대조했습니다.');
        await form.locator('.ocl-native-feedback-actions > summary').click();
        await form.getByLabel('피드백', {exact: true}).fill('반복문을 잘 썼어요');
        await form.getByLabel('잘한 점').fill('<b>조건문</b> 활용');
        await form.getByLabel(/^피드백 승인/).uncheck();
        await Promise.all([
            page.waitForEvent('dialog').then(async prompt => {
                assert.equal(prompt.type(), 'confirm');
                assert.match(prompt.message(), /이 점수를 확정할까요/);
                assert.match(prompt.message(), /피드백·특기사항·보고서 승인과 학생 공개는 별도/);
                await prompt.accept();
            }),
            form.getByRole('button', {name: '점수 확정', exact: true}).click(),
        ]);
        await form.getByText('점수 승인 · 피드백 미승인 · 비공개').waitFor();
        await form.getByRole('button', {name: '원본 피드백 저장', exact: true}).click();
        await form.getByText('원본 피드백을 저장했습니다. 공통 문서 승인·학생 공개는 별도입니다.', {exact: true}).waitFor();

        // Publishing: score only for unapproved feedback, said in the confirmation.
        await openNative(page, base + '&stage=publish');
        await bar().getByText('선택 0명 / 전체 3명').waitFor();
        await bar().getByRole('button', {name: '결과 일괄 공개'}).click();
        const confirmRelease = dialogFor('대상 1명, 건너뜀 1명');
        await confirmRelease.getByText(/1명은 피드백이 승인되지 않아 점수만 공개합니다/).waitFor();
        await confirmRelease.getByRole('button', {name: '결과 일괄 공개'}).click();
        await page.getByText('성공 1명 · 건너뜀 1명').waitFor();
        await page.getByText(/피드백 미승인 · 점수만 공개/).waitFor();
        await page.keyboard.press('Escape');

        // Feedback approval: only the score-approved learner, release state unchanged.
        await page.goto(base + '&stage=grade');
        await bar().getByRole('button', {name: '피드백 일괄 승인'}).click();
        const confirmFeedback = dialogFor('대상 1명, 건너뜀 1명');
        await confirmFeedback.getByText(/결과를 다시 공개해야 학생 화면에 반영됩니다/).waitFor();
        assert.equal(await confirmFeedback.getByText(/승인 즉시/).count(), 0, 'approval is not publication');
        await confirmFeedback.getByRole('button', {name: '취소'}).click();
        await bar().getByRole('button', {name: '피드백 일괄 승인'}).click();
        await dialogFor('대상 1명').getByRole('button', {name: '피드백 일괄 승인'}).click();
        await page.getByText('성공 1명 · 건너뜀 1명').waitFor();
        await page.keyboard.press('Escape');

        // Report sheets, fallback print window (no OJP on this page): one page per learner with a record.
        await openNative(page, base + '&stage=publish');
        await bar().getByText('선택 0명 / 전체 3명').waitFor();
        await page.evaluate(() => { window.__opened = []; const open = window.open; window.open = function () { const w = open.apply(window, arguments); if (w) { w.print = () => {}; window.__opened.push(w); } return w; }; });
        const [popup] = await Promise.all([context.waitForEvent('page'), bar().getByRole('button', {name: '학생별 보고서 출력'}).click()]);
        await popup.waitForFunction(() => document.querySelectorAll('article.ojp-report-sheet').length === 2);
        const titles = await popup.locator('.ojp-report-sheet__section h3').allTextContents();
        assert.deepEqual(titles.slice(0, 4), ['피드백', '잘한 점', '다음에 해볼 것', '종합 의견']);
        assert.equal(await popup.locator('.ojp-report-sheet__section p').filter({hasText: '<b>조건문</b> 활용'}).count(), 1, 'text is escaped');
        assert.equal(await popup.locator('b').count(), 0);
        await popup.getByText('점수 승인 · 피드백 승인 · 공개됨').waitFor();
        await popup.getByText('점수 미승인 · 비공개').waitFor();
        await popup.emulateMedia({media: 'print'});
        assert.equal(pdfPages(await popup.pdf({format: 'A4'})), 2, 'fallback print: one page per learner');
        await popup.close();

        // Same sheets through OJP.printReports when the platform provides it; a checked learner only.
        await page.addScriptTag({content: fs.readFileSync(path.join(platform, 'resources/ui/js/oj-ui.js'), 'utf8')});
        await page.evaluate(() => { window.print = () => {}; });
        await bar().getByRole('button', {name: '학생별 보고서 출력'}).click();
        await page.waitForFunction(() => document.querySelectorAll('[data-ojp-print-root] article.ojp-report-sheet').length === 2);
        await page.emulateMedia({media: 'print'});
        const printed=await page.pdf({format:'A4'});
        fs.mkdirSync(path.resolve(__dirname,'../../_notes/verification/clean-workspace-rebuild-20261204/labs/codelab'),{recursive:true});
        fs.writeFileSync(path.resolve(__dirname,'../../_notes/verification/clean-workspace-rebuild-20261204/labs/codelab/native-bulk-report.pdf'),printed);
        assert.equal(pdfPages(printed), 2, 'platform print: one page per learner');
        await page.emulateMedia({media: 'screen'});
        await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
        await page.locator('.ocl-workbench-item').filter({hasText: '이서준'}).locator('input[type=checkbox]').check();
        await bar().getByText('선택 1명 / 전체 3명').waitFor();
        await bar().getByRole('button', {name: '학생별 보고서 출력'}).click();
        await page.waitForFunction(() => document.querySelectorAll('[data-ojp-print-root] article.ojp-report-sheet').length === 1);
        await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));

        // Small dark screen: toolbar wraps, nothing overflows.
        const small = await browser.newContext({viewport: {width: 390, height: 844}, colorScheme: 'dark'});
        small.on('page', p => p.on('pageerror', e => errors.push(e.message)));
        const phone = await small.newPage();
        for (const stage of ['grade', 'publish', 'report']) {
            await openNative(phone, (stage === 'report' ? reportUrl : base + '&stage=' + stage) + '&scheme=dark');
            await phone.getByRole('toolbar', {name: '일괄 처리'}).getByText(/전체 3명/).waitFor();
            const overflow = await phone.evaluate(() => document.documentElement.scrollWidth - window.innerWidth);
            assert.ok(overflow <= 0, stage + ' overflows by ' + overflow);
            const clipped = await phone.evaluate(() => [...document.querySelectorAll('[role=toolbar] button')].filter(b => b.getBoundingClientRect().right > window.innerWidth + 1).length);
            assert.equal(clipped, 0, stage + ' toolbar buttons clipped');
            assert.deepEqual(await wrappedButtons(phone), [], stage + ' toolbar titles stay on one line');
        }
        if (process.env.OCL_SHOTS) {
            await page.goto(base + '&stage=grade'); await bar().waitFor(); await page.screenshot({path: path.join(process.env.OCL_SHOTS, 'grade-1366-light.png'), fullPage: true});
            await openNative(phone, base + '&stage=publish&scheme=dark'); await phone.getByRole('toolbar').waitFor(); await phone.screenshot({path: path.join(process.env.OCL_SHOTS, 'publish-390-dark.png'), fullPage: true});
            await openNative(page, reportUrl); await bar().getByText(/제출 2명/).waitFor(); await page.screenshot({path: path.join(process.env.OCL_SHOTS, 'report-1366-light.png'), fullPage: true});
            await openNative(phone, reportUrl + '&scheme=dark'); await phone.getByRole('toolbar').getByText(/제출 2명/).waitFor(); await phone.screenshot({path: path.join(process.env.OCL_SHOTS, 'report-390-dark.png'), fullPage: true});
        }
        await small.close();
        assert.deepEqual(errors, []);
        assert.ok(unavailable.length >= 5, 'shared-service absence is explicit; native tools remain usable');
        console.log(JSON.stringify({suite: 'bulk-report-browser', passed: true}));
    } finally {
        if (browser) await browser.close();
        server.kill();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
