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
    for (const screen of ['list', 'confirmation', 'result']) {
      const result = execFileSync(process.env.PHP_BINARY || 'php', [path.join(root, 'tests/Unit/quiz-publication.php'), `--render-publish=${screen}`], { encoding: 'utf8' });
      const html = result.slice(result.indexOf('<!doctype html>'), result.indexOf('</html>') + 7);
      for (const width of [1366, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        await page.setContent(html);
        await page.addScriptTag({ path: path.join(root, 'resources/ui/js/oj-ui.js') });
        for (const scheme of ['light', 'dark']) {
          await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
          check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), `${screen}/${width}/${scheme}: no page overflow`);
          if (screen === 'list') {
            check(await page.getByRole('button', { name: '전체 초안 게시 검토' }).isVisible(), 'whole-draft command available without page selection');
            check(await page.getByRole('button', { name: '전체 초안 게시 검토' }).evaluate(element => element.form.querySelector('input[name="intent"]').value === 'preview_all'), 'whole-draft command uses its own review intent');
            await page.getByRole('checkbox', { name: '현재 페이지 전체 선택' }).check();
            check(await page.getByRole('button', { name: '선택 게시 검토' }).isVisible(), 'publication accessible from selection');
            check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), 'selected toolbar fits viewport');
            check(await page.getByRole('button', { name: '선택 게시 검토' }).evaluate(element => element.getBoundingClientRect().height < 60), 'publication button text stays on one line');
            check(await page.getByRole('button', { name: '선택 삭제 검토' }).isVisible(), 'deletion remains accessible');
            check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), 'selected toolbar fits the viewport');
            if (process.env.OJ_QUIZ_PUBLICATION_ARTIFACTS) {
              fs.mkdirSync(process.env.OJ_QUIZ_PUBLICATION_ARTIFACTS, { recursive: true });
              await page.screenshot({ path: path.join(process.env.OJ_QUIZ_PUBLICATION_ARTIFACTS, `list-selected-${width}-${scheme}.png`), fullPage: true });
            }
            await page.evaluate(() => {
              document.querySelectorAll('form[data-ojp-bulk-copy]').forEach(form => form.addEventListener('submit', event => {
                event.preventDefault();
                form.dataset.submitted = JSON.stringify([...new FormData(form).entries()]);
              }));
            });
            await page.getByRole('button', { name: '선택 게시 검토' }).click();
            const entries = JSON.parse(await page.locator('form[data-ojp-bulk-copy]').first().getAttribute('data-submitted'));
            check(entries.some(([name]) => name === 'selected_quizzes[1000]'), 'checked revision state copied to publication form');
            check(entries.filter(([name]) => name.startsWith('selected_quizzes[')).length === 1, 'only selected quizzes copied');
            await page.getByRole('button', { name: '선택 게시 검토' }).click();
            check(await page.locator('form[data-ojp-bulk-copy]').first().locator('[data-ojp-bulk-copy-value]').count() === 1, 'repeated review does not duplicate inputs');
            await page.getByRole('checkbox', { name: '현재 페이지 전체 선택' }).uncheck();
            check(!await page.getByRole('button', { name: '선택 게시 검토' }).isVisible(), 'empty selection hides command');
          } else if (screen === 'confirmation') {
            const confirmation = page.locator('input[name="confirm_publish"]');
            check(await confirmation.evaluate(element => element.required && !element.checked), 'publication confirmation initially unchecked');
            check(!await page.locator('form').evaluate(element => element.checkValidity()), 'unconfirmed form invalid');
            await confirmation.check();
            check(await page.locator('form').evaluate(element => element.checkValidity()), 'confirmed form valid');
            await confirmation.uncheck();
          } else {
            check(await page.getByText('게시 완료 1개 · 변경 없음 0개 · 제외 0개', { exact: true }).isVisible(), 'item outcomes visible');
            check(await page.locator('input[name="confirm_publish"]').count() === 0, 'result cannot resubmit the confirmation');
          }
          if (process.env.OJ_QUIZ_PUBLICATION_ARTIFACTS) {
            fs.mkdirSync(process.env.OJ_QUIZ_PUBLICATION_ARTIFACTS, { recursive: true });
            await page.screenshot({ path: path.join(process.env.OJ_QUIZ_PUBLICATION_ARTIFACTS, `${screen}-${width}-${scheme}.png`), fullPage: true });
          }
        }
        await page.close();
      }
    }
    console.log(`Quiz publication UI: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
