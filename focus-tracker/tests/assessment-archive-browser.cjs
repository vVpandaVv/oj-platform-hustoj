'use strict';
const assert = require('node:assert/strict');
const fs = require('node:fs');
const path = require('node:path');
const net = require('node:net');
const { spawn } = require('node:child_process');
const { chromium } = require(process.env.PLAYWRIGHT_MODULE_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const evidence = process.env.FOCUS_ARCHIVE_EVIDENCE || path.join(root, '_notes/verification/assessment-archive-student-visibility-20261206/focus/browser');
fs.mkdirSync(evidence, { recursive: true });
const database = path.join(root, '_notes/tmp/focus-tracker-tests', 'archive-browser-' + process.pid + '.sqlite');
let server, browser, base, log = '', checks = 0;
const check = (condition, why) => { assert.ok(condition, why); checks++; };
const wait = ms => new Promise(resolve => setTimeout(resolve, ms));
async function api(url, body) {
    const response = await fetch(base + url, { method: body === undefined ? 'GET' : 'POST', headers: { 'Content-Type': 'application/json', 'X-WP-Nonce': 'focus-test-nonce' }, body: body === undefined ? undefined : JSON.stringify(body) });
    const data = await response.json(); assert.ok(response.ok, JSON.stringify(data)); return data;
}
(async () => {
    const port = await new Promise(resolve => { const socket = net.createServer(); socket.listen(0, '127.0.0.1', () => { const port = socket.address().port; socket.close(() => resolve(port)); }); });
    base = 'http://127.0.0.1:' + port;
    server = spawn(process.env.PHP_BINARY || 'D:/php/php.exe', ['-S', '127.0.0.1:' + port, path.join(__dirname, 'http-fixture.php')], { cwd: root, env: { ...process.env, FOCUS_TRACKER_TEST_DB: database }, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
    server.stdout.on('data', data => { log += data; }); server.stderr.on('data', data => { log += data; });
    for (let attempt = 0; attempt < 150; attempt++) { try { await api('/__test/state'); break; } catch (error) { if (attempt === 149) throw error; await wait(50); } }
    browser = await chromium.launch({ headless: true, executablePath: process.env.PLAYWRIGHT_CHROMIUM_EXECUTABLE || 'C:/Program Files/Google/Chrome/Application/chrome.exe' });
    const states = [];
    for (const [width, scheme] of [[1440, 'light'], [390, 'light'], [390, 'dark'], [320, 'dark']]) {
        await api('/__test/reset', {}); await api('/__test/check-config', { reset: true, scenario: 'unavailable' });
        const activity = await api('/__test/activity', { name: '보관과 복원 확인', startOffsetMs: -1000, endOffsetMs: 60000 });
        const context = await browser.newContext({ viewport: { width, height: 1000 }, colorScheme: scheme });
        const page = await context.newPage(); const errors = [];
        page.on('pageerror', error => errors.push(error.message));
        await page.goto(base + '/__test/dashboard');
        const button = () => page.locator('[data-archive-id="' + activity.id + '"]');
        await button().waitFor(); check(await button().textContent() === '보관', 'Native activity exposes archive action');
        if (width === 1440) {
            const payloads = []; let lost = false;
            await page.route('**/activities/' + activity.id + '/archive', async route => {
                payloads.push(route.request().postDataJSON());
                if (!lost) { lost = true; const response = await route.fetch(); check(response.ok(), 'First archive actually committed before its response was lost'); await route.abort(); }
                else await route.continue();
            });
            await button().click(); await page.getByText('같은 버튼으로 다시 시도하세요.', { exact: false }).waitFor();
            check(await button().isEnabled() && await button().textContent() === '보관', 'Lost response preserves retry action');
            await button().click(); await button().filter({ hasText: '보관 해제' }).waitFor();
            check(payloads.length === 2 && JSON.stringify(payloads[0]) === JSON.stringify(payloads[1]), 'Retry retains the exact command and revision');
            await page.unroute('**/activities/' + activity.id + '/archive');
        } else {
            await button().focus(); await page.keyboard.press('Enter'); await button().filter({ hasText: '보관 해제' }).waitFor();
        }
        const saved = (await api('/wp-json/focus-tracker/v1/activities')).find(item => item.id === activity.id);
        check(saved.archived === true && saved.archiveRevision === 1, 'Server read confirms archive once');
        const badge = page.locator('[data-activity-id="' + activity.id + '"] .ojp-status-badge');
        check(await badge.textContent() === '보관', 'Clock refresh preserves archive status badge');
        const overflow = await page.evaluate(() => ({ width: innerWidth, total: document.documentElement.scrollWidth, layout: [...document.querySelectorAll('.ftk-workspace,.ojp-assessment-steps,.ftk-section,.ojp-table-wrap')].filter(node=>node.getBoundingClientRect().width>0).map(node=>[node.className,node.getBoundingClientRect().width,getComputedStyle(node).overflow,getComputedStyle(node).maxWidth]), nodes: [...document.querySelectorAll('body *')].filter(node => node.getBoundingClientRect().right > innerWidth + 2).slice(0, 12).map(node => [node.tagName,node.className,Math.round(node.getBoundingClientRect().width),node.outerHTML.slice(0,300)]) }));
        check(overflow.total <= overflow.width + 2, 'Page stays within narrow viewport: ' + JSON.stringify(overflow));
        check(await page.locator('.ftk-activity-table td:first-child').evaluate(node => node.getBoundingClientRect().width >= 180), 'Activity title retains readable width inside table scrolling');
        const bounds = await button().boundingBox(); check(bounds.width >= 70 && bounds.height >= 30, 'Archive restore action retains a readable target');
        await page.screenshot({ path: path.join(evidence, width + '-' + scheme + '-actions.png'), fullPage: true });
        await page.locator('.ftk-activity-table').evaluate(node => { node.closest('.ojp-table-wrap').scrollLeft = 0; });
        await page.screenshot({ path: path.join(evidence, width + '-' + scheme + '-archived.png'), fullPage: true });
        await button().click(); await button().filter({ hasText: /^보관$/ }).waitFor();
        const restored = (await api('/wp-json/focus-tracker/v1/activities')).find(item => item.id === activity.id);
        check(restored.archived === false && restored.archiveRevision === 2, 'Restore retains the activity and updates only archive revision');
        check(await button().evaluate(node => document.activeElement === node), 'Action restores keyboard focus after rerender');
        check(errors.length === 0, 'No uncaught UI errors: ' + errors.join('; '));
        states.push({ width, scheme, activityId: activity.id, bounds }); await context.close();
    }
    fs.writeFileSync(path.join(evidence, 'results.json'), JSON.stringify({ checks, states }, null, 2));
    console.log('Focus archive browser: ' + checks + ' checks passed (real archive/restore, lost response retry, keyboard focus, narrow screens and themes).');
})().catch(error => { console.error(error.stack); process.exitCode = 1; }).finally(async () => {
    fs.writeFileSync(path.join(evidence, 'server.log'), log);
    if (browser) await browser.close();
    if (server && server.exitCode === null) { server.kill(); await new Promise(resolve => server.once('exit', resolve)); }
    for (const suffix of ['', '-journal', '-wal', '-shm']) { try { fs.unlinkSync(database + suffix); } catch (error) { if (error.code !== 'ENOENT') throw error; } }
});
