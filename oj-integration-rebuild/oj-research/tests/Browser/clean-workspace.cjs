/* Real PHP route renders + product assets. Synthetic repository/identity, no external AI or live WP. */
const fs = require('node:fs');
const path = require('node:path');
const http = require('node:http');
const crypto = require('node:crypto');
const assert = require('node:assert/strict');
const { pathToFileURL } = require('node:url');

(async () => {
  const product = path.resolve(__dirname, '../..');
  const workspace = path.resolve(product, '../..');
  const directory = path.resolve(process.env.OJ_RESEARCH_CLEAN_OUTPUT || path.join(workspace, '_notes/verification/clean-workspace-rebuild-20261204/documents/research-render'));
  const out = path.resolve(process.env.OJ_RESEARCH_BROWSER_OUTPUT || path.join(directory, '../research-browser'));
  const modulePath = process.env.OJ_RESEARCH_PLAYWRIGHT || process.env.OJAI_PLAYWRIGHT_MODULE;
  if (!modulePath) throw new Error('Set OJ_RESEARCH_PLAYWRIGHT to the existing Playwright module');
  const { chromium } = await import(pathToFileURL(modulePath).href);
  const routes = JSON.parse(fs.readFileSync(path.join(directory, 'routes.json'), 'utf8'));
  fs.mkdirSync(out, { recursive: true });
  const result = { scope: 'Actual PHP route renders with synthetic identities/repository; no live WP, external AI or operating-site acceptance', checks: [], renders: [], failures: [], assets: {} };
  for (const name of ['ui.css', 'ui.js', 'research.css', 'research.js']) result.assets[name] = crypto.createHash('sha256').update(fs.readFileSync(path.join(directory, name))).digest('hex');
  let browser;
  const server = http.createServer((req, res) => {
    const url = new URL(req.url, 'http://fixture');
    const requested = path.basename(decodeURIComponent(url.pathname));
    const file = path.join(directory, requested);
    if (!fs.existsSync(file) || !fs.statSync(file).isFile()) { res.writeHead(404); res.end('Not a fixture route'); return; }
    res.setHeader('Content-Type', file.endsWith('.js') ? 'text/javascript' : file.endsWith('.css') ? 'text/css' : 'text/html; charset=utf-8');
    res.end(fs.readFileSync(file));
  });
  try {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve));
    const base = `http://127.0.0.1:${server.address().port}`;
    browser = await chromium.launch({ headless: true, executablePath: process.env.OJAI_BROWSER_EXECUTABLE || 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
    const context = await browser.newContext({ viewport: { width: 1440, height: 1000 } });
    const page = await context.newPage();
    page.on('pageerror', error => result.failures.push({ kind: 'pageerror', message: error.message }));
    const check = (name, condition, evidence) => { result.checks.push({ name, passed: !!condition, evidence }); assert.ok(condition, name); };
    for (const theme of ['light', 'dark']) {
      await page.emulateMedia({ colorScheme: theme });
      for (const width of [1440, 1024, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 1000 });
        for (const name of Object.keys(routes)) {
          await page.goto(`${base}/${name}.html`);
          const geometry = await page.evaluate(() => ({ scroll: document.documentElement.scrollWidth, width: innerWidth, headings: document.querySelectorAll('h1').length, missingLabels: Array.from(document.querySelectorAll('input:not([type=hidden]),select,textarea')).filter(el => !el.labels?.length && !el.getAttribute('aria-label') && !el.getAttribute('aria-labelledby')).map(el => el.name) }));
          result.renders.push({ name, theme, width, ...geometry });
          check(`body fits: ${name}/${theme}/${width}`, geometry.scroll <= width + 1, geometry);
          check(`controls named: ${name}/${theme}/${width}`, geometry.missingLabels.length === 0, geometry.missingLabels);
          if (theme === 'light' && [1440, 390].includes(width) && ['classroom-settings', 'classroom-running', 'document-report', 'independent-rating', 'independent-answer'].includes(name)) await page.screenshot({ path: path.join(out, `${name}-${width}.png`), fullPage: true });
        }
      }
    }
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.goto(`${base}/classroom-settings.html`);
    const form = page.locator('#ojr-settings');
    const before = await form.locator('[name=title]').inputValue();
    await form.locator('[name=title]').fill(`${before} 수정`);
    check('shared guard detects actual value change', await form.evaluate(el => OJP.formGuard.watch(el).isDirty()));
    await form.locator('[name=title]').fill(before);
    check('reverting value clears dirty state', await form.evaluate(el => !OJP.formGuard.watch(el).isDirty()));
    await page.goto(`${base}/independent-rating.html`);
    const first = page.locator('[data-rating-case="0"]');
    const second = page.locator('[data-rating-case="1"]');
    await first.locator('input[name=understanding]').fill('0');
    check('zero is a valid explicit criterion value', await first.locator('input[name=understanding]').evaluate(el => el.value === '0' && el.validity.valid));
    check('remaining blank criteria are ungraded', await first.locator('form').evaluate(el => !el.checkValidity()));
    await page.locator('[data-rating-open="1"]').click();
    const modal = page.getByRole('alertdialog');
    check('unsaved case switch asks before moving', await modal.isVisible() && await first.isVisible());
    await modal.getByRole('button', { name: '계속 채점', exact: true }).click();
    check('cancel keeps the current numeric draft', await first.isVisible() && await first.locator('[name=understanding]').inputValue() === '0');
    await page.locator('[data-rating-open="1"]').click();
    await page.getByRole('alertdialog').getByRole('button', { name: '임시 보관하고 이동', exact: true }).click();
    check('confirmed switch opens other blinded answer', await second.isVisible());
    check('other answer does not inherit the first score', await second.locator('[name=understanding]').inputValue() === '');
    await page.locator('[data-rating-open="0"]').click();
    check('return preserves zero without coercing blank', await first.locator('[name=understanding]').inputValue() === '0' && await first.locator('[name=design]').inputValue() === '');
    page.once('dialog', dialog => dialog.accept());
    await page.reload();
    check('same actor/study/blind/rubric browser draft restores after reload', await page.locator('[data-rating-case="0"] [name=understanding]').inputValue() === '0');
    check('all requests used the actual four-criterion native form', await first.locator('input[type=number]').count() === 4);
    await page.locator('[data-rating-roster-toggle]').click();
    check('collapsing roster preserves the current answer and zero draft', await page.locator('#research-rating-roster').isHidden() && await first.isVisible() && await first.locator('[name=understanding]').inputValue() === '0');
    await page.locator('[data-rating-roster-toggle]').click();
    check('roster opens again without recreating the form', await page.locator('#research-rating-roster').isVisible() && await first.locator('[name=understanding]').inputValue() === '0');
    await context.close();
    const extraContext = await browser.newContext({ viewport: { width: 390, height: 900 }, hasTouch: true, isMobile: true });
    const extra = await extraContext.newPage();
    extra.on('pageerror', error => result.failures.push({ kind: 'pageerror', message: error.message }));
    for (const theme of ['light', 'dark']) {
      await extra.emulateMedia({ colorScheme: theme });
      for (const width of [390, 320]) {
        await extra.setViewportSize({ width, height: 900 });
        for (const name of ['classroom-settings', 'document-report', 'independent-rating', 'independent-answer']) {
          await extra.goto(`${base}/${name}.html`);
          await extra.evaluate(() => { document.documentElement.style.fontSize = '200%'; });
          const bounds = await extra.evaluate(() => ({ width: innerWidth, scroll: document.documentElement.scrollWidth, coarse: matchMedia('(pointer:coarse)').matches }));
          check(`200% text and actual touch: ${name}/${theme}/${width}`, bounds.coarse && bounds.scroll <= bounds.width + 1, bounds);
        }
      }
    }
    await extra.goto(`${base}/independent-running.html`);
    const missing = extra.getByRole('button', { name: '미응시 사유 기록', exact: true });
    await missing.click();
    check('short missing-reason action opens its real native dialog', await extra.getByRole('dialog', { name: '미응시 사유 기록' }).isVisible());
    check('dialog retains assessment and absence choices', await extra.locator('dialog[open] select[name=assessment] option').count() === 3 && await extra.locator('dialog[open] select[name=reason] option').count() === 4);
    await extra.keyboard.press('Escape');
    check('Escape closes dialog and restores the purpose button focus', await extra.locator('dialog[open]').count() === 0 && await missing.evaluate(el => document.activeElement === el));
    await extraContext.close();
    result.status = result.failures.length ? 'failed' : 'passed';
  } catch (error) {
    result.status = 'failed'; result.failures.push({ kind: 'assertion', message: error.stack }); process.exitCode = 1;
  } finally {
    if (browser) await browser.close();
    await new Promise(resolve => server.close(resolve));
    fs.writeFileSync(path.join(out, 'result.json'), JSON.stringify(result, null, 2) + '\n');
    console.log(`Research browser: ${result.status}; ${result.renders.length} renders, ${result.checks.length} assertions, ${result.failures.length} failures`);
  }
})();
