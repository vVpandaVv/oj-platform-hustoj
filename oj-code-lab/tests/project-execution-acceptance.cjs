// Local browser acceptance of the project notebook with real Pyodide (1.5.0).
// Uses tests/projects-browser-server.cjs (real page markup, in-memory REST);
// no WordPress, database or production site. Ace is covered by execution-acceptance.cjs.
const path = require('node:path'), crypto = require('node:crypto'), fs = require('node:fs');
const { spawn } = require('node:child_process');
const playwright = require(process.env.OCL_PLAYWRIGHT || 'playwright');
const root = path.resolve(__dirname, '..');
const port = Number(process.env.OCL_PROJECTS_PORT || 33441);
const origin = 'http://127.0.0.1:' + port;
const report = { status: 'running', engine: 'chromium', scope: 'Project notebook (format 3) with real Pyodide in Chromium; in-memory REST fixture only.', checks: [], errors: [], sourceSha256: {} };
for (const file of ['resources/js/lab.js', 'resources/js/project-lab.js', 'resources/js/project-common.js', 'resources/js/project-verify.js', 'resources/js/projects-admin.js', 'resources/css/lab.css', 'resources/css/projects.css', 'src/Addon/Notebook_Shell.php', 'src/Addon/Project_Pages.php']) {
    report.sourceSha256[file] = crypto.createHash('sha256').update(fs.readFileSync(path.join(root, file))).digest('hex');
}
const pass = label => { report.checks.push(label); console.log('PASS ' + label); };
const server = spawn(process.execPath, [path.join(__dirname, 'projects-browser-server.cjs')], { cwd: root, env: { ...process.env, OCL_PROJECTS_PORT: String(port) }, windowsHide: true, stdio: ['ignore', 'pipe', 'pipe'] });
let browser;
(async () => {
    await new Promise((resolve, reject) => { server.stdout.on('data', d => { if (String(d).includes('fixture')) resolve(); }); server.on('exit', () => reject(new Error('fixture exited'))); setTimeout(() => reject(new Error('fixture timeout')), 30000); });
    browser = await playwright.chromium.launch({headless: true, ...(process.env.OCL_BROWSER_EXECUTABLE ? {executablePath: process.env.OCL_BROWSER_EXECUTABLE} : {})});
    const page = await browser.newPage();
    const projectPath = '/api/my-projects/00000000-0000-4000-8000-000000000001';
    const writes = [];
    page.on('request', request => {
        if ([projectPath, projectPath + '/submissions'].includes(new URL(request.url()).pathname) && ['PUT', 'POST'].includes(request.method())) writes.push({kind:'request',method:request.method(),body:request.postDataJSON()});
    });
    page.on('response', response => {
        const request = response.request();
        if ([projectPath, projectPath + '/submissions'].includes(new URL(response.url()).pathname) && ['PUT', 'POST'].includes(request.method())) writes.push({kind:'response',method:request.method(),response});
    });
    page.on('pageerror', error => report.errors.push(String(error)));
    await page.goto(origin + '/project?id=00000000-0000-4000-8000-000000000001&real=1&host=public');
    if (!(await page.evaluate(() => window.crossOriginIsolated))) throw new Error('page is not cross-origin isolated');
    pass('project page is cross-origin isolated for the Python worker');
    await page.waitForFunction(() => document.querySelectorAll('[data-cell-id]').length === 4);
    if ((await page.locator('[data-field="submit-count"]').textContent()) !== '1 / 3회') throw new Error('fixture must start with exactly one existing submission');
    const locked = page.locator('[data-cell-id="check-function"] textarea');
    if (!(await locked.evaluate(el => el.readOnly))) throw new Error('locked cell is editable');
    pass('locked check cell is read-only in the browser');
    // 1.5.1 mission guide: beside the notebook, one step at a time, hints in place, no page jump.
    const guide = page.locator('[data-field="guide"]');
    await guide.locator('.ocl-step-count').waitFor();
    const boxes = await page.evaluate(() => ({ guide: document.querySelector('[data-field="guide"]').getBoundingClientRect().toJSON(), main: document.querySelector('.ocl-project-main').getBoundingClientRect().toJSON() }));
    if (!(boxes.guide.right <= boxes.main.left && Math.abs(boxes.guide.top - boxes.main.top) < 40)) throw new Error('guide is not beside the notebook: ' + JSON.stringify(boxes));
    pass('mission guide sits beside the notebook on a wide screen');
    if ((await guide.locator('.ocl-step').count()) !== 1 || !(await guide.locator('.ocl-step-count').innerText()).startsWith('단계 1 /')) throw new Error('guide must show exactly the first step');
    await guide.getByRole('button', { name: /힌트 1 보기/ }).click();
    await guide.locator('.ocl-hint').first().waitFor();
    const nextStep = guide.getByRole('button', { name: '다음 단계' });
    // Establish the pointer's visible position before measuring the transition.
    // A tall sticky guide scrolls internally in the new workbench.
    await nextStep.scrollIntoViewIfNeeded();
    const before = await page.evaluate(() => window.scrollY);
    await nextStep.click();
    if (!(await guide.locator('.ocl-step-count').innerText()).startsWith('단계 2 /') || (await page.evaluate(() => window.scrollY)) !== before) throw new Error('step change failed or moved the page');
    pass('hints open in place and steps change one at a time without moving the page');
    await guide.getByRole('button', { name: '이전 단계' }).click();
    const work = page.locator('[data-cell-id="work-data"] textarea');
    await work.fill("quiz = [\n    {'question': 'a', 'answer': 'print'},\n    {'question': 'b', 'answer': 'input'},\n    {'question': 'c', 'answer': 'len'},\n]\n\ndef check(user, answer):\n    return user.strip().lower() == answer.strip().lower()\n");
    await page.locator('[data-cell-id="work-run"] textarea').fill("print(sum(check(q['answer'], q['answer']) for q in quiz))\n");
    // Run All executes the code cells in order (a second Run click would cancel the first by design).
    await page.locator('[data-action="run-all"]').click();
    await page.locator('[data-cell-id="check-function"] .ocl-output').getByText('점검 통과!').waitFor({ timeout: 180000 });
    pass('real Python runs the learner cell and the locked check cell passes');
    await page.locator('[data-cell-id="work-run"] .ocl-output pre').filter({ hasText: /^3\s*$/ }).waitFor({ timeout: 60000 });
    pass('variables persist across project cells in one Python runtime');
    await page.locator('[data-sheet-open="submit"]').click();
    await page.locator('dialog[data-sheet="submit"] textarea[name="q-hard"]').fill('대소문자 처리');
    await page.locator('dialog[data-sheet="submit"] textarea[name="q-solve"]').fill('lower를 썼다');
    await page.locator('dialog[data-sheet="submit"] button[type="submit"]').click();
    await page.waitForFunction(() => document.querySelector('[data-field="submit-count"]')?.textContent === '2 / 3회', null, { timeout: 30000 });
    pass('submission saves the notebook first and updates the mission information');
    await page.waitForFunction(() => !document.querySelector('dialog[data-sheet="submit"]').open, null, { timeout: 5000 }).catch(() => { throw new Error('submit sheet stayed open'); });
    const focused = await page.evaluate(() => document.activeElement && document.activeElement.getAttribute('data-sheet-open'));
    if (focused !== 'submit') throw new Error('focus did not return to the submit button: ' + focused);
    pass('submit sheet closes and returns focus to its button');
    const submitRequests = writes.filter(event => event.kind === 'request' && event.method === 'POST');
    if (submitRequests.length !== 1) throw new Error('one explicit submission must cause exactly one POST');
    const submitIndex = writes.indexOf(submitRequests[0]);
    const savedEvent = writes.slice(0, submitIndex).reverse().find(event => event.kind === 'response' && event.method === 'PUT');
    const submittedEvent = writes.slice(submitIndex + 1).find(event => event.kind === 'response' && event.method === 'POST');
    if (!savedEvent || savedEvent.response.status() !== 200 || !submittedEvent || submittedEvent.response.status() !== 200) throw new Error('a successful notebook save response must precede the submission request and success response');
    const savedPayload = await savedEvent.response.json(), submittedPayload = await submittedEvent.response.json();
    if (submitRequests[0].body.revision !== savedPayload.revision || submittedPayload.submission.attemptNo !== 2 || submittedPayload.submissionCount !== 2) throw new Error('submission must use the saved revision and create the second real attempt');
    if (submitRequests[0].body.reflection['q-hard'] !== '대소문자 처리' || submitRequests[0].body.reflection['q-solve'] !== 'lower를 썼다') throw new Error('student reflection was not submitted unchanged');
    pass('the successful PUT response precedes one POST using its saved revision and the original reflection');
    const missionInfo = page.locator('.ocl-mission-info');
    if (!await missionInfo.evaluate(element => element.open)) await missionInfo.locator(':scope > summary').click();
    const submitCount = page.locator('[data-field="submit-count"]');
    await submitCount.waitFor({state:'visible'});
    if ((await submitCount.innerText()) !== '2 / 3회') throw new Error('visible submission count does not match the second saved attempt');
    await missionInfo.locator(':scope > summary').click();
    pass('the original mission information explicitly opens to show the current submission count');
    await page.reload();
    await page.waitForFunction(() => document.querySelectorAll('[data-cell-id]').length === 4);
    const saved = await page.locator('[data-cell-id="check-function"] .ocl-output').innerText();
    if (!saved.includes('점검 통과!')) throw new Error('outputs were not saved');
    pass('saved project notebook keeps code and outputs after reload');
    // Boundary controls may change while Python waits for input; preserve the real live DOM.
    const liveCell = page.locator('[data-cell-id="work-run"]');
    await liveCell.locator('textarea').fill('print("입력 전 출력")\nanswer = input("계속: ")\nprint("입력값", answer)');
    await liveCell.locator('.ocl-btn-run').click();
    const input = await liveCell.locator('.ocl-input-request input').elementHandle({timeout:90000});
    await input.fill('유지된 입력');
    const output = await liveCell.locator('.ocl-output').elementHandle();
    const originalIds = await page.locator('[data-cell-id]').evaluateAll(nodes=>nodes.map(node=>node.dataset.cellId));
    await page.locator('[data-action="add-cell"]').click();
    await page.locator('[data-cell-id="check-function"]').locator('xpath=preceding-sibling::*[1]').locator('.ocl-btn-insert').click();
    const addedIds = await page.locator('[data-cell-id]').evaluateAll((nodes,ids)=>nodes.map(node=>node.dataset.cellId).filter(id=>!ids.includes(id)),originalIds);
    for(const id of addedIds) await page.locator('[data-cell-id="'+id+'"] .ocl-btn-danger').click();
    const notebook = page.locator('[data-ocl-lab]');
    const normalWidth = await notebook.evaluate(el=>el.getBoundingClientRect().width);
    for(const expanded of [true,false]){
      await page.locator('.ocl-workbar-menu>summary').click();
      await page.locator('[data-action="notebook-width"]').click();
      const shownWidth=await notebook.evaluate(el=>el.getBoundingClientRect().width);
      if(expanded?shownWidth<=normalWidth+8:Math.abs(shownWidth-normalWidth)>1)throw new Error('actual public-host width did not follow the notebook toggle');
      if(await page.locator('.ocl-workbar-menu').getAttribute('open')!==null||!await page.locator('.ocl-workbar-menu>summary').evaluate(el=>el===document.activeElement))throw new Error('width action did not close the menu and return focus');
    }
    pass('public-host wide and normal widths switch while real Python is waiting for input without replacing the page');
    if(!await input.evaluate(el=>el.isConnected&&el===document.querySelector('[data-cell-id="work-run"] .ocl-input-request input')&&el.value==='유지된 입력')
      ||!await output.evaluate(el=>el.isConnected&&el===document.querySelector('[data-cell-id="work-run"] .ocl-output')&&el.textContent.includes('입력 전 출력'))) throw new Error('cell insertion/removal replaced the live stdin/output DOM');
    if(await page.locator('[data-cell-id="check-function"] .ocl-btn-danger').count())throw new Error('locked check gained a delete control');
    await input.press('Enter');
    await liveCell.locator('.ocl-output').getByText('입력값 유지된 입력',{exact:false}).waitFor({timeout:90000});
    pass('real Python pending stdin, typed value and prior output survive insertion/deletion and width changes; locked check remains protected');
    // The restored native toolbar keeps its project-list link and optional help.
    await page.goto(origin + '/lab');
    const notebookTools = page.locator('.ocl-workbar-menu > summary');
    await notebookTools.waitFor();
    const projectListLink = page.locator('.ocl-notebook-actions > a.ocl-project-link');
    await projectListLink.waitFor();
    if ((await page.locator('.ocl-notebook-identity > h1').innerText()) !== '내 노트북' || new URL(await projectListLink.getAttribute('href'), origin).pathname !== '/oj-addons/oj-code-lab/projects') throw new Error('the original notebook title and project-list destination must remain available');
    await projectListLink.focus();
    const navigationStyle = await projectListLink.evaluate(el => {
        const style = getComputedStyle(el), rect = el.getBoundingClientRect();
        return {focused:document.activeElement===el,decoration:style.textDecorationLine,display:style.display,weight:Number(style.fontWeight),size:style.fontSize,tokenSize:getComputedStyle(document.documentElement).getPropertyValue('--ojp-text-subhead').trim(),bounded:rect.width>0&&rect.height>0&&rect.left>=-1&&rect.right<=innerWidth+1};
    });
    if (!navigationStyle.focused || !navigationStyle.bounded || parseFloat(navigationStyle.size) < 14 || parseFloat(navigationStyle.size) > 16) throw new Error('the project-list link is not keyboard reachable, bounded and readable in the new shared navigation hierarchy: ' + JSON.stringify(navigationStyle));
    pass('free notebook preserves its current title and styled, keyboard-reachable project-list link');
    if (await page.locator('.ocl-network-notice').count()) throw new Error('permanent notice still shown');
    await notebookTools.click();
    await page.locator('[data-help-open]').click();
    await page.locator('[data-help]').getByText('cdn.jsdelivr.net').waitFor();
    await page.keyboard.press('Escape');
    await page.waitForFunction(() => !document.querySelector('[data-help]').open && document.activeElement.hasAttribute('data-help-open'));
    pass('help dialog explains the CDN and saving, closes with Escape and returns focus');
    // 1.7.0: the teacher's browser re-runs submissions with hidden expect() checks.
    await page.goto(origin + '/verify?project=00000000-0000-4000-8000-000000000001');
    if (!(await page.evaluate(() => window.crossOriginIsolated))) throw new Error('verify page is not cross-origin isolated');
    const start = page.locator('[data-ocl-verify] [data-action="start"]');
    await page.waitForFunction(() => { const b = document.querySelector('[data-ocl-verify] [data-action="start"]'); return b && !b.disabled; }, null, { timeout: 30000 });
    const queued = await page.locator('.ocl-verify-row').count();
    if (queued < 2) throw new Error('verify queue should list the unchecked submissions: ' + queued);
    await start.click();
    await page.waitForFunction(n => [...document.querySelectorAll('.ocl-verify-state')].filter(el => /^통과 \d+ \/ \d+$/.test(el.textContent)).length === n, queued, { timeout: 240000 });
    const states = await page.locator('.ocl-verify-row').allInnerTexts();
    if (!states.some(t => t.includes('김하늘') && t.includes('통과 2 / 3')) || !states.some(t => t.includes('이서준') && t.includes('통과 3 / 3'))) throw new Error('unexpected check results: ' + JSON.stringify(states));
    pass('verify page re-runs submissions with real Python and catches the missing strip()');
    await page.goto(origin + '/teacher?view=assignment&id=00000000-0000-4000-8000-000000000001');
    await page.getByRole('navigation',{name:'평가 단계'}).getByRole('link',{name:'평가',exact:true}).click();
    await page.locator('.ocl-workbench-row', { hasText: '이서준' }).click();
    const panel = page.locator('.ocl-check-panel');
    await panel.waitFor({ timeout: 30000 });
    const panelText = await panel.innerText();
    if (!/검사 통과 3 \/ 3/.test(panelText)) throw new Error('check panel: ' + panelText);
    await panel.getByText(/정확성 제안:/).waitFor();
    pass('grading workbench shows the stored re-run result and the correctness suggestion');
    if (report.errors.length) throw new Error('page errors: ' + report.errors.join(' | '));
    pass('no uncaught page errors');
    report.status = 'passed';
})().catch(error => { report.status = 'failed'; report.errors.push(String(error && error.stack || error)); process.exitCode = 1; })
    .finally(async () => {
        if (browser) { report.browser = browser.version(); await browser.close(); }
        server.kill();
        report.checkedAt = new Date().toISOString();
        console.log(JSON.stringify(report));
    });
