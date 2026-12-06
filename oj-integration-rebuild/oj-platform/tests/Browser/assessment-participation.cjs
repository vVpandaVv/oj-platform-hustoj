'use strict';
const { spawn } = require('node:child_process');
const fs = require('node:fs');
const path = require('node:path');
const assert = require('node:assert/strict');
const { chromium } = require(process.env.PLAYWRIGHT_PATH || 'playwright');
const root = path.resolve(__dirname, '../..');
const output = path.resolve(process.argv[2] || path.join(root, 'tests/.artifacts/assessment-participation'));
fs.mkdirSync(output, { recursive: true });
const php = spawn(process.env.PHP_BINARY || 'D:/php/php.exe', ['-d', 'extension=pdo_sqlite', path.join(root, 'tests/Visual/assessment-participation-render.php')], { cwd: root, stdio: ['pipe', 'pipe', 'pipe'] });
let buffer = '', stderr = '', checks = 0, pending = [], browser;
php.stderr.on('data', data => { stderr += data; });
php.stdout.on('data', data => { buffer += data; while (buffer.includes('\n')) { const i = buffer.indexOf('\n'), line = buffer.slice(0, i); buffer = buffer.slice(i + 1); const next = pending.shift(); if (next) { try { next.resolve(JSON.parse(line)); } catch (e) { next.reject(new Error(line)); } } } });
php.on('exit', code => { if (code) pending.splice(0).forEach(p => p.reject(new Error(stderr))); });
function fixture(request) { return new Promise((resolve, reject) => { pending.push({ resolve, reject }); php.stdin.write(JSON.stringify(request) + '\n'); }); }
function check(value, message) { assert.ok(value, message); ++checks; }
const errors = [], requests = [], geometry = [];
(async () => {
    browser = await chromium.launch({ executablePath: process.env.CHROME_BINARY || 'C:/Program Files/Google/Chrome/Application/chrome.exe', headless: true });
    let holdSave = false, releaseSave;
    async function context(actor) {
        const ctx = await browser.newContext({ viewport: { width: 1440, height: 1000 }, hasTouch: true, isMobile: true });
        await ctx.route('**/*', async route => {
            const r = route.request(), u = new URL(r.url());
            if (u.pathname.startsWith('/resources/')) {
                const file = path.resolve(root, '.' + decodeURIComponent(u.pathname));
                if (!file.startsWith(root + path.sep) || !fs.existsSync(file)) return route.fulfill({ status: 404, body: '' });
                const ext = path.extname(file); return route.fulfill({ contentType: ext === '.js' ? 'text/javascript' : ext === '.css' ? 'text/css' : ext === '.svg' ? 'image/svg+xml' : 'application/octet-stream', body: fs.readFileSync(file) });
            }
            if (u.pathname === '/favicon.ico') return route.fulfill({ status: 204, body: '' });
            let parsed; try { parsed = JSON.parse(r.postData() || '{}'); } catch (_) {}
            requests.push({ actor, path: u.pathname, action: parsed && parsed.action });
            const response = await fixture({ actor, url: r.url(), body: r.postData() });
            if (holdSave && parsed && parsed.action === 'savePolicy') { holdSave = false; await new Promise(resolve => { releaseSave = resolve; }); }
            await route.fulfill(response);
        });
        return ctx;
    }
    const teacher = await context(5), page = await teacher.newPage(); page.on('pageerror', e => errors.push(e.message));
    const touch = await teacher.newCDPSession(page);
    await page.goto('https://participation.test/teacher');
    await page.getByRole('button', { name: '참여 규칙 저장', exact: true }).waitFor();
    const settings = page.locator('.ojp-participation-settings');
    check(await page.getByLabel('이탈 관찰', { exact: true }).isChecked(), 'new recommended monitoring is visible');
    check(await page.getByLabel('평가 중 접근 범위', { exact: true }).inputValue() === 'selected', 'independent selected-resource control is visible');
    await page.getByRole('button', { name: '허용 자료·도구 선택', exact: true }).click();
    await page.getByLabel('지정 도구', { exact: true }).check(); await page.getByRole('button', { name: '선택 마치기', exact: true }).click();
    check(await settings.getByText('지정 도구', { exact: true }).isVisible(), 'selected typed resource retains human-readable title without URL text editing');
    await page.getByLabel('전체화면', { exact: true }).evaluate(n => { n.disabled = true; });
    holdSave = true; await page.getByRole('button', { name: '참여 규칙 저장', exact: true }).click();
    await page.waitForFunction(() => document.querySelector('.ojp-participation-settings__fields').getAttribute('aria-busy') === 'true');
    check(await settings.locator('button,input,select').evaluateAll(nodes => nodes.every(n => n.disabled)), 'pending settings save locks inputs and buttons');
    await new Promise(resolve => { const tick = () => releaseSave ? resolve() : setTimeout(tick, 20); tick(); }); releaseSave();
    await page.getByText('참여 규칙을 저장했습니다.', { exact: false }).waitFor();
    check(await page.getByLabel('전체화면', { exact: true }).isDisabled(), 'original disabled state restored after request');
    await page.getByLabel('전체화면', { exact: true }).evaluate(n => { n.disabled = false; });
    const pin = await fixture({ actor: 5, command: 'pin' }); check(pin.status === 200, 'actual SQL policy pinned before native publish');
    for (const width of [1440, 768, 390, 320]) {
        await page.setViewportSize({ width, height: 900 });
        for (const theme of ['light', 'dark']) {
            // Chromium screenshot restores touch emulation on this installed browser build.
            await touch.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 1 });
            await page.evaluate(t => { document.documentElement.dataset.ojpScheme = t; }, theme);
            check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), width + '/' + theme + ' no horizontal overflow');
            const metrics = await settings.evaluate(n => ({ width: n.getBoundingClientRect().width, coarse: matchMedia('(pointer:coarse)').matches, font: getComputedStyle(n).fontFamily, buttons: Array.from(n.querySelectorAll('button')).filter(b => b.getClientRects().length).map(b => ({ height: b.getBoundingClientRect().height, border: getComputedStyle(b).borderTopStyle })) }));
            geometry.push({ width, theme, ...metrics });
            check(metrics.coarse && metrics.buttons.every(b => b.height >= 43.5 && b.border !== 'outset'), width + '/' + theme + ' common paint and coarse 44px controls');
            await page.screenshot({ path: path.join(output, 'settings-' + width + '-' + theme + '.png'), fullPage: true });
        }
    }
    const student = await context(7), s = await student.newPage(); s.on('pageerror', e => errors.push(e.message));
    await s.goto('https://participation.test/student');
    check(await s.locator('.ojp-participation-banner').count() === 0, 'reading start page does not start participation');
    await s.getByRole('button', { name: '평가 시작', exact: true }).click(); await s.locator('.ojp-participation-banner').waitFor();
    check(await s.evaluate(async () => { const result = await OJP.participation.preflight({ source: 'fixture', assignment: 'assessment:1', deployment: 'deployment:1' }); return typeof result.fullscreenSupported === 'boolean'; }), 'actual active preflight reads only its own policy through runtime guard');
    check(await s.evaluate(async () => { try { await OJP.participation.request('policy', { scope: { source: 'fixture', assignment: 'assessment:1', deployment: 'other' } }); return false; } catch (e) { return e.status === 423; } }), 'active policy read of another scope remains blocked');
    check(await s.getByLabel('답안').inputValue() === '기존 작성 내용', 'native answer unchanged after common begin');
    check(await s.evaluate(async () => (await fetch('/blocked')).status) === 423, 'actual active lease rejects unrelated direct route');
    const focusResult = async () => JSON.parse((await fixture({ actor: 5, url: 'https://participation.test/participation', body: JSON.stringify({ source: 'fixture', action: 'monitor', payload: { scope: { source: 'fixture', assignment: 'assessment:1', deployment: 'deployment:1' } } }) })).body).items[0].focus;
    const beforeTool = await focusResult();
    await s.evaluate(async () => {
        const state = await OJP.participation.request('state', {}), p = state.participation, frame = document.createElement('iframe'); frame.id = 'native-tool'; frame.src = '/tool-frame';
        const loaded = new Promise(resolve => { frame.onload = resolve; }); document.querySelector('main').append(frame);
        window.nativeToolValidationCalls = 0; window.nativeToolVerified = false;
        OJP.participation.registerToolFrame(frame, { participationId: p.id, resource: p.toolFrames[0].resource, origin: location.origin, validateMessage(data) { ++window.nativeToolValidationCalls; const valid = data.id === 'issued-response' && data.project && data.project.header.id === 'issued-project'; if (valid) window.nativeToolVerified = true; return Boolean(valid); } });
        await loaded; window.postMessage({ id: 'issued-response', project: { header: { id: 'issued-project' } } }, location.origin);
    });
    await s.waitForTimeout(80); check(await s.evaluate(() => nativeToolValidationCalls === 0 && !nativeToolVerified), 'tool hook ignores protocol lookalike from wrong window');
    await s.evaluate(() => document.querySelector('#native-tool').contentWindow.postMessage({ id: 'issued-response' }, location.origin)); await s.waitForFunction(() => nativeToolVerified);
    await s.frameLocator('#native-tool').getByRole('button', { name: '원 도구 조작' }).click(); await s.waitForTimeout(150);
    const afterTool = await focusResult(); check(afterTool.departures === beforeTool.departures && afterTool.state === 'tool_pending', 'real verified iframe focus is tool uncertainty without a new departure');
    await s.getByLabel('답안').click(); await s.evaluate(() => document.querySelector('#native-tool').remove());
    await s.evaluate(() => { window.dispatchEvent(new Event('blur')); document.dispatchEvent(new Event('visibilitychange')); window.dispatchEvent(new Event('focus')); });
    await page.setViewportSize({ width: 1440, height: 1000 });
    await page.getByRole('button', { name: '관측 기록', exact: true }).waitFor();
    const details = page.getByRole('button', { name: '관측 기록', exact: true }); await details.focus();
    const focused = await details.evaluate(n => { n.dataset.identity = 'stable'; return true; });
    await page.waitForTimeout(3300);
    check(focused && await details.evaluate(n => n === document.activeElement && n.dataset.identity === 'stable'), 'monitor polling preserves focused button DOM');
    await details.click(); check(await page.getByRole('dialog').isVisible(), 'observation details use real modal'); await page.keyboard.press('Escape');
    check(await details.evaluate(n => n === document.activeElement), 'modal Escape returns focus');
    const row = page.locator('.ojp-participation-monitor__row').first();
    check((await row.boundingBox()).height <= 150, 'desktop monitor aligns one compact row');
    await page.screenshot({ path: path.join(output, 'monitor-desktop.png'), fullPage: true });
    await page.setViewportSize({ width: 390, height: 900 }); await touch.send('Emulation.setTouchEmulationEnabled', { enabled: true, maxTouchPoints: 1 });
    check(await page.evaluate(() => document.documentElement.scrollWidth <= innerWidth + 1), 'mobile monitor has no horizontal clipping');
    await page.screenshot({ path: path.join(output, 'monitor-390.png'), fullPage: true });
    await s.getByRole('button', { name: '참여 복구·관리', exact: true }).click(); await s.getByText('본인 평가로 돌아가 계속하거나', { exact: false }).waitFor();
    check(await s.getByRole('button', { name: '참여 통제 해제', exact: true }).count() === 0, 'ordinary student recovery has no release control'); await s.keyboard.press('Escape');
    await fixture({ actor: 7, command: 'selfOwner' }); const beforeRecovery = JSON.parse((await fixture({ actor: 7, command: 'nativeSnapshot' })).body);
    await s.getByRole('button', { name: '참여 복구·관리', exact: true }).click(); await s.getByLabel('변경 사유').fill('본인 검토 종료'); await s.getByRole('button', { name: '참여 통제 해제', exact: true }).click();
    await s.waitForFunction(() => !document.querySelector('.ojp-participation-banner'));
    const afterRecovery = JSON.parse((await fixture({ actor: 7, command: 'nativeSnapshot' })).body);
    check(JSON.stringify(beforeRecovery) === JSON.stringify(afterRecovery) && await s.getByLabel('답안').inputValue() === '기존 작성 내용', 'self-owner exact recovery keeps native answer and original start time unchanged');
    check(await s.evaluate(async () => (await fetch('/blocked')).status) === 200, 'explicit authorized recovery releases access without teacher console bypass');
    await s.getByRole('button', { name: '최종 제출', exact: true }).click(); await fixture({ actor: 7, command: 'newAttempt' }); await s.getByRole('button', { name: '평가 시작', exact: true }).click(); await s.locator('.ojp-participation-banner').waitFor();
    const studentCount = requests.filter(r => r.actor === 7 && r.action === 'events').length;
    await fixture({ actor: 7, advance: 121 }); await s.evaluate(() => OJP.participation.refreshCurrent());
    await s.waitForFunction(() => !document.querySelector('.ojp-participation-banner'));
    check(await s.getByLabel('답안').inputValue() === '기존 작성 내용', 'fixed expiry destroys only collector, keeps answer');
    check(await s.evaluate(async () => (await fetch('/blocked')).status) === 200, 'fixed expiry releases server route control');
    await fixture({ actor: 7, url: 'https://participation.test/native/finish' }); await fixture({ actor: 7, command: 'newAttempt' }); await s.getByRole('button', { name: '평가 시작', exact: true }).click(); await s.locator('.ojp-participation-banner').waitFor();
    const latePid = await s.evaluate(async () => (await OJP.participation.request('state', {})).participation.id); await student.setOffline(true);
    const queued = await s.evaluate(() => { window.dispatchEvent(new Event('blur')); const records = JSON.parse(localStorage.getItem('ojp-participation-outbox:v1') || '[]'); const record = records.find(r => r.actor === 7); return record && { record, event: JSON.parse(localStorage.getItem(record.storage)).slice(-1)[0] }; });
    check(queued && queued.record.id === latePid, 'offline raw is durably bound to original actor participation and collector');
    await fixture({ actor: 7, url: 'https://participation.test/native/finish' }); await student.setOffline(false); await s.reload();
    let replayed = false; for (let retry = 0; retry < 30; retry++) { const events = JSON.parse((await fixture({ actor: 7, command: 'eventSnapshot', participationId: latePid })).body); if (events.some(e => e.id === queued.event.id)) { replayed = true; break; } await s.waitForTimeout(50); }
    check(replayed, 'finished-page reload replays exact old offline observation through original server authorization');
    check(await s.locator('.ojp-participation-banner').count() === 0, 'outbox recovery never creates native attempt or restarts collector');
    const beforeRemoval = requests.filter(r => r.actor === 5 && r.action === 'monitor').length;
    await page.locator('.ojp-participation-monitor').evaluate(n => n.remove()); await page.waitForTimeout(3400);
    check(requests.filter(r => r.actor === 5 && r.action === 'monitor').length === beforeRemoval, 'removed monitor stops orphan polling');
    check(errors.length === 0, 'no page errors'); check(stderr === '', 'no PHP stderr');
    fs.writeFileSync(path.join(output, 'results.json'), JSON.stringify({ status: 'passed', checks, geometry, errors, phpStderr: stderr, observedStudentRequests: studentCount, requests, limitations: ['WordPress transport is a local route fixture; production PHP runtime dispatch, SQL repository, service and document/shell/assets are real.', 'No operating-system enforcement or live student data.'] }, null, 2));
    console.log('PASS ' + checks + ' participation browser checks');
})().catch(error => { fs.writeFileSync(path.join(output, 'failure.json'), JSON.stringify({ error: error.stack, checks, geometry, errors, stderr }, null, 2)); console.error(error); process.exitCode = 1; }).finally(async () => { if (browser) await browser.close(); php.stdin.end(); php.kill(); });
