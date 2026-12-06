const {chromium} = require(process.env.PLAYWRIGHT_MODULE || 'C:/Users/user/.cache/codex-runtimes/codex-primary-runtime/dependencies/node/node_modules/playwright');
const {spawn} = require('node:child_process');
const fs = require('node:fs'), path = require('node:path'), assert = require('node:assert/strict');
const evidence = path.resolve(__dirname, '../../_notes/verification/readcontents-integration-2026-11-19/simulator');
const checks = [], errors = [];
const server = spawn(process.execPath, [path.join(__dirname, 'student-walkthrough-server.cjs')], {env: {...process.env, PORT: '0'}, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe']});
let browser;
const origin = new Promise((resolve, reject) => {
    server.stdout.on('data', data => { const match = String(data).match(/http:\/\/127\.0\.0\.1:\d+/); if (match) resolve(match[0]); });
    server.stderr.on('data', data => reject(Error(String(data))));
    server.on('error', reject); server.on('exit', code => { if (code) reject(Error('Fixture exited: '+code)); });
});
const check = (ok, label) => { assert(ok, label); checks.push(label); console.log('OK '+label); };
(async () => {
    fs.mkdirSync(evidence, {recursive:true});
    const base = await origin;
    browser = await chromium.launch({headless:true, executablePath:'C:/Program Files/Google/Chrome/Application/chrome.exe'});
    const context = await browser.newContext({viewport:{width:1440,height:1000}}), page = await context.newPage();
    page.setDefaultTimeout(15000); page.on('pageerror', e => errors.push(e.message));
    const $ = selector => page.locator(selector), dialog = $('[data-course-dialog]');
    const ready = async () => $('[data-ui-view="add"]:not(:disabled)').waitFor({state:'attached'});
    const records = () => page.evaluate(async () => {
        const databases = await indexedDB.databases(), db = await new Promise((resolve,reject) => {const r=indexedDB.open(databases[0].name);r.onsuccess=()=>resolve(r.result);r.onerror=reject;});
        const result = await new Promise((resolve,reject) => {const r=db.transaction('drafts').objectStore('drafts').openCursor(),rows=[];r.onsuccess=()=>{const c=r.result;if(c){rows.push({key:c.key,value:c.value});c.continue();}else resolve(rows);};r.onerror=reject;});db.close();return result;
    });
    await page.goto(base); await ready();
    await page.waitForFunction(async () => {const d=await indexedDB.databases();return d.length>0;});
    await page.waitForTimeout(800); // Let the initial workspace's scheduled draft write finish before seeding.
    await page.evaluate(async () => {const [{name}]=await indexedDB.databases();const db=await new Promise(resolve=>{const r=indexedDB.open(name);r.onsuccess=()=>resolve(r.result);});await new Promise(resolve=>{const tx=db.transaction('drafts','readwrite');tx.objectStore('drafts').put({marker:'main-workspace'},'current');tx.oncomplete=resolve;});db.close();});
    const courses = await page.evaluate(async () => {const m=await import('/resources/js/operations-course.js');return m.OPERATIONS_COURSES.map(c=>({id:c.id,title:c.title,step:c.steps[0].title}));});
    for (const c of courses) {
        await page.goto(`${base}/oj-addons/oj-network-lab/learn?course=${c.id}`);await ready();await dialog.waitFor();
        check(await $('[data-course-title]').textContent()===c.title && await $('[data-course-step-title]').textContent()===c.step, `${c.id}: direct URL opens exact first-step modal`);
        check(await $('[data-command]').inputValue()==='' && !(await $('[data-terminal]').textContent()).includes('demo-network'), `${c.id}: no command or credential auto-submission`);
    }
    check((await records()).find(r=>r.key==='current').value.marker==='main-workspace','all linked course loads preserve ordinary current draft');
    await page.goto(`${base}/?course=ssh`);await ready();await dialog.waitFor();
    await $('[data-course-next]').click();await dialog.locator('[data-course-command="1"]').click();
    check((await $('[data-course-notice]').textContent()).includes('Password:'),'deeplink cannot stage a password before an authentication prompt');
    await page.screenshot({path:path.join(evidence,'course-url-desktop.png'),fullPage:true});
    await page.setViewportSize({width:390,height:844});
    check(await page.evaluate(()=>document.documentElement.scrollWidth<=innerWidth&&document.querySelector('[data-course-body]').scrollWidth<=document.querySelector('[data-course-body]').clientWidth),'course URL modal fits a 390px viewport');
    await page.screenshot({path:path.join(evidence,'course-url-mobile.png'),fullPage:true});
    await $('[data-course-close]').click();
    await page.waitForFunction(()=>document.querySelector('[data-local]').textContent.includes('저장됨'));
    check((await records()).some(r=>r.key.startsWith('course:ssh:backup:')&&r.value.context==='course:ssh'),'course draft has isolated context and backup key');
    await $('[data-ui-view="project"]').click();await $('[data-action="local-clear"]').click();await $('[data-dialog]').waitFor();await $('[data-dialog] button[value="ok"]').click();
    await page.waitForFunction(()=>document.querySelector('[data-local]').textContent.includes('삭제'));
    const afterClear=await records();
    check(afterClear.find(r=>r.key==='current').value.marker==='main-workspace'&&afterClear.some(r=>r.key.startsWith('course:ha:backup:'))&&!afterClear.some(r=>r.key.startsWith('course:ssh:backup:')),'course delete preserves ordinary current draft and another course backup');
    for (const query of ['course=ssh&course=ha','course=unknown&scenario=lan','course=ssh&scenario=lan&scenario=lan']) {
        await page.goto(`${base}/?${query}`);await ready();
        check(!(await dialog.isVisible())&&(await $('[data-status]').textContent()).includes('찾지 못해'),'invalid or duplicate selectors never launch a course: '+query);
    }
    await page.goto(`${base}/?exercise=l02&course=ha&scenario=broken`);await ready();
    check(!(await dialog.isVisible())&&(await $('[data-goal]').textContent()).startsWith('L02'),'exercise retains priority over course and scenario');
    await page.goto(`${base}/?course=addressing`);await ready();await dialog.waitFor();await $('[data-course-close]').click();
    await $('[data-dock-tab="terminal"]').click();
    async function command(node,line,expected){await $('[data-terminal-node]').selectOption(node);await $('[data-action="clear-terminal"]').click();await $('[data-command]').fill(line);await $('[data-command]').press('Enter');await page.waitForFunction(text=>document.querySelector('[data-terminal]').textContent.includes(text),expected);await page.waitForFunction(()=>document.querySelector('[data-clock]').textContent.includes('대기 0'));return $('[data-terminal]').textContent();}
    await command('n1','dhclient eth0','DHCPACK');
    await command('n1','dig +tcp web.ops @198.51.100.20','IN A 198.51.100.20');
    for(const line of ['nft add table inet filter','nft add chain inet filter input { type filter hook input priority 0; policy accept; }','nft add rule inet filter input tcp dport 53 drop'])await command('n4',line,line);
    await command('n1','dig web.ops @198.51.100.20','IN A 198.51.100.20');
    await command('n1','dig +tcp web.ops @198.51.100.20','TCP 응답 시간 초과');
    await command('n4','nft delete rule inet filter input handle 1','nft delete rule');
    await command('n1','dig +tcp web.ops @198.51.100.20','IN A 198.51.100.20');
    check(true,'Worker CLI DNS TCP succeeds, fails with TCP-only filter while UDP succeeds, then recovers');
    check(errors.length===0,'real shipped UI and Worker have no browser exceptions');
    fs.writeFileSync(path.join(evidence,'launch-browser-result.json'),JSON.stringify({passed:true,checks,errors},null,2));
})().catch(error=>{fs.writeFileSync(path.join(evidence,'launch-browser-result.json'),JSON.stringify({passed:false,checks,errors,error:error.stack},null,2));console.error(error);process.exitCode=1;}).finally(async()=>{if(browser)await browser.close();server.kill();});
