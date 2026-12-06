const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
let checks = 0;
function check(value, message) { assert.ok(value, message); checks++; }

(async () => {
  const browser = await chromium.launch({ headless: true, executablePath: process.env.CHROME_PATH });
  try {
    for (const width of [1366, 390]) {
      const page = await browser.newPage({ viewport: { width, height: 900 } });
      const errors = [];
      page.on('pageerror', error => errors.push(error.message));
      await page.route('**/*', async route => {
        const url = new URL(route.request().url());
        if (url.origin !== 'https://ojp.test') { errors.push(`Unexpected remote asset: ${url}`); return route.abort(); }
        if (url.pathname === '/') {
          return route.fulfill({ contentType: 'text/html; charset=utf-8', body: String.raw`<!doctype html>
<html lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<style>${fs.readFileSync(path.join(root, 'resources/ui/css/oj-ui-system.css'), 'utf8')}
body{margin:0;font:16px/1.7 Arial,sans-serif}main{max-width:1100px;margin:auto;padding:20px}section{margin-bottom:24px}pre{overflow:auto}</style>
<main><h1>9017 · Lies of N</h1><h2>입력</h2><section id="actual" class="ojp-math-content" data-ojp-latex>${fs.readFileSync(path.join(root, 'tests/Fixtures/math-problem-9017.html'), 'utf8')}</section>
<h2>구분자 및 안전성 검사</h2><section id="formats" class="ojp-math-content" data-ojp-latex><p>\(a+b\)</p><p>\[c=d\]</p><p>$$e=f$$</p></section>
<section id="literals" class="ojp-math-content" data-ojp-latex><p>금액 \$10 및 \$20</p><code>$code$</code><pre>$pre$</pre><span class="ojp-math-ignore">$ignore$</span></section>
<section id="safe" class="ojp-math-content" data-ojp-latex>$\href{javascript:alert(1)}{x}$</section></main>
<script id="oj-platform-mathjax-loader-js" src="/resources/features/mathjax/js/loader.js?ver=test"></script></html>` });
        }
        const file = path.resolve(root, `.${decodeURIComponent(url.pathname)}`);
        const relative = path.relative(root, file);
        if (relative.startsWith('..') || path.isAbsolute(relative) || !relative.startsWith(`resources${path.sep}features${path.sep}mathjax${path.sep}`) || !fs.existsSync(file)) {
          errors.push(`Missing or invalid asset: ${url.pathname}`); return route.abort();
        }
        const type = file.endsWith('.js') ? 'application/javascript' : file.endsWith('.woff') ? 'font/woff' : 'application/octet-stream';
        return route.fulfill({ contentType: type, body: fs.readFileSync(file) });
      });
      await page.goto('https://ojp.test/');
      await page.locator('#actual[data-ojp-latex-rendered="true"]').waitFor();
      await page.evaluate(() => document.fonts.ready);
      for (const scheme of ['light', 'dark']) {
        await page.locator('html').evaluate((element, value) => element.dataset.ojpScheme = value, scheme);
        check(await page.locator('#actual mjx-container').count() === 9, 'Actual 9017 dollar expressions render');
        check(await page.locator('#actual mjx-merror').count() === 0, 'Actual formulas parse without TeX errors');
        check(!(await page.locator('#actual').innerText()).includes('$N$'), 'Raw dollar math replaced');
        check(await page.locator('#formats mjx-container').count() === 3, 'Existing inline and display delimiters preserved');
        check(await page.locator('#literals mjx-container').count() === 0, 'Escaped dollars and code/pre/ignored content stay literal');
        check((await page.locator('#literals').innerText()).includes('$10'), 'Escaped dollar remains visible');
        check(await page.locator('#safe a[href^="javascript:"]').count() === 0, 'Unsafe TeX URL stripped');
        const overflow = await page.evaluate(() => ({ width: innerWidth, scroll: document.documentElement.scrollWidth,
          elements: [...document.querySelectorAll('body *')].filter(element => element.getBoundingClientRect().right > innerWidth + 1)
            .slice(0, 8).map(element => [element.tagName, element.id, element.getBoundingClientRect().right, getComputedStyle(element).maxWidth]) }));
        check(overflow.scroll <= width + 1, `No page overflow: ${JSON.stringify(overflow)}`);
        check(await page.locator('#actual mjx-container').first().evaluate(element => element.getBoundingClientRect().width > 5), 'Nonblank rendered formula');
        if (process.env.OJ_QUIZ_ALL_ARTIFACTS) {
          fs.mkdirSync(process.env.OJ_QUIZ_ALL_ARTIFACTS, { recursive: true });
          await page.screenshot({ path: path.join(process.env.OJ_QUIZ_ALL_ARTIFACTS, `latex-after-local-${width}-${scheme}.png`), fullPage: true });
        }
      }
      check(errors.length === 0, `No runtime or asset errors: ${errors.join('; ')}`);
      await page.close();
    }
    console.log(`MathJax delimiters: ${checks} checks passed.`);
  } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
