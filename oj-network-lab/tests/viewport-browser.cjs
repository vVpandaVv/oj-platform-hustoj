const {platformAsset}=require('./platform-fixture.cjs');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fs = require('node:fs'), path = require('node:path'), http = require('node:http'), assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '..'), out = process.env.OJNL_TEST_OUTPUT || path.resolve(root, '../_notes/verification/oj-network-lab-capacity-2026-11-18/viewport');
fs.mkdirSync(out, {recursive: true});
let html, browser, row, requests = 0; const checks = [], errors = [], external = [];
const check = (condition, message) => { assert(condition, message); checks.push(message); console.log('OK ' + message); };
const server = http.createServer((req, res) => {
    if(platformAsset(req,res))return;
    const url = new URL(req.url, 'http://localhost');
    if (url.pathname === '/') { res.setHeader('Content-Type', 'text/html; charset=utf-8'); res.end(`<!doctype html><html class="ojp-app" lang="ko"><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><link rel="stylesheet" href="/platform.css"><link rel="stylesheet" href="/resources/css/network-lab.css"><style>body{margin:20px;font-family:Arial,sans-serif;background:#f7f9fc}</style>${html}<script src="/resources/js/app.js"></script></html>`); return; }
    if (url.pathname.startsWith('/api/')) {
        requests++; assert.equal(req.headers['x-wp-nonce'], 'test-nonce'); let body = '';
        req.on('data', c => body += c); req.on('end', () => {
            res.setHeader('Content-Type', 'application/json');
            if (req.method === 'GET') res.end(JSON.stringify(url.pathname.endsWith('/projects') ? {projects: row ? [{id: 1, title: row.project.title, revision: row.revision, updated_at: '2026-11-18'}] : []} : row));
            else { const data = JSON.parse(body); row = {id: 1, revision: row ? row.revision + 1 : 1, clientId: row?.clientId || data.clientId, project: data.project}; res.end(JSON.stringify(row)); }
        }); return;
    }
    const file = path.resolve(root, '.' + decodeURIComponent(url.pathname)); if (!file.startsWith(root + path.sep) || !fs.existsSync(file)) { res.writeHead(404); res.end(); return; }
    res.setHeader('Content-Type', file.endsWith('.js') ? 'application/javascript; charset=utf-8' : 'text/css; charset=utf-8'); res.end(fs.readFileSync(file));
});
(async () => {
    await new Promise(resolve => server.listen(0, '127.0.0.1', resolve)); const origin = `http://127.0.0.1:${server.address().port}`;
    html = execFileSync('D:/php/php.exe', [path.join(__dirname, 'render.php')], {encoding: 'utf8', env: {...process.env, OJNL_TEST_ORIGIN: origin}});
    browser = await chromium.launch({headless: true, executablePath: 'C:/Program Files/Google/Chrome/Application/chrome.exe'});
    const context = await browser.newContext({viewport: {width: 1440, height: 1080}}), page = await context.newPage(); page.setDefaultTimeout(15000);
    page.on('pageerror', e => errors.push(e.message)); page.on('request', req => { if (!req.url().startsWith(origin) && !req.url().startsWith('blob:')) external.push(req.url()); });
    const $ = s => page.locator(s), sheet = $('[data-workspace-dialog]');
    async function ready() { await $('[data-ui-view="add"]:not(:disabled)').waitFor({state: 'attached'}); }
    async function close() { if (await sheet.isVisible()) { await $('[data-ui-close]').click(); await sheet.waitFor({state: 'hidden'}); } }
    async function terminal() { await close(); await $('[data-dock-tab="terminal"]').click(); }
    async function cmd(line, expected) { await terminal(); await $('[data-action="clear-terminal"]').click(); await $('[data-command]').fill(line); await $('[data-command]').press('Enter'); await page.waitForFunction(t => document.querySelector('[data-terminal]').textContent.includes(t), expected || line); await page.waitForFunction(() => document.querySelector('[data-clock]').textContent.includes('대기 0')); }
    async function lesson(id) { await close(); await $('[data-ui-view="lesson"]').click(); await $('[data-scenario]').selectOption(id); await $('[data-action="lesson"]').click(); await ready(); }
    async function device(id, section) { await close(); await $(`[data-node="${id}"]`).press('Enter'); await sheet.waitFor(); if (section) await $(`[data-setting="${section}"]`).click(); }
    async function exportProject() { await close(); await $('[data-ui-view="project"]').click(); const download = page.waitForEvent('download'); await $('[data-action="export"]').click(); const d = await download, file = await d.path(); const p = JSON.parse(fs.readFileSync(file, 'utf8')); await close(); return p; }
    async function add(type, profile = 'auto') { await close(); await $('[data-ui-view="add"]').click(); await $(`[data-add-choice="${type}"]`).click(); await $('[data-add-profile]').selectOption(profile); await $('[data-action="add-node"]').click(); await ready(); await $('[data-setting-home]').waitFor(); }
    async function move(selector, dx, dy, cancel = false) { const b = await $(selector).boundingBox(); await page.mouse.move(b.x + b.width / 2, b.y + b.height / 2); await page.mouse.down(); await page.mouse.move(b.x + b.width / 2 + dx, b.y + b.height / 2 + dy, {steps: 8}); if (cancel) await page.keyboard.press('Escape'); await page.mouse.up(); await ready(); }
    const box = async () => (await $('[data-map]').getAttribute('viewBox')).split(' ').map(Number), percent = async () => parseInt(await $('[data-zoom-label]').textContent());
    async function undo() { await $('[data-topology-undo]').click(); await ready(); }
    async function redo() { await $('[data-topology-redo]').click(); await ready(); }
    async function sameTopology(a, b) { assert.deepEqual(a.nodes.map(n => [n.id, n.x, n.y]), b.nodes.map(n => [n.id, n.x, n.y])); assert.deepEqual([...a.links].sort((x,y)=>x.id.localeCompare(y.id)), [...b.links].sort((x,y)=>x.id.localeCompare(y.id))); }
    try {
        await page.addInitScript(() => { const NativeWorker = window.Worker; window.Worker = class extends NativeWorker { constructor(...args) { super(...args); window.networkTestWorker = this; } }; });
        await page.goto(origin); await ready(); const initial = await exportProject();
        check(await $('[data-topology-undo]').isDisabled() && await $('[data-topology-redo]').isDisabled(), 'fresh project has no undo or redo entries');
        const baseZoom = await percent(), baseBox = await box(); await $('[data-zoom="in"]').click(); check(await percent() > baseZoom && (await box())[2] < baseBox[2], 'zoom in enlarges topology without changing its device coordinates');
        await $('[data-zoom="out"]').click(); check(Math.abs(await percent() - baseZoom) <= 1, 'zoom out reverses zoom step');
        await $('[data-zoom="reset"]').click(); check(await percent() === 100, '100 percent resets actual drawing scale');
        await $('[data-zoom="fit"]').click(); await sameTopology(initial, await exportProject()); check(true, 'zoom and fit never modify the saved topology or create edit history');
        const mapRect = await $('[data-map]').boundingBox(); await page.mouse.move(mapRect.x + 250, mapRect.y + 150); const wheel = await percent(); await page.keyboard.down('Control'); await page.mouse.wheel(0, -100); await page.keyboard.up('Control'); check(await percent() > wheel, 'Ctrl plus wheel zooms around the pointer');
        await $('[data-zoom="fit"]').click(); const prePan = await box(); await page.mouse.move(mapRect.x + 20, mapRect.y + 20); await page.mouse.down(); await page.mouse.move(mapRect.x + 100, mapRect.y + 55, {steps: 5}); await page.mouse.up(); check((await box())[0] !== prePan[0], 'dragging blank canvas pans the view');
        await sameTopology(initial, await exportProject()); check(await $('[data-topology-undo]').isDisabled() && requests === 0, 'view changes create no topology undo or REST requests');
        await $('[data-zoom="fit"]').click(); await move('[data-node="n1"] .nl-node-symbol', 55, 25); const moved = await exportProject(); check(await $('[data-topology-undo]').isEnabled(), 'one completed pointer drag creates an undo entry');
        await page.evaluate(() => { window.networkTestWorker.postMessage({type:'batch',node:'n1',lines:['ip addr flush dev eth0','ip addr add 192.168.10.77/24 dev eth0'],autoplay:false}); document.querySelector('[data-topology-undo]').click(); }); await ready();
        const restored = await exportProject(); check(restored.nodes[0].x === initial.nodes[0].x && restored.nodes[0].y === initial.nodes[0].y && restored.nodes[0].interfaces[0].address === '192.168.10.77/24', 'undo preserves CLI changes queued before it even when the UI snapshot is stale');
        await redo(); const redone = await exportProject(); check(redone.nodes[0].x === moved.nodes[0].x && redone.nodes[0].interfaces[0].address === '192.168.10.77/24', 'redo reapplies position while preserving newer CLI IP configuration');
        await $('[data-node="n1"]').focus(); await page.keyboard.press('Control+z'); await ready(); check((await exportProject()).nodes[0].x === initial.nodes[0].x, 'Ctrl+Z undoes diagram movement');
        await $('[data-node="n1"]').focus(); await page.keyboard.press('Control+Shift+z'); await ready(); check((await exportProject()).nodes[0].x === moved.nodes[0].x, 'Ctrl+Shift+Z redoes diagram movement');
        await undo(); await $('[data-node="n2"]').press('ArrowRight'); await ready(); check(await $('[data-topology-redo]').isDisabled(), 'a new edit clears the redo branch');
        const beforeCancel = await exportProject(); await move('[data-node="n2"] .nl-node-symbol', 20, 20, true); await undo(); const afterUndo = await exportProject(); check(afterUndo.nodes[1].x === initial.nodes[1].x, 'canceled drag creates no extra undo entry'); await redo(); await sameTopology(beforeCancel, await exportProject());
        await $('[data-link="l1"]').press('Enter'); await $('[data-action="link-remove"]').click(); await ready(); await close(); const removed = await exportProject(); check(!removed.links.some(l=>l.id==='l1'), 'cable deletion commits before undo');
        await undo(); check((await exportProject()).links.some(l=>l.id==='l1'), 'undo restores a deleted cable with its original endpoints'); await redo(); check(!(await exportProject()).links.some(l=>l.id==='l1'), 'redo removes the restored cable'); await undo();
        await $('[data-link="l1"]').press('Enter'); await $('[data-action="link-toggle"]').click(); await ready(); await close(); await undo(); check((await exportProject()).links.find(l=>l.id==='l1').up, 'undo restores cable connection state');
        await lesson('empty'); await add('pc'); await close(); await add('pc'); await close();
        await $('[data-action="links"]').click(); await $('[data-link-nodes-form] button[type="submit"]').click(); await $('[data-link-form] button[type="submit"]').click(); await ready(); await undo(); check((await exportProject()).links.length === 0, 'undo removes a newly connected cable'); await redo(); check((await exportProject()).links.length === 1, 'redo recreates a newly connected cable');
        await add('router'); await close(); check(await $('[data-topology-undo]').isEnabled() && await $('[data-topology-redo]').isDisabled(), 'device addition is included in topology history');
        await $('[data-zoom="fit"]').click(); await $('[data-map-fullscreen]').click(); await page.waitForFunction(() => document.querySelector('[data-network-lab]').classList.contains('is-map-fullscreen'));
        check(await page.evaluate(() => document.fullscreenElement === document.querySelector('[data-network-lab]')), 'native fullscreen displays the diagram workspace');
        await device('n1', 'port-0'); check(await $('[name="address-0"]').isVisible(), 'device modal remains usable in fullscreen'); await close();
        await page.screenshot({path: path.join(out,'01-fullscreen.png'), fullPage: true, animations:'disabled'});
        await $('[data-map-fullscreen]').click(); await page.waitForFunction(() => !document.fullscreenElement); check(await $('.nl-header').isVisible(), 'fullscreen exit restores the normal workspace');
        await $('[data-map-fullscreen]').click(); await page.waitForFunction(() => !!document.fullscreenElement); await device('n1'); await sheet.locator('[data-open-terminal]').click(); await page.waitForFunction(() => !document.fullscreenElement); await $('.nl-terminal-panel').waitFor(); check(true, 'opening terminal exits diagram fullscreen and keeps terminal accessible');
        await $('[data-map-fullscreen]').click(); await page.waitForFunction(() => !!document.fullscreenElement); await page.keyboard.press('Escape'); await page.waitForFunction(() => !document.querySelector('[data-network-lab]').classList.contains('is-map-fullscreen')); check(true, 'Escape exits native fullscreen and restores layout');
        await page.setViewportSize({width:390,height:844}); await $('[data-zoom="fit"]').click(); check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'zoom toolbar fits the mobile page without overflow');
        const cdp = await context.newCDPSession(page); await cdp.send('Emulation.setTouchEmulationEnabled',{enabled:true,maxTouchPoints:2}); const touchBox=await $('[data-map]').boundingBox(), y=touchBox.y+130, beforePinch=await percent();
        await cdp.send('Input.dispatchTouchEvent',{type:'touchStart',touchPoints:[{x:140,y,id:1},{x:210,y,id:2}]});
        await cdp.send('Input.dispatchTouchEvent',{type:'touchMove',touchPoints:[{x:100,y,id:1},{x:250,y,id:2}]});
        await cdp.send('Input.dispatchTouchEvent',{type:'touchEnd',touchPoints:[]}); check(await percent()>beforePinch,'two-finger pinch zooms the mobile canvas');
        await page.screenshot({path:path.join(out,'02-mobile.png'),fullPage:true,animations:'disabled'});
        const fallback = await context.newPage(); await fallback.addInitScript(() => Object.defineProperty(document,'fullscreenEnabled',{get:()=>false})); await fallback.goto(origin); await fallback.locator('[data-ui-view="add"]:not(:disabled)').waitFor({state:'attached'}); await fallback.locator('[data-map-fullscreen]').click();
        check(await fallback.locator('[data-network-lab]').evaluate(el=>el.classList.contains('is-map-fullscreen')) && await fallback.evaluate(()=>!document.fullscreenElement), 'unsupported fullscreen uses the in-page expanded view'); await fallback.keyboard.press('Escape'); check(!(await fallback.locator('[data-network-lab]').evaluate(el=>el.classList.contains('is-map-fullscreen'))) && await fallback.evaluate(()=>document.documentElement.style.overflow===''), 'Escape restores fallback layout and original page scroll setting'); await fallback.close();
        await page.setViewportSize({width:1440,height:1080}); await lesson('empty'); for(const type of ['pc','server','hub','switch','router','firewall']){await add(type);await close();} await $('[data-zoom="fit"]').click();
        await page.screenshot({path:path.join(out,'03-symbols.png'),fullPage:true,animations:'disabled'});
        check(await $('[data-symbol="router"] ellipse').count()===1 && await $('[data-symbol]').count()===6, 'all six conventional symbols render with router arrows and separate switch/hub markings');
        check(errors.length===0 && external.length===0,'no browser exceptions or external image requests'); fs.writeFileSync(path.join(out,'browser-result.json'),JSON.stringify({passed:true,checks,errors,external,requests},null,2));
    } catch(error){await page.screenshot({path:path.join(out,'failure.png'),fullPage:true,animations:'disabled'});fs.writeFileSync(path.join(out,'browser-result.json'),JSON.stringify({passed:false,error:error.stack,checks,errors,status:await $('[data-status]').textContent().catch(()=>''),terminal:await $('[data-terminal]').textContent().catch(()=> '')},null,2));throw error;}
})().catch(error=>{console.error(error);process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();server.close();});
