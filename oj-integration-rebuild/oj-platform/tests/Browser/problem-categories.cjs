const assert = require('node:assert/strict');
const path = require('node:path');
const fs = require('node:fs');
const { execFileSync } = require('node:child_process');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');

const root = path.resolve(__dirname, '../..');
const output = process.env.OJ_CATEGORY_ARTIFACTS;
let checks = 0;
function check(value, message) { assert.ok(value, message); checks++; }
function fixture(screen) {
  const result = execFileSync(process.env.PHP_BINARY || 'php', [path.join(root, 'tests/Unit/problem-categories.php'), `--render=${screen}`], { encoding: 'utf8' });
  const start = result.indexOf('<!doctype html>');
  assert.ok(start >= 0, 'actual category page fixture must render');
  return result.slice(start, result.indexOf('</html>') + 7);
}

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME_PATH });
  try {
    if (output) fs.mkdirSync(output, { recursive: true });
    for (const screen of ['categories', 'new', 'edit']) {
      const html = fixture(screen);
      for (const [name, width, height] of [['desktop', 1280, 900], ['mobile', 390, 844]]) {
        for (const scheme of ['light', 'dark']) {
          const page = await browser.newPage({ viewport: { width, height } });
          await page.setContent(html);
          await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
          check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), `${screen}/${name}/${scheme}: page has no horizontal overflow`);
          if (screen === 'categories') {
            await page.getByRole('heading', { name: '카테고리', exact: true }).waitFor();
            check(await page.getByRole('heading', { name: '카테고리 추가' }).isVisible(), `${name}: add form is discoverable`);
            const label = page.locator('input[name="category_label"][form="ojp-category-1100"]');
            await label.fill('새 출력 카테고리');
            check(await label.inputValue() === '새 출력 카테고리', `${name}: category label is editable`);
            check(await label.evaluate(element => element.form.id === 'ojp-category-1100'), `${name}: edited label belongs to the matching row form`);
            const ranges = page.locator('input[name="category_starts"][form="ojp-category-1100"]');
            check(await ranges.inputValue() === '1100, 1200', `${name}: saved range bundle can be edited`);
            check(await ranges.evaluate(element => element.form.elements.category_start.value === '1100'), `${name}: range edits keep the stable category key`);
            check(await page.getByText('1100~1299', { exact: true }).isVisible(), `${name}: combined range is visible`);
            await page.locator('input[name="category_starts"]:not([form])').fill('4100, 4200');
            check(await page.locator('input[name="category_starts"]:not([form])').inputValue() === '4100, 4200', `${name}: multiple starts can be entered in the create form`);
            check(await page.locator('select[name="category_parent"] option').count() === 3, `${name}: only roots are parent options`);
            await page.locator('select[name="category_parent"]').selectOption('1000');
            check(await page.locator('select[name="category_parent"]').inputValue() === '1000', `${name}: parent can be selected`);
            check(await page.locator('button[form="ojp-category-1100"][value="save"]').evaluate(element => element.form.elements.category_start.value === '1100'), `${name}: row save cannot target another category`);
            check(await page.locator('.ojp-table-wrap').evaluate(element => element.scrollWidth <= element.clientWidth + 1), `${name}: number ranges and row actions need no horizontal scrolling`);
          } else if (screen === 'new') {
            const select = page.locator('select[name="problem_category_start"]');
            await select.selectOption('1100');
            check(await select.inputValue() === '1100', `${name}: author can choose a child range`);
            check(await select.locator('option:checked').innerText().then(text => text.includes('1100~1299')), `${name}: problem form shows the merged allocation range`);
            check(await select.evaluate(element => element.form.querySelector('input[name="action"]').value === 'oj_problem_save'), `${name}: category is included in the problem form`);
            check(await page.getByText('저장 시 자동 배정', { exact: true }).isVisible(), `${name}: no stale global number is presented as allocated`);
          } else {
            check(await page.getByText('기초 / 기초 출력', { exact: true }).isVisible(), `${name}: existing category path is shown`);
            check(await page.locator('select[name="problem_category_start"]').count() === 0, `${name}: ordinary editing cannot silently renumber a problem`);
          }
          if (output) await page.screenshot({ path: path.join(output, `categories-${screen}-${name}-${scheme}.png`), fullPage: true });
          await page.close();
        }
      }
    }
    console.log(`Problem category UI: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
