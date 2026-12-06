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
    for (const screen of ['list', 'confirmation']) {
      const result = execFileSync(process.env.PHP_BINARY || 'php', [path.join(root, 'tests/Unit/quiz-deletion.php'), `--render-delete=${screen}`], { encoding: 'utf8' });
      const html = result.slice(result.indexOf('<!doctype html>'), result.indexOf('</html>') + 7);
      for (const width of [1366, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        await page.setContent(html);
        await page.addScriptTag({ path: path.join(root, 'resources/ui/js/oj-ui.js') });
        for (const scheme of ['light', 'dark']) {
          await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
          check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), `${screen}/${width}/${scheme}: no page overflow`);
          if (screen === 'list') {
            const all = page.getByRole('checkbox', { name: '현재 페이지 전체 선택' });
            await all.check();
            check(await page.locator('[data-ojp-select-item]').isChecked(), 'select all selects row');
            check(await page.getByRole('button', { name: '선택 삭제 검토' }).isVisible(), 'bulk command visible');
            check(await page.locator('select[name="mode"]').inputValue() === 'draft', 'safe draft default');
            await page.locator('select[name="mode"]').selectOption('unused');
            await page.locator('select[name="mode"]').selectOption('draft');
            await all.uncheck();
            check(!await page.getByRole('button', { name: '선택 삭제 검토' }).isVisible(), 'empty selection hides command');
          } else {
            check(await page.locator('input[name="confirm_delete"]').evaluate(element => element.required && !element.checked), 'confirmation initially required and unchecked');
            check(!await page.locator('form').evaluate(element => element.checkValidity()), 'unconfirmed form invalid');
            await page.locator('input[name="confirm_delete"]').check();
            check(await page.locator('form').evaluate(element => element.checkValidity()), 'confirmed form valid');
            await page.locator('input[name="confirm_delete"]').uncheck();
          }
          if (process.env.OJ_QUIZ_DELETE_ARTIFACTS) {
            fs.mkdirSync(process.env.OJ_QUIZ_DELETE_ARTIFACTS, { recursive: true });
            await page.screenshot({ path: path.join(process.env.OJ_QUIZ_DELETE_ARTIFACTS, `${screen}-${width}-${scheme}.png`), fullPage: true });
          }
        }
        await page.close();
      }
    }
    console.log(`Quiz deletion UI: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
