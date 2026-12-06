'use strict';
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..'), output = path.resolve(process.argv[2] || path.join(root, 'tests/.artifacts/participation-native'));
fs.mkdirSync(output, { recursive: true });
const php = spawn(process.env.PHP_BINARY || 'D:/php/php.exe', ['-d', 'extension=pdo_sqlite', path.join(root, 'tests/Visual/assessment-participation-native-render.php')], { cwd: root, stdio: ['pipe', 'pipe', 'pipe'] });
let buffer = '', stderr = '', pending = [], checks = 0, browser, childEnded = false; const errors = [], states = [];
php.stderr.on('data', d => { stderr += d; });
php.stdout.on('data', d => { buffer += d; while (buffer.includes('\n')) { const i = buffer.indexOf('\n'), line = buffer.slice(0, i); buffer = buffer.slice(i + 1); const p = pending.shift(); if (p) { try { p.resolve(JSON.parse(line)); } catch (e) { p.reject(new Error(line)); } } } });
php.on('exit', code => { childEnded = true; pending.splice(0).forEach(p => p.reject(new Error('PHP exited ' + code + ': ' + stderr))); });
function rpc(r) { return new Promise((resolve, reject) => { if (childEnded) return reject(new Error(stderr || 'PHP fixture exited')); pending.push({ resolve, reject }); php.stdin.write(JSON.stringify(r) + '\n'); }); }
function ok(v, label) { assert.ok(v, label); ++checks; }
async function context(actor) {
    const c = await browser.newContext({ viewport: { width: 1440, height: 1000 }, hasTouch: true, isMobile: true });
    await c.route('**/*', async route => { const r = route.request(), u = new URL(r.url());
        if (u.pathname.startsWith('/resources/')) { const p = path.resolve(root, '.' + u.pathname); if (!p.startsWith(root + path.sep) || !fs.existsSync(p)) return route.fulfill({ status: 404 }); return route.fulfill({ contentType: p.endsWith('.js') ? 'text/javascript' : p.endsWith('.css') ? 'text/css' : 'application/octet-stream', body: fs.readFileSync(p) }); }
        if (u.pathname === '/favicon.ico') return route.fulfill({ status: 204 });
        return route.fulfill(await rpc({ actor, url: r.url(), body: r.postData() }));
    }); return c;
}
(async () => {
    browser = await chromium.launch({ executablePath: process.env.CHROME_BINARY || 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
    const tc = await context(10), sc = await context(30), t = await tc.newPage(), s = await sc.newPage(); [t, s].forEach(p => p.on('pageerror', e => errors.push(e.message)));
    await t.goto('http://native.test/teacher'); await t.locator('.ojp-participation-settings').waitFor();
    await s.goto('http://native.test/classes/1/progress'); await s.getByRole('button', { name: '평가 시작', exact: true }).waitFor();
    ok(await s.evaluate(async () => (await fetch('/submit', { method: 'POST' })).status) === 409, 'actual native class submit denied before explicit start');
    const before = JSON.parse((await rpc({ actor: 30, url: '/snapshot' })).body);
    await s.getByRole('button', { name: '평가 시작', exact: true }).click(); await s.getByRole('button', { name: '평가 마치기', exact: true }).waitFor();
    ok(await s.locator('.ojp-participation-banner').count() === 1, 'one authoritative collector after native start reload');
    ok(await s.evaluate(async () => (await fetch('/submit', { method: 'POST' })).status) === 200, 'actual native class submit allowed after original start');
    await t.locator('.ojp-participation-monitor').evaluate(n => n.__ojpParticipationMonitor.refresh()); await t.getByRole('button', { name: '관측 기록', exact: true }).waitFor();
    const touch = await tc.newCDPSession(t);
    for (const width of [1440, 768, 390, 320]) for (const theme of ['light', 'dark']) {
        await t.setViewportSize({ width, height: 1000 }); await t.evaluate(v => OJP.theme.setScheme(v), theme);
        await touch.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 1 });
        const g = await t.evaluate(() => ({ width: innerWidth, scroll: document.documentElement.scrollWidth, coarse: matchMedia('(pointer:coarse)').matches, font: getComputedStyle(document.querySelector('[data-ojp-participation-settings] button')).fontFamily, ua: [...document.querySelectorAll('button')].filter(n => n.getClientRects().length && getComputedStyle(n).borderTopStyle === 'outset').map(n => n.textContent), short: [...document.querySelectorAll('.ojp-participation-settings button,.ojp-participation-monitor button')].filter(n => n.getClientRects().length && n.getBoundingClientRect().height < 43.5).map(n => n.textContent) }));
        states.push({ width, theme, geometry: g }); ok(g.scroll <= g.width + 1 && g.ua.length === 0 && g.coarse && g.short.length === 0, width + '/' + theme + ' native settings/monitor no clipping and painted coarse44 buttons');
        await t.screenshot({ path: path.join(output, 'teacher-' + width + '-' + theme + '.png'), fullPage: true });
    }
    await s.getByLabel('풀이 초안').fill('미전송 초안 보존'); await s.getByRole('button', { name: '평가 마치기', exact: true }).click(); await s.getByRole('dialog').waitFor(); await s.keyboard.press('Escape');
    ok(await s.getByLabel('풀이 초안').inputValue() === '미전송 초안 보존' && await s.getByRole('button', { name: '평가 마치기', exact: true }).evaluate(n => n === document.activeElement), 'finish cancel preserves draft and keyboard focus');
    const during = JSON.parse((await rpc({ actor: 30, url: '/snapshot' })).body); ok(during.native.status === 'active', 'cancel sends no finish native mutation');
    await s.getByRole('button', { name: '평가 마치기', exact: true }).click(); await s.getByRole('dialog').getByRole('button', { name: '평가 마치기', exact: true }).click(); await s.getByText('평가 참여를 마쳤습니다.', { exact: false }).waitFor();
    ok(await s.evaluate(async () => (await fetch('/submit', { method: 'POST' })).status) === 409, 'explicit native finish rejects later solutions');
    const after = JSON.parse((await rpc({ actor: 30, url: '/snapshot' })).body); ok(JSON.stringify(before.result) === JSON.stringify(after.result), 'start/finish never changes score approval/publication rows');
    await t.goto('http://native.test/teacher-contest'); await t.getByRole('button', { name: '현재 평가에 참여 규칙 적용', exact: true }).click(); await t.locator('.ojp-participation-settings').waitFor();
    await s.goto('http://native.test/contests/100'); await s.getByRole('button', { name: '평가 시작', exact: true }).click(); await s.getByText('진행 중인 대회에서만 평가를 시작할 수 있습니다.', { exact: true }).waitFor();
    ok(await s.locator('.ojp-participation-banner').count() === 0, 'native contest cannot start early even after teacher opt-in');
    await rpc({ actor: 30, advance: 101 }); await s.reload(); await s.getByRole('button', { name: '평가 시작', exact: true }).click(); await s.getByRole('button', { name: '평가 마치기', exact: true }).waitFor();
    ok(await s.evaluate(async () => (await fetch('/contest-submit', { method: 'POST' })).status) === 200, 'actual native contest original submission accepts after explicit begin');
    await s.getByRole('button', { name: '평가 마치기', exact: true }).click(); await s.getByRole('dialog').getByRole('button', { name: '평가 마치기', exact: true }).click(); await s.getByText('평가 참여를 마쳤습니다.', { exact: false }).waitFor();
    ok(await s.evaluate(async () => (await fetch('/contest-submit', { method: 'POST' })).status) === 409, 'explicit contest finish rejects later submission without changing contest clock');
    ok(errors.length === 0 && stderr === '', 'no page errors or PHP stderr');
    fs.writeFileSync(path.join(output, 'results.json'), JSON.stringify({ status: 'passed', checks, states, errors, phpStderr: stderr, limitations: ['Production ClassService, ClassProblemAssessment, ParticipationService, SQL repository and runtime dispatch are real; source catalog/user repositories are original test fixtures.', 'No operating WordPress data or operating-system enforcement.'] }, null, 2)); console.log('PASS ' + checks + ' native participation browser checks');
})().catch(e => { fs.writeFileSync(path.join(output, 'failure.json'), JSON.stringify({ error: e.stack, checks, states, stderr, errors }, null, 2)); console.error(e); process.exitCode = 1; }).finally(async () => { if (browser) await browser.close(); php.stdin.end(); php.kill(); });
