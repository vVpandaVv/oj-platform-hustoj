const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');

const root = path.resolve(__dirname, '../..');
const output = process.env.OJ_REPORT_ARTIFACTS;
const js = fs.readFileSync(path.join(root, 'resources/ui/js/oj-ui.js'), 'utf8');
const css = fs.readFileSync(path.join(root, 'resources/ui/css/oj-ui-system.css'), 'utf8');

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME_PATH });
  try {
    const page = await browser.newPage({ viewport: { width: 1280, height: 900 } });
    await page.setContent('<!doctype html><html lang="ko"><head><meta charset="utf-8"></head><body><p>인쇄에서 제외할 화면</p></body></html>');
    await page.addStyleTag({ content: css });
    await page.addScriptTag({ content: js });
    const result = await page.evaluate(() => {
      window.print = () => {};
      const summary = name => {
        const el = document.createElement('article');
        el.className = 'ojp-report-sheet';
        el.textContent = name + ' SUMMARY';
        return el;
      };
      OJP.printReports([summary('STUDENT_A'), summary('STUDENT_B')]);
      const off = document.querySelector('[data-ojp-print-root]').textContent;
      window.dispatchEvent(new Event('afterprint'));
      const text = Array.from({ length: 240 }, (_, i) => 'LINE_' + i + ' 학생이 작성한 긴 답안과 코드입니다.').join('\n');
      const appendix = OJP.reportStudentWork({
        student: 'STUDENT_A', activity: '검증용 활동', sections: [
          { label: '학생 답안', text },
          { label: '<img src=x onerror=alert(1)>', text: '<script>alert(1)</script>\nprint("Hello")' },
          { label: '숫자 응답', text: 0 },
          { label: '참·거짓 응답', text: false },
        ],
      });
      const empty = OJP.reportStudentWork({ student: 'NONE', sections: [] });
      OJP.printReports([summary('STUDENT_A'), appendix, summary('STUDENT_B')]);
      const printed = document.querySelector('[data-ojp-print-root]');
      return {
        off, text, original: appendix.querySelector('pre').textContent,
        malicious: appendix.querySelectorAll('script,img').length,
        zero: [...appendix.querySelectorAll('pre')].at(-2).textContent,
        boolean: [...appendix.querySelectorAll('pre')].at(-1).textContent,
        order: [...printed.children].map(e => e.textContent.slice(0, 50)),
        empty: empty.textContent,
      };
    });
    assert.doesNotMatch(result.off, /LINE_|학생 작성 내용/);
    assert.equal(result.original, result.text);
    assert.equal(result.zero, '0');
    assert.equal(result.boolean, 'false');
    assert.equal(result.malicious, 0);
    assert.match(result.empty, /저장된 학생 작성 내용이 없습니다/);
    assert.match(result.order[0], /STUDENT_A SUMMARY/);
    assert.match(result.order[1], /STUDENT_A/);
    assert.match(result.order[2], /STUDENT_B SUMMARY/);
    await page.emulateMedia({ media: 'print' });
    const geometry = await page.evaluate(() => {
      const sheet = document.querySelector('.ojp-report-sheet--student-work');
      const text = sheet.querySelector('pre');
      return {
        page: getComputedStyle(sheet).breakInside,
        text: getComputedStyle(text).whiteSpace,
        overflow: getComputedStyle(text).overflow,
        rootWidth: document.documentElement.scrollWidth <= innerWidth + 1,
        height: text.getBoundingClientRect().height,
      };
    });
    assert.equal(geometry.page, 'auto');
    assert.equal(geometry.text, 'pre-wrap');
    assert.equal(geometry.overflow, 'visible');
    assert.equal(geometry.rootWidth, true);
    assert.ok(geometry.height > 2400);
    await page.setViewportSize({ width: 390, height: 844 });
    assert.equal(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), true);
    await page.setViewportSize({ width: 1280, height: 900 });
    if (output) {
      fs.mkdirSync(output, { recursive: true });
      await page.pdf({ path: path.join(output, 'student-work-print.pdf'), format: 'A4', printBackground: true });
      await page.screenshot({ path: path.join(output, 'student-work-appendix.png') });
    }
    await page.evaluate(() => window.dispatchEvent(new Event('afterprint')));
    assert.equal(await page.locator('[data-ojp-print-root]').count(), 0);
    console.log('Student-work appendix: opt-in, exact text, escaping, zero answer, student order, unbounded print flow and cleanup passed.');
  } finally {
    await browser.close();
  }
})().catch(error => { console.error(error); process.exitCode = 1; });
