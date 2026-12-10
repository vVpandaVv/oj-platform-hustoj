'use strict';

const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const {spawnSync} = require('node:child_process');
const {chromium} = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const out = path.resolve(process.argv[2] || path.join(root, 'tests/.artifacts/system-status'));
fs.mkdirSync(out, {recursive:true});
const rendered = spawnSync(process.env.PHP_BINARY || 'D:/php/php.exe', [path.join(root, 'tests/Support/render-system-status.php')], {encoding:'utf8', maxBuffer:32e6});
assert.equal(rendered.status, 0, rendered.stderr);
const marker = 'OJ_STATUS_FIXTURE:';
assert.ok(rendered.stdout.includes(marker), 'actual PHP render marker');
const pages = JSON.parse(rendered.stdout.slice(rendered.stdout.indexOf(marker) + marker.length));
const before = spawnSync('git', ['show', 'HEAD:oj-integration-rebuild/oj-platform/resources/ui/css/oj-ui-system.css'], {cwd:root, encoding:'utf8', maxBuffer:8e6});
assert.equal(before.status, 0, before.stderr);
const relativeAssets = path.relative(out, root).split(path.sep).join('/') + '/resources/';
const sprite = fs.readFileSync(path.join(root, 'resources/ui/icons/lucide.svg'), 'utf8').replace('<svg', '<svg hidden aria-hidden="true"');
for (const name of ['normal', 'limited', 'fatal', 'empty']) {
    const file = name === 'normal' ? 'index.html' : name + '.html';
    const offline = pages[name].replaceAll('"/resources/ui/icons/lucide.svg#', '"#')
        .replaceAll('"/resources/', '"' + relativeAssets).replace(/(<body\b[^>]*>)/, '$1' + sprite);
    fs.writeFileSync(path.join(out, file), offline, 'utf8');
}

