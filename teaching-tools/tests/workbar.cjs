const { chromium } = require('playwright');
const { execFileSync } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');

(async () => {
    const root = path.resolve(__dirname, '../..');
    const browser = await chromium.launch({headless: true, executablePath: process.env.BROWSER_EXECUTABLE});
    try {
        for (const width of [1440, 768, 390, 320]) {
            const page = await browser.newPage({viewport: {width, height: 900}});
            const starts = [];
            const home = 'http://tools.test/oj-console/addons/teaching-tools';
            await page.route('**/*', route => {
                const url = new URL(route.request().url());
                if (url.origin !== 'http://tools.test') return route.abort();
                if (url.pathname === '/api/sessions' && route.request().method() === 'POST') {
                    const payload = route.request().postDataJSON();
                    starts.push(payload);
                    assert.equal(payload.mode, 'solo');
                    assert.equal(payload.toolType, 'timer');
                    assert.equal(payload.state.running, true);
                    return route.fulfill({json:{mode:'solo', joinCode:'TEST12'}});
                }
                if (url.pathname === '/api/sessions/TEST12/state') return route.fulfill({json:{}});
                if (url.href === home || url.href === home + '/timer') {
                    const body = execFileSync(process.env.PHP_BINARY || 'D:/php/php.exe',
                        [path.join(__dirname, 'render-fixture.php'), url.href === home ? 'hub' : 'timer']);
                    return route.fulfill({contentType:'text/html; charset=utf-8', body});
                }
                if (/^\/(teaching-tools\/resources|oj-integration-rebuild\/oj-platform\/resources)\/[\w./-]+\.(js|css)$/.test(url.pathname)) {
                    return route.fulfill({contentType: url.pathname.endsWith('.js') ? 'text/javascript' : 'text/css',
                        body: fs.readFileSync(path.join(root, url.pathname.slice(1)))});
                }
                return route.fulfill({status:404, body:''});
            });
            await page.goto(home);
            const bar = page.locator('[data-ojp-workbar]');
            const search = page.getByRole('searchbox', {name:'도구 찾기', exact:true});
            await search.fill('타이머');
            assert.equal(await page.locator('.htt-app-tile:visible').count(), 2);
            await search.fill('없는 도구');
            assert.equal(await page.locator('.htt-app-tile:visible').count(), 0);
            await search.fill('');
            assert.equal(await page.locator('.htt-app-tile:visible').count(), 11);
            await page.locator('a[href$="/timer"]').click();
            assert.equal(await bar.locator('h1').innerText(), '타이머');
            await page.waitForLoadState('networkidle');
            await page.locator('[data-action=start]').click();
            await page.waitForFunction(() => !document.querySelector('[data-field=display]').hidden);
            assert.equal(starts.length, 1, 'start must send the original session request before pause');
            await page.locator('[data-action=toggle]').click();
            assert.equal(await page.locator('[data-action=toggle]').innerText(), '계속');
            assert.equal(await bar.evaluate(el => el.scrollWidth <= el.clientWidth + 1), true);
            await bar.locator('[data-ojp-return]').click();
            assert.equal(page.url(), home);
            await page.close();
        }
        console.log('Teacher hub search/empty/reset, solo timer start/pause and return: 1440/768/390/320 passed.');
    } finally { await browser.close(); }
})().catch(error => { console.error(error); process.exitCode = 1; });
