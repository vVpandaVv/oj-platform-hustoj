const {platformAsset}=require('./platform-fixture.cjs');
const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const fs = require('node:fs'), path = require('node:path'), http = require('node:http'), assert = require('node:assert/strict');
const {execFileSync} = require('node:child_process');
const root = path.resolve(__dirname, '..'), out = process.env.OJNL_TEST_OUTPUT || path.resolve(root, '../_notes/verification/oj-network-lab-capacity-2026-11-18/group');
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
    async function selectedCount(count) { await page.waitForFunction(n=>document.querySelectorAll('[data-node].is-selected').length===n,count); }
    async function undo() { await $('[data-topology-undo]').click(); await ready(); }
    async function redo() { await $('[data-topology-redo]').click(); await ready(); }
    function sameGraph(a,b) { assert.deepEqual(a.nodes,b.nodes); assert.deepEqual(a.links,b.links); }
    try {
        await page.addInitScript(()=>{const NativeWorker=window.Worker;window.Worker=class extends NativeWorker{constructor(...args){super(...args);window.networkTestWorker=this;}};});
        await page.goto(origin); await ready(); const initial=await exportProject();
        await $('[data-node="n1"]').click(); await $('[data-node="n3"]').click({modifiers:['Shift']}); await selectedCount(2);
        check(await $('[data-selection-label]').textContent()==='2개 장비 선택' && await $('[data-selection] [data-ui-view="device"]').isHidden(), 'Shift click builds a group and shows group actions');
        await $('[data-node="n4"]').click({modifiers:['Control']}); await selectedCount(3); await $('[data-node="n4"]').click({modifiers:['Control']}); await selectedCount(2); check(true,'Ctrl click toggles one device without changing the rest of the group');
        await move('[data-node="n1"] .nl-node-symbol',55,35); const moved=await exportProject(), a=initial.nodes.find(n=>n.id==='n1'),b=initial.nodes.find(n=>n.id==='n3'),a2=moved.nodes.find(n=>n.id==='n1'),b2=moved.nodes.find(n=>n.id==='n3');
        check(a2.x!==a.x && a2.x-a.x===b2.x-b.x && a2.y-a.y===b2.y-b.y && moved.nodes.find(n=>n.id==='n2').x===initial.nodes.find(n=>n.id==='n2').x, 'group drag preserves offsets and leaves unselected devices in place');
        await undo(); sameGraph(await exportProject(),initial); await selectedCount(2); await redo(); sameGraph(await exportProject(),moved); check(true,'one undo and redo restores the entire group movement');
        await move('[data-node="n1"] .nl-node-symbol',-3000,-2000); const bounded=await exportProject(), pair=bounded.nodes.filter(n=>['n1','n3'].includes(n.id)); check(Math.min(...pair.map(n=>n.x))===0 && Math.min(...pair.map(n=>n.y))===0 && pair[1].x-pair[0].x===b.x-a.x && pair[1].y-pair[0].y===b.y-a.y,'group movement clamps at bounds without compressing the layout'); await undo();
        await $('[data-zoom="fit"]').click(); const beforeCancel=await exportProject(); await move('[data-node="n1"] .nl-node-symbol',35,25,true); sameGraph(await exportProject(),beforeCancel); await selectedCount(2); check(true,'Escape cancels every device in a group drag and keeps the selection');
        const liveBox=await $('[data-node="n1"] .nl-node-symbol').boundingBox();await page.mouse.move(liveBox.x+liveBox.width/2,liveBox.y+liveBox.height/2);await page.mouse.down();await page.mouse.move(liveBox.x+liveBox.width/2+40,liveBox.y+liveBox.height/2+30,{steps:6});await $('[data-action="save"]').evaluate(el=>el.click());await page.waitForFunction(()=>document.querySelector('[data-remote]').textContent.startsWith('서버 저장됨'));sameGraph(row.project,moved);await page.keyboard.press('Escape');await page.mouse.up();check(true,'saving during an unfinished group drag persists committed coordinates only');
        await $('[data-delete-selected]').click(); await $('[data-dialog] button[value="cancel"]').click(); sameGraph(await exportProject(),moved); check(true,'canceling group delete changes no devices or cables');
        await $('[data-delete-selected]').click(); await page.evaluate(()=>{window.networkTestWorker.postMessage({type:'batch',node:'n1',lines:['ip addr flush dev eth0','ip addr add 192.168.10.55/24 dev eth0'],autoplay:false});document.querySelector('[data-dialog] button[value="ok"]').click();});
        await page.waitForFunction(()=>document.querySelectorAll('[data-node]').length===2); await ready(); const deleted=await exportProject(); check(deleted.nodes.length===2 && deleted.links.length===1 && deleted.nodes.some(n=>n.id==='n2') && deleted.nodes.some(n=>n.id==='n4'),'one group delete removes selected nodes and all incident cables');
        await undo(); const restored=await exportProject(); check(restored.nodes.length===4 && restored.links.length===3 && restored.nodes.find(n=>n.id==='n1').interfaces[0].address==='192.168.10.55/24','delete undo restores cables and the latest CLI settings acknowledged by the worker'); await selectedCount(2);
        await redo(); await page.waitForFunction(()=>document.querySelectorAll('[data-node]').length===2); await undo(); check((await exportProject()).nodes.find(n=>n.id==='n1').interfaces[0].address==='192.168.10.55/24','redo delete and undo again retain device configuration');
        await terminal(); await $('[data-terminal-node]').selectOption('n1'); await cmd('ping 192.168.10.20','1 transmitted, 1 received'); check(true,'restored nodes and cables still carry simulated packets');
        await lesson('lan'); await $('[data-select-mode]').click();
        const [c,d,mapRect]=await page.evaluate(()=>['[data-node="n3"] .nl-node-symbol','[data-node="n4"] .nl-node-symbol','[data-map]'].map(s=>{const r=document.querySelector(s).getBoundingClientRect();return{x:r.x,y:r.y,width:r.width,height:r.height};}));
        const left=Math.min(c.x,d.x)-65,top=Math.max(mapRect.y+4,Math.min(c.y,d.y)-70),right=Math.max(c.x+c.width,d.x+d.width)+55,bottom=Math.min(mapRect.y+mapRect.height-4,Math.max(c.y+c.height,d.y+d.height)+55);
        await page.mouse.move(left,top);await page.mouse.down();await page.mouse.move(right,bottom,{steps:10});await page.mouse.up();await selectedCount(2);check(await $('[data-node="n3"]').getAttribute('aria-pressed')==='true' && await $('[data-node="n4"]').getAttribute('aria-pressed')==='true','selection tool draws a rectangle and selects intersecting devices');
        await page.screenshot({path:path.join(out,'01-group-selection.png'),fullPage:true,animations:'disabled'});
        await $('[data-map]').focus();await page.keyboard.press('Control+a');await selectedCount(4);check(true,'Ctrl+A selects all diagram devices');
        await $('[data-map]').focus();await page.keyboard.press('Delete');await $('[data-dialog] button[value="ok"]').click();await page.waitForFunction(()=>document.querySelectorAll('[data-node]').length===0);await undo();await page.waitForFunction(()=>document.querySelectorAll('[data-node]').length===4);check((await exportProject()).links.length===3,'Delete and one undo restore a complete topology');
        await $('[data-node="n1"]').focus();await page.keyboard.press('Shift+Space');await selectedCount(3);check(true,'Shift+Space supports keyboard selection toggling');
        await $('[data-select-mode]').click(); await lesson('empty');await add('pc');await close();await cmd('ip addr add 10.20.30.1/24 dev eth0','ip addr add');const created=await exportProject();
        await undo();await page.waitForFunction(()=>document.querySelectorAll('[data-node]').length===0);check(true,'undo includes device creation');await redo();const recreated=await exportProject();sameGraph(recreated,created);check(true,'redo creation restores the latest address and settings');
        await add('server');await close();await $('[data-map]').focus();await page.keyboard.press('Control+a');await selectedCount(2);await $('[data-delete-selected]').click();await $('[data-dialog] button[value="ok"]').click();await page.waitForFunction(()=>document.querySelectorAll('[data-node]').length===0);
        await add('pc');await close();check((await exportProject()).nodes[0].interfaces[0].address==='','a newly added reused ID starts with its own clean configuration');await undo();await page.waitForFunction(()=>document.querySelectorAll('[data-node]').length===0);await undo();const old=await exportProject();check(old.nodes.length===2 && old.nodes[0].interfaces[0].address==='10.20.30.1/24' && old.nodes[1].type==='server','undo through reused IDs restores the correct older devices');
        await lesson('lan');await page.setViewportSize({width:390,height:844});await $('[data-zoom="fit"]').click();await $('[data-select-mode]').click();await $('[data-map]').click({position:{x:3,y:3}});
        await $('[data-node="n1"]').click();await $('[data-node="n3"]').click();await selectedCount(2);await move('[data-node="n1"] .nl-node-symbol',20,20);check((await exportProject()).nodes[0].x!==initial.nodes[0].x,'multi-select mode supports modifier-free mobile group movement');
        check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth),'mobile group controls stay inside the page');await page.screenshot({path:path.join(out,'02-mobile-group.png'),fullPage:true,animations:'disabled'});
        await $('[data-action="save"]').click();await page.waitForFunction(()=>document.querySelector('[data-remote]').textContent.startsWith('서버 저장됨'));check(row.project.nodes.length===4,'group-edited topology persists through server save');await page.reload();await ready();check(await $('[data-topology-undo]').isDisabled() && await $('[data-node]').count()===4,'reload restores the topology and starts fresh session history');
        check(errors.length===0 && external.length===0,'group editing has no browser exceptions or external image requests');fs.writeFileSync(path.join(out,'browser-result.json'),JSON.stringify({passed:true,checks,errors,external,requests},null,2));
    }catch(error){await page.screenshot({path:path.join(out,'failure.png'),fullPage:true,animations:'disabled'});fs.writeFileSync(path.join(out,'browser-result.json'),JSON.stringify({passed:false,error:error.stack,checks,errors,status:await $('[data-status]').textContent().catch(()=>''),terminal:await $('[data-terminal]').textContent().catch(()=> '')},null,2));throw error;}
})().catch(error=>{console.error(error);process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();server.close();});
