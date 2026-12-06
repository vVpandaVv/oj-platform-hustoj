const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || process.env.OJAI_PLAYWRIGHT_MODULE || 'playwright');

const root = path.resolve(__dirname, '../..');
const temp = fs.mkdtempSync(path.resolve(root, '../../_notes/tmp/report-feature-'));
const fixtureFile = path.join(temp, 'fixtures.json');
execFileSync(process.env.PHP_BINARY || 'D:/php/php.exe', ['-d', 'extension=pdo_sqlite', path.join(root, 'tests/Integration/assessment-report-work.php'), '--work-fixtures', fixtureFile], { stdio: 'pipe', windowsHide: true });
const fixtures = JSON.parse(fs.readFileSync(fixtureFile, 'utf8'));
const scripts = ['resources/ui/js/oj-ui.js', 'resources/features/assessment-report/report.js'].map(file => fs.readFileSync(path.join(root, file), 'utf8'));
const styles = ['resources/ui/css/oj-ui-system.css', 'resources/features/assessment-report/class-assessment.css'].map(file => fs.readFileSync(path.join(root, file), 'utf8'));

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME_PATH || process.env.OJAI_BROWSER_EXECUTABLE || 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
  try {
    const page = await browser.newPage({ viewport: { width: 1440, height: 1000 } });
    const errors = [];
    page.on('pageerror', error => errors.push(error.message));
    const requests = [];
    let rejectWork = false;
    await page.route('**/*', async route => {
      const url = new URL(route.request().url());
      if (url.pathname === '/class' || url.pathname === '/quiz') {
        const html = url.pathname === '/class' ? fixtures.classHtml : fixtures.quizHtml;
        return route.fulfill({ contentType: 'text/html', body: '<!doctype html><html lang="ko"><head><meta charset="utf-8"></head><body class="ojp-app">' + html.replace(/<script\b[^>]*>[\s\S]*?<\/script>/g, '').replace(/<link\b[^>]*>/g, '') + '</body></html>' });
      }
      if (url.searchParams.get('student_work') !== '1' && url.searchParams.get('assessment') !== 'report-sheets') { return route.abort(); }
      requests.push(url);
      if (rejectWork) { return route.fulfill({ status: 403, contentType: 'application/json', body: '{}' }); }
      if (url.searchParams.get('student_work') === '1') {
        const work = {};
        const snapshots = Object.fromEntries(url.searchParams.get('snapshots').split(',').map(pair => pair.split(':')));
        for (const id of url.searchParams.get('students').split(',')) {
          work[id] = { student: 'CLASS_' + id, activity: '수업 평가', sections: [
            { label: '제출 원문', text: id === '30' ? fixtures.long : '0' },
            { label: '<img src=x onerror=alert(1)>', text: '<script>window.LEAK=1</script>' },
          ] };
        }
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify({ work, snapshots }) });
      }
      if (url.searchParams.get('assessment') === 'report-sheets') {
        const indexes = url.searchParams.get('attempts').split(',').map(id => fixtures.attemptIds.indexOf(Number(id))).filter(i => i >= 0);
        const data = { sheets: indexes.map(i => fixtures.quizOff.sheets[i]) };
        if (url.searchParams.get('include_work') === '1') {
          data.work = indexes.map(i => fixtures.quizOn.work[i]);
          data.snapshots = indexes.map(i => fixtures.quizOn.snapshots[i]);
        }
        return route.fulfill({ contentType: 'application/json', body: JSON.stringify(data) });
      }
      return route.abort();
    });
    async function open(kind) {
      requests.length = 0;
      await page.goto('http://report.test/' + kind);
      for (const content of styles) { await page.addStyleTag({ content }); }
      await page.evaluate(() => { window.print = () => { window.printCalls = (window.printCalls || 0) + 1; }; });
      for (const content of scripts) { await page.addScriptTag({ content }); }
      assert.equal(requests.length, 0, 'No eager originals request');
      const option = page.getByRole('checkbox', { name: '학생 작성 내용 포함', exact: true });
      assert.equal(await option.isChecked(), false);
      return option;
    }
    const printed = () => page.locator('[data-ojp-print-root]');
    const print = async () => { await page.locator('[data-report-print]').click(); await printed().waitFor({ state: 'attached' }); };
    const cleanup = async () => { await page.evaluate(() => window.dispatchEvent(new Event('afterprint'))); assert.equal(await printed().count(), 0); };

    const option = await open('class');
    await print();
    assert.equal(requests.length, 0, 'Default class printing never requests source');
    assert.equal(await printed().locator('.ojp-report-sheet--student-work').count(), 0);
    await cleanup();
    for (const width of [1440, 320]) {
      await page.setViewportSize({ width, height: 1000 });
      const geometry = await option.evaluate(el => {
        const label = el.closest('label').getBoundingClientRect();
        const button = document.querySelector('[data-report-print]').getBoundingClientRect();
        return { overflow: document.documentElement.scrollWidth > innerWidth + 1, overlap: label.left < button.right && label.right > button.left && label.top < button.bottom && label.bottom > button.top };
      });
      assert.equal(geometry.overflow, false, 'Class toolbar fits at ' + width);
      assert.equal(geometry.overlap, false, 'Class checkbox does not overlap print at ' + width);
      if (process.env.OJ_REPORT_ARTIFACTS) {
        fs.mkdirSync(process.env.OJ_REPORT_ARTIFACTS, { recursive: true });
        await page.screenshot({ path: path.join(process.env.OJ_REPORT_ARTIFACTS, 'class-report-work-' + width + '.png') });
      }
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    await option.check();
    await print();
    assert.equal(requests.length, 1);
    const classPrint = await printed().evaluate(root => [...root.children].map(el => ({ appendix: el.classList.contains('ojp-report-sheet--student-work'), text: el.textContent })));
    assert.ok(classPrint.length >= 4);
    for (let i = 0; i < classPrint.length; i += 2) {
      assert.equal(classPrint[i].appendix, false);
      assert.equal(classPrint[i + 1].appendix, true);
    }
    assert.equal(await printed().locator('script,img').count(), 0);
    assert.equal(await printed().locator('.ojp-report-sheet--student-work pre').first().textContent(), fixtures.long);
    assert.ok((await printed().textContent()).includes('0'));
    await page.emulateMedia({ media: 'print' });
    const flow = await printed().locator('.ojp-report-sheet--student-work pre').first().evaluate(el => ({ whiteSpace: getComputedStyle(el).whiteSpace, overflow: getComputedStyle(el).overflow, height: el.getBoundingClientRect().height }));
    assert.equal(flow.whiteSpace, 'pre-wrap');
    assert.equal(flow.overflow, 'visible');
    assert.ok(flow.height > 10000);
    const pdf = await page.pdf({ format: 'A4', printBackground: true });
    assert.ok((pdf.toString('latin1').match(/\/Type\s*\/Page\b/g) || []).length > 4, 'Long original spans multiple appendix pages');
    await cleanup();
    await page.emulateMedia({ media: 'screen' });
    rejectWork = true;
    await page.locator('[data-report-print]').click();
    await page.waitForFunction(() => !document.querySelector('[data-report-print]').disabled);
    assert.equal(await printed().count(), 0, 'Denied original fetch never prints a misleading report');
    rejectWork = false;

    const quizOption = await open('quiz');
    await print();
    assert.equal(requests.length, 1);
    assert.equal(requests[0].searchParams.has('include_work'), false);
    assert.equal(await printed().locator('.ojp-report-sheet--student-work').count(), 0);
    await cleanup();
    requests.length = 0;
    await quizOption.check();
    await print();
    assert.equal(requests[0].searchParams.get('include_work'), '1');
    const quizPrint = await printed().evaluate(root => [...root.children].map(el => el.textContent));
    assert.equal(quizPrint.length, 4);
    const requestedAttempts = requests[0].searchParams.get('attempts').split(',').map(Number);
    for (const [index, id] of requestedAttempts.entries()) {
      const expected = fixtures.quizOn.work[fixtures.attemptIds.indexOf(id)];
      assert.ok(quizPrint[index * 2].includes(expected.student), 'Summary must belong to requested attempt ' + id);
      assert.ok(quizPrint[index * 2 + 1].includes(expected.student), 'Adjacent appendix must belong to requested attempt ' + id);
      for (const section of expected.sections) { assert.ok(quizPrint[index * 2 + 1].includes(section.text), 'Actual answer must stay with attempt ' + id); }
    }
    assert.equal(await printed().locator('script,img').count(), 0);
    assert.doesNotMatch(quizPrint.join(''), /PRIVATE_MODEL|TEACHER_EXPLANATION/);
    await cleanup();
    assert.deepEqual(errors, []);
    console.log('Assessment feature printing: default-off labels, lazy originals, exact/escaped text, per-student appendix order, denial, desktop/mobile controls and multipage flow passed.');
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; }).finally(() => fs.rmSync(temp, { recursive: true, force: true }));
