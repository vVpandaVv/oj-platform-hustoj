/* Real settings renderer + shared CSS. No production server or credentials. */
const { chromium } = require('playwright');
const path = require('node:path');
const fs = require('node:fs');
const { pathToFileURL } = require('node:url');

(async () => {
  const fixture = path.resolve(process.argv[2]);
  const out = path.resolve(process.argv[3]);
  fs.mkdirSync(out, { recursive: true });
  const browser = await chromium.launch({ executablePath: process.env.CHROME_BINARY, headless: true });
  let checks = 0;
  for (const viewport of [{ width: 1440, height: 1000 }, { width: 390, height: 844 }]) {
    const page = await browser.newPage({ viewport });
    const errors = [];
    page.on('pageerror', e => errors.push(e.message));
    await page.goto(pathToFileURL(fixture).href);
    const section = page.locator('[data-ojp-ai-manager]');
    await section.getByText('서명 설정', { exact: true }).click();
    await section.locator('input[name=manager_origin]').fill('https://ai.example.com');
    await section.locator('summary').filter({ hasText: '자동 등록 업무' }).click();
    if (await section.locator('select').count() !== 0) { throw new Error('Repeated manual mapping dropdowns remain'); }
    const linked = section.locator('input[type=checkbox][name^="task_map["]').first();
    await linked.uncheck();
    if (await linked.isChecked()) { throw new Error('Task disable control failed'); }
    await linked.check();
    if (await section.locator('tbody tr').count() !== 13) { throw new Error('A registered core task is missing from the screen'); }
    checks += 4;
    const result = await section.evaluate(el => {
      const controls = [...el.querySelectorAll('input:not([type=hidden]),select,textarea,button')]
        .filter(e => e.getClientRects().length);
      return { count: controls.length, overflow: document.documentElement.scrollWidth > window.innerWidth + 1,
        outside: controls.filter(e => { const r = e.getBoundingClientRect(); return r.left < -1 || r.right > innerWidth + 1; }).length,
        secret: el.innerHTML.includes('private_key_base64') || el.innerHTML.includes('subject_key_base64') };
    });
    if (errors.length || result.overflow || result.outside || result.secret || result.count < 10) {
      throw new Error(JSON.stringify({ viewport, errors, result }));
    }
    checks += 5;
    await page.locator('[data-ojp-ai-manager] textarea').focus();
    await page.keyboard.press('Tab');
    if (!await page.evaluate(() => document.activeElement !== document.body)) { throw new Error('Lost keyboard focus'); }
    checks++;
    await page.screenshot({ path: path.join(out, `settings-${viewport.width}.png`), fullPage: true });
    await page.close();
  }
  await browser.close();
  console.log(`AI Manager settings browser: ${checks} checks passed (1440/390px; synthetic rendered settings).`);
})().catch(error => { console.error(error); process.exitCode = 1; });
