'use strict';
const assert = require('node:assert/strict');
const {spawn} = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || process.env.OJAI_PLAYWRIGHT_MODULE || 'playwright');

(async () => {
    const server = spawn(process.execPath, [path.join(__dirname, 'workflow-browser-server.cjs')], {
        env: {...process.env, OJEI_PORT: '0'}, windowsHide: true, stdio: ['ignore', 'pipe', 'inherit'],
    });
    let browser;
    try {
        const origin = await new Promise((resolve, reject) => {
            server.once('error', reject);
            server.once('exit', code => reject(Error('Fixture exited: ' + code)));
            server.stdout.once('data', data => resolve(String(data).match(/http:\/\/localhost:\d+/)[0]));
        });
        browser = await chromium.launch({headless: true, executablePath: process.env.CHROME_PATH || process.env.OJAI_BROWSER_EXECUTABLE});
        const page = await browser.newPage({viewport: {width: 1366, height: 900}});
        page.setDefaultTimeout(8000);
        const long = '<img src=x onerror="window.leaked=1">\n' + Array.from({length: 350}, (_, i) => '학생 원문 ' + i + ' < 10').join('\n') + '\nLAST ORIGINAL LINE';
        const calls = [];
        let wrong = false;
        let changeSnapshot = false, reportChanged = false;
        await page.route('**/api/assignments/10/report-sheets*', async route => {
            const ids = new URL(route.request().url()).searchParams.get('students')?.split(',').map(Number) || [2, 5, 99];
            await route.fulfill({json: {title: '논술 인쇄 fixture', sheets: ids.map(studentId => ({studentId, name: 'S' + studentId, target: '가반', attempt: 1,
                status: 'graded', total: reportChanged ? 0 : 10, max: 10, items: [], summary: {}, scoreApproved: true, feedbackApproved: false, release: 'saved'}))}});
        });
        await page.route('**/api/assignments/10/monitor*', async route => {
            const query = new URL(route.request().url()).searchParams;
            if (!query.has('attempt')) { await route.continue(); return; }
            const id = Number(query.get('student'));
            calls.push({id, target: query.get('target'), attempt: query.get('attempt')});
            if (changeSnapshot) reportChanged = true;
            await route.fulfill({json: {detail: id === 99 ? null : {studentId: wrong ? 999 : id, attempt: 1,
                messages: [{role: 'assistant', text: 'PRIVATE PROMPT', basis: 'PRIVATE AI'},
                    {role: 'student', text: id === 2 ? long : 'ONLY S5 ORIGINAL', private: 'PRIVATE METADATA'},
                    {role: 'system', text: 'PRIVATE RUBRIC ANSWER'}], reflection: id === 5 ? 'S5 REFLECTION' : null}}});
        });
        await page.goto(origin + '/teacher?ojp=1&assignment_id=10&step=report&target_id=1');
        await page.locator('[data-legacy-report] > summary').click();
        const include = page.getByRole('checkbox', {name: '학생 작성 내용 포함'});
        const print = page.getByRole('toolbar', {name: '일괄 처리'}).getByRole('button', {name: '학생별 보고서 출력'});
        await include.waitFor();
        await page.evaluate(() => { window.printed = []; window.OJP.printReports = sheets => window.printed.push(sheets.map(s => s.outerHTML)); });
        assert.equal(await include.isChecked(), false);
        await print.click();
        await page.waitForFunction(() => window.printed.length === 1);
        assert.equal(calls.length, 0);
        assert.equal(await page.evaluate(() => window.printed[0].length), 3);
        await include.check();
        await print.click();
        await page.waitForFunction(() => window.printed.length === 2);
        assert.deepEqual(calls, [2, 5, 99].map(id => ({id, target: '1', attempt: '1'})));
        const result = await page.evaluate(() => {
            const div = document.createElement('div'); div.innerHTML = window.printed[1].join('');
            return {html: div.innerHTML, names: [...div.querySelectorAll('article')].map(s => s.querySelector('.ojp-report-sheet__student').textContent),
                work: [...div.querySelectorAll('.ojp-report-sheet--student-work')].map(s => [...s.querySelectorAll('pre')].map(p => p.textContent)),
                tags: div.querySelectorAll('script,img').length};
        });
        assert.deepEqual(result.names, ['S2', 'S2', 'S5', 'S5', 'S99', 'S99']);
        assert.equal(result.work[0][0], long);
        assert.deepEqual(result.work[1], ['ONLY S5 ORIGINAL', 'S5 REFLECTION']);
        assert.match(result.work[2][0], /저장된 학생 답변 원문이 없습니다/);
        assert.doesNotMatch(result.html, /PRIVATE PROMPT|PRIVATE AI|PRIVATE RUBRIC ANSWER|PRIVATE METADATA/);
        assert.equal(result.tags, 0);
        await page.getByRole('checkbox', {name: '박지우 선택'}).check();
        await print.click();
        await page.waitForFunction(() => window.printed.length === 3);
        assert.equal(calls.at(-1).id, 5);
        assert.equal(await page.evaluate(() => window.printed[2].join('').includes('LAST ORIGINAL LINE')), false);
        wrong = true;
        await print.click();
        await page.getByText('학생 작성 내용의 대상을 확인하지 못했습니다. 다시 조회해 주세요.', {exact: true}).waitFor();
        assert.equal(await page.evaluate(() => window.printed.length), 3);
        wrong = false;
        await page.evaluate(() => { delete window.OJP.reportStudentWork; });
        await print.click();
        await page.waitForFunction(() => window.printed.length === 4);
        assert.match(await page.evaluate(() => window.printed[3][1]), /S5 REFLECTION/);
        changeSnapshot = true;
        await print.click();
        await page.getByText('보고서의 제출 또는 평가가 바뀌었습니다. 다시 조회한 뒤 출력해 주세요.', {exact: true}).waitFor();
        assert.equal(await page.evaluate(() => window.printed.length), 4, 'Changed report snapshots must not print.');
        await page.setViewportSize({width: 390, height: 844});
        assert.ok(await include.isVisible());
        const css = fs.readFileSync(path.resolve(__dirname, '../../oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'), 'utf8');
        await page.setContent('<style>' + css + '</style><div class="ojp-print-root" data-ojp-print-root>' + result.html + '</div>');
        await page.evaluate(() => document.documentElement.setAttribute('data-ojp-printing', ''));
        await page.emulateMedia({media: 'print'});
        const pdf = await page.pdf({format: 'A4', preferCSSPageSize: true});
        const pages = (pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) || []).length;
        assert.ok(pages > 6, 'Long originals continue onto appendix pages: ' + pages);
        console.log('Essay student work print browser passed: default-off/no extra fetch, student/target/attempt scope, interleaving, selection, mismatch, XSS, missing original, fallback, 390px; PDF ' + pages + ' pages.');
    } finally { if (browser) await browser.close(); server.kill(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
