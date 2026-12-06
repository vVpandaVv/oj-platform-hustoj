const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const output = process.env.OJ_QUIZ_XML_ARTIFACTS;
let checks = 0;
function check(condition, message) { assert.ok(condition, message); checks++; }
function fixture(screen) {
  const html = execFileSync(process.env.PHP_BINARY || 'php', [path.join(root, 'tests/Unit/quiz-xml.php'), `--render=${screen}`], { encoding: 'utf8' });
  const start = html.indexOf('<!doctype html>');
  assert.ok(start >= 0);
  return html.slice(start, html.indexOf('</html>') + 7);
}
(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME_PATH });
  try {
    if (output) fs.mkdirSync(output, { recursive: true });
    for (const screen of ['base', 'preview', 'result']) {
      const html = fixture(screen);
      for (const viewport of [{ width: 1366, height: 900 }, { width: 390, height: 844 }]) {
        const page = await browser.newPage({ viewport });
        await page.setContent(html);
        for (const scheme of ['light', 'dark']) {
          await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
          const label = `${screen}/${viewport.width}/${scheme}`;
          check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), `${label}: no page overflow`);
          check(await page.getByRole('heading', { name: '퀴즈 XML', exact: true }).isVisible(), `${label}: heading visible`);
          check(await page.getByRole('link', { name: '샘플 XML', exact: true }).getAttribute('href') === '/oj-console/quizzes/xml?sample=1', `${label}: sample discoverable`);
          const upload = page.locator('input[name="quiz_xml_file"]');
          await upload.setInputFiles({ name: 'quiz.xml', mimeType: 'application/xml', buffer: fs.readFileSync(path.join(root, 'resources/features/quizzes/sample.xml')) });
          check(await upload.evaluate(element => element.files[0].name === 'quiz.xml'), `${label}: XML can be selected`);
          check(await upload.evaluate(element => element.form.enctype === 'multipart/form-data' && element.form.elements.action.value === 'oj_quiz_xml'), `${label}: upload targets secured action`);
          const overwrite = page.locator('input[name="allow_overwrite"]');
          await overwrite.check();
          check(await overwrite.isChecked(), `${label}: overwrite is explicit`);
          await overwrite.uncheck();
          await page.locator('select[name="source"]').selectOption('published');
          check(await page.locator('select[name="source"]').inputValue() === 'published', `${label}: export version selectable`);
          if (screen === 'preview') {
            const selected = page.locator('input[name="selected_indexes[]"]');
            check(await selected.count() === 1 && await selected.inputValue() === '1', `${label}: original index retained after invalid item`);
            await selected.uncheck();
            check(!await selected.isChecked(), `${label}: selection can be removed`);
            await selected.check();
            check(await page.getByText('잘못된 퀴즈', { exact: true }).isVisible(), `${label}: invalid item identified`);
          }
          if (screen === 'result') {
            check(await page.getByRole('link', { name: '초안 편집', exact: true }).getAttribute('href') === '/oj-console/quizzes/1000/edit', `${label}: edit saved draft`);
          }
          if (viewport.width < 500 && screen !== 'base') {
            const scrollable = page.locator('.ojp-table-wrap').last();
            await scrollable.evaluate(element => element.scrollLeft = element.scrollWidth);
            check(await scrollable.evaluate(element => element.scrollWidth <= element.clientWidth || element.scrollLeft > 0), `${label}: table can scroll independently`);
          }
          if (output) await page.screenshot({ path: path.join(output, `quiz-xml-${screen}-${viewport.width}-${scheme}.png`), fullPage: true });
        }
        await page.close();
      }
    }
    console.log(`Quiz XML UI: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