(async () => {
    const browser = await chromium.launch({headless:true, channel:'chrome'});
    const errors = [], states = [];
    let baseline = false;
    try {
        const context = await browser.newContext({viewport:{width:1440, height:1000}, locale:'ko-KR'});
        await context.route('**/*', route => {
            const url = new URL(route.request().url());
            if (url.pathname.startsWith('/resources/')) {
                if (baseline && url.pathname.endsWith('/oj-ui-system.css')) return route.fulfill({contentType:'text/css', body:before.stdout});
                const file = path.resolve(root, '.' + decodeURIComponent(url.pathname));
                if (!file.startsWith(root + path.sep) || !fs.existsSync(file)) return route.fulfill({status:404, body:''});
                return route.fulfill({path:file, contentType:{'.css':'text/css', '.js':'text/javascript', '.svg':'image/svg+xml', '.woff2':'font/woff2'}[path.extname(file)] || 'application/octet-stream'});
            }
            const html = pages[url.pathname.slice(1)];
            return route.fulfill({status:html ? 200 : 404, contentType:'text/html', body:html || ''});
        });
        const page = await context.newPage();
        page.on('pageerror', error => errors.push(error.message));
        const openPage = async name => {
            await page.goto('https://system-status.test/' + name);
            await page.evaluate(() => document.fonts.ready);
        };
        for (const name of ['normal', 'limited', 'fatal', 'empty']) {
            for (const scheme of ['light', 'dark']) {
                for (const width of name === 'normal' ? [1440, 1024, 1008, 768, 390, 320] : [1440, 390]) {
                    await page.setViewportSize({width, height:1000});
                    await openPage(name);
                    await page.evaluate(value => OJP.theme.setScheme(value), scheme);
                    const state = await page.evaluate(() => ({
                        overflow:document.documentElement.scrollWidth - innerWidth,
                        rows:[...document.querySelectorAll('.ojp-system-status__row')].map(el => {
                            const rect = el.getBoundingClientRect();
                            return {width:rect.width, height:rect.height, left:rect.left, top:rect.top, bottom:rect.bottom,
                                description:el.querySelector('.ojp-system-status__description').getBoundingClientRect().width};
                        }),
                        oldGrid:document.querySelectorAll('.ojp-status-grid,.ojp-status-card').length
                    }));
                    assert.ok(state.overflow <= 1, `${name}/${scheme}/${width} page overflow`);
                    assert.equal(state.oldGrid, 0, 'status page does not use metric cards');
                    assert.equal(state.rows.length, name === 'empty' ? 1 : 6);
                    for (let i = 1; i < state.rows.length; i++) assert.ok(state.rows[i].top >= state.rows[i - 1].bottom - 1, 'separate vertical rows');
                    if (name === 'normal') {
                        const overlap = await page.evaluate(() => [...document.querySelectorAll('.ojp-system-status__details>summary')].some(summary => {
                            const a = summary.getBoundingClientRect();
                            return [...summary.closest('article').querySelectorAll('h2,.ojp-system-status__description')].some(el => {
                                const b = el.getBoundingClientRect();
                                return Math.min(a.right, b.right) > Math.max(a.left, b.left) + 1 && Math.min(a.bottom, b.bottom) > Math.max(a.top, b.top) + 1;
                            });
                        }));
                        assert.equal(overlap, false, 'disclosure does not overlap titles or prose');
                        if (width >= 1008) assert.ok(state.rows[1].description > 400, 'prose keeps useful width');
                        assert.ok(state.rows.every(row => row.height < 240), 'closed rows have content-sized height');
                        const disclosure = page.locator('.ojp-system-status__details').nth(1);
                        await disclosure.locator('summary').press('Enter');
                        assert.equal(await disclosure.getAttribute('open'), '', 'native keyboard disclosure opens');
                        const expanded = await page.evaluate(() => ({
                            focused:document.activeElement?.tagName,
                            rows:[...document.querySelectorAll('.ojp-system-status__row')].map(el => el.getBoundingClientRect().height),
                            row:document.querySelectorAll('.ojp-system-status__row')[1].getBoundingClientRect().width,
                            panel:document.querySelectorAll('.ojp-system-status__details')[1].querySelector('dl').getBoundingClientRect().width,
                            values:[...document.querySelectorAll('.ojp-system-status__details')[1].querySelectorAll('dd')].map(el => el.getBoundingClientRect().width)
                        }));
                        assert.equal(expanded.focused, 'SUMMARY', 'focus remains on disclosure');
                        assert.ok(expanded.panel >= expanded.row - 34, 'diagnostics span the whole row');
                        assert.ok(expanded.values.every(value => value > Math.min(200, expanded.panel - 1)), 'diagnostic values are not squeezed into tiny columns');
                        state.rows.forEach((row, i) => { if (i !== 1) assert.equal(expanded.rows[i], row.height, 'other row heights are unchanged'); });
                        if ([1440, 1008, 390].includes(width)) await page.screenshot({path:path.join(out, `status-${scheme}-${width}-expanded.png`), fullPage:true});
                        await disclosure.locator('summary').press('Space');
                        assert.equal(await disclosure.getAttribute('open'), null, 'native keyboard disclosure closes');
                        if ([1440, 1008, 390].includes(width)) await page.screenshot({path:path.join(out, `status-${scheme}-${width}.png`), fullPage:true});
                        state.expanded = expanded;
                    }
                    if (name === 'limited') {
                        assert.equal(await page.locator('.ojp-system-status__details').count(), 0, 'technical details require system management permission');
                        assert.ok(!(await page.locator('main').innerText()).includes('webzine_editorial_draft'), 'technical identifiers absent for limited reader');
                        assert.equal(await page.getByRole('button', {name:'마지막 오류 표시 지우기'}).count(), 0);
                    }
                    if (name === 'fatal') {
                        assert.equal(await page.locator('.ojp-system-status__details[open]').count(), 1, 'last error starts expanded');
                        assert.equal(await page.getByRole('button', {name:'마지막 오류 표시 지우기'}).count(), 1, 'existing clear action stays available');
                        await page.screenshot({path:path.join(out, `fatal-${scheme}-${width}.png`), fullPage:true});
                    }
                    states.push({name, scheme, width, ...state});
                }
            }
        }
        // The status-only CSS must not change an unrelated production dashboard renderer.
        const dashboard = [];
        for (const old of [true, false]) {
            baseline = old;
            await page.setViewportSize({width:1440, height:1000});
            await openPage('unrelated');
            await page.evaluate(() => OJP.theme.setScheme('light'));
            dashboard.push(await page.evaluate(() => [...document.querySelectorAll('main,main *')].filter(el => el.getBoundingClientRect().width).map(el => {
                const r = el.getBoundingClientRect(), s = getComputedStyle(el);
                return [el.tagName, el.className, r.x, r.y, r.width, r.height, s.display, s.gridTemplateColumns, s.fontSize, s.color, s.backgroundColor];
            })));
        }
        assert.deepEqual(dashboard[0], dashboard[1], 'unrelated dashboard geometry and styling unchanged');
        const localContext = await browser.newContext({viewport:{width:1008, height:1000}, javaScriptEnabled:false});
        const preview = await localContext.newPage();
        await preview.goto(require('node:url').pathToFileURL(path.join(out, 'index.html')).href);
        const localDetails = preview.locator('.ojp-system-status__details').nth(1);
        await localDetails.locator('summary').press('Enter');
        assert.equal(await localDetails.getAttribute('open'), '', 'saved preview and native disclosure work without JavaScript');
        assert.equal(await preview.locator('.ojp-system-status__row').first().evaluate(el => getComputedStyle(el).display), 'grid', 'saved preview loads the actual local stylesheet');
        await preview.screenshot({path:path.join(out, 'system-status-preview.png'), fullPage:true});
        await localContext.close();
        assert.deepEqual(errors, [], 'no browser errors');
        fs.writeFileSync(path.join(out, 'results.json'), JSON.stringify({passed:true, states, unrelatedDashboardUnchanged:true, errors,
            scope:'Actual SystemStatusPageHandler and ConsoleShell with production CSS/JS and isolated synthetic provider data. No production install, database or external AI calls.'}, null, 2) + '\n');
        console.log(`PASS system status: ${states.length} role/theme/viewport states, native disclosure and unrelated dashboard regression.`);
    } finally {
        await browser.close();
    }
})().catch(error => { console.error(error); process.exitCode = 1; });
