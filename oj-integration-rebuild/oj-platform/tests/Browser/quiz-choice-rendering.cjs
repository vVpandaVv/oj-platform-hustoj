const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
let checks = 0;
function check(value, message) { assert.ok(value, message); checks++; }
(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME_PATH });
  try {
    for (const screen of ['attempt', 'result']) {
      const output = execFileSync(process.env.PHP_BINARY || 'php', [path.join(root, 'tests/Unit/quiz-choice-rendering.php'), `--render-choice=${screen}`], { encoding: 'utf8' });
      const html = output.slice(output.indexOf('<!doctype html>'), output.indexOf('</html>') + 7);
      for (const width of [1366, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        await page.setContent(html);
        for (const scheme of ['light', 'dark']) {
          await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
          check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), 'choice content fits page');
          check(await page.getByRole('main').locator('script,[onerror]').count() === 0, 'unsafe markup is removed');
          if (screen === 'attempt') {
            check(await page.locator('.ojp-answer-choice__body strong').count() === 1, 'choice formatting renders as markup');
            check(await page.locator('.ojp-answer-choice__body code').first().innerText() === '<p>literal</p>', 'escaped source stays literal');
            check(await page.getByRole('radio').count() === 3, 'single choice inputs remain available');
            await page.getByRole('radio').last().check();
            check(await page.getByRole('radio').last().isChecked(), 'formatted choice remains selectable');
          } else {
            check(await page.getByRole('main').locator('dd strong').count() === 2, 'selected and correct answers retain formatting');
            check((await page.getByRole('main').innerText()).includes('10 / 10'), 'grading result is preserved');
          }
          if (process.env.OJ_QUIZ_CHOICE_ARTIFACTS) {
            fs.mkdirSync(process.env.OJ_QUIZ_CHOICE_ARTIFACTS, { recursive: true });
            await page.screenshot({ path: path.join(process.env.OJ_QUIZ_CHOICE_ARTIFACTS, `${screen}-${width}-${scheme}.png`), fullPage: true });
          }
        }
        await page.close();
      }
    }
    console.log(`Quiz choice UI: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
