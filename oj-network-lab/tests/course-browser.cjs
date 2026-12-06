const {platformAsset}=require('./platform-fixture.cjs');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fs = require('node:fs'), path = require('node:path'), http = require('node:http'), assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '..'), out = path.resolve(root, '../_notes/verification/oj-network-lab-course-2026-11-18/browser');
fs.mkdirSync(out, {recursive: true});
const platformCss=execFileSync(process.env.PYTHON_BINARY||'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/python/python.exe',['-c',"import sys,zipfile;sys.stdout.buffer.write(zipfile.ZipFile(sys.argv[1]).read('oj-platform/resources/ui/css/oj-ui-system.css'))",path.resolve(root,'../_releases/oj-platform/2.5.9/oj-platform-2.5.9.zip')],{encoding:'utf8'});
let html, browser, row, requests = 0; const checks = [], errors = [], external = [];
const check = (condition, message) => { assert(condition, message); checks.push(message); console.log('OK ' + message); };
const server = http.createServer((req, res) => {
    if(platformAsset(req,res))return;
    const url = new URL(req.url, 'http://localhost');
    if(url.pathname==='/platform.css'){res.setHeader('Content-Type','text/css; charset=utf-8');res.end(platformCss);return;}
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
    async function selectedCount(count) { await page.waitForFunction(n=>document.querySelectorAll('[data-node].is-selected').length===n,count); }
    async function undo() { await $('[data-topology-undo]').click(); await ready(); }
    async function redo() { await $('[data-topology-redo]').click(); await ready(); }
    function sameGraph(a,b) { assert.deepEqual(a.nodes,b.nodes); assert.deepEqual(a.links,b.links); }
    try {
        await page.goto(origin); await ready();
        await require('./course-driver.cjs')(page,{check,cmd,lesson,evidence:out,saved:async p=>check(JSON.stringify(row.project)===JSON.stringify(p),'capacity project round-trips through persistence')});
        check(errors.length===0 && external.length===0,'operations editing has no browser exceptions or external requests');fs.writeFileSync(path.join(out,'browser-result.json'),JSON.stringify({passed:true,checks,errors,external,requests},null,2));
    } catch(error) {await page.screenshot({path:path.join(out,'failure.png'),fullPage:true});fs.writeFileSync(path.join(out,'browser-result.json'),JSON.stringify({passed:false,error:error.stack,checks,errors,status:await $('[data-status]').textContent().catch(()=>page.locator('[data-network-lab]').textContent())},null,2));throw error;}
})().catch(error=>{console.error(error);process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();server.close();});
