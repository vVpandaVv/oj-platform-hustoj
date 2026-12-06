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
    for (const part of [1, 2]) {
      const result = execFileSync(process.env.PHP_BINARY || 'php', ['-d', 'extension=pdo_sqlite',
        path.join(root, 'tests/Unit/quiz-bulk-publication.php'), part === 1 ? '--render-all-publish-first' : '--render-all-publish'], { encoding: 'utf8' });
      const html = result.slice(result.indexOf('<!doctype html>'), result.indexOf('</html>') + 7);
      for (const width of [1366, 390]) {
        const page = await browser.newPage({ viewport: { width, height: 900 } });
        await page.setContent(html);
        for (const scheme of ['light', 'dark']) {
          await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
          check(await page.getByText(`확인 목록 ${part} / 2페이지`, { exact: true }).isVisible(), 'Preview page visible');
          check(await page.locator('tbody tr').count() === (part === 1 ? 100 : 17), 'Only preview rows paginated');
          const confirm = page.locator('form').filter({ has: page.locator('input[name="intent"][value="enqueue_all"]') });
          check(await confirm.getByText('게시 예정 115개 전체를 게시하는 것을 확인했습니다.', { exact: true }).count() === 1, 'All drafts selected across pages');
          check(await page.locator('html').evaluate(element => element.scrollWidth <= innerWidth + 1), 'No document overflow');
          check(await confirm.locator('input[name^="selected_quizzes"]').count() === 0, 'No oversized hidden selection array');
          check(await confirm.locator('input[type="hidden"]').count() < 8, 'Constant-size publication form');
          check(await confirm.getByRole('button', { name: '전체 초안 게시 시작' }).evaluate(element => element.getBoundingClientRect().bottom < innerHeight), 'Publication command available in first viewport');
          check(!await confirm.evaluate(element => element.checkValidity()), 'Explicit confirmation required');
          await confirm.getByRole('checkbox').check();
          check(await confirm.evaluate(element => element.checkValidity()), 'Confirmation accepted');
          await confirm.evaluate(form => form.addEventListener('submit', event => {
            event.preventDefault(); form.dataset.submitted = JSON.stringify([...new FormData(form).entries()]);
          }, { once: true }));
          await confirm.getByRole('button', { name: '전체 초안 게시 시작' }).click();
          const entries = JSON.parse(await confirm.getAttribute('data-submitted'));
          check(entries.some(([key, value]) => key === 'intent' && value === 'enqueue_all'), 'Bulk intent submitted');
          check(entries.some(([key, value]) => key === 'publication_reference' && value.startsWith('draft:v1:')), 'Server-held snapshot reference submitted');
          await confirm.getByRole('checkbox').uncheck();
          if (process.env.OJ_QUIZ_ALL_ARTIFACTS) {
            fs.mkdirSync(process.env.OJ_QUIZ_ALL_ARTIFACTS, { recursive: true });
            await page.getByRole('heading', { level: 1 }).scrollIntoViewIfNeeded();
            await page.evaluate(() => window.scrollTo(0, 0));
            await page.screenshot({ path: path.join(process.env.OJ_QUIZ_ALL_ARTIFACTS, `all-drafts-page-${part}-${width}-${scheme}.png`) });
          }
        }
        await page.close();
      }
    }
    console.log(`Quiz whole-draft publication UI: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
