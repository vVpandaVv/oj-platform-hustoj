const {platformAsset}=require('./platform-fixture.cjs');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fs = require('node:fs'), path = require('node:path'), http = require('node:http'), assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '..'), out = process.env.OJNL_TEST_OUTPUT || path.resolve(root, '../_notes/verification/oj-network-lab-capacity-2026-11-18/workspace');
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
    async function cmd(line, expected) { await terminal(); await $('[data-action="clear-terminal"]').click(); await $('[data-command]').fill(line); await $('[data-command]').press('Enter'); if (expected) await page.waitForFunction(t => document.querySelector('[data-terminal]').textContent.includes(t), expected); await page.waitForFunction(() => document.querySelector('[data-clock]').textContent.includes('대기 0')); }
    async function lesson(id) { await close(); await $('[data-ui-view="lesson"]').click(); await $('[data-scenario]').selectOption(id); await $('[data-action="lesson"]').click(); await ready(); }
    async function device(id, section) { await close(); await $(`[data-node="${id}"]`).press('Enter'); await sheet.waitFor(); if (section) await $(`[data-setting="${section}"]`).click(); }
    async function exportProject() { await close(); await $('[data-ui-view="project"]').click(); const download = page.waitForEvent('download'); await $('[data-action="export"]').click(); const d = await download, file = await d.path(); const p = JSON.parse(fs.readFileSync(file, 'utf8')); await close(); return p; }
    async function add(type, profile = 'auto') { await close(); await $('[data-ui-view="add"]').click(); await $(`[data-add-choice="${type}"]`).click(); await $('[data-add-profile]').selectOption(profile); await $('[data-action="add-node"]').click(); await ready(); await $('[data-setting-home]').waitFor(); }
    async function move(selector, dx, dy, cancel = false) { const b = await $(selector).boundingBox(); await page.mouse.move(b.x + b.width / 2, b.y + b.height / 2); await page.mouse.down(); await page.mouse.move(b.x + b.width / 2 + dx, b.y + b.height / 2 + dy, {steps: 8}); if (cancel) await page.keyboard.press('Escape'); await page.mouse.up(); await ready(); }
    try {
        await page.goto(origin); await ready();
        check(await $('[data-dock]').isVisible() && await $('[data-terminal-screen]').isVisible() && await sheet.isHidden(), 'new workspace shows topology and terminal together without opening settings');
        check(await $('.nl-inspector').evaluate(el => !!el.closest('dialog')) && await $('.nl-workspace').evaluate(el => el.children.length === 1), 'settings live in a modal and no permanent right column remains');
        const studioGeometry=await page.evaluate(()=>{const map=document.querySelector('[data-map]').getBoundingClientRect(),panel=document.querySelector('.nl-map-panel').getBoundingClientRect(),terminal=document.querySelector('.nl-terminal-panel').getBoundingClientRect();return {mapWidth:map.width,panelWidth:panel.width,canvasRight:panel.right,terminalLeft:terminal.left};});
        check(studioGeometry.canvasRight<=studioGeometry.terminalLeft,'topology and live terminal occupy separate desktop work areas');
        check(studioGeometry.mapWidth>=studioGeometry.panelWidth*0.9,'original topology occupies at least 90% of its panel without a permanent tool rail');
        await $('[data-ui-view="add"]').click();check(await $('[data-add-type]').isVisible() && await $('[data-add-profile]').isVisible() && await $('[data-action="add-node"]').isVisible(),'original add sheet preserves device type, hardware profile and actual add action');await close();
        await page.screenshot({path: path.join(out, '01-canvas.png'), fullPage: true, animations: 'disabled'});
        const before = await exportProject(); await move('[data-node="n1"] .nl-node-symbol', 70, 35); const moved = await exportProject();
        check(moved.nodes[0].x !== before.nodes[0].x && moved.nodes[0].y !== before.nodes[0].y, 'pointer drag commits new device coordinates');
        await move('[data-node="n1"] .nl-node-symbol', 40, 40, true); const canceled = await exportProject();
        check(canceled.nodes[0].x === moved.nodes[0].x && canceled.nodes[0].y === moved.nodes[0].y, 'Escape cancels an in-progress drag without saving coordinates');
        await $('[data-node="n1"]').press('ArrowRight'); await ready(); const keyed = await exportProject();
        check(keyed.nodes[0].x === moved.nodes[0].x + 10, 'keyboard arrows move a device and keep saved coordinates');
        await device('n1');
        check(await $('[data-node-form]').isHidden() && await $('[data-setting="port-0"]').isVisible(), 'device opens a concise category list before detailed fields');
        await $('[data-ui-close]').focus(); await page.keyboard.press('Tab'); check(await page.evaluate(() => !!document.activeElement.closest('[data-workspace-dialog]')), 'native modal keeps Tab focus inside the task');
        await $('[data-setting="port-0"]').click();
        check(await $('[name="address-0"]').isVisible() && await $('[name="routes"]').isHidden() && await $('[name="name"]').isHidden(), 'only the chosen port settings are shown');
        await $('[name="address-0"]').fill('192.168.10.11/24');
        await $('[data-ui-back]').click(); await $('[data-setting="port-0"]').click();
        check(await $('[name="address-0"]').inputValue() === '192.168.10.11/24', 'back navigation preserves the unsubmitted form draft');
        await $('[data-ui-close]').click(); await $('[data-dialog][open]').waitFor(); await $('[data-dialog] button[value="cancel"]').click();
        check(await sheet.isVisible() && await $('[name="address-0"]').inputValue() === '192.168.10.11/24', 'canceling discard keeps unsaved settings');
        await $('[data-node-form] button[type="submit"]').click(); await ready();
        check(await $('[name="address-0"]').inputValue() === '192.168.10.11/24', 'port apply updates worker-backed device settings');
        await page.screenshot({path: path.join(out, '02-port-settings.png'), fullPage: true, animations: 'disabled'});
        await close(); check(await page.evaluate(() => document.activeElement?.matches('[data-node="n1"]')), 'closing device sheet returns keyboard focus to the device');
        await device('n1', 'port-0'); await $('[name="address-0"]').fill('192.168.10.12/24'); await page.keyboard.press('Escape'); await $('[data-dialog] button[value="ok"]').click(); await sheet.waitFor({state: 'hidden'}); await device('n1', 'port-0');
        check(await $('[name="address-0"]').inputValue() === '192.168.10.11/24', 'confirmed discard leaves the applied configuration unchanged');
        await page.mouse.click(2, 2); await sheet.waitFor({state: 'hidden'}); check(true, 'clicking the backdrop dismisses an unedited sheet');
        await cmd('ping 192.168.10.20', '1 transmitted, 1 received');
        check(requests === 0, 'packet execution and canvas editing require no REST requests');
        await $('[data-dock-tab="trace"]').click(); check(await $('.nl-terminal-panel').isHidden() && await $('[data-trace] tr').count() > 0, 'packet timeline opens in the same optional tool area');
        await $('[data-dock-close]').click(); check(await $('[data-dock]').isHidden(), 'tool area collapses to restore canvas space');
        await lesson('empty'); await add('pc'); await close(); await add('pc'); await close();
        await $('[data-connect-mode]').click(); await $('[data-node="n1"]').press('Enter'); await $('[data-node="n2"]').press('Enter');
        check(await $('[data-link-form]').isVisible() && await $('[data-link-form] [name="a"] option').count() === 1 && await $('[data-link-form] [name="b"]').inputValue() === 'n2/eth0', 'keyboard connection selects devices first and limits port choices to those devices');
        await $('[data-link-form] button[type="submit"]').click(); await ready(); await sheet.waitFor({state: 'hidden'});
        check((await exportProject()).links.length === 1, 'confirming ports creates one real modeled link');
        await $('[data-action="links"]').click(); check(await $('[data-link-form]').count() === 0 && (await $('[data-inspector]').textContent()).includes('빈 Ethernet'), 'occupied physical ports cannot be reused'); await close();
        await $('[data-link="l1"]').press('Enter'); await $('[data-action="link-remove"]').click(); await ready(); await close();
        const a = await $('[data-node="n1"] [data-connect]').boundingBox(), b = await $('[data-node="n2"] .nl-node-symbol').boundingBox();
        await page.mouse.move(a.x + a.width / 2, a.y + a.height / 2); await page.mouse.down(); await page.mouse.move(b.x + b.width / 2, b.y + b.height / 2, {steps: 12}); await page.mouse.up(); await $('[data-link-form]').waitFor();
        check(await $('[data-link-form] [name="a"]').inputValue() === 'n1/eth0', 'dragging a connection handle onto another device opens port confirmation');
        await $('[data-link-form] button[type="submit"]').click(); await ready();
        for (const [id, ip] of [['n1', '10.0.0.1/24'], ['n2', '10.0.0.2/24']]) { await device(id, 'port-0'); await $('[name="address-0"]').fill(ip); await $('[data-node-form] button[type="submit"]').click(); await ready(); }
        await terminal(); await $('[data-terminal-node]').selectOption('n1'); await cmd('ping 10.0.0.2', '1 transmitted, 1 received'); check(true, 'newly dragged and configured topology carries packets');
        await close(); await add('router'); check(await $('[data-setting="port-2"]').isVisible(), 'router port list is progressively disclosed');
        await $('[data-setting="port-0"]').click(); await $('[name="up-0"]').check(); await $('[name="address-0"]').fill('10.1.0.1/24'); await $('[data-managed-form] button[type="submit"]').click(); await ready();
        await cmd('enable'); await page.waitForFunction(() => document.querySelector('[data-prompt]').textContent.endsWith('#')); await cmd('show running-config', '10.1.0.1'); check(true, 'IOS settings modal and device CLI share configuration');
        await lesson('windows'); await cmd('ipconfig /renew', '192.168.10.100/24'); await device('n1', 'port-0');
        check(await $('[name="address-0"]').inputValue() === '192.168.10.100/24', 'CMD DHCP updates adapter settings when opened in modal');
        await $('[name="category-0"]').selectOption('Private'); await $('[data-windows-form] button[type="submit"]').click(); await ready(); await cmd('powershell'); await cmd('Get-NetConnectionProfile', 'Private');
        check(true, 'Windows adapter modal and PowerShell share network category');
        await close(); await add('firewall'); await $('[data-setting="port-0"]').click(); await $('[name="address-0"]').fill('172.16.0.1/24'); await $('[data-managed-form] button[type="submit"]').click(); await ready(); await cmd('show system interface', '172.16.0.1');
        check(true, 'FortiOS settings modal applies configuration visible from CLI');
        await lesson('empty'); for (const type of ['pc', 'server', 'switch', 'router', 'hub', 'firewall']) { await add(type); await close(); }
        check((await $('[data-node-symbol]').count()) === 0 && await $('[data-symbol]').count() === 6 && new Set(await $('[data-symbol]').evaluateAll(nodes => nodes.map(n => n.innerHTML))).size === 6, 'six device types have distinct consistent SVG network symbols');
        await page.screenshot({path: path.join(out, '03-symbols.png'), fullPage: true, animations: 'disabled'});
        await device('n3'); await page.screenshot({path: path.join(out, '04-switch-overview.png'), fullPage: true, animations: 'disabled'});
        await page.setViewportSize({width: 390, height: 844}); check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), '390px device sheet does not overflow page');
        await $('[data-setting="port-5"]').click(); check(await $('[name="mode-5"]').isVisible(), 'mobile switch settings expose one selected port');
        await page.screenshot({path: path.join(out, '05-mobile-port.png'), fullPage: true, animations: 'disabled'}); await page.keyboard.press('Escape'); await sheet.waitFor({state: 'hidden'});
        check(await page.evaluate(() => document.activeElement?.closest('[data-node]')?.dataset.node === 'n3'), 'Escape dismisses modal and restores device focus on mobile');
        await $('[data-ui-view="add"]').click(); await $('[data-add-choice="router"]').click(); check(await $('[data-add-profile] option[value="windows"]').evaluate(el => el.disabled), 'add device only offers compatible command environments');
        await close(); await page.setViewportSize({width: 1440, height: 1080}); await $('[data-action="save"]').click(); await page.waitForFunction(() => document.querySelector('[data-remote]').textContent.startsWith('서버 저장됨'));
        check(row.project.nodes.length === 6, 'server save retains newly configured topology');
        await page.reload(); await ready(); check(await $('[data-symbol]').count() === 6 && await $('[data-dock]').isVisible() && await $('[data-terminal-screen]').isVisible(), 'reload restores devices and the new simultaneous canvas/terminal workbench');
        await $('[data-ui-view="project"]').click(); await $('[data-action="projects"]').click(); await $('[data-action="load-project"]').click(); await ready(); check(await $('[data-symbol]').count() === 6, 'project sheet loads the saved topology');
        await page.goto(origin + '/?exercise=l22'); await ready(); await $('[data-ui-view="goal"]').click(); check((await $('[data-goal]').textContent()).startsWith('L22'), 'linked curriculum goal remains accessible in the focused guidance sheet');
        await close(); await page.setViewportSize({width: 390, height: 844}); const beforePan = await $('[data-map]').getAttribute('viewBox'), mapBox = await $('[data-map]').boundingBox(); await page.mouse.move(280, mapBox.y + 35); await page.mouse.down(); await page.mouse.move(60, mapBox.y + 35, {steps: 8}); await page.mouse.up();
        check(await $('[data-map]').getAttribute('viewBox') !== beforePan, 'dragging empty mobile canvas reveals off-screen devices');
        await page.screenshot({path: path.join(out, '06-mobile-canvas.png'), fullPage: true, animations: 'disabled'}); check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth), 'mobile canvas scrolls internally without page overflow');
        await $('[data-ui-view="project"]').click(); await $('[data-ui-view="help"]').click(); check(await $('[data-help-topics]').isVisible() && await $('[data-help-content]').isHidden(), 'project help starts with topics rather than a long command list'); await $('[data-help-topics] button').nth(2).click(); check((await $('[data-help-text]').textContent()).includes('PowerShell'), 'help drills into the selected command environment');
        check(errors.length === 0 && external.length === 0, 'no browser exceptions or external asset requests');
        fs.writeFileSync(path.join(out, 'browser-result.json'), JSON.stringify({passed: true, checks, errors, external, requests}, null, 2));
    } catch (error) { await page.screenshot({path: path.join(out, 'failure.png'), fullPage: true, animations: 'disabled'}); fs.writeFileSync(path.join(out, 'browser-result.json'), JSON.stringify({passed: false, error: error.stack, checks, errors, terminal: await $('[data-terminal]').textContent().catch(() => ''), status: await $('[data-status]').textContent().catch(() => '')}, null, 2)); throw error; }
})().catch(error => { console.error(error); process.exitCode = 1; }).finally(async () => { if (browser) await browser.close(); server.close(); });
